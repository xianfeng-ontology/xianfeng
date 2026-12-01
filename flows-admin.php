<?php
/* ============================================================
 * 流程管理台（G4）：流程列表 / 我的待办 / 实例监控 / 统计 / 节点移交
 * - 流程：启停/克隆/打开画布
 * - 待办：按人聚合，一屏审批（通过/驳回/意见）
 * - 监控：全部实例 + 超时标红
 * - 统计：总量/驳回率/平均时长/节点耗时 Top
 * - 移交：请假/离职批量转办（实例级生效，不动流程定义）
 * ============================================================ */
session_start();
if (empty($_SESSION['portal_user'])) { header('Location: /login'); exit; }
/* 🔒 P3 克隆（填无漏 2026-09-16）：设计态页面准入闸（原【无此层】） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('流程管理台');
$me = $_SESSION['portal_user'];
$meRole = (string) ($me['role'] ?? 'user');
$meName = (string) ($me['username'] ?? '');
$isAdmin = $meRole === 'admin';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>流程管理台</title>
<link rel="stylesheet" href="/assets/flows-admin.css?v=20260818">
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1>🔀 流程管理台</h1>
    <span class="gray"><?= htmlspecialchars((string) ($me['display'] ?? $meName)) ?> · <?= $isAdmin ? '管理员' : '普通用户' ?></span>
    <span style="flex:1"></span>
    <a class="btn btn-g" href="/flow-designer.php" target="_blank">＋ 新建流程（画布）</a>
    <a class="btn btn-b" href="/form-designer.php" target="_blank">🛠 表单设计器</a>
    <a class="btn btn-o" href="/" style="background:#EFEDE6;color:var(--gray-4)">← 工作台</a>
  </div>
  <div class="tabs">
    <div class="tab on" data-t="flows">📋 流程</div>
    <div class="tab" data-t="todo">✅ 我的待办<span id="todo-cnt" class="gray" style="margin-left:4px"></span></div>
    <div class="tab" data-t="monitor">📊 实例监控</div>
    <div class="tab" data-t="stats">📈 统计</div>
    <?php if ($isAdmin): ?><div class="tab" data-t="transfer">🔁 节点移交</div><?php endif; ?>
  </div>

  <!-- ① 流程列表 -->
  <div class="panel on" id="p-flows">
    <div class="card">
      <h3>📋 流程定义</h3>
      <table>
        <thead><tr><th>ID</th><th>名称</th><th>类型</th><th>节点数</th><th>状态</th><th>创建人</th><th>更新时间</th><th>操作</th></tr></thead>
        <tbody id="flow-rows"></tbody>
      </table>
    </div>
  </div>

  <!-- ② 我的待办 -->
  <div class="panel" id="p-todo">
    <div class="card">
      <h3>✅ 我的待办（一屏审批）</h3>
      <div id="todo-list"></div>
    </div>
  </div>

  <!-- ③ 实例监控 -->
  <div class="panel" id="p-monitor">
    <div class="card">
      <h3>📊 实例监控
        <span style="float:right;font-weight:400">
          <span class="tab on" data-mf="all" style="padding:3px 12px;font-size:12px" onclick="monFilter('all')">全部</span>
          <span class="tab" data-mf="mine" style="padding:3px 12px;font-size:12px" onclick="monFilter('mine')">我发起</span>
          <span class="tab" data-mf="part" style="padding:3px 12px;font-size:12px" onclick="monFilter('part')">我参与</span>
        </span>
      </h3>
      <table>
        <thead><tr><th>ID</th><th>流程</th><th>单据</th><th>状态</th><th>当前节点</th><th>发起人</th><th>创建时间</th><th>最后更新</th><th>操作</th></tr></thead>
        <tbody id="mon-rows"></tbody>
      </table>
    </div>
  </div>

  <!-- ④ 统计 -->
  <div class="panel" id="p-stats">
    <div class="card">
      <h3>📈 流程统计</h3>
      <div class="stat-grid" id="stat-grid"></div>
      <div class="mt"><b style="font-size:13px">⏱ 节点平均耗时 Top（小时）</b></div>
      <div id="slow-rows" class="mt" style="display:flex;gap:8px;flex-wrap:wrap"></div>
    </div>
  </div>

  <!-- ⑤ 节点移交 -->
  <?php if ($isAdmin): ?>
  <div class="panel" id="p-transfer">
    <div class="card">
      <h3>🔁 节点移交（请假 / 离职 / 岗位调整）</h3>
      <p class="gray" style="margin-bottom:10px">把某人的全部待办审批节点批量转给他人——实例级生效（不动流程定义），原审批人已批的会签票不计，移交全程留痕。</p>
      <div class="transfer-box">
        <label class="gray">移交人：</label>
        <select id="tf-from" class="sel"></select>
        <label class="gray">→ 接收人：</label>
        <select id="tf-to" class="sel"></select>
        <label class="gray">原因：</label>
        <input id="tf-reason" class="inp" placeholder="如：请假至 8/20 / 离职" style="width:200px">
        <button class="btn btn-g" onclick="doTransfer()">批量移交</button>
      </div>
      <div id="tf-result" class="mt"></div>
    </div>
  </div>
  <?php endif; ?>
</div>
<div class="msg" id="msg"></div>

<script>
function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function msg(t, ok){ var m = document.getElementById('msg'); m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err'); setTimeout(function(){ m.className = 'msg'; }, 2600); }
function api(path, body){ return fetch(path, {method: body ? 'POST' : 'GET', headers: {'Content-Type':'application/json'}, body: body ? JSON.stringify(body) : undefined}).then(function(r){ return r.json(); }); }
function stBadge(s){ var m = {pending:'审批中', approved:'✅ 通过', rejected:'❌ 驳回', withdrawn:'↩ 已撤回'}; return '<span class="badge b-' + esc(s) + '">' + (m[s] || esc(s)) + '</span>'; }

/* Tab 切换 */
document.querySelectorAll('.tab').forEach(function(t){
  t.addEventListener('click', function(){
    document.querySelectorAll('.tab').forEach(function(x){ x.classList.remove('on'); });
    document.querySelectorAll('.panel').forEach(function(x){ x.classList.remove('on'); });
    t.classList.add('on');
    document.getElementById('p-' + t.dataset.t).classList.add('on');
    if (t.dataset.t === 'todo') loadTodo();
    if (t.dataset.t === 'monitor') loadMonitor();
    if (t.dataset.t === 'stats') loadStats();
    if (t.dataset.t === 'transfer') loadTransfer();
  });
});

