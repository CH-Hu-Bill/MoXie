<?php
/**
 * 图集视频压缩（服务端 ffmpeg，2.2 重新启用）
 *
 * 背景：4K/H.265 等原视频在部分浏览器无法播放；且班级图集原文件体积大。
 * 策略（2.2 与需求确认）：
 *   - 图片由浏览器本地压缩，服务端不再重复处理；
 *   - 视频上传后按用户选择的强度转成 **H.264 + AAC**（兼容性优先），
 *     顺带解决 Edge 播不了 H.265 的问题；
 *   - 100MB 以内同步压缩（本地 PHP 内置服务器 proc_open 可用），
 *     更大或 FPM 环境标记 pending，交给 bin/compress_gallery.php 队列；
 *   - 原始文件保留（compressed_image 单独存放），可对比、可回退。
 *
 * 字段：compressed_image / compression_status(done|pending|processing|failed)
 *      compression_quality / compressed_size / compressed_at / compression_error
 * 2.6.3：兼容性加固——强制输出 8-bit H.264（High Profile, yuv420p）、
 *      最长边 ≤1080p、高帧率（>30fps）降到 30fps，避免 10-bit High 10 等
 *      「能解码但手机/浏览器播不了」的产物；同时记录 video_profile/video_pix_fmt/video_fps。
 */

require_once __DIR__ . '/db.php';

const GALLERY_COMPRESS_SYNC_MAX_BYTES = 104857600; // 100MB：同步压缩上限

/** 压缩质量 60~95，默认 80 */
function galleryCompressQuality($value): int
{
    $q = (int)$value;
    return max(60, min(95, $q ?: 80));
}

/**
 * 质量档位 → 编码参数。
 * 注意：统一输出 H.264，不用 H.265——目标是「任何浏览器都能播」，
 * 而不是「体积最小」；H.265 正是当前播放失败的主因之一。
 *
 * @return array{crf:int,edge:int,abr:string}
 */
function galleryCompressProfile(int $quality): array
{
    // 最高档也限制在 1080p：手机/中低端设备硬解 1440p H.264 兼容性差
    if ($quality >= 88) return ['crf' => 20, 'edge' => 1920, 'abr' => '160k'];
    if ($quality >= 78) return ['crf' => 26, 'edge' => 1920, 'abr' => '128k'];
    return ['crf' => 32, 'edge' => 1280, 'abr' => '96k'];
}

/**
 * 回收僵尸 processing：worker 或 tick 被中断（OOM / 进程被 kill / 终端断开）后，
 * 状态会永久停在 processing，界面就一直显示「压缩中」。
 * 这里把超过 $staleSec 仍未完成的 processing 退回 pending 重新排队。
 *
 * @return int 回收条数
 */
function galleryCompressReapStale(int $staleSec = 1800): int
{
    $reaped = 0;
    $now = time();
    foreach (Database::getClasses() as $cid => $class) {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', (string)$cid)) continue;
        try {
            Database::updateClassData($cid, 'gallery', function ($latest) use (&$reaped, $staleSec, $now) {
                if (!is_array($latest)) return null;
                $changed = false;
                foreach ($latest as $i => $it) {
                    if (!is_array($it) || ($it['compression_status'] ?? '') !== 'processing') continue;
                    $started = strtotime((string)($it['compression_started_at'] ?? ''));
                    // 没有开始时间的旧数据一律视为僵尸（无法判断是否还活着）
                    if ($started === false || ($now - $started) > $staleSec) {
                        $latest[$i]['compression_status'] = 'pending';
                        $latest[$i]['compression_note'] = '上次压缩未完成（进程可能被中断），已重新排队';
                        unset($latest[$i]['compression_started_at']);
                        $changed = true;
                        $reaped++;
                    }
                }
                return $changed ? $latest : null;
            });
        } catch (Throwable $e) {
            // 单个班级失败不影响其它班级
        }
    }
    return $reaped;
}

