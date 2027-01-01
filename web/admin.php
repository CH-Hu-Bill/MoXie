<?php
/**
 * 管理员页面 — 班级管理 + APP 版本发布
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/game_time.php';
require_once 'inc/version.php';
require_once 'inc/update_apply.php';
require_once 'inc/gallery_trash.php';
require_once 'inc/gallery_compress.php'; // 2.2.x：后台展示 ffmpeg/编码器能力
require_once 'inc/ratelimit.php';
require_once 'inc/api.php';
require_once 'inc/app_apk.php';
require_once 'inc/upload_limits.php';
// 后台页面一律禁止缓存：删除公告等操作后刷新必须拿到最新数据，
// 避免浏览器缓存导致"删了还在/改了没变"的错觉。
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$config = require 'inc/config.php';

/** 字节数 → 人类可读大小（如 35.2 MB） */
function self_FormatBytes($bytes) {
    $bytes = (int)$bytes;
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 1) . ' MB';
}
$adminPassword = (string)($config['admin_password'] ?? '');
$adminPasswordHash = (string)($config['admin_password_hash'] ?? '');
$sessionTtl = $config['admin_session_ttl'] ?? 1800;

lwStartSession();
if (empty($_SESSION['admin_csrf'])) $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['admin_csrf'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = reqPost('csrf_token');
    if ($submittedToken === '' || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403); exit('CSRF validation failed');
    }
}

/**
 * 管理端 AI 接口的致命错误兜底：PHP 超时/内存耗尽等致命错误发生时，
 * 原本 display_errors=Off 会返回空响应 → 前端只能显示“HTTP 500”。
 * 这里把致命错误转成 JSON 提示（并写 PHP 错误日志），便于管理员直接看到原因。
 */
