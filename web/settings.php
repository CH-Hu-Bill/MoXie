<?php
/**
 * ============================================================
 * 设置页面
 * ============================================================
 *
 * 配置项 (存储在 data/settings.json):
 *   default_volume   — 默认音量 0-100 (听写模式初始值)
 *   default_interval — 默认单词间隔 (秒, 1-20) (听写模式初始值)
 *   default_repeat   — 单词朗读次数 1-10 (发音按钮重复次数)
 *   follow_repeat    — 跟读每词朗读次数 1-5 (按班级)
 *   follow_buffer    — 跟读缓冲时间 -0.5~5 秒 (按班级; 每遍读完停顿 = 音频时长 + 此值, 负数提前, 实际停顿 ≥0)
 *   music_url_{classId} — 音乐播放器在线地址（按班级；空=未配置）
 *
 * 同步机制:
 *   听写准备环节修改音量/间隔后，开始听写时自动回写 settings.json
 *
 * URL 参数:
 *   ?id={classId} — 班级ID (必填，用于返回主页)
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/net.php';
require_once 'inc/music.php';
require_once 'inc/whiteboard.php';
require_once 'inc/api.php';
$csrfToken = csrfToken(); // CSRF令牌，供前端POST使用
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];

// Check password protection
requireClassAuth($classId, $class);
$settings = Database::getSettings();

// Handle save
if (isset($_POST['action']) && $_POST['action'] === 'save_settings') {
    requireCsrf(); // CSRF校验
    // 听写参数按班级隔离存储: volume_{classId} / interval_{classId} / repeat_{classId}
    if (isset($_POST['default_volume'])) $settings['volume_' . $classId] = max(0, min(100, intval($_POST['default_volume'])));
    if (isset($_POST['default_interval'])) $settings['interval_' . $classId] = max(1, min(20, floatval($_POST['default_interval'])));
    if (isset($_POST['default_repeat'])) $settings['repeat_' . $classId] = max(1, min(10, intval($_POST['default_repeat'])));
    if (isset($_POST['default_repeat_interval'])) $settings['repeat_interval_' . $classId] = max(0.5, min(5, floatval($_POST['default_repeat_interval'])));
    // 跟读参数同样按班级隔离存储（与听写/朗读一致）
    if (isset($_POST['follow_repeat'])) $settings['follow_repeat_' . $classId] = max(1, min(5, intval($_POST['follow_repeat'])));
    if (isset($_POST['follow_buffer'])) $settings['follow_buffer_' . $classId] = max(-0.5, min(5, floatval($_POST['follow_buffer'])));
    // 图集公开 API 密钥保护（按班级存储）
    $galleryKeyEnabled = reqPost('gallery_api_enabled') === '1';
    $galleryApiKey = trim(reqPost('gallery_api_key'));
    if ($galleryKeyEnabled && (strlen($galleryApiKey) < 8 || strlen($galleryApiKey) > 128)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'API 密钥需为 8-128 位字符']);
        exit;
    }
    $settings['gallery_api_key_' . $classId] = $galleryKeyEnabled ? $galleryApiKey : '';
    // 图集视频小窗预览（按班级；'0'=关闭，列表里只显示首帧，点击才播放）
    if (isset($_POST['gallery_video_preview'])) {
        $settings['gallery_video_preview_' . $classId] = (reqPost('gallery_video_preview') === '1') ? '1' : '0';
    }
    // 展示大屏 token（按班级存储，用于带 token 链接免口令直达壁纸页）
    if (isset($_POST['display_token'])) {
        $displayToken = trim(reqPost('display_token'));
        if ($displayToken !== '' && !preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/D', $displayToken)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => '展示大屏 token 需为 8-64 位字母/数字/-_']);
            exit;
        }
        $settings['display_token_' . $classId] = $displayToken;
    }
    // 英文字体（按班级，仅影响英文显示；空=使用默认手写字体）
    if (isset($_POST['en_font'])) {
        $settings['font_' . $classId] = (reqPost('en_font') === 'andika') ? 'andika' : '';
    }
    // 作文默写方式：'1'=思维导图（默认） / '0'=中文
    if (isset($_POST['mindmap_mode'])) {
        $settings['mindmap_' . $classId] = (reqPost('mindmap_mode') === '0') ? '0' : '1';
    }
    // 音乐播放器地址（按班级；空=未配置，卡片会提示去设置）
    if (isset($_POST['music_url'])) {
        $musicUrl = trim(reqPost('music_url'));
        if ($musicUrl !== '' && music_normalize_url($musicUrl) === '') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => '音乐播放器地址必须是有效的 http/https 链接']);
            exit;
        }
        $settings['music_url_' . $classId] = music_normalize_url($musicUrl);
        // 清掉旧版键，避免清空后又被旧值回退出来
        unset($settings['folia_url_' . $classId]);
    }
    // 讲题白板快捷手势（按班级；非法值由 whiteboardNormalizeGestures 回退默认）
    if (isset($_POST['wb_gestures_present'])) {
        $settings['whiteboard_gestures_' . $classId] = whiteboardNormalizeGestures([
            'hands' => [
                '3' => reqPost('wb_hand_3'),
                '4' => reqPost('wb_hand_4'),
                '5' => reqPost('wb_hand_5'),
            ],
            'spread' => reqPost('wb_spread'),
            'longPress' => reqPost('wb_long_press') === '1',
            'longPressMs' => reqPost('wb_long_press_ms'),
        ]);
    }
    Database::saveSettings($settings);
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

// 听写参数按班级读取: 班级键 -> default_* 全局默认 -> 固定默认值
$defaultVolume = $settings['volume_' . $classId] ?? $settings['default_volume'] ?? 80;
$defaultInterval = $settings['interval_' . $classId] ?? $settings['default_interval'] ?? 5;
$defaultRepeat = $settings['repeat_' . $classId] ?? $settings['default_repeat'] ?? 1;
$defaultRepeatInterval = $settings['repeat_interval_' . $classId] ?? $settings['default_repeat_interval'] ?? 1;
// 跟读参数按班级读取（兼容旧版全局键作回退）
$followRepeat = $settings['follow_repeat_' . $classId] ?? $settings['follow_repeat'] ?? 1;
$followBuffer = $settings['follow_buffer_' . $classId] ?? $settings['follow_buffer'] ?? 0.5;
$galleryApiKey = (string)($settings['gallery_api_key_' . $classId] ?? '');
$galleryApiEnabled = $galleryApiKey !== '';
$galleryVideoPreview = ($settings['gallery_video_preview_' . $classId] ?? '1') !== '0';
$displayToken = (string)($settings['display_token_' . $classId] ?? '');
// 英文字体：''=默认手写字体 / 'andika'=教学字体（按班级，全局生效）
$enFont = (($settings['font_' . $classId] ?? '') === 'andika') ? 'andika' : '';
// 作文默写方式：思维导图（默认） / 中文
$mindmapMode = ($settings['mindmap_' . $classId] ?? '1') !== '0';
// 音乐播放器地址（按班级；空=未配置）
$classMusicUrl = music_get_class_url($classId);
// 讲题白板快捷手势（按班级共享）
$wbGestures = whiteboardGetGestures($classId);
$wbActions = [
    'wheel'  => '召唤轮盘',
    'eraser' => '临时橡皮（按住擦）',
    'undo'   => '撤销一步',
    'redo'   => '重做一步',
    'clear'  => '清空当前区域',
    'fit'    => '复位视图',
    'draft'  => '新建草稿',
    'figure' => '配图开 / 关',
    'none'   => '不做任何事',
];
// AI 与智能展示（只读状态；密钥绝不输出到班级页面）
$aiConfigured = AIClient::isConfigured($classId);
$aiRawCfg = is_array($settings['ai_' . $classId] ?? null) ? $settings['ai_' . $classId] : null;
$aiProviderLabel = $aiRawCfg && (($aiRawCfg['provider'] ?? '') === 'anthropic') ? 'Anthropic 协议' : 'OpenAI 兼容协议';
$aiModelName = $aiRawCfg ? trim((string)($aiRawCfg['model'] ?? '')) : '';
$aiVision = $aiConfigured ? AIClient::visionCapability($classId) : false; // true / false / null(未确认)
if (!$aiConfigured) {
    $aiVisionState = 'none';
    $aiVisionLabel = '未配置 AI';
} elseif ($aiVision === true) {
    $aiVisionState = 'yes';
    $aiVisionLabel = '支持图片识别';
} elseif ($aiVision === false) {
    $aiVisionState = 'no';
    $aiVisionLabel = '不支持图片识别（纯文本模型）';
} else {
    $aiVisionState = 'unknown';
    $aiVisionLabel = '未确认（可尝试，失败时会提示）';
}
$aiTextFeatures = [
    '功能主页 · 名言 AI 翻译',
    '知识库 · AI 智能补全 / 直译',
    '知识库 · 作文思维导图生成',
];
$aiVisionFeatures = [
    '讲题白板 · AI 识题',
    '作业 · 手写 AI 转文本',
    '饿了么 · 菜单 AI 识图',
];
?>
<?php $pageTitle = '设置'; require 'inc/head.php'; ?>
</head>
<body>
    <script>var CSRF_TOKEN='<?php echo $csrfToken; ?>';</script>
    <?php
    $backUrl = 'main.php?id=' . $classId;
    $className = $class['name'];
    $pageTitle = '设置';
    require 'inc/header.php';
    ?>
    <style>
        .ai-seg { display: flex; gap: 8px; flex-wrap: wrap; }
        .ai-seg-btn { flex: 1; min-width: 92px; padding: 8px 10px; border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); background: var(--white); cursor: pointer; font-family: var(--font-heading); font-size: 16px; color: var(--pencil); box-shadow: 2px 2px 0 var(--pencil); transition: transform .1s, box-shadow .1s; }
        .ai-seg-btn:hover { transform: translate(-1px, -1px); box-shadow: 3px 3px 0 var(--pencil); }
        .ai-seg-btn.active { background: var(--blue); color: #fff; border-color: var(--blue); box-shadow: 2px 2px 0 var(--pencil); }

        /* ===== 2.6.0：共享悬浮侧边栏（手绘风）+ 多级折叠菜单 ===== */
        .st-sidebar { flex-basis: 238px; width: 238px; }
        .st-sidebar .lw-side-title { justify-content: center; }
        .st-nav-list { display: flex; flex-direction: column; gap: 6px; }
        .st-main { min-width: 0; }
        /* 全局保存按钮：有未保存改动时高亮提醒 */
        .st-save-btn { width: 100%; font-size: 15px; padding: 8px 10px; }
        .st-save-btn.is-dirty {
            background: var(--post-it); color: var(--pencil);
            animation: stDirtyPulse 1.4s ease-in-out infinite;
        }
        .st-save-btn.is-dirty::after { content: ' ●'; color: var(--red); }
        @keyframes stDirtyPulse {
            0%, 100% { box-shadow: 2px 2px 0 var(--pencil); }
            50% { box-shadow: 4px 4px 0 var(--red); }
        }
        /* 模型列表行 */
        .ai-model-row {
            display: flex; align-items: center; gap: 8px; padding: 7px 10px;
            border-bottom: 1px solid var(--old-paper); cursor: pointer; font-size: 14px;
        }
        .ai-model-row:last-child { border-bottom: none; }
        .ai-model-row:hover { background: var(--old-paper); }
        .ai-model-row.is-selected { background: var(--post-it); }
        .ai-model-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-family: var(--font-mono, monospace); }
        .ai-vtag { flex-shrink: 0; font-size: 12px; padding: 1px 7px; border-radius: 999px; white-space: nowrap; }
        .ai-vtag.yes { background: #e3f4e8; color: #2d7a46; }
        .ai-vtag.no { background: #fbe6e4; color: #c0392b; }
        .ai-vtag.unknown { background: #eee9e0; color: #8f887e; }

        /* 分组切换：非当前分组隐藏（保留 DOM，保存逻辑不受影响） */
        .st-card.is-hidden { display: none; }

        /* ===== 2.7.0：AI 与智能展示 + 讲题白板快捷手势 ===== */
        .ai-status-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px; margin-bottom: 14px; }
        .ai-status-item { padding: 10px 12px; border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm); background: var(--white); }
        .ai-status-k { font-size: 13px; color: #8a8378; margin-bottom: 3px; }
        .ai-status-v { font-size: 16px; color: var(--pencil); line-height: 1.5; word-break: break-word; }
        .ai-feature-list { display: flex; flex-direction: column; gap: 6px; margin: 8px 0 14px; }
        .ai-feature-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 12px; border: 2px solid var(--old-paper); border-radius: var(--wobbly-sm); background: var(--white); font-size: 15px; color: var(--pencil); }
        .ai-feature-row.is-off { opacity: .62; }
        .ai-badge { flex: 0 0 auto; font-size: 13px; padding: 1px 8px; border-radius: 999px; border: 1.5px solid transparent; white-space: nowrap; }
        .ai-badge.yes { background: #e3f4e8; color: #2d7a46; border-color: #b7dfc3; }
        .ai-badge.no { background: #fbe6e4; color: #c0392b; border-color: #efc3bd; }
        .ai-badge.unknown { background: #eee9e0; color: #8f887e; border-color: #d8d1c5; }
        .wb-gesture-group { padding: 10px 12px; margin-bottom: 10px; border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm); background: var(--white); }
        .wb-gesture-row { display: flex; align-items: center; gap: 10px; padding: 7px 0; border-top: 2px dashed rgba(45,45,45,.12); }
        .wb-gesture-row:first-child { border-top: 0; }
        .wb-gesture-label { flex: 0 0 158px; font-size: 15px; color: var(--pencil); line-height: 1.4; }
        .wb-gesture-select { flex: 1; min-width: 0; height: 40px; padding: 4px 10px; border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); background: var(--white); font-family: var(--font-body); font-size: 16px; color: var(--pencil); }
        .wb-gesture-fixed { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 0; border-top: 2px dashed rgba(45,45,45,.12); font-size: 15px; color: #7d776f; }
        .wb-gesture-fixed:first-child { border-top: 0; }
        .wb-gesture-sub { margin-top: 8px; }
        .wb-gesture-sub.is-disabled { opacity: .45; pointer-events: none; }
        @media (max-width: 600px) {
            .wb-gesture-row { flex-wrap: wrap; }
            .wb-gesture-label { flex-basis: 100%; }
        }
        @media (max-width: 900px) {
            .st-sidebar { flex-basis: auto; width: 100%; }
        }
    </style>
    <div class="lw-split st-layout">
        <aside class="lw-side-panel st-sidebar" id="stSidebar" aria-label="设置分区">
          <div class="lw-side-title">设置</div>
          <!-- 2.6.0：全局唯一保存按钮；有未保存改动时高亮提醒 -->
          <button type="button" class="btn btn-primary st-save-btn" id="stSaveBtn" onclick="saveAllSettings()">保存设置</button>
          <details class="lw-side-group" open style="margin-top:10px;">
            <summary>功能分区</summary>
            <nav class="lw-side-children st-nav-list" id="stNavList">
              <button type="button" class="lw-side-btn st-nav is-active" data-group="basic">基础</button>
              <button type="button" class="lw-side-btn st-nav" data-group="dictation">默写与朗读</button>
              <button type="button" class="lw-side-btn st-nav" data-group="share">展示与分享</button>
              <button type="button" class="lw-side-btn st-nav" data-group="ai">AI与智能展示</button>
              <button type="button" class="lw-side-btn st-nav" data-group="whiteboard">讲题白板</button>
              <button type="button" class="lw-side-btn st-nav" data-group="other">其它</button>
            </nav>
          </details>
        </aside>
        <div class="lw-main-panel st-main" id="stMain">
        <div class="card mb-3 st-card" data-group="basic" style="border-color:var(--blue);">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 010 20 15.3 15.3 0 010-20z"/></svg>内网主网址
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                本服务运行在你的电脑上。已配置<b>内网穿透（公网网址）</b>时，同学在任何网络下都能用管理员提供的公网网址访问；同一局域网（WiFi）内的手机 / 其它电脑，也可用下面的内网地址：
            </div>
            <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;">
                <code class="tag" id="lanUrlText" style="flex:1;font-size:15px;word-break:break-all;"><?php echo htmlspecialchars(lw_lan_url(), ENT_QUOTES, 'UTF-8'); ?></code>
                <button type="button" class="btn btn-sm" onclick="copyLanUrl()" style="white-space:nowrap;">复制</button>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.8;">
                此地址仅在同一局域网内可用；通过<b>内网穿透</b>发布的公网网址不受此限制，请以管理员提供的公网网址为准，并把本班专属入口发给同学。
            </div>
            <div style="margin-top:10px;padding-top:10px;border-top:1.5px dashed var(--old-paper);">
                <b>本班专属入口：</b><code class="tag" id="classEntryText" style="word-break:break-all;"><?php echo htmlspecialchars('index.php?id=' . $classId, ENT_QUOTES, 'UTF-8'); ?></code>
                <button type="button" class="btn btn-sm" onclick="copyClassEntry()" style="margin-left:6px;white-space:nowrap;">复制入口</button>
                <div style="font-size:14px;color:#888;line-height:1.7;margin-top:6px;">2.5.0 起首页不再公开列出班级；同学请打开老师发布的专属入口（或输入班级编号 <code class="tag"><?php echo htmlspecialchars($classId, ENT_QUOTES, 'UTF-8'); ?></code>）并输入班级口令进入。</div>
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="basic">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><path d="M4 7V4h16v3"/><path d="M9 20h6"/><path d="M12 4v16"/></svg>显示字号（本机）
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                后排看不清时，可直接在这里放大全站字号与卡片（无需浏览器缩放）。三档即时生效，<b>仅保存在当前浏览器/设备</b>，不影响其他人；默认「大」。
            </div>
            <div class="ai-seg" id="fontSizeSeg">
                <button type="button" class="ai-seg-btn" data-value="standard">标准</button>
                <button type="button" class="ai-seg-btn" data-value="large">大（默认）</button>
                <button type="button" class="ai-seg-btn" data-value="xlarge">超大</button>
            </div>
            <div style="margin-top:10px;padding:10px 12px;border:2px dashed var(--old-paper);border-radius:var(--wobbly-sm);background:var(--white);text-align:center;">
                <div style="font-family:var(--font-heading);font-size:30px;color:var(--pencil);line-height:1.3;">language</div>
                <div style="font-size:20px;color:#555;">语言 · 示例预览</div>
            </div>
            <div style="font-size:13px;color:#8a8378;line-height:1.6;margin-top:10px;">提示：讲题白板为独立全屏画布，不随此处字号缩放（保持白板自己的固定尺寸与绘制坐标）。</div>
        </div>
        <div class="card mb-3 st-card" data-group="basic">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><polyline points="4 7 4 4 20 4 20 7"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="4" x2="12" y2="20"/></svg>英文字体（仅影响英文）
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                英文可在「默认手写字体」与更易辨认的教学字体 <b>Andika</b> 之间切换；<b>中文始终使用手写字体</b>。切换后点页底「保存设置」生效，本班全局生效。
            </div>
            <div class="ai-seg" id="enFontSeg">
                <button type="button" class="ai-seg-btn" data-value="default">默认手写字体</button>
                <button type="button" class="ai-seg-btn" data-value="andika">Andika（更清晰）</button>
            </div>
            <input type="hidden" id="enFont" value="<?php echo htmlspecialchars($enFont === 'andika' ? 'andika' : 'default', ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div class="card mb-3 st-card" data-group="basic">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><circle cx="12" cy="4" r="2"/><circle cx="5" cy="20" r="2"/><circle cx="19" cy="20" r="2"/><path d="M12 6v5M12 11l-6 7M12 11l6 7"/></svg>作文默写方式
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                默写作文时，学生看到的内容：<b>思维导图</b>（英文要点树，需该作文已生成导图；没有导图会自动回退中文）或<b>中文释义</b>。此设置对全班生效。
            </div>
            <div class="ai-seg" id="mindmapSeg">
                <button type="button" class="ai-seg-btn" data-value="1">思维导图</button>
                <button type="button" class="ai-seg-btn" data-value="0">中文</button>
            </div>
            <input type="hidden" id="mindmapMode" value="<?php echo $mindmapMode ? '1' : '0'; ?>">
        </div>
        <div class="card mb-3 st-card" data-group="dictation">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 010 14.14M15.54 8.46a5 5 0 010 7.07"/></svg>听写设置
            </div>
            <div class="mb-4">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">默认音量</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="volumeValue"><?php echo $defaultVolume; ?>%</span>
                </div>
                <input type="range" id="volumeSlider" min="0" max="100" value="<?php echo $defaultVolume; ?>" oninput="document.getElementById('volumeValue').textContent = this.value + '%'" style="accent-color:var(--blue);width:100%;">
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">默认单词间隔</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="intervalValue"><?php echo $defaultInterval; ?> 秒</span>
                </div>
                <input type="number" class="input" id="intervalInput" value="<?php echo $defaultInterval; ?>" min="1" max="20" step="0.5" oninput="document.getElementById('intervalValue').textContent = this.value + ' 秒'">
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="dictation">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>朗读设置
            </div>
            <div class="mb-4">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">单词朗读次数</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="repeatValue"><?php echo $defaultRepeat; ?> 次</span>
                </div>
                <input type="number" class="input" id="repeatInput" value="<?php echo $defaultRepeat; ?>" min="1" max="10" step="1" oninput="document.getElementById('repeatValue').textContent = this.value + ' 次'">
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">重复朗读间隔</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="repeatIntValue"><?php echo $defaultRepeatInterval; ?> 秒</span>
                </div>
                <input type="number" class="input" id="repeatIntInput" value="<?php echo $defaultRepeatInterval; ?>" min="0.5" max="5" step="0.5" oninput="document.getElementById('repeatIntValue').textContent = this.value + ' 秒'">
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="dictation">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>跟读设置
            </div>
            <div class="mb-4">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">每个单词朗读次数</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="followRepValue"><?php echo $followRepeat; ?> 次</span>
                </div>
                <input type="number" class="input" id="followRepInput" value="<?php echo $followRepeat; ?>" min="1" max="5" step="1" oninput="document.getElementById('followRepValue').textContent=this.value+' 次'">
            </div>
            <div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <span style="font-size:16px;color:var(--pencil);">缓冲时间（-0.5 到 5 秒）：停顿 = 音频时长 + 此值（负数提前，最短 0 秒）</span>
                    <span style="font-size:16px;color:var(--blue);font-weight:bold;" id="followBufValue"><?php echo $followBuffer; ?> 秒</span>
                </div>
                <input type="number" class="input" id="followBufInput" value="<?php echo $followBuffer; ?>" min="-0.5" max="5" step="0.5" oninput="document.getElementById('followBufValue').textContent = this.value + ' 秒'">
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="share">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>图集公开 API
            </div>
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
                <input type="checkbox" id="galleryApiEnabled" <?php echo $galleryApiEnabled ? 'checked' : ''; ?> style="width:18px;height:18px;accent-color:var(--red);cursor:pointer;">
                <label for="galleryApiEnabled" style="font-size:16px;color:var(--pencil);cursor:pointer;">启用 API 密钥保护</label>
            </div>
            <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;" id="galleryApiKeyRow">
                <input type="text" class="input" id="galleryApiKey" value="<?php echo htmlspecialchars($galleryApiKey, ENT_QUOTES, 'UTF-8'); ?>" placeholder="API 密钥（8-128 位字符）" maxlength="128" style="flex:1;">
                <button type="button" class="btn btn-sm" onclick="generateApiKey()" style="white-space:nowrap;">随机生成</button>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.8;">
                <div>调用方式：<code class="tag">gallery_api.php?class_id=<?php echo htmlspecialchars($classId); ?>&amp;apikey=你的密钥</code></div>
                <div id="galleryApiHint"><?php echo $galleryApiEnabled ? '已启用：调用图集 API 必须携带密钥，否则返回 403。' : '未启用：图集 API 关闭，任何请求都会被拒绝（配置密钥后才可调用）。'; ?></div>
                <div>接口每次随机返回一张图集图片及其描述，同一设备连续两次不会重复。</div>
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="share">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><rect x="2" y="4" width="20" height="16" rx="2"/><polygon points="10 9 15 12 10 15"/></svg>图集视频小窗预览
            </div>
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
                <input type="checkbox" id="galleryVideoPreview" <?php echo $galleryVideoPreview ? 'checked' : ''; ?> style="width:18px;height:18px;accent-color:var(--red);cursor:pointer;">
                <label for="galleryVideoPreview" style="font-size:16px;color:var(--pencil);cursor:pointer;">在图集列表中自动播放视频小窗预览</label>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.8;">
                关闭后：图集列表里的视频只显示首帧缩略图，点击进详情才播放；适合性能较弱的电脑/手机（减少同时解码导致的卡顿）。Web 与 APP 共用此开关。
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="share">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/></svg>展示大屏
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                配置后生成「带 token 的展示链接」：把该链接设为壁纸（如 Lively Wallpaper），无需键盘输入班级口令即可直达壁纸页。展示页只读展示数据，不涉及任何修改操作。
            </div>
            <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;">
                <input type="text" class="input" id="displayToken" value="<?php echo htmlspecialchars($displayToken, ENT_QUOTES, 'UTF-8'); ?>" placeholder="展示 token（8-64 位字母/数字/-_）" maxlength="64" style="flex:1;">
                <button type="button" class="btn btn-sm" onclick="generateDisplayToken()" style="white-space:nowrap;">随机生成</button>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.8;">
                <div>带 token 链接：<code class="tag" id="displayLinkText" style="word-break:break-all;"><?php echo htmlspecialchars('display.php?id=' . $classId . ($displayToken !== '' ? '&token=' . $displayToken : ''), ENT_QUOTES, 'UTF-8'); ?></code></div>
                <div style="margin-top:6px;"><button type="button" class="btn btn-sm btn-secondary" onclick="copyDisplayLink()" style="white-space:nowrap;">复制链接</button></div>
                <div id="displayTokenHint" style="margin-top:6px;"><?php echo $displayToken !== '' ? '已配置：该链接可免口令打开壁纸页。' : '未配置：展示页仍需班级口令验证。'; ?></div>
            </div>
        </div>
        <div class="card mb-3 st-card" data-group="share">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>音乐播放器地址（按班级）
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                每个班级单独设置一个音乐播放器地址。主界面点击「音乐播放器」后，会在新标签页打开并自动跳转到这个地址；未配置时，卡片会提示班级先来设置。
            </div>
            <input type="text" id="musicUrl" class="input" value="<?php echo htmlspecialchars($classMusicUrl, ENT_QUOTES, 'UTF-8'); ?>" placeholder="https://..." style="width:100%;">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:8px;">
                <button type="button" class="btn btn-sm" onclick="document.getElementById('musicUrl').value=''">清空（不启用）</button>
                <span style="font-size:14px;color:#888;line-height:1.6;">只接受 http/https 链接，最多 500 字符。</span>
            </div>
        </div>
        <!-- ===== 2.7.0：AI 与智能展示（只读状态 + 可用功能） ===== -->
        <div class="card mb-3 st-card" data-group="ai" style="border-color:var(--blue);">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <?php echo lwIcon('bot', 18); ?> AI 与智能展示
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:14px;">
                这里展示本班由管理员统一配置的 AI 状态，以及当前可以使用哪些 AI 功能。配置与密钥只能在管理员后台修改，班级页面不会显示密钥。
            </div>
            <div class="ai-status-grid">
                <div class="ai-status-item">
                    <div class="ai-status-k">AI 配置状态</div>
                    <div class="ai-status-v"><span class="ai-badge <?php echo $aiConfigured ? 'yes' : 'no'; ?>"><?php echo $aiConfigured ? '已配置' : '未配置'; ?></span></div>
                </div>
                <?php if ($aiConfigured): ?>
                <div class="ai-status-item">
                    <div class="ai-status-k">接口协议</div>
                    <div class="ai-status-v"><?php echo htmlspecialchars($aiProviderLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
                <div class="ai-status-item">
                    <div class="ai-status-k">模型名称</div>
                    <div class="ai-status-v" style="font-family:var(--font-mono, monospace);word-break:break-all;"><?php echo htmlspecialchars($aiModelName !== '' ? $aiModelName : '—', ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
                <?php endif; ?>
                <div class="ai-status-item">
                    <div class="ai-status-k">图片识别（视觉能力）</div>
                    <div class="ai-status-v"><span class="ai-badge <?php echo htmlspecialchars($aiVisionState, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($aiVisionLabel, ENT_QUOTES, 'UTF-8'); ?></span></div>
                </div>
            </div>
            <?php if (!$aiConfigured): ?>
            <div style="padding:10px 12px;margin-bottom:14px;border:2px dashed var(--old-paper);border-radius:var(--wobbly-sm);background:var(--white);font-size:14px;color:#7d776f;line-height:1.7;">
                本班尚未配置 AI：所有 AI 功能暂不可用。请联系管理员在「管理后台 → AI 配置」中填写接口地址、密钥与模型，并选择该模型是否支持图片识别。
            </div>
            <?php endif; ?>
            <div style="font-size:16px;font-weight:bold;color:var(--pencil);margin:6px 0 4px;">文字类 AI 功能</div>
            <div class="ai-feature-list">
                <?php foreach ($aiTextFeatures as $feat): ?>
                <div class="ai-feature-row<?php echo $aiConfigured ? '' : ' is-off'; ?>">
                    <span><?php echo htmlspecialchars($feat, ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="ai-badge <?php echo $aiConfigured ? 'yes' : 'no'; ?>"><?php echo $aiConfigured ? '可用' : '不可用 · 未配置 AI'; ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div style="font-size:16px;font-weight:bold;color:var(--pencil);margin:6px 0 4px;">图片识别类 AI 功能</div>
            <div class="ai-feature-list">
                <?php foreach ($aiVisionFeatures as $feat):
                    if (!$aiConfigured) { $cls = 'no'; $lbl = '不可用 · 未配置 AI'; $off = true; }
                    elseif ($aiVision === true) { $cls = 'yes'; $lbl = '可用'; $off = false; }
                    elseif ($aiVision === false) { $cls = 'no'; $lbl = '不可用 · 需视觉模型'; $off = true; }
                    else { $cls = 'unknown'; $lbl = '可尝试 · 视觉未确认'; $off = false; }
                ?>
                <div class="ai-feature-row<?php echo $off ? ' is-off' : ''; ?>">
                    <span><?php echo htmlspecialchars($feat, ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="ai-badge <?php echo $cls; ?>"><?php echo htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div style="font-size:13px;color:#8a8378;line-height:1.7;margin-top:4px;">
                APP 端的 AI 释义等功能同样使用本班 AI 配置。若需新增或更换模型，请联系管理员在「管理后台 → AI 配置」中操作。
            </div>
        </div>

        <!-- ===== 2.7.0：讲题白板 · 快捷手势（按班级共享，白板内不再提供设置弹窗） ===== -->
        <div class="card mb-3 st-card" data-group="whiteboard">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <?php echo lwIcon('whiteboard', 18); ?> 讲题白板 · 快捷手势
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                适合教室希沃白板触屏：单指书写 / 圈选，双指缩放平移（题目区双指上下滚动）为固定操作。3～5 根手指同时放下可指定快捷操作，按班级保存，本班所有设备生效；修改后点左侧「保存设置」。
            </div>
            <div class="wb-gesture-group">
                <div class="wb-gesture-fixed"><span><b>1 指</b> · 书写 / 圈选（用轮盘切换画笔、橡皮、选择）</span><span>固定</span></div>
                <div class="wb-gesture-fixed"><span><b>2 指</b> · 主画布 / 浮窗：捏合缩放、拖动平移；题目区：上下滚动题目</span><span>固定</span></div>
            </div>
            <div class="wb-gesture-group">
                <?php foreach (['3', '4', '5'] as $handN): ?>
                <div class="wb-gesture-row">
                    <label class="wb-gesture-label" for="wbHand<?php echo $handN; ?>"><b><?php echo $handN; ?> 指</b> 快捷操作</label>
                    <select id="wbHand<?php echo $handN; ?>" class="wb-gesture-select" onchange="markDirty()">
                        <?php foreach ($wbActions as $actVal => $actLabel): ?>
                        <option value="<?php echo htmlspecialchars($actVal, ENT_QUOTES, 'UTF-8'); ?>"<?php echo ($wbGestures['hands'][$handN] ?? '') === $actVal ? ' selected' : ''; ?>><?php echo htmlspecialchars($actLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endforeach; ?>
                <div class="wb-gesture-sub">
                    <div style="font-size:15px;color:var(--pencil);margin-bottom:8px;">落指判定灵敏度（同时落下的多根手指靠拢到什么程度才触发快捷操作）</div>
                    <div class="ai-seg" id="wbSpreadSeg">
                        <?php foreach (['0.35' => '紧凑', '0.5' => '标准', '0.7' => '宽松'] as $val => $lbl): ?>
                        <button type="button" class="ai-seg-btn<?php echo abs((float)$wbGestures['spread'] - (float)$val) < 0.001 ? ' active' : ''; ?>" data-value="<?php echo $val; ?>"><?php echo $lbl; ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="wbSpread" value="<?php echo htmlspecialchars((string)$wbGestures['spread'], ENT_QUOTES, 'UTF-8'); ?>">
                </div>
            </div>
            <div class="wb-gesture-group">
                <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;font-size:15px;color:var(--pencil);line-height:1.6;">
                    <input type="checkbox" id="wbLongPress"<?php echo !empty($wbGestures['longPress']) ? ' checked' : ''; ?> style="width:18px;height:18px;margin-top:3px;accent-color:var(--red);" onchange="onWbLongPressChange()">
                    <span><b>长按轮盘橡皮 = 清空当前区域</b><br><span style="color:#8a8378;font-size:14px;">按住轮盘上的「橡皮」，进度弧绕满整圈后清空（可撤销）</span></span>
                </label>
                <div class="wb-gesture-sub<?php echo empty($wbGestures['longPress']) ? ' is-disabled' : ''; ?>" id="wbLongPressMsWrap">
                    <div style="font-size:15px;color:var(--pencil);margin-bottom:8px;">长按时长</div>
                    <div class="ai-seg" id="wbLongPressMsSeg">
                        <?php foreach (['500' => '0.5 秒', '800' => '0.8 秒', '1200' => '1.2 秒'] as $val => $lbl): ?>
                        <button type="button" class="ai-seg-btn<?php echo (int)$wbGestures['longPressMs'] === (int)$val ? ' active' : ''; ?>" data-value="<?php echo $val; ?>"><?php echo $lbl; ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="wbLongPressMs" value="<?php echo (int)$wbGestures['longPressMs']; ?>">
                </div>
            </div>
            <div style="font-size:13px;color:#8a8378;line-height:1.7;">
                白板页面内不再提供设置弹窗；题目字号、画笔颜色 / 粗细、轮盘位置仍只保存在当前设备浏览器。AI 是否可用请到「AI与智能展示」查看。
            </div>
        </div>

        <div class="card mb-3 st-card" data-group="other" style="text-align:center;padding:18px;">
            <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
                <button onclick="try{localStorage.removeItem('guide_done')}catch(e){};showOkOverlayThen('main.php?id=<?php echo rawurlencode($classId); ?>')" class="btn btn-secondary" style="font-size:16px;">重新查看引导弹窗</button>
                <a href="help.php" class="btn btn-secondary" style="font-size:16px;text-decoration:none;display:inline-flex;align-items:center;gap:6px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 015.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg> 打开完整使用说明</a>
            </div>
  
            <div style="margin-top:12px;font-size:15px;color:#888;line-height:1.7;">AI 接口地址、密钥与模型已改为由<b>管理员后台 → AI 配置</b>按班级统一管理；如需启用或更换 AI，请联系管理员。</div>
        </div>
        <!-- 2.2.x：原底部保存按钮已移至左侧栏顶部（全局唯一） -->
        </div><!-- /st-main -->
    </div>
    <div class="toast" id="toast"></div>

    <script src="common.js?v=15"></script>
    <script>var speakRepeat = <?php echo $defaultRepeat; ?>;</script>
    <script>
        function copyClassEntry() {
            var cid = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var link = location.origin + location.pathname.replace(/[^/]*$/, '') + 'index.php?id=' + encodeURIComponent(cid);
            var done = function() { showToast('班级专属入口已复制：' + link, 'success'); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(link).then(done).catch(function() { showToast('复制失败，请手动复制：' + link, 'error'); });
            } else {
                var ta = document.createElement('textarea'); ta.value = link; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); done(); } catch (e) { showToast('复制失败，请手动复制：' + link, 'error'); }
                document.body.removeChild(ta);
            }
        }
        function generateApiKey() {
            const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
            const bytes = new Uint8Array(32);
            if (window.crypto && crypto.getRandomValues) crypto.getRandomValues(bytes);
            else { for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256); }
            let key = '';
            for (let i = 0; i < bytes.length; i++) key += chars[bytes[i] % chars.length];
            document.getElementById('galleryApiKey').value = key;
        }
        function updateGalleryApiHint() {
            const enabled = document.getElementById('galleryApiEnabled').checked;
            document.getElementById('galleryApiKeyRow').style.opacity = enabled ? '1' : '0.5';
            document.getElementById('galleryApiHint').textContent = enabled
                ? '已启用：调用图集 API 必须携带密钥，否则返回 403。'
                : '未启用：图集 API 关闭，任何请求都会被拒绝（配置密钥后才可调用）。';
        }
        document.getElementById('galleryApiEnabled').addEventListener('change', updateGalleryApiHint);
        updateGalleryApiHint();
        // ===== 展示大屏 token =====
        function generateDisplayToken() {
            const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
            const bytes = new Uint8Array(24);
            if (window.crypto && crypto.getRandomValues) crypto.getRandomValues(bytes);
            else { for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256); }
            let key = '';
            for (let i = 0; i < bytes.length; i++) key += chars[bytes[i] % chars.length];
            document.getElementById('displayToken').value = key;
            updateDisplayLink();
        }
        function updateDisplayLink() {
            const token = document.getElementById('displayToken').value.trim();
            const base = 'display.php?id=<?php echo $classId; ?>';
            document.getElementById('displayLinkText').textContent = token ? base + '&token=' + token : base;
            document.getElementById('displayTokenHint').textContent = token
                ? '已配置：该链接可免口令打开壁纸页。'
                : '未配置：展示页仍需班级口令验证。';
        }
        function copyDisplayLink() {
            const link = document.getElementById('displayLinkText').textContent.trim();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(location.origin + '/' + link).then(function() {
                    showToast('链接已复制', 'success');
                }).catch(function() { showToast('复制失败，请手动复制', 'error'); });
            } else {
                const ta = document.createElement('textarea');
                ta.value = location.origin + '/' + link;
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); showToast('链接已复制', 'success'); } catch(e) { showToast('复制失败，请手动复制', 'error'); }
                document.body.removeChild(ta);
            }
        }
        document.getElementById('displayToken').addEventListener('input', updateDisplayLink);
        // ===== 内网主网址 =====
        function copyLanUrl() {
            var url = document.getElementById('lanUrlText').textContent.trim();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(function() { showToast('内网地址已复制', 'success'); })
                    .catch(function() { showToast('复制失败，请手动复制', 'error'); });
            } else {
                var ta = document.createElement('textarea');
                ta.value = url; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); showToast('内网地址已复制', 'success'); } catch(e) { showToast('复制失败，请手动复制', 'error'); }
                document.body.removeChild(ta);
            }
        }
        // ===== 2.5.0 字号三档（本机 localStorage；即时生效） =====
        (function initFontSizeSeg() {
            var VALID = ['standard', 'large', 'xlarge'];
            function current() {
                var v = document.documentElement.getAttribute('data-font-size') || 'large';
                return VALID.indexOf(v) >= 0 ? v : 'large';
            }
            function sync() {
                var v = current();
                document.querySelectorAll('#fontSizeSeg .ai-seg-btn').forEach(function (b) {
                    b.classList.toggle('active', b.dataset.value === v);
                });
            }
            document.querySelectorAll('#fontSizeSeg .ai-seg-btn').forEach(function (b) {
                b.addEventListener('click', function () {
                    var v = this.dataset.value;
                    if (VALID.indexOf(v) < 0) v = 'large';
                    document.documentElement.setAttribute('data-font-size', v);
                    try { localStorage.setItem('lw_font_size', v); } catch (e) {}
                    sync();
                    showToast('字号已切换：' + this.textContent + '（仅本设备生效）', 'success');
                });
            });
            sync();
        })();
        // ===== 英文字体切换 =====
        function syncEnFontSeg() {
            var v = document.getElementById('enFont').value;
            document.querySelectorAll('#enFontSeg .ai-seg-btn').forEach(function(b) {
                b.classList.toggle('active', b.dataset.value === v);
            });
        }
        document.querySelectorAll('#enFontSeg .ai-seg-btn').forEach(function(b) {
            b.addEventListener('click', function() {
                document.getElementById('enFont').value = this.dataset.value;
                syncEnFontSeg();
            });
        });
        syncEnFontSeg();
        // ===== 作文默写方式 =====
        function syncMindmapSeg() {
            var v = document.getElementById('mindmapMode').value;
            document.querySelectorAll('#mindmapSeg .ai-seg-btn').forEach(function(b) {
                b.classList.toggle('active', b.dataset.value === v);
            });
        }
        document.querySelectorAll('#mindmapSeg .ai-seg-btn').forEach(function(b) {
            b.addEventListener('click', function() {
                document.getElementById('mindmapMode').value = this.dataset.value;
                syncMindmapSeg();
            });
        });
        syncMindmapSeg();
        function markDirty() {
            const b = document.getElementById('stSaveBtn');
            if (b && !b.classList.contains('is-dirty')) {
                b.classList.add('is-dirty');
                b.textContent = '保存修改';
            }
        }
        function clearDirty() {
            const b = document.getElementById('stSaveBtn');
            if (b) { b.classList.remove('is-dirty'); b.textContent = '保存设置'; }
        }
        async function saveAllSettings() {
            const btn = document.getElementById('stSaveBtn');
            if (btn) { btn.disabled = true; btn.textContent = '保存中…'; }
            try {
                const ok = await saveSettings(false);
                if (ok) clearDirty();
            } catch (e) {
                showToast('网络异常，请重试', 'error');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = btn.classList.contains('is-dirty') ? '保存修改' : '保存设置';
                }
            }
        }
        async function saveSettings(silent) {
            const fd = new FormData();
            fd.append('action', 'save_settings');
            fd.append('default_volume', document.getElementById('volumeSlider').value);
            fd.append('default_interval', document.getElementById('intervalInput').value);
            fd.append('default_repeat', document.getElementById('repeatInput').value);
            fd.append('default_repeat_interval', document.getElementById('repeatIntInput').value);
            fd.append('follow_repeat', document.getElementById('followRepInput').value);
            fd.append('follow_buffer', document.getElementById('followBufInput').value);
            fd.append('gallery_api_enabled', document.getElementById('galleryApiEnabled').checked ? '1' : '0');
            fd.append('gallery_api_key', document.getElementById('galleryApiKey').value.trim());
            fd.append('display_token', document.getElementById('displayToken').value.trim());
            fd.append('en_font', document.getElementById('enFont').value);
            fd.append('mindmap_mode', document.getElementById('mindmapMode').value);
            fd.append('music_url', document.getElementById('musicUrl').value.trim());
            fd.append('gallery_video_preview', document.getElementById('galleryVideoPreview').checked ? '1' : '0');
            fd.append('wb_gestures_present', '1');
            fd.append('wb_hand_3', document.getElementById('wbHand3').value);
            fd.append('wb_hand_4', document.getElementById('wbHand4').value);
            fd.append('wb_hand_5', document.getElementById('wbHand5').value);
            fd.append('wb_spread', document.getElementById('wbSpread').value);
            fd.append('wb_long_press', document.getElementById('wbLongPress').checked ? '1' : '0');
            fd.append('wb_long_press_ms', document.getElementById('wbLongPressMs').value);
            fd.append('csrf_token', CSRF_TOKEN);
            const d = await (await fetch('settings.php?id=<?php echo $classId; ?>', { method: 'POST', body: fd })).json();
            if (!d.success) {
                showToast(d.error || '保存失败', 'error');
                return false;
            }
            if (!silent) showToast('设置已保存', 'success');
            return true;
        }
        /* ===== 2.7.0：讲题白板快捷手势控件 ===== */
        function onWbLongPressChange() {
            var cb = document.getElementById('wbLongPress');
            var wrap = document.getElementById('wbLongPressMsWrap');
            if (wrap) wrap.classList.toggle('is-disabled', !(cb && cb.checked));
            markDirty();
        }
        (function initWbGestureControls() {
            function bindSeg(segId, hiddenId) {
                var seg = document.getElementById(segId);
                var hidden = document.getElementById(hiddenId);
                if (!seg || !hidden) return;
                seg.querySelectorAll('.ai-seg-btn').forEach(function(b) {
                    b.addEventListener('click', function() {
                        hidden.value = this.dataset.value;
                        seg.querySelectorAll('.ai-seg-btn').forEach(function(x) {
                            x.classList.toggle('active', x === b);
                        });
                        markDirty();
                    });
                });
            }
            bindSeg('wbSpreadSeg', 'wbSpread');
            bindSeg('wbLongPressMsSeg', 'wbLongPressMs');
        })();
        /* ===== 2.2：设置页侧边分区切换（常驻菜单，不跳页、不丢未保存内容） ===== */
        function applySettingsGroup(group) {
            const cards = document.querySelectorAll('.st-card');
            cards.forEach(function(c) {
                c.classList.toggle('is-hidden', c.getAttribute('data-group') !== group);
            });
            document.querySelectorAll('#stNavList .st-nav').forEach(function(b) {
                b.classList.toggle('is-active', b.getAttribute('data-group') === group);
            });
            try { history.replaceState(null, '', '#' + group); } catch (e) {}
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        document.querySelectorAll('#stNavList .st-nav').forEach(function(b) {
            b.addEventListener('click', function() {
                applySettingsGroup(this.getAttribute('data-group'));
            });
        });
        (function initSettingsGroup() {
            const hash = (location.hash || '').replace('#', '');
            const valid = ['basic', 'dictation', 'share', 'ai', 'whiteboard', 'other'];
            applySettingsGroup(valid.indexOf(hash) >= 0 ? hash : 'basic');
        })();

    </script>
</body>
</html>
