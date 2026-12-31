<?php
/**
 * 班级史记 — Vlog 日记
 * 左侧月历 + 用户列表 / 右侧完整 Vlog 编辑器
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/history.php';
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];

requireClassAuth($classId, $class);

$history = historySanitizeEntries(Database::getClassData($classId, 'history'));
$csrfToken = csrfToken();

// ========== save_entry ==========
if (isset($_POST['action']) && $_POST['action'] === 'save_entry') {
    header('Content-Type: application/json; charset=UTF-8');
    requireCsrf();
    $date = reqPost('date');
    if (!historyIsEditableDate($date)) { echo json_encode(['success' => false, 'error' => '只能保存今天的记录']); exit; }
    try { $content = historySanitizeHtml(reqPost('content')); }
    catch (LengthException $e) { http_response_code(413); echo json_encode(['success' => false, 'error' => $e->getMessage()]); exit; }
    catch (Exception $e) { http_response_code(400); echo json_encode(['success' => false, 'error' => '内容格式无效']); exit; }

    $rawTags = json_decode(reqPost('tags'), true);
    $entry = [
        'content'    => $content,
        'title'      => historySanitizeTitle($_POST['title'] ?? ''),
        'mood'       => historySanitizeMood($_POST['mood'] ?? historyDefaultMood()),
        'weather'    => historySanitizeWeather($_POST['weather'] ?? historyDefaultWeather()),
        'location'   => historySanitizeLocation($_POST['location'] ?? ''),
        'tags'       => historySanitizeTags(is_array($rawTags) ? $rawTags : []),
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    Database::updateClassData($classId, 'history', function($latest) use ($date, $entry) {
        $latest[$date] = $entry;
        return $latest;
    });
    try { historyCleanupOrphanImages($classId, 'history'); } catch (Throwable $_) {}
    echo json_encode(['success' => true, 'entry' => $entry], JSON_UNESCAPED_UNICODE); exit;
}
?>
<?php $pageTitle = '班级史记'; require 'inc/head.php'; ?>
<link href="lib/quill/quill.snow.css" rel="stylesheet">
<script src="lib/quill/quill.min.js"></script>
<style>
/* ======== 班级史记布局 (Hand-Drawn) ======== */
/* 2.6.0：共享悬浮侧边栏（手绘风），左侧与编辑区各自独立滚动 */
.history-book-layout { max-width:1560px; }
.history-book-layout > .timeline { flex:0 0 340px; width:340px; padding:14px 12px; }
.timeline::-webkit-scrollbar { width:4px; }
.timeline::-webkit-scrollbar-thumb { background:var(--old-paper); border-radius:4px; }
.timeline-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:4px; }
.timeline-header h2 { font-size:20px; font-weight:700; display:flex; align-items:center; gap:6px; }
.timeline .lw-side-group { margin-bottom:8px; }
.timeline .lw-side-children { padding-left:2px; }
.timeline-tabs { display:flex; gap:4px; margin-bottom:16px; background:var(--old-paper); border-radius:var(--wobbly-sm); padding:3px; }
.timeline-tab { flex:1; text-align:center; padding:7px 0; border-radius:var(--wobbly-sm); font-size:15px; cursor:pointer; transition:all .15s; color:#888; font-weight:500; border:none; background:none; font-family:var(--font-body); }
.timeline-tab.active { background:var(--white); color:var(--blue); font-weight:600; box-shadow:var(--shadow-sm); }
.month-selector { display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; gap:8px; }
.month-selector button { background:none; border:none; cursor:pointer; font-size:20px; color:var(--blue); padding:2px 8px; border-radius:var(--wobbly-sm); }
.month-selector button:hover { background:var(--old-paper); }
.month-selector .month-label { font-size:15px; font-weight:600; color:var(--pencil); font-family:var(--font-heading); }
.calendar-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:4px;text-align:center}
.calendar-grid .day-header{font-size:13px;color:#888;padding:6px 0 8px;font-weight:600;letter-spacing:.02em}
.calendar-grid .day-cell{aspect-ratio:1;display:flex;align-items:center;justify-content:center;font-size:15px;border-radius:var(--wobbly-sm);cursor:pointer;transition:background .15s,color .15s,box-shadow .15s,transform .12s;position:relative;color:var(--pencil);background:transparent;border:1.5px solid transparent;font-weight:500}
.calendar-grid .day-cell:not(.disabled):not(.other-month):hover{background:var(--old-paper);transform:scale(1.04)}
.calendar-grid .day-cell.today{border-color:var(--red);color:var(--red);font-weight:700}
.calendar-grid .day-cell.has-entry{background:var(--old-paper);color:var(--blue);font-weight:600}
.calendar-grid .day-cell.has-entry::after{content:'';position:absolute;bottom:5px;left:50%;transform:translateX(-50%);width:4px;height:4px;background:var(--blue);border-radius:50%;opacity:.9}
.calendar-grid .day-cell.has-entry.today{background:var(--paper);color:var(--red);border-color:var(--red)}
.calendar-grid .day-cell.has-entry.today::after{background:var(--red)}
.calendar-grid .day-cell.selected{background:var(--blue)!important;color:var(--white)!important;border-color:var(--blue)!important;font-weight:700;box-shadow:var(--shadow-md)}
.calendar-grid .day-cell.selected::after{background:var(--white)!important}
.calendar-grid .day-cell.selected.today{background:var(--red)!important;border-color:var(--red)!important;box-shadow:var(--shadow-md)}
/* 2.2：原来用 --old-paper(#e5e0d8) 作不可编辑色，在暖纸底上几乎看不见；改成可读的浅灰 */
.calendar-grid .day-cell.disabled{color:#b3aca3;cursor:default;background:transparent;font-weight:400}
.calendar-grid .day-cell.disabled:hover{background:transparent;transform:none}
.calendar-grid .day-cell.other-month{color:var(--old-paper);cursor:default;background:transparent;font-weight:400}
.calendar-grid .day-cell.other-month:hover{background:transparent;transform:none}
.user-list-wrap{display:none;margin-top:14px;padding-top:12px;border-top:1px solid var(--old-paper)}
.user-list-wrap.show{display:block}
.user-list-title{font-size:14px;color:#888;margin-bottom:8px;font-weight:600;font-family:var(--font-heading)}
.user-card{padding:10px 12px;margin-bottom:6px;border-radius:var(--wobbly-sm);cursor:pointer;background:var(--paper);border:1.5px solid transparent;transition:all .15s}
.user-card:hover{border-color:var(--old-paper)}
.user-card.active{border-color:var(--blue);background:var(--old-paper)}
.user-card .name{font-size:16px;font-weight:600;color:var(--pencil)}
.user-card .sub{font-size:14px;color:#888;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.user-card .meta{font-size:14px;margin-top:4px;display:flex;gap:6px;align-items:center;color:#888}
.user-list-empty{font-size:14px;color:#888;padding:8px 0}
.editor-panel{display:flex;flex-direction:column}
.meta-bar{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding-bottom:14px;border-bottom:1px solid var(--old-paper);margin-bottom:14px}
.meta-item{display:flex;align-items:center;gap:6px;font-size:16px;color:var(--pencil)}
.meta-item .icon{font-size:18px}
.meta-item select,.meta-item input[type="text"]{border:1.5px solid var(--old-paper);border-radius:var(--wobbly-sm);padding:6px 10px;font-size:16px;outline:none;background:var(--paper);color:var(--pencil)}
.meta-item select:focus,.meta-item input:focus{border-color:var(--blue)}
.meta-item select:disabled,.meta-item input:disabled{opacity:.85;cursor:default;background:var(--old-paper)}
.meta-bar .badge{font-size:13px;padding:2px 10px;border-radius:var(--wobbly-sm);font-weight:600;border:1.5px solid var(--pencil)}
.meta-bar .badge-readonly{background:var(--post-it);color:var(--pencil)}
.meta-bar .badge-class{background:var(--old-paper);color:var(--blue)}
.meta-bar .badge-personal{background:var(--paper);color:var(--red);border-color:var(--red)}
.meta-bar .spacer{flex:1}
.title-input{font-size:27px;font-weight:700;border:none;outline:none;padding:4px 0 12px;color:var(--pencil);background:transparent;width:100%;font-family:var(--font-heading)}
.title-input::placeholder{color:var(--old-paper)}
.title-input:disabled{color:var(--pencil);opacity:1;cursor:default}
#editorWrapper{display:none;flex:1;flex-direction:column;min-height:0;position:relative}
#quillEditor{flex:1;min-height:0}
#quillEditor .ql-editor{font-size:17px;line-height:1.8;min-height:280px}
#quillEditor .ql-editor.ql-blank::before{color:#ccc;font-style:normal;font-size:17px;left:15px;right:15px;pointer-events:none}
#quillEditor .ql-toolbar{border-radius:var(--wobbly) var(--wobbly) 0 0;border-color:var(--old-paper)!important;background:var(--paper)}
#quillEditor .ql-container{border-radius:0 0 var(--wobbly) var(--wobbly);border-color:var(--old-paper)!important}
#quillEditor .ql-editor img{max-width:100%;border-radius:var(--wobbly-sm);display:block;margin:6px auto}
#quillEditor .ql-editor blockquote{border-left:3px solid var(--old-paper);padding-left:10px;margin:6px 0;color:var(--pencil)}
#quillEditor.readonly .ql-editor{background:var(--paper);color:var(--pencil)}
#quillEditor.readonly .ql-toolbar{display:none!important}
#quillEditor.readonly .ql-container{border-radius:var(--wobbly);border-color:var(--old-paper)!important}
#quillEditor.readonly .ql-editor::before,#quillEditor.readonly .ql-editor.ql-blank::before{display:none!important;content:none!important}
.editor-placeholder{flex:1;display:flex;align-items:center;justify-content:center;color:#ccc;font-size:18px;text-align:center;padding:40px 20px;line-height:1.7}
.editor-placeholder[hidden],#editorWrapper[hidden]{display:none!important}
.tag-row{display:none;gap:8px;align-items:center;flex-wrap:wrap;margin-top:12px}
.tag-row.show{display:flex}
.tag-input-area{display:flex;gap:6px;align-items:center}
.tag-input-area input{border:1.5px solid var(--old-paper);border-radius:var(--wobbly-sm);padding:4px 10px;font-size:15px;outline:none;width:120px;background:var(--paper)}
.tag-input-area input:focus{border-color:var(--blue)}
.tag-input-area input:disabled{background:var(--old-paper)}
.btn-add-tag{padding:4px 12px;border-radius:var(--wobbly-sm);border:1.5px solid var(--pencil);background:var(--post-it);color:var(--pencil);font-size:15px;cursor:pointer;font-family:var(--font-heading);box-shadow:var(--shadow-sm)}
.btn-add-tag:disabled{opacity:.5;cursor:default}
.tag-chip{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:var(--wobbly-sm);background:var(--post-it);color:var(--pencil);font-size:14px;border:1.5px solid var(--pencil)}
.tag-chip button{border:none;background:none;color:var(--pencil);cursor:pointer;font-size:14px;padding:0 2px}
.tag-chip button:disabled{cursor:default;opacity:.4}
.bottom-bar{margin-top:14px;display:none;gap:10px;flex-wrap:wrap;align-items:center}
.bottom-bar.show{display:flex}
.unsaved-dot{display:none;width:auto;color:var(--red);font-size:14px;font-weight:600}
.hw-modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.6);z-index:5000;align-items:center;justify-content:center}
.hw-modal.active{display:flex}
.hw-modal{overflow-y:auto;padding:clamp(14px,4vh,42px) 12px}
.hw-box{background:var(--white);border-radius:var(--wobbly);padding:14px 16px 12px;width:min(96vw,1120px);height:min(84dvh,860px);box-shadow:var(--shadow-lg);border:2.5px solid var(--pencil);display:flex;flex-direction:column}
.hw-box h4{text-align:center;margin:0 0 8px;color:var(--pencil);font-family:var(--font-heading);font-size:18px;flex-shrink:0}
.hw-pad-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px;flex-shrink:0}
.hw-pad-tools button{padding:6px 12px;border:1.5px solid var(--pencil);border-radius:var(--wobbly-sm);background:var(--white);font-family:var(--font-body);font-size:15px;cursor:pointer;box-shadow:2px 2px 0 var(--pencil);color:var(--pencil)}
.hw-pad-tools button.is-active{background:var(--post-it);font-weight:700}
.hw-pad-tools .hw-page-sep{width:1px;height:24px;background:var(--old-paper);margin:0 2px}
.hw-pad-tools .hw-page-label{font-size:15px;color:var(--pencil);min-width:42px;text-align:center}
.hw-canvas-wrap{flex:1;min-height:0;border:2px solid var(--pencil);border-radius:var(--wobbly);overflow:hidden;background:#fff}
.hw-canvas{display:block;width:100%;height:100%;background:#fff;touch-action:none;cursor:crosshair}
.hw-credit{font-size:13px;color:#999;text-align:left;margin-top:6px;flex-shrink:0}
.hw-btns{display:flex;gap:8px;margin-top:8px;justify-content:flex-end;align-items:center;flex-shrink:0}
.hw-btns button{padding:8px 20px;border:1.5px solid var(--pencil);border-radius:var(--wobbly-sm);font-size:16px;cursor:pointer;font-weight:600;font-family:var(--font-heading);box-shadow:var(--shadow-sm)}
.hw-btns button:disabled{opacity:.55;cursor:wait}
.hw-btns .hw-insert{background:var(--blue);color:var(--white)}
.hw-btns .hw-insert:hover{background:var(--pencil)}
.hw-btns .hw-cancel{background:var(--white);color:var(--pencil)}
.hw-btns .hw-cancel:hover{background:var(--old-paper)}
@media(max-width:700px){.hw-box{width:100%;height:88dvh;padding:8px}.hw-credit{font-size:12px}}
@media(max-width:900px){.history-book-layout > .timeline{flex-basis:auto;width:100%}}
</style>
</head>
<body>
<input type="hidden" id="csrfToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">

<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '班级史记';
$rightContent = '';
require 'inc/header.php';
?>

<div class="lw-split history-book-layout">
    <aside class="lw-side-panel timeline" id="timeline" aria-label="班级史记导航">
        <div class="lw-side-title"><?php echo lwIcon('book', 18); ?> 班级史记</div>
        <details class="lw-side-group" open>
            <summary>视图</summary>
            <div class="lw-side-children">
                <div class="timeline-tabs" id="viewTabs">
                    <button type="button" class="timeline-tab active" data-view="class" onclick="switchView('class', true)">班级史记</button>
                    <button type="button" class="timeline-tab" data-view="personal" onclick="switchView('personal', true)">个人列传</button>
                </div>
            </div>
        </details>
        <details class="lw-side-group" open>
            <summary>日历</summary>
            <div class="lw-side-children">
                <div class="month-selector">
                    <button type="button" onclick="changeMonth(-1)">◀</button>
                    <span class="month-label" id="monthLabel"></span>
                    <button type="button" onclick="changeMonth(1)">▶</button>
                </div>
                <div class="calendar-grid" id="calendarGrid">
                    <div class="day-header">日</div><div class="day-header">一</div><div class="day-header">二</div><div class="day-header">三</div><div class="day-header">四</div><div class="day-header">五</div><div class="day-header">六</div>
                </div>
            </div>
        </details>
        <div class="user-list-wrap" id="personalUserList"></div>
    </aside>

    <div class="lw-main-panel editor-panel">
        <div class="meta-bar" id="metaBar">
            <div class="meta-item">
                <span class="icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span>
                <span id="selectedDateLabel" style="font-weight:700;color:var(--pencil);">请选择日期</span>
            </div>
            <div class="meta-item" id="moodItem" style="display:none">
                <span class="icon">😊</span>
                <select id="entryMood">
                    <option value="😊">😊 开心</option>
                    <option value="🥰">🥰 幸福</option>
                    <option value="😌">😌 平静</option>
                    <option value="😢">😢 难过</option>
                    <option value="😤">😤 生气</option>
                    <option value="🤩">🤩 兴奋</option>
                    <option value="😴">😴 疲惫</option>
                </select>
            </div>
            <div class="meta-item" id="weatherItem" style="display:none">
                <span class="icon">🌤️</span>
                <select id="entryWeather">
                    <option value="☀️">☀️ 晴</option>
                    <option value="⛅">⛅ 多云</option>
                    <option value="☁️">☁️ 阴</option>
                    <option value="🌧️">🌧️ 雨</option>
                    <option value="⛈️">⛈️ 雷雨</option>
                    <option value="🌨️">🌨️ 雪</option>
                    <option value="🌬️">🌬️ 风</option>
                </select>
            </div>
            <div class="meta-item" id="locationItem" style="display:none">
                <span class="icon"><?php echo lwIcon('pin', 16); ?></span>
                <input type="text" id="entryLocation" placeholder="地点" style="width:100px;" maxlength="40">
            </div>
            <span class="badge badge-readonly" id="readonlyBadge" style="display:none">只读</span>
            <span class="badge badge-class" id="badgeClass" style="display:none">班级史记</span>
            <span class="spacer"></span>
            <button type="button" class="btn btn-secondary btn-sm" id="handwriteBtn" onclick="openHandwrite()" style="display:none"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M17 3a2.828 2.828 0 114 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg> 手写板</button>
            <button type="button" class="btn btn-secondary btn-sm" id="cameraBtn" onclick="chooseAndCaptureImage()" style="display:none"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg> 拍照</button>
        </div>

        <input type="text" class="title-input" id="entryTitle" placeholder="今天发生了什么有趣的事？" maxlength="80" style="display:none" disabled>

        <div class="editor-placeholder" id="editorPlaceholder">← 在左侧选择日期查看或编辑</div>
        <div id="editorWrapper">
            <div id="quillEditor"></div>
        </div>

        <div class="tag-row" id="tagRow">
            <div class="tag-input-area" id="tagInputArea">
                <input type="text" id="tagInput" placeholder="添加标签…" maxlength="20" onkeydown="if(event.key==='Enter'){event.preventDefault();addTag();}">
                <button type="button" class="btn-add-tag" id="addTagBtn" onclick="addTag()">+标签</button>
            </div>
            <div id="tagDisplay" style="display:flex;gap:6px;flex-wrap:wrap;"></div>
        </div>

        <div class="bottom-bar" id="bottomBar">
            <span class="unsaved-dot" id="unsavedDot">● 未保存</span>
            <button type="button" class="btn btn-primary" id="saveBtn" onclick="saveEntry()"><?php echo lwIcon('save', 15); ?> 保存</button>
        </div>
    </div>
</div>

<div class="hw-modal" id="hwModal">
<div class="hw-box">
<h4><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;"><path d="M17 3a2.828 2.828 0 114 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg> 手写板</h4>
<div class="hw-pad-tools">
<button type="button" data-hwtool="pen" class="is-active" onclick="hwSetTool('pen', this)">画笔</button>
<button type="button" data-hwtool="eraser" onclick="hwSetTool('eraser', this)">橡皮</button>
<button type="button" data-hwtool="line" onclick="hwSetTool('line', this)">直线</button>
<button type="button" data-hwtool="rect" onclick="hwSetTool('rect', this)">矩形</button>
<button type="button" data-hwtool="ellipse" onclick="hwSetTool('ellipse', this)">椭圆</button>
<button type="button" onclick="hwUndo()">撤回</button>
<button type="button" onclick="hwClear()">清空本页</button>
<span class="hw-page-sep"></span>
<button type="button" onclick="hwPrevPage()">◀</button>
<span class="hw-page-label" id="hwPageLabel">1/1</span>
<button type="button" onclick="hwNextPage()">▶</button>
<button type="button" onclick="hwAddPage()">＋新页</button>
<button type="button" onclick="hwDeletePage()">删当前页</button>
</div>
<div class="hw-canvas-wrap"><canvas id="hwPad" class="hw-canvas" aria-label="手写板"></canvas></div>
<div class="hw-credit">单指书写 · 双指缩放/拖动 · 共用一个手写板组件（与作业页一致）</div>
<div class="hw-btns">
<button type="button" class="hw-cancel" onclick="closeHandwrite()">取消</button>
<button type="button" class="hw-insert" id="hwInsertBtn" onclick="insertHandwrite()">插入所有页面</button>
</div>
</div>
</div>

<script src="common.js?v=15"></script>
<script src="lib/write_pad.js?v=1"></script>
<script>
var classId = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var today = (function() { var n = new Date(); return n.getFullYear() + '-' + String(n.getMonth() + 1).padStart(2, '0') + '-' + String(n.getDate()).padStart(2, '0'); })();
var historyData = <?php echo json_encode($history, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var selectedDate = null;
var currentView = 'class';
var selectedPersonalAuthor = null;
var hasUnsavedChanges = false;
var calYear = new Date().getFullYear();
var calMonth = new Date().getMonth() + 1;
var currentTags = [];
var quill = null;
var _suppressDirty = false;

// 个人列传：读取已授权用户的真实数据
var personalData = <?php
$personalDates = [];
foreach (Database::getAllUsers() as $uid => $user) {
    $consentMap = $user['consent_map'] ?? [];
    $allowed = isset($consentMap[$classId]) ? (bool)$consentMap[$classId] : (!empty($user['consent']) ? true : false);
    if (!$allowed || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', (string)$uid)) continue;
    $personalHistory = historySanitizeEntries(Database::getClassData($classId, 'personal_history_' . $uid));
    foreach ($personalHistory as $dateKey => $entry) {
        if (!isset($personalDates[$dateKey])) $personalDates[$dateKey] = [];
        $personalDates[$dateKey][] = [
            'author_uid' => $uid,
            'author_name' => (string)($user['name'] ?? $uid),
            'content' => $entry['content'],
            'title' => $entry['title'] ?? '',
            'mood' => $entry['mood'] ?? '😊',
            'weather' => $entry['weather'] ?? '☀️',
            'location' => $entry['location'] ?? '',
            'tags' => $entry['tags'] ?? [],
        ];
    }
}
echo json_encode($personalDates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>;

function escapeHtml(s) {
    var d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.innerHTML;
}

var ICON_USER = <?php echo json_encode(lwIcon('user', 13), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var ICON_PIN = <?php echo json_encode(lwIcon('pin', 13), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var SAVE_BTN_HTML = <?php echo json_encode(lwIcon('save', 15) . ' 保存', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function emptyEntry() {
    return {
        content: '',
        title: '',
        mood: '😊',
        weather: '☀️',
        location: '',
        tags: [],
        updated_at: ''
    };
}

function initQuill() {
    if (quill) return;
    quill = new Quill('#quillEditor', {
        theme: 'snow',
        placeholder: '记录今天的故事…',
        modules: {
            toolbar: [
                ['bold', 'italic', 'underline', 'strike'],
                [{ 'header': [1, 2, 3, false] }],
                [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                ['blockquote'],
                [{ 'align': [] }],
                [{ 'color': [] }, { 'background': [] }],
                ['link', 'image'],
                ['clean']
            ]
        }
    });
    quill.on('text-change', function(delta, oldDelta, source) {
        // setQuillHtml 用 silent 写入服务器内容，不能把它当成用户编辑，
        // 否则初始化时会把空编辑器写成本地草稿。
        if (!_suppressDirty && source !== 'silent' && canEditClass()) {
            hasUnsavedChanges = true;
            updateUnsavedDot();
            saveDraftLocal();
            scheduleAutoSave();
        }
        syncQuillBlank();
    });
    quill.getModule('toolbar').addHandler('image', function() { chooseAndUploadImage(); });
}

function syncQuillBlank() {
    if (!quill) return;
    var hasImg = !!quill.root.querySelector('img');
    var text = (quill.getText() || '').replace(/\u00a0/g, ' ').replace(/\n/g, '').trim();
    var empty = !text && !hasImg;
    quill.root.classList.toggle('ql-blank', empty);
    if (!empty) {
        // 强制清掉伪元素残留
        quill.root.removeAttribute('data-placeholder');
    }
}

function setQuillHtml(html) {
    initQuill();
    var safe = (html && String(html).trim()) ? String(html) : '';
    // 必须带 silent：Quill 的 setContents 默认会触发 text-change，
    // 页面加载时会误标 dirty 并写入空草稿。
    _suppressDirty = true;
    try {
        quill.setContents([], 'silent');
        if (safe) {
            quill.clipboard.dangerouslyPasteHTML(0, safe, 'silent');
        } else {
            quill.setText('', 'silent');
        }
    } finally {
        _suppressDirty = false;
    }
    syncQuillBlank();
}

/** Quill 空内容通常是 <p><br></p>，不能用 !html 判断 */
function isQuillEmptyHtml(html) {
    var box = document.createElement('div');
    box.innerHTML = html || '';
    if (box.querySelector('img, video, iframe')) return false;
    return !(box.textContent || '').replace(/\u00a0/g, ' ').trim();
}

function canEditClass() {
    return currentView === 'class' && selectedDate === today;
}

function updateUnsavedDot(text) {
    var el = document.getElementById('unsavedDot');
    if (!el) return;
    if (canEditClass() && hasUnsavedChanges) {
        el.textContent = text || '● 未保存';
        el.style.display = '';
    } else {
        el.style.display = 'none';
    }
}

function markDirty() {
    if (canEditClass()) {
        _editVersion++;
        hasUnsavedChanges = true;
        updateUnsavedDot();
        saveDraftLocal();
        scheduleAutoSave();
    }
}

function renderCalendar() {
    document.getElementById('monthLabel').textContent = calYear + '年 ' + calMonth + '月';
    var grid = document.getElementById('calendarGrid');
    grid.querySelectorAll('.day-cell').forEach(function(d) { d.remove(); });
    var fD = new Date(calYear, calMonth - 1, 1).getDay();
    var dim = new Date(calYear, calMonth, 0).getDate();
    var dip = new Date(calYear, calMonth - 1, 0).getDate();
    for (var i = fD - 1; i >= 0; i--) {
        var c = document.createElement('div');
        c.className = 'day-cell other-month';
        c.textContent = dip - i;
        grid.appendChild(c);
    }
    var src = (currentView === 'personal') ? personalData : historyData;
    for (var d = 1; d <= dim; d++) {
        var ds = calYear + '-' + String(calMonth).padStart(2, '0') + '-' + String(d).padStart(2, '0');
        var cell = document.createElement('div');
        cell.className = 'day-cell';
        if (ds === today) cell.classList.add('today');
        var has = currentView === 'personal'
            ? (Array.isArray(src[ds]) && src[ds].length > 0)
            : !!src[ds];
        if (has) cell.classList.add('has-entry');
        if (ds === selectedDate) cell.classList.add('selected');
        // 仅：今天 或 有记录 的日期可选
        var ok = (ds === today) || has;
        if (!ok) cell.classList.add('disabled');
        cell.textContent = d;
        if (ok) {
            (function(dateStr) {
                cell.onclick = function() { selectDate(dateStr); };
            })(ds);
        }
        grid.appendChild(cell);
    }
    var t = fD + dim, r = t <= 35 ? 35 - t : 42 - t;
    for (var n = 1; n <= r; n++) {
        var oc = document.createElement('div');
        oc.className = 'day-cell other-month';
        oc.textContent = n;
        grid.appendChild(oc);
    }
    if (currentView !== 'personal') {
        var pl = document.getElementById('personalUserList');
        pl.classList.remove('show');
        pl.innerHTML = '';
    }
}

function setMetaEditable(editable) {
    ['entryMood', 'entryWeather', 'entryLocation', 'entryTitle', 'tagInput'].forEach(function(id) {
        var el = document.getElementById(id);
        if (el) el.disabled = !editable;
    });
    document.getElementById('addTagBtn').disabled = !editable;
    document.getElementById('tagInputArea').style.display = editable ? '' : 'none';
}

function showMetaFields(show) {
    ['moodItem', 'weatherItem', 'locationItem'].forEach(function(id) {
        document.getElementById(id).style.display = show ? '' : 'none';
    });
    document.getElementById('entryTitle').style.display = show ? '' : 'none';
    document.getElementById('tagRow').classList.toggle('show', show);
    document.getElementById('badgeClass').style.display = show ? '' : 'none';
}

function fillMeta(entry) {
    entry = entry || emptyEntry();
    document.getElementById('entryMood').value = entry.mood || '😊';
    document.getElementById('entryWeather').value = entry.weather || '☀️';
    document.getElementById('entryLocation').value = entry.location || '';
    document.getElementById('entryTitle').value = entry.title || '';
    currentTags = Array.isArray(entry.tags) ? entry.tags.slice() : [];
    renderTags();
}

function renderTags() {
    var editable = canEditClass();
    var box = document.getElementById('tagDisplay');
    box.innerHTML = '';
    currentTags.forEach(function(t) {
        var span = document.createElement('span');
        span.className = 'tag-chip';
        span.appendChild(document.createTextNode(t));
        if (editable) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.innerHTML = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6L6 18M6 6l12 12"/></svg>';
            btn.onclick = function() { removeTag(t); };
            span.appendChild(document.createTextNode(' '));
            span.appendChild(btn);
        }
        box.appendChild(span);
    });
}

function addTag() {
    if (!canEditClass()) return;
    var input = document.getElementById('tagInput');
    var tag = (input.value || '').trim();
    if (!tag || currentTags.indexOf(tag) >= 0) { input.value = ''; return; }
    if (currentTags.length >= 12) { showToast('最多 12 个标签'); return; }
    currentTags.push(tag);
    input.value = '';
    renderTags();
    markDirty();
}

function removeTag(tag) {
    if (!canEditClass()) return;
    currentTags = currentTags.filter(function(t) { return t !== tag; });
    renderTags();
    markDirty();
}

function selectDate(dateStr) {
    // 切换日期前先把当前编辑内容落到本地草稿，避免未保存内容丢失
    if (hasUnsavedChanges && canEditClass()) saveDraftLocal();
    selectedDate = dateStr;
    selectedPersonalAuthor = null;
    hasUnsavedChanges = false;
    updateUnsavedDot();
    initQuill();

    document.getElementById('selectedDateLabel').textContent = dateStr;
    var ew = document.getElementById('editorWrapper');
    var ph = document.getElementById('editorPlaceholder');
    document.getElementById('bottomBar').classList.add('show');

    if (currentView === 'personal') {
        showMetaFields(true);
        setMetaEditable(false);
        document.getElementById('badgeClass').textContent = '个人列传';
        document.getElementById('badgeClass').className = 'badge badge-personal';
        document.getElementById('readonlyBadge').style.display = '';
        document.getElementById('saveBtn').style.display = 'none';
        document.getElementById('handwriteBtn').style.display = 'none';
        document.getElementById('cameraBtn').style.display = 'none';
        document.getElementById('entryTitle').style.display = 'none';
        document.getElementById('tagRow').classList.remove('show');
        showMetaFields(false);
        document.getElementById('badgeClass').style.display = '';

        var pes = personalData[dateStr] || [];
        var listEl = document.getElementById('personalUserList');
        if (pes.length > 0) {
            var uidMap = {}, unique = [];
            pes.forEach(function(pe) {
                if (!uidMap[pe.author_uid]) { uidMap[pe.author_uid] = true; unique.push(pe); }
            });
            listEl.innerHTML = '<div class="user-list-title"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/></svg> ' + dateStr + ' 的授权用户</div>'
                + unique.map(function(pe) {
                    var sub = (pe.title || '无标题');
                    return '<div class="user-card' + (selectedPersonalAuthor === pe.author_uid ? ' active' : '') + '" onclick="showPersonalEntry(\'' + pe.author_uid + '\')">'
                        + '<div class="name">' + ICON_USER + ' ' + escapeHtml(pe.author_name) + '</div>'
                        + '<div class="sub">' + escapeHtml(sub) + '</div>'
                        + '<div class="meta"><span>' + escapeHtml(pe.mood || '😊') + '</span><span>' + escapeHtml(pe.weather || '☀️') + '</span>'
                        + (pe.location ? '<span>' + ICON_PIN + escapeHtml(pe.location) + '</span>' : '') + '</div>'
                        + '</div>';
                }).join('');
            listEl.classList.add('show');
            ph.hidden = false;
            ph.style.display = '';
            ew.hidden = true;
            ew.style.display = 'none';
            ph.innerHTML = '请在下方用户列表中选择一位查看其 Vlog';
            if (quill) {
                setQuillHtml('');
                quill.enable(false);
                document.getElementById('quillEditor').classList.add('readonly');
            }
        } else {
            listEl.innerHTML = '<div class="user-list-empty">当天没有授权用户的个人列传</div>';
            listEl.classList.add('show');
            ph.hidden = false;
            ph.style.display = '';
            ew.hidden = true;
            ew.style.display = 'none';
            ph.innerHTML = '当天没有个人列传';
            fillMeta(emptyEntry());
            if (quill) {
                setQuillHtml('');
                quill.enable(false);
                document.getElementById('quillEditor').classList.add('readonly');
            }
        }
    } else {
        document.getElementById('personalUserList').classList.remove('show');
        document.getElementById('personalUserList').innerHTML = '';
        var isT = (dateStr === today);
        var entry = historyData[dateStr] || emptyEntry();
        showMetaFields(true);
        setMetaEditable(isT);
        fillMeta(entry);

        ph.style.display = 'none';
        ph.hidden = true;
        ew.style.display = 'flex';
        ew.hidden = false;
        setQuillHtml(entry.content || '');

        if (isT) {
            quill.enable(true);
            document.getElementById('quillEditor').classList.remove('readonly');
            quill.root.dataset.placeholder = '记录今天的故事…';
        } else {
            quill.enable(false);
            document.getElementById('quillEditor').classList.add('readonly');
            quill.root.dataset.placeholder = '';
        }
        syncQuillBlank();

        // 今天：如果本地有未保存草稿（断网/关页丢失），恢复它
        if (isT) maybeRestoreDraft(dateStr);

        document.getElementById('badgeClass').textContent = '班级史记';
        document.getElementById('badgeClass').className = 'badge badge-class';
        document.getElementById('readonlyBadge').style.display = isT ? 'none' : '';
        document.getElementById('saveBtn').style.display = isT ? '' : 'none';
        document.getElementById('handwriteBtn').style.display = isT ? '' : 'none';
        document.getElementById('cameraBtn').style.display = isT ? '' : 'none';
        document.getElementById('tagInputArea').style.display = isT ? '' : 'none';
    }
    renderCalendar();
}

function showPersonalEntry(authorUid) {
    if (!selectedDate || !personalData[selectedDate]) return;
    selectedPersonalAuthor = authorUid;
    var ents = personalData[selectedDate].filter(function(pe) { return pe.author_uid === authorUid; });
    if (!ents.length) return;
    var pe = ents[0];

    // 刷新列表选中态
    var listEl = document.getElementById('personalUserList');
    listEl.querySelectorAll('.user-card').forEach(function(card) {
        card.classList.remove('active');
    });
    // 重渲列表以保持 active
    var pes = personalData[selectedDate] || [];
    var uidMap = {}, unique = [];
    pes.forEach(function(p) { if (!uidMap[p.author_uid]) { uidMap[p.author_uid] = true; unique.push(p); } });
    listEl.innerHTML = '<div class="user-list-title"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;"><path d="M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/></svg> ' + selectedDate + ' 的授权用户</div>'
        + unique.map(function(p) {
            var sub = (p.title || '无标题');
            return '<div class="user-card' + (p.author_uid === authorUid ? ' active' : '') + '" onclick="showPersonalEntry(\'' + p.author_uid + '\')">'
                + '<div class="name">' + ICON_USER + ' ' + escapeHtml(p.author_name) + '</div>'
                + '<div class="sub">' + escapeHtml(sub) + '</div>'
                + '<div class="meta"><span>' + escapeHtml(p.mood || '😊') + '</span><span>' + escapeHtml(p.weather || '☀️') + '</span>'
                + (p.location ? '<span>' + ICON_PIN + escapeHtml(p.location) + '</span>' : '') + '</div>'
                + '</div>';
        }).join('');
    listEl.classList.add('show');

    initQuill();
    showMetaFields(true);
    setMetaEditable(false);
    fillMeta(pe);
    document.getElementById('entryTitle').style.display = '';
    document.getElementById('tagRow').classList.add('show');
    document.getElementById('tagInputArea').style.display = 'none';

    document.getElementById('editorPlaceholder').style.display = 'none';
    document.getElementById('editorPlaceholder').hidden = true;
    document.getElementById('editorWrapper').style.display = 'flex';
    document.getElementById('editorWrapper').hidden = false;
    setQuillHtml(pe.content || '');
    quill.enable(false);
    document.getElementById('quillEditor').classList.add('readonly');
    quill.root.dataset.placeholder = '';
    syncQuillBlank();
    document.getElementById('selectedDateLabel').textContent = selectedDate + ' — ' + pe.author_name;
    document.getElementById('badgeClass').textContent = '个人列传 · ' + pe.author_name;
    document.getElementById('badgeClass').className = 'badge badge-personal';
    document.getElementById('badgeClass').style.display = '';
    document.getElementById('readonlyBadge').style.display = '';
    document.getElementById('saveBtn').style.display = 'none';
    document.getElementById('handwriteBtn').style.display = 'none';
        document.getElementById('cameraBtn').style.display = 'none';
    document.getElementById('bottomBar').classList.add('show');
}

function switchView(view, triggerFs) {
    if (triggerFs && typeof window.showFsNow === 'function') { try { window.showFsNow(); } catch (e) {} }
    // 切换视图前先把当前编辑内容落到本地草稿
    if (hasUnsavedChanges && canEditClass()) saveDraftLocal();
    currentView = view;
    document.querySelectorAll('.timeline-tab').forEach(function(t) {
        t.classList.toggle('active', t.dataset.view === view);
    });
    selectedDate = null;
    selectedPersonalAuthor = null;
    hasUnsavedChanges = false;
    updateUnsavedDot();
    currentTags = [];
    document.getElementById('editorWrapper').style.display = 'none';
    document.getElementById('editorWrapper').hidden = true;
    document.getElementById('editorPlaceholder').style.display = '';
    document.getElementById('editorPlaceholder').hidden = false;
    document.getElementById('editorPlaceholder').textContent = '← 在左侧选择日期查看或编辑';
    document.getElementById('bottomBar').classList.remove('show');
    if (quill) {
        setQuillHtml('');
        document.getElementById('quillEditor').classList.remove('readonly');
    }
    document.getElementById('readonlyBadge').style.display = 'none';
    document.getElementById('selectedDateLabel').textContent = '请选择日期';
    showMetaFields(false);
    document.getElementById('entryTitle').style.display = 'none';
    document.getElementById('tagRow').classList.remove('show');
    var pl = document.getElementById('personalUserList');
    pl.classList.remove('show');
    pl.innerHTML = '';
    renderCalendar();
}

function changeMonth(delta) {
    calMonth += delta;
    if (calMonth > 12) { calMonth = 1; calYear++; }
    if (calMonth < 1) { calMonth = 12; calYear--; }
    renderCalendar();
}

// ── 自动保存（S4.1）：每 10 秒检查一次 dirty，有内容就静默保存；断网/失败时落到 localStorage 草稿 ──
var _autoSaveTimer = null;
var _autoSaveFlashTimer = null;
var _saving = false;
var _editVersion = 0; // 保存期间用户继续编辑时，不能用旧请求的结果清掉 dirty

function draftKey(dateStr) { return 'lw_history_draft_' + classId + '_' + dateStr; }

function saveDraftLocal() {
    if (!canEditClass() || !quill) return;
    try {
        localStorage.setItem(draftKey(selectedDate), JSON.stringify({
            content: quill.root.innerHTML,
            title: document.getElementById('entryTitle').value || '',
            mood: document.getElementById('entryMood').value || '',
            weather: document.getElementById('entryWeather').value || '',
            location: document.getElementById('entryLocation').value || '',
            tags: currentTags.slice(),
            edited: true,
            saved_at: Date.now()
        }));
    } catch (e) { /* 隐私模式或超配额：忽略 */ }
}

function clearDraftLocal(dateStr) {
    try { localStorage.removeItem(draftKey(dateStr || selectedDate)); } catch (e) {}
}

function startAutoSaveLoop() {
    if (_autoSaveTimer) return;
    _autoSaveTimer = setInterval(function() {
        if (!hasUnsavedChanges || _saving || !canEditClass()) return;
        updateUnsavedDot('● 自动保存…');
        saveEntry(true);
    }, 10000);
}

/** 自动保存成功后短暂显示反馈，避免用户不知道已经保存 */
function flashAutoSaved() {
    if (!canEditClass()) return;
    var el = document.getElementById('unsavedDot');
    if (!el) return;
    el.textContent = '● 已自动保存';
    el.style.display = '';
    clearTimeout(_autoSaveFlashTimer);
    _autoSaveFlashTimer = setTimeout(function() {
        updateUnsavedDot();
    }, 1800);
}

function scheduleAutoSave() {
    if (canEditClass()) startAutoSaveLoop();
}

/** 本地草稿与服务器内容不一致时恢复（多为上次断网/关页未保存） */
function maybeRestoreDraft(dateStr) {
    var raw = null;
    try { raw = localStorage.getItem(draftKey(dateStr)); } catch (e) { return; }
    if (!raw) return;
    var d = null;
    try { d = JSON.parse(raw); } catch (e) { clearDraftLocal(); return; }
    if (!d) { clearDraftLocal(); return; }

    var contentEmpty = isQuillEmptyHtml(d.content);
    var hasMeta = !!(d.title || d.location ||
        (Array.isArray(d.tags) && d.tags.length) ||
        (d.mood && d.mood !== '😊') ||
        (d.weather && d.weather !== '☀️'));
    var serverHtml = (historyData[dateStr] && historyData[dateStr].content) || '';

    // 旧版本初始化 Quill 时会把 <p><br></p> 写成草稿，导致“恢复草稿”但正文为空。
    // 没有 edited 标记的空草稿直接丢弃；用户明确清空正文的新草稿会带 edited:true。
    if (contentEmpty && !hasMeta && d.edited !== true) { clearDraftLocal(); return; }
    if (contentEmpty && !hasMeta && isQuillEmptyHtml(serverHtml)) { clearDraftLocal(); return; }
    if (!hasMeta && d.content === serverHtml) { clearDraftLocal(); return; }

    setQuillHtml(d.content);
    if (d.title) document.getElementById('entryTitle').value = d.title;
    if (d.mood) document.getElementById('entryMood').value = d.mood;
    if (d.weather) document.getElementById('entryWeather').value = d.weather;
    if (d.location) document.getElementById('entryLocation').value = d.location;
    if (Array.isArray(d.tags)) { currentTags = d.tags.slice(); renderTags(); }
    hasUnsavedChanges = true;
    updateUnsavedDot('● 已恢复本地草稿');
    showToast('已恢复上次未保存的本地草稿', 'success');
    scheduleAutoSave();
}

async function saveEntry(silent) {
    if (!canEditClass()) { showToast('只能编辑今天的班级史记'); return false; }
    var saveDate = selectedDate;
    var silentSaved = false;
    var btn = document.getElementById('saveBtn');
    if (!silent) {
        btn.disabled = true;
        btn.textContent = '...';
    }
    _saving = true;
    var saveVersion = _editVersion;
    var fd = new FormData();
    fd.append('action', 'save_entry');
    fd.append('date', saveDate);
    fd.append('content', quill.root.innerHTML);
    fd.append('title', document.getElementById('entryTitle').value || '');
    fd.append('mood', document.getElementById('entryMood').value || '😊');
    fd.append('weather', document.getElementById('entryWeather').value || '☀️');
    fd.append('location', document.getElementById('entryLocation').value || '');
    fd.append('tags', JSON.stringify(currentTags));
    fd.append('csrf_token', document.getElementById('csrfToken').value);
    try {
        var r = await (await fetch('history_book.php?id=' + encodeURIComponent(classId), { method: 'POST', body: fd })).json();
        if (r.success) {
            historyData[saveDate] = r.entry || {
                content: r.content || quill.root.innerHTML,
                title: document.getElementById('entryTitle').value || '',
                mood: document.getElementById('entryMood').value,
                weather: document.getElementById('entryWeather').value,
                location: document.getElementById('entryLocation').value || '',
                tags: currentTags.slice()
            };
            if (_editVersion === saveVersion) {
                hasUnsavedChanges = false;
                clearDraftLocal(saveDate);
            } else {
                // 保存请求期间用户又改了内容：保留 dirty，下一轮 10 秒自动保存继续提交
                hasUnsavedChanges = true;
                scheduleAutoSave();
            }
            updateUnsavedDot();
            if (silent && _editVersion === saveVersion && selectedDate === saveDate) {
                silentSaved = true;
            }
            renderCalendar();
            if (!silent) {
                showToast(_editVersion === saveVersion ? '已保存' : '已保存上一版，正在继续保存新修改', 'success');
            }
            return true;
        }
        // 内容超限等业务错误：保留草稿，手动保存时才提示
        if (selectedDate === saveDate) saveDraftLocal();
        if (!silent) showToast(r.error || '保存失败');
        return false;
    } catch (e) {
        // 断网：落本地草稿，自动保存时不打扰用户
        if (selectedDate === saveDate) saveDraftLocal();
        if (!silent) showToast('网络异常，已暂存本地草稿');
        return false;
    } finally {
        _saving = false;
        // 自动保存成功短暂显示「已自动保存」；失败时恢复「未保存」提示
        if (silentSaved) flashAutoSaved();
        else updateUnsavedDot();
        if (!silent) {
            btn.disabled = false;
            btn.innerHTML = SAVE_BTN_HTML;
        }
    }
}

function initEditor() {
    startAutoSaveLoop();
    document.addEventListener('paste', handlePaste);
    ['entryMood', 'entryWeather', 'entryLocation', 'entryTitle'].forEach(function(id) {
        var el = document.getElementById(id);
        el.addEventListener('change', markDirty);
        el.addEventListener('input', markDirty);
    });
    setupEditorDrop();
    // 切到后台/关页前，把未保存内容落到本地草稿（不做原生弹窗拦截）
    document.addEventListener('visibilitychange', function() {
        if (document.hidden && hasUnsavedChanges && canEditClass()) saveDraftLocal();
    });
}

// 编辑器拖拽图片直接上传插入（绕开 Windows 触屏设备文件选择对话框卡死问题）
function setupEditorDrop() {
    var editorEl = document.getElementById('quillEditor');
    if (!editorEl) return;
    // 阻止浏览器默认打开拖入的文件
    ['dragover', 'drop'].forEach(function(ev) {
        document.addEventListener(ev, function(e) { e.preventDefault(); });
    });
    editorEl.addEventListener('dragover', function(e) { e.preventDefault(); });
    editorEl.addEventListener('drop', async function(e) {
        e.preventDefault();
        if (!canEditClass()) { showToast('只能编辑今天的记录'); return; }
        var dt = e.dataTransfer;
        if (!dt || !dt.files || !dt.files[0]) return;
        var f = dt.files[0];
        if (f.type && f.type.indexOf('image/') !== 0) { showToast('仅支持拖入图片'); return; }
        try {
            var url = await uploadHistoryImage(await compressHistoryImage(f));
            var range = quill.getSelection(true);
            quill.insertEmbed(range.index, 'image', url);
            quill.setSelection(range.index + 1);
            hasUnsavedChanges = true;
            updateUnsavedDot();
        } catch (err) {
            showToast(err.message || '图片上传失败');
        }
    });
}

function chooseAndUploadImage() {
    if (!canEditClass()) { showToast('只能编辑今天的记录'); return; }
    var input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/jpeg,image/png,image/webp';
    input.onchange = async function() {
        if (!input.files || !input.files[0]) return;
        try {
            var url = await uploadHistoryImage(await compressHistoryImage(input.files[0]));
            var range = quill.getSelection(true);
            quill.insertEmbed(range.index, 'image', url);
            quill.setSelection(range.index + 1);
            hasUnsavedChanges = true;
            updateUnsavedDot();
        } catch (e) {
            showToast(e.message || '图片上传失败');
        }
    };
    input.click();
}

// 拍照直接插入光标位置：
// - 移动端浏览器：capture 属性直接调起摄像头
// - 桌面端（含触屏电脑的桌面版 Chrome/Edge）：退化为普通文件选择框
function chooseAndCaptureImage() {
    if (!canEditClass()) { showToast('只能编辑今天的记录，先切换到今天'); return; }
    var input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/*';
    // 仅移动端加 capture（桌面版浏览器对 capture 支持有怪癖，加了可能点击无反应）
    if (/Android|iPhone|iPad|iPod|Mobile|Tablet/i.test(navigator.userAgent)) {
        input.setAttribute('capture', 'environment'); // 后置摄像头
    }
    input.onchange = async function() {
        if (!input.files || !input.files[0]) return;
        try {
            var url = await uploadHistoryImage(await compressHistoryImage(input.files[0]));
            var range = quill.getSelection(true);
            quill.insertEmbed(range.index, 'image', url);
            quill.setSelection(range.index + 1);
            hasUnsavedChanges = true;
            updateUnsavedDot();
            showToast('已插入照片');
        } catch (e) {
            showToast(e.message || '照片上传失败');
        }
    };
    input.click();
}

function handlePaste(e) {
    var cd = e.clipboardData || window.clipboardData, imgFile = null;
    if (cd && cd.items) {
        for (var i = 0; i < cd.items.length; i++) {
            var it = cd.items[i];
            if (it.kind === 'file' && it.type && it.type.indexOf('image/') === 0) {
                imgFile = it.getAsFile();
                break;
            }
        }
    }
    if (imgFile) {
        e.preventDefault();
        if (!canEditClass()) { showToast('只能编辑今天的记录'); return; }
        pasteUploadImage(imgFile);
    }
}

async function pasteUploadImage(file) {
    try {
        var url = await uploadHistoryImage(await compressHistoryImage(file));
        var range = quill.getSelection(true);
        quill.insertEmbed(range.index, 'image', url);
        quill.setSelection(range.index + 1);
        hasUnsavedChanges = true;
        updateUnsavedDot();
    } catch (e) {
        showToast(e.message || '图片上传失败');
    }
}

async function uploadHistoryImage(blob) {
    var fd = new FormData();
    fd.append('class_id', classId);
    fd.append('csrf_token', document.getElementById('csrfToken').value);
    fd.append('image', blob, blob.name || 'handwriting.png');
    var r = await (await fetch('upload.php', { method: 'POST', body: fd })).json();
    if (!r.success) throw new Error(r.error || '图片上传失败');
    return r.url;
}

// 大图自动压缩：最长边 ≤1600px + JPEG 0.85（GIF 不压避免丢动画；未超限不处理）
// 服务器 upload.php 图片上限 12MB，压缩后基本不会再被拒
function compressHistoryImage(file) {
    return new Promise(function(resolve, reject) {
        var MAX_DIM = 1600, MAX_BYTES = 12 * 1024 * 1024;
        if (file.type === 'image/gif' || file.size <= MAX_BYTES) { resolve(file); return; }
        var img = new Image();
        var url = URL.createObjectURL(file);
        img.onload = function() {
            URL.revokeObjectURL(url);
            var w = img.naturalWidth, h = img.naturalHeight;
            var scale = Math.min(1, MAX_DIM / Math.max(w, h));
            var cv = document.createElement('canvas');
            cv.width = Math.max(1, Math.round(w * scale));
            cv.height = Math.max(1, Math.round(h * scale));
            var ctx = cv.getContext('2d');
            ctx.fillStyle = '#ffffff'; // JPEG 无透明通道，铺白底
            ctx.fillRect(0, 0, cv.width, cv.height);
            ctx.drawImage(img, 0, 0, cv.width, cv.height);
            cv.toBlob(function(blob2) {
                if (!blob2) { reject(new Error('图片压缩失败')); return; }
                var name = (file.name || 'image').replace(/\.[^.]+$/, '') + '.jpg';
                var out;
                try { out = new File([blob2], name, { type: 'image/jpeg' }); } catch (e) { out = blob2; }
                resolve(out);
            }, 'image/jpeg', 0.85);
        };
        img.onerror = function() { URL.revokeObjectURL(url); reject(new Error('图片读取失败，可能不是有效图片')); };
        img.src = url;
    });
}

var hwPad = null;
function updateHwPageLabel() {
    if (!hwPad) return;
    var el = document.getElementById('hwPageLabel');
    if (el) el.textContent = (hwPad.currentPage() + 1) + '/' + hwPad.pageCount();
}
function openHandwrite() {
    if (!canEditClass()) { showToast('只能编辑今天的记录'); return; }
    document.getElementById('hwModal').classList.add('active');
    document.body.style.overflow = 'hidden';
    var canvas = document.getElementById('hwPad');
    setTimeout(function() {
        hwPad = new WritePad(canvas, {
            pages: true, shapes: true,
            onChange: updateHwPageLabel
        });
        hwPad.resize();
        updateHwPageLabel();
        var active = document.querySelector('.hw-pad-tools button.is-active');
        if (active) hwPad.setTool(active.getAttribute('data-hwtool') || 'pen');
    }, 30);
    var btn = document.getElementById('hwInsertBtn');
    if (btn) { btn.disabled = false; btn.textContent = '插入所有页面'; }
}
function closeHandwrite() {
    document.getElementById('hwModal').classList.remove('active');
    document.body.style.overflow = '';
    hwPad = null;
    var btn = document.getElementById('hwInsertBtn');
    if (btn) { btn.disabled = false; btn.textContent = '插入所有页面'; }
}
function hwSetTool(tool, btn) {
    if (!hwPad) return;
    hwPad.setTool(tool);
    document.querySelectorAll('.hw-pad-tools button[data-hwtool]').forEach(function(b) { b.classList.remove('is-active'); });
    if (btn) btn.classList.add('is-active');
}
function hwUndo() { if (hwPad && !hwPad.undo()) showToast('没有可撤回的笔迹', ''); }
function hwClear() { if (hwPad) hwPad.clear(); }
function hwPrevPage() { if (hwPad) { hwPad.prevPage(); updateHwPageLabel(); } }
function hwNextPage() { if (hwPad) { hwPad.nextPage(); updateHwPageLabel(); } }
function hwAddPage() { if (hwPad) { hwPad.addPage(); updateHwPageLabel(); } }
function hwDeletePage() { if (hwPad) { hwPad.deletePage(); updateHwPageLabel(); } }
function dataUrlToBlob(dataUrl) {
    try {
        var parts = String(dataUrl).split(',');
        var mime = (parts[0].match(/:(.*?);/) || [])[1] || 'image/png';
        var binary = atob(parts[1]);
        var len = binary.length;
        var bytes = new Uint8Array(len);
        for (var i = 0; i < len; i++) bytes[i] = binary.charCodeAt(i);
        return new Blob([bytes], { type: mime });
    } catch (e) {
        return null;
    }
}
async function insertHandwrite() {
    if (!hwPad) { showToast('手写板还在加载，请稍等一下'); return; }
    var images;
    try { images = hwPad.exportDataUrls(1600) || []; }
    catch (e) { showToast('手写内容导出失败'); return; }
    if (!images.length) { showToast('还没有手写内容'); return; }

    var btn = document.getElementById('hwInsertBtn');
    var oldText = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = '正在插入 0/' + images.length; }
    try {
        var urls = [];
        for (var i = 0; i < images.length; i++) {
            var blob = dataUrlToBlob(images[i]);
            if (!blob) throw new Error('第 ' + (i + 1) + ' 页图片生成失败');
            var file = blob;
            try { file = new File([blob], 'handwriting-' + (i + 1) + '.png', { type: 'image/png' }); } catch (e) {}
            urls.push(await uploadHistoryImage(file));
            if (btn) btn.textContent = '正在插入 ' + (i + 1) + '/' + images.length;
        }
        var range = quill.getSelection(true) || { index: quill.getLength() };
        var idx = range.index;
        for (var j = 0; j < urls.length; j++) {
            quill.insertEmbed(idx, 'image', urls[j]);
            idx += 1;
            quill.insertText(idx, '\n', 'user');
            idx += 1;
        }
        quill.setSelection(idx, 0);
        closeHandwrite();
        hasUnsavedChanges = true;
        updateUnsavedDot();
        showToast(urls.length > 1 ? '已插入 ' + urls.length + ' 页手写' : '已插入手写', 'success');
    } catch (e) {
        if (btn) { btn.disabled = false; btn.textContent = oldText; }
        showToast(e.message || '手写图片上传失败');
    }
}

initEditor();
renderCalendar();
</script>
</body>
</html>
