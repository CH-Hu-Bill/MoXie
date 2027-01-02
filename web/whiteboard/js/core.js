/* ============================================================
   书写内核（重写自 ParkerEasiNote 的笔迹算法，MIT）
   · 变宽丝带笔迹 / 橡皮（destination-out）/ 世界坐标（无限画布缩放平移）
   · 静态层缓存 / 快照撤销重做
   · 选择 + 变形（拖动 / 缩放 / 旋转 / 删除）
   · 导出包围盒 PNG
   每个区域（主画布 / 题目批注 / 板中板 / 配图）都是同一份 createBoard 实例
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

function clamp(v, a, b){ return v < a ? a : (v > b ? b : v); }
function esc(s){
  return String(s == null ? '' : s).replace(/[&<>"']/g, function(ch){
    return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[ch];
  });
}
JT.clamp = clamp;
JT.escape = esc;

/* 当前全局工具：pen / eraser / select（轮盘与手势共用） */
JT.tool = 'pen';

/* ---------- 拖动：浮窗标题栏、胶囊共用 ----------
   onMove 给的是「相对按下点的总位移」；move/up 挂 window，避免 setPointerCapture 失败时失控。
   返回 dispose() 供浮窗关闭时清理监听。 */
JT.dragify = function(handle, onMove, opt){
  opt = opt || {};
  var start = null, pid = null;

  function onDown(e){
    /* 只有鼠标才看键位：触摸/笔在部分设备上 button 是 -1 */
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    if(e.target.closest('button,input,textarea,a')) return;
    e.preventDefault();
    e.stopPropagation();
    try{ handle.setPointerCapture(e.pointerId); }catch(err){}
    pid = (e.pointerId == null) ? null : e.pointerId;
    start = { x:e.clientX, y:e.clientY, moved:false };
    if(opt.onStart) opt.onStart(e);
  }
  function onMoveEv(e){
    if(!start) return;
    if(pid !== null && e.pointerId !== pid) return;
    var dx = e.clientX - start.x, dy = e.clientY - start.y;
    if(!start.moved && Math.abs(dx) + Math.abs(dy) > 3){
      start.moved = true;
      if(opt.onMoveStart) opt.onMoveStart(e);
    }
    if(start.moved) onMove(dx, dy, e);
  }
  function end(e){
    if(!start) return;
    if(pid !== null && e && e.pointerId !== undefined && e.pointerId !== pid) return;
    var moved = start.moved;
    start = null; pid = null;
    try{ handle.releasePointerCapture(e && e.pointerId); }catch(err){}
    if(opt.onEnd) opt.onEnd(moved, e);
  }
  function onBlur(){ if(start) end(null); }

  handle.addEventListener('pointerdown', onDown);
  window.addEventListener('pointermove', onMoveEv, { passive:false });
  window.addEventListener('pointerup', end, true);
  window.addEventListener('pointercancel', end, true);
  window.addEventListener('blur', onBlur);

  return function dispose(){
    handle.removeEventListener('pointerdown', onDown);
    window.removeEventListener('pointermove', onMoveEv);
    window.removeEventListener('pointerup', end, true);
    window.removeEventListener('pointercancel', end, true);
    window.removeEventListener('blur', onBlur);
    start = null; pid = null;
  };
};

/* ---------- 全局统一的笔（轮盘控制所有区域） ---------- */
var PEN_KEY = 'jt2_pen';
JT.PEN_COLORS = [
  { id:'ink',   name:'铅笔黑', c:'#2d2d2d' },
  { id:'red',   name:'批改红', c:'#ff4d4d' },
  { id:'blue',  name:'圆珠笔蓝', c:'#2d5da1' },
  { id:'yellow',name:'便签黄', c:'#e2b425' },
  { id:'green', name:'草绿',   c:'#3f9d5a' },
  { id:'purple',name:'紫',     c:'#7a5cc4' }
];
JT.PEN_WIDTHS = [4, 7, 12];
JT.ERASER_SIZES = [24, 44, 72, 110];

JT.pen = (function(){
  var p = { color:JT.PEN_COLORS[0].c, width:7, eraser:44, tool:'pen' };
  try{
    var raw = JSON.parse(localStorage.getItem(PEN_KEY) || 'null');
    if(raw && typeof raw === 'object'){
      if(typeof raw.color === 'string') p.color = raw.color;
      if(typeof raw.width === 'number') p.width = clamp(raw.width, 1, 60);
      if(typeof raw.eraser === 'number') p.eraser = clamp(raw.eraser, 8, 300);
      if(raw.tool === 'eraser') p.tool = 'eraser';
    }
  }catch(e){}
  function save(){
    try{ localStorage.setItem(PEN_KEY, JSON.stringify({ color:p.color, width:p.width, eraser:p.eraser })); }catch(e){}
  }
  return {
    get color(){ return p.color; },
    get width(){ return p.width; },
    get eraser(){ return p.eraser; },
    get tool(){ return p.tool; },
    setColor:function(c){ p.color = c; save(); if(JT.onPenChange) JT.onPenChange(); },
    setWidth:function(w){ p.width = w; save(); if(JT.onPenChange) JT.onPenChange(); },
    setEraser:function(s){ p.eraser = s; save(); if(JT.onPenChange) JT.onPenChange(); },
    setTool:function(t){ p.tool = (t === 'eraser') ? 'eraser' : 'pen'; if(JT.onPenChange) JT.onPenChange(); }
  };
})();

/* ---------- 轻提示：同文案去重 + 最多同时 4 条 ---------- */
var _toastLast = {}, _toastAt = {};
JT.toast = function(msg, icon, type){
  var box = document.getElementById('toast-container');
  if(!box) return;
  var key = String(msg);
  var now = Date.now();
  if(_toastLast[key] && now - _toastLast[key] < 900) return;   /* 同文案 0.9s 内不重复 */
  _toastLast[key] = now;
  var live = box.querySelectorAll('.toast:not(.out)');
  if(live.length >= 4) live[0].remove();
  var el = document.createElement('div');
  var cls = (type === 'error' || type === 'success' || type === 'warn') ? (' ' + type) : '';
  el.className = 'toast' + cls;
  el.innerHTML = '<i class="fas ' + (icon || 'fa-lightbulb') + '"></i><span>' + esc(msg) + '</span>';
  box.appendChild(el);
  _toastAt[key] = setTimeout(function(){ delete _toastLast[key]; }, 1000);
  setTimeout(function(){
    el.classList.add('out');
    setTimeout(function(){ el.remove(); }, 260);
  }, type === 'error' ? 3200 : 1900);
};
JT.clearToasts = function(){
  var box = document.getElementById('toast-container');
  if(!box) return;
  box.querySelectorAll('.toast').forEach(function(el){ el.remove(); });
  _toastLast = {}; _toastAt = {};
};

