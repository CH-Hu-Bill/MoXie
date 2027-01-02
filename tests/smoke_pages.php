<?php
/**
 * 全站页面冒烟测试（CI 与本地都能跑，零依赖）。
 *
 * 背景：2.3.1 的作业页因为一个「先使用后定义」的 PHP 变量，把
 * “Warning: Undefined variable” 直接写进了 <script>，导致整段 JS 语法错误，
 * 页面上除返回键外所有按钮全部失灵。这类问题靠肉眼看代码很难发现，
 * 必须真的把页面渲染出来检查。
 *
 * 本脚本做四件事：
 *   1. 逐页请求（带演示班级 id），断言 HTTP 200 / 允许的跳转
 *   2. 断言 HTML 里没有 PHP 错误文本（Warning / Notice / Deprecated / Fatal）
 *   3. 断言页面引用的本地 css/js 都能取到 200（防止版本号/文件名写错）
 *   4. 用 `node --check` 语法校验每段内联 <script>（node 不存在时跳过）
 *
 * 用法：
 *   php tests/smoke_pages.php http://127.0.0.1:8770 demo001
 *   LW_BASE_URL=... LW_CLASS_ID=... php tests/smoke_pages.php
 */

$base = $argv[1] ?? (getenv('LW_BASE_URL') ?: 'http://127.0.0.1:8770');
$cid  = $argv[2] ?? (getenv('LW_CLASS_ID') ?: 'demo001');
$base = rtrim($base, '/');

$pages = [
    'index.php' => 200,
    'main.php' => 200,
    'words.php' => 200,
    'task.php' => 200,
    'gallery.php' => 200,
    'whiteboard.php' => 200,
    'history.php' => 200,
    'history_book.php' => 200,
    'settings.php' => 200,
    'homework.php' => 200,
    'menu.php' => 200,
    'display.php' => 200,
    'games.php' => 200,
    'help.php' => 200,
    'music.php' => 200,
    'export.php' => 200,
    'download_app.php' => 200,
    'admin.php' => 200,
];

$errors = [];
$checked = 0;

$smokeCookie = sys_get_temp_dir() . '/lw-smoke-cookie-' . getmypid() . '.txt';

function httpGet(string $url): array
{
    global $smokeCookie;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEJAR => $smokeCookie,
        CURLOPT_COOKIEFILE => $smokeCookie,
        CURLOPT_USERAGENT => 'ListenWrite-Smoke/1.0',
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$status, $body === false ? ('CURL_ERROR:' . $err) : (string)$body, []];
}

// 2.5.0 严格班级闭环：先用测试班级口令登录，拿到签名 Cookie 后再访问各页面
function smokeClassLogin(string $base, string $cid, string $password): bool
{
    global $smokeCookie;
    @unlink($smokeCookie);
    [$st, $html] = httpGet($base . '/index.php?id=' . rawurlencode($cid));
    if ($st !== 200) return false;
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) return false;
    $csrf = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    $ch = curl_init($base . '/index.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'action' => 'verify_class_password',
            'class_id' => $cid,
            'password' => $password,
            'csrf_token' => $csrf,
        ]),
        CURLOPT_COOKIEJAR => $smokeCookie,
        CURLOPT_COOKIEFILE => $smokeCookie,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'ListenWrite-Smoke/1.0',
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($res)) return false;
    $d = json_decode($res, true);
    return is_array($d) && !empty($d['success']);
}

function resolveUrl(string $base, string $ref): ?string
{
    $ref = trim($ref);
    if ($ref === '' || str_starts_with($ref, 'data:') || str_starts_with($ref, '#')) return null;
    if (preg_match('#^https?://#i', $ref)) {
        // 只检查本站资源
        $host = parse_url($base, PHP_URL_HOST);
        $refHost = parse_url($ref, PHP_URL_HOST);
        return ($host && $refHost === $host) ? $ref : null;
    }
    if (str_starts_with($ref, '//')) return null;
    $p = parse_url($base);
    $origin = ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '127.0.0.1') . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($ref, '/')) return $origin . $ref;
    $dir = rtrim(dirname($p['path'] ?? '/'), '/');
    return $origin . $dir . '/' . $ref;
}

