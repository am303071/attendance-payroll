# Attendance & Payroll Management System
### سامانه مدیریت حضور و غیاب، شیفت‌بندی و حقوق و دستمزد

A PHP-based workforce management application with Google Sheets integration, weekly shift scheduling, attendance records, staff self-service, and payroll reporting.

سامانه‌ای تحت وب برای مدیریت پرسنل، برنامه‌ریزی شیفت‌ها، ثبت حضور و غیاب، درخواست‌های پرسنلی و محاسبه و گزارش حقوق و دستمزد.

---

## Features | امکانات

### Workforce Management
- Personnel registration and management.
- Staff account management and authentication.
- Separate administrator and staff access.
- Staff self-service dashboard.

### Shift Scheduling
- Weekly shift schedule generation.
- Morning, evening, and long-shift planning.
- Minimum staffing constraints.
- Weekly days-off and leave considerations.
- Manual long-shift selection.
- Schedule preview, review, and publication.
- Shift-change and day-off requests.

### Attendance
- Daily attendance records.
- Recording employee check-in and check-out times by the shift supervisor.
- Attendance summaries and reports.


### Payroll
- Payroll calculation and preview.
- Monthly payroll reports.
- Attendance and work-time data integration.

Payroll results are intended for review and reporting. The application does not perform bank transfers or automatic salary payments.

### Technical Features
- PHP application with a modular code structure.
- Google Sheets integration for data storage.
- Responsive web interface.
- Progressive Web App (PWA) support.
- Session-based authentication.
- Password hashing for administrator credentials.

---

## Technology Stack

- PHP (tested with PHP 8.5.14)
- Google Sheets API
- Google service account authentication
- HTML, CSS, and JavaScript
- Progressive Web App technologies

Required PHP extensions:
- cURL
- JSON
- OpenSSL
- Session
- mbstring
- intl

The current Composer configuration has no external PHP package dependencies.

---

## Project Structure

    attendance-payroll/
    ├── app/
    │   ├── AttendanceCalculator.php
    │   ├── GoogleSheets.php
    │   ├── PayrollCalculator.php
    │   ├── ShiftScheduler.php
    │   └── auth.php
    ├── config/
    │   └── sheets.example.php
    ├── public/
    │   ├── assets/
    │   │   └── app-icon.svg
    │   ├── includes/
    │   │   └── sidebar.php
    │   ├── index.php
    │   ├── attendance.php
    │   ├── personnel.php
    │   ├── staff_accounts.php
    │   ├── requests.php
    │   ├── schedule_preview.php
    │   ├── shifts.php
    │   ├── staff.php
    │   ├── payroll.php
    │   ├── payroll_monthly.php
    │   ├── login.php
    │   ├── logout.php
    │   ├── recover.php
    │   ├── install-guide.html
    │   ├── manifest.webmanifest
    │   └── service-worker.js
    ├── scripts/
    │   └── setup-admin.php
    ├── composer.json
    ├── composer.lock
    ├── .gitignore
    ├── start-server.bat
    └── README.md

---

## Installation | راه‌اندازی

### 1. Requirements

Install PHP with the required extensions listed above and configure a web server.

نسخه PHP 8.5.14 برای توسعه و بررسی این نسخه استفاده شده است. فعال بودن افزونه‌های موردنیاز PHP ضروری است.

### 2. Configure Google Sheets

Create a Google Cloud service account and enable the Google Sheets API.

Share the target spreadsheet with the service account email address and grant the required editing permissions.

Copy the sample configuration:

    cp config/sheets.example.php config/sheets.php

Edit config/sheets.php and set your spreadsheet ID:

    <?php
    declare(strict_types=1);

    return [
        'spreadsheet_id' => 'YOUR_SPREADSHEET_ID',
    ];

The spreadsheet ID is the identifier in the Google Sheets URL.

### 3. Store Google credentials securely

Place the service account JSON file outside the project and outside the web document root:

    ~/.config/attendance-payroll/google-service-account.json

Never commit this file or share its contents.

### 4. Create the administrator account

Run:

    php scripts/setup-admin.php

Follow the prompts to create the administrator username and password.

The administrator configuration is stored outside the project:

    ~/.config/attendance-payroll/admin.json

The password is stored as a password hash.

The setup script does not overwrite an existing administrator configuration.

Use a strong password of at least 12 characters.

### 5. Configure the web server