/* ① 流程列表 */
function loadFlows(){
  api('/api/flows').then(function(j){
    var rows = (j.flows || []).map(function(f){
      var n = (f.nodes || []).length;
      return '<tr><td>#' + f.id + '</td><td><b>' + esc(f.name) + '</b>' + (f.description ? '<div class="gray" style="font-size:11px">' + esc(f.description) + '</div>' : '') + '</td>'
        + '<td>' + esc(f.biz_type || 'form') + '</td><td>' + n + '</td>'
        + '<td>' + (f.enabled ? '<span class="badge b-approved">启用</span>' : '<span class="badge b-withdrawn">停用</span>') + '</td>'
        + '<td>' + esc(f.created_by || '') + '</td><td class="gray">' + esc((f.updated_at || '').substr(0,16)) + '</td>'
        + '<td class="act-bar"><a class="btn btn-b" href="/flow-designer.php?fid=' + f.id + '" target="_blank">✏️ 编辑</a>'
        + (<?= $isAdmin ? 'true' : 'false' ?> ? '<button class="btn btn-o" onclick="toggleFlow(' + f.id + ',' + (f.enabled ? 0 : 1) + ')">' + (f.enabled ? '停用' : '启用') + '</button>'
        + '<button class="btn" style="background:#EFEDE6;color:var(--gray-4)" onclick="cloneFlow(' + f.id + ')">⧉ 克隆</button>' : '')
        + '</td></tr>';
    }).join('');
    document.getElementById('flow-rows').innerHTML = rows || '<tr><td colspan="8" class="gray">暂无流程 — 打开画布新建</td></tr>';
  });
}
function toggleFlow(id, en){ api('/api/flows/toggle', {id:id, enabled:en}).then(function(j){ if (j.ok) { loadFlows(); msg('已' + (en ? '启用' : '停用'), true); } else msg(j.error, false); }); }
function cloneFlow(id){ api('/api/flows/clone', {id:id}).then(function(j){ if (j.ok) { loadFlows(); msg('已克隆：' + j.name, true); } else msg(j.error, false); }); }

