/* ============================================================
   浮窗：板中板（草稿）与配图白板
   · 标题条只用于拖动 + 最小化 / 关闭（最小化成一个可拖动的便签胶囊）
   · 各自一块 createBoard 实例，统一注册进 JT.boards（zoneId）
   · 笔 / 橡皮 / 撤销 / 清空 / 选择全部走轮盘
   · 坐标一律相对宿主（#teach），不会压到顶栏
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

/* ---------- 通用浮窗骨架 ---------- */
function FloatWin(opt){
  var self = this;
  this.id = opt.id;
  this.kind = opt.kind;
  this.seq = opt.seq || 0;
  this.title = opt.title;
  this.icon = opt.icon || 'fa-note-sticky';
  this.collapsed = !!opt.collapsed;
  this._dispose = [];
  this.minW = opt.minW || 260;
  this.minH = opt.minH || 200;
  this.hostEl = opt.host || document.getElementById('teach');
  this.layer = document.createElement('div');
  this.layer.className = 'float-layer';
  this.layer.innerHTML =
    '<div class="float-win" data-kind="' + opt.kind + '">' +
      '<div class="float-head">' +
        '<span class="float-title"><i class="fas ' + this.icon + '"></i>' + JT.escape(opt.title) + (opt.seq ? ' <em>#' + opt.seq + '</em>' : '') + '</span>' +
        (opt.zoomText ? '<span class="float-zoom-txt"></span>' : '') +
        '<button class="float-btn" data-act="min" title="最小化"><i class="fas fa-minus"></i></button>' +
        '<button class="float-btn close" data-act="close" title="关闭"><i class="fas fa-xmark"></i></button>' +
      '</div>' +
      '<div class="float-body"><canvas></canvas>' + (opt.resizable ? '<div class="float-resize" title="拖动改大小"></div>' : '') + '</div>' +
    '</div>' +
    '<div class="float-pill"><i class="fas ' + this.icon + '"></i>' + JT.escape(opt.title) + (opt.seq ? ' <em>#' + opt.seq + '</em>' : '') + '</div>';
  this.hostEl.appendChild(this.layer);
  this.layer.style.zIndex = opt.z || 60;

  this.win = this.layer.querySelector('.float-win');
  this.head = this.layer.querySelector('.float-head');
  this.body = this.layer.querySelector('.float-body');
  this.canvas = this.layer.querySelector('canvas');
  this.pill = this.layer.querySelector('.float-pill');
  this.zoomTxt = this.layer.querySelector('.float-zoom-txt');

  var hr = this.hostRect();
  var vw = hr.w, vh = hr.h;
  var maxW = Math.max(this.minW, vw - 16), maxH = Math.max(this.minH, vh - 16);
  var w = Math.min(Math.max(Number(opt.w) || 560, this.minW), maxW);
  var h = Math.min(Math.max(Number(opt.h) || 400, this.minH), maxH);
  var n = (opt.index || 0);
  var pos = opt.pos;
  if(!pos){
    pos = {
      x: Math.max(16, (vw - w) / 2 - 110 + n * 34),
      y: 26 + n * 30
    };
  }
  this.size = { w:w, h:h };
  this.pos = { x:JT.clamp(pos.x, 8, Math.max(8, vw - w - 8)), y:JT.clamp(pos.y, 8, Math.max(8, vh - h - 8)) };
  if(opt.pillPos && isFinite(opt.pillPos.x) && isFinite(opt.pillPos.y)){
    this.pillPos = {
      x: JT.clamp(opt.pillPos.x, 6, Math.max(6, vw - 120)),
      y: JT.clamp(opt.pillPos.y, 6, Math.max(6, vh - 50))
    };
  } else {
    this.pillPos = { x: vw - 176 - (n * 118), y: vh - 62 };
  }
  this.apply();

  /* 按钮（先绑按钮：避免后面拖动初始化失败把按钮也带走） */
  this.layer.addEventListener('click', function(e){
    var b = e.target.closest('[data-act]');
    if(!b) return;
    e.stopPropagation();
    if(b.dataset.act === 'min') self.minimize();
    if(b.dataset.act === 'close') self.close();
  });

  /* 拖动标题条（坐标相对宿主 #teach，不含顶部 bar） */
  this._dispose.push(JT.dragify(this.head, function(dx, dy){
    var r = self.hostRect();
    self.pos.x = JT.clamp(self.head._sx + dx, 4, Math.max(4, r.w - Math.min(self.size.w, 120)));
    self.pos.y = JT.clamp(self.head._sy + dy, 4, Math.max(4, r.h - 46));
    self.apply();
  }, {
    onStart: function(){ self.head._sx = self.pos.x; self.head._sy = self.pos.y; JT.setZone(self.id); }
  }));

  /* 胶囊拖动 / 展开 */
  this._dispose.push(JT.dragify(this.pill, function(dx, dy){
    var r = self.hostRect();
    self.pillPos.x = JT.clamp(self.pill._sx + dx, 6, Math.max(6, r.w - 120));
    self.pillPos.y = JT.clamp(self.pill._sy + dy, 6, Math.max(6, r.h - 50));
    self.apply();
  }, {
    onStart: function(){ self.pill._sx = self.pillPos.x; self.pill._sy = self.pillPos.y; },
    onEnd: function(moved){ if(!moved) self.restore(); }
  }));

  /* 点击浮窗窗体 → 激活 */
  this.win.addEventListener('pointerdown', function(){ JT.setZone(self.id); });

  /* 右下角拖动改窗口大小（草稿 / 配图都支持） */
  if(opt.resizable){
    var rz = this.win.querySelector('.float-resize');
    if(rz){
      this._dispose.push(JT.dragify(rz, function(dx, dy){
        var hr = self.hostRect();
        self.size.w = JT.clamp(self._rzW + dx, self.minW, Math.max(self.minW, hr.w - self.pos.x - 6));
        self.size.h = JT.clamp(self._rzH + dy, self.minH, Math.max(self.minH, hr.h - self.pos.y - 6));
        self.apply();
      }, {
        onStart: function(){
          self._rzW = self.size.w; self._rzH = self.size.h;
          JT.setZone(self.id);
        }
      }));
    }
  }

  /* 窗口尺寸变化 → 同步画布分辨率（拖动角标时也会实时跟上） */
  this._ro = null;
  if(window.ResizeObserver){
    var roRaf = 0;
    this._ro = new ResizeObserver(function(){
      if(self.collapsed) return;
      if(roRaf) return;
      roRaf = requestAnimationFrame(function(){ roRaf = 0; self.resizeBoard(); });
    });
    this._ro.observe(this.body);
  }

  this.z = opt.z || 60;
  FloatWin.stack.push(this);
  this.rebindZone();
}

