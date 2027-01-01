<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';

if (!empty($_SESSION['admin_username'])) {
    header('Location: index.php');
    exit;
}
if (!empty($_SESSION['staff_code'])) {
    header('Location: staff.php');
    exit;
}

$configFile = getenv('HOME') . '/.config/attendance-payroll/admin.json';
$staffFile = getenv('HOME') . '/.config/attendance-payroll/staff.json';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $config = is_file($configFile)
        ? json_decode((string)file_get_contents($configFile), true)
        : null;

    if (
        is_array($config)
        && isset($config['username'], $config['password_hash'])
        && hash_equals((string)$config['username'], $username)
        && password_verify($password, (string)$config['password_hash'])
    ) {
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['admin_username'] = $username;
        header('Location: index.php');
        exit;
    }

    $staffData = is_file($staffFile)
        ? json_decode((string)file_get_contents($staffFile), true)
        : null;

    $staff = is_array($staffData)
        ? ($staffData['users'][$username] ?? null)
        : null;

    if (
        is_array($staff)
        && !empty($staff['active'])
        && isset($staff['staff_code'], $staff['password_hash'])
        && password_verify($password, (string)$staff['password_hash'])
        && staffIsEligible((string)$staff['staff_code'])
    ) {
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['staff_code'] = (string)$staff['staff_code'];
        $_SESSION['staff_username'] = $username;
        header('Location: staff.php');
        exit;
    }

    $error = 'نام کاربری یا رمز عبور اشتباه است.';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ورود | سامانه حضور و غیاب</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;font-family:Tahoma,Arial,sans-serif;color:#172033;padding:20px}
.panel{width:100%;max-width:390px;background:white;padding:28px;border-radius:18px;box-shadow:0 12px 35px #0f172a12}
h1{font-size:22px;margin:0 0 8px}
p{color:#64748b;font-size:14px;line-height:1.9}
label{display:block;margin:18px 0 8px;font-size:14px}
input{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font:inherit}
button{width:100%;margin-top:22px;padding:13px;border:0;border-radius:9px;background:#2563eb;color:white;font:inherit;cursor:pointer}
.error{color:#b91c1c;background:#fef2f2;padding:10px;border-radius:8px;font-size:13px}
a{display:block;margin-top:18px;color:#2563eb;text-align:center;text-decoration:none}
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
<h1>ورود به سامانه</h1>
<p>مدیر یا پرسنل، نام کاربری و رمز عبور خود را وارد کنید.</p>
<?php if ($error !== ''): ?>
<div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<form method="post" autocomplete="on">
<label for="username">نام کاربری</label>
<input id="username" name="username" autocomplete="username" required autofocus>
<label for="password">رمز عبور</label>
<input id="password" name="password" type="password" autocomplete="current-password" required>
<button type="submit">ورود</button>
</form>
<a href="recover.php">رمز عبور مدیر را فراموش کرده‌ام</a>
</main>
</body>
</html>
