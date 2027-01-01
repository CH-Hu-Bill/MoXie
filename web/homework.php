<?php
/**
 * ============================================================
 * 作业展示（listenwrite 2.2 新增）
 * ============================================================
 *
 * 背景：同学每天要把作业抄到黑板上，容易被擦掉、也看不清。
 * 目标：Web 端统一记录每天各科作业，并在展示大屏（display.php）上大字呈现。
 *
 * 结构：
 *   - 落地页：左「历史」/ 右「And now」两块大字分区
 *   - And now：当天各科作业卡片（瀑布流），右下角悬浮按钮添加
 *   - 历史：左日历选日期 + 右当日作业
 *
 * 规则（已与需求确认）：
 *   - 每天每科只能一条；已添加的学科在选科时置灰
 *   - 全班同学都能添加 / 修改 / 删除
 *   - 仅 Web 端（APP 暂不做）
 *
 * 数据：data/classes/{classId}/homework.json
 *   [{ id, date, subject, content, created_at, updated_at, created_by }]
 *
 * URL 参数：
 *   ?id={classId}        必填
 *   ?view=today|history  直接进入某视图（可选）
 *   ?date=YYYY-MM-DD     历史视图定位日期（可选）
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';

$csrfToken = csrfToken();
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];
requireClassAuth($classId, $class);

/** 学科固定顺序 + 中文名（与 display.php 保持一致） */
function homeworkSubjects()
{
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

/** 读取全部作业（数组） */
function homeworkAll($classId)
{
    try {
        $list = Database::getClassData($classId, 'homework');
        return is_array($list) ? $list : [];
    } catch (Throwable $e) {
        return [];
    }
}

// ===== POST：保存 / 删除 / AI 识别 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    requireCsrf();
    $action = (string)$_POST['action'];

    if ($action === 'save_homework') {
        $date = trim((string)reqPost('date'));
        $subject = trim((string)reqPost('subject'));
        $content = trim((string)reqPost('content'));
        $subjects = homeworkSubjects();

        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
            echo json_encode(['success' => false, 'error' => '日期格式不正确']); exit;
        }
        // 只允许「今天」及以前，避免误填未来日期导致大屏提前显示
        if ($date > date('Y-m-d')) {
            echo json_encode(['success' => false, 'error' => '不能给未来日期布置作业']); exit;
        }
        if (!isset($subjects[$subject])) {
            echo json_encode(['success' => false, 'error' => '学科无效']); exit;
        }
        $content = sanitizePlainText($content);
        if ($content === '') {
            echo json_encode(['success' => false, 'error' => '作业内容不能为空']); exit;
        }
        if (mb_strlen($content) > 2000) {
            echo json_encode(['success' => false, 'error' => '作业内容不能超过 2000 字']); exit;
        }

        $saved = null;
        $err = '';
        Database::updateClassData($classId, 'homework', function ($latest) use ($date, $subject, $content, &$saved, &$err) {
            if (!is_array($latest)) $latest = [];
            $now = date('Y-m-d H:i:s');
            foreach ($latest as $i => $item) {
                if (!is_array($item)) continue;
                if ((string)($item['date'] ?? '') === $date && (string)($item['subject'] ?? '') === $subject) {
                    // 一天每科一条：命中即更新
                    $latest[$i]['content'] = $content;
                    $latest[$i]['updated_at'] = $now;
                    $saved = $latest[$i];
                    return $latest;
                }
            }
            $item = [
                'id' => bin2hex(random_bytes(12)),
                'date' => $date,
                'subject' => $subject,
                'content' => $content,
                'created_at' => $now,
                'updated_at' => $now,
                'created_by' => '网页',
            ];
            $latest[] = $item;
            $saved = $item;
            return $latest;
        });
        if ($saved === null) {
            echo json_encode(['success' => false, 'error' => '保存失败，请重试']); exit;
        }
        echo json_encode(['success' => true, 'item' => $saved], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete_homework') {
        $id = trim((string)reqPost('id'));
        if (!preg_match('/\A[a-f0-9]{16,32}\z/', $id)) {
            echo json_encode(['success' => false, 'error' => '参数无效']); exit;
        }
        $found = false;
        Database::updateClassData($classId, 'homework', function ($latest) use ($id, &$found) {
            if (!is_array($latest)) return [];
            $out = [];
            foreach ($latest as $item) {
                if (is_array($item) && (string)($item['id'] ?? '') === $id) { $found = true; continue; }
                $out[] = $item;
            }
            return $out;
        });
        if (!$found) {
            echo json_encode(['success' => false, 'error' => '这条作业已不存在']); exit;
        }
        echo json_encode(['success' => true]); exit;
    }

    if ($action === 'ai_recognize') {
        require_once 'inc/api.php';
        $dataUrl = (string)reqPost('image');
        if (strlen($dataUrl) > 6 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => '图片过大，请缩小书写范围后重试']); exit;
        }
        if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#i', $dataUrl)) {
            echo json_encode(['success' => false, 'error' => '图片格式不支持']); exit;
        }
        // 未配置 AI / 不支持视觉：给出明确可执行的提示（AI 配置已收归管理员后台）
        if (!AIClient::isConfigured($classId)) {
            echo json_encode(['success' => false, 'error' => '本班还没有配置 AI，请联系管理员在后台「AI 配置」中填写接口地址、密钥和模型'], JSON_UNESCAPED_UNICODE); exit;
        }
        $cap = AIClient::visionCapability($classId);
        if ($cap === false) {
            echo json_encode(['success' => false, 'error' => '当前班级配置的 AI 模型不支持图片识别（视觉能力），请联系管理员在后台「AI 配置」中更换支持视觉的模型'], JSON_UNESCAPED_UNICODE); exit;
        }
        $subject = trim((string)reqPost('subject'));
        $subjects = homeworkSubjects();
        $subjectName = $subjects[$subject] ?? '';
        $r = AIClient::recognizeHandwriting($classId, $dataUrl, $subjectName);
        if (empty($r['success'])) {
            $errMsg = (string)($r['error'] ?? '识别失败');
            // 管理员可能误选了「支持视觉」：服务商明确拒绝图片输入时，直接提示联系管理员核对
            if (preg_match('/image|vision|visual|multimodal|多模态|图片|unsupported|invalid.{0,12}(content|type)/i', $errMsg)) {
                $errMsg .= '（当前模型可能不支持图片识别，请联系管理员在后台「AI 配置」中核对视觉能力或更换支持视觉的模型）';
            }
            echo json_encode(['success' => false, 'error' => $errMsg], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['success' => true, 'text' => (string)$r['text'], 'message' => (string)($r['message'] ?? '')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => false, 'error' => '未知操作']); exit;
}

