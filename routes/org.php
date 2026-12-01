<?php

/* 🔒 密码最小长度（2026-09-22 掘其用）：前端提示硬编码"至少4位" ⇒ 改为读 sys_config（与 users.php 同源）。
   ⚠️ 本路由在 index.php 中【先于 desktop.php 加载】⇒ 不可依赖 deskPwMinLen()，此处自带定义（function_exists 守卫防重复/防 Fatal）。 */
if (!function_exists('deskPwMinLen')) {
    function deskPwMinLen(): int
    {
        $d = 6;
        try {
            require_once __DIR__ . '/../core/Config.php';
            if (!class_exists('Config')) { return $d; }
            $v = (int) (Config::get('password_min_length', $d) ?? $d);
            return $v > 0 ? $v : $d;
        } catch (Throwable $e) { return $d; }
    }
}
/* ---------------- 组织权限体系（2026-08-07 老路定案） ---------------- */

/** 组织中心：需登录 + admin */
function orgGuard(): array
{
    $me = currentUser();
    if (!$me) {
        redirect('/login');
    }
    if ((($me['role'] ?? '') === 'admin')) { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('组织架构', '管理员通过专属页闸'); }
    if (($me['role'] ?? '') !== 'admin') {
        http_response_code(403);
        echo '仅管理员可管理组织';
        exit;
    }
    return $me;
}

