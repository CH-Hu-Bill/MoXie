/* ============================================================
   轮盘（调色盘控制台）—— 重做版
   · 收起态：可拖动的调色盘小圆钮，位置记住；图集页不显示
   · 一级 4 扇区（只有 SVG 图标）：笔 / 橡皮 / 其它 / 选择
   · 二级：颜色 → 粗细；橡皮大小；其它动作；选择与变形
   · 扇区上不写字，名称在圆盘外上方的便签提示里；中心只做收起/返回
   · 交互：按住滑到扇区松手（径向拖选）或轻点；点盘外收起
   · 长按「橡皮」扇区 = 清空当前区域（进度环 + 一次性触发 + 防误触）
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

var ROOT, fab, ui, disc, center, tipEl, itemsEl;
var PANEL_W = 420, PANEL_H = 420;
var RING = 180;      /* 扇区外半径 */
var HOLE = 58;       /* 中心圆半径 */
var FAB = 54;
var STORE_POS = 'jt2_wheel_pos_v1';

var state = {
  open:false,
  visible:true,
  page:'top',
  hot:-1,
  fx:0, fy:0,          /* 圆钮锚点（记住的位置） */
  cx:0, cy:0,          /* 当前展开中心 */
  pointer:null,        /* { id, consumed } */
  longIdx:-1,
  longProgress:null,
  longTimer:null,
  longRaf:0
};
var dpr = function(){ return Math.min(2.5, window.devicePixelRatio || 1); };

/* ---------- 内联 SVG 图标（stroke 用 currentColor，手绘圆头线条） ---------- */
var ICONS = {
  pen:      '<path d="M4 20l1-4.2L15.3 5.5a2.1 2.1 0 0 1 3 3L8 18.8 4 20z"/><path d="M13.5 7.3l3.2 3.2"/>',
  eraser:   '<path d="M8.6 19.5H19"/><path d="M5.2 15.2l6.6-6.6a1.9 1.9 0 0 1 2.7 0l3.3 3.3a1.9 1.9 0 0 1 0 2.7L13.7 19H9.2l-4-3.8z"/><path d="M9.4 12.2l4.4 4.4"/>',
  more:     '<path d="M4 7h7M17 7h3"/><circle cx="14" cy="7" r="2.6"/><path d="M4 17h3M11 17h9"/><circle cx="8" cy="17" r="2.6"/>',
  select:   '<path d="M4 8V5.2A1.2 1.2 0 0 1 5.2 4H8M16 4h2.8A1.2 1.2 0 0 1 20 5.2V8M20 16v2.8a1.2 1.2 0 0 1-1.2 1.2H16M8 20H5.2A1.2 1.2 0 0 1 4 18.8V16"/><path d="M9.5 9.2l6.3 2.5-2.7 1.1-1.2 2.7-2.4-6.3z"/>',
  undo:     '<path d="M8.5 5.5L4.5 9.5l4 4"/><path d="M4.8 9.5h9.4a4.8 4.8 0 0 1 0 9.6h-3.4"/>',
  redo:     '<path d="M15.5 5.5l4 4-4 4"/><path d="M19.2 9.5H9.8a4.8 4.8 0 0 0 0 9.6h3.4"/>',
  fit:      '<path d="M4 9V4.5h4.5M20 9V4.5h-4.5M4 15v4.5h4.5M20 15v4.5h-4.5"/>',
  draft:    '<path d="M5 4h14v10.5L14.5 19H5z"/><path d="M14 19v-4.8h4.8"/>',
  figure:   '<rect x="4" y="5" width="16" height="14" rx="1.6"/><circle cx="9" cy="10" r="1.6"/><path d="M4.8 17l4.4-4.2 3 2.8 2.4-2.2 4.2 3.8"/>',
  export:   '<path d="M12 4v11"/><path d="M8 11.2l4 4 4-4"/><path d="M5 20h14"/>',
  closewin: '<path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/>',
  lasso:    '<path d="M12 4.5c4.4 0 7.8 2.6 7.8 5.9s-3.4 5.9-7.8 5.9-7.8-2.6-7.8-5.9S7.6 4.5 12 4.5z"/><path d="M8 15.4c-.9 1.9 0 3.7 2 4.6"/>',
  selectAll:'<rect x="4" y="4" width="6.4" height="6.4" rx="1.2"/><rect x="13.6" y="4" width="6.4" height="6.4" rx="1.2"/><rect x="4" y="13.6" width="6.4" height="6.4" rx="1.2"/><rect x="13.6" y="13.6" width="6.4" height="6.4" rx="1.2"/>',
  clearSel: '<circle cx="12" cy="12" r="8.2"/><path d="M9 9l6 6M15 9l-6 6"/>',
  backPen:  '<path d="M4 20l1-4.2L15.3 5.5a2.1 2.1 0 0 1 3 3L8 18.8 4 20z"/><path d="M13.5 7.3l3.2 3.2"/>',
  func:     '<path d="M4 4v15.5h16"/><path d="M7 16.5c2.2-7.5 4.6-9.5 6.6-6.2 1.6 2.7 2.8 3.6 5.8-1.8"/><path d="M17 4l2.4 0 0 2.4"/>',
  geo:      '<path d="M4.5 19l7-14 8 14z"/><circle cx="17" cy="8" r="3.1"/>',
  width:    '<path d="M5 7h14" stroke-width="1.6"/><path d="M5 12h14" stroke-width="2.8"/><path d="M5 17h14" stroke-width="4.2"/>',
  hint:     '<path d="M12 4a6 6 0 0 0-3.6 10.8c.6.4 1 1 1 1.7v.5h5.2v-.5c0-.7.4-1.3 1-1.7A6 6 0 0 0 12 4z"/><path d="M10 20h4"/>'
};
function iconSvg(name, cls){
  var body = ICONS[name] || ICONS.more;
  return '<svg class="wi-svg' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
    'stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + body + '</svg>';
}

