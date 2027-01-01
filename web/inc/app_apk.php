<?php
/**
 * APP 安装包（双架构）公共逻辑。
 *
 * 2.6.4：
 *   - 管理后台按 ABI 分别上传：arm64-v8a（主流手机）与 armeabi-v7a（32 位旧机）；
 *   - 下载页优先提供管理员上传的本地包，未上传的架构回退到 GitHub apk-latest；
 *   - 兼容旧版单文件上传（app_versions.json 的 apk 字段 + apk/listenwrite-release.apk），
 *     自动归入 arm64-v8a 槽位。
 *
 * 目录约定：
 *   web/apk/listenwrite-arm64-v8a.apk
 *   web/apk/listenwrite-armeabi-v7a.apk
 *   web/apk/listenwrite-release.apk（旧版单文件，兼容保留）
 */

if (!function_exists('appApkAbis')) {
    /** @return array<string, array<string, mixed>> 按 ABI 定义的槽位信息 */
    function appApkAbis(): array
    {
        return [
            'arm64-v8a' => [
                'abi' => 'arm64-v8a',
                'title' => 'arm64 版',
                'short' => 'arm64 版',
                'badge' => '推荐',
                'badge_class' => 'is-rec',
                'desc' => '大多数安卓手机（64 位）',
                'file' => 'listenwrite-arm64-v8a.apk',
                'github_asset' => 'app-arm64-v8a-release.apk',
                'legacy_allowed' => true,
            ],
            'armeabi-v7a' => [
                'abi' => 'armeabi-v7a',
                'title' => 'armeabi-v7a 版',
                'short' => 'armeabi-v7a 版',
                'badge' => '兼容旧机',
                'badge_class' => 'is-old',
                'desc' => '较旧的 32 位安卓手机',
                'file' => 'listenwrite-armeabi-v7a.apk',
                'github_asset' => 'app-armeabi-v7a-release.apk',
                'legacy_allowed' => false,
            ],
        ];
    }
}

if (!function_exists('appApkRepo')) {
    function appApkRepo(): string
    {
        return 'CH-Hu-Bill/MoXie';
    }
}

if (!function_exists('appApkGithubReleasesUrl')) {
    function appApkGithubReleasesUrl(): string
    {
        return 'https://github.com/' . appApkRepo() . '/releases';
    }
}

if (!function_exists('appApkGithubReleaseUrl')) {
    function appApkGithubReleaseUrl(): string
    {
        return 'https://github.com/' . appApkRepo() . '/releases/tag/apk-latest';
    }
}

if (!function_exists('appApkGithubDownloadUrl')) {
    function appApkGithubDownloadUrl(string $abi): string
    {
        $defs = appApkAbis();
        if (!isset($defs[$abi])) return appApkGithubReleaseUrl();
        return 'https://github.com/' . appApkRepo() . '/releases/download/apk-latest/'
            . rawurlencode((string)$defs[$abi]['github_asset']);
    }
}

if (!function_exists('appApkFormatBytes')) {
    function appApkFormatBytes($bytes): string
    {
        $bytes = (int)$bytes;
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
        return round($bytes / 1048576, 1) . ' MB';
    }
}

if (!function_exists('appApkDir')) {
    /** 安装包目录（默认 web/apk，可传入临时目录做单元测试） */
    function appApkDir(?string $webDir = null): string
    {
        $base = $webDir !== null ? rtrim($webDir, "/\\") : dirname(__DIR__);
        return $base . DIRECTORY_SEPARATOR . 'apk';
    }
}

if (!function_exists('appApkSafeBasename')) {
    /** 只接受安全的单层文件名，防止 JSON 被篡改后拼出目录穿越路径 */
    function appApkSafeBasename(string $name, string $fallback = ''): string
    {
        $name = basename(str_replace('\\', '/', $name));
        if ($name === '' || $name === '.' || $name === '..') return $fallback;
        if (!preg_match('/\A[A-Za-z0-9._-]{1,80}\z/D', $name)) return $fallback;
        return $name;
    }
}

if (!function_exists('appApkDownloadName')) {
    /** 下载时展示给用户的文件名（如 ListenWrite-v2.5.3-arm64-v8a.apk） */
    function appApkDownloadName(string $version, string $abi): string
    {
        $version = (string)preg_replace('/[^0-9A-Za-z._-]/', '', $version);
        if ($version === '') $version = 'latest';
        $abi = (string)preg_replace('/[^0-9A-Za-z._-]/', '', $abi);
        if ($abi === '') $abi = 'universal';
        return 'ListenWrite-v' . $version . '-' . $abi . '.apk';
    }
}

if (!function_exists('appApkLatestNotes')) {
    /** 当前最新发布版本的更新说明（上传 APK 时自动关联） */
    function appApkLatestNotes(array $versionData): string
    {
        $latest = trim((string)($versionData['latest'] ?? ''));
        if ($latest !== '') {
            foreach (($versionData['history'] ?? []) as $row) {
                if (is_array($row) && (string)($row['version'] ?? '') === $latest) {
                    return (string)($row['notes'] ?? '');
                }
            }
        }
        return '';
    }
}

