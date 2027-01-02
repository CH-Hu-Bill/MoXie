/* ============================================================
   题目渲染：把识别出来的文本切成「普通文字 + 公式片段」，
   公式交给本地 MathJax（tex-svg）生成 DOM 内 SVG。
   选 MathJax 而不是 KaTeX 的原因：
     · 原项目已经内置这份 2.1MB 的 tex-svg，零新增依赖；
     · SVG 尺寸用 ex 单位，题目区改 font-size 时公式自动跟着缩放，
       字号滑块不需要重新排版，也不会出现「文字变公式不变」；
     · 与原项目公式观感完全一致。
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

/* 行内 $...$、块级 $$...$$、\(...\)、\[...\] —— 与原 app.js mathify 的正则一致 */
var RE = /\$\$([\s\S]+?)\$\$|\\\[([\s\S]+?)\\\]|\\\(([\s\S]+?)\\\)|\$([^$\n]{1,800}?)\$/g;

function texToSvg(tex, display){
  if(!window.MathJax || typeof MathJax.tex2svg !== 'function') return null;
  try{
    var node = MathJax.tex2svg(tex, { display: !!display });
    var box = node.querySelector('mjx-container') || node;
    /* tex2svg 的产物里带一份给读屏用的 MathML（mjx-assistive-mml）。
       我们没走 typeset，MathJax 的配套 CSS 没注入，这份 MathML 会变成可见的
       重复文字（公式渲染两遍、还带 ² 这种上标），必须摘掉。 */
    var assist = box.querySelectorAll('mjx-assistive-mml');
    for(var i = 0; i < assist.length; i++) assist[i].remove();
    return box;
  }catch(e){
    return null;
  }
}

function mathSpan(tex, display){
  var wrap = document.createElement('span');
  wrap.className = 'q-math' + (display ? ' block' : '');
  var svg = texToSvg(tex, display);
  if(svg) wrap.appendChild(svg);
  else wrap.textContent = (display ? '$$' : '$') + tex + (display ? '$$' : '$');
  return wrap;
}

/* 一段不带公式的文字：保留换行、转义 HTML */
function textNode(str){
  var frag = document.createDocumentFragment();
  String(str).split('\n').forEach(function(line, i){
    if(i > 0) frag.appendChild(document.createElement('br'));
    if(line) frag.appendChild(document.createTextNode(line));
  });
  return frag;
}

function renderLine(target, line){
  RE.lastIndex = 0;
  var last = 0, m, hit = false;
  while((m = RE.exec(line))){
    hit = true;
    if(m.index > last) target.appendChild(textNode(line.slice(last, m.index)));
    var tex = m[1] || m[2] || m[3] || m[4] || '';
    var display = !!(m[1] || m[2]);
    target.appendChild(mathSpan(tex, display));
    last = m.index + m[0].length;
  }
  if(!hit){ target.appendChild(textNode(line)); return; }
  if(last < line.length) target.appendChild(textNode(line.slice(last)));
}

/**
 * 把文本渲染进容器。
 * 段落规则：空行分段；段内换行用 <br>；行首「1.」「（1）」「①②」之类的序号不做特殊处理，
 * 保持和识别结果一字不差，避免自作聪明改题面。
 */
/* 有的模型把换行写成字面量 \n（反斜杠 + n 两个字符）。
   负向断言避免误伤 \nabla / \neq / \nu 这类 LaTeX 命令。 */
function norm(text){
  return String(text == null ? '' : text).replace(/\\n(?![A-Za-z])/g, '\n');
}

function render(container, text){
  container.innerHTML = '';
  /* 防御性处理：渲染前再还原一次字面量 \n */
  var src = norm(text).trim();
  if(!src){
    container.innerHTML = '<div class="q-empty">还没有题目内容。<br>点右上角铅笔图标可以手动补录。</div>';
    return;
  }
  var paras = src.split(/\n{2,}/);
  paras.forEach(function(p){
    if(!p.trim()) return;
    var el = document.createElement('p');
    p.split('\n').forEach(function(line, i){
      if(i > 0) el.appendChild(document.createElement('br'));
      renderLine(el, line);
    });
    container.appendChild(el);
  });
}

function plain(text, max){
  var s = norm(text)
    /* 去掉公式定界符与常见 LaTeX 命令，保留公式里的字母数字，标题不至于变成空白 */
    .replace(/\$\$([\s\S]+?)\$\$/g, '$1')
    .replace(/\$([^$\n]+?)\$/g, '$1')
    .replace(/\\\(|\\\)|\\\[|\\\]/g, '')
    .replace(/\\[a-zA-Z]+/g, '')
    .replace(/[{}]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
  if(max && s.length > max) s = s.slice(0, max) + '…';
  return s;
}

JT.question = {
  render: render,
  plain: plain,
  norm: norm
};

})();
