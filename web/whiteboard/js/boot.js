/* 启动：图集 → 讲题；同时装配底层的轮盘、手势与全局动作 */
(function(){
'use strict';
var JT = window.JT;

function setNativeTitle(text){
  var pt = document.getElementById('pageTitle');
  var pn = document.getElementById('statusPageName');
  if(pt) pt.textContent = text;
  if(pn) pn.textContent = text;
}

function showFsNow(){
  if(typeof window.showFsNow === 'function') window.showFsNow();
}

function bindTopBack(){
  var back = document.querySelector('.status-bar .back-btn');
  var mainUrl = window.JT_MAIN_URL || 'main.php';
  if(!back) return;
  back.onclick = null; /* 覆盖统一状态栏的内联跳转，按当前场景处理 */
  back.addEventListener('click', function(e){
    e.preventDefault();
    var teach = document.getElementById('scene-teach');
    var inTeach = teach && !teach.classList.contains('hidden');
    if(inTeach && JT.teach && typeof JT.teach.leaveTo === 'function'){
      /* 讲题中：先保存 → 回白板图集（触发超级霸屏） */
      JT.teach.leaveTo(function(){
        JT.gallery.show();
        showFsNow();
      });
    } else {
      /* 白板图集：回班级主界面（showOkOverlayThen 会在新页面触发超级霸屏） */
      if(typeof window.showOkOverlayThen === 'function') window.showOkOverlayThen(mainUrl);
      else location.href = mainUrl;
    }
  });
}

function boot(){
  JT.onSceneChange = function(scene){
    if(scene === 'teach'){
      setNativeTitle('讲题中');
      showFsNow();
    } else {
      setNativeTitle('讲题白板');
    }
  };
  JT.gallery.init();
  JT.teachInit();
  JT.wheel.build();
  JT.tool = 'pen';
  if(JT.pen.tool === 'eraser') JT.tool = 'eraser';
  bindTopBack();
  JT.gallery.show();
}

if(document.readyState === 'loading'){
  document.addEventListener('DOMContentLoaded', boot);
} else {
  boot();
}

})();