if (!function_exists('appApkResolve')) {
    /**
     * 计算每个 ABI 当前实际提供给下载页的安装包信息。
     *
     * 优先级：本架构管理员上传（apk_variants[abi]） > 旧版单文件（仅 arm64） > GitHub apk-latest。
     * 元数据存在但对应文件找不到时，视为未上传并回退，避免下载页出现死链。
     *
     * @return array<string, array<string, mixed>>
     */
    function appApkResolve(array $versionData, ?string $apkDir = null): array
    {
        $apkDir = $apkDir ?? appApkDir();
        $defs = appApkAbis();
        $latest = trim((string)($versionData['latest'] ?? ''));
        $variants = (isset($versionData['apk_variants']) && is_array($versionData['apk_variants']))
            ? $versionData['apk_variants'] : [];
        $legacy = (isset($versionData['apk']) && is_array($versionData['apk'])) ? $versionData['apk'] : null;
        $out = [];

        foreach ($defs as $abi => $def) {
            $rawVariant = $variants[$abi] ?? null;
            $local = null;

            if (is_array($rawVariant)) {
                $file = appApkSafeBasename((string)($rawVariant['file'] ?? ''), (string)$def['file']);
                if ($file === '') $file = (string)$def['file'];
                $path = $apkDir . DIRECTORY_SEPARATOR . $file;
                if (is_file($path)) {
                    $size = (int)($rawVariant['size'] ?? 0);
                    if ($size <= 0) $size = (int)@filesize($path);
                    $version = trim((string)($rawVariant['version'] ?? ''));
                    if ($version === '') $version = $latest;
                    $orig = trim((string)($rawVariant['original_name'] ?? ''));
                    $local = [
                        'abi' => $abi,
                        'source' => 'local',
                        'legacy' => false,
                        'file' => $file,
                        'path' => $path,
                        'url' => 'apk/' . rawurlencode($file),
                        'size' => $size,
                        'size_human' => appApkFormatBytes($size),
                        'version' => $version,
                        'notes' => (string)($rawVariant['notes'] ?? ''),
                        'uploaded_at' => (string)($rawVariant['uploaded_at'] ?? ''),
                        'original_name' => $orig !== '' ? $orig : $file,
                        'sha256' => (string)($rawVariant['sha256'] ?? ''),
                        'title' => (string)$def['title'],
                        'short' => (string)$def['short'],
                        'badge' => (string)$def['badge'],
                        'badge_class' => (string)$def['badge_class'],
                        'desc' => (string)$def['desc'],
                        'download_name' => appApkDownloadName($version, $abi),
                    ];
                }
            }

            // 旧版单文件上传：仅当该架构没有新槽位记录时，自动归入 arm64-v8a
            if ($local === null && !is_array($rawVariant) && !empty($def['legacy_allowed']) && $legacy !== null) {
                $legacyFile = appApkSafeBasename((string)($legacy['url'] ?? ''), 'listenwrite-release.apk');
                if ($legacyFile === '') $legacyFile = 'listenwrite-release.apk';
                $path = $apkDir . DIRECTORY_SEPARATOR . $legacyFile;
                if (is_file($path)) {
                    $size = (int)($legacy['size'] ?? 0);
                    if ($size <= 0) $size = (int)@filesize($path);
                    $version = trim((string)($legacy['version'] ?? ''));
                    if ($version === '') $version = $latest;
                    $orig = trim((string)($legacy['original_name'] ?? ''));
                    $local = [
                        'abi' => $abi,
                        'source' => 'local',
                        'legacy' => true,
                        'file' => $legacyFile,
                        'path' => $path,
                        'url' => 'apk/' . rawurlencode($legacyFile),
                        'size' => $size,
                        'size_human' => appApkFormatBytes($size),
                        'version' => $version,
                        'notes' => (string)($legacy['notes'] ?? ''),
                        'uploaded_at' => (string)($legacy['uploaded_at'] ?? ''),
                        'original_name' => $orig !== '' ? $orig : $legacyFile,
                        'sha256' => '',
                        'title' => (string)$def['title'],
                        'short' => (string)$def['short'],
                        'badge' => (string)$def['badge'],
                        'badge_class' => (string)$def['badge_class'],
                        'desc' => (string)$def['desc'],
                        'download_name' => appApkDownloadName($version, $abi),
                    ];
                }
            }

            if ($local !== null) {
                $out[$abi] = $local;
                continue;
            }

            $out[$abi] = [
                'abi' => $abi,
                'source' => 'github',
                'legacy' => false,
                'file' => (string)$def['github_asset'],
                'path' => '',
                'url' => appApkGithubDownloadUrl($abi),
                'size' => 0,
                'size_human' => '',
                'version' => $latest,
                'notes' => '',
                'uploaded_at' => '',
                'original_name' => (string)$def['github_asset'],
                'sha256' => '',
                'title' => (string)$def['title'],
                'short' => (string)$def['short'],
                'badge' => (string)$def['badge'],
                'badge_class' => (string)$def['badge_class'],
                'desc' => (string)$def['desc'],
                'download_name' => '',
            ];
        }

        return $out;
    }
}
