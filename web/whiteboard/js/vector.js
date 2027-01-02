/* ============================================================
   函数与几何画板（GeoGebra 风格精简版）
   · 引擎：开源 JSXGraph 1.14.4（MIT / LGPL，本地 vendor/jsxgraph，按需懒加载）
   · 函数：多函数列表（f/g/h...），可互相引用形成复合函数，支持 a/b/c 参数滑块
   · 几何：点、线段、直线、圆、多边形、中点、垂线、平行线、交点、删除（动态作图，可复合）
   · 插入：把 JSXGraph 当前视口内的 SVG 矢量图形（含填充、文字标签）提取为
           本地画板的矢量元素，放在当前红框区域的视口中央；插入后自动选中
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

/* ============================================================
   表达式解析（递归下降；支持自定义函数调用 f(g(x)) 与 a/b/c 参数）
   ============================================================ */
var FUNCS = {
  sin:Math.sin, cos:Math.cos, tan:Math.tan, asin:Math.asin, acos:Math.acos, atan:Math.atan,
  sqrt:Math.sqrt, abs:Math.abs, ln:Math.log, log:Math.log10, log2:Math.log2, exp:Math.exp,
  floor:Math.floor, ceil:Math.ceil, round:Math.round, sign:Math.sign
};
var CONSTS = { pi:Math.PI, e:Math.E };
var VAR_OK = { x:1, a:1, b:1, c:1 };

function compileExpr(input){
  var s = String(input == null ? '' : input).trim();
  if(!s) throw new Error('还没有输入表达式：可以直接打字，或点下方数学键盘');
  s = s.replace(/π/g, 'pi').replace(/×/g, '*').replace(/÷/g, '/').replace(/−/g, '-')
       .replace(/（/g, '(').replace(/）/g, ')').replace(/，/g, ',');
  s = s.replace(/^\s*(?:y|[a-zA-Z]\s*\(\s*x\s*\))\s*=\s*/, '');
  if(!s) throw new Error('等号后面还缺表达式，例如 x^2');

  var tokens = [], i = 0;
  while(i < s.length){
    var ch = s[i];
    if(/\s/.test(ch)){ i++; continue; }
    if(/[0-9]/.test(ch) || (ch === '.' && /[0-9]/.test(s[i + 1] || ''))){
      var j = i + 1;
      while(j < s.length && /[0-9.]/.test(s[j])) j++;
      tokens.push({ t:'num', v:parseFloat(s.slice(i, j)), pos:i });
      i = j; continue;
    }
    if(/[a-zA-Z]/.test(ch)){
      var j2 = i + 1;
      while(j2 < s.length && /[a-zA-Z]/.test(s[j2])) j2++;
      tokens.push({ t:'id', v:s.slice(i, j2), pos:i });
      i = j2; continue;
    }
    if('+-*/^(),'.indexOf(ch) >= 0){ tokens.push({ t:ch, pos:i }); i++; continue; }
    throw new Error('第 ' + (i + 1) + ' 个字符「' + ch + '」无法识别；可用数字、x、a、b、c、+ - * / ^ 和括号');
  }
  if(!tokens.length) throw new Error('还没有输入表达式，例如 x^2');

  var pos = 0, usedVars = {}, usedCalls = {};
  function peek(){ return tokens[pos]; }
  function err(msg){ throw new Error(msg); }
  function startsPrimary(t){ return t && (t.t === 'num' || t.t === 'id' || t.t === '('); }
  function parseExpr(){ return parseAdd(); }
  function parseAdd(){
    var left = parseMul();
    while(peek() && (peek().t === '+' || peek().t === '-')){
      var op = tokens[pos++].t;
      left = { k:op, a:left, b:parseMul() };
    }
    return left;
  }
  function parseMul(){
    var left = parseUnary();
    while(true){
      var p = peek();
      if(!p) break;
      if(p.t === '*' || p.t === '/'){
        pos++;
        left = { k:p.t, a:left, b:parseUnary() };
        continue;
      }
      /* 隐式乘法：2x、3(x+1)、x sin(x)、f(x)g(x) */
      if(startsPrimary(p)){ left = { k:'imul', a:left, b:parseUnary() }; continue; }
      break;
    }
    return left;
  }
  function parseUnary(){
    var p = peek();
    if(p && p.t === '+'){ pos++; return parseUnary(); }
    if(p && p.t === '-'){ pos++; return { k:'neg', a:parseUnary() }; }
    return parsePower();
  }
  function parsePower(){
    var base = parsePrimary();
    if(peek() && peek().t === '^'){
      pos++;
      var next = peek();
      if(!next || next.t === ')' || next.t === ',' || next.t === '*' || next.t === '/' || next.t === '^'){
        err('「^」后面还缺指数，例如 x^2');
      }
      return { k:'^', a:base, b:parseUnary() };
    }
    return base;
  }
  function parsePrimary(){
    var p = peek();
    if(!p) err('表达式还没写完：这里还缺一个数、字母或括号');
    if(p.t === 'num'){ pos++; return { k:'num', v:p.v }; }
    if(p.t === '('){
      pos++;
      var e = parseExpr();
      var cp = peek();
      if(!cp || cp.t !== ')') err('括号还没配对：少了一个右括号 )');
      pos++;
      return { k:'paren', a:e };
    }
    if(p.t === ')'){
      err('多了一个右括号 )，看看前面是不是写重复了');
    }
    if(p.t === 'id'){
      var raw = p.v, lname = raw.toLowerCase();
      pos++;
      if(FUNCS[lname]){
        if(!peek() || peek().t !== '(') err('函数 ' + lname + ' 后面要带括号，例如 ' + lname + '(x)');
        pos++;
        var arg = parseExpr();
        if(!peek() || peek().t !== ')') err(lname + '( 的右括号还没补上');
        pos++;
        return { k:'fn', name:lname, a:arg };
      }
      if(lname in CONSTS) return { k:'const', name:lname };
      if(raw in VAR_OK){
        if(raw !== 'x') usedVars[raw] = 1;
        return { k:'var', name:raw };
      }
      /* 自定义函数调用：f(x)、g(x)… */
      if(raw.length <= 2 && /^[a-zA-Z][a-zA-Z0-9]?$/.test(raw)){
        if(!peek() || peek().t !== '('){
          err('不认识的符号「' + raw + '」（自变量用 x，参数用 a/b/c；调用函数写成 ' + raw + '(x)）');
        }
        pos++;
        var carg = parseExpr();
        if(!peek() || peek().t !== ')') err(raw + '( 的右括号还没补上');
        pos++;
        usedCalls[raw] = 1;
        return { k:'call', name:raw, a:carg };
      }
      err('不认识的符号「' + raw + '」（可用 x、a、b、c，或已添加的函数 f(x)、g(x)）');
    }
    if(p.t === '+' || p.t === '*' || p.t === '/' || p.t === '^'){
      err('「' + p.t + '」前面还缺一个数或字母，例如 ' + (p.t === '^' ? 'x^2' : '2' + p.t + 'x'));
    }
    err('无法解析的符号「' + (p.v != null ? p.v : p.t) + '」');
  }
  var rootNode = parseExpr();
  if(pos < tokens.length){
    var extra = tokens[pos];
    err('表达式后面多了一点内容「' + (extra.v != null ? extra.v : extra.t) + '」，检查一下是否多写了符号');
  }

  function ev(n, env){
    switch(n.k){
      case 'num': return n.v;
      case 'const': return CONSTS[n.name];
      case 'var': return n.name === 'x' ? env.x : env[n.name];
      case 'paren': return ev(n.a, env);
      case 'neg': return -ev(n.a, env);
      case '+': return ev(n.a, env) + ev(n.b, env);
      case '-': return ev(n.a, env) - ev(n.b, env);
      case '*': case 'imul': return ev(n.a, env) * ev(n.b, env);
      case '/': return ev(n.a, env) / ev(n.b, env);
      case '^': return Math.pow(ev(n.a, env), ev(n.b, env));
      case 'fn': return FUNCS[n.name](ev(n.a, env));
      case 'call': return env.call ? env.call(n.name, ev(n.a, env)) : NaN;
    }
    return NaN;
  }

  /* ---- 转成 LaTeX 给 MathJax 排版（公式预览与函数列表共用） ---- */
  function numTex(v){
    if(!isFinite(v)) return '?';
    var t = String(v);
    if(t.replace('-', '').replace('.', '').length > 7) t = String(+v.toFixed(4));
    return t;
  }
  function prec(n){
    if(!n) return 5;
    if(n.k === '+' || n.k === '-') return 1;
    if(n.k === '*' || n.k === '/' || n.k === 'imul') return 2;
    if(n.k === 'neg') return 3;
    if(n.k === '^') return 4;
    return 5;
  }
  function wrapMul(n){
    return prec(n) < 2 ? '\\left(' + texNode(n) + '\\right)' : texNode(n);
  }
  function fnTex(name, arg){
    var a = texNode(arg);
    switch(name){
      case 'sin': return '\\sin\\left(' + a + '\\right)';
      case 'cos': return '\\cos\\left(' + a + '\\right)';
      case 'tan': return '\\tan\\left(' + a + '\\right)';
      case 'asin': return '\\arcsin\\left(' + a + '\\right)';
      case 'acos': return '\\arccos\\left(' + a + '\\right)';
      case 'atan': return '\\arctan\\left(' + a + '\\right)';
      case 'sqrt': return '\\sqrt{' + a + '}';
      case 'abs': return '\\left|' + a + '\\right|';
      case 'ln': return '\\ln\\left(' + a + '\\right)';
      case 'log': return '\\lg\\left(' + a + '\\right)';
      case 'log2': return '\\log_{2}\\left(' + a + '\\right)';
      case 'exp': return 'e^{' + a + '}';
      case 'floor': return '\\left\\lfloor ' + a + '\\right\\rfloor';
      case 'ceil': return '\\left\\lceil ' + a + '\\right\\rceil';
      case 'round': return '\\operatorname{round}\\left(' + a + '\\right)';
      case 'sign': return '\\operatorname{sign}\\left(' + a + '\\right)';
      default: return '\\operatorname{' + name + '}\\left(' + a + '\\right)';
    }
  }
  function texNode(n){
    switch(n.k){
      case 'num': return numTex(n.v);
      case 'const': return n.name === 'pi' ? '\\pi' : 'e';
      case 'var': return n.name;
      case 'paren': return '\\left(' + texNode(n.a) + '\\right)';
      case 'neg':
        return '-' + (prec(n.a) < 3 ? '\\left(' + texNode(n.a) + '\\right)' : texNode(n.a));
      case '+': case '-':
        return texNode(n.a) + ' ' + n.k + ' ' + (prec(n.b) < 1 ? '\\left(' + texNode(n.b) + '\\right)' : texNode(n.b));
      case '*':
        return wrapMul(n.a) + ' \\cdot ' + wrapMul(n.b);
      case 'imul':
        return wrapMul(n.a) + '\\,' + wrapMul(n.b);
      case '/':
        return '\\frac{' + texNode(n.a) + '}{' + texNode(n.b) + '}';
      case '^':
        return (prec(n.a) < 4 ? '\\left(' + texNode(n.a) + '\\right)' : texNode(n.a)) + '^{' + texNode(n.b) + '}';
      case 'fn': return fnTex(n.name, n.a);
      case 'call': return n.name + '\\left(' + texNode(n.a) + '\\right)';
    }
    return '';
  }

  return {
    src: s,
    vars: Object.keys(usedVars),
    calls: Object.keys(usedCalls),
    tex: function(){ return texNode(rootNode); },
    eval: function(x, ctx){
      ctx = ctx || {};
      return ev(rootNode, { x:x, a:ctx.a == null ? 1 : ctx.a, b:ctx.b == null ? 0 : ctx.b, c:ctx.c == null ? 0 : ctx.c, call:ctx.call });
    }
  };
}

