/* ============================================================
   首页图集（瀑布流）+ 添加弹窗（上传 → 识别 → 确认）
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};
var $ = function(id){ return document.getElementById(id); };

var cards = [];
var el = {};
var lastColCount = 0;
var highlightId = String(window.JT_HIGHLIGHT || '');
var highlightedCard = null;
var locTimers = [];
var locToken = 0;
var scrollIgnoreUntil = 0;
var highlightDismissBound = false;
var addState = {
  dataUrl:'', img:null, result:null,
  aborter:null, busy:false, cropDrag:null, step:'setup'
};

function cacheDom(){
  el.scene = $('scene-gallery');
  el.grid = $('gal-grid');
  el.scroll = $('gal-scroll');
  el.count = $('gal-count');
  el.fab = $('gal-add');
  el.addModal = $('add-modal');
}

/* ============================================================
   图集
   ============================================================ */
function fmtTime(ts){
  if(!ts) return '';
  var d = new Date(ts * 1000);
  var p = function(n){ return n < 10 ? '0' + n : n; };
  return (d.getMonth() + 1) + '月' + d.getDate() + '日 ' + p(d.getHours()) + ':' + p(d.getMinutes());
}

function loadGallery(){
  JT.store.list().then(function(list){
    cards = list;
    renderGallery();
  }).catch(function(err){
    el.grid.innerHTML = '';
    var div = document.createElement('div');
    div.className = 'gal-error';
    div.innerHTML = '<i class="fas fa-plug-circle-xmark"></i> 读取题目列表失败：' + JT.escape(err.message) +
      '<br><button class="gb-btn sm" id="gal-retry"><i class="fas fa-rotate-right"></i>重试</button>';
    el.grid.appendChild(div);
    var r = $('gal-retry');
    if(r) r.onclick = loadGallery;
  });
}

function galleryColCount(){
  if(!el.scroll) return 1;
  var w = Math.min(1600, Math.max(0, el.scroll.clientWidth - 52)); /* 左右 padding 26px */
  if(w <= 600) return 1;
  var minCard = 240, gap = 22;
  return Math.max(1, Math.floor((w + gap) / (minCard + gap)));
}

function buildCard(c, i){
  var rot = ((i % 5) - 2) * 0.7;     /* -1.4° ~ 1.4° 的随机歪斜 */
  var card = document.createElement('div');
  card.className = 'gal-card' + (i % 4 === 3 ? ' sticky' : '');
  card.style.setProperty('--rot', rot.toFixed(2) + 'deg');
  card.dataset.id = c.id;
  var imgHtml = c.image
    ? '<img src="' + JT.escape(c.image) + '" alt="" loading="lazy">'
    : '<div class="gal-thumb-empty"><i class="fas fa-feather-pointed"></i><span>手写题</span></div>';
  var hasInk = c.hasInk != null ? !!c.hasInk : !!(c.board && c.board.els && c.board.els.length);
  var hasAnno = c.hasAnno != null ? !!c.hasAnno : !!(c.anno && c.anno.els && c.anno.els.length);
  var hasFigureInk = c.hasFigureInk != null ? !!c.hasFigureInk : !!(c.figureBoard && c.figureBoard.els && c.figureBoard.els.length);
  var hasDrafts = c.hasDrafts != null ? !!c.hasDrafts : !!(c.drafts && c.drafts.some && c.drafts.some(function(d){ return d && d.board && d.board.els && d.board.els.length; }));
  var thumbStyle = '';
  if(c.image && Number(c.imageW) > 0 && Number(c.imageH) > 0){
    thumbStyle = ' style="aspect-ratio:' + Math.round(Number(c.imageW)) + ' / ' + Math.round(Number(c.imageH)) + ';"';
  }
  card.innerHTML =
    (i % 3 === 1 ? '<div class="tack"></div>' : '<div class="tape"></div>') +
    '<button class="gal-del" type="button" title="删除这道题"><i class="fas fa-trash"></i></button>' +
    '<div class="gal-thumb"' + thumbStyle + '>' + imgHtml +
      (c.figure ? '<span class="gal-fig-flag">有配图</span>' : '') +
    '</div>' +
    '<div class="gal-card-info">' +
      '<div class="gal-card-title">' + JT.escape(c.title || '未命名题目') + '</div>' +
      '<div class="gal-card-first">' + JT.escape(c.firstLine || c.text || '') + '</div>' +
    '</div>' +
    '<div class="gal-card-foot">' +
      '<span>' + fmtTime(c.updatedAt) + '</span>' +
      (hasInk || hasAnno || hasFigureInk || hasDrafts
        ? '<span class="gal-badge"><i class="fas fa-pen-nib"></i>有板书</span>'
        : '<span class="gal-badge none">空白</span>') +
    '</div>';
  card.addEventListener('click', function(e){
    if(e.target.closest('.gal-del')) return;
    clearHighlight();
    openCard(c.id);
  });
  card.querySelector('.gal-del').onclick = function(e){
    e.stopPropagation();
    askDelete(c);
  };
  return card;
}

