<?php
/* ═══════════════════════════════════════════════════════════
   功能中心 · 功能目录（标准 APP 模板）
   - 功能项目 / 项目描述 / 细分功能清单 / 所属业务域 / 开发现状 / 待改善清单 / 共同提升日志 / 修改时间 / 修改人
   ═══════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>功能中心 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<link rel="stylesheet" href="/assets/feature-center.css?v=20260818">
</head>
<body>
<div class="ft-wrap">
  <div class="appf">
    <div class="appf-side">
      <div class="as-head">🧭 功能中心 <span style="flex:1"></span><a href="/" style="font-size:10.5px;color:var(--brand2);font-weight:400">🏠 工作台</a></div>
      <div class="as-bar"><input class="as-s" id="ft-kw" placeholder="🔍 检索功能…" oninput="ftFilter()"><button class="as-a" onclick="openFtModal(0)" style="background:var(--brand2);color:var(--white);border:none;border-radius:7px;padding:6px 10px;cursor:pointer">＋ 新增</button></div>
      <div class="as-list" id="ft-list"></div>
    </div>
    <div class="appf-main" style="flex:1;min-width:0">
      <div class="appf-tabs">
        <a class="appf-tab on" data-i="0" onclick="ftTab(0)">📋 功能详情<span class="at-code">FNT01</span></a>
        <a class="appf-tab" data-i="1" onclick="ftTab(1)">🔧 待改善清单<span class="at-code">FNT02</span></a>
        <a class="appf-tab" data-i="2" onclick="ftTab(2)">📈 共同提升日志<span class="at-code">FNT03</span></a>
      </div>
      <div class="appf-pane on"><div id="ft-detail" class="empty">← 左侧选功能项目，查看目录详情</div></div>
      <div class="appf-pane"><div id="ft-imp" class="empty">← 左侧选功能项目</div></div>
      <div class="appf-pane"><div id="ft-log" class="empty">← 左侧选功能项目</div></div>
    </div>
  </div>
</div>
<script src="/assets/toast.js"></script>
<script>
var FEATS = [];
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function loadFeats(){
  fetch('/api/features').then(function(r){return r.json();}).then(function(j){
    FEATS=j.features||[];
    ftRenderSide();
  });
}
function ftRenderSide(){
  var box=document.getElementById('ft-list'); if(!box) return;
  if(!FEATS.length){ box.innerHTML='<div class="empty">暂无功能项目 · 点「＋ 新增」</div>'; return; }
  box.innerHTML=FEATS.map(function(f){
    return '<div class="ft-list-item'+(window.__ftCur===f.id?' on':'')+'" data-kw="'+esc((f.code+' '+f.name+' '+f.domain).toLowerCase())+'" onclick="ftPick('+f.id+')">'
      + '<div class="ft-li-t">🧭 '+esc(f.name)+' <span class="st-pill st-'+esc(f.status)+'">'+esc(f.status)+'</span></div>'
      + '<div class="ft-li-s">'+esc(f.code)+' · '+esc(f.domain)+' · '+(f.sub_items||[]).length+' 细分 · '+(f.improvements ? ('⚠️ ' + f.improvements.split('\n').length + ' 待改善') : '')+'</div></div>';
  }).join('');
}
function ftPick(id){
  window.__ftCur=id;
  document.querySelectorAll('.ft-list-item').forEach(function(x){x.classList.toggle('on',x.getAttribute('onclick').indexOf(String(id))>=0);});
  var f=null; FEATS.forEach(function(x){if(x.id===id)f=x;});
  if(!f) return;
  document.getElementById('ft-detail').innerHTML =
    '<div style="padding:14px"><div style="display:flex;align-items:center;gap:10px;margin-bottom:8px"><b style="font-size:15px">🧭 '+esc(f.name)+'</b><span class="st-pill st-'+esc(f.status)+'">'+esc(f.status)+'</span><span style="flex:1"></span><button class="ft-btn ft-line" onclick="openFtModal('+f.id+')">✏️ 编辑</button></div>'
    + '<div style="font-size:11px;color:var(--sub);margin-bottom:10px"><code>'+esc(f.code)+'</code> · 域：'+esc(f.domain)+' · 修改：'+esc(f.updated_by||'—')+' @ '+esc(f.updated_at.slice(0,16)||'')+'</div>'
    + '<div class="ft-sec"><div class="ft-sec-h">📝 项目描述</div><div class="ft-sec-b">'+esc(f.desc||'（未填写）')+'</div></div>'
    + '<div class="ft-sec"><div class="ft-sec-h">🧩 细分功能清单（'+(f.sub_items||[]).length+'）</div><div class="ft-sec-b">'+((f.sub_items||[]).map(function(s){return '<span class="ft-sub">'+esc(s)+'</span>';}).join('')||'（无）')+'</div></div></div>';
  /* ② 改善项 = 可勾选行动清单（每项一行：☐/☑ + 文字，点选标记完成态） */
  var imps=(f.improvements||'').split('\n').map(function(s){return s.trim();}).filter(Boolean);
  document.getElementById('ft-imp').innerHTML = '<div style="padding:14px"><div class="ft-sec-h">🔧 改善项清单（'+imps.length+'）<span style="font-size:10.5px;font-weight:400;color:var(--sub)">点击 ☐ 标记完成</span></div>'
    + (imps.length? imps.map(function(it,i){
        var done = (window.__impDone && window.__impDone[f.id] && window.__impDone[f.id][i]) ? true : false;
        return '<div style="display:flex;align-items:center;gap:10px;background:var(--white);border:1px solid var(--line);border-radius:9px;padding:9px 12px;margin-bottom:6px;cursor:pointer" onclick="ftToggleImp('+f.id+','+i+')">'
          + '<span style="font-size:15px;color:'+(done?'var(--brand)':'var(--gray-3)')+'">'+(done?'☑':'☐')+'</span>'
          + '<span style="flex:1;font-size:12.5px;'+(done?'color:var(--warm-gray);text-decoration:line-through':'color:#333')+'">'+esc(it)+'</span>'
          + '<span style="font-size:10px;padding:2px 10px;border-radius:10px;background:'+(done?'#E1F5EE;color:var(--brand)':'var(--cream);color:var(--gray-3)')+'">'+(done?'已解决':'待解决')+'</span></div>';
      }).join('') : '<div class="ft-sec-b">🎉 暂无待改善项</div>')
    + '</div>';
  /* ③ 共提升日志 = 时间线叙事（左侧竖线+圆点，每条 [时间] 人：内容） */
  var logs=(f.changelog||'').split('\n').map(function(s){return s.trim();}).filter(Boolean);
  document.getElementById('ft-log').innerHTML = '<div style="padding:14px"><div class="ft-sec-h">📈 共同提升日志（'+logs.length+'）</div>'
    + '<div style="border-left:2px solid var(--brand2);padding-left:16px;margin:10px 0">'
    + (logs.length? logs.map(function(l){
        var m=l.match(/^\[([^\]]+)\]\s*([^：:]+)[：:](.*)$/);
        if(m){ return '<div style="position:relative;margin-bottom:12px"><span style="position:absolute;left:-23px;top:3px;width:10px;height:10px;border-radius:50%;background:var(--brand2);border:2px solid var(--white);box-shadow:0 0 0 1px var(--brand2)"></span>'
          + '<div style="font-size:10.5px;color:var(--brand2);font-weight:600">'+esc(m[1])+' · '+esc(m[2].trim())+'</div>'
          + '<div style="font-size:12px;color:#333;margin-top:2px">'+esc(m[3].trim())+'</div></div>'; }
        return '<div style="font-size:11px;color:var(--sub);margin-bottom:8px">'+esc(l)+'</div>';
      }).join('') : '<div class="ft-sec-b">（暂无日志）</div>')
    + '</div>'
    + '<div style="margin-top:10px;display:flex;gap:8px"><input id="ft-log-in" placeholder="记录本次提升（自动带时间/人）" style="flex:1;padding:8px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px"><button class="ft-btn ft-go" onclick="ftAddLog()">➕ 追加日志</button></div></div>';
}
/* 改善项勾选（本地记忆：功能 id × 行号 → 完成态） */
function ftToggleImp(fid, idx){
  window.__impDone = window.__impDone || {};
  window.__impDone[fid] = window.__impDone[fid] || {};
  window.__impDone[fid][idx] = !window.__impDone[fid][idx];
  ftPick(fid);
}
function ftTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t,j){t.classList.toggle('on',j===i);});
  document.querySelectorAll('.appf-pane').forEach(function(p,j){p.classList.toggle('on',j===i);});
}
function ftFilter(){
  var kw=(document.getElementById('ft-kw').value||'').toLowerCase();
  document.querySelectorAll('#ft-list .ft-list-item').forEach(function(it){it.style.display=(!kw||(it.dataset.kw||'').indexOf(kw)>=0)?'':'none';});
}
function openFtModal(id){
  var f=null; FEATS.forEach(function(x){if(x.id===id)f=x;});
  var mk='<div id="ft-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:560px;max-height:90vh;overflow:auto">'
    + '<h3 style="margin:0 0 12px;font-size:14px">🧭 '+(f?'编辑功能项目':'新增功能项目')+'</h3>'
    + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">'
    + '<div><label style="font-size:11px;color:var(--sub)">功能代号 *（如 F01 / CERT-01）</label><input id="ft_code" value="'+esc(f?f.code:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px;text-transform:uppercase"></div>'
    + '<div><label style="font-size:11px;color:var(--sub)">功能项目名 *</label><input id="ft_name" value="'+esc(f?f.name:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
    + '<div><label style="font-size:11px;color:var(--sub)">所属业务域</label><select id="ft_domain" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'+['研发','销售','采购','仓储','生产','质量','财务','人力','系统','通用','大脑'].map(function(d){return '<option'+(f&&f.domain===d?' selected':'')+'>'+d+'</option>';}).join('')+'</select></div>'
    + '<div><label style="font-size:11px;color:var(--sub)">开发现状</label><select id="ft_status" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'+['规划','开发中','已完成','升华中'].map(function(s){return '<option'+(f&&f.status===s?' selected':'')+'>'+s+'</option>';}).join('')+'</select></div>'
    + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">项目描述</label><textarea id="ft_desc" rows="3" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'+esc(f?f.desc:'')+'</textarea></div>'
    + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">细分功能清单（每行一项）</label><textarea id="ft_subs" rows="3" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'+esc(f?(f.sub_items||[]).join('\n'):'')+'</textarea></div>'
    + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">待改善清单（每行一项）</label><textarea id="ft_imp2" rows="3" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'+esc(f?f.improvements:'')+'</textarea></div>'
    + '</div>'
    + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px"><button onclick="document.getElementById(\'ft-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
    + '<button onclick="ftSave('+(f?'1':'0')+')" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 保存</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function ftSave(isEdit){
  var code=document.getElementById('ft_code').value.trim().toUpperCase();
  var name=document.getElementById('ft_name').value.trim();
  if(!/^[A-Z0-9-]{1,12}$/.test(code)||!name){ toast('代号/名称必填'); return; }
  var subs=document.getElementById('ft_subs').value.split('\n').map(function(s){return s.trim();}).filter(Boolean);
  fetch('/api/features',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    action:'save',code:code,name:name,desc:document.getElementById('ft_desc').value,
    domain:document.getElementById('ft_domain').value,status:document.getElementById('ft_status').value,
    sub_items:subs,improvements:document.getElementById('ft_imp2').value
  })}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ document.getElementById('ft-modal').remove(); loadFeats(); toast('✅ 已保存'); }
    else toast(j.error||'保存失败');
  });
}
function ftAddLog(){
  var f=null; FEATS.forEach(function(x){if(x.id===window.__ftCur)f=x;});
  var v=(document.getElementById('ft-log-in')||{}).value||'';
  if(!f||!v){ toast('输入日志内容'); return; }
  fetch('/api/features',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'log',code:f.code,entry:v})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ loadFeats(); setTimeout(function(){ ftPick(f.id); },300); toast('✅ 日志已追加'); }
    else toast(j.error||'失败');
  });
}
loadFeats();
(function(){ var itv=setInterval(function(){ if(FEATS.length){ clearInterval(itv); ftPick(FEATS[0].id); } }, 200); setTimeout(function(){ clearInterval(itv); }, 5000); })();
</script>
</body>
</html>
