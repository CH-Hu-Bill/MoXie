<?php

/** 判断会话密钥是否弱/占位（VULN-02） */
function lwAppSecretWeak(string $secret): bool {
    if (strlen($secret) < 32) return true;
    if (preg_match('/replace[-_ ]?with|placeholder|changeme|change[-_ ]?me|your[-_ ]?(app[-_ ]?)?secret|example|test1234/i', $secret)) return true;
    if (count(array_unique(str_split($secret))) < 8) return true;
    return false;
}

/** 原子写回 config.php 的新 app_secret；保留其余配置 */
function lwPersistAppSecret(string $newSecret): bool {
    $file = __DIR__ . '/config.php';
    if (!is_file($file) || !is_writable($file)) return false;
    $raw = @include $file;
    if (!is_array($raw)) return false;
    $raw['app_secret'] = $newSecret;
    $php = "<?php
/**
 * 全局配置（app_secret 已自动更换为随机密钥；请勿提交/泄露本文件）
 */
return " . var_export($raw, true) . ";
";
    $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $php) === false) { @unlink($tmp); return false; }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    if (function_exists('opcache_invalidate')) { @opcache_invalidate($file, true); }
    return true;
}

function appSecret() {
    static $secret;
    if ($secret !== null) return $secret;

    $env = getenv('APP_SECRET');
    if ($env !== false && $env !== '') {
        if (lwAppSecretWeak((string)$env)) {
            throw new RuntimeException('APP_SECRET 会话密钥过弱，请设置至少 32 位高熵随机值。');
        }
        $secret = (string)$env;
        return $secret;
    }
    $config = require __DIR__ . '/config.php';
    $secret = (string)($config['app_secret'] ?? '');
    if (!lwAppSecretWeak($secret)) return $secret;

    // 占位/弱密钥：自动生成 CSPRNG 密钥写回 config.php（并发加锁，只写一次）。
    // 更换后旧班级 Cookie 与旧会话签名自然失效，需要重新验证口令。
    $dataDir = dirname(__DIR__) . '/data';
    if (!is_dir($dataDir)) @mkdir($dataDir, 0750, true);
    $fp = @fopen($dataDir . '/.app_secret.lock', 'c');
    if ($fp) @flock($fp, LOCK_EX);
    $latest = @include __DIR__ . '/config.php';
    $cur = is_array($latest) ? (string)($latest['app_secret'] ?? '') : '';
    if (!lwAppSecretWeak($cur)) {
        $secret = $cur;
    } else {
        $fresh = bin2hex(random_bytes(32));
        if (lwPersistAppSecret($fresh)) {
            $secret = $fresh;
        } else {
            if ($fp) { @flock($fp, LOCK_UN); @fclose($fp); }
            throw new RuntimeException('会话密钥未配置或过弱，且 config.php 不可写：请手动设置至少 32 位随机 app_secret。');
        }
    }
    if ($fp) { @flock($fp, LOCK_UN); @fclose($fp); }
    return $secret;
}

/**
 * 可信反向代理/隧道地址。只信任这些来源发来的 X-Forwarded-* 头。
 * 默认只信任本机（Caddy/Nginx/cloudflared 通常从 127.0.0.1 转发）。
 *
 * @return string[]
 */
function lwTrustedProxies(): array {
    static $proxies = null;
    if ($proxies !== null) return $proxies;
    $file = __DIR__ . '/config.php';
    $config = is_file($file) ? require $file : [];
    $value = $config['trusted_proxies'] ?? ['127.0.0.1', '::1'];
    $proxies = is_array($value) ? array_values(array_filter(array_map('strval', $value))) : [];
    return $proxies;
}

function isHttpsRequest() {
    if ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)) {
        return true;
    }
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote !== '' && in_array($remote, lwTrustedProxies(), true)) {
        $proto = (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($proto !== '' && strtolower(trim(explode(',', $proto)[0])) === 'https') {
            return true;
        }
    }
    return false;
}

/**
 * 当前请求的站点根地址（不带末尾斜杠）。
 * HTTPS 反向代理/隧道下用可信的 X-Forwarded-Host 生成绝对 URL，避免混合内容。
 */
