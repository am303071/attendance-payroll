<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/auth.php';

if (!empty($_SESSION['admin_username'])) {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['csrf_recovery'])) {
    $_SESSION['csrf_recovery'] = bin2hex(random_bytes(32));
}

$configFile = getenv('HOME') . '/.config/attendance-payroll/admin.json';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_recovery'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'درخواست نامعتبر است؛ صفحه را دوباره باز کن.';
    } else {
        $config = is_file($configFile)
            ? json_decode((string)file_get_contents($configFile), true)
            : null;
        $code = trim((string)($_POST['recovery_code'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        if (!is_array($config) || empty($config['recovery_code_hash'])
            || !password_verify($code, (string)$config['recovery_code_hash'])) {
            $error = 'کد بازیابی نامعتبر است.';
        } elseif (strlen($password) < 8) {
            $error = 'رمز جدید باید حداقل ۸ کاراکتر باشد.';
        } elseif ($password !== $confirm) {
            $error = 'تکرار رمز با رمز جدید مطابقت ندارد.';
        } else {
            $config['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $newCode = bin2hex(random_bytes(16));
            $config['recovery_code_hash'] = password_hash($newCode, PASSWORD_DEFAULT);
            $tmp = $configFile . '.tmp';

            if (file_put_contents($tmp, json_encode($config, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) !== false
                && rename($tmp, $configFile)) {
                chmod($configFile, 0600);
                $_SESSION['csrf_recovery'] = bin2hex(random_bytes(32));
                $message = 'رمز با موفقیت تغییر کرد. کد بازیابی جدید را در جای امن نگه دار: ' . $newCode;
            } else {
                @unlink($tmp);
                $error = 'ذخیره تغییرات ناموفق بود؛ دوباره تلاش کن.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بازیابی رمز عبور</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;font-family:Tahoma,Arial,sans-serif;color:#172033;padding:20px}.panel{width:100%;max-width:420px;background:white;padding:26px;border-radius:18px;box-shadow:0 12px 35px #0f172a12}h1{font-size:22px}p{color:#64748b;font-size:14px;line-height:1.9}label{display:block;margin:16px 0 8px;font-size:14px}input{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}button{width:100%;margin-top:20px;padding:13px;border:0;border-radius:9px;background:#2563eb;color:white;font:inherit;cursor:pointer}.error,.success{padding:12px;border-radius:8px;font-size:13px;line-height:2;overflow-wrap:anywhere}.error{color:#b91c1c;background:#fef2f2}.success{color:#166534;background:#f0fdf4}a{display:block;margin-top:18px;color:#2563eb;text-align:center}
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
<main class="panel">
<h1>بازیابی رمز عبور</h1>
<p>کد بازیابی محرمانه را وارد کن و رمز جدید بساز. پس از موفقیت، کد بازیابی قبلی باطل می‌شود.</p>
<?php if ($error !== ''): ?><div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($message !== ''): ?><div class="success"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf_recovery'], ENT_QUOTES, 'UTF-8') ?>">
<label for="recovery_code">کد بازیابی</label>
<input id="recovery_code" name="recovery_code" required autocomplete="off">
<label for="password">رمز جدید (حداقل ۸ کاراکتر)</label>
<input id="password" name="password" type="password" minlength="8" required autocomplete="new-password">
<label for="confirm_password">تکرار رمز جدید</label>
<input id="confirm_password" name="confirm_password" type="password" minlength="8" required autocomplete="new-password">
<button type="submit">تغییر رمز عبور</button>
</form>
<a href="login.php">بازگشت به ورود</a>
</main>
</body>
</html>
