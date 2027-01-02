/* ============================================================
   讲题场景：顶部 bar + 左题右板 + 主画布/题目批注板 + 区域/动作注册
   轮盘通过 JT.actions / JT.setZone 作用于“当前激活区域”
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};
var $ = function(id){ return document.getElementById(id); };
var LS_SIZE = 'jt2_q_size';

var cur = null;            /* 当前卡片 {id,title,text,figure,board,anno,figureBoard,drafts} */
var mainBoard = null, annoBoard = null;
var leaving = false;
var qSize = 19;
var built = false;
var el = {};

function cacheDom(){
  el.scene = $('scene-teach');
  el.qPane = $('q-pane');
  el.qBody = $('q-body');
  el.qTitle = $('q-title');
  el.qScroll = $('q-scroll');
  el.qAnno = $('q-anno');
  el.qSizeVal = $('q-size-val');
  el.qSizeCv = $('q-size-cv');
  el.splitter = $('splitter');
  el.boardPane = $('board-pane');
  el.host = $('board-host');
  el.mainCanvas = $('main-canvas');
  el.teach = $('teach');
}

/* ---------- 题目渲染 ---------- */
function renderQuestion(){
  var d = cur || {};
  JT.question.render(el.qBody, d.text || '');
  el.qScroll.scrollTop = 0;
  var t = (d.title || '').trim();
  if(!t){
    var first = JT.question.plain(d.text, 22);
    t = first || '题目';
  }
  el.qTitle.textContent = t;
  el.qTitle.title = t;
  syncAnnoSize();
}

/* 题目批注画布：铺满整段题干高度（随内容滚动） */
function syncAnnoSize(){
  if(!annoBoard) return;
  annoBoard.resize();
}

/* ---------- 板 ---------- */
function ensureBoards(){
  if(built) return;
  built = true;
  mainBoard = JT.createBoard({
    canvas: el.mainCanvas, host: el.host,
    zoomable: true, bg: 'transparent', maxUndo: 80,
    onCommit: function(){ JT.setZone('main'); }
  });
  mainBoard.zoneId = 'main';
  JT.registerBoard('main', mainBoard);
  JT.attachGestures(mainBoard, 'main');

  annoBoard = JT.createBoard({
    canvas: el.qAnno, host: el.qScroll,
    zoomable: false, fixedView: true, bg: 'transparent',
    measure: function(){
      var cs = getComputedStyle(el.qScroll);
      var padB = parseFloat(cs.paddingBottom) || 0;
      var h = el.qBody.offsetTop + el.qBody.offsetHeight + padB;
      return { w: Math.max(1, el.qScroll.clientWidth), h: Math.max(1, Math.ceil(Math.max(el.qScroll.clientHeight, h))) };
    },
    onCommit: function(){ JT.setZone('anno'); }
  });
  annoBoard.zoneId = 'anno';
  JT.registerBoard('anno', annoBoard);
  JT.attachGestures(annoBoard, 'anno');
  annoBoard.opts.scrollHost = el.qScroll;

  if(window.ResizeObserver){
    var raf = 0;
    new ResizeObserver(function(){
      if(raf) return;
      raf = requestAnimationFrame(function(){ raf = 0; syncAnnoSize(); });
    }).observe(el.qBody);
  }
  window.addEventListener('resize', function(){
    if(mainBoard) mainBoard.resize();
    syncAnnoSize();
  });
  if(window.ResizeObserver){
    var raf2 = 0;
    new ResizeObserver(function(){
      if(raf2) return;
      raf2 = requestAnimationFrame(function(){ raf2 = 0; if(mainBoard) mainBoard.resize(); });
    }).observe(el.boardPane);
  }
}

/* ---------- 区域高亮 ---------- */
JT.onZoneChange = function(id){
  document.querySelectorAll('.active-zone').forEach(function(n){ n.classList.remove('active-zone'); });
  if(id === 'anno') el.qPane.classList.add('active-zone');
  if(id === 'main') el.boardPane.classList.add('active-zone');
  var fw = JT.floats && JT.floats.active();
  if(fw){ fw.win.classList.add('active-zone'); fw.pill.classList.add('active-zone'); }
  if(JT.wheel && JT.wheel.isOpen()) JT.wheel.refresh();
};

/* 当前激活区域有没有内容 */
function activeBoard(){ return JT.activeBoard(); }

