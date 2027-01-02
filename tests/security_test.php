<?php
/**
 * 安全回归测试（2.5.0 严格闭环）：
 *   - app_secret 弱密钥/占位符拒绝；
 *   - AI 接口地址 SSRF 校验（仅 HTTPS、拒绝内网/环回/元数据/重定向）；
 *   - 媒体 URL HMAC 签名生成、校验与 URL 改写；
 *   - 无 Cookie 时严格鉴权不默认放行；
 *   - 若传入站点基址：验证匿名枚举/未授权媒体/未授权图集 API 均被拒绝、签名媒体可读。
 *
 * 用法：
 *   php tests/security_test.php [http://127.0.0.1:8770] [demo001]
 */
require_once __DIR__ . '/../web/inc/db.php';
require_once __DIR__ . '/../web/inc/security.php';
require_once __DIR__ . '/../web/inc/api.php';
require_once __DIR__ . '/../web/inc/gallery_compress.php';

$fail = [];
function secCheck($cond, string $msg): void {
    global $fail;
    if (!$cond) $fail[] = $msg;
}

// 1) 会话密钥：拒绝占位与弱密钥
secCheck(lwAppSecretWeak('replace-with-at-least-32-random-characters'), '占位 app_secret 应判定为弱密钥');
secCheck(lwAppSecretWeak('short'), '短 app_secret 应判定为弱密钥');
secCheck(!lwAppSecretWeak(bin2hex(random_bytes(32))), 'CSPRNG 64位 hex 密钥不应判弱');
$secret = appSecret();
secCheck(strlen($secret) >= 32 && !lwAppSecretWeak($secret), '运行中的 appSecret 必须是 >=32 位高熵密钥');

// 2) SSRF 防护
$badUrls = [
    'http://127.0.0.1:19999/v1/chat/completions',
    'https://127.0.0.1/v1/chat/completions',
    'https://localhost/v1/chat/completions',
    'https://169.254.169.254/latest/meta-data',
    'https://10.0.0.8/v1/chat/completions',
    'https://192.168.1.1/v1/chat/completions',
    'https://[::1]/v1/chat/completions',
    'https://user:pass@8.8.8.8/v1/chat/completions',
    'file:///etc/passwd',
    'gopher://127.0.0.1:6379/_INFO',
];
foreach ($badUrls as $u) {
    $r = AIClient::validateEndpointUrl($u);
    secCheck(empty($r['ok']), 'SSRF 校验应拒绝：' . $u);
}
$good = AIClient::validateEndpointUrl('https://8.8.8.8/v1/chat/completions');
secCheck(!empty($good['ok']), '公网 HTTPS 地址应通过校验（8.8.8.8）');

// 3) 媒体签名
$file = str_repeat('a', 32) . '.jpg';
$u = lwMediaUrl('demo001', $file, 'upload');
parse_str((string)parse_url($u, PHP_URL_QUERY), $q);
secCheck(!empty($q['sig']), 'upload 媒体地址必须带 sig');
$oldGet = $_GET;
$_GET = $q;
secCheck(lwVerifyMediaRequest('demo001', 'upload', $file), '正确媒体签名应校验通过');
$_GET['sig'] = str_repeat('x', 24);
secCheck(!lwVerifyMediaRequest('demo001', 'upload', $file), '篡改后的媒体签名必须失败');
$_GET = $oldGet;

$vthumb = lwMediaUrl('demo001', str_repeat('b', 32) . '.mp4', 'vthumb');
parse_str((string)parse_url($vthumb, PHP_URL_QUERY), $qv);
$_GET = $qv;
secCheck(lwVerifyMediaRequest('demo001', 'vthumb', str_repeat('b', 32) . '.mp4'), 'video_thumb 签名校验应通过');
$_GET = $oldGet;