function clearLocTimers(){
  while(locTimers.length){ clearTimeout(locTimers.pop()); }
}
function onHighlightUserAction(e){
  var t = e && e.target;
  /* 关闭超级霸屏不算对白板进行操作，避免搜索跳转后一点“进入”高亮就没了 */
  if(t && t.closest && t.closest('#fsOverlay, .fs-overlay')) return;
  clearHighlight();
}
function onHighlightScroll(){
  if(Date.now() < scrollIgnoreUntil) return;
  clearHighlight();
}
function bindHighlightDismiss(){
  if(highlightDismissBound) return;
  highlightDismissBound = true;
  ['pointerdown','touchstart','wheel','keydown'].forEach(function(ev){
    document.addEventListener(ev, onHighlightUserAction, true);
  });
  if(el.scroll) el.scroll.addEventListener('scroll', onHighlightScroll, { passive:true });
}
function unbindHighlightDismiss(){
  if(!highlightDismissBound) return;
  highlightDismissBound = false;
  ['pointerdown','touchstart','wheel','keydown'].forEach(function(ev){
    document.removeEventListener(ev, onHighlightUserAction, true);
  });
  if(el.scroll) el.scroll.removeEventListener('scroll', onHighlightScroll);
}
function clearHighlight(){
  locToken++;
  clearLocTimers();
  unbindHighlightDismiss();
  if(highlightedCard){ highlightedCard.classList.remove('search-highlight'); highlightedCard = null; }
  highlightId = '';
}

function locateHighlight(){
  if(!highlightId) return;
  var target = null;
  var nodes = el.grid.querySelectorAll('.gal-card');
  for(var i = 0; i < nodes.length; i++){
    if(nodes[i].dataset.id === highlightId){ target = nodes[i]; break; }
  }
  if(!target) return;
  clearLocTimers();
  unbindHighlightDismiss();
  if(highlightedCard && highlightedCard !== target) highlightedCard.classList.remove('search-highlight');
  highlightedCard = target;
  target.classList.add('search-highlight');
  bindHighlightDismiss();
  var token = ++locToken;
  var tries = 0;
  function alive(){ return token === locToken && highlightedCard === target && target.isConnected; }
  function doLocate(){
    if(!alive()) return;
    scrollIgnoreUntil = Date.now() + 900;
    try{ target.scrollIntoView({ block:'center', behavior: tries === 0 ? 'smooth' : 'auto' }); }catch(e){}
    tries++;
  }
  function schedule(fn, ms){
    if(token !== locToken) return;
    locTimers.push(setTimeout(function(){
      if(token !== locToken) return;
      fn();
    }, ms));
  }
  var imgs = target.querySelectorAll('img');
  var pending = 0;
  for(var j = 0; j < imgs.length; j++){
    if(imgs[j].complete) continue;
    pending++;
    var done = function(){ if(--pending <= 0 && token === locToken) schedule(doLocate, 60); };
    imgs[j].addEventListener('load', done, { once:true });
    imgs[j].addEventListener('error', done, { once:true });
  }
  if(!pending) schedule(doLocate, 80);
  schedule(doLocate, 900);
}

