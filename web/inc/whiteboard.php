<?php
/**
 * ============================================================
 * 讲题白板（jiangti-whiteboard-v2 接入）
 * ============================================================
 * 存储（按班级隔离，随班级删除自动清理）：
 *   data/classes/{classId}/whiteboard.json      卡片 + 板书（单文件紧凑 JSON）
 *   data/classes/{classId}/whiteboard_uploads/  题目图片 / 配图（独立文件）
 *
 * 媒体地址通过 whiteboard_image.php + HMAC 签名访问；
 * 手势配置存 settings.json 的 whiteboard_gestures_{classId}。
 * ============================================================
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';

if (!function_exists('whiteboardGestureActions')) {
    function whiteboardGestureActions(): array
    {
        return ['wheel', 'eraser', 'undo', 'redo', 'clear', 'fit', 'draft', 'figure', 'none'];
    }

    function whiteboardDefaultGestures(): array
    {
        return [
            'hands' => ['3' => 'wheel', '4' => 'eraser', '5' => 'none'],
            'spread' => 0.5,
            'longPress' => true,
            'longPressMs' => 800,
        ];
    }

    /** 规整手势配置（非法值回退默认，绝不接受任意内容） */
    function whiteboardNormalizeGestures($raw): array
    {
        $out = whiteboardDefaultGestures();
        if (!is_array($raw)) return $out;
        $valid = whiteboardGestureActions();
        if (isset($raw['hands']) && is_array($raw['hands'])) {
            foreach (['3', '4', '5'] as $k) {
                $v = isset($raw['hands'][$k]) && is_string($raw['hands'][$k]) ? $raw['hands'][$k] : '';
                if (in_array($v, $valid, true)) $out['hands'][$k] = $v;
            }
        }
        if (isset($raw['spread']) && is_numeric($raw['spread'])) {
            $s = (float)$raw['spread'];
            if (in_array($s, [0.35, 0.5, 0.7], true)) $out['spread'] = $s;
        }
        if (array_key_exists('longPress', $raw)) {
            $out['longPress'] = (bool)$raw['longPress'];
        }
        if (isset($raw['longPressMs']) && is_numeric($raw['longPressMs'])) {
            $ms = (int)$raw['longPressMs'];
            if (in_array($ms, [500, 800, 1200], true)) $out['longPressMs'] = $ms;
        }
        return $out;
    }

    function whiteboardGetGestures(string $classId): array
    {
        try {
            $settings = Database::getSettings();
            $raw = $settings['whiteboard_gestures_' . $classId] ?? null;
            return whiteboardNormalizeGestures(is_array($raw) ? $raw : []);
        } catch (Throwable $e) {
            return whiteboardDefaultGestures();
        }
    }

    function whiteboardUploadDir(string $classId): string
    {
        return Database::getClassDir($classId) . '/whiteboard_uploads';
    }

    function whiteboardValidFile(string $file): bool
    {
        return (bool)preg_match('/\A[a-f0-9]{32}\.(jpg|jpeg|png|webp)\z/D', $file);
    }

    function whiteboardValidCardId(string $id): bool
    {
        return (bool)preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $id);
    }

    /** 带班级身份签名的白板图片地址 */
    function whiteboardImageUrl(string $classId, string $file): string
    {
        if ($file === '' || !whiteboardValidFile($file)) return '';
        return 'whiteboard_image.php?class_id=' . rawurlencode($classId)
            . '&file=' . rawurlencode($file)
            . '&' . lwMediaSigQuery($classId, 'whiteboard', $file);
    }

    function whiteboardNormalizeStore($raw): array
    {
        if (!is_array($raw) || !isset($raw['cards']) || !is_array($raw['cards'])) {
            return ['cards' => []];
        }
        $cards = [];
        foreach ($raw['cards'] as $c) {
            if (is_array($c)) $cards[] = $c;
        }
        return ['cards' => $cards];
    }

    function whiteboardReadStore(string $classId): array
    {
        try {
            $path = Database::getFilePath(Database::classDataFile($classId, 'whiteboard'));
        } catch (Throwable $e) {
            return ['cards' => []];
        }
        if (!is_file($path)) return ['cards' => []];
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') return ['cards' => []];
        return whiteboardNormalizeStore(json_decode($raw, true));
    }

    /** 紧凑 JSON 原子写入（避免 Database::write 的 JSON_PRETTY_PRINT 把大量笔迹撑大） */
    function whiteboardWriteStoreRaw(string $classId, array $store): bool
    {
        try {
            $path = Database::getFilePath(Database::classDataFile($classId, 'whiteboard'));
        } catch (Throwable $e) {
            return false;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
        $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) return false;
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
        return true;
    }

    /** 文件锁内读改写；回调返回 null 表示不写入 */
    function whiteboardUpdateStore(string $classId, callable $callback): array
    {
        try {
            $path = Database::getFilePath(Database::classDataFile($classId, 'whiteboard'));
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '班级参数无效'];
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => '数据目录不可写'];
        }
        $lock = @fopen($path . '.lock', 'c');
        $locked = false;
        if ($lock !== false) $locked = @flock($lock, LOCK_EX);
        try {
            $store = ['cards' => []];
            if (is_file($path)) {
                $raw = @file_get_contents($path);
                if ($raw !== false && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    $store = whiteboardNormalizeStore($decoded);
                }
            }
            $updated = $callback($store);
            if ($updated === null) return ['ok' => false, 'error' => '操作未完成'];
            if (!is_array($updated)) return ['ok' => false, 'error' => '保存失败'];
            if (!whiteboardWriteStoreRaw($classId, $updated)) {
                return ['ok' => false, 'error' => '写入失败，请检查数据目录权限'];
            }
            return ['ok' => true, 'store' => $updated];
        } finally {
            if ($lock !== false) {
                if ($locked) @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /** 卡片是否存在草稿或配图笔迹（列表/搜索只给布尔标记，不下发正文） */
    function whiteboardCardHasFigureInk(array $card): bool
    {
        return !empty($card['figureBoard']['els']);
    }

    function whiteboardCardHasDraftInk(array $card): bool
    {
        if (empty($card['drafts']) || !is_array($card['drafts'])) return false;
        foreach ($card['drafts'] as $d) {
            if (is_array($d) && !empty($d['board']['els'])) return true;
        }
        return false;
    }

    /** 对外输出卡片：图片字段映射为签名 URL，列表不返回笔迹主体 */
    function whiteboardCardOut(string $classId, array $card, bool $withBody = true): array
    {
        $out = $card;
        $img = (string)($card['image'] ?? '');
        $fig = (string)($card['figure'] ?? '');
        $out['image'] = ($img !== '' && whiteboardValidFile($img)) ? whiteboardImageUrl($classId, $img) : null;
        $out['figure'] = ($fig !== '' && whiteboardValidFile($fig)) ? whiteboardImageUrl($classId, $fig) : null;
        if (!$withBody) {
            unset($out['board'], $out['anno'], $out['figureBoard'], $out['drafts']);
            $out['hasInk'] = !empty($card['board']['els']);
            $out['hasAnno'] = !empty($card['anno']['els']);
            $out['hasFigureInk'] = whiteboardCardHasFigureInk($card);
            $out['hasDrafts'] = whiteboardCardHasDraftInk($card);
        }
        return $out;
    }

    /** 从 data URL 解码并保存白板图片（保持原分辨率，不二次压缩） */
    function whiteboardSaveDataUrl(string $classId, string $dataUrl): array
    {
        if (!preg_match('#^data:image/(png|jpe?g|webp);base64,(.+)$#is', $dataUrl, $m)) {
            throw new RuntimeException('图片格式不支持（仅支持 JPG / PNG / WebP）');
        }
        $bin = base64_decode($m[2], true);
        if ($bin === false || strlen($bin) < 32) throw new RuntimeException('图片内容无效');
        if (strlen($bin) > 14 * 1024 * 1024) throw new RuntimeException('图片过大（单张最多 14MB）');
        $info = @getimagesizefromstring($bin);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            throw new RuntimeException('无法识别图片内容');
        }
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!isset($types[(int)$info[2]])) throw new RuntimeException('图片格式不支持（仅支持 JPG / PNG / WebP）');
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < 1 || $h < 1 || $w > 20000 || $h > 20000) throw new RuntimeException('图片尺寸过大');
        $ext = $types[(int)$info[2]];
        $dir = whiteboardUploadDir($classId);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('图片目录不可用');
        }
        $file = bin2hex(random_bytes(16)) . '.' . $ext;
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        if (@file_put_contents($path, $bin) === false) {
            @unlink($path);
            throw new RuntimeException('图片保存失败');
        }
        @chmod($path, 0640);
        if (!is_file($path) || @filesize($path) === 0) {
            @unlink($path);
            throw new RuntimeException('图片落盘校验失败');
        }
        return ['file' => $file, 'width' => $w, 'height' => $h];
    }

    function whiteboardUnlinkUpload(string $classId, string $file): void
    {
        if ($file === '' || !whiteboardValidFile($file)) return;
        $path = whiteboardUploadDir($classId) . DIRECTORY_SEPARATOR . $file;
        if (is_file($path)) @unlink($path);
    }

    /** 保存卡片（新增 / 更新），返回 ['ok'=>bool, 'card'=>..., 'error'=>...] */
    function whiteboardSaveCard(string $classId, array $in): array
    {
        $idIn = isset($in['id']) && is_scalar($in['id']) ? trim((string)$in['id']) : '';
        if ($idIn !== '' && !whiteboardValidCardId($idIn)) {
            return ['ok' => false, 'error' => '卡片 ID 无效'];
        }

        $strFields = [];
        $limits = ['title' => 500, 'text' => 100000, 'firstLine' => 2000];
        foreach ($limits as $k => $max) {
            if (!array_key_exists($k, $in)) continue;
            $v = is_string($in[$k]) ? $in[$k] : '';
            if (mb_strlen($v, 'UTF-8') > $max) {
                return ['ok' => false, 'error' => ($k === 'title' ? '标题' : ($k === 'firstLine' ? '首行摘要' : '题目内容')) . '过长'];
            }
            $strFields[$k] = $v;
        }

        $board = null;
        $anno = null;
        if (array_key_exists('board', $in) && is_array($in['board'])) {
            if (strlen((string)json_encode($in['board'])) > 16 * 1024 * 1024) {
                return ['ok' => false, 'error' => '板书内容过大，请先导出后再清空重画'];
            }
            $board = $in['board'];
        }
        if (array_key_exists('anno', $in) && is_array($in['anno'])) {
            if (strlen((string)json_encode($in['anno'])) > 16 * 1024 * 1024) {
                return ['ok' => false, 'error' => '批注内容过大'];
            }
            $anno = $in['anno'];
        }

        /* 配图上的笔迹（独立于题目配图文件，随卡片保存） */
        $figureBoard = null;
        $figureBoardPresent = false;
        if (array_key_exists('figureBoard', $in)) {
            $figureBoardPresent = true;
            if (is_array($in['figureBoard'])) {
                $fbJson = json_encode($in['figureBoard'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($fbJson === false) return ['ok' => false, 'error' => '配图笔迹格式无效'];
                if (strlen($fbJson) > 16 * 1024 * 1024) return ['ok' => false, 'error' => '配图笔迹内容过大'];
                $figureBoard = $in['figureBoard'];
            } elseif ($in['figureBoard'] !== null) {
                return ['ok' => false, 'error' => '配图笔迹格式无效'];
            }
        }

        /* 草稿浮窗：仅保留白板需要的字段并限制数量/体积 */
        $drafts = null;
        $draftsPresent = false;
        if (array_key_exists('drafts', $in)) {
            $draftsPresent = true;
            if (is_array($in['drafts'])) {
                if (count($in['drafts']) > 64) return ['ok' => false, 'error' => '草稿数量过多（最多 64 个）'];
                $cleanDrafts = [];
                $usedSeq = [];
                foreach ($in['drafts'] as $d) {
                    if (!is_array($d)) continue;
                    $seq = isset($d['seq']) && is_numeric($d['seq']) ? max(1, min(9999, (int)$d['seq'])) : (count($cleanDrafts) + 1);
                    while (isset($usedSeq[$seq])) $seq++;
                    $usedSeq[$seq] = true;
                    $cleanDrafts[] = [
                        'seq' => $seq,
                        'board' => (isset($d['board']) && is_array($d['board'])) ? $d['board'] : null,
                        'x' => isset($d['x']) && is_numeric($d['x']) ? round(max(-20000, min(20000, (float)$d['x'])), 1) : 0,
                        'y' => isset($d['y']) && is_numeric($d['y']) ? round(max(-20000, min(20000, (float)$d['y'])), 1) : 0,
                        'w' => isset($d['w']) && is_numeric($d['w']) ? round(max(160, min(8000, (float)$d['w'])), 1) : 600,
                        'h' => isset($d['h']) && is_numeric($d['h']) ? round(max(120, min(8000, (float)$d['h'])), 1) : 420,
                        'collapsed' => !empty($d['collapsed']),
                        'pillX' => isset($d['pillX']) && is_numeric($d['pillX']) ? round(max(-20000, min(20000, (float)$d['pillX'])), 1) : null,
                        'pillY' => isset($d['pillY']) && is_numeric($d['pillY']) ? round(max(-20000, min(20000, (float)$d['pillY'])), 1) : null,
                    ];
                }
                $drJson = json_encode($cleanDrafts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($drJson === false) return ['ok' => false, 'error' => '草稿内容格式无效'];
                if (strlen($drJson) > 16 * 1024 * 1024) return ['ok' => false, 'error' => '草稿内容过大'];
                $drafts = $cleanDrafts;
            } elseif ($in['drafts'] === null) {
                $drafts = [];
            } else {
                return ['ok' => false, 'error' => '草稿内容格式无效'];
            }
        }

        /* 先落盘新图片（在锁外做解码/写文件，避免长时间占锁） */
        $newImage = null;
        $newFigure = null;
        $removeImage = false;
        $removeFigure = false;
        try {
            if (array_key_exists('imageData', $in)) {
                $v = $in['imageData'];
                if ($v === null || $v === '') $removeImage = true;
                elseif (is_string($v) && str_starts_with($v, 'data:image/')) $newImage = whiteboardSaveDataUrl($classId, $v);
            }
            if (array_key_exists('figureData', $in)) {
                $v = $in['figureData'];
                if ($v === null || $v === '') $removeFigure = true;
                elseif (is_string($v) && str_starts_with($v, 'data:image/')) $newFigure = whiteboardSaveDataUrl($classId, $v);
            }
        } catch (RuntimeException $e) {
            if ($newImage !== null) whiteboardUnlinkUpload($classId, $newImage['file']);
            if ($newFigure !== null) whiteboardUnlinkUpload($classId, $newFigure['file']);
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $err = '';
        $savedCard = null;
        $toUnlink = [];
        $res = whiteboardUpdateStore($classId, function ($store) use (
            $classId, $in, $idIn, $strFields, $board, $anno, $figureBoard, $figureBoardPresent,
            $drafts, $draftsPresent, $newImage, $newFigure,
            $removeImage, $removeFigure, &$err, &$savedCard, &$toUnlink
        ) {
            $idx = -1;
            if ($idIn !== '') {
                foreach ($store['cards'] as $i => $c) {
                    if (is_array($c) && (string)($c['id'] ?? '') === $idIn) { $idx = $i; break; }
                }
                if ($idx < 0) { $err = '这道题已经不存在了'; return null; }
            }
            $now = time();
            if ($idx >= 0) {
                $card = $store['cards'][$idx];
            } else {
                $card = [
                    'id' => 'c_' . date('ymd') . '_' . bin2hex(random_bytes(4)),
                    'createdAt' => $now,
                    'image' => null,
                    'figure' => null,
                ];
            }
            foreach ($strFields as $k => $v) $card[$k] = $v;
            if (!isset($card['title'])) $card['title'] = '';
            if (!isset($card['text'])) $card['text'] = '';
            if (!isset($card['firstLine'])) $card['firstLine'] = '';
            if ($idx < 0 && trim((string)$card['text']) === '' && trim((string)$card['title']) === '') {
                $err = '题目内容不能为空';
                return null;
            }

            if ($newImage !== null) {
                $old = (string)($card['image'] ?? '');
                if ($old !== '' && $old !== $newImage['file']) $toUnlink[] = $old;
                $card['image'] = $newImage['file'];
                $card['imageW'] = (int)$newImage['width'];
                $card['imageH'] = (int)$newImage['height'];
            } elseif ($removeImage) {
                $old = (string)($card['image'] ?? '');
                if ($old !== '') $toUnlink[] = $old;
                $card['image'] = null;
                $card['imageW'] = 0;
                $card['imageH'] = 0;
            }
            if ($newFigure !== null) {
                $old = (string)($card['figure'] ?? '');
                if ($old !== '' && $old !== $newFigure['file']) $toUnlink[] = $old;
                $card['figure'] = $newFigure['file'];
                $card['figureW'] = isset($in['figureW']) && is_numeric($in['figureW']) ? max(0, min(20000, (int)$in['figureW'])) : (int)$newFigure['width'];
                $card['figureH'] = isset($in['figureH']) && is_numeric($in['figureH']) ? max(0, min(20000, (int)$in['figureH'])) : (int)$newFigure['height'];
            } elseif ($removeFigure) {
                $old = (string)($card['figure'] ?? '');
                if ($old !== '') $toUnlink[] = $old;
                $card['figure'] = null;
                $card['figureW'] = 0;
                $card['figureH'] = 0;
            }
            if ($board !== null) $card['board'] = $board;
            if ($anno !== null) $card['anno'] = $anno;
            if ($figureBoardPresent) $card['figureBoard'] = $figureBoard;
            elseif ($newFigure !== null || $removeFigure) $card['figureBoard'] = null;
            if (empty($card['figure'])) $card['figureBoard'] = null;
            if ($draftsPresent) $card['drafts'] = $drafts;
            $card['updatedAt'] = $now;

            if ($idx >= 0) $store['cards'][$idx] = $card;
            else $store['cards'][] = $card;
            $savedCard = $card;
            return $store;
        });

        if (!$res['ok'] || !is_array($savedCard)) {
            if ($newImage !== null) whiteboardUnlinkUpload($classId, $newImage['file']);
            if ($newFigure !== null) whiteboardUnlinkUpload($classId, $newFigure['file']);
            return ['ok' => false, 'error' => $err !== '' ? $err : (string)($res['error'] ?? '保存失败')];
        }
        foreach (array_unique($toUnlink) as $oldFile) {
            whiteboardUnlinkUpload($classId, $oldFile);
        }
        return ['ok' => true, 'card' => whiteboardCardOut($classId, $savedCard, true)];
    }

    /** 删除卡片及其图片 */
    function whiteboardDeleteCard(string $classId, string $id): array
    {
        if (!whiteboardValidCardId($id)) return ['ok' => false, 'error' => '卡片 ID 无效'];
        $found = false;
        $removed = [];
        $res = whiteboardUpdateStore($classId, function ($store) use ($id, &$found, &$removed) {
            foreach ($store['cards'] as $i => $c) {
                if (!is_array($c) || (string)($c['id'] ?? '') !== $id) continue;
                $found = true;
                $removed[] = (string)($c['image'] ?? '');
                $removed[] = (string)($c['figure'] ?? '');
                array_splice($store['cards'], $i, 1);
                return $store;
            }
            return null;
        });
        if (!$found) return ['ok' => false, 'error' => '这道题已经不存在了'];
        if (!$res['ok']) return ['ok' => false, 'error' => (string)($res['error'] ?? '删除失败')];
        foreach (array_unique($removed) as $f) whiteboardUnlinkUpload($classId, $f);
        return ['ok' => true];
    }

    /** 把题干转成纯文本短摘要（用于全局搜索结果） */
    function whiteboardPlainSnippet(string $text, int $max = 80): string
    {
        $s = preg_replace('/\$\$([\s\S]+?)\$\$|\$([^$\n]+?)\$/u', '$1$2', $text);
        $s = preg_replace('/\\\\[a-zA-Z]+/u', '', (string)$s);
        $s = str_replace(['{', '}'], '', $s);
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if ($max > 0 && mb_strlen($s, 'UTF-8') > $max) {
            $s = mb_substr($s, 0, $max, 'UTF-8') . '…';
        }
        return $s;
    }

    /** 主页全局搜索：匹配标题 / AI 转化后的题干 / 首行摘要 */
    function whiteboardSearch(string $classId, string $query, int $limit = 20): array
    {
        $q = trim($query);
        if ($q === '') return ['items' => [], 'total' => 0, 'has_more' => false];
        $store = whiteboardReadStore($classId);
        $hits = [];
        foreach ($store['cards'] as $c) {
            $title = (string)($c['title'] ?? '');
            $text = (string)($c['text'] ?? '');
            $first = (string)($c['firstLine'] ?? '');
            if (mb_stripos($title, $q) === false
                && mb_stripos($text, $q) === false
                && mb_stripos($first, $q) === false) continue;
            $img = (string)($c['image'] ?? '');
            if ($img === '' || !whiteboardValidFile($img)) {
                $img = (string)($c['figure'] ?? '');
                if ($img === '' || !whiteboardValidFile($img)) $img = '';
            }
            $snippetSrc = $first !== '' ? $first : whiteboardPlainSnippet($text, 120);
            $ts = (int)($c['updatedAt'] ?? 0);
            $hits[] = [
                'id' => (string)($c['id'] ?? ''),
                'title' => $title !== '' ? $title : whiteboardPlainSnippet($text, 24),
                'snippet' => $snippetSrc,
                'image_url' => $img !== '' ? whiteboardImageUrl($classId, $img) : '',
                'has_ink' => !empty($c['board']['els']) || !empty($c['anno']['els'])
                    || whiteboardCardHasFigureInk($c) || whiteboardCardHasDraftInk($c),
                'updated_ts' => $ts,
                'updated_at' => $ts > 0 ? date('Y-m-d H:i', $ts) : '',
            ];
        }
        usort($hits, function ($a, $b) { return ($b['updated_ts'] ?? 0) <=> ($a['updated_ts'] ?? 0); });
        $total = count($hits);
        $items = array_slice($hits, 0, max(1, $limit));
        foreach ($items as &$it) unset($it['updated_ts']);
        unset($it);
        return ['items' => $items, 'total' => $total, 'has_more' => $total > $limit];
    }
}