/**
 * 超时放弃压缩（2.4.3）：
 * 没有任何 worker 处理（未配置计划任务 / ffmpeg 不可用 / 队列被中断）时，
 * pending/processing 会永远留着，页面一直显示「等待压缩/压缩中」——用户以为卡死。
 * 原视频本身一直可用，所以超过 $maxAgeSec 仍未完成的直接清掉压缩标记（等同于不压缩上传），
 * 保留原视频正常播放，不再显示「压缩中 / 压缩失败」。
 *
 * 判定时间：processing 且 started_at 有效时看开始时间（正在跑不误杀）；否则看上传时间。
 *
 * @param string|null $onlyClass 只处理指定班级；null 处理全部
 * @param int $maxAgeSec 默认 30 分钟
 * @return int 处理条数
 */
function galleryCompressExpireStuck(?string $onlyClass = null, int $maxAgeSec = 1800): int
{
    $expired = 0;
    $now = time();
    $classIds = [];
    if ($onlyClass !== null) {
        $classIds = [$onlyClass];
    } else {
        foreach (Database::getClasses() as $cid => $class) $classIds[] = (string)$cid;
    }
    foreach ($classIds as $cid) {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $cid)) continue;
        try {
            $gallery = Database::getClassData($cid, 'gallery');
            if (!is_array($gallery)) continue;
            $hasStuck = false;
            foreach ($gallery as $it) {
                $st = (string)($it['compression_status'] ?? '');
                if ($st === 'pending' || $st === 'processing') { $hasStuck = true; break; }
            }
            if (!$hasStuck) continue;
            $res = Database::updateClassData($cid, 'gallery', function ($latest) use (&$expired, $maxAgeSec, $now) {
                if (!is_array($latest)) return null;
                $changed = false;
                foreach ($latest as $i => $it) {
                    if (!is_array($it)) continue;
                    $st = (string)($it['compression_status'] ?? '');
                    if ($st !== 'pending' && $st !== 'processing') continue;
                    $ref = 0;
                    if ($st === 'processing') {
                        $s = strtotime((string)($it['compression_started_at'] ?? ''));
                        if ($s !== false) $ref = $s;
                    }
                    if ($ref === 0) {
                        $u = strtotime((string)($it['uploaded_at'] ?? ''));
                        $ref = $u !== false ? $u : 0;
                    }
                    // 还没超时则保留（没有可判定时间的旧数据视为超时）
                    if ($ref > 0 && ($now - $ref) <= $maxAgeSec) continue;
                    unset(
                        $latest[$i]['compression_status'],
                        $latest[$i]['compression_started_at'],
                        $latest[$i]['compression_note'],
                        $latest[$i]['compression_error'],
                        $latest[$i]['compression_quality']
                    );
                    $changed = true;
                    $expired++;
                }
                return $changed ? $latest : null;
            });
            if ($res === false) { /* 写库失败忽略 */ }
        } catch (Throwable $e) {
            // 单个班级失败不影响其它班级
        }
    }
    return $expired;
}

/**
 * 选择可用的 H.264 编码器。
 * 不同 ffmpeg 构建差异很大：官方包有 libx264，部分精简构建只有 libopenh264。
 * 这里探测一次并缓存，避免每次压缩都跑 ffmpeg -encoders。
 *
 * @return array{name:string,mode:string} name=编码器 mode=crf|abr
 */
function galleryFfmpegVideoCodec(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;

    $ffmpeg = Database::ffmpegBinary();
    if ($ffmpeg === null) {
        return $cached = ['name' => 'libx264', 'mode' => 'crf'];
    }
    [$ok, $out] = galleryRunCommand(escapeshellarg($ffmpeg) . ' -hide_banner -encoders 2>&1', 20);
    $list = (string)$out;
    // 优先 libx264（CRF 质量可控、兼容性最好）
    if (preg_match('/\blibx264\b/', $list)) return $cached = ['name' => 'libx264', 'mode' => 'crf'];
    if (preg_match('/\blibopenh264\b/', $list)) return $cached = ['name' => 'libopenh264', 'mode' => 'abr'];
    if (preg_match('/\bh264_v4l2m2m\b/', $list)) return $cached = ['name' => 'h264_v4l2m2m', 'mode' => 'abr'];
    // 最后兜底：mpeg4（老但几乎处处可用）
    return $cached = ['name' => 'mpeg4', 'mode' => 'abr'];
}