function renderGallery(){
  el.grid.innerHTML = '';
  el.count.textContent = cards.length ? ('共 ' + cards.length + ' 道题') : '';
  if(!cards.length){
    el.grid.innerHTML =
      '<div class="gal-empty">' +
        '<div class="tape"></div>' +
        '<h2>还没有题目</h2>' +
        '<p>点右下角的红色加号，拍一张题、识别一下，<br>以后每道讲过的题都会像照片一样贴在这里。</p>' +
        '<div class="gal-empty-arrow"><i class="fas fa-arrow-down"></i> 右下角</div>' +
      '</div>';
    lastColCount = 0;
    return;
  }
  var colCount = galleryColCount();
  lastColCount = colCount;
  var cols = [];
  for(var ci = 0; ci < colCount; ci++){
    var col = document.createElement('div');
    col.className = 'gal-col';
    el.grid.appendChild(col);
    cols.push(col);
  }
  cards.forEach(function(c, i){
    cols[i % colCount].appendChild(buildCard(c, i));
  });
  locateHighlight();
}

function openCard(id){
  JT.store.get(id).then(function(card){
    if(!card){ JT.toast('这道题不存在了', 'fa-exclamation-triangle', 'error'); loadGallery(); return; }
    JT.teach.enter(card);
  }).catch(function(err){
    JT.toast('打开失败：' + err.message, 'fa-exclamation-triangle', 'error');
  });
}

function askDelete(c){
  JT.confirm({
    title:'撕掉这张卡片？',
    text:'「' + (c.title || JT.question.plain(c.firstLine || c.text, 18) || '未命名题目') + '」和它的板书都会一起删除，删了就找不回来了。',
    okLabel:'删除', cancelLabel:'再想想', danger:true
  }).then(function(ok){
    if(!ok) return;
    JT.store.remove(c.id).then(function(){
      JT.toast('已删除', 'fa-trash');
      loadGallery();
    }).catch(function(err){
      JT.toast('删除失败：' + err.message, 'fa-exclamation-triangle', 'error');
    });
  });
}

/* ============================================================
   添加弹窗：上传 → 识别 → 确认
   ============================================================ */
function addHtml(){
  return '<div class="add-card">' +
    '<div class="add-head">' +
      '<h2 id="add-title">添加一道题</h2>' +
      '<span class="add-step-dot" id="add-step-dot">① 传图 / 识别</span>' +
      '<button class="gb-btn sm" id="add-close" title="关闭"><i class="fas fa-xmark"></i></button>' +
    '</div>' +
    '<div class="add-body" id="add-body"></div>' +
    '<div class="prep-busy hidden" id="prep-busy">' +
      '<span class="busy-ring"></span>' +
      '<b>正在识别题目…</b>' +
      '<span id="busy-sub">图片已发给模型，通常需要 5–20 秒</span>' +
      '<button class="gb-btn sm" id="busy-cancel">取消</button>' +
    '</div>' +
  '</div>';
}