/* ---------- 扇区数据 ---------- */
function pageTip(page){
  return { colors:'选个颜色 · 点「粗细」调笔宽', widths:'笔的粗细', erasers:'橡皮大小', more:'作用于红框区域', select:'选择与变形', shape:'函数与几何画板' }[page] || '';
}
function sectorsFor(page){
  if(page === 'top'){
    return [
      { id:'pen',    label:'画笔', text:'笔',   icon:'pen',    active: JT.tool === 'pen' },
      { id:'eraser', label:'橡皮', text:'橡皮', icon:'eraser', active: JT.tool === 'eraser' },
      { id:'shape',  label:'函数与几何', text:'图形', icon:'geo' },
      { id:'more',   label:'其它功能', text:'其它', icon:'more' },
      { id:'select', label:'选择 / 变形', text:'选择', icon:'select', active: JT.tool === 'select' }
    ];
  }
  if(page === 'shape'){
    return [
      { id:'vec:function', label:'函数图像', text:'函数', icon:'func' },
      { id:'vec:geometry', label:'几何图形', text:'几何', icon:'geo' }
    ];
  }
  if(page === 'colors'){
    var shortC = { '铅笔黑':'黑', '批改红':'红', '圆珠笔蓝':'蓝', '便签黄':'黄', '草绿':'绿', '紫':'紫' };
    var cols = JT.PEN_COLORS.map(function(c){
      return { id:'color:' + c.c, label:c.name, text:shortC[c.name] || c.name.slice(0,1), swatch:c.c, active: JT.pen.color.toLowerCase() === c.c.toLowerCase() };
    });
    cols.push({ id:'widths-open', label:'笔的粗细', text:'粗细', icon:'width' });
    return cols;
  }
  if(page === 'widths'){
    var shortW = { 4:'细', 7:'中', 12:'粗' };
    return JT.PEN_WIDTHS.map(function(w){
      return { id:'width:' + w, label:w + ' px 笔宽', text:shortW[w] || (w + 'px'), line:w, active: JT.pen.width === w };
    });
  }
  if(page === 'erasers'){
    var shortE = { 24:'小', 44:'中', 72:'大', 110:'特大' };
    return JT.ERASER_SIZES.map(function(s){
      return { id:'eraser:' + s, label:s + ' px 橡皮', text:shortE[s] || (s + 'px'), dot:s, active: JT.pen.eraser === s };
    });
  }
  if(page === 'more'){
    return (JT.actions ? JT.actions.list() : []).map(function(a){
      return { id:'act:' + a.id, label:a.label, text:a.short || a.label, icon:a.icon, danger:!!a.danger };
    });
  }
  if(page === 'select'){
    return [
      { id:'sel:lasso', label:'套索圈选', text:'圈选', icon:'lasso', active: JT.tool === 'select' },
      { id:'sel:all',   label:'全选墨迹', text:'全选', icon:'selectAll' },
      { id:'sel:clear', label:'取消选择', text:'取消', icon:'clearSel' },
      { id:'sel:back',  label:'回到画笔', text:'画笔', icon:'backPen' }
    ];
  }
  return [];
}

