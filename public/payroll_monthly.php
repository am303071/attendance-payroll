<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/GoogleSheets.php';

requireAdmin();

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$calendar = IntlCalendar::createInstance(
    new DateTimeZone('Asia/Tehran'),
    'fa_IR@calendar=persian'
);
if (!$calendar) {
    throw new RuntimeException('تقویم شمسی در PHP در دسترس نیست.');
}
$month = (string)($_GET['month'] ?? sprintf(
    '%04d-%02d',
    $calendar->get(IntlCalendar::FIELD_YEAR),
    $calendar->get(IntlCalendar::FIELD_MONTH) + 1
));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = sprintf(
        '%04d-%02d',
        $calendar->get(IntlCalendar::FIELD_YEAR),
        $calendar->get(IntlCalendar::FIELD_MONTH) + 1
    );
}

[$jalaliYear, $jalaliMonth] = array_map('intval', explode('-', $month));
$calendar->clear();
$calendar->setDateTime($jalaliYear, $jalaliMonth - 1, 1, 0, 0, 0);
$startMillis = $calendar->getTime();
if ($startMillis === false) {
    throw new RuntimeException('ماه شمسی انتخاب‌شده معتبر نیست.');
}
$tehran = new DateTimeZone('Asia/Tehran');
$startDate = (new DateTimeImmutable('@' . (int)($startMillis / 1000)))
    ->setTimezone($tehran)->format('Y-m-d');

$calendar->add(IntlCalendar::FIELD_MONTH, 1);
$nextMillis = $calendar->getTime();
$nextMonthDate = (new DateTimeImmutable('@' . (int)($nextMillis / 1000)))
    ->setTimezone($tehran)->format('Y-m-d');
$endDate = (new DateTimeImmutable($nextMonthDate))
    ->modify('-1 day')->format('Y-m-d');

$rates = [
    'PM0002' => ['base' => 25000000, 'overtime' => 120000, 'underwork' => 130000],
    'PM0003' => ['base' => 22897000, 'overtime' => 106000, 'underwork' => 107000],
    'PM0004' => ['base' => 22880000, 'overtime' => 103000, 'underwork' => 104000],
    'PM0005' => ['base' => 15000000, 'overtime' => 94000,  'underwork' => 95000],
    'PM0006' => ['base' => 22800000, 'overtime' => 103000, 'underwork' => 104000],
];

$rows = [];
$error = '';

try {
    $config = require __DIR__ . '/../config/sheets.php';
    $client = new GoogleSheets(
        getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
        $config['spreadsheet_id']
    );

    $personnel = $client->getValues("'پرسنل'!A2:Q")['values'] ?? [];
    $attendance = $client->getValues("'کارکرد روزانه'!A2:T")['values'] ?? [];

    $totals = [];
    foreach ($attendance as $record) {
        $date = trim((string)($record[1] ?? ''));
        $code = trim((string)($record[2] ?? ''));

        if ($date < $startDate || $date >= $nextMonthDate || $code === '') {
            continue;
        }

        if (!isset($totals[$code])) {
            $totals[$code] = ['overtime' => 0, 'underwork' => 0];
        }

        $totals[$code]['overtime'] += max(0, (int)($record[12] ?? 0));

        $net = (int)($record[8] ?? 0);
        $required = (int)($record[9] ?? 0);
        if ($required > 0) {
            $totals[$code]['underwork'] += max(0, $required - $net);
        }
    }

    foreach ($personnel as $person) {
        $code = trim((string)($person[0] ?? ''));

        if ($code === '' || $code === 'PM0007'
            || trim((string)($person[9] ?? '')) !== 'فعال') {
            continue;
        }

        $name = trim(
            (string)($person[1] ?? '') . ' ' . (string)($person[2] ?? '')
        );

        if ($code === 'PM0001') {
            $base = 40000000;
            $overtimeRate = 0;
            $underworkRate = 0;
        } else {
            $baseRial = (float)str_replace(',', '', (string)($person[8] ?? '0'));
            $base = (int)round($baseRial / 10);
            $overtimeRate = $rates[$code]['overtime'] ?? 0;
            $underworkRate = $rates[$code]['underwork'] ?? 0;
            if (isset($rates[$code]) && $base <= 0) {
                $base = $rates[$code]['base'];
            }
        }

        $minutesOver = $totals[$code]['overtime'] ?? 0;
        $minutesUnder = $totals[$code]['underwork'] ?? 0;
        $overAmount = (int)round($minutesOver * $overtimeRate / 60);
        $underAmount = (int)round($minutesUnder * $underworkRate / 60);

        $rows[] = [
            'code' => $code,
            'name' => $name !== '' ? $name : '—',
            'base' => $base,
            'overtime' => $minutesOver,
            'over_amount' => $overAmount,
            'underwork' => $minutesUnder,
            'under_amount' => $underAmount,
            'total' => $base + $overAmount - $underAmount,
        ];
    }

    usort($rows, fn($a, $b) => strcmp($a['code'], $b['code']));
} catch (Throwable $e) {
    $error = 'دریافت اطلاعات گزارش ناموفق بود. اتصال گوگل‌شیت را بررسی کنید.';
}