/* ---------- 确认弹窗 ---------- */
JT.confirm = function(opt){
  opt = opt || {};
  return new Promise(function(resolve){
    var ov = document.createElement('div');
    ov.className = 'gmodal-ov';
    ov.innerHTML =
      '<div class="gmodal" role="dialog" aria-modal="true">' +
        (opt.html ? '' : '<div class="tack"></div>') +
        '<h4>' + esc(opt.title || '确认') + '</h4>' +
        '<p>' + (opt.html || esc(opt.text || '')) + '</p>' +
        '<div class="gm-actions">' +
          '<button class="gb-btn secondary" data-x="cancel">' + esc(opt.cancelLabel || '取消') + '</button>' +
          '<button class="gb-btn ' + (opt.danger ? 'danger' : 'primary') + '" data-x="ok">' + esc(opt.okLabel || '确定') + '</button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(ov);
    requestAnimationFrame(function(){ ov.classList.add('open'); });
    function done(v){
      ov.classList.remove('open');
      setTimeout(function(){ ov.remove(); }, 240);
      resolve(v);
    }
    ov.querySelector('[data-x="cancel"]').onclick = function(){ done(false); };
    ov.querySelector('[data-x="ok"]').onclick = function(){ done(true); };
    ov.addEventListener('click', function(e){ if(e.target === ov) done(false); });
    function onKey(e){
      if(!document.body.contains(ov)){ document.removeEventListener('keydown', onKey); return; }
      if(e.key === 'Escape'){ e.preventDefault(); done(false); }
      if(e.key === 'Enter'){ e.preventDefault(); done(true); }
    }
    document.addEventListener('keydown', onKey);
  });
};

/* ---------- 笔迹绘制：丝带笔迹（ParkerEasiNote，MIT，逐行沿用） ---------- */
function pressureOf(p){
  var v = (p && p.pressure != null && !isNaN(p.pressure)) ? p.pressure : 0.5;
  return Math.max(0.08, Math.min(1, v));
}

function drawInkStroke(c, el){
  var pts = el.points;
  if(!pts || !pts.length) return;
  var base = Math.max(0.8, el.thickness || 4);
  c.setLineDash([]);
  c.lineCap = 'round';
  c.lineJoin = 'round';
  c.strokeStyle = el.color;
  c.fillStyle = el.color;

  if(pts.length === 1){
    var r0 = Math.max(0.7, base * (0.35 + pressureOf(pts[0]) * 0.55));
    c.beginPath();
    c.arc(pts[0].x, pts[0].y, r0, 0, Math.PI * 2);
    c.fill();
    return;
  }

  var q = [pts[0]];
  for(var i = 1; i < pts.length; i++){
    var pp = pts[i], last = q[q.length - 1];
    var dx = pp.x - last.x, dy = pp.y - last.y;
    if(dx * dx + dy * dy < 0.16){
      last.pressure = pressureOf(pp);
      continue;
    }
    q.push(pp);
  }
  if(q.length === 1){ q.push({ x:q[0].x + 0.01, y:q[0].y + 0.01, pressure:pressureOf(q[0]) }); }

  var n = q.length;
  var half = new Array(n);
  for(var j = 0; j < n; j++){
    var t = n > 1 ? j / (n - 1) : 0;
    var taper = 1;
    if(t > 0.88) taper = 1 - ((t - 0.88) / 0.12) * 0.42;
    if(t < 0.08) taper *= 0.62 + (t / 0.08) * 0.38;
    var w = base * (0.42 + pressureOf(q[j]) * 0.78) * taper;
    half[j] = Math.max(0.62, w / 2);
  }

  var nx = new Array(n), ny = new Array(n);
  for(var m = 0; m < n; m++){
    var a = q[Math.max(0, m - 1)], b = q[Math.min(n - 1, m + 1)];
    var vx = b.x - a.x, vy = b.y - a.y;
    var len = Math.sqrt(vx * vx + vy * vy) || 1;
    nx[m] = -vy / len;
    ny[m] = vx / len;
  }

  c.beginPath();
  c.moveTo(q[0].x + nx[0] * half[0], q[0].y + ny[0] * half[0]);
  for(var k1 = 1; k1 < n - 1; k1++){
    var cx1 = q[k1].x + nx[k1] * half[k1], cy1 = q[k1].y + ny[k1] * half[k1];
    var ex1 = q[k1 + 1].x + nx[k1 + 1] * half[k1 + 1], ey1 = q[k1 + 1].y + ny[k1 + 1] * half[k1 + 1];
    c.quadraticCurveTo(cx1, cy1, (cx1 + ex1) / 2, (cy1 + ey1) / 2);
  }
  c.lineTo(q[n - 1].x + nx[n - 1] * half[n - 1], q[n - 1].y + ny[n - 1] * half[n - 1]);
  c.lineTo(q[n - 1].x - nx[n - 1] * half[n - 1], q[n - 1].y - ny[n - 1] * half[n - 1]);
  for(var k2 = n - 2; k2 > 0; k2--){
    var cx2 = q[k2].x - nx[k2] * half[k2], cy2 = q[k2].y - ny[k2] * half[k2];
    var ex2 = q[k2 - 1].x - nx[k2 - 1] * half[k2 - 1], ey2 = q[k2 - 1].y - ny[k2 - 1] * half[k2 - 1];
    c.quadraticCurveTo(cx2, cy2, (cx2 + ex2) / 2, (cy2 + ey2) / 2);
  }
  c.closePath();
  c.fill();
  var rStart = Math.min(half[0], (n > 1 ? half[1] : half[0]) * 1.05);
  c.beginPath();
  c.arc(q[0].x, q[0].y, rStart, 0, Math.PI * 2);
  c.fill();
  c.beginPath();
  c.arc(q[n - 1].x, q[n - 1].y, half[n - 1], 0, Math.PI * 2);
  c.fill();
}

function drawEraserStroke(c, el){
  var pts = el.points;
  if(!pts || !pts.length) return;
  var size = el.thickness;
  c.setLineDash([]);
  c.strokeStyle = 'rgba(0,0,0,1)';
  c.fillStyle = 'rgba(0,0,0,1)';
  c.lineWidth = size;
  c.lineCap = 'round';
  c.lineJoin = 'round';
  if(pts.length === 1){
    c.beginPath();
    c.arc(pts[0].x, pts[0].y, size / 2, 0, Math.PI * 2);
    c.fill();
    return;
  }
  c.beginPath();
  c.moveTo(pts[0].x, pts[0].y);
  for(var i = 1; i < pts.length; i++) c.lineTo(pts[i].x, pts[i].y);
  c.stroke();
}

