@echo off
setlocal
REM Jalankan Marketplace Sales Management System dengan persiapan otomatis:
REM   - buat vendor\ bila belum ada (composer install)
REM   - buat .env + APP_KEY bila belum ada
REM   - nyalakan server di http://127.0.0.1:8000
REM
REM Pakai:  serve.bat        (port 8000)
REM         serve.bat 8080   (port lain)

set "ROOT=%~dp0"
cd /d "%ROOT%"

where php >nul 2>&1
if errorlevel 1 goto :no_php

php serve.php %*
if errorlevel 1 goto :failed

endlocal
exit /b 0

:no_php
echo.
echo GAGAL: perintah "php" tidak dikenali di PATH.
echo   Tambahkan C:\xampp\php ke PATH, lalu buka ulang Command Prompt.
echo   Atau jalankan:  C:\xampp\php\php.exe serve.php
endlocal
exit /b 1

:failed
echo.
echo Server tidak berjalan. Baca pesan di atas.
endlocal
exit /b 1
