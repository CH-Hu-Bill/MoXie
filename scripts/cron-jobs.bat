@echo off
REM ============================================================
REM ListenWrite 后台任务（由计划任务每分钟调用）
REM   1) 为 MP4 图集补齐首帧缩略图
REM   2) 处理视频压缩队列（用户选了「压缩」但还没转码的）
REM
REM 说明：PHP-FPM / 某些环境禁用了 proc_open，Web 请求里无法直接调 ffmpeg，
REM       所以统一交给这个 CLI 脚本跑。php -S（本项目默认本地部署）也走这里，
REM       好处是压缩完全不占用上传请求的时间。
REM 注意：刻意只用单行命令、不用括号块，避免行尾差异导致 cmd 解析异常
REM ============================================================
setlocal
set "ROOT=%~dp0.."
set "PHP=%~dp0..\runtime\php\php.exe"
if not exist "%PHP%" set "PHP=php"
set "LOGDIR=%~dp0..\runtime\logs"
if not exist "%LOGDIR%" mkdir "%LOGDIR%" >nul 2>nul

REM 日志超过 2MB 直接删除（下次追加会自动重建），避免长期运行写满磁盘
for %%I in ("%LOGDIR%\cron.log") do if %%~zI GTR 2097152 del /f /q "%LOGDIR%\cron.log" >nul 2>nul

"%PHP%" "%ROOT%\web\cron_gallery_thumbs.php" >> "%LOGDIR%\cron.log" 2>&1
"%PHP%" "%ROOT%\web\bin\compress_gallery.php" >> "%LOGDIR%\cron.log" 2>&1

endlocal
