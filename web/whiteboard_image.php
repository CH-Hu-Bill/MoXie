<?php
/**
 * 讲题白板图片输出（班级登录 Cookie / 媒体签名 / APP 令牌三选一）
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/whiteboard.php';

function wbImageError(string $message, int $code): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    echo $message;
    exit;
}

$classId = reqGet('class_id');
$file = reqGet('file');
if ($classId === '' || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $classId)) {
    wbImageError('班级参数无效', 400);
}
$classes = Database::getClasses();
if (!isset($classes[$classId])) wbImageError('班级不存在', 404);
if (!whiteboardValidFile($file)) wbImageError('文件名无效', 400);
if (!lwMediaAccessAllowed($classId, $classes[$classId], 'whiteboard', $file)) {
    wbImageError('无权访问该班级图片，请先通过班级验证', 403);
}
$path = whiteboardUploadDir($classId) . DIRECTORY_SEPARATOR . $file;
if (!is_file($path)) wbImageError('文件不存在', 404);

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
$mime = $types[$ext] ?? 'application/octet-stream';
$size = @filesize($path);
if ($size === false) wbImageError('文件不可读', 500);

header('Content-Type: ' . $mime);
header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=31536000, immutable');
$etag = '"' . substr(md5($file . '|' . $size . '|' . (int)@filemtime($path)), 0, 24) . '"';
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int)@filemtime($path)) . ' GMT');

$ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === '*')) {
    header('HTTP/1.1 304 Not Modified');
    header('Content-Length: 0');
    exit;
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') exit;
readfile($path);