/** 组织树全量（含角色/任职计数），供页面与引擎消费 */
function orgTreeData(): array
{
    $pdo = Database::pdo();
    $orgs = $pdo->query('SELECT * FROM orgs ORDER BY sort ASC, id ASC')->fetchAll();
    $roles = $pdo->query('SELECT * FROM org_roles ORDER BY sort ASC, id ASC')->fetchAll();
    $posts = $pdo->query('SELECT user_orgs.*, portal_users.username, portal_users.display
                          FROM user_orgs JOIN portal_users ON portal_users.id = user_orgs.user_id
                          ORDER BY user_orgs.id ASC')->fetchAll();
    $users = $pdo->query('SELECT id, username, display, role FROM portal_users ORDER BY id ASC')->fetchAll();
    // 组织树（parent_id 组装）
    $byId = [];
    foreach ($orgs as $o) {
        $byId[$o['id']] = $o + ['children' => [], 'roles' => [], 'posts' => []];
    }
    $tree = [];
    foreach ($byId as $id => &$o) {
        if ((int) $o['parent_id'] > 0 && isset($byId[$o['parent_id']])) {
            $byId[$o['parent_id']]['children'][] = &$o;
        } else {
            $tree[] = &$o;
        }
    }
    unset($o);
    foreach ($roles as $r) {
        if (isset($byId[$r['org_id']])) {
            $byId[$r['org_id']]['roles'][] = $r;
        }
    }
    foreach ($posts as $p) {
        if (isset($byId[$p['org_id']])) {
            $byId[$p['org_id']]['posts'][] = $p;
        }
    }
    return ['tree' => $tree, 'users' => $users];
}

/* ---------------- 用户管理页（admin）· 2026-09-22 掘其用 重构（P0+P1） ----------------
   ✨ 本次重构：① 清除页内 18 个重复 DOM id（原 agent-modal 整块复制两遍 + 混入的模型池弹窗）
                ② 列扩容：全部角色 / 组织岗位 / 状态 / 双因素 / 最后登录
                ③ 任职管理（写 user_orgs —— 直接喂 FlowEngine::resolveAssignees 的审批人解析）
                ④ 状态管理（status / leave_until）· ⑤ 角色白名单改读库（API 侧）
   复用既有设施：sys_roles / user_roles / user_orgs / orgs —— **零 DDL**（不动表结构）。 */
if ($method === 'GET' && $path === '/users') {
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    if (!isAdmin($me)) { http_response_code(403); exit('仅管理员'); }
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>用户管理 · <?= e((string) Config::get('brand_name', '策元工作台')) ?></title>
    <link rel="stylesheet" href="/assets/org-page.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/org-page.css') ?>"><script src="/assets/icons.js"></script>
</head><body>
    <h1>👥 用户管理</h1>
    <div class="sub">工作台账号 · 角色分配 · 组织任职 · 状态管理 · 密码重置（智味/策元账号由各自引擎管理）</div>
    <div class="bar">
      <input id="u" placeholder="用户名 (2-24 字母数字_)">
      <input id="d" placeholder="显示名">
      <input id="p" placeholder="初始密码" type="password">
      <select id="r" title="主角色（可稍后再加多个角色）"></select>
      <button class="b-pri" onclick="createUser()">＋ 新增用户</button>
      <span style="font-size:12px;color:var(--sub)">角色可选 15 种（读 sys_roles 库）；创建后可再加多角色</span>
    </div>
    <div class="bar" style="gap:10px">
      <input id="kw" placeholder="🔍 搜索用户名/显示名" oninput="render()" style="width:200px">
      <select id="fRole" onchange="render()" title="按角色筛选"><option value="">全部角色</option></select>
      <select id="fStat" onchange="render()" title="按状态筛选">
        <option value="">全部状态</option><option value="active">✅ 在职</option>
        <option value="disabled">⛔ 停用</option><option value="leave">🏖 离职</option>
      </select>
      <select id="fOrg" onchange="render()" title="按组织筛选"><option value="">全部组织</option></select>
      <span id="cnt" style="font-size:12px;color:var(--sub)"></span>
    </div>
    <table><thead><tr>
      <th>用户名</th><th>显示名</th><th>工号</th><th>手机号</th><th>全部角色</th><th>组织 / 岗位</th><th>状态</th><th>双因素</th><th>操作</th>
    </tr></thead><tbody id="tb"></tbody></table>
    <script>
    var ROLE_ALL = [], ORG_ALL = [], USERS = [], ORG_ROLE_ALL = [];
    function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
    function post(data){return fetch('/api/users',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)}).then(function(r){return r.json();});}
    function hint(msg){toast(msg);}
    function statTag(s){
      if(s==='disabled'){return '<span class="tag" style="background:#fee2e2;color:#b91c1c">⛔ 停用</span>';}
      if(s==='leave'){return '<span class="tag" style="background:#fef3c7;color:#92400e">🏖 离职</span>';}
      return '<span class="tag" style="background:#dcfce7;color:#15803d">✅ 在职</span>';
    }
    function load(){
      fetch('/api/users?all=1').then(function(r){return r.json();}).then(function(j){
        ROLE_ALL = j.roles || [];
        ORG_ALL  = j.orgs || [];
        ORG_ROLE_ALL = j.org_roles || [];
        USERS    = j.users || [];
        var rSel=document.getElementById('r');
        rSel.innerHTML = ROLE_ALL.map(function(r){return '<option value="'+esc(r.code)+'">'+esc(r.name)+'（'+esc(r.code)+'）</option>';}).join('');
        var fR=document.getElementById('fRole');
        fR.innerHTML = '<option value="">全部角色</option>'+ROLE_ALL.map(function(r){return '<option value="'+esc(r.code)+'">'+esc(r.name)+'</option>';}).join('');
        var fO=document.getElementById('fOrg');
        fO.innerHTML = '<option value="">全部组织</option>'+ORG_ALL.map(function(o){return '<option value="'+o.id+'">'+esc(o.name)+'</option>';}).join('');
        render();
      });
    }
    function render(){
      var kw=(document.getElementById('kw').value||'').trim().toLowerCase();
      var fr=document.getElementById('fRole').value;
      var fs=document.getElementById('fStat').value;
      var fo=document.getElementById('fOrg').value;
      var list=USERS.filter(function(u){
        if(kw && (u.username.toLowerCase().indexOf(kw)<0 && String(u.display_name||'').toLowerCase().indexOf(kw)<0)){return false;}
        if(fr && !(u.roles||[]).some(function(r){return r.code===fr;})){return false;}
        if(fs && (u.status||'active')!==fs){return false;}
        if(fo && !(u.posts||[]).some(function(p){return String(p.org_id)===fo;})){return false;}
        return true;
      });
      document.getElementById('cnt').textContent='共 '+list.length+' / '+USERS.length+' 人';
      document.getElementById('tb').innerHTML=list.map(function(u){
        var roleChips=(u.roles||[]).map(function(r){
          var primary=(r.code===u.role);
          return '<span class="tag" style="'+(primary?'background:#E1F5EE;color:#0f766e;font-weight:600':'')+'" title="'+esc(r.description||'')+'">'+(primary?'⭐':'')+esc(r.name||r.code)+'</span>';
        }).join(' ');
        if(!roleChips){roleChips='<span style="color:var(--sub);font-size:11px">（未分配）</span>';}
        var posts=(u.posts||[]).map(function(p){
          return '<span class="tag">'+esc(p.org_name||'?')+(p.role_name?' · '+esc(p.role_name):'')+(p.is_primary?' ⭐':'')+'</span>';
        }).join(' ');
        if(!posts){posts='<span style="color:var(--sub);font-size:11px">（未任职）</span>';}
        var totp=u.totp_enabled?'<span class="tag" style="background:#dcfce7;color:#15803d">🔐 已开</span>':'<span style="color:var(--sub);font-size:11px">—</span>';
        /* 📇 工号（ERP 集成稳定键）/ 手机号（企微扫码验证凭据）—— 取自 employees 档案 */
        var empNoCell = u.emp_no
          ? '<code style="font-size:11.5px;color:var(--brand)">'+esc(u.emp_no)+'</code>'
          : '<span style="color:var(--red-2);font-size:11px" title="工号是 ERP 等系统集成的稳定键，建议补齐">待补</span>';
        var phoneCell = u.phone
          ? '<span style="font-size:12px">'+esc(u.phone)+'</span>'
          : '<span style="color:var(--red-2);font-size:11px" title="手机号用于企业微信扫码验证，建议补齐">待补</span>';
        return '<tr><td><b>'+esc(u.username)+'</b></td><td>'+esc(u.display_name)+'</td>'+
          '<td>'+empNoCell+'</td><td>'+phoneCell+'</td>'+
          '<td>'+roleChips+'</td><td>'+posts+'</td>'+
          '<td>'+statTag(u.status||'active')+'</td><td>'+totp+'</td>'+
          '<td><button class="b-ghost" onclick="openEditModal('+u.id+')">✏️ 编辑</button> '+
          '<button class="b-ghost" onclick="openRoleModal('+u.id+')">🎭 角色</button> '+
          '<button class="b-ghost" onclick="openPostModal('+u.id+')">🏢 任职</button> '+
          '<button class="b-ghost" onclick="openStatModal('+u.id+')">⚙️ 状态</button> '+
          '<button class="b-ghost" onclick="resetPw('+u.id+')">🔑 密码</button> '+
          '<button class="del" onclick="delUser('+u.id+',\''+esc(u.username)+'\')">删除</button></td></tr>';
      }).join('');
    }
    function userById(id){for(var i=0;i<USERS.length;i++){if(USERS[i].id===id){return USERS[i];}}return null;}
    /* ✏️ 编辑用户：显示名 / 主角色 / **工号** / **手机号**
       ── 工号 = ERP 等系统集成的稳定键；手机号 = 企业微信扫码验证的身份凭据（老路 2026-09-22 路线 A）。 */
    function openEditModal(id){
      var u=userById(id); if(!u){return;}
      var opts=ROLE_ALL.map(function(r){
        return '<option value="'+esc(r.code)+'"'+(r.code===u.role?' selected':'')+'>'+esc(r.name)+'（'+esc(r.code)+'）</option>';
      }).join('');
      var mk='<div id="emodal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:460px;max-height:88vh;overflow:auto">';
      mk+='<h3 style="font-size:15px;margin-bottom:12px">✏️ 编辑用户：'+esc(u.username)+'</h3>';
      mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">用户名是登录标识，不可更改</div>';
      mk+='<div style="display:flex;flex-direction:column;gap:10px">';
      mk+='<label style="font-size:12px">显示名<input id="e-display" value="'+esc(u.display_name)+'" style="width:100%;margin-top:4px"></label>';
      mk+='<label style="font-size:12px">主角色<select id="e-role" style="width:100%;margin-top:4px">'+opts+'</select></label>';
      mk+='<hr style="border:none;border-top:1px solid var(--line);margin:4px 0">';
      mk+='<label style="font-size:12px">📇 工号 <span style="color:var(--sub);font-weight:400">（与 ERP 等系统集成的稳定键）</span>'+
          '<input id="e-empno" value="'+esc(u.emp_no||'')+'" placeholder="留空自动生成（年度+4位流水）" style="width:100%;margin-top:4px;font-family:monospace"></label>';
      mk+='<label style="font-size:12px">📱 手机号 <span style="color:var(--sub);font-weight:400">（用于企业微信扫码验证）</span>'+
          '<input id="e-phone" value="'+esc(u.phone||'')+'" placeholder="11 位手机号" style="width:100%;margin-top:4px"></label>';
      mk+='<div style="font-size:11px;color:var(--sub);margin-top:-4px">'+(u.has_emp?'已有员工档案':'尚无员工档案 —— 保存后将自动补建')+'</div>';
      mk+='</div>';
      mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'+
        '<button class="b-ghost" onclick="document.getElementById(\'emodal\').remove()">取消</button>'+
        '<button class="b-pri" onclick="saveEdit('+id+')">💾 保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveEdit(id){
      var d=document.getElementById('e-display').value.trim();
      var r=document.getElementById('e-role').value;
      var empNo=document.getElementById('e-empno').value.trim();
      var phone=document.getElementById('e-phone').value.trim();
      var u=userById(id);
      if(!d){toast('显示名不能为空');return;}
      if(phone && !/^1[3-9]\d{9}$/.test(phone)){toast('手机号格式不正确（应为 11 位，1 开头）');return;}
      /* ① 先更显示名/主角色；② 再存工号/手机号（写 employees 档案） */
      post({action:'update',id:id,username:u?u.username:'',display:d,role:r}).then(function(j){
        if(!j.ok){document.getElementById('emodal').remove();toast(j.error.message);return;}
        post({action:'save_emp',id:id,emp_no:empNo,phone:phone}).then(function(j2){
          document.getElementById('emodal').remove();
          if(j2.ok){hint(j2.message);load();}else{toast(j2.error.message);}
        });
      });
    }
    function createUser(){
      var u=document.getElementById('u').value.trim(),d=document.getElementById('d').value.trim();
      var p=document.getElementById('p').value,r=document.getElementById('r').value||'user';
      if(!u||!p){toast('用户名与初始密码必填');return;}
      post({action:'create',username:u,display:d,role:r,password:p}).then(function(j){
        if(j.ok){hint(j.message);document.getElementById('u').value='';document.getElementById('d').value='';document.getElementById('p').value='';load();}
        else{toast(j.error.message);}
      });
    }

    function createUser(){
      var u=document.getElementById('u').value.trim(),d=document.getElementById('d').value.trim();
      var p=document.getElementById('p').value,r=document.getElementById('r').value||'user';
      if(!u||!p){toast('用户名与初始密码必填');return;}
      post({action:'create',username:u,display:d,role:r,password:p}).then(function(j){
        if(j.ok){hint(j.message);document.getElementById('u').value='';document.getElementById('d').value='';document.getElementById('p').value='';load();}
        else{toast(j.error.message);}
      });
    }
    /* 🎭 多角色分配 */
    function openRoleModal(id){
      var u=userById(id); if(!u){return;}
      var cur=(u.roles||[]).map(function(r){return r.code;});
      var mk='<div id="rmodal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:480px;max-height:84vh;overflow:auto">';
      mk+='<h3 style="font-size:15px;margin-bottom:4px">🎭 角色分配：'+esc(u.username)+'</h3>';
      mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">一个用户可拥有多个角色（任一命中即可访问对应磁贴）</div>';
      mk+='<div id="rm-list" style="display:flex;flex-direction:column;gap:8px">';
      ROLE_ALL.forEach(function(r){
        var on=cur.indexOf(r.code)>=0;
        mk+='<label style="display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid '+(on?'var(--brand)':'var(--line)')+';border-radius:10px;cursor:pointer;background:'+(on?'#E1F5EE':'var(--white)')+'">'+
          '<input type="checkbox" data-code="'+esc(r.code)+'" '+(on?'checked':'')+' style="accent-color:var(--brand)">'+
          '<span style="flex:1"><b style="font-size:13px">'+esc(r.name)+'</b><br><span style="font-size:11px;color:var(--sub)">'+esc(r.description||'')+'</span></span>'+
          '<code style="font-size:10px;color:var(--sub)">'+esc(r.code)+'</code></label>';
      });
      mk+='</div><div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'+
        '<button class="b-ghost" onclick="document.getElementById(\'rmodal\').remove()">取消</button>'+
        '<button class="b-pri" onclick="saveRoles('+id+')">💾 保存角色</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveRoles(id){
      var codes=[];document.querySelectorAll('#rm-list input:checked').forEach(function(i){codes.push(i.dataset.code);});
      post({action:'set_roles',id:id,roles:JSON.stringify(codes)}).then(function(j){
        document.getElementById('rmodal').remove();
        if(j.ok){hint(j.message);load();}else{toast(j.error.message);}
      });
    }
    /* 🏢 任职管理（组织 + 岗位 + 主职）—— 直接喂流程审批人解析 */
    function openPostModal(id){
      var u=userById(id); if(!u){return;}
      var mk='<div id="pmodal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:560px;max-height:86vh;overflow:auto">';
      mk+='<h3 style="font-size:15px;margin-bottom:4px">🏢 组织任职：'+esc(u.username)+'</h3>';
      mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">⚠️ 任职决定<b>流程审批人能否解析到本人</b>（FlowEngine 按组织/域角色找人）；⭐ = 主职</div>';
      mk+='<table style="width:100%;font-size:12px"><thead><tr><th>组织</th><th>岗位</th><th>主职</th><th></th></tr></thead><tbody id="pm-body">';
      (u.posts||[]).forEach(function(p){
        mk+='<tr><td>'+esc(p.org_name||'?')+'</td><td>'+esc(p.role_name||'-')+'</td><td>'+(p.is_primary?'⭐':'')+'</td>'+
          '<td><button class="del" onclick="delPost('+p.id+','+id+')">移除</button></td></tr>';
      });
      mk+='</tbody></table>';
      mk+='<div style="border-top:1px solid var(--line);margin-top:12px;padding-top:12px">';
      mk+='<div style="font-size:12px;margin-bottom:8px"><b>＋ 添加任职</b></div>';
      mk+='<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
      mk+='<select id="p-org" style="flex:1"><option value="">选择组织</option>'+ORG_ALL.map(function(o){return '<option value="'+o.id+'">'+esc(o.name)+'</option>';}).join('')+'</select>';
      mk+='<select id="p-role" style="flex:1"><option value="">选择岗位</option></select>';
      mk+='<label style="font-size:12px"><input type="checkbox" id="p-prim"> 设为主职</label>';
      mk+='<button class="b-pri" onclick="addPost('+id+')">添加</button></div>';
      mk+='</div>';
      mk+='<div style="display:flex;justify-content:flex-end;margin-top:14px"><button class="b-ghost" onclick="document.getElementById(\'pmodal\').remove()">关闭</button></div>';
      mk+='</div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      document.getElementById('p-org').addEventListener('change',function(){
        var oid=this.value;
        var rs=ORG_ROLE_ALL.filter(function(x){return String(x.org_id)===oid;});
        document.getElementById('p-role').innerHTML='<option value="">选择岗位</option>'+rs.map(function(x){return '<option value="'+x.id+'">'+esc(x.role_name||x.role_code)+(x.domain?'（'+esc(x.domain)+'）':'')+'</option>';}).join('');
      });
    }
    function addPost(uid){
      var oid=document.getElementById('p-org').value;
      var rid=document.getElementById('p-role').value;
      var prim=document.getElementById('p-prim').checked?1:0;
      if(!oid){toast('请选择组织');return;}
      post({action:'add_post',id:uid,org_id:oid,role_id:rid,is_primary:prim}).then(function(j){
        document.getElementById('pmodal').remove();
        if(j.ok){hint(j.message);load();}else{toast(j.error.message);}
      });
    }
    function delPost(pid,uid){
      if(!confirm('移除该任职？')){return;}
      post({action:'del_post',id:pid}).then(function(j){
        document.getElementById('pmodal').remove();
        if(j.ok){hint(j.message);load();}else{toast(j.error.message);}
      });
    }
    /* ⚙️ 状态管理（在职/停用/离职） */
    function openStatModal(id){
      var u=userById(id); if(!u){return;}
      var cur=u.status||'active';
      var mk='<div id="smodal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:420px">';
      mk+='<h3 style="font-size:15px;margin-bottom:12px">⚙️ 账号状态：'+esc(u.username)+'</h3>';
      mk+='<div style="display:flex;flex-direction:column;gap:8px">';
      [['active','✅ 在职（可正常登录）'],['disabled','⛔ 停用（禁止登录）'],['leave','🏖 离职（保留档案·禁止登录）']].forEach(function(o){
        mk+='<label style="display:flex;align-items:center;gap:8px;padding:10px;border:1px solid '+(cur===o[0]?'var(--brand)':'var(--line)')+';border-radius:10px;cursor:pointer"><input type="radio" name="st" value="'+o[0]+'" '+(cur===o[0]?'checked':'')+'> '+o[1]+'</label>';
      });
      mk+='</div>';
      mk+='<div style="margin-top:12px"><label style="font-size:12px">离职/停用日期（可空）</label><input id="s-leave" type="date" value="'+esc(u.leave_until||'')+'" style="width:100%;margin-top:4px"></div>';
      mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'+
        '<button class="b-ghost" onclick="document.getElementById(\'smodal\').remove()">取消</button>'+
        '<button class="b-pri" onclick="saveStat('+id+')">💾 保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveStat(id){
      var st='active';document.querySelectorAll('input[name=st]').forEach(function(i){if(i.checked){st=i.value;}});
      var lv=document.getElementById('s-leave').value;
      post({action:'set_status',id:id,status:st,leave_until:lv}).then(function(j){
        document.getElementById('smodal').remove();
        if(j.ok){hint(j.message);load();}else{toast(j.error.message);}
      });
    }
    function resetPw(id){var p=prompt('新密码 (至少<?php echo deskPwMinLen(); ?>位)','');if(p)post({action:'reset',id:id,password:p}).then(function(j){if(j.ok){hint(j.message);}else{toast(j.error.message);}});}
    function delUser(id,name){if(confirm('删除用户 '+name+'？此操作不可恢复'))post({action:'delete',id:id}).then(function(j){if(j.ok){hint(j.message);load();}else{toast(j.error.message);}});}
    load();
    </script></body></html>
    <?php
    exit;
}

