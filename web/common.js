/* =========================================================
   全局共享 JS — common.js
   ========================================================= */

// ---------- Toast 提示 ----------
let toastTimer = null;
function showToast(msg, type) {
    let t = document.getElementById('toast');
    if (!t) {
        t = document.createElement('div');
        t.id = 'toast';
        t.className = 'toast';
        document.body.appendChild(t);
    }
    t.textContent = msg;
    t.className = 'toast ' + (type || '');
    t.style.display = 'block';
    requestAnimationFrame(() => { t.classList.add('show'); });
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
        t.classList.remove('show');
        setTimeout(() => { t.style.display = 'none'; }, 300);
    }, 2500);
}

// ---------- TTS 发音 (有道词典) — 防重复播放 ----------
let _currentAudio = null;
let _speakSeq = 0;
function speak(word, times) {
    // 与跟读互斥：跟读进行中点单词发音，先停掉跟读会话（页面回调自动收尾 UI）
    if (_followState && _followState.playing) stopFollowAlong();
    _speakSeq++;
    const mySeq = _speakSeq;
    if (_currentAudio) { _currentAudio.pause(); _currentAudio = null; }
    if (!times) times = (typeof speakRepeat !== 'undefined') ? speakRepeat : 1;
    const play = (n) => {
        if (n <= 0 || mySeq !== _speakSeq) return;
        const a = new Audio('https://dict.youdao.com/dictvoice?audio=' + encodeURIComponent(word) + '&type=1');
        _currentAudio = a;
        let settled = false;
        const watchdog = setTimeout(function() { fail(); }, 5000);
        const fail = function() {
            if (settled) return;
            settled = true;
            clearTimeout(watchdog);
            if (_currentAudio === a) _currentAudio = null;
            if (mySeq === _speakSeq && typeof showToast === 'function') showToast('有道词典暂无该发音', 'error');
        };
        a.onerror = fail;
        a.onended = () => {
            settled = true;
            clearTimeout(watchdog);
            if (_currentAudio === a) _currentAudio = null;
            if (n > 1 && mySeq === _speakSeq) setTimeout(() => play(n - 1), 400);
        };
        a.play().catch(fail);
    };
    play(times);
}

// ---------- 通用上传进度提示 + 带进度的 XHR 上传 ----------
function lwUploadProgress(show, pct, text) {
  var el = document.getElementById('lwUploadProgress');
  if (!show) { if (el) el.remove(); return; }
  if (!el) {
    el = document.createElement('div');
    el.id = 'lwUploadProgress';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.style.cssText = 'position:fixed;left:50%;top:18px;transform:translateX(-50%);z-index:10050;display:flex;align-items:center;gap:10px;padding:10px 16px;background:var(--white);border:2px solid var(--pencil);border-radius:var(--wobbly-sm);box-shadow:var(--shadow-md);font-family:var(--font-body);font-size:16px;color:var(--pencil);max-width:min(92vw,440px);box-sizing:border-box;';
    el.innerHTML = '<span id="lwUploadProgressText" style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"></span>'
      + '<span style="flex:0 0 96px;height:12px;border:1.5px solid var(--pencil);border-radius:999px;background:var(--paper);overflow:hidden;display:inline-block;"><span id="lwUploadProgressBar" style="display:block;height:100%;width:0%;background:var(--blue);transition:width .12s linear;"></span></span>';
    document.body.appendChild(el);
  }
  var t = document.getElementById('lwUploadProgressText');
  var b = document.getElementById('lwUploadProgressBar');
  if (t) t.textContent = text || '正在上传…';
  if (b) b.style.width = (pct === null || pct === undefined) ? '25%' : Math.max(0, Math.min(100, pct)) + '%';
}
function lwXhrUpload(url, formData, onProgress) {
  return new Promise(function(resolve, reject) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    xhr.timeout = 120000;
    if (xhr.upload && typeof onProgress === 'function') {
      xhr.upload.onprogress = function(e) {
        if (e.lengthComputable && e.total > 0) onProgress(Math.round(e.loaded / e.total * 100));
      };
    }
    xhr.onload = function() {
      if (xhr.status >= 200 && xhr.status < 300) { resolve(xhr.responseText); return; }
      var msg = '上传失败（HTTP ' + xhr.status + '）';
      try { var j = JSON.parse(xhr.responseText); if (j && j.error) msg = j.error; } catch (e) {}
      reject(new Error(msg));
    };
    xhr.onerror = function() { reject(new Error('网络错误')); };
    xhr.ontimeout = function() { reject(new Error('上传超时')); };
    xhr.onabort = function() { var e = new Error('已取消上传'); e.cancelled = true; reject(e); };
    xhr.send(formData);
  });
}

