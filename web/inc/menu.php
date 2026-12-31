<?php
/**
 * 2.6.0 饿了么（菜单日程）数据层与纯函数。
 * 数据文件：data/classes/{classId}/menu.json
 * 结构：[{id,date,time,meal,dishes[],updated_at}, ...]
 * 允许缺时间（time=''）或餐次（meal=''），由用户在日程表里补充；
 * 大屏只展示带时间且日期时间 >= 当前时间中最近的一条。
 */

require_once __DIR__ . '/db.php';

function menuStrictDate($value): bool
{
    if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value)) return false;
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

function menuNormalizeTime($value): string
{
    $value = trim((string)$value);
    if ($value === '') return '';
    if (!preg_match('/\A(\d{1,2}):(\d{2})(?::\d{2})?\z/', $value, $m)) return '';
    $h = (int)$m[1]; $i = (int)$m[2];
    if ($h < 0 || $h > 23 || $i < 0 || $i > 59) return '';
    return str_pad((string)$h, 2, '0', STR_PAD_LEFT) . ':' . str_pad((string)$i, 2, '0', STR_PAD_LEFT);
}

function menuSplitDishes($value): array
{
    if (is_array($value)) $parts = $value;
    else $parts = preg_split('/\r\n|\r|\n|\|/u', (string)$value) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $p = sanitizePlainText((string)$p);
        $p = trim(preg_replace('/\s+/u', ' ', $p));
        if ($p === '') continue;
        if (mb_strlen($p) > 100) $p = mb_substr($p, 0, 100);
        if (!in_array($p, $out, true)) $out[] = $p;
        if (count($out) >= 100) break;
    }
    return $out;
}

/**
 * 校验并规范化一条菜单；日期缺失/非法时抛 InvalidArgumentException。
 */
function menuNormalizeItem(array $input): array
{
    $date = trim((string)($input['date'] ?? ''));
    if (!menuStrictDate($date)) throw new InvalidArgumentException('日期格式应为 YYYY-MM-DD');
    $rawTime = trim((string)($input['time'] ?? ''));
    // 缺失或无法解析的时间（如 AI 识别出“中午”）留空，交给用户在日程表中补充
    $time = menuNormalizeTime($rawTime);
    $meal = sanitizePlainText((string)($input['meal'] ?? ''));
    if (mb_strlen($meal) > 20) $meal = mb_substr($meal, 0, 20);
    $dishes = menuSplitDishes($input['dishes'] ?? []);
    if (!$dishes) throw new InvalidArgumentException('至少要填写一个菜名');
    return [
        'date' => $date,
        'time' => $time,
        'meal' => $meal,
        'dishes' => $dishes,
    ];
}

function menuSortItems(array &$items): void
{
    usort($items, function ($a, $b) {
        $da = (string)($a['date'] ?? '') . ' ' . (($a['time'] ?? '') !== '' ? (string)$a['time'] : '99:99');
        $db = (string)($b['date'] ?? '') . ' ' . (($b['time'] ?? '') !== '' ? (string)$b['time'] : '99:99');
        if ($da === $db) return strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? ''));
        return strcmp($da, $db);
    });
}

function menuList($classId): array
{
    try {
        $raw = Database::getClassData($classId, 'menu');
    } catch (Throwable $e) {
        return [];
    }
    if (!is_array($raw)) return [];
    $items = [];
    foreach ($raw as $it) {
        if (!is_array($it) || !menuStrictDate($it['date'] ?? '')) continue;
        $item = [
            'id' => (string)($it['id'] ?? ''),
            'date' => (string)$it['date'],
            'time' => menuNormalizeTime($it['time'] ?? ''),
            'meal' => sanitizePlainText((string)($it['meal'] ?? '')),
            'dishes' => menuSplitDishes($it['dishes'] ?? []),
            'updated_at' => (string)($it['updated_at'] ?? ''),
        ];
        if ($item['id'] === '' || !$item['dishes']) continue;
        $items[] = $item;
    }
    menuSortItems($items);
    return $items;
}

function menuSaveItem($classId, array $normalized, string $editId = ''): array
{
    $saved = null;
    Database::updateClassData($classId, 'menu', function ($latest) use ($normalized, $editId, &$saved) {
        if (!is_array($latest)) $latest = [];
        $now = date('Y-m-d H:i:s');
        if ($editId !== '') {
            foreach ($latest as $i => $it) {
                if (!is_array($it) || (string)($it['id'] ?? '') !== $editId) continue;
                $latest[$i] = array_merge($it, $normalized, ['updated_at' => $now]);
                $saved = $latest[$i];
                return $latest;
            }
        }
        $item = array_merge($normalized, [
            'id' => bin2hex(random_bytes(12)),
            'updated_at' => $now,
        ]);
        $latest[] = $item;
        $saved = $item;
        return $latest;
    });
    if (!is_array($saved)) throw new RuntimeException('保存失败，请重试');
    return $saved;
}

