<?php
/* ═══════════════════════════════════════════════════════════
   待办中心 · 标准 APP 模板（左清单 + 右页签）
   - 关注：我要处理什么 + 已处理什么（脚下看）
   - 流程中心（flow-center.php）关注：我可以做什么 + 发起流程（高处看）
   ═══════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
$meUser = (string) ($me['username'] ?? '');
$meRole = (string) ($me['role'] ?? '');
$isAdmin = $meRole === 'admin';
$pdo = Database::pdo();
/* ✅ 待办统一口径（契约 5.1）：FlowEngine::todoList 按 nodeAssignees 解析（组织/域角色/转办），非 portal_users.role 单角色 */
require_once __DIR__ . '/core/FlowEngine.php';
$todos = FlowEngine::todoList($meUser);
foreach ($todos as &$td) { $td['cur_node'] = (string) ($td['node_name'] ?? ''); }
unset($td);
$stM = $pdo->prepare("SELECT i.id, i.flow_id, i.biz_type, i.biz_id, i.biz_code, i.status, i.created_at, i.current_step, i.orig_biz,
    f.name AS flow_name, n.node_name AS cur_node
  FROM flow_instances i
  JOIN flow_defs f ON f.id = i.flow_id
  LEFT JOIN flow_nodes n ON n.flow_id = i.flow_id AND n.step = i.current_step
  WHERE i.created_by = ? ORDER BY i.id DESC LIMIT 100");
$stM->execute([$meUser]);
$mines = $stM->fetchAll(PDO::FETCH_ASSOC);
function bizTitle(array $it): string {
    $ob = json_decode((string) ($it['orig_biz'] ?? '{}'), true) ?: [];
    $nm = (string) ($ob['cert_name'] ?? ($ob['name'] ?? ($ob['title'] ?? '')));
    return $nm !== '' ? $nm : ((string) ($it['biz_code'] ?? ('#' . (int) ($it['biz_id'] ?? 0))));
}
function bizUrl(array $it): string {
    $f = (string) $it['biz_type'];
    if (strpos($f, 'form:') === 0) { return '/form.php?f=' . urlencode(substr($f, 5)) . '&id=' . (int) $it['biz_id']; }
    return '/form.php?f=' . urlencode($f) . '&id=' . (int) $it['biz_id'];
}
$ST_CLS = ['pending' => 'st-pending', 'approved' => 'st-approved', 'rejected' => 'st-rejected'];
$ST_TXT = ['pending' => '审批中', 'approved' => '✅ 已通过', 'rejected' => '❌ 已驳回'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>待办中心 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<link rel="stylesheet" href="/assets/todo.css?v=20260816">
<script src="/assets/toast.js"></script>
</head>
<body>
<div class="td-wrap">
  <!-- 🧱 标准 APP 模板：左清单 + 右页签 -->
  <div class="appf">
    <div class="appf-side">
      <div class="as-head">⏳ 待办中心 <span style="flex:1"></span><a href="/flow-center.php" style="font-size:10.5px;color:var(--brand2);font-weight:400">🔄 流程中心 →</a></div>
      <div class="as-bar"><input class="as-s" id="td-kw" placeholder="🔍 检索单据…" oninput="tdFilter()"></div>
      <div class="as-list" id="td-list"></div>
    </div>
    <div class="appf-main" style="flex:1;min-width:0">
      <div class="appf-tabs">
        <a class="appf-tab on" data-i="0" onclick="tdTab(0)">✅ 待我审批（<?= count($todos) ?>）<span class="at-code">TOD01</span></a>
        <a class="appf-tab" data-i="1" onclick="tdTab(1)">📤 我发起的（<?= count($mines) ?>）<span class="at-code">TOD02</span></a>
      </div>
      <div class="appf-pane on"><div id="td-p0"></div></div>
      <div class="appf-pane"><div id="td-p1"></div></div>
    </div>
  </div>
</div>
<script>
var TODOS = <?= json_encode($todos, JSON_UNESCAPED_UNICODE) ?>;
var MINES = <?= json_encode($mines, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function tdTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t,j){t.classList.toggle('on',j===i);});
  document.querySelectorAll('.appf-pane').forEach(function(p,j){p.classList.toggle('on',j===i);});
  if(i===0){ tdRenderSide(TODOS, 'td-p0', 'todo'); tdRenderPane('td-p0', TODOS, 'todo'); }
  else { tdRenderSide(MINES, 'td-p1', 'mine'); tdRenderPane('td-p1', MINES, 'mine'); }
}
function tdRenderSide(list, paneId, kind){
  var box=document.getElementById('td-list'); if(!box) return;
  if(!list.length){ box.innerHTML='<div class="empty">暂无'+(kind==='todo'?'待审批单据':'发起的单据')+'</div>'; return; }
  box.innerHTML=list.map(function(it){
    return '<div class="td-list-item'+(window.__tdCur===it.id?' on':'')+'" data-kw="'+esc((it.biz_code+' '+bizT(it)).toLowerCase())+'" onclick="tdPick('+it.id+')">'
      + '<div class="td-li-t">'+(kind==='todo'?'📄':'📤')+' '+esc(bizT(it))+' <span style="color:var(--warm-gray);font-weight:400">('+esc(it.biz_code)+')</span></div>'
      + '<div class="td-li-s">'+esc(it.flow_name)+' · '+(kind==='todo'?('待你：'+esc(it.cur_node)):('当前：'+esc(it.cur_node||'—')))+' · '+esc(it.created_at.slice(5,16))+'</div></div>';
  }).join('');
}
function tdPick(id){
  window.__tdCur=id;
  document.querySelectorAll('.td-list-item').forEach(function(x){x.classList.toggle('on',x.getAttribute('onclick').indexOf(String(id))>=0);});
}
function tdFilter(){
  var kw=(document.getElementById('td-kw').value||'').toLowerCase();
  document.querySelectorAll('#td-list .td-list-item').forEach(function(it){it.style.display=(!kw||(it.dataset.kw||'').indexOf(kw)>=0)?'':'none';});
  /* 主表格同步过滤（单据/单号/流程名/发起人） */
  document.querySelectorAll('#td-p0 .td-table tbody tr, #td-p1 .td-table tbody tr').forEach(function(tr){
    tr.style.display=(!kw||(tr.dataset.kw||'').indexOf(kw)>=0)?'':'none';
  });
}
function tdRenderPane(paneId, list, kind){
  var box=document.getElementById(paneId); if(!box) return;
  if(!list.length){ box.innerHTML='<div class="empty">🎉 没有'+(kind==='todo'?'待审批':'发起')+'的单据</div>'; return; }
  var st={pending:'审批中',approved:'✅ 已通过',rejected:'❌ 已驳回'};
  var h='<table class="td-table"><thead><tr><th>单据</th><th>流程</th><th>'+(kind==='todo'?'当前节点':'当前状态')+'</th><th>'+(kind==='todo'?'发起人':'发起时间')+'</th><th>状态</th><th>操作</th></tr></thead><tbody>';
  list.forEach(function(it){
    var kw=((bizT(it)+' '+it.biz_code+' '+it.flow_name+' '+(it.created_by||'')).toLowerCase());
    h+='<tr data-kw="'+esc(kw)+'"><td><b>'+esc(bizT(it))+'</b><div style="font-size:10.5px;color:var(--sub);font-family:monospace">'+esc(it.biz_code)+'</div></td>'
      + '<td>'+esc(it.flow_name)+'</td>'
      + '<td>'+(kind==='todo'?('✍️ '+esc(it.cur_node)):esc(it.cur_node||'—'))+'</td>'
      + '<td>'+(kind==='todo'?esc(it.created_by):esc(it.created_at.slice(0,16)))+'</td>'
      + '<td><span class="st-badge '+st[it.status]+'">'+st[it.status]+'</span></td>'
      + '<td style="white-space:nowrap">'
      + (kind==='todo' ? '<button class="td-act td-act-ok" title="免跳转快速审批（通过）" onclick="tdQuick('+it.id+',\'approve\')">✅ 通过</button>'
        + '<button class="td-act td-act-no" title="免跳转快速审批（驳回）" onclick="tdQuick('+it.id+',\'reject\')">❌ 驳回</button> ' : '')
      + '<a class="td-act td-act-go" href="'+esc(it.url)+'">'+(kind==='todo'?'✍️ 去处理':'👁 查看')+'</a></td></tr>';
  });
  h+='</tbody></table>';
  box.innerHTML=h;
}
/* 🔥 快捷审批：POST /api/flows/run（复用 FlowEngine::run 权限校验，GET 无副作用铁律） */
function tdQuick(iid, action){
  if(!confirm((action==='approve'?'通过':'驳回')+'单据 #'+iid+'？')) return;
  fetch('/api/flows/run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:iid, action:action, comment:'（待办快捷审批）', seal:''})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ toast('✅ '+(action==='approve'?'已通过':'已驳回')); setTimeout(function(){location.reload();},600); }
      else { toast(j.error||'操作失败'); }
    }).catch(function(){ toast('网络错误'); });
}
function bizT(it){ return esc(bizTitleRaw(it)); }
function bizTitleRaw(it){ var ob={}; try{ ob=JSON.parse(it.orig_biz||'{}'); }catch(e){} var nm=ob.cert_name||ob.name||ob.title||''; return nm?nm:(it.biz_code&&it.biz_code!=='#0'?it.biz_code:'待处理单据'); }
function bizUrl(it){
  var f=it.biz_type||'';
  return f.indexOf('form:')===0 ? ('/form.php?f='+encodeURIComponent(f.slice(5))+'&id='+it.biz_id) : ('/form.php?f='+encodeURIComponent(f)+'&id='+it.biz_id);
}
(function(){
  TODOS.forEach(function(x){ x.url=bizUrl(x); }); MINES.forEach(function(x){ x.url=bizUrl(x); });
  tdTab(0);
})();
</script>
</body>
</html>