// ---------- 自定义确认框 ----------
function customConfirm(msg, title) {
    let modal = document.getElementById('confirmModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'confirmModal';
        modal.className = 'modal';
        modal.style.cssText = 'z-index:99999!important;position:fixed';
        modal.innerHTML = '<div class="modal-content" style="max-width:360px;">' +
            '<div class="modal-title" id="confirmTitle">确认</div>' +
            '<p style="text-align:center;color:#666;margin:12px 0;" id="confirmMsg"></p>' +
            '<div class="modal-btns">' +
                '<button type="button" class="cancel" id="confirmCancel">取消</button>' +
                '<button type="button" class="submit" id="confirmOk">确认</button>' +
            '</div></div>';
        modal.addEventListener('click', e => { if (e.target === modal) modal.classList.remove('active'); });
        document.body.appendChild(modal);
    }
    return new Promise(resolve => {
        document.getElementById('confirmTitle').textContent = title || '确认';
        document.getElementById('confirmMsg').textContent = msg;
        modal.classList.add('active');
        document.getElementById('confirmCancel').style.display = '';
        document.getElementById('confirmOk').onclick = () => { modal.classList.remove('active'); resolve(true); };
        document.getElementById('confirmCancel').onclick = () => { modal.classList.remove('active'); resolve(false); };
    });
}

// ---------- 自定义提示框 ----------
function customAlert(msg, title) {
    let modal = document.getElementById('alertModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'alertModal';
        modal.className = 'modal';
        modal.style.cssText = 'z-index:99999!important;position:fixed';
        modal.innerHTML = '<div class="modal-content" style="max-width:360px;">' +
            '<div class="modal-title" id="alertTitle">提示</div>' +
            '<p style="text-align:center;color:#666;margin:12px 0;" id="alertMsg"></p>' +
            '<div class="modal-btns">' +
                '<button type="button" class="cancel" id="alertCancel" style="display:none;">取消</button>' +
                '<button type="button" class="submit" id="alertOk">确认</button>' +
            '</div></div>';
        modal.addEventListener('click', e => { if (e.target === modal) modal.classList.remove('active'); });
        document.body.appendChild(modal);
    }
    return new Promise(resolve => {
        document.getElementById('alertTitle').textContent = title || '提示';
        document.getElementById('alertMsg').textContent = msg;
        modal.classList.add('active');
        document.getElementById('alertOk').onclick = () => { modal.classList.remove('active'); resolve(true); };
    });
}

// ---------- 关闭模态框 ----------
function closeModal(id) {
    document.getElementById(id).classList.remove('active');
}

// ---------- HTML 转义 ----------
function escHtml(s) {
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
}

// ---------- 单词卡片跑马灯初始化 ----------
// 1000+ 词时不要对全部卡片做 scrollWidth/clientWidth 测量：
// 只初始化视口附近的卡片，其余交给 IntersectionObserver 在滚动进入时处理。
function initMarquee() {
    var vh = window.innerHeight || document.documentElement.clientHeight || 800;
    document.querySelectorAll('.word-card').forEach(function(card) {
        var r = card.getBoundingClientRect();
        if (r.bottom > -240 && r.top < vh + 240) initMarqueeFor(card);
    });
}

// 单张卡片跑马灯测量（供 content-visibility 下卡片进入视口时调用）
// ---------- 长文本横向跑马灯（不依赖 @keyframes 里的 CSS 变量，兼容老 WebView）----------
// 部分安卓 WebView / 智能教学设备不支持在 @keyframes 中插值 CSS 变量（var(--mx)），
// 会导致动画停在起始位置（"跑马灯卡住不动"）。改用 Web Animations API 直接驱动 transform。
function marqueeSpanOf(el) {
    if (!el) return null;
    var span = null;
    try { span = el.querySelector(':scope > span'); } catch (e) { span = null; }
    if (!span && el.firstElementChild && el.firstElementChild.tagName === 'SPAN') span = el.firstElementChild;
    if (span) return span;
    // 2.2.x：容器里没有内层 span 时自动包一层。
    // 此前直接返回 null，导致调用方「静默不滚动」——大屏作业行、单词库句子/作文
    // 都踩过这个坑（表现：内容溢出却不滚动）。
    if (el.children.length > 0) return null; // 容器里有其它元素时不强包，避免破坏结构
    var text = el.textContent;
    if (!text) return null;
    el.textContent = '';
    span = document.createElement('span');
    span.textContent = text;
    el.appendChild(span);
    return span;
}
function resetScrollMarquee(el) {
    if (!el) return;
    var span = marqueeSpanOf(el);
    if (span && span.__marqueeAnim) { try { span.__marqueeAnim.cancel(); } catch (e) {} span.__marqueeAnim = null; }
    el.classList.remove('scrollable');
}
// over: 溢出像素; durSec: 单程时长(秒); delaySec: 起始延迟(秒)
function applyScrollMarquee(el, over, durSec, delaySec) {
    if (!el) return;
    el.classList.add('scrollable');
    var span = marqueeSpanOf(el);
    if (!span) return;
    if (span.__marqueeAnim) { try { span.__marqueeAnim.cancel(); } catch (e) {} span.__marqueeAnim = null; }
    if (typeof span.animate !== 'function') return; // 极老引擎：退化为静态截断，不卡死
    var dist = over + 10;
    try {
        span.__marqueeAnim = span.animate(
            [{ transform: 'translateX(0)' }, { transform: 'translateX(' + (-dist) + 'px)' }],
            {
                duration: Math.max(3000, durSec * 1000),
                delay: (delaySec || 0) * 1000,
                direction: 'alternate',
                iterations: Infinity,
                easing: 'ease-in-out'
            }
        );
    } catch (e) {}
}