function textWidthOf(el){
  var str = String(el.text || '');
  var size = el.size || 16;
  var w = 0;
  for(var i = 0; i < str.length; i++){
    var code = str.charCodeAt(i);
    w += (code > 255 ? 0.98 : 0.58) * size;
  }
  return w;
}
function drawText(c, el){
  c.save();
  c.translate(el.x, el.y);
  if(el.rot) c.rotate(el.rot);
  c.font = '600 ' + (el.size || 16) + 'px Kalam, "ZCOOL KuaiLe", "Ma Shan Zheng", sans-serif';
  c.textAlign = 'center';
  c.textBaseline = 'middle';
  c.fillStyle = el.color || '#2d2d2d';
  c.fillText(String(el.text == null ? '' : el.text), 0, 0);
  c.restore();
}
function drawVec(c, el){
  var paths = el.paths || [];
  if(!paths.length) return;
  c.setLineDash([]);
  c.lineJoin = 'round';
  c.lineCap = 'round';
  c.strokeStyle = el.color || '#2d2d2d';
  c.fillStyle = el.fill || el.color || '#2d2d2d';
  c.lineWidth = Math.max(0.5, el.thickness || 3);
  for(var k = 0; k < paths.length; k++){
    var pts = paths[k];
    if(!pts || !pts.length) continue;
    c.beginPath();
    c.moveTo(pts[0].x, pts[0].y);
    for(var i = 1; i < pts.length; i++) c.lineTo(pts[i].x, pts[i].y);
    if(el.closed){
      c.closePath();
      if(el.fill) c.fill();
    }
    c.stroke();
  }
}
function paintOne(c, el){
  if(!el) return;
  if(el.type === 'eraser') drawEraserStroke(c, el);
  else if(el.type === 'vec') drawVec(c, el);
  else if(el.type === 'text') drawText(c, el);
  else drawInkStroke(c, el);
}

/* ---------- 元素几何 ---------- */
function eachPoint(el, fn){
  if(!el) return;
  if(el.type === 'text'){
    var tw = textWidthOf(el) / 2, th = (el.size || 16) * 0.62;
    fn({ x:el.x - tw, y:el.y - th }, 0);
    fn({ x:el.x + tw, y:el.y - th }, 1);
    fn({ x:el.x + tw, y:el.y + th }, 2);
    fn({ x:el.x - tw, y:el.y + th }, 3);
    return;
  }
  if(el.type === 'vec'){
    var paths = el.paths || [];
    for(var a = 0; a < paths.length; a++){
      var path = paths[a];
      for(var i = 0; i < path.length; i++) fn(path[i], i);
    }
    return;
  }
  var pts = el.points || [];
  for(var i = 0; i < pts.length; i++) fn(pts[i], i);
}
function elBBox(el){
  var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
  eachPoint(el, function(p){
    if(p.x < minX) minX = p.x;
    if(p.x > maxX) maxX = p.x;
    if(p.y < minY) minY = p.y;
    if(p.y > maxY) maxY = p.y;
  });
  if(minX === Infinity) return null;
  var pad = (el.thickness || 4) / 2;
  return { x:minX - pad, y:minY - pad, w:(maxX - minX) + pad * 2, h:(maxY - minY) + pad * 2 };
}
function unionBBox(list){
  var b = null;
  for(var i = 0; i < list.length; i++){
    var e = elBBox(list[i]);
    if(!e) continue;
    if(!b) b = { x0:e.x, y0:e.y, x1:e.x + e.w, y1:e.y + e.h };
    else {
      b.x0 = Math.min(b.x0, e.x); b.y0 = Math.min(b.y0, e.y);
      b.x1 = Math.max(b.x1, e.x + e.w); b.y1 = Math.max(b.y1, e.y + e.h);
    }
  }
  if(!b) return null;
  return { x:b.x0, y:b.y0, w:b.x1 - b.x0, h:b.y1 - b.y0 };
}
function xformPoint(p, m){
  return { x:m[0] * p.x + m[2] * p.y + m[4], y:m[1] * p.x + m[3] * p.y + m[5], pressure:p.pressure };
}
function xformEl(el, m, scale){
  var th = Math.max(0.4, (el.thickness || 4) * (scale || 1));
  if(el.type === 'text'){
    var tp = xformPoint({ x:el.x, y:el.y }, m);
    var det = Math.abs(m[0] * m[3] - m[1] * m[2]);
    var sc = Math.sqrt(det) || 1;
    var ang = Math.atan2(m[1], m[0]);
    return {
      type:'text', text:el.text, color:el.color,
      x:tp.x, y:tp.y,
      size:Math.max(3, (el.size || 16) * sc),
      rot:(el.rot || 0) + ang
    };
  }
  if(el.type === 'vec'){
    return {
      type:'vec', color:el.color, thickness:th, fill:el.fill || null, closed:!!el.closed,
      paths:(el.paths || []).map(function(path){
        return path.map(function(p){ return xformPoint(p, m); });
      })
    };
  }
  var pts = new Array(el.points.length);
  for(var i = 0; i < el.points.length; i++) pts[i] = xformPoint(el.points[i], m);
  return { type:el.type, color:el.color, thickness:th, points:pts };
}
function cloneEl(el){
  if(el.type === 'text'){
    return { type:'text', text:el.text, color:el.color, x:el.x, y:el.y, size:el.size || 16, rot:el.rot || 0 };
  }
  if(el.type === 'vec'){
    return {
      type:'vec', color:el.color, thickness:el.thickness, fill:el.fill || null, closed:!!el.closed,
      paths:(el.paths || []).map(function(path){ return path.map(function(p){ return { x:p.x, y:p.y }; }); })
    };
  }
  return { type:el.type, color:el.color, thickness:el.thickness, points:el.points.map(function(p){ return { x:p.x, y:p.y, pressure:p.pressure }; }) };
}

/* ============================================================
   createBoard
   opts: { canvas, host, bg, zoomable:true, minZoom:.25, maxZoom:8,
           fixedView:false, measure:fn, onChange:fn, onCommit:fn,
           bgImage:Image }
   ============================================================ */
