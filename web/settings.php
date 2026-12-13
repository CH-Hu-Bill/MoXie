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
$csrfToken = csrfToken(); // CSRF令牌，供前端POST使用
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];

// Check password protection
requireClassAuth($classId, $class);
$settings = Database::getSettings();

// ===== AI 设置（按班级，Web + APP 共用）=====
if (isset($_POST['action']) && $_POST['action'] === 'save_ai') {
    requireCsrf();
    header('Content-Type: application/json');
    $aiProvider = reqPost('ai_provider');
    if (!in_array($aiProvider, ['openai', 'anthropic'], true)) {
        unset($settings['ai_' . $classId]);
        Database::saveSettings($settings);
        echo json_encode(['success' => true]); exit;
    }
    $aiEndpoint = trim(reqPost('ai_endpoint'));
    $aiKey      = trim(reqPost('ai_api_key'));
    $aiModel    = trim(reqPost('ai_model'));
    if ($aiEndpoint === '' || $aiKey === '' || $aiModel === '') {
        echo json_encode(['success' => false, 'error' => '请填写完整的接口地址、API 密钥和模型名']); exit;
    }
    if (strlen($aiEndpoint) > 500 || strlen($aiKey) > 500 || strlen($aiModel) > 200) {
        echo json_encode(['success' => false, 'error' => '输入内容过长']); exit;
    }
    // 2.2.x：视觉能力存三态（yes/no/unknown）+ 来源，避免「探针误判后永久判死」。
    // 同时保留旧的 vision_supported 布尔字段，兼容 AIClient::visionCapability()。
    $vision = reqPost('ai_vision');
    if (!in_array($vision, ['yes', 'no', 'unknown'], true)) $vision = 'unknown';
    $visionSource = reqPost('ai_vision_source');
    if (!in_array($visionSource, ['provider', 'builtin', 'probe', 'manual'], true)) $visionSource = 'manual';
    $settings['ai_' . $classId] = [
        'provider' => $aiProvider,
        'endpoint' => $aiEndpoint,
        'api_key'  => $aiKey,
        'model'    => $aiModel,
        'vision'        => $vision,
        'vision_source' => $visionSource,
        // 兼容旧字段：yes→true / no→false / unknown→null（未确认时不阻塞功能）
        'vision_supported' => $vision === 'yes' ? true : ($vision === 'no' ? false : null),
    ];
    // 换模型/换服务商后旧的视觉能力结论不再可信，先清掉
    unset($settings['ai_vision_' . $classId]);
    Database::saveSettings($settings);

    // 保存后立刻探测一次多模态能力（作业手写板「AI 转文本」依赖它）
    require_once 'inc/api.php';
    $cfg = AIClient::getConfig($classId);
    $vision = ['checked' => false, 'supported' => null, 'message' => ''];
    if ($cfg !== null) {
        $det = AIClient::detectVisionConfig($cfg);
        if (!empty($det['success'])) {
            AIClient::saveVisionCapability($classId, !empty($det['supported']), $cfg['model']);
            $vision = [
                'checked' => true,
                'supported' => !empty($det['supported']),
                'message' => !empty($det['supported'])
                    ? '该模型支持图片识别，作业手写板「AI 转文本」可用'
                    : '该模型不支持图片识别，作业手写板「AI 转文本」将不可用（请换用 GPT-4o / Claude / Qwen-VL 等视觉模型）',
            ];
        } else {
            $vision = ['checked' => false, 'supported' => null, 'message' => '视觉能力检测未完成：' . (string)($det['error'] ?? '未知原因')];
        }
    }
    echo json_encode(['success' => true, 'vision' => $vision], JSON_UNESCAPED_UNICODE); exit;
}
// 2.2.x：获取模型列表（带密钥请求标准模型目录端点），返回模型 + 视觉能力三态
if (isset($_POST['action']) && $_POST['action'] === 'ai_models') {
    requireCsrf();
    header('Content-Type: application/json');
    require_once 'inc/api.php';
    $cfg = [
        'provider' => reqPost('ai_provider'),
        'endpoint' => trim(reqPost('ai_endpoint')),
        'api_key'  => trim(reqPost('ai_api_key')),
    ];
    if (!in_array($cfg['provider'], ['openai', 'anthropic'], true) || $cfg['endpoint'] === '' || $cfg['api_key'] === '') {
        echo json_encode(['success' => false, 'error' => '请先选择端点格式并填写接口地址与 API 密钥'], JSON_UNESCAPED_UNICODE); exit;
    }
    echo json_encode(AIClient::listModels($cfg), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
if (isset($_POST['action']) && $_POST['action'] === 'ai_test') {
    requireCsrf();
    header('Content-Type: application/json');
    require_once 'inc/api.php';
    $cfg = [
        'provider' => reqPost('ai_provider'),
        'endpoint' => trim(reqPost('ai_endpoint')),
        'api_key'  => trim(reqPost('ai_api_key')),
        'model'    => trim(reqPost('ai_model')),
    ];
    if (!in_array($cfg['provider'], ['openai', 'anthropic'], true)
        || $cfg['endpoint'] === '' || $cfg['api_key'] === '' || $cfg['model'] === '') {
        echo json_encode(['success' => false, 'error' => '请先完整填写格式、接口地址、密钥和模型名']); exit;
    }
    $cfg['endpoint'] = AIClient::normalizeEndpoint($cfg['provider'], $cfg['endpoint']);
    $res = AIClient::testConfig($cfg);
    if (empty($res['success'])) { echo json_encode($res); exit; }
    // 文本连通后再验一次视觉：能读出测试图里的 ABC123 才算支持多模态
    $det = AIClient::detectVisionConfig($cfg);
    $res['vision'] = [
        'checked' => !empty($det['success']),
        'supported' => !empty($det['supported']),
        'message' => !empty($det['success'])
            ? (!empty($det['supported'])
                ? '该模型支持图片识别（视觉），可用于手写作业转文本'
                : '该模型不支持图片识别：作业手写板的「AI 转文本」将不可用')
            : ('视觉检测未完成：' . (string)($det['error'] ?? '未知原因')),
    ];
    echo json_encode($res, JSON_UNESCAPED_UNICODE); exit;
}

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
$displayToken = (string)($settings['display_token_' . $classId] ?? '');
// AI 配置（按班级）
$aiCfg = $settings['ai_' . $classId] ?? null;
$aiProvider = (is_array($aiCfg) && in_array(($aiCfg['provider'] ?? ''), ['openai', 'anthropic'], true)) ? $aiCfg['provider'] : 'none';
$aiEndpoint = is_array($aiCfg) ? (string)($aiCfg['endpoint'] ?? '') : '';
$aiApiKey   = is_array($aiCfg) ? (string)($aiCfg['api_key'] ?? '') : '';
$aiModel    = is_array($aiCfg) ? (string)($aiCfg['model'] ?? '') : '';
// 2.2.x：视觉能力三态（yes/no/unknown）与来源；老数据没有该字段时按旧布尔字段回推
$aiVision = is_array($aiCfg) ? (string)($aiCfg['vision'] ?? '') : '';
$aiVisionSource = is_array($aiCfg) ? (string)($aiCfg['vision_source'] ?? '') : '';
if (!in_array($aiVision, ['yes', 'no', 'unknown'], true)) {
    $legacy = is_array($aiCfg) ? ($aiCfg['vision_supported'] ?? null) : null;
    $aiVision = $legacy === true ? 'yes' : ($legacy === false ? 'no' : 'unknown');
    if ($aiVisionSource === '') $aiVisionSource = 'probe';
}
// 视觉（多模态）能力：true=支持 / false=不支持 / null=还没检测过
require_once 'inc/api.php';
$aiVisionState = AIClient::isConfigured($classId) ? AIClient::visionCapability($classId) : null;
// 英文字体：''=默认手写字体 / 'andika'=教学字体（按班级，全局生效）
$enFont = (($settings['font_' . $classId] ?? '') === 'andika') ? 'andika' : '';
// 作文默写方式：思维导图（默认） / 中文
$mindmapMode = ($settings['mindmap_' . $classId] ?? '1') !== '0';
// 音乐播放器地址（按班级；空=未配置）
$classMusicUrl = music_get_class_url($classId);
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

        /* ===== 2.2：多级侧边常驻菜单 ===== */
        .st-layout {
            display: grid;
            grid-template-columns: 200px minmax(0, 1fr);
            gap: 22px;
            align-items: start;
        }
        .st-sidebar {
            position: sticky;
            top: 14px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 14px 12px;
            background: var(--white);
            border: 2.5px solid var(--pencil);
            border-radius: var(--wobbly);
            box-shadow: var(--shadow-sm);
        }
        .st-side-cap {
            font-family: var(--font-heading);
            font-size: 20px;
            color: var(--pencil);
            padding: 0 6px 8px;
            border-bottom: 2px dashed var(--old-paper);
        }
        .st-nav-list { display: flex; flex-direction: column; gap: 6px; }
        .st-nav {
            appearance: none;
            text-align: left;
            padding: 10px 12px;
            background: transparent;
            border: 2px solid transparent;
            border-radius: var(--wobbly-sm);
            font-family: var(--font-body);
            font-size: 17px;
            color: var(--pencil);
            cursor: pointer;
            transition: background .12s ease, border-color .12s ease, transform .1s ease;
        }
        .st-nav:hover { background: var(--old-paper); }
        .st-nav.is-active {
            background: var(--post-it);
            border-color: var(--pencil);
            box-shadow: 2px 2px 0 var(--pencil);
            font-weight: 700;
        }
        .st-nav.is-active::before { content: '▸ '; color: var(--red); }
        .st-side-tip { font-size: 12px; color: #a8a19a; line-height: 1.5; padding: 2px 6px; }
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

        /* 2.2.x：左菜单与右内容各自独立滚动（原来 sidebar 用 sticky，滚的是整个文档） */
        .content.is-split {
            overflow: hidden; flex: none;
            height: calc(100vh - 52px); max-height: calc(100vh - 52px); min-height: 0;
            padding: 0;
        }
        .content.is-split .st-layout { height: 100%; align-items: stretch; }
        .content.is-split .st-sidebar {
            position: static; overflow-y: auto; max-height: 100%;
            border-radius: 0; border-width: 0 2.5px 0 0; box-shadow: none;
        }
        .content.is-split .st-main { overflow-y: auto; max-height: 100%; padding: 16px 18px 28px; }
        @media (max-width: 880px) {
            /* 窄屏：菜单在上、内容在下，各自滚动会很难用 → 整页滚动 */
            .content.is-split { overflow-y: auto; height: auto; max-height: none; flex: 1; padding: 16px 12px; }
            .content.is-split .st-layout { height: auto; }
            .content.is-split .st-sidebar, .content.is-split .st-main { overflow: visible; max-height: none; padding: 0; }
            .content.is-split .st-sidebar { border-width: 2.5px; border-radius: var(--wobbly); box-shadow: var(--shadow-sm); }
        }
        /* 分组切换：非当前分组隐藏（保留 DOM，保存逻辑不受影响） */
        .st-card.is-hidden { display: none; }

        /* AI 视觉能力标记 */
        .ai-vision-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 14px;
            line-height: 1.4;
            border: 2px solid;
            margin-left: 6px;
            vertical-align: 1px;
        }
        .ai-vision-badge.ok { background: #f0fff4; border-color: #2e7d32; color: #2e7d32; }
        .ai-vision-badge.no { background: #fff5f5; border-color: var(--red); color: #c0392b; }
        .ai-vision-badge.unknown { background: var(--old-paper); border-color: #b9b2a8; color: #7b746b; }

        @media (max-width: 760px) {
            .st-layout { grid-template-columns: 1fr; }
            .st-sidebar { position: static; flex-direction: row; flex-wrap: wrap; align-items: center; }
            .st-nav-list { flex-direction: row; flex-wrap: wrap; }
            .st-side-cap, .st-side-tip { display: none; }
        }
    </style>
    <div class="content is-split">
      <div class="st-layout">
        <aside class="st-sidebar" id="stSidebar" aria-label="设置分区">
          <div class="st-side-cap">设置</div>
          <!-- 2.2.x：全局唯一保存按钮；有未保存改动时高亮提醒 -->
          <button type="button" class="btn btn-primary st-save-btn" id="stSaveBtn" onclick="saveAllSettings()">保存设置</button>
          <nav class="st-nav-list" id="stNavList">
            <button type="button" class="st-nav is-active" data-group="basic">基础</button>
            <button type="button" class="st-nav" data-group="dictation">默写与朗读</button>
            <button type="button" class="st-nav" data-group="ai">AI 与智能</button>
            <button type="button" class="st-nav" data-group="share">展示与分享</button>
            <button type="button" class="st-nav" data-group="other">其它</button>
          </nav>
          <div class="st-side-tip">左侧分区常驻，切换不跳页</div>
        </aside>
        <div class="st-main" id="stMain">
        <div class="card mb-3 st-card" data-group="basic" style="border-color:var(--blue);">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 010 20 15.3 15.3 0 010-20z"/></svg>内网主网址
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                本服务运行在你自己的电脑上。同一局域网（WiFi）内的手机 / 其它电脑，请用下面的地址访问：
            </div>
            <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;">
                <code class="tag" id="lanUrlText" style="flex:1;font-size:15px;word-break:break-all;"><?php echo htmlspecialchars(lw_lan_url(), ENT_QUOTES, 'UTF-8'); ?></code>
                <button type="button" class="btn btn-sm" onclick="copyLanUrl()" style="white-space:nowrap;">复制</button>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.8;">
                此地址仅在同一局域网内可用；如需在外网 / 外地访问，需要<b>内网穿透服务</b>，请联系运行本服务的管理员。
            </div>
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
                <div id="galleryApiHint"><?php echo $galleryApiEnabled ? '已启用：不带密钥访问将返回 403。' : '未启用：任何人不带密钥即可访问本班图集接口。'; ?></div>
                <div>接口每次随机返回一张图集图片及其描述，同一设备连续两次不会重复。</div>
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
        <div class="card mb-3 st-card" data-group="ai">
            <div style="font-size:18px;font-weight:bold;color:var(--pencil);margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--old-paper);">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--pencil)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg>AI 设置（本班级）
            </div>
            <div style="font-size:15px;color:#666;line-height:1.7;margin-bottom:12px;">
                配置后本班级的 AI 功能（智能补全、翻译等）使用该接口，仅对本班级生效，Web 与 APP 共用。
                <span id="aiVisionBadge" class="ai-vision-badge <?php echo $aiVisionState === true ? 'ok' : ($aiVisionState === false ? 'no' : 'unknown'); ?>">
                    <?php
                    if (!AIClient::isConfigured($classId)) {
                        echo '未配置 AI';
                    } elseif ($aiVisionState === true) {
                        echo '✓ 支持图片识别';
                    } elseif ($aiVisionState === false) {
                        echo '✕ 不支持图片识别';
                    } else {
                        echo '? 图片识别能力未检测';
                    }
                    ?>
                </span>
            </div>
            <div style="font-size:14px;color:#888;line-height:1.7;margin-bottom:12px;">
                作业手写板的「AI 转文本」需要模型支持<b>图片输入（多模态）</b>。建议流程：
                ① 填好接口地址和密钥 → ② 点「获取模型列表」→ ③ 选一个带「支持视觉」标签的模型 → ④ 点「测试连接」。
                能力来源依次为：服务商返回的能力字段 → 内置模型库 → 点「测试连接」时发测试图实测；都判断不了时由你手动指定。
            </div>
                <div class="mb-4">
                    <div style="font-size:16px;color:var(--pencil);margin-bottom:8px;">端点格式</div>
                    <div class="ai-seg" id="aiSeg">
                        <button type="button" class="ai-seg-btn" data-value="none">未配置</button>
                        <button type="button" class="ai-seg-btn" data-value="openai">OpenAI 兼容</button>
                        <button type="button" class="ai-seg-btn" data-value="anthropic">Anthropic</button>
                    </div>
                    <input type="hidden" id="aiProvider" value="<?php echo htmlspecialchars($aiProvider, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
            <div id="aiFields">
                <div class="mb-4">
                    <div style="font-size:16px;color:var(--pencil);margin-bottom:8px;">接口地址</div>
                    <input type="text" id="aiEndpoint" class="input" value="<?php echo htmlspecialchars($aiEndpoint, ENT_QUOTES, 'UTF-8'); ?>" placeholder="如 https://api.deepseek.com" style="width:100%;">
                    <div style="font-size:14px;color:#888;margin-top:6px;line-height:1.6;">可只填域名，自动补全 <code class="tag">/v1/chat/completions</code>；Anthropic 可填 <code class="tag">https://api.anthropic.com</code></div>
                </div>
                <div class="mb-4">
                    <div style="font-size:16px;color:var(--pencil);margin-bottom:8px;">API 密钥</div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="password" id="aiApiKey" class="input" value="<?php echo htmlspecialchars($aiApiKey, ENT_QUOTES, 'UTF-8'); ?>" placeholder="sk-..." style="flex:1;">
                        <button type="button" class="btn btn-sm" onclick="toggleAiKey()" id="aiKeyToggle" style="white-space:nowrap;">显示</button>
                    </div>
                </div>
                <div class="mb-4">
                    <div style="font-size:16px;color:var(--pencil);margin-bottom:8px;">模型名</div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="text" id="aiModel" class="input" value="<?php echo htmlspecialchars($aiModel, ENT_QUOTES, 'UTF-8'); ?>" placeholder="先获取列表再选，或直接手动填写" style="flex:1;min-width:0;">
                        <button type="button" class="btn btn-sm" onclick="loadModelList()" id="aiModelsBtn" style="white-space:nowrap;">获取模型列表</button>
                    </div>
                    <div id="aiModelList" style="display:none;margin-top:8px;max-height:240px;overflow-y:auto;border:2px solid var(--pencil);border-radius:var(--wobbly-sm);background:var(--white);"></div>
                    <div id="aiModelListHint" style="font-size:14px;color:#888;margin-top:6px;line-height:1.6;">列表获取失败也没关系，可以直接手动填写模型名。</div>
                </div>
                <div class="mb-4">
                    <div style="font-size:16px;color:var(--pencil);margin-bottom:8px;">图片识别能力（作业手写板「AI 转文本」依赖）</div>
                    <div class="ai-seg" id="aiVisionSeg">
                        <button type="button" class="ai-seg-btn" data-value="yes">支持</button>
                        <button type="button" class="ai-seg-btn" data-value="no">不支持</button>
                        <button type="button" class="ai-seg-btn" data-value="unknown">不确定</button>
                    </div>
                    <input type="hidden" id="aiVision" value="<?php echo htmlspecialchars($aiVision, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" id="aiVisionSource" value="<?php echo htmlspecialchars($aiVisionSource, ENT_QUOTES, 'UTF-8'); ?>">
                    <div id="aiVisionHint" style="font-size:14px;color:#888;margin-top:6px;line-height:1.6;"></div>
                </div>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <!-- 2.2.x：AI 分组只留「测试连接」；保存统一走左侧栏顶部的保存按钮 -->
                <button type="button" class="btn btn-secondary" onclick="testAiConnection()" id="aiTestBtn" style="font-size:16px;">测试连接</button>
            </div>
            <div id="aiHint" style="font-size:14px;color:#888;margin-top:10px;line-height:1.7;"></div>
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
        <div class="card mb-3 st-card" data-group="other" style="text-align:center;padding:18px;">
            <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
                <button onclick="try{localStorage.removeItem('guide_done')}catch(e){};showOkOverlayThen('main.php?id=<?php echo rawurlencode($classId); ?>')" class="btn btn-secondary" style="font-size:16px;">重新查看引导弹窗</button>
                <a href="help.php" class="btn btn-secondary" style="font-size:16px;text-decoration:none;display:inline-flex;align-items:center;gap:6px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 015.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg> 打开完整使用说明</a>
            </div>
        </div>
        <!-- 2.2.x：原底部保存按钮已移至左侧栏顶部（全局唯一） -->
        </div><!-- /st-main -->
      </div><!-- /st-layout -->
    </div>
    <div class="toast" id="toast"></div>

    <script src="common.js?v=15"></script>
    <script>var speakRepeat = <?php echo $defaultRepeat; ?>;</script>
    <script>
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
                ? '已启用：不带密钥访问将返回 403。'
                : '未启用：任何人不带密钥即可访问本班图集接口。';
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
            fd.append('csrf_token', CSRF_TOKEN);
            const d = await (await fetch('settings.php?id=<?php echo $classId; ?>', { method: 'POST', body: fd })).json();
            if (!d.success) {
                showToast(d.error || '保存失败', 'error');
                return false;
            }
            if (!silent) showToast('设置已保存', 'success');
            return true;
        }
        // ===== AI 设置 =====
        function updateAiHint() {
            const p = document.getElementById('aiProvider').value;
            const fields = document.getElementById('aiFields');
            fields.style.opacity = (p === 'none') ? '0.45' : '1';
            fields.style.pointerEvents = (p === 'none') ? 'none' : '';
            const hint = document.getElementById('aiHint');
            if (p === 'none') hint.textContent = '未配置：AI 相关功能将提示「AI 服务不可用」。';
            else if (p === 'openai') hint.textContent = 'OpenAI 兼容：请求发往 {接口地址}/v1/chat/completions，使用 Bearer 鉴权。';
            else hint.textContent = 'Anthropic：请求发往 {接口地址}/v1/messages，使用 x-api-key 鉴权。';
        }
        function toggleAiKey() {
            const inp = document.getElementById('aiApiKey');
            const btn = document.getElementById('aiKeyToggle');
            const show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            btn.textContent = show ? '隐藏' : '显示';
        }
        function aiPayload() {
            const fd = new FormData();
            fd.append('ai_provider', document.getElementById('aiProvider').value);
            fd.append('ai_endpoint', document.getElementById('aiEndpoint').value.trim());
            fd.append('ai_api_key', document.getElementById('aiApiKey').value.trim());
            fd.append('ai_model', document.getElementById('aiModel').value.trim());
            // 2.2.x：视觉能力三态一起提交（未确认时也允许保存，不阻塞功能）
            fd.append('ai_vision', document.getElementById('aiVision').value || 'unknown');
            fd.append('ai_vision_source', document.getElementById('aiVisionSource').value || 'manual');
            fd.append('csrf_token', CSRF_TOKEN);
            return fd;
        }

        // ---------- 2.2.x：模型列表 ----------
        function escHtml(str) {
            return String(str == null ? '' : str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        const VISION_TEXT = { yes: '支持视觉', no: '纯文本', unknown: '未确认' };

        async function loadModelList() {
            const btn = document.getElementById('aiModelsBtn');
            const box = document.getElementById('aiModelList');
            const hint = document.getElementById('aiModelListHint');
            btn.disabled = true; btn.textContent = '获取中…';
            box.style.display = 'none';
            try {
                const fd = aiPayload(); fd.append('action', 'ai_models');
                const d = await (await fetch('settings.php?id=<?php echo $classId; ?>', { method: 'POST', body: fd })).json();
                if (!d.success) {
                    hint.innerHTML = '⚠ ' + escHtml(d.error || '获取失败') + '。可以<b>手动填写模型名</b>，再手动指定下方「图片识别能力」。';
                    hint.style.color = '#c0392b';
                    showToast(d.error || '获取模型列表失败', 'error');
                    return;
                }
                renderModelList(d.models || []);
                hint.innerHTML = '共 ' + (d.models || []).length + ' 个模型。点击即可选中；标「未确认」的可先选，再点「测试连接」实测。';
                hint.style.color = '';
            } catch (e) {
                hint.innerHTML = '⚠ 网络异常，未能获取模型列表。可以<b>手动填写模型名</b>。';
                hint.style.color = '#c0392b';
                showToast('获取模型列表失败', 'error');
            } finally {
                btn.disabled = false; btn.textContent = '获取模型列表';
            }
        }

        function renderModelList(models) {
            const box = document.getElementById('aiModelList');
            if (!models.length) { box.style.display = 'none'; return; }
            const cur = document.getElementById('aiModel').value.trim();
            box.innerHTML = models.map(function (m) {
                const v = m.vision || 'unknown';
                const src = m.source === 'provider' ? '（服务商标注）' : (m.source === 'builtin' ? '（内置库）' : '');
                return '<div class="ai-model-row' + (m.id === cur ? ' is-selected' : '') + '"'
                    + ' data-id="' + escHtml(m.id) + '" data-vision="' + v + '" data-source="' + escHtml(m.source || '') + '"'
                    + ' onclick="selectModel(this)">'
                    + '<span class="ai-model-name" title="' + escHtml(m.id) + '">' + escHtml(m.id) + '</span>'
                    + '<span class="ai-vtag ' + v + '">' + VISION_TEXT[v] + escHtml(src) + '</span>'
                    + '</div>';
            }).join('');
            box.style.display = 'block';
        }

        function selectModel(row) {
            const id = row.getAttribute('data-id') || '';
            const v = row.getAttribute('data-vision') || 'unknown';
            const src = row.getAttribute('data-source') || 'builtin';
            document.getElementById('aiModel').value = id;
            setVision(v, src === 'provider' ? 'provider' : (src === 'builtin' ? 'builtin' : 'manual'));
            document.querySelectorAll('#aiModelList .ai-model-row').forEach(function (r) {
                r.classList.toggle('is-selected', r === row);
            });
            markDirty();
        }

        /** 设置视觉三态并刷新提示（source: provider/builtin/probe/manual） */
        function setVision(v, source) {
            if (!['yes', 'no', 'unknown'].includes(v)) v = 'unknown';
            document.getElementById('aiVision').value = v;
            document.getElementById('aiVisionSource').value = source || 'manual';
            document.querySelectorAll('#aiVisionSeg .ai-seg-btn').forEach(function (b) {
                b.classList.toggle('active', b.getAttribute('data-value') === v);
            });
            const hint = document.getElementById('aiVisionHint');
            if (v === 'yes') hint.innerHTML = '✓ 作业手写板的「AI 转文本」可用。';
            else if (v === 'no') hint.innerHTML = '✕ 该模型不支持图片输入，「AI 转文本」会被禁用。请换一个带「支持视觉」的模型。';
            else hint.innerHTML = '? 尚未确认。功能不会被禁用，但可能识别失败——可点「测试连接」实测后自动修正。';
        }

        // ---------- 2.2.x：全局保存（左侧栏唯一按钮） ----------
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
        // 监听主区内所有输入变化 → 脏标记
        (function bindDirtyWatch() {
            const main = document.getElementById('stMain');
            if (!main) return;
            ['input', 'change'].forEach(function (ev) {
                main.addEventListener(ev, function (e) {
                    if (e.target && (e.target.id === 'aiModel' || e.target.id === 'aiEndpoint' || e.target.id === 'aiApiKey')) markDirty();
                    else if (e.target && e.target.tagName) markDirty();
                }, true);
            });
        })();

        async function saveAllSettings() {
            const btn = document.getElementById('stSaveBtn');
            btn.disabled = true;
            const old = btn.textContent;
            btn.textContent = '保存中…';
            try {
                const ok1 = await saveSettings(true);
                const ok2 = await saveAiSettings(true);
                if (ok1 && ok2) {
                    showToast('设置已保存', 'success');
                    clearDirty();
                }
            } catch (e) {
                showToast('网络异常，请重试', 'error');
            } finally {
                btn.disabled = false;
                btn.textContent = document.getElementById('stSaveBtn').classList.contains('is-dirty') ? '保存修改' : '保存设置';
            }
        }
        async function saveAiSettings(silent) {
            try {
                const fd = aiPayload(); fd.append('action', 'save_ai');
                const d = await (await fetch('settings.php?id=<?php echo $classId; ?>', { method: 'POST', body: fd })).json();
                if (!d.success) {
                    showToast(d.error || 'AI 设置保存失败', 'error');
                    return false;
                }
                if (!silent) showToast('AI 设置已保存', 'success');
                return true;
            } catch (e) {
                showToast('AI 设置保存失败：网络异常', 'error');
                return false;
            }
        }
        async function testAiConnection() {
            const btn = document.getElementById('aiTestBtn');
            btn.disabled = true; btn.textContent = '测试中...';
            try {
                const fd = aiPayload(); fd.append('action', 'ai_test');
                const d = await (await fetch('settings.php?id=<?php echo $classId; ?>', { method: 'POST', body: fd })).json();
                if (d.success) {
                    showToast(d.message || '连接成功', 'success');
                    // 探针实测结果写入三态（source=probe），修正列表/内置库的判断
                    const v = d.vision || {};
                    if (v.checked) {
                        setVision(v.supported ? 'yes' : 'no', 'probe');
                        showToast(v.supported ? '实测：支持图片识别' : '实测：不支持图片识别', v.supported ? 'success' : 'error');
                        markDirty();
                    } else if (v.message) {
                        showToast(v.message, 'warn');
                    }
                }
                else showToast(d.error || '连接失败', 'error');
            } catch(e) { showToast('网络异常，请重试', 'error'); }
            btn.disabled = false; btn.textContent = '测试连接';
        }
        /** 渲染视觉能力检测结果：支持=绿标，不支持=红标并提醒，检测失败=灰标 */
        function applyVisionResult(v) {
            const el = document.getElementById('aiVisionBadge');
            if (!el || !v) return;
            el.classList.remove('ok', 'no', 'unknown');
            if (!v.checked) {
                el.classList.add('unknown');
                el.textContent = '? 图片识别能力未检测';
                if (v.message) showToast(v.message, 'warn');
                return;
            }
            if (v.supported) {
                el.classList.add('ok');
                el.textContent = '✓ 支持图片识别';
                showToast(v.message || '该模型支持图片识别', 'success');
            } else {
                el.classList.add('no');
                el.textContent = '✕ 不支持图片识别';
                // 单独再提示一次：这直接影响作业手写板能否用 AI 转文本
                showToast(v.message || '该模型不支持图片识别', 'error');
            }
        }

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
            const valid = ['basic', 'dictation', 'ai', 'share', 'other'];
            applySettingsGroup(valid.indexOf(hash) >= 0 ? hash : 'basic');
        })();

        function syncAiSeg() {
            const p = document.getElementById('aiProvider').value;
            document.querySelectorAll('#aiSeg .ai-seg-btn').forEach(function(b) {
                b.classList.toggle('active', b.dataset.value === p);
            });
        }
        // 视觉三态分段：点击即手动指定（source=manual）
        document.querySelectorAll('#aiVisionSeg .ai-seg-btn').forEach(function(b) {
            b.addEventListener('click', function() {
                setVision(this.getAttribute('data-value'), 'manual');
                markDirty();
            });
        });
        // 初始化视觉三态显示
        (function initVision() {
            const v = document.getElementById('aiVision');
            const src = document.getElementById('aiVisionSource');
            if (v) setVision(v.value || 'unknown', (src && src.value) || 'manual');
        })();
        document.querySelectorAll('#aiSeg .ai-seg-btn').forEach(function(b) {
            b.addEventListener('click', function() {
                document.getElementById('aiProvider').value = this.dataset.value;
                syncAiSeg();
                updateAiHint();
            });
        });
        syncAiSeg();
        updateAiHint();
    </script>
</body>
</html>