function setupHtml(){
  return '<div class="add-grid">' +
    '<div class="add-col">' +
      '<div class="sec-head"><span class="sec-n">1</span>题目图片</div>' +
      '<div class="drop" id="drop" tabindex="0" role="button" aria-label="上传题目图片">' +
        '<input type="file" id="file-img" accept="image/*" hidden>' +
        '<div class="drop-empty" id="drop-empty">' +
          '<span class="drop-icon"><i class="fas fa-camera-retro"></i></span>' +
          '<b>点这里拍照 / 选图</b>' +
          '<span>也可以把图拖进来，或 Ctrl+V 粘贴</span>' +
        '</div>' +
        '<img class="drop-preview hidden" id="drop-preview" alt="">' +
        '<button type="button" class="gb-btn gb-icon drop-x hidden" id="drop-x" title="移除图片"><i class="fas fa-xmark"></i></button>' +
      '</div>' +
      '<div class="setup-actions">' +
        '<button type="button" class="gb-btn primary big" id="btn-recognize" disabled><i class="fas fa-wand-magic-sparkles"></i>识别题目</button>' +
        '<button type="button" class="gb-btn big secondary" id="btn-manual">直接写</button>' +
      '</div>' +
      '<p class="setup-hint">识别会通过本班配置的 AI 发送一次图片；不想联网就点「直接写」，自己输入题干。</p>' +
    '</div>' +
    '<div class="add-col">' +
      '<div class="sec-head"><span class="sec-n">2</span>说明</div>' +
      '<p class="setup-hint" style="margin-top:0">' +
        '· 图片用来在卡片上做封面；识别成功后还可以改文字、重新框配图。<br>' +
        '· 没有 AI 也能用：点「直接写」，只填题目文字也行。<br>' +
        '· 保存后进入讲题，点顶部「返回」时会自动存进卡片。' +
      '</p>' +
    '</div>' +
  '</div>';
}

function reviewHtml(){
  return '<div class="rev-head">' +
      '<div class="rev-head-l"><b id="rev-heading">确认题目</b><span>文字可改、配图框可重画，确认后进讲题</span></div>' +
      '<button class="gb-btn sm" id="rev-back"><i class="fas fa-arrow-left"></i>换个图</button>' +
    '</div>' +
    '<div class="rev-grid">' +
      '<div>' +
        '<div class="rev-label">题目文本<span class="rev-count" id="rev-count"></span></div>' +
        '<textarea id="rev-text" class="g-field rev-text" placeholder="题干文字，公式用 $...$ 包裹"></textarea>' +
        '<div class="rev-sub-label">公式预览</div>' +
        '<div class="rev-preview"><div class="q-body" id="rev-render"></div></div>' +
      '</div>' +
      '<div>' +
        '<div class="rev-label">封面 / 配图</div>' +
        '<div class="crop-box" id="crop-box">' +
          '<img id="crop-img" alt="">' +
          '<div class="crop-rect hidden" id="crop-rect"></div>' +
        '</div>' +
        '<p class="rev-tip" id="rev-tip"><i class="fas fa-arrows-up-down-left-right"></i> 框不准？在原图上按住拖一个新框。</p>' +
        '<label class="nofig-row">' +
          '<input type="checkbox" id="rev-nofig">' +
          '<span class="toggle-track"><span class="toggle-thumb"></span></span>' +
          '<span class="nofig-txt"><b>本题没有配图</b><span>只保留题干文字</span></span>' +
        '</label>' +
        '<div class="fig-result" id="fig-result"><img id="fig-img" alt=""><div><b id="fig-title">配图已截取</b><span id="fig-size"></span></div></div>' +
      '</div>' +
    '</div>' +
    '<div class="rev-actions">' +
      '<button class="gb-btn secondary" id="rev-cancel">取消</button>' +
      '<button class="gb-btn primary big" id="rev-go">进入讲题<i class="fas fa-arrow-right"></i></button>' +
    '</div>';
}

function openAdd(){
  el.addModal.innerHTML = addHtml();
  el.addModal.classList.remove('hidden');
  addState = { dataUrl:'', img:null, result:null, aborter:null, busy:false, cropDrag:null, step:'setup' };
  var root = el.addModal;
  root.querySelector('#add-close').onclick = closeAdd;
  root.onclick = function(e){ if(e.target === root) closeAdd(); };
  showSetup();
}

function closeAdd(){
  if(addState.aborter){ try{ addState.aborter.abort(); }catch(e){} }
  el.addModal.classList.add('hidden');
  el.addModal.innerHTML = '';
  addState = { dataUrl:'', img:null, result:null, aborter:null, busy:false, cropDrag:null, step:'setup' };
}

