<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
requireAdmin();

require_once __DIR__ . '/../app/GoogleSheets.php';
require_once __DIR__ . '/../app/AttendanceCalculator.php';

$config = require __DIR__ . '/../config/sheets.php';
$client = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$staff = [];
$dailyRecords = [];
$shifts = [];
$leaveRequests = [];
$error = '';
$success = '';

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $success = 'ساعت ورود و خروج با موفقیت ذخیره شد.';
}

if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}

try {
    $peopleResult = $client->getValues("'پرسنل'!A2:R");
    foreach (($peopleResult['values'] ?? []) as $p) {
        if (
            trim((string)($p[0] ?? '')) !== ''
            && trim((string)($p[9] ?? '')) === 'فعال' && trim((string)($p[7] ?? '')) === 'نیروی دائم فروشگاه'
        ) {
            $staff[] = [
                'code' => trim((string)$p[0]),
                'name' => trim((string)($p[1] ?? '') . ' ' . (string)($p[2] ?? '')),
                'end_date' => str_replace('/', '-', trim((string)($p[17] ?? ''))),
            ];
        }
    }

    $dailyResult = $client->getValues("'کارکرد روزانه'!A2:T");
    $dailyRecords = $dailyResult['values'] ?? [];

    $shiftResult = $client->getValues("'برنامه شیفت ها'!A2:R");
    $shifts = $shiftResult['values'] ?? [];
    $leaveResult = $client->getValues("'درخواست مرخصی'!A2:J");
    $leaveRequests = $leaveResult['values'] ?? [];

$isApprovedLeave = static function (string $code, string $date) use (&$leaveRequests): bool {
    $normalizeDate = static fn($value) => str_replace('/', '-', trim((string)$value));

    foreach ($leaveRequests as $r) {
        if (
            trim((string)($r[2] ?? '')) === $code
            && trim((string)($r[7] ?? '')) === 'تأیید شد'
            && $date >= $normalizeDate($r[3] ?? '')
            && $date <= $normalizeDate($r[4] ?? '')
        ) {
            return true;
        }
    }
    return false;
};
} catch (Throwable $e) {
    $error = 'خواندن اطلاعات گوگل‌شیت ناموفق بود. اتصال را بررسی کنید.';
}


$postData = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(
        (string)($_SESSION['attendance_csrf'] ?? ''),
        (string)($_POST['csrf'] ?? '')
    )) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.';
    } else {
        $postDate = trim((string)($_POST['work_date'] ?? ''));
        $postCode = trim((string)($_POST['personnel_code'] ?? ''));
        $postEntry = trim((string)($_POST['entry_time'] ?? ''));
        $postExit = trim((string)($_POST['exit_time'] ?? ''));
        $postBreak = trim((string)($_POST['break_used'] ?? '20'));
        $postStatus = trim((string)($_POST['attendance_status'] ?? 'حاضر'));

        $validDate = false;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $postDate)) {
            $dateObject = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $postDate,
                new DateTimeZone('Asia/Tehran')
            );
            $validDate = $dateObject !== false
                && $dateObject->format('Y-m-d') === $postDate
                ;
        }

        $activeCodes = array_column($staff, 'code');
        $validEntry = $postEntry === '' || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $postEntry);
        $validExit = $postExit === '' || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $postExit);

        if (!$validDate || !in_array($postCode, $activeCodes, true)
            || !$validEntry || !$validExit
            || !preg_match('/^\d{1,2}$/', $postBreak)
            || (int)$postBreak < 0 || (int)$postBreak > 20
            || !in_array($postStatus, ['حاضر', 'آف', 'مرخصی'], true)
            || ($postStatus === 'حاضر' && $postEntry === '' && $postExit === '')) {
            $error = 'تاریخ، پرسنل یا ساعت ورود و خروج معتبر نیست. حداقل یکی از ساعت‌ها را وارد کنید.';
        } else {
            $matchedShiftExists = false;
            foreach ($shifts as $shiftRow) {
                if (
                    trim((string)($shiftRow[1] ?? '')) === $postDate
                    && trim((string)($shiftRow[2] ?? '')) === $postCode
                    && trim((string)($shiftRow[7] ?? '')) !== 'لغو شده'
                ) {
                    $matchedShiftExists = true;
                    break;
                }
            }

            if ($isApprovedLeave($postCode, $postDate)) {
                $error = 'برای این تاریخ مرخصی تأیید شده است و ثبت حضور مجاز نیست.';
            } elseif (!$matchedShiftExists) {
                $error = 'برای این تاریخ شیفت کاری معتبر ثبت نشده است؛ ابتدا برنامه شیفت را اصلاح کنید.';
            } elseif ($postStatus !== 'حاضر') {
                $error = 'ثبت آف یا مرخصی از این فرم مجاز نیست.';
            } else {
                $postData = [
                    'date' => $postDate,
                    'code' => $postCode,
                    'entry' => $postEntry,
                    'exit' => $postExit,
                    'break_used' => (int)$postBreak,
                    'status' => 'حاضر',
                ];
            }
        }
    }
}

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))
    ->format('Y-m-d');