$pron = lwMediaUrl('demo001', str_repeat('c', 32) . '.m4a', 'pron', 'word1');
parse_str((string)parse_url($pron, PHP_URL_QUERY), $qp);
$_GET = $qp;
secCheck(lwVerifyMediaRequest('demo001', 'pron', 'word1/' . str_repeat('c', 32) . '.m4a'), 'pronunciation 签名校验应通过');
$_GET = $oldGet;

$legacy = 'upload.php?class_id=demo001&file=' . $file;
$fixed = lwSignMediaPath($legacy, 'demo001');
secCheck(str_contains($fixed, 'sig='), 'lwSignMediaPath 应补充签名');
secCheck(lwSignMediaPath($fixed, 'demo001') === $fixed, '已签名 URL 不应重复追加 sig');
// 签名不跨班级复用
parse_str((string)parse_url($fixed, PHP_URL_QUERY), $qf);
$_GET = $qf;
secCheck(!lwVerifyMediaRequest('other-class', 'upload', $file), '跨班级复用媒体签名必须失败');
$_GET = $oldGet;

// 4) 严格班级鉴权：无口令哈希的旧班级也不再默认放行
secCheck(!isClassAuthenticated('legacy_class', ['id' => 'legacy_class', 'password_hash' => '']), '空口令旧班级在无 Cookie 时不应视为已登录');

