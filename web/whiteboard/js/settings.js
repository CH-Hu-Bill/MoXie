/* ============================================================
   快捷手势配置（只读）：由「班级设置 → 讲题白板」按班级保存，
   页面加载时通过 window.JT_GESTURES 注入；白板内不再提供设置弹窗。
   ============================================================ */
(function(){
'use strict';

var JT = window.JT = window.JT || {};

var HANDS_DEF = { '3':'wheel', '4':'eraser', '5':'none' };
var ACTIONS = [
  { v:'wheel',  t:'召唤轮盘' },
  { v:'eraser', t:'临时橡皮（按住擦）' },
  { v:'undo',   t:'撤销一步' },
  { v:'redo',   t:'重做一步' },
  { v:'clear',  t:'清空当前区域' },
  { v:'fit',    t:'复位视图' },
  { v:'draft',  t:'新建草稿' },
  { v:'figure', t:'配图开 / 关' },
  { v:'none',   t:'不做任何事' }
];
var ACTION_VALUES = ACTIONS.map(function(a){ return a.v; });
var GDEF = { hands: HANDS_DEF, spread:0.5, longPress:true, longPressMs:800 };

function validAction(v){ return ACTION_VALUES.indexOf(v) >= 0 ? v : null; }
function normalize(raw){
  var out = { hands: { '3':HANDS_DEF['3'], '4':HANDS_DEF['4'], '5':HANDS_DEF['5'] }, spread:GDEF.spread, longPress:GDEF.longPress, longPressMs:GDEF.longPressMs };
  if(raw && typeof raw === 'object'){
    if(raw.hands && typeof raw.hands === 'object'){
      ['3','4','5'].forEach(function(k){
        var v = validAction(raw.hands[k]);
        if(v) out.hands[k] = v;
      });
    }
    if([0.35, 0.5, 0.7].indexOf(+raw.spread) >= 0) out.spread = +raw.spread;
    if(typeof raw.longPress === 'boolean') out.longPress = raw.longPress;
    if([500, 800, 1200].indexOf(+raw.longPressMs) >= 0) out.longPressMs = +raw.longPressMs;
  }
  return out;
}

var cfg = normalize(window.JT_GESTURES || null);

JT.gcfg = {
  defaults: GDEF,
  actions: ACTIONS,
  get: function(){ return normalize(cfg); },
  set: function(){ return normalize(cfg); },
  onChange: function(){}
};

})();