/* ---------- 工具（笔 / 橡皮 / 选择） ---------- */
JT.setTool = function(tool){
  JT.tool = tool === 'select' ? 'select' : tool === 'eraser' ? 'eraser' : 'pen';
  if(JT.tool === 'pen') JT.pen.setTool('pen');
  if(JT.tool === 'eraser') JT.pen.setTool('eraser');
  var boards = [mainBoard, annoBoard];
  if(JT.floats) JT.floats.list().forEach(function(f){ if(f.board) boards.push(f.board); });
  boards.forEach(function(b){
    if(!b) return;
    b.setSelectMode(JT.tool === 'select');
  });
  if(JT.wheel) JT.wheel.refresh();
};

/* 当前区域 / 板类型 */
function activeKind(){
  if(JT.zone === 'main') return 'main';
  if(JT.zone === 'anno') return 'anno';
  if(JT.zone === 'figure') return 'figure';
  var f = JT.floats && JT.floats.active();
  return f ? f.kind : 'main';
}

/* ---------- 动作注册表（轮盘“其它”二级环） ---------- */
function actionList(){
  var list = [];
  var b = activeBoard();
  var kind = activeKind();
  list.push({ id:'undo', label:'撤销', short:'撤销', icon:'undo' });
  list.push({ id:'redo', label:'重做', short:'重做', icon:'redo' });
  list.push({ id:'draft', label:'新建草稿', short:'草稿', icon:'draft' });
  if(cur && cur.figure) list.push({ id:'figure', label: kind === 'figure' ? '收起配图' : '打开配图', short:'配图', icon:'figure' });
  list.push({ id:'export', label:'导出 PNG', short:'导出', icon:'export' });
  if(kind === 'main' || kind === 'figure' || kind === 'draft') list.push({ id:'fit', label:'复位视图', short:'复位', icon:'fit' });
  if(kind === 'figure' || kind === 'draft') list.push({ id:'closewin', label:'关闭浮窗', short:'关闭', icon:'closewin', danger:true });
  return list;
}

var ACTION_MAP = {
  undo: function(){
    var b = activeBoard();
    if(b && b.undo()) JT.toast('已撤销', 'fa-rotate-left');
    else JT.toast('没有可撤销的操作', 'fa-rotate-left');
  },
  redo: function(){
    var b = activeBoard();
    if(b && b.redo()) JT.toast('已重做', 'fa-rotate-right');
    else JT.toast('没有可重做的操作', 'fa-rotate-right');
  },
  fit: function(){
    var b = activeBoard();
    if(!b) return;
    if(activeKind() === 'figure') b.fitImage(); else b.resetView();
  },
  draft: function(){ JT.floats.openDraft(); },
  figure: function(){
    if(!cur || !cur.figure) { JT.toast('本题没有配图', 'fa-image'); return; }
    var fw = JT.floats.figureWin();
    if(fw){
      if(fw.collapsed) fw.restore();   /* 展开配图 */
      else fw.minimize();              /* 收起成胶囊，不挡板书 */
      return;
    }
    var nw = JT.floats.openFigure(cur.figure, JT.floats.figureState ? JT.floats.figureState() : null);
    if(nw) nw.restore();
  },
  export: function(){ exportAnyone(); },
  closewin: function(){
    var f = JT.floats && JT.floats.active();
    if(f) f.close();
  },
  'sel:lasso': function(){
    JT.setTool('select');
    var b = activeBoard(); if(b) b.clearSelection();
  },
  'sel:all': function(){
    JT.setTool('select');
    var b = activeBoard(); if(b) b.selectAll();
  },
  'sel:clear': function(){
    var b = activeBoard(); if(b) b.clearSelection();
  },
  'sel:back': function(){ JT.setTool('pen'); }
};

JT.actions = {
  list: actionList,
  run: function(id){
    var fn = ACTION_MAP[id];
    if(fn) fn();
    return null;
  }
};