function lwAdminAiJsonGuard(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    register_shutdown_function(function () {
        $err = error_get_last();
        if (!$err || !in_array((int)($err['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        $msg = trim((string)($err['message'] ?? '未知错误'));
        @error_log('[ListenWrite][admin-ai] ' . $msg . ' in ' . (string)($err['file'] ?? '') . ':' . (int)($err['line'] ?? 0));
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo "\n" . json_encode(['success' => false, 'error' => '服务器处理 AI 请求时发生错误：' . $msg . '（已写入 PHP 错误日志）'], JSON_UNESCAPED_UNICODE);
    });
}

$isAuthed = false;
if (!empty($_SESSION['admin_authed']) && !empty($_SESSION['admin_time'])) {
    if (time() - $_SESSION['admin_time'] < $sessionTtl) $isAuthed = true;
}

if (!$isAuthed && ($_POST['action'] ?? '') === 'admin_login') {
    $now = time();
    $failWindow = 600; // 10 分钟内累计
    $maxFailures = 10; // 10 次错误才临时封禁，避免误伤管理员（自 DoS）
    $failures = array_values(array_filter($_SESSION['admin_login_failures'] ?? [], function($t) use ($now, $failWindow) {
        return is_int($t) && $t > $now - $failWindow;
    }));
    $submittedPassword = (string)reqPost('password');
    $adminConfigured = $adminPasswordHash !== '' || $adminPassword !== '';
    $loginOk = $adminPasswordHash !== ''
        ? password_verify($submittedPassword, $adminPasswordHash)
        : ($adminPassword !== '' && hash_equals($adminPassword, $submittedPassword));
    // 跨会话/跨 Cookie 的 IP 限流：只对失败尝试计数，防止清 Cookie 绕过上面的 session 失败计数
    $loginIpAllowed = true;
    $loginRetry = 0;
    if (!$loginOk) {
        $loginIp = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        list($loginIpAllowed, $loginRetry) = RateLimiter::check('admin_login', $loginIp, 10, 600);
    }
    if (!$loginIpAllowed) {
        $loginError = '登录尝试过于频繁，请 ' . max(1, (int)$loginRetry) . ' 秒后再试';
    } elseif (count($failures) >= $maxFailures) {
        $_SESSION['admin_login_failures'] = $failures;
        $loginError = '登录失败次数过多，请10分钟后重试';
    } elseif (!$adminConfigured) {
        $loginError = '后台未配置管理员密码，请运行 scripts/rotate-secrets.php';
    } elseif ($loginOk) {
        session_regenerate_id(true);
        $_SESSION['admin_authed'] = true; $_SESSION['admin_time'] = $now;
        unset($_SESSION['admin_login_failures']);
        $isAuthed = true;
    } else {
        $failures[] = $now; $_SESSION['admin_login_failures'] = $failures;
        $loginError = '密码错误';
        // 渐进式延迟（0.3s 起，最多 2s），减缓暴力破解且不锁死合法管理员
        usleep(min(2000000, (int)count($failures) * 300000));
    }
}

if ($isAuthed && ($_POST['action'] ?? '') === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: admin.php'); exit;
}

if ($isAuthed && ($_POST['action'] ?? '') === 'check_web_update') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(lwCheckWebUpdate(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($isAuthed && ($_POST['action'] ?? '') === 'apply_web_update') {
    header('Content-Type: application/json; charset=UTF-8');
    @set_time_limit(0);
    @ignore_user_abort(true);
    $version = trim((string)reqPost('version'));
    $zipUrl = trim((string)reqPost('zip_url'));
    $shaUrl = trim((string)reqPost('sha_url'));
    if (!preg_match('/\A\d+\.\d+\.\d+\z/', $version) || !lwIsAllowedAssetUrl($zipUrl) || !lwIsAllowedAssetUrl($shaUrl)) {
        echo json_encode(['ok' => false, 'message' => '更新参数无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $result = lwApplyWebUpdate(['version' => $version, 'zip_url' => $zipUrl, 'sha_url' => $shaUrl]);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($isAuthed && ($_POST['action'] ?? '') === 'exit_maintenance') {
    header('Content-Type: application/json; charset=UTF-8');
    lwSetMaintenance(false);
    lwWriteUpdateStatus(['stage' => 'idle', 'message' => '已手动退出维护模式']);
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

$msg = '';
if ($isAuthed) {
    // 上传 APK 超过 post_max_size 时 PHP 会清空 $_POST/$_FILES，action 根本不会被识别
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && lwPostBodyTooLarge()) {
        $msg = lwPostTooLargeMessage();
    }
    $classes = Database::getClasses();

    // ===== 2.5.0：AI 配置（管理员按班级统一管理，班级设置页不再暴露密钥） =====
    $adminAiInput = function () use ($classes) {
        $cid = trim((string)reqPost('class_id'));
        if ($cid === '' || !isset($classes[$cid])) return ['error' => '请选择有效班级'];
        $provider = trim((string)reqPost('ai_provider'));
        if (!in_array($provider, ['openai', 'anthropic'], true)) return ['error' => '请选择接口协议'];
        $endpoint = trim((string)reqPost('ai_endpoint'));
        $endpoint = AIClient::normalizeEndpoint($provider, $endpoint);
        $check = AIClient::validateEndpointUrl($endpoint);
        if (!$check['ok']) return ['error' => (string)($check['error'] ?? '接口地址不合规')];
        $model = trim((string)reqPost('ai_model'));
        if (strlen($endpoint) > 500 || strlen($model) > 200) return ['error' => '输入内容过长'];
        $settings = Database::getSettings();
        $existing = is_array($settings['ai_' . $cid] ?? null) ? $settings['ai_' . $cid] : [];
        $key = trim((string)reqPost('ai_api_key'));
        if ($key === '') $key = trim((string)($existing['api_key'] ?? ''));
        if ($key === '') return ['error' => '请填写 API 密钥'];
        if (strlen($key) > 500) return ['error' => 'API 密钥过长'];
        return ['ok' => true, 'class_id' => $cid, 'provider' => $provider, 'endpoint' => $endpoint, 'api_key' => $key, 'model' => $model, 'existing' => $existing];
    };

    if (isset($_POST['action']) && $_POST['action'] === 'admin_save_ai') {
        header('Content-Type: application/json; charset=UTF-8');
        @set_time_limit(0);
        lwAdminAiJsonGuard();
        $in = $adminAiInput();
        if (!empty($in['error'])) { echo json_encode(['success' => false, 'error' => $in['error']], JSON_UNESCAPED_UNICODE); exit; }
        if ($in['model'] === '') { echo json_encode(['success' => false, 'error' => '请填写模型名'], JSON_UNESCAPED_UNICODE); exit; }
        // 2.5.3：视觉能力由管理员显式选择（yes/no），班级作业手写板据此提醒或禁用
        $vision = trim((string)reqPost('ai_vision'));
        if (!in_array($vision, ['yes', 'no'], true)) {
            echo json_encode(['success' => false, 'error' => '请选择该模型是否支持图片识别（视觉能力）'], JSON_UNESCAPED_UNICODE); exit;
        }
        $cid = $in['class_id'];
        $settings = Database::getSettings();
        if (!is_array($settings)) $settings = [];
        $settings['ai_' . $cid] = [
            'provider' => $in['provider'],
            'endpoint' => $in['endpoint'],
            'api_key'  => $in['api_key'],
            'model'    => $in['model'],
            'vision' => $vision,
            'vision_source' => 'manual',
            'vision_supported' => $vision === 'yes',
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        unset($settings['ai_vision_' . $cid]);
        if (!Database::saveSettings($settings)) {
            echo json_encode(['success' => false, 'error' => '保存失败：数据目录不可写'], JSON_UNESCAPED_UNICODE); exit;
        }
        echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE); exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'admin_ai_models') {
        header('Content-Type: application/json; charset=UTF-8');
        @set_time_limit(0);
        lwAdminAiJsonGuard();
        $in = $adminAiInput();
        if (!empty($in['error'])) { echo json_encode(['success' => false, 'error' => $in['error']], JSON_UNESCAPED_UNICODE); exit; }
        $res = AIClient::listModels(['provider' => $in['provider'], 'endpoint' => $in['endpoint'], 'api_key' => $in['api_key']]);
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'admin_ai_test') {
        header('Content-Type: application/json; charset=UTF-8');
        @set_time_limit(0);
        lwAdminAiJsonGuard();
        $in = $adminAiInput();
        if (!empty($in['error'])) { echo json_encode(['success' => false, 'error' => $in['error']], JSON_UNESCAPED_UNICODE); exit; }
        $model = trim((string)reqPost('ai_model'));
        if ($model === '') { echo json_encode(['success' => false, 'error' => '请先填写模型名'], JSON_UNESCAPED_UNICODE); exit; }
        $cfg = ['provider' => $in['provider'], 'endpoint' => $in['endpoint'], 'api_key' => $in['api_key'], 'model' => $model];
        $res = AIClient::testConfig($cfg);
        echo json_encode($res, JSON_UNESCAPED_UNICODE); exit;
    }

    // 2.5.4：视觉检测拆成独立短请求（30s 内返回）。内网穿透（尤其 HTTP 隧道）常把
    // “文本测试 + 视觉探测”串联的长请求在 60s 处直接截断成 500，拆分后每步都能及时返回。
    if (isset($_POST['action']) && $_POST['action'] === 'admin_ai_probe_vision') {
        header('Content-Type: application/json; charset=UTF-8');
        @set_time_limit(0);
        lwAdminAiJsonGuard();
        $in = $adminAiInput();
        if (!empty($in['error'])) { echo json_encode(['success' => false, 'error' => $in['error']], JSON_UNESCAPED_UNICODE); exit; }
        $model = trim((string)reqPost('ai_model'));
        if ($model === '') { echo json_encode(['success' => false, 'error' => '请先填写模型名'], JSON_UNESCAPED_UNICODE); exit; }
        $cfg = ['provider' => $in['provider'], 'endpoint' => $in['endpoint'], 'api_key' => $in['api_key'], 'model' => $model];
        $det = AIClient::detectVisionConfig($cfg, 30);
        $checked = !empty($det['success']);
        $supported = $checked && !empty($det['supported']);
        // 实测结果回写视觉三态（source=probe），供 APP/Web 手写识别判断
        if ($checked) {
            $settings = Database::getSettings();
            if (!is_array($settings)) $settings = [];
            if (is_array($settings['ai_' . $in['class_id']] ?? null)) {
                $settings['ai_' . $in['class_id']]['vision'] = $supported ? 'yes' : 'no';
                $settings['ai_' . $in['class_id']]['vision_source'] = 'probe';
                $settings['ai_' . $in['class_id']]['vision_supported'] = $supported;
                Database::saveSettings($settings);
            }
        }
        echo json_encode([
            'success' => true,
            'vision' => [
                'checked' => $checked,
                'supported' => $supported,
                'message' => $checked
                    ? ($supported ? '模型支持图片识别，作业手写板「AI 转文本」可用' : '模型不支持图片识别，作业手写板「AI 转文本」不可用')
                    : ('视觉检测未完成：' . (string)($det['error'] ?? '未知原因')),
            ],
        ], JSON_UNESCAPED_UNICODE); exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_class') {
        $delId = trim(reqPost('class_id'));
        $confirmName = trim(reqPost('confirm_name'));
        if (isset($classes[$delId]) && $confirmName === $classes[$delId]['name']) {
            $deleted = false;
            $classes = Database::update('classes.json', function($latest) use ($delId, $confirmName, &$deleted) {
                if (!isset($latest[$delId]) || ($latest[$delId]['name'] ?? '') !== $confirmName) return null;
                unset($latest[$delId]); $deleted = true; return $latest;
            });
            if ($deleted) {
                Database::validateClassId($delId);
                foreach (Database::getAllUserIds() as $uid) {
                    Database::updateUser($uid, function($data) use ($delId) {
                        $data['class_ids'] = array_values(array_filter($data['class_ids'] ?? [], function($id) use ($delId) { return (string)$id !== $delId; }));
                        unset($data['class_auth_versions'][$delId], $data['wrong_words'][$delId]);
                        if (isset($data['historian_classes']) && is_array($data['historian_classes'])) {
                            $data['historian_classes'] = array_values(array_filter($data['historian_classes'], function($id) use ($delId) { return (string)$id !== $delId; }));
                        }
                        return $data;
                    });
                }
                Database::update('settings.json', function($s) use ($delId) {
                    $suffix = '_' . $delId;
                    foreach (array_keys($s) as $k) if (substr((string)$k, -strlen($suffix)) === $suffix) unset($s[$k]);
                    return $s;
                });
                Database::deleteClassDataDir($delId);
                $msg = '班级已删除';
            } else { $msg = '班级已变更，删除取消'; }
        } else { $msg = '班级名不匹配，删除取消'; }
    }

    // ===== 2.6.0 用户管理（APP 账号）：删除用户 / 指定班级史官 =====
    if (isset($_POST['action']) && $_POST['action'] === 'delete_user') {
        $uid = trim((string)reqPost('user_id'));
        $target = preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $uid) ? Database::getUser($uid) : null;
        if ($target === null) {
            $msg = '用户不存在';
        } else {
            $uname = (string)($target['name'] ?? $uid);
            // 1) 撤销该用户全部登录令牌
            try {
                Database::updateTokens(function ($data) use ($uid) {
                    if (!isset($data['tokens']) || !is_array($data['tokens'])) return null;
                    $changed = false;
                    foreach ($data['tokens'] as $hash => $rec) {
                        if (is_array($rec) && (string)($rec['user_id'] ?? '') === $uid) { unset($data['tokens'][$hash]); $changed = true; }
                    }
                    return $changed ? $data : null;
                });
            } catch (Throwable $e) {}
            // 2) 每个班级：删除个人列传 + 清理该用户上传的发音（文件一并删除）
            foreach (Database::getClasses() as $cid => $c) {
                try { Database::deleteClassData($cid, 'personal_history_' . $uid); } catch (Throwable $e) {}
                try {
                    $pron = Database::getClassData($cid, 'pronunciations');
                    if (is_array($pron)) {
                        $pronChanged = false;
                        foreach ($pron as $wordId => $userMap) {
                            if (!is_array($userMap) || !isset($userMap[$uid])) continue;
                            $entry = $userMap[$uid];
                            $file = is_array($entry) ? (string)($entry['file'] ?? '') : '';
                            if ($file !== '' && preg_match('/\A[a-f0-9]{32}\.m4a\z/D', $file)) {
                                $p = Database::getClassDir($cid) . '/pronunciations/' . $wordId . '/' . $file;
                                if (is_file($p)) @unlink($p);
                            }
                            unset($pron[$wordId][$uid]);
                            if (empty($pron[$wordId])) {
                                $dir = Database::getClassDir($cid) . '/pronunciations/' . $wordId;
                                if (is_dir($dir)) { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); @rmdir($dir); }
                                unset($pron[$wordId]);
                            }
                            $pronChanged = true;
                        }
                        if ($pronChanged) Database::saveClassData($cid, 'pronunciations', $pron);
                    }
                } catch (Throwable $e) {}
            }
            // 3) 删除账号文件
            Database::deleteUser($uid);
            $msg = '用户「' . $uname . '」已删除（保留班级公共内容）';
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'set_historian') {
        $uid = trim((string)reqPost('user_id'));
        $target = preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $uid) ? Database::getUser($uid) : null;
        if ($target === null) {
            $msg = '用户不存在';
        } else {
            $raw = $_POST['historian_classes'] ?? [];
            if (!is_array($raw)) $raw = [];
            $selected = [];
            foreach ($raw as $cid) {
                $cid = trim((string)$cid);
                if ($cid !== '' && isset($classes[$cid]) && !in_array($cid, $selected, true)) $selected[] = $cid;
            }
            Database::updateUser($uid, function ($data) use ($selected) {
                $data['historian_classes'] = array_values($selected);
                return $data;
            });
            $uname = (string)($target['name'] ?? $uid);
            $msg = $selected
                ? '已更新「' . $uname . '」的史官职务（' . count($selected) . ' 个班级）'
                : '已取消「' . $uname . '」的全部史官职务';
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'reset_password') {
        $resetId = trim(reqPost('class_id'));
        $newPw = trim(reqPost('new_password'));
        if (isset($classes[$resetId]) && mb_strlen($newPw) >= 4 && preg_match('/^[a-zA-Z0-9]+$/', $newPw)) {
            $updated = false;
            $hash = password_hash($newPw, PASSWORD_DEFAULT);
            $classes = Database::update('classes.json', function($latest) use ($resetId, $hash, &$updated) {
                if (!isset($latest[$resetId])) return null;
                $latest[$resetId]['password_hash'] = $hash;
                $latest[$resetId]['auth_version'] = (int)($latest[$resetId]['auth_version'] ?? 1) + 1;
                $updated = true; return $latest;
            });
            $msg = $updated ? '班级口令已重置（所有设备立即失效）' : '班级已不存在';
        } else { $msg = '口令格式错误（至少4位字母或数字）'; }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'save_game_limits') {
        $settings = Database::getSettings();
        if (!is_array($settings)) $settings = [];
        foreach ($classes as $cid => $c) {
            $raw = $_POST['game_limit'][$cid] ?? '';
            if (!is_scalar($raw)) $raw = '';
            $raw = trim((string)$raw);
            $minutes = ($raw !== '' && ctype_digit($raw)) ? (int)$raw : 0;
            $minutes = max(0, min(GAME_TIME_MAX_MINUTES, $minutes));
            if ($minutes > 0) $settings['game_limit_minutes_' . $cid] = $minutes;
            else unset($settings['game_limit_minutes_' . $cid]);
        }
        if (Database::saveSettings($settings)) $msg = '小游戏时长已保存';
        else $msg = '保存失败：服务器数据目录不可写';
    }

    if (isset($_POST['action']) && $_POST['action'] === 'publish_version') {
        $newVer = trim(reqPost('version'));
        $notes = trim(reqPost('notes'));
        $channel = trim(reqPost('channel', 'stable'));
        if (!in_array($channel, ['stable', 'beta'], true)) $channel = 'stable';
        if ($newVer === '' || !preg_match('/^\d+\.\d+(\.\d+)?$/', $newVer)) {
            $msg = '版本号格式无效（如 1.0 或 1.0.1）';
        } else {
            $prevLatest = '';
            $publishedAt = date('Y-m-d H:i:s');
            Database::update('app_versions.json', function($d) use ($newVer, $notes, $channel, $publishedAt, &$prevLatest) {
                if (!is_array($d)) $d = ['latest' => '1.0', 'history' => []];
                if (!isset($d['history']) || !is_array($d['history'])) $d['history'] = [];
                $prevLatest = (string)($d['latest'] ?? '1.0');
                $d['latest'] = $newVer;
                $d['history'][] = [
                    'version' => $newVer,
                    'previous' => $prevLatest,
                    'date' => date('Y-m-d'),
                    'published_at' => $publishedAt,
                    'channel' => $channel,
                    'notes' => $notes,
                    'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                ];
                // 仅保留最近 50 条发布记录
                if (count($d['history']) > 50) $d['history'] = array_slice($d['history'], -50);
                return $d;
            });
            $msg = "发布成功：{$prevLatest} → {$newVer}（{$channel}） · {$publishedAt}";
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'upload_apk') {
        // 2.6.4：按 ABI 分槽位上传（arm64-v8a / armeabi-v7a），互不影响；
        // 版本号/更新说明自动从「最新发布版本」读取，无需重复填写。
        $abi = trim((string)reqPost('abi'));
        $apkDefs = appApkAbis();
        $file = $_FILES['apk_file'] ?? null;
        if (!isset($apkDefs[$abi])) {
            $msg = '安装包架构无效，请刷新页面后重试';
        } elseif (!is_array($file)) {
            $msg = '请选择要上传的 APK 文件';
        } else {
            $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $size = (int)($file['size'] ?? 0);
            $origNameRaw = trim((string)($file['name'] ?? ''));
            $tmp = (string)($file['tmp_name'] ?? '');
            $ext = strtolower(pathinfo($origNameRaw, PATHINFO_EXTENSION));
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $msg = 'APK 超过服务器上传限制（upload_max_filesize=' . (string)ini_get('upload_max_filesize')
                    . ' / post_max_size=' . (string)ini_get('post_max_size') . '），请调大 php.ini 后重试';
            } elseif ($err === UPLOAD_ERR_NO_FILE) {
                $msg = '请选择要上传的 APK 文件';
            } elseif ($err !== UPLOAD_ERR_OK) {
                $msg = 'APK 上传失败（错误码 ' . $err . '）';
            } elseif ($size <= 0) {
                $msg = 'APK 文件为空';
            } elseif ($ext !== 'apk') {
                $msg = '只允许上传 .apk 文件';
            } elseif ($tmp === '' || !is_uploaded_file($tmp)) {
                $msg = 'APK 上传失败：临时文件无效';
            } else {
                // APK 必须是 ZIP 归档，避免把改后缀的无效文件当成安装包上架
                $fh = @fopen($tmp, 'rb');
                $magic = $fh ? (string)fread($fh, 2) : '';
                if ($fh) fclose($fh);
                if ($magic !== 'PK') {
                    $msg = '文件不是有效的 APK（不是 ZIP 归档）';
                } else {
                    // 读取当前最新发布版本；未发布版本则提示先去「发布新版本」
                    $verData = Database::read('app_versions.json');
                    if (!is_array($verData)) $verData = ['latest' => '1.0', 'history' => []];
                    $latestVer = trim((string)($verData['latest'] ?? ''));
                    if ($latestVer === '') {
                        $msg = '请先在「发布新版本」中发布版本，再上传 APK（上传会自动关联该版本的更新日志）';
                    } else {
                        $apkDir = __DIR__ . '/apk';
                        if (!is_dir($apkDir) && !@mkdir($apkDir, 0775, true) && !is_dir($apkDir)) {
                            $msg = '无法创建 apk 目录，请检查权限';
                        } else {
                            $destName = (string)$apkDefs[$abi]['file'];
                            $dest = $apkDir . '/' . $destName;
                            $tmpDest = $apkDir . '/.upload-' . bin2hex(random_bytes(6)) . '.tmp';
                            $saved = false;
                            if (@move_uploaded_file($tmp, $tmpDest)) {
                                if (@rename($tmpDest, $dest)) {
                                    $saved = true;
                                } elseif (@unlink($dest) && @rename($tmpDest, $dest)) {
                                    // Windows 上 rename 可能无法直接覆盖已存在文件
                                    $saved = true;
                                } elseif (@copy($tmpDest, $dest)) {
                                    $saved = true;
                                    @unlink($tmpDest);
                                } else {
                                    @unlink($tmpDest);
                                }
                            }
                            $actualSize = is_file($dest) ? (int)@filesize($dest) : 0;
                            if (!$saved || !is_file($dest) || $actualSize <= 0) {
                                $msg = 'APK 保存失败，请检查目录权限与磁盘空间';
                            } else {
                                @chmod($dest, 0644);
                                $sha256 = (string)@hash_file('sha256', $dest);
                                $uploadedAt = date('Y-m-d H:i:s');
                                $latestNotes = appApkLatestNotes($verData);
                                $origName = mb_substr(
                                    (string)preg_replace('/[\x00-\x1F\x7F]+/', '', str_replace(['\\', '/'], '_', $origNameRaw)),
                                    0, 160
                                );
                                if ($origName === '') $origName = $destName;
                                try {
                                    Database::update('app_versions.json', function($d) use ($abi, $destName, $origName, $actualSize, $sha256, $latestVer, $latestNotes, $uploadedAt) {
                                        if (!is_array($d)) $d = ['latest' => '1.0', 'history' => []];
                                        if (!isset($d['apk_variants']) || !is_array($d['apk_variants'])) $d['apk_variants'] = [];
                                        $d['apk_variants'][$abi] = [
                                            'abi' => $abi,
                                            'file' => $destName,
                                            'original_name' => $origName,
                                            'url' => 'apk/' . $destName,
                                            'size' => $actualSize,
                                            'size_human' => self_FormatBytes($actualSize),
                                            'sha256' => $sha256,
                                            'version' => $latestVer,
                                            'notes' => $latestNotes,
                                            'uploaded_at' => $uploadedAt,
                                        ];
                                        // 上传 arm64 新包后不再回退到旧版单文件记录
                                        if ($abi === 'arm64-v8a') unset($d['apk']);
                                        return $d;
                                    });
                                    $msg = $apkDefs[$abi]['title'] . ' 安装包已上传：v' . $latestVer
                                        . '（' . self_FormatBytes($actualSize) . '），已自动关联该版本更新说明';
                                } catch (Throwable $e) {
                                    $msg = 'APK 已保存但版本信息写入失败，请检查 data 目录权限';
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_apk') {
        $abi = trim((string)reqPost('abi'));
        $apkDefs = appApkAbis();
        if (!isset($apkDefs[$abi])) {
            $msg = '安装包架构无效';
        } else {
            $verData = Database::read('app_versions.json');
            if (!is_array($verData)) $verData = ['latest' => '1.0', 'history' => []];
            $before = appApkResolve($verData, __DIR__ . '/apk');
            $removeFile = '';
            if (($before[$abi]['source'] ?? '') === 'local') {
                $removeFile = appApkSafeBasename((string)($before[$abi]['file'] ?? ''), '');
            }
            try {
                Database::update('app_versions.json', function($d) use ($abi) {
                    if (!is_array($d)) $d = ['latest' => '1.0', 'history' => []];
                    if (isset($d['apk_variants']) && is_array($d['apk_variants'])) {
                        unset($d['apk_variants'][$abi]);
                        if (empty($d['apk_variants'])) unset($d['apk_variants']);
                    }
                    if ($abi === 'arm64-v8a') unset($d['apk']);
                    return $d;
                });
                if ($removeFile !== '') {
                    $path = __DIR__ . '/apk/' . $removeFile;
                    if (is_file($path)) @unlink($path);
                }
                $msg = '已移除 ' . $apkDefs[$abi]['title'] . ' 安装包；下载页该架构将回退到 GitHub 最新包';
            } catch (Throwable $e) {
                $msg = '移除失败：数据目录不可写';
            }
        }
    }

    if (isset($_POST['action']) && ($_POST['action'] === 'save_announcement' || $_POST['action'] === 'edit_announcement')) {
        $editId = trim((string)reqPost('ann_id'));
        $content = sanitizePlainText(reqPost('content'));
        $color = strtolower(trim((string)reqPost('color')));
        $mode = (reqPost('mode') === 'fullscreen') ? 'fullscreen' : 'banner';
        $fsSeconds = max(1, min(5, (int)(reqPost('fullscreen_seconds') ?: 1)));
        $allowClose = !empty($_POST['allow_close']);
        $startRaw = trim((string)reqPost('start_time'));
        $endRaw = trim((string)reqPost('end_time'));
        $startTs = strtotime(str_replace('T', ' ', $startRaw));
        $endTs = strtotime(str_replace('T', ' ', $endRaw));
        $startTime = $startTs !== false ? date('Y-m-d H:i:s', $startTs) : '';
        $endTime = $endTs !== false ? date('Y-m-d H:i:s', $endTs) : '';

        $platforms = $_POST['target_platforms'] ?? [];
        if (!is_array($platforms)) $platforms = [];
        $platforms = array_values(array_intersect(['web', 'app'], array_map('strval', $platforms)));
        $targetClassesRaw = $_POST['target_classes'] ?? [];
        if (!is_array($targetClassesRaw)) $targetClassesRaw = [];
        $targetClasses = [];
        if (in_array('all', array_map('strval', $targetClassesRaw), true)) {
            $targetClasses = ['all'];
        } else {
            foreach ($targetClassesRaw as $tc) {
                if (is_scalar($tc) && isset($classes[(string)$tc])) $targetClasses[] = (string)$tc;
            }
            $targetClasses = array_values(array_unique($targetClasses));
        }

        $contentLen = mb_strlen($content);
        $fsLimit = 60;
        $bannerLimit = 200;
        if ($content === '' || $startTs === false || $endTs === false) {
            $msg = '请填写公告内容、开始时间和结束时间';
        } elseif ($mode === 'fullscreen' && $contentLen > $fsLimit) {
            $msg = '超级霸屏内容不能超过 ' . $fsLimit . ' 字（当前 ' . $contentLen . ' 字），请精简后重试';
        } elseif ($contentLen > $bannerLimit) {
            $msg = '公告内容不能超过 ' . $bannerLimit . ' 字（当前 ' . $contentLen . ' 字）';
        } elseif (!preg_match('/\A#[0-9a-fA-F]{3,8}\z/D', $color)) {
            $msg = '颜色格式无效';
        } elseif ($startTs >= $endTs) {
            $msg = '结束时间必须晚于开始时间';
        } elseif (empty($platforms)) {
            $msg = '请至少选择一个投送平台（Web / APP）';
        } elseif (empty($targetClasses)) {
            $msg = '请选择目标班级（可勾选「全部班级」）';
        } else {
            $announcements = Database::getAnnouncements();
            $existingIndex = -1;
            foreach ($announcements as $idx => $ann) {
                if ($editId !== '' && (string)($ann['id'] ?? '') === $editId) { $existingIndex = $idx; break; }
            }
            $conflict = false;
            foreach ($announcements as $idx => $ann) {
                if ($existingIndex >= 0 && $idx === $existingIndex) continue;
                $annStartTs = strtotime((string)($ann['start_time'] ?? ''));
                $annEndTs = strtotime((string)($ann['end_time'] ?? ''));
                $annMode = $ann['mode'] ?? 'banner';
                if ($annStartTs !== false && $annEndTs !== false && $annMode === $mode && $annStartTs < $endTs && $annEndTs > $startTs) {
                    $conflict = true;
                    $msg = '该时间段已有同类型公告（' . htmlspecialchars((string)($ann['content'] ?? '')) . '）冲突';
                    break;
                }
            }
            if (!$conflict) {
                $item = [
                    'content' => $content,
                    'color' => $color,
                    'mode' => $mode,
                    'fullscreen_seconds' => $fsSeconds,
                    'target_classes' => $targetClasses,
                    'target_platforms' => $platforms,
                    'allow_close' => $allowClose,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ];
                if ($existingIndex >= 0) {
                    $old = $announcements[$existingIndex];
                    $item['id'] = (string)($old['id'] ?? $editId);
                    $item['created_at'] = (string)($old['created_at'] ?? date('Y-m-d H:i:s'));
                    $item['updated_at'] = date('Y-m-d H:i:s');
                    $announcements[$existingIndex] = $item;
                    $ok = Database::saveAnnouncements($announcements);
                    $msg = $ok ? '公告已更新' : '公告保存失败：服务器数据目录不可写，请检查权限';
                } else {
                    $item['id'] = 'ann_' . time() . '_' . bin2hex(random_bytes(2));
                    $item['created_at'] = date('Y-m-d H:i:s');
                    $announcements[] = $item;
                    $ok = Database::saveAnnouncements($announcements);
                    $msg = $ok ? '公告已发布' : '公告保存失败：服务器数据目录不可写，请检查权限';
                }
            }
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_announcement') {
        $delId = reqPost('id');
        // 用锁内更新做原子删除，避免"读旧→写"竞态导致删除被覆盖（表现为删了还在）
        $deleted = false;
        $ok = Database::update('announcements.json', function($d) use ($delId, &$deleted) {
            if (!is_array($d) || !isset($d['announcements']) || !is_array($d['announcements'])) return $d;
            $before = count($d['announcements']);
            $d['announcements'] = array_values(array_filter($d['announcements'], function($a) use ($delId) {
                return ($a['id'] ?? '') !== $delId;
            }));
            $deleted = count($d['announcements']) < $before;
            return $d;
        });
        if ($ok && $deleted) {
            $msg = '公告已删除（立即生效）';
        } elseif ($ok) {
            $msg = '未找到该公告（可能已被删除）';
        } else {
            $msg = '公告删除失败：服务器数据目录不可写';
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'save_display_settings') {
        $margin = max(0, min(200, (int)($_POST['display_bottom_margin'] ?? 48)));
        $settings = Database::getSettings();
        if (!is_array($settings)) $settings = [];
        $settings['display_bottom_margin'] = $margin;
        if (Database::saveSettings($settings)) {
            $msg = '大屏壁纸设置已保存（底部避让 ' . $margin . 'px）';
        } else {
            $msg = '保存失败：服务器数据目录不可写';
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'restore_gallery_trash') {
        $cid = trim(reqPost('class_id'));
        $tid = trim(reqPost('id'));
        if (isset($classes[$cid]) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $tid)) {
            $entry = galleryTrashForget($cid, $tid);
            if ($entry !== null) {
                unset($entry['deleted_at']);
                Database::updateClassData($cid, 'gallery', function ($latest) use ($entry) {
                    if (!is_array($latest)) $latest = [];
                    array_unshift($latest, $entry);
                    return $latest;
                });
                $msg = '已恢复 1 张图集到「' . htmlspecialchars($classes[$cid]['name']) . '」';
            } else {
                $msg = '回收站里没有这条记录（可能已被清理）';
            }
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'purge_gallery_trash') {
        $cid = trim(reqPost('class_id'));
        $tid = trim(reqPost('id'));
        if (isset($classes[$cid]) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $tid)) {
            $entry = galleryTrashForget($cid, $tid);
            if ($entry !== null) {
                galleryTrashDeleteFiles($cid, $entry);
                $msg = '已彻底删除 1 张图集';
            } else {
                $msg = '回收站里没有这条记录（可能已被清理）';
            }
        }
    }
}
$versionData = Database::read('app_versions.json');
if (!is_array($versionData)) $versionData = ['latest' => '1.0', 'history' => []];
$versionHistory = array_reverse($versionData['history'] ?? []);
?><?php $pageTitle = '管理后台'; require 'inc/head.php'; ?>
<style>
/* ── 2.6.0：共享悬浮侧边栏（手绘风） ── */
.admin-shell { display: flex; gap: 18px; align-items: stretch; width: 100%; max-width: 1560px; margin: 0 auto; flex: 1 1 auto; min-height: 0; }
.content.is-split {
    display: flex; flex-direction: column; gap: 10px;
    overflow: hidden; flex: none;
    height: 100vh; height: var(--lw-vh, 100dvh);
    max-height: var(--lw-vh, 100dvh); min-height: 0;
    padding: 12px 16px 14px; box-sizing: border-box;
}
.content.is-split > * { flex: 0 0 auto; }
/* 顶部访问提示/消息卡片占自然高度，管理区必须吃满剩余高度并把滚动交给左右面板；
   2.6.0 修复：此前通配符 flex:0 0 auto 覆盖 .admin-shell，导致底部被裁切 */
.content.is-split > .admin-shell { flex: 1 1 auto; min-height: 0; height: auto; max-height: none; overflow: hidden; }
.admin-side {
    flex: 0 0 236px; width: 236px; align-self: stretch; min-height: 0;
    max-height: 100%; overflow-y: auto; -webkit-overflow-scrolling: touch;
    box-sizing: border-box;
    background: var(--white); border: 2.5px solid var(--pencil);
    border-radius: var(--wobbly); box-shadow: var(--shadow-md); padding: 14px 12px;
}
.admin-side-brand {
    font-family: var(--font-heading); font-size: 20px; padding: 2px 6px 10px;
    border-bottom: 2px dashed var(--old-paper); margin-bottom: 10px;
    display: flex; align-items: center; gap: 6px;
}
.admin-side-group {
    font-size: 13px; letter-spacing: 0.08em; color: #7d766c; padding: 6px 4px;
}
.admin-side-details { margin: 0 0 10px; border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm); padding: 8px 8px 6px; background: rgba(253,251,247,.55); }
.admin-side-details > summary {
    list-style: none; cursor: pointer; user-select: none;
    display: flex; align-items: center; justify-content: space-between; gap: 8px;
    font-family: var(--font-heading); font-size: 15px; color: #7d766c;
    padding: 2px 4px; min-height: 28px;
}
.admin-side-details > summary::-webkit-details-marker { display: none; }
.admin-side-details > summary::after { content: '▾'; font-size: 14px; opacity: .65; }
.admin-side-details:not([open]) > summary::after { content: '▸'; }
.admin-side-children { display: flex; flex-direction: column; gap: 5px; padding: 4px 0 2px 4px; }
.admin-side-link, .admin-side-brand-link {
    display: flex; align-items: center; gap: 8px; width: 100%; min-height: 44px;
    padding: 9px 12px; box-sizing: border-box; text-decoration: none;
    border: 2px solid transparent; border-radius: var(--wobbly-sm);
    color: var(--pencil); font-size: 17px; line-height: 1.35;
    transition: background 0.12s, border-color 0.12s;
}
.admin-side-link svg { width: 16px; height: 16px; flex-shrink: 0; }
.admin-side-link:hover { background: var(--old-paper); }
.admin-side-link.active { background: var(--post-it); border-color: var(--pencil); box-shadow: 2px 2px 0 var(--pencil); font-weight: 700; }
.admin-side-link.active::before { content: '▸ '; color: var(--red); }
.admin-side-foot { margin-top: 10px; padding-top: 10px; border-top: 2px dashed var(--old-paper); }
.admin-main {
    flex: 1 1 auto; min-width: 0; min-height: 0; max-height: 100%;
    overflow-y: auto; -webkit-overflow-scrolling: touch; box-sizing: border-box; padding: 2px 4px 24px;
}
.admin-sections { display: flex; flex-direction: column; }
.admin-section { display: none; min-width: 0; }
.admin-section.active { display: block; }
/* 右侧只显示当前功能，避免所有卡片同时拉长页面 */
#sec-overview { order: 1; } #sec-classes { order: 2; } #sec-users { order: 3; } #sec-trash { order: 4; }
#sec-announce { order: 5; } #sec-display { order: 6; } #sec-app { order: 7; } #sec-games { order: 8; } #sec-update { order: 9; } #sec-ai { order: 10; }
.adm-user-row { border-bottom: 2px dashed var(--old-paper); padding: 14px 0; display: flex; flex-direction: column; gap: 10px; }
.adm-user-row:last-child { border-bottom: none; }
.adm-user-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.adm-user-name { font-family: var(--font-heading); font-size: 18px; color: var(--pencil); }
.adm-user-meta { font-size: 14px; color: #8c8479; }
.adm-user-forms { display: flex; gap: 12px; align-items: flex-start; flex-wrap: wrap; }
.adm-hist-form { flex: 1 1 360px; border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm); padding: 8px 10px; background: var(--paper); }
.adm-hist-checks { display: flex; flex-wrap: wrap; gap: 8px 14px; margin: 6px 0 8px; }
.adm-check { display: inline-flex; align-items: center; gap: 5px; font-size: 15px; cursor: pointer; }
@media (max-width: 900px) {
    .content.is-split { height: auto; max-height: none; overflow: visible; min-height: var(--lw-vh, 100dvh); padding: 12px; }
    .content.is-split > .admin-shell { flex: none; overflow: visible; }
    .admin-shell { flex-direction: column; }
    .admin-side { position: static; width: 100%; flex: none; max-height: none; overflow: visible; }
    .admin-main { max-height: none; overflow: visible; padding: 0 0 24px; }
}
</style>
</head>
<body>
<div class="content is-split">

<?php if (!$isAuthed): ?>
<div class="card" style="text-align:center;padding:32px 28px;max-width:400px;margin:40px auto;">
    <h2 style="font-family:var(--font-heading);margin-bottom:18px;font-size:21px;">管理员登录</h2>
    <form method="post">
        <input type="hidden" name="action" value="admin_login">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="password" name="password" class="input" placeholder="请输入管理员密码" autofocus style="text-align:center;margin-bottom:16px;">
        <button type="submit" class="btn btn-primary" style="width:100%;">登录</button>
        <?php if (isset($loginError)): ?><div style="color:var(--red);margin-top:8px;font-size:16px;"><?php echo $loginError; ?></div><?php endif; ?>
    </form>
</div>
<?php else: ?>

<?php if (!isHttpsRequest()): ?>
<div class="card" style="padding:12px 18px;margin-bottom:12px;border-color:var(--red);background:#fff2f2;color:var(--red);font-size:16px;line-height:1.7;">
    <strong>当前通过 HTTP 访问</strong>：管理员密码、班级口令和 APP token 会在链路上明文传输。公网使用请尽量配置 HTTPS 隧道/反向代理；当前仅建议在可信网络中使用。
</div>
<?php endif; ?>

<?php if ($msg): ?><div class="card <?php echo strpos($msg,'已')!==false||strpos($msg,'成功')!==false||strpos($msg,'发布')!==false?'card-post-it':''; ?>" style="padding:10px 18px;margin-bottom:12px;font-size:16px;<?php echo strpos($msg,'已')!==false||strpos($msg,'成功')!==false||strpos($msg,'发布')!==false?'':'color:var(--red);'; ?>"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>

<!-- S4：左侧导航 + 右侧内容。链接仍是 #sec-* 锚点，原有深链继续可用 -->
<div class="admin-shell">
<aside class="admin-side">
    <div class="admin-side-brand"><?php echo lwIcon('book', 17); ?> 管理后台</div>
    <nav class="admin-side-nav">
        <details class="admin-side-details" open>
            <summary>总览与班级</summary>
            <div class="admin-side-children">
                <a href="#sec-overview" class="admin-side-link"><?php echo lwIcon('chart', 17); ?> 概览</a>
                <a href="#sec-classes" class="admin-side-link"><?php echo lwIcon('school', 17); ?> 班级管理</a>
                <a href="#sec-users" class="admin-side-link"><?php echo lwIcon('user', 17); ?> 用户管理</a>
            </div>
        </details>
        <details class="admin-side-details" open>
            <summary>内容</summary>
            <div class="admin-side-children">
                <a href="#sec-announce" class="admin-side-link"><?php echo lwIcon('megaphone', 17); ?> 公告管理</a>
                <a href="#sec-display" class="admin-side-link"><?php echo lwIcon('monitor', 17); ?> 大屏设置</a>
                <a href="#sec-trash" class="admin-side-link"><?php echo lwIcon('trash', 17); ?> 图集回收站</a>
            </div>
        </details>
        <details class="admin-side-details" open>
            <summary>系统</summary>
            <div class="admin-side-children">
                <a href="#sec-ai" class="admin-side-link"><?php echo lwIcon('bot', 17); ?> AI 配置</a>
                <a href="#sec-app" class="admin-side-link"><?php echo lwIcon('phone', 17); ?> APP 发布</a>
                <a href="#sec-games" class="admin-side-link"><?php echo lwIcon('game', 17); ?> 小游戏时长</a>
                <a href="#sec-update" class="admin-side-link"><?php echo lwIcon('refresh', 17); ?> 系统更新</a>
            </div>
        </details>
    </nav>
    <div class="admin-side-foot">
        <div style="font-size:14px;opacity:0.55;padding:0 8px 8px;">Web v<?php echo htmlspecialchars(LW_WEB_VERSION, ENT_QUOTES, 'UTF-8'); ?></div>
        <form method="post" style="margin:0;">
            <input type="hidden" name="action" value="logout">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="btn btn-sm" style="width:100%;opacity:0.55;color:var(--pencil);">退出登录</button>
        </form>
    </div>
</aside>
<div class="admin-main">
<div class="admin-sections">

<?php
$ovClasses = Database::getClasses();
$ovAnn = Database::getAnnouncements();
$ovUsers = Database::getAllUserIds();
$ovStat = function ($label, $value, $hint = '') {
    echo '<div style="border:2px solid var(--pencil);border-radius:var(--wobbly-sm);padding:10px 12px;background:var(--white);box-shadow:var(--shadow-sm);">';
    echo '<div style="font-size:13px;color:#999;margin-bottom:4px;">' . htmlspecialchars($label) . '</div>';
    echo '<div style="font-family:var(--font-heading);font-size:21px;">' . htmlspecialchars((string)$value) . '</div>';
    if ($hint !== '') echo '<div style="font-size:13px;color:#999;margin-top:2px;">' . htmlspecialchars($hint) . '</div>';
    echo '</div>';
};
?>
<div class="card" id="sec-overview" style="margin-bottom:16px;scroll-margin-top:16px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:10px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('chart', 20); ?> 概览</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;">
        <?php
        $ovStat('班级', count(is_array($ovClasses) ? $ovClasses : []));
        $ovStat('学生账号', count(is_array($ovUsers) ? $ovUsers : []));
        $ovStat('公告', count(is_array($ovAnn) ? $ovAnn : []));
        $ovStat('APP 版本', (string)($versionData['latest'] ?? '1.0'));
        $ovStat('Web 版本', LW_WEB_VERSION);
        $ovStat('运行状态', lwInMaintenance() ? '维护中' : '正常');
        ?>
    </div>
</div>

<div class="card" id="sec-update" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:10px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('refresh', 20); ?> 系统更新</h2>
    <div style="font-size:16px;line-height:1.8;">
        当前 Web 版本：<b>v<?php echo htmlspecialchars(LW_WEB_VERSION, ENT_QUOTES, 'UTF-8'); ?></b>
        · <a href="https://github.com/CH-Hu-Bill/MoXie/releases" target="_blank" rel="noopener" style="color:var(--blue);">GitHub Releases</a>
    </div>
    <?php
    // 2.2.x：服务器能力检测 —— 视频压缩/一键更新是否可用，一眼看清
    $capFfmpeg = null; $capFfmpegVer = ''; $capCodec = '';
    try { $capFfmpeg = Database::ffmpegBinary(); } catch (Throwable $e) { $capFfmpeg = null; }
    if ($capFfmpeg !== null && function_exists('proc_open')) {
        $capOut = [];
        @exec(escapeshellarg($capFfmpeg) . ' -version 2>&1', $capOut);
        if (!empty($capOut[0]) && preg_match('/ffmpeg version ([^\s]+)/i', $capOut[0], $m)) $capFfmpegVer = $m[1];
        try { $capCodec = (string)(galleryFfmpegVideoCodec()['name'] ?? ''); } catch (Throwable $e) { $capCodec = ''; }
    }
    $capProcOpen = function_exists('proc_open');
    $capZip = class_exists('ZipArchive');
    $capBundled = is_file(__DIR__ . '/bin/ffmpeg-x86_64') ? 'x86_64' : (is_file(__DIR__ . '/bin/ffmpeg-arm64') ? 'arm64' : '');
    $capCron = trim((string)@shell_exec('crontab -l 2>/dev/null | grep -c compress_gallery')) === '0' ? '' : 'yes';
    ?>
    <div style="margin-top:12px;padding:12px 14px;border:2px solid var(--pencil);border-radius:var(--wobbly-sm);background:var(--paper);font-size:15px;line-height:1.9;">
        <div style="font-family:var(--font-heading);font-size:16px;margin-bottom:6px;"><?php echo lwIcon('health', 18); ?> 服务器能力</div>
        <div>视频压缩（ffmpeg）：
            <?php if ($capFfmpeg !== null): ?>
                <b style="color:#2d7a46;">✓ 可用</b>
                <span style="color:#888;"><?php echo htmlspecialchars($capFfmpegVer, ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($capCodec !== ''): ?><span style="color:#888;">· 编码器 <?php echo htmlspecialchars($capCodec, ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                <?php if ($capBundled !== ''): ?><span style="color:#2d7a46;">· 随包内置(<?php echo htmlspecialchars($capBundled, ENT_QUOTES, 'UTF-8'); ?>)</span><?php endif; ?>
            <?php else: ?>
                <b style="color:#c0392b;">✕ 未找到</b>
                <span style="color:#888;">图片压缩不受影响；视频会停在「等待处理」。装 ffmpeg 或升级到带随包 ffmpeg 的发布包</span>
            <?php endif; ?>
        </div>
        <div>Web 内直接压缩：
            <?php if ($capProcOpen): ?><b style="color:#2d7a46;">✓ proc_open 可用</b>
            <?php else: ?><b style="color:#b87500;">✕ proc_open 被禁用</b>
                <span style="color:#888;">视频压缩必须靠计划任务：<code>* * * * * php <?php echo htmlspecialchars(__DIR__, ENT_QUOTES, 'UTF-8'); ?>/bin/compress_gallery.php</code></span>
            <?php endif; ?>
        </div>
        <div>一键更新：<?php echo $capZip ? '<b style="color:#2d7a46;">✓ ZipArchive 可用</b>' : '<b style="color:#c0392b;">✕ 缺少 zip 扩展</b>，无法一键更新'; ?></div>
    </div>
    <?php if (lwInMaintenance()): ?>
        <div style="margin-top:10px;padding:10px 12px;border:2px solid var(--red);background:#fff2f2;color:var(--red);border-radius:var(--wobbly-sm);font-size:16px;">
            当前处于维护模式。普通页面会返回 503；更新完成后会自动退出，也可手动退出。
        </div>
    <?php endif; ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
        <button type="button" class="btn btn-primary" onclick="checkWebUpdate()">检查更新</button>
        <button type="button" class="btn btn-sm" onclick="exitMaintenance()">退出维护模式</button>
    </div>
    <div id="updateBox" style="margin-top:10px;font-size:16px;line-height:1.8;color:var(--pencil);"></div>
</div>

<script>
const UPDATE_CSRF = <?php echo json_encode($csrfToken); ?>;
let _webRelease = null;
function escapeUpdateHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function(ch) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch];
    });
}
async function checkWebUpdate() {
    const box = document.getElementById('updateBox');
    box.textContent = '检查中…';
    const fd = new FormData();
    fd.append('action', 'check_web_update');
    fd.append('csrf_token', UPDATE_CSRF);
    try {
        const r = await fetch('admin.php', { method: 'POST', body: fd });
        const d = await r.json();
        if (!d.ok) { box.textContent = '检查失败：' + (d.error || '未知错误'); return; }
        if (!d.has_update) {
            box.textContent = '当前已是最新版本 v' + d.current;
            return;
        }
        _webRelease = d.release;
        box.innerHTML = '<div>发现新版本 <b style="color:var(--red);">v' + escapeUpdateHtml(d.latest) + '</b></div>'
            + '<div style="white-space:pre-wrap;margin-top:8px;max-height:180px;overflow:auto;background:var(--old-paper);padding:10px;border-radius:var(--wobbly-sm);">'
            + escapeUpdateHtml(_webRelease.notes || '（无更新说明）') + '</div>'
            + '<div style="margin-top:10px;"><button type="button" class="btn btn-primary" onclick="startWebUpdate()">开始更新到 v' + escapeUpdateHtml(d.latest) + '</button></div>';
    } catch (e) {
        box.textContent = '检查失败：' + e;
    }
}
async function startWebUpdate() {
    const box0 = document.getElementById('updateBox');
    if (!_webRelease) {
        // 旧版这里是静默 return，用户看到的就是「点了没反应」，无法判断是没检查还是坏了
        if (box0) box0.textContent = '请先点「检查更新」，确认有新版本后再点更新。';
        return;
    }
    if (!await lwConfirm('将备份数据并更新到 v' + _webRelease.version + '，期间进入维护模式。', { title: '开始更新？', okText: '开始更新' })) return;
    const box = document.getElementById('updateBox');
    box.textContent = '更新中（备份 → 下载 → 校验 → 迁移 → 替换），可能需要 1–2 分钟，请勿关闭页面…';
    const fd = new FormData();
    fd.append('action', 'apply_web_update');
    fd.append('csrf_token', UPDATE_CSRF);
    fd.append('version', _webRelease.version);
    fd.append('zip_url', _webRelease.zip_url);
    fd.append('sha_url', _webRelease.sha_url);
    try {
        const r = await fetch('admin.php', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.ok) {
            box.textContent = '已更新到 v' + d.version + '，正在刷新…';
            setTimeout(function() { location.reload(); }, 1500);
        } else {
            box.textContent = '更新失败：' + (d.message || '未知错误') + '。若维护模式未退出，可点上方“退出维护模式”。';
        }
    } catch (e) {
        box.textContent = '请求失败：' + e + '。请刷新页面查看状态；若维护模式未退出，可手动退出。';
    }
}
async function exitMaintenance() {
    const fd = new FormData();
    fd.append('action', 'exit_maintenance');
    fd.append('csrf_token', UPDATE_CSRF);
    try {
        await fetch('admin.php', { method: 'POST', body: fd });
        location.reload();
    } catch (e) {
        alert('退出维护模式失败：' + e);
    }
}
</script>

<div class="card" id="sec-classes" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:16px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;">班级列表 (<?php echo count($classes); ?>个)</h2>
    <?php if (empty($classes)): ?>
        <div class="empty-state"><p>暂无班级</p></div>
    <?php else: ?>
        <?php foreach ($classes as $id => $c): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 0;border-bottom:2px solid var(--old-paper);">
            <span style="font-weight:700;font-size:17px;font-family:var(--font-heading);"><?php echo htmlspecialchars((string)($c['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> <code class="tag" style="font-weight:400;font-size:13px;" title="班级编号"><?php echo htmlspecialchars((string)$id, ENT_QUOTES, 'UTF-8'); ?></code><?php if (!empty($c['password_hash'])) echo ' ' . lwIcon('lock', 15); ?></span>
            <div style="display:flex;gap:8px;">
                <button type="button" class="btn btn-secondary btn-sm" onclick="showResetPw('<?php echo $id; ?>','<?php echo htmlspecialchars(addslashes($c['name'])); ?>')">重置口令</button>
                <button type="button" class="btn btn-danger btn-sm" onclick="showDelete('<?php echo $id; ?>','<?php echo htmlspecialchars(addslashes($c['name'])); ?>')">删除</button>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="card" id="sec-users" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:12px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('user', 20); ?> 用户管理（APP 账号）</h2>
    <p style="font-size:15px;color:var(--pencil);opacity:0.75;line-height:1.7;margin-bottom:10px;">
        可删除 APP 用户账号（同时清理其个人列传、发音文件与登录令牌，保留班级公共内容）；也可指定用户为某些班级的史官（可多选），被指定的用户可在 APP「我的 → 职务」中编辑对应班级今天的班级史记。
    </p>
    <?php $adminUsers = Database::getAllUsers(); ?>
    <?php if (empty($adminUsers)): ?>
        <div class="empty-state"><p>暂无 APP 用户</p></div>
    <?php else: foreach ($adminUsers as $uid => $u):
        $uName = (string)($u['name'] ?? $uid);
        $uHist = array_map('strval', (array)($u['historian_classes'] ?? []));
        $uBound = array_map('strval', (array)($u['class_ids'] ?? []));
        $boundNames = [];
        foreach ($uBound as $bcid) if (isset($classes[$bcid])) $boundNames[] = (string)($classes[$bcid]['name'] ?? $bcid);
    ?>
    <div class="adm-user-row">
        <div class="adm-user-head">
            <span class="adm-user-name"><?php echo htmlspecialchars($uName, ENT_QUOTES, 'UTF-8'); ?></span>
            <code class="tag" style="font-size:12px;"><?php echo htmlspecialchars((string)$uid, ENT_QUOTES, 'UTF-8'); ?></code>
            <span class="adm-user-meta">已绑定班级：<?php echo $boundNames ? htmlspecialchars(implode('、', $boundNames), ENT_QUOTES, 'UTF-8') : '无'; ?></span>
            <?php if ($uHist): ?><span class="adm-user-meta" style="color:var(--blue);">史官：<?php echo htmlspecialchars(implode('、', array_map(function($id) use ($classes) { return (string)($classes[$id]['name'] ?? $id); }, $uHist)), ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
        </div>
        <div class="adm-user-forms">
            <form method="post" class="adm-hist-form">
                <input type="hidden" name="action" value="set_historian">
                <input type="hidden" name="user_id" value="<?php echo htmlspecialchars((string)$uid, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div style="font-size:14px;font-weight:700;color:var(--pencil);">指定史官班级</div>
                <?php if (empty($classes)): ?>
                    <div class="adm-user-meta" style="margin:6px 0;">暂无班级</div>
                <?php else: ?>
                <div class="adm-hist-checks">
                    <?php foreach ($classes as $cid => $c): ?>
                    <label class="adm-check"><input type="checkbox" name="historian_classes[]" value="<?php echo htmlspecialchars((string)$cid, ENT_QUOTES, 'UTF-8'); ?>" <?php echo in_array((string)$cid, $uHist, true) ? 'checked' : ''; ?>> <?php echo htmlspecialchars((string)($c['name'] ?? $cid), ENT_QUOTES, 'UTF-8'); ?></label>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary btn-sm">保存史官职务</button>
            </form>
            <form method="post" onsubmit="return lwConfirmSubmit(this, <?php echo htmlspecialchars(json_encode('确认删除用户「' . $uName . '」？其个人列传、发音与登录状态都会被清理，班级公共内容保留。', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>, { title: '删除用户', okText: '删除', danger: true });" style="margin:0;">
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" value="<?php echo htmlspecialchars((string)$uid, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-danger btn-sm">删除用户</button>
            </form>
        </div>
    </div>
    <?php endforeach; endif; ?>
</div>

<div class="card" id="sec-games" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:16px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('game', 20); ?> 小游戏时长</h2>
    <p style="font-size:15px;color:var(--pencil);opacity:0.75;line-height:1.7;margin-bottom:12px;">
        按班级设置每日上限，单位分钟。留空或填 0 = 不限时。每天 0 点自动重置，周末同样限制。
    </p>
    <?php if (empty($classes)): ?>
        <div class="empty-state"><p>暂无班级</p></div>
    <?php else: ?>
    <form method="post">
        <input type="hidden" name="action" value="save_game_limits">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;font-size:15px;">
                <thead><tr style="background:var(--old-paper);color:var(--pencil);">
                    <th style="text-align:left;padding:8px;">班级</th>
                    <th style="text-align:left;padding:8px;">今日已玩</th>
                    <th style="text-align:left;padding:8px;">今日剩余</th>
                    <th style="text-align:left;padding:8px;">近 7 天</th>
                    <th style="text-align:left;padding:8px;width:150px;">每日上限（分钟）</th>
                </tr></thead>
                <tbody>
                <?php foreach ($classes as $gid => $gc): ?>
                    <?php
                        $gLimit = game_limit_minutes($gid);
                        $gUsed = game_today_seconds($gid);
                        $gRemain = game_remaining_seconds($gid);
                        $g7 = array_sum(array_column(game_recent_stats($gid, 7), 'seconds'));
                    ?>
                    <tr style="border-bottom:1.5px solid var(--old-paper);">
                        <td style="padding:8px;font-weight:700;font-family:var(--font-heading);"><?php echo htmlspecialchars($gc['name']); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars(game_format_seconds($gUsed)); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars(game_format_seconds($gRemain)); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars(game_format_seconds($g7)); ?></td>
                        <td style="padding:8px;">
                            <input type="number" name="game_limit[<?php echo htmlspecialchars($gid, ENT_QUOTES, 'UTF-8'); ?>]" class="input" min="0" max="<?php echo GAME_TIME_MAX_MINUTES; ?>" step="1" value="<?php echo $gLimit > 0 ? $gLimit : ''; ?>" placeholder="不限时" style="width:120px;">
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="margin-top:12px;"><button type="submit" class="btn btn-primary">保存小游戏时长</button></div>
    </form>
    <?php endif; ?>
</div>

<div class="card" id="sec-app" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:16px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('phone', 20); ?> APP 版本发布</h2>
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:14px;padding:12px;background:var(--post-it);border:2px solid var(--pencil);border-radius:var(--wobbly-sm);">
        <div><span style="display:block;font-size:13px;color:var(--pencil);margin-bottom:2px;opacity:0.7;">当前线上版本</span><b style="font-size:16px;"><?php echo htmlspecialchars((string)($versionData['latest'] ?? '1.0')); ?></b></div>
        <div><span style="display:block;font-size:13px;color:var(--pencil);margin-bottom:2px;opacity:0.7;">发布记录</span><b style="font-size:16px;"><?php echo count($versionHistory); ?> 条</b></div>
        <div><span style="display:block;font-size:13px;color:var(--pencil);margin-bottom:2px;opacity:0.7;">服务时间</span><b style="font-size:16px;"><?php echo date('Y-m-d H:i:s'); ?></b></div>
    </div>
    <form method="post">
        <input type="hidden" name="action" value="publish_version">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
            <div>
                <label style="font-size:14px;color:var(--pencil);display:block;margin-bottom:2px;font-family:var(--font-heading);">版本号 *</label>
                <input type="text" name="version" class="input" placeholder="1.1.0" style="width:110px" required pattern="\d+\.\d+(\.\d+)?$" title="例如 1.1 或 1.1.0">
            </div>
            <div>
                <label style="font-size:14px;color:var(--pencil);display:block;margin-bottom:2px;font-family:var(--font-heading);">发布通道</label>
                <select name="channel" style="padding:10px;border:2px solid var(--pencil);border-radius:var(--wobbly-sm);font-size:16px;font-family:var(--font-body);background:var(--white);">
                    <option value="stable">stable（正式）</option>
                    <option value="beta">beta（测试）</option>
                </select>
            </div>
            <div style="flex:1;min-width:200px">
                <label style="font-size:14px;color:var(--pencil);display:block;margin-bottom:2px;font-family:var(--font-heading);">更新说明 / Release Notes</label>
                <input type="text" name="notes" class="input" placeholder="例如：修复登录闪退；优化错题本导出" style="width:100%" maxlength="500">
            </div>
            <button type="submit" class="btn btn-primary" style="white-space:nowrap;">发布新版本</button>
        </div>
        <p style="margin-top:10px;font-size:14px;color:var(--pencil);opacity:0.7;line-height:1.5;">发布后 APP 端 <code style="background:var(--old-paper);padding:1px 6px;border-radius:var(--wobbly-sm);">check_version</code> 将与当前客户端版本比较；用户可稍后更新（非强更）。</p>
    </form>

    <?php
    $apkDefs = appApkAbis();
    $apkResolved = appApkResolve($versionData, __DIR__ . '/apk');
    $apkLatest = trim((string)($versionData['latest'] ?? ''));
    if ($apkLatest === '') $apkLatest = '未发布';
    $apkUploadMaxLabel = trim((string)ini_get('upload_max_filesize'));
    if ($apkUploadMaxLabel === '') $apkUploadMaxLabel = '未知';
    ?>
    <div class="apk-manager">
        <div class="apk-manager-head">
            <div>
                <div class="apk-manager-title"><?php echo lwIcon('download', 18); ?> 安装包管理（双架构）</div>
                <div class="apk-manager-sub">
                    两个架构各自独立上传、替换与移除；下载页优先提供这里上传的本地包，未上传的架构自动回退到 GitHub 最新包。<br>
                    上传后自动关联「发布新版本」中的最新版本号（<b>v<?php echo htmlspecialchars($apkLatest); ?></b>）与其更新说明，无需重复填写；单个 APK 上限 <?php echo htmlspecialchars($apkUploadMaxLabel); ?>。
                </div>
            </div>
            <a class="btn btn-sm" href="download_app.php" target="_blank" rel="noopener" style="text-decoration:none;white-space:nowrap;margin-left:auto;">查看下载页</a>
        </div>
        <div class="apk-grid">
            <?php foreach ($apkDefs as $abi => $def):
                $v = $apkResolved[$abi] ?? null;
                if (!is_array($v)) continue;
                $isLocal = ($v['source'] ?? '') === 'local';
                $isLegacy = $isLocal && !empty($v['legacy']);
                $sourceLabel = $isLocal ? ($isLegacy ? '管理员上传 · 旧版迁移' : '管理员上传') : 'GitHub 最新';
                $fileInputId = 'apkFile-' . $abi;
                $pickId = 'apkPick-' . $abi;
                $replaceConfirm = json_encode('确认用新选择的文件替换「' . $def['title'] . '」当前安装包？', JSON_UNESCAPED_UNICODE);
            ?>
            <div class="apk-card" data-abi="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="apk-card-head">
                    <div>
                        <div class="apk-title">
                            <?php echo lwIcon('phone', 17); ?> <?php echo htmlspecialchars($def['title']); ?>
                            <span class="apk-badge <?php echo htmlspecialchars($def['badge_class']); ?>"><?php echo htmlspecialchars($def['badge']); ?></span>
                        </div>
                        <div class="apk-sub"><code><?php echo htmlspecialchars($abi); ?></code> · <?php echo htmlspecialchars($def['desc']); ?></div>
                    </div>
                    <span class="apk-source <?php echo $isLocal ? 'is-local' : 'is-github'; ?>"><?php echo htmlspecialchars($sourceLabel); ?></span>
                </div>

                <?php if ($isLocal): ?>
                <div class="apk-meta">
                    <div><b>已上架：</b>v<?php echo htmlspecialchars((string)$v['version']); ?> · <?php echo htmlspecialchars((string)$v['size_human']); ?></div>
                    <div>上传时间：<?php echo htmlspecialchars((string)$v['uploaded_at']); ?></div>
                    <div>文件：<?php echo htmlspecialchars((string)$v['original_name']); ?></div>
                    <?php if (!empty($v['notes'])): ?>
                    <div class="apk-notes">更新说明：<?php echo htmlspecialchars((string)$v['notes']); ?></div>
                    <?php endif; ?>
                    <?php if ($isLegacy): ?>
                    <div class="apk-tip">这是旧版单文件上传自动归入 arm64-v8a 的安装包；建议重新上传确认，也可随时替换或移除。</div>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="apk-meta is-empty">
                    <div><b>尚未上传此架构安装包</b>，下载页当前回退到 GitHub 最新包。</div>
                    <div>上传后下载页会立即改用你上传的 APK，并自动关联当前最新版本 v<?php echo htmlspecialchars($apkLatest); ?> 与更新说明。</div>
                </div>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data" class="apk-upload-form"
                      <?php if ($isLocal): ?>onsubmit="return lwConfirmSubmit(this, <?php echo htmlspecialchars($replaceConfirm, ENT_QUOTES, 'UTF-8'); ?>, { title: '替换安装包', okText: '替换' });"<?php endif; ?>>
                    <input type="hidden" name="action" value="upload_apk">
                    <input type="hidden" name="abi" value="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="file" id="<?php echo htmlspecialchars($fileInputId, ENT_QUOTES, 'UTF-8'); ?>" name="apk_file"
                           accept=".apk,application/vnd.android.package-archive" required style="display:none"
                           onchange="apkPick(this, '<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>')">
                    <label class="apk-drop" for="<?php echo htmlspecialchars($fileInputId, ENT_QUOTES, 'UTF-8'); ?>" data-abi="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5"/><path d="M5 12l7-7 7 7"/><path d="M4 21h16"/></svg>
                        <span class="apk-drop-main">点击选择 APK，或把 .apk 拖到这里</span>
                        <span class="apk-drop-sub" id="<?php echo htmlspecialchars($pickId, ENT_QUOTES, 'UTF-8'); ?>">支持 .apk · 单文件上限 <?php echo htmlspecialchars($apkUploadMaxLabel); ?> · 自动关联 v<?php echo htmlspecialchars($apkLatest); ?></span>
                    </label>
                    <div class="apk-actions" style="margin-top:8px;">
                        <button type="submit" class="btn btn-primary btn-sm apk-submit" data-abi="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>" data-replace="<?php echo $isLocal ? '1' : '0'; ?>">
                            <?php echo $isLocal ? '替换安装包' : '上传安装包'; ?>
                        </button>
                        <?php if ($isLocal): ?>
                        <span style="font-size:12.5px;color:#8a8378;">替换后下载页立即生效</span>
                        <?php endif; ?>
                    </div>
                </form>

                <?php if ($isLocal): ?>
                <form method="post" style="margin:0;"
                      onsubmit="return lwConfirmSubmit(this, <?php echo htmlspecialchars(json_encode('确认移除「' . $def['title'] . '」安装包？移除后下载页该架构将回退到 GitHub 最新包。', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>, { title: '移除安装包', okText: '移除', danger: true });">
                    <input type="hidden" name="action" value="delete_apk">
                    <input type="hidden" name="abi" value="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="btn btn-danger btn-sm" style="width:100%;">移除安装包</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <h3 style="font-family:var(--font-heading);font-size:17px;margin:18px 0 10px;color:var(--pencil);">发布日志</h3>
    <?php if (empty($versionHistory)): ?>
        <p style="color:var(--pencil);font-size:15px;padding:8px 0;opacity:0.7;">暂无发布记录</p>
    <?php else: ?>
    <div style="overflow-x:auto;border:2px solid var(--old-paper);border-radius:var(--wobbly-sm);">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
            <thead>
                <tr>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">时间</th>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">版本</th>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">变更</th>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">通道</th>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">说明</th>
                    <th style="padding:8px 10px;border-bottom:2px solid var(--old-paper);text-align:left;vertical-align:top;background:var(--old-paper);color:var(--pencil);font-weight:700;white-space:nowrap;font-family:var(--font-heading);">来源 IP</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($versionHistory as $row): ?>
                <tr>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;"><?php echo htmlspecialchars((string)($row['published_at'] ?? $row['date'] ?? '-')); ?></td>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;"><code style="background:var(--old-paper);padding:1px 6px;border-radius:var(--wobbly-sm);"><?php echo htmlspecialchars((string)($row['version'] ?? '')); ?></code></td>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;color:var(--pencil);opacity:0.7;"><?php
                        $prev = (string)($row['previous'] ?? '');
                        $cur = (string)($row['version'] ?? '');
                        echo $prev !== '' ? htmlspecialchars($prev . ' → ' . $cur) : htmlspecialchars($cur);
                    ?></td>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;"><?php echo htmlspecialchars((string)($row['channel'] ?? 'stable')); ?></td>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;"><?php echo htmlspecialchars((string)($row['notes'] ?? '')); ?></td>
                    <td style="padding:8px 10px;border-bottom:2px solid var(--old-paper);vertical-align:top;color:var(--pencil);opacity:0.7;"><?php echo htmlspecialchars((string)($row['ip'] ?? '-')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php
$announcements = Database::getAnnouncements();
if (!is_array($announcements)) $announcements = [];
// 公告列表按时间倒序（先看开始时间，相同再看创建时间），最新的排在最前
usort($announcements, function ($a, $b) {
    $ta = strtotime((string)($a['start_time'] ?? '')) ?: 0;
    $tb = strtotime((string)($b['start_time'] ?? '')) ?: 0;
    if ($ta !== $tb) return $tb <=> $ta;
    $ca = strtotime((string)($a['created_at'] ?? '')) ?: 0;
    $cb = strtotime((string)($b['created_at'] ?? '')) ?: 0;
    return $cb <=> $ca;
});
$allClassIds = is_array($classes) ? array_keys($classes) : [];
$serverNowInput = date('Y-m-d\TH:i');
$serverEndInput = date('Y-m-d\TH:i', time() + 3600);
$displaySettings = Database::getSettings();
$displayBottomMargin = max(0, (int)($displaySettings['display_bottom_margin'] ?? 48));
?>
<?php
$aiSettings = Database::getSettings();
$aiRows = [];
foreach ($classes as $cid => $c) {
    $cfg = $aiSettings['ai_' . $cid] ?? null;
    $aiModel = is_array($cfg) ? (string)($cfg['model'] ?? '') : '';
    // 视觉能力三态：优先保存值，其次旧布尔字段；页面仅用于展示与预选
    $visionState = 'unknown';
    if (is_array($cfg)) {
        $vv = (string)($cfg['vision'] ?? '');
        if (in_array($vv, ['yes', 'no', 'unknown'], true)) {
            $visionState = $vv;
        } else {
            $legacyVision = $cfg['vision_supported'] ?? null;
            $visionState = $legacyVision === true ? 'yes' : ($legacyVision === false ? 'no' : 'unknown');
        }
    }
    $aiRows[$cid] = [
        'name' => (string)($c['name'] ?? $cid),
        'configured' => is_array($cfg) && !empty($cfg['endpoint']) && !empty($cfg['api_key']) && !empty($cfg['model']),
        'provider' => is_array($cfg) && in_array(($cfg['provider'] ?? ''), ['openai', 'anthropic'], true) ? $cfg['provider'] : 'openai',
        'endpoint' => is_array($cfg) ? (string)($cfg['endpoint'] ?? '') : '',
        'model' => $aiModel,
        'vision' => $visionState,
        'vision_guess' => $aiModel !== '' ? AIClient::visionCapabilityFor($aiModel) : 'unknown',
        'has_key' => is_array($cfg) && trim((string)($cfg['api_key'] ?? '')) !== '',
        'updated_at' => is_array($cfg) ? (string)($cfg['updated_at'] ?? '') : '',
    ];
}
?>
<div class="card" id="sec-ai" style="margin-bottom:16px;scroll-margin-top:60px;">
    <div class="adm-head">
        <div>
            <h2><?php echo lwIcon('bot', 20); ?> AI 配置（按班级）</h2>
            <div class="adm-sub">
                2.5.0 起 AI 接口地址、密钥与模型<b>仅管理员可配置</b>，班级设置页不再显示，也不会随班级导出泄露。<br>
                视觉能力（图片识别）由管理员在配置弹窗中选择：选「不支持」后，对应班级作业手写板会禁用「AI 转文本」并提示联系管理员更换模型。<br>
                所有请求强制 <b>HTTPS + 公网 IP</b> 校验（禁止内网/环回/云元数据地址与重定向），密钥仅保存在服务器本地配置中。
            </div>
        </div>
    </div>
    <div style="overflow-x:auto;border:2px solid var(--old-paper);border-radius:var(--wobbly-sm);">
        <table class="adm-ai-table">
            <thead><tr><th>班级</th><th>AI 状态</th><th>协议</th><th>接口地址</th><th>模型</th><th>视觉</th><th>密钥</th><th>最近更新</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($aiRows as $cid => $row): ?>
                <tr>
                    <td><b><?php echo htmlspecialchars($row['name']); ?></b><div style="font-size:12px;color:#999;margin-top:2px;"><?php echo htmlspecialchars((string)$cid); ?></div></td>
                    <td><?php echo $row['configured'] ? '<span class="adm-badge is-on">已配置</span>' : '<span class="adm-badge">未配置</span>'; ?></td>
                    <td><?php echo $row['configured'] ? htmlspecialchars($row['provider'] === 'anthropic' ? 'Anthropic' : 'OpenAI 兼容') : '—'; ?></td>
                    <td style="max-width:240px;word-break:break-all;font-size:13px;"><?php echo $row['configured'] ? htmlspecialchars($row['endpoint']) : '—'; ?></td>
                    <td style="max-width:180px;word-break:break-all;font-size:13px;"><?php echo $row['configured'] ? htmlspecialchars($row['model']) : '—'; ?></td>
                    <td><?php
                        if (!$row['configured']) {
                            echo '—';
                        } elseif ($row['vision'] === 'yes') {
                            echo '<span class="adm-badge is-on">支持视觉</span>';
                        } elseif ($row['vision'] === 'no') {
                            echo '<span class="adm-badge">不支持</span>';
                        } else {
                            echo '<span class="adm-badge is-future">未确认</span>';
                        }
                    ?></td>
                    <td><?php echo $row['has_key'] ? '已保存（隐藏）' : '—'; ?></td>
                    <td style="white-space:nowrap;font-size:13px;color:#888;"><?php echo htmlspecialchars($row['updated_at'] !== '' ? $row['updated_at'] : '—'); ?></td>
                    <td><button type="button" class="btn btn-primary btn-sm" data-ai-class="<?php echo htmlspecialchars((string)$cid, ENT_QUOTES, 'UTF-8'); ?>" onclick="openAiModal(this.getAttribute('data-ai-class'))" style="white-space:nowrap;"><?php echo $row['configured'] ? '修改配置' : '配置 AI'; ?></button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="adm-mask" id="aiModal" role="dialog" aria-modal="true" aria-labelledby="aiModalTitle">
    <div class="adm-modal">
        <div class="adm-modal-head">
            <div class="adm-modal-title" id="aiModalTitle">AI 配置</div>
            <button type="button" class="adm-x" onclick="closeAiModal()" aria-label="关闭">×</button>
        </div>
        <form id="aiForm" autocomplete="off" onsubmit="return false;">
            <div class="adm-field">
                <label class="adm-label" for="aiClassSel">目标班级 *</label>
                <select id="aiClassSel" class="input" style="width:100%;" onchange="aiLoadClass()">
                    <?php foreach ($aiRows as $cid => $row): ?>
                    <option value="<?php echo htmlspecialchars((string)$cid, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($row['name'] . '（' . $cid . '）'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-field">
                <label class="adm-label">接口协议 *</label>
                <div class="adm-seg2" id="aiProviderSeg">
                    <button type="button" data-provider="openai" class="is-active">OpenAI 兼容</button>
                    <button type="button" data-provider="anthropic">Anthropic</button>
                </div>
                <input type="hidden" id="aiProvider" value="openai">
                <div class="adm-help" id="aiProviderHelp">OpenAI 兼容：自动补全 /v1/chat/completions，使用 Bearer 鉴权。</div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="aiEndpoint">接口地址（必须 HTTPS 公网地址）*</label>
                <input type="text" id="aiEndpoint" class="input" placeholder="https://api.deepseek.com" style="width:100%;">
                <div class="adm-help">只填域名也可自动补全路径；http://、localhost、内网 IP、云元数据地址会被拒绝。</div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="aiApiKey">API 密钥 <span style="font-weight:400;font-size:13px;color:#8a8378;" id="aiKeyState"></span></label>
                <div style="display:flex;gap:8px;align-items:center;">
                    <input type="password" id="aiApiKey" class="input" placeholder="sk-..." style="flex:1;" autocomplete="new-password">
                    <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAiKey()" id="aiKeyToggle">显示</button>
                </div>
                <div class="adm-help" id="aiKeyHelp">密钥不会回显到页面；编辑时留空表示保持原密钥不变。</div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="aiModel">模型名 *</label>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="text" id="aiModel" class="input" placeholder="如 deepseek-chat / gpt-4o-mini" style="flex:1;min-width:150px;">
                    <button type="button" class="btn btn-sm btn-secondary" onclick="aiListModels()" id="aiModelsBtn" style="white-space:nowrap;">获取模型列表</button>
                </div>
                <div id="aiModelList" style="display:none;margin-top:8px;max-height:210px;overflow-y:auto;border:2px solid var(--pencil);border-radius:var(--wobbly-sm);background:var(--white);padding:4px;"></div>
                <div class="adm-help" id="aiModelsHint">可先获取模型列表点选，也可以直接手动填写模型名。</div>
            </div>
            <div class="adm-field">
                <label class="adm-label">视觉能力（图片识别）*</label>
                <div class="adm-seg2" id="aiVisionSeg">
                    <button type="button" data-vision="yes">支持图片识别</button>
                    <button type="button" data-vision="no">不支持（纯文本）</button>
                </div>
                <input type="hidden" id="aiVision" value="">
                <div class="adm-help" id="aiVisionHelp">选择该模型是否支持图片识别。选「不支持」后，对应班级作业手写板会禁用「AI 转文本」并提示联系管理员更换模型；点「测试连接」会先测文字对话，再单独检测视觉并自动回填（视觉检测未完成不影响文字连接成功，可手动选择）。</div>
            </div>
            <div class="adm-err" id="aiFormStatus" role="alert"></div>
            <div class="adm-foot">
                <button type="button" class="btn btn-secondary" onclick="aiTestConnection()" id="aiTestBtn">测试连接</button>
                <button type="button" class="btn btn-secondary" onclick="closeAiModal()">取消</button>
                <button type="button" class="btn btn-primary" onclick="aiSave()" id="aiSaveBtn">保存 AI 配置</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var AI_CLASSES = <?php echo json_encode($aiRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var ADMIN_CSRF = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var $ = function (id) { return document.getElementById(id); };
    function provider() { return $('aiProvider').value === 'anthropic' ? 'anthropic' : 'openai'; }
    function visionValue() { var v = $('aiVision').value; return (v === 'yes' || v === 'no') ? v : ''; }
    function syncVisionUI() {
        var v = visionValue();
        document.querySelectorAll('#aiVisionSeg button').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-vision') === v);
        });
        $('aiVisionHelp').textContent = v === 'yes'
            ? '已选择「支持图片识别」：对应班级作业手写板的「AI 转文本」可用。'
            : (v === 'no'
                ? '已选择「不支持（纯文本）」：对应班级作业手写板会禁用「AI 转文本」，并提示联系管理员更换支持视觉的模型。'
                : '请选择该模型是否支持图片识别；选「不支持」后，对应班级使用 AI 转文本时会有提醒。');
    }
    function setVision(v) {
        $('aiVision').value = (v === 'yes' || v === 'no') ? v : '';
        syncVisionUI();
    }
    document.querySelectorAll('#aiVisionSeg button').forEach(function (b) {
        b.addEventListener('click', function () { setVision(b.getAttribute('data-vision')); });
    });
    function syncProviderUI() {
        document.querySelectorAll('#aiProviderSeg button').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-provider') === provider());
        });
        $('aiProviderHelp').textContent = provider() === 'anthropic'
            ? 'Anthropic：自动补全 /v1/messages，使用 x-api-key 鉴权。'
            : 'OpenAI 兼容：自动补全 /v1/chat/completions，使用 Bearer 鉴权。';
    }
    document.querySelectorAll('#aiProviderSeg button').forEach(function (b) {
        b.addEventListener('click', function () { $('aiProvider').value = b.getAttribute('data-provider'); syncProviderUI(); });
    });
    function status(msg, ok) {
        var el = $('aiFormStatus');
        el.textContent = msg || '';
        el.style.color = ok ? '#256b3c' : 'var(--red)';
    }
    window.toggleAiKey = function () {
        var inp = $('aiApiKey');
        var show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        $('aiKeyToggle').textContent = show ? '隐藏' : '显示';
    };
    function setProvider(p) {
        $('aiProvider').value = p === 'anthropic' ? 'anthropic' : 'openai';
        syncProviderUI();
    }
    window.aiLoadClass = function () {
        var cid = $('aiClassSel').value;
        var cfg = AI_CLASSES[cid] || {};
        setProvider(cfg.provider || 'openai');
        $('aiEndpoint').value = cfg.endpoint || '';
        $('aiModel').value = cfg.model || '';
        $('aiApiKey').value = '';
        $('aiApiKey').type = 'password';
        $('aiKeyToggle').textContent = '显示';
        $('aiKeyState').textContent = cfg.has_key ? '（该班已保存密钥，留空则保持不变）' : '（该班尚未配置密钥）';
        $('aiApiKey').placeholder = cfg.has_key ? '已保存，留空保持不变；输入新值可覆盖' : 'sk-...';
        $('aiModelList').style.display = 'none';
        $('aiModelList').innerHTML = '';
        $('aiModelsHint').textContent = '可先获取模型列表点选，也可以直接手动填写模型名。';
        // 已保存的视觉能力优先；历史未确认数据用模型名静态库预选；仍未知时默认保守选「不支持」
        var vInit = (cfg.vision === 'yes' || cfg.vision === 'no')
            ? cfg.vision
            : ((cfg.vision_guess === 'yes' || cfg.vision_guess === 'no') ? cfg.vision_guess : 'no');
        setVision(vInit);
        status('', true);
        $('aiModalTitle').textContent = 'AI 配置 · ' + (cfg.name || cid);
    };
    window.openAiModal = function (cid) {
        if (!cid || !AI_CLASSES[cid]) return;
        $('aiClassSel').value = cid;
        aiLoadClass();
        $('aiModal').classList.add('active');
    };
    window.closeAiModal = function () { $('aiModal').classList.remove('active'); };
    $('aiModal').addEventListener('click', function (e) { if (e.target === $('aiModal')) closeAiModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && $('aiModal').classList.contains('active')) closeAiModal();
    });
    function payload(extra) {
        var fd = new FormData();
        fd.append('csrf_token', ADMIN_CSRF);
        fd.append('class_id', $('aiClassSel').value);
        fd.append('ai_provider', provider());
        fd.append('ai_endpoint', $('aiEndpoint').value.trim());
        fd.append('ai_api_key', $('aiApiKey').value.trim());
        fd.append('ai_model', $('aiModel').value.trim());
        fd.append('ai_vision', visionValue());
        if (extra) Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
        return fd;
    }
    async function postAdmin(extra) {
        var fd = payload(extra);
        var resp = await fetch('admin.php', { method: 'POST', body: fd });
        var text = await resp.text();
        try { return JSON.parse(text); } catch (e) {
            var plain = String(text || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
            return { success: false, error: '服务器返回异常（HTTP ' + resp.status + '）' + (plain ? '：' + plain : '：可能是内网穿透超时或 PHP 执行中断，请重试或查看服务器错误日志') };
        }
    }
    function esc(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
    window.aiListModels = async function () {
        var btn = $('aiModelsBtn');
        if (!$('aiEndpoint').value.trim()) { status('请先填写接口地址', false); return; }
        if (!$('aiApiKey').value.trim() && !(AI_CLASSES[$('aiClassSel').value] || {}).has_key) { status('请先填写 API 密钥', false); return; }
        btn.disabled = true; btn.textContent = '获取中…'; status('正在请求模型列表…', true);
        try {
            var d = await postAdmin({ action: 'admin_ai_models' });
            if (!d.success) { status(d.error || '获取模型列表失败', false); return; }
            var list = d.models || [];
            if (!list.length) { status('接口返回了空模型列表，可以手动填写模型名', false); return; }
            var box = $('aiModelList');
            var cur = $('aiModel').value.trim();
            var modelMap = {};
            list.forEach(function (m) { if (m && m.id) modelMap[String(m.id)] = m; });
            box.innerHTML = list.map(function (m) {
                var v = m.vision || 'unknown';
                var vt = v === 'yes' ? '支持视觉' : (v === 'no' ? '纯文本' : '未确认');
                return '<button type="button" data-model="' + esc(m.id) + '" style="display:flex;width:100%;justify-content:space-between;gap:8px;padding:6px 8px;border:0;border-bottom:1px dashed var(--old-paper);background:' + (m.id === cur ? 'var(--post-it)' : 'transparent') + ';cursor:pointer;text-align:left;font-size:14px;"><span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(m.id) + '</span><span class="adm-badge" style="flex-shrink:0;">' + vt + '</span></button>';
            }).join('');
            box.style.display = 'block';
            box.querySelectorAll('button').forEach(function (b) {
                b.addEventListener('click', function () {
                    var mid = b.getAttribute('data-model');
                    $('aiModel').value = mid;
                    box.style.display = 'none';
                    var picked = modelMap[mid] || {};
                    if (picked.vision === 'yes' || picked.vision === 'no') {
                        setVision(picked.vision);
                        status('已选择模型：' + mid + '（已按模型列表自动带出视觉能力，可手动修改）', true);
                    } else {
                        status('已选择模型：' + mid + '（模型列表未标注视觉能力，请手动选择）', true);
                    }
                });
            });
            $('aiModelsHint').textContent = '共 ' + list.length + ' 个模型，点击即可选中；仍可手动修改。';
            status('已获取 ' + list.length + ' 个模型', true);
        } catch (e) {
            status('网络异常，获取模型列表失败', false);
        } finally {
            btn.disabled = false; btn.textContent = '获取模型列表';
        }
    };
    window.aiTestConnection = async function () {
        if (!$('aiEndpoint').value.trim() || !$('aiModel').value.trim()) { status('请先填写接口地址与模型名', false); return; }
        if (!$('aiApiKey').value.trim() && !(AI_CLASSES[$('aiClassSel').value] || {}).has_key) { status('请先填写 API 密钥', false); return; }
        var btn = $('aiTestBtn');
        btn.disabled = true; btn.textContent = '测试中…'; status('正在测试文字对话（1/2）…', true);
        try {
            var d = await postAdmin({ action: 'admin_ai_test' });
            if (!d.success) { status(d.error || '连接失败', false); return; }
            var msg = d.message || '连接成功';
            status(msg + '，正在单独检测视觉能力（2/2，最多约 30 秒）…', true);
            btn.textContent = '检测视觉…';
            try {
                var p = await postAdmin({ action: 'admin_ai_probe_vision' });
                if (p && p.success && p.vision) {
                    if (p.vision.checked) {
                        setVision(p.vision.supported ? 'yes' : 'no');
                        msg += '；' + p.vision.message + '（已自动回填视觉能力，可手动修改）';
                    } else {
                        msg += '；' + p.vision.message + '（请手动选择视觉能力）';
                    }
                } else {
                    msg += '；视觉检测未完成：' + ((p && p.error) || '服务器未返回结果') + '（文字连接已成功，可手动选择视觉能力）';
                }
            } catch (pe) {
                msg += '；视觉检测未完成：网络异常（文字连接已成功，可手动选择视觉能力）';
            }
            status(msg, true);
        } catch (e) {
            status('网络异常，测试连接失败', false);
        } finally {
            btn.disabled = false; btn.textContent = '测试连接';
        }
    };
    window.aiSave = async function () {
        var endpoint = $('aiEndpoint').value.trim();
        var model = $('aiModel').value.trim();
        var hasKey = (AI_CLASSES[$('aiClassSel').value] || {}).has_key;
        if (!endpoint) { status('请填写接口地址', false); return; }
        if (!model) { status('请填写模型名', false); return; }
        if (!$('aiApiKey').value.trim() && !hasKey) { status('请填写 API 密钥', false); return; }
        if (!visionValue()) { status('请选择该模型是否支持图片识别（视觉能力）', false); return; }
        var btn = $('aiSaveBtn');
        btn.disabled = true; btn.textContent = '保存中…';
        try {
            var d = await postAdmin({ action: 'admin_save_ai' });
            if (!d.success) { status(d.error || '保存失败', false); return; }
            status('AI 配置已保存，正在刷新列表…', true);
            btn.textContent = '已保存';
            setTimeout(function () { location.reload(); }, 500);
        } catch (e) {
            status('网络异常，保存失败', false);
        } finally {
            btn.disabled = false;
            if ($('aiSaveBtn').textContent.indexOf('已保存') < 0) $('aiSaveBtn').textContent = '保存 AI 配置';
        }
    };
})();
</script>

<div class="card" id="sec-display" style="margin-bottom:16px;scroll-margin-top:60px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:16px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('monitor', 20); ?> 大屏壁纸设置</h2>
    <p style="font-size:15px;color:var(--pencil);opacity:0.75;margin-bottom:12px;">
        壁纸展示页 <code style="background:var(--old-paper);padding:1px 6px;border-radius:var(--wobbly-sm);">display.php</code> 的底部避让高度（防止被电脑任务栏遮挡）。内容只占右侧可用区域（左侧快捷方式区通过页面上可拖拽竖线调整）。
    </p>
    <form method="post">
        <input type="hidden" name="action" value="save_display_settings">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
            <div>
                <label style="font-size:14px;color:var(--pencil);display:block;margin-bottom:2px;font-family:var(--font-heading);">底部避让高度 (px)</label>
                <input type="number" name="display_bottom_margin" class="input" value="<?php echo (int)$displayBottomMargin; ?>" min="0" max="200" style="width:120px" required>
            </div>
            <button type="submit" class="btn btn-primary">保存设置</button>
        </div>
    </form>
</div>
<div class="card" id="sec-trash" style="margin-bottom:16px;scroll-margin-top:16px;">
    <h2 style="font-family:var(--font-heading);font-size:20px;margin-bottom:10px;border-bottom:2px solid var(--old-paper);padding-bottom:10px;"><?php echo lwIcon('trash', 20); ?> 图集回收站</h2>
    <p style="font-size:15px;color:#888;line-height:1.7;margin-bottom:10px;">
        班级里删除的图片 / 视频会在这里保留 7 天（班级端看不到回收站）。到期自动清理，期间可恢复或彻底删除。
    </p>
    <?php
    $trashTotal = 0;
    foreach ($classes as $cid => $c) {
        try { galleryTrashPurge($cid); } catch (Throwable $e) {}
        $trashItems = galleryTrashAll($cid);
        if (!$trashItems) continue;
        $trashTotal += count($trashItems);
        ?>
        <div style="margin-top:14px;">
            <div style="font-family:var(--font-heading);font-size:16px;margin-bottom:8px;">
                <?php echo htmlspecialchars($c['name']); ?>
                <span style="font-size:14px;color:#999;font-weight:400;">（<?php echo count($trashItems); ?> 条）</span>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px;">
                <?php foreach ($trashItems as $it):
                    $tImg = (string)($it['image'] ?? '');
                    $tIsMp4 = strtolower(pathinfo($tImg, PATHINFO_EXTENSION)) === 'mp4';
                    $tThumb = $tIsMp4
                        ? lwMediaUrl($cid, $tImg, 'vthumb')
                        : lwMediaUrl($cid, $tImg, 'upload');
                    ?>
                    <div style="border:2px solid var(--pencil);border-radius:var(--wobbly-sm);background:var(--white);padding:8px;box-shadow:var(--shadow-sm);">
                        <img src="<?php echo htmlspecialchars($tThumb, ENT_QUOTES, 'UTF-8'); ?>" alt=""
                             style="width:100%;height:120px;object-fit:cover;border-radius:6px;border:1.5px solid var(--old-paper);background:#f0f0f0;"
                             onerror="this.style.opacity=0.25;">
                        <div style="font-size:14px;margin-top:6px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?php echo htmlspecialchars((string)($it['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars((string)($it['description'] ?? '（无描述）')); ?>
                        </div>
                        <div style="font-size:13px;color:#999;margin-top:2px;">
                            <?php echo htmlspecialchars((string)($it['deleted_at'] ?? '')); ?> 删除 · 还剩 <?php echo galleryTrashDaysLeft($it); ?> 天
                        </div>
                        <div style="display:flex;gap:6px;margin-top:8px;">
                            <form method="post" style="flex:1;margin:0;">
                                <input type="hidden" name="action" value="restore_gallery_trash">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="class_id" value="<?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="id" value="<?php echo htmlspecialchars((string)($it['id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="btn btn-sm" style="width:100%;">恢复</button>
                            </form>
                            <form method="post" style="flex:1;margin:0;"
                                  onsubmit="return lwConfirmSubmit(this, '彻底删除后文件不可恢复。', { okText: '彻底删除', danger: true })">
                                <input type="hidden" name="action" value="purge_gallery_trash">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="class_id" value="<?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="id" value="<?php echo htmlspecialchars((string)($it['id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="btn btn-danger btn-sm" style="width:100%;">彻底删除</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }
    if ($trashTotal === 0) {
        echo '<div style="color:#888;font-size:15px;">回收站是空的</div>';
    }
    ?>
</div>

<style>
/* 2.5.0 管理员公告 / AI 配置新界面：暖纸手绘风格 + 自定义模态框 */
.adm-head { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; padding-bottom:10px; border-bottom:2px solid var(--old-paper); }
.adm-head h2 { font-family:var(--font-heading); font-size:20px; margin:0; }
.adm-sub { font-size:14px; color:#8a8378; margin-top:4px; line-height:1.6; }
.adm-list { display:flex; flex-direction:column; gap:10px; }
/* 公告列表：固定高度内滚动（不做无限拉长），滚到底不带动外层 */
.adm-ann-list { max-height: min(62vh, 560px); overflow-y:auto; overscroll-behavior:contain; padding-right:6px; }
.adm-item { border:2px solid var(--pencil); border-radius:var(--wobbly-sm); background:var(--white); padding:12px 14px; box-shadow:var(--shadow-sm); display:flex; gap:12px; align-items:center; flex-wrap:wrap; }
.adm-acts-col { display:flex; flex-direction:column; gap:8px; justify-content:center; align-items:stretch; flex-shrink:0; align-self:center; }
.adm-acts-col .btn, .adm-acts-col form .btn { width:100%; }
.adm-item-main { flex:1 1 260px; min-width:0; }
.adm-item-content { font-size:16px; color:var(--pencil); line-height:1.65; white-space:pre-wrap; word-break:break-word; max-height:84px; overflow:hidden; }
.adm-badges { display:flex; gap:6px; flex-wrap:wrap; margin-top:8px; }
.adm-badge { font-size:12px; padding:2px 8px; border-radius:999px; border:1.5px solid var(--pencil); background:var(--paper); color:var(--pencil); white-space:nowrap; }
.adm-badge.is-on { background:#e8f6ea; border-color:#2d7a46; color:#256b3c; font-weight:700; }
.adm-badge.is-future { background:#fff6d8; border-color:#b8860b; color:#8a6508; }
.adm-badge.is-expired { background:#f2ede7; color:#9a948c; }
.adm-badge.is-fs { background:var(--post-it); }
.adm-item-meta { font-size:13px; color:#8a8378; line-height:1.7; margin-top:6px; word-break:break-word; }
.adm-acts { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.adm-mask { display:none; position:fixed; inset:0; z-index:9500; background:rgba(45,45,45,.46); align-items:center; justify-content:center; padding:24px; }
.adm-mask.active { display:flex; }
.adm-modal { box-sizing:border-box; width:min(680px, 100%); max-height:min(calc(82dvh * var(--lw-zoom-inv, 1)), calc((100dvh - 96px) * var(--lw-zoom-inv, 1))); overflow-y:auto; overscroll-behavior:contain; background:var(--paper); border:2.5px solid var(--pencil); border-radius:var(--wobbly); box-shadow:var(--shadow-md); padding:18px 20px 16px; }
/* 自研日期时间选择器（不用浏览器原生 datetime 控件） */
.dt-pick { position:relative; }
.dt-display { display:flex; align-items:center; gap:8px; width:100%; padding:10px 14px; border:2px solid var(--pencil); border-radius:var(--wobbly-sm); background:var(--white); color:var(--pencil); font-family:var(--font-body); font-size:18px; cursor:pointer; text-align:left; box-shadow:var(--shadow-sm); }
.dt-display:hover, .dt-display.is-open { background:var(--post-it); }
.dt-display svg { flex-shrink:0; }
.dt-pop { box-sizing:border-box; display:none; position:absolute; left:0; right:0; top:calc(100% + 6px); z-index:20; background:var(--white); border:2.5px solid var(--pencil); border-radius:var(--wobbly-sm); box-shadow:var(--shadow-md); padding:10px 12px 12px; max-height:min(460px, calc((100vh - 80px) * var(--lw-zoom-inv, 1))); overflow-y:auto; overscroll-behavior:contain; }
.dt-pick.is-open .dt-pop { display:block; }
.dt-pick.is-open .dt-pop.is-up { top:auto; bottom:calc(100% + 6px); }
.dt-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:6px; }
.dt-month { font-family:var(--font-heading); font-size:17px; color:var(--pencil); }
.dt-nav { width:34px; height:34px; border:2px solid var(--pencil); border-radius:50%; background:var(--white); color:var(--pencil); cursor:pointer; font-size:18px; line-height:1; box-shadow:2px 2px 0 var(--pencil); }
.dt-nav:hover { background:var(--old-paper); }
.dt-week, .dt-days { display:grid; grid-template-columns:repeat(7, 1fr); gap:4px; }
.dt-week span { text-align:center; font-size:12px; color:#9a948c; padding:2px 0; }
.dt-day { border:1.5px solid transparent; border-radius:8px; background:transparent; color:var(--pencil); font-size:15px; padding:6px 0; cursor:pointer; font-family:var(--font-body); }
.dt-day:hover { background:var(--old-paper); border-color:var(--pencil); }
.dt-day.is-other { color:#c9c2b6; }
.dt-day.is-today { border-color:var(--blue); color:var(--blue); font-weight:700; }
.dt-day.is-sel { background:var(--blue); border-color:var(--blue); color:var(--white); font-weight:700; }
.dt-time { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-top:10px; padding-top:8px; border-top:1.5px dashed var(--old-paper); }
.dt-time-label { font-size:12px; color:#9a948c; text-align:center; margin-bottom:4px; }
.dt-scroll { display:flex; flex-wrap:wrap; gap:3px; max-height:112px; overflow-y:auto; overscroll-behavior:contain; justify-content:center; }
.dt-num { min-width:34px; padding:4px 6px; border:1.5px solid var(--pencil); border-radius:8px; background:var(--white); color:var(--pencil); font-size:14px; cursor:pointer; font-family:var(--font-body); }
.dt-num:hover { background:var(--post-it); }
.dt-num.is-sel { background:var(--pencil); color:var(--white); }
.dt-foot { display:flex; justify-content:flex-end; gap:8px; margin-top:10px; }
.adm-modal-head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding-bottom:10px; border-bottom:2px dashed var(--old-paper); margin-bottom:14px; }
.adm-modal-title { font-family:var(--font-heading); font-size:20px; color:var(--pencil); }
.adm-x { width:34px; height:34px; border:2px solid var(--pencil); border-radius:50%; background:var(--white); color:var(--pencil); font-size:20px; line-height:1; cursor:pointer; box-shadow:var(--shadow-sm); }
.adm-field { margin-bottom:12px; }
.adm-label { display:block; font-family:var(--font-heading); font-size:15px; color:var(--pencil); margin-bottom:5px; }
.adm-help { font-size:13px; color:#8a8378; line-height:1.65; margin-top:4px; }
.adm-grid2 { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:10px; }
.adm-checks { display:flex; flex-wrap:wrap; gap:6px 14px; padding:8px 10px; border:2px solid var(--pencil); border-radius:var(--wobbly-sm); background:var(--white); }
.adm-check { display:inline-flex; align-items:center; gap:5px; font-size:15px; color:var(--pencil); cursor:pointer; }
.adm-checks input { width:17px; height:17px; accent-color:var(--red); }
.adm-seg2 { display:flex; gap:8px; flex-wrap:wrap; }
.adm-seg2 button { flex:1; min-width:110px; padding:7px 10px; border:2px solid var(--pencil); border-radius:var(--wobbly-sm); background:var(--white); color:var(--pencil); font-family:var(--font-heading); font-size:15px; cursor:pointer; box-shadow:2px 2px 0 var(--pencil); }
.adm-seg2 button.is-active { background:var(--pencil); color:var(--white); }
.adm-foot { display:flex; justify-content:flex-end; gap:10px; margin-top:14px; padding-top:12px; border-top:2px dashed var(--old-paper); flex-wrap:wrap; align-items:center; }
.adm-err { color:var(--red); font-size:14px; line-height:1.6; min-height:20px; }
.adm-ok { color:#256b3c; font-size:14px; line-height:1.6; min-height:20px; }
.adm-ai-table { width:100%; border-collapse:collapse; font-size:14px; }
.adm-ai-table th { background:var(--old-paper); color:var(--pencil); font-family:var(--font-heading); text-align:left; padding:8px 10px; border-bottom:2px solid var(--old-paper); white-space:nowrap; }
.adm-ai-table td { padding:8px 10px; border-bottom:1.5px solid var(--old-paper); vertical-align:middle; }
.adm-ai-table tr:last-child td { border-bottom:none; }
.adm-empty { text-align:center; padding:26px 16px; border:2px dashed var(--old-paper); border-radius:var(--wobbly-sm); color:#9a948c; font-size:15px; }
@media (max-width: 600px) { .adm-modal { padding:14px; } .adm-item { padding:10px; } }

/* 2.6.4：APP 双架构安装包管理卡片 */
.apk-manager { margin-top:14px; padding:14px; background:var(--post-it); border:2px solid var(--pencil); border-radius:var(--wobbly-sm); }
.apk-manager-head { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:12px; }
.apk-manager-title { font-family:var(--font-heading); font-size:17px; color:var(--pencil); display:flex; align-items:center; gap:6px; }
.apk-manager-sub { font-size:13px; color:#7d766c; line-height:1.7; margin-top:4px; }
.apk-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px; }
@media (max-width: 760px) { .apk-grid { grid-template-columns:1fr; } }
.apk-card { display:flex; flex-direction:column; gap:10px; border:2px solid var(--pencil); border-radius:var(--wobbly-sm); background:var(--white); padding:14px; box-shadow:var(--shadow-sm); min-width:0; }
.apk-card-head { display:flex; align-items:flex-start; justify-content:space-between; gap:8px; flex-wrap:wrap; }
.apk-title { font-family:var(--font-heading); font-size:17px; color:var(--pencil); display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.apk-sub { font-size:13px; color:#8a8378; margin-top:3px; line-height:1.5; }
.apk-badge { font-size:12px; padding:1px 7px; border-radius:999px; border:1.5px solid var(--pencil); background:var(--paper); color:var(--pencil); font-family:var(--font-body); white-space:nowrap; }
.apk-badge.is-rec { background:#e8f6ea; border-color:#2d7a46; color:#256b3c; font-weight:700; }
.apk-badge.is-old { background:#fff6d8; border-color:#b8860b; color:#8a6508; }
.apk-source { font-size:12px; padding:2px 8px; border-radius:999px; border:1.5px solid var(--old-paper); background:var(--paper); color:#8a8378; white-space:nowrap; }
.apk-source.is-local { background:#e8f6ea; border-color:#2d7a46; color:#256b3c; font-weight:700; }
.apk-source.is-github { background:#f2ede7; color:#7d766c; }
.apk-meta { font-size:13px; line-height:1.75; color:var(--pencil); background:var(--paper); border:1.5px dashed var(--old-paper); border-radius:var(--wobbly-sm); padding:8px 10px; word-break:break-word; }
.apk-meta.is-empty { color:#8a8378; }
.apk-meta .apk-notes { opacity:.8; margin-top:2px; }
.apk-tip { margin-top:4px; color:#8a6508; font-size:12.5px; line-height:1.6; }
.apk-drop { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:5px; text-align:center; padding:14px 10px; border:2px dashed var(--pencil); border-radius:var(--wobbly-sm); background:var(--paper); color:var(--pencil); cursor:pointer; transition:background .12s, border-color .12s, box-shadow .12s; }
.apk-drop:hover { background:var(--post-it); }
.apk-drop.is-drag { border-color:var(--blue); background:rgba(45,93,161,.08); box-shadow:0 0 0 3px rgba(45,93,161,.15); }
.apk-drop.has-file { border-style:solid; background:var(--post-it); }
.apk-drop-main { font-family:var(--font-heading); font-size:15px; }
.apk-drop-sub { font-size:12.5px; color:#8a8378; line-height:1.55; word-break:break-word; }
.apk-drop-sub.is-err { color:var(--red); }
.apk-actions { display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; }
.apk-actions form { margin:0; }
.apk-actions .btn { white-space:nowrap; }
</style>

<div class="card" id="sec-announce" style="margin-bottom:16px;scroll-margin-top:60px;">
    <div class="adm-head">
        <div>
            <h2><?php echo lwIcon('megaphone', 20); ?> 公告管理</h2>
            <div class="adm-sub">
                当前 <b id="annTotal"><?php echo count($announcements); ?></b> 条 ·
                服务器时间 <b style="color:var(--red);" id="annServerNow"><?php echo date('Y-m-d H:i'); ?></b>
                （以此为准）<br>公告仅在「开始～结束」时间段内显示；同一时间段同类型（横幅 / 超级霸屏）只允许一条，两类可共存。
            </div>
        </div>
        <button type="button" class="btn btn-primary" onclick="openAnnModal()" style="white-space:nowrap;">＋ 发布公告</button>
    </div>

    <?php if (count($announcements) > 0): ?>
    <div class="adm-list adm-ann-list" id="annList">
        <?php foreach ($announcements as $ann):
            $nowTs = time();
            $aStart = strtotime((string)($ann['start_time'] ?? ''));
            $aEnd = strtotime((string)($ann['end_time'] ?? ''));
            $aActive = $aStart !== false && $aEnd !== false && $aStart <= $nowTs && $aEnd >= $nowTs;
            $aFuture = $aStart !== false && $aEnd !== false && $aStart > $nowTs;
            $aMode = ($ann['mode'] ?? 'banner') === 'fullscreen';
            $aClasses = $ann['target_classes'] ?? [];
            $clsText = in_array('all', $aClasses, true) ? '全部班级' : implode('、', array_map(function($id) use ($classes) { return (string)($classes[$id]['name'] ?? $id); }, $aClasses));
            $platText = implode(' / ', array_map(function($p) { return $p === 'web' ? 'Web' : ($p === 'app' ? 'APP' : $p); }, $ann['target_platforms'] ?? []));
        ?>
        <div class="adm-item">
            <div class="adm-item-main">
                <div class="adm-item-content"><?php echo nl2br(htmlspecialchars((string)($ann['content'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></div>
                <div class="adm-badges">
                    <?php if ($aActive): ?><span class="adm-badge is-on">进行中</span>
                    <?php elseif ($aFuture): ?><span class="adm-badge is-future">待生效</span>
                    <?php else: ?><span class="adm-badge is-expired">已过期</span><?php endif; ?>
                    <span class="adm-badge<?php echo $aMode ? ' is-fs' : ''; ?>"><?php echo $aMode ? '超级霸屏 · ' . (int)($ann['fullscreen_seconds'] ?? 1) . ' 秒' : '顶部横幅'; ?></span>
                    <span class="adm-badge"><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?php echo htmlspecialchars((string)($ann['color'] ?? '#ff4d4d'), ENT_QUOTES, 'UTF-8'); ?>;margin-right:4px;"></span><?php echo htmlspecialchars((string)($ann['color'] ?? '#ff4d4d'), ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="adm-badge"><?php echo htmlspecialchars($platText); ?></span>
                    <?php if (!empty($ann['allow_close'])): ?><span class="adm-badge">允许关闭</span><?php endif; ?>
                </div>
                <div class="adm-item-meta">
                    目标：<?php echo htmlspecialchars($clsText); ?><br>
                    <?php echo htmlspecialchars((string)($ann['start_time'] ?? '')); ?> ～ <?php echo htmlspecialchars((string)($ann['end_time'] ?? '')); ?>
                </div>
            </div>
            <div class="adm-acts adm-acts-col">
                <?php if ($aActive): ?>
                <button type="button" class="btn btn-secondary btn-sm" onclick="openAnnModal(<?php echo htmlspecialchars(json_encode((string)$ann['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">编辑</button>
                <?php endif; ?>
                <form method="post" style="display:inline;margin:0;" onsubmit="return lwConfirmSubmit(this, '确认删除此公告？', { okText: '删除', danger: true })">
                    <input type="hidden" name="action" value="delete_announcement">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="id" value="<?php echo htmlspecialchars((string)$ann['id']); ?>">
                    <button type="submit" class="btn btn-danger btn-sm">删除</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="adm-empty">还没有公告，点击右上角「＋ 发布公告」创建第一条。</div>
    <?php endif; ?>
</div>

<!-- 发布 / 编辑公告模态框 -->
<div class="adm-mask" id="annModal" role="dialog" aria-modal="true" aria-labelledby="annModalTitle">
    <div class="adm-modal">
        <div class="adm-modal-head">
            <div class="adm-modal-title" id="annModalTitle">发布公告</div>
            <button type="button" class="adm-x" onclick="closeAnnModal()" aria-label="关闭">×</button>
        </div>
        <form id="annForm" method="post" autocomplete="off">
            <input type="hidden" name="action" value="save_announcement">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="ann_id" id="annIdInput" value="">

            <div class="adm-field">
                <label class="adm-label" for="annContent">公告内容 * <span style="font-weight:400;color:#8a8378;font-size:13px;">（纯文本，支持换行；<span id="annCount">0</span>/<span id="annMax">200</span> 字）</span></label>
                <textarea id="annContent" name="content" class="input" rows="4" maxlength="200" placeholder="例如：周五下午进行默写测试，请同学们提前复习。" required style="width:100%;resize:vertical;line-height:1.7;"></textarea>
                <div class="adm-help" id="annLimitHint">顶部横幅最多 200 字（跑马灯循环滚动）。</div>
            </div>

            <div class="adm-field">
                <label class="adm-label">提醒类型</label>
                <div class="adm-seg2" id="annModeSeg">
                    <button type="button" data-mode="banner" class="is-active">顶部横幅</button>
                    <button type="button" data-mode="fullscreen">超级霸屏</button>
                </div>
                <input type="hidden" name="mode" id="annMode" value="banner">
                <div class="adm-help" id="annModeHelp">顶部横幅：页面顶部跑马灯滚动。</div>
            </div>

            <div class="adm-field">
                <label class="adm-label" for="annColor">公告颜色</label>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="color" id="annColor" name="color" value="#ff4d4d" style="width:48px;height:40px;border:2px solid var(--pencil);border-radius:var(--wobbly-sm);padding:2px;background:var(--white);cursor:pointer;">
                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <?php foreach (['#ff4d4d' => '红', '#2d6cdf' => '蓝', '#2d7a46' => '绿', '#b8860b' => '金', '#6b3fa0' => '紫'] as $hex => $name): ?>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('annColor').value='<?php echo $hex; ?>'" title="<?php echo $name; ?>" style="width:30px;height:30px;padding:0;background:<?php echo $hex; ?>;border-color:var(--pencil);"></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="adm-field" id="annFsWrap" style="display:none;">
                <label class="adm-label" for="annFsSeconds">霸屏时长（秒，1～5）</label>
                <input type="number" id="annFsSeconds" name="fullscreen_seconds" class="input" min="1" max="5" value="1" style="width:120px;">
            </div>

            <div class="adm-field">
                <label class="adm-label">目标班级 *</label>
                <div class="adm-checks" id="annClassBox">
                    <label class="adm-check"><input type="checkbox" id="annAllClasses" name="target_classes[]" value="all" checked onchange="syncAnnAllClasses()"> 全部班级</label>
                    <?php foreach ($allClassIds as $cid): ?>
                    <label class="adm-check"><input type="checkbox" class="ann-class-cb" name="target_classes[]" value="<?php echo htmlspecialchars((string)$cid, ENT_QUOTES, 'UTF-8'); ?>" disabled onchange="syncAnnAllClasses()"> <?php echo htmlspecialchars((string)($classes[$cid]['name'] ?? $cid)); ?></label>
                    <?php endforeach; ?>
                </div>
                <div class="adm-help">勾选「全部班级」会推送给所有班级（含以后新建）；也可以只给指定班级。</div>
            </div>

            <div class="adm-field">
                <label class="adm-label">投送平台 *</label>
                <div class="adm-checks">
                    <label class="adm-check"><input type="checkbox" name="target_platforms[]" value="web" checked> Web 网页端</label>
                    <label class="adm-check"><input type="checkbox" name="target_platforms[]" value="app" checked> APP 客户端</label>
                </div>
            </div>

            <div class="adm-field">
                <label class="adm-label">起止时间 *（开始时间 ～ 结束时间）</label>
                <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;">
                    <div style="flex:1 1 240px;min-width:0;">
                        <div style="font-size:13px;color:#8a8378;margin-bottom:4px;">开始时间</div>
                        <div class="dt-pick" id="annStartPick">
                            <button type="button" class="dt-display" id="annStartShow" onclick="dtToggle('start')" aria-haspopup="dialog" aria-expanded="false">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                <span id="annStartShowText">选择时间</span>
                            </button>
                            <input type="hidden" id="annStart" name="start_time" value="">
                            <div class="dt-pop" id="annStartPop" role="dialog" aria-label="选择开始时间">
                                <div class="dt-head">
                                    <button type="button" class="dt-nav" onclick="dtMonth('start',-1)" aria-label="上个月">‹</button>
                                    <span class="dt-month" id="annStartMonth"></span>
                                    <button type="button" class="dt-nav" onclick="dtMonth('start',1)" aria-label="下个月">›</button>
                                </div>
                                <div class="dt-week"><span>一</span><span>二</span><span>三</span><span>四</span><span>五</span><span>六</span><span>日</span></div>
                                <div class="dt-days" id="annStartDays"></div>
                                <div class="dt-time">
                                    <div><div class="dt-time-label">时</div><div class="dt-scroll" id="annStartHours"></div></div>
                                    <div><div class="dt-time-label">分</div><div class="dt-scroll" id="annStartMinutes"></div></div>
                                </div>
                                <div class="dt-foot">
                                    <button type="button" class="btn btn-sm btn-secondary" onclick="dtNow('start')">此刻</button>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="dtClose('start')">完成</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div style="flex:1 1 240px;min-width:0;">
                        <div style="font-size:13px;color:#8a8378;margin-bottom:4px;">结束时间</div>
                        <div class="dt-pick" id="annEndPick">
                            <button type="button" class="dt-display" id="annEndShow" onclick="dtToggle('end')" aria-haspopup="dialog" aria-expanded="false">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                <span id="annEndShowText">选择时间</span>
                            </button>
                            <input type="hidden" id="annEnd" name="end_time" value="">
                            <div class="dt-pop" id="annEndPop" role="dialog" aria-label="选择结束时间">
                                <div class="dt-head">
                                    <button type="button" class="dt-nav" onclick="dtMonth('end',-1)" aria-label="上个月">‹</button>
                                    <span class="dt-month" id="annEndMonth"></span>
                                    <button type="button" class="dt-nav" onclick="dtMonth('end',1)" aria-label="下个月">›</button>
                                </div>
                                <div class="dt-week"><span>一</span><span>二</span><span>三</span><span>四</span><span>五</span><span>六</span><span>日</span></div>
                                <div class="dt-days" id="annEndDays"></div>
                                <div class="dt-time">
                                    <div><div class="dt-time-label">时</div><div class="dt-scroll" id="annEndHours"></div></div>
                                    <div><div class="dt-time-label">分</div><div class="dt-scroll" id="annEndMinutes"></div></div>
                                </div>
                                <div class="dt-foot">
                                    <button type="button" class="btn btn-sm btn-secondary" onclick="dtNow('end')">此刻</button>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="dtClose('end')">完成</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="adm-help">点击时间框，用日历按钮和时/分按钮选择；起止时间必须晚于当前或按需设置。</div>
            </div>

            <div class="adm-field">
                <label class="adm-check"><input type="checkbox" id="annAllowClose" name="allow_close" value="1" checked> 允许用户手动关闭这条公告</label>
                <div class="adm-help">取消勾选后，用户无法关闭，公告在结束时间前会一直显示（超级霸屏仍会在配置时长后自动消失，但下次站内跳转仍会出现）。</div>
            </div>

            <div class="adm-err" id="annFormError" role="alert"></div>
            <div class="adm-foot">
                <button type="button" class="btn btn-secondary" onclick="closeAnnModal()">取消</button>
                <button type="submit" class="btn btn-primary" id="annSubmitBtn">发布公告</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var ANN_LIST = <?php
        $annJs = [];
        foreach ($announcements as $a) {
            $annJs[(string)($a['id'] ?? '')] = [
                'id' => (string)($a['id'] ?? ''),
                'content' => (string)($a['content'] ?? ''),
                'color' => (string)($a['color'] ?? '#ff4d4d'),
                'mode' => ($a['mode'] ?? 'banner') === 'fullscreen' ? 'fullscreen' : 'banner',
                'fullscreen_seconds' => (int)($a['fullscreen_seconds'] ?? 1),
                'target_classes' => array_values($a['target_classes'] ?? []),
                'target_platforms' => array_values($a['target_platforms'] ?? []),
                'allow_close' => !empty($a['allow_close']),
                'start_time' => (string)($a['start_time'] ?? ''),
                'end_time' => (string)($a['end_time'] ?? ''),
            ];
        }
        echo json_encode($annJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?>;
    var ANN_SERVER_NOW = <?php echo json_encode(date('Y-m-d\TH:i'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var $ = function (id) { return document.getElementById(id); };
    function pad(n) { return String(n).length < 2 ? '0' + n : String(n); }
    function nowLocal() { return String(ANN_SERVER_NOW || '').replace('T', ' '); }
    function plusHour(localStr) {
        var d = new Date(localStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return localStr;
        d.setHours(d.getHours() + 1);
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }
    function toLocalInput(s) { return String(s || '').replace('T', ' ').slice(0, 16); }
    function dtCap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
    function dtFmt(y, m, d, hh, mm) { return y + '-' + pad(m) + '-' + pad(d) + ' ' + pad(hh) + ':' + pad(mm); }
    function dtParse(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(v || ''));
        if (!m) return null;
        return { y: +m[1], m: +m[2], d: +m[3], hh: +m[4], mm: +m[5] };
    }
    // 自研日期/时间选择器：日历按钮 + 时/分按钮，不依赖浏览器原生 datetime-local
    var dtState = { start: null, end: null };
    function dtSyncHidden(key) {
        var st = dtState[key];
        if (!st) return;
        var v = dtFmt(st.y, st.m, st.d, st.hh, st.mm);
        $(key === 'start' ? 'annStart' : 'annEnd').value = v;
        $('ann' + dtCap(key) + 'ShowText').textContent = v;
    }
    function dtRender(key) {
        var st = dtState[key];
        if (!st) return;
        $('ann' + dtCap(key) + 'Month').textContent = st.viewY + ' 年 ' + st.viewM + ' 月';
        var firstDow = (new Date(st.viewY, st.viewM - 1, 1).getDay() + 6) % 7; // 周一为第一列
        var count = new Date(st.viewY, st.viewM, 0).getDate();
        var todayStr = nowLocal().slice(0, 10);
        var html = '';
        for (var i = 0; i < firstDow; i++) html += '<span class="dt-day is-other" aria-hidden="true"></span>';
        for (var d = 1; d <= count; d++) {
            var ds = st.viewY + '-' + pad(st.viewM) + '-' + pad(d);
            var cls = 'dt-day';
            if (ds === st.y + '-' + pad(st.m) + '-' + pad(st.d)) cls += ' is-sel';
            if (ds === todayStr) cls += ' is-today';
            html += '<button type="button" class="' + cls + '" onclick="dtPickDay(\'' + key + '\',' + d + ')">' + d + '</button>';
        }
        $('ann' + dtCap(key) + 'Days').innerHTML = html;
        var hhHtml = '', mmHtml = '';
        for (var h = 0; h < 24; h++) hhHtml += '<button type="button" class="dt-num' + (h === st.hh ? ' is-sel' : '') + '" onclick="dtPickTime(\'' + key + '\',\'hh\',' + h + ')">' + pad(h) + '</button>';
        for (var mi = 0; mi < 60; mi++) mmHtml += '<button type="button" class="dt-num' + (mi === st.mm ? ' is-sel' : '') + '" onclick="dtPickTime(\'' + key + '\',\'mm\',' + mi + ')">' + pad(mi) + '</button>';
        $('ann' + dtCap(key) + 'Hours').innerHTML = hhHtml;
        $('ann' + dtCap(key) + 'Minutes').innerHTML = mmHtml;
        dtSyncHidden(key);
    }
    window.dtSet = function (key, val) {
        var p = dtParse(val);
        if (!p) {
            dtState[key] = null;
            $(key === 'start' ? 'annStart' : 'annEnd').value = '';
            $('ann' + dtCap(key) + 'ShowText').textContent = '选择时间';
            return;
        }
        dtState[key] = { y: p.y, m: p.m, d: p.d, hh: p.hh, mm: p.mm, viewY: p.y, viewM: p.m };
        dtSyncHidden(key);
    };
    window.dtPickDay = function (key, d) {
        var st = dtState[key]; if (!st) return;
        st.y = st.viewY; st.m = st.viewM; st.d = d;
        dtRender(key);
    };
    window.dtMonth = function (key, delta) {
        var st = dtState[key]; if (!st) return;
        var dt = new Date(st.viewY, st.viewM - 1 + delta, 1);
        st.viewY = dt.getFullYear(); st.viewM = dt.getMonth() + 1;
        dtRender(key);
    };
    window.dtPickTime = function (key, unit, val) {
        var st = dtState[key]; if (!st) return;
        if (unit === 'hh') st.hh = val; else st.mm = val;
        dtRender(key);
    };
    window.dtNow = function (key) {
        if (!dtState[key]) dtSet(key, nowLocal()); else dtSet(key, nowLocal());
        dtRender(key);
    };
    function dtCloseAll() {
        ['start', 'end'].forEach(function (k) {
            var wrap = $('ann' + dtCap(k) + 'Pick');
            if (wrap) wrap.classList.remove('is-open');
            var btn = $('ann' + dtCap(k) + 'Show');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }
    window.dtCloseAll = dtCloseAll;
    window.dtToggle = function (key) {
        var wrap = $('ann' + dtCap(key) + 'Pick');
        var wasOpen = wrap.classList.contains('is-open');
        dtCloseAll();
        if (wasOpen) return;
        if (!dtState[key]) dtSet(key, nowLocal());
        wrap.classList.add('is-open');
        $('ann' + dtCap(key) + 'Show').setAttribute('aria-expanded', 'true');
        dtRender(key);
        // 弹窗本身在滚动容器里：展开后若下方空间不足，自动翻到按钮上方，必要时限制高度内部滚动
        var pop = $('ann' + dtCap(key) + 'Pop');
        var btn = $('ann' + dtCap(key) + 'Show');
        if (pop && btn) {
            pop.classList.remove('is-up');
            pop.style.maxHeight = '';
            var pr = pop.getBoundingClientRect();
            var br = btn.getBoundingClientRect();
            var gap = 18;
            var down = window.innerHeight - br.bottom - gap;
            var up = br.top - gap;
            var need = pr.height;
            var useUp = need > down && up > down;
            if (useUp) pop.classList.add('is-up');
            var avail = Math.max(120, useUp ? up : down);
            if (need > avail) {
                // avail 是屏幕像素；内联 max-height 用 CSS 像素，需要乘字号缩放系数
                var invZ = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--lw-zoom-inv')) || 1;
                pop.style.maxHeight = (Math.min(460, Math.max(120, avail)) * invZ) + 'px';
            }
        }
    };
    window.dtClose = function (key) { dtCloseAll(); };
    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('.dt-pick')) dtCloseAll();
    });

    function currentMode() { return $('annMode').value === 'fullscreen' ? 'fullscreen' : 'banner'; }
    function modeLimit() { return currentMode() === 'fullscreen' ? 60 : 200; }
    function updateCount() {
        var c = $('annContent');
        var len = (c.value || '').length;
        var max = modeLimit();
        $('annMax').textContent = max;
        $('annCount').textContent = len;
        $('annCount').style.color = len > max ? 'var(--red)' : '';
        c.maxLength = max;
    }
    function syncModeUI() {
        var full = currentMode() === 'fullscreen';
        document.querySelectorAll('#annModeSeg button').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-mode') === (full ? 'fullscreen' : 'banner'));
        });
        $('annFsWrap').style.display = full ? '' : 'none';
        $('annLimitHint').textContent = full
            ? '超级霸屏为全屏大字展示，最多 60 字（超过会溢出，请精简）。'
            : '顶部横幅最多 200 字（跑马灯循环滚动）。';
        $('annModeHelp').textContent = full ? '超级霸屏：站内跳转/切换标签时全屏展示，持续上方配置的秒数。' : '顶部横幅：页面顶部跑马灯滚动。';
        updateCount();
    }
    document.querySelectorAll('#annModeSeg button').forEach(function (b) {
        b.addEventListener('click', function () {
            $('annMode').value = b.getAttribute('data-mode');
            syncModeUI();
        });
    });
    $('annContent').addEventListener('input', updateCount);

    function syncAnnAllClasses() {
        var all = $('annAllClasses').checked;
        document.querySelectorAll('.ann-class-cb').forEach(function (cb) {
            cb.disabled = all;
            if (all) cb.checked = false;
        });
    }
    window.syncAnnAllClasses = function () {
        var all = $('annAllClasses').checked;
        document.querySelectorAll('.ann-class-cb').forEach(function (cb) {
            cb.disabled = all;
            if (all) cb.checked = false;
        });
    };

    window.openAnnModal = function (id) {
        var editing = id && ANN_LIST[id] ? ANN_LIST[id] : null;
        $('annModalTitle').textContent = editing ? '编辑公告' : '发布公告';
        $('annSubmitBtn').textContent = editing ? '保存修改' : '发布公告';
        $('annIdInput').value = editing ? editing.id : '';
        $('annFormError').textContent = '';
        $('annContent').value = editing ? editing.content : '';
        $('annColor').value = editing ? editing.color : '#ff4d4d';
        $('annMode').value = editing ? editing.mode : 'banner';
        $('annFsSeconds').value = editing ? editing.fullscreen_seconds : 1;
        $('annAllowClose').checked = editing ? !!editing.allow_close : true;
        var tc = editing ? editing.target_classes : ['all'];
        var all = tc.indexOf('all') >= 0;
        $('annAllClasses').checked = all;
        document.querySelectorAll('.ann-class-cb').forEach(function (cb) {
            cb.checked = !all && tc.indexOf(cb.value) >= 0;
            cb.disabled = all;
        });
        var tp = editing ? editing.target_platforms : ['web', 'app'];
        document.querySelectorAll('input[name="target_platforms[]"]').forEach(function (cb) {
            cb.checked = tp.indexOf(cb.value) >= 0;
        });
        dtCloseAll();
        dtSet('start', editing ? toLocalInput(editing.start_time) : nowLocal());
        dtSet('end', editing ? toLocalInput(editing.end_time) : plusHour(nowLocal()));
        syncModeUI();
        $('annModal').classList.add('active');
        setTimeout(function () { $('annContent').focus(); }, 120);
    };
    window.closeAnnModal = function () { dtCloseAll(); $('annModal').classList.remove('active'); };
    $('annModal').addEventListener('click', function (e) { if (e.target === $('annModal')) closeAnnModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && $('annModal').classList.contains('active')) closeAnnModal();
    });

    $('annForm').addEventListener('submit', function (e) {
        var form = this;
        var content = $('annContent').value.trim();
        var err = $('annFormError');
        err.textContent = '';
        if (!content) { err.textContent = '请填写公告内容'; e.preventDefault(); return; }
        if (content.length > modeLimit()) { err.textContent = '内容超过 ' + modeLimit() + ' 字上限，请精简'; e.preventDefault(); return; }
        var startVal = $('annStart').value, endVal = $('annEnd').value;
        if (!startVal || !endVal) { err.textContent = '请填写开始和结束时间'; e.preventDefault(); return; }
        if (startVal >= endVal) { err.textContent = '结束时间必须晚于开始时间'; e.preventDefault(); return; }
        var all = $('annAllClasses').checked;
        if (!all && !Array.from(document.querySelectorAll('.ann-class-cb')).some(function (c) { return c.checked; })) {
            err.textContent = '请至少选择一个目标班级'; e.preventDefault(); return;
        }
        if (!Array.from(document.querySelectorAll('input[name="target_platforms[]"]')).some(function (c) { return c.checked; })) {
            err.textContent = '请至少选择一个投送平台'; e.preventDefault(); return;
        }
        if (form.dataset.lwOk === '1') return;
        if (startVal > nowLocal()) {
            e.preventDefault();
            lwConfirm('开始时间（' + startVal + '）晚于服务器当前时间（' + nowLocal() + '），公告需到点才显示。', { title: '这个公告不会立刻显示', okText: '照常保存' })
                .then(function (ok) { if (ok) { form.dataset.lwOk = '1'; form.submit(); } });
        }
    });
})();
</script>

<script>
// 真正的后台分区：左侧选择功能，右侧只显示该功能。
(function () {
    var links = Array.prototype.slice.call(document.querySelectorAll('.admin-side-link'));
    var sections = Array.prototype.slice.call(document.querySelectorAll('.admin-sections > [id^="sec-"]'));
    if (!links.length || !sections.length) return;
    sections.forEach(function (s) { s.classList.add('admin-section'); });

    function resolveId(id) {
        return sections.some(function (s) { return s.id === id; }) ? id : 'sec-overview';
    }
    function showSection(id) {
        id = resolveId(id);
        sections.forEach(function (s) { s.classList.toggle('active', s.id === id); });
        links.forEach(function (a) {
            var active = a.getAttribute('href') === '#' + id;
            a.classList.toggle('active', active);
            if (active) {
                var group = a.closest('details');
                if (group) group.open = true;
            }
        });
        try { localStorage.setItem('lw_admin_section', id); } catch (e) {}
        try { history.replaceState(null, '', '#' + id); } catch (e) {}
        try { window.scrollTo({ top: 0, behavior: 'auto' }); } catch (e) { window.scrollTo(0, 0); }
    }

    links.forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            showSection(a.getAttribute('href').slice(1));
        });
    });
    window.addEventListener('hashchange', function () {
        showSection(location.hash ? location.hash.slice(1) : 'sec-overview');
    });

    var initial = location.hash ? location.hash.slice(1) : '';
    if (!initial) {
        try { initial = localStorage.getItem('lw_admin_section') || ''; } catch (e) {}
    }
    showSection(initial || 'sec-overview');
})();
</script>

</div><!-- /admin-sections -->
</div><!-- /admin-main -->
</div><!-- /admin-shell -->

<?php endif; ?>
</div>

<!-- Delete Modal -->
<div class="modal" id="deleteModal">
    <div class="modal-content">
        <h3 class="modal-title"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--red)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><path d="M12 9v4M12 17h.01"/></svg> 删除班级</h3>
        <p style="text-align:center;margin-bottom:12px;color:var(--pencil);">请输入班级名确认删除：<br><b id="deleteClassName"></b></p>
        <form method="post">
            <input type="hidden" name="action" value="delete_class">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="class_id" id="deleteClassId">
            <div class="form-group">
                <input type="text" class="input" name="confirm_name" placeholder="输入班级名确认" required>
            </div>
            <div class="modal-btns">
                <button type="button" class="cancel" onclick="document.getElementById('deleteModal').classList.remove('active')">取消</button>
                <button type="submit" class="delete">确认删除</button>
            </div>
        </form>
    </div>
</div>

<!-- Reset Password Modal -->
<div class="modal" id="resetPwModal">
    <div class="modal-content">
        <h3 class="modal-title"><?php echo lwIcon('key', 18); ?> 重置班级口令</h3>
        <p style="text-align:center;margin-bottom:12px;color:var(--pencil);">班级：<b id="resetPwClassName"></b></p>
        <form method="post">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="class_id" id="resetPwClassId">
            <div class="form-group">
                <input type="password" class="input" name="new_password" placeholder="新口令（至少4位字母或数字）" minlength="4" pattern="[a-zA-Z0-9]+" required>
            </div>
            <div class="modal-btns">
                <button type="button" class="cancel" onclick="document.getElementById('resetPwModal').classList.remove('active')">取消</button>
                <button type="submit" class="submit">确认修改</button>
            </div>
        </form>
    </div>
</div>

<script>
/* 2.6.4：APP 安装包双架构上传 —— 点击选择 / 拖拽到对应卡片 / 选中后提示 */
function apkPick(input, abi) {
    var file = input && input.files && input.files[0];
    var sub = document.getElementById('apkPick-' + abi);
    var drop = document.querySelector('.apk-drop[data-abi="' + abi + '"]');
    var btn = document.querySelector('.apk-submit[data-abi="' + abi + '"]');
    if (!sub || !drop || !btn) return;
    if (!sub.dataset.defaultText) sub.dataset.defaultText = sub.textContent;
    var isReplace = btn.dataset.replace === '1';
    if (!file) {
        sub.classList.remove('is-err');
        drop.classList.remove('has-file');
        sub.textContent = sub.dataset.defaultText;
        btn.textContent = isReplace ? '替换安装包' : '上传安装包';
        return;
    }
    if (!/\.apk$/i.test(file.name)) {
        input.value = '';
        drop.classList.remove('has-file');
        sub.classList.add('is-err');
        sub.textContent = '只支持 .apk 文件，请重新选择';
        btn.textContent = isReplace ? '替换安装包' : '上传安装包';
        return;
    }
    sub.classList.remove('is-err');
    drop.classList.add('has-file');
    var mb = file.size / 1048576;
    var sizeTxt = mb >= 1 ? mb.toFixed(1) + ' MB' : Math.max(1, Math.round(file.size / 1024)) + ' KB';
    sub.textContent = '已选择：' + file.name + ' · ' + sizeTxt + '（点击可重新选择）';
    btn.textContent = isReplace ? '确认替换' : '上传所选文件';
}
function apkDropFile(input, abi, file) {
    if (!file) return;
    var sub = document.getElementById('apkPick-' + abi);
    var drop = document.querySelector('.apk-drop[data-abi="' + abi + '"]');
    if (sub && !sub.dataset.defaultText) sub.dataset.defaultText = sub.textContent;
    if (!/\.apk$/i.test(file.name)) {
        if (drop) drop.classList.remove('has-file');
        if (sub) {
            sub.classList.add('is-err');
            sub.textContent = '只支持 .apk 文件，请拖入 APK 安装包';
        }
        return;
    }
    try {
        var dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
    } catch (e) {
        if (typeof showToast === 'function') showToast('当前浏览器不支持拖拽赋值，请点击选择文件', 'error');
        return;
    }
    apkPick(input, abi);
}
document.querySelectorAll('.apk-card').forEach(function (card) {
    var abi = card.dataset.abi || '';
    var drop = card.querySelector('.apk-drop');
    var input = document.getElementById('apkFile-' + abi);
    if (!drop || !input) return;
    ['dragenter', 'dragover'].forEach(function (evt) {
        card.addEventListener(evt, function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (e.dataTransfer) { try { e.dataTransfer.dropEffect = 'copy'; } catch (err) {} }
            drop.classList.add('is-drag');
        });
    });
    ['dragleave', 'dragend'].forEach(function (evt) {
        card.addEventListener(evt, function (e) {
            if (evt === 'dragleave' && e.relatedTarget && card.contains(e.relatedTarget)) return;
            drop.classList.remove('is-drag');
        });
    });
    card.addEventListener('drop', function (e) {
        e.preventDefault();
        e.stopPropagation();
        drop.classList.remove('is-drag');
        var files = e.dataTransfer && e.dataTransfer.files;
        if (!files || !files.length) return;
        apkDropFile(input, abi, files[0]);
    });
});

function showDelete(id, name) {
    document.getElementById('deleteClassId').value = id;
    document.getElementById('deleteClassName').textContent = name;
    document.getElementById('deleteModal').classList.add('active');
}
function showResetPw(id, name) {
    document.getElementById('resetPwClassId').value = id;
    document.getElementById('resetPwClassName').textContent = name;
    document.getElementById('resetPwModal').classList.add('active');
}
document.querySelectorAll('.modal').forEach(m => {
    m.addEventListener('click', function(e) { if (e.target === m) m.classList.remove('active'); });
});

/* 兜底：万一 common.js 没加载成功（缓存/网络异常），至少弹原生确认框，
   而不是点了完全没反应。common.js 正常加载后会用同名全局函数覆盖它。 */
if (typeof window.lwConfirm !== 'function') {
    window.lwConfirm = function (message) { return Promise.resolve(window.confirm(message)); };
}
</script>
<!-- 后台也需要 common.js：lwConfirm / lwConfirmSubmit 定义在里面。
     此前漏引导致「开始更新」等按钮调用 lwConfirm 时抛 ReferenceError，
     表现就是点了毫无反应（2.2.2 修复）。 -->
<script src="common.js?v=15"></script>
</body>
</html>
