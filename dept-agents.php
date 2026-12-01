<?php
/* 鲜锋 · 部门级 Agent 门面（试点 · 2026-10-24）
   铁律：鲜锋不建 Agent 运行时——本页只展示/转策元 API（动作清单、五件套、台账）。 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$meName = (string) ($user['username'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🏢 部门 Agent · 鲜锋</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1000px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}.tile b{font-size:17px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.btn{padding:6px 12px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:12px}
.btn2{padding:6px 12px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:8px;cursor:pointer;font-size:12px}
pre{background:#f7f6f2;padding:10px;border-radius:8px;font-size:11px;overflow:auto;max-height:260px}
.ok{color:#0f6e56}.warn{color:#b8860b}.muted{color:#8a8880}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>🏢 部门 Agent 门面</h1><span class="sub">鲜锋只做交付面 · 运行时与轨迹在策元（API 引用，不建第二套）</span></div>

  <div class="card">
    <b>🧑‍💼 上架五件套（部门/责任人/绑定动作/验收指标/试跑留痕）</b>
    <div id="sum" class="grid"></div>
    <div id="agents" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>⚡ 可执行动作（来自策元动作注册表）</b>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <select id="act" style="min-width:320px"></select>
      <input id="msg" placeholder="给员工的指令（可选）" style="flex:1;min-width:200px">
      <button class="btn" onclick="runAct()">▶ 执行（策元代跑）</button>
    </div>
    <pre id="actOut" style="display:none"></pre>
  </div>

  <div class="card">
    <b>📜 策元编排台账（只读）</b>
    <div id="tasks" style="margin-top:8px"></div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function loadAgents(){
  fetch('/api/dept/agents').then(r=>r.json()).then(function(j){
    if(!j.ok){ toastec(j); return; }
    var total=j.total||0, pass=j.pass||0, rate=j.enabled_pass_rate||0;
    document.getElementById('sum').innerHTML =
      '<div class="tile"><b>'+total+'</b><span>员工总数</span></div>'
      +'<div class="tile"><b class="'+(pass>0?'ok':'warn')+'">'+pass+'</b><span>五件套全过</span></div>'
      +'<div class="tile"><b>'+rate+'%</b><span>合格率</span></div>'
      +'<div class="tile"><b class="muted">策元</b><span>运行时归属</span></div>';
    var rows=(j.agents||[]).filter(a=>a.enabled===1);
    document.getElementById('agents').innerHTML='<table><tr><th>员工</th><th>部门</th><th>责任人</th><th>验收指标</th><th>五件套</th></tr>'
      +rows.map(a=>{
        var s=a.items||{};
        var mark=k=>s[k]?'✅':'—';
        return '<tr><td>'+esc(a.name)+' <span class="muted">'+esc(a.code)+'</span></td><td>'+esc(a.dept||'—')+'</td><td>'+esc(a.owner||'—')+'</td><td>'+esc(a.metric||'—')+'</td><td>'+mark('dept')+mark('owner')+mark('action')+mark('metric')+mark('ran')+'</td></tr>';
      }).join('')+'</table>';
  }).catch(function(){toastMsg('网络错误');});
}
function toastec(j){ toastMsg(j.error||'失败'); }
function loadActions(){
  fetch('/api/dept/actions').then(r=>r.json()).then(function(j){
    if(!j.ok){ return; }
    document.getElementById('act').innerHTML=(j.actions||[]).map(a=>'<option value="'+a.id+'">'+esc(a.entity)+' · '+esc(a.action_name)+' ['+esc(a.impl_type)+']</option>').join('');
  });
}
function runAct(){
  var id=+(document.getElementById('act').value||0); var msg=(document.getElementById('msg').value||'').trim();
  if(!id){ toastMsg('请选择动作'); return; }
  fetch('/api/dept/action-run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,payload:{message:msg}})})
    .then(r=>r.json()).then(function(j){ var o=document.getElementById('actOut'); o.style.display='block'; o.textContent=JSON.stringify(j,null,2); toastMsg(j.ok?'执行完成':(j.error||'失败')); })
    .catch(function(){toastMsg('网络错误');});
}
function loadTasks(){
  fetch('/api/dept/tasks').then(r=>r.json()).then(function(j){
    var ts=(j.tasks||[]).slice(0,12);
    document.getElementById('tasks').innerHTML=ts.length?'<table><tr><th>#</th><th>任务</th><th>状态</th><th>时间</th></tr>'
      +ts.map(t=>'<tr><td>'+t.id+'</td><td>'+esc(t.summary)+'</td><td>'+esc(t.status)+'</td><td>'+esc((t.created_at||'').slice(0,16))+'</td></tr>').join('')+'</table>':'<div class="muted">暂无</div>';
  }).catch(function(){});
}
loadAgents(); loadActions(); loadTasks();
</script>
</body>
</html>
