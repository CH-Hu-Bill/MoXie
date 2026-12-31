<?php
/**
 * 2.6.0 「饿了么」菜单日程
 * 班级菜单日程管理：日历式列表 + 编辑 + CSV 导入/模板 + AI 识图
 * 数据：data/classes/{classId}/menu.json
 */
require_once 'inc/db.php';
require_once 'inc/security.php';
require_once 'inc/menu.php';
require_once 'inc/api.php';

$csrfToken = csrfToken();
$classId = reqGet('id');
if (!$classId) { header('Location: index.php'); exit; }
$classes = Database::getClasses();
if (!isset($classes[$classId])) { header('Location: index.php'); exit; }
$class = $classes[$classId];
requireClassAuth($classId, $class);

// CSV 模板下载
if (isset($_GET['template']) && $_GET['template'] === '1') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="menu-template.csv"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
    echo menuCsvLine(['日期', '时间', '餐次', '菜品']);
    echo menuCsvLine(['2026-01-01', '12:00', '午餐', '米饭|番茄炒蛋|青椒肉丝']);
    echo menuCsvLine(['2026-01-01', '18:00', '晚餐', '面条|卤蛋']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    requireCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $action = (string)$_POST['action'];

    if ($action === 'save_item') {
        $editId = trim((string)reqPost('id'));
        if ($editId !== '' && !preg_match('/\A[a-f0-9]{16,32}\z/D', $editId)) {
            echo json_encode(['success' => false, 'error' => '参数无效'], JSON_UNESCAPED_UNICODE); exit;
        }
        try {
            $normalized = menuNormalizeItem([
                'date' => reqPost('date'),
                'time' => reqPost('time'),
                'meal' => reqPost('meal'),
                'dishes' => reqPost('dishes'),
            ]);
            $saved = menuSaveItem($classId, $normalized, $editId);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => '保存失败，请重试'], JSON_UNESCAPED_UNICODE); exit;
        }
        echo json_encode(['success' => true, 'item' => $saved], JSON_UNESCAPED_UNICODE); exit;
    }

    if ($action === 'delete_item') {
        $id = trim((string)reqPost('id'));
        if (!preg_match('/\A[a-f0-9]{16,32}\z/D', $id)) {
            echo json_encode(['success' => false, 'error' => '参数无效'], JSON_UNESCAPED_UNICODE); exit;
        }
        $ok = menuDeleteItem($classId, $id);
        echo json_encode(['success' => $ok, 'error' => $ok ? '' : '这条菜单已不存在'], JSON_UNESCAPED_UNICODE); exit;
    }

    if ($action === 'import_csv') {
        $f = $_FILES['csv'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            echo json_encode(['success' => false, 'error' => '请选择 CSV 文件'], JSON_UNESCAPED_UNICODE); exit;
        }
        if (($f['size'] ?? 0) <= 0 || ($f['size'] ?? 0) > 2 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'CSV 文件过大（上限 2MB）'], JSON_UNESCAPED_UNICODE); exit;
        }
        [$items, $errors] = menuParseCsv((string)file_get_contents($f['tmp_name']));
        if (!$items) {
            echo json_encode(['success' => false, 'error' => '没有可导入的有效行' . ($errors ? '：' . $errors[0] : ''), 'errors' => $errors], JSON_UNESCAPED_UNICODE); exit;
        }
        $imported = 0;
        Database::updateClassData($classId, 'menu', function ($latest) use ($items, &$imported) {
            if (!is_array($latest)) $latest = [];
            $now = date('Y-m-d H:i:s');
            foreach ($items as $it) {
                $latest[] = array_merge($it, ['id' => bin2hex(random_bytes(12)), 'updated_at' => $now]);
                $imported++;
            }
            return $latest;
        });
        echo json_encode(['success' => true, 'imported' => $imported, 'errors' => array_slice($errors, 0, 8)], JSON_UNESCAPED_UNICODE); exit;
    }

    if ($action === 'ai_recognize') {
        $dataUrl = (string)reqPost('image');
        if (strlen($dataUrl) > 6 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => '图片过大，请缩小后重试'], JSON_UNESCAPED_UNICODE); exit;
        }
        if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#i', $dataUrl)) {
            echo json_encode(['success' => false, 'error' => '图片格式不支持'], JSON_UNESCAPED_UNICODE); exit;
        }
        if (!AIClient::isConfigured($classId)) {
            echo json_encode(['success' => false, 'error' => '本班还没有配置 AI，请联系管理员在后台「AI 配置」中填写接口地址、密钥和模型'], JSON_UNESCAPED_UNICODE); exit;
        }
        $cap = AIClient::visionCapability($classId);
        if ($cap === false) {
            echo json_encode(['success' => false, 'error' => '当前班级配置的 AI 模型不支持图片识别（视觉能力），请联系管理员更换支持视觉的模型，或改用 CSV 导入'], JSON_UNESCAPED_UNICODE); exit;
        }
        $r = AIClient::recognizeMenu($classId, $dataUrl);
        if (empty($r['success'])) {
            echo json_encode(['success' => false, 'error' => (string)($r['error'] ?? '识别失败')], JSON_UNESCAPED_UNICODE); exit;
        }
        $savedCount = 0; $skipped = [];
        $today = date('Y-m-d');
        $valid = [];
        foreach (($r['items'] ?? []) as $raw) {
            $date = trim((string)($raw['date'] ?? ''));
            if ($date === '') $date = $today; // 缺失日期默认今天，用户可在日程表里改
            try {
                $valid[] = menuNormalizeItem([
                    'date' => $date,
                    'time' => (string)($raw['time'] ?? ''),
                    'meal' => (string)($raw['meal'] ?? ''),
                    'dishes' => $raw['dishes'] ?? [],
                ]);
            } catch (Throwable $e) {
                $skipped[] = $e->getMessage();
            }
        }
        if (!$valid) {
            echo json_encode(['success' => false, 'error' => '识别到的内容缺少菜名或格式无效，请改为手动添加'], JSON_UNESCAPED_UNICODE); exit;
        }
        Database::updateClassData($classId, 'menu', function ($latest) use ($valid, &$savedCount) {
            if (!is_array($latest)) $latest = [];
            $now = date('Y-m-d H:i:s');
            foreach ($valid as $it) {
                $latest[] = array_merge($it, ['id' => bin2hex(random_bytes(12)), 'updated_at' => $now]);
                $savedCount++;
            }
            return $latest;
        });
        echo json_encode(['success' => true, 'saved' => $savedCount, 'skipped' => count($skipped)], JSON_UNESCAPED_UNICODE); exit;
    }

    echo json_encode(['success' => false, 'error' => '未知操作'], JSON_UNESCAPED_UNICODE); exit;
}

