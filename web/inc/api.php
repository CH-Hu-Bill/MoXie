<?php
/**
 * ============================================================
 * AI 调用封装（按班级配置）
 * ============================================================
 *
 * 支持两种端点协议：
 *   - openai    : OpenAI 兼容 /chat/completions（Bearer 鉴权）
 *   - anthropic : Anthropic /v1/messages（x-api-key 鉴权）
 *
 * 配置存储：data/settings.json 的 ai_{classId} = [
 *   'provider' => 'openai' | 'anthropic',
 *   'endpoint' => 'https://...',   // 允许只填域名，自动补全路径
 *   'api_key'  => '...',
 *   'model'    => '...',
 * ]
 *
 * 使用方式:
 *   require_once 'inc/api.php';
 *   $r = AIClient::call($classId, $messages, $maxTokens, $timeout);
 *   // 未配置时返回 ['success'=>false, 'error'=>'AI 服务不可用...']
 *
 * 返回值:
 *   成功 → ['success' => true, 'content' => '...']
 *   失败 → ['success' => false, 'error' => '...']
 * ============================================================
 */

require_once __DIR__ . '/db.php';

class AIClient
{
    /** 读取并校验某班级的 AI 配置，缺失/不完整返回 null */
    public static function getConfig($classId)
    {
        if (!$classId) return null;
        $settings = Database::getSettings();
        $cfg = $settings['ai_' . $classId] ?? null;
        if (!is_array($cfg)) return null;

        $provider = (string)($cfg['provider'] ?? '');
        if (!in_array($provider, ['openai', 'anthropic'], true)) return null;

        $endpoint = self::normalizeEndpoint($provider, trim((string)($cfg['endpoint'] ?? '')));
        $apiKey   = trim((string)($cfg['api_key'] ?? ''));
        $model    = trim((string)($cfg['model'] ?? ''));
        if ($endpoint === '' || $apiKey === '' || $model === '') return null;

        return ['provider' => $provider, 'endpoint' => $endpoint, 'api_key' => $apiKey, 'model' => $model];
    }

    /** 该班级是否已配置可用 AI */
    public static function isConfigured($classId)
    {
        return self::getConfig($classId) !== null;
    }

    /** 统一返回"未配置"错误 */
    public static function unavailableError()
    {
        return ['success' => false, 'error' => 'AI 服务不可用：请先在「设置 → AI 设置」中配置接口地址、密钥与模型'];
    }