/* ② 我的待办 */
function loadTodo(){
  api('/api/flows/todo').then(function(j){
    var items = j.items || [];
    document.getElementById('todo-cnt').textContent = items.length ? ('(' + items.length + ')') : '';
    if (!items.length){ document.getElementById('todo-list').innerHTML = '<div class="gray" style="padding:20px;text-align:center">🎉 没有待办，清清爽爽</div>'; return; }
    document.getElementById('todo-list').innerHTML = items.map(function(it){
      return '<div class="card" style="margin-bottom:10px;border-left:3px solid ' + (it.overdue ? 'var(--red-2)' : (it.mode==='all' ? 'var(--brand2)' : 'var(--brand)')) + '">'
        + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">'
        + '<b>' + esc(it.title) + '</b>'
        + (it.overdue ? '<span class="badge b-rejected">⏰ 已超时</span>' : '')
        + (it.mode === 'all' ? '<span class="badge b-pending">会签</span>' : '')
        + '<span class="gray">|</span><span>' + esc(it.flow_name) + '</span>'
        + '<span class="gray">→</span><b style="color:var(--brand2)">' + esc(it.node_name) + '</b>'
        + '<span style="flex:1"></span>'
        + '<span class="gray">' + esc(it.biz_code) + ' · ' + esc(it.created_by) + ' · ' + esc((it.created_at || '').substr(5,11)) + '</span>'
        + '</div>'
        + '<div class="act-bar mt"><textarea id="cm-' + it.id + '" placeholder="批复意见（电子签字）…" rows="1"></textarea>'
        + '<button class="btn btn-g" onclick="todoAct(' + it.id + ',\'approve\')">✅ 通过</button>'
        + '<button class="btn btn-r" onclick="todoAct(' + it.id + ',\'reject\')">❌ 驳回</button>'
        + '<a class="btn btn-b" href="/form.php?f=' + encodeURIComponent(it.biz_type.replace(/^form:/,'')) + '&edit=' + it.biz_id + '" target="_blank">📄 查看单据</a>'
        + '</div></div>';
    }).join('');
  });
}
function todoAct(iid, action){
  var cm = document.getElementById('cm-' + iid).value.trim();
  api('/api/flows/run', {id:iid, action:action, comment:cm}).then(function(j){
    if (j.ok) { msg(action === 'approve' ? '✅ 已通过' : '❌ 已驳回', true); loadTodo(); loadMonitor(); }
    else msg(j.error || '操作失败', false);
  });
}

