/* Playwright v2：登录需先选单位 → 抓单位列表 API + 登录请求/响应 + 界面截图 */
const { chromium } = require('playwright-core');

const BASE = 'http://10.2.64.31:9999';
const DESK = '/run/M_x10P_x10210Y10R10I10I10L10x10';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

(async () => {
  const browser = await chromium.launch({ executablePath: EDGE, headless: true, args: ['--no-sandbox'] });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();

  // 抓所有 API 请求（单位列表 + 登录）
  page.on('request', req => {
    const u = req.url();
    if (u.includes('/api/')) {
      console.log(`[REQ] ${req.method()} ${u.replace(BASE, '')}`);
      if (u.includes('login') || u.includes('unit')) console.log('  BODY:', (req.postData() || '').slice(0, 300));
    }
  });
  page.on('response', async res => {
    const u = res.url();
    if (u.includes('/api/')) {
      const t = await res.text().catch(() => '');
      if (u.includes('login') || u.includes('unit') || u.includes('org')) console.log(`[RES] ${res.status()} ${u.replace(BASE, '')} → ${t.slice(0, 400)}`);
    }
  });

  await page.goto(BASE + '/login/', { timeout: 25000 }).catch(e => console.log('goto warn:', e.message));
  await page.waitForTimeout(3000);
  console.log('标题:', await page.title());
  await page.screenshot({ path: 'dlg_login.png' });

  // 1) 单位选择：点击 disabled 单位框 → 下拉
  const unitInput = page.locator('input[placeholder*="单位"]').first();
  await unitInput.click({ timeout: 5000 }).catch(async () => {
    // 点击外层触发
    await page.locator('.el-select, .login-name-area').first().click({ timeout: 3000 }).catch(() => {});
  });
  await page.waitForTimeout(1500);
  await page.screenshot({ path: 'dlg_unit_open.png' });
  // 下拉选项
  const options = page.locator('.el-select-dropdown__item, .el-select-dropdown li, li[role="option"]');
  const cnt = await options.count().catch(() => 0);
  console.log('单位下拉选项数:', cnt);
  if (cnt > 0) {
    const firstText = await options.first().innerText().catch(() => '');
    console.log('第一个单位:', firstText.trim());
    await options.first().click().catch(() => {});
    await page.waitForTimeout(1000);
  }

  // 2) 填用户名（找非 disabled 的文本输入框）
  const inputs = page.locator('input');
  const ic = await inputs.count();
  for (let i = 0; i < ic; i++) {
    const isPwd = await inputs.nth(i).getAttribute('type').catch(() => '');
    const isDis = await inputs.nth(i).isDisabled().catch(() => true);
    const ph = await inputs.nth(i).getAttribute('placeholder').catch(() => '');
    console.log(`input[${i}] type=${isPwd} disabled=${isDis} ph=${ph}`);
  }
  // 用户名：$$ROOT
  const nameInput = page.locator('input[type="text"]:not([disabled])').first();
  await nameInput.fill('$$ROOT');
  const pwdInput = page.locator('input[type="password"]').first();
  await pwdInput.fill('BigLogic@2025');
  await page.waitForTimeout(500);
  await page.screenshot({ path: 'dlg_filled.png' });

  // 3) 登录
  await page.locator('.login-button, button.login-button, .login-right-box button').first().click({ timeout: 5000 }).catch(async () => { await page.keyboard.press('Enter'); });
  await page.waitForTimeout(5000);
  await page.screenshot({ path: 'dlg_after_login.png' });
  console.log('登录后 URL:', page.url());
  console.log('登录后标题:', await page.title());

  // 4) 目标桌面页
  await page.goto(BASE + DESK, { timeout: 25000 }).catch(e => console.log('desk warn:', e.message));
  await page.waitForTimeout(6000);
  await page.screenshot({ path: 'dlg_desk.png' });
  const txt = await page.evaluate(() => document.body.innerText.slice(0, 2000)).catch(() => '');
  console.log('=== 桌面页文本 ===');
  console.log(txt);

  await browser.close();
  console.log('✅ 完成');
})().catch(e => { console.error('❌', e.message); process.exit(1); });