/* ============================================================
   状态
   ============================================================ */
var PALETTE = ['#2d5da1', '#ff4d4d', '#3f9d5a', '#7a5cc4', '#d98b1f', '#2d2d2d'];
var ROW_NAMES = 'fghijklmnopqrst';
var TOOLS = [
  { k:'point',    t:'点',     icon:'fa-circle-dot' },
  { k:'segment',  t:'线段',   icon:'fa-slash' },
  { k:'line',     t:'直线',   icon:'fa-minus' },
  { k:'circle',   t:'圆',     icon:'fa-circle' },
  { k:'polygon',  t:'多边形', icon:'fa-draw-polygon' },
  { k:'midpoint', t:'中点',   icon:'fa-arrows-to-dot' },
  { k:'perp',     t:'垂线',   icon:'fa-ruler-combined' },
  { k:'parallel', t:'平行线', icon:'fa-equals' },
  { k:'intersect',t:'交点',   icon:'fa-crosshairs' },
  { k:'delete',   t:'删除',   icon:'fa-trash-can' }
];
var TOOL_HINT = {
  point:'① 点空白处新建点（靠近已有点会自动吸附）② 拖动任意点，圆 / 线段 / 交点都会跟着动',
  segment:'① 点第一个端点（空白处自动新建，也可点已有点）② 点第二个端点完成线段',
  line:'① 点第一个点 ② 点第二个点，向两端无限延伸成直线',
  circle:'① 点圆心 ② 点圆周上一点确定半径（也可点已有点）',
  polygon:'① 依次点各顶点（至少 3 个）② 点「完成多边形」闭合；闭合后可继续点新位置画下一个',
  midpoint:'① 点第一个点 ② 点第二个点，自动生成它们的中点',
  perp:'① 点一条直线 / 线段 ② 点一个点（或空白处新建点），过该点作垂线',
  parallel:'① 点一条直线 / 线段 ② 点一个点（或空白处新建点），过该点作平行线',
  intersect:'① 点第一个对象（直线 / 线段 / 圆 / 函数曲线）② 点第二个对象，生成交点',
  delete:'点一下要删除的点或图形；删除点会连带删除依赖它的线 / 圆'
};

var rows = [{ id:'f', expr:'x^2', color:PALETTE[0], visible:true, compiled:null, error:'', calls:[] }];
var params = { a:1, b:0, c:0 };
var paramsKey = null;
var editingId = null;

var activeTab = 'function';
var tool = 'point';
var pendingPts = [];
var pendingObjs = [];
var polyPts = [];
var polyPreview = null;
var press = null;
var openedAt = 0;
var fnTimer = 0, syncTimer = 0, resizeTimer = 0;

var JXG = null;
var jxgBoard = null;
var graphEls = [];
var loadPromise = null;

var root = null, planeEl = null, stageEl = null, toolsEl = null, statusEl = null;
var panelFn = null, panelGeo = null, fnListEl = null, paramsEl = null, errEl = null, targetEl = null, loadingEl = null, polyFinishBtn = null;
var liveEl = null, kbEl = null, kbRefsEl = null;
var resizeOb = null, docKeyHandler = null;

/* ============================================================
   工具函数
   ============================================================ */
function esc(s){ return JT.escape(s); }
function findRow(name){ for(var i = 0; i < rows.length; i++) if(rows[i].id === name) return rows[i]; return null; }
function fmtParam(v){ return (Math.round(v * 10) / 10).toFixed(1); }
function withAlpha(color, a){
  if(!color || color === 'none') return null;
  if(a == null) a = 1;
  var m = String(color).match(/rgba?\(([^)]+)\)/);
  if(!m) return color;
  var p = m[1].split(',').map(function(x){ return parseFloat(x); });
  var base = p.length > 3 ? p[3] : 1;
  var al = Math.max(0, Math.min(1, base * a));
  return 'rgba(' + Math.round(p[0]) + ',' + Math.round(p[1]) + ',' + Math.round(p[2]) + ',' + al.toFixed(3) + ')';
}
function cssRgb(color){
  var m = String(color || '').match(/rgba?\(([^)]+)\)/);
  if(!m) return color || '#2d2d2d';
  var p = m[1].split(',').map(function(x){ return Math.round(parseFloat(x)); });
  return 'rgb(' + p[0] + ',' + p[1] + ',' + p[2] + ')';
}

/* ============================================================
   JSXGraph 懒加载
   ============================================================ */
function ensureJxg(){
  if(window.JXG) return Promise.resolve(window.JXG);
  if(loadPromise) return loadPromise;
  loadPromise = new Promise(function(resolve, reject){
    var s = document.createElement('script');
    s.src = 'lib/whiteboard/jsxgraph/jsxgraphcore.js';
    s.async = true;
    s.onload = function(){
      if(window.JXG) resolve(window.JXG);
      else { loadPromise = null; reject(new Error('绘图引擎加载失败')); }
    };
    s.onerror = function(){ loadPromise = null; reject(new Error('绘图引擎加载失败，请检查 lib/whiteboard/jsxgraph 是否完整')); };
    document.head.appendChild(s);
  });
  return loadPromise;
}

/* ============================================================
   函数列表（复合函数）
   ============================================================ */
function nextRowName(){
  for(var i = 0; i < ROW_NAMES.length; i++){
    var nm = ROW_NAMES[i];
    if(!findRow(nm)) return nm;
  }
  return '';
}
function nextRowColor(){
  var used = rows.map(function(r){ return r.color; });
  for(var i = 0; i < PALETTE.length; i++) if(used.indexOf(PALETTE[i]) < 0) return PALETTE[i];
  return PALETTE[rows.length % PALETTE.length];
}
function reachesSelf(startName){
  var seen = {};
  function dfs(name){
    var r = findRow(name);
    if(!r || !r.calls) return false;
    for(var i = 0; i < r.calls.length; i++){
      var c = r.calls[i];
      if(c === startName) return true;
      if(seen[c]) continue;
      seen[c] = 1;
      if(dfs(c)) return true;
    }
    return false;
  }
  return dfs(startName);
}
function validateRows(){
  rows.forEach(function(r){ r.compiled = null; r.error = ''; r.calls = []; });
  rows.forEach(function(r){
    var src = String(r.expr || '').trim();
    if(!src) return;
    try{
      r.compiled = compileExpr(src);
      r.calls = r.compiled.calls || [];
    }catch(e){
      r.error = e.message || '表达式有误';
    }
  });
  rows.forEach(function(r){
    if(r.error || !r.compiled) return;
    for(var i = 0; i < r.calls.length; i++){
      var c = r.calls[i];
      var t = findRow(c);
      if(!t || !String(t.expr || '').trim()){ r.error = '函数 ' + c + '(x) 还没有定义'; return; }
    }
  });
  for(var pass = 0; pass < rows.length + 2; pass++){
    var changed = false;
    rows.forEach(function(r){
      if(r.error || !r.compiled) return;
      for(var i = 0; i < r.calls.length; i++){
        var t = findRow(r.calls[i]);
        if(t && t.error){ r.error = '依赖的 ' + t.id + '(x) 有误'; changed = true; break; }
      }
      if(!r.error && reachesSelf(r.id)){ r.error = '函数循环引用了自己'; changed = true; }
    });
    if(!changed) break;
  }
}
function evalRow(name, x, stack){
  if(stack[name]) throw new Error('cycle');
  var r = findRow(name);
  if(!r || !r.compiled) throw new Error('undefined');
  stack[name] = 1;
  try{
    return r.compiled.eval(x, {
      a: params.a, b: params.b, c: params.c,
      call: function(n, v){ return evalRow(n, v, stack); }
    });
  } finally {
    delete stack[name];
  }
}

/* ============================================================
   LaTeX 公式排版（本地 MathJax，和题目区同一套 tex-svg）
   ============================================================ */
var mathCache = {};
function mathHtml(tex){
  if(!tex) return '';
  if(mathCache[tex] != null) return mathCache[tex];
  var html = '';
  try{
    if(window.MathJax && typeof MathJax.tex2svg === 'function'){
      var node = MathJax.tex2svg(tex, { display:false });
      var box = node.querySelector('mjx-container') || node;
      var assist = box.querySelectorAll('mjx-assistive-mml');
      for(var i = 0; i < assist.length; i++) assist[i].remove();
      html = box.outerHTML || '';
    }
  }catch(e){ html = ''; }
  if(!html) html = '';
  if(Object.keys(mathCache).length > 260) mathCache = {};
  mathCache[tex] = html;
  return html;
}
function rowTex(r){
  if(!r.compiled || r.error) return '';
  try{ return r.compiled.tex(); }catch(e){ return ''; }
}
function paintRowMath(){
  if(!fnListEl) return;
  rows.forEach(function(r){
    var el = fnListEl.querySelector('[data-math="' + r.id + '"]');
    if(!el) return;
    var tex = rowTex(r);
    var html = tex ? mathHtml(tex) : '';
    if(html){
      if(el.dataset.tex !== tex){
        el.innerHTML = html;
        el.dataset.tex = tex;
      }
      el.classList.remove('is-raw');
    } else {
      el.dataset.tex = '';
      el.innerHTML = '';
      el.textContent = String(r.expr || '').trim() || '（还没输入）';
      el.classList.add('is-raw');
    }
  });
}

/* ============================================================
   函数列表（复合函数）：观看模式用 LaTeX 排版，点击进入编辑
   ============================================================ */
function rowEl(id){ return fnListEl ? fnListEl.querySelector('.gs-fn-row[data-row="' + id + '"]') : null; }
function inputFor(id){ return fnListEl ? fnListEl.querySelector('.gs-fn-input[data-row="' + id + '"]') : null; }