if ($path === '/org' && $method === 'GET') {
    orgGuard();
    header('X-Frame-Options: SAMEORIGIN');
    echo '<!DOCTYPE html><html lang="zh"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>组织权限中心 · 鲜锋工作台</title>
<script src="/assets/icons.js"></script>
<script src="/assets/icon-picker.js?v=20260812"></script>
<link rel="stylesheet" href="/assets/org.css">
</head><body>
<div class="oc-head"><div class="oc-title">🏛️ 组织权限中心</div><div class="oc-sub">集团性组织 · 按公司隔离数据 <span style="color:var(--sub)">（边界已建 · 过滤待接）</span> · 多组织任职 · 四级流程角色</div></div>
<div class="oc-body">
  <div class="oc-left" id="oc-tree"><div class="oc-loading">加载组织树…</div></div>
  <div class="oc-right" id="oc-panel"><div class="oc-tip">← 选择左侧组织节点，管理其下属角色与人员任职<br><br>
  组织类型：集团 group / 公司 company（<b>数据隔离边界</b> — 该节点的 company_id 已自动维护，查询层按公司过滤<b>待接入</b>）/ 部门 department / 团队 team / 工作地点 site<br>
  四级流程角色：职员(经办) → 主管(复核) → 经理(审核) → 总监(核定)<br>
  通用职能角色：考勤 / 出纳 / 法律 / 采购…（挂组织/地点下）</div></div>
</div>
<div class="oc-actions">
  <button class="btn" id="oc-add-root">+ 集团 / 公司</button>
  <button class="btn" id="oc-add-child">+ 下级组织</button>
  <button class="btn" id="oc-add-site">+ 工作地点</button>
  <button class="btn" id="oc-domain-tpl" title="把八大业务域的标准四级角色一键铺到当前选中的组织">🧩 按域铺角色</button>
  <span class="oc-hint" id="oc-hint"></span>
</div>
<script src="/assets/org-v2.js?v=20260924b"></script>
<script src="/assets/org-tpl.js?v=20260924b" defer></script>
<div id="dtpl-mask" class="modal-mask" style="display:none">
  <div class="modal" style="width:520px">
    <h3>🧩 按业务域铺设角色</h3>
    <div style="font-size:12px;color:var(--sub);margin-bottom:12px">把业务域的标准四级角色（职员→主管→经理→总监）一键铺到 <b id="dtpl-org">（未选择组织）</b>。幂等：已存在的自动跳过。</div>
    <div id="dtpl-list" style="display:flex;flex-direction:column;gap:8px"></div>
    <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button class="btn cancel" onclick="__orgCloseTpl()">关闭</button></div>
  </div>
</div>
<div style="border-top:1px solid var(--line);padding-top:14px;margin-top:14px">
  <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px"><h3 style="font-size:14px">🔑 APP 权限矩阵</h3><span style="color:var(--sub);font-size:11px">* = 所有角色 · admin = 仅管理员 · 逗号分隔指定角色</span></div>
  <div id="perm-matrix" style="font-size:12px"></div>
  <div style="margin-top:14px;padding:10px 12px;background:#f6f5f1;border:1px solid var(--line);border-radius:10px;font-size:12px;line-height:1.9">
    <b>📋 权限层落地现状</b>
    <table style="width:100%;border-collapse:collapse;margin-top:6px;font-size:11.5px">
      <tr style="color:var(--sub)"><td style="padding:3px 6px">层级</td><td style="padding:3px 6px">状态</td><td style="padding:3px 6px">说明</td></tr>
      <tr><td style="padding:3px 6px">菜单权限</td><td style="padding:3px 6px;color:#15803d">✅ 已生效</td><td style="padding:3px 6px">portal_apps.roles</td></tr>
      <tr><td style="padding:3px 6px">页签权限</td><td style="padding:3px 6px;color:#15803d">✅ 已生效</td><td style="padding:3px 6px">app_tabs + 授权中心</td></tr>
      <tr><td style="padding:3px 6px">行权限（组织）</td><td style="padding:3px 6px;color:#15803d">✅ 已生效</td><td style="padding:3px 6px">user_orgs 任职</td></tr>
      <tr><td style="padding:3px 6px">分类节点权限</td><td style="padding:3px 6px;color:#15803d">✅ 已生效</td><td style="padding:3px 6px">cat_node_perm（部门×角色交叉）</td></tr>
      <tr><td style="padding:3px 6px">操作权限</td><td style="padding:3px 6px;color:#92400e">⚠ 部分接入</td><td style="padding:3px 6px">perm_rules</td></tr>
      <tr><td style="padding:3px 6px">字段权限</td><td style="padding:3px 6px;color:#b91c1c">⏳ 规划中</td><td style="padding:3px 6px">meta_permission 已建表 · 查询层未接入</td></tr>
      <tr><td style="padding:3px 6px">数据隔离（按公司）</td><td style="padding:3px 6px;color:#b91c1c">⏳ 边界已建 · 过滤待接</td><td style="padding:3px 6px">orgs.company_id 已维护+建索引 · 查询层未过滤</td></tr>
    </table>
  </div>
</div>
<script>
fetch("/api/apps").then(function(r){return r.json();}).then(function(j){
  var apps=j.apps||[],esc=function(s){return String(s||"").replace(/[&<>"]/g,function(c){return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c];});};
  document.getElementById("perm-matrix").innerHTML = "<table style=\"width:100%;border-collapse:collapse;background:var(--white);border-radius:8px;overflow:hidden\"><tr style=\"background:#f6f5f1\"><td style=\"padding:5px 10px;font-weight:500\">APP</td><td style=\"padding:5px 10px;font-weight:500\">可见角色</td><td style=\"padding:5px 10px;font-weight:500\">入口</td></tr>"+
    apps.map(function(a){var r=a.roles||"*";return "<tr style=\"border-top:1px solid #e4e2da\"><td style=\"padding:5px 10px\">"+esc(a.name)+"</td><td style=\"padding:5px 10px\">"+esc(r===\"*\"?\"所有人\":r.split(\",\").join(\" / \"))+"</td><td style=\"padding:5px 10px;font-size:11px;color:#6b6a64\">"+esc(a.url)+"</td></tr>";}).join("")+"</table>";
});
</script>
</body></html>';
    exit;
}

/* 组织中心数据（页面） */
if ($path === '/api/org/data' && $method === 'GET') {
    orgGuard();
    json_out(['ok' => true] + orgTreeData());
}

/* 域角色模板（2026-09-24 B 项）：GET 列模板 / POST 幂等铺设到指定组织 */
if ($path === '/api/org/domain_tpl' && $method === 'GET') {
    orgGuard();
    try {
        $pdoT = Database::pdo();
        $rowsT = $pdoT->query('SELECT id, domain, level_code, level_name, action FROM domain_role_tpl ORDER BY domain, id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $eT) {
        json_out(['ok' => false, 'error' => ['code' => 'NOTABLE', 'message' => '本引擎库缺 domain_role_tpl 表'], 'domains' => []]);
    }
    $byDomain = [];
    foreach ($rowsT as $rT) { $byDomain[(string) $rT['domain']][] = $rT; }
    json_out(['ok' => true, 'total' => count($rowsT), 'domains' => $byDomain]);
}
if ($path === '/api/org/domain_tpl' && $method === 'POST') {
    orgGuard();
    $rawT = json_decode(file_get_contents('php://input'), true) ?: [];
    $orgIdT = (int) ($rawT['org_id'] ?? 0);
    $domainT = trim((string) ($rawT['domain'] ?? ''));
    if ($orgIdT <= 0 || $domainT === '') { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '缺少组织或业务域']]); }
    $pdoT = Database::pdo();
    try {
        $chkT = $pdoT->prepare('SELECT COUNT(*) FROM orgs WHERE id=?');
        $chkT->execute([$orgIdT]);
        if ((int) $chkT->fetchColumn() === 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '组织不存在']]); }
        $tplT = $pdoT->prepare('SELECT level_code, level_name FROM domain_role_tpl WHERE domain=? ORDER BY id');
        $tplT->execute([$domainT]);
        $itemsT = $tplT->fetchAll(PDO::FETCH_ASSOC);
        if (!$itemsT) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '该业务域无模板']]); }
        $addedT = 0; $skippedT = 0;
        foreach ($itemsT as $tT) {
            $hasT = $pdoT->prepare('SELECT COUNT(*) FROM org_roles WHERE org_id=? AND role_code=?');
            $hasT->execute([$orgIdT, (string) $tT['level_code']]);
            if ((int) $hasT->fetchColumn() > 0) { $skippedT++; continue; }
            $pdoT->prepare('INSERT INTO org_roles (org_id, role_code, role_name, role_type, domain, sort, created_at) VALUES (?,?,?,?,?,?,?)')
                 ->execute([$orgIdT, (string) $tT['level_code'], (string) $tT['level_name'], 'flow', $domainT, 0, date('Y-m-d H:i:s')]);
            $addedT++;
        }
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            $meT = currentUser();
            OpLogService::log('create', 'org_roles', $orgIdT,
                '按域模板铺设角色：新增 ' . $addedT . ' · 跳过 ' . $skippedT . '（操作人 ' . (string) ($meT['username'] ?? '?') . '）',
                ['module' => 'org', 'sensitivity' => 'critical']);
        } catch (Throwable $eT) { }
        json_out(['ok' => true, 'message' => '新增 ' . $addedT . ' 个角色' . ($skippedT ? '·跳过 ' . $skippedT . ' 个已存在' : ''), 'added' => $addedT, 'skipped' => $skippedT]);
    } catch (Throwable $eT) {
        json_out(['ok' => false, 'error' => ['code' => 'ERR', 'message' => $eT->getMessage()]]);
    }
}

