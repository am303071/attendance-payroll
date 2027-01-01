<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function requireAdmin(): void
{
    if (empty($_SESSION['admin_username'])) {
        header('Location: login.php');
        exit;
    }
}

function staffIsEligible(string $code): bool
{
    try {
        require_once __DIR__ . '/GoogleSheets.php';
        $config = require __DIR__ . '/../config/sheets.php';
        $client = new GoogleSheets(
            getenv('HOME') . '/.config/attendance-payroll/google-service-account.json',
            $config['spreadsheet_id']
        );
        $rows = $client->getValues("'پرسنل'!A2:R")['values'] ?? [];

        foreach ($rows as $row) {
            if (trim((string)($row[0] ?? '')) === $code) {
                $endDate = str_replace('/', '-', trim((string)($row[17] ?? '')));
                $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
                return trim((string)($row[7] ?? '')) === 'نیروی دائم فروشگاه'
                    && trim((string)($row[9] ?? '')) === 'فعال'
                    && ($endDate === '' || $endDate > $today);
            }
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

function requireStaff(): void
{
    $code = trim((string)($_SESSION['staff_code'] ?? ''));
    if ($code === '' || !staffIsEligible($code)) {
        unset($_SESSION['staff_code'], $_SESSION['staff_username']);
        header('Location: login.php');
        exit;
    }
}

function currentUserRole(): string
{
    if (!empty($_SESSION['admin_username'])) {
        return 'admin';
    }

    if (!empty($_SESSION['staff_code'])) {
        return 'staff';
    }

    return 'guest';
}