function rowHtml(r){
  return '<div class="gs-fn-row" data-row="' + r.id + '">' +
    '<div class="gs-fn-line">' +
      '<span class="gs-fn-dot" style="background:' + r.color + '"></span>' +
      '<button type="button" class="gs-fn-view" data-edit="' + r.id + '" title="点击编辑 ' + r.id + '(x)">' +
        '<span class="gs-fn-name">' + r.id + '(x) =</span>' +
        '<span class="gs-fn-math gs-math" data-math="' + r.id + '"></span>' +
      '</button>' +
      '<button type="button" class="gs-icon-btn" data-vis="' + r.id + '" title="显示 / 隐藏这条曲线" aria-label="显示或隐藏 ' + r.id + '(x)"><i class="fas ' + (r.visible ? 'fa-eye' : 'fa-eye-slash') + '"></i></button>' +
      '<button type="button" class="gs-icon-btn" data-del="' + r.id + '" title="删除 ' + r.id + '(x)" aria-label="删除 ' + r.id + '(x)"><i class="fas fa-xmark"></i></button>' +
    '</div>' +
    '<div class="gs-fn-edit">' +
      '<span class="gs-fn-name">' + r.id + '(x) =</span>' +
      '<input class="gs-fn-input" data-row="' + r.id + '" type="text" inputmode="none" spellcheck="false" autocomplete="off" autocapitalize="off" placeholder="例如 x^2 或 sin(x)" aria-label="' + r.id + '(x) 的表达式" value="' + esc(r.expr) + '">' +
    '</div>' +
    '<div class="gs-fn-err"></div>' +
  '</div>';
}
function flushFunctions(){
  if(fnTimer){ clearTimeout(fnTimer); fnTimer = 0; }
  validateRows();
  applyRowStates();
  paintRowMath();
  updateParamsPanel();
  scheduleSync(0);
}
function renderFunctionList(){
  if(!fnListEl) return;
  fnListEl.innerHTML = rows.map(rowHtml).join('');
  fnListEl.querySelectorAll('.gs-fn-view').forEach(function(btn){
    btn.addEventListener('click', function(){
      var id = btn.dataset.edit;
      setEditing(id, { caret:'end' });
    });
  });
  fnListEl.querySelectorAll('.gs-fn-input').forEach(function(inp){
    inp.addEventListener('focus', function(){
      if(editingId !== inp.dataset.row) setEditing(inp.dataset.row, { focus:false });
    });
    inp.addEventListener('input', function(){
      var r = findRow(inp.dataset.row);
      if(!r) return;
      r.expr = inp.value;
      updatePreview();
      if(fnTimer) clearTimeout(fnTimer);
      fnTimer = setTimeout(function(){ fnTimer = 0; flushFunctions(); }, 160);
    });
    inp.addEventListener('keydown', function(e){
      if(e.key === 'Enter'){
        e.preventDefault();
        flushFunctions();
        exitEditing();
      }
    });
    inp.addEventListener('blur', function(){
      var id = inp.dataset.row;
      setTimeout(function(){
        if(editingId === id && document.activeElement !== inp){
          var r = findRow(id);
          if(r) r.expr = inp.value;
          flushFunctions();
          editingId = null;
          var rel = rowEl(id);
          if(rel) rel.classList.remove('editing');
          updateRefs();
          updatePreview();
        }
      }, 0);
    });
  });
  fnListEl.querySelectorAll('[data-vis]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var r = findRow(btn.dataset.vis);
      if(!r) return;
      r.visible = !r.visible;
      applyRowStates();
      scheduleSync(0);
    });
  });
  fnListEl.querySelectorAll('[data-del]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var id = btn.dataset.del;
      if(editingId === id) editingId = null;
      rows = rows.filter(function(r){ return r.id !== id; });
      paramsKey = null;
      renderFunctionList();
      flushFunctions();
    });
  });
  if(editingId && findRow(editingId)){
    var rel = rowEl(editingId);
    if(rel) rel.classList.add('editing');
  } else {
    editingId = null;
  }
  applyRowStates();
  paintRowMath();
  updateAddBtn();
  updateRefs();
  updatePreview();
}
function updateAddBtn(){
  var btn = root && root.querySelector('#gs-add-fn');
  if(btn) btn.disabled = rows.length >= 8;
}
function applyRowStates(){
  if(!fnListEl) return;
  rows.forEach(function(r){
    var el = rowEl(r.id);
    if(!el) return;
    el.classList.toggle('has-error', !!r.error);
    el.classList.toggle('is-hidden', !r.visible);
    el.classList.toggle('editing', editingId === r.id);
    var errNode = el.querySelector('.gs-fn-err');
    if(errNode) errNode.textContent = r.error || '';
    var eye = el.querySelector('[data-vis]');
    if(eye){
      eye.innerHTML = '<i class="fas ' + (r.visible ? 'fa-eye' : 'fa-eye-slash') + '"></i>';
      eye.title = r.visible ? '隐藏这条曲线' : '显示这条曲线';
      eye.setAttribute('aria-pressed', r.visible ? 'true' : 'false');
    }
  });
}
/* 节流：拖动滑块 / 连续输入时每 30ms 更新一次，不让重绘排队 */
function scheduleSync(ms){
  if(syncTimer) return;
  syncTimer = setTimeout(function(){ syncTimer = 0; syncGraphs(); }, ms == null ? 40 : ms);
}
function rebuildFunctions(){
  validateRows();
  applyRowStates();
  paintRowMath();
  updateParamsPanel();
  scheduleSync(0);
}

/* ============================================================
   编辑态 / 公式预览 / 数学键盘
   ============================================================ */
function exitEditing(){
  var id = editingId;
  if(!id) return;
  var inp = inputFor(id), r = findRow(id);
  if(inp && r) r.expr = inp.value;
  editingId = null;
  flushFunctions();
  var rel = rowEl(id);
  if(rel) rel.classList.remove('editing');
  if(inp){ try{ inp.blur(); }catch(e){} }
  updateRefs();
  updatePreview();
}
function setEditing(id, opts){
  opts = opts || {};
  if(editingId && editingId !== id){
    var prev = findRow(editingId), pinp = inputFor(editingId);
    if(prev && pinp) prev.expr = pinp.value;
    var prow = rowEl(editingId);
    if(prow) prow.classList.remove('editing');
  }
  editingId = id;
  if(id){
    var rel = rowEl(id);
    if(rel) rel.classList.add('editing');
    var inp = inputFor(id);
    if(rel){
      try{ rel.scrollIntoView({ block:'nearest' }); }catch(e){}
    }
    if(inp){
      if(opts.focus !== false){
        try{ inp.focus({ preventScroll:true }); }catch(e){ try{ inp.focus(); }catch(e2){} }
      }
      if(opts.caret === 'end'){
        try{ inp.setSelectionRange(inp.value.length, inp.value.length); }catch(e){}
      } else if(opts.caret === 'select'){
        try{ inp.select(); }catch(e){}
      }
    }
  }
  updateRefs();
  updatePreview();
}
function updatePreview(){
  if(!liveEl) return;
  var head = liveEl.querySelector('.gs-live-head');
  var box = liveEl.querySelector('.gs-live-math');
  if(!box) return;
  var r = editingId ? findRow(editingId) : (rows.filter(function(x){ return x.visible && String(x.expr || '').trim(); })[0] || rows[0]);
  if(!r){
    box.innerHTML = '';
    return;
  }
  var inpNow = editingId ? inputFor(editingId) : null;
  var src = inpNow ? inpNow.value : r.expr;
  if(head){
    head.innerHTML = '<span class="gs-live-title">公式预览</span>' +
      '<span class="gs-live-tag' + (editingId ? ' on' : '') + '">' + (editingId ? '正在编辑 ' : '当前 ') + r.id + '(x)</span>';
  }
  if(!String(src || '').trim()){
    box.innerHTML = '<span class="gs-live-hint">点上方公式编辑，或直接点下方键盘输入：<code>x^2</code>、<code>sin(x)</code>、<code>a*x+b</code></span>';
    return;
  }
  try{
    var c = compileExpr(src);
    var html = mathHtml(r.id + '\\left(x\\right)=' + c.tex());
    if(html) box.innerHTML = '<span class="gs-math">' + html + '</span>';
    else box.innerHTML = '<span class="gs-live-raw">' + esc(r.id + '(x) = ' + src) + '</span>';
  }catch(e){
    box.innerHTML = '<span class="gs-live-err"><i class="fas fa-circle-exclamation"></i>' + esc(e.message || '表达式有误') + '</span>';
  }
}

var KB_ROWS = [
  [ { t:'sin', fn:'sin', cls:'fn', title:'正弦 sin(x)' },
    { t:'cos', fn:'cos', cls:'fn', title:'余弦 cos(x)' },
    { t:'tan', fn:'tan', cls:'fn', title:'正切 tan(x)' },
    { t:'ln',  fn:'ln',  cls:'fn', title:'自然对数 ln(x)' },
    { t:'√',   fn:'sqrt', cls:'fn', title:'平方根 √x，插入 sqrt(x)' },
    { t:'|x|', fn:'abs', cls:'fn', title:'绝对值，插入 abs(x)' } ],
  [ { t:'7', ins:'7' }, { t:'8', ins:'8' }, { t:'9', ins:'9' },
    { t:'(', ins:'(', cls:'op', title:'左括号（函数键会自动补右括号）' },
    { t:')', ins:')', cls:'op', title:'右括号' },
    { t:'⌫', act:'back', cls:'act', title:'退格：删掉光标前的内容' } ],
  [ { t:'4', ins:'4' }, { t:'5', ins:'5' }, { t:'6', ins:'6' },
    { t:'×', ins:'*', cls:'op', title:'乘号 *' },
    { t:'÷', ins:'/', cls:'op', title:'除号 /（自动排成分数）' },
    { t:'x²', ins:'^2', cls:'op', title:'平方：在光标处输入 ^2' } ],
  [ { t:'1', ins:'1' }, { t:'2', ins:'2' }, { t:'3', ins:'3' },
    { t:'+', ins:'+', cls:'op', title:'加号' },
    { t:'−', ins:'-', cls:'op', title:'减号 / 负号' },
    { t:'^', ins:'^', cls:'op', title:'乘方：x^3 表示 x 的 3 次方' } ],
  [ { t:'0', ins:'0' }, { t:'.', ins:'.' },
    { t:'x', ins:'x', cls:'var', title:'自变量 x' },
    { t:'a', ins:'a', cls:'var', title:'参数 a（输入后自动出现滑块）' },
    { t:'b', ins:'b', cls:'var', title:'参数 b（自动出现滑块）' },
    { t:'c', ins:'c', cls:'var', title:'参数 c（自动出现滑块）' } ],
  [ { t:'清空', act:'clear', cls:'act wide', title:'清空当前表达式' },
    { t:'←', act:'left', cls:'act', title:'光标左移' },
    { t:'→', act:'right', cls:'act', title:'光标右移' },
    { t:'π', ins:'pi', cls:'const', title:'圆周率 π' },
    { t:'e', ins:'e', cls:'const', title:'自然常数 e' },
    { t:'完成', act:'done', cls:'act done', title:'确认当前表达式（等同按回车）' } ]
];