/** 按原文件大小与档位粗估压缩后体积（用于上传前的「预估大小」） */
function galleryCompressEstimate(int $srcBytes, int $quality): int
{
    // 经验比例：高/中/低档分别约为原体积 55% / 38% / 25%（H.264 CRF 20/26/32）
    $ratio = $quality >= 88 ? 0.55 : ($quality >= 78 ? 0.38 : 0.25);
    return max(1, (int)round($srcBytes * $ratio));
}

/**
 * 压缩一个图集视频；返回需要合并进 gallery item 的字段。
 *
 * @throws RuntimeException
 */
function galleryCompressVideo(string $classId, array $item, int $quality, int $timeoutSec = 300): array
{
    $sourceName = (string)($item['image'] ?? '');
    $source = Database::getUploadedImagePath($classId, $sourceName);
    if ($source === null) throw new RuntimeException('原视频文件不存在');

    $ffmpeg = Database::ffmpegBinary();
    if ($ffmpeg === null) throw new RuntimeException('服务器未找到 ffmpeg，无法压缩');

    $dir = Database::getUploadsDirectory($classId);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('上传目录不可用');
    }
    $outName = bin2hex(random_bytes(16)) . '.mp4';
    $outPath = $dir . DIRECTORY_SEPARATOR . $outName;
    $profile = galleryCompressProfile(galleryCompressQuality($quality));

    // 先探测源视频：高帧率（如 iPhone 59.94fps）统一降到 30fps，输出 H.264 High@4.0 8-bit
    $srcInfo = galleryCompressProbeVideo($source);
    $srcFps = (float)($srcInfo['fps'] ?? 0);
    $vfParts = [];
    if ($srcFps > 30.5) $vfParts[] = 'fps=30';
    $vfParts[] = "scale='min({$profile['edge']},iw)':-2";
    $vf = implode(',', $vfParts);

    // 编码器按本机可得性自动选择（libx264 优先，缺失时降级 libopenh264/mpeg4）
    $codec = galleryFfmpegVideoCodec();
    $videoArgs = $codec['name'];
    if ($codec['mode'] === 'crf') {
        // 强制 8-bit 4:2:0 + High Profile + Level 4.0：
        // 不指定 -pix_fmt 时，10-bit 手机素材会被 libx264 编成 High 10（avc1 profile 110），
        // 大多数手机/浏览器硬解直接判格式不支持。
        $videoArgs .= ' -preset veryfast -crf ' . (int)$profile['crf']
            . ' -profile:v high -level:v 4.0 -pix_fmt yuv420p';
    } else {
        // 无 CRF 支持时用码率近似：按输出分辨率估目标码率
        $kbps = $profile['edge'] >= 2560 ? 4500 : ($profile['edge'] >= 1920 ? 2500 : 1200);
        $videoArgs .= ' -b:v ' . $kbps . 'k -pix_fmt yuv420p';
    }
    $cmd = escapeshellarg($ffmpeg)
        . ' -y -i ' . escapeshellarg($source)
        . ' -map 0:v:0 -map 0:a:0? -sn -dn'
        . ' -c:v ' . $videoArgs
        . ' -vf ' . escapeshellarg($vf)
        . ' -c:a aac -b:a ' . $profile['abr']
        . ' -movflags +faststart '
        . escapeshellarg($outPath);

    [$ok, $log, $timedOut] = galleryRunCommand($cmd, $timeoutSec);
    if (!$ok || !is_file($outPath) || filesize($outPath) <= 0) {
        @unlink($outPath);
        if ($timedOut) {
            // code=2 表示「时间不够，没压完」——调用方应把状态退回 pending 再排下一轮，
            // 不能标记 failed（否则大视频会被永久判死）
            throw new RuntimeException('压缩超时（本次 ' . $timeoutSec . ' 秒未完成）', 2);
        }
        // 只取最后几行有效信息：ffmpeg 前半段是输入流信息，对用户没有意义
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$log))));
        $tail = implode(' / ', array_slice($lines, -3));
        throw new RuntimeException('视频压缩失败' . ($tail !== '' ? '：' . mb_substr($tail, 0, 300) : ''));
    }
    @chmod($outPath, 0640);
    // 无收益（压完反而更大）：丢弃压缩件，继续用原视频，避免白占空间
    // 例外：自动兼容转码或原片本身不兼容（如 High 10 / HEVC）时，即使体积略增也必须替换
    $srcSize = (int)@filesize($source);
    $isAutoCompat = ((string)($item['compression_auto'] ?? '') === '1');
    $srcCompat = galleryVideoCompatibility($srcInfo);
    $mustReplace = $isAutoCompat || ($srcCompat['known'] && !$srcCompat['compatible']);
    if (!$mustReplace && $srcSize > 0 && filesize($outPath) >= $srcSize * 0.98) {
        @unlink($outPath);
        return [
            'compression_started_at' => '',
            'compressed_image' => '',
            'compression_status' => 'done',
            'compression_quality' => galleryCompressQuality($quality),
            'compressed_size' => 0,
            'compressed_at' => date('Y-m-d H:i:s'),
            'compression_error' => '',
            'compression_note' => '',
        ];
    }
    // 2.4.0：服务器只保留压缩后的版本——压缩件直接成为正式文件（image），
    // 调用方落库成功后删除原视频与原缩略图；不再保留 compressed_image 供图集内对比。
    $outInfo = galleryCompressProbeVideo($outPath);
    $outCodec = (string)($outInfo['codec'] ?? ($codec['name'] === 'mpeg4' ? 'mpeg4' : 'h264'));
    $outFps = (float)($outInfo['fps'] ?? ($srcFps > 30.5 ? 30.0 : $srcFps));
    return [
        'compression_started_at' => '', // 结束即清空，供僵尸回收判断
        'image' => $outName,
        'compressed_image' => '',
        'video_codec' => $outCodec,
        'video_profile' => (string)($outInfo['profile'] ?? ($codec['name'] === 'libx264' ? 'High' : '')),
        'video_pix_fmt' => (string)($outInfo['pix_fmt'] ?? 'yuv420p'),
        'video_fps' => $outFps,
        'video_compat_ver' => '2', // 已按 2.6.3 兼容规则输出，存量扫描不再重复排队
        'original_size' => $srcSize,
        'compression_status' => 'done',
        'compression_quality' => galleryCompressQuality($quality),
        'compressed_size' => (int)filesize($outPath),
        'compressed_at' => date('Y-m-d H:i:s'),
        'compression_error' => '',
        'compression_note' => '',
        '_old_image' => $sourceName, // 调用方成功写库后删除，不写入 gallery.json
    ];
}