function initMarqueeFor(card) {
    if (!card) return;
    card.querySelectorAll('.word, .meaning').forEach(el => {
        el.style.fontSize = '';
        const len = el.textContent.trim().length;
        if (el.classList.contains('word')) {
            if (len > 16) el.style.fontSize = '20px';
            else if (len > 12) el.style.fontSize = '24px';
            else if (len > 9) el.style.fontSize = '28px';
            else if (len > 7) el.style.fontSize = '32px';
        }
    });
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            card.querySelectorAll('.word, .meaning').forEach(el => {
                resetScrollMarquee(el);
                const over = el.scrollWidth - el.clientWidth;
                if (over > 4) {
                    applyScrollMarquee(el, over, Math.max(3, over / 35), el.classList.contains('word') ? 0.6 : 0.8);
                }
            });
        });
    });
}

let _marqueeResizeTimer = null;
window.addEventListener('resize', () => {
    clearTimeout(_marqueeResizeTimer);
    _marqueeResizeTimer = setTimeout(initMarquee, 120);
});

// ---------- 作文思维导图（Markdown 大纲 → 手绘风树状 SVG）----------
// AI 输出的英文要点大纲（嵌套 "- " 列表，≤3 层 ≤20 节点）在此解析并绘制成树状图。
// 零第三方依赖；文本用 textContent 注入，天然防 XSS。
function parseMindmapOutline(md) {
    var root = { text: '', children: [] };
    var stack = [{ node: root, indent: -1 }];
    String(md || '').replace(/\r/g, '').split('\n').forEach(function (raw) {
        if (!raw.trim()) return;
        var m = raw.match(/^(\s*)(?:[-*+]|\d+\.)\s+(.*)$/);
        if (!m) return;
        var indent = m[1].replace(/\t/g, '  ').length;
        var node = { text: m[2].trim(), children: [] };
        while (stack.length > 1 && indent <= stack[stack.length - 1].indent) stack.pop();
        stack[stack.length - 1].node.children.push(node);
        stack.push({ node: node, indent: indent });
    });
    return root;
}

function renderMindmap(container, markdown) {
    if (!container) return;
    container.innerHTML = '';
    var root = parseMindmapOutline(markdown);
    if (!root.children.length) { container.innerHTML = '<div class="mindmap-empty">（无思维导图）</div>'; return; }

    var NODE_H = 34, V_GAP = 30, PAD_X = 14, SIB_GAP = 18, PAD = 10;
    var meas = document.createElement('canvas').getContext('2d');
    var family = (getComputedStyle(document.documentElement).getPropertyValue('--font-heading') || '').trim() || 'sans-serif';

    function measureText(node) {
        meas.font = '600 15px ' + family;
        node.w = Math.max(54, Math.ceil(meas.measureText(node.text).width) + PAD_X * 2);
        node.h = NODE_H;
    }
    (function walk(n) { measureText(n); n.children.forEach(walk); })(root);

    function layout(n) {
        if (!n.children.length) { n.subW = n.w; return n.subW; }
        var span = n.children.reduce(function (a, c, i) { return a + layout(c) + (i ? SIB_GAP : 0); }, 0);
        n.subW = Math.max(n.w, span);
        return n.subW;
    }
    var roots = root.children;
    var totalW = roots.reduce(function (a, n, i) { return a + layout(n) + (i ? SIB_GAP : 0); }, 0);

    var maxDepth = 0;
    function assign(n, left, depth) {
        n.y = depth * (NODE_H + V_GAP);
        if (depth > maxDepth) maxDepth = depth;
        if (!n.children.length) { n.x = left + n.subW / 2; return; }
        var span = n.children.reduce(function (a, c, i) { return a + c.subW + (i ? SIB_GAP : 0); }, 0);
        var cur = left + (n.subW - span) / 2;
        n.children.forEach(function (c) { assign(c, cur, depth + 1); cur += c.subW + SIB_GAP; });
        n.x = left + n.subW / 2;
    }
    var curX = 0;
    roots.forEach(function (n, i) { assign(n, curX, 0); curX += n.subW + SIB_GAP; });

    var svgW = totalW + PAD * 2;
    var svgH = maxDepth * (NODE_H + V_GAP) + NODE_H + PAD * 2;
    var NS = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + svgW + ' ' + svgH);
    svg.setAttribute('preserveAspectRatio', 'xMidYMin meet');
    svg.setAttribute('class', 'mindmap-svg');

    function el(tag, attrs) { var e = document.createElementNS(NS, tag); for (var k in attrs) e.setAttribute(k, attrs[k]); return e; }

    function drawConnector(p, c) {
        var x1 = p.x + PAD, y1 = p.y + NODE_H + PAD;
        var x2 = c.x + PAD, y2 = c.y + PAD;
        var my = (y1 + y2) / 2;
        svg.appendChild(el('path', {
            d: 'M' + x1 + ',' + y1 + ' C' + x1 + ',' + my + ' ' + x2 + ',' + my + ' ' + x2 + ',' + y2,
            fill: 'none', stroke: '#2d2d2d', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-opacity': 0.75
        }));
    }
    function drawNode(n) {
        var x = n.x - n.w / 2 + PAD, y = n.y + PAD;
        svg.appendChild(el('rect', { x: x + 3, y: y + 3, width: n.w, height: n.h, rx: 8, fill: '#2d2d2d', 'fill-opacity': 0.18 }));
        svg.appendChild(el('rect', { x: x, y: y, width: n.w, height: n.h, rx: 8, fill: '#fffdf7', stroke: '#2d2d2d', 'stroke-width': 2 }));
        var t = el('text', { x: n.x + PAD, y: y + n.h / 2, 'text-anchor': 'middle', 'dominant-baseline': 'central', class: 'mindmap-node-text' });
        t.textContent = n.text;
        svg.appendChild(t);
    }
    function draw(n) { drawNode(n); n.children.forEach(function (c) { drawConnector(n, c); draw(c); }); }
    roots.forEach(draw);

    var wrap = document.createElement('div');
    wrap.className = 'mindmap-wrap';
    wrap.appendChild(svg);
    container.appendChild(wrap);
}
window.renderMindmap = renderMindmap;

