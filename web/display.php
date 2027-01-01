<?php
/**
 * ============================================================
 * 壁纸展示大屏页（用于 Lively Wallpaper / 希沃大屏）
 * ============================================================
 *
 * 全屏壁纸展示：顶部公告跑马灯 + 今日默写单词大字海报 + 「好好学习 天天向上」标语。
 * 严格遵循 风格.md（暖纸底 / 手绘圆角 / 硬阴影）。
 *
 * 班级鉴权状态机:
 *   - 无 current_class_id cookie / 班级被删除  → 班级选择页
 *   - cookie 存在但口令已重置/过期/被篡改       → 该班口令弹窗
 *   - 班级无口令                              → 直接进入
 *   - 正常                                   → 渲染壁纸内容
 *
 * URL 参数:
 *   ?id={classId} — 指定班级直达
 *   ?token={token} — 展示大屏 token（在设置页配置），带正确 token 可免口令直达内容视图；
 *                    适用于 Lively Wallpaper 等无法输入键盘口令的壁纸场景。展示页只读。
 *   ?json=1       — 数据接口（供 60s 轮询，需同鉴权）
 *
 * 数据依赖:
 *   data/classes.json, data/classes/{id}/{tasks,words}.json,
 *   data/announcements.json, data/settings.json(display_bottom_margin, display_token_{classId})
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/ratelimit.php';
require_once 'inc/menu.php';

function displayBannerAnnouncement($classId) {
    try {
        $all = Database::getAnnouncements();
        $now = time();
        foreach ($all as $ann) {
            $s = strtotime((string)($ann['start_time'] ?? ''));
            $e = strtotime((string)($ann['end_time'] ?? ''));
            if ($s === false || $e === false || $s > $now || $e < $now) continue;
            if (!in_array('all', $ann['target_classes'] ?? []) && !in_array($classId, $ann['target_classes'] ?? [])) continue;
            if (!in_array('web', $ann['target_platforms'] ?? [])) continue;
            if (($ann['mode'] ?? 'banner') === 'fullscreen') continue;
            return $ann;
        }
    } catch (Throwable $e) {}
    return null;
}

/**
 * 最近任务选取优先级（2.4.0 修正）：
 *   未完成(pending) > 已完成(completed) > 任务日期(最近优先) > 创建时间(最近优先)。
 * 同一天有多个任务时取最后创建的那条（之前 pending 取最早创建，与「最近」相反）。
 */
function displayPickLatestTask($list) {
    $best = null;
    foreach ($list as $t) {
        if ($best === null) { $best = $t; continue; }
        $d = (string)($t['date'] ?? '');
        $bd = (string)($best['date'] ?? '');
        if ($d !== $bd) {
            if ($d > $bd) $best = $t;
            continue;
        }
        $c = (string)($t['created_at'] ?? '');
        $bc = (string)($best['created_at'] ?? '');
        if ($c > $bc) $best = $t;
    }
    return $best;
}

function displayRecentTaskWords($classId) {
    try {
        $empty = ['task' => null, 'words' => [], 'sentences' => [], 'essays' => []];
        $pending = []; $completed = [];
        foreach (Database::getTasks($classId) as $t) {
            $st = $t['status'] ?? '';
            if ($st === 'pending') $pending[] = $t;
            elseif ($st === 'completed') $completed[] = $t;
        }
        $best = displayPickLatestTask($pending);
        if ($best === null) $best = displayPickLatestTask($completed);
        if ($best === null) return $empty;

        $ids = array_values(array_unique(array_map('strval', $best['word_ids'] ?? [])));
        $byId = [];
        foreach (Database::getWords($classId) as $w) $byId[(string)$w['id']] = $w;
        $words = []; $sentences = []; $essays = [];
        foreach ($ids as $wid) {
            if (!isset($byId[$wid])) continue;
            $w = $byId[$wid];
            $t = $w['type'] ?? 'word';
            if (!in_array($t, ['word', 'sentence', 'essay'], true)) $t = 'word';
            $item = [
                'word' => (string)($w['word'] ?? ''),
                'meaning' => (string)($w['meaning'] ?? ''),
                'pos' => (string)($w['pos'] ?? ''),
                'type' => $t,
                'title' => (string)($w['title'] ?? ''),
            ];
            if ($t === 'sentence') $sentences[] = $item;
            elseif ($t === 'essay') $essays[] = $item;
            else $words[] = $item;
        }
        // 上限：单词 20（与任务创建一致），句子/作文各限量，避免大屏过载
        $words = array_slice($words, 0, 20);
        $sentences = array_slice($sentences, 0, 10);
        $essays = array_slice($essays, 0, 8);
        return [
            'task' => [
                'id' => (string)($best['id'] ?? ''),
                'date' => (string)($best['date'] ?? ''),
                'label' => (string)($best['label'] ?? ''),
                'status' => (string)($best['status'] ?? ''),
                'counts' => ['word' => count($words), 'sentence' => count($sentences), 'essay' => count($essays)],
            ],
            'words' => $words,
            'sentences' => $sentences,
            'essays' => $essays,
        ];
    } catch (Throwable $e) { return ['task' => null, 'words' => [], 'sentences' => [], 'essays' => []]; }
}

