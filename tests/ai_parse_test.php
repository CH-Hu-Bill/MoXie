<?php
/**
 * AI 手写识别文本解析回归（不联网）。
 *
 * 背景（2.4.0）：模型返回的 JSON 经常不严格（代码块围栏、字符串里带未转义换行/引号、
 * 书名号《》等特殊符号），以前兜底解析会把后面内容截断或把 JSON 外壳当正文。
 * 这里直接调用 AIClient 的解析方法，确保各种输出都能完整保留正文。
 *
 * 用法：php tests/ai_parse_test.php
 */
require_once __DIR__ . '/../web/inc/db.php';
require_once __DIR__ . '/../web/inc/api.php';

$rm = new ReflectionMethod('AIClient', 'extractRecognizedText');
$rm->setAccessible(true);
$parse = function (string $raw) use ($rm): string {
    return (string)$rm->invoke(null, $raw);
};

$tail = '完成《济南的冬天》课后题，家长签字';
$cases = [
    '严格 JSON' => json_encode(['text' => "1. 背诵《春》全文\n2. $tail"], JSON_UNESCAPED_UNICODE),
    '代码块围栏' => "```json\n" . json_encode(['text' => "1. 背诵《春》全文\n2. $tail"], JSON_UNESCAPED_UNICODE) . "\n```",
    '字符串内裸换行' => "{\"text\":\"1. 背诵《春》全文\n2. $tail\"}",
    '字符串内未转义双引号' => "{\"text\":\"背诵《春》并回答 \\\"什么是春天\\\"；$tail\"}",
    '截断输出（无结尾引号）' => "{\"text\":\"1. 背诵《春》全文\n2. $tail",
    '裸文本' => "1. 背诵《春》全文\n2. $tail",
];

$fail = 0;
foreach ($cases as $name => $raw) {
    $got = $parse($raw);
    $ok = strpos($got, $tail) !== false && strpos($got, '{"text"') === false;
    echo ($ok ? '  OK  ' : '  FAIL') . " $name → " . str_replace("\n", ' / ', $got) . "\n";
    if (!$ok) $fail++;
}

// 保存链路：sanitizePlainText 不能吃掉书名号或把后面的内容截断
require_once __DIR__ . '/../web/inc/input.php';
$plain = "1. 背诵《春》全文\n2. $tail < 3 页 & 备注";
$san = sanitizePlainText($plain);
if (strpos($san, $tail) === false || strpos($san, '《春》') === false) {
    echo "  FAIL sanitizePlainText 截断内容 → $san\n";
    $fail++;
} else {
    echo "  OK   sanitizePlainText 保留书名号与后续内容\n";
}

// 2.6.2：正文后附带 message 字段时，text 不能被贪婪截到 message
$withMsg = $parse('{"text":"正文内容\\n第二行","message":"图片略模糊，已尽量识别"}');
if ($withMsg === "正文内容\n第二行") {
    echo "  OK  带 message 字段时 text 正确截断\n";
} else {
    echo "  FAIL 带 message 字段时 text 解析错误 → $withMsg\n";
    $fail++;
}
$msgVal = AIClient::extractJsonMessage('{"text":"正文","message":"图片略模糊"}', null);
if ($msgVal === '图片略模糊') {
    echo "  OK  提取 message 字段\n";
} else {
    echo "  FAIL 提取 message 字段失败 → $msgVal\n";
    $fail++;
}
$msgLoose = AIClient::extractJsonMessage("{\"text\":\"正文\"\n\"message\":\"缺少逗号也应可读\"", null);
if ($msgLoose === '缺少逗号也应可读') {
    echo "  OK  宽松提取 message 字段\n";
} else {
    echo "  FAIL 宽松提取 message 字段失败 → $msgLoose\n";
    $fail++;
}

// 2.6.2：宽松 JSON 解析（代码块 + 前后说明 + 尾逗号 + 字符串内裸换行）
$messy = "好的，结果如下：\n```json\n{\n  \"items\": [{\"word\":\"apple\",\"meaning\":\"苹果\",}],\n  \"message\": \"注意拼写\"\n}\n```\n希望有帮助";
$decoded = AIClient::decodeJsonLoose($messy);
$okMessy = is_array($decoded) && isset($decoded['items'][0]['word']) && $decoded['items'][0]['word'] === 'apple'
    && ($decoded['message'] ?? '') === '注意拼写';
echo ($okMessy ? '  OK  ' : '  FAIL') . " decodeJsonLoose 宽松解析\n";
if (!$okMessy) $fail++;

$rawNewline = "{\"items\":[{\"word\":\"banana\",\"meaning\":\"香\n蕉\"}]}";
$decoded2 = AIClient::decodeJsonLoose($rawNewline);
$okNewline = is_array($decoded2) && ($decoded2['items'][0]['meaning'] ?? '') === "香\n蕉";
echo ($okNewline ? '  OK  ' : '  FAIL') . " decodeJsonLoose 字符串内裸换行\n";
if (!$okNewline) $fail++;

$quoteComma = $parse('{"text":"他说"好",然后走了"}');
$okQuoteComma = $quoteComma === '他说"好",然后走了';
echo ($okQuoteComma ? '  OK  ' : '  FAIL') . " 正文引号后紧跟逗号不提前截断 → $quoteComma\n";
if (!$okQuoteComma) $fail++;

// 上传限制自适应：默认 php.ini（2M/8M）下分片仍必须小于单文件上限与 post_max_size
require_once __DIR__ . '/../web/inc/upload_limits.php';
$lim = lwUploadLimits();
$upMax = lwIniBytes(ini_get('upload_max_filesize'));
$postMax = lwIniBytes(ini_get('post_max_size'));
$okLim = $lim['chunk'] >= 64 * 1024 && $lim['chunk'] <= 8 * 1024 * 1024
    && ($upMax <= 0 || $lim['chunk'] < $upMax)
    && ($postMax <= 0 || $lim['chunk'] + 128 * 1024 <= $postMax)
    && lwIniBytes('8M') === 8 * 1024 * 1024;
echo ($okLim ? '  OK  ' : '  FAIL') . " 上传限制自适应 chunk={$lim['chunk']} single={$lim['single']}\n";
if (!$okLim) $fail++;

if ($fail > 0) {
    fwrite(STDERR, "✗ AI 文本解析测试失败：$fail 项\n");
    exit(1);
}
echo "✓ AI 文本解析测试通过（" . (count($cases) + 7) . " 项）\n";