/* ---------- 几何 ---------- */
function angleOf(clientX, clientY){ return Math.atan2(clientY - state.cy, clientX - state.cx); }
function radiusOf(clientX, clientY){ return Math.hypot(clientX - state.cx, clientY - state.cy); }
function hitTest(clientX, clientY){
  var r = radiusOf(clientX, clientY);
  if(r < HOLE) return { zone:'center', idx:-1 };
  if(r > RING + 14) return { zone:'out', idx:-1 };
  var list = sectorsFor(state.page), n = list.length || 1;
  var a = angleOf(clientX, clientY) + Math.PI / 2;   /* 顶部为 0，顺时针 */
  var TAU = Math.PI * 2;
  a = ((a % TAU) + TAU) % TAU;
  var idx = Math.floor(a / (TAU / n)) % n;
  return { zone:'sector', idx:idx };
}

/* ---------- 构建 DOM ---------- */
function build(){
  ROOT = document.createElement('div');
  ROOT.id = 'wheel-root';
  ROOT.innerHTML =
    '<button class="wheel-fab" type="button" aria-label="打开调色轮盘">' + paletteSVG() + '<span class="fab-dot"></span></button>' +
    '<div class="wheel-ui">' +
      '<canvas class="wheel-disc" width="' + PANEL_W + '" height="' + PANEL_H + '"></canvas>' +
      '<div class="wheel-items"></div>' +
      '<div class="wheel-center"><span class="center-face">笔</span><span class="center-sub">收起</span></div>' +
    '</div>' +
    '<div class="wheel-tip"></div>';
  document.body.appendChild(ROOT);
  fab = ROOT.querySelector('.wheel-fab');
  ui = ROOT.querySelector('.wheel-ui');
  disc = ROOT.querySelector('.wheel-disc');
  center = ROOT.querySelector('.wheel-center');
  tipEl = ROOT.querySelector('.wheel-tip');
  itemsEl = ROOT.querySelector('.wheel-items');

  var saved = loadPos();
  if(saved){ state.fx = saved.x; state.fy = saved.y; }
  else { var d = defaultPos(); state.fx = d.x; state.fy = d.y; }
  state.cx = state.fx; state.cy = state.fy;
  placeFab();
  placeUi();
  paintFab();

  fab.addEventListener('pointerdown', fabDown);
  ui.addEventListener('pointerdown', uiDown);
  window.addEventListener('pointermove', onMove, { passive:false });
  window.addEventListener('pointerup', onUp, true);
  window.addEventListener('pointercancel', onUp, true);
  window.addEventListener('resize', function(){
    if(state.open) close();
    clampFabNow();
    placeFab();
  });
  window.addEventListener('blur', function(){ cancelLong(); });
  document.addEventListener('visibilitychange', function(){ if(document.hidden){ close(); } });
  document.addEventListener('pointerdown', function(e){
    if(state.open && ROOT && !ROOT.contains(e.target)) close();
  }, true);
  window.addEventListener('keydown', function(e){
    if(e.key === 'Escape' && state.open){ e.stopPropagation(); close(); }
  }, true);
  setVisible(false);
}

function paletteSVG(){
  return '<svg class="fab-palette" viewBox="0 0 48 48" aria-hidden="true">' +
    '<path d="M24 5 C13 5 5 12 5 22 C5 33 14 43 25 43 C30 43 33 40 33 36 C33 33 31 31 31 28 C31 25 34 24 37 24 C41 24 43 21 43 18 C43 11 34 5 24 5 Z" fill="#fdfbf7" stroke="#2d2d2d" stroke-width="3" stroke-linejoin="round"/>' +
    '<circle cx="15" cy="20" r="4.2" fill="#ff4d4d" stroke="#2d2d2d" stroke-width="2"/>' +
    '<circle cx="22" cy="12.5" r="4.2" fill="#2d5da1" stroke="#2d2d2d" stroke-width="2"/>' +
    '<circle cx="31" cy="13.5" r="4.2" fill="#e2b425" stroke="#2d2d2d" stroke-width="2"/>' +
    '<circle cx="12.5" cy="31" r="4.2" fill="#3f9d5a" stroke="#2d2d2d" stroke-width="2"/>' +
    '</svg>';
}
function paintFab(){
  if(!fab) return;
  var dot = fab.querySelector('.fab-dot');
  var bg = JT.tool === 'select' ? '#2d5da1' : (JT.tool === 'eraser' ? '#f3ede2' : JT.pen.color);
  dot.style.background = bg;
  fab.title = '调色轮盘（拖动可移动 · 三指召唤在指尖展开）';
}

