<?php
/**
 * ============================================================
 * 班级选择/创建页面
 * ============================================================
 *
 * 入口页。首次访问时选择已有班级或创建新班级。
 * Cookie current_class_id 记录用户上次选择的班级。
 * 已有班级时自动跳转到 main.php。
 *
 * URL 参数:
 *   ?switch=1 — 强制显示班级选择页 (用于切换班级)
 *
 * 数据依赖:
 *   data/classes.json — 班级列表
 *   Cookie: current_class_id — 当前班级ID (365天有效)
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/ratelimit.php';
require_once 'inc/whiteboard.php';
$classes = Database::getClasses();

// Handle password verification — 必须在自动跳转检查之前
if (isset($_POST['action']) && $_POST['action'] === 'verify_class_password') {
    header('Content-Type: application/json');
    requireCsrf();
    $cid = (string)reqPost('class_id');
    $pw = (string)reqPost('password');
    if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $cid) || !isset($classes[$cid])) { echo json_encode(['success' => false, 'error' => '班级不存在']); exit; }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $bucket = 'class_pw:' . $cid;
    // 只读检查是否已被限流；正确口令不消耗次数，只有口令错误才计数（避免全班共用一个出口 IP 时被误锁）
    list($allow, $retry) = RateLimiter::peek($bucket, $ip, 12, 300);
    if (!$allow) {
        echo json_encode(['success' => false, 'error' => '口令尝试过于频繁，请 ' . max(1, (int)$retry) . ' 秒后再试']);
        exit;
    }
    $hash = (string)($classes[$cid]['password_hash'] ?? '');
    if ($hash !== '' && password_verify((string)$pw, $hash)) {
        setClassAuthCookie($cid, $classes[$cid]['auth_version'] ?? 1);
        echo json_encode(['success' => true]);
    } elseif ($hash === '') {
        echo json_encode(['success' => false, 'error' => '该班级尚未设置口令，请联系管理员重置口令后再登录']);
    } else {
        RateLimiter::hit($bucket, $ip, 300);
        echo json_encode(['success' => false, 'error' => '口令错误']);
    }
    exit;
}

$currentClassId = is_string($_COOKIE['current_class_id'] ?? null) ? (string)$_COOKIE['current_class_id'] : '';
$switching = isset($_GET['switch']);
$needAuth = reqGet('need_auth');
// 2.5.0 严格闭环：仅当该班级签名 Cookie 仍有效时才自动进入；否则留在本页验证口令
if ($currentClassId !== '' && isset($classes[$currentClassId]) && !$switching && !$needAuth
    && isClassAuthenticated($currentClassId, $classes[$currentClassId])) {
    header('Location: main.php?id=' . $currentClassId);
    exit;
}
$createError = '';
if (isset($_POST['action']) && $_POST['action'] === 'create_class') {
    requireCsrf();
    $name = trim(reqPost('class_name'));
    $password = trim(reqPost('class_password'));
    $createIp = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    list($createAllow, $createRetry) = RateLimiter::check('class_create', $createIp, 8, 3600);
    if (!$createAllow) {
        $createError = '新建班级过于频繁，请 ' . max(1, (int)$createRetry) . ' 秒后再试';
    } elseif ($name !== '' && mb_check_encoding($name, 'UTF-8') && mb_strlen($name) <= 30 && mb_strlen($password) >= 4 && preg_match('/^[a-zA-Z0-9]+$/', $password)) {
        $dup = false;
        foreach ($classes as $c) {
            if (mb_strtolower((string)($c['name'] ?? '')) === mb_strtolower($name)) { $dup = true; break; }
        }
        if ($dup) {
            $createError = '班级名已存在，请换一个名称';
        } else {
            $id = uniqid();
            $classes[$id] = ['id' => $id, 'name' => $name, 'created_at' => date('Y-m-d H:i:s'), 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'auth_version' => 1];
            if (!Database::saveClasses($classes)) {
                // 写盘失败（名称编码异常使 json_encode 失败、或 web/data 不可写）：不能假装成功
                unset($classes[$id]);
                $createError = '保存失败：班级名称编码异常或 web/data 目录不可写，请重试';
            } else {
                // 2.2.x：新建班级默认每天 5 分钟小游戏时长（防止「新建班级=无限玩」的漏洞）。
                // 只影响新班级；老班级若已显式设置则不覆盖。
                $settings = Database::getSettings();
                if (!is_array($settings)) $settings = [];
                if (!isset($settings['game_limit_minutes_' . $id])) {
                    $settings['game_limit_minutes_' . $id] = 5;
                    Database::saveSettings($settings);
                }
                setSecureCookie('current_class_id', $id, time() + 86400 * 365);
                setClassAuthCookie($id, 1);
                header('Location: main.php?id=' . $id);
                exit;
            }
        }
    } else {
        $createError = '班级名或口令格式不正确';
    }
}

// ---- 从 zip 导入班级（不含任何用户账号信息）----
if (isset($_POST['action']) && $_POST['action'] === 'import_class') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    $newName = trim(reqPost('class_name'));
    $newPw = trim(reqPost('class_password'));
    $importIp = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    list($importAllow, $importRetry) = RateLimiter::check('class_import', $importIp, 4, 3600);
    if (!$importAllow) { echo json_encode(['success' => false, 'error' => '导入班级过于频繁，请稍后再试']); exit; }
    if ($newName === '' || mb_strlen($newName) > 30) { echo json_encode(['success' => false, 'error' => '班级名称格式不正确']); exit; }
    if (mb_strlen($newPw) < 4 || !preg_match('/^[a-zA-Z0-9]+$/', $newPw)) { echo json_encode(['success' => false, 'error' => '口令需至少4位字母或数字']); exit; }
    foreach ($classes as $c) {
        if (mb_strtolower((string)($c['name'] ?? '')) === mb_strtolower($newName)) { echo json_encode(['success' => false, 'error' => '班级名已存在，请换一个名称']); exit; }
    }
    if (!isset($_FILES['zip_file']) || $_FILES['zip_file']['error'] !== UPLOAD_ERR_OK) { echo json_encode(['success' => false, 'error' => '请选择要导入的 zip 文件']); exit; }
    if (!class_exists('ZipArchive')) { echo json_encode(['success' => false, 'error' => '服务器未启用 zip 扩展']); exit; }
    if (filesize($_FILES['zip_file']['tmp_name']) > 300 * 1024 * 1024) { echo json_encode(['success' => false, 'error' => '文件过大（上限 300MB）']); exit; }

    $zip = new ZipArchive();
    if ($zip->open($_FILES['zip_file']['tmp_name']) !== true) { echo json_encode(['success' => false, 'error' => '无法读取 zip 文件']); exit; }
    $manifestRaw = $zip->getFromName('manifest.json');
    $manifest = $manifestRaw ? json_decode($manifestRaw, true) : null;
    if (!is_array($manifest) || ($manifest['type'] ?? '') !== 'listenwrite-class-export') {
        $zip->close(); echo json_encode(['success' => false, 'error' => '不是有效的班级导出文件']); exit;
    }
    if ($zip->numFiles > 20000) { $zip->close(); echo json_encode(['success' => false, 'error' => '文件条目过多']); exit; }
    $totalUncompressed = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $st = $zip->statIndex($i);
        $totalUncompressed += (int)($st['size'] ?? 0);
        if ($totalUncompressed > 1024 * 1024 * 1024) break;
    }
    if ($totalUncompressed > 1024 * 1024 * 1024) { $zip->close(); echo json_encode(['success' => false, 'error' => '压缩包解压后过大']); exit; }

    $newId = uniqid();
    $destDir = Database::getClassDir($newId);
    if (!is_dir($destDir) && !@mkdir($destDir, 0750, true) && !is_dir($destDir)) {
        $zip->close(); echo json_encode(['success' => false, 'error' => '无法创建班级目录']); exit;
    }
    $words = []; $tasks = []; $history = []; $gallery = []; $pron = []; $settingsSub = null; $whiteboard = null;
    $uploadsDir = $destDir . '/uploads';
    $pronDir = $destDir . '/pronunciations';
    $wbUploadsDir = $destDir . '/whiteboard_uploads';
    $badPath = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false) continue;
        $name = str_replace('\\', '/', $name);
        if ($name === '' || $name[0] === '/' || strpos($name, '..') !== false) { $badPath = true; break; }
        if ($name === 'words.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $words = $d; }
        elseif ($name === 'tasks.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $tasks = $d; }
        elseif ($name === 'history.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $history = $d; }
        elseif ($name === 'gallery.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $gallery = $d; }
        elseif ($name === 'whiteboard.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $whiteboard = $d; }
        elseif ($name === 'pronunciations.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $pron = $d; }
        elseif ($name === 'settings_class.json') { $d = json_decode($zip->getFromIndex($i), true); if (is_array($d)) $settingsSub = $d; }
        elseif (preg_match('#^uploads/([A-Za-z0-9._-]{1,128})$#', $name, $m)) {
            if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0750, true);
            @file_put_contents($uploadsDir . '/' . $m[1], $zip->getFromIndex($i));
        }
        elseif (preg_match('#^whiteboard_uploads/([a-f0-9]{32}\.(?:jpg|png|webp))$#', $name, $m)) {
            if (!is_dir($wbUploadsDir)) @mkdir($wbUploadsDir, 0750, true);
            @file_put_contents($wbUploadsDir . '/' . $m[1], $zip->getFromIndex($i));
        }
        elseif (preg_match('#^pronunciations/([A-Za-z0-9_-]{1,64})/([a-f0-9]{32}\.m4a)$#', $name, $m)) {
            $d = $pronDir . '/' . $m[1];
            if (!is_dir($d)) @mkdir($d, 0750, true);
            @file_put_contents($d . '/' . $m[2], $zip->getFromIndex($i));
        }
        // 其它条目一律忽略（不导入任何用户数据）
    }
    $zip->close();
    if ($badPath) {
        Database::deleteClassDataDir($newId);
        echo json_encode(['success' => false, 'error' => '压缩包内含非法路径，已终止导入']); exit;
    }
    if (!empty($words)) Database::saveWords($newId, array_values($words));
    if (!empty($tasks)) {
        // 导入的进行中任务若已超过任务日期：按到期自动取消处理（旧版本这里误标成 completed）
        $importToday = date('Y-m-d');
        foreach ($tasks as $tid => $tk) {
            if (($tk['status'] ?? '') === 'pending' && ($tk['date'] ?? '') !== '' && $tk['date'] < $importToday) {
                $tasks[$tid]['status'] = 'cancelled';
                $tasks[$tid]['cancel_reason'] = 'expired';
                // 导入数据不知道具体取消时间：不伪造 cancelled_at，展示为「未知」
                unset($tasks[$tid]['cancelled_at']);
            }
        }
        Database::saveTasks($newId, $tasks);
    }
    if (!empty($history)) Database::saveClassData($newId, 'history', $history);
    if (!empty($gallery)) Database::saveClassData($newId, 'gallery', $gallery);
    if (is_array($whiteboard)) {
        $wbStore = whiteboardNormalizeStore($whiteboard);
        if (!empty($wbStore['cards'])) whiteboardWriteStoreRaw($newId, $wbStore);
    }
    if (!empty($pron)) Database::saveClassData($newId, 'pronunciations', $pron);
    if (is_array($settingsSub)) {
        $allSettings = Database::getSettings();
        foreach ($settingsSub as $k => $v) {
            $allSettings[($k === 'ai' ? 'ai_' : $k . '_') . $newId] = $v;
        }
        Database::saveSettings($allSettings);
    }
    $classes[$newId] = ['id' => $newId, 'name' => $newName, 'created_at' => date('Y-m-d H:i:s'), 'password_hash' => password_hash($newPw, PASSWORD_DEFAULT), 'auth_version' => 1];
    Database::saveClasses($classes);
    setSecureCookie('current_class_id', $newId, time() + 86400 * 365);
    setClassAuthCookie($newId, 1);
    echo json_encode(['success' => true, 'class_id' => $newId]); exit;
}

$hasNoClass = empty($classes);
$needAuth = reqGet('need_auth');
$loginId = trim((string)reqGet('id'));
if ($loginId === '' && $needAuth !== '') $loginId = (string)$needAuth;
if ($loginId === '' && $currentClassId !== '' && isset($classes[$currentClassId])) $loginId = $currentClassId;
if ($loginId !== '' && !isset($classes[$loginId])) $loginId = '';
$loginClassName = $loginId !== '' ? (string)($classes[$loginId]['name'] ?? '') : '';
if ($needAuth !== '' && isset($classes[$needAuth]) && !isClassAuthenticated($needAuth, $classes[$needAuth])) {
    echo '<script>var needAuthId = ' . json_encode($needAuth, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
}
// 2.5.0：不再向匿名访客输出全部班级列表（VULN-04）；仅回传当前链接指定的班级用于口令验证提示
$publicClasses = [];
if ($loginId !== '' && isset($classes[$loginId])) {
    $publicClasses[$loginId] = [
        'id' => $loginId,
        'name' => $classes[$loginId]['name'] ?? '',
        'has_password' => !empty($classes[$loginId]['password_hash']),
        'authenticated' => isClassAuthenticated($loginId, $classes[$loginId]),
    ];
}
$csrfToken = csrfToken();
$pageTitle = '进入班级';
require 'inc/head.php';
?>
<body style="display:flex;align-items:center;justify-content:center;">
    <div style="width:90%;max-width:560px;">
        <h1 style="text-align:center;font-family:var(--font-heading);font-size:32px;margin-bottom:24px;color:var(--pencil);">ListenWrite</h1>
        <div class="card" style="padding:30px 24px;text-align:center;">
            <?php if ($loginClassName !== ''): ?>
                <div style="margin-bottom:14px;font-family:var(--font-heading);font-size:21px;color:var(--pencil);">「<?php echo htmlspecialchars($loginClassName, ENT_QUOTES, 'UTF-8'); ?>」</div>
            <?php endif; ?>
            <div style="font-size:16px;color:#7d776f;line-height:1.8;margin-bottom:22px;">
                欢迎使用 ListenWrite。请点击「进入班级」，输入老师发的<b>班级编号</b>与<b>班级口令</b>；第一次使用可「新建班级」。
            </div>
            <div style="display:flex;flex-direction:column;gap:12px;">
                <button type="button" class="btn btn-primary" id="openLoginBtn" onclick="openLoginModal()" style="width:100%;">进入班级</button>
                <div style="display:flex;gap:10px;">
                    <button type="button" class="btn btn-secondary" style="flex:1;" onclick="document.getElementById('modal').classList.add('active')">＋ 新建班级</button>
                    <button type="button" class="btn btn-secondary" style="flex:1;" onclick="document.getElementById('importModal').classList.add('active')">导入班级</button>
                </div>
            </div>
            <?php if (empty($classes)): ?>
                <div style="margin-top:14px;text-align:center;font-size:14px;color:#8a8378;">还没有班级，可以点击「新建班级」创建第一个班级。</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="modal <?php echo ($hasNoClass || !empty($createError)) ? 'active' : ''; ?>" id="modal">
        <div class="modal-content">
            <div class="modal-title">创建新班级</div>
            <?php if (!empty($createError)): ?>
                <div style="color:var(--red);text-align:center;margin-bottom:12px;font-size:16px;"><?php echo htmlspecialchars($createError); ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="action" value="create_class">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                <input type="text" name="class_name" class="input" placeholder="请输入班级名称" maxlength="30" required autofocus value="<?php echo htmlspecialchars($_POST['class_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:14px;">
                <input type="password" name="class_password" class="input" placeholder="设置班级口令（至少4位字母或数字）" minlength="4" pattern="[a-zA-Z0-9]+" autocomplete="new-password" required style="margin-bottom:14px;">
                <div class="modal-btns">
                    <?php if (!$hasNoClass): ?>
                        <button type="button" class="cancel" onclick="document.getElementById('modal').classList.remove('active')">取消</button>
                    <?php endif; ?>
                    <button type="submit" class="submit">确认创建</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal" id="importModal">
        <div class="modal-content">
            <div class="modal-title">导入班级</div>
            <div style="font-size:14px;color:#888;line-height:1.7;margin-bottom:12px;">
                选择之前「超级导出」的 zip 文件。导入后需在 APP 重新注册账号（导出文件不含任何用户信息）。
            </div>
            <form id="importForm">
                <div class="form-group"><input type="file" name="zip_file" accept=".zip" class="input" style="width:100%;"></div>
                <input type="text" id="importClassName" class="input" placeholder="新班级名称" maxlength="30" style="margin-bottom:14px;">
                <input type="password" id="importClassPw" class="input" placeholder="设置班级口令（至少4位字母或数字）" minlength="4" pattern="[a-zA-Z0-9]+" style="margin-bottom:14px;">
                <div style="color:var(--red);font-size:15px;text-align:center;min-height:18px;" id="importError"></div>
                <div class="modal-btns">
                    <button type="button" class="cancel" onclick="document.getElementById('importModal').classList.remove('active')">取消</button>
                    <button type="button" class="submit" onclick="importClass()">导入</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal" id="loginModal" role="dialog" aria-modal="true" aria-labelledby="loginModalTitle">
        <div class="modal-content" style="max-width:440px;">
            <div class="modal-title" id="loginModalTitle">进入班级</div>
            <?php if ($loginClassName !== ''): ?>
                <div style="text-align:center;margin-bottom:8px;font-family:var(--font-heading);font-size:19px;color:var(--pencil);">「<?php echo htmlspecialchars($loginClassName, ENT_QUOTES, 'UTF-8'); ?>」</div>
            <?php endif; ?>
            <div style="font-size:15px;color:#7d776f;line-height:1.8;margin-bottom:16px;">
                请输入老师提供的<b>班级编号</b>与<b>班级口令</b>。班级编号是一串字母数字（例如 <code class="tag">demo001</code>），不是班级名称；也可直接打开老师发的班级链接（带 <code class="tag">?id=编号</code>）。
            </div>
            <div style="margin-bottom:12px;">
                <label for="loginClassId" style="font-size:15px;color:var(--pencil);display:block;margin-bottom:4px;">班级编号</label>
                <input type="text" id="loginClassId" class="input" value="<?php echo htmlspecialchars($loginId, ENT_QUOTES, 'UTF-8'); ?>" placeholder="例如 demo001" maxlength="80" autocomplete="username" style="width:100%;">
            </div>
            <div style="margin-bottom:12px;">
                <label for="loginPassword" style="font-size:15px;color:var(--pencil);display:block;margin-bottom:4px;">班级口令</label>
                <input type="password" id="loginPassword" class="input" placeholder="请输入班级口令" autocomplete="current-password" onkeydown="if(event.key==='Enter')loginByCode()" style="width:100%;">
            </div>
            <div id="loginError" style="color:var(--red);font-size:15px;min-height:22px;line-height:1.5;margin-bottom:6px;"></div>
            <div class="modal-btns">
                <button type="button" class="cancel" onclick="document.getElementById('loginModal').classList.remove('active')">取消</button>
                <button type="button" class="submit" id="loginBtn" onclick="loginByCode()">进入班级</button>
            </div>
        </div>
    </div>

    <div class="toast" id="toast"></div>

    <script>
        function showToast(msg, type) {
            var t = document.getElementById('toast');
            t.textContent = msg; t.className = 'toast ' + (type || '');
            t.classList.add('show');
            clearTimeout(t._timer);
            t._timer = setTimeout(function() { t.classList.remove('show'); }, 3000);
        }

        var pendingClassId = null;
        window.openLoginModal = function () {
            document.getElementById('loginError').textContent = '';
            document.getElementById('loginModal').classList.add('active');
            setTimeout(function () {
                var idEl = document.getElementById('loginClassId');
                var pwEl = document.getElementById('loginPassword');
                if (idEl && idEl.value.trim()) { if (pwEl) pwEl.focus(); }
                else if (idEl) idEl.focus();
            }, 120);
        };
        var pendingAutoId = (typeof needAuthId !== 'undefined' && needAuthId) ? needAuthId : null;
        if (pendingAutoId) {
            showToast('班级口令已更改，请重新输入口令验证', 'warn');
            if (document.getElementById('loginClassId').value === '') document.getElementById('loginClassId').value = pendingAutoId;
            setTimeout(openLoginModal, 100);
        }
        <?php if ($loginId !== ''): ?>
        if (!pendingAutoId) {
            setTimeout(openLoginModal, 120);
        }
        <?php endif; ?>

        async function loginByCode() {
            var cid = (document.getElementById('loginClassId').value || '').trim();
            var pw = document.getElementById('loginPassword').value || '';
            var errEl = document.getElementById('loginError');
            errEl.textContent = '';
            if (!/^[A-Za-z0-9_-]+$/.test(cid)) { errEl.textContent = '请输入正确的班级编号'; return; }
            if (pw === '') { errEl.textContent = '请输入班级口令'; return; }
            var btn = document.getElementById('loginBtn');
            btn.disabled = true; btn.textContent = '验证中…';
            var fd = new FormData();
            fd.append('action', 'verify_class_password');
            fd.append('class_id', cid);
            fd.append('password', pw);
            fd.append('csrf_token', <?php echo json_encode($csrfToken); ?>);
            try {
                var resp = await fetch('index.php', { method: 'POST', body: fd });
                if (!resp.ok) { errEl.textContent = '服务器错误 (' + resp.status + ')，请刷新页面重试'; btn.disabled = false; btn.textContent = '进入班级'; return; }
                var r = await resp.json();
                if (r.success) {
                    document.cookie = 'current_class_id=' + encodeURIComponent(cid) + ';path=/;max-age=' + (86400 * 365) + ';SameSite=Lax';
                    location.href = 'main.php?id=' + encodeURIComponent(cid);
                    return;
                }
                errEl.textContent = r.error || '口令错误';
            } catch (e) {
                errEl.textContent = '网络异常，请重试';
            }
            btn.disabled = false; btn.textContent = '进入班级';
        }

        async function importClass() {
            const fi = document.querySelector('#importForm input[name="zip_file"]');
            const name = document.getElementById('importClassName').value.trim();
            const pw = document.getElementById('importClassPw').value.trim();
            const err = document.getElementById('importError');
            err.textContent = '';
            if (!fi.files[0]) { err.textContent = '请选择 zip 文件'; return; }
            if (!name) { err.textContent = '请输入班级名称'; return; }
            if (pw.length < 4 || !/^[a-zA-Z0-9]+$/.test(pw)) { err.textContent = '口令需至少4位字母或数字'; return; }
            const btn = document.querySelector('#importModal .submit');
            btn.disabled = true; btn.textContent = '导入中...';
            const fd = new FormData();
            fd.append('action', 'import_class');
            fd.append('zip_file', fi.files[0]);
            fd.append('class_name', name);
            fd.append('class_password', pw);
            fd.append('csrf_token', <?php echo json_encode($csrfToken); ?>);
            try {
                const d = await (await fetch('index.php?switch=1', { method: 'POST', body: fd })).json();
                if (d.success) { location.href = 'main.php?id=' + d.class_id; }
                else { err.textContent = d.error || '导入失败'; }
            } catch(e) { err.textContent = '网络异常，请重试'; }
            btn.disabled = false; btn.textContent = '导入';
        }

    </script>
</body>
</html>
