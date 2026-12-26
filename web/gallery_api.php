<?php
/**
 * 图集公开 API（2.5.0 重做）
 *
 * 定位：给外部展示/壁纸脚本按班级安全获取「随机一张图集图片 + 描述」。
 * 严格访问控制（安全评估 VULN-04）：
 *   - 必须在班级设置中启用 API 密钥并调用时携带（默认关闭，未启用一律 403）；
 *   - 密钥可用 ?apikey=xxx / 请求头 X-Api-Key: xxx / Authorization: Bearer xxx；
 *   - 每次随机返回一张合法媒体（过滤回收站/损坏文件/压缩中视频，优先压缩后的版本）；
 *   - 同设备（IP）连续两次不重复（按 IP+班级 记录上次文件，30 天清理）；
 *   - 媒体地址带 HMAC 签名（upload.php / video_thumb.php 均需鉴权，不能匿名直链）。
 *
 * 用法：
 *   GET gallery_api.php?class_id={id}&apikey={key}
 * 返回（保持 2.0 基本字段，并补充新字段）：
 *   { success, id, image_url, thumb_url, type(static|gif|mp4|live), description,
 *     uploaded_at, uploader_name, width, height, live_video_url, total }
 *
 * 响应不缓存（no-store）；配有限流（120 次/分钟/IP/班级）。
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/ratelimit.php';
require_once 'inc/gallery_compress.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');

function galleryApiJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    galleryApiJson(['success' => false, 'error' => '仅支持 GET'], 405);
}

$classId = trim((string)reqGet('class_id'));
if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $classId) || strlen($classId) > 80) {
    galleryApiJson(['success' => false, 'error' => '无效的班级ID'], 400);
}

$classes = Database::getClasses();
if (!isset($classes[$classId])) {
    galleryApiJson(['success' => false, 'error' => '班级不存在'], 404);
}

// API 密钥：必须由班级设置启用并配置；不再支持「未配置即匿名可读」
$settings = Database::getSettings();
$apiKey = trim((string)($settings['gallery_api_key_' . $classId] ?? ''));
if ($apiKey === '' || strlen($apiKey) < 8) {
    galleryApiJson(['success' => false, 'error' => '该班级未启用图集 API（请先在班级设置中配置 API 密钥）'], 403);
}
$providedKey = '';
if (isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY'])) {
    $providedKey = trim($_SERVER['HTTP_X_API_KEY']);
} elseif (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(.+)$/i', trim((string)$_SERVER['HTTP_AUTHORIZATION']), $m)) {
    $providedKey = trim($m[1]);
} else {
    $providedKey = trim((string)reqGet('apikey'));
}
if ($providedKey === '' || !hash_equals($apiKey, $providedKey)) {
    galleryApiJson(['success' => false, 'error' => 'API 密钥无效'], 403);
}

// 限流：按 IP + 班级
$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
list($allow, $retry) = RateLimiter::check('gallery_api:' . $classId, $clientIp, 120, 60);
if (!$allow) {
    header('Retry-After: ' . max(1, (int)$retry));
    galleryApiJson(['success' => false, 'error' => '请求过于频繁，请稍后再试'], 429);
}

// 清理超时卡死的压缩标记，避免 API 长期跳过视频
try { galleryCompressExpireStuck($classId, 1800); } catch (Throwable $e) {}

$gallery = Database::getClassData($classId, 'gallery');
if (!is_array($gallery)) $gallery = [];
$eligible = [];
foreach ($gallery as $item) {
    if (!is_array($item)) continue;
    $imgFile = (string)($item['image'] ?? '');
    if ($imgFile === '' || Database::getUploadedImagePath($classId, $imgFile) === null) continue;
    $st = (string)($item['compression_status'] ?? '');
    if (in_array($st, ['pending', 'processing'], true)) continue;
    $liveFile = (string)($item['live_video'] ?? '');
    if ($liveFile !== '' && Database::getUploadedImagePath($classId, $liveFile) === null) $liveFile = '';
    $compFile = (string)($item['compressed_image'] ?? '');
    if ($compFile !== '' && Database::getUploadedImagePath($classId, $compFile) === null) $compFile = '';
    $effective = $compFile !== '' ? $compFile : $imgFile;
    $ext = strtolower(pathinfo($effective, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4'], true)) continue;
    $serverBase = lwBaseUrl() . rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')), '/\\') . '/';
    $siteBase = rtrim($serverBase, '/');
    $isMp4 = $ext === 'mp4';
    $isLive = $liveFile !== '' && !$isMp4;
    $type = $isLive ? 'live' : ($ext === 'gif' ? 'gif' : ($isMp4 ? 'mp4' : 'static'));
    $imagePath = lwMediaUrl($classId, $effective, 'upload');
    $thumbPath = $isMp4 ? lwMediaUrl($classId, $effective, 'vthumb') : ($imagePath . '&thumb=1');
    // 文件名级身份（用于同设备不重复）
    $item['_effective'] = $effective;
    $item['_type'] = $type;
    $item['_image_url'] = $siteBase . '/' . $imagePath;
    $item['_thumb_url'] = $siteBase . '/' . $thumbPath;
    $item['_live_url'] = ($isLive && $liveFile !== '') ? ($siteBase . '/' . lwMediaUrl($classId, $liveFile, 'upload')) : null;
    $eligible[] = $item;
}
$total = count($eligible);

if ($total === 0) {
    galleryApiJson([
        'success' => true,
        'id' => null,
        'image_url' => null,
        'thumb_url' => null,
        'type' => 'static',
        'description' => '',
        'uploaded_at' => '',
        'uploader_name' => '',
        'width' => 0,
        'height' => 0,
        'live_video_url' => null,
        'total' => 0,
    ]);
}

// 同设备不连续重复：按 IP + 班级 记录上次返回的媒体文件（用文件名作为身份）
$pickKey = substr(hash('sha256', $classId . ':' . $clientIp), 0, 16);
$picked = null;
Database::update('gallery_random.json', function ($data) use ($pickKey, $eligible, $total, &$picked) {
    if (!is_array($data)) $data = [];
    $now = time();
    foreach ($data as $k => $rec) {
        if (is_array($rec) && ($now - (int)($rec['_ts'] ?? 0)) > 2592000) unset($data[$k]);
    }
    $lastFile = isset($data[$pickKey]) && is_array($data[$pickKey]) ? (string)($data[$pickKey]['file'] ?? '') : '';
    $candidates = $eligible;
    if ($total > 1 && $lastFile !== '') {
        $filtered = array_values(array_filter($eligible, function ($it) use ($lastFile) {
            return (string)($it['_effective'] ?? '') !== $lastFile;
        }));
        if (count($filtered) > 0) $candidates = $filtered;
    }
    $picked = $candidates[random_int(0, count($candidates) - 1)];
    $data[$pickKey] = ['file' => (string)($picked['_effective'] ?? ''), '_ts' => $now];
    return $data;
});

galleryApiJson([
    'success' => true,
    'id' => (string)($picked['id'] ?? ''),
    'image_url' => $picked['_image_url'],
    'thumb_url' => $picked['_thumb_url'],
    'type' => $picked['_type'],
    'description' => (string)($picked['description'] ?? ''),
    'uploaded_at' => (string)($picked['uploaded_at'] ?? ''),
    'uploader_name' => (string)($picked['uploader_name'] ?? ''),
    'width' => (int)($picked['width'] ?? 0),
    'height' => (int)($picked['height'] ?? 0),
    'live_video_url' => $picked['_live_url'],
    'total' => $total,
]);