/** 公共静态资源（css/js）不需要 Cookie，用流式 GET 避免 Windows cURL 对临时 Cookie jar 的兼容问题 */
function httpGetAsset(string $url): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 15,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => "User-Agent: ListenWrite-Smoke/1.0\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    $headers = $http_response_header ?? [];
    if ($headers && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m)) $status = (int)$m[1];
    return [$status, $body === false ? '' : (string)$body];
}

$node = trim((string)@shell_exec('node --version 2>/dev/null'));
$nodeOk = $node !== '';
$tmpDir = sys_get_temp_dir() . '/lw-smoke-' . getmypid();
@mkdir($tmpDir, 0777, true);

$inlinedScripts = [];

if (!smokeClassLogin($base, $cid, getenv('LW_CLASS_PASSWORD') ?: 'demo1234')) {
    fwrite(STDERR, "✗ 测试班级登录失败（demo001 / demo1234）：请确认 tests/seed_demo.php 已运行且严格鉴权正常\n");
    exit(1);
}

foreach ($pages as $page => $expect) {
    $url = $base . '/' . $page . '?id=' . urlencode($cid);
    [$status, $body, $headers] = httpGet($url);
    $checked++;

    if ($status !== $expect) {
        $errors[] = "{$page}: 期望 HTTP {$expect}，实际 {$status}";
        continue;
    }
    if ($body === '') continue;

    // 2) PHP 错误文本
    if (preg_match('/(?:<b>)?(Warning|Notice|Deprecated|Fatal error|Parse error)(?:<\/b>)?:\s/', $body, $m)) {
        $pos = mb_strpos($body, $m[0]);
        $snippet = mb_substr($body, max(0, $pos - 80), 220, 'UTF-8');
        $errors[] = "$page: 页面包含 PHP 错误（{$m[1]}）→ " . preg_replace('/\s+/', ' ', $snippet);
    }

    // 3) 本地 css/js 资源
    $refs = [];
    if (preg_match_all('#<(?:script|link)\b[^>]*(?:src|href)=["\']([^"\']+)["\']#i', $body, $m)) {
        foreach ($m[1] as $ref) {
            if (preg_match('#\.(css|js)(?:\?|$)#i', $ref)) $refs[] = $ref;
        }
    }
    foreach (array_unique($refs) as $ref) {
        $abs = resolveUrl($url, $ref);
        if ($abs === null) continue;
        [$rs] = httpGetAsset($abs);
        if ($rs !== 200) $errors[] = "{$page}: 引用的资源取不到（{$rs}）→ {$ref}";
    }

    // 4) 收集内联脚本（过滤 JSON-LD）
    if (preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $body, $m, PREG_SET_ORDER)) {
        foreach ($m as $one) {
            $attrs = $one[1];
            if (preg_match('/\bsrc\s*=/i', $attrs)) continue;
            if (preg_match('/type\s*=\s*["\'](?:application\/ld\+json|application\/json|text\/template)["\']/i', $attrs)) continue;
            $js = trim($one[2]);
            if ($js === '') continue;
            $inlinedScripts[] = [$page, $js];
        }
    }
}

// 4b) 内联脚本语法检查
if ($nodeOk) {
    $i = 0;
    foreach ($inlinedScripts as [$page, $js]) {
        $i++;
        $f = $tmpDir . '/inline-' . $i . '.js';
        file_put_contents($f, $js);
        $out = [];
        $code = 0;
        exec('node --check ' . escapeshellarg($f) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $errors[] = "$page: 内联 <script> 存在语法错误 → " . implode(' | ', array_slice($out, 0, 4));
        }
    }
}