/**
 * 运行外部命令并等待完成（带超时，输出重定向到临时日志）。
 *
 * @return array{0:bool,1:string,2:bool} [是否成功, 输出, 是否超时]
 */
function galleryRunCommand(string $cmd, int $timeoutSec = 300): array
{
    if (!function_exists('proc_open')) return [false, 'proc_open 被禁用', false];
    $log = tempnam(sys_get_temp_dir(), 'lwffmpeg');
    if ($log === false) return [false, '临时文件不可用', false];
    $descriptors = [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        @unlink($log);
        return [false, '无法启动 ffmpeg', false];
    }
    $start = time();
    $exit = -1;
    $timedOut = false;
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = (int)($status['exitcode'] ?? -1);
            break;
        }
        if ((time() - $start) > $timeoutSec) {
            @proc_terminate($proc, 9);
            $exit = -1;
            $timedOut = true;
            break;
        }
        usleep(200000);
    }
    $close = @proc_close($proc);
    if ($exit < 0) $exit = (int)$close;
    $output = (string)@file_get_contents($log);
    @unlink($log);
    return [$exit === 0, $output, $timedOut];
}

/**
 * 在后台启动 CLI worker。
 * FPM 通常禁用 proc_open，此时返回 false，前端保留 pending 状态并由计划任务兜底。
 */
