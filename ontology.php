<?php
/**
 * 🧬 本体中心（独立 APP）
 * 通用分类本体建模：树无限层级 + 节点多业务域属性 + 属性模板 + AI 建模
 * 本体级 APP 权限（viewable 可见用户）+ 业务域多选
 * 访问：/ontology.php（工作台磁贴「🧬 本体中心」）
 */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';

function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$user = cur();
if (!$user) { header('Location: /login'); exit; }
$me = $user;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/css/controls.css">
<title>🧬 本体中心 · 鲜锋</title>
<style>
:root{--brand:var(--success);--sub:var(--gray-4);--line:#E8E8E5;--card:var(--white)}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,'Segoe UI',sans-serif;background:#f5f6f8;color:#2C2C2A;padding:20px}
.wrap{max-width:1200px;margin:0 auto}
.top{display:flex;align-items:center;gap:12px;margin-bottom:16px}
.top h1{font-size:17px;font-weight:500}
.top .back{font-size:12px;color:var(--brand2);text-decoration:none}
.card{background:var(--white);border-radius:12px;padding:20px;margin-bottom:14px;border:1px solid var(--line)}
.ptable th{text-align:left;color:var(--sub);font-weight:500;padding:8px;border-bottom:2px solid #F0EFEC;font-size:12.5px}
.ptable td{padding:8px;border-bottom:1px solid #F0EFEC;font-size:12.5px}
.ptable tr:hover{background:#FAFBFA}
.toggle{display:inline-block;width:36px;height:20px;border-radius:10px;position:relative;cursor:pointer;transition:background .15s}
.toggle i{position:absolute;top:2px;width:16px;height:16px;border-radius:50%;background:var(--white);transition:left .15s,right .15s}
.badge{display:inline-block;background:#EAF3DE;color:#3B6D11;padding:1px 8px;border-radius:10px;font-size:11px}
.badge.b{background:#E6F1FB;color:var(--brand2)}
.empty{text-align:center;padding:26px;color:var(--sub);font-size:12.5px}
ul,ol{list-style:none}
input,select,textarea{outline:none}
input:focus,select:focus,textarea:focus{border-color:var(--brand)!important}
@media(max-width:760px){.wrap{padding:0}.card{padding:14px}}
</style>
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<script src="/assets/icons.js"></script>
<script src="/assets/icon-picker.js"></script>
</head>
<body data-user="<?= je((string) ($user['username'] ?? '')) ?>">
<div class="wrap">
  <!-- 🧭 左上：APP 简介 -->
  <div class="as-intro">
    <div class="ai-icon">🧬</div>
    <div class="ai-name">本体中心</div>
    <div class="ai-desc">通用分类本体建模：树无限层级 + 节点多业务域属性 + 属性模板 + AI 建模；按业务域分类组织业务概念，零代码自建分类体系。</div>
    <div class="ai-tags"><span class="ai-tag">无限层级树</span><span class="ai-tag">多域属性</span><span class="ai-tag">AI 建模</span><span class="ai-tag">属性模板</span></div>
  </div>
  <!-- 右上：状态角标（启用/停用） -->
  <div class="as-stats" id="onto-stats"></div>
  <!-- 🧱 标准 APP 模板：左列表(检索+新增) + 右页签 -->
  <div class="appf">
    <div class="appf-side">
      <div class="as-bar">
        <input class="as-s" id="onto-kw" placeholder="🔍 检索本体名/代号…" oninput="ontoFilter()">
        <button class="as-a" onclick="openOntoModal(0)">＋ 新增</button>
      </div>
      <div class="as-head">📚 分类本体 <span style="flex:1"></span><span id="onto-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
      <div class="as-list" id="onto-side-list"><div class="empty">加载中…</div></div>
    </div>
    <div class="appf-main">
      <div class="appf-tabs">
        <a class="appf-tab on" data-i="0" onclick="ontoTab(0)">① 本体列表<span class="at-code">BT01</span></a>
        <a class="appf-tab" data-i="1" onclick="ontoTab(1)">② 本体建模<span class="at-code">BT02</span></a>
        <a class="appf-tab" data-i="2" onclick="ontoTab(2)">③ 属性模板<span class="at-code">BT03</span></a>
      </div>
      <div class="appf-sec on" data-i="0" id="ontology-list" style="font-size:13px"></div>
      <div class="appf-sec" data-i="1" id="onto-model"><div class="appf-card"><div class="empty">← 左侧选择本体 → 打开建模（或点 BT02 建模页签）</div></div></div>
      <div class="appf-sec" data-i="2" id="onto-tpl-panel"><div class="appf-card"><div class="empty">← 选择本体后查看/编辑属性模板</div></div></div>
    </div>
  </div>
</div>
<script>
function esc(s){ var d=document.createElement('div'); d.textContent = (s===null||s===undefined)?'':String(s); return d.innerHTML; }
function je2(s){ return esc(s); }
var BIZ_DOMAINS = ['研发','生产','采购','质量','仓储','销售','财务','人力','通用'];
var ontoDefs=[], curOnto=null, curNode=null, ontoUsers=[], ontoIsAdmin=true;

/* 🧱 标准 APP 模板：页签切换 + 左栏检索 */
function ontoTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t){t.classList.toggle('on',parseInt(t.dataset.i,10)===i);});
  document.querySelectorAll('.appf-sec').forEach(function(s){s.classList.toggle('on',parseInt(s.dataset.i,10)===i);});
  if(i===2)renderOntoTplPanel();
}
/* 页签3：属性模板总览 */
function renderOntoTplPanel(){
  var box=document.getElementById('onto-tpl-panel');
  if(!curOnto){box.innerHTML='<div class="appf-card"><div class="empty">← 左侧选择本体后查看其属性模板</div></div>';return;}
  var rows=curOnto.tpl||[];
  var h='<div class="appf-card"><div style="display:flex;align-items:center;margin-bottom:10px"><h3 style="margin:0;font-size:14px;flex:1">📐 属性模板：'+curOnto.icon+' '+esc(curOnto.name)+'（'+rows.length+'）</h3>';
  h+='<button class="btn btn-p" onclick="ontoTpl()">＋ 编辑模板</button></div>';
  if(!rows.length){h+='<div class="empty">暂无属性模板 — 点「＋ 编辑模板」定义各业务域属性</div>';}
  else{
    h+='<table class="ptable" style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">业务域</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">属性键</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">标签</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">类型</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">必填</th></tr></thead><tbody>';
    rows.forEach(function(t){
      h+='<tr style="border-bottom:1px solid var(--line)"><td style="padding:6px"><span class="badge b">'+esc(t.domain||'通用')+'</span></td><td style="padding:6px"><code>'+esc(t.key)+'</code></td><td style="padding:6px">'+esc(t.label)+'</td><td style="padding:6px">'+esc(t.ftype||'text')+'</td><td style="padding:6px">'+(t.required?'<span style="color:var(--red-2)">必填</span>':'—')+'</td></tr>';
    });
    h+='</tbody></table>';
  }
  h+='</div>';
  box.innerHTML=h;
}
function ontoFilter(){
  var kw=(document.getElementById('onto-kw').value||'').toLowerCase();
  document.querySelectorAll('#onto-side-list .as-item').forEach(function(it){
    it.style.display=!kw||(it.dataset.kw||'').indexOf(kw)>=0?'':'none';
  });
}
/* 左侧本体列表（可检索） */
function renderOntoSideList(){
  var box=document.getElementById('onto-side-list');
  document.getElementById('onto-count').textContent=ontoDefs.length+' 个';
  box.innerHTML=ontoDefs.map(function(o){
    var kw=(o.name+' '+(o.code||'')).toLowerCase();
    return '<div class="as-item" data-kw="'+esc(kw)+'" onclick="openOnto('+o.id+')">'+
      '<div class="ai-t">'+o.icon+' '+esc(o.name)+'</div>'+
      '<div class="ai-s">'+(o.code?'['+esc(o.code)+'] ':'')+(o.domain||[]).join('/')+' · '+o.nodes.length+' 节点</div></div>';
  }).join('')||'<div class="empty">暂无本体 — 点「＋ 新增」</div>';
}
function loadOntology(){
  fetch('/api/ontology').then(function(r){return r.json();}).then(function(j){
    ontoDefs=j.ontologies||[]; ontoUsers=j.users||[]; ontoIsAdmin=j.is_admin!==false;
    renderOntoStats();
    renderOntoSideList();
    renderOntologyList();
  });
}
/* 右上：状态角标（启用/停用本体数） */
function renderOntoStats(){
  var box=document.getElementById('onto-stats'); if(!box) return;
  var on=ontoDefs.filter(function(o){return o.enabled==1;}).length;
  var off=ontoDefs.length-on;
  box.innerHTML='<span class="as-stat on"><span class="st-dot" style="background:var(--brand)"></span><span class="st-name">🟢 全部</span><span class="st-num">'+ontoDefs.length+'</span></span>'+
    '<span class="as-stat"><span class="st-dot" style="background:var(--success)"></span><span class="st-name">✅ 启用</span><span class="st-num">'+on+'</span></span>'+
    '<span class="as-stat"><span class="st-dot" style="background:var(--warm-gray)"></span><span class="st-name">⏸ 停用</span><span class="st-num">'+off+'</span></span>';
}
function renderOntologyList(){
  var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
  h+='<h3 style="margin:0;font-size:14px;flex:1">📚 分类本体'+(ontoIsAdmin?'':'（只读视图）')+'</h3>';
  if(ontoIsAdmin)h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openOntoModal(0)">＋ 新建本体</button></div>';
  else h+='</div>';
  h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>本体</th><th>代号</th><th>业务域</th><th>节点</th><th>启用</th><th>操作</th></tr></thead><tbody>';
  ontoDefs.forEach(function(o){
    var dms=(o.domain||[]).map(function(x){return '<span class="badge b" style="margin:1px">'+esc(x)+'</span>';}).join(' ')||'<span class="badge">通用</span>';
    h+='<tr style="border-bottom:1px solid var(--line)"><td><b>'+o.icon+' '+esc(o.name)+'</b><div style="font-size:11px;color:var(--sub)">'+esc(o.description||'')+'</div></td>';
    h+='<td><code style="background:#f4f4f4;padding:2px 6px;border-radius:5px;font-size:12px">'+esc(o.code)+'</code></td>';
    h+='<td>'+dms+'</td><td>'+o.nodes.length+'</td>';
    h+='<td>'+(ontoIsAdmin?'<span class="toggle" style="background:'+(o.enabled==1?'var(--success)':'#ccc')+'" onclick="toggleOnto('+o.id+')"><i style="'+(o.enabled==1?'right:2px':'left:2px')+'"></i></span>':'<span class="badge">'+(o.enabled==1?'启用':'停用')+'</span>')+'</td>';
    h+='<td style="white-space:nowrap"><button style="padding:3px 10px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="openOnto('+o.id+')">🧬 打开建模</button> ';
    if(ontoIsAdmin)h+='<button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openOntoModal('+o.id+')">编辑</button> ';
    if(ontoIsAdmin)h+='<button style="padding:3px 10px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delOnto('+o.id+')">删除</button></td></tr>';
  });
  if(!ontoDefs.length)h+='<tr><td colspan="6" class="empty">暂无本体'+(ontoIsAdmin?' — 点「＋ 新建本体」开始建模':'')+'</td></tr>';
  h+='</tbody></table></div>';
  document.getElementById('ontology-list').innerHTML=h;
}
/* —— 本体新建/编辑（业务域多选 + 可见用户多选） —— */
function openOntoModal(id){
  var o=null;ontoDefs.forEach(function(x){if(x.id==id)o=x;});
  var dms=o?(o.domain||[]):[];
  var views=o?(o.viewable||[]):[];
  var mk='<div id="onto-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:560px;max-height:90vh;overflow:auto">';
  mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(o?'✏️ 编辑本体':'＋ 新建本体')+'</h3>';
  mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
  mk+='<div><label style="font-size:12px;color:var(--sub)">名称 *</label><input id="onto_name" value="'+esc(o?o.name:'')+'" placeholder="如 组织层级 / 物料分类" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
  mk+='<div><label style="font-size:12px;color:var(--sub)">代号 *（唯一）</label><input id="onto_code" value="'+esc(o?o.code:'')+'" placeholder="如 org_tree" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
  mk+='<div><label style="font-size:12px;color:var(--sub)">图标</label><input id="onto_icon" value="'+esc(o?o.icon:'🧬')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
  mk+='<div></div>';
  mk+='</div>';
  mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">业务域（可多选）</label><div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:5px">';
  BIZ_DOMAINS.forEach(function(dm){
    mk+='<label style="display:inline-flex;align-items:center;gap:4px;border:1px solid var(--line-2);border-radius:16px;padding:4px 12px;cursor:pointer;font-size:12px;background:'+(dms.indexOf(dm)>=0?'#E6F1FB':'var(--white)')+'" id="dm-lb-'+esc(dm)+'"><input type="checkbox" value="'+esc(dm)+'"'+(dms.indexOf(dm)>=0?' checked':'')+' onchange="dmToggle(this)" style="cursor:pointer">'+esc(dm)+'</label>';
  });
  mk+='</div></div>';
  mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">描述</label><textarea id="onto_desc" rows="2" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">'+esc(o?o.description:'')+'</textarea></div>';
  if(ontoIsAdmin&&ontoUsers.length){
    mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">👥 可见用户（APP 权限：留空=公开给全部用户）</label><div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:5px">';
    ontoUsers.forEach(function(un){
      mk+='<label style="display:inline-flex;align-items:center;gap:4px;border:1px solid var(--line-2);border-radius:16px;padding:4px 12px;cursor:pointer;font-size:12px;background:'+(views.indexOf(un)>=0?'#FDF3E3':'var(--white)')+'" id="vu-lb-'+esc(un)+'"><input type="checkbox" value="'+esc(un)+'"'+(views.indexOf(un)>=0?' checked':'')+' onchange="vuToggle(this)" style="cursor:pointer">'+esc(un)+'</label>';
    });
    mk+='</div><div style="font-size:11px;color:var(--sub);margin-top:4px">勾选后仅这些用户可看到/打开此本体；未勾选任何用户=公开</div></div>';
  }
  mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'onto-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
  mk+='<button onclick="saveOnto('+(o?o.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function dmToggle(el){
  var lb=document.getElementById('dm-lb-'+esc(el.value));
  if(lb)lb.style.background=el.checked?'#E6F1FB':'var(--white)';
}
function vuToggle(el){
  var lb=document.getElementById('vu-lb-'+esc(el.value));
  if(lb)lb.style.background=el.checked?'#FDF3E3':'var(--white)';
}
function saveOnto(id){
  var dms=[];document.querySelectorAll('#onto-modal input[type="checkbox"]').forEach(function(cb){if(cb.value&&BIZ_DOMAINS.indexOf(cb.value)>=0&&cb.checked)dms.push(cb.value);});
  var views=[];document.querySelectorAll('#onto-modal input[type="checkbox"]').forEach(function(cb){if(ontoUsers.indexOf(cb.value)>=0&&cb.checked)views.push(cb.value);});
  var d={action:id?'update_onto':'add_onto',id:id,name:document.getElementById('onto_name').value.trim(),code:document.getElementById('onto_code').value.trim(),domain:dms,viewable:views,icon:document.getElementById('onto_icon').value.trim()||'🧬',description:document.getElementById('onto_desc').value.trim()};
  if(!d.name){toast('名称必填');return;}
  fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){document.getElementById('onto-modal')&&document.getElementById('onto-modal').remove();loadOntology();}
    else toast(j.error||'保存失败');
  });
}
function toggleOnto(id){fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle_onto',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadOntology();});}
function delOnto(id){if(!confirm('删除本体将级联删除全部节点，确认？'))return;fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_onto',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadOntology();});}
/* —— 建模视图 —— */
function openOnto(id){ontoDefs.forEach(function(x){if(x.id==id)curOnto=x;});curNode=null;renderOntoView();ontoTab(1);}
function ontoNodeById(id){var r=null;(curOnto.nodes||[]).forEach(function(n){if(n.id==id)r=n;});return r;}
function ontoTreeHtml(parentId,depth){
  var kids=(curOnto.nodes||[]).filter(function(n){return n.parent_id===parentId;}).sort(function(a,b){return (a.sort||0)-(b.sort||0)||a.id-b.id;});
  if(!kids.length)return'';
  var h='<ul style="padding-left:'+(depth?18:0)+'px;margin:0">';
  kids.forEach(function(n){
    var hasKids=(curOnto.nodes||[]).some(function(x){return x.parent_id===n.id;});
    h+='<li style="padding:2px 0"><div style="display:flex;align-items:center;gap:6px;padding:4px 8px;border-radius:8px;cursor:pointer;background:'+(curNode&&curNode.id===n.id?'#E6F1FB':'transparent')+'" onclick="selectNode('+n.id+')">';
    h+='<span style="color:'+(n.color||'#999')+'">'+(n.icon||(hasKids?'📁':'📄'))+'</span><span style="font-size:13px;flex:1">'+esc(n.name)+'</span>';
    h+='<span style="font-size:10px;color:var(--sub)">'+(n.code||'')+'</span>';
    if(ontoIsAdmin)h+='<button onclick="event.stopPropagation();addNode('+n.id+')" title="新增子节点" style="padding:1px 6px;border:1px solid var(--line-2);border-radius:5px;background:var(--white);cursor:pointer;font-size:11px">＋</button></div>';
    h+=ontoTreeHtml(n.id,depth+1)+'</li>';
  });
  return h+'</ul>';
}
function renderOntoView(){
  var h='<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px"><h3 style="margin:0;font-size:15px;flex:1">'+curOnto.icon+' '+esc(curOnto.name)+' <span style="font-size:11px;color:var(--sub)">'+esc(curOnto.description||'')+' · '+curOnto.nodes.length+' 节点</span></h3>';
  if(ontoIsAdmin)h+='<button style="padding:5px 12px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px" onclick="addNode(0)">＋ 新增根节点</button> ';
  if(ontoIsAdmin)h+='<button style="padding:5px 12px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px" onclick="ontoAiTree()">🤖 AI 生成树</button> ';
  if(ontoIsAdmin)h+='<button style="padding:5px 12px;border:1px solid #D9A441;color:#8A6116;background:#FDF3E3;border-radius:8px;cursor:pointer;font-size:12px" onclick="ontoTpl()">📐 属性模板</button> ';
  h+='<button style="padding:5px 12px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px" onclick="ontoTab(0)">← 返回列表</button></div>';
  h+='<div style="display:flex;gap:12px;align-items:flex-start">';
  h+='<div style="width:300px;flex-shrink:0;background:#FAFBFA;border:1px solid var(--line);border-radius:10px;padding:10px;max-height:72vh;overflow:auto">'+ontoTreeHtml(0,0)+(curOnto.nodes.length?'':'<div style="text-align:center;color:var(--sub);font-size:12px;padding:20px">空树'+(ontoIsAdmin?' — 新增根节点或 🤖 AI 生成':'')+'</div>')+'</div>';
  h+='<div style="flex:1">'+(curNode?renderNodePanel():'<div style="text-align:center;color:var(--sub);font-size:13px;padding:40px;border:1px dashed var(--line);border-radius:10px">← 点击左侧节点查看/编辑属性</div>')+'</div>';
  h+='</div>';
  document.getElementById('onto-model').innerHTML=h;
}
function selectNode(id){curNode=ontoNodeById(id);renderOntoView();}
function addNode(parentId){
  var mk='<div id="onn-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:460px">';
  mk+='<h3 style="margin:0 0 12px;font-size:15px">＋ 新增节点'+(parentId?'（父：'+esc((ontoNodeById(parentId)||{}).name||'')+'）':'（根节点）')+'</h3>';
  mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px"><div><label style="font-size:12px;color:var(--sub)">名称 *</label><input id="onn_name" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
  mk+='<div><label style="font-size:12px;color:var(--sub)">编码</label><input id="onn_code" placeholder="如 CORP-8100" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div></div>';
  mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">分类解释（标注说明）</label><textarea id="onn_desc" rows="3" placeholder="该分类的含义、包含范围…" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></textarea>';
  mk+='<div style="margin-top:6px;text-align:right"><button onclick="ontoAiExplain(\'onn_desc\')" style="padding:4px 10px;border:1px solid #85B7EB;color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:11px">✨ AI 生成解释</button></div></div>';
  mk+='<div style="margin-top:14px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'onn-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
  mk+='<button onclick="saveNode('+parentId+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function saveNode(parentId){
  var name=document.getElementById('onn_name').value.trim();
  if(!name){toast('名称必填');return;}
  fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'add_node',ontology_id:curOnto.id,parent_id:parentId,name:name,code:document.getElementById('onn_code').value.trim(),description:document.getElementById('onn_desc').value.trim()})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){document.getElementById('onn-modal').remove();reloadOnto();}
    else toast(j.error||'保存失败');
  });
}
function ontoAiExplain(targetId){
  var name=document.getElementById('onn_name').value.trim();
  var btn=document.querySelector('#onn-modal button:has-text("AI 生成解释")');
  if(btn){btn.textContent='⏳ 生成中…';btn.disabled=true;}
  fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'explain',name:name,ontology_name:curOnto.name})}).then(function(r){return r.json();}).then(function(j){
    if(btn){btn.textContent='✨ AI 生成解释';btn.disabled=false;}
    if(j.ok)document.getElementById(targetId).value=j.text.trim();
    else toast(j.error||'生成失败');
  });
}
function renderNodePanel(){
  var n=curNode;
  var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:8px"><h4 style="margin:0;font-size:14px;flex:1">'+(n.icon||'📄')+' '+esc(n.name)+'</h4>';
  if(ontoIsAdmin)h+='<button onclick="delNode('+n.id+')" style="padding:4px 10px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删除（含子孙）</button></div>';
  h+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px">';
  h+='<div><label style="font-size:11px;color:var(--sub)">名称</label><input id="np_name" value="'+esc(n.name)+'"'+(ontoIsAdmin?'':' disabled')+' style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px"></div>';
  h+='<div><label style="font-size:11px;color:var(--sub)">编码</label><input id="np_code" value="'+esc(n.code||'')+'"'+(ontoIsAdmin?'':' disabled')+' style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px"></div>';
  h+='</div>';
  h+='<div style="margin-top:8px"><label style="font-size:11px;color:var(--sub)">分类解释</label><textarea id="np_desc" rows="2"'+(ontoIsAdmin?'':' disabled')+' style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">'+esc(n.description||'')+'</textarea>';
  if(ontoIsAdmin)h+='<div style="margin-top:4px;text-align:right"><button onclick="aiExplainNode()" style="padding:3px 10px;border:1px solid #85B7EB;color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:11px">✨ AI 解释</button></div></div>';
  h+='<div style="font-size:12px;font-weight:500;margin:12px 0 6px;color:#8A6116">📋 业务域属性'+(curOnto.tpl&&curOnto.tpl.length?'（按模板）':'')+'</div>';
  var attrs=n.attrs||{};
  var tplGroups={};
  (curOnto.tpl||[]).forEach(function(t){ (tplGroups[t.domain||'通用']=tplGroups[t.domain||'通用']||[]).push(t); });
  var domains=Object.keys(tplGroups);
  if(!domains.length){ domains=['通用']; tplGroups['通用']=[]; }
  domains.forEach(function(dm){
    var items=tplGroups[dm];
    h+='<div style="border:1px solid var(--line);border-radius:8px;padding:8px;margin-bottom:8px"><div style="font-size:11px;font-weight:500;color:var(--brand2);margin-bottom:6px">▍'+esc(dm)+'</div><div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">';
    if(items.length){
      items.forEach(function(t){
        var v=(attrs[dm]||{})[t.attr_key]||'';
        h+='<div><label style="font-size:11px;color:var(--sub)">'+esc(t.attr_label)+(t.required?' <span style="color:var(--red-2)">*</span>':'')+'</label>';
        if(t.attr_type==='textarea'){h+='<textarea data-ad="'+esc(dm)+'" data-ak="'+esc(t.attr_key)+'" rows="2"'+(ontoIsAdmin?'':' disabled')+' style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">'+esc(v)+'</textarea>';}
        else{h+='<input data-ad="'+esc(dm)+'" data-ak="'+esc(t.attr_key)+'" type="'+t.attr_type+'" value="'+esc(v)+'"'+(ontoIsAdmin?'':' disabled')+' style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">';}
        h+='</div>';
      });
    } else {
      h+='<div style="grid-column:1/-1;font-size:11px;color:var(--sub)">（可在「📐 属性模板」中为 '+esc(dm)+' 域定义属性）</div>';
    }
    h+='</div></div>';
  });
  if(ontoIsAdmin){
    h+='<div style="margin-top:12px;display:flex;gap:8px"><button onclick="saveNodeInfo()" style="padding:7px 20px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:13px">💾 保存节点</button>';
    h+='<button onclick="addNode('+n.id+')" style="padding:7px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">＋ 子节点</button></div>';
  }
  h+='</div>';
  return h;
}
function saveNodeInfo(){
  var n=curNode;
  var attrs={};
  document.querySelectorAll('#ontology-list [data-ad]').forEach(function(el){
    var dm=el.getAttribute('data-ad'),ak=el.getAttribute('data-ak');
    (attrs[dm]=attrs[dm]||{})[ak]=el.value;
  });
  fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'update_node',id:n.id,ontology_id:curOnto.id,name:document.getElementById('np_name').value.trim(),code:document.getElementById('np_code').value.trim(),description:document.getElementById('np_desc').value.trim()})})
    .then(function(r){return r.json();}).then(function(j1){
      return fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_attrs',id:n.id,attrs:attrs})}).then(function(r2){return r2.json();});
    }).then(function(j2){
      if(j2.ok){toast('✅ 节点已保存');reloadOnto();}
      else toast(j2.error||'保存失败');
    });
}
function delNode(id){if(!confirm('删除该节点及其全部子孙？'))return;fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_node',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok){curNode=null;reloadOnto();}});}
function aiExplainNode(){
  var btn=document.querySelector('#ontology-list button:has-text("AI 解释")');
  if(btn){btn.textContent='⏳…';btn.disabled=true;}
  fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'explain',name:document.getElementById('np_name').value.trim(),ontology_name:curOnto.name})}).then(function(r){return r.json();}).then(function(j){
    if(btn){btn.textContent='✨ AI 解释';btn.disabled=false;}
    if(j.ok)document.getElementById('np_desc').value=j.text.trim();
    else toast(j.error||'生成失败');
  });
}
function reloadOnto(){loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});curNode=curNode?ontoNodeById(curNode.id):null;renderOntoView();},400);}
function ontoAiTree(){
  var mk='<div id="ona-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:520px">';
  mk+='<h3 style="margin:0 0 6px;font-size:15px">🤖 AI 生成分类树</h3>';
  mk+='<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">描述分类体系 → AI 自动生成 2~4 层树（含每节点分类解释）→ 确认后建入当前本体</div>';
  mk+='<textarea id="ona-desc" rows="4" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="例：复合调味料的香辛料分类体系：辣椒类、花椒类、香草类、香辛粉类、复合香辛料，每个下细分常用品种"></textarea>';
  mk+='<div style="margin-top:14px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'ona-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
  mk+='<button onclick="runOntoAi()" style="padding:7px 18px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer">✨ 生成树</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function runOntoAi(){
  var desc=document.getElementById('ona-desc').value.trim();
  if(!desc){toast('请描述分类体系');return;}
  var btn=document.querySelector('#ona-modal button:last-child');btn.textContent='⏳ AI 生成中…';btn.disabled=true;
  fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'gen_tree',desc:desc,ontology_id:curOnto.id,parent_id:0})}).then(function(r){return r.json();}).then(function(j){
    document.getElementById('ona-modal')&&document.getElementById('ona-modal').remove();
    if(j.ok){toast('✅ AI 已生成 '+j.nodes+' 个节点');reloadOnto();}
    else toast(j.error||'生成失败');
  });
}
function ontoTpl(){
  var rows=curOnto.tpl||[];
  var mk='<div id="ont-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:640px;max-height:86vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;margin-bottom:10px"><h3 style="margin:0;font-size:15px">📐 节点属性模板</h3><span style="font-size:11px;color:var(--sub);margin-left:8px">定义各业务域的属性，节点编辑时按模板填写</span><span style="flex:1"></span>';
  mk+='<button onclick="document.getElementById(\'ont-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk+='<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">业务域</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">属性键</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">标签</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">类型</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">必填</th><th></th></tr></thead><tbody id="ont-tbody">';
  rows.forEach(function(t,i){mk+=ontTplRow(t,i);});
  mk+='</tbody></table>';
  mk+='<button onclick="addOntTplRow()" style="margin-top:8px;padding:5px 14px;border:1px dashed #85B7EB;color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 添加属性</button>';
  mk+='<div style="margin-top:12px;display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'ont-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
  mk+='<button onclick="saveOntoTpl()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存模板</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function ontTplRow(t,i){
  var dm=t.domain||'通用';
  var inPreset=BIZ_DOMAINS.indexOf(dm)>=0;
  var opts=BIZ_DOMAINS.map(function(x){return '<option value="'+esc(x)+'"'+(dm===x?' selected':'')+'>'+esc(x)+'</option>';}).join('')
    +'<option value="__custom__"'+(inPreset?'':' selected')+'>自定义…</option>';
  return '<tr style="border-bottom:1px solid var(--line)"><td style="padding:4px"><span class="tpl-domain-cell">'
    +(inPreset
      ?'<select data-t="domain" onchange="tplDomainChange(this)" style="width:104px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+opts+'</select>'
      :'<input value="'+esc(dm)+'" data-t="domain" placeholder="输入业务域" style="width:104px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">')
    +'</span></td>'
    +'<td style="padding:4px"><input value="'+esc(t.attr_key)+'" data-t="key" placeholder="如 法人" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
    +'<td style="padding:4px"><input value="'+esc(t.attr_label)+'" data-t="label" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
    +'<td style="padding:4px"><select data-t="type" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+['text','number','date','textarea'].map(function(x){return '<option value="'+x+'"'+(t.attr_type===x?' selected':'')+'>'+x+'</option>';}).join('')+'</select></td>'
    +'<td style="padding:4px;text-align:center"><input type="checkbox" data-t="req" '+(t.required?'checked':'')+' style="cursor:pointer"></td>'
    +'<td style="padding:4px"><button onclick="this.closest(\'tr\').remove()" style="padding:2px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">删</button></td></tr>';
}
function tplDomainChange(sel){
  if(sel.value==='__custom__'){
    var cell=sel.closest('.tpl-domain-cell');
    cell.innerHTML='<input data-t="domain" placeholder="输入业务域" style="width:104px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">';
    cell.querySelector('input').focus();
  }
}
function addOntTplRow(){document.getElementById('ont-tbody').insertAdjacentHTML('beforeend',ontTplRow({domain:'',attr_key:'',attr_label:'',attr_type:'text',required:0},0));}
function saveOntoTpl(){
  var tpl=[];
  document.querySelectorAll('#ont-tbody tr').forEach(function(tr){
    tpl.push({domain:tr.querySelector('[data-t="domain"]').value.trim()||'通用',attr_key:tr.querySelector('[data-t="key"]').value.trim(),attr_label:tr.querySelector('[data-t="label"]').value.trim(),attr_type:tr.querySelector('[data-t="type"]').value,required:tr.querySelector('[data-t="req"]').checked?1:0});
  });
  fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_tpl',ontology_id:curOnto.id,tpl:tpl})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){document.getElementById('ont-modal').remove();toast('✅ 模板已保存');reloadOnto();}
    else toast(j.error||'保存失败');
  });
}
loadOntology();
</script>
</body>
</html>
