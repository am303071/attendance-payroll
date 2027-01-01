<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
requireAdmin();
require_once __DIR__ . '/../app/GoogleSheets.php';

$config = require __DIR__ . '/../config/sheets.php';
$client = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

if (empty($_SESSION['shifts_csrf'])) {
    $_SESSION['shifts_csrf'] = bin2hex(random_bytes(32));
}

function h(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$error = '';
$success = '';
$staff = [];
$shifts = [];

try {
    $peopleResult = $client->getValues("'پرسنل'!A2:R");
    foreach (($peopleResult['values'] ?? []) as $p) {
        if (trim((string)($p[0] ?? '')) !== ''
            && trim((string)($p[9] ?? '')) === 'فعال' && trim((string)($p[7] ?? '')) === 'نیروی دائم فروشگاه' && (trim((string)($p[17] ?? '')) === '' || str_replace('/', '-', trim((string)$p[17])) > date('Y-m-d'))) {
            $staff[] = [
                'code' => trim((string)($p[0] ?? '')),
                'name' => trim((string)($p[1] ?? '') . ' ' . (string)($p[2] ?? '')),
            ];
        }
    }

    $shiftResult = $client->getValues("'برنامه شیفت ها'!A2:R");
    $shifts = $shiftResult['values'] ?? [];
} catch (Throwable $e) {
    $error = 'خواندن اطلاعات از گوگل‌شیت ناموفق بود. اتصال را بررسی کنید.';
}

$editId = trim((string)($_GET['edit'] ?? ''));
$editShift = null;
if ($editId !== '') {
    foreach ($shifts as $s) {
        if (trim((string)($s[0] ?? '')) === $editId) {
            $editShift = $s;
            break;
        }
    }
    if ($editShift === null) {
        $error = 'شیفت موردنظر پیدا نشد.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(
        (string)$_SESSION['shifts_csrf'],
        (string)($_POST['csrf'] ?? '')
    )) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.';
    } else {
        $date = trim((string)($_POST['shift_date'] ?? ''));
        $code = trim((string)($_POST['personnel_code'] ?? ''));
        $start = trim((string)($_POST['start_time'] ?? ''));
        $end = trim((string)($_POST['end_time'] ?? ''));
        $break = trim((string)($_POST['break_minutes'] ?? '0'));
        $notes = trim((string)($_POST['notes'] ?? ''));

        $digits = [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
            '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
            '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
        ];
        $date = strtr($date, $digits);
        $break = strtr($break, $digits);

        $validDate = false;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $validDate = $d && $d->format('Y-m-d') === $date;
        } elseif (preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $date, $m)
            && (int)$m[1] < 1700) {
            if (class_exists('IntlDateFormatter')) {
                $fmt = new IntlDateFormatter(
                    'en_US@calendar=persian',
                    IntlDateFormatter::FULL,
                    IntlDateFormatter::NONE,
                    'UTC',
                    IntlDateFormatter::TRADITIONAL,
                    'yyyy/MM/dd'
                );
                $parsed = $fmt->parse($date);
                if ($parsed !== false) {
                    $date = gmdate('Y-m-d', (int)$parsed);
                    $validDate = true;
                }
            }
        }

        $staffCodes = array_column($staff, 'code');
        $validTime = static fn(string $t): bool =>
            (bool)preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $t);

        if (!$validDate) {
            $error = 'تاریخ معتبر نیست. تاریخ را به‌صورت میلادی YYYY-MM-DD یا شمسی YYYY/MM/DD وارد کنید.';
        } elseif (!in_array($code, $staffCodes, true)) {
            $error = 'یک پرسنل فعال انتخاب کنید.';
        } elseif (!$validTime($start) || !$validTime($end)) {
            $error = 'ساعت شروع و پایان را به شکل ساعت:دقیقه وارد کنید.';
        } elseif ($start === $end) {
            $error = 'ساعت شروع و پایان نمی‌توانند یکسان باشند.';
        } elseif (!ctype_digit($break) || (int)$break > 720) {
            $error = 'مدت استراحت باید عددی بین صفر تا ۷۲۰ دقیقه باشد.';
        } else {
            $duplicate = false;
            foreach ($shifts as $s) {
                if (trim((string)($s[0] ?? '')) !== $editId
                    && trim((string)($s[1] ?? '')) === $date
                    && trim((string)($s[2] ?? '')) === $code
                    && trim((string)($s[7] ?? '')) !== 'لغو شده') {
                    $duplicate = true;
                    break;
                }
            }

            if ($duplicate) {
                $error = 'برای این پرسنل در این تاریخ قبلاً برنامه شیفت ثبت شده است.';
            } else {
                try {
                    $now = date('Y-m-d H:i:s');
                    $username = (string)($_SESSION['admin_username'] ?? 'مدیر');

                    if ($editId !== '') {
                        $rowIndex = null;
                        foreach ($shifts as $i => $existing) {
                            if (trim((string)($existing[0] ?? '')) === $editId) {
                                $rowIndex = $i + 2;
                                $original = $existing;
                                break;
                            }
                        }
                        if ($rowIndex === null) {
                            throw new RuntimeException('شیفت برای ویرایش پیدا نشد.');
                        }
                        $original[1] = $date;
                        $original[2] = $code;
                        $original[4] = $start;
                        $original[5] = $end;
                        $original[6] = (int)$break;
                        $original[7] = 'برنامه‌ریزی‌شده';
                        $original[14] = $now;
                        $original[15] = $username;
                        $original[17] = $notes;
                        $client->updateValues("'برنامه شیفت ها'!A{$rowIndex}:R{$rowIndex}", [$original]);
                    } else {
                        $id = 'SH-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                        $client->appendValues("'برنامه شیفت ها'!A:R", [[
                            $id, $date, $code, '', $start, $end, (int)$break,
                            'برنامه‌ریزی‌شده', '', '', '', '', $now, $username,
                            $now, $username, '', $notes
                        ]]);
                    }
                    header('Location: shifts.php?saved=1');
                    exit;
                } catch (Throwable $e) {
                    $error = 'ذخیره شیفت ناموفق بود. اتصال گوگل‌شیت را بررسی کنید.';
                }
            }
        }
    }
}

