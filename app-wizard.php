<?php
/** 🧭 APP 发布向导 v2（五步元开发法：实体元→能力元→权限元→河流→智能元）· 系统自动长出一切 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
if (($user['role'] ?? '') !== 'admin') { echo '<div style="padding:40px;color:var(--red-2)">仅管理员可创建 APP</div>'; exit; }
if ((($user['role'] ?? '') === 'admin')) { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::adminOverride('APP 创建向导', '管理员通过专属页闸'); }
function je4(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$types = [
    'config'      => ['name' => '配置类',       'icon' => '⚙️', 'desc' => '系统配置中心（字典/字段/参数）', 'color' => 'var(--brand)'],
    'dev'         => ['name' => '开发类',       'icon' => '🧰', 'desc' => '数据中心（字段/字典/查询分析）', 'color' => 'var(--brand2)'],
    'report'      => ['name' => '报表类',       'icon' => '📊', 'desc' => '报表中心/查询分析', 'color' => 'var(--brand)'],
    'ontology'    => ['name' => '分类本体类',   'icon' => '🧬', 'desc' => '分类本体建模（树+属性+AI）', 'color' => '#534AB7'],
    'business'    => ['name' => '业务类',       'icon' => '📦', 'desc' => '业务单据/台账（数据型 APP）', 'color' => 'var(--brand2)'],
    'masterdata'  => ['name' => '主数据类',     'icon' => '📚', 'desc' => '企业主数据（物料/客户/供应商）', 'color' => 'var(--brand2)'],
    'integration' => ['name' => '数据集成类',   'icon' => '🔌', 'desc' => 'API 集成/ETL 数据管道', 'color' => '#534AB7'],
    'org'         => ['name' => '组织类',       'icon' => '🏛️', 'desc' => '组织架构/权限体系', 'color' => 'var(--brand)'],
    'person'      => ['name' => '人员类',       'icon' => '👥', 'desc' => '员工/人员档案管理', 'color' => 'var(--brand2)'],
    'flow'        => ['name' => '流程类',       'icon' => '🔀', 'desc' => '流程定义/审批流引擎', 'color' => 'var(--amber)'],
    'query'       => ['name' => '查询分析类',   'icon' => '🔍', 'desc' => '查询/分析器', 'color' => 'var(--brand)'],
    'task'        => ['name' => '后台任务类',   'icon' => '⏱️', 'desc' => '定时任务/批处理', 'color' => 'var(--amber)'],
    'log'         => ['name' => '日志类',       'icon' => '📜', 'desc' => '消息/操作/行为日志', 'color' => 'var(--amber)'],
    'url'         => ['name' => '外部链接类',   'icon' => '🔗', 'desc' => '外部系统 URL（支持 {参数} 占位直达）', 'color' => 'var(--brand)'],
];
$domains = ['研发', '销售', '采购', '仓储', '生产', '质量', '财务', '人力', '系统', '大脑', '支持'];
$agents = [];
try { $st = Database::pdo()->query('SELECT code,name,icon,domain FROM agent_defs WHERE enabled=1 ORDER BY domain,id'); $agents = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
// 报表中心已开发报表（页签挂载：report 类型下拉）
$reports = [];
try { $st = Database::pdo()->query('SELECT id,code,name FROM report_meta WHERE enabled=1 ORDER BY id'); $reports = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
// 表单建模已开发表单（页签挂载：form 类型下拉）
$forms = [];
try { $st = Database::pdo()->query('SELECT code,name,entity FROM form_defs WHERE enabled=1 ORDER BY id'); $forms = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
// 引擎列表（跨引擎APP）
$ssoEngines = [];
try { require_once __DIR__ . '/core/SsoService.php'; foreach (SsoService::engines() as $k=>$e) { if (empty($e['reserved'])) $ssoEngines[] = ['code'=>$k,'name'=>$e['name'],'base_url'=>$e['base_url']]; } } catch (Throwable $e) {}
require_once __DIR__ . '/core/Pinyin.php'; // 指令码自动推荐（字典+手填兜底）
$DOMAIN_LETTER = ['研发'=>'Y','销售'=>'X','采购'=>'G','仓储'=>'K','生产'=>'C','质量'=>'Z','财务'=>'F','人力'=>'R','系统'=>'B','通用'=>'T','大脑'=>'D','支持'=>'Z'];
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<script src="/assets/pinyin.js"></script>
<script src="/assets/icons.js"></script>
<script src="/assets/icon-picker.js"></script>
<meta charset="utf-8">
<title>🧭 APP 发布向导</title>
<link rel="stylesheet" href="/assets/app-wizard.css?v=20260818">
</head>
<body>
<div class="top">
  <h1>🧭 APP 发布向导</h1>
  <span class="sub">①实体元 → ②信息 → ③能力元(指纹) → ④权限元 → ⑤河流+智能 · 五步搭 APP</span>
  <span style="flex:1"></span>
  <a class="btn btn-g" href="/app-grants.php">🔐 授权中心</a>
</div>
<div class="wrap">
  <div class="steps">
    <div class="st on" id="st-0">① 定义实体元</div>
    <div class="st" id="st-1">② 基本信息</div>
    <div class="st" id="st-2">③ 能力元（指纹）</div>
    <div class="st" id="st-3">④ 权限元</div>
    <div class="st" id="st-4">⑤ 河流+智能</div>
  </div>
  <!-- ① 实体元 -->
  <div class="sec on" id="sec-0">
    <div class="tgrid">
      <?php foreach ($types as $k => $t): ?>
      <div class="tcard" data-type="<?= je4($k) ?>" onclick="pickType('<?= je4($k) ?>')">
        <div class="ic"><?= je4($t['icon']) ?></div>
        <div class="nm"><?= je4($t['name']) ?></div>
        <div class="ds"><?= je4($t['desc']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <!-- ② 信息 -->
  <div class="sec" id="sec-1">
    <div class="row"><label>APP 指令码 *</label><input id="w-shortcut" maxlength="4" placeholder="系统推荐，如 BS01" style="text-transform:uppercase"><span class="hint" id="w-shortcut-hint">选业务域+填名称后自动推荐（域首字母+名称首字母+2 位序号）</span></div>
    <div class="row"><label>APP 名称 *</label><input id="w-name" placeholder="如 物料台账" oninput="onNameChange()"></div>
    <div class="row"><label>名称首字母</label><input id="w-name-letter" maxlength="1" placeholder="自动猜（品牌→P）" style="text-transform:uppercase" oninput="onShortcutInput()"><span class="hint">指令码第二段（拼音字典自动猜，可手改）</span></div>
    <div class="row"><label>类型</label><select id="w-type"></select><label style="width:auto">图标</label><input id="w-icon" style="flex:0 0 60px" value="📦"><button type="button" onclick="openIconPicker(function(ic){document.getElementById('w-icon').value=ic;})" style="padding:7px 11px;border:1px solid var(--line-2);border-radius:8px;background:#f7f6f2;cursor:pointer" title="从图标库选择">🎨</button></div>
    <div class="row"><label>业务域</label><select id="w-domain" onchange="onDomainChange()"><option value="">未分类</option><?php foreach ($domains as $dm): ?><option><?= je4($dm) ?></option><?php endforeach; ?></select></div>
    <div class="row" id="w-url-row" style="display:none"><label>外部 URL</label><input id="w-url" placeholder="https://erp.xx.com/order?id={id}&token={token}（{参数} 占位符）"></div>
    <div class="row" id="w-entity-row"><label>主数据实体</label><input id="w-entity" placeholder="field_meta实体名 或 远程表名（recipes/materials）"></div>
    <div class="row"><label>数据源引擎</label><select id="w-engine"><option value="">鲜锋 Portal（本地）</option><?php foreach ($ssoEngines as $eng): ?><option value="<?= je4($eng['code']) ?>"><?= je4($eng['name']) ?> (<?= je4($eng['code']) ?>)</option><?php endforeach; ?></select><span class="hint">选智味/策元创建跨引擎APP</span></div>
    <div class="row" style="align-items:flex-start"><label>简介</label><textarea id="w-intro" rows="2" placeholder="这个 APP 是干什么的（左上简介卡显示）"></textarea></div>
    <div class="preview" id="w-prev"></div>
  </div>
  <!-- ③ 能力元（页签组合 → 自动指纹识别） -->
  <div class="sec" id="sec-2">
    <div id="tab-list"></div>
    <div style="margin-top:10px"><button class="btn btn-g" onclick="addTab()">＋ 添加页签</button> <span class="hint">表单(单据) / 报表(数据) / AI(推理) / 文档(富文本) / 看板(可视化)</span></div>
    <div class="preview" id="w-fp" style="margin-top:12px"></div>
  </div>
  <!-- ④ 权限元 -->
  <div class="sec" id="sec-3">
    <div class="row"><label>开放范围</label><select id="w-grant-type"><option value="admin">仅管理员（默认）</option><option value="all">所有人可读</option><option value="user">指定用户</option><option value="role">指定角色</option></select></div>
    <div class="row" id="w-grant-target-row" style="display:none"><label>目标</label><input id="w-grant-target" placeholder="用户名 / 角色码"></div>
    <div class="row"><label>授权模式</label><select id="w-grant-mode"><option value="read">只读</option><option value="sec">敏感可见</option><option value="write">可写</option></select></div>
  </div>
  <!-- ⑤ 河流+智能 -->
  <div class="sec" id="sec-4">
    <div style="margin-bottom:16px"><b style="font-size:14px">🫀 数据河流订阅</b> <span class="hint">选事件类型 → 数据自动流动</span></div>
    <div id="ev-sub-list"></div>
    <div style="margin-top:16px"><b style="font-size:14px">🤖 智能元挂接</b> <span class="hint">为 AI 推理页签绑定智能体</span></div>
    <div id="agent-bind-list"></div>
    <div class="preview" style="margin-top:14px">
      <b>即将创建：</b><span id="w-sum">—</span><br>
      <b>能力指纹：</b><span id="w-sum-fp">—</span><br>
      <b>页签：</b><span id="w-sum-tabs">—</span><br>
      <b>完成后跳转：</b>/appframe.php?code=<span id="w-sum-code">—</span>
    </div>
  </div>
  <div class="ftr">
    <button class="btn btn-g" id="btn-back" onclick="go(-1)">← 上一步</button>
    <button class="btn btn-p" id="btn-next" onclick="go(1)">下一步 →</button>
    <button class="btn btn-p" id="btn-done" style="display:none" onclick="createApp()">🚀 创建 APP</button>
  </div>
</div>
<script>
var TYPES = <?= json_encode($types, JSON_UNESCAPED_UNICODE) ?>;
var AGENTS = <?= json_encode($agents, JSON_UNESCAPED_UNICODE) ?>;
var REPORTS = <?= json_encode($reports, JSON_UNESCAPED_UNICODE) ?>;
var FORMS = <?= json_encode($forms, JSON_UNESCAPED_UNICODE) ?>;
var DOMAIN_LETTER = <?= json_encode($DOMAIN_LETTER, JSON_UNESCAPED_UNICODE) ?>;
var step=0, selType='business';
var tabs=[], evSubs=[], agentBinds=[];
var EV_TYPES=['record.save','record.create','record.update','flow.change','recipe.change','app.publish','report.publish'];
var EV_LABELS={ 'record.save':'记录保存','record.create':'记录创建','record.update':'记录更新','flow.change':'流程流转','recipe.change':'配方变更','app.publish':'APP发布','report.publish':'报表发布' };
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
/* ===== 指令码推荐 ===== */
function domLetter(){ var dm=document.getElementById('w-domain').value; return DOMAIN_LETTER[dm]||'X'; }
function onNameChange(){ autoNameLetter(); genAppSc(); }
function autoNameLetter(){ var n=document.getElementById('w-name').value.trim(); var l=pyHead(n); if(l)document.getElementById('w-name-letter').value=l; }
function onDomainChange(){ genAppSc(); }
function onShortcutInput(){ /* 手改名称首字母时重算指令码（保留序号） */ genAppSc(true); }
function genAppSc(keepSeq){
  var dl=domLetter();
  var nl=(document.getElementById('w-name-letter').value||'').trim().toUpperCase();
  var cur=document.getElementById('w-shortcut').value.toUpperCase();
  var seq=cur&&cur.length===4?cur.slice(2):'01';
  if(keepSeq&&cur&&cur.length===4)seq=cur.slice(2);
  document.getElementById('w-shortcut').value=dl+nl+seq;
}
function pickType(t){ selType=t; document.querySelectorAll('.tcard').forEach(function(c){ c.classList.toggle('on',c.dataset.type===t); }); }
function typeOpts(sel){ return Object.keys(TYPES).map(function(k){ return '<option value="'+k+'"'+(k===sel?' selected':'')+'>'+TYPES[k].icon+' '+TYPES[k].name+'</option>'; }).join(''); }
function renderTypeRow(){
  var s=document.getElementById('w-type'); if(s)s.innerHTML=typeOpts(selType);
  var card=TYPES[selType]||TYPES.business;
  document.getElementById('w-icon').value=card.icon;
  document.getElementById('w-prev').innerHTML='<b>类型：</b>'+card.icon+' '+card.name+' · '+esc(card.desc);
  // 外部 URL 类型：显示 URL 行、隐藏实体行
  var isUrl=selType==='url';
  if(!document.getElementById('w-url-row'))return;
  document.getElementById('w-url-row').style.display=isUrl?'':'none';
  document.getElementById('w-entity-row').style.display=isUrl?'none':'';
}
function go(dir){
  if(dir>0){ if(!valid(step))return; }
  step+=dir; if(step<0)step=0; if(step>4)step=4;
  if(step===2){ if(!tabs.length)tabs=[['新页签','form','','']]; renderTabs(); renderFp(); }
  if(step===4){ renderEvSubs(); renderAgentBinds(); renderSummary(); }
  renderStep();
}
function valid(i){
  if(i===1){ var c=document.getElementById('w-shortcut').value.trim().toUpperCase(); if(!/^[A-Z][A-Z0-9]{3}$/.test(c)){ toast('指令码需 4 位（域首字母+名称首字母+2 位序号，如 BS01）'); return false; } if(!document.getElementById('w-name').value.trim()){ toast('名称必填'); return false; } }
  return true;
}
function renderStep(){
  document.querySelectorAll('.st').forEach(function(x,i){ x.classList.toggle('on',i===step); });
  document.querySelectorAll('.sec').forEach(function(x,i){ x.classList.toggle('on',i===step); });
  document.getElementById('btn-back').style.visibility=step>0?'visible':'hidden';
  document.getElementById('btn-next').style.display=step<4?'':'none';
  document.getElementById('btn-done').style.display=step===4?'':'none';
  if(step===1){ renderTypeRow(); }
  if(step===2){ renderTabs(); renderFp(); }
  if(step===4){ renderEvSubs(); renderAgentBinds(); renderSummary(); }
}
function renderTabs(){
  var box=document.getElementById('tab-list');
  box.innerHTML=tabs.map(function(t,i){
    var sc=t[2]||''; var mount=t[3]||'';
    var typeSel='<select class="tp" onchange="tabType('+i+',this.value)">'+
      '<option value="form"'+(t[1]==='form'?' selected':'')+'>表单（单据）</option>'+
      '<option value="report"'+(t[1]==='report'?' selected':'')+'>报表（数据）</option>'+
      '<option value="func"'+(t[1]==='func'?' selected':'')+'>AI（推理）</option>'+
      '<option value="doc"'+(t[1]==='doc'?' selected':'')+'>文档（富文本）</option>'+
      '<option value="dash"'+(t[1]==='dash'?' selected':'')+'>看板（可视化）</option>'+
      '<option value="url"'+(t[1]==='url'?' selected':'')+'>外部链接</option></select>';
    var mountSel='';
    if(t[1]==='form') mountSel='<select class="mt" onchange="tabs['+i+'][3]=this.value"><option value="">— 选流程表单 —</option>'+FORMS.map(function(f){return '<option value="'+esc(f.code)+'"'+(mount===f.code?' selected':'')+'>'+esc(f.name)+'（'+esc(f.code)+'）</option>';}).join('')+'</select>';
    else if(t[1]==='report') mountSel='<select class="mt" onchange="tabs['+i+'][3]=this.value"><option value="">— 选报表 —</option>'+REPORTS.map(function(r){return '<option value="'+esc(r.code)+'"'+(mount===r.code?' selected':'')+'>'+esc(r.name)+'（'+esc(r.code)+'）</option>';}).join('')+'</select>';
    else if(t[1]==='url') mountSel='<input class="mt" placeholder="https://…（{参数} 占位）" value="'+esc(mount)+'" oninput="tabs['+i+'][3]=this.value">';
    else mountSel='<span class="hint">'+({func:'AI 推理页签（可在⑤绑定智能体）',doc:'富文本文档页签',dash:'可视化看板页签'}[t[1]]||'')+'</span>';
    return '<div class="tab-row"><span class="rec-no">'+String(i+1).padStart(2,'0')+'</span>'+
      '<input class="sc" maxlength="4" placeholder="页签码" value="'+esc(sc)+'" oninput="tabs['+i+'][2]=this.value.toUpperCase();renderFp()" style="width:52px;text-transform:uppercase;text-align:center">'+
      '<input class="nm" value="'+esc(t[0])+'" oninput="tabs['+i+'][0]=this.value;tabs['+i+'][2]=genTabSc('+i+');renderTabs();renderFp()" placeholder="页签名">'+
      typeSel+mountSel+
      '<button class="del" onclick="delTab('+i+')">✕</button></div>';
  }).join('');
}
function tabType(i,v){ tabs[i][1]=v; tabs[i][3]=''; renderTabs(); renderFp(); }
/* 页签指令码推荐：域首字母 + 页签名拼音首字母 + 序号（01 起，可改） */
function genTabSc(i){
  var dl=domLetter();
  var nm=tabs[i][0]||'';
  var l=pyHead(nm)||'X';
  var seq=String(i+1).padStart(2,'0');
  return dl+l+seq;
}
function addTab(){ tabs.push(['新页签','form','','']); renderTabs(); renderFp(); }
function delTab(i){ if(tabs.length<=1){ toast('至少保留一个页签'); return; } tabs.splice(i,1); renderTabs(); renderFp(); }
/* 🧬 能力指纹：页签组合 → 自动推导类型 */
function calcFp(){
  var fts=tabs.map(function(t){ return t[1]; });
  var uniq=[]; fts.forEach(function(f){ if(uniq.indexOf(f)<0)uniq.push(f); });
  var auto='data';
  if(uniq.indexOf('report')>=0&&uniq.indexOf('form')<0)auto='report';
  else if(uniq.indexOf('func')>=0)auto='smart';
  else if(uniq.indexOf('doc')>=0&&uniq.indexOf('form')<0)auto='doc';
  else if(uniq.indexOf('dash')>=0&&uniq.indexOf('form')<0)auto='dash';
  else if(uniq.length>=3)auto='composite';
  else if(uniq.indexOf('report')>=0&&uniq.indexOf('form')>=0)auto='composite';
  var dnaMap={form:'📦单据',report:'📊报表',func:'🤖智能',doc:'📄文档',dash:'📈看板'};
  return {auto:auto,dna:uniq.map(function(f){ return dnaMap[f]||f; }),types:uniq};
}
function renderFp(){
  var fp=calcFp(),box=document.getElementById('w-fp');
  if(!box)return;
  box.innerHTML='<b>🧬 能力指纹：</b>类型=<b>'+fp.auto+'</b> · DNA='+fp.dna.join(' ') + ' · ' + tabs.length + ' 个页签（系统自动识别，L3 自配置）';
}
function renderEvSubs(){
  var box=document.getElementById('ev-sub-list');
  box.innerHTML=EV_TYPES.map(function(et){
    var chk=evSubs.indexOf(et)>=0?' checked':'';
    return '<label style="display:inline-block;margin:4px 12px 4px 0;font-size:12px"><input type="checkbox" value="'+esc(et)+'"'+chk+' onchange="toggleEvSub(\''+esc(et)+'\')"> '+(EV_LABELS[et]||et)+'</label>';
  }).join('');
}
function toggleEvSub(et){
  var i=evSubs.indexOf(et);
  if(i>=0)evSubs.splice(i,1); else evSubs.push(et);
}
function renderAgentBinds(){
  var box=document.getElementById('agent-bind-list');
  var funcTabs=tabs.filter(function(t){ return t[1]==='func'; });
  if(!funcTabs.length){ box.innerHTML='<div class="hint">暂无 AI 推理页签 — 在③能力元中添加 func 类型页签后再绑定智能体</div>'; return; }
  box.innerHTML=funcTabs.map(function(t,i){
    return '<div class="tab-row" style="margin-bottom:6px"><span style="font-size:11.5px;font-weight:500">🤖 '+esc(t[0])+'</span>'+
      '<select onchange="bindAgent(\''+esc(t[0])+'\',this.value)" style="flex:1">'+
        '<option value="">— 选智能体 —</option>'+AGENTS.map(function(a){
          return '<option value="'+esc(a.code)+'">'+esc((a.icon||'🤖')+' '+a.name+' ('+a.domain+')')+'</option>';
        }).join('')+'</select></div>';
  }).join('');
}
function bindAgent(tabName,agentCode){
  var ex=agentBinds.findIndex(function(b){ return b.tab===tabName; });
  if(ex>=0)agentBinds.splice(ex,1);
  if(agentCode)agentBinds.push({tab:tabName,agent:agentCode});
}
function renderSummary(){
  var c=document.getElementById('w-shortcut').value.trim().toUpperCase()||'XXXX';
  var n=document.getElementById('w-name').value.trim()||'—';
  var t=TYPES[selType]||{};
  document.getElementById('w-sum').textContent=t.icon+' '+t.name+' · '+c+' '+n;
  var fp=calcFp();
  document.getElementById('w-sum-fp').textContent='类型='+fp.auto+' · DNA='+fp.dna.join(' ');
  document.getElementById('w-sum-tabs').textContent=tabs.map(function(x){ return (x[2]||'')+' '+x[0]+'('+x[1]+')'; }).join(' · ');
  document.getElementById('w-sum-code').textContent=c;
}
function createApp(){
  var code=document.getElementById('w-shortcut').value.trim().toUpperCase();
  var fp=calcFp();
  var d={
    type:selType, code:code, auto_type:fp.auto, engine:document.getElementById('w-engine').value,
    name:document.getElementById('w-name').value.trim(),
    icon:document.getElementById('w-icon').value.trim()||'📦',
    domain:document.getElementById('w-domain').value,
    entity:document.getElementById('w-entity').value.trim(),
    intro:document.getElementById('w-intro').value.trim(),
    url:document.getElementById('w-url')?document.getElementById('w-url').value.trim():'',
    tabs:tabs.map(function(t){ var ab=agentBinds.find(function(b){ return b.tab===t[0]; }); return {name:t[0],ftype:t[1],shortcut:(t[2]||'').toUpperCase(),mount:t[3]||'',agent:ab?ab.agent:''}; }),
    events:evSubs,
    grants:[]
  };
  var gt=document.getElementById('w-grant-type').value;
  if(gt==='all')d.grants.push({scope:'app',target_type:'*',target:'',mode:document.getElementById('w-grant-mode').value,tab_no:''});
  else if(gt==='user'||gt==='role'){ var tg=document.getElementById('w-grant-target').value.trim(); if(!tg){ toast('请填目标'); return; } d.grants.push({scope:'app',target_type:gt==='user'?'user':'role',target:tg,mode:document.getElementById('w-grant-mode').value,tab_no:''}); }
  fetch('/api/appframe/wizard',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){ return r.json(); }).then(function(j){
    if(j.ok){ location.href=j.url; } else { toast(j.error||'创建失败'); }
  }).catch(function(){ toast('创建失败'); });
}
document.addEventListener('DOMContentLoaded',function(){
  renderTypeRow();
  document.getElementById('w-grant-type').addEventListener('change',function(){
    document.getElementById('w-grant-target-row').style.display=(this.value==='user'||this.value==='role')?'':'none';
  });
  onNameChange(); // 初始推荐指令码
  renderStep();
});
</script>
</body>
</html>