function money(int $amount): string
{
    return number_format($amount) . ' تومان';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>گزارش ماهانه حقوق</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f7fb;color:#182230;margin:0;padding:20px}
main{max-width:1200px;margin:auto;background:#fff;padding:20px;border-radius:12px}
form{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:20px}
input,button{padding:9px;border:1px solid #d8deea;border-radius:7px;font:inherit}
button{background:#2457d6;color:#fff;cursor:pointer}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;white-space:nowrap}
th,td{padding:10px;border-bottom:1px solid #e6eaf1;text-align:right;font-size:13px}
th{background:#f2f5fa}.error{color:#b42318}
.note{font-size:12px;color:#667085;line-height:2}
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
<h2>گزارش ماهانه حقوق و دستمزد</h2>\n<p>بازه گزارش: <?= h($startDate) ?> تا <?= h($endDate) ?> (ماه شمسی <?= h($month) ?>)</p>
<form method="get">
<label for="month">ماه گزارش:</label>
<input id="month" name="month" type="text" inputmode="numeric" pattern="[0-9]{4}-(0[1-9]|1[0-2])" placeholder="1405-07" value="<?= h($month) ?>" required>
<button type="submit">نمایش گزارش</button>
<a href="index.php">بازگشت به داشبورد</a>
</form>

<?php if ($error !== ''): ?>
<p class="error"><?= h($error) ?></p>
<?php else: ?>
<div class="table-wrap">
<table>
<thead>
<tr>
<th>کد پرسنلی</th><th>نام</th><th>حقوق پایه</th>
<th>اضافه‌کاری (دقیقه)</th><th>مبلغ اضافه‌کاری</th>
<th>کسری کار (دقیقه)</th><th>مبلغ کسری</th><th>خالص قابل پرداخت</th>
</tr>
</thead>
<tbody>
<?php if (!$rows): ?>
<tr><td colspan="8">برای این ماه پرسنل فعال یا اطلاعاتی یافت نشد.</td></tr>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
<tr>
<td><?= h($r['code']) ?></td>
<td><?= h($r['name']) ?></td>
<td><?= h(money($r['base'])) ?></td>
<td><?= number_format($r['overtime']) ?></td>
<td><?= h(money($r['over_amount'])) ?></td>
<td><?= number_format($r['underwork']) ?></td>
<td><?= h(money($r['under_amount'])) ?></td>
<td><strong><?= h(money($r['total'])) ?></strong></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<p class="note">
گزارش فقط نمایشی است و در شیت تغییری ایجاد نمی‌کند.
مبالغ اضافه‌کاری و کسری بر اساس نرخ‌های تعریف‌شده در کد محاسبه می‌شوند؛
پاداش و جریمه در این گزارش لحاظ نشده‌اند.
</p>
<?php endif; ?>
</main>
</body>
</html>
