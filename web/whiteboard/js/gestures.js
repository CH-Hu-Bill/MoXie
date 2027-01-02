/* ============================================================
   统一手势路由（所有区域共用）
   · 单指 / 笔：书写（选择工具时改为套索）；题目区同样是书写（批注）
   · 双指：固定 —— 画布捏合缩放 + 拖动平移；题目区为上下滚动文字
   · 3 / 4 / 5 指：由用户在「设置 → 快捷手势」里指定快捷操作（最多 5 指）
       可指派：召唤轮盘 / 临时橡皮 / 撤销 / 重做 / 清空当前区域 / 复位视图 /
               新建草稿 / 配图开关 / 不做任何事
   · 鼠标：单键画；滚轮缩放；空格/中键拖动平移
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

function createTouchRouter(board){
  var canvas = board.canvas;
  var t = {
    pointers: new Map(),   /* pid -> {x,y,sx,sy,t0,type,pressure} */
    mode: 'idle',          /* idle | draw | pinch | pending | eraser | lock */
    drawPid: null,
    pinch: null,
    pending: null,         /* setTimeout id */
    eraseN: 4,
    lastErase: null
  };

  function gcfg(){
    if(JT.gcfg) return JT.gcfg.get();
    return { hands:{ '3':'wheel', '4':'eraser', '5':'none' }, spread:0.5, longPress:true, longPressMs:800 };
  }
  function isTouchCanvas(e){ return e.currentTarget === canvas; }

  function touchList(){
    var arr = [];
    t.pointers.forEach(function(p, id){
      if(p.type !== 'mouse' && p.type !== 'pen') arr.push({ id:id, x:p.x, y:p.y, t0:p.t0 });
    });
    return arr;
  }
  function centroid(list){
    var cx = 0, cy = 0;
    for(var i = 0; i < list.length; i++){ cx += list[i].x; cy += list[i].y; }
    return { x:cx / list.length, y:cy / list.length };
  }
  function maxPair(list){
    var m = 0;
    for(var i = 0; i < list.length; i++){
      for(var j = i + 1; j < list.length; j++){
        var d = Math.hypot(list[i].x - list[j].x, list[i].y - list[j].y);
        if(d > m) m = d;
      }
    }
    return m;
  }

  /* ---------- 单指书写 ---------- */
  function startDraw(clientX, clientY, pressure){
    var tool = JT.tool;
    var b = JT.activeBoard();
    if(board.isSelectMode() || (tool === 'select' && board === b)){
      t.mode = 'draw';
      board.selectDown(clientX, clientY);
      return;
    }
    t.mode = 'draw';
    var kind = (JT.pen.tool === 'eraser' || tool === 'eraser') ? 'eraser' : 'pen';
    board.beginStroke(kind, { clientX:clientX, clientY:clientY, pressure:pressure });
    if(kind === 'eraser') board.showCursor(clientX, clientY, JT.pen.eraser);
  }
  function moveDraw(clientX, clientY, pressure){
    if(board.isSelectMode() || JT.tool === 'select'){ board.selectMove(clientX, clientY); return; }
    board.strokeTo({ clientX:clientX, clientY:clientY, pressure:pressure });
    if(JT.pen.tool === 'eraser' || JT.tool === 'eraser'){
      board.showCursor(clientX, clientY, JT.pen.eraser);
    }
  }
  function endDraw(clientX, clientY){
    board.hideCursor();
    if(board.isSelectMode() || JT.tool === 'select'){ board.selectUp(); return; }
    board.endStroke(clientX != null ? { clientX:clientX, clientY:clientY } : null);
  }

  /* ---------- 双指：缩放 / 平移 / 滚动（固定） ---------- */
  function startPinch(){
    var list = touchList().slice(0, 2);
    if(list.length < 2){ t.pinch = null; return; }
    t.mode = 'pinch';
    var cx = (list[0].x + list[1].x) / 2, cy = (list[0].y + list[1].y) / 2;
    var d = Math.hypot(list[1].x - list[0].x, list[1].y - list[0].y) || 1;
    if(board.isZoomable()){
      var r = canvas.getBoundingClientRect();
      var sx = cx - r.left, sy = cy - r.top;
      var v = board.getView();
      t.pinch = { d0:d, k0:v.k, wx:(sx - v.tx) / v.k, wy:(sy - v.ty) / v.k };
    } else {
      t.pinch = { d0:d, cy0:cy, scroll0:board.opts.scrollHost ? board.opts.scrollHost.scrollTop : 0, isScroll:true };
    }
  }
  function movePinch(){
    var list = touchList().slice(0, 2);
    if(list.length < 2 || !t.pinch) return;
    var cx = (list[0].x + list[1].x) / 2, cy = (list[0].y + list[1].y) / 2;
    var d = Math.hypot(list[1].x - list[0].x, list[1].y - list[0].y) || 1;
    if(t.pinch.isScroll){
      var host = board.opts.scrollHost;
      if(host) host.scrollTop = t.pinch.scroll0 - (cy - t.pinch.cy0);
      return;
    }
    var r = canvas.getBoundingClientRect();
    var sx = cx - r.left, sy = cy - r.top;
    var k = JT.clamp(t.pinch.k0 * (d / t.pinch.d0), 0.25, 8);
    board.setView({ k:k, tx:sx - t.pinch.wx * k, ty:sy - t.pinch.wy * k });
  }

  /* ---------- 多指自定义快捷操作（3~5 指） ---------- */
  function cancelPending(){
    if(t.pending){ clearTimeout(t.pending); t.pending = null; }
  }
  function scheduleMulti(n){
    cancelPending();
    if(t.mode === 'draw' || t.mode === 'pinch'){ t.pinch = null; }
    t.mode = 'pending';
    t.pending = setTimeout(function(){
      t.pending = null;
      if(t.mode === 'pending') fireMulti(n);
    }, 130);
  }
  function runAction(act, mid){
    if(act === 'wheel'){
      if(JT.wheel && JT.wheel.openAt) JT.wheel.openAt(mid.x, mid.y, false);
      return;
    }
    if(act === 'undo' || act === 'redo' || act === 'fit' || act === 'draft' || act === 'figure'){
      if(JT.actions && JT.actions.run) JT.actions.run(act);
      return;
    }
    if(act === 'clear'){
      if(!board.hasInk()){
        if(JT.toast) JT.toast('当前区域没有墨迹', 'fa-lightbulb');
        return;
      }
      board.clear();
      if(JT.toast) JT.toast('已清空当前区域（可撤销）', 'fa-eraser');
      return;
    }
  }
  function fireMulti(n){
    var list = touchList();
    if(list.length < n) return;
    list = list.slice(0, n);
    var cfg = gcfg();
    var act = (cfg.hands && cfg.hands[String(n)]) || 'none';
    if(act === 'none'){ t.mode = 'lock'; return; }
    var spread = maxPair(list);
    var limit = Math.min(window.innerWidth, window.innerHeight) * (cfg.spread || 0.5);
    var tMin = Infinity, tMax = -Infinity;
    for(var i = 0; i < list.length; i++){ tMin = Math.min(tMin, list[i].t0); tMax = Math.max(tMax, list[i].t0); }
    if(spread > limit || (tMax - tMin) > 420){ t.mode = 'lock'; return; }
    var mid = centroid(list);
    if(act === 'eraser'){
      t.mode = 'eraser';
      t.eraseN = n;
      t.lastErase = mid;
      board.beginStroke('eraser', { clientX:mid.x, clientY:mid.y, pressure:0.5 });
      board.showCursor(mid.x, mid.y, JT.pen.eraser);
      return;
    }
    t.mode = 'lock';
    runAction(act, mid);
  }
  function moveEraser(){
    var list = touchList();
    if(list.length < 1) return;
    var mid = centroid(list);
    t.lastErase = mid;
    board.strokeTo({ clientX:mid.x, clientY:mid.y, pressure:0.5 });
    board.showCursor(mid.x, mid.y, JT.pen.eraser);
  }

  /* ---------- 清理 ---------- */
  function abortTransient(){
    cancelPending();
    if(t.mode === 'draw' && !board.isSelectMode() && JT.tool !== 'select'){
      board.cancelStroke();
      board.hideCursor();
    }
    t.drawPid = null;
    t.pinch = null;
    t.mode = 'idle';
  }

  /* ---------- pointerdown ---------- */
  canvas.addEventListener('pointerdown', function(e){
    if(!isTouchCanvas(e)) return;
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    if(e.pointerType === 'mouse' && JT.spaceDown){
      e.preventDefault();
      t.mode = 'mousemove-pan';
      t.panMouse = { x:e.clientX, y:e.clientY, tx:board.getView().tx, ty:board.getView().ty };
      return;
    }
    e.preventDefault();
    JT.setZone(board.zoneId || 'main');

    /* 多指触发后锁住，直到全部抬起 */
    if(t.mode === 'lock') return;

    var pid = e.pointerId != null ? e.pointerId : ('p' + Math.random());
    t.pointers.set(pid, { x:e.clientX, y:e.clientY, sx:e.clientX, sy:e.clientY, t0:performance.now(), type:e.pointerType, pressure:e.pressure });

    if(e.pointerType === 'pen'){
      if(t.pointers.size === 1){
        startDraw(e.clientX, e.clientY, e.pressure);
        t.drawPid = pid;
      }
      return;
    }
    if(e.pointerType === 'mouse'){
      if(JT.tool === 'select' || board.isSelectMode()){
        t.mode = 'draw';
        t.drawPid = pid;
        board.selectDown(e.clientX, e.clientY);
        return;
      }
      startDraw(e.clientX, e.clientY, e.pressure);
      t.drawPid = pid;
      return;
    }

    /* ---- touch ---- */
    var n = t.pointers.size;
    if(n === 1){
      t.mode = 'draw';
      t.drawPid = pid;
      startDraw(e.clientX, e.clientY, e.pressure);
      return;
    }
    if(n === 2){
      if(t.mode === 'draw') abortTransient();
      cancelPending();
      startPinch();
      return;
    }
    if(n >= 3){
      if(t.mode === 'eraser') return;   /* 正在临时擦除，多余手指不打断 */
      if(n > 5){ cancelPending(); t.mode = 'lock'; return; }   /* 上限 5 指 */
      scheduleMulti(n);
      return;
    }
  }, { passive:false });

  function onWinMove(e){
    if(!t.pointers.has(e.pointerId) && !t.panMouse) return;
    if(t.panMouse){
      var v = board.getView();
      board.setView({ k:v.k, tx:t.panMouse.tx + (e.clientX - t.panMouse.x), ty:t.panMouse.ty + (e.clientY - t.panMouse.y) });
      return;
    }
    var p = t.pointers.get(e.pointerId);
    if(!p) return;
    p.x = e.clientX; p.y = e.clientY; p.pressure = e.pressure;
    if(t.mode === 'lock' || t.mode === 'pending') return;
    if(t.mode === 'draw' && e.pointerId === t.drawPid){ moveDraw(e.clientX, e.clientY, e.pressure); return; }
    if(t.mode === 'pinch'){ movePinch(); return; }
    if(t.mode === 'eraser'){ moveEraser(); return; }
  }
  function onWinUp(e){
    if(t.panMouse){ t.panMouse = null; return; }
    if(!t.pointers.has(e.pointerId)) return;
    var pid = e.pointerId;
    t.pointers.delete(pid);

    if(t.mode === 'draw' && pid === t.drawPid){
      endDraw(e.clientX, e.clientY);
      t.mode = 'idle';
      t.drawPid = null;
      return;
    }
    if(t.mode === 'pending'){
      cancelPending();
      var left = touchList().length;
      if(left >= 3) scheduleMulti(left);
      else if(left === 2) startPinch();
      else { t.mode = 'idle'; t.pinch = null; }
      return;
    }
    if(t.mode === 'pinch'){
      if(touchList().length < 2){ t.pinch = null; t.mode = 'idle'; }
      else startPinch();
      return;
    }
    if(t.mode === 'eraser'){
      board.endStroke({ clientX:e.clientX, clientY:e.clientY });
      board.hideCursor();
      if(t.pointers.size === 0) t.mode = 'idle';
      else t.mode = 'lock';
      return;
    }
    if(t.mode === 'lock' && t.pointers.size === 0){
      t.mode = 'idle';
      t.pinch = null;
    }
  }
  function onWinCancel(e){
    if(!t.pointers.has(e.pointerId)) return;
    t.pointers.delete(e.pointerId);
    if(t.mode === 'draw' && e.pointerId === t.drawPid){
      board.hideCursor();
      board.cancelStroke();
      t.mode = 'idle';
      t.drawPid = null;
    } else if(t.mode === 'eraser'){
      board.endStroke(null);
      board.hideCursor();
      t.mode = t.pointers.size ? 'lock' : 'idle';
    } else if(t.pointers.size === 0){
      cancelPending();
      t.mode = 'idle'; t.pinch = null;
    }
  }

  function onBlur(){
    t.pointers.clear(); t.panMouse = null;
    cancelPending();
    board.hideCursor();
    if(t.mode === 'draw') board.cancelStroke();
    if(t.mode === 'eraser') board.endStroke(null);
    t.mode = 'idle'; t.pinch = null; t.drawPid = null;
  }
  window.addEventListener('pointermove', onWinMove, { passive:false });
  window.addEventListener('pointerup', onWinUp, true);
  window.addEventListener('pointercancel', onWinCancel, true);
  window.addEventListener('blur', onBlur);

  /* 浮窗销毁时摘掉全局监听，避免反复开关草稿/配图越积越多（性能） */
  function destroy(){
    cancelPending();
    window.removeEventListener('pointermove', onWinMove);
    window.removeEventListener('pointerup', onWinUp, true);
    window.removeEventListener('pointercancel', onWinCancel, true);
    window.removeEventListener('blur', onBlur);
    t.pointers.clear();
    t.mode = 'idle';
  }

  return { abort: abortTransient, destroy: destroy };
}

JT.attachGestures = function(board, zoneId){
  if(board._gestures) return board._gestures;
  board.zoneId = zoneId;
  board._gestures = createTouchRouter(board);
  return board._gestures;
};

/* 全局键盘状态 */
JT.spaceDown = false;
window.addEventListener('keydown', function(e){ if(e.code === 'Space') JT.spaceDown = true; });
window.addEventListener('keyup', function(e){ if(e.code === 'Space') JT.spaceDown = false; });

})();