function galleryCompressKick(string $classId): bool
{
    if (!function_exists('proc_open')) return false;
    $script = realpath(__DIR__ . '/../bin/compress_gallery.php');
    if ($script === false) return false;
    $php = getenv('LISTENWRITE_PHP_CLI');
    if ($php === false || $php === '') {
        $candidate = PHP_BINDIR . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
        $php = is_file($candidate) ? $candidate : PHP_BINARY;
    }
    if ($php === '' || !is_file($php)) return false;
    $classArg = '--class=' . escapeshellarg($classId);
    if (DIRECTORY_SEPARATOR === '\\') {
        $cmd = 'start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $classArg
            . ' > NUL 2>&1';
    } else {
        $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $classArg
            . ' > /dev/null 2>&1 &';
    }
    $proc = @proc_open($cmd, [], $pipes);
    if (!is_resource($proc)) return false;
    @proc_close($proc);
    return true;
}

/**
 * 定位 ffprobe 可执行文件（Windows 一键包与 ffmpeg.exe 同目录）。
 * 失败返回 null（此时兼容性检测退化为“不处理”，视频仍按原样保存）。
 */
function galleryFfprobeBinary(): ?string
{
    static $cached = false, $bin = null;
    if ($cached) return $bin;
    $cached = true;
    $isWin = DIRECTORY_SEPARATOR === '\\';
    $probeName = $isWin ? 'ffprobe.exe' : 'ffprobe';
    $candidates = [];
    $ffmpeg = Database::ffmpegBinary();
    if ($ffmpeg !== null && $ffmpeg !== '') {
        $candidates[] = dirname($ffmpeg) . DIRECTORY_SEPARATOR . $probeName;
    }
    if ($isWin) {
        $root = dirname(__DIR__, 2);
        $candidates[] = $root . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'ffmpeg' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $probeName;
        $candidates[] = 'ffprobe';
    } else {
        $candidates[] = __DIR__ . '/../bin/' . $probeName;
        $candidates[] = '/usr/bin/' . $probeName;
        $candidates[] = '/usr/local/bin/' . $probeName;
    }
    $seen = [];
    foreach ($candidates as $probe) {
        if ($probe === '' || isset($seen[$probe])) continue;
        $seen[$probe] = true;
        $isBare = ($probe === 'ffprobe' || $probe === 'ffprobe.exe');
        if (!$isBare) {
            if (!is_file($probe)) continue;
            if (!$isWin && !@is_executable($probe)) @chmod($probe, 0755);
        }
        [$ok] = galleryRunCommand(escapeshellarg($probe) . ' -version 2>&1', 5);
        if ($ok) return $bin = $probe;
    }
    return $bin = null;
}

/**
 * 探测视频流关键参数（2.6.3）：codec/profile/pix_fmt/尺寸/帧率/level。
 * 无 ffprobe 或失败返回 []。
 *
 * @return array{codec:string,profile:string,pix_fmt:string,width:int,height:int,fps:float,level:int}|array{}
 */
function galleryCompressProbeVideo(string $path): array
{
    if ($path === '' || !is_file($path)) return [];
    $probe = galleryFfprobeBinary();
    if ($probe === null) return [];
    $cmd = escapeshellarg($probe)
        . ' -v error -select_streams v:0 -show_entries stream=codec_name,profile,pix_fmt,width,height,avg_frame_rate,r_frame_rate,level'
        . ' -of default=noprint_wrappers=1 ' . escapeshellarg($path) . ' 2>&1';
    [$ok, $out] = galleryRunCommand($cmd, 8);
    if (!$ok) return [];
    $map = [];
    foreach (preg_split('/\R/', trim((string)$out)) ?: [] as $line) {
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $k = strtolower(trim(substr($line, 0, $pos)));
        $v = trim(substr($line, $pos + 1));
        if ($k !== '') $map[$k] = $v;
    }
    if (empty($map['codec_name'])) return [];
    $fps = 0.0;
    foreach (['avg_frame_rate', 'r_frame_rate'] as $k) {
        if (empty($map[$k]) || $map[$k] === '0/0') continue;
        $parts = explode('/', $map[$k]);
        if (count($parts) === 2 && (float)$parts[1] > 0) {
            $fps = ((float)$parts[0]) / ((float)$parts[1]);
            if ($fps > 0) break;
        } elseif (is_numeric($map[$k])) {
            $fps = (float)$map[$k];
            if ($fps > 0) break;
        }
    }
    return [
        'codec' => strtolower($map['codec_name']),
        'profile' => (string)($map['profile'] ?? ''),
        'pix_fmt' => strtolower((string)($map['pix_fmt'] ?? '')),
        'width' => (int)($map['width'] ?? 0),
        'height' => (int)($map['height'] ?? 0),
        'fps' => round($fps, 3),
        'level' => (int)($map['level'] ?? 0),
    ];
}

