<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/PayrollCalculator.php';

requireAdmin();

if (empty($_SESSION['payroll_csrf'])) {
    $_SESSION['payroll_csrf'] = bin2hex(random_bytes(32));
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tomanInput(string $key, string $default = '0'): string
{
    return trim((string)($_POST[$key] ?? $default));
}

$result = null;
$error = null;

$fields = [
    'personnel_code' => trim((string)($_POST['personnel_code'] ?? 'PM0002')),
    'base_salary_toman' => tomanInput('base_salary_toman', '25000000'),
    'overtime_minutes' => tomanInput('overtime_minutes'),
    'overtime_rate_toman_per_hour' => tomanInput('overtime_rate_toman_per_hour'),
    'overtime_approved' => isset($_POST['overtime_approved']),
    'underwork_minutes' => tomanInput('underwork_minutes'),
    'underwork_rate_toman_per_hour' => tomanInput('underwork_rate_toman_per_hour'),
    'bonuses_toman' => tomanInput('bonuses_toman'),
    'bonuses_approved' => isset($_POST['bonuses_approved']),
    'penalties_toman' => tomanInput('penalties_toman'),
    'penalties_approved' => isset($_POST['penalties_approved']),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals((string)$_SESSION['payroll_csrf'], $csrf)) {
        $error = 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.';
    } else {
        try {
            $result = PayrollCalculator::calculate([
                'personnel_code' => $fields['personnel_code'],
                'base_salary_toman' => $fields['base_salary_toman'],
                'overtime_minutes' => $fields['overtime_minutes'],
                'overtime_rate_toman_per_hour' => $fields['overtime_rate_toman_per_hour'],
                'overtime_approved' => $fields['overtime_approved'],
                'underwork_minutes' => $fields['underwork_minutes'],
                'underwork_rate_toman_per_hour' => $fields['underwork_rate_toman_per_hour'],
                'bonuses_toman' => $fields['bonuses_toman'],
                'bonuses_approved' => $fields['bonuses_approved'],
                'penalties_toman' => $fields['penalties_toman'],
                'penalties_approved' => $fields['penalties_approved'],
            ]);
        } catch (Throwable $e) {
            $error = 'اطلاعات واردشده معتبر نیست. کد پرسنلی، مبالغ و تعداد دقیقه‌ها را بررسی کنید.';
        }
    }
}

