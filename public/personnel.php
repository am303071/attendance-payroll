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

if (empty($_SESSION['personnel_csrf'])) {
    $_SESSION['personnel_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';
$personnel = [];
$editCode = trim((string)($_POST['edit_code'] ?? $_GET['edit'] ?? ''));
$requestedSheetRow = (int)($_POST['edit_row'] ?? $_GET['edit_row'] ?? 0);
$editRow = null;
$editSheetRow = null;
$offDayOptions = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

try {
    $rows = $client->getValues("'پرسنل'!A2:T");
    $personnel = $rows['values'] ?? [];
    foreach ($personnel as $i => $personRow) {
        if (
            ($requestedSheetRow >= 2 && $requestedSheetRow === $i + 2
                && ($editCode === '' || trim((string)($personRow[0] ?? '')) === $editCode))
            || ($requestedSheetRow < 2 && $editCode !== '' && trim((string)($personRow[0] ?? '')) === $editCode)
        ) {
            $editRow = $personRow;
            $editSheetRow = $i + 2;
            break;
        }
    }
} catch (Throwable $e) {
    error_log('Personnel list read failed: ' . $e->getMessage());
    $error = 'خواندن فهرست پرسنل ناموفق بود. اتصال Google Sheets را بررسی کنید.';
}
$weeklyDays = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
$weeklyShiftOptions = ['any', 'morning', 'evening', 'off'];
$storedConditions = (string)($editRow[18] ?? '');
$selectedWeeklyShifts = array_fill_keys($weeklyDays, 'any');

preg_match_all('/برنامه_هفتگی_([^=;؛\n]+)\s*=\s*(morning|evening|any|off)/u', $storedConditions, $matches, PREG_SET_ORDER);
foreach ($matches as $match) {
    $day = trim($match[1]);
    if (in_array($day, $weeklyDays, true)) {
        $selectedWeeklyShifts[$day] = $match[2];
    }
}

if (isset($_POST['weekly_shift']) && is_array($_POST['weekly_shift'])) {
    foreach ($weeklyDays as $day) {
        $choice = (string)($_POST['weekly_shift'][$day] ?? 'any');
        $selectedWeeklyShifts[$day] = in_array($choice, $weeklyShiftOptions, true) ? $choice : 'any';
    }
} elseif (preg_match('/روزهای_تعطیل\s*=\s*([^;؛\n]+)/u', $storedConditions, $legacy)) {
    foreach (preg_split('/[،,]+/u', $legacy[1]) ?: [] as $day) {
        $day = trim($day);
        if (in_array($day, $weeklyDays, true)) $selectedWeeklyShifts[$day] = 'off';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(
        (string)$_SESSION['personnel_csrf'],
        (string)($_POST['csrf'] ?? '')
    )) {
        $error = 'درخواست معتبر نیست. صفحه را تازه‌سازی و دوباره تلاش کنید.';
    } else {
        $personnelType = trim((string)($_POST['personnel_type'] ?? ($editRow[7] ?? '')));
        $first = trim((string)($_POST['first_name'] ?? ($editRow[1] ?? '')));
        $last = trim((string)($_POST['last_name'] ?? ($editRow[2] ?? '')));
        $phone = trim((string)($_POST['phone'] ?? ($editRow[3] ?? '')));
        $baleId = trim((string)($_POST['bale_id'] ?? ($editRow[4] ?? '')));

        $startDate = trim((string)($_POST['start_date'] ?? ($editRow[5] ?? '')));

        // تبدیل ارقام فارسی و عربی به انگلیسی
        $startDate = strtr($startDate, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
            '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
            '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
        ]);

        // اگر تاریخ شمسی ارسال شده باشد، آن را به میلادی تبدیل کن
        if (preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/', $startDate, $dateParts)
            && (int)$dateParts[1] < 1700) {
            if (class_exists('IntlDateFormatter')) {
                $jalaliParser = new IntlDateFormatter(
                    'en_US@calendar=persian',
                    IntlDateFormatter::NONE,
                    IntlDateFormatter::NONE,
                    'Asia/Tehran',
                    IntlDateFormatter::TRADITIONAL,
                    'yyyy/MM/dd'
                );
                $timestamp = $jalaliParser->parse(
                    sprintf('%04d/%02d/%02d', $dateParts[1], $dateParts[2], $dateParts[3])
                );
                if ($timestamp !== false) {
                    $startDate = gmdate('Y-m-d', $timestamp);
                }
            }
        }

        $salary = trim((string)($_POST['salary'] ?? '0'));
        $username = trim((string)($_POST['system_username'] ?? ($editRow[10] ?? '')));
        $notes = trim((string)($_POST['notes'] ?? ($editRow[16] ?? '')));
        $endDate = trim((string)($_POST['end_date'] ?? ($editRow[17] ?? '')));
            $shiftConditions = trim((string)($_POST['shift_conditions'] ?? ($editRow[18] ?? '')));
        $shiftConditions = preg_replace('/(?:^|[;؛\n])\s*(?:روزها|روزهای_تعطیل|جمعه|شیفت|برنامه_هفتگی_[^=;؛\n]+)\s*=\s*[^;؛\n]*/u', '', $shiftConditions);
        $shiftConditions = trim($shiftConditions, " ;؛\n");

        foreach ($weeklyDays as $day) {
            $choice = (string)($selectedWeeklyShifts[$day] ?? 'any');
            if (!in_array($choice, $weeklyShiftOptions, true)) $choice = 'any';
            $shiftConditions .= ($shiftConditions !== '' ? '؛ ' : '') . 'برنامه_هفتگی_' . $day . '=' . $choice;
        }

        $endDate = strtr($endDate, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        if ($endDate !== '' && preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/', $endDate, $endParts) && (int)$endParts[1] < 1700) {
            if (class_exists('IntlDateFormatter')) {
                $endParser = new IntlDateFormatter('en_US@calendar=persian', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'Asia/Tehran', IntlDateFormatter::TRADITIONAL, 'yyyy/MM/dd');
                $endTimestamp = $endParser->parse(sprintf('%04d/%02d/%02d', $endParts[1], $endParts[2], $endParts[3]));
                if ($endTimestamp !== false) $endDate = gmdate('Y-m-d', $endTimestamp);
            }
        }
        $active = isset($_POST['active']) ? 'فعال' : 'غیرفعال';
        $cashRegisterAuthorized = isset($_POST['cash_register_authorized']) ? 'بله' : 'خیر';

        if (!in_array($personnelType, ['آموزشی', 'نیروی دائم فروشگاه'], true)
            || $first === '' || $last === '' || $startDate === '') {
            $error = 'نوع پرسنل، نام، نام خانوادگی و تاریخ شروع الزامی است.';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $error = 'تاریخ شروع همکاری معتبر نیست.';
        } elseif (!ctype_digit($salary) || (float)$salary < 0) {
            $error = 'حقوق پایه را به‌صورت عدد صحیح و به ریال وارد کنید.';
        } else {
            try {
                $all = $client->getValues("'پرسنل'!A2:T");
                $rows = $all['values'] ?? [];
                $prefix = $personnelType === 'آموزشی' ? 'AM' : 'PM';
                $maxCode = 0;

                $normalizePhone = static function (string $value): string {
                    return preg_replace('/\D+/', '', $value) ?? '';
                };

                foreach ($rows as $rowIndex => $row) {
                    $existingCode = strtoupper(trim((string)($row[0] ?? '')));
                    if (preg_match('/^' . $prefix . '(\d+)$/', $existingCode, $match)) {
                        $maxCode = max($maxCode, (int)$match[1]);
                    }
                    if (($editSheetRow !== null && $rowIndex + 2 === $editSheetRow)
                        || ($editSheetRow === null && $editCode !== '' && $existingCode === strtoupper($editCode))) {
                        continue;
                    }

                    $existingPhone = $normalizePhone((string)($row[3] ?? ''));
                    $newPhone = $normalizePhone($phone);
                    if ($newPhone !== '' && $existingPhone !== '' && $newPhone === $existingPhone) {
                        throw new DomainException('این شماره تماس قبلاً ثبت شده است؛ برای جلوگیری از ثبت تکراری، اطلاعات فرد قبلی را بررسی کنید.');
                    }

                    $existingUsername = trim((string)($row[10] ?? ''));
                    if ($username !== '' && $existingUsername !== ''
                        && strcasecmp($existingUsername, $username) === 0) {
                        throw new DomainException('این نام کاربری قبلاً برای پرسنل دیگری ثبت شده است.');
                    }

                    $existingFirst = trim((string)($row[1] ?? ''));
                    $existingLast = trim((string)($row[2] ?? ''));
                    if (mb_strtolower($existingFirst) === mb_strtolower($first)
                        && mb_strtolower($existingLast) === mb_strtolower($last)) {
                        throw new DomainException('پرسنلی با همین نام و نام خانوادگی وجود دارد؛ پیش از ثبت دوباره، فهرست را بررسی کنید.');
                    }
                }

                $now = date('c');

                if ($editCode !== '' || $requestedSheetRow >= 2) {
                    if ($editRow === null || $editSheetRow === null) {
                        throw new DomainException('پرسنل موردنظر پیدا نشد؛ فهرست را تازه‌سازی کنید.');
                    }

                    $updated = array_pad($editRow, 20, '');
                    if (trim((string)($updated[0] ?? '')) === '') {
                        $updated[0] = $prefix . str_pad((string)($maxCode + 1), 4, '0', STR_PAD_LEFT);
                    }
                    $oldSalary = trim((string)($updated[8] ?? ''));
                    $updated[1] = $first;
                    $updated[2] = $last;
                    $updated[3] = $phone;
                    $updated[4] = $baleId;
                    $updated[5] = $startDate;
                    $updated[7] = $personnelType;
                    $updated[8] = $salary;
                    $updated[9] = $active;
                    $updated[10] = $username;
                    $updated[13] = $now;
                    $updated[14] = (string)$_SESSION['admin_username'];
                    $updated[16] = $notes;
                    $updated[17] = $endDate;
                $updated[18] = $shiftConditions;
                    $updated[19] = $cashRegisterAuthorized;

                    if ($oldSalary !== $salary) {
                        $updated[15] = $now;
                    }

                    $client->updateValues(
                        "'پرسنل'!A{$editSheetRow}:T{$editSheetRow}",
                        [$updated]
                    );

                    header('Location: personnel.php?updated=1');
                    exit;
                }

                $code = $prefix . str_pad((string)($maxCode + 1), 4, '0', STR_PAD_LEFT);
                $sheetRows = $client->getValues("'پرسنل'!A2:AL")['values'] ?? [];
                $targetSheetRow = 2;
                foreach ($sheetRows as $index => $existingRow) {
                    $hasData = false;
                    foreach ($existingRow as $cell) {
                        if (trim((string)$cell) !== '') {
                            $hasData = true;
                            break;
                        }
                    }
                    if (!$hasData) {
                        $targetSheetRow = $index + 2;
                        break;
                    }
                    $targetSheetRow = $index + 3;
                }

                $client->updateValues("'پرسنل'!A{$targetSheetRow}:T{$targetSheetRow}", [[
                    $code, $first, $last, $phone, $baleId,
                    $startDate, '', $personnelType, $salary, $active,
                    $username, '', $now, $now,
                    (string)$_SESSION['admin_username'], '', $notes, $endDate, $shiftConditions, $cashRegisterAuthorized
                ]]);

                header('Location: personnel.php?saved=1');
                exit;
            } catch (DomainException $e) {
                $error = $e->getMessage();
            } catch (Throwable $e) {
                $error = 'ثبت پرسنل انجام نشد. دسترسی نوشتن حساب سرویس به شیت را بررسی کنید.';
            }
        }
    }
}

if (isset($_GET['updated'])) {
    $success = 'اطلاعات پرسنل با موفقیت ویرایش شد.';
    $editCode = '';
}
if (isset($_GET['saved'])) {
    $success = 'پرسنل با موفقیت در Google Sheets ثبت شد.';
    try {
        $rows = $client->getValues("'پرسنل'!A2:T");
        $personnel = $rows['values'] ?? [];
    } catch (Throwable $e) {
        // پیام موفقیت ثبت حفظ می‌شود.
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>مدیریت پرسنل</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#172033;font-family:Tahoma,Arial,sans-serif;padding:20px}.wrap{max-width:1100px;margin:auto}.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.panel{background:white;padding:22px;border-radius:15px;margin:18px 0;box-shadow:0 4px 20px #0f172a08}h1{font-size:24px}h2{font-size:18px;margin-top:0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}label{display:block;font-size:13px;margin-bottom:7px}input,select,textarea{width:100%;padding:11px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;background:white}textarea{min-height:75px}button,.link{display:inline-block;background:#2563eb;color:white;padding:11px 16px;border:0;border-radius:8px;text-decoration:none;font:inherit;cursor:pointer}.muted{color:#64748b;font-size:13px}.success{background:#ecfdf5;color:#047857;padding:12px;border-radius:8px}.error{background:#fef2f2;color:#b91c1c;padding:12px;border-radius:8px}.tablewrap{overflow-x:auto}table{border-collapse:collapse;width:100%;white-space:nowrap}th,td{text-align:right;padding:11px;border-bottom:1px solid #e2e8f0;font-size:13px}th{background:#f8fafc}.check{display:flex;align-items:center;gap:8px;margin:14px 0}.check input{width:auto}@media(max-width:500px){body{padding:10px}.panel{padding:15px}}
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
<div class="wrap">
<div class="top">
<div><h1>مدیریت پرسنل</h1><p class="muted">ثبت و مشاهده کارکنان از طریق Google Sheets</p></div>
<a class="link" href="index.php">بازگشت به داشبورد</a>
</div>

<section class="panel">
<h2><?= $editRow !== null ? 'ویرایش پرسنل ' . h($editRow[0] ?? '') : 'تعریف پرسنل جدید' ?></h2>
<?php if (($editCode !== '' || $requestedSheetRow >= 2) && $editRow === null): ?>
<p class="error">پرسنل موردنظر پیدا نشد. فهرست را تازه‌سازی کنید.</p>
<?php endif; ?>
<?php if ($success !== ''): ?><p class="success"><?= h($success) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['personnel_csrf']) ?>">
<input type="hidden" name="edit_code" value="<?= h($editCode) ?>">
<input type="hidden" name="edit_row" value="<?= h($editSheetRow ?? '') ?>">
<div class="grid">
<div><label>کد پرسنلی</label><input value="پس از ثبت به‌صورت خودکار ساخته می‌شود" disabled><p class="muted">آموزشی: AM0001 و نیروی دائم: PM0001</p></div>
<div><label for="first_name">نام *</label><input id="first_name" name="first_name" required value="<?= h($_POST['first_name'] ?? ($editRow[1] ?? '')) ?>"></div>
<div><label for="last_name">نام خانوادگی *</label><input id="last_name" name="last_name" required value="<?= h($_POST['last_name'] ?? ($editRow[2] ?? '')) ?>"></div>
<div><label for="phone">شماره تماس</label><input id="phone" name="phone" inputmode="tel" value="<?= h($_POST['phone'] ?? ($editRow[3] ?? '')) ?>"></div>
<div><label for="bale_id">شناسه کارمند در بله</label><input id="bale_id" name="bale_id" value="<?= h($_POST['bale_id'] ?? ($editRow[4] ?? '')) ?>"></div>
<div>
<label for="start_date_display">تاریخ شروع همکاری (شمسی) *</label>
<input id="start_date_display" type="text" autocomplete="off" placeholder="سال/ماه/روز" required>
<input id="start_date" name="start_date" type="hidden" value="<?= h($_POST['start_date'] ?? ($editRow[5] ?? '')) ?>">
<p class="muted">از تقویم بازشونده، تاریخ شمسی را انتخاب کن.</p>
</div>
<div><label for="end_date_display">تاریخ پایان همکاری (شمسی)</label><input id="end_date_display" type="text" autocomplete="off" placeholder="سال/ماه/روز"><input id="end_date" name="end_date" type="hidden" value="<?= h($_POST['end_date'] ?? ($editRow[17] ?? '')) ?>"></div>
<div><label for="personnel_type">گروه پرسنل *</label><select id="personnel_type" name="personnel_type" required><option value="">انتخاب کنید</option><option value="آموزشی" <?= (($_POST['personnel_type'] ?? ($editRow[7] ?? '')) === 'آموزشی') ? 'selected' : '' ?>>آموزشی</option><option value="نیروی دائم فروشگاه" <?= (($_POST['personnel_type'] ?? ($editRow[7] ?? '')) === 'نیروی دائم فروشگاه') ? 'selected' : '' ?>>نیروی دائم فروشگاه</option></select></div>
<div><label for="salary">حقوق پایه ماهانه (ریال)</label><input id="salary" name="salary" type="number" min="0" step="1" value="<?= h($_POST['salary'] ?? '0') ?>"></div>
<div><label for="system_username">نام کاربری سیستم حضور و غیاب</label><input id="system_username" name="system_username" value="<?= h($_POST['system_username'] ?? ($editRow[10] ?? '')) ?>"></div>
</div>
<label class="check"><input type="checkbox" name="cash_register_authorized" value="1" <?= (isset($_POST['cash_register_authorized']) || (!isset($_POST['csrf']) && in_array(trim((string)($editRow[19] ?? '')), ['بله', 'فعال', 'yes', 'true', '1'], true))) ? 'checked' : '' ?>> این پرسنل مجاز به باز کردن صندوق فروشگاه است</label>
<label class="check"><input type="checkbox" name="active" value="1" <?= isset($_POST['active']) ? 'checked' : (!isset($_POST['csrf']) && (($editRow[9] ?? 'فعال') === 'فعال') ? 'checked' : '') ?>> پرسنل فعال است</label>
<div><label for="notes">توضیحات</label><textarea id="notes" name="notes"><?= h($_POST['notes'] ?? ($editRow[16] ?? '')) ?></textarea></div>
<div style="margin:18px 0">
<label>برنامه هفتگی حضور و شیفت</label>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px;margin-top:10px">
<?php foreach ($weeklyDays as $weeklyDay): ?>
<div style="border:1px solid #d8dee8;border-radius:10px;padding:12px">
<label for="weekly_<?= h($weeklyDay) ?>"><?= h($weeklyDay) ?></label>
<select id="weekly_<?= h($weeklyDay) ?>" name="weekly_shift[<?= h($weeklyDay) ?>]" style="width:100%;padding:9px">
<option value="any" <?= $selectedWeeklyShifts[$weeklyDay] === 'any' ? 'selected' : '' ?>>بدون محدودیت</option>
<option value="morning" <?= $selectedWeeklyShifts[$weeklyDay] === 'morning' ? 'selected' : '' ?>>فقط صبح</option>
<option value="evening" <?= $selectedWeeklyShifts[$weeklyDay] === 'evening' ? 'selected' : '' ?>>فقط عصر</option>
<option value="off" <?= $selectedWeeklyShifts[$weeklyDay] === 'off' ? 'selected' : '' ?>>عدم حضور</option>
</select>
</div>
<?php endforeach; ?>
</div>
</div>
</div>
<p class="muted">فیلدهای دارای * الزامی‌اند. شناسه دستگاه و تاریخ پایان همکاری در زمان نیاز تکمیل می‌شوند.</p>
<button type="submit"><?= $editSheetRow !== null ? 'ذخیره تغییرات' : 'ثبت پرسنل در شیت' ?></button>
<?php if ($editSheetRow !== null): ?> <a class="link" href="personnel.php">لغو ویرایش</a><?php endif; ?>
</form>
</section>

<section class="panel">
<h2>فهرست پرسنل ثبت‌شده (<?= count($personnel) ?> نفر)</h2>
<div class="tablewrap"><table>
<thead><tr><th>کد</th><th>نام و نام خانوادگی</th><th>شماره تماس</th><th>نوع همکاری</th><th>حقوق پایه (ریال)</th><th>وضعیت</th><th>نام کاربری</th><th>عملیات</th></tr></thead>
<tbody>
<?php if (!$personnel): ?><tr><td colspan="8">هنوز پرسنلی ثبت نشده است.</td></tr>
<?php else: foreach ($personnel as $i => $row): ?>
<tr><td><?= h($row[0] ?? '') ?></td><td><?= h(trim(($row[1] ?? '') . ' ' . ($row[2] ?? ''))) ?></td><td><?= h($row[3] ?? '') ?></td><td><?= h($row[7] ?? '') ?></td><td><?= h($row[8] ?? '') ?></td><td><?= h($row[9] ?? '') ?></td><td><?= h($row[10] ?? '') ?></td><td><a class="link" href="personnel.php?edit=<?= rawurlencode((string)($row[0] ?? '')) ?>&amp;edit_row=<?= $i + 2 ?>">ویرایش</a></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div>
</section>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/persian-datepicker@1.2.0/dist/css/persian-datepicker.min.css">
<script src="https://cdn.jsdelivr.net/npm/persian-date@1.1.0/dist/persian-date.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/persian-datepicker@1.2.0/dist/js/persian-datepicker.min.js"></script>
<script>
(function () {
    const display = document.getElementById('start_date_display');
    const hidden = document.getElementById('start_date');
    const endDisplay = document.getElementById('end_date_display');
    const endHidden = document.getElementById('end_date');
    if (endDisplay && endHidden && window.jQuery && window.persianDate) {
        $(endDisplay).persianDatepicker({
            format: 'YYYY/MM/DD', autoClose: true, initialValue: false, observer: true,
            calendar: { persian: { locale: 'fa', leapYearMode: 'astronomical' } },
            onSelect: function (unixDate) {
                try {
                    endHidden.value = new persianDate(unixDate).toCalendar('gregorian').format('YYYY-MM-DD');
                    endDisplay.dataset.selectedDate = endHidden.value;
                } catch (e) { endHidden.value = ''; }
            }
        });
        if (endHidden.value && /^\d{4}-\d{2}-\d{2}$/.test(endHidden.value)) {
            try {
                endDisplay.value = new persianDate(new Date(endHidden.value + 'T12:00:00').getTime()).toCalendar('persian').format('YYYY/MM/DD');
                endDisplay.dataset.selectedDate = endHidden.value;
            } catch (e) {}
        }
        endDisplay.addEventListener('change', function () {
            if (!endDisplay.value.trim()) endHidden.value = '';
            else if (endDisplay.dataset.selectedDate) endHidden.value = endDisplay.dataset.selectedDate;
        });
    }

    if (!display || !hidden || !window.jQuery || !window.persianDate) {
        return;
    }

    $(display).persianDatepicker({
        format: 'YYYY/MM/DD',
        autoClose: true,
        initialValue: false,
        observer: true,
        calendar: {
            persian: { locale: 'fa', leapYearMode: 'astronomical' }
        },
        onSelect: function (unixDate) {
            try {
                const selected = new persianDate(unixDate);
                const gregorian = selected.toCalendar('gregorian');
                hidden.value = gregorian.format('YYYY-MM-DD');
                display.dataset.selectedDate = hidden.value;
            } catch (e) {
                hidden.value = '';
                delete display.dataset.selectedDate;
            }
        }
    });

    if (hidden.value && /^\d{4}-\d{2}-\d{2}$/.test(hidden.value)) {
        try {
            const date = new Date(hidden.value + 'T12:00:00');
            display.value = new persianDate(date.getTime())
                .toCalendar('persian').format('YYYY/MM/DD');
            display.dataset.selectedDate = hidden.value;
        } catch (e) {}
    }

    display.addEventListener('change', function () {
        if (!display.value.trim()) {
            hidden.value = '';
            delete display.dataset.selectedDate;
        } else if (display.dataset.selectedDate) {
            hidden.value = display.dataset.selectedDate;
        }
    });

    display.form.addEventListener('submit', function (event) {
        if (!hidden.value) {
            event.preventDefault();
            alert('لطفاً تاریخ شروع همکاری را از تقویم شمسی انتخاب کن.');
            display.focus();
        }
    });
})();
</script>
</div>
</body>
</html>