// ---------- 超级霸屏（全屏公告）----------
// 霸屏层由 header.php 服务端渲染（位于状态栏下方），
// 通过 <html>.fs-active 控制显隐；仅站内点击跳转的新页面显示。

function fsOverlayEl() {
    return document.getElementById('fsOverlay');
}

function hideFs() {
    document.documentElement.classList.remove('fs-active');
}

function maybeShowFsOnLoad() {
    const ov = fsOverlayEl();
    if (!ov) return;
    let nav = false;
    try { nav = sessionStorage.getItem('__inapp_nav') === '1'; } catch (e) {}
    try { sessionStorage.removeItem('__inapp_nav'); } catch (e) {}
    if (!nav) return; // 刷新/直达：保持隐藏，无闪动
    document.documentElement.classList.add('fs-active');
    const seconds = parseInt(ov.getAttribute('data-seconds') || '1', 10) || 1;
    setTimeout(hideFs, Math.min(5, Math.max(1, seconds)) * 1000);
}

function markInAppNav() {
    try { sessionStorage.setItem('__inapp_nav', '1'); } catch (e) {}
}

// 2.5.0：同页内的视图切换（作业 And now/历史、知识库板块、史记视图等）也触发超级霸屏
let _fsNowTimer = null;
function showFsNow() {
    const ov = fsOverlayEl();
    if (!ov) return;
    document.documentElement.classList.add('fs-active');
    const seconds = parseInt(ov.getAttribute('data-seconds') || '1', 10) || 1;
    try { clearTimeout(_fsNowTimer); } catch (e) {}
    _fsNowTimer = setTimeout(hideFs, Math.min(5, Math.max(1, seconds)) * 1000);
}
window.showFsNow = showFsNow;

// ---------- 全局页面离场反馈 ----------
function showPageLeaving() {
    let overlay = document.getElementById('pageLeavingOverlay');
    if (!overlay) {
        overlay = document.createElement('div');
        overlay.id = 'pageLeavingOverlay';
        overlay.className = 'page-leaving-overlay';
        overlay.setAttribute('aria-label', '页面加载中');
        overlay.innerHTML = '<span class="page-loading-spinner" aria-hidden="true"></span>';
        document.body.appendChild(overlay);
    }
    document.documentElement.classList.add('page-leaving');
}

function hidePageLeaving() {
    document.documentElement.classList.remove('page-leaving');
    // 彻底移除蒙版元素，避免 bfcache 恢复或加载期间残留导致动画卡住
    const overlay = document.getElementById('pageLeavingOverlay');
    if (overlay) overlay.remove();
}
// 页面就绪/显示时立即隐藏离场蒙版（DOM 解析完成即可，不必等图片/字体等资源加载完）
hidePageLeaving();
document.addEventListener('DOMContentLoaded', hidePageLeaving);
window.addEventListener('load', hidePageLeaving);
window.addEventListener('pageshow', hidePageLeaving);
// 新页面加载后：站内跳转且存在超级公告则全屏展示配置时长（可点击跳过）
function initFsOverlay() {
    const ov = fsOverlayEl();
    if (ov && !ov.dataset.bound) {
        ov.dataset.bound = '1';
        ov.addEventListener('click', hideFs);
    }
}
document.addEventListener('DOMContentLoaded', initFsOverlay);
document.addEventListener('DOMContentLoaded', maybeShowFsOnLoad);
window.addEventListener('load', maybeShowFsOnLoad);
setTimeout(maybeShowFsOnLoad, 200);
// 页面离开前(进入 bfcache)移除蒙版，避免系统返回键恢复页面时蒙版残留卡住
window.addEventListener('pagehide', function() {
    document.documentElement.classList.remove('page-leaving');
    const overlay = document.getElementById('pageLeavingOverlay');
    if (overlay) overlay.remove();
});
// 页面重新可见时再兜底一次（覆盖 bfcache 恢复等场景）
document.addEventListener('visibilitychange', function() {
    if (!document.hidden) hidePageLeaving();
});

function showOkOverlayThen(url) {
    markInAppNav();
    showPageLeaving();
    location.href = url;
}
function showOkOverlayOnly(callback) {
    showPageLeaving();
    if (typeof callback === 'function') requestAnimationFrame(callback);
}

