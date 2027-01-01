/**
 * 作业展示页逻辑（2.2）
 *
 * 视图：home（落地两块大字）→ today（当天作业）/ history（日历 + 内容）
 * 数据：HW_BY_DATE 由 PHP 直出；保存/删除/识别走 POST 后原地更新，不整页刷新。
 */
(function () {
  'use strict';

  var byDate = HW_BY_DATE || {};
  var subjects = HW_SUBJECTS || {};
  var dateCounts = HW_DATE_COUNTS || {};
  var today = HW_TODAY || '';
  var currentDate = today;
  var editingSubject = '';
  var pad = null;
  var saving = false;

  // ---------- 工具 ----------
  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function weekdayCn(dateStr) {
    var d = new Date(dateStr + 'T00:00:00');
    if (isNaN(d.getTime())) return '';
    return '日一二三四五六'.charAt(d.getDay());
  }
  function toast(msg, type) {
    if (typeof showToast === 'function') { showToast(msg, type); return; }
    // 极端兜底：公共脚本未加载时用轻提示，避免静默失败
    var el = document.createElement('div');
    el.textContent = msg;
    el.style.cssText = 'position:fixed;left:50%;top:70px;transform:translateX(-50%);background:#fff;border:2px solid #2d2d2d;border-radius:12px;padding:10px 18px;z-index:9999;font-size:15px;';
    document.body.appendChild(el);
    setTimeout(function () { el.remove(); }, 2200);
  }

  // ---------- 顶部栏：只显示状态（视图切换在页面内，避免挤占公告） ----------
  function updateNav(view) {
    var st = $('hwNavStatus');
    if (!st) return;
    if (view === 'today') {
      var n = itemsOf(currentDate).length;
      st.textContent = '今天 · ' + (n ? '已添加 ' + n + ' 科' : '暂无作业');
    } else if (view === 'history') {
      var ds = calSelected || '';
      if (ds) {
        var c = itemsOf(ds).length;
        st.textContent = ds + ' 周' + weekdayCn(ds) + ' · ' + (c ? c + ' 科' : '无作业');
      } else {
        st.textContent = '历史 · 选择日期查看';
      }
    } else {
      var days = 0;
      for (var k in dateCounts) { if (dateCounts[k] > 0) days++; }
      st.textContent = days ? '共 ' + days + ' 天有作业' : '还没有布置过作业';
    }
  }

  function setSplitMode(on) {
    var el = document.querySelector('.hw-content');
    if (el) el.classList.toggle('is-split', !!on);
  }

  var currentView = 'home';

  // 顶部栏标题显示当前所在位置（有公告时显示在左侧小标签 #statusPageName，否则显示在居中标题 #pageTitle）
  function updateTopTitle(view) {
    var text = view === 'today' ? '作业 · And now' : (view === 'history' ? '作业 · 历史' : '作业');
    var title = $('pageTitle');
    if (title) title.textContent = text;
    var tag = $('statusPageName');
    if (tag) tag.textContent = text;
  }

  // 顶部返回键分级：子视图 → 回作业首页；首页 → 回主界面（只保留顶部栏这一个返回键）
  function hwGoBack() {
    if (currentView !== 'home') { showHome(); if (typeof window.showFsNow === 'function') { try { showFsNow(); } catch (e) {} } return; }
    if (typeof showOkOverlayThen === 'function') showOkOverlayThen('main.php?id=' + encodeURIComponent(HW_CID));
    else location.href = 'main.php?id=' + encodeURIComponent(HW_CID);
  }

  function showHomeView(view, triggerFs) {
    currentView = view;
    if (triggerFs && typeof window.showFsNow === 'function') {
      try { window.showFsNow(); } catch (e) {}
    }
    $('hwHome').style.display = 'none';
    $('hwToday').style.display = view === 'today' ? '' : 'none';
    $('hwHistory').style.display = view === 'history' ? '' : 'none';
    $('hwFab').style.display = view === 'today' ? 'flex' : 'none';
    setSplitMode(view === 'history');
    if (view === 'today') {
      currentDate = today;
      renderBoard(today);
    } else {
      renderCalendar();
      if (calSelected) renderHistoryBody(calSelected);
      else $('hwHistoryBody').innerHTML = emptyHistoryHtml();
    }
    updateNav(view);
    updateTopTitle(view);
    var wrap = document.querySelector('.hw-content');
    if (wrap) wrap.scrollTop = 0;
    // 记住当前视图，刷新后仍停留原处（不改变浏览器历史，避免返回键混乱）
    try {
      var u = new URL(location.href);
      u.searchParams.set('view', view);
      history.replaceState(null, '', u.toString());
    } catch (e) {}
  }

  function showHome() {
    currentView = 'home';
    $('hwHome').style.display = '';
    $('hwToday').style.display = 'none';
    $('hwHistory').style.display = 'none';
    $('hwFab').style.display = 'none';
    setSplitMode(false);
    updateNav('home');
    updateTopTitle('home');
    var wrap = document.querySelector('.hw-content');
    if (wrap) wrap.scrollTop = 0;
    try {
      var u = new URL(location.href);
      u.searchParams.delete('view');
      u.searchParams.delete('date');
      history.replaceState(null, '', u.toString());
    } catch (e) {}
  }

  // ---------- 当天作业卡片 ----------
  function itemsOf(date) {
    var map = byDate[date] || {};
    var out = [];
    for (var key in subjects) {
      if (Object.prototype.hasOwnProperty.call(subjects, key) && map[key]) out.push(map[key]);
    }
    return out;
  }

  function renderBoard(date) {
    var board = $('hwBoard');
    var items = itemsOf(date);
    if (!items.length) {
      board.innerHTML = '<div class="hw-card-empty">今天还没有布置作业，点右下角「+」添加</div>';
      return;
    }
    board.innerHTML = items.map(function (it) {
      var label = subjects[it.subject] || '其他';
      var long = (it.content || '').split('\n').length > 6 || (it.content || '').length > 140;
      return '<div class="hw-card" data-id="' + esc(it.id) + '">'
        + '<div class="hw-card-head">'
        + '<span class="hw-card-subject">' + esc(label) + '</span>'
        + '<span class="hw-card-acts">'
        + '<button type="button" class="hw-icon-btn" title="修改" onclick="openEditor(\'' + esc(it.subject) + '\')">'
        + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.828 2.828 0 114 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg>'
        + '</button>'
        + '<button type="button" class="hw-icon-btn danger" title="删除" onclick="askDelete(\'' + esc(it.id) + '\',\'' + esc(label) + '\')">'
        + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/><path d="M10 11v6M14 11v6"/></svg>'
        + '</button>'
        + '</span></div>'
        + '<div class="hw-card-body' + (long ? ' is-long' : '') + '">' + esc(it.content || '').replace(/\n/g, '<br>') + '</div>'
        + '</div>';
    }).join('');
  }

  // ---------- 日历 ----------
  var calYear = 0, calMonth = 0, calSelected = '';

  function hasHomeworkOn(ds) {
    var map = byDate[ds];
    if (!map) return false;
    for (var k in map) if (Object.prototype.hasOwnProperty.call(map, k)) return true;
    return false;
  }

  function initCal() {
    var base = today ? new Date(today + 'T00:00:00') : new Date();
    calYear = base.getFullYear();
    calMonth = base.getMonth(); // 0-based
    calSelected = HW_INIT_DATE || '';
    // 2.5.0：历史不含今天（今天还没结束）；指向今天/未来/无作业日期一律不选中
    if (calSelected && (calSelected >= today || !hasHomeworkOn(calSelected))) calSelected = '';
  }

  function renderCalendar() {
    var grid = $('hwCalGrid');
    if (!grid) return;
    $('hwCalTitle').textContent = calYear + ' 年 ' + (calMonth + 1) + ' 月';
    var first = new Date(calYear, calMonth, 1);
    // 周一为第一列：JS 的 getDay() 0=周日
    var lead = (first.getDay() + 6) % 7;
    var daysInMonth = new Date(calYear, calMonth + 1, 0).getDate();
    var html = '';
    for (var i = 0; i < lead; i++) html += '<span class="hw-day is-blank"></span>';
    for (var d = 1; d <= daysInMonth; d++) {
      var mm = String(calMonth + 1).padStart(2, '0');
      var dd = String(d).padStart(2, '0');
      var ds = calYear + '-' + mm + '-' + dd;
      var has = hasHomeworkOn(ds);
      var isToday = ds === today;
      var past = ds < today;
      var clickable = past && has;
      var cls = 'hw-day';
      if (isToday) cls += ' is-today';
      if (has) cls += ' has-hw';
      if (ds === calSelected && clickable) cls += ' is-selected';
      if (ds > today) cls += ' is-future';
      if (!clickable && !isToday) cls += ' is-disabled';
      var aria = isToday ? '今天还没有结束' : (clickable ? ds + ' 有作业' : '');
      var onclick = isToday ? ' onclick="selectToday()"' : (clickable ? ' onclick="selectDate(\'' + ds + '\')"' : '');
      html += '<span class="' + cls + '" data-date="' + ds + '"'
        + (aria ? ' aria-label="' + aria + '"' : '')
        + (clickable || isToday ? '' : ' aria-disabled="true"')
        + onclick + '>' + d + '</span>';
    }
    grid.innerHTML = html;
  }

  function calShift(delta) {
    calMonth += delta;
    if (calMonth < 0) { calMonth = 11; calYear--; }
    if (calMonth > 11) { calMonth = 0; calYear++; }
    renderCalendar();
  }

  function selectToday() {
    toast('今天还没有结束', '');
  }

  function selectDate(ds) {
    if (!ds || ds >= today || !hasHomeworkOn(ds)) return;
    calSelected = ds;
    renderCalendar();
    renderHistoryBody(ds);
    updateNav('history');
    try {
      var u = new URL(location.href);
      u.searchParams.set('view', 'history');
      u.searchParams.set('date', ds);
      history.replaceState(null, '', u.toString());
    } catch (e) {}
  }

  function emptyHistoryHtml() {
    return '<div class="empty-state"><div class="icon">'
      + '<svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="#ccc" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>'
      + '</div><div>先在左边选一个日期</div></div>';
  }

  function renderHistoryBody(ds) {
    var body = $('hwHistoryBody');
    var items = itemsOf(ds);
    var head = '<div class="hw-history-date">' + esc(ds) + ' 周' + weekdayCn(ds) + '</div>';
    if (!items.length) {
      body.innerHTML = head + '<div class="empty-state"><div>这一天没有布置作业</div></div>';
      return;
    }
    body.innerHTML = head + '<div class="hw-board">' + items.map(function (it) {
      var label = subjects[it.subject] || '其他';
      return '<div class="hw-card">'
        + '<div class="hw-card-head"><span class="hw-card-subject">' + esc(label) + '</span></div>'
        + '<div class="hw-card-body">' + esc(it.content || '').replace(/\n/g, '<br>') + '</div>'
        + '</div>';
    }).join('') + '</div>';
  }

  // ---------- 选学科 ----------
  function openSubjectPicker() {
    var map = byDate[currentDate] || {};
    var grid = $('hwSubjectGrid');
    var html = '';
    for (var key in subjects) {
      if (!Object.prototype.hasOwnProperty.call(subjects, key)) continue;
      var exists = !!map[key];
      html += '<button type="button" class="hw-subject-btn" '
        + (exists ? 'disabled title="这一科今天已经添加过了"' : 'onclick="openEditor(\'' + key + '\')"')
        + '>' + esc(subjects[key]) + (exists ? '（已添加）' : '') + '</button>';
    }
    grid.innerHTML = html;
    $('hwSubjectModal').classList.add('active');
  }

  function closeSubjectPicker() {
    $('hwSubjectModal').classList.remove('active');
  }

  // ---------- 编辑弹窗 ----------
  function openEditor(subject) {
    if (!subject || !subjects[subject]) return;
    editingSubject = subject;
    closeSubjectPicker();
    var existing = (byDate[currentDate] || {})[subject];
    $('hwEditorTitle').textContent = subjects[subject] + ' · ' + (existing ? '修改作业' : '添加作业');
    $('hwText').value = existing ? (existing.content || '') : '';
    $('hwEditorModal').classList.add('active');

    // 手写板按容器尺寸初始化（弹窗 display 后才量得到真实尺寸）
    requestAnimationFrame(function () {
      if (!pad) {
        pad = new HomeworkPad($('hwPad'), {
          onChange: function (p) {
            var empty = p.isEmpty();
            $('hwPadEmpty').classList.toggle('hidden', !empty);
          }
        });
      } else {
        pad.clear();
        pad.resetView();
        pad.resize();
      }
      setPadTool('pen');
      $('hwPadEmpty').classList.remove('hidden');
    });
  }

  function closeEditor() {
    $('hwEditorModal').classList.remove('active');
    editingSubject = '';
  }

  function setPadTool(tool) {
    if (pad) pad.setTool(tool);
    $('hwToolPen').classList.toggle('is-active', tool === 'pen');
    $('hwToolEraser').classList.toggle('is-active', tool === 'eraser');
  }

  function padUndo() {
    if (pad && !pad.undo()) toast('没有可撤回的笔迹');
  }

  // ---------- 保存 / 删除 ----------
  function saveHomework() {
    if (saving || !editingSubject) return;
    var content = ($('hwText').value || '').trim();
    if (!content) {
      toast('请写点内容或先点「AI 转文本」', 'error');
      return;
    }
    saving = true;
    var btn = $('hwSaveBtn');
    var old = btn.textContent;
    btn.disabled = true;
    btn.textContent = '保存中…';

    var fd = new FormData();
    fd.append('action', 'save_homework');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('date', currentDate);
    fd.append('subject', editingSubject);
    fd.append('content', content);

    fetch('homework.php?id=' + encodeURIComponent(HW_CID), { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.success) throw new Error((d && d.error) || '保存失败');
        if (!byDate[currentDate]) byDate[currentDate] = {};
        byDate[currentDate][editingSubject] = d.item;
        dateCounts[currentDate] = Object.keys(byDate[currentDate]).length;
        closeEditor();
        if ($('hwToday').style.display !== 'none') renderBoard(currentDate);
        if ($('hwHistory').style.display !== 'none') { renderCalendar(); renderHistoryBody(calSelected || currentDate); }
        updateNav($('hwToday').style.display !== 'none' ? 'today' : 'history');
        toast('已保存', 'success');
      })
      .catch(function (e) { toast(e.message || '保存失败', 'error'); })
      .finally(function () {
        saving = false;
        btn.disabled = false;
        btn.textContent = old;
      });
  }

  /** 删除确认：用应用内弹窗（项目约定不用原生 confirm） */
  function askDelete(id, label) {
    confirmDialog('删除「' + label + '」的作业？', '删除后不可恢复。', function () {
      var fd = new FormData();
      fd.append('action', 'delete_homework');
      fd.append('csrf_token', CSRF_TOKEN);
      fd.append('id', id);
      fetch('homework.php?id=' + encodeURIComponent(HW_CID), { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.success) throw new Error((d && d.error) || '删除失败');
          // 本地同步移除
          var map = byDate[currentDate] || {};
          for (var k in map) {
            if (map[k] && map[k].id === id) { delete map[k]; break; }
          }
          dateCounts[currentDate] = Object.keys(map).length;
          renderBoard(currentDate);
          updateNav($('hwToday').style.display !== 'none' ? 'today' : 'history');
          toast('已删除', 'success');
        })
        .catch(function (e) { toast(e.message || '删除失败', 'error'); });
    });
  }

  /** 轻量应用内确认框（复用 hw-mask 样式） */
  function confirmDialog(title, desc, onOk) {
    var mask = document.createElement('div');
    mask.className = 'hw-mask active';
    mask.style.zIndex = '8600';
    mask.innerHTML = '<div class="hw-dialog" style="max-width:420px;">'
      + '<div class="hw-dialog-head"><span>' + esc(title) + '</span>'
      + '<button type="button" class="hw-x" data-act="cancel" aria-label="关闭">×</button></div>'
      + '<div style="padding:18px 20px;font-family:var(--font-body);font-size:17px;color:#6b6459;line-height:1.6;">' + esc(desc) + '</div>'
      + '<div class="hw-dialog-foot">'
      + '<button type="button" class="btn btn-secondary" data-act="cancel">取消</button>'
      + '<button type="button" class="btn btn-primary" data-act="ok">删除</button>'
      + '</div></div>';
    document.body.appendChild(mask);
    mask.addEventListener('click', function (e) {
      var t = e.target;
      var act = t.getAttribute && t.getAttribute('data-act');
      if (t === mask) act = 'cancel';
      if (!act) return;
      mask.remove();
      if (act === 'ok') onOk();
    });
    var okBtn = mask.querySelector('[data-act="ok"]');
    if (okBtn) okBtn.style.background = 'var(--red)';
  }

  // ---------- AI 转文本 ----------
  function aiRecognize() {
    if (typeof HW_VISION !== 'undefined' && HW_VISION === 'no') {
      toast('当前班级的 AI 模型不支持图片识别，请联系管理员在后台「AI 配置」中更换支持视觉的模型', 'error');
      return;
    }
    if (!pad) { toast('手写板还没准备好'); return; }
    if (pad.isEmpty()) { toast('先在画板上写点内容'); return; }
    var btn = $('hwAiBtn');
    var old = btn.innerHTML;
    var dataUrl = pad.exportDataUrl(1400);
    if (!dataUrl) { toast('无法读取手写内容，请重试', 'error'); return; }

    btn.disabled = true;
    btn.textContent = '识别中…';
    var fd = new FormData();
    fd.append('action', 'ai_recognize');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('subject', editingSubject);
    fd.append('image', dataUrl);

    fetch('homework.php?id=' + encodeURIComponent(HW_CID), { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.success) throw new Error((d && d.error) || '识别失败');
        var ta = $('hwText');
        var cur = (ta.value || '').trim();
        // 已有文字时追加，避免覆盖用户手打内容
        ta.value = cur ? (cur + '\n' + d.text) : d.text;
        ta.focus();
        toast(d.message ? ('已识别并填入；' + d.message) : '已识别并填入，可继续修改', 'success');
      })
      .catch(function (e) { toast(e.message || '识别失败', 'error'); })
      .finally(function () {
        btn.disabled = false;
        btn.innerHTML = old;
      });
  }

  // ---------- 初始化 ----------
  window.showHomeView = showHomeView;
  window.showHome = showHome;
  window.hwGoBack = hwGoBack;
  window.openSubjectPicker = openSubjectPicker;
  window.closeSubjectPicker = closeSubjectPicker;
  window.openEditor = openEditor;
  window.closeEditor = closeEditor;
  window.setPadTool = setPadTool;
  window.padUndo = padUndo;
  window.saveHomework = saveHomework;
  window.askDelete = askDelete;
  window.aiRecognize = aiRecognize;
  window.calShift = calShift;
  window.selectDate = selectDate;
  window.selectToday = selectToday;

  // 顶部返回键统一由本页接管：子视图回作业首页，首页回主界面
  var backBtn = document.querySelector('.status-bar .back-btn');
  if (backBtn) backBtn.setAttribute('onclick', 'hwGoBack()');

  initCal();
  if (HW_INIT_VIEW === 'today') showHomeView('today');
  else if (HW_INIT_VIEW === 'history') showHomeView('history');
  else showHome();

  // ESC 关闭弹窗
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if ($('hwEditorModal').classList.contains('active')) closeEditor();
    else if ($('hwSubjectModal').classList.contains('active')) closeSubjectPicker();
  });

  // 窗口尺寸变化时重设画布（弹窗打开时）
  var rt = null;
  window.addEventListener('resize', function () {
    clearTimeout(rt);
    rt = setTimeout(function () { if (pad && $('hwEditorModal').classList.contains('active')) pad.resize(); }, 180);
  });
})();
