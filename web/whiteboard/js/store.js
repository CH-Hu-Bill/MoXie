/* ============================================================
   存储接口：接入 ListenWrite 服务端（whiteboard_api.php）
   · 按班级隔离，数据存 data/classes/{classId}/whiteboard.json + whiteboard_uploads/
   · 不再提供浏览器本地存储回退（前端始终走 PHP 后端）
   ============================================================ */
(function(){
'use strict';
var JT = window.JT = window.JT || {};
var API = 'whiteboard_api.php';

function apiUrl(action, query){
  var url = API + '?action=' + encodeURIComponent(action)
    + '&class_id=' + encodeURIComponent(window.JT_CLASS_ID || '');
  if(query){
    Object.keys(query).forEach(function(k){
      url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(query[k]);
    });
  }
  return url;
}

function serverCall(action, body, query){
  var opt = {
    method: body == null ? 'GET' : 'POST',
    credentials: 'same-origin',
    headers: {}
  };
  if(body != null){
    opt.headers['Content-Type'] = 'application/json';
    opt.headers['X-CSRF-Token'] = window.JT_CSRF_TOKEN || '';
    opt.body = JSON.stringify(body);
  }
  return fetch(apiUrl(action, query), opt).then(function(res){
    return res.text().then(function(txt){
      var j = null;
      try{ j = JSON.parse(txt); }catch(e){}
      if(!j || typeof j !== 'object'){
        throw new Error('服务异常（HTTP ' + res.status + '），请刷新页面重试');
      }
      if(!res.ok || j.ok === false){
        throw new Error(j.error || ('服务出错（HTTP ' + res.status + '）'));
      }
      return j;
    });
  }, function(err){
    if(err && err.name === 'AbortError') throw err;
    throw new Error('连不上服务：' + (err && err.message || err));
  });
}

/* ---------- 对外 ---------- */
JT.store = {
  list: function(){
    return serverCall('list').then(function(r){ return r.cards || []; });
  },
  get: function(id){
    return serverCall('get', null, { id:id }).then(function(r){ return r.card; });
  },
  save: function(data){
    return serverCall('save', data).then(function(r){ return r.card; });
  },
  remove: function(id){
    return serverCall('delete', { id:id }).then(function(){ return { ok:true }; });
  }
};

/* ---------- 图片处理：读文件 → 缩放 → dataURL ---------- */
JT.img = {
  fileToDataUrl: function(file){
    return new Promise(function(resolve, reject){
      var r = new FileReader();
      r.onload = function(){ resolve(r.result); };
      r.onerror = function(){ reject(new Error('读取图片失败')); };
      r.readAsDataURL(file);
    });
  },
  /* 长边压到 maxSide，JPEG 质量 .88；小图原样返回 dataURL */
  compress: function(dataUrl, maxSide, mime, quality){
    return new Promise(function(resolve, reject){
      var img = new Image();
      img.onload = function(){
        var w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
        var scale = Math.min(1, (maxSide || 2048) / Math.max(w, h));
        if(scale >= 1 && dataUrl.length < 2.2 * 1024 * 1024){ resolve(dataUrl); return; }
        var cw = Math.max(1, Math.round(w * scale)), ch = Math.max(1, Math.round(h * scale));
        var cv = document.createElement('canvas');
        cv.width = cw; cv.height = ch;
        var c = cv.getContext('2d');
        /* 透明 PNG 转 JPEG 先铺白底 */
        c.fillStyle = '#ffffff';
        c.fillRect(0, 0, cw, ch);
        c.imageSmoothingQuality = 'high';
        c.drawImage(img, 0, 0, cw, ch);
        resolve(cv.toDataURL(mime || 'image/jpeg', quality == null ? 0.88 : quality));
      };
      img.onerror = function(){ reject(new Error('图片解码失败')); };
      img.src = dataUrl;
    });
  }
};

})();