$selectedDate = trim((string)(
    $_GET['date'] ?? (
        $_SERVER['REQUEST_METHOD'] === 'POST'
            ? ($_POST['work_date'] ?? $today)
            : $today
    )
));
$selectedCode = trim((string)($_GET['personnel'] ?? ''));

if (preg_match('/^\d{4}\/\d{2}\/\d{2}$/', $selectedDate)) {
    $persianParser = new IntlDateFormatter(
        'en_US@calendar=persian',
        IntlDateFormatter::NONE,
        IntlDateFormatter::NONE,
        'UTC',
        IntlDateFormatter::TRADITIONAL,
        'yyyy/MM/dd'
    );
    $parsedTimestamp = $persianParser->parse($selectedDate);
    if ($parsedTimestamp !== false) {
        $selectedDate = gmdate('Y-m-d', (int)$parsedTimestamp);
    }
}

if (
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)
) {
    $selectedDate = '2026-09-23';
}

$staff = array_values(array_filter($staff, static function ($person) use ($selectedDate) {
    $endDate = $person['end_date'] ?? '';
    return $endDate === '' || $endDate > $selectedDate;
}));


$shiftByPerson = [];
foreach ($shifts as $shift) {
    $shiftDate = trim((string)($shift[1] ?? ''));
    $shiftCode = trim((string)($shift[2] ?? ''));
    $shiftStatus = trim((string)($shift[7] ?? ''));

    if ($shiftDate === $selectedDate
        && $shiftCode !== ''
        && $shiftStatus !== 'لغو شده') {
        $shiftByPerson[$shiftCode] = [
            'id' => (string)($shift[0] ?? ''),
            'start' => (string)($shift[4] ?? ''),
            'end' => (string)($shift[5] ?? ''),
            'break' => (string)($shift[6] ?? '0'),
            'status' => $shiftStatus,
        ];
    }
}

$dailyByPerson = [];
foreach ($dailyRecords as $i => $row) {
    $rowDate = trim((string)($row[1] ?? ''));
    $rowCode = trim((string)($row[2] ?? ''));

    if ($rowDate === $selectedDate && $rowCode !== '') {
        $dailyByPerson[$rowCode] = [
            'row_number' => $i + 2,
            'id' => (string)($row[0] ?? ''),
            'entry' => (string)($row[4] ?? ''),
            'exit' => (string)($row[5] ?? ''),
            'break' => (string)($row[7] ?? '20'),
            'break' => (string)($row[7] ?? '20'),
            'status' => (string)($row[13] ?? ''),
        ];
    }
}

