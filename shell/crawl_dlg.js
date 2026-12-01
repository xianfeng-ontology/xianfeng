/* 大逻辑平台采集 · 纯 API 版（serial 签名破解完成）
   登录：POST /api/unit/login/?data={es}&code=&state=&$$tick=&$$ticks=&$$serial=
   serial = md5($$tick + '_' + unitGroup + '_' + unitId + '_' + userId) + 4位随机
   登录后：带 user 信息访问组织资源模型数据 API */
const fs = require('fs');
const crypto = require('crypto');

const BASE = 'http://10.2.64.31:9999';
const USER = '$$ROOT';
const PASS = 'BigLogic@2025';

/* ---------- 提取 webpack 模块（es 加密） ---------- */
const appSrc = fs.readFileSync(__dirname + '/app_dlg.js', 'utf8');
function extractModule(src, id) {
  const at = src.indexOf(id + ':function');
  if (at < 0) return null;
  const start = src.indexOf('function', at);
  let i = src.indexOf('{', start);
  let depth = 0;
  for (; i < src.length; i++) {
    const ch = src[i];
    if (ch === '{') depth++;
    else if (ch === '}') { depth--; if (depth === 0) return src.slice(start, i + 1); }
  }
  return null;
}
const stub = function (id) {
  const h = typeof id === 'number' ? '0x' + id.toString(16) : id;
  if (h === '0xd063') return { Z: md5Z };
  throw new Error('req ' + h);
};
const m1 = { exports: {} };
new Function('module', 'exports', 'require', 'return (' + extractModule(appSrc, '0xd063') + ');')()(m1, m1.exports, stub);
const md5Z = m1.exports.Z || m1.exports;
const m2 = { exports: {} };
new Function('module', 'exports', 'require', 'return (' + extractModule(appSrc, '0xe6fe') + ');')()(m2, m2.exports, stub);
const fqZ = m2.exports.Z || m2.exports;

/* ---------- 工具 ---------- */
const log = (m) => console.log(`[${new Date().toLocaleTimeString('zh-CN', { hour12: false })}] ${m}`);
const md5hex = (s) => crypto.createHash('md5').update(String(s), 'utf8').digest('hex');
const fromB64 = (s) => { try { return Buffer.from(s, 'base64').toString('utf8'); } catch (e) { return ''; } };

let user = { unitGroup: undefined, unitId: undefined, id: undefined, userName: undefined }; // 未登录状态
let cookieJar = '';
const cookies = () => (cookieJar ? { Cookie: cookieJar } : {});
function absorbCookies(res) {
  const sc = res.headers.getSetCookie ? res.headers.getSetCookie() : [];
  for (const c of sc) { const kv = c.split(';')[0]; if (kv) cookieJar = kv + '; ' + cookieJar; }
}

/* 页面级常量（BIGLOGIC）：tick=页面加载时间戳、cs=页面 cs 常量（logic.cs = md5(cs)） */
let PAGE_TICK = 0;   // 页面加载 tick
let LOGIC_CS = '';   // logic.cs = md5(cs 常量)
let VERSION = '2.9.4'; // 平台版本（样本头）

/* 抓登录页 BIGLOGIC（tick/cs） */
async function fetchBIGLOGIC() {
  const res = await fetch(BASE + '/login/', { headers: { 'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0' } });
  const html = await res.text();
  const tm = html.match(/tick\s*:\s*"(\d+)"/);
  const cm = html.match(/cs\s*:\s*"([a-f0-9]{20,})"/);
  if (tm) PAGE_TICK = Number(tm[1]);
  if (cm) LOGIC_CS = md5hex(cm[1]);
  log('BIGLOGIC: tick=' + PAGE_TICK + ' · cs=md5(' + (cm ? cm[1].slice(0, 8) + '…' : '?') + ')');
}

/* 生成请求签名参数（getBaseRequestParam + getToken 等价） */
function reqParams(extra = {}) {
  const tick = Date.now();
  const base = { ...extra };
  base['$$unitGroup'] = user.unitGroup;
  base['$$unitId'] = user.unitId;
  base['$$userId'] = user.id;
  base['$$userName'] = user.userName;
  base['$$tick'] = tick;
  base['$$ticks'] = 3000 + Math.floor(Math.random() * 2500); // 伪装页面停留 3-5.5s（防机器人快速提交）
  const fE = tick + '_' + user.unitGroup + '_' + user.unitId + '_' + user.id;
  base['$$serial'] = md5hex(fE) + String(Math.floor(Math.random() * 10000)).padStart(4, '0');
  return base;
}

