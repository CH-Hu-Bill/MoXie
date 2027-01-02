/* ============================================================
   AI 识题客户端（通过 ListenWrite 服务端调用本班 AI）
   · 前端不保存、不接触 Base URL / API Key / Model
   · 保留识题前的 10% 网格刻度、返回 JSON 解析、bbox 归一化与裁剪
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

/* ---------- 图片预处理：等比缩放 + 网格刻度 ---------- */
function loadImage(src){
  return new Promise(function(resolve, reject){
    var img = new Image();
    img.onload = function(){ resolve(img); };
    img.onerror = function(){ reject(new Error('图片读取失败')); };
    img.src = src;
  });
}

function withGrid(img, maxSide){
  maxSide = maxSide || 1500;
  var w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
  var scale = Math.min(1, maxSide / Math.max(w, h));
  var cw = Math.max(1, Math.round(w * scale)), ch = Math.max(1, Math.round(h * scale));
  var cv = document.createElement('canvas');
  cv.width = cw; cv.height = ch;
  var c = cv.getContext('2d');
  c.fillStyle = '#fff';
  c.fillRect(0, 0, cw, ch);
  c.drawImage(img, 0, 0, cw, ch);

  /* 网格本身不遮挡题目：线很细、字带底片 */
  var font = Math.max(10, Math.round(Math.min(cw, ch) / 46));
  c.strokeStyle = 'rgba(255,60,60,.38)';
  c.lineWidth = Math.max(1, Math.round(Math.min(cw, ch) / 900));
  c.font = '600 ' + font + 'px -apple-system,"PingFang SC",sans-serif';
  c.textBaseline = 'top';
  for(var i = 1; i < 10; i++){
    var x = Math.round(cw * i / 10) + .5;
    var y = Math.round(ch * i / 10) + .5;
    c.beginPath(); c.moveTo(x, 0); c.lineTo(x, ch); c.stroke();
    c.beginPath(); c.moveTo(0, y); c.lineTo(cw, y); c.stroke();
    label(c, (i / 10).toFixed(1), x + 3, 3, font);
    label(c, (i / 10).toFixed(1), 3, y + 2, font);
  }
  c.strokeStyle = 'rgba(255,60,60,.55)';
  c.lineWidth = 2;
  c.strokeRect(1, 1, cw - 2, ch - 2);

  function label(ctx, text, x, y, fs){
    var pad = Math.round(fs * .22);
    var tw = ctx.measureText(text).width;
    ctx.fillStyle = 'rgba(255,255,255,.82)';
    ctx.fillRect(x - pad, y - pad, tw + pad * 2, fs + pad * 2);
    ctx.fillStyle = 'rgba(200,40,40,.95)';
    ctx.fillText(text, x, y);
  }

  return { dataUrl: cv.toDataURL('image/jpeg', .9), w:cw, h:ch, scale:scale };
}