/* ---------- 位置 ---------- */
function defaultPos(){ return { x:window.innerWidth - 62, y:window.innerHeight - 96 }; }
function clampFabXY(x, y){
  return { x:JT.clamp(x, 34, Math.max(34, window.innerWidth - 34)), y:JT.clamp(y, 34, Math.max(34, window.innerHeight - 34)) };
}
function clampCenter(x, y){
  var m = RING + 32;
  var vw = window.innerWidth, vh = window.innerHeight;
  /* 轮盘只在讲题页出现：上方给 56px 顶栏留位，避免压住顶栏 */
  var minY = Math.min(56 + RING + 18, vh / 2);
  return {
    x: JT.clamp(x, Math.min(m, vw / 2), Math.max(vw - m, vw / 2)),
    y: JT.clamp(y, minY, Math.max(vh - m, vh / 2))
  };
}
function loadPos(){
  try{
    var p = JSON.parse(localStorage.getItem(STORE_POS) || 'null');
    if(p && isFinite(p.x) && isFinite(p.y)) return clampFabXY(p.x, p.y);
  }catch(e){}
  return null;
}
function savePos(){
  try{ localStorage.setItem(STORE_POS, JSON.stringify({ x:state.fx, y:state.fy })); }catch(e){}
}
function clampFabNow(){
  var c = clampFabXY(state.fx, state.fy);
  state.fx = c.x; state.fy = c.y;
  /* 同时把可能靠边的记忆位置拉回来 */
  if(state.open){ var cc = clampCenter(state.cx, state.cy); state.cx = cc.x; state.cy = cc.y; placeUi(); }
}
function placeFab(){
  if(!fab) return;
  fab.style.left = (state.fx - FAB / 2) + 'px';
  fab.style.top = (state.fy - FAB / 2) + 'px';
}
function placeUi(){
  if(!ui) return;
  ui.style.left = state.cx + 'px';
  ui.style.top = state.cy + 'px';
}

/* ---------- 显示 / 隐藏（图集页不显示） ---------- */
function setVisible(on){
  state.visible = !!on;
  if(ROOT) ROOT.style.display = state.visible ? '' : 'none';
  if(!state.visible) close();
}

/* ---------- 打开 / 关闭 / 换页 ---------- */
function openAt(x, y, remember){
  if(!state.visible) return;
  var c = clampCenter(x, y);
  state.cx = c.x; state.cy = c.y;
  if(remember){
    var f = clampFabXY(x, y);
    state.fx = f.x; state.fy = f.y;
    placeFab(); savePos();
  }
  placeUi();
  cancelLong();
  state.page = 'top';
  state.hot = -1;
  state.open = true;
  state.pointer = null;
  fab.classList.add('up');
  paintFab();
  setPage('top', true);
  ui.classList.remove('open');
  void ui.offsetWidth;
  ui.classList.add('open');
}
function close(){
  if(!state.open){ cancelLong(); return; }
  cancelLong();
  state.open = false;
  state.hot = -1;
  state.pointer = null;
  state.page = 'top';
  if(fab) fab.classList.remove('up');
  if(ui) ui.classList.remove('open');
  if(tipEl) tipEl.classList.remove('show');
  placeFab();
}
function setPage(page, keepOpen){
  state.page = page;
  state.hot = -1;
  state.longIdx = -1;
  buildItems();
  paintDisc();
  updateCenter();
  updateLabel(-1);
  if(page === 'select' && !state.selHinted){
    state.selHinted = true;
    JT.toast('圈选后可拖动 / 缩放 / 旋转 / 删除', 'fa-vector-square');
  }
  if(keepOpen && ui){
    ui.classList.remove('enter'); void ui.offsetWidth; ui.classList.add('enter');
    setTimeout(function(){ if(ui) ui.classList.remove('enter'); }, 300);
  }
}