Set the web server document root to the project's public/ directory.

Example local development server:

    php -S 127.0.0.1:8000 -t public

Open:

    http://127.0.0.1:8000

For production, use a properly configured web server with HTTPS.

Do not expose the project root, configuration files, credentials, or scripts through the web server.

---

## Security Notes | ملاحظات امنیتی

- Never commit config/sheets.php.
- Never commit Google service account credentials.
- Keep administrator configuration outside the project directory.
- Use HTTPS in production.
- Use strong, unique passwords.
- Restrict filesystem permissions on credential files.
- Configure the web server to serve only the public/ directory.
- Back up the Google spreadsheet and protect access to it.
- Do not use real employee data, credentials, or private operational information in public demonstrations.

The repository contains example configuration only. You must provide your own Google Cloud service account and spreadsheet.

---

## Operational Notes

- Attendance check-in and check-out times are recorded by the shift supervisor.
- Cash-register authorization is an operational staff permission, separate from attendance recording.
- Shift schedules should be reviewed before publication.
- Payroll previews and monthly reports should be checked before official payroll processing.

---

## Development and Validation

To check PHP syntax, run:

    find app public scripts config -type f -name '*.php' -print0 | xargs -0 -n1 php -l

The project has been syntax-checked with PHP 8.5.14.

---

## وضعیت پروژه

این مخزن نسخه‌ای برای معرفی ساختار و قابلیت‌های سامانه است.

برای اجرای واقعی، باید تنظیمات اختصاصی Google Sheets، اعتبارنامه حساب سرویس و حساب مدیر را ایجاد کنید.

---

# نسخه فارسی

## معرفی

سامانه مدیریت حضور و غیاب و حقوق و دستمزد، یک برنامه تحت وب مبتنی بر PHP است که برای مدیریت عملیات پرسنلی و برنامه‌ریزی نیروی انسانی طراحی شده است.

## قابلیت‌ها

- مدیریت اطلاعات پرسنل و حساب‌های کاربری
- تفکیک دسترسی مدیر و پرسنل
- برنامه‌ریزی هفتگی شیفت‌های صبح، عصر و لانگ
- در نظر گرفتن حداقل نیروی موردنیاز و محدودیت‌های برنامه‌ریزی
- ثبت و بررسی درخواست‌های جابه‌جایی شیفت، آف و مرخصی
- ثبت ساعت ورود و خروج توسط سرپرست شیفت
- مشاهده برنامه کاری و درخواست‌های پرسنل
- پیش‌نمایش محاسبه حقوق و دستمزد
- گزارش ماهانه حقوق و کارکرد
- اتصال به Google Sheets
- رابط کاربری واکنش‌گرا و پشتیبانی از PWA

## روش ثبت حضور و غیاب

ثبت ساعت ورود و خروج توسط سرپرست هر شیفت انجام می‌شود.


## فناوری‌ها

- PHP
- Google Sheets API
- HTML
- CSS
- JavaScript
- Progressive Web App

## مراحل راه‌اندازی

۱. نصب PHP و افزونه‌های موردنیاز.

۲. فعال‌سازی Google Sheets API.

۳. ساخت فایل تنظیمات محلی config/sheets.php از روی فایل نمونه.

۴. قرار دادن اعتبارنامه حساب سرویس گوگل خارج از پوشه پروژه.

۵. ساخت حساب مدیر با اجرای scripts/setup-admin.php.

۶. تنظیم ریشه وب‌سرور روی پوشه public/.

۷. استفاده از HTTPS برای استقرار عملیاتی.

## نکات امنیتی

اطلاعات واقعی پرسنل، رمزهای عبور، فایل اعتبارنامه گوگل و تنظیمات اختصاصی نباید در مخزن عمومی قرار بگیرند.

برای استقرار عملیاتی استفاده از HTTPS و محدودسازی دسترسی فایل‌ها ضروری است.

---

## License | مجوز

This project is licensed under the **MIT License**. You are free to use, copy, modify, merge, publish, distribute, sublicense, and sell copies of the software, subject to the conditions stated in the `LICENSE` file.

Copyright (c) 2027 ALIREZA MOSLEMI

این پروژه تحت مجوز MIT منتشر می‌شود. استفاده، تغییر، توزیع و استفاده تجاری از نرم‌افزار با رعایت شرایط درج‌شده در فایل `LICENSE` مجاز است.
