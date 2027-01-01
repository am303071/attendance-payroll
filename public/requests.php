<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/auth.php';
requireAdmin();
require_once __DIR__ . '/../app/GoogleSheets.php';
require_once __DIR__ . '/../app/ShiftScheduler.php';

$config = require __DIR__ . '/../config/sheets.php';
$client = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

if (empty($_SESSION['requests_csrf'])) {
    $_SESSION['requests_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['requests_csrf'];
$message = '';
$error = '';

function h(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('درخواست نامعتبر است؛ صفحه را تازه‌سازی کنید.');
        }

        if (($_POST['action'] ?? '') === 'delete_shift_request') {
            $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
            if ($index === false || $index < 0) {
                throw new RuntimeException('شناسه درخواست معتبر نیست.');
            }

            $rows = $client->getValues("'درخواست جابه جایی شیفت'!A2:K")['values'] ?? [];
            if (!isset($rows[$index])) {
                throw new RuntimeException('درخواست جابه‌جایی شیفت پیدا نشد.');
            }

            $metadata = $client->getSpreadsheetMetadata();
            $sheetId = null;
            foreach (($metadata['sheets'] ?? []) as $sheetInfo) {
                if (($sheetInfo['properties']['title'] ?? '') === 'درخواست جابه جایی شیفت') {
                    $sheetId = $sheetInfo['properties']['sheetId'] ?? null;
                    break;
                }
            }
            if ($sheetId === null) {
                throw new RuntimeException('شیت درخواست جابه‌جایی شیفت پیدا نشد.');
            }

            $client->batchUpdate([[
                'deleteDimension' => [
                    'range' => [
                        'sheetId' => (int)$sheetId,
                        'dimension' => 'ROWS',
                        'startIndex' => $index + 1,
                        'endIndex' => $index + 2
                    ]
                ]
            ]]);

            $_SESSION['requests_csrf'] = bin2hex(random_bytes(32));
            header('Location: requests.php?deleted=1');
            exit;
        }

        if (($_POST['action'] ?? '') === 'cancel_leave') {
            $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
            if ($index === false || $index < 0) {
                throw new RuntimeException('شناسه درخواست معتبر نیست.');
            }

            $leaves = $client->getValues("'درخواست مرخصی'!A2:J")['values'] ?? [];
            if (!isset($leaves[$index])) {
                throw new RuntimeException('درخواست مرخصی پیدا نشد.');
            }

            $leave = $leaves[$index];
            $code = trim((string)($leave[2] ?? ''));
            $start = trim((string)($leave[3] ?? ''));
            $end = trim((string)($leave[4] ?? ''));

            if ($code === '' || $start === '' || $end === '' || $start > $end
                || trim((string)($leave[7] ?? '')) !== 'تأیید شد') {
                throw new RuntimeException('فقط مرخصی تأییدشده قابل لغو است.');
            }

            $dates = [];
            for ($d = new DateTimeImmutable($start); $d <= new DateTimeImmutable($end); $d = $d->modify('+1 day')) {
                $dates[] = $d->format('Y-m-d');
            }

            $dailyRows = $client->getValues("'کارکرد روزانه'!A2:O")['values'] ?? [];
            foreach ($dailyRows as $i => $row) {
                $date = trim((string)($row[1] ?? ''));
                if (strtoupper(trim((string)($row[2] ?? ''))) !== strtoupper($code)
                    || !in_array($date, $dates, true)
                    || trim((string)($row[13] ?? '')) !== 'مرخصی') {
                    continue;
                }

                $covered = false;
                foreach ($leaves as $j => $other) {
                    if ($j === $index
                        || strtoupper(trim((string)($other[2] ?? ''))) !== strtoupper($code)
                        || trim((string)($other[7] ?? '')) !== 'تأیید شد') {
                        continue;
                    }
                    if ($date >= trim((string)($other[3] ?? ''))
                        && $date <= trim((string)($other[4] ?? ''))) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    $client->updateValues("'کارکرد روزانه'!N" . ($i + 2) . ":O" . ($i + 2), [['', '']]);
                }
            }


            $client->updateValues("'درخواست مرخصی'!H" . ($index + 2) . ":J" . ($index + 2), [[
                'لغو شده',
                trim((string)($_SESSION['username'] ?? 'مدیر')),
                date('Y-m-d H:i:s')
            ]]);

            $_SESSION['requests_csrf'] = bin2hex(random_bytes(32));
            header('Location: requests.php?done=1');
            exit;
        }

        if (($_POST['action'] ?? '') === 'edit_leave') {
            $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
            $start = trim((string)($_POST['start_date'] ?? ''));
            $end = trim((string)($_POST['end_date'] ?? ''));

            $validDate = static function (string $date): bool {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                return $d !== false && $d->format('Y-m-d') === $date;
            };

            if ($index === false || $index < 0 || !$validDate($start)
                || !$validDate($end) || $start > $end) {
                throw new RuntimeException('تاریخ شروع یا پایان معتبر نیست.');
            }

            $leaves = $client->getValues("'درخواست مرخصی'!A2:J")['values'] ?? [];
            if (!isset($leaves[$index])) {
                throw new RuntimeException('درخواست مرخصی پیدا نشد.');
            }

            $leave = $leaves[$index];
            $code = trim((string)($leave[2] ?? ''));
            $oldStart = trim((string)($leave[3] ?? ''));
            $oldEnd = trim((string)($leave[4] ?? ''));

            if ($code === '' || trim((string)($leave[7] ?? '')) !== 'تأیید شد') {
                throw new RuntimeException('فقط مرخصی تأییدشده قابل ویرایش است.');
            }

            $newDates = [];
            for ($d = new DateTimeImmutable($start); $d <= new DateTimeImmutable($end); $d = $d->modify('+1 day')) {
                $newDates[$d->format('Y-m-d')] = true;
            }

            $daily = $client->getValues("'کارکرد روزانه'!A2:O")['values'] ?? [];
            foreach ($daily as $row) {
                $date = trim((string)($row[1] ?? ''));
                $person = trim((string)($row[2] ?? ''));
                $status = trim((string)($row[13] ?? ''));
                if ($person === $code && isset($newDates[$date])
                    && $status !== 'مرخصی' && $status !== 'آف') {
                    throw new RuntimeException("برای {$date} رکورد کارکرد وجود دارد؛ تغییری ذخیره نشد.");
                }
            }

            $client->updateValues("'درخواست مرخصی'!D" . ($index + 2) . ":E" . ($index + 2), [[$start, $end]]);

            $existingLeave = [];
            foreach ($daily as $i => $row) {
                if (trim((string)($row[2] ?? '')) === $code
                    && trim((string)($row[13] ?? '')) === 'مرخصی') {
                    $existingLeave[trim((string)($row[1] ?? ''))] = $i + 2;
                }
            }

            foreach ($newDates as $date => $_) {
                if (!isset($existingLeave[$date])) {
                    $id = 'AT-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $client->appendValues("'کارکرد روزانه'!A:O", [[
                        $id, $date, $code, '', '', '', 0, 0, 0, 0, 0, 0, 0, 'مرخصی', 'مرخصی'
                    ]]);
                }
            }

            foreach ($existingLeave as $date => $rowNumber) {
                if (isset($newDates[$date]) || $date < $oldStart || $date > $oldEnd) {
                    continue;
                }
                $covered = false;
                foreach ($leaves as $j => $other) {
                    if ($j === $index || trim((string)($other[2] ?? '')) !== $code
                        || trim((string)($other[7] ?? '')) !== 'تأیید شد') {
                        continue;
                    }
                    if ($date >= trim((string)($other[3] ?? ''))
                        && $date <= trim((string)($other[4] ?? ''))) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    $client->updateValues("'کارکرد روزانه'!N{$rowNumber}:O{$rowNumber}", [['', '']]);
                }
            }


            header('Location: requests.php?edited=1');
            exit;
        }

        $type = (string)($_POST['type'] ?? '');
        $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
        $decision = (string)($_POST['decision'] ?? '');

        if (!in_array($type, ['off', 'leave', 'shift', 'weekly_off'], true)
            || $index === false || $index < 0
            || !in_array($decision, ['تأیید شد', 'رد شد'], true)) {
            throw new RuntimeException('اطلاعات درخواست معتبر نیست.');
        }

        $sheet = ['off' => 'درخواست جابه‌جایی آف', 'leave' => 'درخواست مرخصی', 'shift' => 'درخواست جابه جایی شیفت', 'weekly_off' => 'درخواست تغییر آف هفتگی'][$type];
        $requestRange = $type === 'shift' ? 'A2:K' : 'A2:J';
        $requestRows = $client->getValues("'" . $sheet . "'!" . $requestRange)['values'] ?? [];
        if (!isset($requestRows[$index])) {
            throw new RuntimeException('درخواست پیدا نشد.');
        }

        $request = $requestRows[$index];
        if (trim((string)($request[7] ?? '')) !== 'در انتظار بررسی') {
            throw new RuntimeException('این درخواست قبلاً بررسی شده است.');
        }

        if ($type === 'shift' && $decision === 'تأیید شد') {
            $ownCode = trim((string)($request[2] ?? ''));
            $ownId = trim((string)($request[3] ?? ''));
            $targetCode = trim((string)($request[4] ?? ''));
            $targetId = trim((string)($request[5] ?? ''));

            if ($ownCode === '' || $targetCode === '' || $ownId === '' ||
                $targetId === '' || $ownCode === $targetCode) {
                throw new RuntimeException('اطلاعات شیفت یا پرسنل معتبر نیست.');
            }
        }

        if ($type === 'off' && $decision === 'تأیید شد') {
            $code1 = trim((string)($request[2] ?? ''));
            $date1 = trim((string)($request[3] ?? ''));
            $code2 = trim((string)($request[4] ?? ''));
            $date2 = trim((string)($request[5] ?? ''));

            if ($code1 === '' || $code2 === '' || $date1 === '' ||
                $date2 === '' || $date1 === $date2) {
                throw new RuntimeException('اطلاعات تاریخ یا پرسنل برای جابه‌جایی آف معتبر نیست.');
            }
        }

        if ($type === 'leave' && $decision === 'تأیید شد') {
            $leaveCode = trim((string)($request[2] ?? ''));
            $leaveStart = trim((string)($request[3] ?? ''));
            $leaveEnd = trim((string)($request[4] ?? ''));

            if ($leaveCode === '' || $leaveStart === '' || $leaveEnd === '' || $leaveStart > $leaveEnd) {
                throw new RuntimeException('اطلاعات تاریخ یا پرسنل برای مرخصی معتبر نیست.');
            }

            $dailyRows = $client->getValues("'کارکرد روزانه'!A2:O")['values'] ?? [];
            foreach ($dailyRows as $row) {
                $d = trim((string)($row[1] ?? ''));
                $c = trim((string)($row[2] ?? ''));
                $status = trim((string)($row[13] ?? ''));
                if ($c === $leaveCode && $d >= $leaveStart && $d <= $leaveEnd
                    && $status !== 'مرخصی' && $status !== 'آف') {
                    throw new RuntimeException(
                        "برای تاریخ {$d} از قبل رکورد کارکرد وجود دارد؛ تأیید مرخصی متوقف شد."
                    );
                }
            }
        }

        if ($type === 'weekly_off' && $decision === 'تأیید شد') {
            $code = strtoupper(trim((string)($request[2] ?? '')));
            $weekStart = trim((string)($request[3] ?? ''));
            $oldDay = trim((string)($request[4] ?? ''));
            $newDay = trim((string)($request[5] ?? ''));

            $dayNumbers = [
                'یکشنبه' => 0, 'دوشنبه' => 1, 'سه‌شنبه' => 2,
                'چهارشنبه' => 3, 'پنجشنبه' => 4, 'جمعه' => 5,
                'شنبه' => 6,
            ];

            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $weekStart);

            if (
                $code === '' || !$start || $start->format('Y-m-d') !== $weekStart ||
                (int)$start->format('w') !== 6 ||
                !isset($dayNumbers[$oldDay], $dayNumbers[$newDay]) ||
                $oldDay === $newDay
            ) {
                throw new RuntimeException('اطلاعات تغییر آف هفتگی معتبر نیست.');
            }
        }

        $sheetRow = $index + 2;
        $storedDecision = $decision === 'تأیید شد'
            ? 'تأیید شده و اعمال‌نشده'
            : 'رد شد';

        $client->updateValues("'" . $sheet . "'!H{$sheetRow}:J{$sheetRow}", [[
            $storedDecision,
            trim((string)($_SESSION['username'] ?? 'مدیر')),
            date('Y-m-d H:i:s')
        ]]);

        $_SESSION['requests_csrf'] = bin2hex(random_bytes(32));
        header('Location: requests.php?done=1');
        exit;
    }

    $weeklyOffRequests = $client->getValues("'درخواست تغییر آف هفتگی'!A2:J")['values'] ?? [];
    $offRequests = $client->getValues("'درخواست جابه‌جایی آف'!A2:J")['values'] ?? [];
    $leaveRequests = $client->getValues("'درخواست مرخصی'!A2:J")['values'] ?? [];
    $shiftRequests = $client->getValues("'درخواست جابه جایی شیفت'!A2:K")['values'] ?? [];
} catch (Throwable $e) {
    error_log('requests.php: ' . $e->getMessage());
    $error = $e->getMessage();
    $weeklyOffRequests = $weeklyOffRequests ?? [];
    $offRequests = $offRequests ?? [];
    $leaveRequests = $leaveRequests ?? [];
    $shiftRequests = $shiftRequests ?? [];
}