/**
 * 判断探测到的视频参数是否属于「手机/浏览器硬解兼容」范围：
 *   - H.264，High/Main/Baseline（排除 High 10 / 4:2:2 / 4:4:4）
 *   - 8-bit 4:2:0（yuv420p / yuvj420p）
 *   - 最长边 ≤ 1920，帧率 ≤ 30.5fps
 * 不兼容时 reason 给出可读原因（也会展示在压缩队列说明里）。
 *
 * @return array{known:bool,compatible:bool,reason:string}
 */
function galleryVideoCompatibility(array $info): array
{
    if (!$info || empty($info['codec'])) {
        return ['known' => false, 'compatible' => true, 'reason' => ''];
    }
    $codec = strtolower((string)$info['codec']);
    if ($codec !== 'h264') {
        return ['known' => true, 'compatible' => false, 'reason' => '视频编码为 ' . strtoupper($codec) . '（需转为 H.264）'];
    }
    $profileRaw = trim((string)($info['profile'] ?? ''));
    $profile = strtolower($profileRaw);
    $okProfiles = ['', 'constrained baseline', 'baseline', 'main', 'high'];
    if (!in_array($profile, $okProfiles, true)) {
        return ['known' => true, 'compatible' => false, 'reason' => 'H.264 配置档为 ' . ($profileRaw !== '' ? $profileRaw : '未知') . '（需 8-bit High/Main/Baseline）'];
    }
    $pix = strtolower(trim((string)($info['pix_fmt'] ?? '')));
    if ($pix !== '' && !in_array($pix, ['yuv420p', 'yuvj420p'], true)) {
        return ['known' => true, 'compatible' => false, 'reason' => 'H.264 像素格式为 ' . $pix . '（需 8-bit yuv420p）'];
    }
    $width = (int)($info['width'] ?? 0);
    $height = (int)($info['height'] ?? 0);
    if ($width > 1920 || $height > 1920) {
        return ['known' => true, 'compatible' => false, 'reason' => '分辨率过高（' . $width . '×' . $height . '，需 ≤1920）'];
    }
    $fps = (float)($info['fps'] ?? 0);
    if ($fps > 30.5) {
        return ['known' => true, 'compatible' => false, 'reason' => '帧率过高（' . round($fps) . 'fps，需 ≤30fps）'];
    }
    return ['known' => true, 'compatible' => true, 'reason' => ''];
}

/**
 * 探测视频编码（h264/hevc/...）；无 ffprobe 或失败返回 ''。
 * 2.6.0：用于识别 HEVC/H.265 等浏览器不兼容视频并自动转 H.264。
 */
function galleryCompressProbeCodec(string $path): string
{
    $info = galleryCompressProbeVideo($path);
    return (string)($info['codec'] ?? '');
}

/**
 * 上传后自动兼容检测：非 H.264、H.264 High10/4:2:2/4:2:0 10-bit、
 * 超高分辨率或 >30fps 等兼容性差的视频自动排队转 8-bit H.264 High@4.0 / ≤1080p / ≤30fps。
 * 返回要合并进 gallery item 的字段；无 ffprobe 无法探测时返回 []。
 */
function galleryCompatAfterUpload(string $classId, string $fileName, string $alreadyQueued = ''): array
{
    if ($alreadyQueued === 'pending') return [];
    $path = Database::getUploadedImagePath($classId, $fileName);
    if ($path === null) return [];
    $info = galleryCompressProbeVideo($path);
    if (!$info || empty($info['codec'])) return [];
    $compat = galleryVideoCompatibility($info);
    $meta = [
        'video_codec' => (string)$info['codec'],
        'video_profile' => (string)($info['profile'] ?? ''),
        'video_pix_fmt' => (string)($info['pix_fmt'] ?? ''),
        'video_fps' => (float)($info['fps'] ?? 0),
    ];
    if ($compat['known'] && $compat['compatible']) {
        $meta['video_compat_ver'] = '2';
        return $meta;
    }
    // 自动兼容优先保留画质（quality 88 -> 最高档 profile），成功后替换原片
    galleryCompressKick($classId);
    return array_merge($meta, [
        'compression_status' => 'pending',
        'compression_quality' => 88,
        'compression_auto' => '1',
        'compression_note' => $compat['reason'],
    ]);
}

