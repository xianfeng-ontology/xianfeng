/* Playwright 登录「大逻辑」平台：抓真实请求/响应样本 + 截图看界面
   环境：NODE_PATH 指向 workspace（playwright-core 已装）+ 系统 Edge */
const { chromium } = require('playwright-core');

const BASE = 'http://10.2.64.31:9999';
const DESK = '/run/M_x10P_x10210Y10R10I10I10L10x10';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

(async () => {
  const browser = await chromium.launch({
    executablePath: EDGE,
    headless: true,
    args: ['--no-sandbox', '--ignore-certificate-errors'],
  });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();

  // 抓登录请求与响应（破解 es 加密的黄金样本）
  page.on('request', req => {
    if (req.url().includes('/api/unit/login')) {
      console.log('=== 登录请求 ===');
      console.log('URL:', req.url());
      console.log('Method:', req.method());
      console.log('Headers:', JSON.stringify(req.headers(), null, 1).slice(0, 600));
      console.log('Body:', req.postData() ? req.postData().slice(0, 600) : '无');
    }
  });
  page.on('response', async res => {
    if (res.url().includes('/api/unit/login')) {
      console.log('=== 登录响应 ===');
      console.log('Status:', res.status());
      const t = await res.text().catch(() => '');
      console.log('Body:', t.slice(0, 600));
    }
  });

  // 1) 打开登录页
  await page.goto(BASE + '/login/', { timeout: 20000, waitUntil: 'networkidle' }).catch(e => console.log('goto warn:', e.message));
  await page.waitForTimeout(2500);
  console.log('=== 登录页标题 ===', await page.title());
  // 输入框定位：userName / passWord
  const inputs = await page.locator('input').count();
  console.log('input 数量:', inputs);
  // 填用户名（先试 $$ROOT）
  const nameInput = page.locator('input').nth(0);
  await nameInput.fill('$$ROOT');
  const pwdInput = page.locator('input[type="password"]');
  await pwdInput.fill('BigLogic@2025');
  await page.waitForTimeout(500);
  await page.screenshot({ path: 'dlg_login_filled.png' });

  // 2) 点登录按钮
  await page.locator('.login-button, button[type="submit"], button.login-button').first().click({ timeout: 5000 }).catch(async () => {
    // 兜底：回车提交
    await page.keyboard.press('Enter');
  });
  await page.waitForTimeout(4000);
  await page.screenshot({ path: 'dlg_after_login.png' });

  // 3) 当前 URL / 标题
  console.log('=== 登录后 URL:', page.url());
  console.log('=== 标题:', await page.title());

  // 4) 访问目标桌面页
  await page.goto(BASE + DESK, { timeout: 20000 }).catch(e => console.log('desk goto warn:', e.message));
  await page.waitForTimeout(5000);
  console.log('=== 桌面页标题:', await page.title());
  await page.screenshot({ path: 'dlg_desk.png', fullPage: false });
  // 抓桌面页文本概览
  const bodyText = await page.evaluate(() => document.body.innerText.slice(0, 1500));
  console.log('=== 桌面页文本 ===');
  console.log(bodyText);

  await browser.close();
  console.log('✅ 完成，截图: dlg_login_filled.png / dlg_after_login.png / dlg_desk.png');
})().catch(e => { console.error('❌', e.message); process.exit(1); });
