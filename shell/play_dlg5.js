/* Playwright v5：同页面周期抓 BIGLOGIC + 登录 URL + Version 头（验证签名算法） */
const { chromium } = require('playwright-core');
const fs = require('fs');
const BASE = 'http://10.2.64.31:9999';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';

(async () => {
  const browser = await chromium.launch({ executablePath: EDGE, headless: true, args: ['--no-sandbox'] });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  let loginUrl = '', loginVersion = '', loginFullHeaders = null;
  page.on('request', req => {
    if (req.url().includes('/api/unit/login')) {
      loginUrl = req.url();
      loginFullHeaders = req.headers();
      loginVersion = req.headers()['version'] || '';
      fs.writeFileSync('login_sample_full.json', JSON.stringify({ url: loginUrl, headers: loginFullHeaders }, null, 1));
    }
  });
  await page.goto(BASE + '/login/', { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(3000);
  // 抓 BIGLOGIC（同一页面）
  const biglogic = await page.evaluate(() => ({
    tick: (window.BIGLOGIC && window.BIGLOGIC.tick) || '',
    cs: (window.BIGLOGIC && window.BIGLOGIC.cs) || '',
    version: (window.BIGLOGIC && window.BIGLOGIC.version) || '',
  })).catch(() => ({}));
  console.log('BIGLOGIC:', JSON.stringify(biglogic));
  fs.writeFileSync('login_biglogic.json', JSON.stringify(biglogic));
  // 填表登录
  await page.locator('input[type=text]:not([disabled])').first().fill('$$ROOT').catch(() => {});
  await page.locator('input[type=password]').first().fill('BigLogic@2025').catch(() => {});
  await page.waitForTimeout(400);
  await page.evaluate(() => {
    const btns = [...document.querySelectorAll('button')];
    const t = btns.find(b => /登\s*录|登录/.test(b.textContent));
    if (t) t.click();
  });
  await page.waitForTimeout(6000);
  console.log('登录后 URL:', page.url());
  console.log('Version 头:', loginVersion);
  if (loginUrl) console.log('登录 URL data 段长度:', (loginUrl.split('?')[1] || '').length);
  await browser.close();
})().catch(e => { console.error('❌', e.message); process.exit(1); });
