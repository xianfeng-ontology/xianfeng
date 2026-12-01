/* Playwright v3：分析登录页 DOM + 精准登录（含单位选择）+ 抓登录请求样本 */
const { chromium } = require('playwright-core');
const BASE = 'http://10.2.64.31:9999';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

(async () => {
  const browser = await chromium.launch({ executablePath: EDGE, headless: true, args: ['--no-sandbox'] });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  page.on('request', req => {
    const u = req.url();
    if (u.includes('/api/unit/login') || u.includes('unit') && u.includes('list') || u.includes('/api/unit')) {
      console.log(`[REQ] ${req.method()} ${u.replace(BASE, '')} BODY:${(req.postData() || '').slice(0, 200)}`);
    }
  });
  page.on('response', async res => {
    const u = res.url();
    if (u.includes('/api/unit/')) {
      console.log(`[RES] ${res.status()} ${u.replace(BASE, '').slice(0, 90)} → ${(await res.text().catch(() => '')).slice(0, 300)}`);
    }
  });
  await page.goto(BASE + '/login/', { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(3000);
  // 登录区 DOM 概览（按钮/可点元素/文本）
  const info = await page.evaluate(() => {
    const btns = [...document.querySelectorAll('button, .login-button, [class*=login]')].slice(0, 10).map(b => (b.className || '') + '|' + (b.textContent || '').trim().slice(0, 20));
    const els = [...document.querySelectorAll('.el-select, [class*=select]')].slice(0, 6).map(e => e.className + '|' + (e.textContent || '').trim().slice(0, 25));
    const placeholders = [...document.querySelectorAll('input')].map(i => `[${i.type}]${i.placeholder}|dis=${i.disabled}`).slice(0, 10);
    return { btns, els, placeholders, bodyHead: document.body.innerText.slice(0, 400) };
  });
  console.log('=== 登录区结构 ===');
  console.log('按钮:', JSON.stringify(info.btns));
  console.log('选择器:', JSON.stringify(info.els));
  console.log('输入框:', JSON.stringify(info.placeholders));

  // 单位选择：点击 el-select 外壳（触发下拉）
  const select = page.locator('.el-select').first();
  const sc = await select.count();
  console.log('el-select 数量:', sc);
  if (sc > 0) {
    await select.click({ timeout: 3000 }).catch(async () => { await page.mouse.click(700, 300); });
    await page.waitForTimeout(2000);
    const opts = await page.evaluate(() => {
      const items = document.querySelectorAll('.el-select-dropdown__item, li[role=option], .el-scrollbar__view li, [class*=option]');
      return [...items].map(i => i.textContent.trim()).slice(0, 15);
    });
    console.log('下拉选项:', JSON.stringify(opts));
    if (opts.length > 0) {
      await page.locator('.el-select-dropdown__item').first().click().catch(() => {});
      await page.waitForTimeout(800);
    }
  }

  // 填用户名密码（$$ROOT 超管）
  const userInput = page.locator('input[type=text]:not([disabled])').first();
  await userInput.fill('$$ROOT').catch(() => {});
  const pwdInput = page.locator('input[type=password]').first();
  await pwdInput.fill('BigLogic@2025').catch(() => {});
  await page.waitForTimeout(400);

  // 找登录按钮并点击（按钮含"登 录"/"登录"文本）
  const clicked = await page.evaluate(() => {
    const btns = [...document.querySelectorAll('button')];
    const target = btns.find(b => /登\s*录|登录/.test(b.textContent)) || btns.find(b => b.className.includes('login'));
    if (target) { target.click(); return true; }
    return false;
  });
  console.log('登录按钮点击:', clicked);
  await page.waitForTimeout(6000);
  console.log('登录后 URL:', page.url());
  await page.screenshot({ path: 'dlg_login_result.png' });

  // 若成功：访问桌面页
  if (!page.url().includes('/login')) {
    await page.goto(BASE + '/run/M_x10P_x10210Y10R10I10I10L10x10', { timeout: 25000 }).catch(() => {});
    await page.waitForTimeout(6000);
    const txt = await page.evaluate(() => document.body.innerText.slice(0, 3000)).catch(() => '');
    console.log('=== 登录后桌面页 ===');
    console.log(txt);
    await page.screenshot({ path: 'dlg_logged_desk.png' });
  }
  await browser.close();
  console.log('✅ 完成');
})().catch(e => { console.error('❌', e.message); process.exit(1); });
