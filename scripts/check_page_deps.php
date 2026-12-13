<?php
/**
 * 页面依赖自检：防止「用了某个全局函数/样式，却忘了引入对应文件」这类问题再次漏网。
 *
 * 背景：2.2 连续踩了两次同一个坑——
 *   - admin.php 用 lwConfirm 却没引 common.js → 「开始更新」点了毫无反应
 *   - display.js 用 applyScrollMarquee 却没定义 → 作业永远不滚动
 * 两者都是「静默失败」：没有报错，界面只是没反应，人工很难发现。
 *
 * 检查项：
 *   1. 页面用了 common.js 里的全局函数，但没 <script src="common.js">
 *   2. 页面用了 inc/header.php（顶部返回键依赖 showOkOverlayThen），但没引 common.js
 *   3. JS 里 `typeof X === 'function'` 这种「静默降级」写法，X 必须在依赖文件中真实存在
 *   4. 页面用了 common.css 的类（card/btn/…）但没引 common.css（且没走 inc/head.php）
 *   5. 内联事件（onclick=…）调用的函数，必须在页面或其引入的 JS 里真实存在
 *      —— 2.3.1 作业页全部按钮失灵就是这一类：脚本整体语法错误后，函数根本没注册
 *
 * 用法：php scripts/check_page_deps.php   （有错误时 exit 1，可直接进 CI）
 */
$root = dirname(__DIR__);
$webDir = $root . '/web';
$errors = [];
$warnings = [];

// common.js 里真实存在的全局函数（白名单来自 common.js 顶层 function 声明）
$commonJs = @file_get_contents($webDir . '/common.js') ?: '';
$commonFns = [];
if (preg_match_all('/^function\s+([A-Za-z_$][\w$]*)\s*\(/m', $commonJs, $m)) {
    $commonFns = array_unique($m[1]);
}
// 这些是常见用法，必须在 common.js 里有定义
// 注意：escapeHtml 是各页面自行定义的工具函数，不属于 common.js 的 API
$mustHave = ['showToast', 'lwConfirm', 'lwPrompt', 'lwConfirmSubmit', 'showOkOverlayThen'];
foreach ($mustHave as $fn) {
    if (!in_array($fn, $commonFns, true)) {
        $errors[] = "common.js 缺少关键函数 $fn()（其它页面可能在用）";
    }
}

$pages = glob($webDir . '/*.php') ?: [];
foreach ($pages as $file) {
    $name = basename($file);
    $src = (string)@file_get_contents($file);
    // 去掉 PHP 块，避免把 PHP 里的同名字符串当调用
    $html = preg_replace('/<\?php.*?\?>/s', '', $src);

    $hasCommonJs = (bool)preg_match('#<script[^>]+src=["\']common\.js#i', $html);
    $hasCommonCss = (bool)preg_match('#<link[^>]+href=["\']common\.css#i', $html);
    $usesHead = strpos($src, "inc/head.php") !== false;
    $usesHeader = strpos($src, "inc/header.php") !== false;

    // 1) 用了 common.js 的函数但没引入
    $used = [];
    foreach ($commonFns as $fn) {
        if (!preg_match('/(?<![\w$.])' . preg_quote($fn, '/') . '\s*\(/', $html)) continue;
        // 页面自己定义了同名函数 → 不算依赖
        if (preg_match('/function\s+' . preg_quote($fn, '/') . '\s*\(/', $src)) continue;
        $used[] = $fn;
    }
    if ($used && !$hasCommonJs) {
        $errors[] = "$name: 调用了 common.js 的函数（" . implode(', ', array_slice($used, 0, 6)) . "）但没有引入 common.js";
    }

    // 2) 用了顶部栏但没引 common.js（返回键会失效）
    if ($usesHeader && !$hasCommonJs) {
        $errors[] = "$name: 引入了 inc/header.php（返回键依赖 showOkOverlayThen）但没有引入 common.js";
    }

    // 4) 用了 common.css 的类但没引样式
    if (!$hasCommonCss && !$usesHead) {
        // 类名必须独立（help-card 不算 card）：前面是引号或空格，后面是空格或引号
        if (preg_match('/class="[^"]*(?:^|\s)(card|btn|input|status-bar|empty-state)(?:\s|")/', $html)) {
            $warnings[] = "$name: 用了 common.css 的类但既没引 common.css 也没走 inc/head.php";
        }
    }

    // 5) 内联事件调用的函数必须存在（页面内联脚本 + 引用的本地 JS）
    $defined = [];
    $sources = [$html];
    if (preg_match_all('#<script[^>]+src=["\']([^"\']+)["\']#i', $src, $sm)) {
        foreach ($sm[1] as $ref) {
            $path = preg_replace('/[?#].*$/', '', $ref);
            if (preg_match('#^https?://#i', $path)) continue;
            $full = $webDir . '/' . ltrim($path, '/');
            if (is_file($full)) $sources[] = (string)@file_get_contents($full);
        }
    }
    foreach ($sources as $js) {
        if (preg_match_all('/function\s+([A-Za-z_$][\w$]*)\s*\(/', $js, $dm)) {
            foreach ($dm[1] as $fn) $defined[$fn] = true;
        }
        if (preg_match_all('/window\.([A-Za-z_$][\w$]*)\s*=/', $js, $dm)) {
            foreach ($dm[1] as $fn) $defined[$fn] = true;
        }
        if (preg_match_all('/(?:var|let|const)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:function|\([^)]*\)\s*=>|[A-Za-z_$][\w$]*\s*=>)/', $js, $dm)) {
            foreach ($dm[1] as $fn) $defined[$fn] = true;
        }
    }
    $jsKeywords = ['if', 'for', 'while', 'switch', 'return', 'typeof', 'void', 'delete', 'new', 'function', 'try', 'catch', 'throw', 'do', 'else', 'await', 'yield'];
    if (preg_match_all('/\bon(?:click|change|input|submit|keydown|keyup|keypress|mousedown|mouseup|dblclick|load|error|focus|blur)\s*=\s*["\']([A-Za-z_$][\w$]*)\s*\(/', $html, $hm)) {
        foreach (array_unique($hm[1]) as $fn) {
            if (isset($defined[$fn]) || in_array($fn, $jsKeywords, true)) continue;
            $errors[] = "$name: 内联事件调用了未定义的函数 $fn()（点击会毫无反应）";
        }
    }
}