/**
 * 上传后处理：标记排队并尽力唤醒 worker。
 *
 * 一律不阻塞上传请求——4K 视频转码动辄数十秒，同步做会让上传接口超时、
 * 用户以为失败而重复上传。这里只落库 compression_status=pending，
 * 真正转码交给 bin/compress_gallery.php（后台进程或 cron）。
 *
 * @return array 要合并进 gallery item 的字段
 */
function galleryCompressAfterUpload(string $classId, string $fileName, int $size, int $quality): array
{
    $quality = galleryCompressQuality($quality);
    galleryCompressKick($classId);
    return [
        'compression_status' => 'pending',
        'compression_quality' => $quality,
    ];
}

/**
 * 2.4.0：把压缩结果落库（压缩件替换原文件，只保留压缩版）。
 * 写库成功后删除原视频与原缩略图，并给新文件生成首帧缩略图。
 */
function galleryCompressApply(string $classId, string $itemId, array $fields): bool
{
    $oldImage = (string)($fields['_old_image'] ?? '');
    unset($fields['_old_image']);
    $newImage = (string)($fields['image'] ?? '');
    $applied = false;
    $res = Database::updateClassData($classId, 'gallery', function ($latest) use ($itemId, $fields, &$applied) {
        if (!is_array($latest)) return null;
        foreach ($latest as $i => $it) {
            if (!is_array($it) || (string)($it['id'] ?? '') !== $itemId) continue;
            $merged = array_merge($it, $fields);
            unset($merged['compressed_image']);
            $latest[$i] = $merged;
            $applied = true;
            return $latest;
        }
        return null;
    });
    if ($res === false || !$applied) {
        // 没落库：新文件是孤儿，删掉；原文件保留，下一轮还能重试
        if ($newImage !== '' && $newImage !== $oldImage) {
            Database::deleteUploadedImage($classId, $newImage);
            Database::deleteVideoThumb($classId, $newImage);
        }
        return false;
    }
    if ($oldImage !== '' && $newImage !== '' && $oldImage !== $newImage) {
        Database::deleteUploadedImage($classId, $oldImage);
        Database::deleteVideoThumb($classId, $oldImage);
        try { Database::generateVideoThumb($classId, $newImage); } catch (Throwable $e) {}
    }
    return true;
}

/**
 * 兼容老数据（2.2~2.3）：旧条目把压缩件单独存在 compressed_image 里。
 * 现在服务器只保留压缩后的版本：把压缩件提升为正式 image，原文件待写库后删除。
 *
 * @param string|null $oldToDelete 需要删除的原文件名（由调用方在写库成功后删除）
 * @return array{0:array,1:bool} [处理后的条目, 是否有改动]
 */
function galleryPromoteCompressed(string $classId, array $item, ?string &$oldToDelete = null): array
{
    $oldToDelete = null;
    $compressed = (string)($item['compressed_image'] ?? '');
    if ($compressed === '') return [$item, false];
    if (Database::getUploadedImagePath($classId, $compressed) === null) {
        unset($item['compressed_image']);
        $item['compression_status'] = 'failed';
        if (empty($item['compression_error'])) $item['compression_error'] = '压缩文件已丢失，已回退原视频';
        return [$item, true];
    }
    $old = (string)($item['image'] ?? '');
    $item['image'] = $compressed;
    unset($item['compressed_image']);
    if ($old !== '' && $old !== $compressed) $oldToDelete = $old;
    return [$item, true];
}

/** 删除提升后遗留的原文件与原缩略图（写库成功后调用） */
function galleryCleanupPromotedOld(string $classId, ?string $oldName): void
{
    if ($oldName === null || $oldName === '') return;
    Database::deleteUploadedImage($classId, $oldName);
    Database::deleteVideoThumb($classId, $oldName);
}