/* ---------- 解析模型返回的 JSON（容错：代码块、前后废话、裸换行） ---------- */
function parseJSON(text){
  if(!text) return null;
  var s = String(text).trim();
  s = s.replace(/^```(?:json)?\s*/i, '').replace(/```\s*$/i, '').trim();
  var start = s.indexOf('{'), end = s.lastIndexOf('}');
  if(start < 0 || end <= start) return null;
  var body = s.slice(start, end + 1);
  try{ return JSON.parse(body); }catch(e){}
  /* 模型常把 LaTeX 反斜杠或换行写坏，做一次温和修复再试 */
  var fixed = body
    .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')
    .replace(/\r/g, '')
    .replace(/\n(?=(?:[^"]*"[^"]*")*[^"]*$)/g, '\\n');
  try{ return JSON.parse(fixed); }catch(e){}
  try{ return JSON.parse(body.replace(/\\(?!["\\/bfnrtu])/g, '\\\\')); }catch(e){}
  return null;
}

/* ---------- bbox 归一化：接受 0-1 / 0-1000 / [x1,y1,x2,y2] ---------- */
function normBBox(raw, dims){
  if(!raw) return null;
  var b = raw;
  if(Array.isArray(b) && b.length >= 4){
    b = { x:b[0], y:b[1], w:b[2] - b[0], h:b[3] - b[1] };
  }
  if(typeof b !== 'object') return null;
  var x = num(b.x != null ? b.x : b.left);
  var y = num(b.y != null ? b.y : b.top);
  var w = num(b.w != null ? b.w : b.width);
  var h = num(b.h != null ? b.h : b.height);
  if(x == null || y == null || w == null || h == null) return null;
  if(w < 0){ x += w; w = -w; }
  if(h < 0){ y += h; h = -h; }

  var maxV = Math.max(Math.abs(x), Math.abs(y), Math.abs(w), Math.abs(h));
  var scale = 1;
  if(maxV > 1.5){
    if(maxV <= 100) scale = 100;                          /* 百分数坐标 */
    else if(maxV <= 1000) scale = 1000;                    /* 千分坐标（Qwen-VL 约定） */
    else if(dims && dims.w) scale = 0;                     /* 像素坐标 */
    else scale = 1000;
  }
  if(scale === 0){
    x /= dims.w; w /= dims.w; y /= dims.h; h /= dims.h;
  } else if(scale !== 1){
    x /= scale; w /= scale; y /= scale; h /= scale;
  }
  /* 轻微越界拉回来 */
  x = Math.max(0, Math.min(1, x));
  y = Math.max(0, Math.min(1, y));
  w = Math.max(0, Math.min(1 - x, w));
  h = Math.max(0, Math.min(1 - y, h));
  if(w < 0.02 || h < 0.02) return null;
  if(w * h < 0.003 || w * h > 0.96) return null;
  return { x:x, y:y, w:w, h:h };

  function num(v){
    var n = parseFloat(v);
    return isFinite(n) ? n : null;
  }
}

/* ---------- 裁剪配图 ---------- */
function crop(img, box, pad){
  pad = pad == null ? 0.015 : pad;
  var nw = img.naturalWidth || img.width, nh = img.naturalHeight || img.height;
  var x = Math.max(0, box.x - pad), y = Math.max(0, box.y - pad);
  var w = Math.min(1 - x, box.w + pad * 2), h = Math.min(1 - y, box.h + pad * 2);
  var sx = Math.round(x * nw), sy = Math.round(y * nh);
  var sw = Math.max(8, Math.round(w * nw)), sh = Math.max(8, Math.round(h * nh));
  sw = Math.min(sw, nw - sx); sh = Math.min(sh, nh - sy);

  /* 输出最多 1600px，且不小于原图裁切尺寸的 1 倍，保证讲课时放大不糊 */
  var out = Math.min(1600, Math.max(sw, Math.round(sw * 1.5)));
  var k = out / sw;
  var cv = document.createElement('canvas');
  cv.width = Math.round(sw * k);
  cv.height = Math.round(sh * k);
  var c = cv.getContext('2d');
  c.imageSmoothingQuality = 'high';
  c.fillStyle = '#fff';
  c.fillRect(0, 0, cv.width, cv.height);
  c.drawImage(img, sx, sy, sw, sh, 0, 0, cv.width, cv.height);
  return { dataUrl: cv.toDataURL('image/png'), w:cv.width, h:cv.height, box:{ x:x, y:y, w:w, h:h } };
}

/* ---------- 请求服务端识题 ---------- */
function serverRecognize(imageDataUrl, signal){
  var ctrl = new AbortController();
  var timedOut = false;
  var timer = setTimeout(function(){ timedOut = true; ctrl.abort(); }, 130000);
  var onAbort = function(){ try{ ctrl.abort(); }catch(e){} };
  if(signal){
    if(signal.aborted) onAbort();
    else signal.addEventListener('abort', onAbort, { once:true });
  }
  var url = 'whiteboard_api.php?action=ai_recognize&class_id=' + encodeURIComponent(window.JT_CLASS_ID || '');
  return fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-Token': window.JT_CSRF_TOKEN || ''
    },
    body: JSON.stringify({ image: imageDataUrl }),
    signal: ctrl.signal
  }).then(function(res){
    return res.text().then(function(txt){
      var j = null;
      try{ j = JSON.parse(txt); }catch(e){}
      if(!j || typeof j !== 'object'){
        throw new Error('识题服务异常（HTTP ' + res.status + '），请稍后重试');
      }
      if(!res.ok || j.ok === false){
        throw new Error(j.error || ('识题失败（HTTP ' + res.status + '）'));
      }
      return j;
    });
  }).catch(function(err){
    if(err && err.name === 'AbortError'){
      if(timedOut) throw new Error('识题超时，请重试或直接手写题目');
      var ab = new Error('已取消识别');
      ab.name = 'AbortError';
      throw ab;
    }
    throw err;
  }).then(function(r){
    clearTimeout(timer);
    if(signal) signal.removeEventListener('abort', onAbort);
    return r;
  }, function(err){
    clearTimeout(timer);
    if(signal) signal.removeEventListener('abort', onAbort);
    throw err;
  });
}

/* ---------- 识题主流程 ---------- */
function recognize(dataUrl, opt){
  opt = opt || {};
  return loadImage(dataUrl).then(function(img){
    var prepped = withGrid(img, 1500);
    return serverRecognize(prepped.dataUrl, opt.signal).then(function(r){
      var obj = parseJSON(r.content);
      if(!obj){
        throw new Error('模型没有返回可解析的 JSON。可以重试一次，或直接用「手动输入题目」。');
      }
      var text = String(obj.text || '').trim();
      /* 有些模型把换行写成字面量 \\n（双重转义），这里还原成真换行；
         负向断言避免误伤 \\nabla / \\neq / \\nu 这类 LaTeX 命令 */
      text = text.replace(/\\n(?![A-Za-z])/g, '\n').replace(/\\r/g, '');
      if(!text) throw new Error('模型没有识别出题目文字，请换一张更清晰、更正对题目的照片。');
      var fig = obj.figure || {};
      var present = fig.present !== false && !!fig.bbox;
      var box = present ? normBBox(fig.bbox, { w:img.naturalWidth, h:img.naturalHeight }) : null;
      var cut = box ? crop(img, box) : null;
      return {
        title: String(obj.title || '').trim(),
        text: text,
        figure: {
          present: !!box,
          box: box,
          caption: String(fig.caption || '').trim(),
          dataUrl: cut ? cut.dataUrl : '',
          w: cut ? cut.w : 0,
          h: cut ? cut.h : 0
        },
        image: img,
        raw: obj
      };
    });
  });
}

JT.ai = {
  recognize: recognize,
  loadImage: loadImage,
  withGrid: withGrid,
  crop: crop,
  normBBox: normBBox,
  parseJSON: parseJSON
};

})();
