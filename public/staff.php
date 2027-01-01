<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
requireStaff();
require_once __DIR__ . '/../app/GoogleSheets.php';

$config = require __DIR__ . '/../config/sheets.php';
$client = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

function h(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$code = trim((string)$_SESSION['staff_code']);
$name = 'پرسنل';
$error = '';
$success = '';
$shifts = [];
$ownShiftOptions = [];
$targetStaff = [];
if (empty($_SESSION['staff_swap_csrf'])) $_SESSION['staff_swap_csrf'] = bin2hex(random_bytes(32));
$search = trim((string)($_GET['q'] ?? ''));
$reportType = (string)($_GET['report'] ?? 'month');
$reportDate = trim((string)($_GET['date'] ?? date('Y-m-d')));
if (!in_array($reportType, ['day', 'week', 'month'], true)) $reportType = 'month';
$reportStart = new DateTimeImmutable($reportDate);
if ($reportType === 'day') {
    $rangeStart = $reportStart->format('Y-m-d');
    $rangeEnd = $rangeStart;
} elseif ($reportType === 'week') {
    $rangeStart = $reportStart->modify('monday this week')->format('Y-m-d');
    $rangeEnd = $reportStart->modify('sunday this week')->format('Y-m-d');
} else {
    $rangeStart = $reportStart->modify('first day of this month')->format('Y-m-d');
    $rangeEnd = $reportStart->modify('last day of this month')->format('Y-m-d');
}

try {
    $people = $client->getValues("'پرسنل'!A2:Q")['values'] ?? [];

    $activeStaffFound = false;
    foreach ($people as $p) {
        if (trim((string)($p[0] ?? '')) === $code
            && trim((string)($p[9] ?? '')) === 'فعال') {
            $name = trim((string)($p[1] ?? '') . ' ' . (string)($p[2] ?? ''));
            $activeStaffFound = true;
            break;
        }
    }

    if (!$activeStaffFound) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: logout.php');
        exit;
    }

    $rows = $client->getValues("'پیش‌نمایش هفتگی'!A2:R")['values'] ?? [];

    foreach ($people as $person) {
        $pc = trim((string)($person[0] ?? ''));
        if ($pc !== '' && $pc !== $code && trim((string)($person[9] ?? '')) === 'فعال') {
            $targetStaff[] = ['code' => $pc, 'name' => trim((string)($person[1] ?? '') . ' ' . (string)($person[2] ?? ''))];
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals((string)$_SESSION['staff_swap_csrf'], (string)($_POST['csrf'] ?? ''))) {
            $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.';
        } else {
            $action = (string)($_POST['action'] ?? 'shift_swap');

            if ($action === 'off_swap') {
                $date1 = trim((string)($_POST['off_date1'] ?? ''));
                $date2 = trim((string)($_POST['off_date2'] ?? ''));
                $targetCode = trim((string)($_POST['target_staff_code'] ?? ''));
                $reason = trim((string)($_POST['reason'] ?? ''));

                $validDate = static function (string $d): bool {
                    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
                    return $dt !== false && $dt->format('Y-m-d') === $d;
                };
                $targetActive = false;
                foreach ($targetStaff as $person) {
                    if ($person['code'] === $targetCode) $targetActive = true;
                }

                $ownOn1 = $ownOn2 = $targetOn1 = $targetOn2 = 0;
                foreach ($rows as $r) {
                    if (trim((string)($r[7] ?? '')) === 'لغو شده') continue;
                    $sc = trim((string)($r[2] ?? ''));
                    $dt = trim((string)($r[1] ?? ''));
                    if ($sc === $code && $dt === $date1) $ownOn1++;
                    if ($sc === $code && $dt === $date2) $ownOn2++;
                    if ($sc === $targetCode && $dt === $date1) $targetOn1++;
                    if ($sc === $targetCode && $dt === $date2) $targetOn2++;
                }

                if (!$targetActive || $targetCode === $code ||
                    !$validDate($date1) || !$validDate($date2) || $date1 === $date2) {
                    $error = 'پرسنل یا تاریخ‌های انتخاب‌شده معتبر نیستند.';
                } elseif ($ownOn1 !== 1 || $ownOn2 !== 0 ||
                          $targetOn1 !== 0 || $targetOn2 !== 1) {
                    $error = 'برای جابه‌جایی آف، شما باید در تاریخ اول شیفت و در تاریخ دوم آف باشید و وضعیت همکار برعکس باشد.';
                } else {
                    $pendingRequests = $client->getValues("'درخواست جابه‌جایی آف'!A2:J")['values'] ?? [];
                    $duplicate = false;
                    foreach ($pendingRequests as $request) {
                        if (trim((string)($request[7] ?? '')) !== 'در انتظار بررسی') continue;
                        $c1 = trim((string)($request[2] ?? ''));
                        $d1 = trim((string)($request[3] ?? ''));
                        $c2 = trim((string)($request[4] ?? ''));
                        $d2 = trim((string)($request[5] ?? ''));
                        if (
                            ($c1 === $code && $d1 === $date1 && $c2 === $targetCode && $d2 === $date2)
                            || ($c1 === $targetCode && $d1 === $date2 && $c2 === $code && $d2 === $date1)
                        ) {
                            $duplicate = true;
                            break;
                        }
                    }

                    if ($duplicate) {
                        $error = 'برای همین دو نفر و تاریخ‌ها، درخواست جابه‌جایی در انتظار بررسی وجود دارد.';
                    } else {
                        $id = 'OFF-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                        $client->appendValues("'درخواست جابه‌جایی آف'!A:J", [[
                            $id, date('Y-m-d H:i:s'), $code, $date1, $targetCode, $date2,
                            $reason, 'در انتظار بررسی', '', ''
                        ]]);
                        $_SESSION['staff_swap_csrf'] = bin2hex(random_bytes(32));
                        $success = 'درخواست جابه‌جایی آف ثبت شد و منتظر بررسی مدیر است.';
                    }
                }

            } elseif ($action === 'weekly_off_request') {
                $weekStart = trim((string)($_POST['week_start'] ?? ''));
                $oldDay = trim((string)($_POST['old_off_day'] ?? ''));
                $newDay = trim((string)($_POST['new_off_day'] ?? ''));
                $reason = trim((string)($_POST['weekly_off_reason'] ?? ''));
                $validDate = static function (string $d): bool {
                    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
                    return $dt !== false && $dt->format('Y-m-d') === $d;
                };
                $days = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
                if (!$validDate($weekStart) || (int)(new DateTimeImmutable($weekStart))->format('N') !== 6
                    || !in_array($oldDay, $days, true) || !in_array($newDay, $days, true)
                    || $oldDay === $newDay) {
                    $error = 'تاریخ شروع هفته باید شنبه باشد و روزهای آف متفاوت و معتبر باشند.';
                } else {
                    $requests = $client->getValues("'درخواست تغییر آف هفتگی'!A2:J")['values'] ?? [];
                    $duplicate = false;
                    foreach ($requests as $r) {
                        if (strtoupper(trim((string)($r[2] ?? ''))) === strtoupper($code)
                            && trim((string)($r[3] ?? '')) === $weekStart
                            && trim((string)($r[7] ?? '')) === 'در انتظار بررسی') {
                            $duplicate = true;
                            break;
                        }
                    }
                    if ($duplicate) {
                        $error = 'برای این هفته درخواست در انتظار بررسی دارید.';
                    } else {
                        $id = 'WOFF-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                        $client->appendValues("'درخواست تغییر آف هفتگی'!A:J", [[
                            $id, date('Y-m-d H:i:s'), $code, $weekStart,
                            $oldDay, $newDay, $reason, 'در انتظار بررسی', '', ''
                        ]]);
                        $_SESSION['staff_swap_csrf'] = bin2hex(random_bytes(32));
                        $success = 'درخواست تغییر آف هفتگی ثبت شد و منتظر بررسی مدیر است.';
                    }
                }
            } elseif ($action === 'leave_request') {
                $startDate = trim((string)($_POST['leave_start'] ?? ''));
                $endDate = trim((string)($_POST['leave_end'] ?? ''));
                $leaveType = trim((string)($_POST['leave_type'] ?? ''));
                $reason = trim((string)($_POST['leave_reason'] ?? ''));

                $validDate = static function (string $d): bool {
                    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
                    return $dt !== false && $dt->format('Y-m-d') === $d;
                };

                if (!$validDate($startDate) || !$validDate($endDate) ||
                    $startDate > $endDate ||
                    !in_array($leaveType, ['استحقاقی', 'بدون حقوق', 'استعلاجی', 'سایر'], true)) {
                    $error = 'تاریخ‌ها یا نوع مرخصی معتبر نیستند.';
                } else {
                    $id = 'LEV-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $client->appendValues("'درخواست مرخصی'!A:J", [[
                        $id, date('Y-m-d H:i:s'), $code, $startDate, $endDate,
                        $leaveType, $reason, 'در انتظار بررسی', '', ''
                    ]]);
                    $_SESSION['staff_swap_csrf'] = bin2hex(random_bytes(32));
                    $success = 'درخواست مرخصی ثبت شد و منتظر بررسی مدیر است.';
                }

            } else {
            $ownId = trim((string)($_POST['own_shift_id'] ?? ''));
            $targetShiftId = trim((string)($_POST['target_shift_id'] ?? ''));

            $reason = trim((string)($_POST['reason'] ?? ''));
            $ownValid = false;
            foreach ($rows as $checkRow) {
                if (trim((string)($checkRow[0] ?? '')) === $ownId
                    && trim((string)($checkRow[2] ?? '')) === $code
                    && trim((string)($checkRow[7] ?? '')) !== 'لغو شده') {
                    $ownValid = true;
                    break;
                }
            }
            $ownRow = null;
            foreach ($rows as $checkRow) {
                if (trim((string)($checkRow[0] ?? '')) === $ownId
                    && trim((string)($checkRow[2] ?? '')) === $code
                    && trim((string)($checkRow[7] ?? '')) !== 'لغو شده') {
                    $ownRow = $checkRow;
                    break;
                }
            }
            $targetRow = null;
            foreach ($rows as $checkRow) {
                if (trim((string)($checkRow[0] ?? '')) === $targetShiftId
                    && trim((string)($checkRow[2] ?? '')) !== $code
                    && trim((string)($checkRow[7] ?? '')) !== 'لغو شده'
                    && trim((string)($checkRow[1] ?? '')) === trim((string)($ownRow[1] ?? ''))) {
                    foreach ($targetStaff as $person) {
                        if ($person['code'] === trim((string)($checkRow[2] ?? ''))) {
                            $targetRow = $checkRow;
                            break 2;
                        }
                    }
                }
            }


            if (!$ownValid || !$ownRow || !$targetRow) {
                $error = 'فقط می‌توانید با پرسنلی جابه‌جا شوید که همان روز و ساعت شیفت دارد.';
            } else {
                $id = 'SWP-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $details = 'درخواست جابه‌جایی با شیفت ' . $targetShiftId . ($reason !== '' ? ' | توضیحات: ' . $reason : '');
                $client->appendValues("'درخواست جابه جایی شیفت'!A:K", [[
                    $id, date('Y-m-d H:i:s'), $code, $ownId, trim((string)($targetRow[2] ?? '')), $targetShiftId, $details,
                    'در انتظار بررسی', '', '', ''
                ]]);
                $_SESSION['staff_swap_csrf'] = bin2hex(random_bytes(32));
                $success = 'درخواست ثبت شد و منتظر بررسی مدیر است.';
            }
            }
        }
    }

    foreach ($rows as $r) {
        if (trim((string)($r[2] ?? '')) !== $code) {
            continue;
        }

        $ownShiftOptions[] = $r;
        $status = trim((string)($r[7] ?? ''));
        if ($status === 'لغو شده') {
            continue;
        }

        $date = trim((string)($r[1] ?? ''));
        $haystack = $date . ' ' . ($r[4] ?? '') . ' ' . ($r[5] ?? '') . ' ' . ($r[7] ?? '') . ' ' . ($r[17] ?? '');

        if ($search !== '' && mb_stripos($haystack, $search) === false) {
            continue;
        }

        $shifts[] = $r;
    }

    usort($shifts, static fn($a, $b) =>
        strcmp((string)($a[1] ?? ''), (string)($b[1] ?? ''))
    );
} catch (Throwable $e) {
    error_log('staff.php error: ' . $e->getMessage());
    $error = 'خواندن برنامه شیفت‌ها ناموفق بود. اتصال را بررسی کنید.';
}
$myRequests = [];
try {
    $requestSheets = [
        ['درخواست مرخصی', 'مرخصی'],
        ['درخواست جابه‌جایی آف', 'جابه‌جایی آف'],
        ['درخواست تغییر آف هفتگی', 'تغییر آف هفتگی'],
        ['درخواست جابه جایی شیفت', 'جابه‌جایی شیفت'],
    ];
    foreach ($requestSheets as [$sheetName, $label]) {
        $lastCol = $sheetName === 'درخواست جابه جایی شیفت' ? 'K' : 'J';
        $requestRows = $client->getValues("'" . $sheetName . "'!A2:" . $lastCol)['values'] ?? [];
        foreach ($requestRows as $requestRow) {
            if (trim((string)($requestRow[2] ?? '')) !== $code) continue;
            $myRequests[] = [
                'type' => $label,
                'date' => (string)($requestRow[1] ?? ''),
                'details' => (string)($requestRow[6] ?? $requestRow[3] ?? ''),
                'status' => (string)($requestRow[7] ?? 'نامشخص'),
            ];
        }
    }
    usort($myRequests, static fn($a, $b) => strcmp($b['date'], $a['date']));
} catch (Throwable $e) {
    error_log('staff requests error: ' . $e->getMessage());
}