/* 组织节点 / 角色 / 任职 保存 */
if ($path === '/api/org/save' && $method === 'POST') {
    orgGuard();
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = (string) ($raw['type'] ?? '');
    $pdo = Database::pdo();
    try {
        if ($type === 'org') {
            $id = (int) ($raw['id'] ?? 0);
            $code = trim((string) ($raw['code'] ?? ''));
            $name = trim((string) ($raw['name'] ?? ''));
            $orgType = (string) ($raw['org_type'] ?? 'department');
            $parentId = (int) ($raw['parent_id'] ?? 0);
            if ($name === '') {
                throw new RuntimeException('组织名称必填');
            }
            $validTypes = ['group', 'company', 'department', 'team', 'site'];
            if (!in_array($orgType, $validTypes, true)) {
                throw new RuntimeException('非法组织类型');
            }
            /* 🔒 P0-1（2026-10-27）业务域只准取【既有域字典】——禁自造域（B.10.2 一切皆可配置）
               口径源：domain_role_tpl 的 domain 列（域角色模板，8 域 × 4 级）；缺表/空表时回退 dict_meta.dict_key='agent_domain'；
               两源都不可用 ⇒ 放行（基础设施缺失不阻断业务）。判据：传"自造域X"⇒ 返回「业务域不在域字典内：自造域X」 */
            $domainsVal = trim((string) ($raw['domains'] ?? ''));
            if ($domainsVal !== '') {
                $allowed = [];
                try {
                    $allowed = $pdo->query("SELECT DISTINCT domain FROM domain_role_tpl WHERE domain != ''")->fetchAll(PDO::FETCH_COLUMN);
                } catch (Throwable $e) { $allowed = []; }
                if (!$allowed) {
                    try {
                        $allowed = $pdo->query("SELECT DISTINCT code FROM dict_meta WHERE dict_key='agent_domain' AND code != ''")->fetchAll(PDO::FETCH_COLUMN);
                    } catch (Throwable $e) { $allowed = []; }
                }
                if ($allowed) {
                    foreach (preg_split('/[,，、\s]+/u', $domainsVal) as $dv) {
                        if ($dv === '') { continue; }
                        if (!in_array($dv, $allowed, true)) {
                            throw new RuntimeException('业务域不在域字典内：' . $dv . '（可选：' . implode(' / ', $allowed) . '）');
                        }
                    }
                }
            }
            // 公司 = 数据隔离边界：company_id 定位所属公司（编辑时也重推，自动修正）
            $companyId = (int) ($raw['company_id'] ?? 0);
            if ($orgType === 'company') {
                $companyId = $id; // 自身
            } else {
                if ($companyId === 0 || $id > 0) {
                    $companyId = 0;
                    // 向上找所属公司
                    $pid = $parentId;
                    while ($pid > 0) {
                        $ps = $pdo->prepare('SELECT id, org_type, company_id, parent_id FROM orgs WHERE id = ?');
                        $ps->execute([$pid]);
                        $pr = $ps->fetch();
                        if (!$pr) {
                            break;
                        }
                        if ($pr['org_type'] === 'company') {
                            $companyId = (int) $pr['id'];
                            break;
                        }
                        $companyId = (int) ($pr['company_id'] ?: 0);
                        $pid = (int) $pr['parent_id'];
                    }
                }
            }
            if ($id > 0) {
                $st = $pdo->prepare('UPDATE orgs SET code=?, name=?, org_type=?, parent_id=?, company_id=?, domains=?, sort=?, status=?, note=? WHERE id=?');
                $st->execute([$code !== '' ? $code : 'ORG-' . $id, $name, $orgType, $parentId, $companyId, $domainsVal, (int) ($raw['sort'] ?? 0), (string) ($raw['status'] ?? 'active'), (string) ($raw['note'] ?? ''), $id]);
            } else {
                if ($code === '') {
                    $code = 'ORG-' . substr(md5(uniqid('', true)), 0, 8);
                }
                $st = $pdo->prepare('INSERT INTO orgs (code, name, parent_id, org_type, company_id, domains, sort, status, note) VALUES (?,?,?,?,?,?,?,?,?)');
                $st->execute([$code, $name, $parentId, $orgType, $companyId, $domainsVal, (int) ($raw['sort'] ?? 0), (string) ($raw['status'] ?? 'active'), (string) ($raw['note'] ?? '')]);
                $id = (int) $pdo->lastInsertId();
                if ($orgType === 'company') {
                    $pdo->prepare('UPDATE orgs SET company_id = ? WHERE id = ?')->execute([$id, $id]);
                }
            }
        } elseif ($type === 'role') {
            $id = (int) ($raw['id'] ?? 0);
            $orgId = (int) ($raw['org_id'] ?? 0);
            $roleCode = (string) ($raw['role_code'] ?? '');
            $roleName = (string) ($raw['role_name'] ?? '');
            $roleType = (string) ($raw['role_type'] ?? 'flow');
            if ($orgId <= 0 || $roleName === '') {
                throw new RuntimeException('组织与角色名必填');
            }
            if ($roleCode === '') {
                $roleCode = $roleType === 'func' ? 'func-' . uniqid() : 'clerk';
            }
            if ($id > 0) {
                $pdo->prepare('UPDATE org_roles SET role_code=?, role_name=?, role_type=?, domain=?, sort=? WHERE id=?')->execute([$roleCode, $roleName, $roleType, (string) ($raw['domain'] ?? ''), (int) ($raw['sort'] ?? 0), $id]);
            } else {
                $pdo->prepare('INSERT INTO org_roles (org_id, role_code, role_name, role_type, domain, sort) VALUES (?,?,?,?,?,?)')->execute([$orgId, $roleCode, $roleName, $roleType, (string) ($raw['domain'] ?? ''), (int) ($raw['sort'] ?? 0)]);
            }
        } elseif ($type === 'post') {
            // 用户任职：user_id + org_id + role_id
            $userId = (int) ($raw['user_id'] ?? 0);
            $orgId = (int) ($raw['org_id'] ?? 0);
            $roleId = (int) ($raw['role_id'] ?? 0);
            $isPrimary = (int) ($raw['is_primary'] ?? 0);
            if ($userId <= 0 || $orgId <= 0) {
                throw new RuntimeException('用户与组织必填');
            }
            // 同用户同组织同角色唯一
            $dup = $pdo->prepare('SELECT id FROM user_orgs WHERE user_id=? AND org_id=? AND role_id=?');
            $dup->execute([$userId, $orgId, $roleId]);
            if ($dup->fetch()) {
                throw new RuntimeException('该任职已存在');
            }
            $pdo->prepare('INSERT INTO user_orgs (user_id, org_id, role_id, is_primary, status) VALUES (?,?,?,?,?)')->execute([$userId, $orgId, $roleId, $isPrimary, (string) ($raw['status'] ?? 'active')]);
            $id = (int) $pdo->lastInsertId();
        } else {
            throw new RuntimeException('未知操作类型');
        }
        json_out(['ok' => true, 'id' => $id]);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => ['code' => 'ORG', 'message' => $e->getMessage()]]);
    }
}

