<?php
/* ═══════════════════════════════════════════════════════════
   流程中心 · 标准 APP 模板（左清单 + 右页签）
   - 关注：我可以做什么 + 发起流程（高处看，跨业务域复杂流程编排）
   - 业务域内表单流程 → 业务域 APP（标准流程：提交/复核/审核/核定）
   - 待办中心（todo.php）关注：我要处理什么 + 已处理什么（脚下看）
   ═══════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
/* 🔒 P3 克隆（填无漏 2026-09-16）：设计态页面准入闸（原【无此层】） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('流程中心');
$pdo = Database::pdo();
$flows = [];
foreach ($pdo->query('SELECT * FROM flow_defs ORDER BY (created_by=\'system\') DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC) as $f) {
    $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step');
    $ns->execute([$f['id']]);
    $nodes = $ns->fetchAll(PDO::FETCH_ASSOC);
    $frm = null;
    if ((string) $f['biz_type'] !== '' && strpos($f['biz_type'], 'form:') !== 0) {
        $fs = $pdo->prepare('SELECT code, name FROM form_defs WHERE code=?');
        $fs->execute([$f['biz_type']]);
        $frm = $fs->fetch(PDO::FETCH_ASSOC);
    }
    $flows[] = [
        'id' => (int) $f['id'], 'name' => (string) $f['name'], 'biz_type' => (string) $f['biz_type'],
        'description' => (string) ($f['description'] ?? ''), 'enabled' => (int) $f['enabled'],
        'created_by' => (string) $f['created_by'], 'created_at' => (string) $f['created_at'],
        'nodes' => array_map(function ($n) { return ['name' => (string) ($n['node_name'] ?? ''), 'role' => (string) $n['role_key']]; }, $nodes),
        'form' => $frm,
    ];
}
function fUrl(array $f): string {
    if ($f['form']) { return '/form.php?f=' . urlencode($f['form']['code']); }
    return '/sysconfig?app=form';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>流程中心 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<link rel="stylesheet" href="/assets/flow-center.css?v=20260816">
<script src="/assets/toast.js"></script></head>
<body>
<div class="fc-wrap">
  <!-- 🧱 标准 APP 模板：左清单 + 右页签 -->
  <div class="appf">
    <div class="appf-side">
      <div class="as-head">🔄 流程中心 <span style="flex:1"></span><a href="/todo.php" style="font-size:10.5px;color:var(--brand2);font-weight:400">⏳ 待办中心 →</a></div>
      <div class="as-bar"><input class="as-s" id="fc-kw" placeholder="🔍 检索流程…" oninput="fcFilter()"></div>
      <div class="as-list" id="fc-list"></div>
    </div>
    <div class="appf-main" style="flex:1;min-width:0">
      <div class="appf-tabs">
        <a class="appf-tab on" data-i="0" onclick="fcTab(0)">🧭 流程库（<?= count($flows) ?>）<span class="at-code">FLC01</span></a>
        <a class="appf-tab" data-i="1" onclick="fcTab(1)">🧭 分工原则<span class="at-code">FLC02</span></a>
      </div>
      <div class="appf-pane on"><div id="fc-detail" class="empty">← 左侧选流程，查看节点链并发起</div></div>
      <div class="appf-pane">
        <div class="rule-box">
          <b>🧭 流程分工原则</b><br>
          1. <b>跨业务域复杂流程</b> → <b>流程中心</b>（本页）：全局编排、发起；流程 = 节点链 + 角色 + 关联表单。<br>
          2. <b>业务域内表单流程</b> → <b>业务域 APP</b>：走标准流程 <b>提交 → 复核 → 审核 → 核定</b>（表单中心「⚡ 标准流程」一键生成绑定）。<br>
          3. <b>待办中心</b>（⏳）→ 脚下看：我要处理什么 + 已处理什么。<br>
          4. 审批操作：单据页审批区 ✅通过 / ❌驳回；流转轨迹 = 节点链高亮 + 批复时间线。<br>
          5. 编排入口：表单中心 → 流程中心页签（flow 定义 + 节点编排）。
        </div>
      </div>
    </div>
  </div>
</div>
<script>
var FLOWS = <?= json_encode($flows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function fcTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t,j){t.classList.toggle('on',j===i);});
  document.querySelectorAll('.appf-pane').forEach(function(p,j){p.classList.toggle('on',j===i);});
}
function fcRenderSide(){
  var box=document.getElementById('fc-list'); if(!box) return;
  if(!FLOWS.length){ box.innerHTML='<div class="empty">暂无流程定义</div>'; return; }
  box.innerHTML=FLOWS.map(function(f){
    return '<div class="fc-list-item'+(window.__fcCur===f.id?' on':'')+'" data-kw="'+esc((f.name+' '+f.biz_type).toLowerCase())+'" onclick="fcPick('+f.id+')">'
      + '<div class="fc-li-t">🔄 '+esc(f.name)+' <span style="font-size:10px;color:'+(f.enabled?'var(--brand)':'var(--red-2)')+'">'+(f.enabled?'启用':'停用')+'</span></div>'
      + '<div class="fc-li-s">'+(f.form?('📄 '+esc(f.form.name)):'跨域/无表单')+' · '+f.nodes.length+' 节点 · '+esc(f.created_by)+'</div></div>';
  }).join('');
}
function fcPick(id){
  window.__fcCur=id;
  document.querySelectorAll('.fc-list-item').forEach(function(x){x.classList.toggle('on',x.getAttribute('onclick').indexOf(String(id))>=0);});
  var f=null; FLOWS.forEach(function(x){if(x.id===id)f=x;});
  var box=document.getElementById('fc-detail'); if(!box) return;
  if(!f){ return; }
  var h='<div style="padding:14px">'
    + '<div style="display:flex;align-items:center;gap:10px;margin-bottom:6px"><b style="font-size:15px">🔄 '+esc(f.name)+'</b><span style="font-size:10px;padding:2px 10px;border-radius:12px;background:'+(f.enabled?'#E1F5EE;color:var(--brand)':'#FCEBEB;color:var(--red-2)')+'">'+(f.enabled?'启用':'停用')+'</span></div>'
    + '<div class="fc-meta">biz_type: '+esc(f.biz_type||'—')+' · 发起人 '+esc(f.created_by)+' · '+esc(f.created_at.slice(0,10))+(f.form?(' · 关联表单「'+esc(f.form.name)+'」'):'')+'</div>'
    + '<div style="font-size:12px;color:var(--sub);margin-bottom:8px">'+esc(f.description||'（未填写描述）')+'</div>'
    + '<div class="fc-chain">'+f.nodes.map(function(n,i){return '<span class="fc-node">'+(i+1)+' '+esc(n.name||n.role)+'（'+esc(n.role)+'）</span>'+(i<f.nodes.length-1?'<span class="fc-arrow">→</span>':'');}).join('')+'</div>'
    + '<div style="display:flex;gap:8px;margin-top:10px">'
    + '<a class="fc-btn fc-go" href="'+esc(f.url)+'">🚀 发起流程</a>'
    + '<button class="fc-btn fc-line" onclick="fcHelp()">📖 如何发起</button>'
    + '</div></div>';
  box.innerHTML=h;
}
function fcFilter(){
  var kw=(document.getElementById('fc-kw').value||'').toLowerCase();
  document.querySelectorAll('#fc-list .fc-list-item').forEach(function(it){it.style.display=(!kw||(it.dataset.kw||'').indexOf(kw)>=0)?'':'none';});
}
function fcHelp(){
  toast('🚀 发起流程：\n1. 业务域内：打开关联表单（保存即自动进入流程）\n2. 跨域复杂流程：从表单中心发起（流程定义 → 对应表单）\n3. 审批：单据页 ✅通过/❌驳回，或待办中心「✍️ 去处理」');
}
(function(){ FLOWS.forEach(function(f){ f.url=fcUrl(f); }); fcRenderSide(); if(FLOWS.length) fcPick(FLOWS[0].id); })();
function fcUrl(f){ return f.form ? ('/form.php?f='+encodeURIComponent(f.form.code)) : '/sysconfig?app=form'; }
</script>
</body>
</html>
