<?php
/**
 * 班级图集 — 图片上传 + 画廊展示
 * 用户上传图片并配文，以画廊形式展示。
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/gallery_compress.php';
require_once 'inc/history.php';
require_once 'inc/motion_photo.php';
require_once 'inc/gallery_trash.php';
require_once 'inc/upload_limits.php';
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];
requireClassAuth($classId, $class);
$lwUploadLimits = lwUploadLimits();

// 请求体超过 post_max_size 时 PHP 会丢弃整个 $_POST/$_FILES：给前端明确的 JSON 错误，而不是返回整页 HTML
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['action']) && lwPostBodyTooLarge()) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'error' => lwPostTooLargeMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

// 每次进页面顺手清掉回收站里过期的条目（成本是读一次小 json）
try { galleryTrashPurge($classId); } catch (Throwable $e) {}
// 2.4.3：超时未完成的压缩（没有 worker / 队列卡死）清掉压缩标记并保留原视频，避免一直显示「等待压缩」
try { galleryCompressExpireStuck($classId, 1800); } catch (Throwable $e) {}

$gallery = Database::getClassData($classId, 'gallery');
if (!is_array($gallery)) $gallery = [];

// 自愈：过滤掉图片文件已丢失的条目，并清理 gallery.json
// 2.4.0：旧数据里单独存 compressed_image 的条目在这里提升为正式 image，
//       原文件写库成功后删除（服务器只保留压缩后的版本）。
// 清理在文件锁内进行（updateClassData），避免与 save_gallery 并发时用旧数组覆盖丢条目
$validGallery = [];
$cleaned = false;
$oldToDelete = [];
foreach ($gallery as $item) {
    $imgFile = (string)($item['image'] ?? '');
    if ($imgFile === '' || Database::getUploadedImagePath($classId, $imgFile) === null) { $cleaned = true; continue; }
    $live = (string)($item['live_video'] ?? '');
    if ($live !== '' && Database::getUploadedImagePath($classId, $live) === null) {
        unset($item['live_video']);
        $item['type'] = 'image';
        $cleaned = true;
    }
    $old = null;
    [$item, $promoted] = galleryPromoteCompressed($classId, $item, $old);
    if ($promoted) {
        $cleaned = true;
        if ($old !== null) $oldToDelete[] = $old;
    }
    $validGallery[] = $item;
}
if ($cleaned) {
    $writeOld = [];
    $res = Database::updateClassData($classId, 'gallery', function ($latest) use ($classId, &$writeOld) {
        if (!is_array($latest)) return null;
        $valid = [];
        foreach ($latest as $item) {
            $imgFile = (string)($item['image'] ?? '');
            if ($imgFile === '' || Database::getUploadedImagePath($classId, $imgFile) === null) continue;
            $live = (string)($item['live_video'] ?? '');
            if ($live !== '' && Database::getUploadedImagePath($classId, $live) === null) {
                unset($item['live_video']);
                $item['type'] = 'image';
            }
            $old = null;
            [$item, $promoted] = galleryPromoteCompressed($classId, $item, $old);
            if ($promoted && $old !== null) $writeOld[] = $old;
            $valid[] = $item;
        }
        return $valid;
    });
    if ($res !== false) {
        foreach (array_unique(array_merge($oldToDelete, $writeOld)) as $oldName) {
            galleryCleanupPromotedOld($classId, $oldName);
        }
    }
    $gallery = $validGallery;
}
$csrfToken = csrfToken();
$galleryVideoPreview = (Database::getSettings()['gallery_video_preview_' . $classId] ?? '1') !== '0';

// ========== ?json=1 数据接口（供上传成功后局部刷新网格，不整页跳转） ==========
if (reqGet('json') === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => true, 'items' => $gallery], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

// ========== save_gallery ==========
if (isset($_POST['action']) && $_POST['action'] === 'save_gallery') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $image = $_FILES['image'] ?? null;
    if (!$image || ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => '请选择图片']); exit;
    }
    $desc = trim(sanitizePlainText(reqPost('description')));
    $isMultiUpload = reqPost('multi') === '1';
    if ($desc === '' && !$isMultiUpload) { echo json_encode(['success' => false, 'error' => '单文件上传请填写描述']); exit; }
    if (mb_strlen($desc) > 500) { echo json_encode(['success' => false, 'error' => '描述不能超过500字']); exit; }
    $isGif = false;
    $isMp4 = false;
    $galleryW = 0;
    $galleryH = 0;
    if (isset($image['tmp_name']) && is_file($image['tmp_name'])) {
        $info = @getimagesize($image['tmp_name']);
        $isGif = is_array($info) && ($info[2] ?? 0) === IMAGETYPE_GIF;
        if (is_array($info)) { $galleryW = (int)$info[0]; $galleryH = (int)$info[1]; }
        if (!$isGif) $isMp4 = Database::isMp4File($image['tmp_name']);
    }
    if ($isMp4) {
        if (($image['size'] ?? 0) > Database::MP4_MAX_BYTES) { echo json_encode(['success' => false, 'error' => '视频最大 ' . round(Database::MP4_MAX_BYTES / 1048576) . 'MB']); exit; }
    } else {
        $maxBytes = $isGif ? Database::GIF_MAX_BYTES : Database::GALLERY_IMAGE_MAX_BYTES;
        if (($image['size'] ?? 0) > $maxBytes) { echo json_encode(['success' => false, 'error' => $isGif ? 'GIF 动图最大 16MB' : '图片最大 100MB']); exit; }
    }

    $liveTmp = null;
    $liveWarning = '';
    if (!$isGif && !$isMp4 && isset($image['tmp_name']) && is_file($image['tmp_name'])) {
        $liveTmp = motionPhotoExtractVideo($image['tmp_name']);
    }

    try {
        $filename = Database::saveUploadedImage($classId, $image['tmp_name']);
    } catch (RuntimeException $e) {
        if ($liveTmp) @unlink($liveTmp);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]); exit;
    }

    $liveFile = null;
    if ($liveTmp) {
        try {
            $liveFile = Database::saveMp4Image($classId, $liveTmp);
        } catch (Throwable $e) {
            $liveWarning = '实况视频保存失败，已按普通图片上传';
        } finally {
            @unlink($liveTmp);
        }
    }
    // 首帧缩略图由 CLI 计划任务 cron_gallery_thumbs.php 生成（FPM 禁用了 exec/proc_open，
    // 这里不再内联调用，避免在请求路径加载 composer/php-ffmpeg 引发偶发超时或 PHP 警告污染 JSON）

    // 2.2：用户选择压缩的视频，上传成功后入队转码（异步，不阻塞本次请求）
    $compressRequested = reqPost('compress') === '1';
    $compressQuality = (int)reqPost('compress_quality', '80');
    $compressFields = [];
    if ($isMp4 && !$liveFile) {
        $compressFields = $compressRequested
            ? galleryCompressAfterUpload($classId, $filename, (int)($image['size'] ?? 0), $compressQuality)
            : galleryCompatAfterUpload($classId, $filename);
    }

    $id = bin2hex(random_bytes(16));
    try {
        $result = Database::updateClassData($classId, 'gallery', function($latest) use ($id, $filename, $desc, $liveFile, $isMp4, $galleryW, $galleryH, $compressFields) {
            if (!is_array($latest)) $latest = [];
            $item = [
                'id' => $id,
                'image' => $filename,
                'description' => $desc,
                'uploaded_at' => date('Y-m-d H:i:s'),
                'type' => $liveFile ? 'live' : ($isMp4 ? 'video' : 'image'),
                'width' => (int)$galleryW,
                'height' => (int)$galleryH,
                'uploader_name' => '网页',
            ];
            if ($liveFile) $item['live_video'] = $liveFile;
            if (!empty($compressFields)) $item = array_merge($item, $compressFields);
            array_unshift($latest, $item);
            return $latest;
        });
        if ($result === false) throw new RuntimeException('数据保存失败');
        // 首帧缩略图交给后台任务 / video_thumb.php 按需生成，避免阻塞上传响应
    } catch (Throwable $e) {
        // 写库失败：回滚已落盘的文件与缩略图，避免孤儿文件泄漏
        Database::deleteUploadedImage($classId, $filename);
        Database::deleteVideoThumb($classId, $filename);
        if ($liveFile) {
            Database::deleteUploadedImage($classId, $liveFile);
            Database::deleteVideoThumb($classId, $liveFile);
        }
        echo json_encode(['success' => false, 'error' => '保存失败，请重试']); exit;
    }
    echo json_encode(['success' => true, 'id' => $id, 'live' => $liveFile !== null, 'live_warning' => $liveWarning ?: null]); exit;
}

// ========== 压缩推进（无计划任务时的自愈回退） ==========
/**
 * 前端在上传压缩视频后主动「喂」任务：每次处理 1 条、最多 15 秒。
 * 这样即使没配 cron / 计划任务（例如 php -S、Termux），压缩也会在后台被逐步推进；
 * 超时未完成的会退回 pending，下次继续，不会被误判 failed。
 * PHP-FPM 环境 proc_open 被禁 → 返回 disabled，由计划任务负责。
 */