$subjects = homeworkSubjects();
$allHomework = homeworkAll($classId);

// 按日期分组：{date: {subject: item}}
$byDate = [];
foreach ($allHomework as $item) {
    if (!is_array($item)) continue;
    $d = (string)($item['date'] ?? '');
    $s = (string)($item['subject'] ?? '');
    if ($d === '' || !isset($subjects[$s])) continue;
    $byDate[$d][$s] = $item;
}
krsort($byDate);

$today = date('Y-m-d');
$todayItems = [];
foreach ($subjects as $key => $label) {
    if (isset($byDate[$today][$key])) $todayItems[] = $byDate[$today][$key];
}

// 给前端：日期 → 学科数量（日历打点）
$dateCounts = [];
foreach ($byDate as $d => $map) $dateCounts[$d] = count($map);

// 2.2.x：AI 视觉能力三态（yes/no/unknown）。
// 必须在输出 <script> 之前算好：之前写在 <script> 后面，PHP 8 会抛出
// “Undefined variable $hwVision”，警告文本被塞进 JS 字符串 → 整段脚本语法错误
// → 页面上除返回键外所有按钮都点不动。这类顺序问题一律以「先算后用」为准。
$hwVision = 'unknown';
$hwAiModel = '';
try {
    $hwSettings = Database::getSettings();
    $hwAi = is_array($hwSettings) ? ($hwSettings['ai_' . $classId] ?? null) : null;
    if (is_array($hwAi)) {
        $hwAiModel = trim((string)($hwAi['model'] ?? ''));
        $v = (string)($hwAi['vision'] ?? '');
        if (in_array($v, ['yes', 'no', 'unknown'], true)) {
            $hwVision = $v;
        } else {
            // 老数据：按旧的布尔字段回推
            $legacy = $hwAi['vision_supported'] ?? null;
            $hwVision = $legacy === true ? 'yes' : ($legacy === false ? 'no' : 'unknown');
        }
    }
} catch (Throwable $e) {
    $hwVision = 'unknown';
    $hwAiModel = '';
}

