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
 * 避免并发重复领取；成功写 done + compressed_image，失败写 failed + 错误摘要。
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
$lockFile = __DIR__ . '/../data/.compress-gallery.lock';
$lock = @fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "compress_gallery: another worker is running\n");
    exit(0);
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
            Database::updateClassData($classId, 'gallery', function ($latest) use ($id, $fields) {
                if (!is_array($latest)) return null;
                foreach ($latest as $i => $it) {
                    if (!is_array($it) || (string)($it['id'] ?? '') !== $id) continue;
                    $latest[$i] = array_merge($it, $fields);
                    return $latest;
                }
                return null;
            });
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
flock($lock, LOCK_UN);
fclose($lock);