function getSafePageUrl(link) {
    if (!link || link.target || link.hasAttribute('download')) return null;
    const raw = link.getAttribute('href');
    if (!raw || raw[0] === '#' || /^(?:javascript|mailto|tel):/i.test(raw)) return null;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || !/^https?:$/.test(url.protocol)) return null;
    for (const key of url.searchParams.keys()) {
        if (/^(?:action|delete|logout|remove|signout|exit)$/i.test(key)) return null;
    }
    if (url.pathname === location.pathname && url.search === location.search && url.hash) return null;
    return url;
}

document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const url = getSafePageUrl(event.target.closest('a'));
    if (url) { markInAppNav(); showPageLeaving(); }
}, true);

const prefetchedPages = new Set();
function prefetchPage(event) {
    if ((navigator.connection && (navigator.connection.saveData || /2g/.test(navigator.connection.effectiveType))) || document.visibilityState === 'hidden') return;
    const url = getSafePageUrl(event.target.closest('a'));
    if (!url || url.href === location.href || prefetchedPages.has(url.href)) return;
    prefetchedPages.add(url.href);
    const hint = document.createElement('link');
    hint.rel = 'prefetch';
    hint.href = url.href;
    hint.as = 'document';
    document.head.appendChild(hint);
}
// 2.6.0：移除自动预取。单进程 php -S 下悬停/触摸预取会和真正导航抢唯一进程，
// 造成“点返回/点卡片要卡一两秒”的体感；弱网下也浪费流量。
// prefetchPage 函数保留，若后续升级多进程可显式按需启用。

// ---------- 关闭模态框（点击背景），在脚本加载时立即执行 ----------
document.querySelectorAll('.modal').forEach(m => {
    m.addEventListener('click', e => { if (e.target === m) m.classList.remove('active'); });
});

// ---------- 2.6.0：AI 重请求排队等待提醒 ----------
// AI 请求若超过 1.2 秒仍未返回，提示用户正在排队等待（服务端并发上限 2，最长等 30 秒）。
(function() {
    if (window.__lwAiFetchWrapped || typeof window.fetch !== 'function') return;
    window.__lwAiFetchWrapped = true;
    var origFetch = window.fetch.bind(window);
    function isAiRequest(input, init) {
        try {
            var body = init && init.body;
            var action = '';
            if (body && typeof FormData !== 'undefined' && body instanceof FormData) {
                action = String(body.get('action') || '');
            } else if (body && typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
                action = String(body.get('action') || '');
            } else if (typeof body === 'string') {
                var m = body.match(/action=([^&]+)/);
                if (m) action = decodeURIComponent(m[1]);
            }
            return /(^|_)ai($|_)|recognize|translate_quote|batch_ai_preview/i.test(action);
        } catch (e) { return false; }
    }
    window.fetch = function(input, init) {
        if (!isAiRequest(input, init)) return origFetch(input, init);
        var settled = false;
        var notified = false;
        var timer = setTimeout(function() {
            if (settled || notified) return;
            notified = true;
            if (typeof showToast === 'function') showToast('服务器繁忙，正在排队等待…', 'warn');
        }, 1200);
        var p = origFetch(input, init);
        // fetch 在收到响应头时即 resolve：AI 正常开始处理时服务端会立即发送保活响应头，
        // 只有请求还在排队/被服务器阻塞时才会超过 1.2 秒仍未收到响应头。
        p.then(function() {
            settled = true;
            clearTimeout(timer);
            if (notified && typeof showToast === 'function') showToast('已轮到处理', '');
        }, function() {
            settled = true;
            clearTimeout(timer);
        });
        return p;
    };
})();

// ---------- 数组乱序 (Fisher-Yates，原地打乱) ----------
function shuffleArray(arr) {
    for (var i = arr.length - 1; i > 0; i--) {
        var j = Math.floor(Math.random() * (i + 1));
        var tmp = arr[i]; arr[i] = arr[j]; arr[j] = tmp;
    }
    return arr;
}

// =========================================================
// 跟读播放器 (Read-along Audio Player) — 基于音频自然时长
// =========================================================
var _followState = null;

/**
 * 开始跟读播放 (基于音频自然结束时间)
 * 节奏：每遍朗读后自动停顿 = 音频实际播放时长 + buffer（长词停得久、短词停得短）
 * buffer 可为负（-0.5~5 秒）：负数让停顿比音频短、节奏更紧凑；实际停顿钳到 ≥0
 * @param {string[]} words - 单词列表（播放顺序，可预先乱序）
 * @param {object} opts - { repeat(每词朗读次数), buffer(秒, -0.5~5 的缓冲偏移), volume(0-100) }
 * @param {function} onUpdate - 回调 { word, index, total, done, stopped }
 * @returns {object} { stop, pause, resume }
 */