/* 生成请求签名头（getRequestHead 等价）：Version = $version + '_' + md5(base64(键值串 + logic.cs)) */
function signHeaders(params) {
  // 键值串：过滤 null/undefined，键序 = 对象插入序
  const parts = [];
  for (const [k, v] of Object.entries(params)) {
    if (v === null || v === undefined) continue;
    parts.push(k + '=' + v);
  }
  const fK = parts.join('&') + LOGIC_CS;
  const b64 = Buffer.from(fK, 'utf8').toString('base64');
  const version = VERSION + '_' + md5hex(b64);
  return { 'version': version, 'browserinfo': 'Chrome(126)' };
}

/* GET 请求（query 参数 + 签名参数 + Version 头） */
async function apiGet(path, extra = {}) {
  const params = reqParams(extra);
  const qs = Object.entries(params).map(([k, v]) => k + '=' + encodeURIComponent(v === undefined ? '' : v)).join('&');
  const url = BASE + path + (path.includes('?') ? '&' : '?') + qs;
  const sig = signHeaders(params);
  const res = await fetch(url, {
    headers: { ...cookies(), ...sig, 'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0', 'Referer': BASE + '/platform/desk', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json, text/plain, */*', 'Content-Type': 'application/x-www-form-urlencoded' },
  });
  absorbCookies(res);
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch (e) {}
  return { status: res.status, json, text };
}

/* ---------- 登录（query 参数 + serial + Version 头） ---------- */
async function login() {
  await fetchBIGLOGIC();
  const passMd5 = md5hex(PASS + 'logic');
  const form = { orgId: 0, orgName: '', userName: USER, passWord: passMd5, checkCode: '' };
  const data = fqZ.es(JSON.stringify(form));
  const params = reqParams({ data, code: '', state: '' });
  const qs = Object.entries(params).map(([k, v]) => k + '=' + (k === 'data' ? v : encodeURIComponent(v === undefined ? '' : v))).join('&');
  const sig = signHeaders(params);
  log('登录 URL 参数长度: ' + qs.length);
  const res = await fetch(BASE + '/api/unit/login/?' + qs, {
    method: 'POST',
    headers: { ...cookies(), ...sig, 'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0', 'Referer': BASE + '/login/', 'Origin': BASE, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json, text/plain, */*', 'Content-Type': 'application/x-www-form-urlencoded' },
  });
  absorbCookies(res);
  const text = await res.text();
  log('登录响应: ' + text.slice(0, 200));
  const j = JSON.parse(text);
  if (j.code === '0' && j.data) {
    const u = JSON.parse(fromB64(String(j.data)));
    log('✅ 登录成功: userName=' + (u.userName || '') + ' id=' + (u.id ?? '') + ' unitId=' + (u.unitId ?? '') + ' unitGroup=' + (u.unitGroup ?? ''));
    user = { unitGroup: u.unitGroup, unitId: u.unitId, id: u.id, userName: u.userName };
    return u;
  }
  return null;
}

/* ---------- 采集组织资源模型（桌面页数据） ---------- */
async function crawlOrg() {
  // 1) 应用列表
  const app = await apiGet('/api/unit/applist/');
  if (app.json && app.json.data) {
    log('应用列表: ' + JSON.stringify(app.json.data.map(a => a.shortName + '|' + a.appCode + '|' + a.dbKey)).slice(0, 300));
  }
  // 2) 组织资源模型：桌面页加载的 API（loadrunapp 拿 formCode → form/getform → ds/analysis）
  const run = await apiGet('/api/dev/loadrunapp/', { formCode: 'M_x10P_x10210Y10R10I10I10L10x10' });
  log('loadrunapp: HTTP ' + run.status + ' · ' + (run.text || '').slice(0, 150));
  // 3) 组织模型数据（bs_sys_config 组织资源）——尝试 ds/analysis 数据交互
  return { app, run };
}

(async () => {
  log('目标: 大逻辑平台组织本体架构（ORG_GROUP/ORG_COMP/EXT_PARTNER）');
  const u = await login();
  if (!u) { console.error('登录失败'); process.exit(1); }
  await crawlOrg();
})().catch(e => { console.error('❌', e.message); process.exit(1); });
