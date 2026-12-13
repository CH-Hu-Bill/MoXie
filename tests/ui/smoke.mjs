/**
 * 作业页 / 设置页 / 展示大屏 UI 回归（真实 Chromium）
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

  // 添加作业：+ → 选学科 → 编辑 → 保存
  await page.click('#hwFab');
  await page.waitForFunction(() => document.getElementById('hwSubjectModal').classList.contains('active'));
  await page.click('#hwSubjectGrid button:has-text("化学")');
  await page.waitForFunction(() => document.getElementById('hwEditorModal').classList.contains('active'));

  await page.click('#hwToolEraser');
  await page.click('#hwToolPen');
  await page.click('#hwToolUndo');

  await page.fill('#hwText', 'Playwright 自动化测试作业');
  await page.click('#hwSaveBtn');
  await page.waitForFunction(
    () => (document.getElementById('hwBoard')?.textContent || '').includes('Playwright 自动化测试作业'),
    null,
    { timeout: 15000 }
  );

  // 页内返回
  await page.click('#hwToday .hw-back-home');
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
  await page.click('#hwHistory .hw-back-home');
  await page.click('.hw-tile-now');
  await page.waitForSelector('.hw-card:has-text("化学")');
  await page.click('.hw-card:has-text("化学") button[title="删除"]');
  const dialog = page.locator('.hw-mask[style*="8600"]');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('[data-act="ok"]').click();
  await page.waitForFunction(
    () => !(document.getElementById('hwBoard')?.textContent || '').includes('Playwright 自动化测试作业'),
    null,
    { timeout: 15000 }
  );

  assertNoConsoleErrors('作业页');

  // ==================== 设置页 ====================
  await page.goto(`${BASE}/settings.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('#aiVisionSeg', { state: 'attached' });
  check(await page.locator('#aiVisionBadge').count() === 0, '设置页仍存在历史遗留的视觉能力徽标');
  check(
    (await classOf(page, '#aiVisionSeg .ai-seg-btn[data-value="yes"]')).includes('active'),
    '已保存「支持视觉」，但三态选择器没有选中「支持」'
  );
  assertNoConsoleErrors('设置页');

  // ==================== 展示大屏 ====================
  await page.goto(`${BASE}/display.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(2000);
  check((await page.locator('body').innerText()).trim().length > 0, '展示大屏内容为空');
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
console.log('✓ UI 回归通过：作业页交互、设置页视觉三态、展示大屏均正常');