function buildItems(){
  var list = sectorsFor(state.page);
  var n = list.length || 1;
  var seg = Math.PI * 2 / n;
  var midR = (RING + HOLE) / 2 + 2;
  var html = '';
  for(var i = 0; i < n; i++){
    var s = list[i];
    var a = -Math.PI / 2 + seg * (i + 0.5);
    var x = Math.cos(a) * midR, y = Math.sin(a) * midR;
    html += '<button type="button" class="wheel-item' + (s.active ? ' active' : '') + (s.danger ? ' danger' : '') + (state.hot === i ? ' hot' : '') +
      '" data-i="' + i + '" aria-label="' + JT.escape(s.label || '') + '" ' +
      'style="left:' + x.toFixed(1) + 'px;top:' + y.toFixed(1) + 'px">' +
      itemInner(s) + '</button>';
  }
  itemsEl.innerHTML = html;
  itemsEl.className = 'wheel-items n' + n;
}
function itemInner(s){
  var txt = '<span class="wi-text">' + JT.escape(s.text || s.label || '') + '</span>';
  if(s.swatch) return '<span class="wi-swatch" style="background:' + s.swatch + '"></span>' + txt;
  if(s.line){
    var h = Math.max(3, Math.round(s.line * .9));
    return '<span class="wi-line" style="height:' + h + 'px"></span>' + txt;
  }
  if(s.dot){
    var d = Math.min(46, Math.max(12, Math.round(s.dot * .42)));
    return '<span class="wi-dot" style="width:' + d + 'px;height:' + d + 'px"></span>' + txt;
  }
  return iconSvg(s.icon, 'wi-svg') + txt;
}

