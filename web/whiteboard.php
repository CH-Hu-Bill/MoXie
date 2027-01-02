<?php
/**
 * ============================================================
 * 讲题白板（接入 jiangti-whiteboard-v2）
 * ============================================================
 * 数据：data/classes/{classId}/whiteboard.json + whiteboard_uploads/
 * 接口：whiteboard_api.php（读写 / AI 识题）
 * 图片：whiteboard_image.php（班级鉴权 + HMAC 签名）
 * 手势设置：班级设置 → 讲题白板（settings.json 按班级存储）
 * AI：沿用管理员后台给本班配置的 AI（服务端调用）
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/whiteboard.php';

$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];
requireClassAuth($classId, $class);

$csrfToken = csrfToken();
$wbGestures = whiteboardGetGestures($classId);
$wbHighlightRaw = (string)reqGet('highlight');
$wbHighlight = preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $wbHighlightRaw) ? $wbHighlightRaw : '';

$disableFontZoom = true; // 白板为独立全屏画布，不套全站字号缩放
$pageTitle = '讲题白板';
require 'inc/head.php';
$v = rawurlencode(LW_WEB_VERSION . '.2'); // 静态资源缓存版本（修改白板脚本/样式后递增，避免长缓存旧文件）
?>
<link rel="stylesheet" href="lib/fontawesome/css/all.min.css">
<link rel="stylesheet" href="lib/whiteboard/jsxgraph/jsxgraph.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/tokens.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/base.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/gallery.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/teach.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/vector.css?v=<?php echo $v; ?>">
<link rel="stylesheet" href="whiteboard/css/moxie.css?v=<?php echo $v; ?>">
</head>
<body class="wb-page">
<script>
window.JT_CLASS_ID = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.JT_CSRF_TOKEN = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.JT_GESTURES = <?php echo json_encode($wbGestures, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.JT_HIGHLIGHT = <?php echo json_encode($wbHighlight, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.JT_MAIN_URL = <?php echo json_encode('main.php?id=' . $classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '讲题白板';
require 'inc/header.php';
?>
<div id="wbShell">

<!-- ==================== 首页图集 ==================== -->
<section id="scene-gallery">
  <header class="gal-head">
    <div class="gal-title">
      <h1>讲题白板<span class="gal-dot">。</span></h1>
      <span class="gal-sub">点一张卡片，接着讲</span>
    </div>
    <div class="gal-tools">
      <span class="gal-count" id="gal-count"></span>
    </div>
  </header>

  <div class="gal-scroll" id="gal-scroll">
    <div class="gal-grid" id="gal-grid"></div>
  </div>

  <button class="gb-btn gal-fab" id="gal-add" title="添加一道题" aria-label="添加一道题"><i class="fas fa-plus"></i></button>
</section>

<!-- ==================== 讲题界面 ==================== -->
<section id="scene-teach" class="hidden">
  <!-- 顶部只保留站点统一状态栏（inc/header.php）：返回键在讲题中先保存回图集，再回班级主页 -->
  <div class="teach" id="teach">
    <aside class="q-pane" id="q-pane">
      <div class="q-head">
        <span class="q-badge">题目</span>
        <span class="q-title" id="q-title">题目</span>
        <div class="q-zoom">
          <canvas id="q-size-cv" aria-label="题目字号"></canvas>
          <span class="q-size-val" id="q-size-val">19</span>
        </div>
        <button class="gb-btn gb-icon q-icon-btn" id="q-edit" type="button" title="编辑题目" aria-label="编辑题目"><i class="fas fa-pen-to-square"></i></button>
      </div>
      <div class="q-scroll" id="q-scroll">
        <div class="q-body" id="q-body"></div>
        <canvas class="q-anno" id="q-anno"></canvas>
      </div>
    </aside>

    <div class="splitter" id="splitter" role="separator" aria-label="拖动调整题目区宽度" title="拖动调整宽度，双击复位"></div>

    <main class="board-pane" id="board-pane">
      <div class="board-host" id="board-host"><canvas id="main-canvas"></canvas></div>
    </main>
  </div>
</section>

</div><!-- /wbShell -->

<div id="add-modal" class="hidden"></div>
<div id="toast-container"></div>

<script>
window.MathJax = {
  tex:{ inlineMath:[['$','$'],['\\(','\\)']] },
  svg:{ fontCache:'none' },
  startup:{ typeset:false },
  options:{ renderActions:{ addMenu:[] } }
};
</script>
<script src="common.js?v=15"></script>
<script src="lib/whiteboard/mathjax-tex-svg.js"></script>
<script src="whiteboard/js/core.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/ai.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/settings.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/question.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/store.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/gestures.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/slider.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/vector.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/wheel.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/floats.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/teach.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/gallery.js?v=<?php echo $v; ?>"></script>
<script src="whiteboard/js/boot.js?v=<?php echo $v; ?>"></script>
</body>
</html>
