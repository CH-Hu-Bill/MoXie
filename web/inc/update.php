<?php
/**
 * Web 一键更新：GitHub Release 检查与校验解析。
 *
 * 只信任 CH-Hu-Bill/MoXie 的 web-v* Release 资产。
 */
require_once __DIR__ . '/version.php';

const LW_UPDATE_REPO = 'CH-Hu-Bill/MoXie';

/** 候选 CA 证书文件（按优先级）。Windows 便携 PHP 可能读不到默认 CA；更新包自带 cacert.pem。 */
function lwCaCandidates(): array {
    $list = [];
    $add = function ($p) use (&$list): void {
        if (!is_string($p) || trim($p) === '') return;
        $p = trim($p);
        if (is_file($p) && is_readable($p)) $list[] = $p;
    };
    $add(__DIR__ . '/cacert.pem');
    $add((string)ini_get('curl.cainfo'));
    $add((string)ini_get('openssl.cafile'));
    if (DIRECTORY_SEPARATOR === '\\') {
        $add((string)getenv('CURL_CA_BUNDLE'));
        $add((string)getenv('SSL_CERT_FILE'));
        $add('C:\\Windows\\System32\\curl-ca-bundle.crt');
        $add('C:\\Program Files\\Git\\mingw64\\ssl\\certs\\ca-bundle.crt');
        $add('C:\\Program Files\\Git\\mingw64\\etc\\ssl\\certs\\ca-bundle.crt');
    } else {
        $add('/etc/ssl/certs/ca-certificates.crt');
        $add('/etc/pki/tls/certs/ca-bundle.crt');
        $add('/etc/ssl/ca-bundle.pem');
    }
    return array_values(array_unique($list));
}

/** 向后兼容：返回首选 CA 文件。 */
function lwCaBundle(): ?string {
    $list = lwCaCandidates();
    return $list[0] ?? null;
}

/** 判断 curl 错误是否属于「证书校验失败」（可尝试其它 CA / 兼容回退）。 */
function lwIsSslVerifyError(int $errno, string $err): bool {
    if (in_array($errno, [51, 58, 60, 66, 77, 83, 90, 91], true)) return true;
    $msg = strtolower($err);
    return strpos($msg, 'ssl certificate') !== false
        || strpos($msg, 'certificate verify') !== false
        || strpos($msg, 'unable to get local issuer') !== false
        || strpos($msg, 'unable to verify') !== false
        || strpos($msg, 'openssl verify result') !== false
        || strpos($msg, 'ca bundle') !== false;
}

/**
 * GET 一个 HTTPS 地址（更新检查 / sha256 读取共用）。
 * 依次尝试候选 CA；若全部因证书校验失败，则用兼容模式（跳过证书校验）再试一次，
 * 避免 Windows 便携 PHP 找不到系统 CA 时后台更新完全不可用。
 *
 * @return array{body:string|false,code:int,err:string,errno:int,ssl_fallback:bool}
 */
function lwCurlGet(string $url, array $headers = [], int $timeout = 20): array {
    $base = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(12, $timeout),
        CURLOPT_USERAGENT => 'ListenWrite/' . LW_WEB_VERSION,
        CURLOPT_HTTPHEADER => $headers,
    ];
    $last = ['body' => false, 'code' => 0, 'err' => '', 'errno' => 0, 'ssl_fallback' => false];
    $candidates = lwCaCandidates();
    $tries = $candidates ? $candidates : [null];
    foreach ($tries as $ca) {
        $ch = curl_init($url);
        $opts = $base;
        if ($ca !== null) $opts[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = (int)curl_errno($ch);
        $err = (string)curl_error($ch);
        curl_close($ch);
        $last = ['body' => $body, 'code' => $code, 'err' => $err, 'errno' => $errno, 'ssl_fallback' => false];
        if ($body !== false && $code > 0) return $last;
        if (!lwIsSslVerifyError($errno, $err)) return $last;
    }
    $ch = curl_init($url);
    $opts = $base;
    $opts[CURLOPT_SSL_VERIFYPEER] = false;
    $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = (int)curl_errno($ch);
    $err = (string)curl_error($ch);
    curl_close($ch);
    if ($body !== false && $code > 0) {
        return ['body' => $body, 'code' => $code, 'err' => $err, 'errno' => $errno, 'ssl_fallback' => true];
    }
    if ($last['err'] === '') $last = ['body' => $body, 'code' => $code, 'err' => $err, 'errno' => $errno, 'ssl_fallback' => false];
    return $last;
}