JT.createBoard = function(opts){
  opts = opts || {};
  var canvas = opts.canvas;
  var host = opts.host || canvas.parentNode;
  var ctx = canvas.getContext('2d');

  var S = {
    els: [],
    view: { k:1, tx:0, ty:0 },
    bg: opts.bg || 'transparent',
    bgImage: opts.bgImage || null,
    zoomable: opts.zoomable !== false && !opts.fixedView,
    minZoom: opts.minZoom || .25,
    maxZoom: opts.maxZoom || 8,
    selectMode: false
  };
  var W = 1, H = 1, DPR = 1;
  var hist = { stack: [[]], idx: 0 };
  var cache = document.createElement('canvas');
  var cacheCtx = cache.getContext('2d');
  var cacheValid = false;
  var strokes = new Map();   /* pid -> stroke record */
  var cursorEl = null;
  var renderRaf = 0;

  /* ---------- 尺寸 ---------- */
  function measureSize(){
    if(typeof opts.measure === 'function'){
      var m = opts.measure() || {};
      return { w:Math.max(1, Math.round(m.w || 1)), h:Math.max(1, Math.round(m.h || 1)) };
    }
    var r = host.getBoundingClientRect();
    return { w:Math.max(1, Math.round(r.width)), h:Math.max(1, Math.round(r.height)) };
  }
  function resize(){
    var s = measureSize();
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    W = s.w; H = s.h; DPR = dpr;
    canvas.style.width = W + 'px';
    canvas.style.height = H + 'px';
    var pw = Math.max(1, Math.round(W * dpr)), ph = Math.max(1, Math.round(H * dpr));
    if(canvas.width !== pw || canvas.height !== ph){ canvas.width = pw; canvas.height = ph; }
    cacheValid = false;
    render();
  }
  function base(){ return canvas.width / Math.max(1, W); }

  function toWorld(clientX, clientY){
    var r = canvas.getBoundingClientRect();
    var x = clientX - r.left, y = clientY - r.top;
    return { x:(x - S.view.tx) / S.view.k, y:(y - S.view.ty) / S.view.k };
  }
  function toClient(wx, wy){
    var r = canvas.getBoundingClientRect();
    return { x:r.left + wx * S.view.k + S.view.tx, y:r.top + wy * S.view.k + S.view.ty };
  }

  /* 配图（bgImage）限制：不能把图片拖到画布外，缩放也有上下限，避免“到处滚找不到题” */
  function bgSize(){
    if(!S.bgImage) return null;
    var iw = S.bgImage.naturalWidth || S.bgImage.width || 0;
    var ih = S.bgImage.naturalHeight || S.bgImage.height || 0;
    return (iw && ih) ? { w:iw, h:ih } : null;
  }
  function bgLimits(){
    var z = bgSize();
    if(!z) return { min:S.minZoom, max:S.maxZoom };
    var fit = Math.min((W - 64) / z.w, (H - 64) / z.h);
    if(!(fit > 0)) fit = 0.1;
    return { min: Math.max(0.02, fit * 0.55), max: Math.max(4, fit * 8) };
  }
  function clampViewToBg(v){
    var lim = bgLimits();
    var k = clamp(v.k, lim.min, lim.max);
    var z = bgSize();
    if(!z) return { k:k, tx:v.tx, ty:v.ty };
    var sw = z.w * k, sh = z.h * k;
    var tx = sw <= W ? clamp(v.tx, 0, W - sw) : clamp(v.tx, W - sw, 0);
    var ty = sh <= H ? clamp(v.ty, 0, H - sh) : clamp(v.ty, H - sh, 0);
    return { k:k, tx:tx, ty:ty };
  }
  function scheduleRender(){
    if(renderRaf) return;
    renderRaf = requestAnimationFrame(function(){
      renderRaf = 0;
      render();
    });
  }
  function setView(v){
    var c = clampViewToBg(v);
    S.view = { k:c.k, tx:c.tx, ty:c.ty };
    cacheValid = false;
    scheduleRender();
    if(opts.onChange) opts.onChange();
  }
  function zoomAt(clientX, clientY, factor){
    if(!S.zoomable) return;
    var r = canvas.getBoundingClientRect();
    var sx = clientX - r.left, sy = clientY - r.top;
    var p = toWorld(clientX, clientY);
    var lim = bgLimits();
    var k = clamp(S.view.k * factor, lim.min, lim.max);
    setView({ k:k, tx:sx - p.x * k, ty:sy - p.y * k });
  }
  function panBy(dx, dy){
    if(!S.zoomable) return;
    setView({ k:S.view.k, tx:S.view.tx + dx, ty:S.view.ty + dy });
  }
  function resetView(){ setView({ k:1, tx:0, ty:0 }); }

  /* ---------- 渲染 ---------- */
  function rebuildCache(){
    if(cache.width !== canvas.width || cache.height !== canvas.height){
      cache.width = canvas.width; cache.height = canvas.height;
    }
    var c = cacheCtx, b = base(), v = S.view;
    c.setTransform(1, 0, 0, 1, 0, 0);
    c.clearRect(0, 0, cache.width, cache.height);
    c.setTransform(b * v.k, 0, 0, b * v.k, b * v.tx, b * v.ty);
    c.lineJoin = 'round'; c.lineCap = 'round';
    for(var i = 0; i < S.els.length; i++){
      var el = S.els[i];
      c.save();
      c.globalCompositeOperation = (el.type === 'eraser') ? 'destination-out' : 'source-over';
      paintOne(c, el);
      c.restore();
    }
    cacheValid = true;
  }

  function render(){
    if(!canvas.width || !canvas.height) return;
    if(!cacheValid) rebuildCache();
    var b = base(), v = S.view;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    if(S.bgImage){
      var iw = S.bgImage.naturalWidth || S.bgImage.width || 1;
      var ih = S.bgImage.naturalHeight || S.bgImage.height || 1;
      ctx.setTransform(b * v.k, 0, 0, b * v.k, b * v.tx, b * v.ty);
      ctx.drawImage(S.bgImage, 0, 0, iw, ih);
      ctx.setTransform(1, 0, 0, 1, 0, 0);
    } else if(S.bg !== 'transparent'){
      ctx.fillStyle = S.bg;
      ctx.fillRect(0, 0, canvas.width, canvas.height);
    }
    ctx.drawImage(cache, 0, 0);
    /* 正在写的笔迹叠在最上面 */
    if(strokes.size){
      ctx.setTransform(b * v.k, 0, 0, b * v.k, b * v.tx, b * v.ty);
      strokes.forEach(function(rec){
        if(!rec || !rec.el) return;
        ctx.save();
        ctx.globalCompositeOperation = (rec.el.type === 'eraser') ? 'destination-out' : 'source-over';
        paintOne(ctx, rec.el);
        ctx.restore();
      });
      ctx.setTransform(1, 0, 0, 1, 0, 0);
    }
    paintSelection();
  }

  /* ---------- 历史 ---------- */
  function pushHistory(){
    if(hist.idx < hist.stack.length - 1) hist.stack = hist.stack.slice(0, hist.idx + 1);
    hist.stack.push(S.els.slice());
    if(hist.stack.length > 80) hist.stack.shift();
    hist.idx = hist.stack.length - 1;
  }
  function commit(){
    pushHistory();
    cacheValid = false;
    render();
    if(opts.onCommit) opts.onCommit();
    if(opts.onChange) opts.onChange();
  }
  function undo(){
    if(hist.idx <= 0) return false;
    hist.idx--;
    S.els = hist.stack[hist.idx].slice();
    sel.items = [];
    cacheValid = false;
    render();
    if(opts.onChange) opts.onChange();
    return true;
  }
  function redo(){
    if(hist.idx >= hist.stack.length - 1) return false;
    hist.idx++;
    S.els = hist.stack[hist.idx].slice();
    sel.items = [];
    cacheValid = false;
    render();
    if(opts.onChange) opts.onChange();
    return true;
  }
  function clear(){
    if(!S.els.length) return false;
    S.els = [];
    sel.items = [];
    commit();
    return true;
  }
  /* 插入矢量元素（函数图像 / 几何图形），可选自动选中 */
  function addElements(list, select){
    if(!list || !list.length) return [];
    if(select && !S.selectMode) setSelectMode(true);
    for(var i = 0; i < list.length; i++) S.els.push(list[i]);
    if(select) sel.items = list.slice();
    commit();
    return list;
  }

  /* ---------- 书写 ---------- */
  function beginStroke(kind, sample){
    var p = toWorld(sample.clientX, sample.clientY);
    var k = S.view.k;
    var isEraser = kind === 'eraser';
    var visualW = isEraser ? JT.pen.eraser : JT.pen.width;
    var pr = 0.5;
    if(!isEraser && sample.pressure !== undefined && sample.pressure > 0 && sample.pressure !== 0.5) pr = sample.pressure;
    var el = {
      type: isEraser ? 'eraser' : 'pen',
      color: isEraser ? '#000' : JT.pen.color,
      thickness: visualW / k,
      points: [{ x:p.x, y:p.y, pressure:pr }]
    };
    var rec = {
      el: el, sx:p.x, sy:p.y, lastX:p.x, lastY:p.y,
      lastT: performance.now(), lastV:.72, isEraser:isEraser
    };
    strokes.set('stroke', rec);
    scheduleRender();
    return rec;
  }

  function strokeTo(sample){
    var rec = strokes.get('stroke');
    if(!rec) return;
    var p = toWorld(sample.clientX, sample.clientY);
    var el = rec.el;
    var isEraser = rec.isEraser;
    var k = S.view.k;

    var rawDx = p.x - rec.sx, rawDy = p.y - rec.sy;
    var rawDist = Math.sqrt(rawDx * rawDx + rawDy * rawDy) * k;
    var sm = isEraser ? 0.92 : Math.min(0.94, 0.62 + rawDist * 0.055);
    rec.sx += rawDx * sm;
    rec.sy += rawDy * sm;
    if(!isEraser && rawDist > 80){ rec.sx = p.x; rec.sy = p.y; }
    var sx = rec.sx, sy = rec.sy;
    var dx = sx - rec.lastX, dy = sy - rec.lastY;
    var dist2 = dx * dx + dy * dy;
    var dist2Screen = dist2 * k * k;
    if(dist2Screen < 0.16) return;

    if(dist2Screen > 900 && !isEraser){
      var steps = Math.min(6, Math.floor(Math.sqrt(dist2Screen) / 24));
      for(var s1 = 1; s1 < steps; s1++){
        var tt = s1 / steps;
        el.points.push({
          x: rec.lastX + dx * tt, y: rec.lastY + dy * tt,
          pressure: (el.points[el.points.length - 1] || { pressure:.6 }).pressure
        });
      }
    }
    var now = performance.now();
    var dt = Math.max(now - rec.lastT, 1);
    var speed = Math.sqrt(dist2Screen) / dt;
    rec.lastV = rec.lastV * 0.72 + speed * 0.28;

    var pressure;
    var native = (sample.pressure !== undefined && sample.pressure !== null) ? sample.pressure : undefined;
    if(native !== undefined && native > 0 && native !== 0.5 && native < 1){
      pressure = native;
    } else {
      pressure = Math.max(0.42, Math.min(0.94, 0.94 - rec.lastV * 0.46));
    }
    var prev = el.points[el.points.length - 1];
    if(prev && !isEraser) pressure = prev.pressure * 0.72 + pressure * 0.28;

    el.points.push({ x:sx, y:sy, pressure:pressure });
    rec.lastX = sx; rec.lastY = sy; rec.lastT = now;
    scheduleRender();
  }

  function endStroke(sample){
    var rec = strokes.get('stroke');
    if(!rec) return;
    if(sample && sample.clientX !== undefined){
      var p = toWorld(sample.clientX, sample.clientY);
      var lp = rec.el.points[rec.el.points.length - 1];
      var dx = p.x - lp.x, dy = p.y - lp.y;
      if(dx * dx + dy * dy > 1) rec.el.points.push({ x:p.x, y:p.y, pressure:lp.pressure });
    }
    strokes.delete('stroke');
    if(rec.el.points.length){
      S.els.push(rec.el);
      commit();
    } else render();
  }
  function cancelStroke(){
    if(!strokes.size) return;
    strokes.clear();
    render();
  }

  /* ---------- 选择 / 变形 ---------- */
  var sel = { items: [], drag: null };

  function selBBox(){
    if(!sel.items.length) return null;
    return unionBBox(sel.items);
  }

  function handles(){
    var bb = selBBox();
    if(!bb) return null;
    var k = S.view.k;
    var nw = toClient(bb.x, bb.y), se = toClient(bb.x + bb.w, bb.y + bb.h);
    var ne = { x:se.x, y:nw.y }, sw = { x:nw.x, y:se.y };
    return {
      bb: bb,
      nw: nw, ne: ne, se: se, sw: sw,
      rot: { x:(nw.x + se.x) / 2, y:nw.y - 34 },
      del: { x:se.x + 8, y:nw.y - 8 },
      mid: { x:(nw.x + se.x) / 2, y:(nw.y + se.y) / 2 }
    };
  }

  function paintSelection(){
    if(!S.selectMode || !sel.items.length) { if(S.selectMode) paintLasso(); return; }
    var h = handles();
    if(!h) return;
    var r = canvas.getBoundingClientRect();
    ctx.setTransform(DPR, 0, 0, DPR, 0, 0);
    ctx.save();
    ctx.strokeStyle = '#ff4d4d';
    ctx.lineWidth = 2.5;
    ctx.setLineDash([8, 6]);
    ctx.strokeRect(h.nw.x - r.left, h.nw.y - r.top, h.se.x - h.nw.x, h.se.y - h.nw.y);
    ctx.setLineDash([]);
    /* 角柄：手绘感小方块 */
    ['nw','ne','se','sw'].forEach(function(id){
      var p = h[id];
      ctx.save();
      ctx.translate(p.x - r.left, p.y - r.top);
      ctx.rotate((id === 'nw' || id === 'se') ? .1 : -.1);
      ctx.fillStyle = '#fff9c4';
      ctx.strokeStyle = '#2d2d2d';
      ctx.lineWidth = 2.5;
      ctx.beginPath();
      ctx.rect(-11, -11, 22, 22);
      ctx.fill(); ctx.stroke();
      ctx.restore();
    });
    /* 旋转柄 */
    ctx.beginPath();
    ctx.moveTo(h.mid.x - r.left, h.nw.y - r.top);
    ctx.lineTo(h.rot.x - r.left, h.rot.y - r.top);
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(h.rot.x - r.left, h.rot.y - r.top, 14, 0, Math.PI * 2);
    ctx.fillStyle = '#fff';
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = '#2d2d2d';
    ctx.font = '700 15px Kalam, sans-serif';
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.fillText('↻', h.rot.x - r.left, h.rot.y - r.top + 1);
    /* 删除柄 */
    ctx.beginPath();
    ctx.arc(h.del.x - r.left, h.del.y - r.top, 14, 0, Math.PI * 2);
    ctx.fillStyle = '#ff4d4d';
    ctx.fill();
    ctx.fillStyle = '#fff';
    ctx.font = '700 16px Kalam, sans-serif';
    ctx.fillText('×', h.del.x - r.left, h.del.y - r.top + 1);
    ctx.restore();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
  }

  function paintLasso(){
    if(!sel.lasso) return;
    var r = canvas.getBoundingClientRect();
    var a = sel.lasso.a, b = sel.lasso.b;
    ctx.setTransform(DPR, 0, 0, DPR, 0, 0);
    ctx.save();
    ctx.strokeStyle = '#2d5da1';
    ctx.lineWidth = 2.5;
    ctx.setLineDash([7, 6]);
    ctx.fillStyle = 'rgba(45,93,161,.08)';
    var x = Math.min(a.x, b.x) - r.left, y = Math.min(a.y, b.y) - r.top;
    var w = Math.abs(b.x - a.x), hh = Math.abs(b.y - a.y);
    ctx.fillRect(x, y, w, hh);
    ctx.strokeRect(x, y, w, hh);
    ctx.restore();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
  }

  function hitHandle(clientX, clientY){
    if(!sel.items.length) return null;
    var h = handles();
    if(!h) return null;
    function near(p, r){ return Math.abs(clientX - p.x) <= r && Math.abs(clientY - p.y) <= r; }
    if(near(h.del, 20)) return 'del';
    if(Math.hypot(clientX - h.rot.x, clientY - h.rot.y) <= 22) return 'rot';
    if(near(h.nw, 22)) return 'nw';
    if(near(h.ne, 22)) return 'ne';
    if(near(h.se, 22)) return 'se';
    if(near(h.sw, 22)) return 'sw';
    if(clientX >= h.nw.x && clientX <= h.se.x && clientY >= h.nw.y && clientY <= h.se.y) return 'move';
    return null;
  }

  function pointInPoly(pts, x, y){
    var inside = false;
    for(var i = 0, j = pts.length - 1; i < pts.length; j = i++){
      var xi = pts[i].x, yi = pts[i].y, xj = pts[j].x, yj = pts[j].y;
      if(((yi > y) !== (yj > y)) && (x < (xj - xi) * (y - yi) / (yj - yi) + xi)) inside = !inside;
    }
    return inside;
  }
  function hitPoint(el, wx, wy, tol){
    if(el.type === 'text'){
      var hw = textWidthOf(el) / 2 + tol, hh = (el.size || 16) * 0.62 + tol;
      return wx >= el.x - hw && wx <= el.x + hw && wy >= el.y - hh && wy <= el.y + hh;
    }
    var r = (el.thickness || 4) / 2 + tol;
    var paths = el.type === 'vec' ? (el.paths || []) : [el.points || []];
    for(var pi = 0; pi < paths.length; pi++){
      var pts = paths[pi];
      if(!pts.length) continue;
      if(pts.length === 1){
        if(Math.hypot(pts[0].x - wx, pts[0].y - wy) <= r) return true;
        continue;
      }
      var segs = (el.type === 'vec' && el.closed) ? pts.length : pts.length - 1;
      for(var i = 1; i <= segs; i++){
        var a = pts[i - 1], b = pts[i % pts.length];
        var dx = b.x - a.x, dy = b.y - a.y;
        var len2 = dx * dx + dy * dy || 1;
        var t = clamp(((wx - a.x) * dx + (wy - a.y) * dy) / len2, 0, 1);
        var px = a.x + dx * t - wx, py = a.y + dy * t - wy;
        if(Math.hypot(px, py) <= r) return true;
      }
      if(el.type === 'vec' && el.closed && el.fill && pointInPoly(pts, wx, wy)) return true;
    }
    return false;
  }

  function selectDown(clientX, clientY){
    if(!S.selectMode) return false;
    var hh = hitHandle(clientX, clientY);
    if(hh === 'del'){
      var keep = S.els.filter(function(e){ return sel.items.indexOf(e) < 0; });
      if(keep.length !== S.els.length){
        S.els = keep;
        sel.items = [];
        commit();
      }
      return true;
    }
    if(hh){
      var bb = selBBox();
      sel.drag = {
        kind: hh,
        start:{ x:clientX, y:clientY },
        bb: bb,
        originals: sel.items.map(cloneEl),
        center: { x:bb.x + bb.w / 2, y:bb.y + bb.h / 2 }
      };
      return true;
    }
    /* 空白处：开始套索（先取消旧选择） */
    sel.items = [];
    sel.lasso = { a:{ x:clientX, y:clientY }, b:{ x:clientX, y:clientY } };
    sel.drag = { kind:'lasso' };
    render();
    return true;
  }

  function selectMove(clientX, clientY){
    var d = sel.drag;
    if(!d) return;
    if(d.kind === 'lasso'){
      sel.lasso.b = { x:clientX, y:clientY };
      scheduleRender();
      return;
    }
    var bb = d.bb;
    var k = S.view.k;
    if(d.kind === 'move'){
      var dx = (clientX - d.start.x) / k, dy = (clientY - d.start.y) / k;
      var arr = d.originals.map(function(el){ return xformEl(el, [1, 0, 0, 1, dx, dy], 1); });
      replaceSel(arr);
      return;
    }
    if(d.kind === 'rot'){
      var c = toClient(d.center.x, d.center.y);
      var a0 = Math.atan2(d.start.y - c.y, d.start.x - c.x);
      var a1 = Math.atan2(clientY - c.y, clientX - c.x);
      var ang = a1 - a0;
      if(d.originals.length){
        var cosA = Math.cos(ang), sinA = Math.sin(ang);
        var cx = d.center.x, cy = d.center.y;
        /* 绕 center 旋转：x' = cos(x-cx) - sin(y-cy) + cx */
        var m = [cosA, sinA, -sinA, cosA, cx - cosA * cx + sinA * cy, cy - sinA * cx - cosA * cy];
        replaceSel(d.originals.map(function(el){ return xformEl(el, m, 1); }));
      }
      return;
    }
    /* 角点缩放（对角为锚点，等比） */
    var anchorW, cornerW;
    var x0 = bb.x, y0 = bb.y, x1 = bb.x + bb.w, y1 = bb.y + bb.h;
    if(d.kind === 'se'){ anchorW = { x:x0, y:y0 }; cornerW = { x:x1, y:y1 }; }
    else if(d.kind === 'nw'){ anchorW = { x:x1, y:y1 }; cornerW = { x:x0, y:y0 }; }
    else if(d.kind === 'ne'){ anchorW = { x:x0, y:y1 }; cornerW = { x:x1, y:y0 }; }
    else { anchorW = { x:x1, y:y0 }; cornerW = { x:x0, y:y1 }; }
    var anchorC = toClient(anchorW.x, anchorW.y);
    var cornerC = toClient(cornerW.x, cornerW.y);
    var ox = cornerC.x - anchorC.x, oy = cornerC.y - anchorC.y;
    var nx = clientX - anchorC.x, ny = clientY - anchorC.y;
    var denom = ox * ox + oy * oy || 1;
    var s = (nx * ox + ny * oy) / denom;
    s = clamp(s, 0.08, 20);
    var m = [s, 0, 0, s, anchorW.x - s * anchorW.x, anchorW.y - s * anchorW.y];
    replaceSel(d.originals.map(function(el){ return xformEl(el, m, s); }));
  }

  function replaceSel(arr){
    var idx = [];
    S.els.forEach(function(e, i){ if(sel.items.indexOf(e) >= 0) idx.push(i); });
    if(idx.length !== arr.length) return;
    for(var i = 0; i < idx.length; i++) S.els[idx[i]] = arr[i];
    sel.items = arr;
    cacheValid = false;
    scheduleRender();
  }

  function selectUp(){
    var d = sel.drag;
    if(!d) return;
    sel.drag = null;
    if(d.kind === 'lasso'){
      var l = sel.lasso;
      sel.lasso = null;
      if(l){
        var wa = toWorld(l.a.x, l.a.y), wb = toWorld(l.b.x, l.b.y);
        var rx0 = Math.min(wa.x, wb.x), rx1 = Math.max(wa.x, wb.x);
        var ry0 = Math.min(wa.y, wb.y), ry1 = Math.max(wa.y, wb.y);
        var picked = [];
        if(Math.abs(rx1 - rx0) > 3 / S.view.k || Math.abs(ry1 - ry0) > 3 / S.view.k){
          S.els.forEach(function(el){
            var hit = false;
            eachPoint(el, function(p){
              if(p.x >= rx0 && p.x <= rx1 && p.y >= ry0 && p.y <= ry1) hit = true;
            });
            if(hit) picked.push(el);
          });
        } else {
          /* 轻点：选中最上层、指针附近的一条 */
          var wp = toWorld(l.a.x, l.a.y);
          for(var i = S.els.length - 1; i >= 0; i--){
            if(hitPoint(S.els[i], wp.x, wp.y, 6 / S.view.k)){ picked.push(S.els[i]); break; }
          }
        }
        sel.items = picked;
        render();
      }
      return;
    }
    if(d.kind !== 'move' || Math.abs(selAfterDirty(d)) > 0){
      /* 变换完成 → 入历史 */
    }
    commit();
  }
  function selAfterDirty(d){ return 1; /* 只要走过拖拽就记一次历史 */ }

  function setSelectMode(on){
    on = !!on;
    if(S.selectMode === on) return;
    S.selectMode = on;
    sel.items = []; sel.lasso = null; sel.drag = null;
    if(on) strokes.clear();
    render();
  }
  function clearSelection(){ sel.items = []; sel.lasso = null; sel.drag = null; render(); }

  /* 选中全部（用于调试/快捷） */
  function selectAll(){
    if(!S.els.length) return;
    sel.items = S.els.slice();
    render();
  }

  /* ---------- 序列化 ---------- */
  function serialize(){
    var out = [];
    for(var i = 0; i < S.els.length; i++){
      var el = S.els[i];
      if(el.type === 'text'){
        out.push({ t:'x', x:+el.x.toFixed(1), y:+el.y.toFixed(1), s:+(el.size || 16).toFixed(1), c:el.color || '#2d2d2d', k:String(el.text || ''), r:+((el.rot || 0).toFixed(3)) });
        continue;
      }
      if(el.type === 'vec'){
        out.push({
          t:'v',
          c: el.color,
          w: +(+el.thickness).toFixed(2),
          f: el.fill || '',
          o: el.closed ? 1 : 0,
          p: (el.paths || []).map(function(path){
            var arr = [];
            for(var k = 0; k < path.length; k++) arr.push(+path[k].x.toFixed(1), +path[k].y.toFixed(1));
            return arr;
          })
        });
        continue;
      }
      var pts = [];
      for(var j = 0; j < el.points.length; j++){
        var p = el.points[j];
        pts.push(+p.x.toFixed(1), +p.y.toFixed(1), +((p.pressure == null ? .5 : p.pressure).toFixed(2)));
      }
      out.push({
        t: el.type === 'eraser' ? 'e' : 'p',
        c: el.color,
        w: +(+el.thickness).toFixed(2),
        p: pts
      });
    }
    return { els: out, view: S.view };
  }
  function load(data){
    S.els = [];
    var list = (data && data.els) || [];
    for(var i = 0; i < list.length; i++){
      var d = list[i];
      if(!d) continue;
      if(d.t === 'x'){
        if(!d.k) continue;
        S.els.push({ type:'text', x:+d.x || 0, y:+d.y || 0, size:+d.s || 16, color:d.c || '#2d2d2d', text:String(d.k), rot:+d.r || 0 });
        continue;
      }
      if(d.t === 'v'){
        var paths = [];
        (d.p || []).forEach(function(arr){
          var path = [];
          for(var j = 0; j + 1 < arr.length; j += 2) path.push({ x:+arr[j], y:+arr[j + 1] });
          if(path.length) paths.push(path);
        });
        if(!paths.length) continue;
        S.els.push({ type:'vec', color:d.c || '#2d2d2d', thickness:d.w || 4, fill:d.f || null, closed:!!d.o, paths:paths });
        continue;
      }
      if(!d.p || !d.p.length) continue;
      var pts = [];
      for(var j = 0; j + 2 < d.p.length + 0; j += 3){
        pts.push({ x:+d.p[j], y:+d.p[j + 1], pressure:+d.p[j + 2] });
      }
      S.els.push({ type: d.t === 'e' ? 'eraser' : 'pen', color: d.c || '#2d2d2d', thickness: d.w || 4, points: pts });
    }
    if(data && data.view && S.zoomable && !opts.fixedView){
      var vv = { k:clamp(data.view.k || 1, S.minZoom, S.maxZoom), tx:+(data.view.tx || 0), ty:+(data.view.ty || 0) };
      S.view = clampViewToBg(vv);
    }
    hist = { stack: [S.els.slice()], idx: 0 };
    sel.items = [];
    cacheValid = false;
    render();
  }

  /* ---------- 导出：全部笔迹的包围盒（纸面 + 点阵 + 背景配图 + 笔迹） ---------- */
  function exportDataURL(mime){
    var bb = unionBBox(S.els);
    var imgRect = null;
    if(S.bgImage){
      var iw = S.bgImage.naturalWidth || S.bgImage.width || 0;
      var ih = S.bgImage.naturalHeight || S.bgImage.height || 0;
      if(iw && ih){
        imgRect = { x:0, y:0, w:iw, h:ih };
        if(!bb) bb = imgRect;
        else {
          var x0 = Math.min(bb.x, 0), y0 = Math.min(bb.y, 0);
          var x1 = Math.max(bb.x + bb.w, iw), y1 = Math.max(bb.y + bb.h, ih);
          bb = { x:x0, y:y0, w:x1 - x0, h:y1 - y0 };
        }
      }
    }
    if(!bb) return null;
    var pad = 56;
    var w = bb.w + pad * 2, h = bb.h + pad * 2;
    var scale = Math.min(2, 2400 / Math.max(w, h, 1));
    scale = Math.max(0.5, scale);
    var ink = document.createElement('canvas');
    ink.width = Math.max(1, Math.round(w * scale));
    ink.height = Math.max(1, Math.round(h * scale));
    var ic = ink.getContext('2d');
    ic.setTransform(scale, 0, 0, scale, (pad - bb.x) * scale, (pad - bb.y) * scale);
    ic.lineJoin = 'round'; ic.lineCap = 'round';
    for(var i = 0; i < S.els.length; i++){
      var el = S.els[i];
      ic.save();
      ic.globalCompositeOperation = (el.type === 'eraser') ? 'destination-out' : 'source-over';
      paintOne(ic, el);
      ic.restore();
    }
    var out = document.createElement('canvas');
    out.width = ink.width; out.height = ink.height;
    var oc = out.getContext('2d');
    oc.fillStyle = '#fdfbf7';
    oc.fillRect(0, 0, out.width, out.height);
    /* 点阵纸纹 */
    var step = 24 * scale;
    oc.fillStyle = '#e5e0d8';
    for(var y = step / 2; y < out.height; y += step){
      for(var x = step / 2; x < out.width; x += step){
        oc.beginPath();
        oc.arc(x, y, Math.max(1, 1 * scale), 0, Math.PI * 2);
        oc.fill();
      }
    }
    if(S.bgImage && imgRect){
      oc.save();
      oc.setTransform(scale, 0, 0, scale, (pad - bb.x) * scale, (pad - bb.y) * scale);
      oc.drawImage(S.bgImage, 0, 0, imgRect.w, imgRect.h);
      oc.restore();
    }
    oc.drawImage(ink, 0, 0);
    return out.toDataURL(mime || 'image/png');
  }

  /* ---------- 事件兜底：滚轮缩放（鼠标） ---------- */
  canvas.addEventListener('wheel', function(e){
    if(!S.zoomable) return;
    e.preventDefault();
    var f = e.deltaY < 0 ? 1.12 : 1 / 1.12;
    zoomAt(e.clientX, e.clientY, f);
  }, { passive:false });
  canvas.addEventListener('contextmenu', function(e){ e.preventDefault(); });

  /* 橡皮光标元素 */
  cursorEl = document.createElement('div');
  cursorEl.className = 'eraser-cursor';
  host.appendChild(cursorEl);
  function showCursor(clientX, clientY, size){
    var r = canvas.getBoundingClientRect();
    cursorEl.style.display = 'block';
    cursorEl.style.left = (clientX - r.left + S.view.tx * 0) + 'px';
    cursorEl.style.top = (clientY - r.top) + 'px';
    cursorEl.style.width = size + 'px';
    cursorEl.style.height = size + 'px';
  }
  function hideCursor(){ cursorEl.style.display = 'none'; }

  var api = {
    canvas: canvas, host: host, opts: opts,
    resize: resize, render: render,
    toWorld: toWorld, toClient: toClient,
    setView: setView, panBy: panBy, zoomAt: zoomAt, resetView: resetView,
    getView: function(){ return { k:S.view.k, tx:S.view.tx, ty:S.view.ty }; },
    beginStroke: beginStroke, strokeTo: strokeTo, endStroke: endStroke, cancelStroke: cancelStroke,
    showCursor: showCursor, hideCursor: hideCursor,
    undo: undo, redo: redo, clear: clear,
    elements: function(){ return S.els; },
    hasInk: function(){ return S.els.length > 0; },
    setSelectMode: setSelectMode,
    isSelectMode: function(){ return S.selectMode; },
    selectDown: selectDown, selectMove: selectMove, selectUp: selectUp,
    clearSelection: clearSelection, selectAll: selectAll,
    hasSelection: function(){ return sel.items.length > 0; },
    addElements: addElements,
    serialize: serialize, load: load,
    exportDataURL: exportDataURL,
    setBgImage: function(img, fit){
      S.bgImage = img || null;
      if(img && fit !== false){
        var iw = img.naturalWidth || img.width || 1, ih = img.naturalHeight || img.height || 1;
        var k = Math.min((W - 64) / iw, (H - 64) / ih);
        S.view = clampViewToBg({ k:k, tx:(W - iw * k) / 2, ty:(H - ih * k) / 2 });
      }
      cacheValid = false;
      render();
      if(opts.onChange) opts.onChange();
    },
    fitImage: function(){
      if(!S.bgImage) { resetView(); return; }
      var iw = S.bgImage.naturalWidth || S.bgImage.width || 1, ih = S.bgImage.naturalHeight || S.bgImage.height || 1;
      var k = clamp(Math.min((W - 64) / iw, (H - 64) / ih), S.minZoom, S.maxZoom);
      setView({ k:k, tx:(W - iw * k) / 2, ty:(H - ih * k) / 2 });
    },
    isZoomable: function(){ return S.zoomable; },
    destroy: function(){
      if(renderRaf){ cancelAnimationFrame(renderRaf); renderRaf = 0; }
      if(api._gestures && api._gestures.destroy){ try{ api._gestures.destroy(); }catch(e){} }
      if(cursorEl && cursorEl.parentNode) cursorEl.parentNode.removeChild(cursorEl);
    }
  };

  resize();
  return api;
};

/* ---------- 全局画板注册表：gestures.js 通过 canvas.dataset.boardId 找板 ---------- */
JT.boards = {};
JT.registerBoard = function(id, board){
  JT.boards[id] = board;
  if(board && board.canvas) board.canvas.dataset.boardId = id;
};
JT.unregisterBoard = function(id, board){
  if(JT.boards[id] === board || !board) delete JT.boards[id];
};

/* 当前激活区域（轮盘控制谁） */
JT.zone = 'main';
JT.onZoneChange = null;
JT.setZone = function(id){
  if(!id || JT.zone === id) return;
  JT.zone = id;
  if(JT.onZoneChange) JT.onZoneChange(id);
};
JT.activeBoard = function(){ return JT.boards[JT.zone] || JT.boards.main || null; };

})();