if (isset($_GET['done'])) {
    $message = 'تصمیم ثبت شد.';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>مدیریت درخواست‌ها</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f7fb;color:#182230;margin:0;padding:18px;line-height:1.9}
main{max-width:1100px;margin:auto}.panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px;margin-bottom:18px;overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:13px}th,td{padding:9px;border-bottom:1px solid #e5e7eb;text-align:right;white-space:nowrap}
button,a{font:inherit;padding:7px 12px;border:0;border-radius:7px;text-decoration:none;cursor:pointer}
.approve{background:#dcfce7;color:#166534}.reject{background:#fee2e2;color:#991b1b}.back{background:#e2e8f0;color:#1e293b}
.muted{color:#64748b}.success{color:#166534}.error{color:#b91c1c}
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
<div class="panel">
<h1>مدیریت درخواست‌ها</h1>
<a class="back" href="index.php">بازگشت به داشبورد</a>
<?php if ($message !== ''): ?><p class="success"><?= h($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
</div>

<div class="panel">
<h2>درخواست جابه‌جایی آف</h2>
<table><thead><tr><th>شناسه</th><th>پرسنل اول</th><th>تاریخ اول</th><th>پرسنل دوم</th><th>تاریخ دوم</th><th>توضیحات</th><th>وضعیت</th><th>اقدام</th></tr></thead><tbody>
<?php foreach ($offRequests as $i => $r): ?>
<tr>
<td><?= h($r[0] ?? '') ?></td><td><?= h($r[2] ?? '') ?></td><td><?= h($r[3] ?? '') ?></td><td><?= h($r[4] ?? '') ?></td><td><?= h($r[5] ?? '') ?></td><td><?= h($r[6] ?? '') ?></td><td><?= h($r[7] ?? '') ?></td>
<td><?php if (trim((string)($r[7] ?? '')) === 'در انتظار بررسی'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="type" value="off"><input type="hidden" name="index" value="<?= $i ?>"><button class="approve" name="decision" value="تأیید شد">تأیید</button> <button class="reject" name="decision" value="رد شد">رد</button></form>
<?php else: ?>—<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php if (!$offRequests): ?><tr><td colspan="8">درخواستی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>

<div class="panel">
<h2>درخواست جابه جایی شیفت</h2>
<table><thead><tr><th>شناسه</th><th>پرسنل درخواست‌دهنده</th><th>شیفت خودش</th><th>همکار مقصد</th><th>شیفت مقصد</th><th>توضیحات</th><th>وضعیت</th><th>اقدام</th></tr></thead><tbody>
<?php foreach ($shiftRequests as $i => $r): ?>
<tr>
<td><?= h($r[0] ?? '') ?></td><td><?= h($r[2] ?? '') ?></td><td><?= h($r[3] ?? '') ?></td><td><?= h($r[4] ?? '') ?></td><td><?= h($r[5] ?? '') ?></td><td><?= h($r[6] ?? '') ?></td><td><?= h($r[7] ?? '') ?></td>
<td>
<?php if (trim((string)($r[7] ?? '')) === 'در انتظار بررسی'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="type" value="shift"><input type="hidden" name="index" value="<?= $i ?>"><button class="approve" name="decision" value="تأیید شد">تأیید</button> <button class="reject" name="decision" value="رد شد">رد</button></form>
<?php endif; ?>
<form method="post" onsubmit="return confirm('درخواست جابه‌جایی شیفت حذف شود؟');">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="action" value="delete_shift_request">
<input type="hidden" name="index" value="<?= $i ?>">
<button class="reject" type="submit">حذف</button>
</form>
</td>
</tr>
<?php endforeach; ?>
<?php if (!$shiftRequests): ?><tr><td colspan="8">درخواستی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>

<div class="panel">
<h2>درخواست تغییر آف هفتگی</h2>
<table><thead><tr><th>کد پرسنلی</th><th>شروع هفته</th><th>آف فعلی</th><th>آف درخواستی</th><th>توضیحات</th><th>وضعیت</th><th>اقدام</th></tr></thead><tbody>
<?php foreach ($weeklyOffRequests as $i => $r): ?>
<tr><td><?= h($r[2] ?? '') ?></td><td><?= h($r[3] ?? '') ?></td><td><?= h($r[4] ?? '') ?></td><td><?= h($r[5] ?? '') ?></td><td><?= h($r[6] ?? '') ?></td><td><?= h($r[7] ?? '') ?></td><td>
<?php if (trim((string)($r[7] ?? '')) === 'در انتظار بررسی'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="type" value="weekly_off"><input type="hidden" name="index" value="<?= $i ?>"><button class="approve" name="decision" value="تأیید شد">تأیید</button> <button class="reject" name="decision" value="رد شد">رد</button></form>
<?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if (!$weeklyOffRequests): ?><tr><td colspan="7">درخواستی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>
<div class="panel">
<h2>درخواست مرخصی</h2>
<table><thead><tr><th>شناسه</th><th>کد پرسنلی</th><th>شروع</th><th>پایان</th><th>نوع مرخصی</th><th>توضیحات</th><th>وضعیت</th><th>اقدام</th></tr></thead><tbody>
<?php foreach ($leaveRequests as $i => $r): ?>
<tr>
<td><?= h($r[0] ?? '') ?></td><td><?= h($r[2] ?? '') ?></td><td><?= h($r[3] ?? '') ?></td><td><?= h($r[4] ?? '') ?></td><td><?= h($r[5] ?? '') ?></td><td><?= h($r[6] ?? '') ?></td><td><?= h($r[7] ?? '') ?></td>
<td><?php if (trim((string)($r[7] ?? '')) === 'در انتظار بررسی'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="type" value="leave"><input type="hidden" name="index" value="<?= $i ?>"><button class="approve" name="decision" value="تأیید شد">تأیید</button> <button class="reject" name="decision" value="رد شد">رد</button></form>
<?php else: ?>—<?php endif; ?>
<?php if (trim((string)($r[7] ?? '')) === 'تأیید شد'): ?>
<details><summary>ویرایش تاریخ</summary>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="action" value="edit_leave">
<input type="hidden" name="index" value="<?= $i ?>">
<label>شروع <input type="date" name="start_date" value="<?= h($r[3] ?? '') ?>" required></label>
<label>پایان <input type="date" name="end_date" value="<?= h($r[4] ?? '') ?>" required></label>
<button type="submit">ذخیره تاریخ</button>
</form></details>
<form method="post" onsubmit="return confirm('مرخصی لغو شود؟')">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="action" value="cancel_leave">
<input type="hidden" name="index" value="<?= $i ?>">
<button class="reject" type="submit">لغو مرخصی</button>
</form>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php if (!$leaveRequests): ?><tr><td colspan="8">درخواستی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>
</main>
</body>
</html>
