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

// CSV 模板下载（示例日期跟随服务器当前日期，避免导入后变成“往年”数据）
if (isset($_GET['template']) && $_GET['template'] === '1') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="menu-template.csv"');
    header('Cache-Control: no-store');
    $tplDay1 = date('Y-m-d', strtotime('+1 day'));
    $tplDay2 = date('Y-m-d', strtotime('+2 days'));
    echo "\xEF\xBB\xBF";
    echo menuCsvLine(['日期', '时间', '餐次', '菜品']);
    echo menuCsvLine([$tplDay1, '12:00', '午餐', '米饭|番茄炒蛋|青椒肉丝']);
    echo menuCsvLine([$tplDay2, '18:00', '晚餐', '面条|卤蛋']);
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
        if ($editId !== '' && !menuValidId($editId)) {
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
        if (!menuValidId($id)) {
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
        $imported = 0; $dupCount = 0;
        Database::updateClassData($classId, 'menu', function ($latest) use ($items, &$imported, &$dupCount) {
            if (!is_array($latest)) $latest = [];
            $now = date('Y-m-d H:i:s');
            foreach ($items as $it) {
                // 与已有条目或本批前面条目同日期+同时间（时间为空按餐次）→ 跳过并计数
                if (menuFindDuplicate($latest, $it) !== null) { $dupCount++; continue; }
                $latest[] = array_merge($it, ['id' => bin2hex(random_bytes(12)), 'updated_at' => $now]);
                $imported++;
            }
            return $imported > 0 ? $latest : null;
        });
        if ($imported === 0) {
            echo json_encode(['success' => false, 'error' => '全部 ' . $dupCount . ' 行都与已有菜单重复，未导入', 'skipped_dup' => $dupCount], JSON_UNESCAPED_UNICODE); exit;
        }
        echo json_encode(['success' => true, 'imported' => $imported, 'skipped_dup' => $dupCount, 'errors' => array_slice($errors, 0, 8)], JSON_UNESCAPED_UNICODE); exit;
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
        $savedCount = 0; $skipped = []; $dupCount = 0;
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
        Database::updateClassData($classId, 'menu', function ($latest) use ($valid, &$savedCount, &$dupCount) {
            if (!is_array($latest)) $latest = [];
            $now = date('Y-m-d H:i:s');
            foreach ($valid as $it) {
                if (menuFindDuplicate($latest, $it) !== null) { $dupCount++; continue; }
                $latest[] = array_merge($it, ['id' => bin2hex(random_bytes(12)), 'updated_at' => $now]);
                $savedCount++;
            }
            return $savedCount > 0 ? $latest : null;
        });
        $aiMessage = trim((string)($r['message'] ?? ''));
        if ($savedCount === 0) {
            $dupErr = '识别到的 ' . $dupCount . ' 条菜单都已存在，未重复添加';
            if ($aiMessage !== '') $dupErr .= '；' . $aiMessage;
            echo json_encode(['success' => false, 'error' => $dupErr, 'skipped_dup' => $dupCount], JSON_UNESCAPED_UNICODE); exit;
        }
        echo json_encode(['success' => true, 'saved' => $savedCount, 'skipped' => count($skipped), 'skipped_dup' => $dupCount, 'message' => $aiMessage], JSON_UNESCAPED_UNICODE); exit;
    }

    echo json_encode(['success' => false, 'error' => '未知操作'], JSON_UNESCAPED_UNICODE); exit;
}

