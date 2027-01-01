<?php
/**
 * 图集视频压缩 worker（CLI，2.2）
 *
 * 用法：
 *   php web/bin/compress_gallery.php              # 处理全部班级的待压缩项
 *   php web/bin/compress_gallery.php --class=xxx  # 只处理某个班级
 *
 * 定时任务（PHP-FPM 环境推荐，proc_open 被禁用时的唯一途径）：
 *   * * * * * /usr/bin/php /path/to/web/bin/compress_gallery.php >> /tmp/lw_compress.log 2>&1
 *
 * 只处理 compression_status=pending 且 type=video 的条目；处理中标记 processing，
 * 避免并发重复领取；成功后压缩件替换为正式 image 并删除原文件（只保留压缩版），失败写 failed。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/gallery_compress.php';

$classFilter = '';
foreach ($argv as $arg) {
    if (strpos($arg, '--class=') === 0) {
        $classFilter = trim(substr($arg, 8), " \t\n\r\0\x0B\"'");
    }
}

// 单实例锁：避免多个 worker 同时跑满 CPU
// 注意：Android FUSE / 部分网络盘不支持 flock，失败时要与「已有 worker 持有锁」区分开
$lockFile = __DIR__ . '/../data/.compress-gallery.lock';
$lock = @fopen($lockFile, 'c');
$lockHeld = $lock ? @flock($lock, LOCK_EX | LOCK_NB) : false;
if (!$lockHeld) {
    $probePath = $lockFile . '.probe-' . getmypid();
    $probe = @fopen($probePath, 'c');
    $flockSupported = $probe ? @flock($probe, LOCK_EX | LOCK_NB) : false;
    if ($probe) {
        if ($flockSupported) @flock($probe, LOCK_UN);
        @fclose($probe);
        @unlink($probePath);
    }
    if ($flockSupported) {
        // 文件系统支持锁但本次拿不到 → 确实已有 worker 在运行
        fwrite(STDERR, "compress_gallery: another worker is running\n");
        exit(0);
    }
    // 文件系统不支持 flock：降级为无锁运行（单机低并发场景可接受）
}

// 2.2.x：先把上次中断遗留的 processing 回收成 pending，否则会永久卡在「压缩中」
$reaped = galleryCompressReapStale();
if ($reaped > 0) fwrite(STDOUT, "reaped {$reaped} stale processing item(s)\n");

$classes = Database::getClasses();
$processed = 0;
$failed = 0;
$startTime = time();
// 单次最长 20 分钟，避免 cron 重叠堆积
$budget = 1200;

foreach ($classes as $classId => $class) {
    if ((time() - $startTime) > $budget) break;
    if ($classFilter !== '' && (string)$classId !== $classFilter) continue;
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', (string)$classId)) continue;

    $gallery = Database::getClassData($classId, 'gallery');
    if (!is_array($gallery)) $gallery = [];

    // 2.6.0 / 2.6.3：扫描存量视频兼容性，自动把 HEVC/H.265、H.264 High10（10-bit）、
    // 非 yuv420p、>1080p 或 >30fps 等兼容性差的视频加入兼容转码队列。
    // video_compat_ver=2 表示已按新规则检查过；旧版本写下的 video_codec 也会重新探测一次。
    $queuedCompat = 0;
    foreach ($gallery as $it) {
        if ((time() - $startTime) > $budget) break;
        if (!is_array($it) || ($it['type'] ?? '') !== 'video') continue;
        $st = (string)($it['compression_status'] ?? '');
        if ($st === 'pending' || $st === 'processing' || $st === 'failed') continue;
        if ((string)($it['video_compat_ver'] ?? '') === '2') continue;
        $img = (string)($it['image'] ?? '');
        if ($img === '') continue;
        $path = Database::getUploadedImagePath($classId, $img);
        if ($path === null) continue;
        $info = galleryCompressProbeVideo($path);
        if (!$info) continue;
        $compat = galleryVideoCompatibility($info);
        $gid = (string)($it['id'] ?? '');
        $needQueue = !$compat['compatible'];
        Database::updateClassData($classId, 'gallery', function ($latest) use ($gid, $info, $compat, $needQueue) {
            if (!is_array($latest)) return null;
            foreach ($latest as $i => $row) {
                if (!is_array($row) || (string)($row['id'] ?? '') !== $gid) continue;
                $latest[$i]['video_codec'] = (string)($info['codec'] ?? '');
                $latest[$i]['video_profile'] = (string)($info['profile'] ?? '');
                $latest[$i]['video_pix_fmt'] = (string)($info['pix_fmt'] ?? '');
                $latest[$i]['video_fps'] = (float)($info['fps'] ?? 0);
                if ($needQueue) {
                    $latest[$i]['compression_status'] = 'pending';
                    $latest[$i]['compression_quality'] = 88;
                    $latest[$i]['compression_auto'] = '1';
                    $latest[$i]['compression_note'] = $compat['reason'];
                    unset($latest[$i]['video_compat_ver']);
                } else {
                    $latest[$i]['video_compat_ver'] = '2';
                }
                return $latest;
            }
            return null;
        });
        if ($needQueue) $queuedCompat++;
    }
    if ($queuedCompat > 0) {
        fwrite(STDOUT, "queued {$queuedCompat} incompatible video(s) for compatibility transcode\n");
        $gallery = Database::getClassData($classId, 'gallery');
        if (!is_array($gallery)) $gallery = [];
    }

    foreach ($gallery as $item) {
        if ((time() - $startTime) > $budget) break;
        if (($item['compression_status'] ?? '') !== 'pending') continue;
        if (($item['type'] ?? '') !== 'video') continue;
        $id = (string)($item['id'] ?? '');
        if ($id === '') continue;

        // 先占位成 processing + 记录开始时间，避免另一个 worker 重复领取；
        // 开始时间用于回收僵尸任务（进程被中断后不会永久卡住）。
        $claimed = false;
        Database::updateClassData($classId, 'gallery', function ($latest) use ($id, &$claimed) {
            if (!is_array($latest)) return null;
            foreach ($latest as $i => $it) {
                if (!is_array($it) || (string)($it['id'] ?? '') !== $id) continue;
                if (($it['compression_status'] ?? '') !== 'pending') return null;
                $latest[$i]['compression_status'] = 'processing';
                $latest[$i]['compression_started_at'] = date('Y-m-d H:i:s');
                $claimed = true;
                return $latest;
            }
            return null;
        });
        if (!$claimed) continue;

        try {
            $quality = (int)($item['compression_quality'] ?? 80);
            $fields = galleryCompressVideo($classId, $item, $quality);
            // 压缩件替换为正式文件，写库成功后删除原视频（服务器只保留压缩版）
            if (!galleryCompressApply($classId, $id, $fields)) {
                throw new RuntimeException('压缩结果写入失败');
            }
            $processed++;
            fwrite(STDOUT, "compressed {$classId}/{$id}\n");
        } catch (Throwable $e) {
            // code=2：本次时间不够（大视频常见）→ 退回 pending，下一轮继续，
            // 不能写 failed，否则这个大视频会被永久判死
            if ($e->getCode() === 2) {
                Database::updateClassData($classId, 'gallery', function ($latest) use ($id) {
                    if (!is_array($latest)) return null;
                    foreach ($latest as $i => $it) {
                        if (!is_array($it) || (string)($it['id'] ?? '') !== $id) continue;
                        $latest[$i]['compression_status'] = 'pending';
                        unset($latest[$i]['compression_started_at']);
                        return $latest;
                    }
                    return null;
                });
                fwrite(STDOUT, "requeued {$classId}/{$id} (timeout)\n");
                continue;
            }
            $msg = mb_substr($e->getMessage(), 0, 200);
            Database::updateClassData($classId, 'gallery', function ($latest) use ($id, $msg) {
                if (!is_array($latest)) return null;
                foreach ($latest as $i => $it) {
                    if (!is_array($it) || (string)($it['id'] ?? '') !== $id) continue;
                    $latest[$i]['compression_status'] = 'failed';
                    $latest[$i]['compression_error'] = $msg;
                    return $latest;
                }
                return null;
            });
            $failed++;
            fwrite(STDERR, "failed {$classId}/{$id}: {$msg}\n");
        }
    }
}

fwrite(STDOUT, "compress_gallery: processed={$processed} failed={$failed}\n");
if ($lockHeld) @flock($lock, LOCK_UN);
if ($lock) @fclose($lock);