// 3) JS 里的 `typeof X === 'function'` 静默降级：X 必须真实存在
$jsFiles = array_merge(
    glob($webDir . '/*.js') ?: [],
    glob($webDir . '/lib/*.js') ?: []
);
foreach ($jsFiles as $jsFile) {
    $js = (string)@file_get_contents($jsFile);
    if (!preg_match_all('/typeof\s+([A-Za-z_$][\w$]*)\s*===?\s*[\'"]function[\'"]/', $js, $m)) continue;

    // 排除「参数 / 局部变量」：typeof callback === 'function' 是正常的回调判空，不是缺失的全局函数
    $locals = [];
    if (preg_match_all('/function\s*[\w$]*\s*\(([^)]*)\)/', $js, $pm)) {
        foreach ($pm[1] as $params) {
            foreach (explode(',', $params) as $one) {
                if (preg_match('/([A-Za-z_$][\w$]*)/', trim($one), $nm)) $locals[$nm[1]] = true;
            }
        }
    }
    if (preg_match_all('/(?:const|let|var)\s+([A-Za-z_$][\w$]*)/', $js, $lm)) {
        foreach ($lm[1] as $v) $locals[$v] = true;
    }

    foreach (array_unique($m[1]) as $fn) {
        if (isset($locals[$fn])) continue; // 本文件的参数/局部变量
        $defined = false;
        foreach ($jsFiles as $other) {
            $o = (string)@file_get_contents($other);
            if (preg_match('/function\s+' . preg_quote($fn, '/') . '\s*\(/', $o)) { $defined = true; break; }
            if (preg_match('/(?:const|let|var)\s+' . preg_quote($fn, '/') . '\s*=/', $o)) { $defined = true; break; }
        }
        if (!$defined) {
            $errors[] = basename($jsFile) . ": `typeof $fn === 'function'` 引用了不存在的函数（会静默降级，表现为功能没反应）";
        }
    }
}

// 输出
if ($errors) {
    fwrite(STDERR, "✗ 发现 " . count($errors) . " 个依赖问题：\n");
    foreach ($errors as $e) fwrite(STDERR, "  - $e\n");
}
if ($warnings) {
    fwrite(STDOUT, "! " . count($warnings) . " 个警告：\n");
    foreach ($warnings as $w) fwrite(STDOUT, "  - $w\n");
}
if (!$errors) {
    fwrite(STDOUT, "✓ 页面依赖自检通过（扫描 " . count($pages) . " 个页面、" . count($jsFiles) . " 个 JS）\n");
}
exit($errors ? 1 : 0);