// 5) HTTP 端到端（可选）
$base = isset($argv[1]) ? rtrim((string)$argv[1], '/') : '';
$cid  = isset($argv[2]) ? (string)$argv[2] : 'demo001';
if ($base !== '' && function_exists('curl_init')) {
    $http = function (string $url, array $opt = []) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'ListenWrite-SecurityTest/1.0',
        ] + $opt);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($body) ? $body : ''];
    };

    // 匿名 get_classes → 401
    [$code, $body] = $http($base . '/app_api.php', [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['action' => 'get_classes']),
    ]);
    secCheck($code === 401, '匿名 get_classes 应返回 401，实际 ' . $code);
    $j = json_decode($body, true);
    secCheck(is_array($j) && empty($j['success']), '匿名 get_classes 不应返回数据');

    // 匿名访问班级页面 → 跳转登录（302）或拒绝
    [$code] = $http($base . '/main.php?id=' . rawurlencode($cid));
    secCheck($code === 302 || $code === 303, '未登录访问 main.php 应跳转验证口令，实际 HTTP ' . $code);

    // 首页匿名不再枚举班级名
    $classesFile = __DIR__ . '/../web/data/classes.json';
    if (is_file($classesFile)) {
        $cls = json_decode((string)file_get_contents($classesFile), true);
        $name = (string)($cls[$cid]['name'] ?? '');
        if ($name !== '') {
            [$code, $body] = $http($base . '/index.php');
            secCheck(!str_contains($body, $name), '匿名首页不应暴露班级名称：' . $name);
        }
    }

    // 匿名讲题白板：页面跳转登录，API/图片拒绝
    [$code] = $http($base . '/whiteboard.php?id=' . rawurlencode($cid));
    secCheck($code === 302 || $code === 303, '未登录访问 whiteboard.php 应跳转验证口令，实际 HTTP ' . $code);
    [$code, $body] = $http($base . '/whiteboard_api.php?action=list&class_id=' . rawurlencode($cid));
    $wbJ = json_decode($body, true);
    secCheck($code === 403 && is_array($wbJ) && empty($wbJ['ok']), '匿名访问 whiteboard_api list 应返回 403 JSON，实际 HTTP ' . $code);
    [$code] = $http($base . '/whiteboard_image.php?class_id=' . rawurlencode($cid) . '&file=' . str_repeat('a', 32) . '.jpg');
    secCheck($code === 403, '匿名访问白板图片（无签名）应返回 403，实际 HTTP ' . $code);
    [$code] = $http($base . '/whiteboard_image.php?class_id=' . rawurlencode($cid) . '&file=' . str_repeat('a', 32) . '.jpg&sig=bad');
    secCheck($code === 403, '篡改签名的白板图片应返回 403，实际 HTTP ' . $code);

    // 匿名展示页 JSON → need_auth
    [$code, $body] = $http($base . '/display.php?json=1&id=' . rawurlencode($cid));
    $j = json_decode($body, true);
    secCheck(is_array($j) && empty($j['ok']) && (($j['code'] ?? '') === 'need_auth'), '未登录 display.php?json=1 应返回 need_auth');

    // 匿名媒体（不带签名）→ 403
    $galleryFile = __DIR__ . '/../web/data/classes/' . $cid . '/gallery.json';
    $galleryItem = null;
    if (is_file($galleryFile)) {
        $gallery = json_decode((string)file_get_contents($galleryFile), true);
        foreach ((array)$gallery as $it) if (is_array($it) && !empty($it['image'])) { $galleryItem = $it; break; }
    }
    if ($galleryItem !== null) {
        $imgFile = (string)($galleryItem['compressed_image'] ?? '') ?: (string)$galleryItem['image'];
        [$code] = $http($base . '/upload.php?class_id=' . rawurlencode($cid) . '&file=' . rawurlencode($imgFile));
        secCheck($code === 403, '匿名直链 upload.php 应返回 403，实际 ' . $code);
        // 签名后可读
        $signed = $base . '/' . lwMediaUrl($cid, $imgFile, 'upload');
        [$code, $body] = $http($signed);
        secCheck($code === 200 && strlen($body) > 0, '带合法签名的媒体应可读取，实际 ' . $code);

        // 图集公开 API：未启用密钥 → 403；配置密钥后无密钥 403、带密钥 200
        $settingsFile = __DIR__ . '/../web/data/settings.json';
        $rawSettings = is_file($settingsFile) ? (string)file_get_contents($settingsFile) : '';
        $settings = json_decode($rawSettings, true);
        if (!is_array($settings)) $settings = [];
        $keyName = 'gallery_api_key_' . $cid;
        $oldKey = $settings[$keyName] ?? null;
        $testKey = 'SecTestKey1234567890';
        $settings[$keyName] = $testKey;
        file_put_contents($settingsFile, json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        try {
            [$code] = $http($base . '/gallery_api.php?class_id=' . rawurlencode($cid));
            secCheck($code === 403, '未携带密钥调用图集 API 应返回 403，实际 ' . $code);
            [$code] = $http($base . '/gallery_api.php?class_id=' . rawurlencode($cid) . '&apikey=wrongkey');
            secCheck($code === 403, '错误密钥调用图集 API 应返回 403，实际 ' . $code);
            [$code, $body] = $http($base . '/gallery_api.php?class_id=' . rawurlencode($cid) . '&apikey=' . rawurlencode($testKey));
            secCheck($code === 200, '正确密钥调用图集 API 应返回 200，实际 ' . $code);
            $j = json_decode($body, true);
            secCheck(is_array($j) && !empty($j['success']) && !empty($j['image_url']) && !empty($j['thumb_url']), '图集 API 应返回 success 与签名媒体地址');
            if (is_array($j) && !empty($j['image_url'])) {
                [$ic] = $http((string)$j['image_url']);
                secCheck($ic === 200, '图集 API 返回的签名 image_url 应可直接读取，实际 ' . $ic);
            }
        } finally {
            if ($oldKey === null) unset($settings[$keyName]); else $settings[$keyName] = $oldKey;
            file_put_contents($settingsFile, json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}

if ($fail) {
    fwrite(STDERR, "✗ 安全回归失败（" . count($fail) . " 项）：\n");
    foreach (array_unique($fail) as $f) fwrite(STDERR, "  - $f\n");
    exit(1);
}
echo "✓ 安全回归通过" . ($base !== '' ? "（含 HTTP 端到端）" : "（纯函数）") . "\n";