/* ---------- 手绘圆盘绘制（无虚线圈，扇区/分隔线都贴合手绘纸盘） ---------- */
function wobbleR(a, r, amp){
  return r + Math.sin(a * 5 + 1.3) * amp * .6 + Math.sin(a * 9 + .4) * amp * .4;
}
function wobbleCircle(c, r, amp){
  var steps = 72;
  for(var i = 0; i <= steps; i++){
    var a = i / steps * Math.PI * 2;
    var rr = wobbleR(a, r, amp);
    var x = Math.cos(a) * rr, y = Math.sin(a) * rr;
    if(i === 0) c.moveTo(x, y); else c.lineTo(x, y);
  }
  c.closePath();
}
function wedgePath(c, a0, a1, rOut, ampOut, rIn, ampIn){
  var steps = Math.max(14, Math.round(64 * Math.abs(a1 - a0) / (Math.PI * 2)));
  for(var i = 0; i <= steps; i++){
    var a = a0 + (a1 - a0) * i / steps;
    var rr = wobbleR(a, rOut, ampOut);
    var x = Math.cos(a) * rr, y = Math.sin(a) * rr;
    if(i === 0) c.moveTo(x, y); else c.lineTo(x, y);
  }
  for(var j = steps; j >= 0; j--){
    var a2 = a0 + (a1 - a0) * j / steps;
    var rr2 = wobbleR(a2, rIn, ampIn);
    c.lineTo(Math.cos(a2) * rr2, Math.sin(a2) * rr2);
  }
  c.closePath();
}
function wobbleArc(c, r, amp, a0, a1){
  /* 每段弧都要独立起路径，否则会叠加到上一条路径上一起被描边（看起来像整圈瞬间走满） */
  c.beginPath();
  var steps = Math.max(10, Math.ceil(96 * Math.abs(a1 - a0) / (Math.PI * 2)));
  for(var i = 0; i <= steps; i++){
    var a = a0 + (a1 - a0) * i / steps;
    var rr = wobbleR(a, r, amp);
    var x = Math.cos(a) * rr, y = Math.sin(a) * rr;
    if(i === 0) c.moveTo(x, y); else c.lineTo(x, y);
  }
}
function paintDisc(){
  if(!disc) return;
  var d = dpr();
  if(disc.width !== PANEL_W * d || disc.height !== PANEL_H * d){
    disc.width = PANEL_W * d; disc.height = PANEL_H * d;
  }
  var c = disc.getContext('2d');
  c.setTransform(d, 0, 0, d, 0, 0);
  c.clearRect(0, 0, PANEL_W, PANEL_H);
  var c0 = PANEL_W / 2;
  var list = sectorsFor(state.page), n = list.length || 1;
  var R = RING, TAU = Math.PI * 2;
  var HUB = 48;

  /* 硬偏移阴影盘 */
  c.save();
  c.translate(c0 + 6, c0 + 6);
  c.beginPath();
  wobbleCircle(c, R + 4, 3);
  c.fillStyle = '#2d2d2d';
  c.fill();
  c.restore();

  /* 纸盘底 */
  c.save();
  c.translate(c0, c0);
  c.beginPath();
  wobbleCircle(c, R + 4, 3);
  c.fillStyle = '#fdfbf7';
  c.fill();
  c.restore();

  /* 悬停 / 当前所选扇区：贴合手绘纸盘边界的浅色块（不再用标准圆弧虚线框） */
  var seg = TAU / n;
  for(var i = 0; i < n; i++){
    var s = list[i];
    var hot = state.hot === i;
    if(!hot && !s.active) continue;
    var a0 = -Math.PI / 2 + i * seg + 0.012;
    var a1 = -Math.PI / 2 + (i + 1) * seg - 0.012;
    c.save();
    c.translate(c0, c0);
    c.beginPath();
    wedgePath(c, a0, a1, R + 2, 2.4, HUB, 1.2);
    c.fillStyle = hot ? (s.danger ? '#ffdede' : '#fff0a8') : '#fbf4df';
    c.fill();
    c.restore();
  }

  /* 纸盘外圈：手绘粗线 */
  c.save();
  c.translate(c0, c0);
  c.beginPath();
  wobbleCircle(c, R + 4, 3);
  c.lineWidth = 3.2;
  c.lineJoin = 'round';
  c.strokeStyle = '#2d2d2d';
  c.stroke();
  c.restore();

  /* 扇区分隔：带一点弧度的短手绘线，不再连接成标准圆 */
  for(var b = 0; b < n; b++){
    var ang = -Math.PI / 2 + b * seg;
    var rIn = 54;
    var rOut = wobbleR(ang, R + 4, 3) - 3;
    var midR = (rIn + rOut) / 2;
    var bulge = (b % 2 ? 1 : -1) * 3.2;
    var mx = Math.cos(ang) * midR + Math.cos(ang + Math.PI / 2) * bulge;
    var my = Math.sin(ang) * midR + Math.sin(ang + Math.PI / 2) * bulge;
    c.save();
    c.translate(c0, c0);
    c.beginPath();
    c.moveTo(Math.cos(ang) * rIn, Math.sin(ang) * rIn);
    c.quadraticCurveTo(mx, my, Math.cos(ang) * rOut, Math.sin(ang) * rOut);
    c.lineWidth = 2.4;
    c.lineCap = 'round';
    c.strokeStyle = 'rgba(45,45,45,.78)';
    c.stroke();
    c.restore();
  }

  /* 长按进度：进度条贴合手绘轮廓绕整个轮盘一圈才清空当前区域 */
  if(state.longProgress != null && state.page === 'top'){
    c.save();
    c.translate(c0, c0);
    var lr = R - 13;
    wobbleArc(c, lr, 2.0, 0, TAU);
    c.lineWidth = 10;
    c.lineCap = 'round';
    c.strokeStyle = 'rgba(255,77,77,.16)';
    c.stroke();
    wobbleArc(c, lr, 2.0, -Math.PI / 2, -Math.PI / 2 + TAU * state.longProgress);
    c.lineWidth = 10;
    c.lineCap = 'round';
    c.strokeStyle = '#ff4d4d';
    c.stroke();
    c.restore();
  }
}

/* ---------- 中心 / 提示 ---------- */
function updateCenter(){
  var face = center.querySelector('.center-face');
  var sub = center.querySelector('.center-sub');
  center.classList.remove('red');
  if(state.page === 'top'){
    var isSelect = JT.tool === 'select';
    var isEraser = JT.tool === 'eraser';
    face.innerHTML = isSelect ? iconSvg('select') : (isEraser ? iconSvg('eraser') : iconSvg('pen'));
    face.style.background = isSelect ? '#2d5da1' : (isEraser ? '#efe9dd' : JT.pen.color);
    face.style.color = isSelect ? '#fff' : (isEraser ? '#2d2d2d' : (isLight(JT.pen.color) ? '#2d2d2d' : '#fff'));
    sub.textContent = '收起';
    center.dataset.act = 'close';
  } else {
    face.innerHTML = iconSvg('undo');
    face.style.background = '#fff9c4';
    face.style.color = '#2d2d2d';
    sub.textContent = '返回';
    center.dataset.act = 'back';
  }
}
function isLight(hex){
  var h = (hex || '').replace('#', '');
  if(h.length === 3) h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
  var r = parseInt(h.slice(0, 2), 16), g = parseInt(h.slice(2, 4), 16), b = parseInt(h.slice(4, 6), 16);
  return (r * .299 + g * .587 + b * .114) > 150;
}
function placeFloaters(){
  if(!tipEl) return;
  var above = (state.cy - RING - 58) >= 64;
  tipEl.style.left = state.cx + 'px';
  tipEl.style.top = (above ? state.cy - RING - 32 : state.cy + RING + 18) + 'px';
  tipEl.classList.toggle('below', !above);
}
function updateLabel(idx){
  if(!tipEl) return;
  placeFloaters();
  var list = sectorsFor(state.page);
  if(idx >= 0 && list[idx]){
    tipEl.textContent = list[idx].label;
    tipEl.classList.remove('muted');
    tipEl.classList.add('show');
    return;
  }
  var pt = pageTip(state.page);
  if(pt){
    tipEl.textContent = pt;
    tipEl.classList.add('muted');
    tipEl.classList.add('show');
  } else {
    tipEl.classList.remove('show');
  }
}