function startFollowAlong(words, opts, onUpdate) {
    stopFollowAlong();
    // 数字解析用 isNaN 判空，允许合法 0 值（缓冲 0 / 音量 0 均有效）
    var repeat = parseInt(opts.repeat, 10);
    if (isNaN(repeat) || repeat < 1) repeat = 1;
    var buffer = parseFloat(opts.buffer);
    if (isNaN(buffer)) buffer = 0.5;
    buffer = Math.max(-0.5, Math.min(5, buffer)); // 缓冲允许负值：停顿 = 音频时长 + 缓冲（可短于音频）
    var volume = parseFloat(opts.volume);
    if (isNaN(volume)) volume = 80;
    volume = Math.max(0, Math.min(100, volume));

    var st = {
        playing: true,
        paused: false,
        words: words,
        index: 0,
        repeat: repeat,
        buffer: buffer * 1000,      // 缓冲毫秒（叠加在音频时长上）
        volume: volume / 100,
        timer: null,                // 停顿倒计时
        timerDeadline: 0,           // 停顿截止时间戳（暂停时保留剩余秒数）
        currentAudio: null,         // 保留元素，暂停后可断点续播
        currentRepeat: 0,
        playStartAt: 0,             // 本次播放 'playing' 时刻（ms）
        playedMs: 0,                // 当前遍已累计播放时长（ms）
        failed: false,              // 当前遍失败：跳过剩余重复直接下一词
        failedCount: 0,             // 整个会话中无发音（失败）的词数
        onUpdate: onUpdate
    };
    _followState = st;

    function playNext() {
        if (!st.playing || st.paused) return;
        if (st.index >= st.words.length) {
            st.playing = false;
            if (onUpdate) onUpdate({ done: true, failedCount: st.failedCount });
            return;
        }
        st.currentRepeat = 0;
        st.playedMs = 0;
        st.failed = false;
        if (onUpdate) onUpdate({ word: st.words[st.index], index: st.index + 1, total: st.words.length });
        playWordRepeat();
    }

    // 每遍结束后的停顿：音频实际时长 + 缓冲（负缓冲可提前，但实际停顿不小于 0）
    function afterPause() {
        if (!st.playing || st.paused) return;
        var pauseMs = Math.max(0, st.playedMs + st.buffer);
        st.timerDeadline = performance.now() + pauseMs;
        st.timer = setTimeout(function() {
            st.timer = null;
            st.timerDeadline = 0;
            playWordRepeat();
        }, pauseMs);
    }

    function playWordRepeat() {
        if (!st.playing || st.paused) return;
        if (st.currentRepeat >= st.repeat) {
            st.index++;
            if (st.index >= st.words.length) {
                st.playing = false;
                if (onUpdate) onUpdate({ done: true, failedCount: st.failedCount });
                return;
            }
            playNext();
            return;
        }
        var word = st.words[st.index];
        var audio = new Audio('https://dict.youdao.com/dictvoice?audio=' + encodeURIComponent(word) + '&type=1');
        audio.volume = st.volume;
        st.currentAudio = audio;
        st.failed = false;
        st.playedMs = 0;
        st.playStartAt = 0;
        var done = false; // 本遍已收尾（成功或失败），防 onerror + play() 双重推进

        audio.onplaying = function() { st.playStartAt = performance.now(); };
        audio.onended = function() {
            if (st.currentAudio !== audio) return;
            st.currentAudio = null;
            if (done) return;
            done = true;
            if (wd) clearTimeout(wd);
            // 实测播放时长；无 playing 事件时回退 audio.duration
            st.playedMs += st.playStartAt
                ? (performance.now() - st.playStartAt)
                : (isFinite(audio.duration) && audio.duration > 0 ? audio.duration * 1000 : 0);
            if (!st.playing || st.paused) return;
            st.currentRepeat++;
            afterPause();
        };
        var fail = function() {
            if (st.currentAudio === audio) st.currentAudio = null;
            if (done) return;
            done = true;
            if (wd) clearTimeout(wd);
            st.failed = true;
            if (!st.playing || st.paused) return;
            st.currentRepeat = st.repeat;   // 失败：跳过剩余重复
            st.failedCount++;
            // 通知页面：该词无发音（用于显示「无发音」提示）
            if (onUpdate) onUpdate({ failed: true, word: st.words[st.index], index: st.index + 1, total: st.words.length });
            // 关键：不能「零延迟」跳到下一词，否则整列表会瞬间掠过、视角乱跳。
            // 原地停留一小段（至少 800ms），让用户看清并跳过当前词。
            var waitMs = Math.max(800, st.buffer > 0 ? st.buffer : 0);
            st.timerDeadline = performance.now() + waitMs;
            st.timer = setTimeout(function() {
                st.timer = null;
                st.timerDeadline = 0;
                playWordRepeat();           // currentRepeat 已 = repeat，会推进到下一词
            }, waitMs);
        };
        // 有道词典无该词发音时不会触发 ended/error，加超时保护避免一直等待
        var wd = setTimeout(function() { if (st.currentAudio === audio && !done) fail(); }, 6000);
        audio.onerror = fail;
        audio.play().catch(fail);
    }

    playNext();

    return {
        stop: function() {
            st.playing = false;
            st.paused = false;
            if (st.timer) { clearTimeout(st.timer); st.timer = null; }
            st.timerDeadline = 0;
            if (st.currentAudio) { st.currentAudio.pause(); st.currentAudio = null; }
            _speakSeq++;
            if (_currentAudio) { _currentAudio.pause(); _currentAudio = null; }
            if (_followState === st) _followState = null;
            if (onUpdate) onUpdate({ done: true, stopped: true });
        },
        pause: function() {
            if (!st.playing) return;
            st.paused = true;
            if (st.timer) { clearTimeout(st.timer); st.timer = null; }
            if (st.currentAudio) {
                // 累计已播时长并保留元素，继续时从暂停处续播（不重读）
                if (st.playStartAt) {
                    st.playedMs += performance.now() - st.playStartAt;
                    st.playStartAt = 0;
                }
                st.currentAudio.pause();
            }
            _speakSeq++;
            if (_currentAudio) { _currentAudio.pause(); _currentAudio = null; }
        },
        resume: function() {
            if (!st.playing || !st.paused) return;
            st.paused = false;
            if (st.currentAudio) {
                // 从暂停处续播当前遍
                st.currentAudio.play().catch(function() {
                    st.currentAudio = null;
                    if (!st.playing || st.paused) return;
                    st.failed = true;
                    st.currentRepeat = st.repeat;
                    playWordRepeat();
                });
                return;
            }
            if (st.timerDeadline) {
                // 停顿中途暂停过：按剩余时间继续倒计时
                var remaining = Math.max(0, st.timerDeadline - performance.now());
                st.timerDeadline = performance.now() + remaining;
                st.timer = setTimeout(function() {
                    st.timer = null;
                    st.timerDeadline = 0;
                    playWordRepeat();
                }, remaining);
                return;
            }
            playWordRepeat();
        }
    };
}