$pageTitle = '作业';
require 'inc/head.php';
?>
<link rel="stylesheet" href="homework.css?v=4">
<body>
<script>
var CSRF_TOKEN = '<?php echo $csrfToken; ?>';
var HW_CID = '<?php echo htmlspecialchars($classId, ENT_QUOTES, 'UTF-8'); ?>';
var HW_TODAY = '<?php echo $today; ?>';
var HW_SUBJECTS = <?php echo json_encode($subjects, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var HW_BY_DATE = <?php echo json_encode($byDate, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var HW_DATE_COUNTS = <?php echo json_encode($dateCounts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var HW_INIT_VIEW = '<?php echo in_array(reqGet('view'), ['today', 'history'], true) ? reqGet('view') : 'home'; ?>';
var HW_INIT_DATE = '<?php echo preg_match('/\A\d{4}-\d{2}-\d{2}\z/', reqGet('date')) ? reqGet('date') : ''; ?>';
// 用 json_encode 输出枚举值：即使将来这里出任何 PHP 提示，也不会破坏 JS 字符串
var HW_VISION = <?php echo json_encode($hwVision); ?>;
</script>
<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '作业';
// 2.2.x：顶部栏只做状态显示（不放视图切换，避免挤占公告跑马灯）。
// 视图切换由落地页两块大字 + 页内「返回」按钮完成。
$rightContent = '<span class="hw-status" id="hwNavStatus" aria-live="polite"></span>';
require 'inc/header.php';
?>

<div class="content hw-content">

  <!-- ===== 落地页：左「历史」/ 右「And now」 ===== -->
  <div class="hw-home" id="hwHome">
    <div class="hw-tile hw-tile-history" onclick="showHomeView('history', true)" role="button" tabindex="0">
      <div class="hw-tile-icon">
        <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
      </div>
      <div class="hw-tile-title">历史</div>
      <div class="hw-tile-sub">按日期翻看之前布置过的作业</div>
    </div>
    <div class="hw-tile hw-tile-now" onclick="showHomeView('today', true)" role="button" tabindex="0">
      <div class="hw-tile-icon">
        <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 013 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
      </div>
      <div class="hw-tile-title">And now</div>
      <div class="hw-tile-sub">今天要写的作业</div>
    </div>
  </div>

  <!-- ===== 当天作业 ===== -->
  <div class="hw-view" id="hwToday" style="display:none;">
    <div class="hw-board" id="hwBoard"></div>
  </div>

  <!-- ===== 历史 ===== -->
  <div class="hw-view hw-view-history" id="hwHistory" style="display:none;">
    <div class="hw-history-split">
      <div class="hw-cal-wrap">
        <div class="hw-cal-head">
          <button type="button" class="hw-cal-nav" onclick="calShift(-1)" aria-label="上个月">‹</button>
          <span class="hw-cal-title" id="hwCalTitle"></span>
          <button type="button" class="hw-cal-nav" onclick="calShift(1)" aria-label="下个月">›</button>
        </div>
        <div class="hw-cal-week">
          <span>一</span><span>二</span><span>三</span><span>四</span><span>五</span><span>六</span><span>日</span>
        </div>
        <div class="hw-cal-grid" id="hwCalGrid"></div>
      </div>
      <div class="hw-history-body" id="hwHistoryBody">
        <div class="empty-state"><div class="icon">
          <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="#ccc" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        </div><div>先在左边选一个日期</div></div>
      </div>
    </div>
  </div>
</div>

<!-- 右下角悬浮添加按钮（仅当天视图显示） -->
<button type="button" class="hw-fab" id="hwFab" onclick="openSubjectPicker()" title="添加作业" aria-label="添加作业" style="display:none;">+</button>

<!-- ===== 选学科弹窗 ===== -->
<div class="hw-mask" id="hwSubjectModal">
  <div class="hw-dialog hw-dialog-subject" role="dialog" aria-modal="true" aria-labelledby="hwSubjectTitle">
    <div class="hw-dialog-head">
      <span id="hwSubjectTitle">选择要添加的学科</span>
      <button type="button" class="hw-x" onclick="closeSubjectPicker()" aria-label="关闭">×</button>
    </div>
    <div class="hw-subject-grid" id="hwSubjectGrid"></div>
    <div class="hw-dialog-foot">
      <button type="button" class="btn btn-secondary" onclick="closeSubjectPicker()">取消</button>
    </div>
  </div>
</div>

<!-- ===== 作业编辑弹窗：上下 6:4 ===== -->
<div class="hw-mask" id="hwEditorModal">
  <div class="hw-dialog hw-dialog-editor" role="dialog" aria-modal="true" aria-labelledby="hwEditorTitle">
    <div class="hw-dialog-head">
      <span id="hwEditorTitle">语文 · 作业</span>
      <button type="button" class="hw-x" onclick="closeEditor()" aria-label="关闭">×</button>
    </div>

    <!-- 上：手写板（6） -->
    <div class="hw-pad-zone">
      <div class="hw-pad-toolbar">
        <div class="hw-tools">
          <button type="button" class="hw-tool is-active" id="hwToolPen" onclick="setPadTool('pen')" title="画笔">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.828 2.828 0 114 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg>
            <span>笔</span>
          </button>
          <button type="button" class="hw-tool" id="hwToolEraser" onclick="setPadTool('eraser')" title="橡皮">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 20H8.5L3 14.5 13.5 4l7 7z"/><line x1="6" y1="11" x2="13" y2="18"/></svg>
            <span>橡皮</span>
          </button>
          <button type="button" class="hw-tool" id="hwToolUndo" onclick="padUndo()" title="撤回">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7v6h6"/><path d="M3.5 13a9 9 0 101.6-7.4L3 7"/></svg>
            <span>撤回</span>
          </button>
        </div>
        <div class="hw-pad-tip">单指书写 · 双指缩放/拖动</div>
        <button type="button" class="hw-ai-btn" id="hwAiBtn" onclick="aiRecognize()"<?php echo $hwVision === 'no' ? ' aria-disabled="true" title="当前班级 AI 模型不支持图片识别，请联系管理员在后台「AI 配置」中更换支持视觉的模型"' : ''; ?>>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:4px;"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg>AI 转文本
        </button>
      </div>
      <?php if ($hwVision === 'no'): ?>
      <div class="hw-vision-warn" id="hwVisionWarn" role="status">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <span>当前班级配置的 AI 模型<?php echo $hwAiModel !== '' ? '（' . htmlspecialchars($hwAiModel, ENT_QUOTES, 'UTF-8') . '）' : ''; ?>不支持图片识别，手写「AI 转文本」暂不可用。请联系管理员在后台「AI 配置」中更换支持视觉的模型，或先用下方文字框填写。</span>
      </div>
      <?php endif; ?>
      <div class="hw-pad-canvas-wrap">
        <canvas id="hwPad" class="hw-pad-canvas"></canvas>
        <div class="hw-pad-empty" id="hwPadEmpty">在这里手写作业内容（也可以只填下面的文字）</div>
      </div>
    </div>

    <!-- 下：文字输入（4） -->
    <div class="hw-text-zone">
      <label class="hw-text-label" for="hwText">作业内容（可直接编辑）</label>
      <textarea id="hwText" class="input hw-textarea" placeholder="例如：课本 P42 第 3-8 题；背诵《春》全文。"></textarea>
    </div>

    <div class="hw-dialog-foot">
      <button type="button" class="btn btn-secondary" onclick="closeEditor()">取消</button>
      <button type="button" class="btn btn-primary" id="hwSaveBtn" onclick="saveHomework()">保存</button>
    </div>
  </div>
</div>

<!-- 顶部返回键依赖 common.js 的 showOkOverlayThen；此前漏引导致按钮失效 -->
<script src="common.js?v=15"></script>
<script src="lib/homework_pad.js?v=1"></script>
<script src="homework.js?v=3"></script>
</body>
</html>