/** 日期转中文星期（如 2026-08-21 → 周五） */
function displayWeekdayCn($dateStr) {
    $ts = strtotime((string)$dateStr);
    if ($ts === false) return '';
    $map = ['日', '一', '二', '三', '四', '五', '六'];
    return $map[(int)date('w', $ts)];
}

/** 作业学科固定顺序与中文名（与 homework.php 保持一致） */
function displayHomeworkSubjects() {
    return [
        'chinese'   => '语文',
        'math'      => '数学',
        'english'   => '英语',
        'physics'   => '物理',
        'chemistry' => '化学',
        'biology'   => '生物',
        'other'     => '其他',
    ];
}

/**
 * 取某天的作业，按固定学科顺序返回。
 * 大屏只显示「当天」的作业；没有则返回空数组（前端显示占位）。
 */
function displayHomeworkOfDate($classId, $date) {
    try {
        $list = Database::getClassData($classId, 'homework');
        if (!is_array($list)) return [];
        $subjects = displayHomeworkSubjects();
        $bySubject = [];
        foreach ($list as $item) {
            if (!is_array($item)) continue;
            if ((string)($item['date'] ?? '') !== $date) continue;
            $subject = (string)($item['subject'] ?? 'other');
            if (!isset($subjects[$subject])) $subject = 'other';
            $content = trim((string)($item['content'] ?? ''));
            if ($content === '') continue;
            // 同科理论上一天只有一条；若历史数据有多条，取最后更新的
            $bySubject[$subject] = $content;
        }
        $out = [];
        foreach ($subjects as $key => $label) {
            if (!isset($bySubject[$key])) continue;
            $out[] = ['subject' => $key, 'label' => $label, 'content' => $bySubject[$key]];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** 当前大屏要展示的最近未来菜单（含星期） */
function displayMenuPayload($classId) {
    $m = menuNearestUpcoming(menuList($classId));
    if (is_array($m)) $m['weekday'] = menuWeekdayCn((string)$m['date']);
    return $m;
}

$classes = Database::getClasses();
$settings = Database::getSettings();
$bottomMargin = max(0, (int)($settings['display_bottom_margin'] ?? 48));

// 展示大屏 token 校验：带正确 token 的链接可免口令直达壁纸页（壁纸场景无法输入键盘口令）
// token 存于 settings.json 的 display_token_{classId}，可在班级设置页配置
function displayTokenValid($classId, $settings) {
    $token = trim(reqGet('token'));
    if ($token === '') return false;
    $expected = (string)($settings['display_token_' . $classId] ?? '');
    return $expected !== '' && hash_equals($expected, $token);
}

// 口令验证（复用 index.php 逻辑）
if (isset($_POST['action']) && $_POST['action'] === 'verify_class_password') {
    header('Content-Type: application/json');
    requireCsrf();
    $cid = (string)reqPost('class_id');
    $pw = (string)reqPost('password');
    if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $cid) || !isset($classes[$cid])) { echo json_encode(['success' => false, 'error' => '班级不存在']); exit; }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    list($allow, $retry) = RateLimiter::check('class_pw:' . $cid, $ip, 12, 300);
    if (!$allow) {
        echo json_encode(['success' => false, 'error' => '口令尝试过于频繁，请 ' . max(1, (int)$retry) . ' 秒后再试']);
        exit;
    }
    $hash = (string)($classes[$cid]['password_hash'] ?? '');
    if ($hash !== '' && password_verify((string)$pw, $hash)) {
        setClassAuthCookie($cid, $classes[$cid]['auth_version'] ?? 1);
        setSecureCookie('current_class_id', $cid, time() + 86400 * 365);
        echo json_encode(['success' => true]);
    } elseif ($hash === '') {
        echo json_encode(['success' => false, 'error' => '该班级尚未设置口令，请联系管理员重置口令']);
    } else {
        echo json_encode(['success' => false, 'error' => '口令错误']);
    }
    exit;
}

// 确定当前班级
$targetId = trim(reqGet('id'));
$cookieId = isset($_COOKIE['current_class_id']) && is_scalar($_COOKIE['current_class_id']) ? (string)$_COOKIE['current_class_id'] : '';
$classId = '';
if ($targetId !== '' && isset($classes[$targetId])) {
    $classId = $targetId;
} elseif ($cookieId !== '' && isset($classes[$cookieId])) {
    $classId = $cookieId;
}

// ?json=1 数据接口（轮询）
if (reqGet('json') === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        if ($classId === '' || !isset($classes[$classId])) {
            echo json_encode(['ok' => false, 'code' => 'class_not_found']);
            exit;
        }
        // token 校验通过视为已认证（供轮询时无口令 cookie 的场景）
        if (!isClassAuthenticated($classId, $classes[$classId]) && !displayTokenValid($classId, $settings)) {
            echo json_encode(['ok' => false, 'code' => 'need_auth']);
            exit;
        }
        echo json_encode([
            'ok' => true,
            'class_name' => (string)($classes[$classId]['name'] ?? ''),
            'announcement' => displayBannerAnnouncement($classId),
            'words' => displayRecentTaskWords($classId),
            'homework' => [
                'date' => date('Y-m-d'),
                'items' => displayHomeworkOfDate($classId, date('Y-m-d')),
            ],
            'menu' => displayMenuPayload($classId),
            'menu_pct' => (float)($settings['display_menu_pct_' . $classId] ?? 24),
            'menu_collapsed' => (($settings['display_menu_collapsed_' . $classId] ?? '0') === '1'),
            'bottom_margin' => $bottomMargin,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'code' => 'error', 'message' => '加载失败，请稍后重试']);
    }
    exit;
}