FloatWin.prototype.hostRect = function(){
  var r = this.hostEl.getBoundingClientRect();
  return { w: Math.max(200, r.width), h: Math.max(200, r.height) };
};
FloatWin.stack = [];
FloatWin.activeId = null;
FloatWin._zTop = 60;

FloatWin.prototype.apply = function(){
  if(this.collapsed){
    this.win.classList.add('collapsed');
    this.pill.classList.add('show');
    this.pill.style.left = this.pillPos.x + 'px';
    this.pill.style.top = this.pillPos.y + 'px';
    this.layer.style.pointerEvents = 'none';
    this.pill.style.pointerEvents = 'auto';
    this.win.style.pointerEvents = 'none';
  } else {
    this.win.classList.remove('collapsed');
    this.pill.classList.remove('show');
    this.win.style.left = this.pos.x + 'px';
    this.win.style.top = this.pos.y + 'px';
    this.win.style.width = this.size.w + 'px';
    this.win.style.height = this.size.h + 'px';
    this.layer.style.pointerEvents = 'none';
    this.win.style.pointerEvents = 'auto';
  }
};
FloatWin.prototype.rebindZone = function(){
  if(this.board){ this.board.zoneId = this.id; JT.registerBoard(this.id, this.board); }
  var self = this;
  if(this.pill){
    this.pill.addEventListener('pointerdown', function(){ JT.setZone(self.id); });
  }
};
FloatWin.prototype.resizeBoard = function(){
  if(this.board) this.board.resize();
};
FloatWin.prototype.minimize = function(){
  this.collapsed = true;
  this.apply();
  if(JT.zone === this.id) JT.setZone('main');
  if(JT.wheel && JT.wheel.isOpen()) JT.wheel.close();
};
FloatWin.prototype.restore = function(){
  this.collapsed = false;
  this.apply();
  this.raise();
  JT.setZone(this.id);
  this.resizeBoard();
  if(this._pendingFit){
    this._pendingFit = false;
    if(this.board && this.board.fitImage) this.board.fitImage();
  }
};
FloatWin.prototype.raise = function(){
  FloatWin._zTop = Math.min(FloatWin._zTop + 1, 99);
  this.layer.style.zIndex = FloatWin._zTop;
};
FloatWin.prototype.setTitle = function(t){
  this.title = t;
  var el = this.win.querySelector('.float-title');
  if(el) el.innerHTML = '<i class="fas ' + this.icon + '"></i>' + JT.escape(t) + (this.seq ? ' <em>#' + this.seq + '</em>' : '');
  this.pill.innerHTML = '<i class="fas ' + this.icon + '"></i>' + JT.escape(t) + (this.seq ? ' <em>#' + this.seq + '</em>' : '');
};
FloatWin.prototype.close = function(){
  if(this._closed) return;
  this._closed = true;
  if(this.onClose) { try{ this.onClose(); }catch(e){} }
  if(this._dispose){
    this._dispose.forEach(function(d){ try{ d(); }catch(e){} });
    this._dispose = [];
  }
  if(this._ro){ try{ this._ro.disconnect(); }catch(e){} this._ro = null; }
  if(this.board){
    JT.unregisterBoard(this.id, this.board);
    if(this.board.destroy) this.board.destroy();
  }
  if(this.layer.parentNode) this.layer.parentNode.removeChild(this.layer);
  var i = FloatWin.stack.indexOf(this);
  if(i >= 0) FloatWin.stack.splice(i, 1);
  if(JT.zone === this.id) JT.setZone('main');
};

