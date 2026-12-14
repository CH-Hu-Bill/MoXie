/**
 * 作业页 / 设置页 / 图集 / 默写记录 / 展示大屏 UI 回归（真实 Chromium）
 *
 * 为什么要跑真实浏览器：2.3.1 的故障是「PHP 警告被写进内联 <script> →
 * 整段 JS 语法错误 → 除返回键外所有按钮点不动」。这种问题只有真的点一遍
 * 才能发现，静态检查永远漏。
 *
 * 用法：
 *   node tests/ui/smoke.mjs                          # 默认 127.0.0.1:8770 / demo001
 *   LW_BASE_URL=http://127.0.0.1:8099 LW_CLASS_ID=demo001 node tests/ui/smoke.mjs
 *
 * 退出码 0=全部通过，1=有失败（CI 直接卡住发布）。
 */
import { chromium } from 'playwright';

const BASE = (process.env.LW_BASE_URL || 'http://127.0.0.1:8770').replace(/\/+$/, '');
const CID = process.env.LW_CLASS_ID || 'demo001';
const failures = [];
let consoleErrors = [];

function fail(msg) {
  failures.push(msg);
}

function check(cond, msg) {
  if (!cond) fail(msg);
}

function attachErrorCollectors(page) {
  consoleErrors = [];
  page.on('pageerror', (e) => consoleErrors.push('pageerror: ' + e.message));
  page.on('console', (m) => {
    if (m.type() === 'error') consoleErrors.push('console: ' + m.text());
  });
}

function assertNoConsoleErrors(label) {
  if (consoleErrors.length) {
    fail(`${label} 存在 JS 错误：\n    ` + consoleErrors.join('\n    '));
  }
  consoleErrors = [];
}

async function classOf(page, sel) {
  return (await page.getAttribute(sel, 'class')) || '';
}

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
const page = await context.newPage();
attachErrorCollectors(page);

