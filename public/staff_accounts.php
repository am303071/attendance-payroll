<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
requireAdmin();
require_once __DIR__ . '/../app/GoogleSheets.php';

if (empty($_SESSION['staff_accounts_csrf'])) {
    $_SESSION['staff_accounts_csrf'] = bin2hex(random_bytes(32));
}

$config = require __DIR__ . '/../config/sheets.php';
$client = new GoogleSheets(
    getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
    $config['spreadsheet_id']
);

$file = getenv('HOME') . '/.config/attendance-payroll/staff.json';
$error = '';
$success = '';
$people = [];

try {
    $rows = $client->getValues("'پرسنل'!A2:R")['values'] ?? [];
    foreach ($rows as $p) {
        $code = trim((string)($p[0] ?? ''));
        $name = trim((string)($p[1] ?? '') . ' ' . (string)($p[2] ?? ''));
        $username = trim((string)($p[10] ?? ''));

        if ($code !== '' && $username !== '' && trim((string)($p[9] ?? '')) === 'فعال' && trim((string)($p[7] ?? '')) === 'نیروی دائم فروشگاه' && (trim((string)($p[17] ?? '')) === '' || str_replace('/', '-', trim((string)$p[17])) > date('Y-m-d'))) {
            $people[$code] = [
                'name' => $name,
                'username' => $username,
            ];
        }
    }
} catch (Throwable $e) {
    $error = 'خواندن فهرست پرسنل ناموفق بود.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === '') {
    if (!hash_equals(
        (string)$_SESSION['staff_accounts_csrf'],
        (string)($_POST['csrf'] ?? '')
    )) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.';
    } else {
        $code = trim((string)($_POST['staff_code'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if (!isset($people[$code])) {
            $error = 'پرسنل انتخاب‌شده فعال نیست یا نام کاربری ندارد.';
        } elseif (mb_strlen($password) < 10) {
            $error = 'رمز عبور باید حداقل ۱۰ نویسه داشته باشد.';
        } else {
            $data = is_file($file)
                ? json_decode((string)file_get_contents($file), true)
                : null;

            if (!is_array($data) || !isset($data['users']) || !is_array($data['users'])) {
                $error = 'فایل حساب‌های پرسنل نامعتبر است.';
            } else {
                $username = $people[$code]['username'];
                $adminFile = getenv('HOME') . '/.config/attendance-payroll/admin.json';
                $admin = is_file($adminFile)
                    ? json_decode((string)file_get_contents($adminFile), true)
                    : null;

                if (is_array($admin) && strcasecmp((string)($admin['username'] ?? ''), $username) === 0) {
                    $error = 'نام کاربری پرسنل با نام کاربری مدیر یکسان است.';
                } else {
                    $existingKey = null;
                    foreach ($data['users'] as $key => $account) {
                        if (strcasecmp((string)$key, $username) === 0) {
                            $existingKey = (string)$key;
                            break;
                        }
                    }

                    $key = $existingKey ?? $username;
                    $data['users'][$key] = [
                        'staff_code' => $code,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'active' => true,
                    ];

                    $json = json_encode(
                        $data,
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );

                    if ($json === false || file_put_contents($file, $json, LOCK_EX) === false) {
                        $error = 'ذخیره حساب انجام نشد.';
                    } else {
                        chmod($file, 0600);
                        $success = 'حساب پرسنل ذخیره شد.';
                    }
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>مدیریت حساب پرسنل</title>
<style>
*{box-sizing:border-box}
body{margin:0;padding:20px;background:#f1f5f9;font-family:Tahoma,Arial,sans-serif;color:#172033}
main{max-width:520px;margin:25px auto;background:white;padding:24px;border-radius:14px}
h1{font-size:21px}
p{font-size:13px;line-height:1.9;color:#64748b}
label{display:block;margin:16px 0 7px}
select,input,button{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}
button{margin-top:20px;background:#2457d6;color:white;border:0;cursor:pointer}
.error,.success{padding:12px;border-radius:8px;margin:12px 0}
.error{background:#fef2f2;color:#b91c1c}
.success{background:#ecfdf5;color:#047857}
a{display:inline-block;margin-top:16px;color:#2457d6}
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
<h1>مدیریت حساب ورود پرسنل</h1>
<p>نام کاربری از ستون K شیت «پرسنل» خوانده می‌شود. رمز عبور به‌صورت هش‌شده در فایل خصوصی ذخیره می‌شود.</p>

<?php if ($error !== ''): ?><div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

<form method="post">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['staff_accounts_csrf'], ENT_QUOTES, 'UTF-8') ?>">

<label for="staff_code">پرسنل فعال</label>
<select name="staff_code" id="staff_code" required>
<option value="">انتخاب پرسنل</option>
<?php foreach ($people as $code => $person): ?>
<option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>">
<?= htmlspecialchars($person['name'] . ' — ' . $code . ' — ' . $person['username'], ENT_QUOTES, 'UTF-8') ?>
</option>
<?php endforeach; ?>
</select>

<label for="password">رمز عبور جدید (حداقل ۱۰ نویسه)</label>
<input type="password" id="password" name="password" minlength="10" autocomplete="new-password" required>

<button type="submit">ذخیره حساب پرسنل</button>
</form>

<a href="personnel.php">بازگشت به مدیریت پرسنل</a>
</main>
</body>
</html>