function staffGregorianToJalali(int $gy, int $gm, int $gd): array {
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

function staffJalaliDate(string $date): string {
    $parts = explode('-', $date);
    if (count($parts) !== 3) return $date;
    [$jy, $jm, $jd] = staffGregorianToJalali((int)$parts[0], (int)$parts[1], (int)$parts[2]);
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>برنامه شیفت‌های من</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f6fa;color:#182230;font-family:Tahoma,Arial,sans-serif;line-height:1.8}
main{max-width:900px;margin:25px auto;padding:16px}
.panel{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:18px;margin-bottom:16px}
h1{font-size:22px;margin:0 0 8px}
.muted{color:#64748b;font-size:13px}
form{display:flex;gap:8px;flex-wrap:wrap}
input,button,select{font:inherit;padding:10px;border:1px solid #cbd5e1;border-radius:8px}
input{flex:1;min-width:180px}
button{background:#2457d6;color:white;border:0;cursor:pointer}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{padding:10px;text-align:right;border-bottom:1px solid #e2e8f0;white-space:nowrap}
.wrap{overflow-x:auto}
.error{color:#b91c1c;background:#fef2f2;padding:12px;border-radius:8px}
a{color:#2457d6}
@media(max-width:600px){main{margin:8px auto;padding:8px}.panel{padding:12px}h1{font-size:19px}}
.logout-btn{display:inline-block;background:#c62828;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;margin-top:12px;font-weight:bold}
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
<section class="panel">
<h1>برنامه شیفت‌های من</h1>
<p>سلام <?= h($name) ?> — کد پرسنلی: <?= h($code) ?></p>
<form method="get">
<input name="q" value="<?= h($search) ?>" placeholder="جست‌وجو بر اساس تاریخ، ساعت یا وضعیت">
<button type="submit">جست‌وجو</button>
</form>
<p class="muted">فقط برنامه‌های ثبت‌شده برای حساب شما نمایش داده می‌شوند.</p>
<a href="logout.php" class="logout-btn">خروج از حساب</a>
</section>

<?php if ($success !== ''): ?><div class="panel" style="color:#166534;background:#f0fdf4"><?= h($success) ?></div><?php endif; ?>
<?php if ($error === '' && !$shifts && !$ownShiftOptions): ?>
<div class="panel muted">برای ثبت درخواست، ابتدا باید شیفت فعالی داشته باشید.</div>
<?php endif; ?>
<?php if (true): ?>
<section class="panel">
<h2>درخواست جابه جایی شیفت</h2>
<p class="muted">درخواست برای تأیید مدیر ثبت می‌شود و تا آن زمان برنامه تغییر نمی‌کند.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['staff_swap_csrf']) ?>">
<label style="width:100%">شیفت خودتان
<select id="own_shift_id" name="own_shift_id" required style="display:block;width:100%;padding:10px">
<option value="">انتخاب شیفت</option>
<?php foreach ($ownShiftOptions as $r): if (trim((string)($r[7] ?? '')) === 'لغو شده') continue; ?>
<option value="<?= h($r[0] ?? '') ?>" data-date="<?= h($r[1] ?? '') ?>" data-start="<?= h($r[4] ?? '') ?>" data-end="<?= h($r[5] ?? '') ?>"><?= h(staffJalaliDate((string)($r[1] ?? '')) . ' — ' . ($r[4] ?? '') . ' تا ' . ($r[5] ?? '')) ?></option>
<?php endforeach; ?>
</select></label>
<label style="width:100%">همکار موردنظر
<select id="target_shift_id" name="target_shift_id" required style="display:block;width:100%;padding:10px">
<option value="">ابتدا شیفت خودتان را انتخاب کنید</option>
<?php foreach ($rows as $candidate): ?>
<?php if (trim((string)($candidate[2] ?? '')) !== $code && trim((string)($candidate[7] ?? '')) !== 'لغو شده'): ?>
<?php foreach ($targetStaff as $person): ?>
<?php if ($person['code'] === trim((string)($candidate[2] ?? ''))): ?>
<option value="<?= h($candidate[0] ?? '') ?>" data-date="<?= h($candidate[1] ?? '') ?>" data-start="<?= h($candidate[4] ?? '') ?>" data-end="<?= h($candidate[5] ?? '') ?>"><?= h($person['name'] . ' — ' . staffJalaliDate((string)($candidate[1] ?? '')) . ' — ' . ($candidate[4] ?? '') . ' تا ' . ($candidate[5] ?? '')) ?></option>
<?php endif; endforeach; endif; endforeach; ?>
</select></label>

<label style="width:100%">توضیحات (اختیاری)
<input name="reason" maxlength="500" placeholder="توضیح درخواست"></label>
<button type="submit">ثبت درخواست جابه‌جایی</button>
</form>
<script>
(function () {
  const own = document.getElementById('own_shift_id');
  const target = document.getElementById('target_shift_id');
  if (!own || !target) return;

  const options = Array.from(target.options).slice(1);
  function filterTargets() {
    const selected = own.options[own.selectedIndex];
    const date = selected ? selected.dataset.date : '';
    const start = selected ? selected.dataset.start : '';
    const end = selected ? selected.dataset.end : '';
    target.value = '';
    for (const option of options) {
      option.hidden = !date || option.dataset.date !== date;
      option.disabled = option.hidden;
    }
    target.options[0].textContent = date
      ? 'انتخاب همکار با همین تاریخ و ساعت'
      : 'ابتدا شیفت خودتان را انتخاب کنید';
  }
  own.addEventListener('change', filterTargets);
  filterTargets();
})();
</script>

</section>
<?php endif; ?>

<section class="panel">
<h2>درخواست جابه‌جایی آف</h2>
<p class="muted">تاریخ اول روز کاری شما و تاریخ دوم روز کاری همکار باشد. پس از تأیید مدیر، شیفت‌ها جابه‌جا می‌شوند.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['staff_swap_csrf']) ?>">
<input type="hidden" name="action" value="off_swap">
<label style="width:100%">همکار موردنظر
<select name="target_staff_code" required style="display:block;width:100%;padding:10px">
<option value="">انتخاب همکار</option>
<?php foreach ($targetStaff as $person): ?>
<option value="<?= h($person['code']) ?>"><?= h($person['name'] . ' — ' . $person['code']) ?></option>
<?php endforeach; ?>
</select></label>
<label>تاریخ اول (روز کاری شما)
<input type="date" name="off_date1" required></label>
<label>تاریخ دوم (روز کاری همکار)
<input type="date" name="off_date2" required></label>
<label style="width:100%">توضیحات (اختیاری)
<input name="reason" maxlength="500" placeholder="توضیح درخواست"></label>
<button type="submit">ثبت درخواست جابه‌جایی آف</button>
</form>
</section>

<section class="panel">
<h2>درخواست تغییر موقت آف هفتگی</h2>
<p class="muted">این درخواست فقط برای یک هفته است. تاریخ شروع هفته باید شنبه باشد.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['staff_swap_csrf']) ?>">
<input type="hidden" name="action" value="weekly_off_request">
<label>شنبه شروع هفته <input type="date" name="week_start" required></label>
<label>روز آف فعلی <select name="old_off_day" required>
<option value="">انتخاب کنید</option>
<option>شنبه</option><option>یکشنبه</option><option>دوشنبه</option><option>سه‌شنبه</option><option>چهارشنبه</option><option>پنجشنبه</option><option>جمعه</option>
</select></label>
<label>روز آف درخواستی <select name="new_off_day" required>
<option value="">انتخاب کنید</option>
<option>شنبه</option><option>یکشنبه</option><option>دوشنبه</option><option>سه‌شنبه</option><option>چهارشنبه</option><option>پنجشنبه</option><option>جمعه</option>
</select></label>
<label style="width:100%">توضیحات (اختیاری) <input name="weekly_off_reason" maxlength="500"></label>
<button type="submit">ثبت درخواست تغییر آف</button>
</form>
</section>

<section class="panel">
<h2>درخواست مرخصی</h2>
<p class="muted">مرخصی پس از بررسی و تأیید مدیر ثبت می‌شود.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($_SESSION['staff_swap_csrf']) ?>">
<input type="hidden" name="action" value="leave_request">
<label>از تاریخ
<input type="date" name="leave_start" required></label>
<label>تا تاریخ
<input type="date" name="leave_end" required></label>
<label>نوع مرخصی
<select name="leave_type" required>
<option value="">انتخاب نوع</option>
<option value="استحقاقی">استحقاقی</option>
<option value="بدون حقوق">بدون حقوق</option>
<option value="استعلاجی">استعلاجی</option>
<option value="سایر">سایر</option>
</select></label>
<label style="width:100%">توضیحات (اختیاری)
<input name="leave_reason" maxlength="500" placeholder="توضیح درخواست"></label>
<button type="submit">ثبت درخواست مرخصی</button>
</form>
</section>

<?php if ($error !== ''): ?>
<div class="error"><?= h($error) ?></div>
<?php else: ?>
<section class="panel">
<section class="panel">
<h2>درخواست‌های من (<?= count($myRequests) ?>)</h2>
<div class="wrap"><table>
<thead><tr><th>نوع درخواست</th><th>تاریخ ثبت</th><th>توضیحات</th><th>وضعیت</th></tr></thead>
<tbody>
<?php foreach ($myRequests as $req): ?>
<tr>
<td><?= h($req['type']) ?></td>
<td><?= h($req['date']) ?></td>
<td><?= h($req['details']) ?></td>
<td><?= h($req['status']) ?></td>
</tr>
<?php endforeach; ?>
<?php if (!$myRequests): ?><tr><td colspan="4">هنوز درخواستی ثبت نکرده‌اید.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<h2>گزارش شیفت‌های من</h2>
<form method="get" class="wrap" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:16px">
<label>نوع گزارش
<select name="report">
<option value="day" <?= $reportType === 'day' ? 'selected' : '' ?>>روزانه</option>
<option value="week" <?= $reportType === 'week' ? 'selected' : '' ?>>هفتگی</option>
<option value="month" <?= $reportType === 'month' ? 'selected' : '' ?>>ماهانه</option>
</select></label>
<label>تاریخ مبنا <input type="date" name="date" value="<?= h($reportDate) ?>" required></label>
<button type="submit">نمایش گزارش</button>
</form>
<p class="muted">بازه گزارش: <?= h($rangeStart) ?> تا <?= h($rangeEnd) ?> | تعداد شیفت: <?= count($shifts) ?></p>
<div class="wrap">
<table>
<thead><tr><th>تاریخ</th><th>شروع</th><th>پایان</th><th>استراحت (دقیقه)</th><th>وضعیت</th><th>توضیحات</th></tr></thead>
<tbody>
<?php foreach ($shifts as $r): ?>
<tr>
<td><?= h($r[1] ?? '') ?></td>
<td><?= h($r[4] ?? '') ?></td>
<td><?= h($r[5] ?? '') ?></td>
<td><?= h($r[6] ?? '0') ?></td>
<td><?= h($r[7] ?? '') ?></td>
<td><?= h($r[17] ?? '') ?></td>
</tr>
<?php endforeach; ?>
<?php if (!$shifts): ?><tr><td colspan="6">شیفتی برای نمایش پیدا نشد.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
</section>
<?php endif; ?>
</main>
</body>
</html>