function buildKeyboard(){
  if(!kbEl) return;
  kbEl.innerHTML = KB_ROWS.map(function(row){
    return row.map(function(k){
      var cls = 'gs-key' + (k.cls ? ' ' + k.cls : '');
      var attr = '';
      if(k.fn) attr += ' data-fn="' + k.fn + '"';
      if(k.ins != null) attr += ' data-ins="' + JT.escape(k.ins) + '"';
      if(k.act) attr += ' data-act="' + k.act + '"';
      var title = k.title || k.t;
      return '<button type="button" class="' + cls + '"' + attr + ' title="' + JT.escape(title) + '" aria-label="' + JT.escape(title) + '">' + k.t + '</button>';
    }).join('');
  }).join('');
  kbEl.querySelectorAll('.gs-key').forEach(function(b){
    b.addEventListener('pointerdown', function(e){
      e.preventDefault();       /* 保持输入框焦点，不收起键盘 */
      e.stopPropagation();
      kbAction(b);
    });
    b.addEventListener('keydown', function(e){
      if(e.key === 'Enter' || e.key === ' '){ e.preventDefault(); kbAction(b); }
    });
  });
}
function updateRefs(){
  if(!kbRefsEl) return;
  var tip = kbRefsEl.parentNode ? kbRefsEl.parentNode.querySelector('.gs-kb-tip') : null;
  /* 只有正在编辑某个函数时才显示「引用函数」快捷块，平时不占高度 */
  var others = editingId ? rows.filter(function(r){ return r.id !== editingId; }) : [];
  if(!others.length){
    kbRefsEl.hidden = true;
    kbRefsEl.innerHTML = '';
    if(tip) tip.hidden = false;
    return;
  }
  kbRefsEl.hidden = false;
  if(tip) tip.hidden = true;
  kbRefsEl.innerHTML = '<span class="gs-kb-refs-label">引用</span>' + others.map(function(r){
    return '<button type="button" class="gs-kb-ref" data-ref="' + r.id + '" title="把 ' + r.id + '(x) 插到光标处；先选中一段再点，会把这段包进 ' + r.id + '( )">' + r.id + '(x)</button>';
  }).join('');
  kbRefsEl.querySelectorAll('[data-ref]').forEach(function(b){
    b.addEventListener('pointerdown', function(e){
      e.preventDefault();
      e.stopPropagation();
      kbInsertWrap(b.dataset.ref);
    });
  });
}
function kbSync(inp){
  if(!inp) return;
  var r = findRow(editingId);
  if(r) r.expr = inp.value;
  updatePreview();
  if(fnTimer) clearTimeout(fnTimer);
  fnTimer = setTimeout(function(){ fnTimer = 0; flushFunctions(); }, 160);
}
function kbEnsureInput(){
  if(editingId){
    var cur = inputFor(editingId);
    if(cur){
      if(document.activeElement !== cur){
        try{ cur.focus({ preventScroll:true }); }catch(e){}
      }
      return cur;
    }
    editingId = null;
  }
  var target = rows.filter(function(r){ return r.visible; })[0] || rows[0];
  if(!target) return null;
  setEditing(target.id, { caret:'end' });
  var inp = inputFor(target.id);
  if(inp){
    try{ inp.focus({ preventScroll:true }); }catch(e){}
    try{ inp.setSelectionRange(inp.value.length, inp.value.length); }catch(e){}
  }
  return inp;
}
function kbSetCaret(inp, pos){
  try{ inp.setSelectionRange(pos, pos); }catch(e){}
}
function kbInsertRaw(text){
  var inp = kbEnsureInput();
  if(!inp) return;
  var s = inp.selectionStart, e = inp.selectionEnd;
  if(s == null) s = e = inp.value.length;
  inp.value = inp.value.slice(0, s) + text + inp.value.slice(e);
  kbSetCaret(inp, s + text.length);
  kbSync(inp);
}
function kbInsertWrap(name){
  var inp = kbEnsureInput();
  if(!inp) return;
  var s = inp.selectionStart, e = inp.selectionEnd;
  if(s == null) s = e = inp.value.length;
  var sel = inp.value.slice(s, e);
  var ins = name + '(' + sel + ')';
  inp.value = inp.value.slice(0, s) + ins + inp.value.slice(e);
  kbSetCaret(inp, sel ? s + ins.length : s + name.length + 1);
  kbSync(inp);
}
function kbBackspace(){
  var inp = kbEnsureInput();
  if(!inp) return;
  var s = inp.selectionStart, e = inp.selectionEnd;
  if(s == null) s = e = inp.value.length;
  if(s !== e){
    inp.value = inp.value.slice(0, s) + inp.value.slice(e);
    kbSetCaret(inp, s);
    kbSync(inp);
    return;
  }
  if(s <= 0) return;
  var head = inp.value.slice(0, s), tail = inp.value.slice(e);
  var m = head.match(/(sin|cos|tan|ln|sqrt|abs)\($/);
  var cut = m ? m[0].length : 1;
  /* 删函数名时连光标后紧挨的那一个右括号一起删掉，避免留下孤零零的 ) */
  if(m && tail.charAt(0) === ')') tail = tail.slice(1);
  inp.value = head.slice(0, s - cut) + tail;
  kbSetCaret(inp, s - cut);
  kbSync(inp);
}
function kbMove(delta){
  var inp = kbEnsureInput();
  if(!inp) return;
  var s = inp.selectionStart, e = inp.selectionEnd;
  if(s == null) s = e = inp.value.length;
  var p = Math.max(0, Math.min(inp.value.length, (delta < 0 ? s : e) + delta));
  kbSetCaret(inp, p);
}
function kbAction(btn){
  if(btn.dataset.fn){ kbInsertWrap(btn.dataset.fn); return; }
  if(btn.dataset.ins != null){ kbInsertRaw(btn.dataset.ins); return; }
  var act = btn.dataset.act;
  if(act === 'back'){ kbBackspace(); return; }
  if(act === 'clear'){
    var inp = kbEnsureInput();
    if(inp){ inp.value = ''; kbSetCaret(inp, 0); kbSync(inp); }
    return;
  }
  if(act === 'left'){ kbMove(-1); return; }
  if(act === 'right'){ kbMove(1); return; }
  if(act === 'done'){ flushFunctions(); exitEditing(); return; }
}

/* ============================================================
   参数滑块：与题目字号滑块同一套纸感造型（JT.paramSlider）
   ============================================================ */
function updateParamsPanel(){
  if(!paramsEl) return;
  var need = [];
  ['a', 'b', 'c'].forEach(function(k){
    if(rows.some(function(r){ return r.compiled && r.compiled.vars.indexOf(k) >= 0; })) need.push(k);
  });
  var key = need.join(',');
  if(key === paramsKey){
    need.forEach(function(k){
      var b = paramsEl.querySelector('[data-pv="' + k + '"]');
      if(b) b.textContent = fmtParam(params[k]);
      var cv = paramsEl.querySelector('canvas[data-canvas="' + k + '"]');
      if(cv && cv._slider && Math.abs(cv._slider.value - params[k]) > 1e-6) cv._slider.value = params[k];
    });
    return;
  }
  paramsKey = key;
  if(!need.length){
    paramsEl.hidden = true;
    paramsEl.innerHTML = '';
    return;
  }
  paramsEl.hidden = false;
  paramsEl.innerHTML = '<div class="gs-params-head"><span>参数滑块</span><span class="gs-params-tip">拖动即可实时改变图像</span></div>' +
    need.map(function(k){
      return '<div class="gs-param" data-param="' + k + '">' +
        '<span class="gs-param-label"><b class="gs-param-k">' + k + '</b><span>=</span><b data-pv="' + k + '">' + fmtParam(params[k]) + '</b></span>' +
        '<canvas class="gs-param-cv" data-canvas="' + k + '" aria-label="参数 ' + k + '"></canvas>' +
      '</div>';
    }).join('');
  paramsEl.querySelectorAll('canvas[data-canvas]').forEach(function(cv){
    var k = cv.dataset.canvas;
    var slider = JT.paramSlider.mount(cv, {
      min: -5, max: 5, step: 0.1, value: params[k],
      label: '参数 ' + k,
      format: function(v){ return k + ' = ' + fmtParam(v); },
      onInput: function(v){
        params[k] = v;
        var b = paramsEl.querySelector('[data-pv="' + k + '"]');
        if(b) b.textContent = fmtParam(v);
        scheduleSync(30);
      }
    });
    cv._slider = slider;
  });
}
function syncGraphs(){
  if(!jxgBoard || !window.JXG) return;
  graphEls.forEach(function(el){ try{ jxgBoard.removeObject(el); }catch(e){} });
  graphEls = [];
  rows.forEach(function(r){
    if(!r.compiled || r.error || !r.visible || !String(r.expr || '').trim()) return;
    try{
      var curve = jxgBoard.create('functiongraph', [function(x){
        try{
          var y = evalRow(r.id, x, {});
          return (typeof y === 'number' && isFinite(y)) ? y : NaN;
        }catch(e){ return NaN; }
      }], {
        strokeColor: r.color,
        strokeWidth: 2.5,
        highlight: false,
        fixed: true,
        withLabel: false,
        label: { visible:false }
      });
      graphEls.push(curve);
    }catch(e){}
  });
}

/* ============================================================
   JSXGraph 画板 & 几何工具
   ============================================================ */
function initBoard(){
  if(jxgBoard || !window.JXG || !planeEl) return;
  JXG = window.JXG;
  jxgBoard = JXG.JSXGraph.initBoard('gs-plane', {
    boundingbox: [-8, 5, 8, -5],
    axis: true,
    grid: true,
    showCopyright: false,
    showNavigation: false,
    showInfobox: false,
    keepAspectRatio: true,
    backgroundColor: '#fdfbf7',
    pan: { enabled:true, needShift:false },
    zoom: { enabled:true, wheel:true, needShift:false, factorX:1.18, factorY:1.18 }
  });
  try{
    jxgBoard.objectsList.forEach(function(o){
      if(!o) return;
      try{
        if(o.elType === 'grid') o.setAttribute({ strokeColor:'#eae4d8', strokeWidth:1 });
        else if(o.elType === 'axis') o.setAttribute({ strokeColor:'#9a9488', strokeWidth:1.2 });
        else if(o.elType === 'ticks') o.setAttribute({ strokeColor:'#9a9488' });
      }catch(e){}
    });
    jxgBoard.update();
  }catch(e){}
}

function nextPointName(){
  var used = {};
  if(jxgBoard){
    jxgBoard.objectsList.forEach(function(o){
      if(o && o.name && ['point','midpoint','intersection','glider'].indexOf(o.elType) >= 0) used[o.name] = 1;
    });
  }
  for(var i = 0; i < 26; i++){
    var nm = String.fromCharCode(65 + i);
    if(!used[nm]) return nm;
  }
  return 'P' + (jxgBoard ? jxgBoard.objectsList.length : 1);
}
function makePoint(coords, color){
  var nm = nextPointName();
  return jxgBoard.create('point', coords, {
    name: nm,
    size: 3,
    fillColor: color || '#2d5da1',
    strokeColor: color || '#2d5da1',
    highlightFillColor: '#ff4d4d',
    highlightStrokeColor: '#ff4d4d',
    label: { fontSize: 14, strokeColor:'#2d2d2d' }
  });
}
function makeDerivedPoint(type, args, color){
  return jxgBoard.create(type, args, {
    name: nextPointName(),
    size: 3,
    fillColor: color || '#2d5da1',
    strokeColor: color || '#2d5da1',
    highlightFillColor: '#ff4d4d',
    highlightStrokeColor: '#ff4d4d',
    label: { fontSize: 14, strokeColor:'#2d2d2d' }
  });
}
function geoLineStyle(){
  return { strokeColor:'#2d2d2d', strokeWidth:2, highlightStrokeColor:'#2d5da1', highlightStrokeWidth:2.5, fixed:true, withLabel:false, label:{ visible:false } };
}
function geoCircleStyle(){
  return { strokeColor:'#2d2d2d', strokeWidth:2, fillColor:'#2d5da1', fillOpacity:0.08, highlightStrokeColor:'#2d5da1', fixed:true, withLabel:false, label:{ visible:false } };
}
function geoPolygonStyle(){
  return {
    fillColor:'#2d5da1', fillOpacity:0.12, fixed:true,
    borders: { strokeColor:'#2d2d2d', strokeWidth:2, highlightStrokeColor:'#2d5da1', highlightStrokeWidth:2.5, fixed:true, withLabel:false, label:{visible:false} }
  };
}

function userCoords(ev){
  try{
    var c = jxgBoard.getUsrCoordsOfMouse(ev);
    if(c && isFinite(c[0]) && isFinite(c[1])) return c;
  }catch(e){}
  /* fallback：用画板包围盒 + 容器像素换算 */
  try{
    var r = planeEl.getBoundingClientRect();
    var bb = jxgBoard.getBoundingBox();
    var px = (ev.clientX - r.left) / r.width, py = (ev.clientY - r.top) / r.height;
    return [bb[0] + (bb[2] - bb[0]) * px, bb[1] - (bb[1] - bb[3]) * py];
  }catch(e){ return null; }
}
function objsUnder(ev){
  try{
    var list = jxgBoard.getAllObjectsUnderMouse(ev) || [];
    return list.filter(function(o){ return o && (!o.visPropCalc || o.visPropCalc.visible !== false); });
  }catch(e){ return []; }
}
function pointNear(ev){
  var objs = objsUnder(ev);
  for(var i = objs.length - 1; i >= 0; i--){
    var o = objs[i];
    if(['point','midpoint','intersection','glider'].indexOf(o.elType) >= 0) return o;
  }
  return null;
}
function objectNear(ev, types, excludeIds){
  var objs = objsUnder(ev);
  for(var i = objs.length - 1; i >= 0; i--){
    var o = objs[i];
    if(types.indexOf(o.elType) >= 0 && (!excludeIds || !excludeIds[o.id])) return o;
  }
  return null;
}
function getOrCreatePoint(ev){
  var p = pointNear(ev);
  if(p) return p;
  var c = userCoords(ev);
  if(!c) return null;
  return makePoint(c);
}
function createTwoPointShape(kind, p1, p2){
  try{
    if(kind === 'segment') jxgBoard.create('segment', [p1, p2], geoLineStyle());
    else if(kind === 'line') jxgBoard.create('line', [p1, p2], geoLineStyle());
    else if(kind === 'circle') jxgBoard.create('circle', [p1, p2], geoCircleStyle());
    else if(kind === 'midpoint') makeDerivedPoint('midpoint', [p1, p2], '#3f9d5a');
  }catch(e){ setStatus('创建失败：' + e.message); }
}
function removeElementEl(el){
  if(!el) return;
  try{ jxgBoard.removeObject(el); }catch(e){}
}
function updatePolyPreview(){
  removeElementEl(polyPreview);
  polyPreview = null;
  if(polyPts.length >= 2){
    try{
      polyPreview = jxgBoard.create('polyline', polyPts.slice(), {
        strokeColor:'#2d5da1', strokeWidth:2, dash:2, fixed:true, highlight:false, withLabel:false, label:{visible:false}
      });
    }catch(e){}
  }
}
function finishPolygon(){
  if(polyPts.length < 3){ setStatus('至少点 3 个顶点才能组成多边形'); return; }
  removeElementEl(polyPreview); polyPreview = null;
  var pts = polyPts.slice();
  polyPts = [];
  try{
    jxgBoard.create('polygon', pts, geoPolygonStyle());
  }catch(e){
    setStatus('创建多边形失败：' + e.message);
  }
  updateGeoUI();
}
function cancelPending(keepPoints){
  removeElementEl(polyPreview); polyPreview = null;
  pendingPts = [];
  pendingObjs = [];
  polyPts = [];
  updateGeoUI();
}
function clearGeometry(){
  if(!jxgBoard) return;
  cancelPending();
  var geoTypes = { point:1, midpoint:1, intersection:1, glider:1, segment:1, line:1, circle:1, ellipse:1, polygon:1, polyline:1, perpendicular:1, parallel:1, parabola:1, hyperbola:1, angle:1 };
  var list = jxgBoard.objectsList.slice();
  list.forEach(function(o){
    if(o && geoTypes[o.elType] && jxgBoard.objects[o.id]){
      try{ jxgBoard.removeObject(o); }catch(e){}
    }
  });
  updateGeoUI();
}
function setStatus(msg){
  if(statusEl) statusEl.textContent = msg || '';
}
function geoStatus(){
  if(tool === 'segment' || tool === 'line' || tool === 'circle' || tool === 'midpoint'){
    if(pendingPts.length === 1){
      return '第 1 步完成 · 第 2 步：' + (tool === 'circle' ? '点圆周上一点（或已有点）确定半径' : '再点第二个点（或空白处新建点）');
    }
  }
  if(tool === 'polygon' && polyPts.length >= 1){
    return '已点 ' + polyPts.length + ' 个顶点' + (polyPts.length >= 3 ? '，点「完成多边形」闭合（或继续加点）' : '，继续点下一个顶点（至少 3 个）');
  }
  if((tool === 'perp' || tool === 'parallel') && pendingObjs.length === 1){
    return '第 1 步完成 · 第 2 步：再点一个点（或空白处新建点）';
  }
  if(tool === 'intersect' && pendingObjs.length === 1) return '第 1 步完成 · 第 2 步：再点第二个相交的对象';
  return TOOL_HINT[tool] || '';
}
function updateGeoUI(){
  if(toolsEl){
    toolsEl.querySelectorAll('.gs-tool').forEach(function(b){
      b.classList.toggle('on', b.dataset.tool === tool);
    });
  }
  var fin = root && root.querySelector('#gs-poly-finish');
  if(fin) fin.hidden = !(tool === 'polygon' && polyPts.length >= 3);
  setStatus(geoStatus());
}
function handleToolClick(ev){
  if(!jxgBoard || !root) return;
  try{
    if(tool === 'point'){
      if(pointNear(ev)){ updateGeoUI(); return; }
      var c = userCoords(ev);
      if(c) makePoint(c);
      updateGeoUI();
      return;
    }
    if(tool === 'segment' || tool === 'line' || tool === 'circle' || tool === 'midpoint'){
      var p = getOrCreatePoint(ev);
      if(!p) return;
      pendingPts.push(p);
      if(pendingPts.length === 2){
        createTwoPointShape(tool, pendingPts[0], pendingPts[1]);
        pendingPts = [];
      }
      updateGeoUI();
      return;
    }
    if(tool === 'polygon'){
      var pp = getOrCreatePoint(ev);
      if(!pp) return;
      if(polyPts.length && polyPts[polyPts.length - 1] === pp) return;
      polyPts.push(pp);
      updatePolyPreview();
      updateGeoUI();
      return;
    }
    if(tool === 'perp' || tool === 'parallel'){
      if(pendingObjs.length === 0){
        var lo = objectNear(ev, ['line','segment']);
        if(!lo){ setStatus('先点一条直线或线段'); return; }
        pendingObjs.push(lo);
        updateGeoUI();
        return;
      }
      var pt = getOrCreatePoint(ev);
      if(!pt) return;
      try{
        if(tool === 'perp') jxgBoard.create('perpendicular', [pendingObjs[0], pt], geoLineStyle());
        else jxgBoard.create('parallel', [pendingObjs[0], pt], geoLineStyle());
      }catch(e){ setStatus('创建失败：' + e.message); }
      pendingObjs = [];
      updateGeoUI();
      return;
    }
    if(tool === 'intersect'){
      var exMap = {};
      pendingObjs.forEach(function(o){ exMap[o.id] = 1; });
      var obj = objectNear(ev, ['line','segment','circle','ellipse','functiongraph','curve'], exMap);
      if(!obj){ setStatus('点一个相交的对象（直线、圆、函数曲线等）'); return; }
      pendingObjs.push(obj);
      if(pendingObjs.length === 2){
        var o1 = pendingObjs[0], o2 = pendingObjs[1];
        pendingObjs = [];
        try{ makeDerivedPoint('intersection', [o1, o2], '#2d5da1'); }
        catch(e){ setStatus('这两个对象没有交点或暂不支持'); }
      }
      updateGeoUI();
      return;
    }
    if(tool === 'delete'){
      var objs = objsUnder(ev).filter(function(o){
        return ['point','midpoint','intersection','segment','line','circle','ellipse','polygon','polyline','perpendicular','parallel'].indexOf(o.elType) >= 0;
      });
      if(!objs.length){ setStatus('点一下要删除的图形或点'); return; }
      var ptsHit = objs.filter(function(o){ return ['point','midpoint','intersection','glider'].indexOf(o.elType) >= 0; });
      var target = ptsHit.length ? ptsHit[ptsHit.length - 1] : objs[objs.length - 1];
      /* 先删点（依赖它的线/圆会自动跟着删）；没点到点再删线/圆等 */
      removeElementEl(target);
      clearPendingSilent();
      updateGeoUI();
      return;
    }
  }catch(e){
    setStatus('操作失败：' + (e && e.message || e));
  }
}
function clearPendingSilent(){
  removeElementEl(polyPreview); polyPreview = null;
  pendingPts = []; pendingObjs = []; polyPts = [];
}

/* ============================================================
   从 JSXGraph 画板提取矢量（SVG 形状 + 文字标签）
   ============================================================ */
var DRAW_TYPES = {
  point:1, midpoint:1, intersection:1, glider:1, other:1,
  segment:1, line:1, circle:1, ellipse:1, polygon:1, polyline:1,
  functiongraph:1, curve:1, perpendicular:1, parallel:1,
  parabola:1, hyperbola:1, angle:1, nonreflexangle:1, sector:1, arc:1, circumcircle:1, circumcenter:1
};

function simplifyPath(points, eps){
  if(points.length < 3) return points.slice();
  function sqDist(p, a, b){
    var x = a.x, y = a.y, dx = b.x - x, dy = b.y - y;
    if(dx !== 0 || dy !== 0){
      var t = ((p.x - x) * dx + (p.y - y) * dy) / (dx * dx + dy * dy);
      if(t > 1){ x = b.x; y = b.y; }
      else if(t > 0){ x += dx * t; y += dy * t; }
    }
    dx = p.x - x; dy = p.y - y;
    return dx * dx + dy * dy;
  }
  var out = [points[0]];
  function step(first, last){
    var maxD = -1, idx = -1;
    for(var i = first + 1; i < last; i++){
      var d = sqDist(points[i], points[first], points[last]);
      if(d > maxD){ maxD = d; idx = i; }
    }
    if(maxD > eps * eps){
      if(idx - 1 > first) step(first, idx);
      out.push(points[idx]);
      if(idx + 1 < last) step(idx, last);
    }
  }
  step(0, points.length - 1);
  out.push(points[points.length - 1]);
  return out;
}
function clipSegToRectT(p1, p2, r, t0, t1){
  var dx = p2.x - p1.x, dy = p2.y - p1.y;
  function clip(p, q){
    if(Math.abs(p) < 1e-12) return q >= 0;
    var t = q / p;
    if(p < 0){ if(t > t1) return false; if(t > t0) t0 = t; }
    else { if(t < t0) return false; if(t < t1) t1 = t; }
    return true;
  }
  if(!clip(-dx, p1.x - r.x0)) return null;
  if(!clip(dx, r.x1 - p1.x)) return null;
  if(!clip(-dy, p1.y - r.y0)) return null;
  if(!clip(dy, r.y1 - p1.y)) return null;
  if(!isFinite(t0) || !isFinite(t1) || t0 > t1) return null;
  var nx = p2.x - p1.x, ny = p2.y - p1.y;
  return [{ x:p1.x + nx * t0, y:p1.y + ny * t0 }, { x:p1.x + nx * t1, y:p1.y + ny * t1 }];
}
function clipPathsRect(paths, r, closed){
  var out = [];
  var eps = 1e-6;
  paths.forEach(function(pts){
    if(pts.length < 2) return;
    var count = closed ? pts.length : pts.length - 1;
    var cur = null;
    for(var i = 1; i <= count; i++){
      var a0 = pts[i - 1], b0 = pts[i % pts.length];
      var seg = clipSegToRectT(a0, b0, r, 0, 1);
      if(!seg){ cur = null; continue; }
      var a = seg[0], b = seg[1];
      if(!cur){ cur = []; out.push(cur); cur.push(a); }
      else {
        var last = cur[cur.length - 1];
        if(Math.abs(last.x - a.x) > eps || Math.abs(last.y - a.y) > eps){ cur = []; out.push(cur); cur.push(a); }
      }
      cur.push(b);
      if(Math.abs(b.x - b0.x) > eps || Math.abs(b.y - b0.y) > eps) cur = null;
    }
  });
  return out.filter(function(p){ return p.length > 1; });
}
function rectContainsPath(pts, r){
  for(var i = 0; i < pts.length; i++){
    if(pts[i].x < r.x0 - 1e-6 || pts[i].x > r.x1 + 1e-6 || pts[i].y < r.y0 - 1e-6 || pts[i].y > r.y1 + 1e-6) return false;
  }
  return true;
}
function nodeVisible(node){
  if(!node || node.nodeType !== 1) return false;
  var cs = window.getComputedStyle(node);
  if(cs.display === 'none' || cs.visibility === 'hidden') return false;
  if(parseFloat(cs.opacity) <= 0.01) return false;
  return true;
}
function extractBoard(target){
  var containerRect = planeEl.getBoundingClientRect();
  var w = containerRect.width, h = containerRect.height;
  if(w < 10 || h < 10) return [];
  function toLocal(node, x, y){
    var m = node.getScreenCTM();
    if(!m) return null;
    var p = new DOMPoint(x, y).matrixTransform(m);
    return { x: p.x - containerRect.left, y: p.y - containerRect.top };
  }
  function styleOf(node){
    var cs = window.getComputedStyle(node);
    var sw = parseFloat(cs.strokeWidth) || 0;
    var so = parseFloat(cs.strokeOpacity); if(isNaN(so)) so = 1;
    var fo = parseFloat(cs.fillOpacity); if(isNaN(fo)) fo = 1;
    var op = parseFloat(cs.opacity); if(isNaN(op)) op = 1;
    var strokeOn = cs.stroke && cs.stroke !== 'none' && sw > 0 && so * op > 0.01;
    var fillOn = cs.fill && cs.fill !== 'none' && fo * op > 0.01;
    return {
      stroke: strokeOn ? withAlpha(cs.stroke, so * op) : null,
      fill: fillOn ? withAlpha(cs.fill, fo * op) : null,
      strokeWidth: sw
    };
  }
  function samplePolylinePath(node, d, rect){
    /* JSXGraph 函数曲线是 M/L 折线。按整条 path 的总长度采样时，x^3 这类在视口外
       延伸到极大 y 的曲线总长被视口外部分拉大，视口内只剩几个采样点 → 折线。
       这里先按视口裁剪每段折线，再按屏幕距离重采样，既平滑又快。 */
    if(!/^[\s0-9eE+.,MLZ-]+$/.test(d) || /[mlz]/.test(d)) return null;
    var tokens = d.match(/[MLZ]|-?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/g);
    if(!tokens || !tokens.length) return null;
    var paths = [], cur = null, lastPt = null;
    var cmd = '', curX = 0, curY = 0, startX = 0, startY = 0;
    var sawZ = false, subCount = 0;
    function pushSeg(ax, ay, bx, by){
      var a = toLocal(node, ax, ay), b = toLocal(node, bx, by);
      if(!a || !b){ cur = null; lastPt = null; return; }
      var seg = clipSegToRectT(a, b, rect, 0, 1);
      if(!seg){ cur = null; lastPt = null; return; }
      var p0 = seg[0], p1 = seg[1];
      if(!cur || !lastPt || Math.hypot(p0.x - lastPt.x, p0.y - lastPt.y) > 0.01){
        cur = [];
        paths.push(cur);
        cur.push({ x:p0.x, y:p0.y });
        lastPt = p0;
      }
      var dx = p1.x - p0.x, dy = p1.y - p0.y;
      var dist = Math.sqrt(dx * dx + dy * dy);
      if(dist < 0.01) return;
      var n = Math.max(1, Math.ceil(dist / 2.5));
      for(var k = 1; k <= n; k++){
        var t = k / n;
        var pt = { x:p0.x + dx * t, y:p0.y + dy * t };
        if(lastPt && Math.hypot(pt.x - lastPt.x, pt.y - lastPt.y) < 0.01) continue;
        cur.push(pt);
        lastPt = pt;
      }
    }
    var i = 0;
    while(i < tokens.length){
      var tk = tokens[i++];
      if(tk === 'M' || tk === 'L' || tk === 'Z'){
        cmd = tk;
        if(cmd === 'Z'){
          sawZ = true;
          pushSeg(curX, curY, startX, startY);
          cur = null; lastPt = null;
        }
        continue;
      }
      if(i >= tokens.length) return null;
      var x = parseFloat(tk), y = parseFloat(tokens[i++]);
      if(!isFinite(x) || !isFinite(y)) return null;
      if(cmd === 'M'){
        curX = startX = x; curY = startY = y;
        cur = null; lastPt = null;
        subCount++;
        cmd = 'L';
      } else if(cmd === 'L'){
        pushSeg(curX, curY, x, y);
        curX = x; curY = y;
      } else {
        return null;
      }
    }
    var simplified = paths.map(function(pp){ return simplifyPath(pp, 0.2); }).filter(function(pp){ return pp.length > 1; });
    if(!simplified.length) return null;
    return { paths:simplified, closed: sawZ && subCount === 1 && simplified.length === 1 };
  }
  function sampleNode(node, rect){
    var tag = node.tagName.toLowerCase();
    if(tag === 'line'){
      var l1 = toLocal(node, +node.getAttribute('x1') || 0, +node.getAttribute('y1') || 0);
      var l2 = toLocal(node, +node.getAttribute('x2') || 0, +node.getAttribute('y2') || 0);
      if(!l1 || !l2) return null;
      return { paths:[[l1, l2]], closed:false };
    }
    if(tag === 'polygon' || tag === 'polyline'){
      var attr = (node.getAttribute('points') || '').trim();
      if(!attr) return null;
      var nums = attr.split(/[\s,]+/).map(Number);
      var pts = [];
      for(var i = 0; i + 1 < nums.length; i += 2){
        var lp = toLocal(node, nums[i], nums[i + 1]);
        if(lp) pts.push(lp);
      }
      if(pts.length < 2) return null;
      return { paths:[pts], closed: tag === 'polygon' };
    }
    if(tag === 'ellipse' || tag === 'circle'){
      var cx = +node.getAttribute('cx') || 0, cy = +node.getAttribute('cy') || 0;
      var rx = tag === 'ellipse' ? (+node.getAttribute('rx') || 0) : (+node.getAttribute('r') || 0);
      var ry = tag === 'ellipse' ? (+node.getAttribute('ry') || 0) : rx;
      if(rx <= 0 || ry <= 0) return null;
      var ep = [];
      var N = 72;
      for(var k = 0; k < N; k++){
        var a = k / N * Math.PI * 2;
        var q = toLocal(node, cx + Math.cos(a) * rx, cy + Math.sin(a) * ry);
        if(q) ep.push(q);
      }
      if(ep.length < 3) return null;
      return { paths:[ep], closed:true };
    }
    if(tag === 'rect'){
      var x = +node.getAttribute('x') || 0, y = +node.getAttribute('y') || 0;
      var rw = +node.getAttribute('width') || 0, rh = +node.getAttribute('height') || 0;
      if(rw <= 0 || rh <= 0) return null;
      var rp = [toLocal(node, x, y), toLocal(node, x + rw, y), toLocal(node, x + rw, y + rh), toLocal(node, x, y + rh)].filter(Boolean);
      if(rp.length < 4) return null;
      return { paths:[rp], closed:true };
    }
    if(tag === 'path'){
      var dAttr = (node.getAttribute('d') || '').trim();
      if(!dAttr) return null;
      var polyGeo = samplePolylinePath(node, dAttr, rect);
      if(polyGeo) return polyGeo;
      var total = 0;
      try{ total = node.getTotalLength(); }catch(e){ return null; }
      if(!isFinite(total) || total < 0.5) return null;
      var step = Math.max(2.2, total / 2200);
      var count = Math.min(2400, Math.max(8, Math.ceil(total / step)));
      var raw = [], prev = null;
      for(var i = 0; i <= count; i++){
        var len = Math.min(total, i * total / count);
        var pt;
        try{ pt = node.getPointAtLength(len); }catch(e){ continue; }
        var lp2 = toLocal(node, pt.x, pt.y);
        if(!lp2) continue;
        if(prev && Math.hypot(lp2.x - prev.x, lp2.y - prev.y) > step * 2.4 + 4){
          raw.push(null);
        }
        raw.push(lp2);
        prev = lp2;
      }
      var parts = [], cur = null;
      raw.forEach(function(p){
        if(p === null){ cur = null; return; }
        if(!cur){ cur = []; parts.push(cur); }
        cur.push(p);
      });
      var closed = /z\s*$/i.test(dAttr) && parts.length === 1;
      var simplified = parts.map(function(pp){ return simplifyPath(pp, 0.45); }).filter(function(pp){ return pp.length > 1; });
      if(!simplified.length) return null;
      return { paths:simplified, closed:closed && simplified.length === 1 };
    }
    return null;
  }

  var els = [];
  var seenNodes = new Set();
  var localRect = { x0:0, y0:0, x1:w, y1:h };
  var mapX = function(x){ return target.x0 + (x / w) * target.w; };
  var mapY = function(y){ return target.y0 + (y / h) * target.h; };

  jxgBoard.objectsList.forEach(function(o){
    if(!o || !o.rendNode) return;
    if(!DRAW_TYPES[o.elType]) return;
    if(o.visPropCalc && o.visPropCalc.visible === false) return;
    if(o.visProp && o.visProp.visible === false) return;
    var node = o.rendNode;
    if(node.nodeType !== 1) return;
    if(typeof node.getTotalLength !== 'function') return;
    if(!nodeVisible(node)) return;
    if(seenNodes.has(node)) return;
    seenNodes.add(node);
    var geo = sampleNode(node, localRect);
    if(!geo || !geo.paths.length) return;
    var st = styleOf(node);
    if(!st.stroke && !st.fill) return;
    var allIn = geo.paths.every(function(p){ return rectContainsPath(p, localRect); });
    var clipped = allIn ? geo.paths : clipPathsRect(geo.paths, localRect, geo.closed);
    if(!clipped.length) return;
    var closed = geo.closed && allIn;
    var fillColor = allIn ? st.fill : null;
    var strokeColor = st.stroke;
    if(!strokeColor && !fillColor) return;
    var thickness = strokeColor ? Math.max(0.5, st.strokeWidth * target.w / w) : 0.02;
    var worldPaths = clipped.map(function(path){
      return path.map(function(p){ return { x:mapX(p.x), y:mapY(p.y) }; });
    });
    els.push({
      type: 'vec',
      color: strokeColor || cssRgb(st.fill),
      thickness: thickness,
      fill: fillColor,
      closed: closed,
      paths: worldPaths
    });
  });
  /* 填充块先画，描边与点后画 */
  els.sort(function(a, b){
    var af = (a.fill && a.thickness <= 0.1) ? 0 : 1;
    var bf = (b.fill && b.thickness <= 0.1) ? 0 : 1;
    return af - bf;
  });

  /* 点标签（HTML 文字）转成文字元素 */
  var labels = [];
  var seenLabels = {};
  jxgBoard.objectsList.forEach(function(o){
    if(!o || !o.label) return;
    if(['point','midpoint','intersection','glider','other'].indexOf(o.elType) < 0) return;
    if(o.visPropCalc && o.visPropCalc.visible === false) return;
    if(o.visProp && o.visProp.visible === false) return;
    if(o.label.visPropCalc && o.label.visPropCalc.visible === false) return;
    var node = o.label.rendNode;
    if(!node || node.nodeType !== 1) return;
    if(!nodeVisible(node)) return;
    var text = (node.textContent || '').replace(/\s+/g, ' ').trim();
    if(!text) return;
    var r = node.getBoundingClientRect();
    if(r.width < 1 || r.height < 1) return;
    var cx = r.left + r.width / 2 - containerRect.left;
    var cy = r.top + r.height / 2 - containerRect.top;
    if(cx < -10 || cx > w + 10 || cy < -10 || cy > h + 10) return;
    var key = text + '@' + Math.round(cx) + ',' + Math.round(cy);
    if(seenLabels[key]) return;
    seenLabels[key] = 1;
    var cs = window.getComputedStyle(node);
    var fs = parseFloat(cs.fontSize) || 12;
    labels.push({
      type: 'text',
      x: mapX(cx), y: mapY(cy),
      text: text,
      color: cs.color || '#2d2d2d',
      size: Math.max(6, fs * (target.w / w)),
      rot: 0
    });
  });

  return els.concat(labels);
}

/* ============================================================
   目标画板 / 插入
   ============================================================ */
function zoneLabel(z){
  return z === 'main' ? '板书' : z === 'anno' ? '题目批注' : z === 'figure' ? '配图' : (z && z.indexOf('draft') === 0 ? '草稿' : '当前区域');
}
function activeZone(){
  var b = JT.activeBoard && JT.activeBoard();
  return b && (b.zoneId || JT.zone || 'main');
}
function computeTarget(){
  var b = JT.activeBoard && JT.activeBoard();
  if(!b || !b.canvas) return null;
  var cr = b.canvas.getBoundingClientRect();
  var host = b.host || b.canvas.parentNode;
  var hr = host ? host.getBoundingClientRect() : cr;
  var L = Math.max(cr.left, hr.left), T = Math.max(cr.top, hr.top);
  var R = Math.min(cr.right, hr.right), B = Math.min(cr.bottom, hr.bottom);
  if(R - L < 80 || B - T < 80){ L = cr.left; T = cr.top; R = cr.right; B = cr.bottom; }
  if(R - L < 20 || B - T < 20) return null;
  var view = b.getView();
  var center = b.toWorld((L + R) / 2, (T + B) / 2);
  var pr = planeEl.getBoundingClientRect();
  var aspect = (pr.width > 1 && pr.height > 1) ? (pr.width / pr.height) : 1.6;
  var maxW = (R - L) * 0.72 / view.k;
  var maxH = (B - T) * 0.62 / view.k;
  var w = maxW, h = w / aspect;
  if(h > maxH){ h = maxH; w = h * aspect; }
  return { board:b, cx:center.x, cy:center.y, w:w, h:h, k:view.k, x0:center.x - w / 2, y0:center.y - h / 2 };
}
function updateTarget(){
  if(targetEl) targetEl.textContent = '插入到：' + zoneLabel(activeZone()) + ' · 当前视口中央（自动选中）';
}
function showErr(msg){ if(errEl) errEl.textContent = msg || ''; }

function flushBeforeInsert(){
  if(activeTab === 'function' && editingId){
    var r = findRow(editingId), inp = inputFor(editingId);
    if(r && inp) r.expr = inp.value;
    var rel = rowEl(editingId);
    if(rel) rel.classList.remove('editing');
    editingId = null;
  }
  if(fnTimer){ clearTimeout(fnTimer); fnTimer = 0; }
  if(syncTimer){ clearTimeout(syncTimer); syncTimer = 0; }
  validateRows();
  applyRowStates();
  paintRowMath();
  updateParamsPanel();
  if(jxgBoard) syncGraphs();
  updateRefs();
  updatePreview();
}
function insert(){
  showErr('');
  flushBeforeInsert();
  if(!jxgBoard){ showErr('绘图引擎还在加载，请稍等'); return; }
  var target = computeTarget();
  if(!target){ showErr('当前没有可插入的画板'); return; }
  var els;
  try{ els = extractBoard(target); }
  catch(e){ showErr('读取图形失败：' + (e && e.message || e)); return; }
  if(!els.length){ showErr('画板里还没有可插入的内容'); return; }
  var b = target.board;
  if(JT.setTool) JT.setTool('select');
  b.setSelectMode(true);
  b.addElements(els, true);
  if(b.zoneId) JT.setZone(b.zoneId);
  closeModal();
  if(JT.toast) JT.toast('已插入并选中：可拖动 / 缩放 / 旋转；轮盘切回「笔」继续写', 'fa-vector-square');
}

/* ============================================================
   弹窗 DOM / 事件
   ============================================================ */
function buildModal(){
  root = document.createElement('div');
  root.id = 'gs-modal';
  root.innerHTML =
    '<div class="gs-card" role="dialog" aria-modal="true" aria-label="函数与几何画板">' +
      '<div class="gs-head">' +
        '<div class="gs-brand"><i class="fas fa-compass-drafting"></i><span>函数与几何画板</span></div>' +
        '<div class="gs-tabs" role="tablist">' +
          '<button type="button" class="gs-tab" data-m="function"><i class="fas fa-chart-line"></i>函数</button>' +
          '<button type="button" class="gs-tab" data-m="geometry"><i class="fas fa-shapes"></i>几何</button>' +
        '</div>' +
        '<button type="button" class="gs-close" id="gs-close" title="关闭"><i class="fas fa-xmark"></i></button>' +
      '</div>' +
      '<div class="gs-body">' +
        '<aside class="gs-side">' +
          '<div class="gs-panel" id="gs-panel-function">' +
            '<div class="gs-fn-scroll" id="gs-fn-scroll">' +
              '<div class="gs-panel-head"><span>函数列表</span><button type="button" class="gs-add" id="gs-add-fn" title="再添加一个函数，可与已有函数互相引用"><i class="fas fa-plus"></i>添加函数</button></div>' +
              '<div class="gs-fn-list" id="gs-fn-list"></div>' +
            '</div>' +
            '<div class="gs-params" id="gs-params" hidden></div>' +
            '<div class="gs-live" id="gs-live">' +
              '<div class="gs-live-head"><span class="gs-live-title">公式预览</span></div>' +
              '<div class="gs-live-math"></div>' +
            '</div>' +
            '<div class="gs-kb-wrap">' +
              '<div class="gs-kb-head">' +
                '<span class="gs-kb-title"><i class="fas fa-keyboard"></i> 数学键盘</span>' +
                '<span class="gs-kb-tip" title="点按键输入，也可以直接用电脑键盘打字；选中一段再点函数键会自动包起来">点按键或直接打字</span>' +
                '<div class="gs-kb-refs" id="gs-kb-refs" hidden></div>' +
              '</div>' +
              '<div class="gs-kb" id="gs-kb" role="group" aria-label="数学键盘"></div>' +
              '<p class="gs-note gs-kb-note" title="a、b、c 会自动变成滑块参数；输入 f(x) 可以引用其他函数，例如 g(x)=2*f(x)+1；选中表达式的一段再点 sin / √ 等按键会自动包起来。"><b>提示：</b><code>a/b/c</code> 为参数 · <code>f(x)</code> 引用已有函数</p>' +
            '</div>' +
          '</div>' +
          '<div class="gs-panel" id="gs-panel-geometry" hidden>' +
            '<div class="gs-panel-head"><span>几何工具</span><span class="gs-panel-sub">按左侧提示分两步点选</span></div>' +
            '<div class="gs-tools" id="gs-tools"></div>' +
            '<div class="gs-status" id="gs-status"></div>' +
            '<div class="gs-geo-actions">' +
              '<button type="button" class="gs-btn sm primary" id="gs-poly-finish" hidden><i class="fas fa-check"></i>完成多边形</button>' +
              '<button type="button" class="gs-btn sm" id="gs-clear" title="清空画板上的所有几何对象（不影响函数曲线）"><i class="fas fa-broom"></i>清空几何</button>' +
            '</div>' +
            '<p class="gs-note"><b>小提示：</b>拖动蓝色点或图形可实时联动；空白处拖动平移，滚轮或双指缩放；几何与函数在同一平面，可以直接用「交点」工具让直线与函数曲线求交。</p>' +
          '</div>' +
        '</aside>' +
        '<div class="gs-main">' +
          '<div class="gs-stage" id="gs-stage">' +
            '<div class="gs-plane" id="gs-plane"></div>' +
            '<div class="gs-loading" id="gs-loading">正在加载绘图引擎…</div>' +
            '<div class="gs-zoom">' +
              '<button type="button" data-z="in" title="放大视图（滚轮 / 双指也可缩放）" aria-label="放大">+</button>' +
              '<button type="button" data-z="out" title="缩小视图" aria-label="缩小">−</button>' +
              '<button type="button" data-z="reset" title="复位到标准坐标范围" aria-label="复位视图">复位</button>' +
            '</div>' +
          '</div>' +
        '</div>' +
      '</div>' +
      '<div class="gs-foot">' +
        '<span class="gs-target" id="gs-target"></span>' +
        '<span class="gs-err" id="gs-err"></span>' +
        '<button type="button" class="gs-btn" id="gs-cancel" title="不插入，关闭画板">取消</button>' +
        '<button type="button" class="gs-btn primary" id="gs-insert" title="把当前视口里的函数与几何作为矢量插入当前区域（Ctrl / ⌘ + Enter）"><i class="fas fa-location-arrow"></i>插入到画板</button>' +
      '</div>' +
    '</div>';
  document.body.appendChild(root);

  planeEl = root.querySelector('#gs-plane');
  stageEl = root.querySelector('#gs-stage');
  toolsEl = root.querySelector('#gs-tools');
  statusEl = root.querySelector('#gs-status');
  panelFn = root.querySelector('#gs-panel-function');
  panelGeo = root.querySelector('#gs-panel-geometry');
  fnListEl = root.querySelector('#gs-fn-list');
  paramsEl = root.querySelector('#gs-params');
  errEl = root.querySelector('#gs-err');
  targetEl = root.querySelector('#gs-target');
  loadingEl = root.querySelector('#gs-loading');
  polyFinishBtn = root.querySelector('#gs-poly-finish');
  liveEl = root.querySelector('#gs-live');
  kbEl = root.querySelector('#gs-kb');
  kbRefsEl = root.querySelector('#gs-kb-refs');
  buildKeyboard();

  /* 工具按钮 */
  toolsEl.innerHTML = TOOLS.map(function(t){
    return '<button type="button" class="gs-tool" data-tool="' + t.k + '" title="' + JT.escape(TOOL_HINT[t.k] || t.t) + '" aria-label="' + JT.escape(t.t + '：' + (TOOL_HINT[t.k] || '')) + '"><i class="fas ' + t.icon + '"></i><span>' + t.t + '</span></button>';
  }).join('');
  toolsEl.querySelectorAll('.gs-tool').forEach(function(b){
    b.addEventListener('click', function(){
      tool = b.dataset.tool;
      clearPendingSilent();
      updateGeoUI();
    });
  });
  polyFinishBtn.addEventListener('click', finishPolygon);
  root.querySelector('#gs-clear').addEventListener('click', function(){
    clearGeometry();
    showErr('');
  });

  root.querySelector('#gs-close').onclick = closeModal;
  root.querySelector('#gs-cancel').onclick = closeModal;
  root.querySelector('#gs-insert').onclick = insert;

  /* 点遮罩关闭：用 pointerdown + 打开 450ms 保护，避免触屏幽灵 click 把弹窗刚开就关掉 */
  root.addEventListener('pointerdown', function(e){
    if(e.target === root && performance.now() - openedAt > 450) closeModal();
  });

  root.querySelectorAll('.gs-tab').forEach(function(b){
    b.addEventListener('click', function(){
      setTab(b.dataset.m);
    });
  });

  root.querySelector('#gs-add-fn').addEventListener('click', function(){
    var nm = nextRowName();
    if(!nm || rows.length >= 8) return;
    var color = nextRowColor();
    if(editingId){ var er = findRow(editingId), einp = inputFor(editingId); if(er && einp) er.expr = einp.value; }
    rows.push({ id:nm, expr:'', color:color, visible:true, compiled:null, error:'', calls:[] });
    editingId = nm;
    renderFunctionList();
    rebuildFunctions();
    setEditing(nm, { caret:'end' });
  });

  root.querySelectorAll('.gs-zoom button').forEach(function(b){
    b.addEventListener('click', function(){
      if(!jxgBoard) return;
      try{
        if(b.dataset.z === 'in') jxgBoard.zoomIn();
        else if(b.dataset.z === 'out') jxgBoard.zoomOut();
        else jxgBoard.zoom100();
      }catch(e){}
    });
  });

  /* 工具点击：指针按下/抬起位移很小才视为一次点击（保留拖动平移 / 拖动点） */
  planeEl.addEventListener('pointerdown', function(e){
    if(e.pointerType === 'mouse' && e.button !== 0) return;
    press = { x:e.clientX, y:e.clientY, id:e.pointerId, t:performance.now() };
  }, true);
  window.addEventListener('pointerup', onWinPointerUp, true);
  window.addEventListener('pointercancel', onWinPointerCancel, true);
  window.addEventListener('resize', onWindowResize);

  docKeyHandler = function(e){
    if(!root) return;
    var tag = e.target && e.target.tagName;
    var typing = tag === 'INPUT' || tag === 'TEXTAREA' || (e.target && e.target.isContentEditable);
    if(typing){
      if(e.key === 'Escape'){
        e.preventDefault();
        e.stopPropagation();
        var id = editingId;
        if(id){
          var inp = inputFor(id);
          if(inp){ try{ inp.blur(); }catch(err){} }
          exitEditing();
        }
      }
      return;
    }
    if((e.ctrlKey || e.metaKey) && e.key === 'Enter'){
      e.preventDefault();
      insert();
      return;
    }
    if(e.key === 'Escape'){
      e.stopPropagation();
      if(activeTab === 'geometry' && (polyPts.length || pendingPts.length || pendingObjs.length)){
        clearPendingSilent();
        updateGeoUI();
      } else {
        closeModal();
      }
    }
  };
  document.addEventListener('keydown', docKeyHandler, true);
}
function onWinPointerUp(e){
  if(!press || press.id !== e.pointerId) return;
  var p = press; press = null;
  var moved = Math.hypot(e.clientX - p.x, e.clientY - p.y);
  var quick = moved < 7 && performance.now() - p.t < 800;
  if(!quick || !root) return;
  if(activeTab !== 'geometry' || !jxgBoard) return;
  if(e.target && e.target.closest && e.target.closest('.gs-zoom')) return;
  handleToolClick(e);
}
function onWinPointerCancel(e){ if(press && press.id === e.pointerId) press = null; }
function onWindowResize(){
  if(!root || !jxgBoard) return;
  if(resizeTimer) clearTimeout(resizeTimer);
  resizeTimer = setTimeout(function(){
    resizeTimer = 0;
    if(!root || !jxgBoard) return;
    var r = planeEl.getBoundingClientRect();
    if(r.width > 20 && r.height > 20){
      try{ jxgBoard.resizeContainer(Math.round(r.width), Math.round(r.height)); }catch(e){}
    }
  }, 120);
}

function setTab(m){
  var next = (m === 'geometry') ? 'geometry' : 'function';
  if(!root){ activeTab = next; return; }
  if(activeTab === 'function' && next !== 'function'){
    /* 离开函数页：把正在编辑的内容落地并重算曲线 */
    if(editingId){
      var r = findRow(editingId), inp = inputFor(editingId);
      if(r && inp) r.expr = inp.value;
      var rel = rowEl(editingId);
      if(rel) rel.classList.remove('editing');
      editingId = null;
    }
    if(fnTimer){ clearTimeout(fnTimer); fnTimer = 0; }
    validateRows();
    applyRowStates();
    paintRowMath();
    updateParamsPanel();
    scheduleSync(0);
  }
  activeTab = next;
  root.querySelectorAll('.gs-tab').forEach(function(b){
    var on = b.dataset.m === activeTab;
    b.classList.toggle('on', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
  });
  panelFn.hidden = activeTab !== 'function';
  panelGeo.hidden = activeTab !== 'geometry';
  if(activeTab === 'geometry'){
    clearPendingSilent();
    updateGeoUI();
    showErr('');
  } else {
    clearPendingSilent();
    showErr('');
    applyRowStates();
    paintRowMath();
    updatePreview();
    updateRefs();
  }
}

function open(mode){
  if(root) closeModal();
  openedAt = performance.now();
  activeTab = (mode === 'geometry') ? 'geometry' : 'function';
  tool = 'point';
  editingId = null;
  paramsKey = null;
  pendingPts = []; pendingObjs = []; polyPts = []; polyPreview = null; press = null;
  buildModal();
  setTab(activeTab);
  renderFunctionList();
  updatePreview();
  updateRefs();
  updateTarget();
  if(!window.JXG) loadingEl.hidden = false;
  else loadingEl.hidden = true;

  var go = function(){
    if(!root) return;
    requestAnimationFrame(function(){
      if(!root) return;
      try{
        initBoard();
        loadingEl.hidden = true;
        if(resizeOb && stageEl){
          resizeOb.disconnect();
          resizeOb = new ResizeObserver(function(){ onWindowResize(); });
          resizeOb.observe(stageEl);
        } else if(window.ResizeObserver && stageEl){
          resizeOb = new ResizeObserver(function(){ onWindowResize(); });
          resizeOb.observe(stageEl);
        }
        validateRows();
        applyRowStates();
        paintRowMath();
        updateParamsPanel();
        syncGraphs();
        updateGeoUI();
        updatePreview();
        updateRefs();
        updateTarget();
      }catch(e){
        loadingEl.hidden = false;
        loadingEl.textContent = '绘图引擎初始化失败：' + (e && e.message || e);
      }
    });
  };
  if(window.JXG){ go(); return; }
  ensureJxg().then(function(){ go(); }).catch(function(err){
    if(!root) return;
    loadingEl.hidden = false;
    loadingEl.textContent = '绘图引擎加载失败：' + (err && err.message || err);
    showErr('绘图引擎加载失败，暂时不能使用画板');
  });
}

function closeModal(){
  if(fnTimer){ clearTimeout(fnTimer); fnTimer = 0; }
  if(syncTimer){ clearTimeout(syncTimer); syncTimer = 0; }
  if(resizeTimer){ clearTimeout(resizeTimer); resizeTimer = 0; }
  press = null;
  if(resizeOb){ try{ resizeOb.disconnect(); }catch(e){} resizeOb = null; }
  if(docKeyHandler){ document.removeEventListener('keydown', docKeyHandler, true); docKeyHandler = null; }
  window.removeEventListener('pointerup', onWinPointerUp, true);
  window.removeEventListener('pointercancel', onWinPointerCancel, true);
  window.removeEventListener('resize', onWindowResize);
  if(jxgBoard && window.JXG && JXG && JXG.JSXGraph){
    try{ JXG.JSXGraph.freeBoard(jxgBoard); }catch(e){}
  }
  jxgBoard = null;
  graphEls = [];
  clearPendingSilent();
  if(root && root.parentNode) root.parentNode.removeChild(root);
  root = null; planeEl = null; stageEl = null; toolsEl = null; statusEl = null;
  panelFn = null; panelGeo = null; fnListEl = null; paramsEl = null; errEl = null; targetEl = null; loadingEl = null; polyFinishBtn = null;
  liveEl = null; kbEl = null; kbRefsEl = null;
  editingId = null;
  paramsKey = null;
}

JT.vector = {
  open: open,
  close: closeModal,
  compileExpr: compileExpr
};

})();