/* ③ 实例监控 */
var __monAll = [];
var __monFilter = 'all';
function monFilter(f){
  __monFilter = f;
  document.querySelectorAll('#p-monitor .tab[data-mf]').forEach(function(t){ t.classList.toggle('on', t.getAttribute('data-mf') === f); });
  renderMon();
}
function renderMon(){
  var list = __monAll;
  if (__monFilter === 'mine') { list = __monAll.filter(function(x){ return x.mine; }); }
  else if (__monFilter === 'part') { list = __monAll.filter(function(x){ return x.participated; }); }
  var rows = list.map(function(it){
    var ov = it.overdue ? '<span class="ov">⏰ 超时</span>' : '';
    return '<tr><td>#' + it.id + '</td><td>' + esc(it.flow_name) + '</td><td>' + esc(it.biz_code) + '</td>'
      + '<td>' + stBadge(it.status) + '</td>'
      + '<td>' + esc(it.node_name || '—') + (ov ? ' ' + ov : '') + '</td>'
      + '<td>' + esc(it.created_by) + '</td><td class="gray">' + esc((it.created_at || '').substr(0,16)) + '</td>'
      + '<td class="gray">' + esc((it.updated_at || '').substr(0,16)) + '</td>'
      + '<td><a class="btn btn-b" href="/api/flows/detail?id=' + it.id + '" target="_blank">详情</a></td></tr>';
  }).join('');
  document.getElementById('mon-rows').innerHTML = rows || '<tr><td colspan="9" class="gray">暂无实例</td></tr>';
}
function loadMonitor(){
  api('/api/flows/monitor').then(function(j){
    __monAll = j.items || [];
    renderMon();
  });
}

/* ④ 统计 */
function loadStats(){
  api('/api/flows/stats').then(function(j){
    var s = j.stats || {};
    var cards = [
      ['总实例', s.total], ['审批中', s.pending], ['✅ 通过', s.approved], ['❌ 驳回', s.rejected], ['↩ 撤回', s.withdrawn],
      ['驳回率', s.reject_rate + '%'], ['平均时长', s.avg_hours + 'h']
    ];
    document.getElementById('stat-grid').innerHTML = cards.map(function(c){
      return '<div class="stat"><span>' + c[0] + '</span><b>' + c[1] + '</b></div>';
    }).join('');
    var slow = (s.top_slow || []).map(function(x){ return '<div class="stat"><span>节点 #' + x.step + '</span><b>' + x.hours + 'h</b></div>'; }).join('');
    document.getElementById('slow-rows').innerHTML = slow || '<span class="gray">数据不足</span>';
  });
}

/* ⑤ 节点移交 */
function loadTransfer(){
  api('/api/flows/monitor').then(function(){});
  fetch('/api/users?all=1', {headers:{'Accept':'application/json'}}).then(function(r){ return r.json(); }).then(function(j){
    var users = (j.users || []).map(function(u){ return u.username || u; });
    if (!users.length) { users = ['admin','zhang','li','wang','chen']; }
    var opts = users.map(function(u){ return '<option value="' + esc(u) + '">' + esc(u) + '</option>'; }).join('');
    document.getElementById('tf-from').innerHTML = opts;
    document.getElementById('tf-to').innerHTML = '<option value="">— 选择 —</option>' + opts;
  }).catch(function(){
    var opts = ['admin','zhang','li','wang','chen'].map(function(u){ return '<option value="' + u + '">' + u + '</option>'; }).join('');
    document.getElementById('tf-from').innerHTML = opts;
    document.getElementById('tf-to').innerHTML = '<option value="">— 选择 —</option>' + opts;
  });
}
function doTransfer(){
  var from = document.getElementById('tf-from').value;
  var to = document.getElementById('tf-to').value;
  var reason = document.getElementById('tf-reason').value.trim();
  if (!to) { msg('请选择接收人', false); return; }
  if (from === to) { msg('移交人与接收人不能相同', false); return; }
  api('/api/flows/transfer', {from:from, to:to, reason:reason}).then(function(j){
    if (j.ok) {
      document.getElementById('tf-result').innerHTML = '<div class="card" style="background:#E5F2E9;border-color:#BBD8C4"><b>✅ 移交完成：' + j.moved + ' 个待办节点已从 ' + esc(from) + ' 转给 ' + esc(to) + '</b><div class="gray mt">接收人可在「我的待办」查看；移交记录已写入审批日志。</div></div>';
      msg('移交完成 ' + j.moved + ' 个节点', true);
    } else msg(j.error || '移交失败', false);
  });
}

/* 初始化 */
loadFlows();
loadTodo();
</script>
</body>
</html>
