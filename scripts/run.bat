@echo off
REM Keep this file ASCII-only + CRLF (see install.bat for why).
setlocal
set "ROOT=%~dp0"
for %%I in ("%~dp0..") do set "ROOT=%%~fI\"
set "PATH=%ROOT%runtime\php;%ROOT%runtime\ffmpeg\bin;%PATH%"
set "PORT=8000"
if exist "%ROOT%runtime\server-port.txt" for /f "usebackq delims=" %%p in ("%ROOT%runtime\server-port.txt") do set "PORT=%%p"

echo ==============================================
echo  ListenWrite local server
echo  This PC : http://127.0.0.1:%PORT%
echo  LAN     : http://YOUR-LAN-IP:%PORT%  (run ipconfig)
echo  Stop    : Ctrl + C
echo ==============================================

cd /d "%ROOT%web"
"%ROOT%runtime\php\php.exe" -d upload_max_filesize=300M -d post_max_size=310M -d memory_limit=256M -d max_execution_time=120 -S 0.0.0.0:%PORT% router.php
