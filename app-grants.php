<?php
/** 🔐 APP/页签授权中心（资源×主体 双维度 · 页签级授权）
 * 资源维度：APP 清单 → 页签清单 + 授权列表（查看/添加/删除，可指定页签）
 * 主体维度：用户/角色清单 → 该主体全部授权（跨 APP 查看/撤权）
 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
if (($user['role'] ?? '') !== 'admin') { echo '<div style="padding:40px;color:var(--red-2)">仅管理员可访问授权中心</div>'; exit; }
if ((($user['role'] ?? '') === 'admin')) { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::adminOverride('授权中心', '管理员通过专属页闸'); }
function je4(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$pdo = Database::pdo();
$apps = $pdo->query('SELECT a.*, (SELECT COUNT(*) FROM app_tabs t WHERE t.app_id=a.id AND t.enabled=1) tabs FROM app_defs a ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC);
$users = $pdo->query('SELECT id,username,role,display FROM portal_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$tabs = $pdo->query('SELECT t.*, a.code app_code FROM app_tabs t JOIN app_defs a ON a.id=t.app_id WHERE t.enabled=1 ORDER BY a.code, t.sort')->fetchAll(PDO::FETCH_ASSOC);
$grants = $pdo->query('SELECT * FROM app_grants ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$grantCnt = count($grants);
$tabCnt = count($tabs);
$modes = ['read' => '只读', 'sec' => '敏感可见', 'write' => '可写'];
$modeLv = ['read' => 1, 'sec' => 2, 'write' => 3];
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="utf-8">
<title>🔐 授权中心</title>
<link rel="stylesheet" href="/assets/app-grants.css?v=20260818">
</head>
<body>
<div class="top">
  <h1>🔐 授权中心</h1>
  <span class="sub">APP × 页签 · 资源/主体双维度 · 页签级授权</span>
  <span style="flex:1"></span>
  <span class="sub"><?= count($apps) ?> APP · <?= $tabCnt ?> 页签 · <?= $grantCnt ?> 授权</span>
</div>
<div class="wrap">
  <div class="side">
    <div class="hd">
      <button id="dm-res" class="on" onclick="dim(0)">📦 资源（APP）</button>
      <button id="dm-sub" onclick="dim(1)">👤 主体（用户）</button>
      <button id="dm-pan" onclick="__grantsShowPanorama()">📊 全景（矩阵/体检/越权）</button>
    </div>
    <div class="bar"><input id="kw" placeholder="🔍 检索…" oninput="flt()"></div>
    <div class="list" id="side-list"></div>
  </div>
  <div class="main" id="main"></div>
</div>
<script>
var APPS = <?= json_encode(array_map(fn($a) => ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'icon' => $a['icon'], 'domain' => $a['domain'] ?? '', 'tabs' => (int) $a['tabs'], 'enabled' => (int) $a['enabled']], $apps), JSON_UNESCAPED_UNICODE) ?>;
var USERS = <?= json_encode(array_map(fn($u) => ['id' => (int) $u['id'], 'username' => $u['username'], 'role' => $u['role'], 'display' => $u['display'] ?: $u['username']], $users), JSON_UNESCAPED_UNICODE) ?>;
var TABS = <?= json_encode(array_map(fn($t) => ['app' => $t['app_code'], 'no' => $t['tab_no'], 'name' => $t['name'], 'icon' => $t['icon'], 'ftype' => $t['ftype'], 'entity' => $t['entity'] ?? '', 'agent' => $t['agent_code'] ?? ''], $tabs), JSON_UNESCAPED_UNICODE) ?>;
var GRANTS = <?= json_encode(array_map(fn($g) => ['id' => (int) $g['id'], 'app_code' => $g['app_code'], 'scope' => $g['scope'], 'target_type' => $g['target_type'], 'target' => $g['target'], 'mode' => $g['mode'], 'tab_no' => (string) ($g['tab_no'] ?? '')], $grants), JSON_UNESCAPED_UNICODE) ?>;
var FTT = { form: '单据', report: '报表', func: 'AI', kanban: '看板' };
var MODES = { read: '只读', sec: '敏感可见', write: '可写' };
var curDim = 0, curKey = '';
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function dim(d){ curDim = d; curKey = ''; if (window.__grantsPanoramaReset) { window.__grantsPanoramaReset(); } document.getElementById('dm-res').className = d === 0 ? 'on' : ''; document.getElementById('dm-sub').className = d === 1 ? 'on' : ''; document.getElementById('kw').value = ''; renderSide(); }
function flt(){ renderSide(); }
function sideItems(){
  if (curDim === 0) return APPS.map(function(a){ return { k: a.code, t: (a.icon || '📦') + ' ' + a.name, s: a.code + ' · ' + (a.domain || '未分类') + ' · ' + a.tabs + ' 页签' }; });
  return USERS.map(function(u){ return { k: u.username, t: '👤 ' + (u.display || u.username), s: u.username + ' · ' + u.role }; });
}
function renderSide(){
  var kw = (document.getElementById('kw').value || '').toLowerCase();
  var box = document.getElementById('side-list');
  box.innerHTML = sideItems().filter(function(it){ return !kw || (it.k + it.t + it.s).toLowerCase().indexOf(kw) >= 0; }).map(function(it){
    return '<div class="it' + (curKey === it.k ? ' on' : '') + '" onclick="pick(\'' + esc(it.k) + '\')"><div class="t">' + it.t + '</div><div class="s">' + esc(it.s) + '</div></div>';
  }).join('') || '<div class="empty">无匹配</div>';
  if (curKey) { if (curDim === 0) renderApp(curKey); else renderUser(curKey); }
}
function pick(k){ curKey = k; renderSide(); }
function grantsOf(app, tab){
  return GRANTS.filter(function(g){ return g.app_code === app && (tab ? g.tab_no === tab : g.tab_no === ''); });
}
/* 资源维度：APP 详情 */
function renderApp(code){
  var a = APPS.find(function(x){ return x.code === code; }); if (!a) { document.getElementById('main').innerHTML = '<div class="empty">APP 不存在</div>'; return; }
  var tabs = TABS.filter(function(t){ return t.app === code; });
  var appGrants = grantsOf(code);
  var h = '<h3>' + (a.icon || '📦') + ' ' + esc(a.name) + ' <span class="no">' + esc(code) + '</span><span class="tag">' + esc(a.domain || '未分类') + '</span><span style="flex:1"></span><span style="font-size:11px;color:var(--sub)">' + a.tabs + ' 页签 · ' + appGrants.length + ' 授权</span></h3>';
  /* 页签清单 */
  h += '<div style="background:#FAF9F6;border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-bottom:14px">';
  h += '<div style="font-size:12px;font-weight:500;margin-bottom:6px">📑 页签清单</div>';
  if (!tabs.length) { h += '<div class="empty" style="padding:10px">未配置页签</div>'; }
  else {
    h += '<table><thead><tr><th>代号</th><th>页签</th><th>类型</th><th>数据源</th><th>授权</th></tr></thead><tbody>';
    tabs.forEach(function(t){
      var tg = grantsOf(code, t.no).length;
      var src = t.ftype === 'report' ? '报表#' + (t.entity || '') : t.ftype === 'func' ? '🤖 ' + (t.agent || '') : (t.entity || '主实体');
      h += '<tr><td><b>' + esc(code + t.no) + '</b></td><td>' + (t.icon || '') + ' ' + esc(t.name) + '</td><td><span class="tag ' + t.ftype + '">' + (FTT[t.ftype] || t.ftype) + '</span></td><td>' + esc(src) + '</td><td>' + (tg ? '<b style="color:var(--brand)">' + tg + ' 条</b>' : '<span style="color:var(--warm-gray)">无</span>') + '</td></tr>';
    });
    h += '</tbody></table>';
  }
  h += '</div>';
  /* 授权列表 */
  h += '<div style="font-size:12px;font-weight:500;margin-bottom:8px">🔐 授权记录（' + appGrants.length + '）</div>';
  h += appGrants.length ? appGrants.map(function(g){
    var scope = g.scope === 'domain' ? '🌐 业务域' : (g.tab_no ? '📑 页签 ' + esc(code + g.tab_no) : '📦 APP');
    var tt = g.target_type === '*' ? '所有人' : (g.target_type === 'user' ? '👤 ' + esc(g.target) : '🎭 ' + esc(g.target));
    return '<div class="grant-row"><span class="scope">' + scope + '</span><b>' + tt + '</b><span style="flex:1"></span><span class="mode-' + g.mode[0] + '">' + (MODES[g.mode] || g.mode) + '</span><button class="del" onclick="delGrant(' + g.id + ')">✕</button></div>';
  }).join('') : '<div class="empty" style="padding:14px">无授权 — 未授权用户无法访问</div>';
  /* 添加授权 */
  h += '<div class="add-box"><div style="font-size:12px;font-weight:500;margin-bottom:8px">＋ 添加授权（' + esc(code) + '）</div>';
  h += '<div class="grid">';
  h += '<select id="g-scope"><option value="app">APP 授权</option><option value="domain">业务域授权（' + esc(a.domain || '') + '）</option></select>';
  h += '<select id="g-ttype"><option value="*">所有人</option><option value="user">指定用户</option><option value="role">指定角色</option></select>';
  h += '<input id="g-target" placeholder="用户名 / 角色码（所有人留空）">';
  h += '<select id="g-mode"><option value="read">只读</option><option value="sec">敏感可见</option><option value="write">可写</option></select>';
  h += '<select id="g-tab" style="grid-column:1/-1"><option value="">整个 APP（全部页签）</option>' + tabs.map(function(t){ return '<option value="' + esc(t.no) + '">仅页签 ' + esc(code + t.no) + ' · ' + esc(t.name) + '</option>'; }).join('') + '</select>';
  h += '</div><div style="text-align:right"><button class="btn btn-p" onclick="addGrant(\'' + esc(code) + '\')" style="padding:6px 16px">＋ 授权</button></div></div>';
  document.getElementById('main').innerHTML = h;
}
/* 主体维度：用户授权 */
function renderUser(username){
  var u = USERS.find(function(x){ return x.username === username; }); if (!u) { document.getElementById('main').innerHTML = '<div class="empty">用户不存在</div>'; return; }
  var ug = GRANTS.filter(function(g){ return g.target_type === 'user' && g.target === username || g.target_type === '*' || (g.target_type === 'role' && g.target === u.role); });
  var h = '<h3>👤 ' + esc(u.display || username) + ' <span class="no">' + esc(username) + '</span><span class="tag">' + esc(u.role) + '</span><span style="flex:1"></span><span style="font-size:11px;color:var(--sub)">' + ug.length + ' 条授权</span></h3>';
  /* 分组：按 APP */
  var byApp = {};
  ug.forEach(function(g){ (byApp[g.app_code] = byApp[g.app_code] || []).push(g); });
  var appCodes = Object.keys(byApp).sort();
  h += '<div style="font-size:12px;font-weight:500;margin-bottom:8px">🔐 ' + esc(username) + ' 的全部授权（' + ug.length + '）</div>';
  if (!appCodes.length) { h += '<div class="empty" style="padding:20px">该用户暂无任何授权 — 无法访问任何 APP</div>'; }
  appCodes.forEach(function(ac){
    var app = APPS.find(function(a){ return a.code === ac; });
    h += '<div style="border:1px solid var(--line);border-radius:10px;padding:8px 12px;margin-bottom:10px">';
    h += '<div style="font-size:12.5px;font-weight:500;margin-bottom:6px">' + (app ? (app.icon || '📦') + ' ' + esc(app.name) : '') + ' <span class="no">' + esc(ac) + '</span><span style="flex:1"></span><button class="del" onclick="delAppGrants(\'' + esc(ac) + '\',\'' + esc(username) + '\')" style="float:right">清除全部</button></div>';
    byApp[ac].forEach(function(g){
      var scope = g.scope === 'domain' ? '🌐 业务域' : (g.tab_no ? '📑 页签 ' + esc(ac + g.tab_no) : '📦 APP');
      var src = g.target_type === '*' ? '（所有人）' : (g.target_type === 'role' ? '（角色 ' + esc(g.target) + '）' : '');
      h += '<div class="grant-row" style="margin-bottom:4px"><span class="scope">' + scope + '</span><span style="color:var(--sub)">' + src + '</span><span style="flex:1"></span><span class="mode-' + g.mode[0] + '">' + (MODES[g.mode] || g.mode) + '</span><button class="del" onclick="delGrant(' + g.id + ')">✕</button></div>';
    });
    h += '</div>';
  });
  /* 快速授权给该用户 */
  var avail = APPS.filter(function(a){ return !byApp[a.code]; });
  h += '<div class="add-box"><div style="font-size:12px;font-weight:500;margin-bottom:8px">＋ 快速授权（' + esc(username) + '）</div>';
  h += '<div class="grid"><select id="q-app"><option value="">— 选择 APP —</option>' + avail.map(function(a){ return '<option value="' + esc(a.code) + '">' + esc(a.code + ' ' + a.name) + '</option>'; }).join('') + '</select>';
  h += '<select id="q-mode"><option value="read">只读</option><option value="sec">敏感可见</option><option value="write">可写</option></select></div>';
  h += '<div style="text-align:right"><button class="btn btn-p" onclick="quickGrant(\'' + esc(username) + '\')" style="padding:6px 16px">＋ 授权</button></div></div>';
  document.getElementById('main').innerHTML = h;
}
function addGrant(code){
  var d = { action: 'add', app_code: code, scope: document.getElementById('g-scope').value, target_type: document.getElementById('g-ttype').value, target: document.getElementById('g-target').value.trim(), mode: document.getElementById('g-mode').value, tab_no: document.getElementById('g-tab').value };
  if (d.scope === 'domain') { d.domain = code; }
  fetch('/api/appframe/grant', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(d) })
    .then(function(r){ return r.json(); })
    .then(function(j){
      if (!j.ok) { toast(j.error || '\u6dfb\u52a0\u5931\u8d25', 1); return; }
      /* \u53bb\u91cd\u547d\u4e2d\uff1a\u63d0\u793a\u5df2\u5b58\u5728\u00b7\u4e0d reload\uff08\u907f\u514d\u201c\u70b9\u4e86\u6ca1\u53cd\u5e94\u201d\uff09 */
      if (j.duplicated) { toast(j.message || '\u76f8\u540c\u6388\u6743\u5df2\u5b58\u5728', 1); return; }
      toast('\u6388\u6743\u5df2\u6dfb\u52a0');
      setTimeout(function(){ location.reload(); }, 700);
    })
    .catch(function(e){ toast('\u8bf7\u6c42\u5f02\u5e38\uff1a' + e.message, 1); });
}
function quickGrant(username){
  var ac = document.getElementById('q-app').value; if (!ac) { toast('\u8bf7\u9009\u62e9 APP'); return; }
  var d = { action: 'add', app_code: ac, scope: 'app', target_type: 'user', target: username, mode: document.getElementById('q-mode').value, tab_no: '' };
  fetch('/api/appframe/grant', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(d) })
    .then(function(r){ return r.json(); })
    .then(function(j){
      if (!j.ok) { toast(j.error || '\u6dfb\u52a0\u5931\u8d25', 1); return; }
      if (j.duplicated) { toast(j.message || '\u76f8\u540c\u6388\u6743\u5df2\u5b58\u5728', 1); return; }
      toast('\u6388\u6743\u5df2\u6dfb\u52a0');
      setTimeout(function(){ location.reload(); }, 700);
    })
    .catch(function(e){ toast('\u8bf7\u6c42\u5f02\u5e38\uff1a' + e.message, 1); });
}
function delGrant(id){ if (!confirm('删除该授权？')) return; fetch('/api/appframe/grant', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'del', id: id }) }).then(r => r.json()).then(j => { if (j.ok) location.reload(); else toast('删除失败'); }); }
function delAppGrants(code, username){
  if (!confirm('清除 ' + code + ' 对 ' + username + ' 的全部授权？')) return;
  GRANTS.filter(function(g){ return g.app_code === code && (g.target_type === 'user' && g.target === username || g.target_type === '*' || (g.target_type === 'role' && g.target === USERS.find(function(u){ return u.username === username; }).role)); }).forEach(function(g){ fetch('/api/appframe/grant', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'del', id: g.id }) }); });
  setTimeout(function(){ location.reload(); }, 500);
}
renderSide();
</script>
<script src="/assets/toast.js"></script>
<script src="/assets/grants-panorama.js?v=<?= (int) @filemtime(__DIR__ . '/assets/grants-panorama.js') ?>" defer></script>
</body>
</html>
