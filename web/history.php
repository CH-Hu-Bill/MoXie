<?php
/**
 * ============================================================
 * 历史记录页面
 * ============================================================
 *
 * 左侧: 历史任务列表 (按日期倒序，已完成/已取消)
 * 右侧: 选中任务的单词详情 + 重新创建按钮
 *
 * 重新创建任务: 将任务中的单词ID存入 localStorage → 跳转到 words.php
 * words.php 会自动勾选这些单词，用户可直接创建新任务
 *
 * URL 参数:
 *   ?id={classId}       — 班级ID (必填)
 *   ?task_id={taskId}   — 选中查看的任务 (可选)
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
$csrfToken = csrfToken(); // CSRF令牌，供前端使用
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];

// Check password protection
requireClassAuth($classId, $class);
$words = Database::getWords($classId);
$tasks = Database::getTasks($classId);
$settings = Database::getSettings();
$highlightId = reqGet('highlight');
$searchQ = trim(reqGet('search'));

// 全球发音 — 拉取某单词的发音列表（只读，班级口令会话内）
if (isset($_POST['action']) && $_POST['action'] === 'pron_list') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $pronWordId = $_POST['word_id'] ?? '';
    if (!is_string($pronWordId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $pronWordId)) {
        echo json_encode(['success' => false, 'error' => '参数无效']); exit;
    }
    $pron = Database::getClassData($classId, 'pronunciations');
    $pronItems = [];
    $pronWordData = (is_array($pron) && isset($pron[$pronWordId]) && is_array($pron[$pronWordId])) ? $pron[$pronWordId] : [];
    foreach ($pronWordData as $pronUid => $p) {
        if (!is_array($p) || empty($p['file'])) continue;
        if (!is_file(Database::getClassDir($classId) . '/pronunciations/' . $pronWordId . '/' . $p['file'])) continue;
        $pronItems[] = [
            'name' => (string)($p['name'] ?? '同学'),
            'duration' => (float)($p['duration'] ?? 0),
            'uploaded_at' => (string)($p['uploaded_at'] ?? ''),
            'url' => lwMediaUrl($classId, (string)$p['file'], 'pron', (string)$pronWordId),
        ];
    }
    echo json_encode(['success' => true, 'items' => $pronItems], JSON_UNESCAPED_UNICODE);
    exit;
}

// Auto-cancel expired tasks
$tasks = Database::autoCancelExpiredTasks($classId);
$today = date('Y-m-d');

// 2.5.0：历史任务归属日期由「最后操作时间」决定（完成/取消时间），
// 旧数据没有操作时间时回退任务日期；展示上时间显示「未知」，不伪造 00:00。
// 自动取消（到期取消）单独识别，状态显示「到日期自动取消」。
$taskMeta = function (array $t): array { return Database::taskOpMeta($t); };
$historyOpDate = function (array $t) use ($taskMeta): string { return $taskMeta($t)['op_date']; };

$completedTasks = array_filter($tasks, function($t) use ($searchQ, $words, $taskMeta, $today) {
    if (($t['status'] ?? '') !== 'completed' && ($t['status'] ?? '') !== 'cancelled') return false;
    // 2.6.0：历史记录包含今天（今日已完成/已取消任务需要正常显示）；未来日期不显示
    $m = $taskMeta($t);
    if ($m['op_date'] === '' || $m['op_date'] > $today) return false;
    if ($searchQ === '') return true;
    static $wmap = null; if ($wmap === null) { $wmap = []; foreach ($words as $w) $wmap[(string)$w['id']] = $w; }
    foreach (($t['word_ids'] ?? []) as $wid) {
        if (isset($wmap[$wid]) && (mb_stripos($wmap[$wid]['word'], $searchQ) !== false || mb_stripos($wmap[$wid]['meaning'], $searchQ) !== false)) return true;
    }
    return false;
});
usort($completedTasks, function($a, $b) use ($taskMeta) {
    $ma = $taskMeta($a); $mb = $taskMeta($b);
    $ka = ($ma['op_at'] !== '' ? $ma['op_at'] : ($ma['op_date'] . ' 00:00:00'));
    $kb = ($mb['op_at'] !== '' ? $mb['op_at'] : ($mb['op_date'] . ' 00:00:00'));
    return strcmp($kb, $ka);
});
$selectedTaskId = reqGet('task_id');
$selectedTask = null;
if ($selectedTaskId && isset($tasks[$selectedTaskId])) { $selectedTask = $tasks[$selectedTaskId]; }

// ===== 2.2：任务查看改为「日历选日期 → 选任务 → 看内容」 =====
// 按「最后操作日期」分组（同一日期可能有多个任务：不同标签 / 已完成或已取消）
$tasksByDate = [];
foreach ($completedTasks as $t) {
    $d = $historyOpDate($t);
    if ($d === '') continue;
    $tasksByDate[$d][] = $t;
}
krsort($tasksByDate);

// 当前选中日期：优先 ?date=，其次由 ?task_id= 反推（兼容旧链接）
$selectedDate = reqGet('date');
if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $selectedDate)) $selectedDate = '';
if ($selectedDate === '' && $selectedTask !== null) $selectedDate = $historyOpDate($selectedTask);
if ($selectedDate !== '' && ($selectedDate > $today || !isset($tasksByDate[$selectedDate]))) $selectedDate = '';

// 日历所在月份：?month=YYYY-MM，否则跟随选中日期 / 当月
$calMonth = reqGet('month');
if (!preg_match('/\A\d{4}-\d{2}\z/', $calMonth)) {
    $calMonth = $selectedDate !== '' ? substr($selectedDate, 0, 7) : date('Y-m');
}
$calFirst = strtotime($calMonth . '-01');
if ($calFirst === false) { $calMonth = date('Y-m'); $calFirst = strtotime($calMonth . '-01'); }
$calDaysInMonth = (int)date('t', $calFirst);
$calLead = ((int)date('w', $calFirst) + 6) % 7; // 周一为第一列
$calPrev = date('Y-m', strtotime($calMonth . '-01 -1 month'));
$calNext = date('Y-m', strtotime($calMonth . '-01 +1 month'));
$dayTasks = $selectedDate !== '' ? ($tasksByDate[$selectedDate] ?? []) : [];
$wordMap = [];
foreach ($words as $w) { $wordMap[$w['id']] = $w; }

// 选中任务按类型分组（旧数据缺省 word）
$hWordItems = []; $hSentenceItems = []; $hEssayItems = [];
if ($selectedTask) {
    foreach (($selectedTask['word_ids'] ?? []) as $wid) {
        if (!isset($wordMap[$wid])) continue;
        $w = $wordMap[$wid];
        $t = $w['type'] ?? 'word';
        if (!in_array($t, ['word', 'sentence', 'essay'], true)) $t = 'word';
        if ($t === 'sentence') $hSentenceItems[] = $w;
        elseif ($t === 'essay') $hEssayItems[] = $w;
        else $hWordItems[] = $w;
    }
}
?>
<?php $pageTitle = '默写记录'; require 'inc/head.php'; ?>
<body>
    <script>var CSRF_TOKEN='<?php echo $csrfToken; ?>';</script>
    <?php
    $backUrl = 'main.php?id=' . $classId;
    $className = $class['name'];
    $pageTitle = '默写记录';
    require 'inc/header.php';
    ?>
    <style>
        /* ===== 2.2：任务查看页的日历（复用史记月历的视觉语言） ===== */
        .hist-side { width: 300px; display: flex; flex-direction: column; }
        /* 2.2.x：侧栏是 flex 列容器，子项默认会被压缩 → 内容多时任务卡被压扁、
           名称与日期/状态重叠。必须禁止收缩。 */
        .hist-side > * { flex-shrink: 0; }
        .hist-cal { padding: 12px 12px 10px; border-bottom: 2px solid var(--pencil); flex-shrink: 0; }
        .hist-cal-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
        .hist-cal-title { font-family: var(--font-heading); font-size: 17px; color: var(--pencil); }
        .hist-cal-nav {
            width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center;
            border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); background: var(--white);
            color: var(--pencil); text-decoration: none; font-size: 19px; line-height: 1; flex-shrink: 0;
        }
        .hist-cal-nav:hover { background: var(--post-it); }
        .hist-cal-week { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; margin-bottom: 3px; }
        .hist-cal-week span { text-align: center; font-size: 12px; color: #a49d94; }
        .hist-cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
        .hist-day {
            position: relative; aspect-ratio: 1 / 1;
            display: flex; align-items: center; justify-content: center;
            font-family: var(--font-body); font-size: 15px; color: var(--pencil);
            border: 1.5px solid transparent; border-radius: var(--wobbly-sm);
            text-decoration: none; cursor: default;
        }
        .hist-day.is-blank { visibility: hidden; }
        a.hist-day:hover { background: var(--old-paper); }
        .hist-day.has-task { cursor: pointer; }
        .hist-day.has-task::after {
            content: ''; position: absolute; bottom: 3px; left: 50%; transform: translateX(-50%);
            width: 4px; height: 4px; border-radius: 50%; background: var(--red);
        }
        .hist-day.is-today { border-color: var(--blue); color: var(--blue); font-weight: 700; }
        .hist-day.is-future { color: #cdc7bf; }
        /* 2.5.0：无内容 / 今天 / 未来日期标灰不可点（对齐史记日历） */
        .hist-day.is-disabled,
        .hist-day.is-disabled:hover {
            color: #b3aca3; background: transparent; cursor: default;
            font-weight: 400; border-color: transparent;
            box-shadow: none;
        }
        .hist-day.is-disabled.has-task::after { opacity: 0.35; }
        .hist-day.is-disabled.is-today { color: #b3aca3; border-color: transparent; }
        .hist-day.is-selected { background: var(--pencil); color: var(--white); border-color: var(--pencil); }
        .hist-day.is-selected.has-task::after { background: var(--post-it); }
        .hist-cal-legend {
            display: flex; align-items: center; gap: 6px; margin-top: 8px;
            font-size: 12px; color: #a49d94;
        }
        .hist-cal-legend .dot { width: 6px; height: 6px; border-radius: 50%; background: var(--red); }
        .hist-task-head { border-top: none; }
        .lw-split > .hist-side { flex: 0 0 300px; width: 300px; }
        .hist-side .lw-side-group { margin-bottom: 8px; }
        .hist-cal { padding: 2px 4px 8px; border-bottom: none; }
        .hist-task-head { background: transparent; padding: 2px 4px 8px; border-bottom: 2px dashed var(--old-paper); }
        @media (max-width: 900px) {
            .lw-split > .hist-side { flex: 0 0 auto; width: 100%; }
            .hist-cal-grid { gap: 1px; }
        }
    </style>
    <div class="lw-split">
        <aside class="lw-side-panel sidebar hist-side" aria-label="默写记录导航">
            <!-- 2.6.0：手绘风悬浮侧栏 + 分组折叠 -->
            <details class="lw-side-group" open>
            <summary>日历</summary>
            <div class="lw-side-children">
            <div class="hist-cal">
                <div class="hist-cal-head">
                    <a class="hist-cal-nav" href="history.php?id=<?php echo $classId; ?>&month=<?php echo $calPrev; ?><?php echo $selectedDate !== '' ? '&date=' . $selectedDate : ''; ?>" aria-label="上个月">‹</a>
                    <span class="hist-cal-title"><?php echo (int)substr($calMonth, 0, 4); ?> 年 <?php echo (int)substr($calMonth, 5, 2); ?> 月</span>
                    <a class="hist-cal-nav" href="history.php?id=<?php echo $classId; ?>&month=<?php echo $calNext; ?><?php echo $selectedDate !== '' ? '&date=' . $selectedDate : ''; ?>" aria-label="下个月">›</a>
                </div>
                <div class="hist-cal-week"><span>一</span><span>二</span><span>三</span><span>四</span><span>五</span><span>六</span><span>日</span></div>
                <div class="hist-cal-grid">
                    <?php for ($i = 0; $i < $calLead; $i++): ?><span class="hist-day is-blank"></span><?php endfor; ?>
                    <?php for ($d = 1; $d <= $calDaysInMonth; $d++):
                        $ds = $calMonth . '-' . str_pad((string)$d, 2, '0', STR_PAD_LEFT);
                        $has = isset($tasksByDate[$ds]);
                        $isToday = ($ds === $today);
                        $selectable = $has && $ds <= $today;
                        $cls = 'hist-day' . ($has ? ' has-task' : '') . ($selectable ? '' : ' is-disabled') . ($ds === $selectedDate ? ' is-selected' : '') . ($isToday ? ' is-today' : '');
                        if ($ds > $today) $cls .= ' is-future';
                    ?>
                        <?php if ($selectable): ?>
                            <a class="<?php echo $cls; ?>" href="history.php?id=<?php echo $classId; ?>&month=<?php echo $calMonth; ?>&date=<?php echo $ds; ?>"><?php echo $d; ?></a>
                        <?php else: ?>
                            <span class="<?php echo $cls; ?>" aria-disabled="true"><?php echo $d; ?></span>
                        <?php endif; ?>
                    <?php endfor; ?>
                </div>
                <div class="hist-cal-legend"><span class="dot"></span>有记录</div>
            </div>
            </div>
            </details>

            <details class="lw-side-group" open>
            <summary>当天任务</summary>
            <div class="lw-side-children">
            <div class="sidebar-header hist-task-head">
                <?php if ($selectedDate !== ''): ?>
                    <?php echo $selectedDate; ?> · <?php echo count($dayTasks); ?> 个任务
                <?php else: ?>
                    按日期查看
                <?php endif; ?>
            </div>

            <?php if ($selectedDate !== ''): ?>
                <?php if (empty($dayTasks)): ?>
                    <div class="empty-state" style="padding:26px;"><div>这一天没有任务</div></div>
                <?php else: ?>
                    <?php foreach ($dayTasks as $task):
                        $meta = $taskMeta($task);
                        $opText = '未知';
                        if ($meta['time_known']) {
                            $opTs = strtotime($meta['op_at']);
                            if ($opTs !== false) {
                                $opText = date('Y-m-d', $opTs) === $selectedDate ? date('H:i', $opTs) : date('m-d H:i', $opTs);
                            }
                        }
                        $taskName = !empty($task['label']) ? (string)$task['label'] : '任务';
                        $statusLabel = Database::taskStatusLabel($task);
                        $statusCls = $meta['is_completed'] ? 'completed' : 'cancelled';
                    ?>
                        <div class="task-item <?php echo $statusCls; ?><?php echo $meta['is_auto_cancelled'] ? ' auto-cancelled' : ''; ?> <?php echo $selectedTaskId === $task['id'] ? 'active' : ''; ?>" onclick="showOkOverlayThen('history.php?id=<?php echo $classId; ?>&date=<?php echo $selectedDate; ?>&task_id=<?php echo $task['id']; ?>')">
                            <div class="date"><span class="task-name"><?php echo htmlspecialchars($taskName); ?></span><span class="task-time">最后操作 <?php echo htmlspecialchars($opText); ?></span></div>
                            <div class="status <?php echo $statusCls; ?><?php echo $meta['is_auto_cancelled'] ? ' auto-cancelled' : ''; ?>"><?php echo htmlspecialchars($statusLabel); ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php else: ?>
                <div class="empty-state" style="padding:26px;"><div>请在左侧日历中选择日期</div></div>
            <?php endif; ?>
            </div>
            </details>
        </aside>
        <div class="lw-main-panel main-panel" id="mainPanel">
            <?php if ($searchQ !== ''): ?>
            <div class="card-post-it mb-2" style="font-size:16px;">搜索 "<?php echo htmlspecialchars($searchQ); ?>" 的历史记录 <a href="history.php?id=<?php echo $classId; ?>" style="color:var(--red);text-decoration:none;margin-left:8px;">×清除</a></div>
            <?php endif; ?>
            <?php if (!$selectedTask): ?>
                <div class="empty-state"><div class="icon"><svg width="50" height="50" viewBox="0 0 24 24" fill="none" stroke="#ccc" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></div><div><?php echo $selectedDate !== ''
                    ? '请选择 ' . htmlspecialchars($selectedDate) . ' 的任务'
                    : '先在左边选择日期，再选择任务'; ?></div></div>
            <?php else: ?>
                <?php $selMeta = $taskMeta($selectedTask); $selLabel = Database::taskStatusLabel($selectedTask); $selCls = $selMeta['is_completed'] ? 'completed' : 'cancelled'; ?>
                <div class="task-header">
                    <div class="date"><?php echo htmlspecialchars((string)($selectedTask['date'] ?? '')); ?><?php if (!empty($selectedTask['label'])): ?> <span class="tag"><?php echo htmlspecialchars($selectedTask['label']); ?></span><?php endif; ?></div>
                    <div class="status <?php echo $selCls; ?><?php echo $selMeta['is_auto_cancelled'] ? ' auto-cancelled' : ''; ?>"><?php echo htmlspecialchars($selLabel); ?></div>
                </div>
                <div class="word-grid">
                    <?php foreach ($hWordItems as $w): ?>
                        <div class="word-card <?php echo $selectedTask['status']; ?>" data-id="<?php echo htmlspecialchars($w['id']); ?>">
                            <?php if ($selMeta['is_completed'] === false): ?>
                                <div class="cancel-badge"><?php echo $selMeta['is_auto_cancelled'] ? '自动取消' : '已取消'; ?></div>
                            <?php endif; ?>
                            <div class="card-body">
                                <div class="word" lang="en"><span><?php echo htmlspecialchars($w['word']); ?></span></div>
                                <div class="meaning"><span><?php echo htmlspecialchars($w['meaning']); ?></span></div>
                                <?php if (!empty($w['pos'])): ?>
                                    <div class="pos"><?php echo htmlspecialchars((string)($w['pos'] ?? '')); ?></div>
                                <?php endif; ?>
                            </div>
                            <button class="speaker" onclick='speak(<?php echo htmlspecialchars(json_encode($w['word'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)'><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 010 14.14M15.54 8.46a5 5 0 010 7.07"/></svg></button>
                            <button class="speaker pron-btn" title="全球发音" onclick='event.stopPropagation();showPronList(<?php echo htmlspecialchars(json_encode($w['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($w['word'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)'><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg></button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (!empty($hSentenceItems)): ?>
                <div class="task-extra">
                    <?php foreach ($hSentenceItems as $s): ?>
                        <div class="task-line-card <?php echo $selectedTask['status']; ?>" data-id="<?php echo htmlspecialchars($s['id']); ?>">
                            <?php if ($selMeta['is_completed'] === false): ?><div class="cancel-badge"><?php echo $selMeta['is_auto_cancelled'] ? '自动取消' : '已取消'; ?></div><?php endif; ?>
                            <div class="task-line-en" lang="en"><?php echo htmlspecialchars($s['word']); ?></div>
                            <div class="task-line-zh"><?php echo htmlspecialchars($s['meaning']); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($hEssayItems)): ?>
                <div class="task-extra">
                    <?php foreach ($hEssayItems as $e): ?>
                        <div class="task-line-card <?php echo $selectedTask['status']; ?>" data-id="<?php echo htmlspecialchars($e['id']); ?>">
                            <?php if ($selMeta['is_completed'] === false): ?><div class="cancel-badge"><?php echo $selMeta['is_auto_cancelled'] ? '自动取消' : '已取消'; ?></div><?php endif; ?>
                            <?php if (!empty($e['title'])): ?><div class="task-line-title"><?php echo htmlspecialchars($e['title']); ?></div><?php endif; ?>
                            <div class="task-line-en"><?php echo nl2br(htmlspecialchars($e['word'])); ?></div>
                            <div class="task-line-zh"><?php echo nl2br(htmlspecialchars($e['meaning'])); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if ($selectedTask['status'] === 'completed' || $selectedTask['status'] === 'cancelled'): ?>
                    <button class="btn btn-primary mt-4" style="width:100%;" onclick="recreateTask()">用这些内容重新创建任务</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <script src="common.js?v=15"></script>
    <script>var speakRepeat = <?php echo $settings['repeat_' . $classId] ?? $settings['default_repeat'] ?? 1; ?>;</script>
    <script>
        const classId = '<?php echo $classId; ?>';
        const selectedTaskWordIds = <?php echo $selectedTask ? json_encode($selectedTask['word_ids'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : '[]'; ?>;

        window.addEventListener('load', function() {
            initMarquee();
            const highlightId = <?php echo json_encode($highlightId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const card = document.querySelector('.word-card[data-id="' + CSS.escape(highlightId) + '"], .task-line-card[data-id="' + CSS.escape(highlightId) + '"]');
            if (highlightId && card) { card.classList.add('follow-highlight'); card.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        });

        // 搜索高亮一次性：用户操作后清除，并从 URL 去掉 highlight
        function clearFollowHighlight() {
            document.querySelectorAll('.follow-highlight').forEach(function(c) { c.classList.remove('follow-highlight'); });
            try {
                const u = new URL(location.href);
                if (u.searchParams.has('highlight')) {
                    u.searchParams.delete('highlight');
                    history.replaceState(null, '', u.pathname + (u.search || '') + u.hash);
                }
            } catch (e) {}
        }
        ['pointerdown', 'wheel', 'keydown', 'touchstart'].forEach(function(evt) {
            document.addEventListener(evt, clearFollowHighlight, { passive: true });
        });

        function recreateTask() {
            if (selectedTaskWordIds.length === 0) return;
            localStorage.setItem('recreate_word_ids', JSON.stringify(selectedTaskWordIds));
            showOkOverlayThen('words.php?id=' + classId);
        }
    </script>
</body>
</html>