$items = menuList($classId);
$csrfToken = csrfToken();
$aiConfigured = AIClient::isConfigured($classId);
$aiVision = $aiConfigured ? AIClient::visionCapability($classId) : false;
$aiUsable = $aiConfigured && $aiVision !== false;
$today = date('Y-m-d');
// 按日期分组
$byDate = [];
foreach ($items as $it) $byDate[$it['date']][] = $it;
ksort($byDate);
?>
<?php $pageTitle = '饿了么'; require 'inc/head.php'; ?>
<style>
.menu-page { max-width: 1080px; margin: 0 auto; padding: 18px 18px 112px; width: 100%; }
.menu-empty {
  max-width: 560px; margin: 48px auto 0; text-align: center; padding: 38px 26px;
  background: var(--white); border: 2.5px dashed var(--pencil); border-radius: var(--wobbly);
  box-shadow: var(--shadow-sm); color: #8c8479; font-size: 17px; line-height: 1.8;
}
.menu-empty-emoji { font-size: 46px; margin-bottom: 10px; }
.menu-empty b { color: var(--pencil); }
.menu-date-group { margin-bottom: 24px; }
.menu-date-head { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; flex-wrap: wrap; }
.menu-date-title { font-family: var(--font-heading); font-size: 23px; color: var(--pencil); line-height: 1.2; }
.menu-date-week {
  font-size: 14px; color: var(--blue); background: var(--white); border: 1.5px solid var(--pencil);
  border-radius: var(--wobbly-sm); padding: 2px 9px; line-height: 1.4;
}
.menu-date-today { color: var(--red); border-color: var(--red); background: #fff3f2; font-weight: 700; }
.menu-date-count { margin-left: auto; font-size: 14px; color: #9a9388; }
.menu-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(420px, 1fr)); gap: 14px; }
.menu-card {
  position: relative; display: flex; gap: 14px; align-items: stretch;
  background: var(--white); border: 2.5px solid var(--pencil); border-radius: var(--wobbly);
  box-shadow: var(--shadow-sm); padding: 14px 16px;
  transition: transform .12s ease, box-shadow .12s ease;
}
.menu-card:hover { transform: translate(-2px, -2px); box-shadow: var(--shadow-md); }
.menu-card-time {
  flex: 0 0 88px; display: flex; align-items: center; justify-content: center; text-align: center;
  font-family: var(--font-heading); font-size: 21px; color: var(--pencil);
  background: var(--post-it); border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
  padding: 8px 6px; line-height: 1.2; word-break: break-all;
}
.menu-card-time.is-missing { background: #f3efe7; color: #8c8479; font-size: 15px; }
.menu-card-body { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 7px; }
.menu-card-meal {
  align-self: flex-start; font-family: var(--font-heading); font-size: 15px; color: var(--blue);
  background: #edf3fb; border: 1.5px solid var(--blue); border-radius: var(--wobbly-sm); padding: 1px 10px;
}
.menu-dishes { display: flex; flex-wrap: wrap; gap: 6px; }
.menu-dish {
  font-size: 16px; padding: 2px 10px; background: var(--paper); border: 1.5px solid var(--old-paper);
  border-radius: var(--wobbly-sm); color: var(--pencil); line-height: 1.5;
}
.menu-card-actions { display: flex; flex-direction: column; gap: 6px; flex-shrink: 0; align-self: flex-start; }
.menu-card-actions button {
  width: 34px; height: 34px; border: 2px solid var(--pencil); border-radius: var(--wobbly-sm);
  background: var(--white); cursor: pointer; box-shadow: 2px 2px 0 var(--pencil);
  font-size: 16px; color: var(--pencil); display: inline-flex; align-items: center; justify-content: center;
  transition: transform .1s ease, background .12s ease;
}
.menu-card-actions button:hover { background: var(--post-it); transform: translate(-1px, -1px); }
.menu-card-actions button.del:hover { background: #ffe7e3; color: var(--red); border-color: var(--red); }
.menu-fab {
  position: fixed; right: 24px; bottom: 24px; width: 62px; height: 62px; border-radius: var(--wobbly);
  background: var(--pencil); color: var(--white); border: 3px solid var(--pencil);
  box-shadow: var(--shadow-md); font-size: 34px; line-height: 1; cursor: pointer; z-index: 600;
  display: flex; align-items: center; justify-content: center;
  transition: transform .1s ease, box-shadow .1s ease, background .12s ease;
}
.menu-fab:hover { background: var(--blue); transform: translate(-1px, -1px); }
.menu-fab:active { transform: translate(2px, 2px); box-shadow: none; }

/* 添加/编辑弹窗 */
.menu-modal { max-width: 560px; width: min(94%, 560px); }
.menu-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
.menu-modal-head .modal-title { margin: 0; text-align: left; }
.menu-modal-x {
  width: 34px; height: 34px; border: 2px solid var(--pencil); border-radius: 50%;
  background: var(--white); color: var(--pencil); font-size: 20px; line-height: 1; cursor: pointer;
  box-shadow: var(--shadow-sm); flex-shrink: 0;
}
.menu-tabs {
  display: flex; gap: 5px; padding: 4px; margin-bottom: 14px;
  background: var(--old-paper); border-radius: var(--wobbly-sm);
}
.menu-tab {
  flex: 1; min-height: 40px; border: 2px solid transparent; border-radius: var(--wobbly-sm);
  background: transparent; color: #7d766c; font-family: var(--font-body); font-size: 16px;
  cursor: pointer; padding: 6px 8px; line-height: 1.2;
}
.menu-tab:hover { color: var(--pencil); background: rgba(255,255,255,.5); }
.menu-tab.is-active {
  background: var(--white); color: var(--blue); font-weight: 700;
  border-color: var(--pencil); box-shadow: 2px 2px 0 var(--pencil);
}
.menu-panel[hidden] { display: none; }
.menu-form-row { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
.menu-form-row .form-group { flex: 1 1 130px; margin-bottom: 0; }
.menu-form-row .form-group.small { flex: 0 1 118px; }
.menu-field-hint { font-size: 14px; color: #8c8479; line-height: 1.65; margin: 4px 0 12px; }
.menu-panel .form-group { margin-bottom: 10px; }
.menu-panel label { display: block; font-size: 15px; color: var(--pencil); margin-bottom: 4px; }
.menu-tab-hint {
  background: var(--paper); border: 2px dashed var(--old-paper); border-radius: var(--wobbly-sm);
  padding: 12px 14px; font-size: 15px; color: var(--pencil); line-height: 1.75; margin-bottom: 12px;
}
.menu-tab-hint code { background: var(--old-paper); padding: 1px 5px; border-radius: 5px; font-family: var(--font-mono); font-size: 14px; }
.menu-file-btn {
  display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%;
  padding: 14px 12px; border: 2px dashed var(--pencil); border-radius: var(--wobbly-sm);
  background: var(--white); color: var(--pencil); font-size: 16px; cursor: pointer; box-sizing: border-box;
  text-align: center; line-height: 1.4;
}
.menu-file-btn:hover { background: var(--post-it); }
.menu-file-name { font-size: 14px; color: #8c8479; margin-top: 6px; min-height: 20px; word-break: break-all; }
.menu-ai-preview { display: none; margin-top: 10px; text-align: center; }
.menu-ai-preview.show { display: block; }
.menu-ai-preview img { max-width: 100%; max-height: 190px; border: 2px solid var(--pencil); border-radius: var(--wobbly-sm); background: var(--white); }
.menu-ai-warn {
  background: #fff3f2; border: 2px solid var(--red); color: var(--red); border-radius: var(--wobbly-sm);
  padding: 12px 14px; font-size: 15px; line-height: 1.7; margin-bottom: 10px;
}
.menu-error { color: var(--red); font-size: 14px; min-height: 20px; margin-top: 8px; line-height: 1.5; }
.menu-panel .modal-btns { margin-top: 14px; }
.menu-panel .modal-btns button:disabled { opacity: .55; cursor: wait; }
@media (max-width: 640px) {
  .menu-page { padding: 14px 12px 104px; }
  .menu-cards { grid-template-columns: 1fr; }
  .menu-card { padding: 12px; }
  .menu-card-time { flex-basis: 76px; font-size: 19px; }
  .menu-fab { right: 16px; bottom: 16px; }
  .menu-tab { font-size: 15px; padding: 6px 4px; }
}
</style>
<body>
<script>var CSRF_TOKEN='<?php echo $csrfToken; ?>';</script>
<?php
$backUrl = 'main.php?id=' . $classId;
$className = $class['name'];
$pageTitle = '饿了么';
require 'inc/header.php';
?>
<div class="menu-page">
  <?php if (!$byDate): ?>
    <div class="menu-empty">
      <div class="menu-empty-emoji">🍚</div>
      还没有菜单安排<br>
      点击右下角 <b>＋</b>，可以手动添加、导入 CSV 或 AI 识图
    </div>
  <?php else: foreach ($byDate as $date => $dayItems): ?>
    <section class="menu-date-group" data-date="<?php echo htmlspecialchars($date); ?>">
      <div class="menu-date-head">
        <span class="menu-date-title"><?php echo htmlspecialchars($date); ?></span>
        <span class="menu-date-week<?php echo $date === $today ? ' menu-date-today' : ''; ?>"><?php echo $date === $today ? '今天 · ' : ''; ?>周<?php echo menuWeekdayCn($date); ?></span>
        <span class="menu-date-count"><?php echo count($dayItems); ?> 餐</span>
      </div>
      <div class="menu-cards">
        <?php foreach ($dayItems as $it): ?>
        <article class="menu-card" data-id="<?php echo htmlspecialchars($it['id']); ?>">
          <div class="menu-card-time<?php echo $it['time'] === '' ? ' is-missing' : ''; ?>"><?php echo $it['time'] !== '' ? htmlspecialchars($it['time']) : '时间待定'; ?></div>
          <div class="menu-card-body">
            <?php if ($it['meal'] !== ''): ?><span class="menu-card-meal"><?php echo htmlspecialchars($it['meal']); ?></span><?php endif; ?>
            <div class="menu-dishes">
              <?php foreach ($it['dishes'] as $dish): ?><span class="menu-dish"><?php echo htmlspecialchars($dish); ?></span><?php endforeach; ?>
            </div>
          </div>
          <div class="menu-card-actions">
            <button type="button" title="编辑" aria-label="编辑" onclick="openEditModal(<?php echo htmlspecialchars(json_encode($it['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">✎</button>
            <button type="button" class="del" title="删除" aria-label="删除" onclick="deleteItem(<?php echo htmlspecialchars(json_encode($it['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">×</button>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; endif; ?>
</div>

<button type="button" class="menu-fab" title="添加菜单" aria-label="添加菜单" onclick="openAddModal()">＋</button>

<div class="modal" id="itemModal" role="dialog" aria-modal="true" aria-labelledby="itemModalTitle">
  <div class="modal-content menu-modal">
    <div class="menu-modal-head">
      <div class="modal-title" id="itemModalTitle">添加菜单</div>
      <button type="button" class="menu-modal-x" onclick="closeMenuModal()" aria-label="关闭">×</button>
    </div>

    <div class="menu-tabs" id="menuTabs" role="tablist" aria-label="添加方式">
      <button type="button" class="menu-tab is-active" data-tab="manual" role="tab" aria-selected="true">手动添加</button>
      <button type="button" class="menu-tab" data-tab="csv" role="tab" aria-selected="false">CSV 导入</button>
      <button type="button" class="menu-tab" data-tab="ai" role="tab" aria-selected="false">AI 识图</button>
    </div>

    <div class="menu-panel" data-panel="manual">
      <input type="hidden" id="itemId">
      <div class="menu-form-row">
        <div class="form-group"><label for="itemDate">日期 *</label><input type="date" id="itemDate" class="input"></div>
        <div class="form-group small"><label for="itemTime">开饭时间</label><input type="time" id="itemTime" class="input"></div>
        <div class="form-group small"><label for="itemMeal">餐次（可选）</label><input type="text" id="itemMeal" class="input" maxlength="20" placeholder="午餐"></div>
      </div>
      <div class="form-group">
        <label for="itemDishes">菜品（每行一个，或用 | 分隔） *</label>
        <textarea id="itemDishes" class="textarea" rows="5" placeholder="米饭&#10;番茄炒蛋&#10;青椒肉丝"></textarea>
      </div>
      <div class="menu-field-hint">同一天同一时间（时间为空时按餐次）只能有一条安排；不同时间可以添加多条。</div>
      <div class="menu-error" id="itemError" role="alert"></div>
      <div class="modal-btns">
        <button type="button" class="cancel" onclick="closeMenuModal()">取消</button>
        <button type="button" class="submit" id="itemSaveBtn" onclick="saveItem()">保存</button>
      </div>
    </div>

    <div class="menu-panel" data-panel="csv" hidden>
      <div class="menu-tab-hint">
        导入 CSV 时，表头需包含 <code>日期</code>、<code>时间</code>、<code>餐次</code>、<code>菜品</code>（日期格式 <code>YYYY-MM-DD</code>，同一格多个菜用 <code>|</code> 分隔）。时间可留空，导入后在日程表中编辑补充；与已有安排重复的行会自动跳过。
      </div>
      <button type="button" class="btn btn-sm" onclick="downloadTemplate()" style="margin-bottom:10px;">下载 CSV 模板</button>
      <label class="menu-file-btn" for="csvFile">📄 选择 CSV 文件</label>
      <input type="file" id="csvFile" accept=".csv,text/csv" style="display:none" onchange="onCsvPicked(this)">
      <div class="menu-file-name" id="csvFileName"></div>
      <div class="menu-error" id="csvError" role="alert"></div>
      <div class="modal-btns">
        <button type="button" class="cancel" onclick="closeMenuModal()">取消</button>
        <button type="button" class="submit" id="csvImportBtn" onclick="importCsv()" disabled>导入 CSV</button>
      </div>
    </div>

    <div class="menu-panel" data-panel="ai" hidden>
      <?php if (!$aiUsable): ?>
        <div class="menu-ai-warn">
          <?php if (!$aiConfigured): ?>
            本班还没有配置 AI，请联系管理员在后台「AI 配置」中填写接口地址、密钥和模型。
          <?php else: ?>
            当前班级配置的 AI 模型不支持图片识别（视觉能力），请联系管理员更换支持视觉的模型，或改用 CSV 导入 / 手动添加。
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="menu-tab-hint">上传菜单照片，AI 会自动识别日期、时间与菜品并添加到日程表。识别结果中缺失的时间可以在日程表里点编辑补充；与已有安排重复的会自动跳过。</div>
        <label class="menu-file-btn" for="aiFile">🖼 选择菜单图片</label>
        <input type="file" id="aiFile" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="onAiPicked(this)">
        <div class="menu-ai-preview" id="aiPreviewWrap"><img id="aiPreview" alt="待识别的菜单图片"></div>
        <div class="menu-error" id="aiError" role="alert"></div>
        <div class="modal-btns">
          <button type="button" class="cancel" onclick="closeMenuModal()">取消</button>
          <button type="button" class="submit" id="aiRunBtn" onclick="runAiRecognize()" disabled>开始识别</button>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script src="common.js?v=15"></script>
<script>
var MENU_ITEMS = <?php echo json_encode($items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var MENU_CLASS_ID = <?php echo json_encode($classId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var MENU_PAGE_URL = 'menu.php?id=' + encodeURIComponent(MENU_CLASS_ID);
var _pickedCsv = null;
var _pickedAiFile = null;
var _aiBusy = false;

(function() {
  try {
    var f = sessionStorage.getItem('lw_menu_flash');
    if (f) {
      sessionStorage.removeItem('lw_menu_flash');
      var o = JSON.parse(f);
      setTimeout(function() { showToast(o.msg || '', o.type || ''); }, 120);
    }
  } catch (e) {}
})();

function flashReload(msg, type) {
  try { sessionStorage.setItem('lw_menu_flash', JSON.stringify({ msg: msg, type: type || 'success' })); } catch (e) {}
  showOkOverlayThen(MENU_PAGE_URL);
}
function closeMenuModal() { closeModal('itemModal'); }
function slotKey(it) {
  var date = (it.date || '').trim();
  var time = (it.time || '').trim();
  if (/^\d:\d{2}$/.test(time)) time = '0' + time;
  if (time) return date + '|t:' + time;
  return date + '|m:' + (it.meal || '').trim();
}
function findDuplicate(item, excludeId) {
  var key = slotKey(item);
  for (var i = 0; i < MENU_ITEMS.length; i++) {
    var it = MENU_ITEMS[i];
    if (excludeId && it.id === excludeId) continue;
    if (slotKey(it) === key) return it;
  }
  return null;
}
function switchMenuTab(tab) {
  document.querySelectorAll('#menuTabs .menu-tab').forEach(function(b) {
    var on = b.getAttribute('data-tab') === tab;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
  });
  document.querySelectorAll('#itemModal .menu-panel').forEach(function(p) {
    p.hidden = p.getAttribute('data-panel') !== tab;
  });
}
document.querySelectorAll('#menuTabs .menu-tab').forEach(function(b) {
  b.addEventListener('click', function() { switchMenuTab(b.getAttribute('data-tab')); });
});

function resetAddForm() {
  document.getElementById('itemId').value = '';
  document.getElementById('itemDate').value = <?php echo json_encode($today); ?>;
  document.getElementById('itemTime').value = '';
  document.getElementById('itemMeal').value = '';
  document.getElementById('itemDishes').value = '';
  document.getElementById('itemError').textContent = '';
  document.getElementById('itemModalTitle').textContent = '添加菜单';
  document.getElementById('menuTabs').style.display = '';
  document.getElementById('menuTabs').removeAttribute('aria-hidden');
  document.querySelectorAll('#menuTabs .menu-tab').forEach(function(b) { b.disabled = false; });
  document.getElementById('itemSaveBtn').textContent = '保存';
  // CSV / AI 面板状态重置
  _pickedCsv = null; _pickedAiFile = null; _aiBusy = false;
  var cf = document.getElementById('csvFile'); if (cf) cf.value = '';
  var cn = document.getElementById('csvFileName'); if (cn) cn.textContent = '';
  var ce = document.getElementById('csvError'); if (ce) ce.textContent = '';
  var cb = document.getElementById('csvImportBtn'); if (cb) { cb.disabled = true; cb.textContent = '导入 CSV'; }
  var af = document.getElementById('aiFile'); if (af) af.value = '';
  var aw = document.getElementById('aiPreviewWrap'); if (aw) aw.classList.remove('show');
  var ae = document.getElementById('aiError'); if (ae) ae.textContent = '';
  var ab = document.getElementById('aiRunBtn'); if (ab) { ab.disabled = true; ab.textContent = '开始识别'; }
  document.getElementById('itemModal').classList.add('active');
}
function openAddModal() {
  resetAddForm();
  switchMenuTab('manual');
}
function openEditModal(id) {
  var it = null;
  for (var i = 0; i < MENU_ITEMS.length; i++) if (MENU_ITEMS[i].id === id) { it = MENU_ITEMS[i]; break; }
  if (!it) { showToast('这条菜单已不存在', 'error'); return; }
  resetAddForm();
  document.getElementById('itemId').value = it.id;
  document.getElementById('itemDate').value = it.date || '';
  document.getElementById('itemTime').value = it.time || '';
  document.getElementById('itemMeal').value = it.meal || '';
  document.getElementById('itemDishes').value = (it.dishes || []).join('\n');
  document.getElementById('itemModalTitle').textContent = '编辑菜单';
  document.getElementById('menuTabs').style.display = 'none';
  switchMenuTab('manual');
  document.getElementById('itemModal').classList.add('active');
}
async function saveItem() {
  var btn = document.getElementById('itemSaveBtn');
  var errEl = document.getElementById('itemError');
  errEl.textContent = '';
  var id = document.getElementById('itemId').value;
  var payload = {
    date: document.getElementById('itemDate').value,
    time: document.getElementById('itemTime').value,
    meal: document.getElementById('itemMeal').value.trim(),
    dishes: document.getElementById('itemDishes').value
  };
  if (!payload.date) { errEl.textContent = '请选择日期'; showToast('请选择日期', 'error'); return; }
  if (!payload.dishes.trim()) { errEl.textContent = '请至少填写一个菜名'; showToast('请至少填写一个菜名', 'error'); return; }
  var dup = findDuplicate(payload, id);
  if (dup) {
    errEl.textContent = '该日期和时间已有一条菜单安排，请直接编辑已有条目';
    showToast('该日期和时间已有一条菜单安排', 'error');
    return;
  }
  var fd = new FormData();
  fd.append('action', 'save_item');
  fd.append('id', id);
  fd.append('date', payload.date);
  fd.append('time', payload.time);
  fd.append('meal', payload.meal);
  fd.append('dishes', payload.dishes);
  fd.append('csrf_token', CSRF_TOKEN);
  btn.disabled = true; btn.textContent = '保存中…';
  try {
    var d = await (await fetch(MENU_PAGE_URL, { method: 'POST', body: fd })).json();
    if (!d.success) { errEl.textContent = d.error || '保存失败'; showToast(d.error || '保存失败', 'error'); return; }
    flashReload(id ? '已保存修改' : '已添加到日程表');
  } catch (e) {
    errEl.textContent = '网络错误，请重试';
    showToast('网络错误', 'error');
  } finally {
    btn.disabled = false; btn.textContent = '保存';
  }
}
async function deleteItem(id) {
  if (!await lwConfirm('确定删除这条菜单安排吗？', { title: '删除菜单', okText: '删除', danger: true })) return;
  var fd = new FormData();
  fd.append('action', 'delete_item'); fd.append('id', id); fd.append('csrf_token', CSRF_TOKEN);
  try {
    var d = await (await fetch(MENU_PAGE_URL, { method: 'POST', body: fd })).json();
    if (!d.success) { showToast(d.error || '删除失败', 'error'); return; }
    flashReload('已删除');
  } catch (e) { showToast('网络错误', 'error'); }
}
function downloadTemplate() {
  // CSV 是附件下载，页面不会跳转；不要显示整页跳转遮罩（否则遮罩永远不消失）
  var a = document.createElement('a');
  a.href = MENU_PAGE_URL + '&template=1';
  a.download = 'menu-template.csv';
  a.style.display = 'none';
  document.body.appendChild(a);
  a.click();
  setTimeout(function() { a.remove(); }, 0);
}
function onCsvPicked(input) {
  var f = input.files && input.files[0];
  _pickedCsv = f || null;
  document.getElementById('csvFileName').textContent = f ? ('已选择：' + f.name + '（' + Math.max(1, Math.round(f.size / 1024)) + ' KB）') : '';
  var errEl = document.getElementById('csvError'); if (errEl) errEl.textContent = '';
  document.getElementById('csvImportBtn').disabled = !f;
}
async function importCsv() {
  if (!_pickedCsv) { showToast('请先选择 CSV 文件', 'error'); return; }
  var btn = document.getElementById('csvImportBtn');
  var errEl = document.getElementById('csvError');
  errEl.textContent = '';
  var fd = new FormData();
  fd.append('action', 'import_csv'); fd.append('csv', _pickedCsv); fd.append('csrf_token', CSRF_TOKEN);
  btn.disabled = true; btn.textContent = '导入中…';
  try {
    var d = await (await fetch(MENU_PAGE_URL, { method: 'POST', body: fd })).json();
    if (!d.success) { errEl.textContent = d.error || '导入失败'; showToast(d.error || '导入失败', 'error'); return; }
    var msg = '已导入 ' + d.imported + ' 条';
    if (d.skipped_dup) msg += '，跳过重复 ' + d.skipped_dup + ' 条';
    if (d.errors && d.errors.length) msg += '，' + d.errors.length + ' 行有误';
    flashReload(msg);
  } catch (e) {
    errEl.textContent = '网络错误，请重试';
    showToast('网络错误', 'error');
  } finally {
    btn.disabled = false; btn.textContent = '导入 CSV';
  }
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
function onAiPicked(input) {
  var f = input.files && input.files[0];
  _pickedAiFile = f || null;
  var errEl = document.getElementById('aiError'); if (errEl) errEl.textContent = '';
  var wrap = document.getElementById('aiPreviewWrap');
  var img = document.getElementById('aiPreview');
  if (!f) { wrap.classList.remove('show'); document.getElementById('aiRunBtn').disabled = true; return; }
  img.src = URL.createObjectURL(f);
  wrap.classList.add('show');
  document.getElementById('aiRunBtn').disabled = false;
}
async function runAiRecognize() {
  if (_aiBusy || !_pickedAiFile) return;
  var btn = document.getElementById('aiRunBtn');
  var errEl = document.getElementById('aiError');
  errEl.textContent = '';
  _aiBusy = true;
  btn.disabled = true; btn.textContent = '识别中…';
  try {
    var dataUrl = await compressMenuImage(_pickedAiFile);
    var fd = new FormData();
    fd.append('action', 'ai_recognize'); fd.append('image', dataUrl); fd.append('csrf_token', CSRF_TOKEN);
    var d = await (await fetch(MENU_PAGE_URL, { method: 'POST', body: fd })).json();
    if (!d.success) { errEl.textContent = d.error || '识别失败'; showToast(d.error || '识别失败', 'error'); return; }
    var msg = '已识别并添加 ' + d.saved + ' 条';
    if (d.skipped_dup) msg += '，跳过重复 ' + d.skipped_dup + ' 条';
    if (d.skipped) msg += '，跳过无效 ' + d.skipped + ' 条';
    msg += '，缺失的时间可点击编辑补充';
    if (d.message) msg += '；' + d.message;
    flashReload(msg);
  } catch (e) {
    errEl.textContent = e.message || '识别失败';
    showToast(e.message || '识别失败', 'error');
  } finally {
    _aiBusy = false;
    btn.disabled = false; btn.textContent = '开始识别';
  }
}
</script>
</body>
</html>
