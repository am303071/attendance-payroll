<?php

declare(strict_types=1);
require_once __DIR__ . "/../app/auth.php";
requireAdmin();

function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}


header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/../app/GoogleSheets.php';

$dashboardStats = [
    'personnel' => '—',
    'shifts' => '—',
    'attendance' => '—',
    'status' => 'نامشخص',
    'status_note' => 'اطلاعات در دسترس نیست',
];

try {
    $config = require __DIR__ . '/../config/sheets.php';
    $client = new GoogleSheets(
        getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
        $config['spreadsheet_id']
    );

    $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $todayString = $today->format('Y-m-d');

    $people = $client->getValues("'پرسنل'!A2:R")['values'] ?? [];
    $personnelCount = 0;

    foreach ($people as $person) {
        $code = trim((string)($person[0] ?? ''));
        $status = trim((string)($person[9] ?? ''));
        $type = trim((string)($person[7] ?? ''));
        $endDate = str_replace('/', '-', trim((string)($person[17] ?? '')));

        if (
            $code !== '' &&
            $status === 'فعال' &&
            $type === 'نیروی دائم فروشگاه' &&
            ($endDate === '' || $endDate > $todayString)
        ) {
            $personnelCount++;
        }
    }

    $shifts = $client->getValues("'برنامه شیفت ها'!A2:R")['values'] ?? [];
    $shiftCount = 0;

    foreach ($shifts as $shift) {
        if (
            trim((string)($shift[1] ?? '')) === $todayString &&
            trim((string)($shift[7] ?? '')) !== 'لغو شده'
        ) {
            $shiftCount++;
        }
    }

    $attendance = $client->getValues("'کارکرد روزانه'!A2:T")['values'] ?? [];

    $calendar = IntlCalendar::createInstance(
        new DateTimeZone('Asia/Tehran'),
        'fa_IR@calendar=persian'
    );

    if (!$calendar) {
        throw new RuntimeException('تقویم شمسی در دسترس نیست.');
    }

    $year = $calendar->get(IntlCalendar::FIELD_YEAR);
    $month = $calendar->get(IntlCalendar::FIELD_MONTH);

    $calendar->clear();
    $calendar->setDateTime($year, $month, 1, 0, 0, 0);
    $startMillis = $calendar->getTime();

    $calendar->add(IntlCalendar::FIELD_MONTH, 1);
    $nextMillis = $calendar->getTime();

    if ($startMillis === false || $nextMillis === false) {
        throw new RuntimeException('بازه ماه جاری قابل محاسبه نیست.');
    }

    $startDate = (new DateTimeImmutable('@' . (int)($startMillis / 1000)))
        ->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d');

    $nextMonthDate = (new DateTimeImmutable('@' . (int)($nextMillis / 1000)))
        ->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d');

    $attendanceCount = 0;

    foreach ($attendance as $record) {
        $date = trim((string)($record[1] ?? ''));
        $code = trim((string)($record[2] ?? ''));

        if ($code !== '' && $date >= $startDate && $date < $nextMonthDate) {
            $attendanceCount++;
        }
    }

    $dashboardStats = [
        'personnel' => number_format($personnelCount),
        'shifts' => number_format($shiftCount),
        'attendance' => number_format($attendanceCount),
        'status' => 'فعال',
        'status_note' => 'اتصال به Google Sheets برقرار است',
    ];
} catch (Throwable $e) {
    $dashboardStats['status_note'] = 'خطا در دریافت اطلاعات';
}

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>داشبورد | سامانه حضور و غیاب</title>
<style>
:root {
    --primary: #2457d6;
    --primary-dark: #173b94;
    --bg: #f5f7fb;
    --surface: #fff;
    --text: #182230;
    --muted: #718096;
    --border: #e6eaf1;
    --green: #16865b;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: Tahoma, Arial, sans-serif;
    background: var(--bg);
    color: var(--text);
    line-height: 1.9;
}
a { color: inherit; text-decoration: none; }
.layout { min-height: 100vh; }
@media (min-width: 850px) {
    .layout { display: grid; grid-template-columns: 235px minmax(0, 1fr); transition: grid-template-columns .25s ease; }
    .layout.sidebar-collapsed { grid-template-columns: 0 minmax(0, 1fr); }
    .layout.sidebar-collapsed .sidebar { padding-left: 0; padding-right: 0; overflow: hidden; }
}
.sidebar-toggle {
    border: 1px solid rgba(255,255,255,.3);
    background: rgba(255,255,255,.12);
    color: #fff;
    border-radius: 9px;
    width: 40px;
    height: 40px;
    font-size: 22px;
    cursor: pointer;
    flex-shrink: 0;
}
.sidebar-toggle:hover { background: rgba(255,255,255,.22); }