// 5) 后台登录后的页面（admin.php 是最大的单页，2.2.2 的「开始更新没反应」就出在这里）
//    设置 LW_ADMIN_PASSWORD 才执行；演示数据生成的后台口令是 admin12345。
$adminPw = (string)(getenv('LW_ADMIN_PASSWORD') ?: '');
if ($adminPw !== '' && function_exists('curl_init')) {
    $jar = tempnam(sys_get_temp_dir(), 'lw-cookie-');
    $adminUrl = $base . '/admin.php';
    $ch = curl_init($adminUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 20,
    ]);
    $loginPage = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code !== 200) {
        $errors[] = "admin.php(登录页): 期望 200，实际 $code";
    } elseif (!preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage, $m)) {
        $errors[] = 'admin.php(登录页): 找不到 CSRF token，无法验证登录后的页面';
    } else {
        curl_setopt($ch, CURLOPT_URL, $adminUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'action' => 'admin_login',
            'csrf_token' => $m[1],
            'password' => $adminPw,
        ]));
        $dash = (string)curl_exec($ch);
        $dashCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($dashCode !== 200) {
            $errors[] = "admin.php(登录后): 期望 200，实际 $dashCode";
        } else {
            if (strpos($dash, '管理员登录') !== false && strpos($dash, 'name="password"') !== false) {
                $errors[] = 'admin.php: 使用演示口令登录失败（检查 config.php 是否被覆盖）';
            }
            if (preg_match('/(?:<b>)?(Warning|Notice|Deprecated|Fatal error|Parse error)(?:<\/b>)?:\s/', $dash, $em)) {
                $errors[] = 'admin.php(登录后): 页面包含 PHP 错误（' . $em[1] . '）';
            }
            if (strpos($dash, 'apk-card') === false
                || strpos($dash, 'data-abi="arm64-v8a"') === false
                || strpos($dash, 'data-abi="armeabi-v7a"') === false) {
                $errors[] = 'admin.php: 登录后的 APP 发布区缺少双架构安装包管理卡片';
            }
            $checked++;
        }
    }
    curl_close($ch);
    @unlink($jar);
}

// 清理
foreach (glob($tmpDir . '/*') ?: [] as $f) @unlink($f);
@rmdir($tmpDir);
@unlink($smokeCookie);

// 2.6.3：视频兼容性判定（纯函数回归，不依赖 ffmpeg）
require_once __DIR__ . '/../web/inc/gallery_compress.php';
$compatCases = [
    'H.264 High 10 10-bit 应兼容转码' => [
        ['codec' => 'h264', 'profile' => 'High 10', 'pix_fmt' => 'yuv420p10le', 'width' => 1920, 'height' => 1080, 'fps' => 59.94], false,
    ],
    'H.264 High 8-bit 1080p30 兼容' => [
        ['codec' => 'h264', 'profile' => 'High', 'pix_fmt' => 'yuv420p', 'width' => 1920, 'height' => 1080, 'fps' => 30], true,
    ],
    'HEVC 应兼容转码' => [
        ['codec' => 'hevc', 'profile' => 'Main', 'pix_fmt' => 'yuv420p10le', 'width' => 1920, 'height' => 1080, 'fps' => 30], false,
    ],
    '4K 分辨率应降级' => [
        ['codec' => 'h264', 'profile' => 'High', 'pix_fmt' => 'yuv420p', 'width' => 3840, 'height' => 2160, 'fps' => 30], false,
    ],
    '59.94fps 高帧率应降帧' => [
        ['codec' => 'h264', 'profile' => 'High', 'pix_fmt' => 'yuv420p', 'width' => 1920, 'height' => 1080, 'fps' => 59.94], false,
    ],
];
foreach ($compatCases as $name => $case) {
    $compat = galleryVideoCompatibility($case[0]);
    if ($compat['compatible'] !== $case[1]) {
        $errors[] = "视频兼容性判定错误（$name）：" . json_encode($compat, JSON_UNESCAPED_UNICODE);
    }
}
if (galleryCompressProfile(88)['edge'] > 1920) {
    $errors[] = '最高画质档分辨率上限应 ≤1920（避免 1440p 硬解兼容问题）';
}