if ($postData !== null) {
    try {
        $matchedShift = null;

        foreach ($shifts as $shiftRow) {
            if (
                trim((string)($shiftRow[1] ?? '')) === $postData['date']
                && trim((string)($shiftRow[2] ?? '')) === $postData['code']
                && trim((string)($shiftRow[7] ?? '')) !== 'لغو شده'
            ) {
                $matchedShift = $shiftRow;
                break;
            }
        }

        $shiftForCalculation = null;

        if ($matchedShift !== null) {
            $shiftForCalculation = [
                'start' => (string)($matchedShift[4] ?? ''),
                'end' => (string)($matchedShift[5] ?? ''),
                'break' => (int)($matchedShift[6] ?? 0),
            ];
        }

        $calculation = AttendanceCalculator::calculate([
            'entry' => $postData['entry'],
            'exit' => $postData['exit'],
            'break_used' => $postData['break_used'],
            'shift' => $shiftForCalculation,
        ]);

        $calculatedValues = [
            $postData['entry'],
            $postData['exit'],
            $calculation['presence_minutes'],
            $calculation['break_minutes'],
            $calculation['net_work_minutes'],
            $calculation['required_minutes'],
            $calculation['late_minutes'],
            $calculation['early_leave_minutes'],
            $calculation['overtime_minutes'],
        ];

        $matchingRows = [];

        foreach ($dailyRecords as $i => $row) {
            if (
                trim((string)($row[1] ?? '')) === $postData['date']
                && trim((string)($row[2] ?? '')) === $postData['code']
            ) {
                $matchingRows[] = $i + 2;
            }
        }

        if (count($matchingRows) > 1) {
            throw new RuntimeException(
                'برای این پرسنل در این تاریخ چند رکورد وجود دارد؛ برای جلوگیری از بازنویسی اشتباه، ذخیره انجام نشد.'
            );
        }

        $existingRowNumber = $matchingRows[0] ?? null;

        if ($existingRowNumber !== null) {
            $client->updateValues(
                "'کارکرد روزانه'!E{$existingRowNumber}:O{$existingRowNumber}",
                [array_merge($calculatedValues, [$postData['status'], in_array($postData['status'], ['آف', 'مرخصی'], true) ? $postData['status'] : ''])]
            );
        } else {
            $recordId = 'AT-' .
                (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))
                ->format('YmdHis') . '-' .
                strtoupper(bin2hex(random_bytes(3)));

            $shiftId = (string)($matchedShift[0] ?? '');

            $newRow = array_merge(
                [
                    $recordId,
                    $postData['date'],
                    $postData['code'],
                    $shiftId,
                ],
                $calculatedValues
            );

            $newRow = array_merge($newRow, [$postData['status'], in_array($postData['status'], ['آف', 'مرخصی'], true) ? $postData['status'] : '']);
            $client->appendValues("'کارکرد روزانه'!A:O", [$newRow]);
        }

        header(
            'Location: attendance.php?date=' .
            rawurlencode($postData['date']) . '&saved=1'
        );
        exit;
    } catch (Throwable $e) {
        $message = $e->getMessage();
        $error = str_contains($message, 'چند رکورد وجود دارد')
            ? $message
            : 'ذخیره ورود و خروج یا محاسبات ناموفق بود. اتصال گوگل‌شیت را بررسی کنید.';
    }
}

$selectedPerson = null;
foreach ($staff as $person) {
    if ($person['code'] === $selectedCode) {
        $selectedPerson = $person;
        break;
    }
}

$record = null;
foreach ($dailyRecords as $i => $row) {
    if (
        trim((string)($row[1] ?? '')) === $selectedDate
        && trim((string)($row[2] ?? '')) === $selectedCode
    ) {
        $record = [
            'row_number' => $i + 2,
            'id' => (string)($row[0] ?? ''),
            'entry' => (string)($row[4] ?? ''),
            'exit' => (string)($row[5] ?? ''),
            'break' => (string)($row[7] ?? '20'),
            'break' => (string)($row[7] ?? '20'),
            'status' => (string)($row[13] ?? ''),
        ];
        break;
    }
}