function showSetup(){
  addState.step = 'setup';
  el.addModal.querySelector('#add-body').innerHTML = setupHtml();
  el.addModal.querySelector('#add-step-dot').textContent = '① 传图 / 识别';
  el.addModal.querySelector('#add-title').textContent = '添加一道题';
  bindSetup();
  if(addState.dataUrl) restorePreview();
}

function restorePreview(){
  var root = el.addModal;
  var pv = root.querySelector('#drop-preview');
  pv.src = addState.dataUrl;
  pv.classList.remove('hidden');
  root.querySelector('#drop-empty').classList.add('hidden');
  root.querySelector('#drop-x').classList.remove('hidden');
  root.querySelector('#drop').classList.add('has-img');
  root.querySelector('#btn-recognize').disabled = false;
}

function bindSetup(){
  var root = el.addModal;
  var drop = root.querySelector('#drop');
  var file = root.querySelector('#file-img');
  var pv = root.querySelector('#drop-preview');
  var empty = root.querySelector('#drop-empty');
  var fx = root.querySelector('#drop-x');
  var rec = root.querySelector('#btn-recognize');

  function setImage(f){
    if(!f) return;
    if(!/^image\//.test(f.type)){ JT.toast('请选择图片文件', 'fa-exclamation-triangle', 'error'); return; }
    if(f.size > 15 * 1024 * 1024){ JT.toast('图片超过 15MB，请先压缩一下', 'fa-exclamation-triangle', 'error'); return; }
    JT.img.fileToDataUrl(f).then(function(url){
      addState.dataUrl = url;
      var img = new Image();
      img.onload = function(){ addState.img = img; if(addState.step === 'setup') restorePreview(); };
      img.src = url;
    }).catch(function(err){ JT.toast(err.message, 'fa-exclamation-triangle', 'error'); });
  }

  drop.addEventListener('click', function(e){
    if(e.target === fx || fx.contains(e.target)) return;
    file.click();
  });
  drop.addEventListener('keydown', function(e){ if(e.key === 'Enter' || e.key === ' '){ e.preventDefault(); file.click(); } });
  file.addEventListener('change', function(){ setImage(this.files && this.files[0]); });
  fx.addEventListener('click', function(e){
    e.stopPropagation();
    addState.dataUrl = ''; addState.img = null;
    pv.src = ''; pv.classList.add('hidden');
    empty.classList.remove('hidden'); fx.classList.add('hidden');
    drop.classList.remove('has-img');
    file.value = '';
    rec.disabled = true;
  });
  ['dragenter','dragover'].forEach(function(ev){
    drop.addEventListener(ev, function(e){ e.preventDefault(); e.stopPropagation(); drop.classList.add('over'); });
  });
  ['dragleave','drop'].forEach(function(ev){
    drop.addEventListener(ev, function(e){ e.preventDefault(); e.stopPropagation(); drop.classList.remove('over'); });
  });
  drop.addEventListener('drop', function(e){
    var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
    if(f) setImage(f);
  });

  rec.onclick = startRecognize;
  root.querySelector('#btn-manual').onclick = function(){
    addState.result = { title:'', text:'', figure:{ present:false } };
    showReview();
    setTimeout(function(){
      var t = el.addModal.querySelector('#rev-text');
      if(t) t.focus();
    }, 60);
  };
  root.querySelector('#busy-cancel').onclick = function(){
    if(addState.aborter){ try{ addState.aborter.abort(); }catch(e){} addState.aborter = null; }
    showBusy(false);
    JT.toast('已取消识别', 'fa-flag');
  };

  /* 粘贴图片 */
  if(!bindSetup._paste){
    bindSetup._paste = function(e){
      if(addState.step !== 'setup' || el.addModal.classList.contains('hidden')) return;
      var items = (e.clipboardData && e.clipboardData.items) || [];
      for(var i = 0; i < items.length; i++){
        if(items[i].type && /^image\//.test(items[i].type)){
          var f = items[i].getAsFile();
          if(f){ setImage(f); e.preventDefault(); }
          return;
        }
      }
    };
    document.addEventListener('paste', bindSetup._paste);
  }
}

function showBusy(on, sub){
  var b = el.addModal.querySelector('#prep-busy');
  if(!b) return;
  b.classList.toggle('hidden', !on);
  if(sub) el.addModal.querySelector('#busy-sub').textContent = sub;
}

function startRecognize(){
  if(!addState.dataUrl){ JT.toast('先传一张题目图片', 'fa-exclamation-triangle', 'error'); return; }
  showBusy(true);
  var ctl = new AbortController();
  addState.aborter = ctl;
  JT.ai.recognize(addState.dataUrl, { signal:ctl.signal }).then(function(r){
    if(addState.aborter !== ctl) return; /* 已被取消或已发起新请求 */
    addState.aborter = null;
    showBusy(false);
    addState.result = r;
    showReview();
  }).catch(function(err){
    if(addState.aborter !== ctl) return;
    addState.aborter = null;
    showBusy(false);
    if(err && err.name === 'AbortError') return;
    JT.toast((err && err.message) || '识别失败', 'fa-exclamation-triangle', 'error');
  });
}

/* ---------- 确认页 ---------- */
function showReview(){
  addState.step = 'review';
  var root = el.addModal;
  root.querySelector('#add-body').innerHTML = reviewHtml();
  root.querySelector('#add-step-dot').textContent = '② 确认题目';
  root.querySelector('#add-title').textContent = '确认题目';
  bindReview();

  var r = addState.result || {};
  var text = JT.question.norm(r.text || '');
  root.querySelector('#rev-text').value = text;
  renderPreview();
  if(addState.dataUrl){
    root.querySelector('#crop-img').src = addState.dataUrl;
    var box = r.figure && r.figure.present ? r.figure.box : null;
    if(box) requestAnimationFrame(function(){ drawCropRect(box); });
    else root.querySelector('#crop-rect').classList.add('hidden');
  } else {
    root.querySelector('#crop-box').style.display = 'none';
    root.querySelector('#rev-tip').style.display = 'none';
  }
  var fig = r.figure;
  var has = !!(fig && fig.present && fig.dataUrl);
  root.querySelector('#rev-nofig').checked = !has;
  paintFigure(has ? fig : null);
  updateCount();
}

function setCropRect(l, t, w, h){
  var rc = el.addModal.querySelector('#crop-rect');
  rc.style.left = l + 'px'; rc.style.top = t + 'px';
  rc.style.width = w + 'px'; rc.style.height = h + 'px';
}
function drawCropRect(box){
  var root = el.addModal;
  var cb = root.querySelector('#crop-box');
  if(!cb || !box) return;
  var r = cb.getBoundingClientRect();
  var img = root.querySelector('#crop-img');
  if(!img || !r.width) return;
  /* 用图片实际显示区域来算（object-fit: contain 时 figure box 是相对原图的） */
  var ir = img.getBoundingClientRect();
  var bx = ir.left - r.left, by = ir.top - r.top, bw = ir.width, bh = ir.height;
  root.querySelector('#crop-rect').classList.remove('hidden');
  setCropRect(bx + box.x * bw, by + box.y * bh, box.w * bw, box.h * bh);
}

function paintFigure(fig){
  var root = el.addModal;
  var box = root.querySelector('#fig-result');
  var img = root.querySelector('#fig-img');
  var title = root.querySelector('#fig-title');
  var size = root.querySelector('#fig-size');
  if(fig && fig.dataUrl){
    img.src = fig.dataUrl;
    title.textContent = '配图已截取';
    size.textContent = fig.w && fig.h ? (fig.w + ' × ' + fig.h) : '';
    box.classList.remove('empty');
  } else {
    img.removeAttribute('src');
    title.textContent = '不使用配图';
    size.textContent = '';
    box.classList.add('empty');
  }
}

function renderPreview(){
  var root = el.addModal;
  var ta = root.querySelector('#rev-text');
  JT.question.render(root.querySelector('#rev-render'), ta.value);
  updateCount();
}
function updateCount(){
  var root = el.addModal;
  var ta = root.querySelector('#rev-text');
  var c = root.querySelector('#rev-count');
  if(ta && c) c.textContent = (ta.value || '').length + ' 字';
}
var previewTimer = null;
function schedulePreview(){
  clearTimeout(previewTimer);
  previewTimer = setTimeout(function(){
    /* 只有还在确认页时才能刷 */
    if(addState.step === 'review' && el.addModal.querySelector('#rev-render')) renderPreview();
  }, 220);
}

function bindReview(){
  var root = el.addModal;
  var ta = root.querySelector('#rev-text');
  var cb = root.querySelector('#crop-box');
  var rc = root.querySelector('#crop-rect');
  var nofig = root.querySelector('#rev-nofig');

  ta.addEventListener('input', schedulePreview);
  root.querySelector('#rev-back').onclick = function(){ showSetup(); };
  root.querySelector('#rev-cancel').onclick = closeAdd;
  var cropImg = root.querySelector('#crop-img');
  if(cropImg){
    cropImg.addEventListener('load', function(){
      var f = addState.result && addState.result.figure;
      if(f && f.present && f.box) drawCropRect(f.box);
    });
  }

  nofig.onchange = function(){
    if(nofig.checked){
      rc.classList.add('hidden');
      if(addState.result) addState.result.figure = { present:false };
      paintFigure(null);
    } else if(addState.result && addState.result.figure && addState.result.figure.dataUrl){
      paintFigure(addState.result.figure);
      drawCropRect(addState.result.figure.box);
    } else if(addState.img){
      rc.classList.remove('hidden');
      var r = cb.getBoundingClientRect();
      setCropRect(r.width * .2, r.height * .3, r.width * .4, r.height * .3);
    }
  };

  /* 在原图上重画框 */
  cb.addEventListener('pointerdown', function(e){
    if(!addState.img) return;
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    e.preventDefault();
    try{ cb.setPointerCapture(e.pointerId); }catch(err){}
    var r = cb.getBoundingClientRect();
    var ir = root.querySelector('#crop-img').getBoundingClientRect();
    addState.cropDrag = { x0:e.clientX, y0:e.clientY, r:r, ir:ir, rect:{ left:0, top:0, w:0, h:0 }, id:e.pointerId };
    rc.classList.remove('hidden');
    setCropRect(0, 0, 0, 0);
  });
  cb.addEventListener('pointermove', function(e){
    var d = addState.cropDrag;
    if(!d || e.pointerId !== d.id) return;
    var x = JT.clamp(e.clientX, d.ir.left, d.ir.right), y = JT.clamp(e.clientY, d.ir.top, d.ir.bottom);
    var x0 = JT.clamp(d.x0, d.ir.left, d.ir.right), y0 = JT.clamp(d.y0, d.ir.top, d.ir.bottom);
    var left = Math.min(x, x0), top = Math.min(y, y0);
    var w = Math.abs(x - x0), h = Math.abs(y - y0);
    d.rect = { left:left, top:top, w:w, h:h };
    setCropRect(left - d.r.left, top - d.r.top, w, h);
  });
  function endCrop(e){
    var d = addState.cropDrag;
    if(!d || (e && e.pointerId !== d.id)) return;
    addState.cropDrag = null;
    if(d.rect.w < 14 || d.rect.h < 14){
      var b = addState.result && addState.result.figure && addState.result.figure.box;
      if(b) drawCropRect(b); else rc.classList.add('hidden');
      return;
    }
    var ir = d.ir;
    var box = {
      x:(d.rect.left - ir.left) / ir.width,
      y:(d.rect.top - ir.top) / ir.height,
      w:d.rect.w / ir.width,
      h:d.rect.h / ir.height
    };
    box.x = JT.clamp(box.x, 0, 1); box.y = JT.clamp(box.y, 0, 1);
    box.w = JT.clamp(box.w, 0, 1 - box.x); box.h = JT.clamp(box.h, 0, 1 - box.y);
    try{
      var cut = JT.ai.crop(addState.img, box);
      if(addState.result) addState.result.figure = { present:true, box:cut.box, dataUrl:cut.dataUrl, w:cut.w, h:cut.h };
      nofig.checked = false;
      paintFigure({ dataUrl:cut.dataUrl, w:cut.w, h:cut.h });
      drawCropRect(cut.box);
      JT.toast('配图已更新', 'fa-crop-simple');
    }catch(err){
      JT.toast('截取失败，换一个框试试', 'fa-exclamation-triangle', 'error');
    }
  }
  cb.addEventListener('pointerup', endCrop);
  cb.addEventListener('pointercancel', endCrop);
  cb.addEventListener('dblclick', function(){
    if(!addState.img) return;
    try{
      var cut = JT.ai.crop(addState.img, { x:0, y:0, w:1, h:1 });
      if(addState.result) addState.result.figure = { present:true, box:cut.box, dataUrl:cut.dataUrl, w:cut.w, h:cut.h };
      nofig.checked = false;
      paintFigure({ dataUrl:cut.dataUrl, w:cut.w, h:cut.h });
      root.querySelector('#crop-rect').classList.add('hidden');
    }catch(e){}
  });

  root.querySelector('#rev-go').onclick = goTeach;
}

function goTeach(){
  var root = el.addModal;
  var text = root.querySelector('#rev-text').value.trim();
  if(!text){ JT.toast('题目还是空的，写点内容再开始', 'fa-exclamation-triangle', 'error'); return; }
  var nofig = root.querySelector('#rev-nofig').checked;
  var r = addState.result || {};
  var fig = r.figure;
  var titleRaw = (r.title || '').trim();
  var btn = root.querySelector('#rev-go');
  btn.disabled = true;

  var data = {
    title: titleRaw || JT.question.plain(text, 18),
    text: text,
    firstLine: JT.question.plain(text, 60),
    imageData: null,
    figureData: null
  };
  if(addState.img && addState.img.naturalWidth && addState.img.naturalHeight){
    data.imageW = addState.img.naturalWidth;
    data.imageH = addState.img.naturalHeight;
  }
  var jobs = [];
  if(addState.dataUrl) jobs.push(JT.img.compress(addState.dataUrl, 2048, 'image/jpeg', .86).then(function(u){ data.imageData = u; }));
  if(!nofig && fig && fig.present && fig.dataUrl){
    data.figureW = fig.w; data.figureH = fig.h;
    jobs.push(JT.img.compress(fig.dataUrl, 1600, 'image/png').then(function(u){ data.figureData = u; }));
  }
  Promise.all(jobs).then(function(){
    return JT.store.save(data);
  }).then(function(card){
    btn.disabled = false;
    closeAdd();
    /* 保存成功 → 直接进讲题 */
    JT.store.get(card.id).then(function(full){
      JT.teach.enter(full);
    }).catch(function(){ JT.teach.enter(card); });
  }).catch(function(err){
    btn.disabled = false;
    JT.toast('保存失败：' + (err && err.message || '网络错误'), 'fa-exclamation-triangle', 'error');
  });
}

/* ============================================================
   对外
   ============================================================ */
function show(){
  el.scene.classList.remove('hidden');
  if(typeof JT.onSceneChange === 'function') JT.onSceneChange('gallery');
  if(JT.wheel && JT.wheel.setVisible) JT.wheel.setVisible(false);
  loadGallery();
}

function init(){
  cacheDom();
  el.fab.onclick = openAdd;
  var resizeTimer = null;
  window.addEventListener('resize', function(){
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function(){
      if(!el.grid || !cards.length) return;
      if(galleryColCount() !== lastColCount) renderGallery();
    }, 180);
  });
}

JT.gallery = { init: init, show: show, reload: loadGallery };

})();