function stopFollowAlong() {
    if (_followState) {
        if (_followState.timer) { clearTimeout(_followState.timer); _followState.timer = null; }
        _followState.playing = false;
        // 停掉旧会话正在播放的音频（防止新会话开始时叠音）
        if (_followState.currentAudio) { _followState.currentAudio.pause(); _followState.currentAudio = null; }
        // 停止 speak() 的播放队列
        _speakSeq++;
        if (_currentAudio) { _currentAudio.pause(); _currentAudio = null; }
        var cb = _followState.onUpdate;
        _followState = null;
        // 通知页面收尾 UI（关闭播放条/气泡、清除高亮）
        if (cb) cb({ done: true, stopped: true });
    }
}


/* =========================================================
   全球发音面板（words/task/history 共用）
   懒创建 DOM；列表缓存 TTL 5 分钟；音频浏览器 HTTP 缓存
   ========================================================= */
var _pronModal = null, _pronAudio = null, _pronCache = {};
var PRON_TTL = 5 * 60 * 1000;

function _ensurePronModal() {
    if (_pronModal) return _pronModal;
    var modal = document.createElement('div');
    modal.className = 'pron-modal';
    modal.id = 'pronModal';
    modal.innerHTML =
        '<div class="pron-box">' +
            '<h4 id="pronTitle"></h4>' +
            '<div class="pron-sub" id="pronSub">全球发音</div>' +
            '<div class="pron-list" id="pronList"></div>' +
            '<button type="button" class="pron-close" id="pronCloseBtn">关闭</button>' +
        '</div>';
    document.body.appendChild(modal);
    modal.addEventListener('click', function(e) { if (e.target === modal) closePronModal(); });
    document.getElementById('pronCloseBtn').addEventListener('click', closePronModal);
    _pronModal = modal;
    return modal;
}

function showPronList(wordId, wordText) {
    var c = _pronCache[wordId];
    if (c && Date.now() - c.ts < PRON_TTL) {
        openPronModal(wordText, c.items, false);
        return;
    }
    openPronModal(wordText, null, true); // 先弹窗显示加载态，避免干等网络
    var fd = new FormData();
    fd.append('action', 'pron_list');
    fd.append('word_id', wordId);
    fd.append('csrf_token', typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : (document.getElementById('globalCsrfToken') || {}).value || '');
    fetch(location.pathname + '?id=' + encodeURIComponent(classId), { method: 'POST', body: fd, cache: 'no-store' })
        .then(function(r) { return r.json(); })
        .then(function(r) {
            if (!r.success) { openPronModal(wordText, [], false, r.error || '加载失败'); return; }
            _pronCache[wordId] = { ts: Date.now(), items: r.items || [] };
            openPronModal(wordText, _pronCache[wordId].items, false);
        })
        .catch(function() { openPronModal(wordText, [], false, '网络异常'); });
}

function openPronModal(wordText, items, loading, error) {
    _ensurePronModal();
    document.getElementById('pronTitle').textContent = wordText || '';
    var listEl = document.getElementById('pronList');
    if (loading) {
        document.getElementById('pronSub').textContent = '正在加载同学们的发音…';
        listEl.innerHTML = '<div class="pron-empty"><span class="pron-spinner"></span></div>';
        document.getElementById('pronModal').classList.add('active');
        return;
    }
    if (error) {
        document.getElementById('pronSub').textContent = '全球发音';
        listEl.innerHTML = '<div class="pron-empty">' + escHtml(error) + '</div>';
        document.getElementById('pronModal').classList.add('active');
        return;
    }
    document.getElementById('pronSub').textContent = '全球发音 · ' + items.length + ' 条';
    if (!items.length) {
        listEl.innerHTML = '<div class="pron-empty">还没有人录过这个词<br><span style="font-size:12px;">打开 APP，在单词卡上长按地球按钮即可录制</span></div>';
    } else {
        listEl.innerHTML = '';
        items.forEach(function(p) {
            var item = document.createElement('div');
            item.className = 'pron-item';
            item.setAttribute('data-url', p.url);
            var avatar = document.createElement('span');
            avatar.className = 'pron-avatar';
            avatar.textContent = (p.name || '同').charAt(0).toUpperCase();
            var info = document.createElement('span');
            info.className = 'pron-info';
            var b = document.createElement('b'); b.textContent = p.name || '同学';
            var i = document.createElement('i');
            i.textContent = (p.duration || 0).toFixed(1) + 's · ' + (p.uploaded_at || '').slice(5, 16);
            info.appendChild(b); info.appendChild(i);
            var play = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            play.setAttribute('viewBox', '0 0 24 24'); play.setAttribute('width', '20'); play.setAttribute('height', '20');
            play.setAttribute('fill', 'currentColor'); play.setAttribute('stroke', 'currentColor');
            play.setAttribute('stroke-width', '2'); play.setAttribute('stroke-linecap', 'round');
            play.setAttribute('stroke-linejoin', 'round'); play.setAttribute('class', 'pron-play');
            var poly = document.createElementNS('http://www.w3.org/2000/svg', 'polygon');
            poly.setAttribute('points', '5 3 19 12 5 21 5 3');
            play.appendChild(poly);
            item.appendChild(avatar); item.appendChild(info); item.appendChild(play);
            item.addEventListener('click', function() { playPron(item); });
            listEl.appendChild(item);
        });
    }
    document.getElementById('pronModal').classList.add('active');
}

