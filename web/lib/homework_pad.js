/**
 * 作业手写板（listenwrite 2.2）
 *
 * 设计目标：只做「作业板书」这一件事，功能严格限定为需求里的四项：
 *   1) 笔（带速度模拟的粗细变化，触屏/鼠标都能写）
 *   2) 橡皮（擦除已有笔迹，不擦背景）
 *   3) 撤回（逐步回退）
 *   4) 单指书写、双指缩放/拖动漫游
 *
 * 为什么不用 lib/handwrite（快捷白板 8.2.5）：
 *   那份实现有 25 万字符、含分页/图形/板中板/菜单等大量作业场景用不到的模块，
 *   且被班级史记共用。这里自建轻量实现，避免改坏史记，也更容易控制交互。
 *
 * 对外接口（挂到 window.HomeworkPad）：
 *   new HomeworkPad(canvas, { onChange })
 *   .setTool('pen' | 'eraser')
 *   .undo()
 *   .clear()
 *   .isEmpty()
 *   .exportDataUrl(maxEdge)  → PNG dataURL（白底，适合送视觉模型识别）
 *   .resetView()             → 复位缩放/位移
 */
(function () {
  'use strict';

  var TOOL_PEN = 'pen';
  var TOOL_ERASER = 'eraser';

  function HomeworkPad(canvas, opts) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.opts = opts || {};
    this.tool = TOOL_PEN;
    this.strokes = [];      // 已完成笔迹：[{tool, color, size, points:[{x,y,p}]}]
    this.current = null;    // 正在画的笔迹
    this.view = { scale: 1, x: 0, y: 0 };
    this._pointers = new Map();
    this._gesture = null;
    this._dpr = Math.max(1, Math.min(2, window.devicePixelRatio || 1));
    this._setupCanvas();
    this._bind();
  }

  /** 画布按容器尺寸 × DPR 初始化，CSS 尺寸由布局决定 */
  HomeworkPad.prototype._setupCanvas = function () {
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

  /** 容器尺寸变化时重设画布（保留已画内容，按新尺寸重绘） */
  HomeworkPad.prototype.resize = function () {
    this._setupCanvas();
  };

  /** 屏幕坐标 → 画布坐标（反解 view 变换） */
  HomeworkPad.prototype._toCanvas = function (clientX, clientY) {
    var rect = this.canvas.getBoundingClientRect();
    var v = this.view;
    return {
      x: (clientX - rect.left - v.x) / v.scale,
      y: (clientY - rect.top - v.y) / v.scale
    };
  };

  HomeworkPad.prototype._bind = function () {
    var self = this;
    var c = this.canvas;
    c.style.touchAction = 'none'; // 关键：阻止浏览器接管手势，否则双指会变成页面缩放

    c.addEventListener('pointerdown', function (e) {
      c.setPointerCapture(e.pointerId);
      self._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      if (self._pointers.size === 2) {
        // 第二根手指落下：放弃当前笔画，转为平移缩放
        if (self.current) {
          self.current = null;
          self.redraw();
        }
        self._gesture = self._makeGesture();
        return;
      }
      if (self._pointers.size > 2) return;
      self._startStroke(e);
    });

    c.addEventListener('pointermove', function (e) {
      if (!self._pointers.has(e.pointerId)) return;
      self._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });

      if (self._gesture) {
        self._applyGesture(e);
        return;
      }
      if (self.current) self._extendStroke(e);
    });

    function endHandler(e) {
      self._pointers.delete(e.pointerId);
      if (self._gesture && self._pointers.size < 2) {
        self._gesture = null;
      }
      if (self.current) self._endStroke();
    }
    c.addEventListener('pointerup', endHandler);
    c.addEventListener('pointercancel', endHandler);
    c.addEventListener('pointerleave', function (e) {
      // 鼠标移出画布：结束当前笔画（触屏不受影响，因为有 pointer capture）
      if (e.pointerType === 'mouse' && self.current) self._endStroke();
    });
  };

  /** 双指手势初始状态：记录两指中点为锚点 */
  HomeworkPad.prototype._makeGesture = function () {
    var pts = Array.from(this._pointers.values());
    if (pts.length < 2) return null;
    var mid = { x: (pts[0].x + pts[1].x) / 2, y: (pts[0].y + pts[1].y) / 2 };
    var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y) || 1;
    return {
      startDist: dist,
      startScale: this.view.scale,
      startX: this.view.x,
      startY: this.view.y,
      startMid: mid
    };
  };

  /** 双指：距离比例决定缩放，两指中点位移决定平移 */
  HomeworkPad.prototype._applyGesture = function () {
    var pts = Array.from(this._pointers.values());
    if (pts.length < 2 || !this._gesture) return;
    var g = this._gesture;
    var mid = { x: (pts[0].x + pts[1].x) / 2, y: (pts[0].y + pts[1].y) / 2 };
    var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y) || 1;
    var scale = Math.max(0.4, Math.min(6, g.startScale * (dist / g.startDist)));
    // 以起始中点为缩放中心，同时跟随中点平移
    var rect = this.canvas.getBoundingClientRect();
    var ax = g.startMid.x - rect.left;
    var ay = g.startMid.y - rect.top;
    this.view.scale = scale;
    this.view.x = (g.startX + (mid.x - g.startMid.x)) - ax * (scale - 1) * 0;
    this.view.y = (g.startY + (mid.y - g.startMid.y));
    // 缩放围绕起始中点：补偿 (1-scale) 的偏移
    this.view.x += ax * (g.startScale - scale);
    this.view.y += ay * (g.startScale - scale);
    this.redraw();
  };

  /** 笔画粗细：按移动速度与压感综合，快则细、慢则粗（接近真实板书） */
  function strokeWidth(base, speed, pressure) {
    var p = (pressure && pressure > 0 && pressure < 1) ? pressure : 0.6;
    var slow = Math.max(0, 1 - Math.min(1, speed / 1.1));
    return base * (0.55 + slow * 0.55 + p * 0.35);
  }

  HomeworkPad.prototype._startStroke = function (e) {
    var pt = this._toCanvas(e.clientX, e.clientY);
    this.current = {
      tool: this.tool,
      color: '#111111',
      base: this.tool === TOOL_ERASER ? 22 : 3.2,
      points: [{ x: pt.x, y: pt.y, p: e.pressure, t: performance.now(), w: 0 }]
    };
  };

  HomeworkPad.prototype._extendStroke = function (e) {
    var cur = this.current;
    if (!cur) return;
    var pt = this._toCanvas(e.clientX, e.clientY);
    var last = cur.points[cur.points.length - 1];
    var dt = Math.max(1, performance.now() - last.t);
    var dist = Math.hypot(pt.x - last.x, pt.y - last.y);
    var speed = dist / (dt / 16.67); // 每帧像素数，近似速度
    if (dist < 0.7) return; // 抖动过滤
    cur.points.push({
      x: pt.x, y: pt.y, p: e.pressure, t: performance.now(),
      w: strokeWidth(cur.base, speed, e.pressure)
    });
    this.redraw();
  };

  HomeworkPad.prototype._endStroke = function () {
    if (!this.current) return;
    // 单点也要留一个点，避免「点一下没痕迹」
    if (this.current.points.length === 1) {
      var p = this.current.points[0];
      p.w = this.current.base * 0.9;
    }
    this.strokes.push(this.current);
    this.current = null;
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
  };

  /** 全量重绘（笔迹数量不大，重绘比增量维护更可靠） */
  HomeworkPad.prototype.redraw = function () {
    var ctx = this.ctx;
    ctx.save();
    ctx.setTransform(this._dpr, 0, 0, this._dpr, 0, 0);
    ctx.clearRect(0, 0, this.viewW, this.viewH);
    // 视图变换（双指缩放/平移）
    ctx.translate(this.view.x, this.view.y);
    ctx.scale(this.view.scale, this.view.scale);
    var all = this.current ? this.strokes.concat([this.current]) : this.strokes;
    for (var i = 0; i < all.length; i++) this._drawStroke(ctx, all[i]);
    ctx.restore();
  };

  HomeworkPad.prototype._drawStroke = function (ctx, s) {
    var pts = s.points;
    if (!pts.length) return;
    ctx.save();
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';
    if (s.tool === TOOL_ERASER) {
      ctx.globalCompositeOperation = 'destination-out';
      ctx.strokeStyle = 'rgba(0,0,0,1)';
    } else {
      ctx.globalCompositeOperation = 'source-over';
      ctx.strokeStyle = s.color;
    }
    if (pts.length === 1) {
      ctx.beginPath();
      ctx.arc(pts[0].x, pts[0].y, (pts[0].w || s.base) / 2, 0, Math.PI * 2);
      ctx.fillStyle = s.tool === TOOL_ERASER ? 'rgba(0,0,0,1)' : s.color;
      ctx.fill();
      ctx.restore();
      return;
    }
    // 用二次贝塞尔把折线画顺滑，逐段设置线宽实现粗细变化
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

  HomeworkPad.prototype.setTool = function (tool) {
    if (tool === TOOL_PEN || tool === TOOL_ERASER) this.tool = tool;
  };

  HomeworkPad.prototype.undo = function () {
    if (!this.strokes.length) return false;
    this.strokes.pop();
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
    return true;
  };

  HomeworkPad.prototype.clear = function () {
    this.strokes = [];
    this.current = null;
    this.redraw();
    if (this.opts.onChange) this.opts.onChange(this);
  };

  HomeworkPad.prototype.isEmpty = function () {
    return this.strokes.length === 0;
  };

  HomeworkPad.prototype.resetView = function () {
    this.view = { scale: 1, x: 0, y: 0 };
    this.redraw();
  };

  /**
   * 导出 PNG（白底）。
   * 送 AI 识别时限制最长边，控制请求体大小；识别清晰度足够。
   */
  HomeworkPad.prototype.exportDataUrl = function (maxEdge) {
    var limit = maxEdge || 1400;
    var srcW = this.viewW, srcH = this.viewH;
    // 只导出「有内容的区域」太大不好裁剪，这里整幅导出，按比例缩到 limit
    var ratio = Math.min(1, limit / Math.max(srcW, srcH));
    var outW = Math.max(1, Math.round(srcW * ratio));
    var outH = Math.max(1, Math.round(srcH * ratio));
    var off = document.createElement('canvas');
    off.width = outW;
    off.height = outH;
    var octx = off.getContext('2d');
    octx.fillStyle = '#ffffff';
    octx.fillRect(0, 0, outW, outH);
    octx.setTransform(ratio, 0, 0, ratio, 0, 0);
    // 导出时忽略当前双指缩放（按 1:1 画布内容导出，避免用户缩放过导致内容跑出画面）
    for (var i = 0; i < this.strokes.length; i++) this._drawStroke(octx, this.strokes[i]);
    try {
      return off.toDataURL('image/png');
    } catch (e) {
      return '';
    }
  };

  window.HomeworkPad = HomeworkPad;
})();
