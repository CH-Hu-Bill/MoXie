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
require_once __DIR__ . '/version.php';

class AIClient
{
    /** IP 是否为公网地址（非私网/环回/链路本地/保留/多播/未指定） */
    public static function ipIsPublic(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        if (strlen($bin) === 16) {
            // IPv4-mapped / IPv4-compatible IPv6
            if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff" || substr($bin, 0, 12) === str_repeat("\0", 12)) {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return $v4 !== false && self::ipIsPublic($v4);
            }
            // fc00::/7, fe80::/10, ::1, ::
            $b0 = ord($bin[0]);
            if (($b0 & 0xfe) === 0xfc || ($b0 & 0xff) === 0xfe) return false;
        }
        return true;
    }

    /**
     * 校验 AI 接口地址（SSRF 防护，VULN-01）：
     * 仅允许 https；禁止 userinfo、localhost、内网/保留/链路本地（含云元数据）地址；
     * DNS 全部解析结果都必须是公网 IP。返回用于 CURLOPT_RESOLVE 的固定 IP。
     *
     * @return array{ok:bool,error?:string,host?:string,port?:int,ip?:string}
     */
    public static function validateEndpointUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) return ['ok' => false, 'error' => '接口地址为空或过长'];
        $p = @parse_url($url);
        if (!is_array($p)) return ['ok' => false, 'error' => '接口地址格式无效'];
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        if ($scheme !== 'https') return ['ok' => false, 'error' => '接口地址必须使用 https://（禁止 HTTP 与其他协议）'];
        if (isset($p['user']) || isset($p['pass'])) return ['ok' => false, 'error' => '接口地址不能包含用户名或密码'];
        $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
        if ($host === '') return ['ok' => false, 'error' => '接口地址缺少域名'];
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal') || str_ends_with($host, '.home.arpa')) {
            return ['ok' => false, 'error' => '接口地址不能指向本机或内网域名'];
        }
        $port = isset($p['port']) ? (int)$p['port'] : 443;
        if ($port < 1 || $port > 65535) return ['ok' => false, 'error' => '接口端口无效'];

        $candidates = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $candidates = [$host];
        } else {
            if (!preg_match('/\A[a-z0-9.-]{1,253}\z/', $host) || !str_contains($host, '.')) {
                return ['ok' => false, 'error' => '接口域名格式无效'];
            }
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) foreach ($v4 as $ip) $candidates[] = $ip;
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) foreach ($aaaa as $rec) if (!empty($rec['ipv6'])) $candidates[] = $rec['ipv6'];
            $candidates = array_values(array_unique(array_filter($candidates)));
            if (!$candidates) return ['ok' => false, 'error' => '接口域名无法解析'];
        }
        foreach ($candidates as $ip) {
            if (!self::ipIsPublic($ip)) return ['ok' => false, 'error' => '接口地址解析到内网/保留 IP，已拒绝（SSRF 防护）'];
        }
        return ['ok' => true, 'host' => $host, 'port' => $port, 'ip' => $candidates[0]];
    }

    /**
     * 内网穿透/弱网保活：AI 请求可能耗时几十秒，HTTP 隧道常在“长时间无数据”时
     * 直接返回 500/502。这里在等待上游响应期间每 1~2 秒输出一个空格并 flush，
     * 既保持连接活跃，又因为空格属于合法 JSON 前导空白，所有 fetch().json()/JSON.parse 无需改动。
     * APP API（app_api.php）要求严格 HTTP 状态码，不启用此机制。
     */
    private static function streamKeepAliveEnabled(): bool
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') return false;
        if (headers_sent()) return false;
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (in_array($script, ['app_api.php', 'cron_gallery_thumbs.php'], true)) return false;
        return true;
    }

    private static function streamBegin(): bool
    {
        static $started = false;
        if ($started) return true;
        if (!self::streamKeepAliveEnabled()) return false;
        $started = true;
        @set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Accel-Buffering: no');
        echo ' ';
        if (ob_get_level() > 0) { @ob_flush(); }
        @flush();
        return true;
    }

    private static function streamBeat(): void
    {
        echo ' ';
        if (ob_get_level() > 0) { @ob_flush(); }
        @flush();
    }

    /** 生成带 SSRF 固定解析与协议限制的 cURL 选项（所有 AI 请求共用） */
    private static function curlSafetyOptions(string $url): array
    {
        $v = self::validateEndpointUrl($url);
        if (!$v['ok']) throw new InvalidArgumentException((string)($v['error'] ?? '接口地址不安全'));
        $p = @parse_url($url);
        $host = (string)($v['host'] ?? '');
        $port = (int)($v['port'] ?? 443);
        $opts = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $ip = (string)($v['ip'] ?? '');
            if (str_contains($ip, ':')) $ip = '[' . $ip . ']';
            $opts[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $ip];
        }
        $ca = __DIR__ . '/cacert.pem';
        if (is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        return $opts;
    }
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
        // 2.5.0：SSRF 防护——历史/后台配置的端点也必须通过 https + 公网 IP 校验才允许请求
        $check = self::validateEndpointUrl($endpoint);
        if (!$check['ok']) return null;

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
        return ['success' => false, 'error' => 'AI 服务不可用：请联系管理员在「管理后台 → AI 配置」中为该班级配置合规接口（HTTPS 公网地址）'];
    }

    /** 按班级调用 */
    public static function call($classId, $messages, $maxTokens = 4096, $timeout = 60)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) return self::unavailableError();
        return self::callConfig($cfg, $messages, $maxTokens, $timeout);
    }

    /** 用给定配置调用（供测试未保存的配置）；附带 AI 并发排队保护（上限 2，排队最长 30 秒） */
    public static function callConfig($cfg, $messages, $maxTokens = 4096, $timeout = 60)
    {
        $slots = self::aiSlotHandles();
        if (empty($slots)) {
            if (!self::tryAcquireAiSlot($slots, 2, 30)) {
                return ['success' => false, 'error' => '服务器繁忙，请稍后再试（AI 请求排队超时）'];
            }
        }
        try {
            if ($cfg['provider'] === 'anthropic') {
                return self::callAnthropic($cfg, $messages, $maxTokens, $timeout);
            }
            return self::callOpenAI($cfg, $messages, $maxTokens, $timeout);
        } finally {
            self::releaseAiSlots($slots);
        }
    }

    private static function &aiSlotHandles(): array
    {
        static $handles = [];
        return $handles;
    }

    /** 探测当前文件系统是否支持 flock（Android FUSE / 部分网络盘不支持） */
    private static function aiSlotFlockSupported(string $dir): bool
    {
        static $supported = null;
        if ($supported !== null) return $supported;
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $fh = @fopen($dir . '/.probe.lock', 'c');
        if ($fh === false) return $supported = false;
        $ok = @flock($fh, LOCK_EX | LOCK_NB);
        if ($ok) @flock($fh, LOCK_UN);
        @fclose($fh);
        return $supported = (bool)$ok;
    }

    private static function tryAcquireAiSlot(array &$handles, int $maxSlots = 2, int $waitSec = 30): bool
    {
        $dir = dirname(Database::getFilePath('settings.json')) . '/.ai-slots';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $useFlock = self::aiSlotFlockSupported($dir);
        $deadline = microtime(true) + $waitSec;
        while (true) {
            for ($i = 0; $i < $maxSlots; $i++) {
                if ($useFlock) {
                    $fh = @fopen($dir . '/slot' . $i . '.lock', 'c');
                    if ($fh === false) continue;
                    if (@flock($fh, LOCK_EX | LOCK_NB)) {
                        $handles[$i] = $fh;
                        return true;
                    }
                    @fclose($fh);
                } else {
                    // 降级：mkdir 原子性占槽（崩溃遗留的槽超过 2 分钟自动清理）
                    $slotDir = $dir . '/slot' . $i . '.d';
                    if (@mkdir($slotDir, 0700)) {
                        $handles[$i] = $slotDir;
                        return true;
                    }
                    if (is_dir($slotDir) && @filemtime($slotDir) < time() - 120) {
                        @rmdir($slotDir);
                        if (@mkdir($slotDir, 0700)) { $handles[$i] = $slotDir; return true; }
                    }
                }
            }
            if (microtime(true) >= $deadline) return false;
            usleep(200000);
        }
    }

    private static function releaseAiSlots(array &$handles): void
    {
        foreach ($handles as $fh) {
            if (is_resource($fh)) { @flock($fh, LOCK_UN); @fclose($fh); }
            elseif (is_string($fh) && is_dir($fh)) @rmdir($fh);
        }
        $handles = [];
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
        $check = self::validateEndpointUrl((string)($cfg['endpoint'] ?? ''));
        if (!$check['ok']) return ['success' => false, 'error' => '接口地址不合规：' . ($check['error'] ?? '校验失败')];
        $r = self::callConfig($cfg, [
            ['role' => 'system', 'content' => 'You are a connection tester.'],
            ['role' => 'user', 'content' => 'Reply with exactly: OK'],
        ], 16, 15);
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
    public static function detectVisionConfig($cfg, int $timeout = 30)
    {
        $timeout = max(8, min(90, $timeout));
        $img = self::visionProbeImage();
        if ($img === null) {
            return ['success' => false, 'supported' => false, 'error' => '服务器 GD 不可用，无法生成测试图'];
        }
        // 2.2.x：原先 max_tokens=64 / 超时 45s，思考型模型（reasoning）还没输出正文就被截断，
        // content 为空 → 误判「不支持」（而真正的手写识别用 2048/90s 却能成功）。
        // 这里与手写识别用同一套参数，并解析 reasoning 变体字段。
        $r = self::callVisionConfig(
            $cfg,
            $img,
            '图中有 6 个字符（字母与数字）。只输出这 6 个字符，不要任何解释、标点或换行。',
            2048,
            $timeout
        );
        if (empty($r['success'])) {
            return ['success' => false, 'supported' => false, 'error' => (string)($r['error'] ?? '视觉请求失败')];
        }
        $raw = (string)($r['content'] ?? '');
        if (trim($raw) === '') {
            // 部分服务商把正文放在 reasoning_content / text / output_text
            foreach (['reasoning_content', 'reasoning', 'text', 'output_text'] as $alt) {
                if (!empty($r[$alt])) { $raw = (string)$r[$alt]; break; }
            }
        }
        $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));
        // 放宽判定：认出 ABC 或 123 任意一段即认为「看得到图」，
        // OCR 偶尔会认错个别字符，不能因为一个字符就断言不支持。
        $hit = str_contains($norm, 'ABC123') || str_contains($norm, 'ABC') || str_contains($norm, '123');
        return [
            'success'   => true,
            'supported' => $hit,
            'raw'       => mb_substr($raw, 0, 80),
        ];
    }

    /** 探测某班级已保存的 AI 配置是否支持视觉（不写缓存） */
    /**
     * 2.2.x：获取模型列表（带密钥请求标准模型目录端点）。
     *   OpenAI 兼容：GET {base}/v1/models，Authorization: Bearer
     *   Anthropic  ：GET {base}/v1/models，x-api-key + anthropic-version
     * 能力字段各家不统一，统一解析成 yes / no / unknown 三态。
     *
     * @return array{success:bool,models?:array,url?:string,error?:string}
     */
    public static function listModels($cfg)
    {
        $endpoint = trim((string)($cfg['endpoint'] ?? ''));
        $key = trim((string)($cfg['api_key'] ?? ''));
        $provider = (string)($cfg['provider'] ?? 'openai');
        if ($endpoint === '' || $key === '') {
            return ['success' => false, 'error' => '请先填写接口地址和 API 密钥'];
        }
        if (!function_exists('curl_init')) {
            return ['success' => false, 'error' => 'PHP 未启用 curl，无法获取模型列表'];
        }
        $full = self::normalizeEndpoint($provider, $endpoint);
        $check = self::validateEndpointUrl($full);
        if (!$check['ok']) return ['success' => false, 'error' => '接口地址不合规：' . ($check['error'] ?? '校验失败')];
        // 从对话端点推导模型目录地址
        if (preg_match('#/chat/completions$#i', $full)) {
            $url = preg_replace('#/chat/completions$#i', '/models', $full);
        } elseif (preg_match('#/messages$#i', $full)) {
            $url = preg_replace('#/messages$#i', '/models', $full);
        } else {
            $url = rtrim($full, '/') . '/models';
        }

        $headers = ['Accept: application/json'];
        if ($provider === 'anthropic') {
            $headers[] = 'x-api-key: ' . $key;
            $headers[] = 'anthropic-version: 2023-06-01';
        } else {
            $headers[] = 'Authorization: Bearer ' . $key;
        }

        try {
            $safety = self::curlSafetyOptions($url);
        } catch (Throwable $e) {
            return ['success' => false, 'error' => '接口地址不合规：' . $e->getMessage()];
        }
        @set_time_limit(0);
        $ch = curl_init($url);
        $streaming = self::streamBegin();
        $lastBeat = microtime(true);
        // 注意：必须用 + / array_replace，不能用 array_merge：后者会把 CURLOPT_* 整数键从 0 重排，
        // PHP 8 下 curl_setopt_array 直接抛 ValueError → HTTP 500（全站 AI 不可用的根因）。
        $opts = $safety + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'ListenWrite/' . (defined('LW_WEB_VERSION') ? LW_WEB_VERSION : '2'),
        ];
        if ($streaming) {
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_XFERINFOFUNCTION] = function ($ch, $dlTotal, $dlNow, $ulTotal, $ulNow) use (&$lastBeat) {
                if (microtime(true) - $lastBeat >= 1.5) {
                    self::streamBeat();
                    $lastBeat = microtime(true);
                }
                return 0;
            };
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            $detail = '';
            $j = is_string($body) ? json_decode($body, true) : null;
            if (is_array($j) && isset($j['error']['message'])) $detail = '：' . $j['error']['message'];
            elseif (is_array($j) && isset($j['message'])) $detail = '：' . $j['message'];
            $msg = $err !== '' ? $err : ('HTTP ' . $code);
            return ['success' => false, 'url' => $url, 'error' => '获取模型列表失败（' . $msg . '）' . $detail];
        }
        $data = json_decode((string)$body, true);
        if (!is_array($data)) {
            return ['success' => false, 'url' => $url, 'error' => '模型列表返回格式无法解析'];
        }
        $rows = [];
        if (isset($data['data']) && is_array($data['data'])) $rows = $data['data'];
        elseif (isset($data['models']) && is_array($data['models'])) $rows = $data['models'];
        elseif (array_is_list($data)) $rows = $data;

        $models = [];
        $seen = [];
        foreach ($rows as $m) {
            if (is_string($m)) $m = ['id' => $m];
            if (!is_array($m)) continue;
            $id = trim((string)($m['id'] ?? $m['name'] ?? $m['model'] ?? ''));
            if ($id === '' || isset($seen[$id])) continue;
            $seen[$id] = true;
            $models[] = [
                'id'     => $id,
                'vision' => self::visionCapabilityFor($id, $m),
                'source' => self::visionCapabilitySource($id, $m),
            ];
        }
        if (!$models) {
            return ['success' => false, 'url' => $url, 'error' => '接口返回了空模型列表'];
        }
        // 支持视觉的排前面，方便用户选
        usort($models, function ($a, $b) {
            $rank = ['yes' => 0, 'unknown' => 1, 'no' => 2];
            return ($rank[$a['vision']] ?? 1) <=> ($rank[$b['vision']] ?? 1);
        });
        return ['success' => true, 'url' => $url, 'models' => $models];
    }

    /** 从服务商返回的元数据里找能力字段；找不到返回 null（交给静态库） */
    private static function visionFromMeta(array $m)
    {
        $paths = [
            ['capabilities', 'vision'],
            ['capabilities', 'image'],
            ['capabilities', 'image_input'],
            ['meta', 'capabilities', 'vision'],
            ['meta', 'capabilities', 'image'],
            ['abilities', 'vision'],
            ['features', 'vision'],
            ['supports_vision'],
            ['vision'],
            ['multimodal'],
            ['is_multimodal'],
        ];
        foreach ($paths as $path) {
            $cur = $m;
            $ok = true;
            foreach ($path as $k) {
                if (!is_array($cur) || !array_key_exists($k, $cur)) { $ok = false; break; }
                $cur = $cur[$k];
            }
            if (!$ok) continue;
            if (is_bool($cur)) return $cur;
            if (is_string($cur)) {
                $v = strtolower($cur);
                if (in_array($v, ['yes', 'true', '1', 'supported', 'on'], true)) return true;
                if (in_array($v, ['no', 'false', '0', 'unsupported', 'off'], true)) return false;
            }
        }
        // modalities / input_modalities 数组里含 image
        foreach (['modalities', 'input_modalities', 'supported_modalities', 'input_types'] as $k) {
            if (!isset($m[$k]) || !is_array($m[$k])) continue;
            foreach ($m[$k] as $v) {
                if (is_string($v) && strtolower($v) === 'image') return true;
            }
            // 字段存在但没有 image → 明确不支持
            if ($m[$k]) return false;
        }
        return null;
    }

    /** 内置静态模型库：按模型名判断是否支持视觉（各家命名规律稳定） */
    private static function visionFromName($id)
    {
        $n = strtolower($id);
        // 明确支持视觉
        $yes = [
            'gpt-4o', 'gpt-4.1', 'gpt-4.5', 'gpt-5', 'gpt-4-turbo', 'gpt-4-vision', 'chatgpt-4o',
            'o1', 'o3', 'o4',                       // OpenAI 推理系列（支持图像输入）
            'claude-3', 'claude-4', 'claude-sonnet', 'claude-opus', 'claude-haiku',
            'gemini', 'gemma-3',
            'qwen-vl', 'qwen2-vl', 'qwen2.5-vl', 'qwen3-vl', 'qwen-omni', 'qwen2.5-omni',
            'glm-4v', 'glm-4.5v', 'glm-4.1v',
            'doubao-vision', 'doubao-1.5-vision', 'doubao-seed',
            'internvl', 'llava', 'minicpm-v', 'deepseek-vl', 'yi-vl', 'cogvlm', 'moondream',
            'pixtral', 'llama-3.2-vision', 'llama-4',
            'ernie-4', 'hunyuan-vision', 'step-1v', 'abab',
        ];
        foreach ($yes as $k) {
            if (str_contains($n, $k)) return true;
        }
        // 通用后缀特征
        if (preg_match('/(^|[-_])(vl|vlm|vision|visual|omni)(-|$|\d)/', $n)) return true;
        // 明确纯文本
        $no = ['gpt-3.5', 'text-davinci', 'embedding', 'whisper', 'tts', 'moderation',
               'deepseek-chat', 'deepseek-reasoner', 'deepseek-coder', 'qwen-turbo', 'qwen-plus',
               'glm-4-flash', 'glm-4-air', 'glm-4-plus', 'moonshot-v1', 'yi-lightning'];
        foreach ($no as $k) {
            if (str_contains($n, $k)) return false;
        }
        return null;
    }

    /** 三态判定：服务商字段 > 静态库 > unknown */
    public static function visionCapabilityFor($id, array $meta = [])
    {
        $v = self::visionFromMeta($meta);
        if ($v !== null) return $v ? 'yes' : 'no';
        $v = self::visionFromName($id);
        if ($v !== null) return $v ? 'yes' : 'no';
        return 'unknown';
    }

    private static function visionCapabilitySource($id, array $meta)
    {
        if (self::visionFromMeta($meta) !== null) return 'provider';
        if (self::visionFromName($id) !== null) return 'builtin';
        return 'unknown';
    }

    public static function detectVision($classId)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) {
            return ['success' => false, 'supported' => false, 'error' => 'AI 配置不完整'];
        }
        return self::detectVisionConfig($cfg);
    }

    /**
     * 模型是否支持图片输入（三态判定的唯一出口）。
     *
     * 优先级：用户手动选择（设置页三态）> 「测试连接」探针缓存 > 未知。
     * 为什么手动选择优先：用户明确点了「支持」或「不支持」，界面就不该再出现
     * “未检测”这种自相矛盾的状态（2.3.1 的历史遗留问题）。
     * 返回 true / false / null（null=不确定，调用方按“可以尝试”处理，不拦截）。
     */
    public static function visionCapability($classId)
    {
        $settings = Database::getSettings();

        // 1) 手动三态
        $ai = $settings['ai_' . $classId] ?? null;
        if (is_array($ai)) {
            $v = (string)($ai['vision'] ?? '');
            if ($v === 'yes') return true;
            if ($v === 'no') return false;
            if ($v !== 'unknown') {
                // 老数据没有 vision 字段：回退旧的布尔字段
                $legacy = $ai['vision_supported'] ?? null;
                if ($legacy !== null) return (bool)$legacy;
            }
        }

        // 2) 探针缓存（换了模型就视为未检测）
        $cache = $settings['ai_vision_' . $classId] ?? null;
        if (!is_array($cache) || !isset($cache['supported'])) return null;
        $cfg = self::getConfig($classId);
        if ($cfg !== null && (string)($cache['model'] ?? '') !== $cfg['model']) return null;
        return (bool)$cache['supported'];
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
            . "输出要求（必须严格遵守）：\n"
            . "1. 只能输出一个合法 JSON 对象，格式为 {\"text\":\"识别结果\",\"message\":\"\"}；不要 Markdown 代码块（不要 ```），不要在 JSON 前后输出任何解释。\n"
            . "2. 严格 JSON：所有键名和字符串值必须使用英文双引号；字符串内的双引号写成 \\\"，换行写成 \\n，反斜杠写成 \\\\；不得出现未转义控制字符、尾随逗号或注释。\n"
            . "3. text 放识别正文：保留原文换行与序号（如 1. 2. 3.）；不要臆造图片里没有的内容，看不清的字用「□」占位；数学公式用常见文本写法（如 x^2、1/2、√3）；书名号《》、引号等符号原样保留。\n"
            . "4. message 放需要提醒用户的补充说明（例如图片模糊、部分字迹无法辨认、按学科语境做了推断等），没有就填空字符串 \"\"。";

        $r = self::callVisionConfig($cfg, $dataUrl, $prompt, 4096, 90);
        if (empty($r['success'])) return $r;

        $raw = trim((string)$r['content']);
        $decoded = self::decodeJsonLoose($raw);
        $text = self::extractRecognizedText($raw);
        if ($text === '') return ['success' => false, 'error' => 'AI 没有识别出内容，请重试或改用文字输入'];
        $message = self::extractJsonMessage($raw, is_array($decoded) ? $decoded : null);
        return ['success' => true, 'text' => $text, 'message' => $message];
    }

    /**
     * 2.6.0 饿了么菜单：识别菜单图片为结构化条目数组。
     * 缺失日期/时间/餐名时允许留空，由用户在日程表里补充；不臆造内容。
     * 2.6.2：要求返回含 items/message 的 JSON 对象，并做宽松解析与附加消息提取。
     *
     * @return array{success:bool,items?:array,message?:string,error?:string}
     */
    public static function recognizeMenu($classId, $dataUrl)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) return self::unavailableError();
        $today = date('Y-m-d');
        $weekday = ['日', '一', '二', '三', '四', '五', '六'][(int)date('w')];
        $prompt = "请识别图片中的菜单/食谱安排，提取成结构化日程。今天是 {$today}（周{$weekday}），可据此推断「明天」「周五」等相对日期。\n"
            . "输出要求（必须严格遵守）：\n"
            . "1. 只能输出一个合法 JSON 对象，格式为："
            . "{\"items\":[{\"date\":\"YYYY-MM-DD 或空字符串\",\"time\":\"HH:mm 或空字符串\",\"meal\":\"午餐/晚餐/早餐等或空字符串\",\"dishes\":[\"菜名1\",\"菜名2\"]}],\"message\":\"\"}；"
            . "不要 Markdown 代码块（不要 ```），不要在 JSON 前后输出任何解释。\n"
            . "2. 严格 JSON：所有键名和字符串值必须使用英文双引号；字符串内的双引号写成 \\\"，换行写成 \\n；不得出现尾随逗号、注释或未转义控制字符。\n"
            . "3. 图片里没有的日期、时间、餐次不要编造，留空字符串；菜名必须来自图片，看不清的用「□」占位。\n"
            . "4. 如果某天有多餐，拆成多条；如果只有菜名没有日期时间，也输出一条并把日期时间留空。\n"
            . "5. message 放需要提醒用户的补充说明（如日期由「明天」推断、图片模糊、部分内容无法辨认等），没有就填空字符串 \"\"。";
        $r = self::callVisionConfig($cfg, $dataUrl, $prompt, 4096, 90);
        if (empty($r['success'])) return $r;
        $raw = trim((string)($r['content'] ?? ''));
        $decoded = self::decodeJsonLoose($raw);
        $data = $decoded;
        if (is_array($data)) {
            foreach (['items', 'menus', 'data', 'list'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) { $data = $data[$key]; break; }
            }
            if (isset($data['date']) || isset($data['dishes']) || isset($data['菜品']) || isset($data['日期'])) {
                $data = [$data];
            }
        }
        if (!is_array($data)) {
            // 宽松兜底：从带说明文字的返回里逐个抓取包含菜品字段的对象
            $frags = [];
            foreach (self::extractJsonFragments($raw) as $frag) {
                $obj = self::decodeJsonLoose($frag);
                if (is_array($obj) && (isset($obj['dishes']) || isset($obj['菜品']) || isset($obj['date']) || isset($obj['日期']))) {
                    $frags[] = $obj;
                }
            }
            if ($frags) $data = $frags;
        }
        if (!is_array($data)) return ['success' => false, 'error' => 'AI 返回格式无法解析，请重试或改用 CSV 导入'];
        $items = [];
        foreach ($data as $row) {
            if (!is_array($row)) continue;
            $dishes = $row['dishes'] ?? ($row['菜品'] ?? ($row['菜名'] ?? []));
            if (is_string($dishes)) {
                $dishes = preg_split('/[|｜\r\n]+/u', $dishes) ?: [];
            }
            if (!is_array($dishes)) $dishes = [];
            $dishes = array_values(array_filter(array_map(function ($d) {
                if (is_array($d)) $d = implode('', array_map('strval', $d));
                return trim(preg_replace('/\s+/u', ' ', (string)$d));
            }, $dishes), 'strlen'));
            $date = trim((string)($row['date'] ?? ($row['日期'] ?? '')));
            $time = trim((string)($row['time'] ?? ($row['时间'] ?? '')));
            $meal = trim((string)($row['meal'] ?? ($row['餐次'] ?? '')));
            if ($date === '' && $time === '' && $meal === '' && !$dishes) continue;
            $items[] = ['date' => $date, 'time' => $time, 'meal' => $meal, 'dishes' => $dishes];
        }
        if (!$items) return ['success' => false, 'error' => 'AI 没有识别出菜单内容，请重试或手动添加'];
        $message = self::extractJsonMessage($raw, is_array($decoded) ? $decoded : null);
        return ['success' => true, 'items' => $items, 'message' => $message];
    }

    /**
     * 2.7.0 讲题白板：识题（沿用本班管理员配置的 AI）。
     * 前端负责给图片叠网格；服务端返回模型原始文本，由前端按既有逻辑解析 JSON / bbox / 裁剪。
     *
     * @return array{success:bool,content?:string,error?:string}
     */
    public static function recognizeWhiteboard($classId, $dataUrl)
    {
        $cfg = self::getConfig($classId);
        if ($cfg === null) {
            return ['success' => false, 'error' => '本班还没有配置 AI，请联系管理员在后台「AI 配置」中填写接口地址、密钥和模型；也可以点「直接写」手动输入题目'];
        }
        if (self::visionCapability($classId) === false) {
            return ['success' => false, 'error' => '当前班级配置的 AI 模型不支持图片识别（视觉能力），请联系管理员在后台「AI 配置」中更换支持视觉的模型，或点「直接写」手动输入题目'];
        }
        $prompt =
            "你是题目数字化助手。请仔细阅读这张来自练习册/试卷的图片，输出**严格 JSON**（不要 markdown 代码块，不要任何解释）：\n" .
            "{\"title\":\"题目类型或简短标题\",\"text\":\"完整题目正文\",\"figure\":{\"present\":true,\"bbox\":{\"x\":0.12,\"y\":0.42,\"w\":0.36,\"h\":0.28},\"caption\":\"配图内容一句话\"}}\n" .
            "规则：\n" .
            "1. text：完整抄录题干（含题号、选项、括号），不要抄配图内部的标注文字，不要自行解题；数学公式一律用 LaTeX 行内写法 $...$，例如 $\\frac{1}{2}x^2+3x-1=0$。段落之间用 \\n 分隔。\n" .
            "2. bbox：题目中「配图」的包围盒，归一化到 0~1，原点在图片左上角。图片上叠加了 10% 间隔的红色网格并标注了 0.1~0.9 的刻度，请借助网格定位，宁可略大不要截断。\n" .
            "3. 如果整道题没有配图（没有几何图、函数图、表格图、示意图），输出 \"figure\":{\"present\":false}。\n" .
            "4. 若图片里有多道题，只处理最完整、最靠上的那一题。\n" .
            "5. 看不清的字用 □ 代替，不要编造。\n" .
            "6. 严格 JSON：所有键名和字符串值必须使用英文双引号；字符串内的双引号写成 \\\"，换行写成 \\n，反斜杠写成 \\\\；不得出现尾随逗号、注释或未转义控制字符。\n" .
            "7. 只能输出一个合法 JSON 对象，不要在 JSON 前后输出任何解释或 Markdown 代码块。";
        $r = self::callVisionConfig($cfg, $dataUrl, $prompt, 4096, 120);
        if (empty($r['success'])) return $r;
        return ['success' => true, 'content' => (string)($r['content'] ?? '')];
    }

    /**
     * 宽松 JSON 解析：兼容模型偶尔返回的代码块围栏、前后说明文字、尾逗号、
     * 字符串内未转义换行/制表符等不符合严格 JSON 的输出。
     *
     * @return array|null 解析成功返回数组，失败返回 null
     */
    public static function decodeJsonLoose($raw)
    {
        if (is_array($raw)) return $raw;
        $s = (string)$raw;
        $s = preg_replace('/^\xEF\xBB\xBF/', '', $s);
        $s = trim((string)$s);
        if ($s === '') return null;

        $candidates = [];
        if (preg_match_all('/```(?:json|JSON)?\s*(.*?)```/s', $s, $mm)) {
            foreach ($mm[1] as $block) {
                $block = trim((string)$block);
                if ($block !== '') $candidates[] = $block;
            }
        }
        $candidates[] = $s;

        foreach ($candidates as $cand) {
            $r = self::tryDecodeJsonArray($cand);
            if ($r !== null) return $r;

            $firsts = [];
            $p1 = strpos($cand, '{');
            $p2 = strpos($cand, '[');
            if ($p1 !== false) $firsts[] = $p1;
            if ($p2 !== false) $firsts[] = $p2;
            if (!$firsts) continue;
            $start = min($firsts);

            // 先尝试从起始括号做括号配对（不受末尾说明文字里的 ] / } 干扰）
            $balanced = self::extractBalancedJsonAt($cand, $start);
            if ($balanced !== null) {
                $r = self::tryDecodeJsonArray($balanced);
                if ($r !== null) return $r;
            }

            // 再尝试首个 { / [ 到最后一个 } / ] 的截取
            $lastBrace = strrpos($cand, '}');
            $lastBracket = strrpos($cand, ']');
            $ends = [];
            if ($lastBrace !== false && $lastBrace > $start) $ends[] = $lastBrace;
            if ($lastBracket !== false && $lastBracket > $start) $ends[] = $lastBracket;
            if ($ends) {
                $end = max($ends);
                $r = self::tryDecodeJsonArray(substr($cand, $start, $end - $start + 1));
                if ($r !== null) return $r;
            }
        }
        return null;
    }

    /** 尝试严格/修复后解析单个 JSON 片段 */
    private static function tryDecodeJsonArray(string $s)
    {
        $s = trim($s);
        if ($s === '') return null;
        $j = json_decode($s, true);
        if (is_array($j)) return $j;
        $fixed = self::repairLooseJson($s);
        if ($fixed !== $s) {
            $j = json_decode($fixed, true);
            if (is_array($j)) return $j;
        }
        return null;
    }

    /** 修复常见 JSON 写法问题：字符串内裸换行/制表符、对象/数组尾逗号 */
    private static function repairLooseJson(string $s): string
    {
        // 1) 转义字符串内裸控制字符
        $out = '';
        $inStr = false; $esc = false;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($inStr) {
                if ($esc) { $out .= $ch; $esc = false; continue; }
                if ($ch === '\\') { $out .= $ch; $esc = true; continue; }
                if ($ch === '"') { $out .= $ch; $inStr = false; continue; }
                if ($ch === "\n") { $out .= '\\n'; continue; }
                if ($ch === "\r") { $out .= '\\r'; continue; }
                if ($ch === "\t") { $out .= '\\t'; continue; }
                $out .= $ch;
            } else {
                if ($ch === '"') $inStr = true;
                $out .= $ch;
            }
        }
        // 2) 去掉对象/数组结束前的尾逗号（只在字符串外）
        $out2 = '';
        $inStr = false; $esc = false;
        $len2 = strlen($out);
        for ($i = 0; $i < $len2; $i++) {
            $ch = $out[$i];
            if ($inStr) {
                if ($esc) $esc = false;
                elseif ($ch === '\\') $esc = true;
                elseif ($ch === '"') $inStr = false;
                $out2 .= $ch;
                continue;
            }
            if ($ch === '"') { $inStr = true; $out2 .= $ch; continue; }
            if ($ch === ',') {
                $j = $i + 1;
                while ($j < $len2 && ($out[$j] === ' ' || $out[$j] === "\t" || $out[$j] === "\n" || $out[$j] === "\r")) $j++;
                if ($j < $len2 && ($out[$j] === '}' || $out[$j] === ']')) continue;
            }
            $out2 .= $ch;
        }
        return $out2;
    }

    /** 从 $start 处的 { 或 [ 开始做括号配对，返回完整 JSON 片段；失败返回 null */
    private static function extractBalancedJsonAt(string $s, int $start): ?string
    {
        if (!isset($s[$start])) return null;
        $open = $s[$start];
        if ($open !== '{' && $open !== '[') return null;
        $close = $open === '{' ? '}' : ']';
        $depth = 0; $inStr = false; $esc = false;
        $len = strlen($s);
        for ($i = $start; $i < $len; $i++) {
            $ch = $s[$i];
            if ($inStr) {
                if ($esc) $esc = false;
                elseif ($ch === '\\') $esc = true;
                elseif ($ch === '"') $inStr = false;
                continue;
            }
            if ($ch === '"') { $inStr = true; continue; }
            if ($ch === $open) $depth++;
            elseif ($ch === $close) {
                $depth--;
                if ($depth === 0) return substr($s, $start, $i - $start + 1);
            }
        }
        return null;
    }

    /** 从文本里抓取所有括号配对的 {...} 片段 */
    private static function extractJsonFragments(string $s): array
    {
        $out = [];
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            if ($s[$i] !== '{') continue;
            $frag = self::extractBalancedJsonAt($s, $i);
            if ($frag !== null) { $out[] = $frag; $i += strlen($frag) - 1; }
        }
        return $out;
    }

    /**
     * 宽容读取 JSON 字符串字段：即使字符串里有未转义引号、裸换行或输出被截断也能取出。
     * @param string|array $fields 字段名（支持多个备选）
     */
    public static function extractJsonStringField($raw, $fields): string
    {
        $s = (string)$raw;
        foreach ((array)$fields as $field) {
            $field = (string)$field;
            if ($field === '') continue;
            $pat = '/["\']' . preg_quote($field, '/') . '["\']\s*[:：]\s*(["\'])/u';
            if (!preg_match($pat, $s, $m, PREG_OFFSET_CAPTURE)) continue;
            $quote = $m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            $val = self::readLooseJsonString($s, $start, $quote);
            if ($val !== '') return $val;
        }
        return '';
    }

    /** 从 $start 开始读取一个宽松 JSON 字符串（直到真正结束引号或文本尽头） */
    private static function readLooseJsonString(string $s, int $start, string $quote = '"'): string
    {
        $len = strlen($s);
        $out = '';
        $esc = false;
        for ($i = $start; $i < $len; $i++) {
            $ch = $s[$i];
            if ($esc) {
                if ($ch === 'n') $out .= "\n";
                elseif ($ch === 'r') $out .= "\r";
                elseif ($ch === 't') $out .= "\t";
                elseif ($ch === 'b') $out .= "\x08";
                elseif ($ch === 'f') $out .= "\f";
                elseif ($ch === 'u' && $i + 4 < $len && ctype_xdigit(substr($s, $i + 1, 4))) {
                    $code = hexdec(substr($s, $i + 1, 4));
                    $out .= function_exists('mb_chr') ? mb_chr($code, 'UTF-8') : html_entity_decode('&#' . $code . ';', ENT_QUOTES, 'UTF-8');
                    $i += 4;
                } else {
                    $out .= $ch;
                }
                $esc = false;
                continue;
            }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === $quote) {
                // 判断是否真的到字符串结尾：后面应紧跟 , } ] 或下一对 "key": 或文本结束。
                // 若引号后是正文里的逗号（如 "他说"好",然后走了"），后面不是键/结束符，则视为正文引号保留。
                $j = $i + 1;
                while ($j < $len && ($s[$j] === ' ' || $s[$j] === "\t" || $s[$j] === "\n" || $s[$j] === "\r")) $j++;
                $next = $j < $len ? $s[$j] : '';
                $isEnd = false;
                if ($next === '' || $next === '}' || $next === ']') {
                    $isEnd = true;
                } elseif ($next === ',') {
                    $k = $j + 1;
                    while ($k < $len && ($s[$k] === ' ' || $s[$k] === "\t" || $s[$k] === "\n" || $s[$k] === "\r")) $k++;
                    if ($k >= $len) $isEnd = true;
                    elseif ($s[$k] === '}' || $s[$k] === ']') $isEnd = true;
                    elseif ($s[$k] === '"' && preg_match('/\A"\s*[^"]+"\s*:/', substr($s, $k))) $isEnd = true;
                } elseif ($next === '"') {
                    $isEnd = preg_match('/\A"\s*[^"]+"\s*:/', substr($s, $j)) === 1;
                }
                if ($isEnd) return trim($out);
                // 字符串正文里未转义的引号：保留
                $out .= $ch;
                continue;
            }
            $out .= $ch;
        }
        return trim($out);
    }

    /**
     * 提取 AI 放在 JSON 里的附加说明（message / note / 备注 等），用于给用户发提示消息。
     */
    public static function extractJsonMessage($raw, $decoded = null): string
    {
        $keys = ['message', 'note', 'notice', 'remark', 'remarks', 'extra', '备注', '说明', '附加信息'];
        $val = '';
        if (is_array($decoded)) {
            foreach ($keys as $k) {
                if (!array_key_exists($k, $decoded)) continue;
                $v = $decoded[$k];
                if (is_string($v)) { $val = $v; break; }
                if (is_scalar($v)) { $val = (string)$v; break; }
                if (is_array($v)) {
                    $parts = [];
                    foreach ($v as $x) {
                        if (is_scalar($x)) { $t = trim((string)$x); if ($t !== '') $parts[] = $t; }
                    }
                    if ($parts) { $val = implode('；', $parts); break; }
                }
            }
        }
        if (trim($val) === '') {
            $val = self::extractJsonStringField((string)$raw, $keys);
        }
        $val = trim(preg_replace('/\s+/u', ' ', strip_tags($val)));
        if ($val === '') return '';
        if (mb_strlen($val) > 500) $val = mb_substr($val, 0, 500) . '…';
        return $val;
    }

    /**
     * 从模型输出里提取识别文本（绝不截断正文）。
     *
     * 模型经常不严格按 JSON 返回：代码块围栏、字符串里夹未转义换行/引号/特殊符号，
     * 这些都会让 json_decode 整体失败；这里兼容严格 JSON → 修复后 JSON →
     * 宽松扫描 "text" 字段（遇到后续 "message" 字段也能正确截断） → 裸文本。
     */
    private static function extractRecognizedText(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') return '';
        $j = self::decodeJsonLoose($s);
        if (is_array($j)) {
            if (isset($j['text']) && is_string($j['text'])) return trim($j['text']);
            if (isset($j['content']) && is_string($j['content'])) return trim($j['content']);
        }
        $field = self::extractJsonStringField($s, ['text', 'content']);
        if ($field !== '') return $field;

        // 裸文本：去掉代码块围栏与首尾包裹的引号
        $s = preg_replace('/^```[a-zA-Z0-9_-]*\s*/', '', $s);
        $s = preg_replace('/\s*```$/', '', (string)$s);
        return trim((string)$s, " \t\n\r\0\x0B\"'");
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
        try {
            $safety = self::curlSafetyOptions($endpoint);
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'AI 接口地址不合规：' . $e->getMessage()];
        }
        @set_time_limit(0);
        $ch = curl_init($endpoint);
        $streaming = self::streamBegin();
        $lastBeat = microtime(true);
        // 不能用 array_merge：会把 CURLOPT_* 整数键重排为 0/1/2...，PHP 8 下直接抛 ValueError → HTTP 500
        $opts = $safety + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => 'ListenWrite/' . (defined('LW_WEB_VERSION') ? LW_WEB_VERSION : '2'),
        ];
        if ($streaming) {
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_XFERINFOFUNCTION] = function ($ch, $dlTotal, $dlNow, $ulTotal, $ulNow) use (&$lastBeat) {
                if (microtime(true) - $lastBeat >= 1.5) {
                    self::streamBeat();
                    $lastBeat = microtime(true);
                }
                return 0;
            };
        }
        curl_setopt_array($ch, $opts);
        $response  = curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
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
            } elseif (is_string($response) && trim($response) !== '') {
                $snippet = trim(preg_replace('/\s+/', ' ', strip_tags($response)));
                if ($snippet !== '') $msg .= '（返回：' . mb_substr($snippet, 0, 140) . '）';
            }
            if ($httpCode >= 500) $msg .= '（这是 AI 服务商返回的 5xx，不是本机或内网穿透故障，可稍后重试）';
            return ['success' => false, 'error' => mb_substr($msg, 0, 360)];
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
