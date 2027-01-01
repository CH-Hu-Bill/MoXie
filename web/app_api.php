<?php

date_default_timezone_set('Asia/Shanghai');

require_once 'inc/db.php';
require_once 'inc/history.php';
require_once 'inc/security.php';
$config = require 'inc/config.php';

$allowedOrigins = $config['allowed_origins'] ?? [];
if (!is_array($allowedOrigins)) $allowedOrigins = [$allowedOrigins];
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowOrigin = lwAllowedOrigin($origin, $allowedOrigins);
if ($allowOrigin !== null) {
    header('Access-Control-Allow-Origin: ' . $allowOrigin);
    if ($allowOrigin !== '*') header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once 'inc/api.php';
require_once 'inc/app_auth.php';
require_once 'inc/ratelimit.php';
require_once 'inc/app_lib.php';
require_once 'inc/motion_photo.php';
require_once 'inc/gallery_compress.php';
require_once 'inc/version.php';
require_once 'inc/upload_limits.php';
require_once 'inc/app_apk.php';

Database::migrateAppData();
$lwUploadLimits = lwUploadLimits();

$action = trim(reqPost('action'));
if ($action === '') {
    // 请求体超过 post_max_size 时 PHP 会清空 $_POST/$_FILES → 以前误报“缺少 action 参数”
    if (lwPostBodyTooLarge()) appError(lwPostTooLargeMessage(), 'UPLOAD_TOO_LARGE', 413);
    appError('缺少 action 参数');
}

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';

function appRateLimit($bucket, $identity, $max, $windowSec) {
    list($allow, $retry) = RateLimiter::check($bucket, $identity, $max, $windowSec);
    if (!$allow) {
        header('Retry-After: ' . $retry);
        appError('操作过于频繁，请' . $retry . '秒后再试', 'RATE_LIMITED', 429);
    }
}

/** APP 图集分片上传：临时目录/清理/校验与 Web 端保持一致（分片大小随 php.ini 自适应，默认配置约 1.9MB，300M 部署 8MB）。 */
define('APP_GALLERY_CHUNK_BYTES', max(64 * 1024, (int)$lwUploadLimits['chunk']));
const APP_GALLERY_CHUNK_MAX_AGE = 3 * 3600;
function appGalleryChunkRoot($classId) {
    return Database::getClassDir($classId) . DIRECTORY_SEPARATOR . 'chunks';
}
function appGalleryChunkDir($classId, $uploadId) {
    return appGalleryChunkRoot($classId) . DIRECTORY_SEPARATOR . $uploadId;
}
function appGalleryChunkCleanup($classId, $only = null) {
    $root = appGalleryChunkRoot($classId);
    if (!is_dir($root)) return;
    $targets = $only !== null ? [$root . DIRECTORY_SEPARATOR . $only] : (glob($root . DIRECTORY_SEPARATOR . '*') ?: []);
    foreach ($targets as $dir) {
        if (!is_dir($dir)) continue;
        if ($only === null && (time() - (int)@filemtime($dir)) < APP_GALLERY_CHUNK_MAX_AGE) continue;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
    }
    @rmdir($root);
}

/** 图片宽高（用于 APP 瀑布流；读不到时返回 0，客户端回退到默认比例）。 */
function appGalleryImageDims($tmpPath) {
    if (!is_string($tmpPath) || !is_file($tmpPath)) return [0, 0];
    $info = @getimagesize($tmpPath);
    return is_array($info) ? [(int)$info[0], (int)$info[1]] : [0, 0];
}

/**
 * 知识库条目统一序列化（单词/句子/作文）。旧数据缺省视为 word。
 */
function appWordOut($w) {
    $type = $w['type'] ?? 'word';
    if (!in_array($type, ['word', 'sentence', 'essay'], true)) $type = 'word';
    return [
        'id' => (string)($w['id'] ?? ''),
        'word' => (string)($w['word'] ?? ''),
        'meaning' => (string)($w['meaning'] ?? ''),
        'pos' => (string)($w['pos'] ?? ''),
        'type' => $type,
        'title' => $w['title'] ?? '',
        'mindmap' => $w['mindmap'] ?? '',
    ];
}

/** 类型排序权重：单词 → 句子 → 作文 */
function appTypeRank($w) {
    $t = $w['type'] ?? 'word';
    return $t === 'sentence' ? 1 : ($t === 'essay' ? 2 : 0);
}

/** 按类型稳定排序（PHP 7.4 的 usort 不稳定，用原下标兜底） */
function appStableSortByType($list) {
    $decorated = [];
    foreach ($list as $i => $item) $decorated[] = [$i, $item];
    usort($decorated, function($a, $b) {
        $ra = appTypeRank($a[1]); $rb = appTypeRank($b[1]);
        if ($ra !== $rb) return $ra <=> $rb;
        return $a[0] <=> $b[0];
    });
    $out = [];
    foreach ($decorated as $d) $out[] = $d[1];
    return $out;
}

/** 知识库各类型条目数量 */
function appLibraryCounts($words) {
    $c = ['word' => 0, 'sentence' => 0, 'essay' => 0];
    foreach ($words as $w) {
        $t = $w['type'] ?? 'word';
        if ($t !== 'sentence' && $t !== 'essay') $t = 'word';
        $c[$t]++;
    }
    return $c;
}

/** 知识库内容指纹：APP 轮询它判断是否需要后台刷新 */
function appLibraryRev($words) {
    return appWordsRev($words);
}

/**
 * 三种类型各自「最近一个包含该类型的任务」中、该类型的最后一项 id。
 * 与网页端 words.php 的定位逻辑一致（例如最近任务只有作文，则作文更新，
 * 单词/句子仍指向各自最近的任务）。
 */
function appComputeLastIds($classId, $words = null) {
    if ($words === null) $words = Database::getWords($classId);
    $idType = [];
    foreach ($words as $w) {
        $t = $w['type'] ?? 'word';
        if ($t !== 'sentence' && $t !== 'essay') $t = 'word';
        $idType[(string)$w['id']] = $t;
    }
    $lastId = ['word' => null, 'sentence' => null, 'essay' => null];
    $found = ['word' => false, 'sentence' => false, 'essay' => false];
    $ordered = Database::getTasks($classId);
    uasort($ordered, function($a, $b) {
        $ca = $a['created_at'] ?? ($a['date'] ?? '');
        $cb = $b['created_at'] ?? ($b['date'] ?? '');
        return strcmp((string)$cb, (string)$ca);
    });
    foreach ($ordered as $t) {
        $lastOf = ['word' => null, 'sentence' => null, 'essay' => null];
        foreach (($t['word_ids'] ?? []) as $tid) {
            $ty = $idType[(string)$tid] ?? null;
            if ($ty !== null) $lastOf[$ty] = $tid;
        }
        foreach (['word', 'sentence', 'essay'] as $ty) {
            if ($found[$ty] || $lastOf[$ty] === null) continue;
            $found[$ty] = true;
            $lastId[$ty] = $lastOf[$ty];
        }
        if ($found['word'] && $found['sentence'] && $found['essay']) break;
    }
    return $lastId;
}

if ($action === 'register' || $action === 'claim_legacy') {
    appRateLimit('login', $clientIp, 10, 300);
    $name = appUsername();
    $password = reqPost('password');
    appValidateCredentials($name, $password);
    $uid = appFindUserId($name);
    if ($uid !== null) {
        $user = Database::getUser($uid);
        if ($user && !empty($user['password_hash'])) {
            appError('用户名已存在', null, 409);
        }
    }
    if ($uid === null) {
        if ($action === 'claim_legacy') {
            appError('旧用户不存在');
        }
        $tokens = Database::getTokens();
        do { $uid = 'u' . $tokens['next_uid']++; } while (Database::getUser($uid) !== null);
        Database::saveUser($uid, ['name' => $name, 'created_at' => date('Y-m-d H:i:s'), 'class_ids' => [], 'class_auth_versions' => [], 'wrong_words' => [], 'favorites' => []]);
        Database::updateTokens(function($latest) use ($tokens) { $latest['next_uid'] = $tokens['next_uid']; return $latest; });
    } else {
        $user = Database::getUser($uid);
        if ($user && $action === 'register') {
            Database::updateUser($uid, function($latest) {
                $latest['legacy_claimed_at'] = date('Y-m-d H:i:s');
                return $latest;
            });
        }
    }
    Database::updateUser($uid, function($latest) use ($password) {
        $latest['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        return $latest;
    });
    $updated = Database::getUser($uid);
    $tokens = Database::getTokens();
    list($token, $expires) = appNewToken($tokens, $uid);
    Database::saveTokens($tokens);
    appJson(['success' => true, 'data' => [
        'user_id' => $uid, 'name' => $name,
        'class_ids' => $updated['class_ids'] ?? [],
        'historian_classes' => array_values((array)($updated['historian_classes'] ?? [])),
        'token' => $token, 'expires_at' => $expires,
        'is_new' => empty($updated['legacy_claimed_at']),
    ]]);
}

if ($action === 'login') {
    appRateLimit('login', $clientIp, 10, 300);
    $name = appUsername();
    $password = reqPost('password');
    appValidateCredentials($name, $password);
    $uid = appFindUserId($name);

    if ($uid === null) {
        $tokens = Database::getTokens();
        do { $uid = 'u' . $tokens['next_uid']++; } while (Database::getUser($uid) !== null);
        $user = ['name' => $name, 'created_at' => date('Y-m-d H:i:s'), 'class_ids' => [], 'class_auth_versions' => [], 'wrong_words' => [], 'favorites' => []];
        $user['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        Database::saveUser($uid, $user);
        Database::updateTokens(function($latest) use ($tokens) { $latest['next_uid'] = $tokens['next_uid']; return $latest; });
        list($token, $expires) = appNewToken($tokens, $uid);
        Database::saveTokens($tokens);
        appJson(['success' => true, 'data' => [
            'user_id' => $uid, 'name' => $name, 'class_ids' => [],
            'historian_classes' => [],
            'token' => $token, 'expires_at' => $expires, 'is_new' => true,
        ]]);
    }

    $user = Database::getUser($uid);
    if (empty($user['password_hash'])) {
        Database::updateUser($uid, function($latest) use ($password) {
            $latest['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $latest['legacy_claimed_at'] = date('Y-m-d H:i:s');
            return $latest;
        });
        $user = Database::getUser($uid);
        $tokens = Database::getTokens();
        list($token, $expires) = appNewToken($tokens, $uid);
        Database::saveTokens($tokens);
        appJson(['success' => true, 'data' => [
            'user_id' => $uid, 'name' => $user['name'],
            'class_ids' => $user['class_ids'] ?? [],
            'historian_classes' => array_values((array)($user['historian_classes'] ?? [])),
            'token' => $token, 'expires_at' => $expires, 'is_new' => false,
            'consent' => !empty($user['consent']),
            'consent_map' => $user['consent_map'] ?? (object)[],
        ]]);
    }
    if (!password_verify($password, $user['password_hash'])) appError('用户名或密码错误', null, 401);
    $tokens = Database::getTokens();
    list($token, $expires) = appNewToken($tokens, $uid);
    Database::saveTokens($tokens);
    appJson(['success' => true, 'data' => [
        'user_id' => $uid, 'name' => $user['name'],
        'class_ids' => $user['class_ids'] ?? [],
        'historian_classes' => array_values((array)($user['historian_classes'] ?? [])),
        'token' => $token, 'expires_at' => $expires, 'is_new' => false,
        'consent' => !empty($user['consent']),
        'consent_map' => $user['consent_map'] ?? (object)[],
    ]]);
}

if ($action === 'get_classes') {
    // 2.5.0：关闭匿名班级枚举（VULN-04），登录后才能读取班级名称列表用于绑定
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    $list = [];
    foreach (Database::getClasses() as $cid => $class) {
        $list[] = ['id' => $cid, 'name' => $class['name'], 'has_password' => !empty($class['password_hash'])];
    }
    appJson(['success' => true, 'data' => $list]);
}

if ($action === 'auto_login') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    appJson(['success' => true, 'data' => [
        'user_id' => $userId, 'name' => $authUser['name'] ?? '',
        'class_ids' => $authUser['class_ids'] ?? [],
        'historian_classes' => array_values((array)($authUser['historian_classes'] ?? [])),
        'consent' => !empty($authUser['consent']),
        'consent_map' => $authUser['consent_map'] ?? (object)[],
    ]]);
}

if ($action === 'get_historian_classes') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    $classes = Database::getClasses();
    $list = [];
    foreach ((array)($authUser['historian_classes'] ?? []) as $cid) {
        if (!isset($classes[$cid])) continue;
        $list[] = ['class_id' => (string)$cid, 'class_name' => (string)($classes[$cid]['name'] ?? $cid)];
    }
    appJson(['success' => true, 'data' => ['classes' => $list]]);
}

if ($action === 'delete_account') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    Database::deleteUser($userId);
    Database::updateTokens(function($data) use ($tokenHash) {
        unset($data['tokens'][$tokenHash]);
        return $data;
    });
    appJson(['success' => true]);
}

if ($action === 'get_my_classes') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    $classes = Database::getClasses();
    $list = [];
    foreach (($authUser['class_ids'] ?? []) as $cid) {
        if (isset($classes[$cid])) $list[] = ['class_id' => $cid, 'class_name' => $classes[$cid]['name']];
    }
    appJson(['success' => true, 'data' => ['classes' => $list]]);
}

