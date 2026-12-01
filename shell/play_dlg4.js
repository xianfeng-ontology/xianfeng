/* Playwright v4：抓完整登录请求 URL 保存到文件（供纯 API 对比） */
const { chromium } = require('playwright-core');
const fs = require('fs');
const BASE = 'http://10.2.64.31:9999';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

(async () => {
  const browser = await chromium.launch({ executablePath: EDGE, headless: true, args: ['--no-sandbox'] });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  let loginUrl = '';
  let loginHeaders = {};
  page.on('request', req => {
    if (req.url().includes('/api/unit/login')) {
      loginUrl = req.url();
      loginHeaders = req.headers();
      fs.writeFileSync('login_url_sample.txt', loginUrl);
      fs.writeFileSync('login_headers_sample.json', JSON.stringify(loginHeaders, null, 1));
      console.log('✅ 已保存登录请求样本（长度 ' + loginUrl.length + '）');
    }
  });
  await page.goto(BASE + '/login/', { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(3000);
  const userInput = page.locator('input[type=text]:not([disabled])').first();
  await userInput.fill('$$ROOT').catch(() => {});
  const pwdInput = page.locator('input[type=password]').first();
  await pwdInput.fill('BigLogic@2025').catch(() => {});
  await page.waitForTimeout(400);
  await page.evaluate(() => {
    const btns = [...document.querySelectorAll('button')];
    const target = btns.find(b => /登\s*录|登录/.test(b.textContent));
    if (target) target.click();
  });
  await page.waitForTimeout(5000);
  console.log('登录后 URL:', page.url());
  if (!loginUrl) console.log('⚠️ 未抓到登录请求');
  await browser.close();
})().catch(e => { console.error('❌', e.message); process.exit(1); });