try {
  // ==================== 作业页 ====================
  await page.goto(`${BASE}/homework.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('#hwHome', { state: 'visible', timeout: 15000 });

  check(await page.locator('#hwNav').count() === 0, '顶部栏不应再有视图切换框（#hwNav）');
  check(await page.locator('.hw-nav-btn').count() === 0, '顶部栏不应再有 .hw-nav-btn');
  check(await page.locator('.hw-view-head').count() === 0, '页内返回条应已移除（只保留顶部栏返回键）');

  const ann = page.locator('#announcementMarquee');
  check(await ann.count() === 1, '顶部公告没有渲染');
  if (await ann.count()) {
    check(await ann.isVisible(), '顶部公告不可见');
    const annBox = await ann.boundingBox();
    const statusBox = await page.locator('#hwNavStatus').boundingBox();
    if (annBox && statusBox) {
      check(
        statusBox.x >= annBox.x + annBox.width - 1,
        `状态文字压住了公告（status.x=${Math.round(statusBox.x)}, ann.right=${Math.round(annBox.x + annBox.width)}）`
      );
    }
    check((annBox?.width ?? 0) > 200, `公告可用宽度过小：${Math.round(annBox?.width ?? 0)}px`);
  }

  // 落地页 → And now
  await page.click('.hw-tile-now');
  await page.waitForSelector('#hwToday', { state: 'visible' });
  check(await page.locator('#hwFab').isVisible(), 'And now 视图没有显示悬浮添加按钮');

  // 顶部栏标题显示当前位置（有公告时在左侧小标签，否则在居中标题）
  const titleText = await page.evaluate(() => {
    const a = document.getElementById('pageTitle');
    const b = document.getElementById('statusPageName');
    return ((a && a.textContent) || '') + '|' + ((b && b.textContent) || '');
  });
  check(titleText.includes('And now'), `顶部栏应显示当前位置 And now，实际：${titleText}`);

  // 添加作业：+ → 选学科 → 编辑 → 保存（含书名号等特殊符号，验证完整保存不截断）
  await page.click('#hwFab');
  await page.waitForFunction(() => document.getElementById('hwSubjectModal').classList.contains('active'));
  await page.click('#hwSubjectGrid button:has-text("化学")');
  await page.waitForFunction(() => document.getElementById('hwEditorModal').classList.contains('active'));

  await page.click('#hwToolEraser');
  await page.click('#hwToolPen');
  await page.click('#hwToolUndo');

  const hwContent = 'Playwright 自动化测试作业：背诵《春》全文，完成《济南的冬天》课后题';
  await page.fill('#hwText', hwContent);
  await page.click('#hwSaveBtn');
  await page.waitForFunction(
    () => (document.getElementById('hwBoard')?.textContent || '').includes('济南的冬天'),
    null,
    { timeout: 15000 }
  );
  const boardText = (await page.locator('#hwBoard').innerText()) || '';
  check(boardText.includes(hwContent), '保存后内容被截断（含书名号的作业未完整保存）');

  // 顶部返回键：子视图 → 回作业首页
  await page.click('.status-bar .back-btn');
  await page.waitForSelector('#hwHome', { state: 'visible' });

  // 历史：翻月 + 选日期
  await page.click('.hw-tile-history');
  await page.waitForSelector('#hwHistory', { state: 'visible' });
  await page.click('.hw-cal-nav >> nth=0');
  await page.click('.hw-cal-nav >> nth=1');
  const day = page.locator('#hwCalGrid .hw-day:not(.is-blank):not(.is-future)').last();
  await day.click();
  await page.waitForSelector('#hwHistoryBody .hw-history-date', { state: 'visible' });

  // 回到今天，删除刚加的作业（验证自定义确认框）
  await page.click('.status-bar .back-btn');
  await page.click('.hw-tile-now');
  await page.waitForSelector('.hw-card:has-text("化学")');
  await page.click('.hw-card:has-text("化学") button[title="删除"]');
  const dialog = page.locator('.hw-mask[style*="8600"]');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('[data-act="ok"]').click();
  await page.waitForFunction(
    () => !(document.getElementById('hwBoard')?.textContent || '').includes('济南的冬天'),
    null,
    { timeout: 15000 }
  );

  assertNoConsoleErrors('作业页');

  // ==================== 默写记录（历史任务） ====================
  await page.goto(`${BASE}/history.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('.hist-cal-grid', { state: 'visible' });
  // 未选日期时不再列出“全部记录”
  const sidebarText = (await page.locator('.hist-side').innerText()) || '';
  check(!sidebarText.includes('全部记录'), '默认视图仍列出全部任务（应只用日期选择）');
  check(!sidebarText.includes('历史记录（'), '默认视图仍显示“历史记录（N 条）”全量列表');
  // 选一个有任务的日期：任务卡显示“最后操作”时间
  const taskDay = page.locator('.hist-day.has-task').last();
  if (await taskDay.count()) {
    await taskDay.click();
    await page.waitForSelector('.hist-side .task-item');
    const cardText = (await page.locator('.hist-side .task-item').first().innerText()) || '';
    check(cardText.includes('最后操作'), `任务卡未显示最后操作时间：${cardText}`);
  }
  assertNoConsoleErrors('默写记录');

  // ==================== 设置页 ====================
  await page.goto(`${BASE}/settings.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('#aiVisionSeg', { state: 'attached' });
  check(await page.locator('#aiVisionBadge').count() === 0, '设置页仍存在历史遗留的视觉能力徽标');
  check(
    (await classOf(page, '#aiVisionSeg .ai-seg-btn[data-value="yes"]')).includes('active'),
    '已保存「支持视觉」，但三态选择器没有选中「支持」'
  );
  check(await page.locator('#galleryVideoPreview').count() === 1, '设置页缺少「图集视频小窗预览」开关');
  assertNoConsoleErrors('设置页');

  // ==================== 图集 ====================
  await page.goto(`${BASE}/gallery.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(800);
  check(await page.locator('#galleryGrid .gallery-card').count() > 0, '图集页没有渲染卡片');
  check((await page.locator('body').innerText()).indexOf('对比') < 0, '图集卡片仍出现“对比”按钮（应只在上传预览时对比）');
  assertNoConsoleErrors('图集页');

  // ==================== 展示大屏 ====================
  await page.goto(`${BASE}/display.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(1500);
  check((await page.locator('body').innerText()).trim().length > 0, '展示大屏内容为空');
  check(await page.locator('.d-gear').count() === 0, '展示大屏顶部不应再有设置（齿轮）按钮');
  check(await page.locator('#dSwitch .d-switch-btn').count() === 2, '展示大屏顶部应有 2 个切换按钮');
  check(await page.locator('#dTopbar.has-ann').count() === 1, '有公告时顶部栏应带 has-ann 状态（公告居中、切换靠右）');
  // 最近任务：未完成(pending) 优先于已完成的今日任务，且应选中含句子的「句子默写」
  const tag = (await page.locator('.d-words-tag').first().textContent()) || '';
  check(tag.includes('句子默写'), `最近任务应优先未完成任务（句子默写），实际：${tag}`);
  // 句子应使用大字号且溢出时自动滚动
  const lineInfo = await page.evaluate(() => {
    const el = document.querySelector('.d-line-en');
    if (!el) return null;
    return { fs: parseFloat(getComputedStyle(el).fontSize), scrollable: el.classList.contains('scrollable') };
  });
  check(lineInfo !== null, '展示大屏没有渲染句子');
  if (lineInfo) {
    check(lineInfo.fs >= 28, `句子字号过小：${lineInfo.fs}px`);
    check(lineInfo.scrollable, '长句子没有开启自动滚动');
  }
  // 作业视图不再显示重复的“今日作业”标题与日期；滚动速度按长度自适应（长文本 > 55px/s）
  await page.click('#dSwitch .d-switch-btn[data-mode="homework"]');
  await page.waitForTimeout(500);
  check(await page.locator('.d-homework-header').count() === 0, '作业视图仍显示重复的标题/日期');
  check(await page.locator('.d-hw-row').count() > 0, '作业视图没有渲染作业');
  const hwScroll = await page.evaluate(() => {
    try {
      const wrap = document.querySelector('.d-hw-content');
      if (!wrap) return null;
      const inner = wrap.querySelector('.d-hw-scroll');
      if (!inner || !inner.__marqueeAnim) return { animated: false };
      const timing = inner.__marqueeAnim.effect.getTiming();
      const kf = inner.__marqueeAnim.effect.getKeyframes();
      const m = String(kf[1].transform || '').match(/-?([0-9.]+)px/);
      const dist = m ? parseFloat(m[1]) : 0;
      return { animated: true, speed: dist / (timing.duration / 1000) };
    } catch (e) {
      return { animated: false, error: String(e) };
    }
  });
  check(hwScroll && hwScroll.animated, '作业长文本没有开启滚动');
  if (hwScroll && hwScroll.animated) {
    check(hwScroll.speed >= 55, `作业滚动速度过慢：${Math.round(hwScroll.speed)}px/s（应随文本长度加快）`);
  }
  // 分割线位置服务端持久化：保存 42% 后刷新应保持
  const saveRes = await page.evaluate(async () => {
    const fd = new FormData();
    fd.append('action', 'save_layout');
    fd.append('left_pct', '42');
    fd.append('csrf_token', typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '');
    const r = await fetch('display.php?id=' + encodeURIComponent(DISPLAY_CID), { method: 'POST', body: fd });
    return r.json();
  });
  check(saveRes && saveRes.success, '保存分割线位置失败：' + JSON.stringify(saveRes));
  await page.reload({ waitUntil: 'load' });
  await page.waitForTimeout(500);
  const leftVar = await page.evaluate(() => getComputedStyle(document.getElementById('displayRoot')).getPropertyValue('--content-left'));
  check(String(leftVar).trim().startsWith('42'), `刷新后分割线位置未保持，实际：${leftVar}`);
  assertNoConsoleErrors('展示大屏');
} catch (e) {
  fail('执行中断：' + (e?.stack || e?.message || String(e)));
} finally {
  await browser.close();
}

if (failures.length) {
  console.error(`✗ UI 回归失败（${failures.length} 项）：`);
  for (const f of failures) console.error('  - ' + f);
  process.exit(1);
}
console.log('✓ UI 回归通过：作业页/默写记录/设置页/图集/展示大屏均正常');
