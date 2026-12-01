<?php
/* 🧠 语音记忆管理页（v1.1 · 老路 2026-08-14）
   展示语音助手学到的"口语词→目标"映射：命中次数/状态/最近使用；支持停用/启用/删除 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
if (($user['role'] ?? '') !== 'admin') { echo '<div style="padding:40px;color:var(--red-2);font-family:system-ui">仅管理员可管理语音记忆</div>'; exit; }
function je5(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>🧠 语音记忆</title>
<style>
:root{--brand:#0f6e56;--line:#e5e5e5;--sub:#888780;--bg:#f5f4f0}
*{box-sizing:border-box;margin:0}
body{font-family:system-ui,-apple-system,sans-serif;background:var(--bg);color:#222;font-size:13px}
.top{display:flex;align-items:center;gap:14px;background:var(--white);padding:14px 22px;border-bottom:1px solid var(--line);position:sticky;top:0;z-index:5}
.top h1{font-size:17px;font-weight:600}
.top .sub{font-size:11.5px;color:var(--sub)}
.btn{padding:7px 16px;border-radius:8px;border:none;cursor:pointer;font-size:12.5px;text-decoration:none;display:inline-block}
.btn-p{background:var(--brand);color:var(--white)}.btn-g{background:#eef0ec;color:#444}
.wrap{padding:14px 22px;max-width:1300px;margin:0 auto}
.cards{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:14px}
.card{background:var(--white);border:1px solid var(--line);border-radius:12px;padding:14px 16px}
.card .n{font-size:22px;font-weight:700;color:var(--brand)}
.card .t{font-size:11.5px;color:var(--sub);margin-top:3px}
.panel{background:var(--white);border:1px solid var(--line);border-radius:12px;padding:16px 18px}
.bar{display:flex;gap:8px;margin-bottom:12px;align-items:center}
.bar input{flex:1;max-width:320px;padding:7px 11px;border:1px solid var(--line);border-radius:8px;font-size:12.5px;outline:none}
table{width:100%;border-collapse:collapse;font-size:12.5px}
th{background:#F6F5F1;text-align:left;padding:8px 10px;font-weight:500;color:var(--gray-4);white-space:nowrap}
td{padding:8px 10px;border-top:1px solid #F0EFEC;word-break:break-all}
.tag{display:inline-block;padding:1px 9px;border-radius:8px;font-size:10.5px;background:#E1F5EE;color:var(--brand)}
.tag.off{background:#FBEAEA;color:var(--red-2)}
.mono{font-family:Consolas,monospace;font-size:11.5px;color:var(--brand2)}
.op{color:var(--red-2);cursor:pointer;border:none;background:none;font-size:12px;margin-left:8px}
.op.on{color:var(--brand)}
.empty{text-align:center;padding:36px 0;color:var(--warm-gray);font-size:12.5px}
.hint{font-size:11px;color:var(--warm-gray);margin-top:10px}
</style>
</head>
<body>
<div class="top">
  <h1>🧠 语音记忆</h1>
  <span class="sub">语音助手学到的「口语词 → 目标」映射 · 对了就记住 · 可纠错</span>
  <span style="flex:1"></span>
  <button class="btn btn-g" onclick="location.href='/'">← 返回工作台</button>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="c-total">-</div><div class="t">总记忆条数</div></div>
    <div class="card"><div class="n" id="c-active">-</div><div class="t">有效记忆</div></div>
    <div class="card"><div class="n" id="c-hits">-</div><div class="t">累计命中次数</div></div>
    <div class="card"><div class="n" id="c-learn">🧠</div><div class="t">说一遍 → 记住 · 说"不对" → 纠正</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <input id="kw" placeholder="搜索口语词 / 目标名 / URL…" onkeydown="if(event.key==='Enter')load()">
      <button class="btn btn-g" onclick="load()">🔍 搜索</button>
      <button class="btn btn-g" onclick="document.getElementById('kw').value='';load()">清空</button>
      <span style="flex:1"></span>
      <button class="btn btn-g" onclick="load()">🔄 刷新</button>
    </div>
    <table>
      <thead><tr><th>口语词</th><th>目标名</th><th>目标 URL</th><th>命中</th><th>最近命中</th><th>状态</th><th>操作</th></tr></thead>
      <tbody id="rows"><tr><td colspan="7" class="empty">加载中…</td></tr></tbody>
    </table>
    <div class="hint">💡 学习机制：语音打开功能成功 → 自动记住口语词与目标的配对；说「不对 / 不是这个」→ 自动停用该记忆，下次重新学习。</div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function load(){
  var kw=document.getElementById('kw').value.trim();
  fetch('/api/voice-memory'+(kw?'?kw='+encodeURIComponent(kw):'')).then(function(r){return r.json();}).then(function(j){
    if(!j||!j.ok){ toast('加载失败'); return; }
    if(j.stat){
      document.getElementById('c-total').textContent=j.stat.total||0;
      document.getElementById('c-active').textContent=j.stat.active||0;
      document.getElementById('c-hits').textContent=j.stat.hits||0;
    }
    var tb=document.getElementById('rows');
    if(!j.rows||!j.rows.length){ tb.innerHTML='<tr><td colspan="7" class="empty">还没有学到的语音记忆——说「打开报表中心」等指令，成功后自动记住。</td></tr>'; return; }
    tb.innerHTML=j.rows.map(function(r){
      var on=r.status===1;
      return '<tr>'
        +'<td><b>'+esc(r.phrase)+'</b></td>'
        +'<td>'+esc(r.target_name||'')+'</td>'
        +'<td class="mono">'+esc(r.target_url||'')+'</td>'
        +'<td>'+r.hit_count+'</td>'
        +'<td>'+esc((r.last_hit||'').slice(5,16))+'</td>'
        +'<td><span class="tag'+(on?'':' off')+'">'+(on?'✅ 有效':'⏸ 已停用')+'</span></td>'
        +'<td>'+(on?'<button class="op" onclick="toggle('+r.id+',0)">停用</button>':'<button class="op on" onclick="toggle('+r.id+',1)">启用</button>')
        +'<button class="op" onclick="del('+r.id+')">删除</button></td>'
        +'</tr>';
    }).join('');
  }).catch(function(){ toast('网络错误'); });
}
function toggle(id,st){ fetch('/api/voice-memory/toggle',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,status:st})}).then(function(r){return r.json();}).then(function(j){ if(j.ok){toast(st?'✅ 已启用':'⏸ 已停用'); load();} else toast(j.error||'操作失败'); }); }
function del(id){ if(!confirm('删除这条记忆？删除后需重新学习。')) return; fetch('/api/voice-memory/delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})}).then(function(r){return r.json();}).then(function(j){ if(j.ok){toast('🗑 已删除'); load();} else toast(j.error||'删除失败'); }); }
load();
</script>
</body>
</html>
