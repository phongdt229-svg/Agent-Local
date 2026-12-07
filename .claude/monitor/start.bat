@echo off
chcp 65001 >nul
rem Bang dieu khien agent - chay tu bat ky dau
cd /d "%~dp0..\.."
where php >nul 2>nul
if errorlevel 1 (
  echo Khong tim thay PHP trong PATH. Hay cai PHP hoac them thu muc php.exe vao PATH.
  pause
  exit /b 1
)
set PORT=8765
echo Dang mo bang dieu khien tai http://127.0.0.1:%PORT%
echo Dong cua so nay de tat.
start "" "http://127.0.0.1:%PORT%"
php -S 127.0.0.1:%PORT% .claude\monitor\server.php
pause
