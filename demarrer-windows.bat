@echo off
setlocal
cd /d "%~dp0"
where php >nul 2>nul || (echo PHP est introuvable. Installez PHP 8.1 ou plus, puis relancez. & pause & exit /b 1)
for %%i in (php.exe) do set "PHPDIR=%%~dp$PATH:i"
set "EXT="
for %%m in (pdo_sqlite mbstring openssl) do php -m 2>nul | findstr /i /x /c:"%%m" >nul || call set "EXT=%%EXT%% -d extension=%%m"
if defined EXT set "EXT=-d extension_dir="%PHPDIR%ext"%EXT%"
echo Ecran : http://localhost:8080/
echo Administration : http://localhost:8080/admin.php
start "" http://localhost:8080/admin.php
php %EXT% -S 0.0.0.0:8080 -t public
pause
