@echo off
setlocal
REM Setup Upload Center (Laravel 12) untuk Windows / XAMPP.
REM Jalankan di folder proyek:  setup.bat

echo [1/5] Memeriksa PHP...
php -v >nul 2>&1
if errorlevel 1 (
    echo   GAGAL: perintah "php" tidak dikenali.
    echo   Tambahkan C:\xampp\php ke PATH, atau pakai:
    echo     C:\xampp\php\php.exe artisan serve
    goto :error
)
php -r "exit(version_compare(PHP_VERSION, '8.2.0', '>=') ? 0 : 1);"
if errorlevel 1 (
    echo   GAGAL: Laravel 12 membutuhkan PHP 8.2+. Jalankan "php -v".
    goto :error
)

echo [2/5] Memeriksa Composer...
composer --version >nul 2>&1
if errorlevel 1 (
    echo   GAGAL: perintah "composer" tidak ditemukan.
    echo   Composer tidak termasuk dalam XAMPP. Unduh dari
    echo     https://getcomposer.org/download/
    echo   lalu jalankan Composer-Setup.exe dan buka ulang Command Prompt.
    goto :error
)

echo [3/5] Menyiapkan file .env...
if not exist .env (
    copy .env.example .env >nul
    echo   .env dibuat dari .env.example
) else (
    echo   .env sudah ada, dibiarkan.
)

echo [4/5] composer install  ^(membuat vendor\ dan vendor\autoload.php^)...
composer install --no-interaction
if errorlevel 1 (
    echo   GAGAL: composer install tidak selesai.
    echo   Periksa pesan di atas. Penyebab umum: ekstensi php.ini belum aktif
    echo   ^(zip, fileinfo, gd, mbstring, openssl^) atau koneksi internet terputus.
    echo   Coba ulang. Jika gagal pada "package:discover", jalankan:
    echo     composer install --no-scripts
    echo     php artisan package:discover
    goto :error
)

echo [5/5] Membuat APP_KEY...
php artisan key:generate --ansi
if errorlevel 1 (
    echo   GAGAL: artisan tidak bisa berjalan. Periksa pesan di atas.
    goto :error
)
php artisan config:clear --ansi

echo.
echo Selesai. Selanjutnya jalankan:
echo   php artisan serve
echo lalu buka http://127.0.0.1:8000 di browser.
echo.
echo Untuk mengizinkan upload 100 MB, sesuaikan C:\xampp\php\php.ini:
echo   upload_max_filesize = 100M
echo   post_max_size = 110M
echo   max_execution_time = 600
echo   memory_limit = 512M
endlocal
exit /b 0

:error
echo.
echo Setup berhenti. Perbaiki masalah di atas lalu jalankan setup.bat lagi.
endlocal
exit /b 1