/* ============================================================
   板中板
   ============================================================ */
var bibSeq = 0;
function openDraft(opt){
  opt = opt || {};
  var hasSeq = opt.seq != null && isFinite(+opt.seq) && +opt.seq > 0;
  var n = hasSeq ? Math.max(1, Math.min(9999, Math.floor(+opt.seq))) : (++bibSeq);
  if(hasSeq) bibSeq = Math.max(bibSeq, n);
  var restore = !!opt.restore;
  var defaultW = Math.min(600, window.innerWidth - 60);
  var defaultH = Math.min(420, window.innerHeight - 200);
  var fw = new FloatWin({
    id: 'draft' + n, kind:'draft', seq:n, title:'草稿', icon:'fa-note-sticky',
    host: document.getElementById('teach'),
    w: opt.w != null ? +opt.w : defaultW,
    h: opt.h != null ? +opt.h : defaultH,
    pos: opt.pos || null,
    pillPos: opt.pillPos || null,
    collapsed: !!opt.collapsed,
    index: (FloatWin.stack.length % 4),
    z: 60 + FloatWin.stack.length, resizable:true, minW:240, minH:180
  });
  fw.board = JT.createBoard({
    canvas: fw.canvas, host: fw.body,
    zoomable: true, bg:'transparent',
    onChange: function(){},
    onCommit: function(){ JT.setZone(fw.id); }
  });
  fw.board.setSelectMode(JT.tool === 'select');
  fw.gestures = JT.attachGestures(fw.board, fw.id);
  fw.board.zoneId = fw.id;
  JT.registerBoard(fw.id, fw.board);
  if(opt.board) fw.board.load(opt.board);
  fw.raise();
  fw.board.resize();
  if(!restore) JT.setZone(fw.id);
  return fw;
}

/* ============================================================
   配图白板（题目配图）
   ============================================================ */