/* ---------- 导出 PNG（当前区域全部笔迹包围盒） ---------- */
function exportAnyone(){
  var b = activeBoard();
  var kind = activeKind();
  if(!b || (!b.hasInk() && kind !== 'figure')){
    JT.toast('当前区域没有可导出的笔迹', 'fa-download');
    return;
  }
  var url = b.exportDataURL('image/png');
  if(!url){ JT.toast('导出失败', 'fa-exclamation-triangle', 'error'); return; }
  var a = document.createElement('a');
  var d = new Date();
  var p = function(n){ return n < 10 ? '0' + n : n; };
  var base = ((cur && cur.title) || '讲题白板').replace(/[\\/:*?"<>|\s]+/g, '').slice(0, 24) || '讲题白板';
  a.download = base + '-' + (kind === 'main' ? '板书' : kind === 'anno' ? '批注' : kind === 'figure' ? '配图' : '草稿') + '-' +
    d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '-' + p(d.getHours()) + p(d.getMinutes()) + '.png';
  a.href = url;
  document.body.appendChild(a);
  a.click();
  a.remove();
  JT.toast('已导出 PNG', 'fa-download');
}

/* ---------- 题目字号滑块（积木样式，常置在信息栏） ---------- */
var fontSlider = null;
function applyQSize(px){
  qSize = JT.clamp(Math.round(px), 14, 34);
  el.qPane.style.setProperty('--q-size', qSize + 'px');
  el.qSizeVal.textContent = qSize + '';
  syncAnnoSize();
}
function initFontSlider(){
  if(fontSlider) return;
  var v = JT.INTERNAL.sizeToValue(qSize);
  fontSlider = JT.fontSlider.mount(el.qSizeCv, {
    value: v,
    onInput: function(v){ applyQSize(JT.INTERNAL.valueToSize(v)); },
    onChange: function(v){
      var px = JT.INTERNAL.valueToSize(v);
      try{ localStorage.setItem(LS_SIZE, String(px)); }catch(e){}
    }
  });
}

/* ---------- 编辑题目 ---------- */
function editQuestion(){
  var ov = document.createElement('div');
  ov.className = 'gmodal-ov';
  ov.innerHTML =
    '<div class="gmodal" style="width:min(560px,100%);text-align:left">' +
      '<div class="tape"></div>' +
      '<h4 style="text-align:center;margin-bottom:6px">编辑题目</h4>' +
      '<p style="text-align:center;margin-bottom:10px">公式用 $...$ 包裹，改完点保存即时生效</p>' +
      '<textarea class="g-field" id="edit-q" style="height:200px"></textarea>' +
      '<div class="gm-actions"><button class="gb-btn secondary" data-x="cancel">取消</button><button class="gb-btn primary" data-x="ok">保存</button></div>' +
    '</div>';
  document.body.appendChild(ov);
  var ta = ov.querySelector('#edit-q');
  ta.value = (cur && cur.text) || '';
  requestAnimationFrame(function(){ ov.classList.add('open'); ta.focus(); });
  function done(ok){
    ov.classList.remove('open');
    setTimeout(function(){ ov.remove(); }, 240);
    if(!ok) return;
    var v = ta.value.trim();
    if(!v){ JT.toast('题目不能为空', 'fa-exclamation-triangle', 'error'); return; }
    cur.text = v;
    if(!cur._aiTitle) cur.title = JT.question.plain(v, 18);
    renderQuestion();
    JT.toast('题目已更新', 'fa-check');
  }
  ov.querySelector('[data-x="cancel"]').onclick = function(){ done(false); };
  ov.querySelector('[data-x="ok"]').onclick = function(){ done(true); };
  ov.addEventListener('click', function(e){ if(e.target === ov) done(false); });
}

/* ---------- 分隔条 ---------- */
function bindSplitter(){
  var drag = null;
  el.splitter.addEventListener('pointerdown', function(e){
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    e.preventDefault();
    try{ el.splitter.setPointerCapture(e.pointerId); }catch(err){}
    el.splitter.classList.add('dragging');
    drag = { id:e.pointerId, x:e.clientX, w:el.qPane.getBoundingClientRect().width, total:el.teach.clientWidth };
  });
  var splitRaf = 0;
  window.addEventListener('pointermove', function(e){
    if(!drag || e.pointerId !== drag.id) return;
    e.preventDefault();
    var w = JT.clamp(drag.w + (e.clientX - drag.x), 240, drag.total * 0.64);
    el.qPane.style.width = w + 'px';
    if(!splitRaf){
      splitRaf = requestAnimationFrame(function(){
        splitRaf = 0;
        if(mainBoard) mainBoard.resize();
        syncAnnoSize();
      });
    }
  }, { passive:false });
  function end(e){
    if(!drag || e.pointerId !== drag.id) return;
    drag = null;
    el.splitter.classList.remove('dragging');
    if(mainBoard) mainBoard.resize();
    syncAnnoSize();
  }
  window.addEventListener('pointerup', end, true);
  window.addEventListener('pointercancel', end, true);
  el.splitter.addEventListener('dblclick', function(){
    el.qPane.style.width = '38%';
    if(mainBoard) mainBoard.resize();
    syncAnnoSize();
  });
}

/* ---------- 进入讲题 ---------- */
function enter(card){
  ensureBoards();
  /* 防御：清掉可能残留的孤儿浮窗 DOM / 定时器 */
  if(JT.floats && JT.floats.purgeOrphans) JT.floats.purgeOrphans();
  if(JT.clearToasts) JT.clearToasts();
  if(JT.wheel && JT.wheel.setVisible) JT.wheel.setVisible(true);
  cur = card;
  leaving = false;

  /* 偏好字号 */
  var st = parseInt(localStorage.getItem(LS_SIZE), 10);
  qSize = (st >= 14 && st <= 34) ? st : 19;
  applyQSize(qSize);
  initFontSlider();
  if(fontSlider) fontSlider.setFromSize(qSize);

  /* 配图 */
  if(JT.floats) JT.floats.closeAll();

  /* 笔迹 */
  mainBoard.load(card.board || null);
  annoBoard.load(card.anno || null);

  renderQuestion();
  JT.setTool(JT.pen.tool);
  JT.setZone('main');

  $('scene-gallery').classList.add('hidden');
  el.scene.classList.remove('hidden');
  if(typeof JT.onSceneChange === 'function') JT.onSceneChange('teach', card);

  requestAnimationFrame(function(){
    mainBoard.resize();
    annoBoard.resize();
    if(card.figure){
      var fw = JT.floats.openFigure(card.figure, card.figureBoard || null);
      JT.setZone('main');
      /* 配图默认最小化成胶囊，不遮挡板书；点胶囊才展开 */
      if(fw) fw.minimize();
    }
    if(JT.floats && JT.floats.restoreDrafts && card.drafts && card.drafts.length){
      JT.floats.restoreDrafts(card.drafts);
      JT.setZone('main');
    }
  });
}

/* 收集当前讲题内容（保存） */
function collect(){
  if(!cur) return null;
  var figState = (cur.figure && JT.floats && JT.floats.figureState) ? JT.floats.figureState() : null;
  var figureBoard = (figState && figState.els && figState.els.length) ? { els: figState.els } : null;
  var drafts = (JT.floats && JT.floats.draftStates) ? JT.floats.draftStates() : [];
  return {
    id: cur.id || undefined,
    title: cur.title || '',
    text: cur.text || '',
    firstLine: JT.question.plain(cur.text, 60),
    board: mainBoard ? mainBoard.serialize() : null,
    anno: annoBoard ? annoBoard.serialize() : null,
    figureBoard: figureBoard,
    drafts: drafts
  };
}

function leaveTo(go){
  if(leaving) return;
  leaving = true;
  var data = cur ? collect() : null;
  var finished = false;
  function finish(){
    if(finished) return;
    finished = true;
    leaving = false;
    if(JT.wheel){ JT.wheel.close(); if(JT.wheel.setVisible) JT.wheel.setVisible(false); }
    if(JT.floats){ JT.floats.closeAll(); if(JT.floats.purgeOrphans) JT.floats.purgeOrphans(); }
    if(JT.clearToasts) JT.clearToasts();
    cur = null;
    el.scene.classList.add('hidden');
    go();
  }
  if(data && data.id && JT.store){
    /* 等保存落地再回图集，避免图集读到旧列表（徽标/时间不更新）；最多等 5 秒 */
    JT.store.save(data).catch(function(err){
      JT.toast('保存失败：' + (err && err.message || '网络错误'), 'fa-exclamation-triangle', 'error');
    }).then(finish);
    setTimeout(finish, 5000);
  } else {
    finish();
  }
}

/* ---------- 初始化 ---------- */
function init(){
  cacheDom();
  initFontSlider();
  bindSplitter();
  $('q-edit').onclick = editQuestion;

  document.addEventListener('keydown', function(e){
    if(el.scene.classList.contains('hidden')) return;
    var tag = (document.activeElement && document.activeElement.tagName) || '';
    if(/INPUT|TEXTAREA/.test(tag)) return;
    if((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z'){
      e.preventDefault();
      if(e.shiftKey) ACTION_MAP.redo(); else ACTION_MAP.undo();
    }
    if((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y'){ e.preventDefault(); ACTION_MAP.redo(); }
    if(e.code === 'Space'){ e.preventDefault(); }
  });

  JT.teach = {
    enter: enter, leaveTo: leaveTo,
    board: function(){ return mainBoard; },
    annoBoard: function(){ return annoBoard; }
  };
}

JT.teachInit = init;

})();