if (isset($_GET['saved'])) {
    $success = 'برنامه شیفت با موفقیت ثبت شد.';
    try {
        $shiftResult = $client->getValues("'برنامه شیفت ها'!A2:R");
        $shifts = $shiftResult['values'] ?? [];
    } catch (Throwable $e) {
        // پیام موفقیت ذخیره حفظ شود.
    }
}

$names = [];
foreach ($staff as $p) {
    $names[$p['code']] = $p['name'];
}
$shifts = array_reverse($shifts);
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>برنامه شیفت‌ها</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f6fb;color:#172033;font-family:Tahoma,Arial,sans-serif}
main{max-width:1100px;margin:28px auto;padding:0 16px}.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
h1{font-size:24px}.panel{background:#fff;border:1px solid #e5e9f2;border-radius:16px;padding:22px;margin:18px 0;box-shadow:0 4px 18px #1a2b4a08}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px}
label{display:block;font-size:13px;margin-bottom:7px;color:#475467}input,select,textarea{width:100%;padding:12px;border:1px solid #ccd3df;border-radius:9px;font:inherit;background:white}
textarea{min-height:75px}.button{display:inline-block;border:0;border-radius:9px;background:#2457d6;color:white;padding:12px 18px;text-decoration:none;font:inherit;cursor:pointer}
.back{background:#e9eefb;color:#234}.msg{padding:12px 14px;border-radius:9px;margin:12px 0}.err{background:#fff0f0;color:#a11}.ok{background:#eaf8ef;color:#176b35}
.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:700px}th,td{padding:12px;border-bottom:1px solid #edf0f5;text-align:right;font-size:13px}th{background:#f7f8fc}
small{color:#667085}.empty{padding:20px;text-align:center;color:#667085}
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
<?php require_once __DIR__ . "/includes/sidebar.php"; ?>

<main style="padding-top:65px;">
<div class="top">
  <div><h1>برنامه شیفت‌ها</h1><small>ثبت ساعت شروع و پایان برنامه‌ریزی‌شده پرسنل</small></div>
  <a class="button back" href="index.php">بازگشت به داشبورد</a>
</div>

<?php if ($error !== ''): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="msg ok"><?= h($success) ?></div><?php endif; ?>

<section class="panel">
<h2><?= $editShift !== null ? 'ویرایش برنامه شیفت' : 'ثبت برنامه جدید' ?></h2>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['shifts_csrf']) ?>">
<input type="hidden" name="edit_id" value="<?= h($editShift[0] ?? '') ?>">
<div class="grid">
<div><label for="personnel_code">پرسنل فعال</label>
<select name="personnel_code" id="personnel_code" required>
<option value="">انتخاب پرسنل</option>
<?php foreach ($staff as $p): ?>
<option value="<?= h($p['code']) ?>" <?= ((string)($_POST['personnel_code'] ?? ($editShift[2] ?? '')) === $p['code']) ? 'selected' : '' ?>><?= h($p['name'] . ' — ' . $p['code']) ?></option>
<?php endforeach; ?>
</select></div>
<div><label for="shift_date">تاریخ شیفت</label><input id="shift_date" name="shift_date" type="date" required value="<?= h($_POST['shift_date'] ?? ($editShift[1] ?? '')) ?>"></div>
<div><label for="start_time">ساعت شروع</label><input id="start_time" name="start_time" type="time" required value="<?= h($_POST['start_time'] ?? ($editShift[4] ?? '')) ?>"></div>
<div><label for="end_time">ساعت پایان</label><input id="end_time" name="end_time" type="time" required value="<?= h($_POST['end_time'] ?? ($editShift[5] ?? '')) ?>"></div>
<div><label for="break_minutes">استراحت (دقیقه)</label><input id="break_minutes" name="break_minutes" type="number" min="0" max="720" value="<?= h($_POST['break_minutes'] ?? ($editShift[6] ?? '0')) ?>" required></div>
<div><label for="notes">توضیحات</label><textarea id="notes" name="notes"><?= h($_POST['notes'] ?? ($editShift[17] ?? '')) ?></textarea></div>
</div>
<p><button class="button" type="submit"><?= $editShift !== null ? 'ذخیره ویرایش' : 'ثبت برنامه شیفت' ?></button>
<?php if ($editShift !== null): ?> <a class="button back" href="shifts.php">لغو ویرایش</a><?php endif; ?></p>
</form>
</section>

<section class="panel">
<h2>برنامه‌های ثبت‌شده</h2>
<form method="get" class="grid" style="margin-bottom:18px">
<div><label for="search">جستجو</label><input id="search" name="search" value="<?= h($_GET['search'] ?? '') ?>" placeholder="نام، کد یا توضیحات"></div>
<div><label for="date_from">از تاریخ</label><input id="date_from" type="date" name="date_from" value="<?= h($_GET['date_from'] ?? '') ?>"></div>
<div><label for="date_to">تا تاریخ</label><input id="date_to" type="date" name="date_to" value="<?= h($_GET['date_to'] ?? '') ?>"></div>
<div style="align-self:end"><button class="button" type="submit">اعمال فیلتر</button> <a class="button back" href="shifts.php">پاک‌کردن</a></div>
</form>
<?php
$search = trim((string)($_GET['search'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));
$filteredShifts = array_values(array_filter($shifts, static function ($s) use ($search, $dateFrom, $dateTo, $names) {
    $date = trim((string)($s[1] ?? ''));
    if ($dateFrom !== '' && $date < $dateFrom) return false;
    if ($dateTo !== '' && $date > $dateTo) return false;
    $text = implode(' ', [
        (string)($s[2] ?? ''),
        (string)($names[(string)($s[2] ?? '')] ?? ''),
        (string)($s[17] ?? ''),
        (string)($s[7] ?? ''),
    ]);
    return $search === '' || mb_stripos($text, $search) !== false;
}));
?>
<?php if (!$filteredShifts): ?>
<div class="empty">برنامه‌ای مطابق فیلتر پیدا نشد.</div>
<?php else: ?>
<div class="table-wrap"><table>
<thead><tr><th>تاریخ</th><th>پرسنل</th><th>شروع</th><th>پایان</th><th>استراحت</th><th>وضعیت</th><th>توضیحات</th><th>عملیات</th></tr></thead>
<tbody>
<?php foreach ($filteredShifts as $s): ?>
<tr>
<td><?= h($s[1] ?? '') ?></td>
<td><?= h(($names[(string)($s[2] ?? '')] ?? 'پرسنل نامشخص') . ' (' . (string)($s[2] ?? '') . ')') ?></td>
<td><?= h($s[4] ?? '') ?></td>
<td><?= h($s[5] ?? '') ?></td>
<td><?= h($s[6] ?? '0') ?></td>
<td><?= h($s[7] ?? '') ?></td>
<td><?= h($s[17] ?? '') ?></td>
<td><a class="button back" href="shifts.php?edit=<?= rawurlencode((string)($s[0] ?? '')) ?>">ویرایش</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
</main>
</body>
</html>
