<?php
/**
 * 后台更新检查回归：
 *   - 证书校验错误分类（Windows 便携 PHP 常见 unable to get local issuer certificate）
 *   - 真实调用 GitHub API 检查最新 web-v* 版本（Windows 云测试里跑，确保 CA 回退逻辑可用）
 *
 * 用法：php tests/update_check_test.php
 */
require dirname(__DIR__) . '/web/inc/update.php';

function lwTestFail(string $msg): void {
    fwrite(STDERR, "FAIL: $msg\n");
    exit(1);
}

if (!lwIsSslVerifyError(60, 'SSL certificate problem: unable to get local issuer certificate')) {
    lwTestFail('未能识别经典证书校验错误（curl error 60）');
}
if (!lwIsSslVerifyError(0, 'SSL certificate OpenSSL verify result: unable to get local issuer certificate (20)')) {
    lwTestFail('未能识别 OpenSSL verify result (20) 错误文本');
}
if (lwIsSslVerifyError(7, 'Could not connect to server')) {
    lwTestFail('普通网络错误不应被误判为证书错误');
}
if (!function_exists('lwCurlGet')) {
    lwTestFail('缺少 lwCurlGet 通用请求函数');
}

$r = lwCheckWebUpdate();
if (empty($r['ok'])) {
    lwTestFail('检查更新失败：' . ($r['error'] ?? '未知错误'));
}
if (empty($r['latest']) || !preg_match('/\A\d+\.\d+\.\d+\z/', (string)$r['latest'])) {
    lwTestFail('最新版本号解析异常：' . json_encode($r['latest']));
}
echo "update check ok: current v{$r['current']}, latest v{$r['latest']}, ssl_fallback=" . (!empty($r['ssl_fallback']) ? '1' : '0') . "\n";