// 状态机判定
$view = 'selection';
$class = null;
if ($classId !== '' && isset($classes[$classId])) {
    $class = $classes[$classId];
    // 带正确 token 的链接：免口令直达内容视图。
    // 注意：不种 auth cookie —— token 只解锁"只读展示页"，不会授予同浏览器其他页面
    // （main.php/words.php 等可操作页面）任何权限。轮询由 display.js 透传 token。
    if (displayTokenValid($classId, $settings)) {
        $view = 'content';
    } elseif (isClassAuthenticated($classId, $class)) {
        $view = 'content';
        setSecureCookie('current_class_id', $classId, time() + 86400 * 365);
    } else {
        $view = 'password';
    }
}

// 各视图数据
$className = $view === 'content' ? (string)($class['name'] ?? '') : '';
$banner = $view === 'content' ? displayBannerAnnouncement($classId) : null;
$wordsData = $view === 'content' ? displayRecentTaskWords($classId) : ['task' => null, 'words' => [], 'sentences' => [], 'essays' => []];
$homeworkData = $view === 'content'
    ? ['date' => date('Y-m-d'), 'items' => displayHomeworkOfDate($classId, date('Y-m-d'))]
    : ['date' => date('Y-m-d'), 'items' => []];
$menuData = $view === 'content' && $classId !== '' ? displayMenuPayload($classId) : null;
$menuPct = 24.0;
$menuCollapsed = false;
if ($classId !== '') {
    $savedMenuPct = $settings['display_menu_pct_' . $classId] ?? null;
    // 2.6.3：菜单栏合理范围收紧为 20%~40%；旧版本/误拖留下的过窄值（如 15%）自动回到默认 24%
    if (is_numeric($savedMenuPct)) {
        $savedMenuPct = (float)$savedMenuPct;
        $menuPct = ($savedMenuPct >= 20 && $savedMenuPct <= 40) ? $savedMenuPct : 24.0;
    }
    $menuCollapsed = (($settings['display_menu_collapsed_' . $classId] ?? '0') === '1');
}

// 可拖拽分割线位置：按班级存服务端 settings（原来只存浏览器 localStorage，
// 换端口/换访问地址/壁纸重启都会丢，重启后位置就跑了）。
$leftPct = 33.333;
if ($classId !== '') {
    $savedPct = $settings['display_left_pct_' . $classId] ?? null;
    if (is_numeric($savedPct)) $leftPct = max(20, min(70, (float)$savedPct));
}