function lwBaseUrl(): string {
    $scheme = isHttpsRequest() ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote !== '' && in_array($remote, lwTrustedProxies(), true)) {
        $fwdHost = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? '');
        if ($fwdHost !== '') $host = trim(explode(',', $fwdHost)[0]);
    }
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);
    if ($host === '') $host = 'localhost';
    return $scheme . '://' . $host;
}

/**
 * 计算允许的 CORS Origin；空列表表示只允许同源。
 *
 * @param string $origin 请求 Origin
 * @param string[] $allowedOrigins 配置
 * @return string|null
 */
function lwAllowedOrigin(string $origin, array $allowedOrigins): ?string {
    if ($origin === '') return null;
    if (in_array('*', $allowedOrigins, true)) return '*';
    return in_array($origin, $allowedOrigins, true) ? $origin : null;
}

/**
 * 统一的会话启动：严格模式 + HttpOnly/SameSite/Secure。
 */
function lwStartSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function base64UrlEncode($value) {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode($value) {
    $padding = strlen($value) % 4;
    if ($padding) $value .= str_repeat('=', 4 - $padding);
    return base64_decode(strtr($value, '-_', '+/'), true);
}

function classAuthCookieName($classId) {
    return 'class_auth_' . $classId;
}

function setSecureCookie($name, $value, $expires) {
    return setcookie($name, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function setClassAuthCookie($classId, $authVersion, $expires = null) {
    $expires = $expires ?: time() + 86400 * 365;
    $payload = base64UrlEncode(json_encode([
        'class_id' => (string) $classId,
        'auth_version' => (int) $authVersion,
        'exp' => $expires,
    ]));
    $signature = base64UrlEncode(hash_hmac('sha256', $payload, appSecret(), true));
    return setSecureCookie(classAuthCookieName($classId), $payload . '.' . $signature, $expires);
}

function isClassAuthenticated($classId, $class) {
    // 严格闭环：即使旧班级没有口令哈希，也必须携带有效签名 Cookie（不再默认放行）
    $rawCookie = $_COOKIE[classAuthCookieName($classId)] ?? '';
    if (!is_scalar($rawCookie)) return false;
    $cookie = (string)$rawCookie;
    $parts = explode('.', $cookie, 2);
    if (count($parts) !== 2) return false;
    $expected = base64UrlEncode(hash_hmac('sha256', $parts[0], appSecret(), true));
    if (!hash_equals($expected, $parts[1])) return false;
    $decoded = base64UrlDecode($parts[0]);
    $payload = $decoded === false ? null : json_decode($decoded, true);
    return is_array($payload)
        && isset($payload['class_id'], $payload['auth_version'], $payload['exp'])
        && (string) $payload['class_id'] === (string) $classId
        && (int) $payload['auth_version'] === (int) ($class['auth_version'] ?? 1)
        && (int) $payload['exp'] >= time();
}

function requireClassAuth($classId, $class) {
    if (!isClassAuthenticated($classId, $class)) {
        header('Location: index.php?need_auth=' . rawurlencode($classId));
        exit;
    }
}

function ensureSecuritySession() {
    if (session_status() !== PHP_SESSION_ACTIVE) lwStartSession();
}

function csrfToken() {
    ensureSecuritySession();
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token) {
    ensureSecuritySession();
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * 媒体签名（2.5.0 严格班级闭环）：
 * upload.php / video_thumb.php / pronunciation.php 不再接受匿名直链；
 * 服务端为每个媒体生成绑定「班级+类型+资源」的 HMAC 签名（不可枚举、稳定以利缓存），
 * 同时仍接受班级登录 Cookie 与 APP Bearer 令牌（校验班级归属）。
 */
function lwMediaSignature(string $classId, string $kind, string $resource): string {
    $payload = 'media|' . $kind . '|' . $classId . '|' . $resource;
    return base64UrlEncode(hash_hmac('sha256', $payload, appSecret(), true));
}

function lwVerifyMediaRequest(string $classId, string $kind, string $resource): bool {
    $sig = $_GET['sig'] ?? '';
    if (!is_string($sig) || $sig === '') return false;
    return hash_equals(lwMediaSignature($classId, $kind, $resource), $sig);
}

/** 读取媒体请求的签名参数并生成带 sig 的查询串片段 */
function lwMediaSigQuery(string $classId, string $kind, string $resource): string {
    return 'sig=' . rawurlencode(lwMediaSignature($classId, $kind, $resource));
}

/** 统一媒体地址生成（相对路径；APP/Web 通用） */
function lwMediaUrl(string $classId, string $file, string $kind = 'upload', string $wordId = ''): string {
    if ($kind === 'vthumb') {
        return 'video_thumb.php?class_id=' . rawurlencode($classId) . '&file=' . rawurlencode($file)
            . '&' . lwMediaSigQuery($classId, 'vthumb', $file);
    }
    if ($kind === 'pron') {
        $res = $wordId . '/' . $file;
        return 'pronunciation.php?class_id=' . rawurlencode($classId) . '&word_id=' . rawurlencode($wordId)
            . '&file=' . rawurlencode($file) . '&' . lwMediaSigQuery($classId, 'pron', $res);
    }
    return 'upload.php?class_id=' . rawurlencode($classId) . '&file=' . rawurlencode($file)
        . '&' . lwMediaSigQuery($classId, 'upload', $file);
}

/** 把已生成的 upload.php / video_thumb.php / pronunciation.php 相对地址补上签名（若尚未带 sig） */
function lwSignMediaPath(string $url, string $classId): string {
    if ($url === '' || str_contains($url, 'sig=')) return $url;
    $parts = parse_url($url);
    if (!is_array($parts)) return $url;
    $path = basename((string)($parts['path'] ?? ''));
    parse_str((string)($parts['query'] ?? ''), $q);
    $file = (string)($q['file'] ?? '');
    if ($file === '') return $url;
    if ($path === 'upload.php') {
        $kind = 'upload'; $res = $file;
    } elseif ($path === 'video_thumb.php') {
        $kind = 'vthumb'; $res = $file;
    } elseif ($path === 'pronunciation.php') {
        $kind = 'pron'; $res = (string)($q['word_id'] ?? '') . '/' . $file;
    } else {
        return $url;
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . lwMediaSigQuery($classId, $kind, $res);
}

/** APP Bearer 令牌是否可读该班级媒体（校验令牌、用户绑定、班级版本） */
function lwAppTokenAllowsClass(string $classId, array $class): bool {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+([^\s]+)$/i', trim((string)$header), $m)) return false;
    $token = $m[1];
    if (strlen($token) < 32 || strlen($token) > 200) return false;
    $tokens = Database::getTokens();
    $rec = $tokens['tokens'][hash('sha256', $token)] ?? null;
    if (!is_array($rec) || (int)($rec['expires_at'] ?? 0) <= time()) return false;
    $user = Database::getUser((string)($rec['user_id'] ?? ''));
    if (!is_array($user)) return false;
    if (!in_array($classId, $user['class_ids'] ?? [], true)) return false;
    $current = array_key_exists('auth_version', $class)
        ? 'v:' . (string)$class['auth_version']
        : 'p:' . hash('sha256', (string)($class['password_hash'] ?? ''));
    $stored = $user['class_auth_versions'][$classId] ?? null;
    return is_string($stored) && hash_equals($current, $stored);
}

/** 媒体访问统一判定：班级登录 Cookie / 媒体签名 / APP 令牌，三选一 */
function lwMediaAccessAllowed(string $classId, array $class, string $kind, string $resource): bool {
    if (isClassAuthenticated($classId, $class)) return true;
    if (lwVerifyMediaRequest($classId, $kind, $resource)) return true;
    if (lwAppTokenAllowsClass($classId, $class)) return true;
    return false;
}

function lwRequireMediaAccess(string $classId, array $class, string $kind, string $resource): void {
    if (lwMediaAccessAllowed($classId, $class, $kind, $resource)) return;
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'error' => '无权访问该班级媒体，请先通过班级验证或重新登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

function requireCsrf() {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'error' => '请求已过期，请刷新页面重试']);
        exit;
    }
}
