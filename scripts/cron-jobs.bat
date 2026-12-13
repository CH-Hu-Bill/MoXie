@echo off
REM ============================================================
REM  ListenWrite background jobs (started every minute by Task Scheduler)
REM    1) generate first-frame thumbnails for MP4 galleries
REM    2) process the video compression queue
REM
REM  Keep this file ASCII-only + CRLF: cmd.exe parses it with the
REM  system codepage, so non-ASCII text would be garbled.
REM
REM  This script is launched by run-cron-hidden.vbs (window style 0),
REM  so no console window ever flashes on the teacher's screen.
REM  Only single-line commands are used on purpose (no parenthesised
REM  blocks) to avoid parser differences.
REM ============================================================
setlocal
set "ROOT=%~dp0.."
set "PHP=%~dp0..\runtime\php\php.exe"
if not exist "%PHP%" set "PHP=php"
set "LOGDIR=%~dp0..\runtime\logs"
if not exist "%LOGDIR%" mkdir "%LOGDIR%" >nul 2>nul

REM Rotate the log at 2MB so a long-running install cannot fill the disk.
if exist "%LOGDIR%\cron.log" for %%I in ("%LOGDIR%\cron.log") do if %%~zI GTR 2097152 del /f /q "%LOGDIR%\cron.log" >nul 2>nul

"%PHP%" "%ROOT%\web\cron_gallery_thumbs.php" >> "%LOGDIR%\cron.log" 2>&1
"%PHP%" "%ROOT%\web\bin\compress_gallery.php" >> "%LOGDIR%\cron.log" 2>&1

REM Marker used by the Windows CI smoke test to prove the task really ran.
>> "%LOGDIR%\cron.log" echo [cron] tick

endlocal
