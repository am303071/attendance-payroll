<?php
$currentPage = basename($_SERVER['PHP_SELF']);

$menuItems = [
    'index.php' => ['⌂', 'داشبورد گزارشات'],
    'personnel.php' => ['♙', 'مدیریت پرسنل'],
    'staff_accounts.php' => ['🔐', 'حساب‌های ورود پرسنل'],
    'shifts.php' => ['◷', 'برنامه‌ریزی شیفت‌ها'],
    'schedule_preview.php' => ['▦', 'پیش‌نمایش برنامه هفتگی'],
    'requests.php' => ['📋', 'مدیریت درخواست‌ها'],
    'attendance.php' => ['✓', 'ثبت کارکرد'],
    'payroll.php' => ['＄', 'حقوق و دستمزد'],
    'payroll_monthly.php' => ['▤', 'گزارش ماهانه حقوق'],
];
?>
<style>
#appMenuToggle{position:fixed;top:12px;right:12px;z-index:1001;border:0;border-radius:9px;padding:9px 13px;background:#17324d;color:#fff;font-size:23px;cursor:pointer}
#appMenuBackdrop{position:fixed;inset:0;z-index:1002;background:rgba(0,0,0,.5);opacity:0;visibility:hidden;transition:.25s}
#appSidebar{position:fixed;top:0;right:0;bottom:0;z-index:1003;width:260px;max-width:85vw;overflow-y:auto;padding:22px 16px;box-sizing:border-box;background:#17324d;color:white;transform:translateX(105%);transition:transform .25s ease;direction:rtl}
body.app-menu-open #appMenuBackdrop{opacity:1;visibility:visible}
body.app-menu-open #appSidebar{transform:translateX(0)}
#appMenuClose{display:block;margin-right:auto;margin-bottom:18px;border:0;background:transparent;color:white;font-size:30px;cursor:pointer}
.app-sidebar-brand{font-size:19px;font-weight:bold;margin-bottom:25px}
#appSidebar a{display:block;color:#e7edf4;text-decoration:none;padding:12px 10px;margin:5px 0;border-radius:8px}
#appSidebar a:hover,#appSidebar a.active{background:#315575;color:white}
</style>

<button type="button" id="appMenuToggle" aria-label="باز کردن منو">☰</button>
<div id="appMenuBackdrop"></div>

<aside id="appSidebar">
    <button type="button" id="appMenuClose" aria-label="بستن منو">×</button>
    <div class="app-sidebar-brand">سیستم حضور و غیاب</div>
    <nav>
        <?php foreach ($menuItems as $file => $item): ?>
            <a href="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>"
               class="<?= $currentPage === $file ? 'active' : '' ?>">
                <?= $item[0] . ' ' . htmlspecialchars($item[1], ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>

<script>
(function () {
    const toggle = document.getElementById('appMenuToggle');
    const close = document.getElementById('appMenuClose');
    const backdrop = document.getElementById('appMenuBackdrop');

    if (!toggle || !close || !backdrop) return;

    function setMenu(open) {
        document.body.classList.toggle('app-menu-open', open);
    }

    toggle.addEventListener('click', function () { setMenu(true); });
    close.addEventListener('click', function () { setMenu(false); });
    backdrop.addEventListener('click', function () { setMenu(false); });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') setMenu(false);
    });
})();
</script>