// 2.6.4：双架构 APP 安装包解析 / 旧版单文件迁移 / 缺失回退 GitHub（纯函数回归）
require_once __DIR__ . '/../web/inc/app_apk.php';
$apkTestWeb = sys_get_temp_dir() . '/lw-apk-smoke-' . getmypid();
$apkTestDir = $apkTestWeb . '/apk';
@mkdir($apkTestDir, 0777, true);
@file_put_contents($apkTestDir . '/listenwrite-release.apk', 'PKlegacy');
@file_put_contents($apkTestDir . '/listenwrite-arm64-v8a.apk', 'PKarm64');
@file_put_contents($apkTestDir . '/listenwrite-armeabi-v7a.apk', 'PKarmeabi');
$apkDefs = appApkAbis();
if (count($apkDefs) !== 2 || !isset($apkDefs['arm64-v8a'], $apkDefs['armeabi-v7a'])) {
    $errors[] = 'APP 安装包架构定义错误（应同时包含 arm64-v8a 与 armeabi-v7a）';
}
$apkSafeName = appApkSafeBasename('../evil.apk', 'fallback.apk');
if ($apkSafeName === '' || strpos($apkSafeName, '/') !== false || strpos($apkSafeName, '\\') !== false) {
    $errors[] = 'APK 文件名过滤未拦截目录穿越：' . $apkSafeName;
}
if (appApkSafeBasename('..', 'fallback.apk') !== 'fallback.apk') {
    $errors[] = 'APK 文件名过滤应回退默认文件名';
}
// 旧版单文件：自动归入 arm64 槽位，armeabi 回退 GitHub
$legacyApkData = [
    'latest' => '2.5.3',
    'history' => [['version' => '2.5.3', 'notes' => '旧版说明']],
    'apk' => ['version' => '2.5.0', 'url' => 'apk/listenwrite-release.apk', 'size' => 8, 'uploaded_at' => '2026-01-01 10:00:00', 'notes' => '旧包'],
];
$legacyResolved = appApkResolve($legacyApkData, $apkTestDir);
if (($legacyResolved['arm64-v8a']['source'] ?? '') !== 'local'
    || empty($legacyResolved['arm64-v8a']['legacy'])
    || ($legacyResolved['arm64-v8a']['file'] ?? '') !== 'listenwrite-release.apk') {
    $errors[] = '旧版单文件未自动迁移到 arm64-v8a 槽位：' . json_encode($legacyResolved['arm64-v8a'] ?? [], JSON_UNESCAPED_UNICODE);
}
if (($legacyResolved['armeabi-v7a']['source'] ?? '') !== 'github'
    || !str_ends_with((string)($legacyResolved['armeabi-v7a']['url'] ?? ''), '/app-armeabi-v7a-release.apk')) {
    $errors[] = '未上传的 armeabi-v7a 应回退到 GitHub 最新包：' . json_encode($legacyResolved['armeabi-v7a'] ?? [], JSON_UNESCAPED_UNICODE);
}
// 双架构上传：优先本地新槽位（覆盖旧单文件），文件名/大小/下载名正确
$dualApkData = [
    'latest' => '2.5.4',
    'history' => [['version' => '2.5.4', 'notes' => '新说明']],
    'apk' => $legacyApkData['apk'],
    'apk_variants' => [
        'arm64-v8a' => ['file' => 'listenwrite-arm64-v8a.apk', 'original_name' => 'custom-arm64.apk', 'size' => 7, 'version' => '2.5.4', 'notes' => '新说明', 'uploaded_at' => '2027-01-01 12:00:00'],
        'armeabi-v7a' => ['file' => 'listenwrite-armeabi-v7a.apk', 'original_name' => 'custom-armeabi.apk', 'size' => 9, 'version' => '2.5.4', 'notes' => '新说明', 'uploaded_at' => '2027-01-01 12:01:00'],
    ],
];
$dualResolved = appApkResolve($dualApkData, $apkTestDir);
if (($dualResolved['arm64-v8a']['source'] ?? '') !== 'local' || !empty($dualResolved['arm64-v8a']['legacy'])
    || ($dualResolved['arm64-v8a']['url'] ?? '') !== 'apk/listenwrite-arm64-v8a.apk'
    || ($dualResolved['arm64-v8a']['download_name'] ?? '') !== 'ListenWrite-v2.5.4-arm64-v8a.apk') {
    $errors[] = 'arm64-v8a 本地上传槽位解析错误：' . json_encode($dualResolved['arm64-v8a'] ?? [], JSON_UNESCAPED_UNICODE);
}
if (($dualResolved['armeabi-v7a']['source'] ?? '') !== 'local'
    || ($dualResolved['armeabi-v7a']['size'] ?? 0) !== 9
    || ($dualResolved['armeabi-v7a']['url'] ?? '') !== 'apk/listenwrite-armeabi-v7a.apk') {
    $errors[] = 'armeabi-v7a 本地上传槽位解析错误：' . json_encode($dualResolved['armeabi-v7a'] ?? [], JSON_UNESCAPED_UNICODE);
}
if (appApkLatestNotes($dualApkData) !== '新说明') {
    $errors[] = '最新发布版本更新说明关联错误';
}
// 记录存在但文件丢失：回退 GitHub，避免死链
$missingResolved = appApkResolve([
    'latest' => '2.5.4',
    'apk_variants' => ['armeabi-v7a' => ['file' => 'not-exists.apk']],
], $apkTestDir);
if (($missingResolved['armeabi-v7a']['source'] ?? '') !== 'github') {
    $errors[] = '本地 APK 文件缺失时应回退 GitHub 最新包';
}
foreach (glob($apkTestDir . '/*') ?: [] as $f) @unlink($f);
@rmdir($apkTestDir);
@rmdir($apkTestWeb);