function playPron(el) {
    var url = el.getAttribute('data-url');
    if (!url) return;
    if (_pronAudio) { try { _pronAudio.pause(); } catch (e) {} }
    document.querySelectorAll('.pron-item.playing').forEach(function(x) { x.classList.remove('playing'); });
    _pronAudio = new Audio(url);
    el.classList.add('playing');
    _pronAudio.play().catch(function() { el.classList.remove('playing'); showToast('播放失败'); });
    _pronAudio.onended = function() { el.classList.remove('playing'); };
    _pronAudio.onerror = function() { el.classList.remove('playing'); showToast('录音加载失败'); };
}

function closePronModal() {
    if (!_pronModal) return;
    _pronModal.classList.remove('active');
    if (_pronAudio) { try { _pronAudio.pause(); } catch (e) {} }
    document.querySelectorAll('.pron-item.playing').forEach(function(x) { x.classList.remove('playing'); });
}

// ---------- 自定义确认 / 输入弹窗（替代原生 confirm/prompt） ----------
function _lwOpenModal(opts) {
    return new Promise(function (resolve) {
        var overlay = document.createElement('div');
        overlay.className = 'lw-modal-overlay';
        var modal = document.createElement('div');
        modal.className = 'lw-modal';

        var title = document.createElement('div');
        title.className = 'lw-modal-title';
        title.textContent = opts.title || '确认';
        modal.appendChild(title);

        var body = document.createElement('div');
        body.className = 'lw-modal-body';
        body.textContent = opts.message || '';
        modal.appendChild(body);

        var input = null;
        if (opts.input) {
            input = document.createElement('input');
            input.className = 'input lw-modal-input';
            input.type = 'text';
            input.value = opts.defaultValue || '';
            if (opts.maxlength) input.maxLength = opts.maxlength;
            modal.appendChild(input);
        }

        var actions = document.createElement('div');
        actions.className = 'lw-modal-actions';
        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'btn';
        cancelBtn.textContent = opts.cancelText || '取消';
        var okBtn = document.createElement('button');
        okBtn.type = 'button';
        okBtn.className = 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary');
        okBtn.textContent = opts.okText || '确定';
        actions.appendChild(cancelBtn);
        actions.appendChild(okBtn);
        modal.appendChild(actions);
        overlay.appendChild(modal);

        var done = false;
        function close(val) {
            if (done) return;
            done = true;
            overlay.classList.remove('show');
            document.removeEventListener('keydown', onKey, true);
            setTimeout(function () { if (overlay.parentNode) overlay.parentNode.removeChild(overlay); }, 180);
            resolve(val);
        }
        function onKey(e) {
            if (e.key === 'Escape') { e.preventDefault(); close(null); }
            else if (e.key === 'Enter') {
                e.preventDefault();
                close(opts.input ? input.value : true);
            }
        }
        cancelBtn.addEventListener('click', function () { close(null); });
        okBtn.addEventListener('click', function () { close(opts.input ? input.value : true); });
        overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) close(null); });
        document.addEventListener('keydown', onKey, true);
        document.body.appendChild(overlay);
        requestAnimationFrame(function () { overlay.classList.add('show'); });
        setTimeout(function () { (input || okBtn).focus(); }, 30);
    });
}

/** 自定义确认框，返回 Promise<boolean> */
function lwConfirm(message, opts) {
    return _lwOpenModal(Object.assign({ message: message }, opts || {})).then(function (v) { return v !== null; });
}

/** 自定义输入框，返回 Promise<string|null>（取消为 null） */
function lwPrompt(message, defaultValue, opts) {
    return _lwOpenModal(Object.assign({ message: message, input: true, defaultValue: defaultValue || '' }, opts || {}))
        .then(function (v) { return v === null ? null : String(v); });
}

/** 给 <form onsubmit> 用：先拦截，确认后再真正提交 */
function lwConfirmSubmit(form, message, opts) {
    if (form.dataset.lwConfirmed === '1') return true;
    lwConfirm(message, opts).then(function (ok) {
        if (ok) { form.dataset.lwConfirmed = '1'; form.submit(); }
    });
    return false;
}