// 保存分割线位置（展示页拖拽结束调用）
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_layout') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $allowed = $classId !== ''
        && isset($classes[$classId])
        && (isClassAuthenticated($classId, $classes[$classId]) || displayTokenValid($classId, $settings));
    // 壁纸环境可能不保留会话 Cookie，CSRF 校验失败但 token 合法时也放行
    if (!$allowed || (!verifyCsrfToken($_POST['csrf_token'] ?? null) && !displayTokenValid($classId, $settings))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => '无权限或请求已过期']);
        exit;
    }
    $pct = isset($_POST['left_pct']) ? (float)$_POST['left_pct'] : null;
    $menuPctIn = isset($_POST['menu_pct']) ? (float)$_POST['menu_pct'] : null;
    $menuCollapsedIn = isset($_POST['menu_collapsed']) ? ((string)$_POST['menu_collapsed'] === '1') : null;
    if ($pct !== null && ($pct < 20 || $pct > 70)) {
        echo json_encode(['success' => false, 'error' => '位置超出范围']);
        exit;
    }
    if ($menuPctIn !== null && ($menuPctIn < 20 || $menuPctIn > 40)) {
        echo json_encode(['success' => false, 'error' => '菜单宽度超出范围']);
        exit;
    }
    Database::update('settings.json', function ($latest) use ($classId, $pct, $menuPctIn, $menuCollapsedIn) {
        if (!is_array($latest)) $latest = [];
        if ($pct !== null) $latest['display_left_pct_' . $classId] = round($pct, 1);
        if ($menuPctIn !== null) $latest['display_menu_pct_' . $classId] = round($menuPctIn, 1);
        if ($menuCollapsedIn !== null) $latest['display_menu_collapsed_' . $classId] = $menuCollapsedIn ? '1' : '0';
        return $latest;
    });
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