if ($action === 'check_class') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
    $classes = Database::getClasses();
    if (!isset($classes[$classId])) appError('班级不存在或已被删除，请重新选择班级', 'CLASS_DELETED', 404);
    $current = appClassVersion($classes[$classId]);
    $stored = $authUser['class_auth_versions'][$classId] ?? null;
    if (!is_string($stored) || !hash_equals($current, $stored)) {
        appJson(['success' => true, 'data' => ['ok' => false, 'need_relogin' => true, 'message' => '班级口令已变更，请重新输入密码']]);
    }
    appJson(['success' => true, 'data' => ['ok' => true, 'need_relogin' => false, 'message' => '']]);
}

if ($action === 'get_profile') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    appJson(['success' => true, 'data' => [
        'user_id' => $userId, 'name' => $authUser['name'] ?? '',
        'class_ids' => $authUser['class_ids'] ?? [],
        'historian_classes' => array_values((array)($authUser['historian_classes'] ?? [])),
        'consent' => !empty($authUser['consent']),
        'consent_map' => $authUser['consent_map'] ?? (object)[],
    ]]);
}

if ($action === 'set_global_consent') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    $allow = reqPost('consent', reqPost('allow', '0')) === '1';
    Database::updateUser($userId, function($data) use ($allow) {
        $data['consent'] = $allow;
        if (!isset($data['consent_map']) || !is_array($data['consent_map'])) {
            $data['consent_map'] = [];
        }
        foreach (($data['class_ids'] ?? []) as $cid) {
            $data['consent_map'][$cid] = $allow;
        }
        return $data;
    });
    appJson(['success' => true, 'data' => ['consent' => $allow]]);
}

if ($action === 'check_version') {
    $current = trim(reqPost('current_version', '1.0'));
    $versions = Database::read('app_versions.json');
    if (!is_array($versions)) $versions = ['history' => []];
    $latest = (string)($versions['latest'] ?? LW_MIN_APP_VERSION);
    $minSupported = (string)($versions['min_supported'] ?? LW_MIN_APP_VERSION);
    $minWeb = (string)($versions['min_web_version'] ?? LW_MIN_WEB_VERSION);
    // 旧 app_versions.json 可能还停留在 1.x：最低支持版本不能低于 2.0.0
    if (version_compare($latest, $minSupported, '<')) $latest = $minSupported;
    $gate = appVersionGate($current, $latest, $minSupported, LW_WEB_VERSION, $minWeb);
    $notes = '';
    foreach (($versions['history'] ?? []) as $v) {
        if (($v['version'] ?? '') === $latest) { $notes = $v['notes'] ?? ''; break; }
    }
    // 2.6.4：向后兼容新增下载页地址与双架构包信息（旧 APP 忽略未知字段即可）
    $baseUrl = function_exists('lwBaseUrl') ? lwBaseUrl() : '';
    $apkVariantInfo = [];
    foreach (appApkResolve($versions, __DIR__ . '/apk') as $abi => $variant) {
        $isLocal = ($variant['source'] ?? '') === 'local';
        $apkVariantInfo[$abi] = [
            'abi' => $abi,
            'source' => $isLocal ? 'local' : 'github',
            'version' => (string)($variant['version'] ?? ''),
            'url' => $isLocal
                ? (($baseUrl !== '' ? $baseUrl : '') . '/' . (string)$variant['url'])
                : (string)$variant['url'],
            'size' => (int)($variant['size'] ?? 0),
            'uploaded_at' => (string)($variant['uploaded_at'] ?? ''),
        ];
    }
    appJson(['success' => true, 'data' => [
        'latest' => $latest,
        'has_update' => $gate['has_update'],
        'force_update' => $gate['force_update'],
        'min_supported' => $minSupported,
        'web_version' => LW_WEB_VERSION,
        'min_web_version' => $minWeb,
        'server_too_old' => $gate['server_too_old'],
        'api_version' => LW_API_VERSION,
        'notes' => $notes,
        'download_url' => ($baseUrl !== '' ? $baseUrl : '') . '/download_app.php',
        'apk_variants' => $apkVariantInfo,
    ]]);
}

if ($action === 'get_announcements') {
    list($userId, $authUser) = appRequireAuth();
    $classId = trim(reqPost('class_id'));
    if ($classId !== '') appRequireClass($userId, $classId);
    $platform = trim(reqPost('platform', 'app'));
    $announcements = Database::getAnnouncements();
    $nowTs = time();
    $result = [];
    foreach ($announcements as $ann) {
        $annStartTs = strtotime((string)($ann['start_time'] ?? ''));
        $annEndTs = strtotime((string)($ann['end_time'] ?? ''));
        if ($annStartTs === false || $annEndTs === false || $annStartTs > $nowTs || $annEndTs < $nowTs) continue;
        if (!in_array('all', $ann['target_classes'] ?? []) && !in_array($classId, $ann['target_classes'] ?? [])) continue;
        if (!in_array($platform, $ann['target_platforms'] ?? [])) continue;
        $result[] = $ann;
    }
    appJson(['success' => true, 'data' => $result]);
}

if ($action === 'get_csrf_token') {
    list($userId, $authUser, $tokenHash) = appRequireAuth();
    lwStartSession();
    $csrf = bin2hex(random_bytes(32));
    $_SESSION['app_csrf_' . $userId] = $csrf;
    appJson(['success' => true, 'data' => ['csrf_token' => $csrf]]);
}


list($userId, $authUser, $tokenHash) = appRequireAuth();

if ($action === 'logout') {
    Database::updateTokens(function($data) use ($tokenHash) {
        unset($data['tokens'][$tokenHash]);
        return $data;
    });
    appJson(['success' => true]);
}

if ($action === 'bind_class') {
    appRateLimit('bindpw', $clientIp, 10, 300);
    $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
    $classes = Database::getClasses();
    if (!isset($classes[$classId])) appError('班级不存在');
    $hash = (string)($classes[$classId]['password_hash'] ?? '');
    $classPassword = reqPost('password', reqPost('class_password'));
    // 2.5.0：严格闭环，没有口令哈希的旧班级也禁止直接绑定（需管理员重置口令）
    if ($hash === '' || !password_verify((string)$classPassword, $hash)) appError('口令错误或该班级尚未设置口令，请联系管理员');
    $version = appClassVersion($classes[$classId]);
    Database::updateUser($userId, function($data) use ($classId, $version) {
        $ids = $data['class_ids'] ?? [];
        if (!in_array($classId, $ids, true)) $ids[] = $classId;
        $data['class_ids'] = $ids;
        $data['class_auth_versions'][$classId] = $version;
        if (!isset($data['wrong_words'][$classId])) $data['wrong_words'][$classId] = [];
        if (!isset($data['consent_map']) || !is_array($data['consent_map'])) {
            $data['consent_map'] = [];
        }
        if (!array_key_exists($classId, $data['consent_map'])) {
            $data['consent_map'][$classId] = !empty($data['consent']);
        }
        return $data;
    });
    appJson(['success' => true, 'data' => ['class_id' => $classId, 'class_name' => $classes[$classId]['name'], 'auth_version' => (int)($classes[$classId]['auth_version'] ?? 1)]]);
}

if ($action === 'unbind_class') {
    $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
    Database::updateUser($userId, function($data) use ($classId) {
        $ids = $data['class_ids'] ?? [];
        $data['class_ids'] = array_values(array_filter($ids, function($id) use ($classId) { return $id !== $classId; }));
        unset($data['class_auth_versions'][$classId], $data['wrong_words'][$classId]);
        return $data;
    });
    appJson(['success' => true]);
}

$classActions = ['verify_class_password', 'get_words', 'get_library_meta', 'get_rev', 'search_word', 'add_word', 'ai_word', 'mark_wrong', 'unmark_wrong', 'toggle_favorite', 'get_favorites', 'get_tasks', 'get_task_detail', 'export_task_csv', 'export_task_text', 'complete_task', 'cancel_task', 'get_completed_tasks', 'search_all', 'export_words_pdf', 'export_wrong_csv', 'export_wrong_text', 'get_wrong_words', 'export_personal_history', 'get_personal_history', 'get_authorized_vlogs', 'save_personal_history', 'upload_image', 'get_gallery', 'save_gallery', 'upload_gallery_chunk', 'upload_gallery_finish', 'upload_gallery_cancel', 'update_gallery', 'delete_gallery', 'set_consent', 'get_consent', 'get_pronunciations', 'upload_pronunciation', 'delete_pronunciation'];
$classId = null;
if (in_array($action, $classActions, true)) {
    $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
    // 史官即使未绑定该班，也需要往该班史记上传插图
    if ($action === 'upload_image' && appIsHistorian($userId, $classId)) {
        $allHistClasses = Database::getClasses();
        if (!isset($allHistClasses[$classId])) appError('班级不存在');
    } else {
        appRequireClass($userId, $classId);
    }
}

