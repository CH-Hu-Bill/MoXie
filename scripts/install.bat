@echo off
REM ============================================================
REM  ListenWrite Windows installer launcher
REM
REM  IMPORTANT: keep this file ASCII-only + CRLF line endings.
REM  Chinese Windows runs cmd.exe with codepage 936; UTF-8
REM  Chinese text here would be garbled, and switching to 65001
REM  in the middle of a batch file can corrupt parsing.
REM  All Chinese messages are printed by install.ps1 instead
REM  (PowerShell uses the Unicode console API).
REM ============================================================
setlocal
cd /d "%~dp0"

net session >nul 2>&1
if %errorlevel% neq 0 (
    echo Requesting administrator privileges...
    powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0install.ps1" -Port 0
echo.
pause
