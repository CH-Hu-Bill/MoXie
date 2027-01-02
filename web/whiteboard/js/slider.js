/* 纸感滑块（题目字号 + 函数参数共用同一造型）：
   黑粗线 + 实心短投影 + 8 格分段轨道 + 白色三线握柄
   · fontSlider：0..1 → 字号 14..34（拖动连续，方向键按 1/8 步进）
   · paramSlider：min..max 任意范围（参数滑块 min -5 / max 5 / step 0.1，拖动按 step 对齐） */
(function(){
'use strict';
var JT = window.JT = window.JT || {};
var W = 168, H = 44, TRACK_W = 124, TRACK_H = 18, TRACK_R = 6, SLOTS = 8;

function rr(c, x, y, w, h, r){
  c.beginPath();
  if(c.roundRect) c.roundRect(x, y, w, h, r);
  else c.rect(x, y, w, h);
}

function draw(canvas, value, pop){
  var d = Math.min(2.5, window.devicePixelRatio || 1);
  if(canvas.width !== Math.round(W * d) || canvas.height !== Math.round(H * d)){
    canvas.width = Math.round(W * d); canvas.height = Math.round(H * d);
  }
  var c = canvas.getContext('2d');
  c.setTransform(d, 0, 0, d, 0, 0);
  c.clearRect(0, 0, W, H);
  var v = JT.clamp(value, 0, 1);
  var x0 = -TRACK_W / 2, y0 = -TRACK_H / 2;
  c.save();
  c.translate(W / 2, H / 2);

  rr(c, x0 + 3, y0 + 3, TRACK_W, TRACK_H, TRACK_R);
  c.fillStyle = '#2d2d2d'; c.fill();

  rr(c, x0, y0, TRACK_W, TRACK_H, TRACK_R);
  c.fillStyle = '#ffffff'; c.fill();

  var hx = (v - 0.5) * (TRACK_W - 28);
  var fillW = Math.max(0, hx + TRACK_W / 2 - 6);
  c.save();
  rr(c, x0 + 2, y0 + 2, TRACK_W - 4, TRACK_H - 4, TRACK_R - 2);
  c.clip();
  c.fillStyle = (v >= 0.999 && pop > 0.02) ? '#ff4d4d' : '#f2c94c';
  c.fillRect(x0, y0, fillW + 2, TRACK_H);
  c.strokeStyle = '#2d2d2d'; c.lineWidth = 1.8;
  for(var i = 1; i < SLOTS; i++){
    var gx = x0 + i / SLOTS * TRACK_W;
    c.beginPath(); c.moveTo(gx, y0); c.lineTo(gx, y0 + TRACK_H); c.stroke();
  }
  c.restore();

  rr(c, x0, y0, TRACK_W, TRACK_H, TRACK_R);
  c.lineWidth = 2.6; c.strokeStyle = '#2d2d2d'; c.stroke();

  var hw = 18, hh = 30;
  var sc = 1 + (pop || 0) * 0.10;
  c.save();
  c.translate(hx, 0);
  c.rotate((pop || 0) * 0.05);
  c.scale(1 / sc, sc);
  rr(c, -hw / 2 + 3, -hh / 2 + 3, hw, hh, 5);
  c.fillStyle = '#2d2d2d'; c.fill();
  rr(c, -hw / 2, -hh / 2, hw, hh, 5);
  c.fillStyle = '#ffffff'; c.fill();
  c.lineWidth = 2.4; c.strokeStyle = '#2d2d2d'; c.stroke();
  c.lineWidth = 2; c.lineCap = 'round';
  for(var k = -1; k <= 1; k++){
    c.beginPath(); c.moveTo(k * 4.5, -7); c.lineTo(k * 4.5, 7); c.stroke();
  }
  c.restore();
  c.restore();
}

/* 通用挂载：min..max（step 用于方向键；snap=true 时拖动也按 step 对齐） */
function mountRange(canvas, opt){
  opt = opt || {};
  var min = isFinite(opt.min) ? +opt.min : 0;
  var max = isFinite(opt.max) ? +opt.max : 1;
  var step = opt.step > 0 ? +opt.step : 0;
  var snap = !!opt.snap;
  var range = TRACK_W - 28;
  var pop = 0, raf = 0, drag = null;

  function quantize(v){
    v = Math.min(max, Math.max(min, v));
    if(step > 0) v = Math.round((v - min) / step) * step + min;
    v = Math.min(max, Math.max(min, v));
    return Math.round(v * 1e6) / 1e6;
  }
  function norm(){ return max === min ? 0 : JT.clamp((raw - min) / (max - min), 0, 1); }
  var raw = quantize(opt.value == null ? (min + max) / 2 : +opt.value);

  function paint(){
    draw(canvas, norm(), pop);
    canvas.setAttribute('aria-valuenow', String(raw));
    if(opt.format) canvas.setAttribute('aria-valuetext', opt.format(raw));
  }
  function animate(){
    raf = 0;
    pop *= 0.86;
    if(pop < 0.02) pop = 0;
    paint();
    if(pop > 0) raf = requestAnimationFrame(animate);
  }
  function kick(v){ pop = Math.max(pop, v); if(!raf) raf = requestAnimationFrame(animate); }

  function posToRaw(clientX){
    var r = canvas.getBoundingClientRect();
    var x = (clientX - r.left) / Math.max(1, r.width) * W - W / 2;
    var v = JT.clamp((x / range) + 0.5, 0, 1);
    var val = min + v * (max - min);
    return snap ? quantize(val) : Math.round(val * 1e6) / 1e6;
  }
  function setVal(val, notify){
    val = clampToRange(val);
    if(val === raw){ paint(); return; }
    raw = val;
    paint();
    if(notify && opt.onInput) opt.onInput(raw);
  }
  function clampToRange(val){
    return snap ? quantize(val) : Math.round(Math.min(max, Math.max(min, val)) * 1e6) / 1e6;
  }

  canvas.addEventListener('pointerdown', function(e){
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    e.preventDefault();
    try{ canvas.setPointerCapture(e.pointerId); }catch(err){}
    drag = e.pointerId;
    var v = posToRaw(e.clientX);
    raw = v;
    kick(0.8);
    paint();
    if(opt.onInput) opt.onInput(raw);
  });
  canvas.addEventListener('pointermove', function(e){
    if(drag !== e.pointerId) return;
    var v = posToRaw(e.clientX);
    if(v !== raw){
      raw = v;
      kick(0.45);
      paint();
      if(opt.onInput) opt.onInput(raw);
    }
  });
  function up(e){
    if(drag !== e.pointerId) return;
    drag = null;
    if(opt.onChange) opt.onChange(raw);
  }
  canvas.addEventListener('pointerup', up);
  canvas.addEventListener('pointercancel', up);
  canvas.addEventListener('keydown', function(e){
    var dir = e.key === 'ArrowRight' || e.key === 'ArrowUp' ? 1 : (e.key === 'ArrowLeft' || e.key === 'ArrowDown' ? -1 : 0);
    if(!dir) return;
    e.preventDefault();
    var d = step > 0 ? step : (max - min) / SLOTS;
    setVal(raw + dir * d, true);
    kick(0.7);
    if(opt.onChange) opt.onChange(raw);
  });

  canvas.tabIndex = 0;
  canvas.setAttribute('role', 'slider');
  if(opt.label) canvas.setAttribute('aria-label', opt.label);
  canvas.setAttribute('aria-valuemin', String(min));
  canvas.setAttribute('aria-valuemax', String(max));
  paint();

  return {
    get value(){ return raw; },
    set value(v){ raw = clampToRange(v); paint(); },
    redraw: paint
  };
}

/* 题目字号滑块（兼容旧接口） */
function mount(canvas, opt){
  opt = opt || {};
  var s = mountRange(canvas, {
    min: 0, max: 1, step: 1 / SLOTS, snap: false,
    value: opt.value == null ? 0.25 : opt.value,
    label: '题目字号',
    format: function(v){ return Math.round(14 + v * 20) + ' 号字'; },
    onInput: opt.onInput,
    onChange: opt.onChange
  });
  canvas.setAttribute('aria-valuemin', '14');
  canvas.setAttribute('aria-valuemax', '34');
  return {
    get value(){ return s.value; },
    set value(v){ s.value = v; },
    setFromSize: function(px){ s.value = JT.clamp((px - 14) / 20, 0, 1); }
  };
}

/* 参数滑块（函数画板用，与题目字号滑块同一造型） */
function mountParam(canvas, opt){
  opt = opt || {};
  return mountRange(canvas, {
    min: opt.min == null ? -5 : opt.min,
    max: opt.max == null ? 5 : opt.max,
    step: opt.step == null ? 0.1 : opt.step,
    snap: true,
    value: opt.value,
    label: opt.label || '参数',
    format: opt.format || function(v){ return (+v).toFixed(1); },
    onInput: opt.onInput,
    onChange: opt.onChange
  });
}

JT.fontSlider = { mount: mount, draw: draw };
JT.paramSlider = { mount: mountParam, draw: draw };
JT.INTERNAL = JT.INTERNAL || {};
JT.INTERNAL.sizeToValue = function(px){ return JT.clamp((px - 14) / 20, 0, 1); };
JT.INTERNAL.valueToSize = function(v){ return Math.round(14 + JT.clamp(v, 0, 1) * 20); };

})();