if (isset($_POST['action']) && $_POST['action'] === 'compress_tick') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传

    $countPending = function () use ($classId) {
        $list = Database::getClassData($classId, 'gallery');
        $n = 0;
        if (is_array($list)) {
            foreach ($list as $it) {
                if (is_array($it) && ($it['compression_status'] ?? '') === 'pending') $n++;
            }
        }
        return $n;
    };

    if (!function_exists('proc_open')) {
        echo json_encode([
            'success' => true, 'worked' => 0, 'status' => 'disabled',
            'remaining' => $countPending(),
            // 2.2.x：把「为什么不会压」说清楚，并给出可执行的补救方式
            'message' => '服务器禁用了 proc_open（PHP-FPM 常见），视频压缩必须由计划任务执行：'
                . '请在面板计划任务里每分钟运行 php bin/compress_gallery.php',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 2.2.x：先回收上次中断遗留的 processing，避免前端一直看到「压缩中」
    galleryCompressReapStale(900);

    $claimed = null;
    Database::updateClassData($classId, 'gallery', function ($latest) use (&$claimed) {
        if (!is_array($latest)) return null;
        foreach ($latest as $i => $it) {
            if (!is_array($it)) continue;
            if (($it['compression_status'] ?? '') !== 'pending') continue;
            if (($it['type'] ?? '') !== 'video') continue;
            $latest[$i]['compression_status'] = 'processing';
            $latest[$i]['compression_started_at'] = date('Y-m-d H:i:s');
            $claimed = [
                'id' => (string)($it['id'] ?? ''),
                'image' => (string)($it['image'] ?? ''),
                'quality' => (int)($it['compression_quality'] ?? 80),
                'compression_auto' => (string)($it['compression_auto'] ?? ''),
            ];
            return $latest;
        }
        return null;
    });

    if ($claimed === null) {
        echo json_encode(['success' => true, 'worked' => 0, 'status' => 'idle', 'remaining' => 0], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $status = 'done';
    $error = '';
    try {
        $fields = galleryCompressVideo($classId, ['id' => $claimed['id'], 'image' => $claimed['image'], 'compression_auto' => $claimed['compression_auto'] ?? ''], $claimed['quality'], 15);
        // 压缩件替换正式文件并删除原视频（只保留压缩版）
        if (!galleryCompressApply($classId, $claimed['id'], $fields)) {
            throw new RuntimeException('压缩结果写入失败', 2);
        }
    } catch (Throwable $e) {
        if ($e->getCode() === 2) {
            // 时间不够：退回 pending，留待下次（不写 failed）
            $status = 'retry';
            Database::updateClassData($classId, 'gallery', function ($latest) use ($claimed) {
                if (!is_array($latest)) return null;
                foreach ($latest as $i => $it) {
                    if (!is_array($it) || (string)($it['id'] ?? '') !== $claimed['id']) continue;
                    $latest[$i]['compression_status'] = 'pending';
                    return $latest;
                }
                return null;
            });
        } else {
            $status = 'failed';
            $error = mb_substr($e->getMessage(), 0, 200);
            Database::updateClassData($classId, 'gallery', function ($latest) use ($claimed, $error) {
                if (!is_array($latest)) return null;
                foreach ($latest as $i => $it) {
                    if (!is_array($it) || (string)($it['id'] ?? '') !== $claimed['id']) continue;
                    $latest[$i]['compression_status'] = 'failed';
                    $latest[$i]['compression_error'] = $error;
                    return $latest;
                }
                return null;
            });
        }
    }

    echo json_encode([
        'success' => true, 'worked' => 1, 'status' => $status,
        'id' => $claimed['id'], 'remaining' => $countPending(),
        'error' => $error,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ========== 分片上传（S5）：大文件按服务端安全分片大小切片传，最后服务端拼装校验 ==========
// 分片大小随 php.ini 自适应（300M/310M 部署仍为 8MB；默认 2M/8M 部署降到 ~1.9MB，避免 post_max_size 丢字段）
define('LW_CHUNK_BYTES', max(64 * 1024, (int)$lwUploadLimits['chunk']));
const LW_CHUNK_MAX_AGE = 3 * 3600;       // 3 小时没传完的分片自动清掉

function galleryChunkRoot(string $classId): string {
    return Database::getClassDir($classId) . DIRECTORY_SEPARATOR . 'chunks';
}
function galleryChunkDir(string $classId, string $uploadId): string {
    return galleryChunkRoot($classId) . DIRECTORY_SEPARATOR . $uploadId;
}
/** 清理过期的分片目录 */
function galleryChunkCleanup(string $classId, ?string $only = null): void {
    $root = galleryChunkRoot($classId);
    if (!is_dir($root)) return;
    $targets = $only !== null ? [$root . DIRECTORY_SEPARATOR . $only] : (glob($root . DIRECTORY_SEPARATOR . '*') ?: []);
    foreach ($targets as $dir) {
        if (!is_dir($dir)) continue;
        if ($only === null && (time() - (int)@filemtime($dir)) < LW_CHUNK_MAX_AGE) continue;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
    }
    @rmdir($root);
}

if (isset($_POST['action']) && $_POST['action'] === 'upload_chunk') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $uid = (string)reqPost('upload_id');
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) { echo json_encode(['success' => false, 'error' => '分片参数无效']); exit; }
    $index = (int)reqPost('index');
    $total = (int)reqPost('total');
    if ($index < 0 || $total < 1 || $total > 8192 || $index >= $total) { echo json_encode(['success' => false, 'error' => '分片参数无效']); exit; }
    $chunk = $_FILES['chunk'] ?? null;
    if (!$chunk || ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { echo json_encode(['success' => false, 'error' => '分片接收失败']); exit; }
    if (($chunk['size'] ?? 0) > LW_CHUNK_BYTES + 1048576) { echo json_encode(['success' => false, 'error' => '分片过大']); exit; }
    $dir = galleryChunkDir($classId, $uid);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) { echo json_encode(['success' => false, 'error' => '临时目录不可用']); exit; }
    if (!@move_uploaded_file($chunk['tmp_name'], $dir . DIRECTORY_SEPARATOR . $index . '.part')) {
        echo json_encode(['success' => false, 'error' => '分片保存失败']); exit;
    }
    echo json_encode(['success' => true, 'index' => $index]); exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'upload_cancel') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $uid = (string)reqPost('upload_id');
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) { echo json_encode(['success' => false, 'error' => '分片参数无效']); exit; }
    galleryChunkCleanup($classId, $uid);
    echo json_encode(['success' => true]); exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'upload_finish') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $uid = (string)reqPost('upload_id');
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) { echo json_encode(['success' => false, 'error' => '分片参数无效']); exit; }
    $total = (int)reqPost('total');
    if ($total < 1 || $total > 8192) { echo json_encode(['success' => false, 'error' => '分片参数无效']); exit; }
    $desc = trim(sanitizePlainText(reqPost('description')));
    $isMultiUpload = reqPost('multi') === '1';
    if ($desc === '' && !$isMultiUpload) { echo json_encode(['success' => false, 'error' => '单文件上传请填写描述']); exit; }
    if (mb_strlen($desc) > 500) { echo json_encode(['success' => false, 'error' => '描述不能超过500字']); exit; }

    $dir = galleryChunkDir($classId, $uid);
    if (!is_dir($dir)) { echo json_encode(['success' => false, 'error' => '分片已过期，请重新上传']); exit; }
    $size = 0;
    for ($i = 0; $i < $total; $i++) {
        $part = $dir . DIRECTORY_SEPARATOR . $i . '.part';
        if (!is_file($part)) { echo json_encode(['success' => false, 'error' => '分片缺失（第 ' . ($i + 1) . ' 片），请重新上传']); exit; }
        $size += (int)@filesize($part);
    }
    if ($size > Database::MP4_MAX_BYTES) {
        galleryChunkCleanup($classId, $uid);
        echo json_encode(['success' => false, 'error' => '文件最大 ' . round(Database::MP4_MAX_BYTES / 1048576) . 'MB']); exit;
    }

    // 临时拼装文件直接放在目标 uploads 目录：随后 saveMp4Image 可同盘 rename，避免再整文件复制一次
    $uploadDir = Database::getUploadsDirectory($classId);
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        galleryChunkCleanup($classId, $uid);
        echo json_encode(['success' => false, 'error' => '上传目录不可用']); exit;
    }
    $tmp = @tempnam($uploadDir, '.lwchunk_');
    if ($tmp === false) {
        galleryChunkCleanup($classId, $uid);
        echo json_encode(['success' => false, 'error' => '临时文件不可用']); exit;
    }
    $out = @fopen($tmp, 'wb');
    if (!$out) { @unlink($tmp); galleryChunkCleanup($classId, $uid); echo json_encode(['success' => false, 'error' => '临时文件不可用']); exit; }
    for ($i = 0; $i < $total; $i++) {
        $in = @fopen($dir . DIRECTORY_SEPARATOR . $i . '.part', 'rb');
        if ($in) { stream_copy_to_stream($in, $out); fclose($in); }
    }
    fclose($out);

    // 分片拼装后按实际类型保存：图片 / GIF / 实况 / MP4 都走分片，不再只限视频
    $isMp4 = Database::isMp4File($tmp);
    $isGif = false;
    $galleryW = 0; $galleryH = 0;
    if (!$isMp4) {
        $infoUp = @getimagesize($tmp);
        if (is_array($infoUp)) {
            $galleryW = (int)$infoUp[0];
            $galleryH = (int)$infoUp[1];
            $isGif = ($infoUp[2] ?? 0) === IMAGETYPE_GIF;
        }
    }
    $maxBytes = $isMp4 ? Database::MP4_MAX_BYTES : ($isGif ? Database::GIF_MAX_BYTES : Database::GALLERY_IMAGE_MAX_BYTES);
    if ($size > $maxBytes) {
        @unlink($tmp);
        galleryChunkCleanup($classId, $uid);
        echo json_encode(['success' => false, 'error' => ($isGif ? 'GIF 动图最大 16MB' : ($isMp4 ? '视频最大 1GB' : '图片最大 100MB'))], JSON_UNESCAPED_UNICODE); exit;
    }
    $liveTmp = null;
    if (!$isMp4 && !$isGif && is_file($tmp)) {
        $liveTmp = motionPhotoExtractVideo($tmp);
    }
    $liveFile = null;
    if ($liveTmp) {
        try { $liveFile = Database::saveMp4Image($classId, $liveTmp); } catch (Throwable $e) {}
        finally { @unlink($liveTmp); }
    }
    try {
        $filename = Database::saveUploadedImage($classId, $tmp);
    } catch (RuntimeException $e) {
        if ($liveFile) Database::deleteUploadedImage($classId, $liveFile);
        @unlink($tmp);
        galleryChunkCleanup($classId, $uid);
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); exit;
    } finally {
        @unlink($tmp);
    }
    galleryChunkCleanup($classId, $uid);

    // 2.6.0：分片上传支持手动压缩入队；未选压缩时自动检测非 H.264 并兼容转码
    $compressFields = [];
    if ($isMp4 && !$liveFile) {
        if (reqPost('compress') === '1') {
            $compressFields = galleryCompressAfterUpload($classId, $filename, (int)$size, (int)reqPost('compress_quality', '80'));
        } else {
            $compressFields = galleryCompatAfterUpload($classId, $filename);
        }
    }

    $id = bin2hex(random_bytes(16));
    try {
        $result = Database::updateClassData($classId, 'gallery', function($latest) use ($id, $filename, $desc, $liveFile, $isMp4, $isGif, $galleryW, $galleryH, $compressFields) {
            if (!is_array($latest)) $latest = [];
            $item = [
                'id' => $id,
                'image' => $filename,
                'description' => $desc,
                'uploaded_at' => date('Y-m-d H:i:s'),
                'type' => $liveFile ? 'live' : ($isMp4 ? 'video' : 'image'),
                'width' => (int)$galleryW,
                'height' => (int)$galleryH,
                'uploader_name' => '网页',
            ];
            if ($liveFile) $item['live_video'] = $liveFile;
            if (!empty($compressFields)) $item = array_merge($item, $compressFields);
            array_unshift($latest, $item);
            return $latest;
        });
        if ($result === false) throw new RuntimeException('数据保存失败');
        // 首帧缩略图交给后台任务 / video_thumb.php 按需生成，避免阻塞上传响应
    } catch (Throwable $e) {
        Database::deleteUploadedImage($classId, $filename);
        if ($liveFile) Database::deleteUploadedImage($classId, $liveFile);
        echo json_encode(['success' => false, 'error' => '保存失败，请重试']); exit;
    }
    echo json_encode(['success' => true, 'id' => $id, 'chunked' => true, 'live' => $liveFile !== null]); exit;
}

// GET 请求顺手清理 3 小时前没传完的分片目录
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    try { galleryChunkCleanup($classId); } catch (Throwable $e) {}
}

// ========== update_gallery ==========
if (isset($_POST['action']) && $_POST['action'] === 'update_gallery') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $id = reqPost('id');
    // 条目 ID 只在 gallery.json 内匹配（不拼路径），兼容历史/演示数据的短 ID
    if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $id)) { echo json_encode(['success' => false, 'error' => '无效ID']); exit; }
    $desc = sanitizePlainText(reqPost('description'));
    if ($desc === '') { echo json_encode(['success' => false, 'error' => '描述不能为空']); exit; }
    if (mb_strlen($desc) > 500) { echo json_encode(['success' => false, 'error' => '描述不能超过500字']); exit; }
    $updated = false;
    Database::updateClassData($classId, 'gallery', function($latest) use ($id, $desc, &$updated) {
        if (!is_array($latest)) return null;
        foreach ($latest as $i => $item) {
            if (($item['id'] ?? '') === $id) {
                $latest[$i]['description'] = $desc;
                $updated = true;
                return $latest;
            }
        }
        return null;
    });
    echo json_encode(['success' => $updated]); exit;
}

// ========== delete_gallery（软删除：进回收站，保留 7 天可恢复）==========
if (isset($_POST['action']) && $_POST['action'] === 'delete_gallery') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 释放会话锁，允许并发分片上传
    $id = reqPost('id');
    if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $id)) { echo json_encode(['success' => false, 'error' => '无效ID']); exit; }
    $removed = null;
    Database::updateClassData($classId, 'gallery', function($latest) use ($id, &$removed) {
        if (!is_array($latest)) return null;
        foreach ($latest as $i => $item) {
            if (($item['id'] ?? '') === $id) {
                $removed = $item;
                array_splice($latest, $i, 1);
                return $latest;
            }
        }
        return null;
    });
    if ($removed !== null) {
        galleryTrashAdd($classId, $removed);
        galleryTrashPurge($classId);
    }
    echo json_encode(['success' => true, 'trashed' => $removed !== null]); exit;
}

?>
<?php $pageTitle = '班级图集'; require 'inc/head.php'; ?>
<body>
<input type="hidden" id="csrfToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">

<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '班级图集 · ' . count($gallery) . ' 张';
require 'inc/header.php';
?>

<style>
/* 2.4.4：瀑布流改为「JS 按列分组」的瀑布流——每列内部与按行从左到右都严格按时间顺序，
   解决了原先 CSS columns 先填满一列再填下一列、看起来右列/左列各排各的问题。 */
#galleryGrid.gallery-grid { display: flex; align-items: flex-start; gap: 20px; }
#galleryGrid .gallery-col { flex: 1 1 0; min-width: 0; display: flex; flex-direction: column; gap: 20px; }
@media (max-width: 600px) {
    #galleryGrid.gallery-grid { flex-direction: column; align-items: stretch; }
    #galleryGrid .gallery-col { width: 100%; }
}
.gallery-card.search-highlight {
    box-shadow: 0 0 0 4px var(--blue), 0 0 0 8px rgba(45, 93, 161, 0.18) !important;
    outline: 3px solid var(--blue);
    outline-offset: 2px;
}
body.lb-open #uploadFab,
body.lb-open #galSortBtn { display: none !important; }

