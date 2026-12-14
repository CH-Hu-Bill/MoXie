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

if ($fail > 0) {
    fwrite(STDERR, "✗ AI 文本解析测试失败：$fail 项\n");
    exit(1);
}
echo "✓ AI 文本解析测试通过（" . (count($cases) + 1) . " 项）\n";