function menuDeleteItem($classId, string $id): bool
{
    $found = false;
    Database::updateClassData($classId, 'menu', function ($latest) use ($id, &$found) {
        if (!is_array($latest)) return null;
        $out = [];
        foreach ($latest as $it) {
            if (is_array($it) && (string)($it['id'] ?? '') === $id) { $found = true; continue; }
            $out[] = $it;
        }
        return $found ? $out : null;
    });
    return $found;
}

/** 离当前时间最近的一条未来菜单（时间缺失的不参与大屏展示） */
function menuNearestUpcoming(array $items, ?int $nowTs = null): ?array
{
    $nowTs = $nowTs ?? time();
    $best = null; $bestTs = null;
    foreach ($items as $it) {
        $time = (string)($it['time'] ?? '');
        $date = (string)($it['date'] ?? '');
        if (!menuStrictDate($date) || $time === '') continue;
        $ts = strtotime($date . ' ' . $time . ':00');
        if ($ts === false || $ts < $nowTs) continue;
        if ($bestTs === null || $ts < $bestTs || ($ts === $bestTs && strcmp((string)$it['id'], (string)$best['id']) < 0)) {
            $best = $it; $bestTs = $ts;
        }
    }
    return $best;
}

function menuWeekdayCn(string $date): string
{
    $ts = strtotime($date);
    if ($ts === false) return '';
    return ['日', '一', '二', '三', '四', '五', '六'][(int)date('w', $ts)];
}

/**
 * 解析 CSV：表头需包含 日期/date、时间/time、餐次/meal、菜品/dishes（可缺省列）。
 * 返回 [items, errors]。日期/时间缺失或非法时尽量保留行让用户编辑？——CSV 中非法日期行跳过并报告。
 */
function menuParseCsv(string $content): array
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $fp = fopen('php://temp', 'r+');
    if (!$fp) return [[], ['无法读取 CSV']];
    fwrite($fp, $content);
    rewind($fp);
    $header = fgetcsv($fp);
    if (!is_array($header)) { fclose($fp); return [[], ['CSV 内容为空']]; }
    $map = [];
    foreach ($header as $idx => $col) {
        $c = strtolower(trim((string)$col));
        if ($c === '日期' || $c === 'date') $map['date'] = $idx;
        elseif ($c === '时间' || $c === 'time' || $c === '开饭时间') $map['time'] = $idx;
        elseif ($c === '餐次' || $c === 'meal' || $c === '标签') $map['meal'] = $idx;
        elseif ($c === '菜品' || $c === '菜名' || $c === 'dishes' || $c === 'dish') $map['dishes'] = $idx;
    }
    // 第一行不是表头：按 日期,时间,餐次,菜品 处理
    $hasHeader = isset($map['date']) || isset($map['dishes']);
    if (!$hasHeader) {
        $map = ['date' => 0, 'time' => 1, 'meal' => 2, 'dishes' => 3];
        rewind($fp);
        $header = null;
    }
    $items = []; $errors = []; $rowNo = 1;
    while (($row = fgetcsv($fp)) !== false) {
        $rowNo++;
        if ($row === [null] || (count($row) === 1 && trim((string)$row[0]) === '')) continue;
        $get = function ($key) use ($row, $map) {
            if (!isset($map[$key])) return '';
            return (string)($row[$map[$key]] ?? '');
        };
        $in = [
            'date' => trim($get('date')),
            'time' => trim($get('time')),
            'meal' => trim($get('meal')),
            'dishes' => $get('dishes'),
        ];
        try {
            $items[] = menuNormalizeItem($in);
        } catch (Throwable $e) {
            $errors[] = '第 ' . $rowNo . ' 行：' . $e->getMessage();
        }
    }
    fclose($fp);
    return [$items, $errors];
}

function menuCsvCell($value): string
{
    $value = (string)$value;
    if ($value !== '' && preg_match('/^[=+\-@]/', $value)) $value = "'" . $value;
    return $value;
}

function menuCsvLine(array $cells): string
{
    $fp = fopen('php://temp', 'r+');
    fputcsv($fp, $cells, ',', '"', '\\');
    rewind($fp);
    $line = stream_get_contents($fp);
    fclose($fp);
    return (string)$line;
}
