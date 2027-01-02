<?php
/**
 * 讲题白板 API（按班级隔离 + 班级鉴权 + CSRF）
 * actions: list | get | save | delete | ai_recognize
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/whiteboard.php';
require_once 'inc/upload_limits.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function wbJson(array $arr, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$classId = reqGet('class_id');
if ($classId === '' || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $classId)) {
    wbJson(['ok' => false, 'error' => '班级参数无效'], 400);
}
$classes = Database::getClasses();
if (!isset($classes[$classId])) wbJson(['ok' => false, 'error' => '班级不存在'], 404);
if (!isClassAuthenticated($classId, $classes[$classId])) {
    wbJson(['ok' => false, 'error' => '请先验证班级口令后再使用讲题白板'], 403);
}

$action = reqGet('action');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($action === 'list') {
    if ($method !== 'GET') wbJson(['ok' => false, 'error' => '请求方式不正确'], 405);
    $store = whiteboardReadStore($classId);
    $cards = [];
    foreach ($store['cards'] as $c) {
        $cards[] = whiteboardCardOut($classId, $c, false);
    }
    usort($cards, function ($a, $b) {
        return (int)($b['updatedAt'] ?? 0) <=> (int)($a['updatedAt'] ?? 0);
    });
    wbJson(['ok' => true, 'cards' => $cards]);
}

if ($action === 'get') {
    if ($method !== 'GET') wbJson(['ok' => false, 'error' => '请求方式不正确'], 405);
    $id = reqGet('id');
    if (!whiteboardValidCardId($id)) wbJson(['ok' => false, 'error' => '卡片 ID 无效'], 400);
    $store = whiteboardReadStore($classId);
    foreach ($store['cards'] as $c) {
        if (is_array($c) && (string)($c['id'] ?? '') === $id) {
            wbJson(['ok' => true, 'card' => whiteboardCardOut($classId, $c, true)]);
        }
    }
    wbJson(['ok' => false, 'error' => '卡片不存在'], 404);
}

/* ---------- 以下是写操作：必须 POST + CSRF ---------- */
if ($method !== 'POST') wbJson(['ok' => false, 'error' => '请求方式不正确'], 405);
$csrf = isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])
    ? $_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if ($csrf === '' || !verifyCsrfToken($csrf)) {
    wbJson(['ok' => false, 'error' => '请求已过期，请刷新页面重试'], 403);
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，避免长请求阻塞其它页面

if (lwPostBodyTooLarge()) {
    wbJson(['ok' => false, 'error' => lwPostTooLargeMessage()], 413);
}
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > 64 * 1024 * 1024) {
    wbJson(['ok' => false, 'error' => '内容过大（单次请求最多 64MB）'], 413);
}
$raw = file_get_contents('php://input');
if ($raw === false || trim($raw) === '') {
    wbJson(['ok' => false, 'error' => '请求内容为空'], 400);
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    wbJson(['ok' => false, 'error' => '请求不是合法 JSON'], 400);
}

if ($action === 'save') {
    $res = whiteboardSaveCard($classId, $in);
    if (empty($res['ok'])) {
        wbJson(['ok' => false, 'error' => (string)($res['error'] ?? '保存失败')], 400);
    }
    wbJson(['ok' => true, 'card' => $res['card']]);
}

if ($action === 'delete') {
    $id = isset($in['id']) && is_scalar($in['id']) ? (string)$in['id'] : '';
    if ($id === '') wbJson(['ok' => false, 'error' => '缺少 id'], 400);
    $res = whiteboardDeleteCard($classId, $id);
    if (empty($res['ok'])) {
        wbJson(['ok' => false, 'error' => (string)($res['error'] ?? '删除失败')], 400);
    }
    wbJson(['ok' => true]);
}

if ($action === 'ai_recognize') {
    $image = isset($in['image']) && is_string($in['image']) ? $in['image'] : '';
    if ($image === '') wbJson(['ok' => false, 'error' => '缺少题目图片'], 400);
    if (strlen($image) > 12 * 1024 * 1024) {
        wbJson(['ok' => false, 'error' => '图片过大，请换一张小一点的图片后重试'], 413);
    }
    if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#i', $image)) {
        wbJson(['ok' => false, 'error' => '图片格式不支持'], 400);
    }
    require_once 'inc/api.php';
    $r = AIClient::recognizeWhiteboard($classId, $image);
    if (empty($r['success'])) {
        wbJson(['ok' => false, 'error' => (string)($r['error'] ?? '识别失败')], 200);
    }
    wbJson(['ok' => true, 'content' => (string)($r['content'] ?? '')]);
}

wbJson(['ok' => false, 'error' => '未知操作'], 400);
