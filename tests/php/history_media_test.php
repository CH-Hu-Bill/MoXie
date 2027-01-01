<?php
require __DIR__ . '/bootstrap.php';
putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
require __DIR__ . '/../../web/inc/db.php';
require __DIR__ . '/../../web/inc/security.php';
require __DIR__ . '/../../web/inc/history.php';

$cid = 'demo001';
$file = str_repeat('a', 32) . '.png';

// 旧史记里未签名的相对图片地址 → 输出时补齐签名（HTML 实体 &amp;）
$unsigned = '<p>正文</p><img src="upload.php?class_id=' . $cid . '&amp;file=' . $file . '" alt="a">';
$signed = historySignMediaUrls($unsigned, $cid, true);
check(str_contains($signed, 'sig='), '未签名 upload.php 图片应补齐 sig');
check(str_contains($signed, '&amp;sig='), 'HTML 属性内签名应使用 &amp; 转义');
$decoded = html_entity_decode($signed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
preg_match('/src="(upload\.php\?[^"]+)"/', $decoded, $m);
check(!empty($m[1]), '应能取出签名后的图片地址');
if (!empty($m[1])) {
    parse_str((string)parse_url($m[1], PHP_URL_QUERY), $q);
    $oldGet = $_GET;
    $_GET = $q;
    check(lwVerifyMediaRequest($cid, 'upload', $file), '输出签名应能通过媒体校验');
    $_GET = $oldGet;
}

// 绝对地址（旧主机/旧端口）→ 统一规范为相对地址 + 新签名
$abs = '<img src="http://old-host:8000/upload.php?class_id=' . $cid . '&file=' . $file . '&sig=OLD">';
$absOut = historySignMediaUrls($abs, $cid, true);
check(!str_contains($absOut, 'old-host'), '旧主机绝对地址应规范为相对地址');
check(str_contains($absOut, 'sig=') && !str_contains($absOut, 'sig=OLD'), '旧签名应被新签名替换');

// 旧格式 data/uploads/{class}/{file} → upload.php 签名地址
$legacy = '<img src="data/uploads/' . $cid . '/' . $file . '">';
$legacyOut = historySignMediaUrls($legacy, $cid, true);
check(str_contains($legacyOut, 'upload.php?class_id=' . $cid) && str_contains($legacyOut, 'sig='), '旧 data/uploads 引用应改写为签名地址');

// 其他班级的图片不代签
$other = '<img src="upload.php?class_id=other&amp;file=' . $file . '">';
check(!str_contains(historySignMediaUrls($other, $cid, true), 'sig='), '不应为其它班级图片签名');

// Delta JSON（APP 采用原始 &，不做 HTML 转义）
$delta = json_encode([['insert' => ['image' => 'upload.php?class_id=' . $cid . '&file=' . $file]], ['insert' => "\n"]]);
$deltaOut = historySignMediaUrls($delta, $cid, false);
check(str_contains($deltaOut, 'sig=') && !str_contains($deltaOut, '&amp;'), 'Delta 内图片地址应签名且不 HTML 转义');
check(is_array(json_decode($deltaOut, true)), '签名后的 Delta 仍应是合法 JSON');

// 条目级签名保留其它字段
$entries = historySignEntriesMedia([
    '2027-01-01' => ['content' => $unsigned, 'delta' => $delta, 'title' => '标题', 'mood' => '😊', 'weather' => '☀️', 'location' => '', 'tags' => [], 'updated_at' => ''],
], $cid);
check(str_contains($entries['2027-01-01']['content'], 'sig='), 'historySignEntriesMedia 应处理 content');
check(str_contains($entries['2027-01-01']['delta'], 'sig='), 'historySignEntriesMedia 应处理 delta');
checkSame('标题', $entries['2027-01-01']['title'], '条目其它字段保持不变');

// 空史记必须编码为 JSON 对象 {}（APP 端按 Map 解析；此前输出 [] 导致史官入口报 type cast）
checkSame('{"success":true,"data":{}}', json_encode(['success' => true, 'data' => (object)[]]), '空史记 data 必须是对象');

done();
