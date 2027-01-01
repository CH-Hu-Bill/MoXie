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
import { fileURLToPath } from 'node:url';

const PHOTO_FIXTURE = fileURLToPath(new URL('./fixtures/small-photo.jpg', import.meta.url));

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

async function dismissFsIfAny(p) {
  if (await p.locator('html.fs-active #fsOverlay').count()) {
    await p.locator('#fsOverlay').click({ force: true });
    await p.waitForTimeout(120);
  }
}

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
const page = await context.newPage();
attachErrorCollectors(page);

try {
  // ==================== 严格鉴权：先登录测试班级 ====================
  await page.goto(`${BASE}/index.php?id=${CID}`, { waitUntil: 'load' });
  if (await page.locator('#loginPassword').count()) {
    await page.fill('#loginPassword', process.env.LW_CLASS_PASSWORD || 'demo1234');
    await Promise.all([
      page.waitForURL(/main\.php\?id=/, { timeout: 15000 }),
      page.click('#loginBtn'),
    ]);
  }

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

  // 落地页 → And now（2.5.0：同页切换也触发超级霸屏）
  await page.click('.hw-tile-now');
  await page.waitForSelector('#hwToday', { state: 'visible' });
  check(await page.locator('html.fs-active #fsOverlay').count() === 1, '点击 And now 没有触发超级霸屏');
  await dismissFsIfAny(page);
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
  await dismissFsIfAny(page);

  // 历史（2.6.0）：今天保留特殊样式与红点，点击提示「今天还没有结束」；无作业/未来日期标灰不可点
  await page.click('.hw-tile-history');
  await page.waitForSelector('#hwHistory', { state: 'visible' });
  check(await page.locator('html.fs-active #fsOverlay').count() === 1, '点击历史没有触发超级霸屏');
  await dismissFsIfAny(page);
  check(await page.locator('#hwCalGrid .hw-day.is-today').count() > 0, '作业历史日历中应显示今天');
  check(await page.locator('#hwCalGrid .hw-day.is-today.is-disabled').count() === 0, '今天不应被标灰禁用（点击应提示今天还没有结束）');
  await page.locator('#hwCalGrid .hw-day.is-today').click();
  await page.waitForFunction(() => (document.body.innerText || '').includes('今天还没有结束'), null, { timeout: 4000 });
  const disabledClickable = await page.evaluate(() => Array.from(document.querySelectorAll('#hwCalGrid .hw-day.is-disabled')).some((e) => e.hasAttribute('onclick')));
  check(disabledClickable === false, '无作业/未来日期不应绑定点击事件');
  let selectableDay = page.locator('#hwCalGrid .hw-day.has-hw:not(.is-disabled):not(.is-today)');
  if (await selectableDay.count() === 0) {
    await page.click('.hw-cal-nav >> nth=0');
    selectableDay = page.locator('#hwCalGrid .hw-day.has-hw:not(.is-disabled)');
  }
  check(await selectableDay.count() > 0, '历史中应有可点击的过去有作业日期');
  await selectableDay.last().click();
  await page.waitForSelector('#hwHistoryBody .hw-history-date', { state: 'visible' });

  // 回到今天，删除刚加的作业（验证自定义确认框）
  await page.click('.status-bar .back-btn');
  await dismissFsIfAny(page);
  await page.click('.hw-tile-now');
  await dismissFsIfAny(page);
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
  const sidebarText0 = (await page.locator('.hist-side').innerText()) || '';
  check(!sidebarText0.includes('全部记录'), '默认视图仍列出全部任务（应只用日期选择）');
  check(!sidebarText0.includes('历史记录（'), '默认视图仍显示“历史记录（N 条）”全量列表');
  // 2.6.0：默写记录恢复显示今天（今日已完成任务可点开查看）
  check(await page.locator('.hist-day.is-today').count() > 0, '默写记录日历中应显示今天');
  check(await page.locator('.hist-day.is-today.is-disabled').count() === 0, '默写记录中今天有已完成任务时应可点击');
  const todayLink = page.locator('a.hist-day.is-today');
  if (await todayLink.count() > 0) {
    await todayLink.click();
    await page.waitForSelector('.hist-side .task-item');
  }
  const histDisabledHref = await page.evaluate(() => Array.from(document.querySelectorAll('.hist-day.is-disabled')).some((e) => e.tagName === 'A' || e.hasAttribute('href')));
  check(histDisabledHref === false, '历史记录中无内容/未来日期应为不可点击的灰色格');
  await page.goto(`${BASE}/history.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('.hist-cal-grid', { state: 'visible' });
  // 选昨天（有任务）：任务卡显示最后操作时间与旧数据兼容结果
  // 注意：每月 1 号「昨天」在上个月，需要先翻到上个月再选
  let taskDay = page.locator('.hist-day.has-task:not(.is-disabled):not(.is-today)').last();
  if (await taskDay.count() === 0) {
    await page.locator('.hist-cal-nav').first().click();
    await page.waitForLoadState('load');
    await page.waitForSelector('.hist-cal-grid', { state: 'visible' });
    taskDay = page.locator('.hist-day.has-task:not(.is-disabled):not(.is-today)').last();
  }
  check(await taskDay.count() > 0, '应有可点击的过去有任务日期（种子数据昨天有已完成/旧任务）');
  if (await taskDay.count()) {
    await taskDay.click();
    await page.waitForSelector('.hist-side .task-item');
    const sideText = (await page.locator('.hist-side').innerText()) || '';
    check(sideText.includes('最后操作'), `任务卡未显示最后操作时间：${sideText}`);
    check(sideText.includes('跨天任务'), `跨天任务（前天创建昨天完成）应归到昨天：${sideText}`);
    check(sideText.includes('旧数据完成') && sideText.includes('最后操作 未知'), `旧版无完成时间应显示「未知」：${sideText}`);
    check(sideText.includes('旧数据取消') && sideText.includes('已取消'), `旧版手动取消应显示已取消：${sideText}`);
    check(sideText.includes('旧数据自动取消') && sideText.includes('到日期自动取消'), `旧版早于今天的 cancelled 应显示「到日期自动取消」：${sideText}`);
  }
  assertNoConsoleErrors('默写记录');

  // ==================== 设置页 ====================
  await page.goto(`${BASE}/settings.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForSelector('#fontSizeSeg', { state: 'attached' });
  check(await page.locator('#aiApiKey, #aiEndpoint, #aiVisionSeg').count() === 0, '设置页仍暴露班级 AI 密钥/端点配置（应已提权到管理员后台）');
  check(await page.locator('#fontSizeSeg .ai-seg-btn').count() === 3, '设置页缺少三档字号（标准/大/超大）');
  const defFont = await page.evaluate(() => document.documentElement.getAttribute('data-font-size'));
  check(defFont === 'large', `默认字号应为「大」，实际：${defFont}`);
  await page.click('#fontSizeSeg .ai-seg-btn[data-value="xlarge"]');
  await page.waitForTimeout(120);
  check(await page.evaluate(() => document.documentElement.getAttribute('data-font-size')) === 'xlarge', '点击超大字号未即时生效');
  await page.click('#fontSizeSeg .ai-seg-btn[data-value="xlarge"]');
  await page.waitForTimeout(120);
  const xlLayout = await page.evaluate(() => ({
    docH: document.documentElement.scrollHeight,
    vh: window.innerHeight,
    mainScrolls: (() => { const m = document.querySelector('.lw-main-panel'); return m ? m.scrollHeight > m.clientHeight : false; })(),
    splitBottom: Math.round(document.querySelector('.lw-split').getBoundingClientRect().bottom),
    sideTop: Math.round(document.querySelector('.lw-side-panel').getBoundingClientRect().top),
  }));
  check(xlLayout.docH <= xlLayout.vh + 1, `超大字号下设置页出现整页纵向溢出（悬浮侧栏会跟着滚）：${JSON.stringify(xlLayout)}`);
  check(xlLayout.splitBottom <= xlLayout.vh + 1, `超大字号下设置页底部超出视口：${JSON.stringify(xlLayout)}`);
  check(xlLayout.mainScrolls, '设置页右侧内容区应独立滚动');
  // 右侧滚到底后最后一张卡片必须完整可见（问题：底部被截断）
  const lastCardVisible = await page.evaluate(() => {
    const main = document.querySelector('.lw-main-panel');
    const cards = main.querySelectorAll('.st-card:not(.is-hidden)');
    const last = cards[cards.length - 1];
    if (!last) return false;
    main.scrollTop = main.scrollHeight;
    const mr = main.getBoundingClientRect(), lr = last.getBoundingClientRect();
    return lr.bottom <= mr.bottom + 1 && lr.bottom <= window.innerHeight + 1;
  });
  check(lastCardVisible, '设置页右侧滚动到底后最后一张卡片仍被截断');
  await page.click('#fontSizeSeg .ai-seg-btn[data-value="large"]');
  check(await page.locator('#galleryVideoPreview').count() === 1, '设置页缺少「图集视频小窗预览」开关');
  assertNoConsoleErrors('设置页');

  // ==================== 饿了么菜单页 ====================
  await page.goto(`${BASE}/menu.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(200);
  check(await page.locator('.menu-card').count() === 2, '菜单页应渲染 2 条演示菜单');
  check(await page.locator('.menu-hero').count() === 0, '菜单页顶部装饰（.menu-hero）应已移除');
  await page.click('.menu-fab');
  await page.waitForSelector('#itemModal.active');
  check(await page.locator('#menuTabs .menu-tab').count() === 3, '添加弹窗应包含三种添加方式切换栏');
  check(await page.locator('.menu-panel[data-panel="manual"]').isVisible(), '添加弹窗默认应显示手动添加');
  await page.click('#menuTabs .menu-tab[data-tab="csv"]');
  check(await page.locator('.menu-panel[data-panel="csv"]').isVisible(), '切换到 CSV 导入面板失败');
  check(!(await page.locator('.menu-panel[data-panel="manual"]').isVisible()), '切换标签后手动面板应隐藏');
  // CSV 模板下载：不应显示永远不消失的整页加载遮罩
  const [templateDownload] = await Promise.all([
    page.waitForEvent('download', { timeout: 8000 }),
    page.click('button:has-text("下载 CSV 模板")'),
  ]);
  check(/\.csv$/i.test(templateDownload.suggestedFilename()), `CSV 模板下载文件名异常：${templateDownload.suggestedFilename()}`);
  await page.waitForTimeout(200);
  const csvOverlayStuck = await page.evaluate(() =>
    document.documentElement.classList.contains('page-leaving') || !!document.getElementById('pageLeavingOverlay'));
  check(!csvOverlayStuck, '下载 CSV 模板后页面卡在加载遮罩');
  await page.click('#menuTabs .menu-tab[data-tab="ai"]');
  check(await page.locator('.menu-panel[data-panel="ai"]').isVisible(), '切换到 AI 识图面板失败');
  await page.click('#menuTabs .menu-tab[data-tab="manual"]');
  const firstMenu = await page.evaluate(() => ({ date: MENU_ITEMS[0].date, time: MENU_ITEMS[0].time }));
  await page.fill('#itemDate', firstMenu.date);
  await page.fill('#itemTime', firstMenu.time);
  await page.fill('#itemDishes', '重复测试菜');
  await page.click('#itemSaveBtn');
  await page.waitForTimeout(150);
  check((await page.locator('#itemError').innerText()).includes('已有一条菜单'), '同日期同一时间应拦截并提示重复');
  await page.click('.menu-modal-x');
  // 历史/演示数据的非十六进制 ID 应可正常编辑保存（修复“参数无效”）
  const legacyMenu = await page.evaluate(() => {
    const it = MENU_ITEMS.find((x) => !/^[a-f0-9]{16,32}$/.test(x.id)) || MENU_ITEMS[0];
    return it ? { id: it.id, dishes: it.dishes || [] } : null;
  });
  check(!!legacyMenu, '菜单页缺少演示数据');
  if (legacyMenu) {
    const cardSel = `.menu-card[data-id="${legacyMenu.id}"]`;
    await page.locator(`${cardSel} .menu-card-actions button[title="编辑"]`).click();
    await page.waitForSelector('#itemModal.active');
    check((await page.inputValue('#itemId')) === legacyMenu.id, '编辑菜单弹窗未带出条目 ID');
    await page.fill('#itemDishes', legacyMenu.dishes.concat(['兼容测试菜']).join('\n'));
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('#itemSaveBtn'),
    ]);
    await page.waitForTimeout(250);
    check((await page.locator(cardSel).innerText()).includes('兼容测试菜'), `历史 ID 菜单编辑保存失败（参数无效）：${legacyMenu.id}`);
    // 改回原始菜品，保持演示数据干净
    await page.locator(`${cardSel} .menu-card-actions button[title="编辑"]`).click();
    await page.waitForSelector('#itemModal.active');
    await page.fill('#itemDishes', legacyMenu.dishes.join('\n'));
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('#itemSaveBtn'),
    ]);
    await page.waitForTimeout(250);
  }
  // 临时菜单 -> 自定义确认框删除：覆盖删除链路
  const tempDate = await page.evaluate(() => {
    const d = new Date();
    d.setDate(d.getDate() + 5);
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
  });
  const tempCreate = await page.evaluate(async (dateStr) => {
    const fd = new FormData();
    fd.append('action', 'save_item');
    fd.append('id', '');
    fd.append('date', dateStr);
    fd.append('time', '12:00');
    fd.append('meal', '午餐');
    fd.append('dishes', '删除链路测试菜');
    fd.append('csrf_token', CSRF_TOKEN);
    const r = await (await fetch(MENU_PAGE_URL, { method: 'POST', body: fd })).json();
    return { ok: !!r.success, id: (r.item && r.item.id) || '', error: r.error || '' };
  }, tempDate);
  check(tempCreate.ok, `创建临时菜单失败：${tempCreate.error}`);
  if (tempCreate.ok) {
    await page.reload({ waitUntil: 'load' });
    await page.waitForTimeout(200);
    const tempCard = page.locator(`.menu-card[data-id="${tempCreate.id}"]`);
    check(await tempCard.count() === 1, '临时菜单未出现在列表');
    await tempCard.locator('.menu-card-actions button[title="删除"]').click();
    await page.waitForSelector('.lw-modal-overlay.show');
    check(await page.locator('.lw-modal').count() === 1, '删除菜单未使用自定义确认框');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('.lw-modal-actions .btn-danger'),
    ]);
    await page.waitForTimeout(200);
    check(await page.locator(`.menu-card[data-id="${tempCreate.id}"]`).count() === 0, '临时菜单删除失败（参数无效）');
  }
  assertNoConsoleErrors('饿了么菜单页');

  // ==================== 班级史记（分页手写板 + 悬浮侧栏布局） ====================
  await page.goto(`${BASE}/history_book.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(300);
  check(await page.locator('#hwFrame').count() === 1, '史记手写板应恢复为分页 iframe 版本');
  check(await page.locator('#hwPad').count() === 0, '史记页面不应再使用无边画布手写板（#hwPad）');
  const hbLayout = await page.evaluate(() => {
    const side = document.querySelector('.lw-side-panel');
    const main = document.querySelector('.lw-main-panel');
    const sb = side.getBoundingClientRect();
    return {
      docH: document.documentElement.scrollHeight,
      vh: window.innerHeight,
      sideHasCardStyle: parseFloat(getComputedStyle(side).borderTopWidth) > 0.5 && getComputedStyle(side).boxShadow !== 'none',
      sideTop: Math.round(sb.top),
      mainScrolls: main.scrollHeight > main.clientHeight,
    };
  });
  check(hbLayout.docH <= hbLayout.vh + 1, `史记页出现整页滚动（侧栏应固定悬浮）：${JSON.stringify(hbLayout)}`);
  check(hbLayout.sideHasCardStyle, '史记左侧栏应为悬浮卡片样式');
  assertNoConsoleErrors('班级史记');

  // ==================== 图集 ====================
  await page.goto(`${BASE}/gallery.php?id=${CID}`, { waitUntil: 'load' });
  await page.waitForTimeout(800);
  check(await page.locator('#galleryGrid .gallery-card').count() > 0, '图集页没有渲染卡片');
  check((await page.locator('body').innerText()).indexOf('对比') < 0, '图集卡片仍出现“对比”按钮（应只在上传预览时对比）');
  // 2.4.4：瀑布流分列后，每列内部与首行从左到右都必须严格按时间（最新在前）排序
  const galleryOrderInfo = await page.evaluate(() => {
    const cols = Array.from(document.querySelectorAll('#galleryGrid .gallery-col'));
    const colTimes = cols.map((c) => Array.from(c.querySelectorAll('.gallery-card')).map((x) => x.dataset.time || ''));
    const topRow = cols.map((c) => {
      const card = c.querySelector('.gallery-card');
      return card ? { t: card.dataset.time || '', x: card.getBoundingClientRect().x } : null;
    }).filter(Boolean).sort((a, b) => a.x - b.x);
    return { colCount: cols.length, colTimes, topTimes: topRow.map((v) => v.t) };
  });
  check(galleryOrderInfo.colCount >= 2, `图集瀑布流应分多列展示，实际列数：${galleryOrderInfo.colCount}`);
  const isDesc = (arr) => arr.every((v, i) => i === 0 || !v || !arr[i - 1] || arr[i - 1] >= v);
  galleryOrderInfo.colTimes.forEach((times, ci) => {
    check(isDesc(times), `图集第 ${ci + 1} 列没有按时间倒序排列：${times.join(' / ')}`);
  });
  check(isDesc(galleryOrderInfo.topTimes), `图集首行从左到右没有按时间倒序排列：${galleryOrderInfo.topTimes.join(' / ')}`);
  // 灯箱右上角关闭按钮的叉叉必须可见（曾被 .btn 的左右 padding 挤成 0 宽只剩白圆块）
  await page.locator('#galleryGrid .gallery-card').first().click();
  await page.waitForSelector('#lightbox.active');
  await page.waitForTimeout(250);
  const lbCloseSize = await page.evaluate(() => {
    const b = document.querySelector('#lightbox > button');
    const s = b && b.querySelector('svg');
    const r = s && s.getBoundingClientRect();
    return r ? { w: Math.round(r.width), h: Math.round(r.height) } : { w: 0, h: 0 };
  });
  check(lbCloseSize.w >= 12 && lbCloseSize.h >= 12, `灯箱关闭按钮的叉叉不可见：${JSON.stringify(lbCloseSize)}`);
  await page.click('#lightbox > button');
  await page.waitForTimeout(200);
  check(await page.locator('#lightbox.active').count() === 0, '点击灯箱关闭按钮后灯箱未关闭');
  // 历史/演示图片 ID（如 g1）编辑描述应可用（修复“无效ID”），随后恢复原文
  const legacyGal = await page.evaluate(() => {
    const it = galleryData.find((x) => x.id === 'g1') || galleryData[0];
    return it ? { id: it.id, desc: it.description || '' } : null;
  });
  check(!!legacyGal, '图集页缺少演示图片');
  if (legacyGal) {
    const cardSel = `.gallery-card[data-id="${legacyGal.id}"]`;
    await page.locator(`${cardSel} .meta button`).first().click();
    await page.waitForSelector('.lw-modal-overlay.show');
    await page.fill('.lw-modal-input', '自动化历史ID描述');
    await page.click('.lw-modal-actions .btn-primary');
    await page.waitForFunction(() => {
      const t = document.getElementById('toast');
      return t && /描述已更新/.test(t.textContent || '');
    }, null, { timeout: 5000 });
    check((await page.evaluate((id) => (galleryData.find((x) => x.id === id) || {}).description, legacyGal.id)) === '自动化历史ID描述', `历史 ID 图片编辑描述失败（无效ID）：${legacyGal.id}`);
    await page.locator(`${cardSel} .meta button`).first().click();
    await page.waitForSelector('.lw-modal-overlay.show');
    await page.fill('.lw-modal-input', legacyGal.desc);
    await page.click('.lw-modal-actions .btn-primary');
    await page.waitForTimeout(400);
  }

  // 上传卡片：未超建议值默认「不压缩」；占位文案正确；点压缩→生成预览→单图查看；
  // 改强度不自动刷新预览，点「更新预览」才刷新
  const galleryBefore = await page.locator('#galleryGrid .gallery-card').count();
  await page.click('#uploadFab');
  await page.setInputFiles('#galleryImage', PHOTO_FIXTURE);
  await page.waitForSelector('.cmp-card');
  const activeChoice = (await page.locator('.cmp-choice.is-active').first().innerText()).trim();
  check(activeChoice === '不压缩', `未超建议值的图片默认应选「不压缩」，实际：${activeChoice}`);
  const phText = await page.evaluate(() => {
    const els = document.querySelectorAll('.cmp-card .cmp-thumb-empty');
    return els.length ? els[els.length - 1].innerText.trim() : '';
  });
  check(phText.includes('选择压缩后查看预览图'), `不压缩时预览占位文案不正确：${phText}`);
  await page.click('.cmp-choice:text-is("压缩")');
  await page.waitForTimeout(150);
  check(await page.locator('.cmp-preview-btn').count() === 1, '选择压缩后应出现「生成预览」按钮');
  await page.click('.cmp-preview-btn');
  await page.waitForFunction(
    () => window.pendingFiles && pendingFiles[0] && pendingFiles[0].compressedFile && !pendingFiles[0].compressing,
    null,
    { timeout: 15000 }
  );
  await page.waitForTimeout(150);
  check(await page.locator('.cmp-card .cmp-thumb img').count() >= 2, '压缩后应显示原图与预览图两张缩略图');
  await page.locator('.cmp-card .cmp-thumb').nth(1).click();
  await page.waitForSelector('#cmpViewerModal', { state: 'visible' });
  check((await page.locator('#cmpViewerLabel').innerText()).includes('预览'), '点击预览图应打开单图查看（预览）');
  await page.click('.cmp-viewer-close');
  await page.locator('.cmp-card .cmp-thumb').nth(0).click();
  await page.waitForSelector('#cmpViewerModal', { state: 'visible' });
  check((await page.locator('#cmpViewerLabel').innerText()).includes('原图'), '点击原图应打开单图查看（原图）');
  await page.click('.cmp-viewer-close');
  const oldPreviewUrl = await page.evaluate(() => pendingFiles[0].compressedUrl);
  await page.locator('.cmp-card input[type=range]').evaluate((el) => {
    el.value = '70';
    el.dispatchEvent(new Event('input', { bubbles: true }));
  });
  await page.waitForTimeout(300);
  const afterDrag = await page.evaluate(() => ({
    url: pendingFiles[0].compressedUrl,
    q: pendingFiles[0].compressQuality,
    pq: pendingFiles[0].previewQuality,
    est: (document.querySelector('.cmp-est') || {}).textContent || '',
  }));
  check(afterDrag.url === oldPreviewUrl, '改压缩强度时不应自动重新生成预览图');
  check(afterDrag.q === 70 && afterDrag.pq === 80, `拖动强度后预览质量应保持不变：${JSON.stringify(afterDrag)}`);
  check(afterDrag.est.includes('更新预览'), `改强度后应提示点「更新预览」：${afterDrag.est}`);
  await page.click('.cmp-preview-btn');
  await page.waitForFunction(() => pendingFiles[0].previewQuality === 70 && !pendingFiles[0].compressing, null, { timeout: 15000 });
  check(await page.evaluate(() => pendingFiles[0].compressedUrl) !== oldPreviewUrl, '点「更新预览」后应刷新预览图');

  // 上传中取消：停止后续上传并给出「已上传 X 个，已取消 Y 个」提示
  await page.fill('#galleryDesc', '自动化取消测试');
  await page.route(/gallery\.php\?id=/, async (route) => {
    const req = route.request();
    if (req.method() === 'POST' && (req.headers()['content-type'] || '').includes('multipart/form-data')) {
      await new Promise((r) => setTimeout(r, 1200));
      // 模拟上传途中取消：不要继续转发到服务端，避免测试数据被真实写入
      try { await route.abort(); } catch (_) {}
    } else {
      await route.continue();
    }
  });
  await page.click('#uploadBtn');
  await page.waitForFunction(() => typeof uploadingNow !== 'undefined' && uploadingNow === true, null, { timeout: 5000 });
  await page.click('#uploadCancelBtn');
  await page.waitForFunction(
    () => {
      const t = document.getElementById('toast');
      return t && /已上传\s*0\s*个，已取消\s*1\s*个/.test(t.textContent || '');
    },
    null,
    { timeout: 8000 }
  );
  check((await page.locator('#uploadModal').evaluate((el) => el.style.display)) === 'none', '取消上传后应关闭上传弹窗');
  await page.unroute(/gallery\.php\?id=/);
  await page.waitForTimeout(700);
  check(await page.locator('#galleryGrid .gallery-card').count() === galleryBefore, '取消上传后不应新增图集条目');

  // 上传卡片移除按钮
  await page.click('#uploadFab');
  await page.setInputFiles('#galleryImage', PHOTO_FIXTURE);
  await page.waitForSelector('.cmp-card');
  check(await page.locator('.cmp-card .cmp-remove').count() === 1, '上传卡片缺少移除按钮');
  await page.click('.cmp-card .cmp-remove');
  check(await page.locator('.cmp-card').count() === 0, '点击卡片移除按钮后没有从上传列表删除');
  await page.click('#uploadCancelBtn');

  // 2.6.3：拖拽任意支持文件（图片/视频）到框内，Ctrl+V 粘贴图片
  await page.click('#uploadFab');
  await page.waitForFunction(() => document.getElementById('uploadModal').style.display === 'flex');
  const dropRes = await page.evaluate(() => {
    function mkFile(name, type, bytes) { return new File([new Uint8Array(bytes)], name, {type}); }
    var dt = new DataTransfer();
    dt.items.add(mkFile('drop-photo.png', 'image/png', [137,80,78,71]));
    dt.items.add(mkFile('drop-video.mp4', 'video/mp4', [0,0,0,24,102,116,121,112]));
    var modal = document.getElementById('uploadModal');
    modal.dispatchEvent(new DragEvent('dragenter', {bubbles:true, cancelable:true, dataTransfer:dt}));
    var active = modal.classList.contains('upload-drop-active');
    modal.dispatchEvent(new DragEvent('dragover', {bubbles:true, cancelable:true, dataTransfer:dt}));
    modal.dispatchEvent(new DragEvent('drop', {bubbles:true, cancelable:true, dataTransfer:dt}));
    return { active, modalActive: modal.classList.contains('upload-drop-active'), names: pendingFiles.map((p) => p.file.name) };
  });
  check(dropRes.active, '拖拽文件到上传框时未高亮');
  check(dropRes.names.includes('drop-photo.png') && dropRes.names.includes('drop-video.mp4'),
    `拖拽图片/视频到框内上传失败：${dropRes.names.join(',')}`);
  check(!dropRes.modalActive, '拖拽结束后上传框高亮未清除');
  const pasteRes = await page.evaluate(() => {
    var b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    var bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
    var dt = new DataTransfer();
    dt.items.add(new File([bytes], 'clip-image.png', {type:'image/png'}));
    var ev = new Event('paste', {bubbles:true, cancelable:true});
    Object.defineProperty(ev, 'clipboardData', {value: dt});
    document.dispatchEvent(ev);
    return { prevented: ev.defaultPrevented, names: pendingFiles.map((p) => p.file.name) };
  });
  check(pasteRes.prevented, '粘贴图片未拦截默认行为');
  check(pasteRes.names.includes('clip-image.png'), `Ctrl+V 粘贴图片失败：${pasteRes.names.join(',')}`);
  for (let i = 0; i < 3; i++) {
    await page.locator('.cmp-card .cmp-remove').first().click();
    await page.waitForTimeout(50);
  }
  check(await page.locator('.cmp-card').count() === 0, '拖拽/粘贴测试后上传列表未清空');
  await page.click('#uploadCancelBtn');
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
  // 右侧饿了么菜单：单一分隔线居中 + 无文字把手（点按收起/展开、直接拖动调宽）
  const menuInfo = await page.evaluate(() => {
    const pane = document.getElementById('dMenuPane');
    const handle = document.getElementById('menuHandle');
    const divider = document.getElementById('menuDivider');
    const track = document.getElementById('dMenuTrack');
    const dishBox = document.getElementById('dMenuDishes');
    const hb = handle ? handle.getBoundingClientRect() : null;
    const dr = divider ? divider.getBoundingClientRect() : null;
    const pr = pane ? pane.getBoundingClientRect() : null;
    return {
      paneBorderLeft: pane ? parseFloat(getComputedStyle(pane).borderLeftWidth) : -1,
      dividerCount: document.querySelectorAll('.d-divider-menu').length,
      handleText: handle ? handle.innerText : '',
      dividerCenterX: dr ? dr.left + dr.width / 2 : -1,
      paneLeft: pr ? pr.left : -1,
      menuWidthPct: pr ? Math.round((window.innerWidth - pr.left) / window.innerWidth * 1000) / 10 : -1,
      handleTop: hb ? Math.round(hb.top) : -1,
      dishes: document.querySelectorAll('.d-menu-dish').length,
      trackExists: !!track,
      mask: dishBox ? (getComputedStyle(dishBox).maskImage || getComputedStyle(dishBox).webkitMaskImage || '') : '',
    };
  });
  check(menuInfo.paneBorderLeft === 0, `菜单栏不应自带额外边框（与分隔线叠成两条）：${menuInfo.paneBorderLeft}`);
  check(menuInfo.dividerCount === 1, '菜单与中间内容之间应只有一条分隔线');
  check(!/点按|长按|拖动/.test(menuInfo.handleText), `菜单把手不应再显示操作提示文字：${menuInfo.handleText}`);
  check(Math.abs(menuInfo.dividerCenterX - menuInfo.paneLeft) <= 4, `菜单分隔线应位于内容区与菜单栏交界处（不能偏进内容区）：center=${menuInfo.dividerCenterX} paneLeft=${menuInfo.paneLeft}`);
  check(Math.abs(menuInfo.menuWidthPct - 24) <= 1, `默认菜单栏宽度应约为 24%（比例异常）：${menuInfo.menuWidthPct}%`);
  check(menuInfo.dishes >= 2 && menuInfo.trackExists, `展示大屏应渲染最近一餐的菜单菜品：${JSON.stringify(menuInfo)}`);
  // 直接按住菜单把手拖动（无需长按）即可调整菜单宽度
  const menuWidthBefore = await page.evaluate(() => parseFloat(getComputedStyle(document.getElementById('displayRoot')).getPropertyValue('--menu-width')) || 24);
  const hbDrag1 = await page.locator('#menuHandle').boundingBox();
  await page.mouse.move(hbDrag1.x + hbDrag1.width / 2, hbDrag1.y + hbDrag1.height / 2);
  await page.mouse.down();
  await page.mouse.move(hbDrag1.x + hbDrag1.width / 2 - 60, hbDrag1.y + hbDrag1.height / 2, { steps: 6 });
  await page.mouse.up();
  await page.waitForTimeout(150);
  const menuWidthAfter = await page.evaluate(() => parseFloat(getComputedStyle(document.getElementById('displayRoot')).getPropertyValue('--menu-width')) || 24);
  check(menuWidthAfter > menuWidthBefore + 1, `按住菜单把手拖动应能调整宽度：${menuWidthBefore} → ${menuWidthAfter}`);
  // 拖回原位，避免影响后续
  const hbDrag2 = await page.locator('#menuHandle').boundingBox();
  await page.mouse.move(hbDrag2.x + hbDrag2.width / 2, hbDrag2.y + hbDrag2.height / 2);
  await page.mouse.down();
  await page.mouse.move(hbDrag2.x + hbDrag2.width / 2 + 60, hbDrag2.y + hbDrag2.height / 2, { steps: 6 });
  await page.mouse.up();
  await page.waitForTimeout(150);
  await page.click('#menuHandle');
  await page.waitForTimeout(150);
  const menuCollapsed = await page.evaluate(() => {
    const root = document.getElementById('displayRoot');
    const hb = document.getElementById('menuHandle').getBoundingClientRect();
    return { collapsed: root.classList.contains('menu-collapsed'), top: Math.round(hb.top), paneDisplay: getComputedStyle(document.getElementById('dMenuPane')).display };
  });
  check(menuCollapsed.collapsed && menuCollapsed.paneDisplay === 'none', '短按菜单把手应收起菜单');
  check(menuCollapsed.top <= 24, `菜单位置收起后把手应固定在顶部，避免遮挡内容：top=${menuCollapsed.top}`);
  await page.click('#menuHandle');
  await page.waitForTimeout(150);
  check(!(await page.evaluate(() => document.getElementById('displayRoot').classList.contains('menu-collapsed'))), '再次短按菜单把手应展开菜单');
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
      const marquee = document.querySelector('.d-hw-marquee');
      if (!marquee) return { animated: false };
      const cs = getComputedStyle(marquee);
      const dur = parseFloat(cs.animationDuration) || 0;
      const copies = marquee.querySelectorAll('.d-hw-scroll').length;
      const fullW = marquee.getBoundingClientRect().width;
      const half = fullW / 2;
      const speed = dur > 0 ? half / dur : 0;
      return {
        animated: cs.animationName === 'dHwMarquee' && cs.animationIterationCount === 'infinite',
        direction: cs.animationDirection,
        timing: cs.animationTimingFunction,
        copies,
        speed,
      };
    } catch (e) {
      return { animated: false, error: String(e) };
    }
  });
  check(hwScroll && hwScroll.animated, '作业长文本没有开启循环滚动');
  if (hwScroll && hwScroll.animated) {
    check(hwScroll.direction === 'normal', `作业应单向循环滚动，实际方向：${hwScroll.direction}`);
    check(hwScroll.timing === 'linear', `作业循环应为匀速线性，实际：${hwScroll.timing}`);
    check(hwScroll.copies === 2, `作业无缝循环应包含两份文本，实际：${hwScroll.copies}`);
    check(hwScroll.speed >= 75, `作业滚动速度过慢：${Math.round(hwScroll.speed)}px/s（2.4.2 应约 1.5 倍）`);
  }

  // 自动无感刷新：相同数据刷新时不重建公告/作业节点，滚动不被打回开头
  const markBefore = await page.evaluate(() => {
    const ann = document.querySelector('.d-marquee-marquee');
    const rows = Array.from(document.querySelectorAll('.d-hw-row'));
    if (ann) {
      ann.__keep = 'ann';
      const anims = ann.getAnimations ? ann.getAnimations() : [];
      window.__annAnim = anims[0] || null;
    }
    rows.forEach((r, i) => { r.__keep = 'row' + i; });
    return {
      annKeep: ann ? ann.__keep : '',
      annTime: window.__annAnim ? window.__annAnim.currentTime : -1,
      rowKeep: rows.map((r) => r.__keep),
    };
  });
  await page.evaluate(() => window.lwDisplayRefresh && window.lwDisplayRefresh());
  await page.waitForTimeout(500);
  const sameState = await page.evaluate(() => {
    const ann = document.querySelector('.d-marquee-marquee');
    const rows = Array.from(document.querySelectorAll('.d-hw-row'));
    return {
      annNodeSame: !!ann && ann.__keep === 'ann',
      annTime: window.__annAnim ? window.__annAnim.currentTime : -1,
      rowSame: rows.map((r) => r.__keep),
    };
  });
  check(sameState.annNodeSame, '数据未变时自动刷新重建了公告跑马灯节点');
  if (markBefore.annTime >= 0) {
    check(sameState.annTime > markBefore.annTime, `数据未变时自动刷新把公告动画重置了：${markBefore.annTime} → ${sameState.annTime}`);
  }
  check(JSON.stringify(sameState.rowSame) === JSON.stringify(markBefore.rowKeep), `数据未变时自动刷新重建了作业行节点：${JSON.stringify(markBefore.rowKeep)} → ${JSON.stringify(sameState.rowSame)}`);

  // 局部刷新：只改一科作业内容时，未变化作业行保留原节点与滚动
  const baseDisplay = await page.evaluate(async () => {
    const r = await fetch(`display.php?json=1&id=${encodeURIComponent(DISPLAY_CID)}`);
    return await r.json();
  });
  if (baseDisplay && baseDisplay.homework && baseDisplay.homework.items && baseDisplay.homework.items.length >= 2) {
    const mod = JSON.parse(JSON.stringify(baseDisplay));
    mod.homework.items[0].content = mod.homework.items[0].content + '（新增要求）';
    await page.route(/display\.php\?json=1/, async (route) => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mod) });
    });
    await page.evaluate(() => window.lwDisplayRefresh && window.lwDisplayRefresh());
    await page.waitForFunction(
      () => {
        const first = document.querySelector('.d-hw-row .d-hw-content');
        return first && (first.textContent || '').includes('（新增要求）');
      },
      null,
      { timeout: 5000 }
    );
    const partial = await page.evaluate(() => Array.from(document.querySelectorAll('.d-hw-row')).map((r) => ({ keep: r.__keep || '', text: (r.querySelector('.d-hw-scroll') || {}).textContent || '' })));
    check(partial[0].text.includes('（新增要求）'), `变化的作业行内容未更新：${partial[0].text}`);
    check(partial[1].keep === 'row1', `未变化的作业行不应重建，实际标记：${JSON.stringify(partial)}`);
    await page.unroute(/display\.php\?json=1/);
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

  // ==================== 管理员后台（登录 + AI 配置输入 + 布局不截断） ====================
  // 演示种子（seed_demo.php）固定使用 admin12345；CI 未显式传 LW_ADMIN_PASSWORD 时也能覆盖管理员页回归
  const adminPw = process.env.LW_ADMIN_PASSWORD || (CID === 'demo001' ? 'admin12345' : '');
  if (adminPw) {
    await page.goto(`${BASE}/admin.php`, { waitUntil: 'load' });
    await page.fill('input[name="password"]', adminPw);
    await page.click('form button[type="submit"]');
    await page.waitForSelector('.admin-shell', { timeout: 15000 });
    await page.waitForTimeout(200);
    const adminLayout = await page.evaluate(() => {
      const shell = document.querySelector('.admin-shell');
      const main = document.querySelector('.admin-main');
      const side = document.querySelector('.admin-side');
      return {
        docH: document.documentElement.scrollHeight,
        vh: window.innerHeight,
        shellBottom: Math.round(shell.getBoundingClientRect().bottom),
        mainBottom: Math.round(main.getBoundingClientRect().bottom),
        mainOverflowY: getComputedStyle(main).overflowY,
        sideFixedTop: Math.round(side.getBoundingClientRect().top),
      };
    });
    check(adminLayout.docH <= adminLayout.vh + 1, `管理员页出现整页纵向溢出（悬浮侧栏会跟着滚）：${JSON.stringify(adminLayout)}`);
    check(adminLayout.shellBottom <= adminLayout.vh + 1 && adminLayout.mainBottom <= adminLayout.vh + 1, `管理员页底部超出视口被截断：${JSON.stringify(adminLayout)}`);
    check(['auto', 'scroll'].includes(adminLayout.mainOverflowY), `管理员页右侧内容区应独立滚动：${adminLayout.mainOverflowY}`);
    await page.click('.admin-side a[href="#sec-ai"]');
    await page.waitForTimeout(200);
    await page.click('#sec-ai button[onclick*="openAiModal"]');
    await page.waitForSelector('#aiModal.active');
    await page.waitForTimeout(150);
    const epBox = await page.locator('#aiEndpoint').boundingBox();
    check(!!epBox && epBox.width > 120 && epBox.height > 20, `管理员 AI 配置弹窗接口地址输入框不可见：${JSON.stringify(epBox)}`);
    await page.click('#aiEndpoint');
    await page.fill('#aiEndpoint', 'https://api.example.com/v1');
    check((await page.inputValue('#aiEndpoint')) === 'https://api.example.com/v1', '管理员界面无法输入 AI 请求地址');
    await page.click('#aiModal .adm-x');
    await page.waitForTimeout(100);
    check(await page.locator('#aiModal.active').count() === 0, 'AI 配置弹窗关闭按钮无效');

    // ==================== 2.6.4：管理员双架构 APK 管理 + 下载页关联 ====================
    const ensureAppSection = async () => {
      await page.click('.admin-side a[href="#sec-app"]');
      await page.waitForSelector('#sec-app .apk-grid', { state: 'visible', timeout: 10000 });
      await page.waitForTimeout(150);
    };
    const readDownloadPage = async () => {
      const dl = await context.newPage();
      try {
        await dl.goto(`${BASE}/download_app.php`, { waitUntil: 'load' });
        return await dl.evaluate(() => {
          const cards = Array.from(document.querySelectorAll('.dl-abi')).map((el) => {
            const a = el.querySelector('a.btn');
            return {
              abi: el.dataset.abi || '',
              source: el.dataset.source || '',
              href: a ? a.getAttribute('href') || '' : '',
              download: a ? a.getAttribute('download') || '' : '',
              text: el.textContent || '',
            };
          });
          return { count: cards.length, cards };
        });
      } finally {
        await dl.close();
      }
    };
    const removeCardApk = async (abi) => {
      const btn = page.locator(`.apk-card[data-abi="${abi}"] button.btn-danger`);
      if ((await btn.count()) === 0) return false;
      await btn.click();
      await page.waitForSelector('.lw-modal-overlay.show .lw-modal', { timeout: 5000 });
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.click('.lw-modal-overlay.show .lw-modal-actions .btn-danger'),
      ]);
      await ensureAppSection();
      return true;
    };
    const uploadApk = async (abi, name, payload) => {
      const buffer = Buffer.concat([Buffer.from([0x50, 0x4b, 0x03, 0x04]), Buffer.from(payload)]);
      await page.setInputFiles(`#apkFile-${abi}`, {
        name,
        mimeType: 'application/vnd.android.package-archive',
        buffer,
      });
      const hint = (await page.textContent(`#apkPick-${abi}`)) || '';
      check(hint.includes(name), `选择 ${abi} APK 后上传区未显示文件名：${hint}`);
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.click(`.apk-submit[data-abi="${abi}"]`),
      ]);
      await ensureAppSection();
    };

    await ensureAppSection();
    check(await page.locator('#sec-app .apk-card').count() === 2, '管理员 APP 发布区应显示两张架构卡片');
    check(await page.locator('.apk-card[data-abi="arm64-v8a"] .apk-drop').count() === 1, '缺少 arm64-v8a 上传拖拽区');
    check(await page.locator('.apk-card[data-abi="armeabi-v7a"] .apk-drop').count() === 1, '缺少 armeabi-v7a 上传拖拽区');
    check((await page.textContent('.apk-card[data-abi="arm64-v8a"]'))?.includes('推荐'), 'arm64-v8a 卡片缺少「推荐」标识');

    // 清掉可能残留的本地上传包（保证测试可重复），初始应为 GitHub 回退
    for (const abi of ['arm64-v8a', 'armeabi-v7a']) {
      if (await page.locator(`.apk-card[data-abi="${abi}"] button.btn-danger`).count()) {
        await removeCardApk(abi);
      }
    }
    // 未发布过任何版本时，上传会按规则要求先「发布新版本」；这里先走一遍发布流程
    const mgrSubText = (await page.textContent('.apk-manager-sub')) || '';
    if (mgrSubText.includes('v未发布')) {
      const pubForm = page.locator('#sec-app form:has(input[name="action"][value="publish_version"])');
      await pubForm.locator('input[name="version"]').fill('2.5.4');
      await pubForm.locator('input[name="notes"]').fill('端到端 APK 上传测试');
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        pubForm.locator('button[type="submit"]').click(),
      ]);
      await ensureAppSection();
    }
    let dlInfo = await readDownloadPage();
    check(dlInfo.count === 2, `下载页应显示两张架构卡片：${JSON.stringify(dlInfo)}`);
    check(
      dlInfo.cards.every((c) => c.source === 'github' && c.href.includes('github.com/CH-Hu-Bill/MoXie/releases/download/apk-latest/')),
      `未上传时下载页应回退到 GitHub 最新包：${JSON.stringify(dlInfo.cards)}`
    );

    // 上传 arm64：下载页应立即改用本地文件
    await uploadApk('arm64-v8a', 'custom-arm64.apk', 'arm64-payload');
    let arm64Card = (await page.textContent('.apk-card[data-abi="arm64-v8a"]')) || '';
    check(arm64Card.includes('管理员上传') && arm64Card.includes('custom-arm64.apk'), `上传后 arm64 卡片状态错误：${arm64Card}`);
    check(await page.locator('.apk-card[data-abi="arm64-v8a"] button:has-text("移除安装包")').count() === 1, '上传后未出现移除按钮');
    dlInfo = await readDownloadPage();
    let arm64Dl = dlInfo.cards.find((c) => c.abi === 'arm64-v8a');
    let armDl = dlInfo.cards.find((c) => c.abi === 'armeabi-v7a');
    check(
      arm64Dl && arm64Dl.source === 'local' && arm64Dl.href === 'apk/listenwrite-arm64-v8a.apk'
        && arm64Dl.download.startsWith('ListenWrite-v') && arm64Dl.download.endsWith('-arm64-v8a.apk'),
      `下载页 arm64 未指向管理员上传包：${JSON.stringify(arm64Dl)}`
    );
    check(armDl && armDl.source === 'github' && armDl.href.includes('app-armeabi-v7a-release.apk'), `未上传的 armeabi 架构应继续回退 GitHub：${JSON.stringify(armDl)}`);
    const localRes = await fetch(`${BASE}/apk/listenwrite-arm64-v8a.apk`);
    const localBuf = Buffer.from(await localRes.arrayBuffer());
    check(localRes.status === 200 && localBuf.length > 4 && localBuf[0] === 0x50 && localBuf[1] === 0x4b, `下载页本地 APK 文件不可访问：status=${localRes.status} len=${localBuf.length}`);

    // 拖拽 armeabi：经过卡片高亮，放下后选中文件并上传
    const dropRes = await page.evaluate(() => {
      const card = document.querySelector('.apk-card[data-abi="armeabi-v7a"]');
      const dt = new DataTransfer();
      dt.items.add(new File([new Uint8Array([0x50, 0x4b, 0x03, 0x04, 97, 114, 109])], 'custom-armeabi.apk', { type: 'application/vnd.android.package-archive' }));
      card.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
      const highlighted = !!card.querySelector('.apk-drop.is-drag');
      card.dispatchEvent(new DragEvent('dragleave', { bubbles: true, cancelable: true, dataTransfer: dt }));
      const cleared = !card.querySelector('.apk-drop.is-drag');
      card.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
      card.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
      const input = document.getElementById('apkFile-armeabi-v7a');
      const hint = document.getElementById('apkPick-armeabi-v7a');
      return {
        highlighted,
        cleared,
        files: input.files ? input.files.length : 0,
        name: input.files && input.files[0] ? input.files[0].name : '',
        hint: hint ? hint.textContent : '',
      };
    });
    check(dropRes.highlighted && dropRes.cleared, `拖拽经过/离开卡片时高亮状态异常：${JSON.stringify(dropRes)}`);
    check(dropRes.files === 1 && dropRes.name === 'custom-armeabi.apk' && dropRes.hint.includes('custom-armeabi.apk'), `拖拽 APK 到卡片未正确选中：${JSON.stringify(dropRes)}`);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('.apk-submit[data-abi="armeabi-v7a"]'),
    ]);
    await ensureAppSection();
    let armeabiCard = (await page.textContent('.apk-card[data-abi="armeabi-v7a"]')) || '';
    check(armeabiCard.includes('管理员上传') && armeabiCard.includes('custom-armeabi.apk'), `拖拽上传后 armeabi 卡片状态错误：${armeabiCard}`);
    dlInfo = await readDownloadPage();
    check(
      dlInfo.cards.every((c) => c.source === 'local' && c.href.startsWith('apk/listenwrite-')),
      `双架构都上传后下载页应全部使用本地包：${JSON.stringify(dlInfo.cards)}`
    );

    // 替换 arm64：需要自定义确认框确认，确认后下载页文件内容更新
    const newArm64 = Buffer.concat([Buffer.from([0x50, 0x4b, 0x03, 0x04]), Buffer.from('arm64-v2-payload')]);
    await page.setInputFiles('#apkFile-arm64-v8a', { name: 'custom-arm64-v2.apk', mimeType: 'application/vnd.android.package-archive', buffer: newArm64 });
    await page.click('.apk-submit[data-abi="arm64-v8a"]');
    await page.waitForSelector('.lw-modal-overlay.show .lw-modal', { timeout: 5000 });
    check((await page.textContent('.lw-modal-overlay.show .lw-modal-title'))?.includes('替换安装包'), '替换 APK 未弹出确认框');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('.lw-modal-overlay.show .lw-modal-actions .btn-primary'),
    ]);
    await ensureAppSection();
    arm64Card = (await page.textContent('.apk-card[data-abi="arm64-v8a"]')) || '';
    check(arm64Card.includes('custom-arm64-v2.apk'), `替换后 arm64 卡片未显示新文件名：${arm64Card}`);
    const localRes2 = await fetch(`${BASE}/apk/listenwrite-arm64-v8a.apk`);
    const localBuf2 = Buffer.from(await localRes2.arrayBuffer());
    check(localRes2.status === 200 && localBuf2.length === newArm64.length, `替换后本地 APK 文件未更新：len=${localBuf2.length}/${newArm64.length}`);

    // 移除 armeabi：确认后该架构回退 GitHub，arm64 不受影响
    check(await removeCardApk('armeabi-v7a'), '未能移除 armeabi-v7a 安装包');
    armeabiCard = (await page.textContent('.apk-card[data-abi="armeabi-v7a"]')) || '';
    check(armeabiCard.includes('GitHub 最新') && armeabiCard.includes('尚未上传'), `移除后 armeabi 卡片未回退 GitHub：${armeabiCard}`);
    dlInfo = await readDownloadPage();
    armDl = dlInfo.cards.find((c) => c.abi === 'armeabi-v7a');
    arm64Dl = dlInfo.cards.find((c) => c.abi === 'arm64-v8a');
    check(armDl && armDl.source === 'github' && arm64Dl && arm64Dl.source === 'local', `移除 armeabi 后下载页来源状态错误：${JSON.stringify(dlInfo.cards)}`);

    // 清理 arm64，恢复初始状态
    check(await removeCardApk('arm64-v8a'), '未能移除 arm64-v8a 安装包');
    dlInfo = await readDownloadPage();
    check(dlInfo.cards.every((c) => c.source === 'github'), `清理后下载页应恢复 GitHub 回退：${JSON.stringify(dlInfo.cards)}`);
    assertNoConsoleErrors('管理员页面');
  }

  // 减少动效（Windows 关闭系统动画时 Edge 会启用）下公告仍保持循环滚动
  // 严格闭环下展示页需要班级登录 Cookie（或配置 display token）；复用已登录会话
  const rmCtx = await browser.newContext({
    viewport: { width: 1280, height: 720 },
    reducedMotion: 'reduce',
    storageState: await context.storageState(),
  });
  const rmPage = await rmCtx.newPage();
  try {
    await rmPage.goto(`${BASE}/display.php?id=${CID}`, { waitUntil: 'load' });
    await rmPage.waitForTimeout(900);
    const annMotion = await rmPage.evaluate(() => {
      const el = document.querySelector('.d-marquee-marquee') || document.querySelector('.d-marquee-text');
      if (!el) return null;
      const cs = getComputedStyle(el);
      return { name: cs.animationName, duration: parseFloat(cs.animationDuration) || 0, iterations: cs.animationIterationCount };
    });
    check(annMotion !== null, '渲染动效下：展示页公告节点缺失');
    if (annMotion) {
      check(annMotion.name !== 'none', '减少动效下展示页公告没有应用动画');
      check(annMotion.iterations === 'infinite' && annMotion.duration > 1, `减少动效下展示页公告动画被压缩：${JSON.stringify(annMotion)}`);
    }
  } finally {
    await rmCtx.close();
  }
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