    /** 按班级调用 */
    public static function call($classId, $messages, $maxTokens = 4096, $timeout = 60)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) return self::unavailableError();
        return self::callConfig($cfg, $messages, $maxTokens, $timeout);
    }

    /** 用给定配置调用（供测试未保存的配置） */
    public static function callConfig($cfg, $messages, $maxTokens = 4096, $timeout = 60)
    {
        if ($cfg['provider'] === 'anthropic') {
            return self::callAnthropic($cfg, $messages, $maxTokens, $timeout);
        }
        return self::callOpenAI($cfg, $messages, $maxTokens, $timeout);
    }

    /** 测试连接：发送一个极小请求 */
    public static function test($classId)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) return ['success' => false, 'error' => 'AI 配置不完整'];
        return self::testConfig($cfg);
    }

    /** 用给定配置测试连接 */
    public static function testConfig($cfg)
    {
        $r = self::callConfig($cfg, [
            ['role' => 'system', 'content' => 'You are a connection tester.'],
            ['role' => 'user', 'content' => 'Reply with exactly: OK'],
        ], 16, 20);
        if (!$r['success']) return $r;
        return ['success' => true, 'message' => '连接成功'];
    }

    /* ============================================================
     * 视觉（多模态）
     * ============================================================ */

    /**
     * 组装「图片 + 文字」的多模态 content（按协议区分结构）。
     *
     * @param string $provider openai | anthropic
     * @param string $dataUrl  data:image/png;base64,....
     * @param string $prompt   附带文字指令
     * @return array
     */
    public static function visionContent($provider, $dataUrl, $prompt)
    {
        $dataUrl = (string)$dataUrl;
        if ($provider === 'anthropic') {
            $media = 'image/png';
            $b64 = $dataUrl;
            if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.*)$#is', $dataUrl, $m)) {
                $media = strtolower($m[1]);
                $b64 = $m[2];
            }
            return [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $media, 'data' => $b64]],
                ['type' => 'text', 'text' => $prompt],
            ];
        }
        return [
            ['type' => 'text', 'text' => $prompt],
            ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
        ];
    }

    /** 用给定配置发一次视觉请求 */
    public static function callVisionConfig($cfg, $dataUrl, $prompt, $maxTokens = 2048, $timeout = 90)
    {
        $content = self::visionContent($cfg['provider'], $dataUrl, $prompt);
        return self::callConfig($cfg, [
            ['role' => 'system', 'content' => '你是一个严谨的图文识别助手，只按要求输出内容。'],
            ['role' => 'user', 'content' => $content],
        ], $maxTokens, $timeout);
    }

    /**
     * 生成一张带已知字符的测试图（GD），用于探测模型是否支持视觉输入。
     * 不依赖外部文件，避免部署环境缺素材。
     */
    public static function visionProbeImage()
    {
        if (!function_exists('imagecreatetruecolor')) return null;
        $w = 320; $h = 120;
        $im = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefilledrectangle($im, 0, 0, $w, $h, $white);
        // 内置字体即可：内容固定为 ABC123，识别对错一目了然
        imagestring($im, 5, 90, 50, 'ABC123', $black);
        ob_start();
        imagepng($im);
        $bin = ob_get_clean();
        imagedestroy($im);
        if ($bin === false || $bin === '') return null;
        return 'data:image/png;base64,' . base64_encode($bin);
    }

    /**
     * 探测某配置是否支持视觉（多模态）。
     * 判定标准：能读出测试图里的 ABC123（大小写/空格不敏感）。
     *
     * @return array{success:bool,supported:bool,error?:string,raw?:string}
     */
    public static function detectVisionConfig($cfg)
    {
        $img = self::visionProbeImage();
        if ($img === null) {
            return ['success' => false, 'supported' => false, 'error' => '服务器 GD 不可用，无法生成测试图'];
        }
        $r = self::callVisionConfig(
            $cfg,
            $img,
            '图中有 6 个字符（字母与数字）。只输出这 6 个字符，不要任何解释、标点或换行。',
            64,
            45
        );
        if (empty($r['success'])) {
            return ['success' => false, 'supported' => false, 'error' => (string)($r['error'] ?? '视觉请求失败')];
        }
        $raw = (string)$r['content'];
        $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));
        return [
            'success'   => true,
            'supported' => str_contains($norm, 'ABC123'),
            'raw'       => mb_substr($raw, 0, 80),
        ];
    }

    /** 探测某班级已保存的 AI 配置是否支持视觉（不写缓存） */
    public static function detectVision($classId)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) {
            return ['success' => false, 'supported' => false, 'error' => 'AI 配置不完整'];
        }
        return self::detectVisionConfig($cfg);
    }

    /**
     * 读取缓存的视觉能力标记。
     * 结构 settings['ai_vision_{classId}'] = ['supported'=>bool,'model'=>string,'checked_at'=>int]
     * 返回 true / false / null（未检测过）
     */
    public static function visionCapability($classId)
    {
        $settings = Database::getSettings();
        $v = $settings['ai_vision_' . $classId] ?? null;
        if (!is_array($v) || !isset($v['supported'])) return null;
        // 换了模型就视为未检测
        $cfg = self::getConfig($classId);
        if ($cfg !== null && (string)($v['model'] ?? '') !== $cfg['model']) return null;
        return (bool)$v['supported'];
    }

    /** 写入视觉能力缓存 */
    public static function saveVisionCapability($classId, $supported, $model)
    {
        $settings = Database::getSettings();
        $settings['ai_vision_' . $classId] = [
            'supported'  => (bool)$supported,
            'model'      => (string)$model,
            'checked_at' => time(),
        ];
        Database::saveSettings($settings);
    }

    /**
     * 手写板图片 → 文本。
     * 提示词要求只返回 JSON，便于前端稳定解析；同时做容错（非 JSON 时退回纯文本）。
     *
     * @param string $classId
     * @param string $dataUrl data:image/png;base64,...
     * @param string $subject 学科中文名（可选，帮助模型理解语境）
     * @return array{success:bool,text?:string,error?:string}
     */
    public static function recognizeHandwriting($classId, $dataUrl, $subject = '')
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) return self::unavailableError();

        $hint = $subject !== '' ? "这是「{$subject}」科目的课堂作业板书。" : '';
        $prompt = "请识别图片中手写的作业内容，转成可编辑文本。{$hint}\n"
            . "要求：\n"
            . "1. 只输出 JSON，格式为 {\"text\":\"识别结果\"}，不要代码块、不要解释。\n"
            . "2. 保留原文换行（用 \\n 表示）与序号（如 1. 2. 3.）。\n"
            . "3. 不要臆造图片里没有的内容；看不清的字用「□」占位。\n"
            . "4. 数学公式用常见文本写法（如 x^2、1/2、√3）。";

        $r = self::callVisionConfig($cfg, $dataUrl, $prompt, 2048, 90);
        if (empty($r['success'])) return $r;

        $raw = trim((string)$r['content']);
        $text = '';
        if (preg_match('/\{[\s\S]*\}/', $raw, $m)) {
            $j = json_decode($m[0], true);
            if (is_array($j) && isset($j['text'])) $text = (string)$j['text'];
        }
        if ($text === '') {
            // 模型没按 JSON 返回：把裸文本当结果（去掉可能的引号/代码块残留）
            $text = trim(preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $raw));
        }
        if ($text === '') return ['success' => false, 'error' => 'AI 没有识别出内容，请重试或改用文字输入'];
        return ['success' => true, 'text' => $text];
    }

    /**
     * 生成英文作文的思维导图大纲（Markdown 嵌套无序列表，≤3 层 ≤20 节点）。
     * 失败返回 ''（调用方据此决定是否回退）。
     */
    public static function generateEssayMindmap($classId, $title, $essayText)
    {
        $essayText = trim((string)$essayText);
        if ($essayText === '') return '';
        $titleLine = trim((string)$title) !== '' ? trim((string)$title) : '(untitled)';
        $prompt = <<<PROMPT
你是英语学习助手。请为下面这篇英文作文生成用于记忆的英文思维导图大纲。
要求：
1. 只输出嵌套的 Markdown 无序列表（每行以 "- " 开头），用缩进（每层两个空格）表示层级；不要输出任何解释、标题或代码块。
2. 节点文字只用英文关键词 / 短语，简洁，不含中文。
3. 最多 3 层，总节点数不超过 20 个，每个节点不超过 40 个字符。
4. 第一层节点为该作文的主题；其后按段落 / 要点展开。

作文标题：{$titleLine}
作文正文：
{$essayText}
PROMPT;
        $r = self::call($classId, [
            ['role' => 'system', 'content' => '你是英语教学助手，只按要求输出 Markdown 嵌套列表。'],
            ['role' => 'user', 'content' => $prompt],
        ], 1024, 60);
        if (empty($r['success'])) return '';
        return self::normalizeMindmapOutline($r['content']);
    }

    /** 把 AI 输出规整为受限的 Markdown 大纲（≤3 层、≤20 节点、节点 ≤40 字符） */
    public static function normalizeMindmapOutline($content)
    {
        $out = [];
        $count = 0;
        foreach (preg_split('/\r\n|\r|\n/', (string)$content) as $line) {
            if (!preg_match('/^(\s*)(?:[-*+]|\d+\.)\s+(.*)$/u', $line, $m)) continue;
            $indent = strlen(str_replace("\t", '  ', $m[1]));
            $level = min(2, (int)floor($indent / 2)); // 0/1/2 → 最多 3 层
            $text = trim(preg_replace('/\s+/u', ' ', $m[2]));
            $text = str_replace(['*', '`', '#'], '', $text);
            $text = trim($text);
            $text = mb_substr($text, 0, 40);
            if ($text === '') continue;
            $out[] = str_repeat('  ', $level) . '- ' . $text;
            if (++$count >= 20) break;
        }
        return implode("\n", $out);
    }

    /** 端点容错：允许只填域名或省略 /v1 等路径 */
    public static function normalizeEndpoint($provider, $endpoint)
    {
        $endpoint = rtrim($endpoint, "/ \t\n\r");
        if ($endpoint === '') return '';
        if ($provider === 'anthropic') {
            if (preg_match('#/messages$#i', $endpoint)) return $endpoint;
            if (preg_match('#/v1$#i', $endpoint)) return $endpoint . '/messages';
            return $endpoint . '/v1/messages';
        }
        // openai
        if (preg_match('#/chat/completions$#i', $endpoint)) return $endpoint;
        if (preg_match('#/v1$#i', $endpoint)) return $endpoint . '/chat/completions';
        return $endpoint . '/v1/chat/completions';
    }

    private static function callOpenAI($cfg, $messages, $maxTokens, $timeout)
    {
        $body = [
            'model'       => $cfg['model'],
            'messages'    => $messages,
            'temperature' => 0.3,
            'max_tokens'  => $maxTokens,
        ];
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $cfg['api_key'],
        ];
        return self::request($cfg['endpoint'], $headers, $body, $timeout, function ($data) {
            return $data['choices'][0]['message']['content'] ?? '';
        });
    }

    private static function callAnthropic($cfg, $messages, $maxTokens, $timeout)
    {
        $system = '';
        $convo = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            if ($role === 'system') {
                $system .= ($system === '' ? '' : "\n") . ($m['content'] ?? '');
            } else {
                $convo[] = ['role' => $role, 'content' => $m['content'] ?? ''];
            }
        }
        $body = [
            'model'      => $cfg['model'],
            'max_tokens' => $maxTokens,
            'messages'   => $convo,
        ];
        if ($system !== '') $body['system'] = $system;

        $headers = [
            'Content-Type: application/json',
            'x-api-key: ' . $cfg['api_key'],
            'anthropic-version: 2023-06-01',
        ];
        return self::request($cfg['endpoint'], $headers, $body, $timeout, function ($data) {
            if (isset($data['content'][0]['text'])) return $data['content'][0]['text'];
            return '';
        });
    }

    private static function request($endpoint, $headers, $body, $timeout, $extract)
    {
        if (!function_exists('curl_init')) {
            return ['success' => false, 'error' => '服务器未启用 cURL 扩展，无法调用 AI'];
        }
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        // Windows 便携版 PHP 常缺少 HTTPS 根证书（curl.cainfo 为空）→ SSL 校验失败。
        // 本地部署场景下，遇到证书类错误时关闭校验重试一次，保证 AI 可用。
        if ($curlError !== '' && stripos($curlError, 'certificate') !== false) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            $response  = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
        }
        curl_close($ch);

        if ($curlError) {
            $detail = mb_substr($curlError, 0, 200);
            if (stripos($curlError, 'certificate') !== false) {
                return ['success' => false, 'error' => 'AI 连接失败：HTTPS 证书校验失败（' . $detail . '）'];
            }
            if (stripos($curlError, 'resolve') !== false || stripos($curlError, 'resolve host') !== false) {
                return ['success' => false, 'error' => 'AI 连接失败：无法解析域名（' . $detail . '），请检查接口地址或网络/DNS'];
            }
            if (stripos($curlError, 'timed out') !== false || stripos($curlError, 'timeout') !== false) {
                return ['success' => false, 'error' => 'AI 连接超时（' . $detail . '），请检查网络'];
            }
            return ['success' => false, 'error' => 'AI 服务连接失败（' . $detail . '），请检查接口地址或网络'];
        }
        if ($httpCode !== 200) {
            $msg = 'AI 服务暂时不可用 (HTTP ' . $httpCode . ')';
            $err = json_decode($response, true);
            if (is_array($err)) {
                if (isset($err['error']['message'])) {
                    $msg .= '：' . $err['error']['message'];
                } elseif (isset($err['error']) && is_string($err['error'])) {
                    $msg .= '：' . $err['error'];
                } elseif (isset($err['message'])) {
                    $msg .= '：' . $err['message'];
                }
            }
            return ['success' => false, 'error' => mb_substr($msg, 0, 300)];
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return ['success' => false, 'error' => 'AI 返回格式解析失败'];
        }
        $content = $extract($data);
        if ($content === '' || $content === null) {
            return ['success' => false, 'error' => 'AI 返回内容为空'];
        }
        // 剥离 markdown 代码块
        if (preg_match('/```(?:json)?\s*\n?(.*?)\n?```/s', $content, $m)) {
            $content = $m[1];
        }
        return ['success' => true, 'content' => $content];
    }
}
