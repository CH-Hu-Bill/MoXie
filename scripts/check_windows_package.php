<?php
/**
 * Windows 脚本打包自检。
 *
 * 背景（2.3.1 真实事故）：
 *   - .bat 存成 UTF-8 + LF，还在文件中间 chcp 65001，中文 Windows 上满屏乱码；
 *   - 计划任务直接跑 cmd.exe /c cron-jobs.bat，每分钟闪一次黑窗口，上课被干扰。
 *
 * 规则（由本脚本强制，CI + 发布前都跑）：
 *   *.bat / *.vbs : 纯 ASCII、CRLF、无 BOM（cmd/wscript 只认系统代码页）
 *   *.ps1        : UTF-8 with BOM（PowerShell 5.1 才能正确读中文）、CRLF
 *   *.bat 里禁止 chcp 65001
 *   install.ps1 的后台任务必须用 wscript.exe + run-cron-hidden.vbs 静默启动
 *
 * 用法：php scripts/check_windows_package.php
 */
$root = dirname(__DIR__);
$scripts = $root . '/scripts';
$errors = [];

function readBytes(string $file): string
{
    $b = @file_get_contents($file);
    return $b === false ? '' : $b;
}

function hasBom(string $b): bool
{
    return strlen($b) >= 3 && substr($b, 0, 3) === "\xEF\xBB\xBF";
}

function checkAsciiCrlf(string $file, string $b, array &$errors): void
{
    $name = basename($file);
    if (hasBom($b)) $errors[] = "$name: 不应带 BOM（cmd/wscript 会把 BOM 当成命令的一部分）";
    if (preg_match('/[^\x00-\x7F]/', $b, $m)) {
        $pos = strpos($b, $m[0]);
        $line = substr_count(substr($b, 0, $pos), "\n") + 1;
        $errors[] = "$name: 第 $line 行含非 ASCII 字符（中文请放到 .ps1 里输出，bat/vbs 必须保持英文）";
    }
    $lf = substr_count($b, "\n");
    $crlf = substr_count($b, "\r\n");
    if ($lf !== $crlf) {
        $errors[] = "$name: 换行必须是 CRLF（当前 $crlf/$lf 行是 CRLF），否则 cmd 解析可能出错";
    }
}

// ---- .bat / .vbs ----
foreach (array_merge(glob($scripts . '/*.bat') ?: [], glob($scripts . '/*.vbs') ?: []) as $file) {
    $b = readBytes($file);
    checkAsciiCrlf($file, $b, $errors);
    if (preg_match('/\bchcp\s+65001\b/i', $b)) {
        $errors[] = basename($file) . ': 不要用 chcp 65001（中文 Windows 上会乱码，且可能破坏批处理解析）';
    }
}

// ---- .ps1 ----
foreach (glob($scripts . '/*.ps1') ?: [] as $file) {
    $b = readBytes($file);
    $name = basename($file);
    if (!hasBom($b)) {
        $errors[] = "$name: 缺少 UTF-8 BOM（Windows PowerShell 5.1 会把无 BOM 的中文按 ANSI 读成乱码）";
    }
    $lf = substr_count($b, "\n");
    $crlf = substr_count($b, "\r\n");
    if ($lf !== $crlf) {
        $errors[] = "{$name}: 换行必须是 CRLF（当前 {$crlf}/{$lf}）";
    }
}

// ---- 后台任务必须静默 ----
$install = readBytes($scripts . '/install.ps1');
if ($install === '') {
    $errors[] = '缺少 scripts/install.ps1';
} else {
    if (strpos($install, 'run-cron-hidden.vbs') === false) {
        $errors[] = 'install.ps1: 后台任务没有使用 run-cron-hidden.vbs（会每分钟闪命令行窗口）';
    }
    if (!preg_match("/-Execute\\s+'wscript\\.exe'/", $install)) {
        $errors[] = "install.ps1: 后台任务缺少 wscript.exe 动作（不能用 cmd.exe 直接跑 bat）";
    }
    if (preg_match('/New-ScheduledTaskAction\s+-Execute\s+\'cmd\.exe\'\s+-Argument\s+"\/c[^\n]*cron-jobs/', $install)) {
        $errors[] = 'install.ps1: 仍然用 cmd.exe /c cron-jobs.bat 注册后台任务（会闪窗口）';
    }
}
if (!is_file($scripts . '/run-cron-hidden.vbs')) {
    $errors[] = '缺少 scripts/run-cron-hidden.vbs';
} else {
    $vbs = readBytes($scripts . '/run-cron-hidden.vbs');
    if (!preg_match('/sh\.Run[^\n]*cron-jobs\.bat[^\n]*,\s*0\s*,/', $vbs)) {
        $errors[] = 'run-cron-hidden.vbs: 没有以隐藏窗口（参数 0）启动 cron-jobs.bat';
    }
}

// ---- 输出 ----
if ($errors) {
    fwrite(STDERR, "✗ Windows 脚本自检失败（" . count($errors) . " 项）：\n");
    foreach ($errors as $e) fwrite(STDERR, "  - $e\n");
    exit(1);
}

$count = count(glob($scripts . '/*.bat') ?: []) + count(glob($scripts . '/*.vbs') ?: []) + count(glob($scripts . '/*.ps1') ?: []);
echo "✓ Windows 脚本自检通过（$count 个文件：ASCII/CRLF/BOM 与静默任务均符合要求）\n";
