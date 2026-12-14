@echo off
setlocal
REM Pembungkus tipis: seluruh logika ada di tools\setup.php supaya tidak
REM terkena jebakan batch (mis. "composer" adalah composer.bat dan harus CALL).

set "ROOT=%~dp0"
cd /d "%ROOT%"

where php >nul 2>&1
if errorlevel 1 goto :no_php

php tools\setup.php %*
if errorlevel 1 goto :failed

endlocal
exit /b 0

:no_php
echo.
echo GAGAL: perintah "php" tidak dikenali di PATH.
echo   Opsi 1: tambahkan C:\xampp\php ke PATH, lalu buka ulang Command Prompt.
echo   Opsi 2: jalankan  C:\xampp\php\php.exe tools\setup.php
endlocal
exit /b 1

:failed
echo.
echo Setup belum selesai. Baca pesan di atas atau jalankan manual:
echo   php tools\setup.php
endlocal
exit /b 1
