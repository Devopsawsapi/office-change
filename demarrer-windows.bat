@echo off
cd /d "%~dp0"
where php >nul 2>nul || (echo PHP est introuvable. Installez PHP 8.1 ou plus, puis relancez. & pause & exit /b 1)
for %%i in (php.exe) do set "PHPDIR=%%~dp$PATH:i"
echo Ecran : http://localhost:8080/
echo Administration : http://localhost:8080/admin.php
start "" http://localhost:8080/admin.php
php -d extension_dir="%PHPDIR%ext" -d extension=pdo_sqlite -d extension=mbstring -S 0.0.0.0:8080 -t public
pause