switch ($action) {
    case 'verify_class_password':
        appJson(['success' => true]);

    case 'get_words':
    case 'search_word':
        $words = Database::getWords($classId);
        $query = trim(reqPost('query'));
        if ($action === 'search_word' && $query === '') appError('参数不全');
        $typeFilter = trim(reqPost('type'));
        if (!in_array($typeFilter, ['word', 'sentence', 'essay'], true)) $typeFilter = '';
        $user = Database::getUser($userId);
        $wrong = $user['wrong_words'][$classId] ?? [];
        $favIds = $user['favorites'] ?? [];
        $list = [];
        foreach ($words as $word) {
            $wType = (($word['type'] ?? 'word') === 'sentence' || ($word['type'] ?? '') === 'essay') ? $word['type'] : 'word';
            if ($typeFilter !== '' && $wType !== $typeFilter) continue;
            if ($action === 'search_word' && mb_stripos((string)$word['word'], $query) === false && mb_stripos((string)$word['meaning'], $query) === false) continue;
            $list[] = array_merge(appWordOut($word), [
                'is_wrong' => isset($wrong[$word['id']]),
                'is_favorite' => in_array($word['id'], $favIds, true),
            ]);
        }
        // 未指定类型时按 单词 → 句子 → 作文 顺序（组内保持原序）
        if ($action === 'get_words' && $typeFilter === '') {
            $list = appStableSortByType($list);
        }
        $total = count($list);
        $page = max(1, (int)($_POST['page'] ?? 1));
        $perPage = min(100, max(1, (int)($_POST['per_page'] ?? 20)));
        $paged = array_slice($list, ($page - 1) * $perPage, $perPage);
        $data = ['words' => $paged, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => ($page * $perPage) < $total];
        if ($action === 'get_words') {
            $data['counts'] = appLibraryCounts($words);
            $data['last_ids'] = appComputeLastIds($classId, $words);
            $data['rev'] = appLibraryRev($words);
        }
        appJson(['success' => true, 'data' => $data]);

    case 'get_library_meta':
        $words = Database::getWords($classId);
        appJson(['success' => true, 'data' => [
            'counts' => appLibraryCounts($words),
            'last_ids' => appComputeLastIds($classId, $words),
            'rev' => appLibraryRev($words),
        ]]);

    case 'add_word':
        $type = reqPost('type', 'word');
        if (!in_array($type, ['word', 'sentence', 'essay'], true)) appError('类型无效');
        $word = sanitizePlainText(reqPost('word'));
        $meaning = sanitizePlainText(reqPost('meaning'));
        $pos = $type === 'word' ? sanitizePlainText(reqPost('pos')) : '';
        $title = $type === 'essay' ? sanitizePlainText(reqPost('title')) : '';
        if ($word === '' || $meaning === '') appError('内容和释义不能为空');
        $maxContent = $type === 'essay' ? 10000 : ($type === 'sentence' ? 1000 : 100);
        $maxMeaning = $type === 'word' ? 500 : 20000;
        if (mb_strlen($word) > $maxContent || mb_strlen($meaning) > $maxMeaning || mb_strlen($pos) > 50 || mb_strlen($title) > 100) appError('输入内容过长');
        $newId = bin2hex(random_bytes(8));
        $duplicate = false;
        Database::updateClassData($classId, 'words', function($words) use ($word, $meaning, $pos, $title, $type, $newId, &$duplicate) {
            foreach ($words as $existing) if ((($existing['type'] ?? 'word') === $type) && mb_strtolower((string)$existing['word']) === mb_strtolower($word)) { $duplicate = true; return null; }
            $item = ['id' => $newId, 'word' => $word, 'meaning' => $meaning, 'pos' => $pos, 'type' => $type, 'created_at' => date('Y-m-d')];
            if ($title !== '') $item['title'] = $title;
            $words[] = $item;
            return $words;
        });
        if ($duplicate) appError('内容已存在');
        appJson(['success' => true, 'data' => appWordOut(['id' => $newId, 'word' => $word, 'meaning' => $meaning, 'pos' => $pos, 'type' => $type, 'title' => $title])]);

    case 'ai_word':
        appRateLimit('ai', $userId, 40, 3600);
        $type = reqPost('type', 'word');
        if (!in_array($type, ['word', 'sentence', 'essay'], true)) $type = 'word';
        $word = trim(reqPost('word'));
        $maxLen = $type === 'essay' ? 10000 : ($type === 'sentence' ? 1000 : 100);
        if ($word === '' || mb_strlen($word) > $maxLen) appError('请输入有效内容');
        if ($type === 'word') {
            $prompt = "你是一个英语词典助手。为英文单词提供简洁准确的中文释义和标准词性缩写。\n"
                . "输出要求（必须严格遵守）：只输出一个合法 JSON 对象，不要 Markdown 代码块（不要 ```），不要任何解释；"
                . "格式为 {\"word\":\"原单词\",\"meaning\":\"中文释义\",\"pos\":\"词性\",\"message\":\"\"}；"
                . "严格 JSON：双引号、内部引号写 \\\"、换行写 \\n，不得有尾随逗号；message 放需要提醒用户的补充说明，没有就填空字符串。\n"
                . "英文单词：" . $word;
            $sys = '你是专业英语词典助手，只输出符合要求的合法 JSON 对象。';
            $maxTokens = 512;
        } elseif ($type === 'sentence') {
            $prompt = "把下面的英文句子直译成中文，尽量逐词对应、不要意译、不要润色。\n"
                . "输出要求：只输出一个合法 JSON 对象，格式为 {\"meaning\":\"中文直译\",\"message\":\"\"}；不要代码块、不要解释；严格 JSON（双引号、内部引号写 \\\"、换行写 \\n，无尾随逗号）；message 放补充说明，没有留空。\n"
                . "英文句子：\n" . $word;
            $sys = '你是英语句子直译助手，只输出符合要求的合法 JSON 对象。';
            $maxTokens = 1024;
        } else {
            $prompt = "把下面的英文逐句直译成中文，尽量逐词对应、不要意译、不要润色，保留原有换行与段落。\n"
                . "输出要求：只输出一个合法 JSON 对象，格式为 {\"meaning\":\"中文直译\",\"message\":\"\"}；不要代码块、不要解释；严格 JSON（双引号、内部引号写 \\\"、换行写 \\n，无尾随逗号）；message 放补充说明，没有留空。\n"
                . "英文作文：\n" . $word;
            $sys = '你是英语直译助手，只输出符合要求的合法 JSON 对象。';
            $maxTokens = 4096;
        }
        $result = AIClient::call($classId, [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $prompt]], $maxTokens, 60);
        if (!$result['success']) appJson($result);
        $content = trim((string)$result['content']);
        $parsedRaw = AIClient::decodeJsonLoose($content);
        $aiMessage = AIClient::extractJsonMessage($content, is_array($parsedRaw) ? $parsedRaw : null);
        if ($type === 'word') {
            $parsed = is_array($parsedRaw) ? $parsedRaw : null;
            if ($parsed === null) {
                $meaning = AIClient::extractJsonStringField($content, ['meaning', '释义']);
                if ($meaning !== '') {
                    $parsed = [
                        'word' => AIClient::extractJsonStringField($content, ['word', '单词']) ?: $word,
                        'meaning' => $meaning,
                        'pos' => AIClient::extractJsonStringField($content, ['pos', '词性']),
                    ];
                }
            }
            if (!is_array($parsed)) appError('AI返回格式解析失败，请重试');
            $meaning = trim((string)($parsed['meaning'] ?? ($parsed['释义'] ?? '')));
            if ($meaning === '') appError('AI返回内容为空，请重试');
            appJson(['success' => true, 'data' => [
                'word' => trim((string)($parsed['word'] ?? ($parsed['单词'] ?? $word))),
                'meaning' => $meaning,
                'pos' => trim((string)($parsed['pos'] ?? ($parsed['词性'] ?? ''))),
                'type' => 'word',
                'message' => $aiMessage,
            ]]);
        } else {
            $meaning = '';
            if (is_array($parsedRaw) && isset($parsedRaw['meaning']) && is_scalar($parsedRaw['meaning'])) {
                $meaning = trim((string)$parsedRaw['meaning']);
            }
            if ($meaning === '') {
                $meaning = AIClient::extractJsonStringField($content, ['meaning', '译文']);
                if ($meaning === '') {
                    $plain = preg_replace('/^```[a-zA-Z0-9_-]*\s*/', '', $content);
                    $meaning = trim((string)$plain, " \t\n\r\0\x0B\"'");
                }
            }
            if ($meaning === '') appError('AI返回内容为空，请重试');
            appJson(['success' => true, 'data' => ['word' => $word, 'meaning' => $meaning, 'pos' => '', 'type' => $type, 'message' => $aiMessage]]);
        }

    case 'mark_wrong':
        $wordId = appStrictId($_POST['word_id'] ?? '', 'word_id');
        $exists = false;
        foreach (Database::getWords($classId) as $word) if ((string)$word['id'] === $wordId) { $exists = true; break; }
        if (!$exists) appError('单词不存在');
        $wrong = reqPost('wrong', '1') === '1';
        Database::updateUser($userId, function($data) use ($classId, $wordId, $wrong) {
            if (!isset($data['wrong_words'][$classId])) $data['wrong_words'][$classId] = [];
            if ($wrong) $data['wrong_words'][$classId][$wordId] = ['marked_at' => date('Y-m-d H:i:s')];
            else unset($data['wrong_words'][$classId][$wordId]);
            return $data;
        });
        appJson(['success' => true, 'data' => ['is_wrong' => $wrong]]);

    case 'get_rev':
        // S3 轻量指纹：客户端每 10 秒比对一次，只刷新变化的区块。
        // 只读几个 JSON 文件，不返回业务数据，开销远小于全量拉取。
        $revUser = Database::getUser($userId);
        $revWrong = $revUser['wrong_words'][$classId] ?? [];
        $revGallery = Database::getClassData($classId, 'gallery');
        appJson(['success' => true, 'data' => [
            'rev' => appDataRevs(
                Database::getWords($classId),
                (array)Database::getTasks($classId),
                is_array($revWrong) ? $revWrong : [],
                is_array($revGallery) ? $revGallery : []
            ),
            'web_version' => LW_WEB_VERSION,
            'upload_limits' => [
                'chunk' => (int)$lwUploadLimits['chunk'],
                'single' => (int)$lwUploadLimits['single'],
            ],
        ]]);

    case 'get_tasks':
        $type = trim(reqPost('type', 'pending'));
        if (!in_array($type, ['pending', 'history'], true)) appError('type 须为 pending 或 history');
        $map = [];
        foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $list = [];
        $todayYmd = date('Y-m-d');
        foreach (Database::getTasks($classId) as $tid => $task) {
            $status = $task['status'] ?? '';
            if ($type === 'pending' && $status !== 'pending') continue;
            if ($type === 'history' && !in_array($status, ['completed', 'cancelled'], true)) continue;
            // 2.5.0：任务历史同样不含今天（今天未结束）
            if ($type === 'history') {
                $hm = Database::taskOpMeta($task);
                if (($hm['op_date'] ?? '') === '' || (string)$hm['op_date'] >= $todayYmd) continue;
            }
            // 兼容旧数据：任务引用的条目可能已被删除；为空的任务不再展示
            $wordIds = array_values(array_filter($task['word_ids'] ?? [], function($wid) use ($map) {
                return isset($map[(string)$wid]);
            }));
            if (count($wordIds) === 0) continue;
            $meta = Database::taskOpMeta($task);
            $list[] = [
                'id' => $task['id'] ?? $tid,
                'date' => $task['date'] ?? '',
                'label' => $task['label'] ?? '',
                'status' => $status,
                'status_label' => Database::taskStatusLabel($task),
                'auto_cancelled' => $meta['is_auto_cancelled'],
                'op_date' => $meta['op_date'],
                'last_op_at' => $meta['op_at'],
                'completed_at' => $task['completed_at'] ?? '',
                'cancelled_at' => $task['cancelled_at'] ?? '',
                'cancel_reason' => $task['cancel_reason'] ?? '',
                'word_count' => count($wordIds),
                'weekend_week' => $task['weekend_week'] ?? '',
                'created_at' => $task['created_at'] ?? '',
            ];
        }
        if ($type === 'pending') usort($list, function($a, $b) { return $a['date'] <=> $b['date']; });
        else usort($list, function($a, $b) {
            $ka = ($a['last_op_at'] !== '' ? $a['last_op_at'] : ($a['op_date'] . ' 00:00:00'));
            $kb = ($b['last_op_at'] !== '' ? $b['last_op_at'] : ($b['op_date'] . ' 00:00:00'));
            return strcmp($kb, $ka);
        });
        $total = count($list);
        $page = max(1, (int)($_POST['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_POST['per_page'] ?? 10)));
        $paged = array_slice($list, ($page - 1) * $perPage, $perPage);
        appJson(['success' => true, 'data' => ['tasks' => $paged, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => ($page * $perPage) < $total]]);

    case 'complete_task':
    case 'cancel_task':
        $taskId = appStrictId($_POST['task_id'] ?? '', 'task_id');
        $changed = false;
        $newStatus = $action === 'complete_task' ? 'completed' : 'cancelled';
        Database::updateClassData($classId, 'tasks', function($tasks) use ($taskId, $newStatus, &$changed) {
            if (!isset($tasks[$taskId]) || ($tasks[$taskId]['status'] ?? '') !== 'pending') return null;
            $tasks[$taskId]['status'] = $newStatus;
            // 记录最后操作时间（默写记录页展示）
            $tasks[$taskId][$newStatus === 'completed' ? 'completed_at' : 'cancelled_at'] = date('Y-m-d H:i:s');
            if ($newStatus === 'cancelled') $tasks[$taskId]['cancel_reason'] = 'manual';
            $changed = true;
            return $tasks;
        });
        if (!$changed) appError('任务不存在或状态不可修改', null, 409);
        if ($newStatus === 'completed') {
            Database::update('settings.json', function($settings) use ($classId, $taskId) { $settings['last_task_id_' . $classId] = $taskId; return $settings; });
        }
        appJson(['success' => true, 'data' => ['id' => $taskId, 'status' => $newStatus]]);

    case 'get_wrong_words':
        $user = Database::getUser($userId);
        $map = [];
        foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $wrongMap = $user['wrong_words'][$classId] ?? [];
        $list = [];
        foreach ($wrongMap as $wid => $info) if (isset($map[$wid])) {
            $list[] = array_merge(appWordOut($map[$wid]), [
                'word_id' => $wid,
                'marked_at' => $info['marked_at'] ?? '',
                'is_wrong' => true,
            ]);
        }
        $total = count($list);
        $page = max(1, (int)($_POST['page'] ?? 1));
        $perPage = min(100, max(1, (int)($_POST['per_page'] ?? 20)));
        $paged = array_slice($list, ($page - 1) * $perPage, $perPage);
        appJson(['success' => true, 'data' => ['words' => $paged, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => ($page * $perPage) < $total]]);

    case 'get_completed_tasks':
        $words = Database::getWords($classId); $map = [];
        foreach ($words as $word) $map[(string)$word['id']] = $word;
        $list = [];
        foreach (Database::getTasks($classId) as $tid => $task) {
            if (($task['status'] ?? '') !== 'completed') continue;
            $taskWords = [];
            foreach (($task['word_ids'] ?? []) as $wid) if (isset($map[$wid])) $taskWords[] = appWordOut($map[$wid]);
            $list[] = ['id' => $task['id'] ?? $tid, 'date' => $task['date'], 'label' => $task['label'] ?? '', 'words' => $taskWords];
        }
        usort($list, function($a, $b) { return $b['date'] <=> $a['date']; });
        appJson(['success' => true, 'data' => $list]);

    case 'search_all':
        $query = trim(reqPost('query'));
        if ($query === '') appError('参数不全');
        $words = Database::getWords($classId); $map = []; $wordMatches = [];
        $user = Database::getUser($userId);
        $wrongMap = $user['wrong_words'][$classId] ?? [];
        foreach ($words as $word) {
            $map[(string)$word['id']] = $word;
            if (mb_stripos($word['word'], $query) !== false || mb_stripos($word['meaning'], $query) !== false) $wordMatches[] = array_merge(appWordOut($word), ['matched' => 'word']);
        }
        $wordMatches = appApplyWrongFlags($wordMatches, $wrongMap);
        $pending = []; $history = [];
        foreach (Database::getTasks($classId) as $tid => $task) {
            $matched = [];
            foreach (($task['word_ids'] ?? []) as $wid) if (isset($map[$wid]) && (mb_stripos($map[$wid]['word'], $query) !== false || mb_stripos($map[$wid]['meaning'], $query) !== false)) $matched[] = array_merge(appWordOut($map[$wid]), ['matched' => 'word']);
            if (!$matched) continue;
            $matched = appApplyWrongFlags($matched, $wrongMap);
            $sm = Database::taskOpMeta($task);
            $item = ['id' => $task['id'] ?? $tid, 'date' => $task['date'], 'label' => $task['label'] ?? '', 'status' => $task['status'] ?? '',
                'status_label' => Database::taskStatusLabel($task), 'auto_cancelled' => $sm['is_auto_cancelled'],
                'op_date' => $sm['op_date'], 'last_op_at' => $sm['op_at'],
                'matched_words' => $matched, 'matched' => 'word'];
            if (($task['status'] ?? '') === 'pending') { $item['type'] = 'pending_task'; $pending[] = $item; }
            elseif (in_array($task['status'] ?? '', ['completed', 'cancelled'], true)) { $item['type'] = 'history_task'; $history[] = $item; }
        }
        usort($history, function($a, $b) { return $b['date'] <=> $a['date']; });
        // 图集：按描述搜索（需求文档「图集搜索」），命中后由 APP 跳转并定位
        $galleryMatches = [];
        foreach ((array)Database::getClassData($classId, 'gallery') as $gItem) {
            $gDesc = (string)($gItem['description'] ?? '');
            if ($gDesc === '' || mb_stripos($gDesc, $query) === false) continue;
            if (($gItem['image'] ?? '') === '') continue;
            $gOut = appGalleryItemOut($gItem, $classId, lwBaseUrl());
            $gOut['matched'] = 'gallery';
            $gOut['is_video'] = (($gOut['type'] ?? '') === 'mp4') || !empty($gOut['live_video_url']);
            $galleryMatches[] = $gOut;
        }
        $total = count($wordMatches) + count($pending) + count($history) + count($galleryMatches);
        $data = [
            'words' => ['items' => array_slice($wordMatches, 0, 10), 'total' => count($wordMatches)],
            'pending_tasks' => ['items' => array_slice($pending, 0, 10), 'total' => count($pending)],
            'history_tasks' => ['items' => array_slice($history, 0, 10), 'total' => count($history)],
            'gallery' => ['items' => array_slice($galleryMatches, 0, 20), 'total' => count($galleryMatches)],
            'total' => $total,
            'has_more' => count($wordMatches) > 10 || count($pending) > 10 || count($history) > 10
        ];
        appJson(['success' => true, 'data' => $data]);

    case 'export_words_pdf':
        $taskId = appStrictId($_POST['task_id'] ?? '', 'task_id');
        $tasks = Database::getTasks($classId);
        if (!isset($tasks[$taskId])) appError('任务不存在');
        $map = []; foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $rows = ''; $count = 0;
        foreach (($tasks[$taskId]['word_ids'] ?? []) as $wid) if (isset($map[$wid])) { $count++; $rows .= '<tr><td>' . htmlspecialchars($map[$wid]['word'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($map[$wid]['meaning'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($map[$wid]['pos'] ?? '', ENT_QUOTES, 'UTF-8') . '</td></tr>'; }
        $date = htmlspecialchars($tasks[$taskId]['date'] ?? '', ENT_QUOTES, 'UTF-8'); $label = htmlspecialchars($tasks[$taskId]['label'] ?? '', ENT_QUOTES, 'UTF-8');
        $html = "<!doctype html><html><head><meta charset='utf-8'><style>body{font-family:\"Noto Sans SC\",\"PingFang SC\",\"Microsoft YaHei\",sans-serif;color:#222;line-height:1.8}h1{text-align:center}.meta{text-align:center;color:#666;margin-bottom:24px}table{width:100%;border-collapse:collapse}th,td{padding:8px;border:1px solid #bbb;text-align:left}th{background:#eee}</style></head><body><h1>单词表 - {$label}</h1><div class='meta'>日期：{$date}　词数：{$count}</div><table><thead><tr><th>单词</th><th>释义</th><th>词性</th></tr></thead><tbody>$rows</tbody></table></body></html>";
        $directory = Database::getExportsDirectory();
        if (!is_dir($directory)) mkdir($directory, 0750, true);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) appError('无法创建导出目录', 'IO_ERROR', 500);
        $token = bin2hex(random_bytes(32));
        $storedName = bin2hex(random_bytes(24)) . '.html';
        $safeName = historyExportSafeFilename('单词表-' . ($tasks[$taskId]['date'] ?? '') . '.html');
        if (@file_put_contents($directory . '/' . $storedName, $html) === false) appError('导出文件保存失败', 'IO_ERROR', 500);
        $expires = time() + 600;
        $hash = hash('sha256', $token);
        try {
            Database::update('exports.json', function($exports) use ($hash, $userId, $classId, $expires, $storedName, $safeName) {
                foreach ($exports as $key => $record) if ((int)($record['expires_at'] ?? 0) <= time()) unset($exports[$key]);
                $exports[$hash] = ['owner_user' => $userId, 'owner_class' => $classId, 'expires_at' => $expires, 'path' => $storedName, 'filename' => $safeName];
                return $exports;
            });
        } catch (Throwable $e) { @unlink($directory . '/' . $storedName); appError($e->getMessage(), 'DB_ERROR', 500); }
        appJson(['success' => true, 'download_url' => 'download.php?token=' . rawurlencode($token) . '&type=html']);

    case 'export_personal_history':
        $start = trim(reqPost('start_date')); $end = trim(reqPost('end_date'));
        if (($start !== '' && !historyStrictDate($start)) || ($end !== '' && !historyStrictDate($end)) || ($start !== '' && $end !== '' && $start > $end)) appError('日期范围无效');
        $entries = historySanitizeEntries(Database::getClassData($classId, 'personal_history_' . $userId));
        $body = ''; $count = 0;
        foreach ($entries as $dateKey => $entry) {
            if ($dateKey === date('Y-m-d') || ($start !== '' && $dateKey < $start) || ($end !== '' && $dateKey > $end)) continue;
            $count++; $body .= '<section><h2>' . htmlspecialchars($dateKey, ENT_QUOTES, 'UTF-8') . '</h2>' . $entry['content'] . '</section>';
        }
        if (!$count) appError('没有可导出的记录');
        $body = historyRewriteImageUrlsToBase64($body);
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:"Noto Sans SC","PingFang SC","Microsoft YaHei",sans-serif;line-height:1.8;max-width:800px;margin:40px auto;padding:20px}h1{text-align:center}section{margin-bottom:24px}img{max-width:100%;border-radius:6px}</style></head><body><h1>个人列传</h1>' . $body . '</body></html>';
        $directory = Database::getExportsDirectory();
        if (!is_dir($directory)) mkdir($directory, 0750, true);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) appError('无法创建导出目录', 'IO_ERROR', 500);
        $token = bin2hex(random_bytes(32));
        $storedName = bin2hex(random_bytes(24)) . '.html';
        $safeName = historyExportSafeFilename('个人列传.html');
        if (@file_put_contents($directory . '/' . $storedName, $html) === false) appError('导出文件保存失败', 'IO_ERROR', 500);
        $expires = time() + 600;
        $hash = hash('sha256', $token);
        try {
            Database::update('exports.json', function($exports) use ($hash, $userId, $classId, $expires, $storedName, $safeName) {
                foreach ($exports as $key => $record) if ((int)($record['expires_at'] ?? 0) <= time()) unset($exports[$key]);
                $exports[$hash] = ['owner_user' => $userId, 'owner_class' => $classId, 'expires_at' => $expires, 'path' => $storedName, 'filename' => $safeName];
                return $exports;
            });
        } catch (Throwable $e) { @unlink($directory . '/' . $storedName); appError($e->getMessage(), 'DB_ERROR', 500); }
        appJson(['success' => true, 'download_url' => 'download.php?token=' . rawurlencode($token) . '&type=html']);

    case 'get_class_history':
        $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
        $histUser = Database::getUser($userId);
        $histAllowed = is_array($histUser) && in_array($classId, array_map('strval', (array)($histUser['historian_classes'] ?? [])), true);
        if (!$histAllowed) appRequireClass($userId, $classId);
        $month = trim(reqPost('month'));
        if ($month !== '' && !preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/D', $month)) appError('month 格式无效');
        $history = historySanitizeEntries(Database::getClassData($classId, 'history'));
        if ($month !== '') $history = array_filter($history, function($entryDate) use ($month) { return strncmp($entryDate, $month . '-', 8) === 0; }, ARRAY_FILTER_USE_KEY);
        $history = historySignEntriesMedia($history, $classId);
        // 空数组必须输出为 {}，否则 APP 端史官编辑页按 Map 强转会报 type cast 加载失败
        appJson(['success' => true, 'data' => (object)$history]);

    case 'save_class_history':
        $classId = appStrictId($_POST['class_id'] ?? '', 'class_id');
        $histClasses = Database::getClasses();
        if (!isset($histClasses[$classId])) appError('班级不存在');
        $histUser = Database::getUser($userId);
        if (!is_array($histUser) || !in_array($classId, array_map('strval', (array)($histUser['historian_classes'] ?? [])), true)) {
            appError('只有该班史官可以编辑班级史记', 'FORBIDDEN', 403);
        }
        $date = trim(reqPost('date'));
        if (!historyIsEditableDate($date)) appError('只能保存今天的班级史记');
        try {
            $content = historySanitizeHtml(reqPost('content'));
        } catch (LengthException $e) {
            appError('内容过长');
        } catch (Exception $e) {
            appError('内容格式无效');
        }
        $delta = reqPost('delta');
        if ($delta !== '' && strlen($delta) <= 2097152) {
            json_decode($delta, true);
            if (json_last_error() !== JSON_ERROR_NONE) $delta = '';
        } elseif ($delta !== '') {
            $delta = '';
        }
        $entry = historyNormalizeEntry([
            'content' => $content,
            'delta' => $delta,
            'title' => $_POST['title'] ?? '',
            'mood' => $_POST['mood'] ?? historyDefaultMood(),
            'weather' => $_POST['weather'] ?? historyDefaultWeather(),
            'location' => $_POST['location'] ?? '',
            'tags' => reqPost('tags') !== '' ? json_decode(reqPost('tags'), true) : [],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $entry['content'] = $content;
        $entry['updated_at'] = date('Y-m-d H:i:s');
        Database::updateClassData($classId, 'history', function($history) use ($date, $entry) {
            if (!is_array($history)) $history = [];
            $history[$date] = $entry;
            return $history;
        });
        try { historyCleanupOrphanImages($classId, 'history'); } catch (Throwable $e) {}
        appJson(['success' => true, 'data' => ['entry' => historySignEntryMedia($entry, $classId)]]);

    case 'get_personal_history':
        $month = trim(reqPost('month'));
        if ($month !== '' && !preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/D', $month)) appError('month 格式无效');
        $history = historySanitizeEntries(Database::getClassData($classId, 'personal_history_' . $userId));
        if ($month !== '') $history = array_filter($history, function($entryDate) use ($month) { return strncmp($entryDate, $month . '-', 8) === 0; }, ARRAY_FILTER_USE_KEY);
        $history = historySignEntriesMedia($history, $classId);
        // 空数组必须输出为 {}，否则 APP 端按 Map<String,dynamic> 解析会因 [] 报类型转换错误
        appJson(['success' => true, 'data' => (object)$history]);

    case 'get_authorized_vlogs':
        $month = trim(reqPost('month'));
        if ($month !== '' && !preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/D', $month)) appError('month 格式无效');
        $result = [];
        foreach (Database::getAllUsers() as $uid => $u) {
            if ((string)$uid === $userId) continue;
            $consentMap = $u['consent_map'] ?? [];
            $allowed = isset($consentMap[$classId]) ? (bool)$consentMap[$classId] : (!empty($u['consent']) ? true : false);
            if (!$allowed || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', (string)$uid)) continue;
            $personalHistory = historySanitizeEntries(Database::getClassData($classId, 'personal_history_' . $uid));
            if ($month !== '') $personalHistory = array_filter($personalHistory, function($entryDate) use ($month) { return strncmp($entryDate, $month . '-', 8) === 0; }, ARRAY_FILTER_USE_KEY);
            if (empty($personalHistory)) continue;
            $personalHistory = historySignEntriesMedia($personalHistory, $classId);
            $result[] = ['author_uid' => (string)$uid, 'author_name' => (string)($u['name'] ?? $uid), 'entries' => (object)$personalHistory];
        }
        appJson(['success' => true, 'data' => $result]);

    case 'save_personal_history':
        $date = trim(reqPost('date')); $content = reqPost('content');
        if (!historyIsEditableDate($date)) appError('只能保存今天的史记');
        try {
            $content = historySanitizeHtml($content);
        } catch (LengthException $e) {
            appError('内容过长');
        } catch (Exception $e) {
            appError('内容格式无效');
        }
        $delta = reqPost('delta');
        if ($delta !== '' && strlen($delta) <= 2097152) {
            json_decode($delta, true);
            if (json_last_error() !== JSON_ERROR_NONE) $delta = '';
        } elseif ($delta !== '') {
            $delta = '';
        }
        $entry = historyNormalizeEntry([
            'content' => $content,
            'delta' => $delta,
            'title' => $_POST['title'] ?? '',
            'mood' => $_POST['mood'] ?? historyDefaultMood(),
            'weather' => $_POST['weather'] ?? historyDefaultWeather(),
            'location' => $_POST['location'] ?? '',
            'tags' => reqPost('tags') !== '' ? json_decode(reqPost('tags'), true) : [],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $entry['content'] = $content;
        $entry['updated_at'] = date('Y-m-d H:i:s');
        Database::updateClassData($classId, 'personal_history_' . $userId, function($history) use ($date, $entry) {
            $history[$date] = $entry;
            return $history;
        });
        appJson(['success' => true, 'data' => ['entry' => historySignEntryMedia($entry, $classId)]]);

    case 'upload_image':
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) appError('请选择图片');
        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            appError(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? '图片超过服务器上传限制' : '图片上传失败');
        }
        if (($file['size'] ?? 0) <= 0) appError('上传文件无效');
        if (!is_uploaded_file($file['tmp_name'])) appError('上传文件无效');
        // 按类型分段限值：史记图片 12MB；图集见 save_gallery（GIF 16MB / MP4 1GB / 图片 100MB）
        $isGifUp = false;
        $isMp4Up = false;
        if (is_file($file['tmp_name'])) {
            $infoUp = @getimagesize($file['tmp_name']);
            $isGifUp = is_array($infoUp) && ($infoUp[2] ?? 0) === IMAGETYPE_GIF;
            if (!$isGifUp) $isMp4Up = Database::isMp4File($file['tmp_name']);
        }
        if ($isMp4Up) {
            if (($file['size'] ?? 0) > Database::MP4_MAX_BYTES) appError('视频最大 ' . round(Database::MP4_MAX_BYTES / 1048576) . 'MB', null, 413);
        } else {
            $maxBytesUp = $isGifUp ? Database::GIF_MAX_BYTES : Database::UPLOAD_MAX_BYTES;
            if (($file['size'] ?? 0) > $maxBytesUp) appError($isGifUp ? 'GIF 动图最大 16MB' : '图片最大 12MB', null, 413);
        }

        try {
            $filename = Database::saveUploadedImage($classId, $file['tmp_name']);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            $code = (str_contains($msg, '像素') || str_contains($msg, '12MB') || str_contains($msg, '100MB') || str_contains($msg, '15MB') || str_contains($msg, '200MB') || str_contains($msg, '16MB') || str_contains($msg, '秒') || str_contains($msg, '分辨率')) ? 413 : 500;
            appError($msg, null, $code);
        }

        appJson(['success' => true, 'data' => ['url' => lwMediaUrl($classId, $filename, 'upload')]]);

    // ===== 全球发音 =====
    // pronunciations.json 结构: {wordId: {uid: {file,name,duration,size,uploaded_at}}}
    // 音频文件: data/classes/{cid}/pronunciations/{wordId}/{32hex}.m4a（文件名随机不可枚举，输出端点无需鉴权）

    case 'get_pronunciations':
        $wordId = reqPost('word_id');
        if (!is_string($wordId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $wordId)) appError('单词参数无效');
        $pron = Database::getClassData($classId, 'pronunciations');
        $wordPron = (is_array($pron) && isset($pron[$wordId]) && is_array($pron[$wordId])) ? $pron[$wordId] : [];
        $items = [];
        foreach ($wordPron as $uid => $p) {
            if (!is_array($p) || empty($p['file'])) continue;
            if (!is_file(Database::getClassDir($classId) . '/pronunciations/' . $wordId . '/' . $p['file'])) continue; // 自愈跳过已丢文件
            $items[] = [
                'uid' => (string)$uid,
                'name' => (string)($p['name'] ?? '同学'),
                'duration' => (float)($p['duration'] ?? 0),
                'size' => (int)($p['size'] ?? 0),
                'uploaded_at' => (string)($p['uploaded_at'] ?? ''),
                'url' => lwMediaUrl($classId, (string)$p['file'], 'pron', $wordId),
            ];
        }
        appJson(['success' => true, 'data' => ['items' => $items, 'mine' => isset($wordPron[(string)$userId])]]);

    case 'upload_pronunciation':
        appRateLimit('pron_up', $userId, 20, 3600);
        $wordId = reqPost('word_id');
        if (!is_string($wordId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $wordId)) appError('单词参数无效');
        // 单词必须存在
        $wordExists = false;
        foreach (Database::getWords($classId) as $w) {
            if (($w['id'] ?? '') === $wordId) { $wordExists = true; break; }
        }
        if (!$wordExists) appError('单词不存在');
        if (!isset($_FILES['audio']) || !is_array($_FILES['audio'])) appError('请选择录音');
        $audio = $_FILES['audio'];
        if (($audio['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) appError('录音上传失败');
        if (!is_uploaded_file($audio['tmp_name'])) appError('上传文件无效');

        require_once 'inc/audio_guard.php';
        try {
            $info = AudioGuard::validateM4a($audio['tmp_name'], 2 * 1048576); // ≤2MB / ≤10s / M4A magic
        } catch (RuntimeException $e) {
            appError($e->getMessage(), null, 413);
        }

        $dir = Database::getClassDir($classId) . '/pronunciations/' . $wordId;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) appError('存储目录创建失败');
        $oldFile = null;
        $pronOld = Database::getClassData($classId, 'pronunciations');
        if (isset($pronOld[$wordId][(string)$userId]['file'])) $oldFile = $pronOld[$wordId][(string)$userId]['file'];

        $newFile = bin2hex(random_bytes(16)) . '.m4a';
        $dest = $dir . '/' . $newFile;
        if (!@move_uploaded_file($audio['tmp_name'], $dest)) appError('录音保存失败');
        $userName = (string)(Database::getUser($userId)['name'] ?? '同学');
        $ok = Database::updateClassData($classId, 'pronunciations', function($latest) use ($wordId, $userId, $newFile, $userName, $info) {
            if (!is_array($latest)) $latest = [];
            if (!isset($latest[$wordId]) || !is_array($latest[$wordId])) $latest[$wordId] = [];
            $latest[$wordId][(string)$userId] = [
                'file' => $newFile,
                'name' => $userName,
                'duration' => $info['duration'],
                'size' => $info['size'],
                'uploaded_at' => date('Y-m-d H:i:s'),
            ];
            return $latest;
        });
        if ($ok === false) { @unlink($dest); appError('数据保存失败，请重试'); }
        if ($oldFile && $oldFile !== $newFile) @unlink($dir . '/' . $oldFile); // 重录覆盖：清理旧文件
        appJson(['success' => true, 'data' => [
            'duration' => $info['duration'],
            'url' => lwMediaUrl($classId, $newFile, 'pron', $wordId),
        ]]);

    case 'delete_pronunciation':
        $wordId = reqPost('word_id');
        if (!is_string($wordId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $wordId)) appError('单词参数无效');
        $oldFile = null;
        $ok = Database::updateClassData($classId, 'pronunciations', function($latest) use ($wordId, $userId, &$oldFile) {
            if (!is_array($latest) || !isset($latest[$wordId][(string)$userId])) return null; // 无记录 → 保持原样
            $oldFile = $latest[$wordId][(string)$userId]['file'] ?? null;
            unset($latest[$wordId][(string)$userId]);
            if (empty($latest[$wordId])) unset($latest[$wordId]);
            return $latest;
        });
        if ($ok === false) appError('删除失败，请重试');
        if ($oldFile) @unlink(Database::getClassDir($classId) . '/pronunciations/' . $wordId . '/' . $oldFile);
        appJson(['success' => true]);

    case 'set_consent':
        $allow = reqPost('consent', reqPost('allow', '0')) === '1';
        Database::updateUser($userId, function($data) use ($classId, $allow) {
            if (!isset($data['consent_map']) || !is_array($data['consent_map'])) {
                $data['consent_map'] = [];
            }
            $data['consent_map'][$classId] = $allow;
            $data['consent'] = $allow;
            return $data;
        });
        appJson(['success' => true, 'allow' => $allow, 'data' => ['consent' => $allow, 'class_id' => $classId]]);

    case 'get_consent':
        $user = Database::getUser($userId);
        $consentMap = $user['consent_map'] ?? [];
        $allow = isset($consentMap[$classId]) ? (bool)$consentMap[$classId] : (!empty($user['consent']) ? true : false);
        appJson(['success' => true, 'allow' => $allow, 'data' => ['consent' => $allow, 'class_id' => $classId]]);


    case 'unmark_wrong':
        $wordId = appStrictId($_POST['word_id'] ?? '', 'word_id');
        Database::updateUser($userId, function($data) use ($classId, $wordId) {
            if (isset($data['wrong_words'][$classId][$wordId])) {
                unset($data['wrong_words'][$classId][$wordId]);
            }
            return $data;
        });
        appJson(['success' => true, 'data' => ['is_wrong' => false]]);

    case 'toggle_favorite':
        $wordId = appStrictId($_POST['word_id'] ?? '', 'word_id');
        $exists = false;
        foreach (Database::getWords($classId) as $word) if ((string)$word['id'] === $wordId) { $exists = true; break; }
        if (!$exists) appError('单词不存在');
        $isFav = false;
        Database::updateUser($userId, function($data) use ($wordId, &$isFav) {
            if (!isset($data['favorites'])) $data['favorites'] = [];
            if (in_array($wordId, $data['favorites'], true)) {
                $data['favorites'] = array_values(array_diff($data['favorites'], [$wordId]));
                $isFav = false;
            } else {
                $data['favorites'][] = $wordId;
                $isFav = true;
            }
            return $data;
        });
        appJson(['success' => true, 'data' => ['is_favorite' => $isFav]]);

    case 'get_favorites':
        $user = Database::getUser($userId);
        $favIds = $user['favorites'] ?? [];
        $map = []; foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $list = [];
        foreach ($favIds as $wid) if (isset($map[$wid])) {
            $list[] = ['id' => $wid, 'word' => $map[$wid]['word'], 'meaning' => $map[$wid]['meaning'], 'pos' => $map[$wid]['pos'] ?? '', 'is_favorite' => true];
        }
        appJson(['success' => true, 'data' => ['words' => $list, 'total' => count($list)]]);

    case 'get_task_detail':
        $taskId = appStrictId($_POST['task_id'] ?? '', 'task_id');
        $tasks = Database::getTasks($classId);
        if (!isset($tasks[$taskId])) appError('任务不存在');
        $task = $tasks[$taskId];
        $map = []; foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $user = Database::getUser($userId);
        $favIds = $user['favorites'] ?? [];
        $wrongMap = $user['wrong_words'][$classId] ?? [];
        $words = [];
        foreach (($task['word_ids'] ?? []) as $wid) if (isset($map[$wid])) {
            $words[] = array_merge(appWordOut($map[$wid]), [
                'is_favorite' => in_array($wid, $favIds, true),
                'is_wrong' => isset($wrongMap[$wid]),
            ]);
        }
        $detailMeta = Database::taskOpMeta($task);
        appJson(['success' => true, 'data' => [
            'id' => $task['id'] ?? $taskId, 'date' => $task['date'] ?? '', 'label' => $task['label'] ?? '',
            'status' => $task['status'] ?? '', 'status_label' => Database::taskStatusLabel($task),
            'auto_cancelled' => $detailMeta['is_auto_cancelled'], 'op_date' => $detailMeta['op_date'],
            'last_op_at' => $detailMeta['op_at'], 'completed_at' => $task['completed_at'] ?? '',
            'cancelled_at' => $task['cancelled_at'] ?? '', 'cancel_reason' => $task['cancel_reason'] ?? '',
            'words' => $words, 'word_count' => count($words),
            'weekend_week' => $task['weekend_week'] ?? '', 'created_at' => $task['created_at'] ?? '',
        ]]);

    case 'export_task_csv':
    case 'export_task_text':
        $taskId = appStrictId($_POST['task_id'] ?? '', 'task_id');
        $tasks = Database::getTasks($classId);
        if (!isset($tasks[$taskId])) appError('任务不存在');
        $map = []; foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $csvRows = ["ï»¿单词,释义,词性"];
        $exportGroups = ['word' => [], 'sentence' => [], 'essay' => []];
        $csvSafe = function($v) { $v = trim((string)$v); if ($v !== '' && preg_match('/^[=+\-@]/', $v)) $v = "'" . $v; return $v; };
        foreach (($tasks[$taskId]['word_ids'] ?? []) as $wid) if (isset($map[$wid])) {
            $item = $map[$wid];
            $type = (string)($item['type'] ?? 'word');
            if (!isset($exportGroups[$type])) $type = 'word';
            $csvRows[] = '"' . str_replace('"', '""', $csvSafe($item['word'])) . '","' . str_replace('"', '""', $csvSafe($item['meaning'])) . '","' . $csvSafe($item['pos'] ?? '') . '"';
            if ($type === 'word') {
                $line = trim((string)$item['word']) . ' ' . trim((string)$item['meaning']);
                if (trim((string)($item['pos'] ?? '')) !== '') $line .= ' ' . trim((string)$item['pos']);
                $exportGroups['word'][] = $line;
            } elseif ($type === 'sentence') {
                $exportGroups['sentence'][] = trim((string)$item['word']) . "\n" . trim((string)$item['meaning']);
            } else {
                $lines = [];
                if (trim((string)($item['title'] ?? '')) !== '') $lines[] = '标题：' . trim((string)$item['title']);
                $lines[] = trim((string)$item['word']);
                if (trim((string)$item['meaning']) !== '') $lines[] = '释义：' . trim((string)$item['meaning']);
                $exportGroups['essay'][] = implode("\n", $lines);
            }
        }
        $textLines = [];
        $exportLabels = ['word' => '单词', 'sentence' => '句子', 'essay' => '作文'];
        foreach ($exportLabels as $type => $label) {
            if (empty($exportGroups[$type])) continue;
            if (count($textLines)) $textLines[] = '';
            $textLines[] = '【' . $label . '】';
            foreach ($exportGroups[$type] as $block) $textLines[] = $block;
        }
        if (!count($textLines)) appError('任务中没有可导出的内容');
        if ($action === 'export_task_csv') {
            $csv = implode("\n", $csvRows);
            $directory = Database::getExportsDirectory();
        if (!is_dir($directory)) mkdir($directory, 0750, true);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) appError('无法创建导出目录', 'IO_ERROR', 500);
            $token = bin2hex(random_bytes(32));
            $storedName = bin2hex(random_bytes(24)) . '.csv';
            $safeName = $classId . '-' . ($tasks[$taskId]['label'] ?? 'task') . '.csv';
            if (@file_put_contents($directory . '/' . $storedName, $csv) === false) appError('导出文件保存失败', 'IO_ERROR', 500);
            $expires = time() + 600;
            $hash = hash('sha256', $token);
            Database::update('exports.json', function($exports) use ($hash, $userId, $classId, $expires, $storedName, $safeName) {
                foreach ($exports as $key => $record) if ((int)($record['expires_at'] ?? 0) <= time()) unset($exports[$key]);
                $exports[$hash] = ['owner_user' => $userId, 'owner_class' => $classId, 'expires_at' => $expires, 'path' => $storedName, 'filename' => $safeName];
                return $exports;
            });
            appJson(['success' => true, 'data' => ['download_url' => 'download.php?token=' . rawurlencode($token) . '&type=csv', 'filename' => $safeName]]);
        } else {
            appJson(['success' => true, 'data' => ['text' => implode("\n", $textLines)]]);
        }

    case 'export_wrong_csv':
    case 'export_wrong_text':
        $user = Database::getUser($userId);
        $wrongMap = $user['wrong_words'][$classId] ?? [];
        $map = []; foreach (Database::getWords($classId) as $word) $map[(string)$word['id']] = $word;
        $csvRows = ["ï»¿单词,释义,词性"];
        $textLines = [];
        $csvSafe = function($v) { $v = trim((string)$v); if ($v !== '' && preg_match('/^[=+\-@]/', $v)) $v = "'" . $v; return $v; };
        foreach ($wrongMap as $wid => $info) if (isset($map[$wid])) {
            $csvRows[] = '"' . str_replace('"', '""', $csvSafe($map[$wid]['word'])) . '","' . str_replace('"', '""', $csvSafe($map[$wid]['meaning'])) . '","' . $csvSafe($map[$wid]['pos'] ?? '') . '"';
            $textLines[] = $map[$wid]['word'] . ' ' . $map[$wid]['meaning'] . ' ' . ($map[$wid]['pos'] ?? '');
        }
        if (!count($textLines)) appError('错题本为空，无可导出内容');
        if ($action === 'export_wrong_csv') {
            $csv = implode("\n", $csvRows);
            $directory = Database::getExportsDirectory();
        if (!is_dir($directory)) mkdir($directory, 0750, true);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) appError('无法创建导出目录', 'IO_ERROR', 500);
            $token = bin2hex(random_bytes(32));
            $storedName = bin2hex(random_bytes(24)) . '.csv';
            $safeName = $classId . '-错题本-' . date('Ymd') . '.csv';
            if (@file_put_contents($directory . '/' . $storedName, $csv) === false) appError('导出文件保存失败', 'IO_ERROR', 500);
            $expires = time() + 600;
            $hash = hash('sha256', $token);
            Database::update('exports.json', function($exports) use ($hash, $userId, $classId, $expires, $storedName, $safeName) {
                foreach ($exports as $key => $record) if ((int)($record['expires_at'] ?? 0) <= time()) unset($exports[$key]);
                $exports[$hash] = ['owner_user' => $userId, 'owner_class' => $classId, 'expires_at' => $expires, 'path' => $storedName, 'filename' => $safeName];
                return $exports;
            });
            appJson(['success' => true, 'data' => ['download_url' => 'download.php?token=' . rawurlencode($token) . '&type=csv', 'filename' => $safeName]]);
        } else {
            appJson(['success' => true, 'data' => ['text' => implode("\n", $textLines)]]);
        }

    case 'get_gallery':
        // 2.4.3：清掉超时未完成的压缩状态（没有 worker / 队列卡死），避免一直显示「压缩中」
        try { galleryCompressExpireStuck($classId, 1800); } catch (Throwable $e) {}
        $gallery = Database::getClassData($classId, 'gallery');
        if (!is_array($gallery)) $gallery = [];
        $valid = [];
        $cleaned = false;
        $toDelete = [];
        foreach ($gallery as $item) {
            if (($item['image'] ?? '') === '' || Database::getUploadedImagePath($classId, $item['image']) === null) { $cleaned = true; continue; }
            $live = (string)($item['live_video'] ?? '');
            if ($live !== '' && Database::getUploadedImagePath($classId, $live) === null) {
                unset($item['live_video']);
                $item['type'] = 'image';
                $cleaned = true;
            }
            $old = null;
            [$item, $promoted] = galleryPromoteCompressed($classId, $item, $old);
            if ($promoted) {
                $cleaned = true;
                if ($old !== null) $toDelete[] = $old;
            }
            $valid[] = $item;
        }
        if ($cleaned) {
            $writeOld = [];
            $res = Database::updateClassData($classId, 'gallery', function ($latest) use ($classId, &$writeOld) {
                if (!is_array($latest)) return null;
                $valid = [];
                foreach ($latest as $item) {
                    if (($item['image'] ?? '') === '' || Database::getUploadedImagePath($classId, $item['image']) === null) continue;
                    $live = (string)($item['live_video'] ?? '');
                    if ($live !== '' && Database::getUploadedImagePath($classId, $live) === null) {
                        unset($item['live_video']);
                        $item['type'] = 'image';
                    }
                    $old = null;
                    [$item, $promoted] = galleryPromoteCompressed($classId, $item, $old);
                    if ($promoted && $old !== null) $writeOld[] = $old;
                    $valid[] = $item;
                }
                return $valid;
            });
            if ($res !== false) {
                foreach (array_unique(array_merge($toDelete, $writeOld)) as $oldName) {
                    galleryCleanupPromotedOld($classId, $oldName);
                }
            }
            $gallery = $valid;
        }
        $page = max(1, (int)($_POST['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_POST['per_page'] ?? 10)));
        $total = count($gallery);
        $items = array_slice($gallery, ($page - 1) * $perPage, $perPage);
        $base = lwBaseUrl();
        $result = [];
        foreach ($items as $item) {
            $result[] = appGalleryItemOut($item, $classId, $base);
        }
        $gSettings = Database::getSettings();
        $videoPreview = ($gSettings['gallery_video_preview_' . $classId] ?? '1') !== '0';
        appJson(['success' => true, 'data' => ['items' => $result, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => ($page * $perPage) < $total, 'video_preview' => $videoPreview, 'upload_limits' => ['chunk' => (int)$lwUploadLimits['chunk'], 'single' => (int)$lwUploadLimits['single']]]]);

    case 'upload_gallery_chunk':
        $uid = trim((string)reqPost('upload_id'));
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) appError('分片参数无效');
        $index = (int)reqPost('index');
        $total = (int)reqPost('total');
        if ($index < 0 || $total < 1 || $total > 8192 || $index >= $total) appError('分片参数无效');
        $chunk = $_FILES['chunk'] ?? null;
        if (!is_array($chunk) || ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = is_array($chunk) ? (int)($chunk['error'] ?? 0) : 0;
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                appError('分片超过服务器 upload_max_filesize 限制（当前 ' . (string)ini_get('upload_max_filesize') . '）', 'UPLOAD_TOO_LARGE', 413);
            }
            appError('分片接收失败');
        }
        if (($chunk['size'] ?? 0) > APP_GALLERY_CHUNK_BYTES + 1048576) appError('分片过大', null, 413);
        $dir = appGalleryChunkDir($classId, $uid);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) appError('临时目录不可用');
        if (!@move_uploaded_file($chunk['tmp_name'], $dir . DIRECTORY_SEPARATOR . $index . '.part')) appError('分片保存失败');
        appJson(['success' => true, 'data' => ['index' => $index]]);

    case 'upload_gallery_cancel':
        $uid = trim((string)reqPost('upload_id'));
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) appError('分片参数无效');
        appGalleryChunkCleanup($classId, $uid);
        appJson(['success' => true]);

    case 'upload_gallery_finish':
        $uid = trim((string)reqPost('upload_id'));
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $uid)) appError('分片参数无效');
        $total = (int)reqPost('total');
        if ($total < 1 || $total > 8192) appError('分片参数无效');
        $desc = sanitizePlainText(reqPost('description'));
        $isMultiUpload = reqPost('multi') === '1';
        if ($desc === '' && !$isMultiUpload) appError('单文件上传请填写描述');
        if (mb_strlen($desc) > 500) appError('描述不能超过500字');
        $dir = appGalleryChunkDir($classId, $uid);
        if (!is_dir($dir)) appError('分片已过期，请重新上传');
        $size = 0;
        for ($i = 0; $i < $total; $i++) {
            $part = $dir . DIRECTORY_SEPARATOR . $i . '.part';
            if (!is_file($part)) appError('分片缺失（第 ' . ($i + 1) . ' 片），请重新上传');
            $size += (int)@filesize($part);
        }
        if ($size <= 0 || $size > Database::MP4_MAX_BYTES) {
            appGalleryChunkCleanup($classId, $uid);
            appError('文件超过 1GB 上限', null, 413);
        }
        // 临时拼装文件直接放在目标 uploads 目录：随后 saveMp4Image 可同盘 rename，
        // 避免「临时目录 → 项目目录」跨盘再整文件复制一次（大视频可省数秒到数十秒）
        $uploadDir = Database::getUploadsDirectory($classId);
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) appError('上传目录不可用');
        $tmp = @tempnam($uploadDir, '.lwappchunk_');
        if ($tmp === false) appError('临时文件不可用');
        $out = @fopen($tmp, 'wb');
        if (!$out) { @unlink($tmp); appError('临时文件不可用'); }
        for ($i = 0; $i < $total; $i++) {
            $in = @fopen($dir . DIRECTORY_SEPARATOR . $i . '.part', 'rb');
            if ($in) { stream_copy_to_stream($in, $out); fclose($in); }
        }
        fclose($out);
        $isVideo = Database::isMp4File($tmp);
        $isGif = false;
        if (!$isVideo) {
            $infoUp = @getimagesize($tmp);
            $isGif = is_array($infoUp) && ($infoUp[2] ?? 0) === IMAGETYPE_GIF;
        }
        list($galleryW, $galleryH) = appGalleryImageDims($tmp);
        $maxBytes = $isVideo ? Database::MP4_MAX_BYTES : ($isGif ? Database::GIF_MAX_BYTES : Database::GALLERY_IMAGE_MAX_BYTES);
        if ($size > $maxBytes) {
            @unlink($tmp);
            appGalleryChunkCleanup($classId, $uid);
            appError($isGif ? 'GIF 动图最大 16MB' : ($isVideo ? '视频最大 1GB' : '图片最大 100MB'), null, 413);
        }
        $liveTmp = null;
        if (!$isVideo && !$isGif && is_file($tmp)) {
            $liveTmp = motionPhotoExtractVideo($tmp);
        }
        $liveFile = null;
        if ($liveTmp) {
            try { $liveFile = Database::saveMp4Image($classId, $liveTmp); } catch (Throwable $e) {}
            finally { @unlink($liveTmp); }
        }
        try {
            $fname = Database::saveUploadedImage($classId, $tmp);
        } catch (RuntimeException $e) {
            if ($liveFile) Database::deleteUploadedImage($classId, $liveFile);
            @unlink($tmp);
            appGalleryChunkCleanup($classId, $uid);
            appError($e->getMessage(), null, 413);
        } finally {
            @unlink($tmp);
        }
        appGalleryChunkCleanup($classId, $uid);
        $id = bin2hex(random_bytes(16));
        $user = Database::getUser($userId);
        // 2.6.3：无论是否本机压缩过，都探测一次兼容性（High10/超高帧率/超 1080p 等会自动转码）
        $autoCompat = $isVideo ? galleryCompatAfterUpload($classId, $fname) : [];
        try {
            $res = Database::updateClassData($classId, 'gallery', function($latest) use ($id, $fname, $desc, $liveFile, $isVideo, $isGif, $galleryW, $galleryH, $userId, $user, $autoCompat) {
                if (!is_array($latest)) $latest = [];
                $item = [
                    'id' => $id,
                    'image' => $fname,
                    'description' => $desc,
                    'uploaded_at' => date('Y-m-d H:i:s'),
                    'type' => $liveFile ? 'live' : ($isVideo ? 'video' : 'image'),
                    'width' => (int)$galleryW,
                    'height' => (int)$galleryH,
                    'uploader_id' => (string)$userId,
                    'uploader_name' => (string)($user['name'] ?? ''),
                ];
                if ($liveFile) $item['live_video'] = $liveFile;
                if (!empty($autoCompat)) $item = array_merge($item, $autoCompat);
                array_unshift($latest, $item);
                return $latest;
            });
            if ($res === false) throw new RuntimeException('数据保存失败');
            // 首帧缩略图交给后台任务 / 首次访问 video_thumb.php 时按需生成，避免阻塞上传响应
        } catch (Throwable $e) {
            Database::deleteUploadedImage($classId, $fname);
            if ($liveFile) Database::deleteUploadedImage($classId, $liveFile);
            appError('保存失败，请重试');
        }
        appJson(['success' => true, 'data' => ['id' => $id, 'chunked' => true, 'live' => $liveFile !== null]]);

    case 'save_gallery':
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) appError('请选择图片');
        $img = $_FILES['image'];
        if (($img['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = (int)($img['error'] ?? 0);
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                appError('文件超过服务器 upload_max_filesize 限制（当前 ' . (string)ini_get('upload_max_filesize') . '）', 'UPLOAD_TOO_LARGE', 413);
            }
            appError('图片上传失败');
        }
        $tmpName = $img['tmp_name'] ?? '';
        list($galleryW, $galleryH) = appGalleryImageDims($tmpName);
        $isGif = false;
        $isMp4 = false;
        if (is_string($tmpName) && is_file($tmpName)) {
            $info = @getimagesize($tmpName);
            $isGif = is_array($info) && ($info[2] ?? 0) === IMAGETYPE_GIF;
            if (!$isGif) $isMp4 = Database::isMp4File($tmpName);
        }
        if ($isMp4) {
            if (($img['size'] ?? 0) > Database::MP4_MAX_BYTES) appError('视频最大 ' . round(Database::MP4_MAX_BYTES / 1048576) . 'MB', null, 413);
        } else {
            $maxBytes = $isGif ? Database::GIF_MAX_BYTES : Database::GALLERY_IMAGE_MAX_BYTES;
            if (($img['size'] ?? 0) > $maxBytes) appError($isGif ? 'GIF 动图最大 16MB' : '图片最大 100MB', null, 413);
        }
        $desc = sanitizePlainText(reqPost('description'));
        $isMultiUpload = reqPost('multi') === '1';
        if ($desc === '' && !$isMultiUpload) appError('单文件上传请填写描述');
        if (mb_strlen($desc) > 500) appError('描述不能超过500字');

        $isLiveRequested = reqPost('is_live') === '1';
        $liveWarning = '';
        $liveTmp = null;
        $liveUpload = $_FILES['live_video'] ?? null;
        $hasLiveUpload = is_array($liveUpload) && ($liveUpload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
        if ($hasLiveUpload && ($liveUpload['size'] ?? 0) > Database::MP4_MAX_BYTES) {
            $hasLiveUpload = false;
            $liveWarning = '实况视频超过 ' . round(Database::MP4_MAX_BYTES / 1048576) . 'MB，已按普通图片上传';
        }
        if (!$hasLiveUpload && !$isMp4 && !$isGif && is_string($tmpName) && is_file($tmpName)) {
            $liveTmp = motionPhotoExtractVideo($tmpName);
        }

        try {
            $fname = Database::saveUploadedImage($classId, $img['tmp_name']);
        } catch (RuntimeException $e) {
            if ($liveTmp) @unlink($liveTmp);
            $msg = $e->getMessage();
            appError($msg, null, (str_contains($msg, '像素') || str_contains($msg, '12MB') || str_contains($msg, '100MB') || str_contains($msg, '15MB') || str_contains($msg, '200MB') || str_contains($msg, '16MB') || str_contains($msg, '秒') || str_contains($msg, '分辨率')) ? 413 : 500);
        }

        $liveFile = null;
        if ($hasLiveUpload) {
            try {
                $liveFile = Database::saveMp4Image($classId, $liveUpload['tmp_name']);
            } catch (Throwable $e) {
                $liveWarning = '实况视频保存失败，已按普通图片上传';
            }
        } elseif ($liveTmp) {
            try {
                $liveFile = Database::saveMp4Image($classId, $liveTmp);
            } catch (Throwable $e) {
                $liveWarning = '实况视频保存失败，已按普通图片上传';
            } finally {
                @unlink($liveTmp);
            }
        } elseif ($isLiveRequested && !$isMp4) {
            $liveWarning = '未识别到实况视频，已按普通图片上传';
        }

        $id = bin2hex(random_bytes(16));
        $user = Database::getUser($userId);
        // 2.6.3：无论是否本机压缩过，都探测一次兼容性（High10/超高帧率/超 1080p 等会自动转码）
        $autoCompat = ($isMp4 && !$liveFile) ? galleryCompatAfterUpload($classId, $fname) : [];
        // 首帧缩略图由 CLI 计划任务 cron_gallery_thumbs.php 生成（不在上传请求内同步跑 ffmpeg，避免上传完成前长时间等待）
        try {
            $res = Database::updateClassData($classId, 'gallery', function($latest) use ($id, $fname, $desc, $liveFile, $isMp4, $isGif, $galleryW, $galleryH, $userId, $user, $autoCompat) {
                if (!is_array($latest)) $latest = [];
                $item = [
                    'id' => $id,
                    'image' => $fname,
                    'description' => $desc,
                    'uploaded_at' => date('Y-m-d H:i:s'),
                    'type' => $liveFile ? 'live' : ($isMp4 ? 'video' : 'image'),
                    'width' => (int)$galleryW,
                    'height' => (int)$galleryH,
                    'uploader_id' => (string)$userId,
                    'uploader_name' => (string)($user['name'] ?? ''),
                ];
                if ($liveFile) $item['live_video'] = $liveFile;
                if (!empty($autoCompat)) $item = array_merge($item, $autoCompat);
                array_unshift($latest, $item);
                return $latest;
            });
            if ($res === false) throw new RuntimeException('数据保存失败');
            // 首帧缩略图交给后台任务 / 首次访问 video_thumb.php 时按需生成，避免阻塞上传响应
        } catch (Throwable $e) {
            // 写库失败：回滚已落盘的文件与缩略图，避免孤儿文件泄漏
            Database::deleteUploadedImage($classId, $fname);
            Database::deleteVideoThumb($classId, $fname);
            if ($liveFile) {
                Database::deleteUploadedImage($classId, $liveFile);
                Database::deleteVideoThumb($classId, $liveFile);
            }
            appError('保存失败，请重试');
        }
        appJson(['success' => true, 'data' => ['id' => $id, 'live' => $liveFile !== null, 'live_warning' => $liveWarning ?: null]]);

    case 'delete_gallery':
        $gid = appStrictId($_POST['id'] ?? '', 'id');
        $removedItem = null;
        Database::updateClassData($classId, 'gallery', function($latest) use ($gid, &$removedItem) {
            if (!is_array($latest)) return null;
            foreach ($latest as $i => $item) if (($item['id'] ?? '') === $gid) {
                $removedItem = $item;
                array_splice($latest, $i, 1);
                return $latest;
            }
            return null;
        });
        // 与网页端一致：先进回收站保留 7 天，可在网页端恢复
        if ($removedItem !== null) {
            require_once 'inc/gallery_trash.php';
            galleryTrashAdd($classId, $removedItem);
            galleryTrashPurge($classId);
        }
        appJson(['success' => true]);

    case 'update_gallery':
        $gid = appStrictId(reqPost('id'), 'id');
        $desc = sanitizePlainText(reqPost('description'));
        if ($desc === '' || mb_strlen($desc) > 500) appError('描述不能为空且不超过500字');
        $updated = false;
        Database::updateClassData($classId, 'gallery', function($latest) use ($gid, $desc, &$updated) {
            if (!is_array($latest)) return null;
            foreach ($latest as $i => $item) if (($item['id'] ?? '') === $gid) {
                $latest[$i]['description'] = $desc;
                $updated = true;
                return $latest;
            }
            return null;
        });
        appJson(['success' => $updated]);


    default:
        appError('未知 action: ' . $action);
}