function tomanNumber(mixed $value): string
{
    return number_format((float)$value, 0, '.', ',');
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>پیش‌نمایش حقوق و دستمزد</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #f4f6fa;
            color: #172033;
            font-family: Tahoma, Arial, sans-serif;
            line-height: 1.8;
        }
        .container { width: min(1100px, 94%); margin: 28px auto; }
        .top {
            display: flex; justify-content: space-between; align-items: center;
            gap: 12px; flex-wrap: wrap; margin-bottom: 20px;
        }
        h1 { font-size: 24px; margin: 0; }
        h2 { font-size: 17px; margin: 0 0 16px; }
        .card {
            background: #fff; border: 1px solid #e1e6ef; border-radius: 14px;
            padding: 22px; margin-bottom: 18px;
        }
        .notice {
            background: #fff8e7; border: 1px solid #f0d99b; border-radius: 10px;
            padding: 12px 16px; margin-bottom: 18px;
        }
        .grid {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
        }
        label { display: block; font-size: 13px; font-weight: bold; margin-bottom: 5px; }
        input[type="text"], input[type="number"] {
            width: 100%; min-width: 0; padding: 10px 11px;
            border: 1px solid #ccd4e0; border-radius: 8px; font: inherit;
            background: #fff;
        }
        .check {
            display: flex; align-items: center; gap: 8px; margin-top: 28px;
            font-size: 13px;
        }
        .check input { width: 18px; height: 18px; }
        .actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 20px; }
        button, .link {
            display: inline-block; border: 0; border-radius: 8px; padding: 10px 17px;
            font: inherit; text-decoration: none; cursor: pointer;
        }
        button { color: #fff; background: #2458c6; }
        .link { color: #26364d; background: #edf1f7; }
        .error { background: #fff0f0; color: #9b1c1c; padding: 12px; border-radius: 8px; }
        .summary {
            background: #edf7f0; border: 1px solid #c6e7d0; border-radius: 12px;
            padding: 18px; margin-bottom: 16px;
        }
        .amount { font-size: 28px; font-weight: bold; }
        .muted { color: #647087; font-size: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: right; padding: 10px 8px; border-bottom: 1px solid #e8ebf1; }
        th { color: #526078; font-size: 13px; }
        td:last-child { font-weight: bold; white-space: nowrap; }
        @media (max-width: 760px) {
            .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .card { padding: 15px; }
            h1 { font-size: 20px; }
        }
        @media (max-width: 460px) {
            .grid { grid-template-columns: 1fr; }
            .check { margin-top: 8px; }
            .amount { font-size: 23px; }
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
<main class="container">
    <div class="top">
        <h1>پیش‌نمایش حقوق و دستمزد</h1>
        <a class="link" href="index.php">بازگشت به داشبورد</a>
    </div>

    <div class="notice">
        <strong>حالت پیش‌نمایش:</strong>
        تمام مبالغ این صفحه به تومان هستند. محاسبات فقط در همین صفحه انجام می‌شوند؛
        هیچ اطلاعاتی در Google Sheets ذخیره یا نهایی نمی‌شود.
    </div>

    <?php if ($error !== null): ?>
        <div class="card error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" class="card">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['payroll_csrf']) ?>">

        <h2>اطلاعات حقوق و کارکرد</h2>
        <div class="grid">
            <div>
                <label for="personnel_code">کد پرسنلی</label>
                <select id="personnel_code" name="personnel_code" required>
                    <?php foreach (['PM0001', 'PM0002', 'PM0003', 'PM0004', 'PM0005', 'PM0006', 'PM0007'] as $code): ?>
                        <option value="<?= h($code) ?>" <?= $fields['personnel_code'] === $code ? 'selected' : '' ?>>
                            <?= h($code) ?><?= $code === 'PM0001' ? ' — سرپرست' : ($code === 'PM0007' ? ' — مستثنا از حقوق' : '') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="base_salary_toman">حقوق پایه ماهانه (تومان)</label>
                <input id="base_salary_toman" name="base_salary_toman" type="number"
                       min="0" step="1" required value="<?= h($fields['base_salary_toman']) ?>">
            </div>
            <div>
                <label for="overtime_minutes">دقایق اضافه‌کاری محاسبه‌شده</label>
                <input id="overtime_minutes" name="overtime_minutes" type="number"
                       min="0" step="1" required value="<?= h($fields['overtime_minutes']) ?>">
            </div>
            <div>
                <label for="overtime_rate_toman_per_hour">نرخ اضافه‌کاری (تومان/ساعت)</label>
                <input id="overtime_rate_toman_per_hour" name="overtime_rate_toman_per_hour"
                       type="number" min="0" step="1" required
                       value="<?= h($fields['overtime_rate_toman_per_hour']) ?>">
                <label class="check">
                    <input type="checkbox" name="overtime_approved" value="1"
                        <?= $fields['overtime_approved'] ? 'checked' : '' ?>>
                    اضافه‌کاری تأیید شده است
                </label>
            </div>
            <div>
                <label for="underwork_minutes">دقایق کم‌کاری</label>
                <input id="underwork_minutes" name="underwork_minutes" type="number"
                       min="0" step="1" required value="<?= h($fields['underwork_minutes']) ?>">
            </div>
            <div>
                <label for="underwork_rate_toman_per_hour">نرخ کم‌کاری (تومان/ساعت)</label>
                <input id="underwork_rate_toman_per_hour" name="underwork_rate_toman_per_hour"
                       type="number" min="0" step="1" required
                       value="<?= h($fields['underwork_rate_toman_per_hour']) ?>">
            </div>
            <div>
                <label for="bonuses_toman">مبلغ پاداش (تومان)</label>
                <input id="bonuses_toman" name="bonuses_toman" type="number"
                       min="0" step="1" required value="<?= h($fields['bonuses_toman']) ?>">
                <label class="check">
                    <input type="checkbox" name="bonuses_approved" value="1"
                        <?= $fields['bonuses_approved'] ? 'checked' : '' ?>>
                    پاداش تأیید شده است
                </label>
            </div>
            <div>
                <label for="penalties_toman">مبلغ جریمه (تومان)</label>
                <input id="penalties_toman" name="penalties_toman" type="number"
                       min="0" step="1" required value="<?= h($fields['penalties_toman']) ?>">
                <label class="check">
                    <input type="checkbox" name="penalties_approved" value="1"
                        <?= $fields['penalties_approved'] ? 'checked' : '' ?>>
                    جریمه تأیید شده است
                </label>
            </div>
        </div>

        <div class="actions">
            <button type="submit">محاسبه پیش‌نمایش</button>
            <a class="link" href="payroll.php">پاک کردن نتیجه و شروع مجدد</a>
        </div>
    </form>

    <?php if (is_array($result)): ?>
        <section class="card" aria-live="polite">
            <h2>نتیجه محاسبه</h2>

            <?php if (!empty($result['excluded_from_payroll'])): ?>
                <div class="summary">
                    <div>وضعیت حقوق و دستمزد <?= h($result['personnel_code']) ?></div>
                    <div class="amount">مستثنا از محاسبه حقوق</div>
                    <div class="muted"><?= h($result['exclusion_reason']) ?></div>
                </div>
                <p class="muted">برای این کد، هیچ مبلغی به‌عنوان حقوق قابل پرداخت محاسبه نمی‌شود.</p>
            <?php else: ?>
            <div class="summary">
                <div>مبلغ نهایی قابل پرداخت برای <?= h($result['personnel_code']) ?></div>
                <div class="amount"><?= h(tomanNumber($result['net_payable_toman'])) ?> تومان</div>
                <div class="muted">
                    <?= $result['fixed_salary']
                        ? 'حقوق ثابت: کم‌کاری و اضافه‌کاری بر حقوق پایه اثر ندارند.'
                        : 'نتیجه بر اساس اطلاعات واردشده و وضعیت تأیید اقلام محاسبه شده است.' ?>
                </div>
            </div>

            <table>
                <tbody>
                <tr><th>حقوق پایه</th><td><?= h(tomanNumber($result['base_salary_toman'])) ?> تومان</td></tr>
                <tr><th>اضافه‌کاری تأییدشده (<?= h($result['overtime_minutes_calculated']) ?> دقیقه)</th>
                    <td><?= h(tomanNumber($result['overtime_amount_toman'])) ?> تومان</td></tr>
                <tr><th>کسری کم‌کاری</th>
                    <td><?= h(tomanNumber($result['underwork_deduction_toman'])) ?> تومان</td></tr>
                <tr><th>پاداش اعمال‌شده</th>
                    <td><?= h(tomanNumber($result['approved_bonus_toman'])) ?> تومان</td></tr>
                <tr><th>جریمه اعمال‌شده</th>
                    <td><?= h(tomanNumber($result['approved_penalty_toman'])) ?> تومان</td></tr>
                <tr><th>مبلغ نهایی</th>
                    <td><?= h(tomanNumber($result['net_payable_toman'])) ?> تومان</td></tr>
                </tbody>
            </table>
            <p class="muted">این نتیجه پیش‌نمایش است و در هیچ شیتی ثبت نشده است.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const personnel = document.getElementById('personnel_code');
    const base = document.getElementById('base_salary_toman');
    const overtime = document.getElementById('overtime_rate_toman_per_hour');
    const underwork = document.getElementById('underwork_rate_toman_per_hour');

    const rates = {
        PM0001: { base: 40000000, overtime: 0, underwork: 0 },
        PM0002: { base: 25000000, overtime: 120000, underwork: 130000 },
        PM0003: { base: 22897000, overtime: 106000, underwork: 107000 },
        PM0004: { base: 22880000, overtime: 103000, underwork: 104000 },
        PM0005: { base: 15000000, overtime: 94000, underwork: 95000 },
        PM0006: { base: 22800000, overtime: 103000, underwork: 104000 },
        PM0007: { base: 0, overtime: 0, underwork: 0 }
    };

    function updatePersonnelFields() {
        const item = rates[personnel.value];
        if (!item) return;
        base.value = item.base;
        overtime.value = item.overtime;
        underwork.value = item.underwork;
    }

    personnel.addEventListener('change', updatePersonnelFields);
});
</script>

</body>
</html>
