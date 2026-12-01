<?php
/**
 * 👥 员工中心 · 人力组织与员工中心
 * 能力：员工档案（工号/姓名/账号/联系方式/状态）
 *       多组织挂名（一员工可在多个组织任职，各带业务域+层级+审批动作）
 *       业务域角色模板（8 大域 × 职员/主管/经理/总监，动作=经办/复核/审核/核定）
 * 访问：/emps.php（admin）
 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';

$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$roles = (array) ($user['roles'] ?? [$user['role'] ?? '']);
if (!in_array('admin', $roles, true)) { http_response_code(403); exit('仅管理员可访问员工中心'); }
function je2(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$DOMAINS = ['研发', '销售', '采购', '仓储', '生产', '质量', '财务', '人力'];
$LEVELS = [['clerk', '职员', '经办'], ['supervisor', '主管', '复核'], ['manager', '经理', '审核'], ['director', '总监', '核定']];
?>
<!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>员工中心 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/emps.css?v=20260818">
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
</head><body>
<div class="top">
  <h1>👥 员工中心</h1>
  <span>人力组织与员工中心 · 员工多组织挂名 · 业务域 × 层级 × 审批动作（研发总监=研发域+总监+核定）</span>
  <span style="flex:1"></span>
  <a class="btn btn-g" href="/org">🏛️ 组织权限中心</a>
</div>
<div class="appf">
  <!-- 左栏：检索 + 新增 + 列表 -->
  <div class="appf-side">
    <div class="as-head">👥 员工档案 <span style="flex:1"></span><span id="emp-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
    <div class="as-bar">
      <input class="as-s" id="emp-kw" placeholder="🔍 检索姓名/工号/账号…" oninput="empFilter()">
      <button class="as-a" onclick="openEmp(0)">＋ 新增</button>
    </div>
    <div class="as-list" id="emp-list"><div class="empty">加载中…</div></div>
  </div>
  <!-- 右区：功能页签（2 字母 APP 码 + 2 数字页签号） -->
  <div class="appf-main">
    <div class="appf-tabs">
      <a class="appf-tab on" data-i="0" onclick="appTab(0)">① 员工档案<span class="at-code">YG01</span></a>
      <a class="appf-tab" data-i="1" onclick="appTab(1)">② 组织挂名<span class="at-code">YG02</span></a>
      <a class="appf-tab" data-i="2" onclick="appTab(2)">③ 业务域角色<span class="at-code">YG03</span></a>
    </div>
    <!-- 页签1：员工档案（详情） -->
    <div class="appf-sec on" data-i="0" id="emp-detail">
      <div class="appf-card"><div class="empty">← 选择左侧员工查看/编辑档案与组织挂名</div></div>
    </div>
    <!-- 页签2：组织挂名（按员工维度总览） -->
    <div class="appf-sec" data-i="1" id="post-panel">
      <div class="appf-card"><div class="empty">← 选择左侧员工查看其组织挂名</div></div>
    </div>
    <!-- 页签3：业务域角色模板 -->
    <div class="appf-sec" data-i="2" id="tpl-panel">
      <div class="appf-card"><h3>🧭 业务域角色模板（8 大域 × 4 级 · 域×层级×审批动作）</h3><div id="tpl-grid"></div></div>
    </div>
  </div>
</div>
<div id="emp-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:99;align-items:center;justify-content:center">
  <div style="background:var(--white);border-radius:14px;padding:20px;width:560px;max-height:88vh;overflow:auto">
    <h3 style="font-size:15px;margin-bottom:12px" id="em-title">＋ 新建员工</h3>
    <div class="row"><label>工号</label><input id="e_no" placeholder="留空自动生成 EMPxxxxxx"></div>
    <div class="row"><label>姓名 *</label><input id="e_name"></div>
    <div class="row"><label>登录账号</label><select id="e_user"><option value="0">（不关联）</option></select></div>
    <div class="row"><label>性别</label><select id="e_gender"><option value="">—</option><option>男</option><option>女</option></select></div>
    <div class="row"><label>手机</label><input id="e_phone"></div>
    <div class="row"><label>邮箱</label><input id="e_email"></div>
    <div class="row"><label>身份证</label><input id="e_idcard" placeholder="18 位身份证号"></div>
    <div class="row"><label>微信号</label><input id="e_wechat"></div>
    <div class="row"><label>入职日期</label><input id="e_hire" type="date"></div>
    <div class="row"><label>状态</label><select id="e_status"><option value="active">在职</option><option value="leave">离职</option><option value="trial">试用</option></select></div>
    <div class="row"><label>备注</label><input id="e_remark"></div>
    <div style="margin-top:10px;border:1px solid var(--line);border-radius:10px;padding:10px">
      <div style="display:flex;align-items:center;margin-bottom:8px"><b style="font-size:13px">🏛️ 组织与业务域角色（一步到位）</b><span style="font-size:11px;color:var(--sub);margin-left:8px">部门 + 业务域 + 层级角色，可加多行多组织挂名</span><span style="flex:1"></span>
      <button class="btn btn-p" style="padding:4px 12px;font-size:11.5px" onclick="addEmpPostRow()">＋ 添加挂名</button></div>
      <div id="emp-posts"></div>
      <div id="emp-posts-empty" style="font-size:11.5px;color:var(--sub);padding:4px 0">（可不选，创建后再挂名）</div>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px">
      <button class="btn btn-g" onclick="document.getElementById('emp-modal').style.display='none'">取消</button>
      <button class="btn btn-p" onclick="saveEmp()">💾 保存员工</button>
    </div>
  </div>
</div>
<div id="post-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:99;align-items:center;justify-content:center">
  <div style="background:var(--white);border-radius:14px;padding:20px;width:520px;max-height:88vh;overflow:auto">
    <h3 style="font-size:15px;margin-bottom:4px">＋ 组织挂名</h3>
    <div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">选择组织 + 业务域角色（域 × 层级 × 审批动作）——一员工可在多个组织挂名</div>
    <div class="row"><label>人员</label><span id="p-user-box" style="flex:1"><button class="btn btn-g" onclick="pickPostUser()">🔍 选人员</button> <span id="p-user-name" style="font-size:12px;color:var(--sub)"></span></span></div>
    <div class="row"><label>组织</label><span id="p-org-box" style="flex:1"><button class="btn btn-g" onclick="pickPostOrg()">🔍 选部门</button> <span id="p-org-name" style="font-size:12px;color:var(--sub)"></span></span></div>
    <div class="row"><label>业务域</label><select id="p-domain" onchange="renderPostRoles()"></select></div>
    <div class="row"><label>角色</label><select id="p-role"></select></div>
    <div class="row"><label>默认任职</label><select id="p-primary"><option value="0">否</option><option value="1">是</option></select></div>
    <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px">
      <button class="btn btn-g" onclick="document.getElementById('post-modal').style.display='none'">取消</button>
      <button class="btn btn-p" onclick="savePost()">💾 保存挂名</button>
    </div>
  </div>
</div>
<script src="/assets/picker.js"></script>
<script>
var E = { emps: [], posts: [], tpl: [], orgs: [], users: [], cur: 0 };
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
/* 🧱 标准 APP 模板：页签切换 + 左侧检索 */
function appTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t){t.classList.toggle('on',parseInt(t.dataset.i,10)===i);});
  document.querySelectorAll('.appf-sec').forEach(function(s){s.classList.toggle('on',parseInt(s.dataset.i,10)===i);});
}
function empFilter(){
  var kw=(document.getElementById('emp-kw').value||'').toLowerCase();
  document.querySelectorAll('#emp-list .emp').forEach(function(it){
    var hit=!kw || (it.dataset.kw||'').indexOf(kw)>=0;
    it.style.display=hit?'':'none';
  });
  // 检索框后新增按钮保持可见（as-bar 布局）
}
function load(){
  fetch('/api/emps').then(r=>r.json()).then(j=>{
    E.emps=j.emps||[];E.posts=j.posts||[];E.tpl=j.tpl||[];E.orgs=j.orgs||[];E.users=j.users||[];
    renderEmpList();renderDetail();renderTpl();renderPostPanel();
  });
}
function renderEmpList(){
  var box=document.getElementById('emp-list');
  document.getElementById('emp-count').textContent=E.emps.length+' 人';
  if(!E.emps.length){box.innerHTML='<div class="empty">暂无员工 — 点「＋ 新建员工」</div>';return;}
  box.innerHTML=E.emps.map(function(x){
    var posts=E.posts.filter(p=>p.user_id===x.user_id);
    // 挂名组织标签：组织名 + 层级角色
    var tags=posts.map(function(p){
      return '<span class="ep-tag" title="'+esc((p.domain||'')+' · '+(p.action||''))+'">'+
        esc(p.org_name||'?')+'·'+esc(p.role_name||p.role_code||'')+'</span>';
    }).join('');
    var kw=(x.name+' '+(x.emp_no||'')+' '+(x.uname||'')).toLowerCase();
    return '<div class="emp'+(E.cur===x.id?' on':'')+'" data-kw="'+esc(kw)+'" onclick="selectEmp('+x.id+')">'+
      '<div class="en">'+esc(x.name)+(x.status!=='active'?' <span style="color:var(--red-2);font-size:10px">['+esc(x.status)+']</span>':'')+'</div>'+
      '<div class="es">'+esc(x.emp_no||'')+' · '+(x.uname?esc(x.uname):'未关联账号')+'</div>'+
      (tags?'<div class="ep-tags">'+tags+'</div>':'')+
      (!posts.length?'<div class="es" style="color:var(--warm-gray)">未挂名组织</div>':'')+'</div>';
  }).join('');
}
function selectEmp(id){E.cur=id;renderEmpList();renderDetail();renderPostPanel();}
function renderDetail(){
  var x=null;E.emps.forEach(function(e){if(e.id===E.cur)x=e;});
  var box=document.getElementById('emp-detail');
  if(!x){
    box.innerHTML='<div class="appf-card"><div class="empty">← 选择左侧员工查看/编辑档案与组织挂名</div></div>';
    return;
  }
  var h='<div class="card"><div style="display:flex;align-items:center;gap:12px;margin-bottom:10px">';
  // 头像 + 上传
  h+='<div style="position:relative;width:56px;height:56px;flex-shrink:0">';
  h+='<img src="'+(x.avatar?esc(x.avatar):'data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="56" height="56"><rect width="56" height="56" rx="28" fill="#E1F5EE"/><text x="28" y="36" text-anchor="middle" font-size="22" fill="var(--brand)">'+esc(x.name.slice(0,1))+'</text></svg>'))+'" style="width:56px;height:56px;border-radius:50%;object-fit:cover;border:2px solid var(--line)" id="emp-avatar">';
  h+='<label title="上传头像" style="position:absolute;right:-2px;bottom:-2px;width:22px;height:22px;border-radius:50%;background:var(--brand);color:var(--white);font-size:13px;display:flex;align-items:center;justify-content:center;cursor:pointer;border:2px solid var(--white)">📷<input type="file" accept="image/*" style="display:none" onchange="upAvatar(this,'+x.user_id+')"></label>';
  h+='</div>';
  h+='<div style="flex:1"><h3 style="margin:0">'+esc(x.name)+' <span style="font-size:11px;color:var(--sub)">'+esc(x.emp_no||'')+'</span></h3>'+
     '<div style="font-size:11px;color:var(--warm-gray);margin-top:2px">'+(x.uname?esc(x.uname):'未关联账号')+(x.status&&x.status!=='active'?' · ['+esc(x.status)+']':'')+'</div></div>';
  h+='<button class="btn btn-g" onclick="openEmp('+x.id+')">✏️ 编辑档案</button>';
  h+='<button class="btn" style="background:#FCEBEB;color:var(--red-2)" onclick="delEmp('+x.id+')">删除</button></div>';
  h+='<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px;font-size:12px">';
  h+='<div><span style="color:var(--sub)">登录账号</span><br><b>'+(x.uname?esc(x.uname):'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">手机</span><br><b>'+esc(x.phone||'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">邮箱</span><br><b>'+esc(x.email||'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">身份证</span><br><b>'+esc(x.id_card?x.id_card.slice(0,4)+'********'+x.id_card.slice(-4):'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">微信号</span><br><b>'+esc(x.wechat||'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">入职</span><br><b>'+esc(x.hire_date||'—')+'</b></div>';
  h+='<div><span style="color:var(--sub)">状态</span><br><b>'+esc(x.status||'—')+'</b></div></div></div>';
  // 企微二维码（未来微信/企微扫码登录）
  h+='<div class="card" style="display:flex;align-items:center;gap:14px"><div id="wework-qr" style="width:92px;height:92px;background:#F8F8F6;border:1px solid var(--line);border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:10px;color:var(--warm-gray);text-align:center">企微<br>二维码</div>'+
    '<div style="flex:1"><h3 style="font-size:13px;margin-bottom:4px">📱 企业微信接入</h3>'+
    '<div style="font-size:11.5px;color:var(--sub);line-height:1.7">员工扫码加入企业微信<br>未来支持微信扫码 / 企业微信扫码验证登录<br><span style="color:#B08628">配置：系统配置 → 企微（corpId/agentId/secret）</span></div></div>'+
    '<button class="btn btn-g" style="font-size:11.5px" onclick="toast(\'企微接入需配置：企业微信管理后台 → 获取 CorpID/AgentId/Secret，填入系统配置 AI 引擎配置组。\n\n本二维码为占位，配置后自动生成加入企业二维码。\')">配置说明</button></div>';
  // 组织挂名
  h+='<div class="appf-card"><div style="display:flex;align-items:center;margin-bottom:10px"><h3 style="margin:0">🏛️ 组织挂名（'+x.user_id+'）</h3><span style="flex:1"></span>';
  h+='<button class="btn btn-p" onclick="openPost('+x.user_id+')">＋ 挂名组织</button></div>';
  var myPosts=E.posts.filter(p=>p.user_id===x.user_id);
  if(!myPosts.length){h+='<div class="empty">暂无挂名 — 点「＋ 挂名组织」在多个组织任职</div>';}
  else{
    h+=myPosts.map(function(p){
      return '<div class="post"><span class="pn">'+esc(p.org_name||'?')+'</span>'+
        '<span class="tag tag-d">'+esc(p.domain||'')+'</span>'+
        '<span class="tag tag-l">'+esc(p.role_name||p.role_code||'')+'</span>'+
        (p.action?'<span class="tag" style="background:#FAEEDA;color:var(--amber)">⚡ '+esc(p.action)+'</span>':'')+
        (p.is_primary?'<span class="tag" style="background:#E6F1FB;color:var(--brand2)">默认</span>':'')+
        '<span style="flex:1"></span><button class="act" onclick="delPost('+p.id+')">解挂</button></div>';
    }).join('');
  }
  h+='</div>';
  // 域角色矩阵（从挂名派生）
  var byDom={};
  myPosts.forEach(function(p){ if(p.domain){ (byDom[p.domain]=byDom[p.domain]||[]).push(p); } });
  if(Object.keys(byDom).length){
    h+='<div class="appf-card"><h3>🧬 权限矩阵（业务域 × 层级 × 动作）</h3><div class="dom-grid">';
    Object.keys(byDom).forEach(function(dm){
      h+='<div class="dom-card"><h4>'+esc(dm)+'</h4>';
      byDom[dm].forEach(function(p){h+='<div class="lv">▸ '+esc(p.role_name)+' <span style="color:#B08628">'+esc(p.action||'')+'</span></div>';});
      h+='</div>';
    });
    h+='</div></div>';
  }
  box.innerHTML=h;
}
function openEmp(id){
  var x=null;E.emps.forEach(function(e){if(e.id===id)x=e;});
  document.getElementById('em-title').textContent=x?'✏️ 编辑员工：'+x.name:'＋ 新建员工';
  document.getElementById('e_no').value=x?(x.emp_no||''):'';
  document.getElementById('e_name').value=x?(x.name||''):'';
  document.getElementById('e_phone').value=x?(x.phone||''):'';
  document.getElementById('e_email').value=x?(x.email||''):'';
  document.getElementById('e_idcard').value=x?(x.id_card||''):'';
  document.getElementById('e_wechat').value=x?(x.wechat||''):'';
  document.getElementById('e_hire').value=x?(x.hire_date||''):'';
  document.getElementById('e_remark').value=x?(x.remark||''):'';
  document.getElementById('e_status').value=x?(x.status||'active'):'active';
  document.getElementById('e_gender').value=x?(x.gender||''):'';
  var us=document.getElementById('e_user');us.innerHTML='<option value="0">（不关联）</option>';
  E.users.forEach(function(u){us.innerHTML+='<option value="'+u.id+'"'+(x&&x.user_id===u.id?' selected':'')+'>'+esc(u.display||u.username)+'</option>';});
  // 组织挂名行：编辑回填现有挂名；新建空
  var pb=document.getElementById('emp-posts');
  pb.innerHTML='';
  document.getElementById('emp-posts-empty').style.display='';
  if(x&&x.user_id){
    var my=E.posts.filter(function(p){return p.user_id===x.user_id;});
    if(my.length){document.getElementById('emp-posts-empty').style.display='none';}
    my.forEach(function(p){addEmpPostRow({org_id:p.org_id,domain:p.domain,level_code:p.role_code,is_primary:p.is_primary});});
  }
  E.cur=id;
  document.getElementById('emp-modal').style.display='flex';
}
function saveEmp(){
  var d={action:'save_emp',id:E.cur,name:document.getElementById('e_name').value.trim(),emp_no:document.getElementById('e_no').value.trim(),
    user_id:parseInt(document.getElementById('e_user').value||0),gender:document.getElementById('e_gender').value,
    phone:document.getElementById('e_phone').value.trim(),email:document.getElementById('e_email').value.trim(),
    id_card:document.getElementById('e_idcard').value.trim(),wechat:document.getElementById('e_wechat').value.trim(),
    hire_date:document.getElementById('e_hire').value,status:document.getElementById('e_status').value,remark:document.getElementById('e_remark').value.trim(),
    posts:collectEmpPosts()};
  if(!d.name){toast('姓名必填');return;}
  fetch('/api/emps',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(r=>r.json()).then(j=>{
    if(j.ok){document.getElementById('emp-modal').style.display='none';E.cur=j.id;load();}else toast(j.error||'保存失败');
  });
}
function delEmp(id){
  if(!confirm('删除该员工档案？'))return;
  fetch('/api/emps',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'del_emp',id:id})}).then(r=>r.json()).then(j=>{
    if(j.ok){E.cur=0;load();}
  });
}
/* 挂名行（创建员工时一步到位） */
function empOrgOptions(){
  var h='<option value="">— 选择部门/组织 —</option>';
  function flat(list,pid,deep){
    list.filter(o=>o.parent_id===pid).forEach(function(o){
      h+='<option value="'+o.id+'">'+'　'.repeat(deep)+esc(o.name)+'</option>';
      flat(list,o.id,deep+1);
    });
  }
  flat(E.orgs,0,0);
  return h;
}
function empDomainOptions(sel){
  var h='<option value="">— 业务域 —</option>';
  ['研发','生产','采购','质量','仓储','销售','财务','人力'].forEach(function(d){h+='<option value="'+d+'">'+d+'</option>';});
  return h;
}
function empRoleOptions(dom){
  var h='<option value="">— 层级角色 —</option>';
  E.tpl.filter(function(t){return t.domain===dom;}).forEach(function(t){
    h+='<option value="'+t.level_code+'">'+esc(t.level_name)+'（'+esc(t.action)+'）</option>';
  });
  return h;
}
function addEmpPostRow(pre){
  pre=pre||{};
  var box=document.getElementById('emp-posts');
  document.getElementById('emp-posts-empty').style.display='none';
  var d=document.createElement('div');
  d.style.cssText='display:flex;gap:6px;align-items:center;padding:6px 0;border-top:1px dashed var(--line);flex-wrap:wrap;font-size:12px';
  d.innerHTML='<select class="ep-org" style="flex:1.4;min-width:140px;padding:5px 8px;border:1px solid var(--line);border-radius:8px">'+empOrgOptions()+'</select>'+
    '<select class="ep-domain" style="padding:5px 8px;border:1px solid var(--line);border-radius:8px" onchange="epRoleFill(this)">'+empDomainOptions()+'</select>'+
    '<select class="ep-role" style="padding:5px 8px;border:1px solid var(--line);border-radius:8px">'+empRoleOptions(pre.domain||'')+'</select>'+
    '<label style="font-size:11px;color:var(--sub)"><input type="checkbox" class="ep-primary"'+(pre.is_primary?' checked':'')+'> 默认</label>'+
    '<button onclick="this.parentElement.remove()" style="padding:2px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">✕</button>';
  box.appendChild(d);
  if(pre.org_id){d.querySelector('.ep-org').value=pre.org_id;}
  if(pre.domain){d.querySelector('.ep-domain').value=pre.domain;d.querySelector('.ep-role').innerHTML=empRoleOptions(pre.domain);}
  if(pre.level_code){d.querySelector('.ep-role').value=pre.level_code;}
}
function epRoleFill(sel){
  var dom=sel.value;
  var role=sel.closest('div').querySelector('.ep-role');
  role.innerHTML=empRoleOptions(dom);
}
function collectEmpPosts(){
  var out=[];
  document.querySelectorAll('#emp-posts > div').forEach(function(d){
    var oid=parseInt(d.querySelector('.ep-org').value||0);
    var dom=d.querySelector('.ep-domain').value;
    var lv=d.querySelector('.ep-role').value;
    if(oid&&dom&&lv){out.push({org_id:oid,domain:dom,level_code:lv,is_primary:d.querySelector('.ep-primary').checked?1:0});}
  });
  return out;
}
/* 👤 头像上传 */
function hint(msg){
  var el=document.createElement('div');el.style.cssText='position:fixed;top:16px;right:16px;background:var(--brand);color:var(--white);padding:8px 16px;border-radius:8px;font-size:12px;z-index:300';
  el.textContent=msg;document.body.appendChild(el);setTimeout(function(){el.remove();},2500);
}
function upAvatar(input, uid){
  if(!input.files || !input.files[0]) return;
  var f=input.files[0];
  if(f.size>2*1024*1024){toast('图片需 ≤2MB');return;}
  var rd=new FileReader();
  rd.onload=function(){
    fetch('/api/emps',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_avatar',user_id:uid,avatar:rd.result})})
      .then(r=>r.json()).then(j=>{
        if(j.ok){var im=document.getElementById('emp-avatar');if(im)im.src=j.avatar;hint('头像已更新');}
        else toast(j.error||'上传失败');
      });
  };
  rd.readAsDataURL(f);
}
/* 挂名（编辑态单独弹窗 · 人员/部门走通用选择器） */
window._postUid = 0; window._postOrgId = 0;
function openPost(uid){
  document.getElementById('post-modal').style.display='flex';
  window._postUid = uid;
  window._postOrgId = 0;
  document.getElementById('p-user-name').textContent = pickNameOfUser(uid);
  document.getElementById('p-org-name').textContent = '';
  document.getElementById('p-domain').innerHTML=<?= json_encode($DOMAINS, JSON_UNESCAPED_UNICODE) ?>.map(function(d){return '<option>'+d+'</option>';}).join('');
  renderPostRoles();
}
function pickNameOfUser(uid){
  var u=null;E.users.forEach(function(x){if(x.id===uid)u=x;});
  return u ? (u.display||u.username) : '';
}
function pickPostUser(){
  // 人员选择（单选）——从员工/账号中选
  Picker.open({ type:'person', multi:false, onPick:function(ids,names){
    window._postUid = ids[0] > 0 ? ids[0] : ids[0]; // 未建档账号 id 为负，映射回 user_id
    document.getElementById('p-user-name').textContent = names[0] || '';
  }});
}
function pickPostOrg(){
  Picker.open({ type:'dept', multi:false, onPick:function(ids,names){
    window._postOrgId = ids[0] || 0;
    document.getElementById('p-org-name').textContent = names[0] || '';
  }});
}
function renderPostRoles(){
  var dm=document.getElementById('p-domain').value;
  var sel=document.getElementById('p-role');
  sel.innerHTML='<option value="">— 选择角色 —</option>';
  E.tpl.filter(function(t){return t.domain===dm;}).forEach(function(t){
    sel.innerHTML+='<option value="'+t.id+'">'+esc(t.level_name)+'（'+esc(t.action)+'）</option>';
  });
}
function savePost(){
  var oid=window._postOrgId;
  var dm=document.getElementById('p-domain').value;
  var tplId=parseInt(document.getElementById('p-role').value||0);
  var isP=document.getElementById('p-primary').value;
  var uid=window._postUid;
  if(!uid||!oid||!tplId){toast('人员/组织/角色必填');return;}
  var t=null;E.tpl.forEach(function(x){if(x.id===tplId)t=x;});
  if(!t){toast('角色模板无效');return;}
  fetch('/api/emps',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    action:'add_post',user_id:uid,org_id:oid,domain:dm,level_code:t.level_code,is_primary:isP
  })}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){document.getElementById('post-modal').style.display='none';load();}else toast(j.error||'挂名失败');
  });
}
function delPost(id){
  if(!confirm('解除该挂名？'))return;
  fetch('/api/emps',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'del_post',id:id})}).then(r=>r.json()).then(j=>{ if(j.ok)load(); });
}
/* 页签2：组织挂名总览 */
function renderPostPanel(){
  var box=document.getElementById('post-panel');if(!box)return;
  var x=null;E.emps.forEach(function(e){if(e.id===E.cur)x=e;});
  if(!x){box.innerHTML='<div class="appf-card"><div class="empty">← 选择左侧员工查看其组织挂名</div></div>';return;}
  var my=E.posts.filter(function(p){return p.user_id===x.user_id;});
  var h='<div class="appf-card"><div style="display:flex;align-items:center;margin-bottom:10px"><h3 style="margin:0">🏛️ 组织挂名：'+esc(x.name)+'（'+my.length+'）</h3><span style="flex:1"></span>';
  h+='<button class="btn btn-p" onclick="openPost('+x.user_id+')">＋ 挂名组织</button></div>';
  if(!my.length){h+='<div class="empty">暂无挂名 — 点「＋ 挂名组织」在多个组织任职</div>';}
  else{
    h+=my.map(function(p){
      return '<div class="post"><span class="pn">'+esc(p.org_name||'?')+'</span>'+
        '<span class="tag tag-d">'+esc(p.domain||'')+'</span>'+
        '<span class="tag tag-l">'+esc(p.role_name||p.role_code||'')+'</span>'+
        (p.action?'<span class="tag" style="background:#FAEEDA;color:var(--amber)">⚡ '+esc(p.action)+'</span>':'')+
        (p.is_primary?'<span class="tag" style="background:#E6F1FB;color:var(--brand2)">默认</span>':'')+
        '<span style="flex:1"></span><button class="act" onclick="delPost('+p.id+')">解挂</button></div>';
    }).join('');
  }
  h+='</div>';
  // 全员挂名分布
  var byOrg={};
  E.posts.forEach(function(p){ (byOrg[p.org_name]=byOrg[p.org_name]||[]).push(p); });
  h+='<div class="appf-card"><h3>🗂️ 全员挂名分布（'+E.posts.length+'）</h3><div class="dom-grid">';
  Object.keys(byOrg).forEach(function(org){
    h+='<div class="dom-card"><h4>'+esc(org)+'</h4>';
    byOrg[org].forEach(function(p){
      var em=E.emps.find(function(e){return e.user_id===p.user_id;});
      h+='<div class="lv">▸ '+(em?esc(em.name):'#')+' <span style="color:#B08628">'+esc(p.role_name||'')+(p.action?'/'+esc(p.action):'')+'</span></div>';
    });
    h+='</div>';
  });
  h+='</div></div>';
  box.innerHTML=h;
}
/* 域模板展示 */
function renderTpl(){
  var box=document.getElementById('tpl-grid');if(!box)return;
  var byDom={};
  E.tpl.forEach(function(t){ (byDom[t.domain]=byDom[t.domain]||[]).push(t); });
  box.innerHTML=Object.keys(byDom).map(function(dm){
    return '<div class="dom-card"><h4>'+esc(dm)+'</h4>'+
      byDom[dm].map(function(t){return '<div class="lv">▸ '+esc(t.level_name)+' <span style="color:#B08628">'+esc(t.action)+'</span></div>';}).join('')+'</div>';
  }).join('');
}
load();
</script></body></html>