// 2.7.0：讲题白板存储 / 手势 / 搜索 / 删除回归
require_once __DIR__ . '/../web/inc/whiteboard.php';
$wbGesturesDefault = whiteboardDefaultGestures();
$wbBad = whiteboardNormalizeGestures(['hands' => ['3' => 'evil', '4' => 'undo'], 'spread' => 99, 'longPressMs' => 999]);
if ($wbBad['hands']['3'] !== $wbGesturesDefault['hands']['3']
    || $wbBad['hands']['4'] !== 'undo'
    || $wbBad['spread'] !== 0.5
    || $wbBad['longPressMs'] !== 800) {
    $errors[] = '白板手势配置规整错误：' . json_encode($wbBad, JSON_UNESCAPED_UNICODE);
}
if (whiteboardValidFile('../evil.jpg') || whiteboardValidFile('not-a-hash.jpg') || !whiteboardValidFile(str_repeat('a', 32) . '.png')) {
    $errors[] = '白板图片文件名校验错误';
}
$wbSigUrl = whiteboardImageUrl('demo001', str_repeat('b', 32) . '.jpg');
parse_str((string)parse_url($wbSigUrl, PHP_URL_QUERY), $wbSigQuery);
$wbOldGet = $_GET;
$_GET = $wbSigQuery;
if (!lwVerifyMediaRequest('demo001', 'whiteboard', str_repeat('b', 32) . '.jpg')
    || lwVerifyMediaRequest('otherclass', 'whiteboard', str_repeat('b', 32) . '.jpg')) {
    $errors[] = '白板图片签名校验失败（应仅对当前班级有效）';
}
$_GET = $wbOldGet;
if (whiteboardPlainSnippet('解方程 $x^2-5x+6=0$，并写出过程', 40) === '') {
    $errors[] = '白板题干摘要生成失败';
}
$wbTestCid = 'smokewb' . getmypid();
$wbTestPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2ZQAAAABJRU5ErkJggg==';
$wbSaved = whiteboardSaveCard($wbTestCid, [
    'title' => '白板回归测试题',
    'text' => '已知直角三角形 AB=6，AC=8，求 BC。',
    'firstLine' => '已知直角三角形 AB=6，AC=8，求 BC。',
    'imageData' => $wbTestPng,
    'figureData' => $wbTestPng,
    'figureW' => 1,
    'figureH' => 1,
    'board' => ['els' => [['type' => 'stroke', 'points' => [[1, 2]]]]],
    'anno' => ['els' => []],
    'figureBoard' => ['els' => [['type' => 'stroke', 'points' => [[3, 4]]]]],
    'drafts' => [[
        'seq' => 2,
        'board' => ['els' => [['type' => 'stroke', 'points' => [[5, 6]]]], 'view' => ['k' => 1, 'tx' => 0, 'ty' => 0]],
        'x' => 40,
        'y' => 60,
        'w' => 520,
        'h' => 360,
        'collapsed' => false,
        'pillX' => 800,
        'pillY' => 500,
    ]],
]);
if (empty($wbSaved['ok']) || empty($wbSaved['card']['id']) || empty($wbSaved['card']['image'])) {
    $errors[] = '白板卡片保存失败：' . json_encode($wbSaved, JSON_UNESCAPED_UNICODE);
} else {
    $wbCardId = (string)$wbSaved['card']['id'];
    $wbList = whiteboardReadStore($wbTestCid);
    if (count($wbList['cards']) !== 1 || empty($wbList['cards'][0]['board']['els']) || empty($wbList['cards'][0]['image'])) {
        $errors[] = '白板单文件 JSON 存储结构错误';
    }
    $wbStored = $wbList['cards'][0] ?? [];
    if (empty($wbStored['figureBoard']['els']) || count($wbStored['drafts'] ?? []) !== 1
        || empty($wbStored['drafts'][0]['board']['els']) || ($wbStored['drafts'][0]['seq'] ?? 0) !== 2) {
        $errors[] = '白板配图笔迹 / 草稿未持久化到 whiteboard.json';
    }
    $wbListView = whiteboardCardOut($wbTestCid, $wbStored, false);
    if (isset($wbListView['figureBoard']) || isset($wbListView['drafts'])
        || empty($wbListView['hasFigureInk']) || empty($wbListView['hasDrafts'])) {
        $errors[] = '白板列表输出不应含草稿/配图笔迹正文，但应带 hasFigureInk/hasDrafts 标记';
    }
    $wbImgFile = (string)$wbStored['image'];
    if (!is_file(whiteboardUploadDir($wbTestCid) . '/' . $wbImgFile)) {
        $errors[] = '白板图片文件未落盘到 whiteboard_uploads';
    }
    $wbHits = whiteboardSearch($wbTestCid, '直角三角形', 20);
    if (($wbHits['total'] ?? 0) !== 1 || ($wbHits['items'][0]['id'] ?? '') !== $wbCardId) {
        $errors[] = '白板按 AI 题干内容搜索失败：' . json_encode($wbHits, JSON_UNESCAPED_UNICODE);
    }
    $wbDel = whiteboardDeleteCard($wbTestCid, $wbCardId);
    if (empty($wbDel['ok']) || count(whiteboardReadStore($wbTestCid)['cards']) !== 0
        || is_file(whiteboardUploadDir($wbTestCid) . '/' . $wbImgFile)) {
        $errors[] = '白板卡片删除后未清理 JSON 或图片文件';
    }
}
Database::deleteClassDataDir($wbTestCid);
if (is_dir(Database::getClassDir($wbTestCid))) {
    $errors[] = '白板测试临时班级目录清理失败';
}