// 班级信息只回传当前目标班级（2.5.0 严格闭环：不得向匿名页面枚举全部班级）
$publicClasses = [];
if ($classId !== '' && isset($classes[$classId])) {
    $publicClasses[$classId] = [
        'id' => $classId,
        'name' => (string)($classes[$classId]['name'] ?? ''),
        'has_password' => !empty($classes[$classId]['password_hash']),
        'authenticated' => isClassAuthenticated($classId, $classes[$classId]),
    ];
}
$csrfToken = csrfToken();
$pageTitle = '展示大屏';
require 'inc/head.php';
?>
<link rel="stylesheet" href="display.css?v=18">
</head>
<body>
<script>
var CSRF_TOKEN='<?php echo $csrfToken; ?>';
var DISPLAY_VIEW='<?php echo $view; ?>';
var DISPLAY_CID='<?php echo $classId !== '' ? htmlspecialchars($classId, ENT_QUOTES, 'UTF-8') : ''; ?>';
var DISPLAY_CLASSES=<?php echo json_encode($publicClasses, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var DISPLAY_ANNOUNCEMENT=<?php echo json_encode($banner, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var DISPLAY_WORDS=<?php echo json_encode($wordsData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var DISPLAY_HOMEWORK=<?php echo json_encode($homeworkData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var DISPLAY_MENU=<?php echo json_encode($menuData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>

<div class="display-root<?php echo $menuCollapsed ? ' menu-collapsed' : ''; ?>" id="displayRoot" data-view="<?php echo $view; ?>" data-gallery-mode="motto"
     style="--bottom-margin:<?php echo (int)$bottomMargin; ?>px;--content-left:<?php echo $leftPct; ?>%;--menu-width:<?php echo $menuPct; ?>%">

  <!-- ===== 视图: 班级选择 ===== -->
  <div class="d-view d-select" data-view-name="selection">
    <div class="d-select-card">
      <h1 class="d-select-title">展示大屏</h1>
      <p class="d-select-sub">选择班级进入今日默写壁纸</p>
      <div class="d-class-list" id="classList">
        <?php if (empty($publicClasses)): ?>
          <div class="empty-state">还没有班级</div>
        <?php else: ?>
          <?php foreach ($publicClasses as $cid => $c): ?>
            <div class="card d-class-item" data-cid="<?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?>"
                 onclick="selectClass('<?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?>')">
              <span class="d-class-name"><?php echo htmlspecialchars($c['name']); ?></span>
              <span class="d-class-arrow">→</span>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ===== 视图: 壁纸内容 ===== -->
  <div class="d-view" data-view-name="content">
    <div class="d-divider" id="divider" title="拖动调整左侧空白" aria-hidden="true"></div>
    <div class="d-divider d-divider-menu" id="menuDivider" aria-hidden="true"></div>
    <button type="button" class="d-menu-handle" id="menuHandle" aria-expanded="true"
            aria-label="点击收起或展开菜单，按住拖动调整菜单宽度" title="点击收起/展开 · 拖动调整宽度">
      <span class="d-menu-handle-open">
        <span class="d-menu-handle-dots" aria-hidden="true">⋮⋮</span>
      </span>
      <span class="d-menu-handle-closed">
        <span class="d-menu-handle-title">菜单</span>
      </span>
    </button>
    <div class="d-content" id="contentWrap">
      <div class="d-topbar<?php echo $banner ? ' has-ann' : ''; ?>" id="dTopbar">
        <span class="d-classname" id="dClassName"><?php echo htmlspecialchars($className); ?></span>
        <!-- 公告：有公告时占据中间；无公告时隐藏，切换栏居中（与其它页面顶部栏布局一致） -->
        <div class="d-marquee" id="dMarquee" style="color:<?php echo $banner ? htmlspecialchars((string)($banner['color'] ?? '#ff4d4d'), ENT_QUOTES, 'UTF-8') : 'var(--red)'; ?>"
             data-content="<?php echo htmlspecialchars((string)($banner['content'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
          <div class="d-marquee-track" id="dMarqueeTrack">
            <?php if ($banner): ?>
              <span class="d-marquee-text"><?php echo htmlspecialchars((string)$banner['content']); ?></span>
            <?php endif; ?>
          </div>
        </div>
        <div class="d-switch" id="dSwitch" role="tablist" aria-label="显示内容切换">
          <button type="button" class="d-switch-btn" data-mode="homework" role="tab" aria-selected="false" onclick="switchDisplayMode('homework')">今日作业</button>
          <button type="button" class="d-switch-btn is-active" data-mode="task" role="tab" aria-selected="true" onclick="switchDisplayMode('task')">最近任务</button>
        </div>
      </div>

      <div class="d-words" id="dWords">
        <div class="d-words-header">
          <span class="d-words-title">最近默写</span>
          <?php if (!empty($wordsData['task']['date'])): ?>
            <span class="d-words-date"><?php echo htmlspecialchars((string)$wordsData['task']['date']); ?> 周<?php echo htmlspecialchars(displayWeekdayCn((string)$wordsData['task']['date'])); ?></span>
          <?php endif; ?>
          <?php if (!empty($wordsData['task']['label'])): ?>
            <span class="d-words-tag"><?php echo htmlspecialchars((string)$wordsData['task']['label']); ?></span>
          <?php endif; ?>
        </div>
        <?php if (empty($wordsData['words']) && empty($wordsData['sentences']) && empty($wordsData['essays'])): ?>
          <div class="d-placeholder">最近暂无默写任务</div>
        <?php else: ?>
          <?php if (!empty($wordsData['words'])): ?>
          <div class="d-word-grid">
            <?php foreach ($wordsData['words'] as $w): ?>
              <?php $wordKey = 'word|' . $w['word'] . '|' . $w['meaning'] . '|' . $w['pos'] . '|' . ($w['title'] ?? ''); ?>
              <div class="d-word" data-key="<?php echo htmlspecialchars($wordKey, ENT_QUOTES, 'UTF-8'); ?>">
                <?php /* 2.2.x：词性独立成行，与 display.js 的 renderWords 保持一致。
                         之前 PHP 首屏把词性塞进 main 内，textContent 变成「单词+词性」，
                         字号测量与跑马灯检测都被词性污染（表现为单词偏小）。 */ ?>
                <?php if ($w['pos'] !== ''): ?><div class="d-word-pos-row"><span class="d-word-pos"><?php echo htmlspecialchars($w['pos']); ?></span></div><?php endif; ?>
                <div class="d-word-main"><span class="d-word-scroll"><?php echo htmlspecialchars($w['word']); ?></span></div>
                <?php if ($w['meaning'] !== ''): ?><div class="d-word-mean"><span class="d-word-scroll"><?php echo htmlspecialchars($w['meaning']); ?></span></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
          <?php if (!empty($wordsData['sentences'])): ?>
          <div class="d-lines">
            <?php foreach ($wordsData['sentences'] as $s): ?>
              <?php $sentKey = 'sentence|' . $s['word'] . '|' . $s['meaning'] . '|' . ($s['pos'] ?? '') . '|' . ($s['title'] ?? ''); ?>
              <div class="d-line" data-key="<?php echo htmlspecialchars($sentKey, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="d-line-en"><span class="d-line-scroll"><?php echo htmlspecialchars($s['word']); ?></span></div>
                <?php if ($s['meaning'] !== ''): ?><div class="d-line-zh"><?php echo htmlspecialchars($s['meaning']); ?></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
          <?php if (!empty($wordsData['essays'])): ?>
          <div class="d-essays">
            <?php foreach ($wordsData['essays'] as $e): ?>
              <?php $essayKey = 'essay|' . $e['word'] . '|' . $e['meaning'] . '|' . ($e['pos'] ?? '') . '|' . ($e['title'] ?? ''); ?>
              <div class="d-essay" data-key="<?php echo htmlspecialchars($essayKey, ENT_QUOTES, 'UTF-8'); ?>">
                <?php if ($e['title'] !== ''): ?><div class="d-essay-title"><?php echo htmlspecialchars($e['title']); ?></div><?php endif; ?>
                <div class="d-essay-en"><?php echo nl2br(htmlspecialchars($e['word'])); ?></div>
                <?php if ($e['meaning'] !== ''): ?><div class="d-essay-zh"><?php echo nl2br(htmlspecialchars($e['meaning'])); ?></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <!-- 作业视图：当天作业按学科横条展示（原来「好好学习 天天向上」的位置）。
           与「最近任务」互斥显示，由顶部切换栏控制。 -->
      <div class="d-homework" id="dHomework" style="display:none;">
        <div class="d-homework-list" id="dHomeworkList">
          <?php if (empty($homeworkData['items'])): ?>
            <div class="d-placeholder">今天还没有布置作业</div>
          <?php else: ?>
            <?php foreach ($homeworkData['items'] as $hw): ?>
              <div class="d-hw-row" data-subject="<?php echo htmlspecialchars((string)$hw['subject'], ENT_QUOTES, 'UTF-8'); ?>">
                <div class="d-hw-subject"><?php echo htmlspecialchars($hw['label']); ?></div>
                <div class="d-hw-content"><span class="d-hw-scroll"><?php echo htmlspecialchars($hw['content']); ?></span></div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <aside class="d-menu-pane" id="dMenuPane" aria-label="最近菜单">
      <div class="d-menu-head">
        <div class="d-menu-title">🍚 饿了么</div>
      </div>
      <div class="d-menu-body" id="dMenuBody">
        <?php if (!$menuData): ?>
          <div class="d-placeholder">暂无菜单安排</div>
        <?php else: ?>
          <div class="d-menu-meta"><span class="d-menu-date"><?php echo htmlspecialchars((string)$menuData['date']); ?> 周<?php echo htmlspecialchars((string)$menuData['weekday']); ?></span><span class="d-menu-time"><?php echo htmlspecialchars((string)$menuData['time']); ?><?php if ($menuData['meal'] !== ''): ?> · <?php echo htmlspecialchars((string)$menuData['meal']); ?><?php endif; ?></span></div>
          <div class="d-menu-dishes" id="dMenuDishes">
            <div class="d-menu-track" id="dMenuTrack">
              <?php foreach ($menuData['dishes'] as $dish): ?><div class="d-menu-dish"><?php echo htmlspecialchars((string)$dish); ?></div><?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </aside>
  </div>
</div>

<!-- 口令弹窗 -->
<div class="d-modal" id="pwModal">
  <div class="d-modal-content">
    <div class="modal-title">班级口令</div>
    <p style="text-align:center;color:var(--pencil);margin-bottom:12px;opacity:0.7;" id="pwClassName"></p>
    <input type="password" id="pwInput" class="input" placeholder="请输入班级口令" autocomplete="current-password"
           onkeydown="if(event.key==='Enter')submitPassword()" style="margin-bottom:8px;">
    <div style="color:var(--red);font-size:15px;text-align:center;margin-top:8px;min-height:18px;" id="pwError"></div>
    <div class="modal-btns">
      <!-- 壁纸大屏无取消按钮：避免退出后落在空白界面；口令输错需重输或刷新页面重新验证 -->
      <button type="button" class="submit" onclick="submitPassword()" style="width:100%;">确认</button>
    </div>
  </div>
</div>

<script>
(function() {
    var d = document.documentElement;
    // 需要验证口令时自动弹窗（口令已重置 / cookie 失效）
    if (DISPLAY_VIEW === 'password') {
        setTimeout(function() {
            var cid = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            showPw(cid, true);
        }, 400);
    }
})();
</script>
<script src="common.js?v=15"></script>
<script src="display.js?v=28"></script>
</body>
</html>