/* ---------- 高亮跟随 ---------- */
function setHot(idx){
  if(state.hot === idx) return;
  state.hot = idx;
  itemsEl.querySelectorAll('.wheel-item').forEach(function(b){
    b.classList.toggle('hot', +b.dataset.i === idx);
  });
  updateLabel(idx);
  paintDisc();
}

/* ---------- 长按橡皮 → 清空当前区域（一次性、可取消） ---------- */
function longEnabled(){
  var g = (JT.gcfg && JT.gcfg.get()) || {};
  return g.longPress !== false;
}
function longMs(){
  var g = (JT.gcfg && JT.gcfg.get()) || {};
  return g.longPressMs || 620;
}
function cancelLong(){
  if(state.longTimer){ clearTimeout(state.longTimer); state.longTimer = null; }
  if(state.longRaf){ cancelAnimationFrame(state.longRaf); state.longRaf = 0; }
  if(state.longIdx !== -1) state.longIdx = -1;
  if(state.longProgress != null){ state.longProgress = null; paintDisc(); }
}
function armLong(){
  cancelLong();
  state.longIdx = 1;
  state.longProgress = 0;
  var t0 = performance.now();
  var dur = longMs();
  function tick(){
    if(state.longIdx !== 1) return;
    var p = Math.min(1, (performance.now() - t0) / dur);
    state.longProgress = p;
    paintDisc();
    if(p < 1) state.longRaf = requestAnimationFrame(tick);
  }
  state.longTimer = setTimeout(function(){
    if(state.longIdx !== 1) return;
    state.longIdx = -1;
    state.longTimer = null;
    if(state.longRaf){ cancelAnimationFrame(state.longRaf); state.longRaf = 0; }
    state.longProgress = null;
    fireLongClear();
  }, dur);
  state.longRaf = requestAnimationFrame(tick);
}
function fireLongClear(){
  if(state.pointer) state.pointer.consumed = true;
  var b = JT.activeBoard ? JT.activeBoard() : null;
  if(b && b.hasInk()){
    b.clear();
    JT.toast('已清空当前区域（可撤销）', 'fa-eraser');
  } else {
    JT.toast('当前区域没有墨迹', 'fa-lightbulb');
  }
  close();
}

/* ---------- 指针：按住滑到扇区松手 / 轻点 ---------- */
function uiDown(e){
  if(e.pointerType === 'mouse' && e.button !== 0) return;
  if(!state.open) return;
  e.preventDefault();
  e.stopPropagation();
  if(e.target.closest('.wheel-center')){
    if(center.dataset.act === 'close') close();
    else setPage('top');
    return;
  }
  if(state.pointer) return;   /* 只跟第一根按下的手指 */
  state.pointer = { id:e.pointerId, consumed:false };
  var h = hitTest(e.clientX, e.clientY);
  setHot(h.zone === 'sector' ? h.idx : -1);
  /* 长按「橡皮」扇区（top 页 idx === 1） */
  if(state.page === 'top' && h.zone === 'sector' && h.idx === 1 && longEnabled()){
    armLong();
  }
}
function onMove(e){
  if(!state.pointer || state.pointer.id !== e.pointerId) return;
  e.preventDefault && e.preventDefault();
  if(!state.open) return;
  var h = hitTest(e.clientX, e.clientY);
  var idx = h.zone === 'sector' ? h.idx : -1;
  if(state.longIdx === 1 && idx !== 1){ cancelLong(); }
  setHot(idx);
}
function onUp(e){
  if(!state.pointer || state.pointer.id !== e.pointerId) return;
  var p = state.pointer;
  cancelLong();
  state.pointer = null;
  if(e.type === 'pointercancel') return;
  if(p.consumed || !state.open) return;
  var h = hitTest(e.clientX, e.clientY);
  if(h.zone === 'out'){ close(); return; }
  if(h.zone === 'center'){ return; }         /* 中心由 uiDown 处理 */
  if(h.zone === 'sector') choose(h.idx);
}