// 性能基准（同机同环境测量，不阻断冒烟结论；LW_SKIP_PERF=1 可跳过）
if (!$errors && function_exists('curl_multi_init') && is_file(__DIR__ . '/perf_benchmark.php') && getenv('LW_SKIP_PERF') !== '1') {
    echo "\n--- 性能基准（当前 PHP 服务进程，同机测量） ---\n";
    $perfEnv = getenv();
    if (!is_array($perfEnv)) $perfEnv = [];
    $perfEnv['LW_PERF_CONCURRENCY'] = getenv('LW_PERF_CONCURRENCY') ?: '1,8,16';
    $perfEnv['LW_PERF_ROUNDS'] = getenv('LW_PERF_ROUNDS') ?: '1';
    $perfCmd = [PHP_BINARY, __DIR__ . '/perf_benchmark.php', $base, $cid, 'demo1234'];
    $perfProc = @proc_open($perfCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $perfPipes, null, $perfEnv);
    if (is_resource($perfProc)) {
        echo (string)stream_get_contents($perfPipes[1]);
        $perfErr = (string)stream_get_contents($perfPipes[2]);
        if ($perfErr !== '') fwrite(STDERR, $perfErr);
        fclose($perfPipes[1]);
        fclose($perfPipes[2]);
        proc_close($perfProc);
    }
}

if ($errors) {
    fwrite(STDERR, "✗ 冒烟测试失败（{$checked} 个页面，" . count($errors) . " 个问题）：\n");
    foreach (array_unique($errors) as $e) fwrite(STDERR, "  - $e\n");
    exit(1);
}

printf(
    "✓ 冒烟测试通过：%d 个页面，%d 段内联脚本%s\n",
    $checked,
    count($inlinedScripts),
    $nodeOk ? '（node 语法校验已执行）' : '（未安装 node，跳过 JS 语法校验）'
);
