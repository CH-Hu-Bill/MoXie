<?php
/**
 * 上传限制自适应（Web 分片上传 / APP 客户端共用）。
 *
 * 问题背景：PHP 默认 upload_max_filesize=2M、post_max_size=8M。
 * 之前前后端都写死 8MB 分片，而一个 8MB 文件 + multipart 边界 > post_max_size，
 * PHP 会直接丢弃整个 $_POST/$_FILES，接口只看到“缺少 action 参数”；
 * 2MB 以上的单文件直传也会被 upload_max_filesize 拒绝。
 *
 * 这里根据当前 php.ini 的实际上限计算安全的「单片大小」与「单次直传上限」：
 * - 正式部署（如 Windows 一键包 300M/310M）仍使用 8MB 分片，性能不变；
 * - 默认 php.ini（2M/8M）自动降到 ~1.9MB，任何部署都能上传成功。
 */

/** 解析 php.ini 的简写字节值（8M / 300M / 1G / 0=不限） */
function lwIniBytes($value): int
{
    $value = trim((string)$value);
    if ($value === '') return 0;
    $unit = strtolower(substr($value, -1));
    $num = (float)$value;
    if ($unit === 'g') $num *= 1024 * 1024 * 1024;
    elseif ($unit === 'm') $num *= 1024 * 1024;
    elseif ($unit === 'k') $num *= 1024;
    return (int)$num;
}

/**
 * 返回当前服务器可安全使用的上传限制。
 *
 * @return array{chunk:int,single:int,upload_max:int,post_max:int}
 *   chunk  : 分片上传单片最大字节数（保证单文件 < upload_max_filesize 且整包 < post_max_size）
 *   single : 单次 multipart 直传最大字节数
 *   upload_max / post_max : php.ini 原值解析结果（0 表示不限）
 */
function lwUploadLimits(): array
{
    $uploadMax = lwIniBytes(ini_get('upload_max_filesize'));
    $postMax = lwIniBytes(ini_get('post_max_size'));
    $maxTotal = 8 * 1024 * 1024;
    $overhead = 128 * 1024; // multipart 边界 + action/class_id/csrf 等字段余量

    $uploadForCalc = $uploadMax > 0 ? $uploadMax : PHP_INT_MAX;
    $postForCalc = $postMax > 0 ? $postMax : PHP_INT_MAX;

    $chunk = min($maxTotal, $uploadForCalc - 64 * 1024, $postForCalc - $overhead);
    if ($chunk < 64 * 1024) $chunk = 64 * 1024; // 极端小配置时兜底，正常 2M/8M 不会触发
    $single = min($uploadForCalc - 64 * 1024, $postForCalc - $overhead);
    if ($single < $chunk) $single = $chunk;

    return [
        'chunk' => (int)$chunk,
        'single' => (int)$single,
        'upload_max' => (int)$uploadMax,
        'post_max' => (int)$postMax,
    ];
}

/** POST 请求体是否超过 post_max_size（此时 PHP 会清空 $_POST/$_FILES） */
function lwPostBodyTooLarge(): bool
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') return false;
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postMax = lwIniBytes(ini_get('post_max_size'));
    return $len > 0 && $postMax > 0 && $len > $postMax;
}

/** 超过 post_max_size 时的可读错误信息（给 Web/APP 统一展示） */
function lwPostTooLargeMessage(): string
{
    return '上传内容超过服务器限制（post_max_size=' . (string)ini_get('post_max_size')
        . '），请联系管理员调大 php.ini 的 upload_max_filesize 与 post_max_size';
}