/* 删除组织 / 角色 / 任职 */
if ($path === '/api/org/delete' && $method === 'POST') {
    orgGuard();
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = (string) ($raw['type'] ?? '');
    $id = (int) ($raw['id'] ?? 0);
    $pdo = Database::pdo();
    try {
        if ($type === 'org') {
            $c2 = $pdo->query('SELECT count(*) FROM orgs WHERE parent_id = ' . $id)->fetchColumn();
            $posts = $pdo->query('SELECT count(*) FROM user_orgs WHERE org_id = ' . $id)->fetchColumn();
            if ((int) $c2 > 0 || (int) $posts > 0) {
                throw new RuntimeException('请先清空下级组织与任职');
            }
            $pdo->exec('DELETE FROM orgs WHERE id = ' . $id);
            $pdo->exec('DELETE FROM org_roles WHERE org_id = ' . $id);
        } elseif ($type === 'role') {
            $pdo->exec('DELETE FROM org_roles WHERE id = ' . $id);
            $pdo->exec('DELETE FROM user_orgs WHERE role_id = ' . $id);
        } elseif ($type === 'post') {
            $pdo->exec('DELETE FROM user_orgs WHERE id = ' . $id);
        } else {
            throw new RuntimeException('未知删除类型');
        }
        /* 🔒 审计留痕（2026-09-22 掘其用 · 老路纪律「敏感操作一定要留痕」）：
           组织/角色/任职删除属 orgs / org_roles / user_orgs（OpLogService 敏感清单 = critical ⇒ 同步写 event_log 告警）。 */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            $entMap = ['org' => 'orgs', 'role' => 'org_roles', 'post' => 'user_orgs'];
            $labelMap = ['org' => '组织', 'role' => '角色', 'post' => '任职'];
            OpLogService::log('delete', $entMap[$type] ?? 'orgs', $id,
                '删除' . ($labelMap[$type] ?? '组织对象') . '（id=' . $id . '）',
                ['module' => 'org']);
        } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
        json_out(['ok' => true]);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => ['code' => 'ORG', 'message' => $e->getMessage()]]);
    }
}