/* ---------- 选择扇区 ---------- */
function choose(idx){
  var list = sectorsFor(state.page);
  var s = list[idx];
  if(!s) return;
  var id = s.id;

  if(state.page === 'top'){
    if(id === 'pen'){ JT.setTool && JT.setTool('pen'); setPage('colors'); return; }
    if(id === 'eraser'){ JT.setTool && JT.setTool('eraser'); setPage('erasers'); return; }
    if(id === 'shape'){ setPage('shape'); return; }
    if(id === 'more'){ setPage('more'); return; }
    if(id === 'select'){ JT.setTool && JT.setTool('select'); setPage('select'); return; }
    return;
  }
  if(state.page === 'shape'){
    if(id.indexOf('vec:') === 0){
      var mode = id.slice(4);
      close();
      if(JT.vector && JT.vector.open) JT.vector.open(mode);
    }
    return;
  }
  if(state.page === 'colors'){
    if(id === 'widths-open'){ setPage('widths'); return; }
    if(id.indexOf('color:') === 0){
      JT.pen.setColor(id.slice(6));
      JT.setTool && JT.setTool('pen');
      close();
    }
    return;
  }
  if(state.page === 'widths'){
    if(id.indexOf('width:') === 0){
      JT.pen.setWidth(+id.slice(6));
      JT.setTool && JT.setTool('pen');
      close();
    }
    return;
  }
  if(state.page === 'erasers'){
    if(id.indexOf('eraser:') === 0){
      JT.setTool && JT.setTool('eraser');
      JT.pen.setEraser(+id.slice(7));
      close();
    }
    return;
  }
  if(state.page === 'more'){
    if(id.indexOf('act:') === 0){
      JT.actions && JT.actions.run(id.slice(4));
      close();
    }
    return;
  }
  if(state.page === 'select'){
    JT.actions && JT.actions.run(id);
    close();
  }
}

/* ---------- 圆钮拖动 / 点击 ---------- */
function fabDown(e){
  if(e.pointerType === 'mouse' && e.button !== 0) return;
  e.preventDefault();
  e.stopPropagation();
  if(state.open){ close(); return; }
  var d = { id:e.pointerId, ox:e.clientX, oy:e.clientY, fx:state.fx, fy:state.fy, moved:false };
  try{ fab.setPointerCapture(e.pointerId); }catch(err){}
  function mv(ev){
    if(ev.pointerId !== d.id) return;
    var dx = ev.clientX - d.ox, dy = ev.clientY - d.oy;
    if(!d.moved && Math.hypot(dx, dy) > 8) d.moved = true;
    if(d.moved){
      ev.preventDefault();
      var c = clampFabXY(d.fx + dx, d.fy + dy);
      state.fx = c.x; state.fy = c.y;
      placeFab();
    }
  }
  function up(ev){
    if(ev.pointerId !== d.id) return;
    window.removeEventListener('pointermove', mv);
    window.removeEventListener('pointerup', up, true);
    window.removeEventListener('pointercancel', up, true);
    if(ev.type === 'pointercancel') return;
    if(d.moved){ savePos(); return; }
    if(state.visible) openAt(state.fx, state.fy, false);
  }
  window.addEventListener('pointermove', mv, { passive:false });
  window.addEventListener('pointerup', up, true);
  window.addEventListener('pointercancel', up, true);
}

/* ---------- 外部接口 ---------- */
function refresh(){
  paintFab();
  if(state.open){
    buildItems();
    paintDisc();
    updateCenter();
    updateLabel(state.hot);
  }
}

JT.wheel = {
  build: build,
  openAt: openAt,
  openCenter: function(){ openAt(state.fx, state.fy, false); },
  close: close,
  toggle: function(){ if(state.open) close(); else if(state.visible) openAt(state.fx, state.fy, false); },
  refresh: refresh,
  setVisible: setVisible,
  isOpen: function(){ return state.open; },
  isVisible: function(){ return state.visible; }
};
JT.onPenChange = function(){ refresh(); };

})();