/* ===== 2.2.x 压缩上传卡片（单卡片，从上到下） ===== */
.cmp-card {
    display: flex; flex-direction: column; gap: 10px;
    padding: 12px;
    background: var(--paper);
    border: 2.5px solid var(--pencil);
    border-radius: var(--wobbly);
    box-shadow: var(--shadow-sm);
}
.cmp-head { display: flex; align-items: center; gap: 8px; }
.cmp-name {
    flex: 1; min-width: 0;
    font-family: var(--font-body); font-size: 15px; color: var(--pencil);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.cmp-remove {
    appearance: none; flex-shrink: 0;
    width: 26px; height: 26px; line-height: 1; padding: 0;
    border: 2px solid var(--pencil); border-radius: 50%;
    background: var(--white); color: var(--pencil);
    font-size: 18px; cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center;
}
.cmp-remove:hover:not(:disabled) { background: #ffe7e3; border-color: var(--red); color: var(--red); }
.cmp-remove:disabled { opacity: .45; cursor: not-allowed; }
.cmp-size { color: #8f887e; font-size: 13px; margin-left: 6px; }
.cmp-media { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.cmp-thumb {
    position: relative; height: 150px;
    border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
    overflow: hidden; background: var(--old-paper);
}
.cmp-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.cmp-thumb[onclick] { cursor: pointer; }
.cmp-thumb-empty { display: flex; align-items: center; justify-content: center; }
.cmp-ph { font-size: 13px; color: #8f887e; text-align: center; line-height: 1.6; padding: 0 8px; }
.cmp-tag {
    position: absolute; left: 6px; bottom: 6px;
    font-size: 12px; padding: 1px 8px; border-radius: 999px;
    background: rgba(0,0,0,.6); color: #fff;
}
.cmp-tag-prev { background: rgba(45,122,70,.85); }
.cmp-spin {
    display: inline-block; width: 12px; height: 12px; margin-right: 4px;
    border: 2px solid #c9c2b6; border-top-color: var(--pencil);
    border-radius: 50%; vertical-align: -2px;
    animation: cmpSpin .8s linear infinite;
}
@keyframes cmpSpin { to { transform: rotate(360deg); } }

/* 选项区：左「压缩/不压缩」，右「强度/大小/预览」 */
.cmp-opts {
    display: grid; grid-template-columns: minmax(120px, 1fr) minmax(0, 2.2fr);
    gap: 12px; align-items: stretch;
}
.cmp-left { display: flex; flex-direction: column; gap: 6px; justify-content: center; }
.cmp-choice {
    appearance: none; width: 100%;
    border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
    background: var(--white); color: var(--pencil);
    font-family: var(--font-heading); font-size: 15px; padding: 8px 0; cursor: pointer;
}
.cmp-choice.is-active { background: var(--pencil); color: var(--white); }
.cmp-choice:disabled, .cmp-choice.is-disabled { opacity: .45; cursor: not-allowed; }
.cmp-right {
    display: flex; flex-direction: column; gap: 8px; justify-content: center;
    min-width: 0; padding: 8px 10px;
    border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm);
    background: var(--white);
}
.cmp-right-empty {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    font-size: 14px; color: #8f887e; line-height: 1.7; text-align: center;
}
.cmp-right-empty b { color: var(--pencil); font-size: 16px; }
.cmp-row { display: flex; align-items: center; gap: 8px; font-size: 13px; color: #7b746b; }
.cmp-row input[type=range] { flex: 1; min-width: 0; accent-color: var(--blue); }
.cmp-lb { flex-shrink: 0; }
.cmp-qv { flex-shrink: 0; font-family: var(--font-mono); font-size: 12px; color: var(--pencil); width: 38px; text-align: right; }
.cmp-est { font-size: 13px; color: var(--blue); }
.cmp-note { font-size: 12px; color: #9a938a; line-height: 1.5; }
.cmp-err { font-size: 13px; color: var(--red); }
.cmp-preview-btn {
    appearance: none; align-self: flex-start;
    padding: 7px 14px; background: var(--white);
    border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
    font-family: var(--font-body); font-size: 14px; color: var(--pencil);
    cursor: pointer; box-shadow: 2px 2px 0 var(--pencil);
}
.cmp-preview-btn:hover:not(:disabled) { background: var(--post-it); }
.cmp-preview-btn:disabled { opacity: .6; cursor: progress; }

/* 原图/预览单图查看层（点击任意一张图片即可打开查看，不做放大镜按钮） */
#cmpViewerModal {
    position: fixed; inset: 0; z-index: 9300; display: none;
    align-items: center; justify-content: center;
    background: rgba(0,0,0,.86); padding: 20px; box-sizing: border-box;
}
.cmp-viewer-box {
    display: flex; flex-direction: column; gap: 8px; align-items: center;
    max-width: 100%; max-height: 100%;
}
.cmp-viewer-box img {
    max-width: 100%; max-height: calc((100vh - 110px) * var(--lw-zoom-inv, 1));
    object-fit: contain; background: #fff;
    border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
}
.cmp-viewer-label { font-family: var(--font-body); font-size: 15px; color: #fff; }
.cmp-viewer-close {
    position: absolute; top: 16px; right: 20px; z-index: 1;
    width: 38px; height: 38px; border-radius: 50%; border: 2px solid #fff;
    background: rgba(0,0,0,.5); color: #fff; font-size: 20px; cursor: pointer;
}
@media (max-width: 620px) {
    .cmp-media { grid-template-columns: 1fr 1fr; }
    .cmp-thumb { height: 120px; }
    .cmp-opts { grid-template-columns: 1fr; }
    .cmp-left { flex-direction: row; }
}
/* 2.6.3：整个上传弹窗/页面都支持拖拽文件，拖拽时高亮上传框 */
#uploadModal .upload-card { transition: outline-color .12s ease; }
#uploadModal.upload-drop-active .upload-card { outline: 3px dashed var(--blue); outline-offset: -4px; }
#uploadModal.upload-drop-active .upload-file-btn { border-color: var(--blue) !important; background: rgba(45,93,161,.08) !important; color: var(--blue) !important; }
</style>
<div class="content">
    <!-- 上传弹窗（S6）：右下角 + 打开，支持单文件/多文件 -->
    <div id="uploadModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:6200;align-items:center;justify-content:center;padding:clamp(18px,5vh,56px) 16px;box-sizing:border-box;">
        <div class="card upload-card" style="width:100%;max-width:680px;max-height:min(calc(82dvh * var(--lw-zoom-inv, 1)), calc((100dvh - 96px) * var(--lw-zoom-inv, 1)));overflow:hidden;padding:20px;display:flex;flex-direction:column;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px;flex:0 0 auto;">
                <h3 style="font-family:var(--font-heading);font-size:19px;margin:0;">上传到图集</h3>
            </div>
            <label class="input upload-file-btn" for="galleryImage" style="display:flex;align-items:center;gap:8px;cursor:pointer;border-style:dashed;justify-content:center;padding:14px;flex:0 0 auto;">
                <span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg> 点击选择，或将任意文件拖到页面/框内，图片支持 Ctrl+V 粘贴（可多选）</span>
                <input type="file" id="galleryImage" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime" multiple style="display:none;" onchange="onFilesPicked()">
            </label>
            <div id="uploadPreviewList" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px;margin-top:12px;flex:1 1 auto;min-height:100px;max-height:42vh;overflow:auto;padding-right:2px;"></div>
            <div style="display:flex;gap:12px;align-items:flex-end;margin-top:12px;flex:0 0 auto;">
                <div style="flex:1;min-width:0;">
                    <input type="text" class="input" id="galleryDesc" placeholder="写一段关于这张图片/视频的话…" maxlength="500" oninput="updateDescCount()">
                    <div style="display:flex;justify-content:space-between;gap:8px;margin-top:6px;">
                        <span id="uploadDescHint" style="font-size:14px;color:#999;"></span>
                        <span id="descCount" style="font-size:14px;color:#999;white-space:nowrap;">0/500</span>
                    </div>
                </div>
                <div style="display:flex;flex-direction:column;gap:8px;flex:0 0 92px;">
                    <button type="button" class="btn btn-primary" onclick="uploadGallery()" id="uploadBtn" style="width:100%;">上传</button>
                    <button type="button" class="btn" id="uploadCancelBtn" onclick="cancelUploadOrClose()" style="width:100%;">取消</button>
                </div>
            </div>
            <div id="uploadProgressWrap" style="display:none;margin-top:8px;flex:0 0 auto;">
                <div style="height:12px;border:2px solid var(--pencil);border-radius:999px;background:var(--white);overflow:hidden;">
                    <div id="uploadProgressBar" style="height:100%;width:0%;background:var(--blue);transition:width .12s linear;"></div>
                </div>
            </div>
            <div id="uploadHint" style="font-size:15px;color:var(--red);min-height:18px;margin-top:6px;flex:0 0 auto;"></div>
        </div>
    </div>

    <button type="button" id="uploadFab" onclick="openUpload()" title="上传图片 / 视频"
            style="position:fixed;right:22px;bottom:22px;width:58px;height:58px;border-radius:50%;background:var(--blue);color:#fff;border:2.5px solid var(--pencil);box-shadow:4px 4px 0 var(--pencil);font-size:30px;line-height:1;cursor:pointer;z-index:6000;display:flex;align-items:center;justify-content:center;">+</button>

    <!-- 排序悬浮在右下角上传键上方（点击直接切换，不弹出浏览器选择框） -->
    <button type="button" id="galSortBtn" onclick="toggleGallerySort()"
            style="position:fixed;right:22px;bottom:94px;z-index:6000;min-width:120px;padding:8px 14px;font-size:15px;font-family:var(--font-body);color:var(--pencil);border:2px solid var(--pencil);border-radius:var(--wobbly-sm);box-shadow:4px 4px 0 var(--pencil);background:var(--white);cursor:pointer;white-space:nowrap;">最新在前 ↓</button>

    <div class="gallery-grid" id="galleryGrid"></div>
    <div class="empty-state" id="emptyState" style="display:none"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-8px;"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg><p>还没有图片，上传第一张吧</p></div>
</div>

<!-- Lightbox：左侧媒体 + 右侧描述整列。display 由 .lightbox/.lightbox.active 控制（勿内联 display:flex，否则常显关不掉）；固定定位/背景/层级必须内联补齐 -->
<div class="lightbox" id="lightbox" onclick="closeLightbox()" style="position:fixed;inset:0;background:rgba(0,0,0,0.85);z-index:6500;align-items:center;justify-content:center;gap:26px;padding:5vh 3vw;box-sizing:border-box;">
    <button type="button" class="btn" onclick="closeLightbox()" aria-label="关闭" title="关闭" style="position:fixed;top:18px;right:18px;width:44px;height:44px;padding:0;border-radius:50%;background:var(--white);color:var(--pencil);font-size:21px;z-index:2;display:flex;align-items:center;justify-content:center;box-shadow:var(--shadow-md);"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6L6 18M6 6l12 12"/></svg></button>
    <div id="lbMedia" onclick="event.stopPropagation()" style="flex:1 1 58%;min-width:0;height:100%;display:flex;align-items:center;justify-content:center;position:relative;">
        <img id="lbImg" src="" alt="" style="display:none;max-width:100%;max-height:100%;border:3px solid var(--pencil);border-radius:var(--wobbly);box-shadow:var(--shadow-lg);object-fit:contain;">
        <video id="lbVideo" style="display:none;max-width:100%;max-height:100%;border:3px solid var(--pencil);border-radius:var(--wobbly);box-shadow:var(--shadow-lg);background:#000;" controls playsinline preload="auto"></video>
        <div id="lbLoadTip" style="display:none;position:absolute;top:14px;left:50%;transform:translateX(-50%);z-index:3;padding:6px 16px;background:rgba(0,0,0,.65);color:#fff;border:1.5px solid rgba(255,255,255,.5);border-radius:999px;font-size:15px;pointer-events:none;white-space:nowrap;">正在加载…</div>
        <!-- 播放失败降级：浏览器解码不了的视频（典型是 H.265/HEVC、4K60）或超大动图，
             元数据能读（进度条有总时长）但画面出不来。这里给明确原因 + 下载出口。 -->
        <div id="lbFallback" style="display:none;position:absolute;inset:auto;left:50%;top:50%;transform:translate(-50%,-50%);z-index:4;max-width:min(520px,88%);padding:26px 28px;background:var(--paper);border:3px solid var(--pencil);border-radius:var(--wobbly);box-shadow:8px 8px 0 rgba(0,0,0,.5);text-align:center;">
            <div style="font-size:20px;font-weight:700;font-family:var(--font-heading);color:var(--pencil);margin-bottom:10px;">当前浏览器无法播放这个文件</div>
            <div id="lbFallbackReason" style="font-size:16px;line-height:1.7;color:#555;margin-bottom:18px;">可能是视频编码为 H.265（HEVC），Edge / Chrome 需要系统级硬件解码支持，部分电脑不支持。</div>
            <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
                <a id="lbFallbackDownload" class="btn btn-primary" href="#" download style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;">下载后用本地播放器看</a>
                <button type="button" class="btn btn-secondary" onclick="closeLightbox()">关闭</button>
            </div>
            <div style="font-size:13px;color:#999;margin-top:14px;line-height:1.6;">如果视频已上传且其他设备能正常播放，说明是本机解码器限制，文件本身没有问题。</div>
        </div>
    </div>
    <div id="lbDesc" onclick="event.stopPropagation()" style="flex:0 0 34%;max-width:34%;align-self:stretch;box-sizing:border-box;display:flex;flex-direction:column;min-width:0;padding:14px 18px;background:rgba(0,0,0,0.5);border:2px solid var(--pencil);border-radius:var(--wobbly-sm);color:var(--white);font-size:17px;text-align:center;line-height:1.7;">
        <div style="font-size:14px;opacity:.65;padding-bottom:10px;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 013 3L7 19l-4 1 1-4L16.5 3.5z"/></svg> 描述</div>
        <div id="lbDescScroll" style="flex:1;min-height:0;overflow:hidden;"><span id="lbDescText"></span></div>
    </div>
</div>

<!-- 上传前原图/预览图查看层（独立在 lightbox 之外；之前嵌在 lightbox 内导致 display:none 点不开） -->
<div id="cmpViewerModal" onclick="if(event.target===this)closeCmpPreview()">
    <button type="button" class="cmp-viewer-close" onclick="closeCmpPreview()" aria-label="关闭">×</button>
    <div class="cmp-viewer-box">
        <img id="cmpViewerImg" alt="">
        <div class="cmp-viewer-label" id="cmpViewerLabel"></div>
    </div>
</div>

<script src="common.js?v=15"></script>
<script>
var classId = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
// 上传上限统一从服务端常量取，避免前后端两套数字飘移
var LW_LIMITS = <?php echo json_encode([
    'mp4' => Database::MP4_MAX_BYTES,
    'chunk' => LW_CHUNK_BYTES,
    'single' => (int)$lwUploadLimits['single'],
    'gif' => Database::GIF_MAX_BYTES,
    'image' => Database::GALLERY_IMAGE_MAX_BYTES,
    'imageRecommend' => Database::GALLERY_IMAGE_RECOMMEND_BYTES,
    // 2.2：视频建议值 50MB → 40MB（超过即询问是否压缩）
    'mp4Recommend' => 41943040,
]); ?>;
var LW_LIMIT_LABEL = {
    mp4: Math.round(LW_LIMITS.mp4 / 1048576) + 'MB',
    gif: Math.round(LW_LIMITS.gif / 1048576) + 'MB',
    image: Math.round(LW_LIMITS.image / 1048576) + 'MB',
    imageRecommend: Math.round(LW_LIMITS.imageRecommend / 1048576) + 'MB',
    mp4Recommend: Math.round(LW_LIMITS.mp4Recommend / 1048576) + 'MB'
};
var galleryData = <?php echo json_encode($gallery, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
// 描述不内嵌到 HTML onclick 属性（含换行/过长会破坏 JS 导致卡片打不开），统一存映射表按 id 取
var galleryDescMap = {};
var GALLERY_VIDEO_PREVIEW = <?php echo $galleryVideoPreview ? 'true' : 'false'; ?>;
var _compressPollTimer = null;
var galleryHighlightId = <?php echo json_encode(preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', (string)reqGet('highlight')) ? (string)reqGet('highlight') : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var galleryHighlightCleared = false;
var highlightedGalleryCard = null;
var galleryOrder = 'desc';

function toggleGallerySort() {
    galleryOrder = galleryOrder === 'desc' ? 'asc' : 'desc';
    var btn = document.getElementById('galSortBtn');
    if (btn) btn.textContent = galleryOrder === 'desc' ? '最新在前 ↓' : '最早在前 ↑';
    renderGallery();
}

function galleryEffectiveFile(item) {
    return item.compressed_image ? item.compressed_image : item.image;
}

var _galleryColCount = 0;
/** 当前宽度下应分几列（与旧 CSS minmax(280px,1fr) 的断点一致） */
function galleryColumnCount(grid) {
    var w = (grid && grid.clientWidth) || document.documentElement.clientWidth || window.innerWidth || 1200;
    if (w <= 600) return 1;
    var minCard = 280, gap = 20;
    return Math.max(1, Math.floor((w + gap) / (minCard + gap)));
}

function renderGallery() {
    var grid = document.getElementById('galleryGrid');
    var empty = document.getElementById('emptyState');
    var countEl = document.getElementById('galCount');
    var order = galleryOrder;

    // 时间排序（文字搜索已合并到功能主页全局搜索）
    var items = galleryData.slice();
    items.sort(function(a, b) {
        var ta = a.uploaded_at || '', tb = b.uploaded_at || '';
        return order === 'asc' ? (ta < tb ? -1 : ta > tb ? 1 : 0) : (ta > tb ? -1 : ta < tb ? 1 : 0);
    });
    if (countEl) countEl.textContent = galleryData.length + ' 条';
    var topTitle = '班级图集 · ' + galleryData.length + ' 张';
    var pageTitleEl = document.getElementById('pageTitle');
    if (pageTitleEl) pageTitleEl.textContent = topTitle;
    var statusTitleEl = document.getElementById('statusPageName');
    if (statusTitleEl) statusTitleEl.textContent = topTitle;

    if (!items.length) {
        grid.innerHTML = '';
        empty.style.display = 'block';
        empty.querySelector('p').textContent = '还没有图片，上传第一张吧';
        return;
    }
    empty.style.display = 'none';
    var cardHtmlList = items.map(function(item, idx) {
        galleryDescMap[item.id] = item.description;
        var effectiveFile = galleryEffectiveFile(item);
        var url = 'upload.php?class_id=' + classId + '&file=' + effectiveFile;
        // 2.4.3：网格只加载 480px 缩略图（懒生成并长缓存），点开灯箱再加载原图，省流量
        var gridThumbUrl = url + '&thumb=1';
        var dateText = formatDate(item.uploaded_at);
        var isGif = /\.gif$/i.test(effectiveFile);
        var isMp4 = /\.mp4$/i.test(effectiveFile);
        var isLive = item.type === 'live' && !!item.live_video;
        // 2.4.0：视频压缩中（等待/处理中）禁止播放，占位提示；压缩完成后才可播放（只保留压缩版）
        var compressing = (item.compression_status === 'pending' || item.compression_status === 'processing');
        var compressedDone = item.compression_status === 'done' && Number(item.compressed_size || 0) > 0;
        var liveUrl = isLive ? ('upload.php?class_id=' + classId + '&file=' + item.live_video) : '';
        var detailUrl = isLive ? liveUrl : url;
        var detailIsMp4 = isMp4 || isLive;
        // 2.4.4：用图片真实宽高提前占位（aspect-ratio），懒加载图片加载完不再把后面的卡片顶开，
        // 滚动时不会出现「划一段就插进一张图 / 布局跳一下」的卡顿手感
        var hasDim = Number(item.width) > 0 && Number(item.height) > 0;
        var boxRatio = detailIsMp4 ? '4/3' : (hasDim ? (Number(item.width) + ' / ' + Number(item.height)) : 'auto');
        var detailThumb = isMp4 ? ('video_thumb.php?class_id=' + classId + '&file=' + effectiveFile) : (isLive ? url : '');
        var media;
        // 占位层 z-index:2 位于媒体之上；媒体加载完成后由 hideGalleryPlaceholder 隐藏
        var placeholder = '<div class="gallery-placeholder" style="position:absolute;top:0;left:0;right:0;bottom:0;z-index:2;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#c9c2b6;font-size:29px;pointer-events:none;"><svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg><span style="font-size:13px;color:#bbb;margin-top:4px;">加载中…</span></div>';
        if (compressing) {
            media = '<div style="position:absolute;top:0;left:0;right:0;bottom:0;z-index:3;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;background:#f2ede4;color:#8a8378;font-size:15px;font-family:var(--font-body);">'
                + '<span class="cmp-spin"></span>'
                + '<span>' + (item.compression_status === 'processing' ? '视频处理中…' : '等待处理…') + '</span>'
                + '<span style="font-size:12px;color:#a8a19a;">处理完成后可播放</span></div>';
            placeholder = '';
        } else if (isMp4) {
            var thumbUrl = 'video_thumb.php?class_id=' + classId + '&file=' + effectiveFile;
            var playOverlay = GALLERY_VIDEO_PREVIEW ? '' : '<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;z-index:1;pointer-events:none;"><span style="width:52px;height:52px;border-radius:50%;background:rgba(0,0,0,.45);color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;padding-left:4px;box-sizing:border-box;">▶</span></div>';
            media = '<img class="video-poster" src="' + thumbUrl + '" alt="" style="position:absolute;top:0;left:0;right:0;bottom:0;width:100%;height:100%;object-fit:cover;z-index:1;" onload="hideGalleryPlaceholder(this)" onerror="this.hidden=true">'
                + playOverlay
                + (GALLERY_VIDEO_PREVIEW
                    ? '<video src="' + url + '" poster="' + thumbUrl + '" muted loop playsinline preload="metadata" style="position:absolute;top:0;left:0;right:0;bottom:0;width:100%;height:100%;object-fit:cover;pointer-events:none;background:transparent;z-index:1;" onplaying="hideGalleryPlaceholder(this)" onerror="galleryVideoError(this)"></video>'
                    : '');
        } else if (isLive) {
            media = '<img src="' + gridThumbUrl + '" alt="" loading="lazy" style="position:absolute;top:0;left:0;right:0;bottom:0;width:100%;height:100%;object-fit:cover;z-index:1;" onload="hideGalleryPlaceholder(this)" onerror="markGalleryError(this)">'
                + (GALLERY_VIDEO_PREVIEW
                    ? '<video src="' + liveUrl + '" muted loop playsinline preload="none" style="position:absolute;top:0;left:0;right:0;bottom:0;width:100%;height:100%;object-fit:cover;pointer-events:none;background:transparent;z-index:1;opacity:0;transition:opacity .25s ease;" onplaying="this.style.opacity=1;hideGalleryPlaceholder(this)" onerror="this.hidden=true"></video>'
                    : '');
        } else {
            media = '<img src="' + gridThumbUrl + '" alt="" loading="lazy" style="position:absolute;top:0;left:0;right:0;bottom:0;width:100%;height:100%;object-fit:cover;opacity:0;transition:opacity .35s ease;z-index:1;" onload="this.style.opacity=1;hideGalleryPlaceholder(this)" onerror="this.style.opacity=0;markGalleryError(this)">';
        }
        var cardClick = compressing
            ? 'notifyCompressing()'
            : 'openLightbox(\'' + detailUrl + '\', \'' + item.id + '\', ' + detailIsMp4 + ', \'' + detailThumb + '\')';
        var badges = (isGif ? '<span class="gif-badge">GIF</span>' : '')
            + (isMp4 ? '<span class="gif-badge mp4-badge">MP4</span>' : '')
            + (isLive ? '<span class="gif-badge" style="background:var(--blue);">实况</span>' : '')
            + (compressing ? '<span class="gif-badge" style="background:#b87500;">处理中</span>' : '')
            + (compressedDone ? '<span class="gif-badge" style="background:#2d7a46;">已处理</span>' : '')
            + (item.compression_status === 'failed' ? '<span class="gif-badge" style="background:#c0392b;">处理失败</span>' : '');
        return '<div class="card gallery-card rotate-' + (idx % 2 === 0 ? '1' : '-1') + '" data-id="' + item.id + '" data-time="' + (item.uploaded_at || '') + '" onclick="' + cardClick + '" style="overflow:hidden;cursor:pointer;padding:0;">'
            + '<div class="img-wrap" style="width:100%;aspect-ratio:' + boxRatio + ';min-height:' + (boxRatio === 'auto' ? '180px' : '0') + ';overflow:hidden;background:#f0f0f0;position:relative;">'
            + placeholder
            + media
            + badges
            + '</div>'
            + '<div class="info" style="padding:14px 16px;">'
            + '<div class="desc" style="font-size:16px;line-height:1.6;color:var(--pencil);display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;">' + (item.description ? escapeHtml(item.description) : '<span style="color:#bbb;">未填写描述</span>') + '</div>'
            + (item.uploader_name ? '<div style="font-size:13px;color:#999;margin-top:5px;">上传者：' + escapeHtml(item.uploader_name) + '</div>' : '')
            + '<div class="meta" style="font-size:14px;color:#888;margin-top:8px;display:flex;justify-content:space-between;align-items:center;"><span class="date"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-1px;"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg> ' + dateText + '</span>'
            + '<span style="display:flex;gap:6px;">'
            + '<button class="btn btn-sm" onclick="event.stopPropagation();editGallery(\'' + item.id + '\')" style="padding:2px 10px;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M17 3a2.828 2.828 0 114 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg></button>'
            + '<button class="btn btn-danger btn-sm" onclick="event.stopPropagation();deleteGallery(\'' + item.id + '\')"><?php echo lwIcon('trash', 13); ?></button></span>'
            + '</div></div></div>';
    });
    // 2.4.4：按列分组（i % 列数），保证从左到右、从上到下都按当前排序（时间先后）排列
    var colCount = galleryColumnCount(grid);
    _galleryColCount = colCount;
    var colLists = [];
    for (var c = 0; c < colCount; c++) colLists.push([]);
    for (var ci = 0; ci < cardHtmlList.length; ci++) colLists[ci % colCount].push(cardHtmlList[ci]);
    grid.innerHTML = colLists.map(function(list) {
        return '<div class="gallery-col">' + list.join('') + '</div>';
    }).join('');
    initGridVideos(); // 重渲染后重新挂视口调度（新 video 元素需要重新 observe）

    // 从功能主页搜索跳转：按 id 定位并持续高亮，直到用户操作
    if (galleryHighlightId && !galleryHighlightCleared) {
        // 2.2.x：瀑布流（CSS 多列）下图片加载会改变列高，一次性 scrollIntoView 容易定位偏。
        // 改为：等图片解码完成 → 定位 → 监听网格尺寸变化并在有限次数内重试。
        var targetCard = grid.querySelector('.gallery-card[data-id="' + galleryHighlightId + '"]');
        if (targetCard) {
            var locateTries = 0;
            var doLocate = function () {
                if (!targetCard || !targetCard.isConnected) return;
                try { targetCard.scrollIntoView({ block: 'center', behavior: locateTries === 0 ? 'smooth' : 'auto' }); } catch (e) {}
            };
            // 等当前已渲染的图片解码完（列高稳定）再定位
            var imgs = Array.prototype.slice.call(grid.querySelectorAll('img'));
            var pendingImgs = imgs.filter(function (im) { return !im.complete; });
            if (pendingImgs.length) {
                var done = 0;
                var onImg = function () {
                    done++;
                    if (done >= pendingImgs.length) { setTimeout(doLocate, 60); }
                };
                pendingImgs.forEach(function (im) {
                    im.addEventListener('load', onImg, { once: true });
                    im.addEventListener('error', onImg, { once: true });
                });
                // 兜底：5 秒后无论如何都定位一次
                setTimeout(doLocate, 5000);
            } else {
                doLocate();
            }
            // 布局重排后重试（最多 6 次，间隔递增）
            var retry = function () {
                if (locateTries >= 6 || !targetCard || !targetCard.isConnected) return;
                locateTries++;
                setTimeout(function () {
                    doLocate();
                    retry();
                }, 250 * locateTries);
            };
            setTimeout(retry, 400);
            if (highlightedGalleryCard && highlightedGalleryCard !== targetCard) {
                highlightedGalleryCard.classList.remove('search-highlight');
            }
            highlightedGalleryCard = targetCard;
            targetCard.classList.add('search-highlight');
        }
    }
}
function hideGalleryPlaceholder(el) {
    if (!el) return;
    var p = el.parentNode;
    if (!p) return;
    var ph = p.querySelector('.gallery-placeholder');
    if (ph) ph.style.display = 'none';
}
function markGalleryError(el) {
    // 媒体加载失败：占位从「加载中…」改为「媒体已失效」，避免占位永久显示
    if (!el) return;
    var p = el.parentNode;
    if (!p) return;
    var ph = p.querySelector('.gallery-placeholder');
    if (ph) {
        ph.innerHTML = '<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><path d="M12 9v4M12 17h.01"/></svg><span style="font-size:13px;color:#bbb;margin-top:4px;">媒体已失效</span>';
        ph.style.display = 'flex';
    }
}

// 视频 onerror 可能是瞬时失败（缺首帧缩略图、刚进视口还没缓冲够时更常见）：
// 延迟判定，期间只要能播就忽略，避免正常视频先闪一段“媒体已失效”。
function galleryVideoError(el) {
    if (!el) return;
    setTimeout(function() {
        try {
            if (el.readyState >= 2 || el.currentTime > 0) return;
        } catch (e) {}
        // 视频解不出画面（如 H.265 无硬解）时，不要用「媒体已失效」盖住首帧图——
        // 首帧 poster 本身是好的，用户仍能看清内容；只叠一个「无法预览」小角标。
        var wrap = el.parentNode;
        if (wrap) {
            var poster = wrap.querySelector('.video-poster');
            var ph = wrap.querySelector('.gallery-placeholder');
            if (poster && poster.complete && poster.naturalWidth > 0) {
                if (ph) ph.style.display = 'none';
                if (!wrap.querySelector('.no-preview-badge')) {
                    var badge = document.createElement('span');
                    badge.className = 'gif-badge no-preview-badge';
                    badge.style.cssText = 'background:rgba(0,0,0,.62);color:#fff;left:8px;right:auto;';
                    badge.textContent = '无法预览';
                    wrap.appendChild(badge);
                }
                return;
            }
        }
        markGalleryError(el);
    }, 1200);
}

// 网格视频视口调度：进入视口的视频才 play()（触发下载/解码），离开视口 pause()。
// 配合 preload=metadata，首屏不再同时全量下载所有视频（多解码器并发是卡顿根源）。
var gridVideoObserver = ('IntersectionObserver' in window) ? new IntersectionObserver(function(entries) {
    entries.forEach(function(en) {
        var v = en.target;
        if (en.isIntersecting) {
            try { var p = v.play(); if (p && p.catch) p.catch(function() {}); } catch (e) {}
        } else {
            try { v.pause(); } catch (e) {}
        }
    });
}, { rootMargin: '150px' }) : null;
function initGridVideos() {
    if (!gridVideoObserver) return;
    document.querySelectorAll('.gallery-card video').forEach(function(v) { gridVideoObserver.observe(v); });
}

function formatDate(s) {
    if (!s) return '';
    return s.length >= 16 ? s.substring(0, 16).replace(' ', ' ') : s.substring(0, 10);
}

var lbResumeVideos = [];  // 打开灯箱前正在播放的网格视频（关闭时只恢复这些）
var lbToken = 0;          // 世代号：快速切换灯箱内容时，旧媒体的回调不再生效
var lbDecodeTimer = null; // 「元数据已就绪但迟迟解不出画面」的判定计时器

/// 显示灯箱「无法播放」降级层（原因可定制），并收起加载提示
function showVideoFallback(reason) {
    var fb = document.getElementById('lbFallback');
    var fbReason = document.getElementById('lbFallbackReason');
    if (!fb) return;
    if (fbReason && reason) fbReason.textContent = reason;
    fb.style.display = 'block';
    var tip = document.getElementById('lbLoadTip');
    if (tip) tip.style.display = 'none';
    try { document.getElementById('lbVideo').pause(); } catch (e) {}
}
function openLightbox(url, id, isMp4, thumbUrl) {
    document.getElementById('lightbox').classList.add('active');
    // 打开详情：暂停网格里所有预览视频/GIF（多解码器并发是点开视频卡顿的根源），关闭后恢复
    document.body.classList.add('lb-open');
    lbResumeVideos = [];
    document.querySelectorAll('.gallery-card video').forEach(function(v) {
        if (!v.paused) lbResumeVideos.push(v);
        try { v.pause(); } catch (e) {}
    });
    var myToken = ++lbToken;
    var img = document.getElementById('lbImg');
    var video = document.getElementById('lbVideo');
    var descText = document.getElementById('lbDescText');

    // 每次打开先重置「播放失败」降级层与超时计时器
    var fb = document.getElementById('lbFallback');
    var fbReason = document.getElementById('lbFallbackReason');
    var fbDl = document.getElementById('lbFallbackDownload');
    if (fb) fb.style.display = 'none';
    if (lbDecodeTimer) { clearTimeout(lbDecodeTimer); lbDecodeTimer = null; }
    if (fbDl) {
        // 下载链接：带上 download=1 让服务端返回 attachment
        fbDl.href = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'download=1';
    }
    descText.textContent = galleryDescMap[id] || '';
    // 描述过长：右列内来回自动滚动；用户鼠标悬停/触摸可暂停，离开 2 秒后恢复
    setTimeout(function() { lbDescScroll(); }, 0);
    // 描述框宽度按媒体宽高比自适应：竖图给描述更宽、横图更窄
    var lbLoadTip = document.getElementById('lbLoadTip');
    var lbHideLoad = function() { if (lbLoadTip) lbLoadTip.style.display = 'none'; };
    var sizeDescForMedia = function(w, h) {
        var d = document.getElementById('lbDesc');
        if (!d || !w || !h) return;
        var ratio = w / Math.max(1, h);
        var basis = 34;
        if (ratio < 0.75) basis = 42;      // 竖图/接近 9:16
        else if (ratio < 1.1) basis = 38;  // 接近方形
        else if (ratio > 1.8) basis = 30;  // 超宽横幅
        d.style.flex = '0 0 ' + basis + '%';
        d.style.maxWidth = basis + '%';
    };
    if (isMp4) {
        img.style.display = 'none';
        video.style.display = '';
        // 视频加载进度：服务器带宽小时正片下载慢，显示缓冲百分比避免"点开没反应"的错觉
        if (lbLoadTip) { lbLoadTip.style.display = 'flex'; lbLoadTip.textContent = '正在加载…'; }
        video.onprogress = function() {
            if (myToken !== lbToken) return;
            try {
                if (video.duration && video.buffered.length) {
                    var pct = Math.min(99, Math.round(video.buffered.end(video.buffered.length - 1) / video.duration * 100));
                    if (lbLoadTip) lbLoadTip.textContent = '正在加载 ' + pct + '%';
                }
            } catch (e) {}
        };
        video.oncanplay = function() {
            lbHideLoad();
            if (lbDecodeTimer) { clearTimeout(lbDecodeTimer); lbDecodeTimer = null; }
            if (fb) fb.style.display = 'none';
        };
        video.onplaying = function() {
            lbHideLoad();
            if (lbDecodeTimer) { clearTimeout(lbDecodeTimer); lbDecodeTimer = null; }
            if (fb) fb.style.display = 'none';
        };
        video.onloadedmetadata = function() {
            if (myToken !== lbToken) return; // 已切到其他项，忽略过期回调
            sizeDescForMedia(video.videoWidth, video.videoHeight);
            setTimeout(lbDescScroll, 0); // 布局变化后重测溢出
            // 关键：H.265/HEVC 等「能读元数据但解不出画面」的情况，
            // onerror 往往不触发（进度条甚至能显示总时长）。
            // 元数据就绪后仍迟迟不能 canplay，就判定为本机解码能力不足。
            if (lbDecodeTimer) clearTimeout(lbDecodeTimer);
            lbDecodeTimer = setTimeout(function() {
                if (myToken !== lbToken) return;
                try {
                    if (video.readyState >= 3 || video.currentTime > 0.05) return;
                } catch (e) {}
                showVideoFallback('可能是视频编码为 H.265（HEVC）或分辨率过高（如 4K60），当前浏览器/本机缺少对应硬件解码能力。服务器会自动尝试转为 H.264 兼容版本；也可以先下载后观看。');
            }, 5000);
        };
        video.onerror = function() {
            if (myToken !== lbToken) return;
            lbHideLoad();
            // 根据 MediaError 区分原因，给用户可执行的提示
            var code = 0;
            try { code = video.error ? video.error.code : 0; } catch (e) {}
            if (code === 4) {
                showVideoFallback('浏览器不支持这个视频的格式或编码（常见于 H.265 / HEVC）。');
            } else if (code === 3) {
                showVideoFallback('视频解码失败，可能是编码不受支持或文件已损坏。');
            } else {
                showVideoFallback('视频加载失败，请检查网络后重试；也可以先下载再观看。');
            }
        };
        // 首帧图作 poster：缓冲/加载时显示预览，不黑屏
        video.poster = thumbUrl || '';
        video.src = url;
        video.muted = true;
        try { var pv = video.play(); if (pv && pv.catch) pv.catch(function() {}); } catch (e) {}
    } else {
        lbHideLoad();
        // 2.2.x：关闭时只 pause，不再把 src 置空。
        // src='' 会丢弃媒体元素已缓冲的数据，下次打开同一视频要重新走一遍 Range 请求
        //（用户反馈「每次打开视频都要重新加载一会儿」）。
        video.pause();
        video.onerror = null; // 图片项不保留视频的 error 回调
        video.style.display = 'none';
        img.style.display = '';
        img.onload = function() {
            if (myToken !== lbToken) return;
            sizeDescForMedia(img.naturalWidth, img.naturalHeight);
            setTimeout(lbDescScroll, 0);
        };
        img.onerror = function() {
            if (myToken !== lbToken) return;
            // 动图（GIF）在部分浏览器上会因体积/帧数过大而解码失败（Edge 尤其明显）
            var isGif = /\.gif(\?|$)/i.test(url) || url.toLowerCase().indexOf('.gif') >= 0;
            if (isGif) {
                showVideoFallback('这张动图可能帧数或尺寸过大，当前浏览器解码失败。可以下载后用图片查看器打开。');
            } else {
                showVideoFallback('图片加载失败，可能已被删除或网络异常。');
            }
        };
        img.src = url;
    }
}
function closeLightbox() {
    lbDescStop();
    document.getElementById('lightbox').classList.remove('active');
    // 关闭时清掉解码判定计时器与降级层，避免下次打开闪一下旧提示
    if (lbDecodeTimer) { clearTimeout(lbDecodeTimer); lbDecodeTimer = null; }
    var fbEl = document.getElementById('lbFallback');
    if (fbEl) fbEl.style.display = 'none';
    // 关闭详情：只恢复打开前正在播放的网格视频（不再无条件全量 play()）
    document.body.classList.remove('lb-open');
    lbResumeVideos.forEach(function(v) {
        try { var p = v.play(); if (p && p.catch) p.catch(function() {}); } catch (e) {}
    });
    lbResumeVideos = [];
    // 释放灯箱视频解码资源（不释放则解码帧/缓冲常驻内存）
    var video = document.getElementById('lbVideo');
    video.pause();
    video.removeAttribute('src');
    video.load();
    var tip = document.getElementById('lbLoadTip');
    if (tip) tip.style.display = 'none';
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') { closeLightbox(); closeCmpPreview(); }
});

function notifyCompressing() {
    if (typeof showToast === 'function') showToast('视频正在处理中，完成后即可播放', 'warn');
}

/* 灯箱描述自动滚动（来回往返式，参考单词跑马灯）：缓慢滚到底 → 停留 → 缓慢滚回顶部 → 停留，循环。
   用 requestAnimationFrame 逐帧驱动，平滑无跳变；边缘渐变蒙版（CSS mask）隐藏截断。
   用户鼠标悬停/触摸暂停，离开 2 秒后恢复。 */
var _lbDescHandle = null;
function lbDescStop() {
    if (_lbDescHandle) { cancelAnimationFrame(_lbDescHandle.raf); _lbDescHandle = null; }
}
function lbDescScroll() {
    lbDescStop();
    var d = document.getElementById('lbDescScroll');
    if (!d) return;
    var max = d.scrollHeight - d.clientHeight;
    if (max <= 4) {
        d.scrollTop = 0;
        d.style.webkitMaskImage = '';
        d.style.maskImage = '';
        return;
    }
    // 溢出才加渐变蒙版（防硬截断；不溢出时保持清晰可读）
    d.style.webkitMaskImage = 'linear-gradient(180deg, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)';
    d.style.maskImage = 'linear-gradient(180deg, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)';
    var speed = 22;           // px/s，缓慢
    var pos = 0, dir = 1;
    var last = performance.now(), pauseUntil = 0;
    var st = {};
    var tick = function(now) {
        if (_lbDescHandle !== st) return; // 已被 stop 或重新滚动
        var dt = (now - last) / 1000; last = now;
        if (now < pauseUntil) { _lbDescHandle.raf = requestAnimationFrame(tick); return; }
        pos += dir * speed * dt;
        if (pos >= max) { pos = max; dir = -1; pauseUntil = now + 1000; }
        else if (pos <= 0) { pos = 0; dir = 1; pauseUntil = now + 1000; }
        d.scrollTop = pos;
        _lbDescHandle.raf = requestAnimationFrame(tick);
    };
    _lbDescHandle = st;
    _lbDescHandle.raf = requestAnimationFrame(tick);
}
(function() {
    var box = document.getElementById('lbDesc');
    if (!box) return;
    box.addEventListener('mouseenter', lbDescStop);
    box.addEventListener('mouseleave', function() { setTimeout(lbDescScroll, 2000); });
    box.addEventListener('touchstart', lbDescStop, { passive: true });
    box.addEventListener('touchend', function() { setTimeout(lbDescScroll, 2000); });
})();

// ── 上传（S6.1）：右下角 + 打开弹窗，支持单文件/多文件、图片压缩前后对比 ──
var pendingFiles = [];
var uploadJob = { active: false, cancelled: false, ctrl: null, fileIndex: 0, fileTotal: 1 };
var _compressSeq = 0;
var _compressTimer = null;

function fileExt(f) { return (f.name.split('.').pop() || '').toLowerCase(); }
function isVideoFile(f) { var e = fileExt(f); return e === 'mp4' || e === 'mov'; }
function isGifFile(f) { return fileExt(f) === 'gif'; }
function isImageFile(f) { var e = fileExt(f); return ['jpg', 'jpeg', 'png', 'webp'].indexOf(e) >= 0; }
function isAllowedUploadFile(f) { return !!f && ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov'].indexOf(fileExt(f)) >= 0; }

function updateDescCount() {
    var desc = document.getElementById('galleryDesc');
    var count = document.getElementById('descCount');
    if (desc && count) count.textContent = desc.value.length + '/500';
}

function openUpload() {
    document.getElementById('uploadModal').style.display = 'flex';
    renderPending();
    updateDescCount();
}
function setUploadProgress(frac) {
    var wrap = document.getElementById('uploadProgressWrap');
    var bar = document.getElementById('uploadProgressBar');
    if (!wrap || !bar) return;
    if (frac === null || frac === undefined) {
        wrap.style.display = 'none';
        bar.style.width = '0%';
        return;
    }
    wrap.style.display = 'block';
    bar.style.width = Math.round(Math.max(0, Math.min(1, frac)) * 100) + '%';
}
function setUploadJobProgress(frac) {
    var idx = uploadJob.fileIndex || 0;
    var total = Math.max(1, uploadJob.fileTotal || 1);
    setUploadProgress((idx + Math.max(0, Math.min(1, frac || 0))) / total);
}
function closeUpload() {
    document.getElementById('uploadModal').style.display = 'none';
    setUploadProgress(null);
    clearPending();
}
function revokePending(p) {
    if (!p) return;
    if (p.url) { try { URL.revokeObjectURL(p.url); } catch (e) {} p.url = ''; }
    if (p.compressedUrl) { try { URL.revokeObjectURL(p.compressedUrl); } catch (e) {} p.compressedUrl = ''; }
}
function clearPending() {
    pendingFiles.forEach(revokePending);
    pendingFiles = [];
    var input = document.getElementById('galleryImage');
    if (input) input.value = '';
    var desc = document.getElementById('galleryDesc');
    if (desc) desc.value = '';
    updateDescCount();
    var hint = document.getElementById('uploadHint');
    if (hint) hint.textContent = '';
    var box = document.getElementById('compressBox');
    if (box) box.style.display = 'none';
    renderPending();
}
function addFiles(list) {
    if (uploadingNow) {
        showToast('正在上传，请等本次上传完成后再添加', 'warn');
        return;
    }
    var added = 0;
    Array.prototype.forEach.call(list || [], function (f) {
        if (!f) return;
        if (!isAllowedUploadFile(f)) {
            showToast('不支持的文件格式：' + (f.name || '未知文件'), 'error');
            return;
        }
        var isVideo = isVideoFile(f);
        var p = {
            file: f,
            url: URL.createObjectURL(f),
            compressedFile: null,
            compressedUrl: '',
            compressing: false,
            compressError: ''
        };
        ensureCompressState(p);
        // 2.4.0：超过建议值的图片选完就自动生成一次压缩预览，先看效果再调参数
        if (!isVideo && isImageFile(f) && !isGifFile(f) && f.size > LW_LIMITS.imageRecommend) {
            p.needAutoPreview = true;
        }
        pendingFiles.push(p);
        added++;
    });
    if (!added) return;
    document.getElementById('uploadModal').style.display = 'flex';
    renderPending();
}
function onFilesPicked() {
    var input = document.getElementById('galleryImage');
    addFiles(input.files);
    input.value = '';
}
function removePending(i) {
    if (uploadingNow) return;
    var p = pendingFiles[i];
    if (!p) return;
    revokePending(p);
    pendingFiles.splice(i, 1);
    renderPending();
    updateCompressControls();
    compressAll();
}
function overRecommend(p) {
    if (isVideoFile(p.file)) return p.file.size > LW_LIMITS.mp4Recommend;
    return isImageFile(p.file) && p.file.size > LW_LIMITS.imageRecommend;
}
function updateCompressControls() {
    var box = document.getElementById('compressBox');
    if (!box) return;
    var any = pendingFiles.some(overRecommend);
    box.style.display = any ? 'block' : 'none';
    var slider = document.getElementById('compressSliderBox');
    var toggle = document.getElementById('compressToggle');
    if (slider) slider.style.display = (toggle && toggle.checked) ? 'flex' : 'none';
}
function clearCompressed() {
    _compressSeq++;
    pendingFiles.forEach(function (p) {
        if (p.compressedUrl) { try { URL.revokeObjectURL(p.compressedUrl); } catch (e) {} }
        p.compressedUrl = '';
        p.compressedFile = null;
        p.compressing = false;
        p.compressError = '';
    });
    renderPending();
}
function onCompressToggle() {
    updateCompressControls();
    if (document.getElementById('compressToggle').checked) compressAll();
    else clearCompressed();
}
function onCompressQualityChange() {
    var q = document.getElementById('compressQuality');
    var label = document.getElementById('compressQualityLabel');
    if (label) label.textContent = q.value + '%';
    clearTimeout(_compressTimer);
    _compressTimer = setTimeout(compressAll, 280);
}
function loadImageElement(file) {
    return new Promise(function (resolve, reject) {
        var url = URL.createObjectURL(file);
        var img = new Image();
        img.onload = function () { resolve({ img: img, url: url }); };
        img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('浏览器无法解码这张图片')); };
        img.src = url;
    });
}
async function compressImageFile(file, quality) {
    var loaded = await loadImageElement(file);
    var img = loaded.img;
    var maxEdge = quality >= 88 ? 2560 : (quality >= 78 ? 1920 : 1600);
    var scale = Math.min(1, maxEdge / Math.max(img.naturalWidth || img.width, img.naturalHeight || img.height));
    var w = Math.max(1, Math.round((img.naturalWidth || img.width) * scale));
    var h = Math.max(1, Math.round((img.naturalHeight || img.height) * scale));
    var canvas = document.createElement('canvas');
    canvas.width = w; canvas.height = h;
    var ctx = canvas.getContext('2d');
    if (!ctx) { URL.revokeObjectURL(loaded.url); throw new Error('浏览器不支持图片压缩'); }
    ctx.drawImage(img, 0, 0, w, h);
    var blob = await new Promise(function (resolve) {
        canvas.toBlob(resolve, 'image/webp', quality / 100);
    });
    URL.revokeObjectURL(loaded.url);
    if (!blob) {
        blob = await new Promise(function (resolve) {
            canvas.toBlob(resolve, 'image/jpeg', quality / 100);
        });
    }
    if (!blob || blob.size >= file.size) return null; // 压缩后更大：保留原图
    var ext = blob.type === 'image/jpeg' ? '.jpg' : '.webp';
    var name = file.name.replace(/\.[^.]+$/, '') + ext;
    return new File([blob], name, { type: blob.type || 'image/webp' });
}
/** 图片预估：把图缩到最长边 480 实测编码，再按面积比外推（比固定比例准得多） */
async function estimateImageSize(file, quality) {
    try {
        var loaded = await loadImageElement(file);
        var img = loaded.img;
        var fullW = img.naturalWidth || img.width || 1;
        var fullH = img.naturalHeight || img.height || 1;
        var longEdge = Math.max(fullW, fullH);
        var scale = Math.min(1, 480 / longEdge);
        var w = Math.max(1, Math.round(fullW * scale));
        var h = Math.max(1, Math.round(fullH * scale));
        var c = document.createElement('canvas');
        c.width = w; c.height = h;
        c.getContext('2d').drawImage(img, 0, 0, w, h);
        URL.revokeObjectURL(loaded.url);
        var blob = await new Promise(function (res) { c.toBlob(res, 'image/webp', quality / 100); });
        if (!blob) return 0;
        // 面积比 = 缩略图面积 / 原图面积；缩略图丢细节 → 实际略大，用 1.2 系数补偿
        var ratio = (w * h) / Math.max(1, fullW * fullH);
        return Math.max(1, Math.round(blob.size / ratio * 1.2));
    } catch (e) {
        return 0;
    }
}

async function compressAll() {
    var toggle = document.getElementById('compressToggle');
    if (!toggle || !toggle.checked) return;
    var quality = parseInt((document.getElementById('compressQuality') || {}).value || '80', 10);
    var seq = ++_compressSeq;
    pendingFiles.forEach(function (p) { p.compressing = false; });
    for (var i = 0; i < pendingFiles.length; i++) {
        var p = pendingFiles[i];
        if (isVideoFile(p.file) || isGifFile(p.file) || !overRecommend(p) || p.compressing) continue;
        p.compressing = true;
        p.compressError = '';
        renderPending();
        try {
            var out = await compressImageFile(p.file, quality);
            if (seq !== _compressSeq) return;
            if (out) {
                if (p.compressedUrl) { try { URL.revokeObjectURL(p.compressedUrl); } catch (e) {} }
                p.compressedFile = out;
                p.compressedUrl = URL.createObjectURL(out);
            } else {
                p.compressedFile = null;
                p.compressedUrl = '';
            }
        } catch (e) {
            if (seq !== _compressSeq) return;
            p.compressError = e.message || '压缩失败';
        } finally {
            if (seq === _compressSeq) p.compressing = false;
        }
        if (seq !== _compressSeq) return;
        renderPending();
    }
}
function previewThumb(p, url) {
    return '<div style="flex:1;min-width:0;text-align:center;">'
        + '<img src="' + url + '" alt="" style="width:100%;height:74px;object-fit:cover;display:block;border-radius:5px;">'
        + '</div>';
}
/* ===== 2.2 压缩上传：每张超出建议值的图片/视频单独一张卡片（左 6 原图+预览，右 4 控制） ===== */
var COMPRESS_DEFAULT_Q = 80;
function compressRatio(q) { return q >= 88 ? 0.30 : (q >= 78 ? 0.20 : 0.13); }
function fmtMB(b) { return (b / 1048576).toFixed(1) + 'MB'; }
function ensureCompressState(p) {
    if (typeof p.compressOn === 'undefined') p.compressOn = overRecommend(p) && !isGifFile(p.file); // 超过建议值默认压缩；未超限默认不压缩
    if (!p.compressQuality) p.compressQuality = COMPRESS_DEFAULT_Q;
    if (typeof p.previewWanted === 'undefined') p.previewWanted = false;
    if (typeof p.previewQuality === 'undefined') p.previewQuality = 0;
}

/** 异步算一次预估并只更新该卡片文字（不重绘，避免打断滑块拖动） */
async function updateEstimate(i) {
    var p = pendingFiles[i];
    // 2.3.x：压缩进行中不做预估——同一张大图被并发解码两次会让内存翻倍，
    // 手机/低配电脑上就会「浏览器无法解码这张图片」。
    if (!p || isVideoFile(p.file) || isGifFile(p.file) || !p.compressOn || p.compressedFile || p.compressing) return;
    var q = p.compressQuality;
    if (p.estimateFor === q) return;
    p.estimateFor = q;
    var bytes = await estimateImageSize(p.file, q);
    if (!pendingFiles[i] || pendingFiles[i].compressQuality !== q || !bytes) return;
    pendingFiles[i].estimateBytes = bytes;
    var card = document.querySelector('.cmp-card[data-idx="' + i + '"]');
    var est = card && card.querySelector('.cmp-est');
    if (est && !pendingFiles[i].compressedFile) {
        est.textContent = '预估约 ' + fmtMB(bytes) + '（原 ' + fmtMB(pendingFiles[i].file.size) + '）';
    }
}

/**
 * 2.2.x 压缩卡片（单卡片、从上到下）：
 *   文件名 → 原图 | 预览图（都可点击放大对比）→ 压缩选项区
 *   选项区左右分割：左「压缩 / 不压缩」；右：不压缩=占位提醒，压缩=强度 + 大小 + 生成预览
 * 视频不支持预览 → 预览位做占位说明。
 */
function compressCardHtml(p, i) {
    ensureCompressState(p);
    var f = p.file;
    var isMp4 = isVideoFile(f);
    var isGif = isGifFile(f);
    var canCompress = !isGif;
    var q = p.compressQuality;

    var origSlot;
    if (isMp4) {
        origSlot = '<div class="cmp-thumb">'
            + '<video src="' + p.url + '" muted playsinline preload="metadata" style="width:100%;height:100%;object-fit:cover;display:block;pointer-events:none;"></video>'
            + '<span class="cmp-tag">原片</span></div>';
    } else {
        origSlot = '<div class="cmp-thumb" onclick="openCmpPreview(' + i + ',\'orig\')" title="点击查看原图">'
            + '<img src="' + p.url + '" alt="原图">'
            + '<span class="cmp-tag">原图</span></div>';
    }

    var prevSlot;
    if (isMp4) {
        prevSlot = '<div class="cmp-thumb cmp-thumb-empty"><span class="cmp-ph">'
            + (p.compressOn ? '视频将在上传后处理<br>不支持提前预览' : '视频将上传原片<br>不支持提前预览')
            + '</span></div>';
    } else if (isGif) {
        prevSlot = '<div class="cmp-thumb cmp-thumb-empty"><span class="cmp-ph">GIF 保留动画<br>不支持压缩</span></div>';
    } else if (p.compressedUrl) {
        prevSlot = '<div class="cmp-thumb" onclick="openCmpPreview(' + i + ',\'prev\')" title="点击查看预览图">'
            + '<img src="' + p.compressedUrl + '" alt="压缩预览">'
            + '<span class="cmp-tag cmp-tag-prev">预览</span></div>';
    } else {
        var phText = p.compressing
            ? '<span class="cmp-ph"><span class="cmp-spin"></span> 正在压缩…</span>'
            : '<span class="cmp-ph">' + (p.compressOn ? '点右侧「生成预览」<br>查看压缩效果' : '选择压缩后查看预览图') + '</span>';
        prevSlot = '<div class="cmp-thumb cmp-thumb-empty">' + phText + '</div>';
    }

    var stalePreview = !!(p.compressedFile && p.previewQuality && p.previewQuality !== p.compressQuality);
    var estimate = p.compressedFile
        ? (stalePreview
            ? '强度已改为 ' + q + '%，点「更新预览」刷新'
            : '压缩后 ' + fmtMB(p.compressedFile.size) + '（实测）')
        : (p.estimateBytes
            ? '预估约 ' + fmtMB(p.estimateBytes) + '（原 ' + fmtMB(f.size) + '）'
            : '预估约 ' + fmtMB(Math.round(f.size * compressRatio(q))) + '（原 ' + fmtMB(f.size) + '）');

    var rightHtml;
    if (!p.compressOn) {
        rightHtml = '<div class="cmp-right-empty">'
            + (isGif ? 'GIF 保留动画，将上传原文件<br><b>' + fmtMB(f.size) + '</b>' : '将上传原始文件<br><b>' + fmtMB(f.size) + '</b>')
            + '</div>';
    } else {
        rightHtml = ''
            + '<div class="cmp-row"><span class="cmp-lb">压缩强度</span>'
            + '<input type="range" min="60" max="95" step="1" value="' + q + '" oninput="onQualityInput(' + i + ',this.value)">'
            + '<span class="cmp-qv">' + q + '%</span></div>'
            + '<div class="cmp-est" id="cmpEst' + i + '">' + estimate + '</div>'
            + (isMp4
                ? '<div class="cmp-note">视频将在上传后由服务器处理为兼容格式（H.264），完成后自动生效</div>'
                : '<button type="button" class="cmp-preview-btn" onclick="previewCompress(' + i + ')"' + (p.compressing ? ' disabled' : '') + '>'
                    + (p.compressedUrl ? '更新预览' : '生成预览') + '</button>');
    }

    var compressChoice = canCompress
        ? '<button type="button" class="cmp-choice' + (p.compressOn ? ' is-active' : '') + '" onclick="setCompressOn(' + i + ',1)">压缩</button>'
        : '<button type="button" class="cmp-choice is-disabled" disabled title="GIF 保留动画，不支持压缩">压缩</button>';
    var noCompressChoice = '<button type="button" class="cmp-choice' + (!p.compressOn ? ' is-active' : '') + '" onclick="setCompressOn(' + i + ',0)">不压缩</button>';

    return '<div class="cmp-card" data-idx="' + i + '">'
        + '<div class="cmp-head">'
        + '<div class="cmp-name" title="' + escapeHtml(f.name) + '">' + escapeHtml(f.name)
        + ' <span class="cmp-size">' + fmtMB(f.size) + '</span></div>'
        + '<button type="button" class="cmp-remove" onclick="removePending(' + i + ')" title="从上传列表移除" aria-label="移除"' + (uploadingNow ? ' disabled' : '') + '>×</button>'
        + '</div>'
        + '<div class="cmp-media">' + origSlot + prevSlot + '</div>'
        + '<div class="cmp-opts">'
        + '  <div class="cmp-left">' + compressChoice + noCompressChoice + '</div>'
        + '  <div class="cmp-right">' + rightHtml + '</div>'
        + '</div>'
        + (p.compressError ? '<div class="cmp-err">' + escapeHtml(p.compressError) + '</div>' : '')
        + '</div>';
}

/** 点击原图/预览图：放大对比（并排显示，方便看清差异）。
 *  注意：函数名不能叫 openCompare —— 图集卡片已有一个 openCompare(id)（对比原片/压缩件），
 *  同名会互相覆盖，导致两个功能都失效（点了没反应）。 */
function openCmpPreview(i, which) {
    var p = pendingFiles[i];
    if (!p || isVideoFile(p.file)) return;
    var isPrev = which === 'prev';
    var f = isPrev ? p.compressedFile : p.file;
    var url = isPrev ? p.compressedUrl : p.url;
    if (!f || !url) return;
    var modal = document.getElementById('cmpViewerModal');
    if (!modal) return;
    document.getElementById('cmpViewerImg').src = url;
    document.getElementById('cmpViewerLabel').textContent = (isPrev ? '预览 ' : '原图 ') + fmtMB(f.size);
    modal.style.display = 'flex';
}
function closeCmpPreview() {
    var modal = document.getElementById('cmpViewerModal');
    if (modal) modal.style.display = 'none';
    var img = document.getElementById('cmpViewerImg');
    if (img) img.src = '';
}

function setCompressOn(i, on) {
    if (uploadingNow) return;
    var p = pendingFiles[i];
    if (!p) return;
    ensureCompressState(p);
    if (on && isGifFile(p.file)) { showToast('GIF 保留动画，不支持压缩', 'warn'); return; }
    p.compressOn = !!on;
    if (!p.compressOn) {
        if (p.compressedUrl) { try { URL.revokeObjectURL(p.compressedUrl); } catch (e) {} }
        p.compressedUrl = ''; p.compressedFile = null; p.compressError = ''; p.previewQuality = 0;
    }
    renderPending();
}

function onQualityInput(i, val) {
    if (uploadingNow) return;
    var p = pendingFiles[i];
    if (!p) return;
    p.compressQuality = parseInt(val, 10) || COMPRESS_DEFAULT_Q;
    // 只更新数值与预估文字，不自动重新压缩预览（用户点「更新预览」才刷新）
    var card = document.querySelector('.cmp-card[data-idx="' + i + '"]');
    if (!card) return;
    var qv = card.querySelector('.cmp-qv');
    if (qv) qv.textContent = p.compressQuality + '%';
    var est = card.querySelector('.cmp-est');
    if (!est) return;
    if (p.compressedFile) {
        if (p.previewQuality && p.previewQuality !== p.compressQuality) {
            est.textContent = '强度已改为 ' + p.compressQuality + '%，点「更新预览」刷新';
        } else {
            est.textContent = '压缩后 ' + fmtMB(p.compressedFile.size) + '（实测）';
        }
    } else {
        est.textContent = '预估约 ' + fmtMB(Math.round(p.file.size * compressRatio(p.compressQuality))) + '（原 ' + fmtMB(p.file.size) + '）';
    }
}

/** 点「生成预览 / 更新预览」才真正压缩（图片）；视频不支持预览 */
async function previewCompress(i) {
    if (uploadingNow) return;
    var p = pendingFiles[i];
    if (!p || isVideoFile(p.file) || isGifFile(p.file)) return;
    ensureCompressState(p);
    p.compressing = true; p.compressError = '';
    renderPending();
    var seq = ++_compressSeq;
    try {
        var out = await compressImageFile(p.file, p.compressQuality);
        if (seq !== _compressSeq) return;
        if (out) {
            if (p.compressedUrl) { try { URL.revokeObjectURL(p.compressedUrl); } catch (e) {} }
            p.compressedFile = out;
            p.compressedUrl = URL.createObjectURL(out);
            p.previewQuality = p.compressQuality;
        } else {
            p.compressedFile = null; p.compressedUrl = ''; p.previewQuality = 0;
            p.compressError = '已是最优，压缩后反而更大，将上传原图';
        }
    } catch (e) {
        if (seq === _compressSeq) {
            // 2.3.x：解码失败不阻断上传。常见于 HEIC 伪装成 .jpg（iPhone 传图）、
            // 超大图内存不足。自动切「不压缩」，由服务端做安全重编码。
            var msg = (e && e.message) ? e.message : '压缩失败';
            p.compressError = msg + '，已自动改为上传原文件（服务端会做安全校验）';
            p.compressOn = false;
            p.previewQuality = 0;
        }
    } finally {
        if (seq === _compressSeq) { p.compressing = false; renderPending(); }
    }
}

function renderPending() {
    var box = document.getElementById('uploadPreviewList');
    if (!box) return;
    var descEl = document.getElementById('galleryDesc');
    var descHint = document.getElementById('uploadDescHint');
    if (pendingFiles.length === 1) {
        descEl.placeholder = '写一段关于这张图片/视频的话…（必填）';
        descHint.textContent = '单文件上传需要填写描述';
    } else if (pendingFiles.length > 1) {
        descEl.placeholder = '多文件上传可不填描述（留空显示“未填写描述”）';
        descHint.textContent = '已选 ' + pendingFiles.length + ' 个文件';
    } else {
        descEl.placeholder = '写一段关于这张图片/视频的话…';
        descHint.textContent = '';
    }
    box.innerHTML = pendingFiles.map(function (p, i) {
        // 2.5.0：所有媒体统一用压缩卡片（原图 | 预览图 + 压缩选项）；未超建议值默认「不压缩」
        return '<div style="grid-column:1/-1;">' + compressCardHtml(p, i) + '</div>';
    }).join('');
    // 图片卡片：延后补齐更准的预估（用户往往马上点「生成预览」，
    // 立即解码会和压缩抢内存；压完就不再需要预估）
    setTimeout(function () {
        pendingFiles.forEach(function (pp, ii) {
            if (pp.compressOn && !isVideoFile(pp.file) && !isGifFile(pp.file) && !pp.compressedFile) updateEstimate(ii);
        });
    }, 400);
    // 自动生成一次压缩预览（仅超过建议值的图片；每张只自动触发一次，之后由用户点按钮刷新）
    setTimeout(function () {
        pendingFiles.forEach(function (pp, ii) {
            if (!pp || !pp.needAutoPreview) return;
            pp.needAutoPreview = false;
            if (!pp.compressOn || isVideoFile(pp.file) || isGifFile(pp.file) || pp.compressedFile || pp.compressing) return;
            previewCompress(ii);
        });
    }, 60);
}

function makeCancelledError() {
    var e = new Error('已取消上传');
    e.cancelled = true;
    return e;
}

/** 取消/失败时撤回服务端已上传的分片（大视频分片上传专用） */
async function cancelChunkedUpload(uid) {
    if (!uid) return;
    try {
        var fd = new FormData();
        fd.append('action', 'upload_cancel');
        fd.append('upload_id', uid);
        fd.append('csrf_token', document.getElementById('csrfToken').value);
        await fetch('gallery.php?id=' + classId, { method: 'POST', body: fd });
    } catch (e) {}
}

/** 上传中点击「取消上传」：停止后续文件，中断当前请求；分片上传由调用方 catch 撤回分片 */
function requestCancelUpload() {
    if (!uploadingNow) return;
    uploadJob.cancelled = true;
    var btn = document.getElementById('uploadCancelBtn');
    if (btn) { btn.disabled = true; btn.textContent = '正在取消…'; }
    var hint = document.getElementById('uploadHint');
    if (hint) hint.textContent = '正在取消上传，撤回已上传的分片…';
    try { if (uploadJob.ctrl) uploadJob.ctrl.abort(); } catch (e) {}
}

function cancelUploadOrClose() {
    if (uploadingNow) { requestCancelUpload(); return; }
    closeUpload();
}

function uploadOneFile(file, desc, multi, compress, quality) {
    return new Promise(function (resolve, reject) {
        if (uploadJob.cancelled) { reject(makeCancelledError()); return; }
        var fd = new FormData();
        fd.append('action', 'save_gallery');
        fd.append('image', file);
        fd.append('description', desc);
        fd.append('multi', multi);
        fd.append('compress', compress ? '1' : '0');
        fd.append('compress_quality', String(quality || 80));
        fd.append('csrf_token', document.getElementById('csrfToken').value);
        var controller = { abort: function () { try { xhr.abort(); } catch (e) {} } };
        uploadJob.ctrl = controller;
        var timeoutMs = file.size > 10 * 1048576 ? 300000 : 60000;
        var hintEl = document.getElementById('uploadHint');
        if (hintEl) hintEl.textContent = '正在上传「' + file.name + '」…';
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'gallery.php?id=' + encodeURIComponent(classId));
        xhr.timeout = timeoutMs;
        xhr.upload.onprogress = function (e) {
            if (!e.lengthComputable || e.total <= 0) return;
            var f = e.loaded / e.total;
            setUploadJobProgress(f);
            var hint = document.getElementById('uploadHint');
            if (hint) hint.textContent = '「' + file.name + '」上传中 ' + Math.round(f * 100) + '%';
        };
        function finish() { if (uploadJob.ctrl === controller) uploadJob.ctrl = null; }
        xhr.onload = function () {
            finish();
            if (uploadJob.cancelled) { reject(makeCancelledError()); return; }
            var r;
            try { r = JSON.parse(xhr.responseText); } catch (e) { reject(new Error('服务器响应异常（HTTP ' + xhr.status + '）')); return; }
            if (xhr.status < 200 || xhr.status >= 300) { reject(new Error((r && r.error) || ('上传失败（HTTP ' + xhr.status + '）'))); return; }
            if (!r.success) { reject(new Error(r.error || '上传失败')); return; }
            resolve(r);
        };
        xhr.onerror = function () { finish(); if (uploadJob.cancelled) reject(makeCancelledError()); else reject(new Error('网络错误')); };
        xhr.ontimeout = function () { finish(); if (uploadJob.cancelled) reject(makeCancelledError()); else reject(new Error('上传超时')); };
        xhr.onabort = function () { finish(); reject(makeCancelledError()); };
        xhr.send(fd);
    });
}

// 上传期间禁止继续添加/移除/改参数（原来只 disable 按钮，其它控件仍可改动 pendingFiles）
var uploadingNow = false;
async function uploadGallery() {
    if (uploadingNow) return;
    uploadingNow = true;
    uploadJob.active = true;
    uploadJob.cancelled = false;
    uploadJob.ctrl = null;
    var input = document.getElementById('galleryImage');
    if (input) input.disabled = true;
    var cancelBtn = document.getElementById('uploadCancelBtn');
    if (cancelBtn) { cancelBtn.disabled = false; cancelBtn.textContent = '取消上传'; }
    try {
        await uploadGalleryInner();
    } finally {
        uploadingNow = false;
        uploadJob.active = false;
        uploadJob.ctrl = null;
        if (input) input.disabled = false;
        if (cancelBtn) { cancelBtn.disabled = false; cancelBtn.textContent = '取消'; }
    }
}
async function uploadGalleryInner() {
    var hint = document.getElementById('uploadHint');
    var btn = document.getElementById('uploadBtn');
    if (hint) hint.textContent = '';
    if (!pendingFiles.length) { showToast('请选择文件'); return; }
    var desc = document.getElementById('galleryDesc').value.trim();
    if (pendingFiles.length === 1 && !desc) { showToast('单文件上传请填写描述'); return; }

    for (var v = 0; v < pendingFiles.length; v++) {
        var pv = pendingFiles[v];
        ensureCompressState(pv);
        var vf = pv.file;
        var vExt = fileExt(vf);
        var vIsMp4 = isVideoFile(vf);
        var vIsGif = isGifFile(vf);
        if (!vIsMp4 && !vIsGif && ['jpg', 'jpeg', 'png', 'webp'].indexOf(vExt) < 0) {
            showToast('不支持的文件格式：' + pv.file.name);
            return;
        }
        var vMax = vIsMp4 ? LW_LIMITS.mp4 : (vIsGif ? LW_LIMITS.gif : LW_LIMITS.image);
        // 图片选了压缩：上传前会按当前强度压一次，所以这里不要求必须已生成预览
        var vWillCompressImage = !vIsMp4 && !vIsGif && pv.compressOn && isImageFile(vf);
        if (!pv.compressedFile && !vWillCompressImage && vf.size > vMax) {
            showToast('「' + pv.file.name + '」超过大小上限' + (isImageFile(pv.file) ? '，请压缩或移除' : ''));
            return;
        }
        if (pv.compressedFile && pv.compressedFile.size > vMax) {
            showToast('「' + pv.file.name + '」压缩后仍超过大小上限');
            return;
        }
    }

    var multi = pendingFiles.length > 1 ? '1' : '0';
    var okCount = 0, failCount = 0;
    var askedVideoCompress = false; // 本次是否有视频要走服务端转码
    btn.disabled = true;
    try {
        uploadJob.fileTotal = Math.max(1, pendingFiles.length);
        for (var j = 0; j < pendingFiles.length; j++) {
            if (uploadJob.cancelled) break;
            uploadJob.fileIndex = j;
            setUploadJobProgress(0);
            var item = pendingFiles[j];
            ensureCompressState(item);
            var mp42 = isVideoFile(item.file);
            var gif2 = isGifFile(item.file);
            // 图片：选了压缩但还没预览，或改了强度后没更新预览 → 上传前按当前强度压一次
            if (!mp42 && !gif2 && item.compressOn && isImageFile(item.file)) {
                var needCmp = !item.compressedFile || (item.previewQuality && item.previewQuality !== item.compressQuality);
                if (needCmp) {
                    btn.textContent = '压缩中 ' + (j + 1) + '/' + pendingFiles.length + '…';
                    if (hint) hint.textContent = '正在压缩「' + item.file.name + '」…';
                    try {
                        var outC = await compressImageFile(item.file, item.compressQuality);
                        if (uploadJob.cancelled) break;
                        item.compressedFile = outC || null;
                        item.previewQuality = item.compressQuality;
                        if (!outC) item.compressError = '已是最优，压缩后反而更大，将上传原图';
                    } catch (eC) {
                        item.compressedFile = null;
                        item.previewQuality = 0;
                        item.compressError = (eC && eC.message) ? eC.message : '压缩失败';
                    }
                    if (hint) hint.textContent = '';
                }
            }
            if (uploadJob.cancelled) break;
            var file = item.compressedFile || item.file;
            var maxBytes = mp42 ? LW_LIMITS.mp4 : (gif2 ? LW_LIMITS.gif : LW_LIMITS.image);
            if (file.size > maxBytes) {
                failCount++;
                if (hint) hint.textContent = '「' + item.file.name + '」超过大小上限';
                continue;
            }
            btn.textContent = '上传中 ' + (j + 1) + '/' + pendingFiles.length;
            var compressQuality = item.compressQuality || COMPRESS_DEFAULT_Q;
            // 视频选压缩（不论是否超过建议值）都交给服务端转码；GIF 不压缩
            var wantCompress = mp42 && item.compressOn;
            if (wantCompress) askedVideoCompress = true;
            try {
                var result;
                // 超过服务端安全直传上限的文件（图片/视频/GIF 均可）统一走分片，避免 PHP 默认 2M/8M 限制导致失败
                var singleLimit = LW_LIMITS.single || 16 * 1048576;
                if (file.size > singleLimit) {
                    result = await uploadChunkedGallery(file, desc, multi, wantCompress, compressQuality);
                } else {
                    result = await uploadOneFile(file, desc, multi, wantCompress, compressQuality);
                }
                if (uploadJob.cancelled) break;
                setUploadJobProgress(1);
                if (result && result.compress_warning && hint) hint.textContent = result.compress_warning;
                okCount++;
            } catch (err) {
                if (uploadJob.cancelled || (err && err.cancelled)) break;
                failCount++;
                if (hint) hint.textContent = '「' + item.file.name + '」失败：' + (err.message || '网络错误');
            }
        }
    } finally {
        btn.disabled = false;
        btn.textContent = '上传';
    }
    if (uploadJob.cancelled) {
        var cancelledCount = pendingFiles.length - okCount - failCount;
        if (cancelledCount < 0) cancelledCount = 0;
        showToast('已上传 ' + okCount + ' 个，已取消 ' + cancelledCount + ' 个' + (failCount ? '，失败 ' + failCount + ' 个' : ''));
        closeUpload();
        if (okCount > 0) {
            await refreshGalleryGrid();
            if (askedVideoCompress) pollCompressTicks();
        }
        return;
    }
    if (okCount > 0) {
        showToast('上传完成 ' + okCount + ' 个' + (failCount ? '，失败 ' + failCount + ' 个' : ''));
        closeUpload();
        await refreshGalleryGrid();
        // 有视频要转码时，主动推进压缩（不依赖计划任务；失败/无权限时静默退出）
        if (askedVideoCompress) pollCompressTicks();
    }
}

/**
 * 压缩推进：上传后由前端「喂」服务端逐条处理（每次 15 秒）。
 * 目的：没配 cron / 计划任务的部署（php -S、Termux、临时本地环境）也能自动压完；
 * 配了 cron 的环境也无害（worker 有单实例锁，且这里只是加速首条）。
 */
async function pollCompressTicks() {
    var hint = document.getElementById('uploadHint');
    for (var round = 0; round < 20; round++) {
        var fd = new FormData();
        fd.append('action', 'compress_tick');
        fd.append('csrf_token', document.getElementById('csrfToken').value);
        var r = null;
        try {
            r = await (await fetch('gallery.php?id=' + classId, { method: 'POST', body: fd })).json();
        } catch (e) {
            return; // 网络异常：留给计划任务
        }
        if (!r || !r.success) return;
        if (r.status === 'disabled') {
            // 2.2.x：不再静默退出——明确告诉用户为什么视频不会压缩、怎么修
            showToast(r.message || '服务器未配置计划任务，视频处理不会执行', 'warn');
            if (hint) hint.textContent = r.message || '';
            return;
        }
        if (r.status === 'idle') { await refreshGalleryGrid(); return; }
        // 每处理完一条刷新一次，让「处理中 → 已处理」实时可见
        await refreshGalleryGrid();
        if (!r.remaining) {
            if (hint) hint.textContent = '';
            return;
        }
        if (r.status === 'failed') continue;       // 失败条目不阻塞其它条目
    }
}

// 分片上传：按服务端安全分片大小（默认配置下约 1.9MB，正式部署 8MB）切片，最后服务端拼装校验
async function uploadChunkedGallery(file, desc, multi, compress, quality) {
    var hint = document.getElementById('uploadHint');
    var csrf = document.getElementById('csrfToken').value;
    var CHUNK = LW_LIMITS.chunk || 8388608;
    var total = Math.ceil(file.size / CHUNK);
    var bytes = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(bytes);
    var uid = Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');

    async function postWithAbort(fd, timeoutMs) {
        if (uploadJob.cancelled) throw makeCancelledError();
        var controller = new AbortController();
        uploadJob.ctrl = controller;
        var timedOut = false;
        var timer = setTimeout(function () { timedOut = true; try { controller.abort(); } catch (e) {} }, timeoutMs);
        try {
            var resp = await fetch('gallery.php?id=' + classId, { method: 'POST', body: fd, signal: controller.signal });
            var txt = await resp.text();
            if (uploadJob.cancelled) throw makeCancelledError();
            return { resp: resp, txt: txt };
        } catch (e) {
            if (uploadJob.cancelled) throw makeCancelledError();
            if (e && e.cancelled) throw e;
            if (e && e.name === 'AbortError') throw new Error(timedOut ? '上传超时' : '已取消上传');
            throw new Error('网络错误');
        } finally {
            clearTimeout(timer);
            if (uploadJob.ctrl === controller) uploadJob.ctrl = null;
        }
    }

    try {
        // 2.6.0：3 路并发分片上传 + 单片重试，跑满带宽
        var nextIndex = 0, doneCount = 0, failed = false;
        async function chunkWorker() {
            while (true) {
                if (uploadJob.cancelled) throw makeCancelledError();
                if (failed) return;
                var i = nextIndex++;
                if (i >= total) return;
                var blob = file.slice(i * CHUNK, Math.min(file.size, (i + 1) * CHUNK));
                var lastErr = null;
                for (var attempt = 0; attempt < 3; attempt++) {
                    if (uploadJob.cancelled) throw makeCancelledError();
                    var fd = new FormData();
                    fd.append('action', 'upload_chunk');
                    fd.append('upload_id', uid);
                    fd.append('index', String(i));
                    fd.append('total', String(total));
                    fd.append('chunk', blob, 'part');
                    fd.append('csrf_token', csrf);
                    try {
                        var res = await postWithAbort(fd, 120000);
                        var r = null;
                        try { r = JSON.parse(res.txt); } catch (e) { throw new Error('服务器响应异常（HTTP ' + res.resp.status + '）'); }
                        if (!r.success) throw new Error(r.error || ('第 ' + (i + 1) + ' 片上传失败'));
                        doneCount++;
                        setUploadJobProgress(doneCount / total);
                        if (hint) hint.textContent = file.name + '：' + Math.round(doneCount / total * 100) + '%（' + doneCount + '/' + total + ' 片）';
                        lastErr = null;
                        break;
                    } catch (e) {
                        lastErr = e;
                        if (uploadJob.cancelled) throw makeCancelledError();
                        if (attempt < 2) await new Promise(function(resolve) { setTimeout(resolve, 400 * (attempt + 1)); });
                    }
                }
                if (lastErr) throw lastErr;
            }
        }
        var workers = Math.min(3, Math.max(1, total));
        var workerPromises = [];
        for (var w = 0; w < workers; w++) workerPromises.push(chunkWorker().catch(function(e) { failed = true; throw e; }));
        await Promise.all(workerPromises);
        if (uploadJob.cancelled) throw makeCancelledError();
        if (hint) hint.textContent = file.name + '：正在拼装与校验…';
        var fd2 = new FormData();
        fd2.append('action', 'upload_finish');
        fd2.append('upload_id', uid);
        fd2.append('total', String(total));
        fd2.append('description', desc);
        fd2.append('multi', multi || '0');
        fd2.append('compress', compress ? '1' : '0');
        fd2.append('compress_quality', String(quality || 80));
        fd2.append('csrf_token', csrf);
        var res2 = await postWithAbort(fd2, 300000);
        var r2 = null;
        try { r2 = JSON.parse(res2.txt); } catch (e) { throw new Error('服务器响应异常（HTTP ' + res2.resp.status + '）'); }
        if (!r2.success) throw new Error(r2.error || '拼装失败');
        if (hint) hint.textContent = '';
        return r2;
    } catch (e) {
        // 取消或失败都撤回服务端已上传的分片（大视频取消时要求撤回已上传部分）
        await cancelChunkedUpload(uid);
        throw e;
    }
}

async function deleteGallery(id) {
    if (!await lwConfirm('删除后会在回收站保留 7 天，期间可以恢复。', { title: '删除这一项？', okText: '删除', danger: true })) return;
    var fd = new FormData();
    fd.append('action', 'delete_gallery');
    fd.append('id', id);
    fd.append('csrf_token', document.getElementById('csrfToken').value);
    try {
        var r = await (await fetch('gallery.php?id=' + classId, { method: 'POST', body: fd })).json();
        if (r.success) {
            galleryData = galleryData.filter(function(item) { return item.id !== id; });
            renderGallery();
            showToast('已移入回收站，7 天内可恢复');
        }
    } catch(e) { showToast('删除失败'); }
}

// 回收站移到管理员后台（班级侧不提供入口）
async function refreshGalleryGrid() {
    try {
        var j = await (await fetch('gallery.php?id=' + classId + '&json=1', { cache: 'no-store' })).json();
        if (j.success) { galleryData = j.items || []; renderGallery(); }
    } catch (e) {}
}

function escapeHtml(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

async function editGallery(id) {
    var currentDesc = galleryDescMap[id] || '';
    var newDesc = await lwPrompt('修改图片描述', currentDesc, { title: '修改描述', okText: '保存', maxlength: 500 });
    if (newDesc === null) return;
    newDesc = newDesc.trim();
    if (!newDesc) { showToast('描述不能为空'); return; }
    if (newDesc.length > 500) { showToast('描述不能超过500字'); return; }
    var fd = new FormData();
    fd.append('action', 'update_gallery');
    fd.append('id', id);
    fd.append('description', newDesc);
    fd.append('csrf_token', document.getElementById('csrfToken').value);
    fetch('gallery.php?id=' + classId, { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(r) {
            if (r.success) {
                galleryData = galleryData.map(function(item) {
                    return item.id === id ? Object.assign({}, item, { description: newDesc }) : item;
                });
                renderGallery();
                showToast('描述已更新');
            } else {
                showToast(r.error || '更新失败');
            }
        })
        .catch(function() { showToast('网络异常'); });
}

// 上传区拖拽 / Ctrl+V 粘贴（2.6.3：整个上传弹窗与页面任意位置都支持拖入任意支持的文件；
// 剪贴板图片/文件支持 Ctrl+V 粘贴，可多张一次粘贴）
function setupUploadHelpers() {
    var modal = document.getElementById('uploadModal');
    function hasFiles(e) {
        var dt = e && e.dataTransfer;
        if (!dt) return false;
        if (dt.files && dt.files.length) return true;
        if (dt.types) {
            for (var i = 0; i < dt.types.length; i++) if (dt.types[i] === 'Files') return true;
        }
        return false;
    }
    function highlight(on) {
        if (modal) modal.classList.toggle('upload-drop-active', !!on);
    }
    function modalOpen() {
        return !!(modal && modal.style.display === 'flex');
    }
    if (modal) {
        var dragDepth = 0;
        modal.addEventListener('dragenter', function(e) {
            if (!hasFiles(e)) return;
            e.preventDefault(); e.stopPropagation();
            dragDepth++;
            highlight(true);
        });
        modal.addEventListener('dragover', function(e) {
            if (!hasFiles(e)) return;
            e.preventDefault(); e.stopPropagation();
            try { e.dataTransfer.dropEffect = 'copy'; } catch (_) {}
            highlight(true);
        });
        modal.addEventListener('dragleave', function(e) {
            if (!hasFiles(e)) return;
            e.preventDefault(); e.stopPropagation();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) highlight(false);
        });
        modal.addEventListener('drop', function(e) {
            if (!hasFiles(e)) return;
            e.preventDefault(); e.stopPropagation();
            dragDepth = 0;
            highlight(false);
            addFiles(e.dataTransfer.files);
        });
    }
    // 拖到页面任意位置（含弹窗关闭时）也能上传：阻止浏览器直接打开文件，并自动弹出上传框
    document.addEventListener('dragover', function(e) {
        if (!hasFiles(e)) return;
        e.preventDefault();
        try { e.dataTransfer.dropEffect = 'copy'; } catch (_) {}
        if (modalOpen()) highlight(true);
    });
    document.addEventListener('drop', function(e) {
        if (!hasFiles(e)) return;
        e.preventDefault();
        if (modal && modal.contains(e.target)) return; // 已由弹窗自身处理
        highlight(false);
        addFiles(e.dataTransfer.files);
    });
    document.addEventListener('paste', function(e) {
        var cd = e.clipboardData;
        if (!cd) return;
        var picked = [];
        function consider(f, type) {
            if (!f) return;
            var isImg = !!(type && type.indexOf('image/') === 0);
            if (isImg && !isAllowedUploadFile(f)) {
                var ext = (type.split('/')[1] || 'png').toLowerCase();
                if (ext === 'jpeg') ext = 'jpg';
                if (['png', 'jpg', 'webp', 'gif'].indexOf(ext) >= 0) {
                    try { f = new File([f], 'clipboard.' + ext, { type: type }); } catch (_) {}
                }
            }
            if (isAllowedUploadFile(f) || isImg) picked.push(f);
        }
        if (cd.files && cd.files.length) {
            for (var fi = 0; fi < cd.files.length; fi++) {
                var ff = cd.files[fi];
                consider(ff, ff && ff.type);
            }
        }
        if (!picked.length && cd.items) {
            for (var i = 0; i < cd.items.length; i++) {
                var it = cd.items[i];
                if (it.kind === 'file') consider(it.getAsFile(), it.type);
            }
        }
        if (!picked.length) return;
        e.preventDefault();
        addFiles(picked);
    });
}
setupUploadHelpers();

// 搜索跳转高亮持续到用户真正操作（点击/滚轮/键盘/触摸）后才清除
(function bindGalleryHighlightClear() {
    function clear() {
        galleryHighlightCleared = true;
        if (highlightedGalleryCard) {
            highlightedGalleryCard.classList.remove('search-highlight');
            highlightedGalleryCard = null;
        }
        document.removeEventListener('pointerdown', clear);
        document.removeEventListener('wheel', clear);
        document.removeEventListener('keydown', clear);
        document.removeEventListener('touchstart', clear);
    }
    document.addEventListener('pointerdown', clear, { passive: true });
    document.addEventListener('wheel', clear, { passive: true });
    document.addEventListener('keydown', clear);
    document.addEventListener('touchstart', clear, { passive: true });
})();

renderGallery();

// 2.4.4：窗口宽度变化导致列数变化时重新分列（只有列数变了才重排，避免抖动/重复加载）
var _galleryResizeTimer = null;
window.addEventListener('resize', function() {
    clearTimeout(_galleryResizeTimer);
    _galleryResizeTimer = setTimeout(function() {
        var g = document.getElementById('galleryGrid');
        if (!g) return;
        if (galleryColumnCount(g) !== _galleryColCount) renderGallery();
    }, 150);
});
</script>
</body>
</html>