$items = menuList($classId);
$csrfToken = csrfToken();
$aiConfigured = AIClient::isConfigured($classId);
$aiVision = $aiConfigured ? AIClient::visionCapability($classId) : false;
$today = date('Y-m-d');
// 按日期分组
$byDate = [];
foreach ($items as $it) $byDate[$it['date']][] = $it;
ksort($byDate);
?>
<?php $pageTitle = '饿了么 · 菜单日程'; require 'inc/head.php'; ?>
<style>
.menu-page { max-width: 1100px; margin: 0 auto; padding: 16px 16px 96px; width: 100%; }
.menu-hero { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
.menu-hero h1 { font-family: var(--font-heading); font-size: 28px; color: var(--pencil); display: flex; align-items: center; gap: 8px; }
.menu-tools { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.menu-tools .btn { box-shadow: 2px 2px 0 var(--pencil); }
.menu-tip { font-size: 14px; color: #8c8479; margin-bottom: 16px; line-height: 1.6; }
.menu-date-group { margin-bottom: 18px; }
.menu-date-head { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; flex-wrap: wrap; }
.menu-date-title { font-family: var(--font-heading); font-size: 21px; color: var(--pencil); }
.menu-date-week { font-size: 15px; color: var(--blue); background: var(--white); border: 1.5px solid var(--pencil); border-radius: var(--wobbly-sm); padding: 1px 8px; }
.menu-date-today { color: var(--red); border-color: var(--red); background: #fff3f2; }
.menu-date-add { margin-left: auto; }
.menu-cards { display: flex; flex-direction: column; gap: 10px; }
.menu-card { background: var(--white); border: 2.5px solid var(--pencil); border-radius: var(--wobbly); box-shadow: var(--shadow-sm); padding: 12px 16px; display: flex; gap: 14px; align-items: flex-start; }
.menu-card-time { flex-shrink: 0; min-width: 84px; text-align: center; font-family: var(--font-heading); font-size: 19px; color: var(--pencil); background: var(--post-it); border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); padding: 5px 8px; }
.menu-card-time.is-missing { background: #f3efe7; color: #8c8479; font-size: 14px; }
.menu-card-body { flex: 1; min-width: 0; }
.menu-card-meal { font-family: var(--font-heading); font-size: 17px; color: var(--blue); margin-bottom: 4px; }
.menu-dishes { display: flex; flex-wrap: wrap; gap: 6px; }
.menu-dish { font-size: 16px; padding: 2px 10px; background: var(--paper); border: 1.5px solid var(--old-paper); border-radius: var(--wobbly-sm); color: var(--pencil); }
.menu-card-actions { display: flex; gap: 6px; flex-shrink: 0; }
.menu-card-actions button { width: 34px; height: 34px; border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); background: var(--white); cursor: pointer; box-shadow: 2px 2px 0 var(--pencil); font-size: 15px; color: var(--pencil); }
.menu-card-actions button:hover { background: var(--post-it); }
.menu-card-actions button.del:hover { background: #ffe7e3; color: var(--red); border-color: var(--red); }
.menu-empty { text-align: center; padding: 50px 20px; color: #999; font-size: 17px; }
.menu-fab { position: fixed; right: 24px; bottom: 24px; width: 62px; height: 62px; border-radius: var(--wobbly); background: var(--pencil); color: var(--white); border: 3px solid var(--pencil); box-shadow: var(--shadow-md); font-size: 34px; line-height: 1; cursor: pointer; z-index: 600; display: flex; align-items: center; justify-content: center; }
.menu-fab:hover { background: var(--blue); transform: translate(-1px,-1px); }
.menu-form-row { display: flex; gap: 10px; flex-wrap: wrap; }
.menu-form-row .form-group { flex: 1 1 150px; }
.menu-form-row .form-group.small { flex: 0 0 120px; }
@media (max-width: 640px) {
  .menu-card { flex-wrap: wrap; }
  .menu-card-actions { width: 100%; justify-content: flex-end; }
  .menu-fab { right: 16px; bottom: 16px; }
}
</style>
<body>
<script>var CSRF_TOKEN='<?php echo $csrfToken; ?>';</script>
<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '饿了么 · 菜单日程';
require 'inc/header.php';
?>
<div class="menu-page">
  <div class="menu-hero">
    <h1>
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11h18"/><path d="M5 11a7 7 0 0114 0"/><path d="M7 21h10"/><path d="M12 4V2"/><path d="M4 15h16"/></svg>
      饿了么
    </h1>
    <div class="menu-tools">
      <button type="button" class="btn btn-sm" onclick="downloadTemplate()">下载 CSV 模板</button>
      <button type="button" class="btn btn-sm" onclick="document.getElementById('csvFile').click()">导入 CSV</button>
      <input type="file" id="csvFile" accept=".csv,text/csv" style="display:none" onchange="importCsv(this)">
      <button type="button" class="btn btn-sm" id="aiBtn" onclick="document.getElementById('aiFile').click()" <?php echo $aiVision === false ? 'disabled title="当前班级 AI 不支持视觉识别"' : ''; ?>>AI 识图添加</button>
      <input type="file" id="aiFile" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="aiRecognize(this)">
    </div>
  </div>
  <div class="menu-tip">
    按日期记录开饭时间和菜品；时间可以留空，之后点编辑补充。展示大屏会显示离当前时间最近的一餐。
    <?php if ($aiConfigured && $aiVision === false): ?><span style="color:var(--red);">当前班级 AI 未开启视觉能力，AI 识图不可用。</span><?php endif; ?>
  </div>

  <?php if (!$byDate): ?>
    <div class="menu-empty">
      <div style="font-size:42px;margin-bottom:10px;">🍚</div>
      还没有菜单安排，点击右下角「＋」添加，或导入 CSV / AI 识图。
    </div>
  <?php else: foreach ($byDate as $date => $dayItems): ?>
    <div class="menu-date-group" data-date="<?php echo htmlspecialchars($date); ?>">
      <div class="menu-date-head">
        <span class="menu-date-title"><?php echo htmlspecialchars($date); ?></span>
        <span class="menu-date-week<?php echo $date === $today ? ' menu-date-today' : ''; ?>"><?php echo $date === $today ? '今天 · ' : ''; ?>周<?php echo menuWeekdayCn($date); ?></span>
        <button type="button" class="btn btn-sm menu-date-add" onclick="openItemModal('', '<?php echo htmlspecialchars($date); ?>')">＋ 添加这一天</button>
      </div>
      <div class="menu-cards">
        <?php foreach ($dayItems as $it): ?>
        <div class="menu-card" data-id="<?php echo htmlspecialchars($it['id']); ?>">
          <div class="menu-card-time<?php echo $it['time'] === '' ? ' is-missing' : ''; ?>"><?php echo $it['time'] !== '' ? htmlspecialchars($it['time']) : '时间待定'; ?></div>
          <div class="menu-card-body">
            <?php if ($it['meal'] !== ''): ?><div class="menu-card-meal"><?php echo htmlspecialchars($it['meal']); ?></div><?php endif; ?>
            <div class="menu-dishes">
              <?php foreach ($it['dishes'] as $dish): ?><span class="menu-dish"><?php echo htmlspecialchars($dish); ?></span><?php endforeach; ?>
            </div>
          </div>
          <div class="menu-card-actions">
            <button type="button" title="编辑" onclick="openItemModal(<?php echo htmlspecialchars(json_encode($it['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">✎</button>
            <button type="button" class="del" title="删除" onclick="deleteItem(<?php echo htmlspecialchars(json_encode($it['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">×</button>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; endif; ?>
</div>

<button type="button" class="menu-fab" title="添加菜单" onclick="openItemModal('', '<?php echo $today; ?>')">＋</button>

<div class="modal" id="itemModal">
  <div class="modal-content" style="max-width:520px;">
    <div class="modal-title" id="itemModalTitle">添加菜单</div>
    <input type="hidden" id="itemId">
    <div class="menu-form-row">
      <div class="form-group"><label>日期 *</label><input type="date" id="itemDate" class="input"></div>
      <div class="form-group small"><label>开饭时间</label><input type="time" id="itemTime" class="input"></div>
      <div class="form-group small"><label>餐次（可选）</label><input type="text" id="itemMeal" class="input" maxlength="20" placeholder="午餐"></div>
    </div>
    <div class="form-group">
      <label>菜品（每行一个，或用 | 分隔） *</label>
      <textarea id="itemDishes" class="textarea" rows="5" placeholder="米饭&#10;番茄炒蛋&#10;青椒肉丝"></textarea>
    </div>
    <div class="modal-btns">
      <button type="button" class="cancel" onclick="closeModal('itemModal')">取消</button>
      <button type="button" class="submit" id="itemSaveBtn" onclick="saveItem()">保存</button>
    </div>
  </div>
</div>

<script src="common.js?v=15"></script>
<script>
var MENU_ITEMS = <?php echo json_encode($items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var MENU_CLASS_ID = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function openItemModal(id, date) {
  var it = null;
  if (id) { for (var i = 0; i < MENU_ITEMS.length; i++) if (MENU_ITEMS[i].id === id) { it = MENU_ITEMS[i]; break; } }
  document.getElementById('itemId').value = it ? it.id : '';
  document.getElementById('itemDate').value = it ? it.date : (date || '');
  document.getElementById('itemTime').value = it ? it.time : '';
  document.getElementById('itemMeal').value = it ? it.meal : '';
  document.getElementById('itemDishes').value = it ? it.dishes.join('\n') : '';
  document.getElementById('itemModalTitle').textContent = it ? '编辑菜单' : '添加菜单';
  document.getElementById('itemModal').classList.add('active');
}
async function saveItem() {
  var btn = document.getElementById('itemSaveBtn');
  var fd = new FormData();
  fd.append('action', 'save_item');
  fd.append('id', document.getElementById('itemId').value);
  fd.append('date', document.getElementById('itemDate').value);
  fd.append('time', document.getElementById('itemTime').value);
  fd.append('meal', document.getElementById('itemMeal').value.trim());
  fd.append('dishes', document.getElementById('itemDishes').value);
  fd.append('csrf_token', CSRF_TOKEN);
  btn.disabled = true; btn.textContent = '保存中…';
  try {
    var d = await (await fetch('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID), { method: 'POST', body: fd })).json();
    if (!d.success) { showToast(d.error || '保存失败', 'error'); return; }
    closeModal('itemModal');
    showOkOverlayThen('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID));
  } catch (e) { showToast('网络错误', 'error'); }
  finally { btn.disabled = false; btn.textContent = '保存'; }
}
async function deleteItem(id) {
  if (!await lwConfirm('确定删除这条菜单安排吗？', { title: '删除菜单', okText: '删除', danger: true })) return;
  var fd = new FormData();
  fd.append('action', 'delete_item'); fd.append('id', id); fd.append('csrf_token', CSRF_TOKEN);
  try {
    var d = await (await fetch('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID), { method: 'POST', body: fd })).json();
    if (!d.success) { showToast(d.error || '删除失败', 'error'); return; }
    showToast('已删除', 'success');
    showOkOverlayThen('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID));
  } catch (e) { showToast('网络错误', 'error'); }
}
function downloadTemplate() {
  showOkOverlayThen('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID) + '&template=1');
}
async function importCsv(input) {
  if (!input.files || !input.files[0]) return;
  var fd = new FormData();
  fd.append('action', 'import_csv'); fd.append('csv', input.files[0]); fd.append('csrf_token', CSRF_TOKEN);
  input.value = '';
  showToast('正在导入 CSV…', '');
  try {
    var d = await (await fetch('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID), { method: 'POST', body: fd })).json();
    if (!d.success) { showToast(d.error || '导入失败', 'error'); return; }
    showToast('已导入 ' + d.imported + ' 条' + (d.errors && d.errors.length ? '，' + d.errors.length + ' 行有误' : ''), 'success');
    showOkOverlayThen('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID));
  } catch (e) { showToast('网络错误', 'error'); }
}
function compressMenuImage(file) {
  return new Promise(function(resolve, reject) {
    var url = URL.createObjectURL(file);
    var img = new Image();
    img.onload = function() {
      URL.revokeObjectURL(url);
      var maxEdge = 1600;
      var scale = Math.min(1, maxEdge / Math.max(img.naturalWidth, img.naturalHeight));
      var cv = document.createElement('canvas');
      cv.width = Math.max(1, Math.round(img.naturalWidth * scale));
      cv.height = Math.max(1, Math.round(img.naturalHeight * scale));
      var ctx = cv.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, cv.width, cv.height);
      ctx.drawImage(img, 0, 0, cv.width, cv.height);
      resolve(cv.toDataURL('image/jpeg', 0.85));
    };
    img.onerror = function() { URL.revokeObjectURL(url); reject(new Error('图片读取失败')); };
    img.src = url;
  });
}
async function aiRecognize(input) {
  if (!input.files || !input.files[0]) return;
  var btn = document.getElementById('aiBtn');
  input.value = '';
  btn.disabled = true; var old = btn.textContent; btn.textContent = '识别中…';
  try {
    var dataUrl = await compressMenuImage(input.files[0]);
    var fd = new FormData();
    fd.append('action', 'ai_recognize'); fd.append('image', dataUrl); fd.append('csrf_token', CSRF_TOKEN);
    var d = await (await fetch('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID), { method: 'POST', body: fd })).json();
    if (!d.success) { showToast(d.error || '识别失败', 'error'); return; }
    showToast('已识别并添加 ' + d.saved + ' 条' + (d.skipped ? '，跳过 ' + d.skipped + ' 条' : '') + '，缺失的时间请点击编辑补充', 'success');
    showOkOverlayThen('menu.php?id=' + encodeURIComponent(MENU_CLASS_ID));
  } catch (e) { showToast(e.message || '识别失败', 'error'); }
  finally { btn.disabled = false; btn.textContent = old; }
}
</script>
</body>
</html>