/** GitHub 只读 Token（可选）：用于避免匿名 API 60 次/小时限流导致的 403。 */
function lwGithubToken(): string {
    $env = getenv('GITHUB_TOKEN');
    if ($env === false || $env === '') $env = getenv('LW_GITHUB_TOKEN');
    if ($env !== false && $env !== '') return trim((string)$env);
    $file = __DIR__ . '/config.php';
    if (!is_file($file)) return '';
    try {
        $config = require $file;
    } catch (Throwable $e) {
        return '';
    }
    return is_array($config) ? trim((string)($config['github_token'] ?? '')) : '';
}

function lwIsAllowedAssetUrl(string $url): bool {
    $parts = parse_url($url);
    if (!is_array($parts)) return false;
    if (($parts['scheme'] ?? '') !== 'https') return false;
    if (($parts['host'] ?? '') !== 'github.com') return false;
    $path = (string)($parts['path'] ?? '');
    return strpos($path, '/CH-Hu-Bill/MoXie/releases/download/web-v') === 0;
}

function lwParseSha256(string $text): ?string {
    if (preg_match('/\b([a-f0-9]{64})\b/i', $text, $m)) return strtolower($m[1]);
    return null;
}

/**
 * 从 GitHub release JSON 提取 web 更新信息；不符合规则返回 null。
 *
 * @return array{version:string,tag:string,zip_url:string,sha_url:string,notes:string,published_at:string}|null
 */
function lwParseWebRelease(array $release): ?array {
    $tag = (string)($release['tag_name'] ?? '');
    if (strpos($tag, 'web-v') !== 0) return null;
    if (!empty($release['draft']) || !empty($release['prerelease'])) return null;
    $version = substr($tag, 5);
    if (!preg_match('/\A\d+\.\d+\.\d+\z/', $version)) return null;
    $zipUrl = null;
    $shaUrl = null;
    foreach (($release['assets'] ?? []) as $asset) {
        $name = (string)($asset['name'] ?? '');
        $url = (string)($asset['browser_download_url'] ?? '');
        if (!lwIsAllowedAssetUrl($url)) continue;
        if (substr($name, -4) === '.zip') $zipUrl = $url;
        if (substr($name, -7) === '.sha256') $shaUrl = $url;
    }
    if ($zipUrl === null || $shaUrl === null) return null;
    return [
        'version' => $version,
        'tag' => $tag,
        'zip_url' => $zipUrl,
        'sha_url' => $shaUrl,
        'notes' => (string)($release['body'] ?? ''),
        'published_at' => (string)($release['published_at'] ?? ''),
    ];
}

/**
 * 查询 GitHub 最新 web-v* release。
 *
 * @return array{ok:bool,current:string,latest:?string,has_update:bool,release:?array,error:string}
 */
function lwCheckWebUpdate(): array {
    $result = [
        'ok' => false,
        'current' => LW_WEB_VERSION,
        'latest' => null,
        'has_update' => false,
        'release' => null,
        'error' => '',
        'ssl_fallback' => false,
    ];
    if (!function_exists('curl_init')) {
        $result['error'] = 'PHP 未启用 curl';
        return $result;
    }
    $url = 'https://api.github.com/repos/' . LW_UPDATE_REPO . '/releases?per_page=30';
    $headers = ['Accept: application/vnd.github+json'];
    $githubToken = lwGithubToken();
    if ($githubToken !== '') $headers[] = 'Authorization: Bearer ' . $githubToken;
    $resp = lwCurlGet($url, $headers, 20);
    $body = $resp['body'];
    $code = $resp['code'];
    $err = $resp['err'];
    $result['ssl_fallback'] = !empty($resp['ssl_fallback']);
    if ($body === false || $code !== 200) {
        $detail = '';
        if (is_string($body) && $body !== '') {
            $j = json_decode($body, true);
            if (is_array($j) && isset($j['message'])) $detail = '：' . $j['message'];
        }
        if ($code === 403) {
            $result['error'] = 'GitHub API 403（可能是 API 限流）。请在 web/inc/config.php 配置只读 github_token 后重试' . $detail;
        } else {
            $result['error'] = $err !== '' ? $err : ('GitHub API HTTP ' . $code . $detail);
        }
        return $result;
    }
    $releases = json_decode((string)$body, true);
    if (!is_array($releases)) {
        $result['error'] = 'GitHub 返回格式错误';
        return $result;
    }
    $best = null;
    foreach ($releases as $rel) {
        if (!is_array($rel)) continue;
        $parsed = lwParseWebRelease($rel);
        if ($parsed === null) continue;
        if ($best === null || version_compare($parsed['version'], $best['version'], '>')) {
            $best = $parsed;
        }
    }
    if ($best === null) {
        $result['error'] = '未找到可用的 web-v* Release';
        return $result;
    }
    $result['ok'] = true;
    $result['latest'] = $best['version'];
    $result['has_update'] = version_compare($best['version'], LW_WEB_VERSION, '>');
    $result['release'] = $best;
    return $result;
}
