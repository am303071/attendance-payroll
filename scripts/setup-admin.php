<?php
declare(strict_types=1);

$directory = getenv('HOME') . '/.config/attendance-payroll';
$file = $directory . '/admin.json';

if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
    fwrite(STDERR, "خطا در ساخت پوشه تنظیمات.\n");
    exit(1);
}

if (is_file($file)) {
    fwrite(STDERR, "حساب مدیر قبلاً تنظیم شده است. فایل موجود بازنویسی نشد.\n");
    exit(1);
}

function readHidden(string $prompt): string
{
    echo $prompt;
    $hidden = function_exists('shell_exec')
        ? trim((string) shell_exec('stty -g 2>/dev/null'))
        : '';

    if ($hidden !== '') {
        shell_exec('stty -echo');
    }

    try {
        $value = trim((string) fgets(STDIN));
    } finally {
        if ($hidden !== '') {
            shell_exec('stty ' . escapeshellarg($hidden));
            echo "\n";
        }
    }

    return $value;
}

$username = trim((string) readline('نام کاربری مدیر را وارد کن: '));

if (!preg_match('/^[a-zA-Z0-9_.-]{4,40}$/', $username)) {
    fwrite(STDERR, "نام کاربری باید ۴ تا ۴۰ نویسه انگلیسی، عدد یا . _ - باشد.\n");
    exit(1);
}

$password = readHidden('رمز عبور (حداقل ۱۲ نویسه): ');

if (strlen($password) < 12) {
    fwrite(STDERR, "رمز عبور باید حداقل ۱۲ نویسه باشد.\n");
    exit(1);
}

$confirm = readHidden('تکرار رمز عبور: ');

if (!hash_equals($password, $confirm)) {
    fwrite(STDERR, "رمزها یکسان نیستند.\n");
    exit(1);
}

$data = [
    'username' => $username,
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
];

if (file_put_contents(
    $file,
    json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    LOCK_EX
) === false) {
    fwrite(STDERR, "خطا در ذخیره حساب مدیر.\n");
    exit(1);
}

chmod($file, 0600);
echo "حساب مدیر با موفقیت ساخته شد.\n";
echo "محل ذخیره تنظیمات خارج از پروژه است.\n";