var figWin = null;
var figState = null;   /* 配图窗口关闭/离开讲题后仍保留的配图笔迹 */
function openFigure(dataUrl, initialState){
  if(!dataUrl) return null;
  if(figWin){
    var old = figWin;
    figWin = null;
    old.close();
  }
  if(initialState === undefined) initialState = figState;
  figState = (initialState && typeof initialState === 'object' && Array.isArray(initialState.els)) ? initialState : null;
  var fw = new FloatWin({
    id:'figure', kind:'figure', title:'配图', icon:'fa-image',
    host: document.getElementById('teach'),
    w: Math.min(640, window.innerWidth - 60), h: Math.min(460, window.innerHeight - 200),
    index: 0, z: 70, resizable:true, zoomText:true, minW:260, minH:200
  });
  fw.board = JT.createBoard({
    canvas: fw.canvas, host: fw.body,
    zoomable: true, bg:'#ffffff',
    onChange: function(){
      if(fw.zoomTxt && fw.board) fw.zoomTxt.textContent = Math.round(fw.board.getView().k * 100) + '%';
    }
  });
  fw.board.setSelectMode(JT.tool === 'select');
  fw.gestures = JT.attachGestures(fw.board, fw.id);
  fw.board.zoneId = fw.id;
  JT.registerBoard(fw.id, fw.board);
  if(figState && figState.els && figState.els.length){
    /* 只恢复笔迹（世界坐标与配图对齐）；打开 / 展开时再自动适配配图视图 */
    fw.board.load({ els: figState.els });
  }

  fw.onClose = function(){
    if(fw.board){
      try{ figState = fw.board.serialize(); }catch(e){}
    }
    if(figWin === fw) figWin = null;
  };

  var img = new Image();
  img.onload = function(){
    if(!fw.board) return;
    if(fw.collapsed){
      /* 窗口还最小化着：先记下图片，等展开后按真实尺寸适配 */
      fw.board.setBgImage(img, false);
      fw._pendingFit = true;
      return;
    }
    fw.board.setBgImage(img, true);
    fw.board.resize();
    fw.board.fitImage();
    if(fw.zoomTxt) fw.zoomTxt.textContent = Math.round(fw.board.getView().k * 100) + '%';
  };
  img.onerror = function(){
    if(figWin === fw) figWin = null;
    try{ fw.close(); }catch(e){}
    if(JT.toast) JT.toast('配图加载失败', 'fa-image', 'error');
  };
  img.src = dataUrl;

  figWin = fw;
  fw.board.resize();
  JT.setZone('figure');
  return fw;
}

JT.floats = {
  openDraft: openDraft,
  openFigure: openFigure,
  restoreDrafts: function(list){
    if(!Array.isArray(list) || !list.length) return;
    var seen = {};
    list.forEach(function(d){
      if(!d || typeof d !== 'object') return;
      var seq = parseInt(d.seq, 10);
      if(!(seq > 0) || seen[seq]) return;
      seen[seq] = true;
      openDraft({
        seq: seq,
        board: (d.board && typeof d.board === 'object') ? d.board : null,
        w: Number(d.w) || undefined,
        h: Number(d.h) || undefined,
        pos: { x: Number(d.x) || 0, y: Number(d.y) || 0 },
        pillPos: (d.pillX != null && d.pillY != null) ? { x: Number(d.pillX) || 0, y: Number(d.pillY) || 0 } : null,
        collapsed: !!d.collapsed,
        restore: true
      });
    });
  },
  draftStates: function(){
    return FloatWin.stack.filter(function(f){ return f.kind === 'draft'; })
      .sort(function(a, b){ return (a.seq || 0) - (b.seq || 0); })
      .map(function(fw){
        return {
          seq: fw.seq,
          board: fw.board ? fw.board.serialize() : null,
          x: Math.round(fw.pos.x), y: Math.round(fw.pos.y),
          w: Math.round(fw.size.w), h: Math.round(fw.size.h),
          collapsed: !!fw.collapsed,
          pillX: Math.round(fw.pillPos.x), pillY: Math.round(fw.pillPos.y)
        };
      });
  },
  figureState: function(){
    if(figWin && figWin.board){
      try{ return figWin.board.serialize(); }catch(e){}
    }
    return figState;
  },
  closeFigure: function(){ if(figWin){ figWin.close(); figWin = null; } },
  list: function(){ return FloatWin.stack.slice(); },
  active: function(){
    for(var i = 0; i < FloatWin.stack.length; i++) if(FloatWin.stack[i].id === JT.zone) return FloatWin.stack[i];
    return null;
  },
  figureWin: function(){ return figWin; },
  closeAll: function(){
    FloatWin.stack.slice().forEach(function(f){ f.close(); });
    figWin = null; figState = null; bibSeq = 0;
  },
  /* 清掉可能残留的孤儿浮窗 DOM（构造中途失败时留下的） */
  purgeOrphans: function(){
    var host = document.getElementById('teach');
    if(!host) return;
    host.querySelectorAll('.float-layer').forEach(function(n){ n.remove(); });
  }
};

})();
