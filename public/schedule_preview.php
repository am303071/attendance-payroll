<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/GoogleSheets.php';
require_once __DIR__ . '/../app/ShiftScheduler.php';

requireAdmin();

$config = require __DIR__ . '/../config/sheets.php';
$sheets = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function gregorianToJalali(int $gy, int $gm, int $gd): array {
    $gdm = [0,31,($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0 ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
    $gy2 = $gm > 2 ? $gy + 1 : $gy;
    $days = 355666 + 365 * $gy + intdiv($gy2 + 3, 4)
        - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd;
    for ($i = 1; $i < $gm; $i++) {
        $days += $gdm[$i];
    }
    $jy = -1595 + 33 * intdiv($days, 12053);
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return [$jy, $jm, $jd];
}

function jalaliDate(string $date): string {
    $parts = explode('-', $date);
    if (count($parts) !== 3) return $date;
    [$jy, $jm, $jd] = gregorianToJalali((int)$parts[0], (int)$parts[1], (int)$parts[2]);
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

function jalaliToGregorian(string $value): ?string {
    $value = strtr(trim($value), [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
        '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
        '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]);

    if (!preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $value, $m)) {
        return null;
    }

    $jy = (int)$m[1];
    $jm = (int)$m[2];
    $jd = (int)$m[3];

    if ($jm < 1 || $jm > 12 || $jd < 1 || $jd > ($jm <= 6 ? 31 : ($jm <= 11 ? 30 : 29))) {
        return null;
    }

    $leap = (($jy % 33) % 4) === 1;
    if ($jm === 12 && $jd === 30 && !$leap) {
        return null;
    }

    $jy += 1595;
    $days = -355668 + 365 * $jy + intdiv($jy, 33) * 8
          + intdiv(($jy % 33) + 3, 4) + $jd;

    if ($jm < 7) {
        $days += ($jm - 1) * 31;
    } else {
        $days += 186 + ($jm - 7) * 30;
    }

    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;

    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) $days++;
    }

    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;

    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }

    $gd = $days + 1;
    $months = [0,31,((($gy % 4 === 0) && ($gy % 100 !== 0)) || ($gy % 400 === 0)) ? 29 : 28,31,30,31,30,31,31,30,31,30,31];

    for ($gm = 1; $gm <= 12; $gm++) {
        if ($gd <= $months[$gm]) break;
        $gd -= $months[$gm];
    }

    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$csrf = $_SESSION['schedule_csrf'] ??= bin2hex(random_bytes(32));
$saveMessage = '';
$savedSuccessfully = false;

$today = new DateTimeImmutable('today');
$daysSinceSaturday = ((int)$today->format('w') - 6 + 7) % 7;
$firstSaturday = $today->modify("-{$daysSinceSaturday} days");
$upcomingSaturdays = [];
for ($i = 0; $i < 12; $i++) {
    $date = $firstSaturday->modify("+".($i * 7)." days");
    $upcomingSaturdays[] = jalaliDate($date->format('Y-m-d'));
}
$startJ = $_POST['start'] ?? $_GET['start'] ?? $upcomingSaturdays[0];
$start = jalaliToGregorian($startJ);
$end = $start ? date('Y-m-d', strtotime($start . ' +6 days')) : null;
$endJ = $end ? jalaliDate($end) : '';

$errors = [];
$warnings = [];
$result = null;

$previewStale = false;
$hasMatchingPreview = false;

if (!$start || !$end || date('w', strtotime($start)) !== '6') {
    $errors[] = 'تاریخ شروع باید شنبه باشد؛ تاریخ پایان به‌صورت خودکار جمعه همان هفته محاسبه می‌شود.';
} else {
    try {
        $personnel = $sheets->getValues("'پرسنل'!A1:T200");
        $templates = $sheets->getValues("'الگوهای شیفت'!A1:Z100");
        $generalRules = $sheets->getValues("'قوانین شیفت'!A1:C100")['values'] ?? [];
        $leaveRows = $sheets->getValues("'درخواست مرخصی'!A2:J")['values'] ?? [];
        $weeklyOffRows = $sheets->getValues("'درخواست تغییر آف هفتگی'!A2:J")['values'] ?? [];
        $shiftRequestRows = $sheets->getValues("'درخواست جابه جایی شیفت'!A2:K")['values'] ?? [];
        $offRequestRows = $sheets->getValues("'درخواست جابه‌جایی آف'!A2:J")['values'] ?? [];
        $existingShiftRows = $sheets->getValues("'برنامه شیفت ها'!A2:R")["values"] ?? [];
        $previewSheetRows = $sheets->getValues("'پیش‌نمایش هفتگی'!A2:T")['values'] ?? [];

        $previewWeekMarker = 'PREVIEW:' . $start . '|' . $end;
        $rawLongShiftChoices = $_GET['long_shift'] ?? $_POST['long_shift'] ?? [];
        $longShiftChoices = [];

        if (is_array($rawLongShiftChoices)) {
            foreach ($rawLongShiftChoices as $choiceDate => $choiceCode) {
                $choiceDate = trim((string)$choiceDate);
                $choiceCode = strtoupper(trim((string)$choiceCode));
                if ($choiceDate !== '' && $choiceCode !== '') {
                    $longShiftChoices[$choiceDate] = $choiceCode;
                }
            }
        }

        ksort($longShiftChoices);
        $sourceHash = hash('sha256', json_encode([
            $personnel['values'] ?? [],
            $templates['values'] ?? [],
            $generalRules,
            $leaveRows,
            $weeklyOffRows,
            $shiftRequestRows,
            $offRequestRows,
            $existingShiftRows,
            $longShiftChoices
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $matchingRows = array_values(array_filter(
            $previewSheetRows,
            static fn($row) => ($row[16] ?? '') === $previewWeekMarker
        ));
        $hasMatchingPreview = !empty($matchingRows);
        $generateNow = ($_GET['generate'] ?? '') === '1';

        if ($generateNow) {
            $scheduler = new ShiftScheduler();
            $result = $scheduler->generatePreview(
                $personnel['values'] ?? [],
                $templates['values'] ?? [],
                $start,
                $end,
                $leaveRows,
                $weeklyOffRows,
                $shiftRequestRows,
                $offRequestRows,
                $existingShiftRows,
                $generalRules,
                $longShiftChoices
            );

            $longShiftChoices = $result['long_shift_choices'] ?? $longShiftChoices;
            $errors = $result['errors'] ?? [];
            $warnings = $result['warnings'] ?? [];

            if (!empty($result['ready']) && !empty($result['preview'])) {
                $snapshotRows = [];
                $now = date('Y-m-d H:i:s');

                foreach ($result['preview'] as $r) {
                    $date = (string)$r['date'];
                    $code = trim((string)$r['code']);
                    $fullPreviewJson = json_encode(
                        $r,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                    );

                    $snapshotRows[] = [
                        'PV-' . str_replace('-', '', $date) . '-' . $code,
                        $date, $code, '', (string)$r['start'], (string)$r['end'],
                        0, 'برنامه‌ریزی‌شده', '', '', '', '',
                        $now, 'preview', $now, 'preview',
                        $previewWeekMarker, 'پیش‌نمایش هفتگی',
                        $fullPreviewJson, $sourceHash
                    ];
                }

                $sheets->batchUpdate([[
                    'updateCells' => [
                        'range' => [
                            'sheetId' => 21813643,
                            'startRowIndex' => 1,
                            'endRowIndex' => 5000,
                            'startColumnIndex' => 0,
                            'endColumnIndex' => 20
                        ],
                        'fields' => 'userEnteredValue'
                    ]
                ]]);

                $sheets->updateValues("'پیش‌نمایش هفتگی'!A2:T", $snapshotRows);
                $hasMatchingPreview = true;
                $previewStale = false;
            }
        } elseif ($hasMatchingPreview) {
            $storedSourceHash = (string)($matchingRows[0][19] ?? '');
            $previewStale = $storedSourceHash === ''
                || !hash_equals($storedSourceHash, $sourceHash);

            $storedPreview = [];
            foreach ($matchingRows as $row) {
                $decoded = json_decode((string)($row[18] ?? ''), true);
                if (is_array($decoded) && isset($decoded['date'], $decoded['code'])) {
                    $storedPreview[] = $decoded;
                }
            }

            if ($storedPreview) {
                $result = [
                    'ready' => true,
                    'preview' => $storedPreview,
                    'errors' => [],
                    'warnings' => [],
                    'summary' => []
                ];
            } else {
                $previewStale = true;
            }
        }
    } catch (Throwable $e) {
        $errors[] = 'خطا در دریافت یا پردازش اطلاعات: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_schedule') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('درخواست نامعتبر است؛ صفحه را تازه‌سازی کنید.');
        }
        if (!$result || empty($result['ready']) || $errors || $previewStale || empty($result['preview'])) {
            throw new RuntimeException('پیش‌نمایش آماده ثبت نیست.');
        }

        $applyDates = $_POST['apply_dates'] ?? [];
        if (!is_array($applyDates) || !$applyDates) {
            throw new RuntimeException('حداقل یک روز برای ثبت انتخاب کنید.');
        }
        $availableDates = [];
        for ($day = new DateTimeImmutable($start); $day <= new DateTimeImmutable($end); $day = $day->modify('+1 day')) {
            $availableDates[] = $day->format('Y-m-d');
        }
        $applyDateSet = [];
        foreach ($applyDates as $date) {
            $date = trim((string)$date);
            if (!in_array($date, $availableDates, true) || $date < $start || $date > $end) {
                throw new RuntimeException('تاریخ انتخاب‌شده معتبر نیست؛ صفحه را تازه‌سازی کنید.');
            }
            $applyDateSet[$date] = true;
        }
        $publishedWeeks = $sheets->getValues("'وضعیت برنامه هفتگی'!A2:E")['values'] ?? [];
        foreach ($publishedWeeks as $publishedWeek) {
            if (
                substr((string)($publishedWeek[0] ?? ''), 0, 10) === $start &&
                trim((string)($publishedWeek[2] ?? '')) === 'PUBLISHED'
            ) {
                throw new RuntimeException('این هفته قبلاً منتشر شده و امکان ثبت مجدد ندارد.');
            }
        }
        $publishWeek = count($applyDateSet) === 7;

        $selectedPreview = array_values(array_filter(
            $result['preview'],
            static fn($r) => isset($applyDateSet[(string)$r['date']])
        ));

        $longShiftDays = [];
        foreach ($selectedPreview as $r) {
            $d = (string)$r['date'];
            $longShiftDays[$d]['rows'][] = $r;
            $longShiftDays[$d]['morning'][] = $r;
        }
        $longShiftDays = array_filter($longShiftDays, static fn($day) =>
            count($day['rows'] ?? []) >= 1
        );

        $longShiftChoices = $_POST['long_shift'] ?? [];
        if (!is_array($longShiftChoices)) {
            throw new RuntimeException('انتخاب شیفت بلند نامعتبر است.');
        }

        foreach ($longShiftDays as $date => $day) {
            $selectedCode = trim((string)($longShiftChoices[$date] ?? ''));
            $validCodes = array_map(
                static fn($worker) => trim((string)$worker['code']),
                $day['rows']
            );
            if ($selectedCode !== '') {
                if (!in_array($selectedCode, $validCodes, true)) {
                    throw new RuntimeException('انتخاب نیروی شیفت بلند نامعتبر است.');
                }
                $longShiftChoices[$date] = $selectedCode;
            } else {
                unset($longShiftChoices[$date]);
            }
        }

        $existing = $sheets->getValues("'برنامه شیفت ها'!A2:R");
        $existingRowsToCancel = [];
        foreach (($existing['values'] ?? []) as $i => $r) {
            $d = trim((string)($r[1] ?? ''));
            $status = trim((string)($r[7] ?? ''));
            if ($status !== 'لغو شده' && isset($applyDateSet[$d])) {
                $existingRowsToCancel[] = $i + 2;
            }
        }

            $dailyRows = $sheets->getValues("'کارکرد روزانه'!A2:O")['values'] ?? [];
        $attendanceKeys = [];
        foreach ($dailyRows as $dailyRow) {
            $attendanceKeys[
                substr((string)($dailyRow[1] ?? ''), 0, 10) . '|' .
                trim((string)($dailyRow[2] ?? ''))
            ] = true;
        }

        foreach ($selectedPreview as $r) {
            $key = (string)$r['date'] . '|' . trim((string)$r['code']);
            if (isset($attendanceKeys[$key])) {
                throw new RuntimeException('برای یکی از پرسنل انتخاب‌شده در این تاریخ سابقه کارکرد وجود دارد؛ ثبت متوقف شد.');
            }
        }

        foreach ($existingRowsToCancel as $rowNumber) {
            $oldRow = $existing['values'][$rowNumber - 2] ?? [];
            $key = substr((string)($oldRow[1] ?? ''), 0, 10) . '|' .
                trim((string)($oldRow[2] ?? ''));
            if (isset($attendanceKeys[$key])) {
                throw new RuntimeException('برای یکی از شیفت‌های قبلی سابقه کارکرد وجود دارد؛ لغو برنامه متوقف شد.');
            }
        }

        $previewKeys = [];
        foreach ($selectedPreview as $r) {
            $key = (string)$r['date'] . '|' . trim((string)$r['code']);
            if (isset($previewKeys[$key])) {
                throw new RuntimeException('در پیش‌نمایش برای یک پرسنل و تاریخ، شیفت تکراری وجود دارد.');
            }
            $previewKeys[$key] = true;
        }

        $rows = [];
        $now = date('Y-m-d H:i:s');
        $user = trim((string)($_SESSION['admin_username'] ?? ''));
        if ($user === '') {
            throw new RuntimeException('شناسه مدیر معتبر نیست؛ دوباره وارد سامانه شوید.');
        }

        foreach ($selectedPreview as $r) {
            $date = (string)$r['date'];
            $code = trim((string)$r['code']);
            $isLongShift = isset($longShiftChoices[$date])
                && $code === $longShiftChoices[$date];
            $shiftEnd = $isLongShift ? '23:00' : (string)$r['end'];
            $note = $isLongShift
                ? 'ثبت گروهی؛ شیفت بلند تا 23:00'
                : 'ثبت گروهی از پیش‌نمایش هفتگی';

            $rows[] = [
                'SH-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3))),
                $date, $code, '',
                (string)$r['start'], $shiftEnd, 0,
                'برنامه‌ریزی‌شده', '', '', '', '',
                $now, $user, $now, $user, '',
                $note
            ];
        }

        if (!$rows) throw new RuntimeException('ردیفی برای ثبت وجود ندارد.');
        $sheets->appendValues("'برنامه شیفت ها'!A:R", $rows);
        $leaveKeys = [];

        foreach ($dailyRows as $dailyRow) {
            if (($dailyRow[13] ?? '') === 'مرخصی') {
                $leaveKeys[substr((string)($dailyRow[1] ?? ''), 0, 10) . '|' . (string)($dailyRow[2] ?? '')] = true;
            }
        }

        $dailyLeaveRows = [];
        foreach ($leaveRows as $i => $leave) {
            if (($leave[7] ?? '') !== 'تأیید شد') continue;

            $code = trim((string)($leave[2] ?? ''));
            if ($code === '') continue;

            try {
                $leaveStart = new DateTimeImmutable(substr((string)$leave[3], 0, 10));
                $leaveEnd = new DateTimeImmutable(substr((string)$leave[4], 0, 10));
                $periodStart = new DateTimeImmutable($start);
                $periodEnd = new DateTimeImmutable($end);
            } catch (Throwable $e) {
                continue;
            }

            $from = $leaveStart > $periodStart ? $leaveStart : $periodStart;
            $to = $leaveEnd < $periodEnd ? $leaveEnd : $periodEnd;

            for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                if (!isset($applyDateSet[$date])) continue;
                $key = $date . '|' . $code;
                if (isset($leaveKeys[$key])) continue;

                $dailyLeaveRows[] = [
                    'AT-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3))),
                    $date, $code, '', '', '', 0, 0, 0, 0, 0, 0, 0,
                    'مرخصی', 'مرخصی'
                ];
                $leaveKeys[$key] = true;
            }
        }

        if ($dailyLeaveRows) {
            $sheets->appendValues("'کارکرد روزانه'!A:O", $dailyLeaveRows);
        }

        foreach ($existingRowsToCancel as $rowNumber) {
            $sheets->updateValues(
                "'برنامه شیفت ها'!H{$rowNumber}:H{$rowNumber}",
                [['لغو شده']]
            );
        }

        $requestSheets = [
            ['درخواست مرخصی', $leaveRows],
            ['درخواست تغییر آف هفتگی', $weeklyOffRows],
            ['درخواست جابه جایی شیفت', $shiftRequestRows],
            ['درخواست جابه‌جایی آف', $offRequestRows],
        ];

        foreach ($requestSheets as [$requestSheet, $requestRows]) {
            foreach ($requestRows as $i => $requestRow) {
                $requestStatus = trim((string)($requestRow[7] ?? ''));
            $isApproved = $requestStatus === 'تأیید شد'
                || (
                    $requestSheet === 'درخواست جابه جایی شیفت'
                    && $requestStatus === 'تأیید شده و اعمال‌نشده'
                );

            if (!$isApproved) continue;

                $shouldMark = false;

                if ($requestSheet === 'درخواست مرخصی') {
                    $leaveFrom = substr((string)($requestRow[3] ?? ''), 0, 10);
                    $leaveTo = substr((string)($requestRow[4] ?? ''), 0, 10);
                    foreach (array_keys($applyDateSet) as $date) {
                        if ($date >= $leaveFrom && $date <= $leaveTo) {
                            $shouldMark = true;
                            break;
                        }
                    }
                } elseif ($requestSheet === 'درخواست تغییر آف هفتگی') {
                    $weekStart = substr((string)($requestRow[3] ?? ''), 0, 10);
                    if ($weekStart !== '') {
                        $weekEnd = (new DateTimeImmutable($weekStart))->modify('+6 days')->format('Y-m-d');
                        foreach (array_keys($applyDateSet) as $date) {
                            if ($date >= $weekStart && $date <= $weekEnd) {
                                $shouldMark = true;
                                break;
                            }
                        }
                    }
                } elseif ($requestSheet === 'درخواست جابه‌جایی آف') {
                    foreach ([3, 5] as $dateIndex) {
                        $date = substr((string)($requestRow[$dateIndex] ?? ''), 0, 10);
                        if (isset($applyDateSet[$date])) $shouldMark = true;
                    }
                } elseif ($requestSheet === 'درخواست جابه جایی شیفت') {
                    $shiftIds = [
                        trim((string)($requestRow[3] ?? '')),
                        trim((string)($requestRow[5] ?? ''))
                    ];

                    $shiftDates = [];
                    foreach ($shiftIds as $shiftId) {
                        if (preg_match('/^PV-(\d{4})(\d{2})(\d{2})-/', $shiftId, $matches)) {
                            $shiftDates[] = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
                            continue;
                        }

                        foreach ($existingShiftRows as $shiftRow) {
                            if (trim((string)($shiftRow[0] ?? '')) === $shiftId) {
                                $shiftDates[] = substr(trim((string)($shiftRow[1] ?? '')), 0, 10);
                                break;
                            }
                        }
                    }
                    $shouldMark = count($shiftDates) === 2;
                    foreach ($shiftDates as $date) {
                        if (!isset($applyDateSet[$date])) {
                            $shouldMark = false;
                            break;
                        }
                    }
                }

                if (!$shouldMark) continue;

                $sheets->updateValues(
                    "'" . $requestSheet . "'!H" . ($i + 2) . ":H" . ($i + 2),
                    [['ثبت نهایی شد']]
                );
            }
        }

        $remainingPreviewRows = array_values(array_filter(
            $previewSheetRows,
            static fn($r) => !isset($applyDateSet[substr((string)($r[1] ?? ''), 0, 10)])
        ));

        $sheets->batchUpdate([[
            'updateCells' => [
                'range' => [
                    'sheetId' => 21813643,
                    'startRowIndex' => 1,
                    'endRowIndex' => 5000,
                    'startColumnIndex' => 0,
                    'endColumnIndex' => 18
                ],
                'fields' => 'userEnteredValue'
            ]
        ]]);

        if ($remainingPreviewRows) {
            $sheets->updateValues("'پیش‌نمایش هفتگی'!A2:R", $remainingPreviewRows);
        }

if ($publishWeek) {
            $sheets->appendValues("'وضعیت برنامه هفتگی'!A:E", [[
                $start, $end, 'PUBLISHED', $now, $user
            ]]);
        }

        $saveMessage = count($rows) . ' شیفت ثبت شد.';
        $savedSuccessfully = true;
    } catch (Throwable $e) {
        $saveMessage = 'خطا: ' . $e->getMessage();
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revise_published_schedule') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('درخواست نامعتبر است؛ صفحه را تازه‌سازی کنید.');
        }
        if (!$result || empty($result['ready']) || $errors || $previewStale || empty($result['preview'])) {
            throw new RuntimeException('پیش‌نمایش آماده اصلاح نیست.');
        }

        $dates = $_POST['revision_dates'] ?? [];
        $cancelRows = $_POST['cancel_shift_rows'] ?? [];
        if (!is_array($dates) || !$dates || !is_array($cancelRows)) {
            throw new RuntimeException('روزهای اصلاح یا شیفت‌های انتخابی معتبر نیستند.');
        }

        $validDates = [];
        for ($d = new DateTimeImmutable($start); $d <= new DateTimeImmutable($end); $d = $d->modify('+1 day')) {
            $validDates[$d->format('Y-m-d')] = true;
        }
        $dateSet = [];
        foreach ($dates as $date) {
            $date = trim((string)$date);
            if (!isset($validDates[$date])) throw new RuntimeException('تاریخ انتخاب‌شده معتبر نیست.');
            $dateSet[$date] = true;
        }

        $published = false;
        $weeks = $sheets->getValues("'وضعیت برنامه هفتگی'!A2:E")['values'] ?? [];
        foreach ($weeks as $week) {
            if (substr((string)($week[0] ?? ''), 0, 10) === $start
                && trim((string)($week[2] ?? '')) === 'PUBLISHED') {
                $published = true;
                break;
            }
        }
        if (!$published) throw new RuntimeException('این هفته منتشرشده نیست.');

        $existing = $sheets->getValues("'برنامه شیفت ها'!A2:R")['values'] ?? [];
        $attendance = $sheets->getValues("'کارکرد روزانه'!A2:O")['values'] ?? [];
        $attendanceKeys = [];
        foreach ($attendance as $a) {
            $ad = substr(trim((string)($a[1] ?? '')), 0, 10);
            $ac = trim((string)($a[2] ?? ''));
            if ($ad !== '' && $ac !== '') $attendanceKeys[$ad . '|' . $ac] = true;
        }

        $selectedRows = [];
        foreach ($cancelRows as $number) {
            $number = filter_var($number, FILTER_VALIDATE_INT);
            if (!$number || !isset($existing[$number - 2])) throw new RuntimeException('ردیف انتخابی معتبر نیست.');
            $row = $existing[$number - 2];
            $date = substr(trim((string)($row[1] ?? '')), 0, 10);
            $code = trim((string)($row[2] ?? ''));
            $status = trim((string)($row[7] ?? ''));
            if (!isset($dateSet[$date]) || $date < $start || $date > $end) throw new RuntimeException('شیفت انتخابی خارج از روزهای اصلاح است.');
            if (in_array($status, ['لغو شده', 'لغو‌شده', 'لغو'], true)) throw new RuntimeException('شیفت انتخابی قبلاً لغو شده است.');
            if (isset($attendanceKeys[$date . '|' . $code])) throw new RuntimeException('برای این شیفت سابقه کارکرد وجود دارد و لغو آن مجاز نیست.');
            $selectedRows[$number] = ['date' => $date, 'code' => $code];
        }

        $newPreview = array_values(array_filter($result['preview'], static fn($r) => isset($dateSet[(string)($r['date'] ?? '')])));
        if (!$newPreview && !$selectedRows) throw new RuntimeException('برای روزهای انتخاب‌شده هیچ شیفتی برای لغو یا افزودن وجود ندارد.');

        $newKeys = [];
        $rowsToAppend = [];
        foreach ($newPreview as $r) {
            $date = (string)($r['date'] ?? '');
            $code = trim((string)($r['code'] ?? ''));
            $key = $date . '|' . $code;
            if (!isset($dateSet[$date]) || $code === '' || isset($newKeys[$key])) {
                throw new RuntimeException('اطلاعات پیش‌نمایش نامعتبر یا تکراری است.');
            }
            $newKeys[$key] = true;

            $identicalExists = false;
            foreach ($existing as $i => $old) {
                $od = substr(trim((string)($old[1] ?? '')), 0, 10);
                $oc = trim((string)($old[2] ?? ''));
                $os = trim((string)($old[7] ?? ''));
                if ($od !== $date || $oc !== $code
                    || in_array($os, ['لغو شده', 'لغو‌شده', 'لغو'], true)) {
                    continue;
                }

                if (isset($selectedRows[$i + 2])) {
                    continue;
                }

                $sameTime = trim((string)($old[4] ?? '')) === trim((string)($r['start'] ?? ''))
                    && trim((string)($old[5] ?? '')) === trim((string)($r['end'] ?? ''));

                if ($sameTime) {
                    $identicalExists = true;
                    continue;
                }

                throw new RuntimeException('برای این پرسنل در این روز شیفت متفاوتی وجود دارد؛ برای جایگزینی، شیفت قبلی را صریحاً انتخاب کنید.');
            }

            if (!$identicalExists) {
                if (isset($attendanceKeys[$key])) {
                    throw new RuntimeException('برای این پرسنل در تاریخ انتخاب‌شده سابقه کارکرد وجود دارد؛ ثبت شیفت جدید مجاز نیست.');
                }
                $rowsToAppend[] = $r;
            }
        }

        if (!$selectedRows && !$rowsToAppend) {
            throw new RuntimeException('هیچ تغییری برای ثبت وجود ندارد؛ شیفت‌های پیش‌نمایش از قبل ثبت شده‌اند.');
        }

        $requests = [];
        foreach ($selectedRows as $number => $item) {
            $requests[] = ['updateCells' => [
                'range' => ['sheetId' => 1840881545, 'startRowIndex' => $number - 1, 'endRowIndex' => $number, 'startColumnIndex' => 7, 'endColumnIndex' => 8],
                'rows' => [['values' => [['userEnteredValue' => ['stringValue' => 'لغو شده']]]]],
                'fields' => 'userEnteredValue'
            ]];
        }

        $newRows = [];
        $now = date('Y-m-d H:i:s');
        foreach ($rowsToAppend as $r) {
            $newRows[] = [
                'REV-' . str_replace('-', '', (string)$r['date']) . '-' . trim((string)$r['code']) . '-' . bin2hex(random_bytes(4)),
                (string)$r['date'], trim((string)$r['code']), '',
                (string)($r['start'] ?? ''), (string)($r['end'] ?? ''), 0,
                'برنامه‌ریزی‌شده', '', '', '', '', $now, $user ?? 'admin',
                $now, $user ?? 'admin', 'revision', 'اصلاح برنامه منتشرشده'
            ];
        }

        if ($newRows) {
            $requests[] = ['appendCells' => [
                'sheetId' => 1840881545,
                'rows' => array_map(static function ($row) {
                    return ['values' => array_map(static function ($v) {
                        return is_numeric($v) && !is_string($v)
                            ? ['userEnteredValue' => ['numberValue' => $v]]
                            : ['userEnteredValue' => ['stringValue' => (string)$v]];
                    }, $row)];
                }, $newRows),
                'fields' => 'userEnteredValue'
            ]];
        }

        if (!$requests) throw new RuntimeException('هیچ تغییری برای ثبت انتخاب نشده است.');
        $sheets->batchUpdate($requests);

        $selectedShiftKeys = [];
        foreach ($selectedRows as $item) {
            $selectedShiftKeys[
                trim((string)$item['date']) . '|' . trim((string)$item['code'])
            ] = true;
        }

        if ($selectedShiftKeys) {
            $swapRequests = $sheets->getValues("'درخواست جابه جایی شیفت'!A2:K")['values'] ?? [];
            foreach ($swapRequests as $i => $swapRequest) {
                if (trim((string)($swapRequest[7] ?? '')) !== 'تأیید شده و اعمال‌نشده') continue;

                $matches = [];
                foreach ([3, 5] as $column) {
                    $shiftId = trim((string)($swapRequest[$column] ?? ''));
                    if (preg_match('/^PV-(\d{4})(\d{2})(\d{2})-(.+)$/', $shiftId, $m)) {
                        $key = $m[1] . '-' . $m[2] . '-' . $m[3] . '|' . trim($m[4]);
                        $matches[] = isset($selectedShiftKeys[$key]);
                    }
                }

                if (count($matches) === 2 && $matches[0] && $matches[1]) {
                    $rowNumber = $i + 2;
                    $sheets->updateValues(
                        "'درخواست جابه جایی شیفت'!H{$rowNumber}:H{$rowNumber}",
                        [['ثبت نهایی شد']]
                    );
                }
            }
        }

        $saveMessage = count($selectedRows) . ' شیفت لغو و ' . count($newRows) . ' شیفت جدید ثبت شد.';
        $savedSuccessfully = true;
    } catch (Throwable $e) {
        $saveMessage = 'خطا در اصلاح برنامه: ' . $e->getMessage();
    }
}


$revisionPublished = false;
$revisionExistingRows = [];
$revisionLoadError = '';
try {
    $weeksForRevision = $sheets->getValues("'وضعیت برنامه هفتگی'!A2:E")['values'] ?? [];
    foreach ($weeksForRevision as $week) {
        if (substr((string)($week[0] ?? ''), 0, 10) === $start
            && trim((string)($week[2] ?? '')) === 'PUBLISHED') {
            $revisionPublished = true;
            break;
        }
    }
    if ($revisionPublished) {
        $allRevisionRows = $sheets->getValues("'برنامه شیفت ها'!A2:R")['values'] ?? [];
        foreach ($allRevisionRows as $i => $row) {
            $date = substr(trim((string)($row[1] ?? '')), 0, 10);
            $status = trim((string)($row[7] ?? ''));
            if ($date >= $start && $date <= $end
                && !in_array($status, ['لغو شده', 'لغو‌شده', 'لغو'], true)) {
                $revisionExistingRows[] = [
                    'row_number' => $i + 2,
                    'date' => $date,
                    'code' => trim((string)($row[2] ?? '')),
                    'start' => (string)($row[4] ?? ''),
                    'end' => (string)($row[5] ?? ''),
                    'status' => $status
                ];
            }
        }
    }
} catch (Throwable $e) {
    $revisionLoadError = $e->getMessage();
}

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/persian-datepicker@1.2.0/dist/css/persian-datepicker.min.css">
<title>پیش‌نمایش برنامه شیفت</title>
<style>
*{box-sizing:border-box}
:root{--primary:#2457a7;--primary-dark:#19447f;--bg:#f3f6fb;--text:#202b3c;--muted:#68758a;--border:#e2e8f0;--success:#16834b;--warning:#b7791f;--danger:#c0392b}
body{font-family:Tahoma,Arial,sans-serif;background:var(--bg);color:var(--text);margin:0;padding:24px 16px;line-height:1.9}
main{max-width:1250px;margin:0 auto}
h1{font-size:25px;font-weight:800;color:#172f52;margin:8px 0}
h2{font-size:18px;font-weight:700;color:#243c5b;margin:0 0 14px}
p{margin:9px 0}
.small{font-size:12px;color:var(--muted)}
section{background:#fff;border:1px solid var(--border);border-radius:15px;padding:20px;margin:16px 0;box-shadow:0 3px 14px rgba(25,45,75,.045)}
section.error{border-right:5px solid var(--danger);background:#fffafa}
section.warning{border-right:5px solid #e0a12c;background:#fffdf7}
section.ok{border-right:5px solid var(--success);background:#f8fffb}
form{display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap}
label{display:inline-flex;flex-direction:column;gap:5px;font-size:13px;font-weight:600;color:#34445c}
input:not([type=checkbox]),select{min-height:42px;padding:9px 12px;border:1px solid #cbd5e1;border-radius:9px;background:#fff;color:var(--text);font:inherit;outline:none;transition:border-color .2s,box-shadow .2s}
input:not([type=checkbox]):focus,select:focus{border-color:var(--primary);box-shadow:0 0 0 3px rgba(36,87,167,.12)}
input[type=checkbox]{width:17px;height:17px;accent-color:var(--primary);vertical-align:middle}
button{min-height:42px;padding:9px 18px;border:0;border-radius:9px;background:var(--primary);color:#fff;font:inherit;font-size:13px;font-weight:700;cursor:pointer;transition:background .2s,transform .2s}
button:hover{background:var(--primary-dark)}
button:active{transform:translateY(1px)}
a{color:var(--primary);font-weight:700;text-decoration:none}
.back-link{margin:0 0 12px}
.back-link a{display:inline-block;padding:7px 13px;background:#eaf1fb;border-radius:8px;font-size:13px}
a:hover{text-decoration:underline}
.table-wrap{overflow:auto;max-height:65vh;border:1px solid var(--border);border-radius:11px}
table{width:100%;border-collapse:separate;border-spacing:0;white-space:nowrap;font-size:13px}
th,td{padding:11px 13px;border-bottom:1px solid #edf0f5;text-align:right}
th{background:#edf3fb;color:#29466d;font-weight:700;position:sticky;top:0;z-index:1}
tbody tr:nth-child(even){background:#fafbfd}
tbody tr:hover{background:#f0f6ff}
tbody tr:last-child td{border-bottom:0}
#revisionOldHint{background:#f5f8fc;padding:9px 12px;border-radius:8px}
.revision-old-shift{display:flex!important;align-items:center;gap:9px;padding:8px 10px;border-bottom:1px solid #edf0f5;font-weight:400}
.revision-old-shift:last-child{border-bottom:0}
form label[style],section label[style]{border-radius:8px}
@media(max-width:700px){
 body{padding:12px 9px}
 h1{font-size:20px}
 h2{font-size:16px}
 section{padding:14px;border-radius:12px;margin:12px 0}
 form{align-items:stretch;gap:11px}
 form>label{width:100%}
 input:not([type=checkbox]),select{width:100%;max-width:100%}
 button{width:100%}
 .table-wrap{max-height:60vh}
 th,td{padding:9px 10px;font-size:12px}
}
</style>

<link rel="manifest" href="./manifest.webmanifest">
<meta name="theme-color" content="#17365d">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="icon" href="./assets/app-icon.svg" type="image/svg+xml">
<script>
if ("serviceWorker" in navigator) {
    window.addEventListener("load", function () {
        navigator.serviceWorker.register("./service-worker.js")
            .catch(function (error) {
                console.error("Service Worker registration failed:", error);
            });
    });
}
</script>
</head>
<body>
<main>
<p class="back-link"><a href="shifts.php">← بازگشت به صفحه شیفت‌ها</a></p>
<h1>پیش‌نمایش برنامه شیفت هفتگی</h1>
<p class="small">تمام تاریخ‌های این صفحه شمسی هستند. پس از بررسی برنامه، می‌توانید شیفت‌ها را یک‌جا ثبت کنید.</p>

<section>
<form method="get">
<label>از تاریخ شمسی:
<select id="start" name="start" required>
<?php foreach ($upcomingSaturdays as $saturday): ?>
<?php $optionStart = jalaliToGregorian($saturday); ?>
<?php $optionEnd = $optionStart ? jalaliDate(date('Y-m-d', strtotime($optionStart . ' +6 days'))) : ''; ?>
<option value="<?= h($saturday) ?>" data-end="<?= h($optionEnd) ?>" <?= $startJ === $saturday ? 'selected' : '' ?>><?= h($saturday) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>تا تاریخ شمسی (خودکار):
<input id="end" value="<?= h($endJ) ?>" readonly>
</label>
<input type="hidden" name="generate" value="1"><button type="submit">ساخت / بازسازی پیش‌نمایش</button>
</form>
</section>

<?php if ($previewStale): ?>
<section class="warning"><strong>پیش‌نمایش قدیمی است.</strong> اطلاعات پرسنل یا درخواست‌ها تغییر کرده‌اند. برای ساخت نسخه جدید، روی «ساخت / بازسازی پیش‌نمایش» کلیک کنید.</section>
<?php endif; ?>

<?php if ($result !== null): ?>
<section class="<?= !empty($result['ready']) ? 'ok' : 'error' ?>">
<h2>نتیجه تولید</h2>
<p>وضعیت: <strong><?= !empty($result['ready']) ? 'پیش‌نمایش تولید شد' : 'برنامه کامل نیست؛ موانع را رفع کنید' ?></strong></p>
<p>بازه: <?= h(jalaliDate($start)) ?> تا <?= h(jalaliDate($end)) ?></p>
<p>تعداد ردیف‌های پیش‌نمایش: <strong><?= count($result['preview'] ?? []) ?></strong></p>
</section>
<?php endif; ?>

<?php if ($errors): ?>
<section class="error"><h2>موارد نیازمند رسیدگی</h2><ul>
<?php foreach ($errors as $error): ?><li><?= h((string)$error) ?></li><?php endforeach; ?>
</ul></section>
<?php endif; ?>

<?php if ($warnings): ?>
<section class="warning"><h2>هشدارها</h2><ul>
<?php foreach ($warnings as $warning): ?><li><?= h((string)$warning) ?></li><?php endforeach; ?>
</ul></section>
<?php endif; ?>

<?php if (!empty($result['long_shift_candidates'])): ?>
<section>
<h2>انتخاب نیروی شیفت بلند</h2>
<form method="get">
<input type="hidden" name="start" value="<?= h($startJ) ?>">
<input type="hidden" name="generate" value="1">
<?php foreach ($result['long_shift_candidates'] as $date => $candidates): ?>
<?php if (!$candidates) continue; ?>
<label style="display:block;margin:12px 0">
شیفت بلند <?= h(jalaliDate($date)) ?> — انتخاب نیرو از شیفت صبح یا عصر:
<select name="long_shift[<?= h($date) ?>]">
<option value="">بدون شیفت بلند</option>
<?php foreach ($candidates as $candidate): ?>
<option value="<?= h((string)$candidate['code']) ?>" <?= (($longShiftChoices[$date] ?? '') === $candidate['code']) ? 'selected' : '' ?>><?= h((string)$candidate['name']) ?></option>
<?php endforeach; ?>
</select>
</label>
<?php endforeach; ?>
<button type="submit">اعمال انتخاب‌ها و بازسازی پیش‌نمایش</button>
</form>
</section>
<?php endif; ?>

<?php if (!empty($result['summary'])): ?>
<section><h2>خلاصه توزیع شیفت‌ها</h2><div class="table-wrap"><table>
<thead><tr><th>نام</th><th>صبح</th><th>عصر</th><th>مجموع روز کاری</th></tr></thead><tbody>
<?php foreach ($result['summary'] as $name => $counts): ?>
<tr><td><?= h((string)$name) ?></td><td><?= (int)$counts['صبح'] ?></td><td><?= (int)$counts['عصر'] ?></td><td><?= (int)$counts['روزهای کاری'] ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>

<?php if ($saveMessage !== ''): ?>
<section class="<?= $savedSuccessfully ? 'ok' : 'error' ?>"><?= h($saveMessage) ?></section>
<?php endif; ?>

<?php
$longShiftDays = [];
foreach (($result['preview'] ?? []) as $r) {
    $d = (string)$r['date'];
    $longShiftDays[$d]['rows'][] = $r;
    $longShiftDays[$d]['morning'][] = $r;
}
$longShiftDays = array_filter($longShiftDays, static fn($day) =>
    count($day['rows'] ?? []) >= 1
);
?>
<?php
$dayCounts = [];
for ($day = new DateTimeImmutable($start); $day <= new DateTimeImmutable($end); $day = $day->modify('+1 day')) {
    $dayCounts[$day->format('Y-m-d')] = 0;
}
foreach (($result['preview'] ?? []) as $r) {
    $d = (string)$r['date'];
    if (array_key_exists($d, $dayCounts)) {
        $dayCounts[$d]++;
    }
}
?>
<?php if (!empty($result['ready'])): ?>
<section><strong>تعداد شیفت‌های روزانه:</strong><br>
<?php foreach ($dayCounts as $date => $count): ?>
<?= h(jalaliDate($date)) ?>: <?= (int)$count ?> شیفت |
<?php endforeach; ?>
</section>
<?php endif; ?>

<?php if (!$revisionPublished && !empty($result['ready']) && empty($errors) && !empty($result['preview']) && !$savedSuccessfully && !$previewStale): ?>
<section>
<form method="post" onsubmit="return confirm('برنامه با انتخاب‌های شیفت بلند ثبت شود؟');">
<input type="hidden" name="action" value="save_schedule">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="start" value="<?= h($startJ) ?>">
<input type="hidden" name="end" value="<?= h($endJ) ?>">
<strong>روزهایی که می‌خواهید برنامه‌شان ثبت یا جایگزین شود:</strong>
<?php foreach ($dayCounts as $date => $count): ?>
<label style="display:inline-block;margin:8px 12px 8px 0">
<input type="checkbox" name="apply_dates[]" value="<?= h($date) ?>" checked>
<?= h(jalaliDate($date)) ?>
</label>
<?php endforeach; ?>
<?php foreach ($longShiftChoices as $date => $code): ?>
<input type="hidden" name="long_shift[<?= h($date) ?>]" value="<?= h($code) ?>">
<?php endforeach; ?>
<button type="submit">ثبت برنامه هفتگی</button>
</form>
<p class="small">اگر شیفتی برای همان تاریخ و پرسنل از قبل وجود داشته باشد، ثبت متوقف می‌شود.</p>
</section>
<?php endif; ?>


<?php if ($revisionPublished && !empty($result['ready']) && empty($errors) && !empty($result['preview']) && !$savedSuccessfully && !$previewStale): ?>
<section class="warning">
<h2>اصلاح برنامه منتشرشده</h2>
<p>فقط روزهایی که انتخاب می‌کنید اصلاح می‌شوند. برای لغو شیفت قبلی، تیک همان شیفت را جداگانه بزنید. شیفت دارای سابقه کارکرد قابل لغو نیست.</p>
<?php if ($revisionLoadError !== ''): ?>
<p class="error">خطا در دریافت شیفت‌های قبلی: <?= h($revisionLoadError) ?></p>
<?php else: ?>
<form method="post" onsubmit="return confirm('فقط شیفت‌های انتخاب‌شده لغو و شیفت‌های پیش‌نمایش در روزهای انتخابی اضافه شوند؟');">
<input type="hidden" name="action" value="revise_published_schedule">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="start" value="<?= h($startJ) ?>">
<input type="hidden" name="end" value="<?= h($endJ) ?>">
<?php foreach ($longShiftChoices as $date => $code): ?>
<input type="hidden" name="long_shift[<?= h($date) ?>]" value="<?= h($code) ?>">
<?php endforeach; ?>

<strong>روزهایی که باید اصلاح شوند:</strong>
<div style="margin:8px 0 16px">
<?php foreach ($dayCounts as $date => $count): ?>
<label style="display:inline-block;margin:6px 12px 6px 0">
<input type="checkbox" name="revision_dates[]" value="<?= h($date) ?>">
<?= h(jalaliDate($date)) ?> (<?= (int)$count ?> شیفت جدید)
</label>
<?php endforeach; ?>
</div>

<strong>شیفت‌های قبلی که باید لغو شوند:</strong>
<p class="small" id="revisionOldHint">برای مشاهده شیفت‌های هر روز، ابتدا روز موردنظر را انتخاب کنید.</p>
<?php if (!$revisionExistingRows): ?>
<p>برای این هفته شیفت فعال قبلی پیدا نشد.</p>
<?php else: ?>
<div style="max-height:320px;overflow:auto;border:1px solid #e1e6ed;padding:10px;border-radius:8px">
<?php foreach ($revisionExistingRows as $old): ?>
<label class="revision-old-shift" data-date="<?= h($old['date']) ?>" style="display:none;margin:7px 0">
<input type="checkbox" name="cancel_shift_rows[]" value="<?= (int)$old['row_number'] ?>">
<?= h(jalaliDate($old['date'])) ?> —
کد پرسنلی <?= h($old['code']) ?> —
<?= h($old['start']) ?> تا <?= h($old['end']) ?>
(<?= h($old['status']) ?>)
</label>
<?php endforeach; ?>
</div>
<?php endif; ?>
<p class="small">شیفت‌هایی که انتخاب نمی‌کنید دست‌نخورده باقی می‌مانند. روز انتخاب‌شده می‌تواند بدون لغو شیفت قبلی هم شیفت جدید دریافت کند، مشروط به نبود تداخل.</p>
<button type="submit">ثبت اصلاح برنامه منتشرشده</button>
</form>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if (!empty($result['preview'])): ?>
<section><h2>برنامه روزانه</h2>
<div style="display:flex;gap:12px;flex-wrap:wrap;margin:12px 0">
<label>جست‌وجوی نام یا کد پرسنلی<input id="searchStaff" type="text" placeholder="نام یا کد" style="width:200px"></label>
<label>از تاریخ شمسی<input id="filterStart" type="text" placeholder="۱۴۰۵/۰۷/۰۱" style="width:150px"></label>
<label>تا تاریخ شمسی<input id="filterEnd" type="text" placeholder="۱۴۰۵/۰۷/۳۰" style="width:150px"></label>
<button type="button" id="resetFilters">پاک‌کردن فیلترها</button>
</div>
<p class="small">تعداد ردیف‌های نمایش‌داده‌شده: <strong id="visibleCount">0</strong></p>
<div class="table-wrap"><table id="previewTable">
<thead><tr><th>تاریخ</th><th>روز هفته</th><th>کد پرسنلی</th><th>نام پرسنل</th><th>نوع شیفت</th></tr></thead><tbody>
<?php foreach ($result['preview'] as $row): ?>
<?php $displayShift = ((string)($row['start'] ?? '') === '07:30' && (string)($row['end'] ?? '') === '23:00') ? 'لانگ' : (string)$row['shift']; ?>
<tr data-date="<?= h(jalaliDate((string)$row['date'])) ?>"><td><?= h(jalaliDate((string)$row['date'])) ?></td><td><?= h((string)$row['weekday']) ?></td><td><?= h((string)$row['code']) ?></td><td><?= h((string)$row['name']) ?></td><td><?= h($displayShift) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>


</main>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/persian-date@1.1.0/dist/persian-date.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/persian-datepicker@1.2.0/dist/js/persian-datepicker.min.js"></script>
<script>

window.updateRevisionOldShifts = function () {
    const selected = Array.from(
        document.querySelectorAll('input[name="revision_dates[]"]:checked')
    ).map(el => el.value.trim());


    document.querySelectorAll('.revision-old-shift').forEach(function (label) {
        const visible = selected.includes((label.getAttribute('data-date') || '').trim());
        label.style.display = visible ? 'block' : 'none';
        if (!visible) {
            const checkbox = label.querySelector('input[type="checkbox"]');
            if (checkbox) checkbox.checked = false;
        }
    });

    const hint = document.getElementById('revisionOldHint');
    if (hint) hint.textContent = selected.length
        ? 'فقط شیفت‌های روزهای انتخاب‌شده نمایش داده می‌شوند.'
        : 'برای مشاهده شیفت‌های هر روز، ابتدا روز موردنظر را انتخاب کنید.';
};

document.querySelectorAll('input[name="revision_dates[]"]').forEach(function (input) {
    input.addEventListener('change', window.updateRevisionOldShifts);
});
window.updateRevisionOldShifts();

$(function(){
 const startSelect = document.getElementById("start");
 const endInput = document.getElementById("end");
 function updateEndDate() {
   const option = startSelect.options[startSelect.selectedIndex];
   if (option) endInput.value = option.dataset.end || "";
 }
 startSelect.addEventListener("change", updateEndDate);
 updateEndDate();

$("#end, #filterStart, #filterEnd").persianDatepicker({format:"YYYY/MM/DD",autoClose:true,initialValue:false,observer:true});
function norm(v){return (v||"").replace(/[۰-۹]/g,d=>"۰۱۲۳۴۵۶۷۸۹".indexOf(d)).replace(/[٠-٩]/g,d=>"٠١٢٣٤٥٦٧٨٩".indexOf(d)).replace(/-/g,"/").trim();}
function filterRows(){
 const q=$("#searchStaff").val().trim().toLowerCase(), a=norm($("#filterStart").val()), b=norm($("#filterEnd").val()); let n=0;
 $("#previewTable tbody tr").each(function(){
  const r=$(this), d=norm(r.attr("data-date")), staff=(r.find("td").eq(2).text()+" "+r.find("td").eq(3).text()).toLowerCase();
  const ok=(!q||staff.includes(q))&&(!a||d>=a)&&(!b||d<=b); r.toggle(ok); if(ok)n++;
 });
 $("#visibleCount").text(n);
}
$("#searchStaff, #filterStart, #filterEnd").on("input change",filterRows);
$("#resetFilters").on("click",function(){$("#searchStaff, #filterStart, #filterEnd").val("");filterRows();});
filterRows();

});
</script>
</body>
</html>