$jalaliDate = '';
if (class_exists('IntlDateFormatter')) {
    $formatter = new IntlDateFormatter(
        'en_US@calendar=persian',
        IntlDateFormatter::NONE,
        IntlDateFormatter::NONE,
        'Asia/Tehran',
        IntlDateFormatter::TRADITIONAL,
        'yyyy/MM/dd'
    );
    $timestamp = strtotime($selectedDate . ' 12:00:00 UTC');
    if ($timestamp !== false) {
        $jalaliDate = (string)$formatter->format($timestamp);
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ثبت حضور و غیاب</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f6fb;color:#172033;font-family:Tahoma,Arial,sans-serif}
main{max-width:900px;margin:28px auto;padding:0 16px}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.panel{background:#fff;border:1px solid #e5e9f2;border-radius:16px;padding:22px;margin:18px 0}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}
label{display:block;font-size:13px;margin-bottom:7px;color:#475467}
input,select{width:100%;padding:12px;border:1px solid #ccd3df;border-radius:9px;font:inherit;background:#fff}
.button{display:inline-block;border:0;border-radius:9px;background:#2457d6;color:white;padding:12px 18px;text-decoration:none;font:inherit;cursor:pointer}
.back{background:#e9eefb;color:#234}
.msg{padding:12px 14px;border-radius:9px;margin:12px 0}
.err{background:#fff0f0;color:#a11}
.status{padding:16px;border-radius:10px;background:#f7f8fc;margin-top:16px}
.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:650px}th,td{padding:12px;border-bottom:1px solid #edf0f5;text-align:right;font-size:13px}th{background:#f7f8fc}
small{color:#667085}
.attendance-form{min-width:130px;display:grid;gap:7px}
.attendance-form input{padding:8px;font-size:13px}
.attendance-form .button{padding:9px;font-size:13px}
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
<div class="top">
    <div>
        <h1>ثبت حضور و غیاب</h1>
        <small>ثبت ورود و خروج واقعی پرسنل</small>
    </div>
    <a class="button back" href="index.php">بازگشت به داشبورد</a>
</div>

<?php if ($error !== ''): ?>
<div class="msg err"><?= h($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
<div class="msg"><?= h($success) ?></div>
<?php endif; ?>

<section class="panel">
    <h2>انتخاب پرسنل و تاریخ</h2>
    <form method="get">
        <div class="grid">
            <div>
                <label for="personnel">فیلتر پرسنل (اختیاری)</label>
                <select name="personnel" id="personnel">
                    <option value="">انتخاب پرسنل</option>
                    <?php foreach ($staff as $person): ?>
                    <option value="<?= h($person['code']) ?>"
                        <?= $selectedCode === $person['code'] ? 'selected' : '' ?>>
                        <?= h($person['name'] . ' — ' . $person['code']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="date_display">تاریخ کارکرد (شمسی)</label>
                <input id="date_display" type="text" inputmode="numeric"
                    placeholder="14050724"
                    value="<?= h($jalaliDate) ?>"
                    pattern="\d{8}" required>
                <input id="date" name="date" type="hidden" value="<?= h($selectedDate) ?>">
            </div>
        </div>
        <p><button class="button" type="submit">نمایش وضعیت</button></p>
    </form>
</section>

<section class="panel">
    <h2>وضعیت حضور همه پرسنل</h2>
    <p>تاریخ انتخاب‌شده: <strong><?= h($jalaliDate) ?></strong></p>
    <div class="table-wrap">
    <table>
        <thead>
        <tr>
            <th>پرسنل</th>
            <th>برنامه شیفت</th>
            <th>ورود واقعی</th>
            <th>خروج واقعی</th>
            <th>وضعیت</th>
            <th>ثبت / ویرایش</th>
        </tr>
        </thead>
        <tbody>
        <?php
            $visibleStaff = array_values(array_filter(
                $staff,
                fn($person) =>
                    isset($shiftByPerson[$person['code']])
                    && !(
                        preg_replace('/\s+/u', ' ', trim($person['name'])) === 'علی کریم'
                        && (int)(new DateTimeImmutable($selectedDate))->format('w') === 4
                    )
                    && !$isApprovedLeave($person['code'], $selectedDate)
                    && ($selectedCode === '' || $person['code'] === $selectedCode)
            ));
        ?>
        <?php if (!$visibleStaff): ?>
            <tr><td colspan="6">پرسنلی با این مشخصات پیدا نشد.</td></tr>
        <?php else: ?>
            <?php foreach ($visibleStaff as $person): ?>
                <?php
                    $code = $person['code'];
                    $shift = $shiftByPerson[$code] ?? null;
                    $daily = $dailyByPerson[$code] ?? null;
                    $entry = trim((string)($daily['entry'] ?? ''));
                    $exit = trim((string)($daily['exit'] ?? ''));

                    if ($isApprovedLeave($code, $selectedDate)) {
                        $attendanceStatus = 'مرخصی تأیید شده';
                    } elseif ($daily !== null && $entry !== '' && $exit !== '') {
                        $attendanceStatus = 'ورود و خروج ثبت شده';
                    } elseif ($entry !== '') {
                        $attendanceStatus = 'ورود ثبت شده؛ خروج ثبت نشده';
                    } elseif ($daily !== null) {
                        $attendanceStatus = 'رکورد کارکرد موجود است';
                    } elseif ($shift !== null) {
                        $attendanceStatus = 'حضور ثبت نشده';
                    } else {
                        $attendanceStatus = 'برنامه شیفت ثبت نشده';
                    }
                ?>
                <tr>
                    <td>
                        <strong><?= h($person['name']) ?></strong><br>
                        <small><?= h($code) ?></small>
                    </td>
                    <td>
                        <?php if ($shift !== null): ?>
                            <?= h(($shift['start'] ?: '—') . ' تا ' . ($shift['end'] ?: '—')) ?>
                            <br><small><?= h($shift['status']) ?></small>
                        <?php else: ?>
                            ثبت نشده
                        <?php endif; ?>
                    </td>
                    <td><?= h($entry !== '' ? $entry : 'ثبت نشده') ?></td>
                    <td><?= h($exit !== '' ? $exit : 'ثبت نشده') ?></td>
                    <td><?= h($attendanceStatus) ?></td>
                    <td>
                        <?php if ($isApprovedLeave($code, $selectedDate)): ?>
                            مرخصی تأیید شده
                        <?php else: ?>
                        <form method="post" class="attendance-form">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['attendance_csrf']) ?>">
                            <input type="hidden" name="work_date" value="<?= h($selectedDate) ?>">
                            <input type="hidden" name="personnel_code" value="<?= h($code) ?>">
                            <input type="hidden" name="attendance_status" value="حاضر">
                            <label>وضعیت</label>
                            <span>حاضر</span>
                            <label>ورود</label>
                            <input type="time" name="entry_time" value="<?= h($entry) ?>">
                            <label>خروج</label>
                            <input type="time" name="exit_time" value="<?= h($exit) ?>">
                            <label>استراحت واقعی (دقیقه، حداکثر ۲۰)</label>
                            <input type="number" name="break_used" min="0" max="20" value="<?= h($daily['break'] ?? '20') ?>" required>
                            <button class="button" type="submit">ذخیره</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

</section>
</main>

<script>
(function () {
    const display = document.getElementById('date_display');
    const hidden = document.getElementById('date');
    if (!display || !hidden) return;

    display.addEventListener('input', function () {
        const raw = display.value.trim();
        const value = raw.replace(/\D/g, '');
        const match = value.match(/^(\d{4})(\d{2})(\d{2})$/);
        if (!match) {
            hidden.value = '';
            return;
        }
        const year = Number(match[1]);
        const month = Number(match[2]);
        const day = Number(match[3]);
        if (month < 1 || month > 12 || day < 1 || day > 31) {
            hidden.value = '';
            return;
        }
        hidden.value = match[1] + '/' + match[2] + '/' + match[3];
    });
})();
</script>
</body>
</html>
