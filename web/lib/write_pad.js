/**
 * 共享手写板（listenwrite 2.6.0）
 *
 * 作业页与班级史记共用：
 *   - 笔（速度/压感粗细变化）、橡皮、撤回、清空
 *   - 单指书写、双指缩放/拖动漫游
 *   - 班级史记额外启用：多页、直线/矩形/椭圆图形、导出所有页面
 *
 * 兼容旧接口：window.HomeworkPad === WritePad（作业页无需改动行为）
 * 对外接口：
 *   new WritePad(canvas, { onChange, pages, shapes })
 *   .setTool('pen' | 'eraser' | 'line' | 'rect' | 'ellipse')
 *   .undo() / .clear() / .isEmpty() / .resetView() / .resize()
 *   .exportDataUrl(maxEdge) / .exportDataUrls(maxEdge)
 *   .addPage() / .deletePage() / .prevPage() / .nextPage() / .setPage(i)
 *   .pageCount() / .currentPage() / .pageLabels()
 */
(function () {
  'use strict';

  var TOOLS = ['pen', 'eraser', 'line', 'rect', 'ellipse'];

  function WritePad(canvas, opts) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.opts = opts || {};
    this.tool = 'pen';
    this.pages = [{ items: [] }];
    this.pageIndex = 0;
    this.current = null;
    this.view = { scale: 1, x: 0, y: 0 };
    this._pointers = new Map();
    this._gesture = null;
    this._dpr = Math.max(1, Math.min(2, window.devicePixelRatio || 1));
    this._setupCanvas();
    this._bind();
  }

  Object.defineProperty(WritePad.prototype, 'strokes', {
    get: function () { return this.pages[this.pageIndex].items; }
  });

  WritePad.prototype._setupCanvas = function () {
    var rect = this.canvas.getBoundingClientRect();
    var w = Math.max(320, Math.round(rect.width || 640));
    var h = Math.max(200, Math.round(rect.height || 320));
    this.canvas.width = Math.round(w * this._dpr);
    this.canvas.height = Math.round(h * this._dpr);
    this.viewW = w;
    this.viewH = h;
    this.ctx.setTransform(this._dpr, 0, 0, this._dpr, 0, 0);
    this.redraw();
  };

  WritePad.prototype.resize = function () { this._setupCanvas(); };

  WritePad.prototype._toCanvas = function (clientX, clientY) {
    var rect = this.canvas.getBoundingClientRect();
    var v = this.view;
    return {
      x: (clientX - rect.left - v.x) / v.scale,
      y: (clientY - rect.top - v.y) / v.scale
    };
  };

  WritePad.prototype._bind = function () {
    var self = this;
    var c = this.canvas;
    c.style.touchAction = 'none';

    c.addEventListener('pointerdown', function (e) {
      c.setPointerCapture(e.pointerId);
      self._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      if (self._pointers.size === 2) {
        if (self.current) { self.current = null; self.redraw(); }
        self._gesture = self._makeGesture();
        return;
      }
      if (self._pointers.size > 2) return;
      self._startStroke(e);
    });

    c.addEventListener('pointermove', function (e) {
      if (!self._pointers.has(e.pointerId)) return;
      self._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      if (self._gesture) { self._applyGesture(e); return; }
      if (self.current) self._extendStroke(e);
    });

    function endHandler(e) {
      self._pointers.delete(e.pointerId);
      if (self._gesture && self._pointers.size < 2) self._gesture = null;
      if (self.current) self._endStroke();
    }
    c.addEventListener('pointerup', endHandler);
    c.addEventListener('pointercancel', endHandler);
    c.addEventListener('pointerleave', function (e) {
      if (e.pointerType === 'mouse' && self.current) self._endStroke();
    });
  };

  WritePad.prototype._makeGesture = function () {
    var pts = Array.from(this._pointers.values());
    if (pts.length < 2) return null;
    var mid = { x: (pts[0].x + pts[1].x) / 2, y: (pts[0].y + pts[1].y) / 2 };
    var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y) || 1;
    return { startDist: dist, startScale: this.view.scale, startX: this.view.x, startY: this.view.y, startMid: mid };
  };

  WritePad.prototype._applyGesture = function () {
    var pts = Array.from(this._pointers.values());
    if (pts.length < 2 || !this._gesture) return;
    var g = this._gesture;
    var mid = { x: (pts[0].x + pts[1].x) / 2, y: (pts[0].y + pts[1].y) / 2 };
    var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y) || 1;
    var scale = Math.max(0.4, Math.min(6, g.startScale * (dist / g.startDist)));
    var rect = this.canvas.getBoundingClientRect();
    var ax = g.startMid.x - rect.left;
    var ay = g.startMid.y - rect.top;
    this.view.scale = scale;
    this.view.x = (g.startX + (mid.x - g.startMid.x)) + ax * (g.startScale - scale);
    this.view.y = (g.startY + (mid.y - g.startMid.y)) + ay * (g.startScale - scale);
    this.redraw();
  };

  function strokeWidth(base, speed, pressure) {
    var p = (pressure && pressure > 0 && pressure < 1) ? pressure : 0.6;
    var slow = Math.max(0, 1 - Math.min(1, speed / 1.1));
    return base * (0.55 + slow * 0.55 + p * 0.35);
  }

  WritePad.prototype._isShapeTool = function (tool) {
    return tool === 'line' || tool === 'rect' || tool === 'ellipse';
  };

  WritePad.prototype._startStroke = function (e) {
    var pt = this._toCanvas(e.clientX, e.clientY);
    if (this._isShapeTool(this.tool)) {
      if (this.opts.shapes === false) return;
      this.current = {
        tool: this.tool, color: '#111111', base: 3,
        x1: pt.x, y1: pt.y, x2: pt.x, y2: pt.y
      };
      return;
    }
    if (this.tool === 'eraser' && this.opts.noEraser) return;
    this.current = {
      tool: this.tool, color: '#111111',
      base: this.tool === 'eraser' ? 22 : 3.2,
      points: [{ x: pt.x, y: pt.y, p: e.pressure, t: performance.now(), w: 0 }]
    };
  };

  WritePad.prototype._extendStroke = function (e) {
    var cur = this.current;
    if (!cur) return;
    var pt = this._toCanvas(e.clientX, e.clientY);
    if (this._isShapeTool(cur.tool)) {
      cur.x2 = pt.x; cur.y2 = pt.y;
      this.redraw();
      return;
    }
    var last = cur.points[cur.points.length - 1];
    var dt = Math.max(1, performance.now() - last.t);
    var dist = Math.hypot(pt.x - last.x, pt.y - last.y);
    var speed = dist / (dt / 16.67);
    if (dist < 0.7) return;
    cur.points.push({
      x: pt.x, y: pt.y, p: e.pressure, t: performance.now(),
      w: strokeWidth(cur.base, speed, e.pressure)
    });
    this.redraw();
  };

  WritePad.prototype._endStroke = function () {
    if (!this.current) return;
    var cur = this.current;
    if (this._isShapeTool(cur.tool)) {
      if (Math.hypot(cur.x2 - cur.x1, cur.y2 - cur.y1) < 2) {
        this.current = null;
        this.redraw();
        return;
      }
    } else if (cur.points.length === 1) {
      cur.points[0].w = cur.base * 0.9;
    }
    this.strokes.push(cur);
    this.current = null;
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
  };

  WritePad.prototype.redraw = function () {
    var ctx = this.ctx;
    ctx.save();
    ctx.setTransform(this._dpr, 0, 0, this._dpr, 0, 0);
    ctx.clearRect(0, 0, this.viewW, this.viewH);
    ctx.translate(this.view.x, this.view.y);
    ctx.scale(this.view.scale, this.view.scale);
    var items = this.strokes;
    var all = this.current ? items.concat([this.current]) : items;
    for (var i = 0; i < all.length; i++) this._drawItem(ctx, all[i]);
    ctx.restore();
  };

  WritePad.prototype._drawItem = function (ctx, s) {
    if (this._isShapeTool(s.tool)) {
      ctx.save();
      ctx.strokeStyle = s.color;
      ctx.lineWidth = s.base || 3;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
      ctx.beginPath();
      if (s.tool === 'line') {
        ctx.moveTo(s.x1, s.y1); ctx.lineTo(s.x2, s.y2);
      } else if (s.tool === 'rect') {
        ctx.rect(Math.min(s.x1, s.x2), Math.min(s.y1, s.y2), Math.abs(s.x2 - s.x1), Math.abs(s.y2 - s.y1));
      } else if (s.tool === 'ellipse') {
        ctx.ellipse((s.x1 + s.x2) / 2, (s.y1 + s.y2) / 2, Math.abs(s.x2 - s.x1) / 2, Math.abs(s.y2 - s.y1) / 2, 0, 0, Math.PI * 2);
      }
      ctx.stroke();
      ctx.restore();
      return;
    }
    this._drawStroke(ctx, s);
  };

  WritePad.prototype._drawStroke = function (ctx, s) {
    var pts = s.points;
    if (!pts.length) return;
    ctx.save();
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';
    if (s.tool === 'eraser') {
      ctx.globalCompositeOperation = 'destination-out';
      ctx.strokeStyle = 'rgba(0,0,0,1)';
    } else {
      ctx.globalCompositeOperation = 'source-over';
      ctx.strokeStyle = s.color;
    }
    if (pts.length === 1) {
      ctx.beginPath();
      ctx.arc(pts[0].x, pts[0].y, (pts[0].w || s.base) / 2, 0, Math.PI * 2);
      ctx.fillStyle = s.tool === 'eraser' ? 'rgba(0,0,0,1)' : s.color;
      ctx.fill();
      ctx.restore();
      return;
    }
    for (var i = 1; i < pts.length; i++) {
      var p0 = pts[i - 1], p1 = pts[i];
      var mx = (p0.x + p1.x) / 2, my = (p0.y + p1.y) / 2;
      ctx.beginPath();
      ctx.lineWidth = Math.max(0.4, ((p0.w || s.base) + (p1.w || s.base)) / 2);
      ctx.moveTo(i === 1 ? p0.x : (pts[i - 2].x + p0.x) / 2, i === 1 ? p0.y : (pts[i - 2].y + p0.y) / 2);
      ctx.quadraticCurveTo(p0.x, p0.y, mx, my);
      ctx.stroke();
    }
    ctx.restore();
  };

  WritePad.prototype.setTool = function (tool) {
    if (TOOLS.indexOf(tool) < 0) return;
    if (this._isShapeTool(tool) && this.opts.shapes === false) return;
    this.tool = tool;
  };

  WritePad.prototype.undo = function () {
    if (!this.strokes.length) return false;
    this.strokes.pop();
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
    return true;
  };

  WritePad.prototype.clear = function () {
    this.pages[this.pageIndex].items = [];
    this.current = null;
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
  };

  WritePad.prototype.isEmpty = function () {
    return this.pages.every(function (p) { return p.items.length === 0; });
  };

  WritePad.prototype.resetView = function () {
    this.view = { scale: 1, x: 0, y: 0 };
    this.redraw();
  };

  // ---------- 多页（班级史记） ----------
  WritePad.prototype.pageCount = function () { return this.pages.length; };
  WritePad.prototype.currentPage = function () { return this.pageIndex; };
  WritePad.prototype.setPage = function (i) {
    if (i < 0 || i >= this.pages.length) return false;
    this.pageIndex = i;
    this.current = null;
    this.resetView();
    if (this.opts.onChange) this.opts.onChange(this);
    return true;
  };
  WritePad.prototype.addPage = function () {
    this.pages.push({ items: [] });
    this.pageIndex = this.pages.length - 1;
    this.current = null;
    this.resetView();
    if (this.opts.onChange) this.opts.onChange(this);
    return this.pageIndex;
  };
  WritePad.prototype.deletePage = function () {
    if (this.pages.length <= 1) {
      this.setPage(0);
      this.clear();
      return 0;
    }
    this.pages.splice(this.pageIndex, 1);
    if (this.pageIndex >= this.pages.length) this.pageIndex = this.pages.length - 1;
    this.resetView();
    if (this.opts.onChange) this.opts.onChange(this);
    return this.pageIndex;
  };
  WritePad.prototype.prevPage = function () { return this.setPage(this.pageIndex - 1); };
  WritePad.prototype.nextPage = function () { return this.setPage(this.pageIndex + 1); };

  WritePad.prototype._exportPageCanvas = function (pageIndex, maxEdge) {
    var page = this.pages[pageIndex];
    var limit = maxEdge || 1400;
    var srcW = this.viewW, srcH = this.viewH;
    var ratio = Math.min(1, limit / Math.max(srcW, srcH));
    var outW = Math.max(1, Math.round(srcW * ratio));
    var outH = Math.max(1, Math.round(srcH * ratio));
    var off = document.createElement('canvas');
    off.width = outW; off.height = outH;
    var octx = off.getContext('2d');
    octx.fillStyle = '#ffffff';
    octx.fillRect(0, 0, outW, outH);
    octx.setTransform(ratio, 0, 0, ratio, 0, 0);
    for (var i = 0; i < page.items.length; i++) this._drawItem(octx, page.items[i]);
    return off;
  };

  WritePad.prototype.exportDataUrl = function (maxEdge) {
    try { return this._exportPageCanvas(this.pageIndex, maxEdge).toDataURL('image/png'); }
    catch (e) { return ''; }
  };

  /** 导出所有非空页面（多页按顺序），供史记一次性插入 */
  WritePad.prototype.exportDataUrls = function (maxEdge) {
    var out = [];
    for (var i = 0; i < this.pages.length; i++) {
      if (!this.pages[i].items.length) continue;
      try {
        var url = this._exportPageCanvas(i, maxEdge).toDataURL('image/png');
        if (url) out.push(url);
      } catch (e) {}
    }
    return out;
  };

  window.WritePad = WritePad;
  window.HomeworkPad = WritePad;
})();