.sidebar {
    background: #172b4d;
    color: #fff;
    padding: 24px 16px;
}
.brand {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 8px 25px;
    border-bottom: 1px solid #344665;
}
.brand-icon {
    width: 45px;
    height: 45px;
    display: grid;
    place-items: center;
    border-radius: 14px;
    background: #315bd7;
    font-size: 23px;
}
.brand strong { display: block; font-size: 15px; }
.brand small { color: #bac8df; font-size: 11px; }
.menu-title {
    color: #9eafca;
    font-size: 11px;
    padding: 22px 12px 8px;
}
.menu {
    display: grid;
    gap: 7px;
}
.menu a {
    display: block;
    padding: 10px 12px;
    border-radius: 9px;
    color: #dce5f4;
    font-size: 13px;
}
.menu a.active, .menu a:hover {
    background: #2b4165;
    color: #fff;
}
.content { min-width: 0; }
.topbar {
    position: relative;
    overflow: hidden;
    background: linear-gradient(115deg, #142544 0%, #203e70 65%, #2857a4 100%);
    color: #fff;
    border-bottom: 4px solid #d5ad62;
    padding: 20px 28px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    box-shadow: 0 5px 18px #14254424;
}
.topbar::before {
    content: "";
    position: absolute;
    width: 190px;
    height: 190px;
    border: 1px solid #ffffff16;
    border-radius: 50%;
    left: 24%;
    top: -125px;
}
.topbar .brand-title {
    display: flex;
    align-items: center;
    gap: 14px;
    position: relative;
}
.topbar .brand-mark {
    width: 49px;
    height: 49px;
    display: grid;
    place-items: center;
    border: 1px solid #d5ad6280;
    border-radius: 14px;
    background: #ffffff12;
    color: #f0cf91;
    font-size: 25px;
    font-weight: bold;
}
.topbar .brand-name {
    display: block;
    font-size: 21px;
    font-weight: bold;
    letter-spacing: -.4px;
}
.topbar .brand-subtitle {
    display: block;
    color: #c6d4e9;
    font-size: 11px;
    margin-top: 3px;
}
.topbar .user {
    background: #ffffff16;
    border: 1px solid #ffffff30;
    color: #fff;
}
.topbar .logout-link {
    display: inline-block;
    padding: 9px 15px;
    background: #ffffff;
    color: #203e70;
    border-radius: 9px;
    text-decoration: none;
    font-weight: bold;
    font-size: 12px;
}
@media (max-width: 600px) {
    .topbar { padding: 16px; align-items: flex-start; flex-direction: column; }
    .topbar .brand-name { font-size: 18px; }
    .topbar .brand-mark { width: 43px; height: 43px; }
}
.topbar small { color: var(--muted); }
.user {
    background: #edf2ff;
    color: var(--primary-dark);
    border-radius: 10px;
    padding: 7px 12px;
    font-size: 12px;
    white-space: nowrap;
}
main { padding: 24px; max-width: 1200px; margin: auto; }
.welcome {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 22px;
}
h1 { font-size: 23px; margin: 0; }
.subtitle { color: var(--muted); font-size: 13px; margin: 5px 0 0; }
.button {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    background: var(--primary);
    color: #fff;
    border-radius: 10px;
    padding: 10px 15px;
    font: inherit;
    font-size: 13px;
}
.section-title {
    font-size: 16px;
    margin: 26px 0 13px;
}
.stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}
.stat, .panel, .module {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 14px;
}
.stat { padding: 18px; }
.stat-label { color: var(--muted); font-size: 12px; }
.stat-value { font-size: 25px; font-weight: bold; margin-top: 5px; }
.stat-foot { color: var(--muted); font-size: 11px; margin-top: 5px; }
.stat-icon {
    width: 38px;
    height: 38px;
    display: grid;
    place-items: center;
    background: #edf2ff;
    border-radius: 11px;
    margin-bottom: 10px;
    font-size: 19px;
}
.modules {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}
.module {
    padding: 18px;
    transition: border-color .15s, transform .15s;
}
.module:hover { border-color: #9bb5fa; transform: translateY(-2px); }
.module-icon {
    width: 44px;
    height: 44px;
    display: grid;
    place-items: center;
    background: #edf2ff;
    border-radius: 12px;
    font-size: 22px;
    margin-bottom: 12px;
}
.module h3 { margin: 0; font-size: 15px; }
.module p { color: var(--muted); font-size: 12px; margin: 7px 0 12px; }
.module-link { color: var(--primary); font-size: 12px; }
.panel { padding: 20px; margin-top: 20px; }
.panel h2 { font-size: 15px; margin: 0 0 8px; }
.panel p { color: var(--muted); font-size: 12px; margin: 0; }
.notice {
    background: #fff8e7;
    border: 1px solid #f4dfad;
    color: #795717;
    padding: 12px 14px;
    border-radius: 10px;
    font-size: 12px;
    margin-top: 18px;
}
footer {
    padding: 20px 24px;
    text-align: center;
    color: var(--muted);
    font-size: 11px;
}
@media (min-width: 850px) {
    .layout { display: grid; grid-template-columns: 235px minmax(0, 1fr); }
    .sidebar { min-height: 100vh; }
    .content { min-width: 0; }
}
@media (max-width: 849px) {
    .layout { display: block; }
    .sidebar {
        position: fixed;
        inset: 0;
        width: 100%;
        min-height: 100vh;
        min-height: 100dvh;
        z-index: 200;
        overflow-y: auto;
        padding: 24px !important;
        box-shadow: none;
        transform: translateX(100%);
        transition: transform .3s ease;
    }
    .layout:not(.sidebar-collapsed) .sidebar {
        transform: translateX(0);
        box-shadow: 0 0 0 100vmax rgba(0,0,0,.55);
    }
    .layout.sidebar-collapsed .sidebar {
        transform: translateX(100%);
        pointer-events: none;
    }
    .sidebar-close {
        display: block;
        margin: 0 0 24px auto;
        width: 44px;
        height: 44px;
        border: 1px solid #526789;
        border-radius: 12px;
        background: #263f65;
        color: white;
        font-size: 28px;
        cursor: pointer;
    }
    .content { width: 100%; }
    .menu { grid-template-columns: 1fr; gap: 10px; }
    .menu a { text-align: right; padding: 14px; font-size: 14px; }
    main { padding: 17px 13px; }
    .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .modules { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 420px) {
    h1 { font-size: 19px; }
    .welcome { align-items: flex-start; flex-direction: column; }
    .modules { grid-template-columns: 1fr; }
    .topbar { padding: 12px; }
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
<div class="layout">
    <aside class="sidebar">
        <button type="button" class="sidebar-close" id="sidebarClose" aria-label="بستن منو">×</button>
        <div class="brand">
            <div class="brand-icon">◷</div>
            <div>
                <strong>منابع انسانی مارلیک ۵</strong>
                <small>مدیریت کارکنان و کارکرد</small>
            </div>
        </div>

        <div class="menu-title">منوی اصلی</div>
        <nav class="menu">
            <a class="active" href="index.php">⌂ داشبورد گزارشات</a>
            <a href="personnel.php">♙ مدیریت پرسنل</a>
            <a href="staff_accounts.php">🔐 حساب‌های ورود پرسنل</a>
            <a href="shifts.php">◷ برنامه‌ریزی شیفت‌ها</a>
            <a href="schedule_preview.php">▦ پیش‌نمایش برنامه هفتگی</a>
            <a href="requests.php">📋 مدیریت درخواست‌ها</a>
            <a href="attendance.php">✓ ثبت کارکرد</a>
            <a href="payroll.php">＄ حقوق و دستمزد</a>
            <a href="payroll_monthly.php">▤ گزارش ماهانه حقوق</a>
            <a href="#reports">▤ گزارش‌ها</a>
        </nav>
    </aside>

    <div class="content">
        <header class="topbar">
            <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="باز و بسته کردن منو" aria-expanded="true">☰</button>
            <div class="brand-title">
                <div class="brand-mark">۵</div>
                <div>
                    <strong class="brand-name">منابع انسانی مارلیک ۵</strong>
                    <small class="brand-subtitle">سامانه مدیریت پرسنل، شیفت‌ها و کارکرد</small>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;position:relative">
                <span class="user">مدیر سامانه</span>
                <a href="logout.php" class="logout-link">خروج از حساب</a>
            </div>
        </header>

        <main>


            <section class="stats">
                <article class="stat">
                    <div class="stat-icon">♙</div>
                    <div class="stat-label">پرسنل فعال</div>
                    <div class="stat-value"><?= h($dashboardStats['personnel']) ?></div>
                    <div class="stat-foot">نیروهای دائم فعال فروشگاه</div>
                </article>
                <article class="stat">
                    <div class="stat-icon">◷</div>
                    <div class="stat-label">شیفت‌های امروز</div>
                    <div class="stat-value"><?= h($dashboardStats['shifts']) ?></div>
                    <div class="stat-foot">شیفت‌های لغونشده امروز</div>
                </article>
                <article class="stat">
                    <div class="stat-icon">✓</div>
                    <div class="stat-label">کارکرد ماه جاری</div>
                    <div class="stat-value"><?= h($dashboardStats['attendance']) ?></div>
                    <div class="stat-foot">تعداد رکوردهای ثبت‌شده در ماه شمسی</div>
                </article>
                <article class="stat">
                    <div class="stat-icon">▤</div>
                    <div class="stat-label">وضعیت کلی سامانه</div>
                    <div class="stat-value"><?= h($dashboardStats['status']) ?></div>
                    <div class="stat-foot"><?= h($dashboardStats['status_note']) ?></div>
                </article>
            </section>

            <section class="panel">
                <h2>مرحله فعلی پروژه</h2>
                <p>اتصال به Google Sheets آماده است. در گام بعد، فرم عملی ثبت شیفت‌ها را می‌سازیم و به شیت «برنامه شیفت ها» متصل می‌کنیم.</p>
            </section>

            <div class="notice">
                توجه: این داشبورد فعلاً رابط کاربری است؛ اعداد و منوها تا زمان پیاده‌سازی فرم‌ها و گزارش‌ها، داده عملیاتی نمایش نمی‌دهند.
            </div>
        </main>

        <footer>سامانه حضور و غیاب و حقوق و دستمزد</footer>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const layout = document.querySelector('.layout');
    const toggle = document.getElementById('sidebarToggle');
    const close = document.getElementById('sidebarClose');

    if (!layout || !toggle || !close) return;

    function closeSidebar() {
        layout.classList.add('sidebar-collapsed');
        toggle.setAttribute('aria-expanded', 'false');
    }

    function openSidebar() {
        layout.classList.remove('sidebar-collapsed');
        toggle.setAttribute('aria-expanded', 'true');
    }

    closeSidebar();

    toggle.addEventListener('click', function () {
        if (layout.classList.contains('sidebar-collapsed')) {
            openSidebar();
        } else {
            closeSidebar();
        }
    });

    close.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeSidebar();
    });
});
</script>
</body>
</html>
