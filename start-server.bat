@echo off
where php >nul 2>&1
if errorlevel 1 (
    echo PHP was not found. Install PHP and add it to PATH.
    pause
    exit /b 1
)
cd /d "%~dp0"
php -S 127.0.0.1:8000 -t public
pause
