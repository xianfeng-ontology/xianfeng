<?php

/* ---------------- 沙箱与变更页 ---------------- */
if ($method === 'GET' && $path === '/sandbox') {
    $me = currentUser();
    if (!$me) {
        redirect('/login');
    }
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>沙箱与变更 · 鲜锋</title>
    <link rel="stylesheet" href="/assets/sandbox-page.css?v=20260818">
    </head>
    <body>
    <div class="head">
      <h1>🧪 沙箱与变更管道</h1>
      <span>开发 → 测试（沙箱）→ 模拟验证 → 转正 · 隔离铁律：绝不污染正式 · 异常可回滚</span>
    </div>
    <div class="flow">
      <span class="s on">① dev 生成变更包（必带回滚 SQL）</span><span class="s on">② 应用测试沙箱（生产克隆）</span>
      <span class="s on">③ 模拟验证</span><span class="s on">④ 转正（先备份生产）</span><span class="s">⑤ 回滚（逆SQL/快照）</span>
    </div>

    <div class="envbar">
      <div class="env prod"><b>🏭 生产（正式）</b>data/zhiwei.db · data/ceyuan.db —— 只经"转正"变更，先备份后应用</div>
      <div class="env"><b>🧪 测试沙箱</b>data/sandbox/—— 生产克隆，验证变更包；绝不碰生产</div>
      <div class="env"><b>💾 快照</b>data/backups/—— 每次转正前自动备份，回滚兜底</div>
    </div>

    <div class="card">
      <h3>生成变更包（开发）</h3>
      <div class="row" style="margin-bottom:8px">
        <input type="text" id="cp-name" placeholder="变更包名称（如：原料表加 供应商字段）">
        <select id="cp-engine"><option value="zhiwei">智味</option><option value="ceyuan">策元</option></select>
        <button class="btn-p" id="btn-cp-create">生成变更包</button>
      </div>
      <div class="hint">前向 SQL（应用）</div>
      <textarea id="cp-fwd" placeholder="ALTER TABLE materials ADD COLUMN supplier VARCHAR(80);&#10;UPDATE materials SET supplier='SAP' WHERE code LIKE 'MAT-%';"></textarea>
      <div class="hint">回滚 SQL（底线：任何变更必须可回滚）</div>
      <textarea id="cp-rbk" placeholder="ALTER TABLE materials DROP COLUMN supplier;"></textarea>
      <div class="hint">变更说明（可选）</div>
      <input type="text" id="cp-desc" style="width:100%" placeholder="这次变更解决什么问题？">
    </div>

    <div class="card">
      <h3>变更包台账</h3>
      <div id="cp-list"></div>
    </div>

    <script>
    function $(id){ return document.getElementById(id); }
    async function jpost(url, data) { var r = await fetch(url, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data||{})}); return r.json(); }
    $('btn-cp-create').addEventListener('click', async function(){
      var r = await jpost('/api/sandbox/create', { name:$('cp-name').value.trim(), engine:$('cp-engine').value, forward:$('cp-fwd').value, rollback:$('cp-rbk').value, description:$('cp-desc').value.trim() });
      if (r.ok) { toast('变更包已生成（dev），下一步：应用测试沙箱'); $('cp-name').value=''; $('cp-fwd').value=''; $('cp-rbk').value=''; $('cp-desc').value=''; }
      else toast(r.error||'生成失败');
      loadList();
    });
    var STATUS_TEXT = { dev:'开发中', tested:'测试通过', verified:'模拟验证', promoted:'已转正', rolled_back:'已回滚' };
    async function loadList(){
      var j = await (await fetch('/api/sandbox/packages')).json();
      var rows = (j.packages||[]).map(function(p){
        var actions = '';
        if (p.status==='dev') actions += '<button class="btn-g btn-act" data-act="apply-test" data-id="'+p.id+'">② 应用测试沙箱</button>';
        if (p.status==='tested') actions += '<button class="btn-w btn-act" data-act="verify" data-id="'+p.id+'">③ 模拟验证</button>';
        if (p.status==='verified') actions += '<button class="btn-p btn-act" data-act="promote" data-id="'+p.id+'" title="先备份生产再应用">④ 转正</button>';
        if (p.status==='promoted') actions += '<button class="btn-r btn-act" data-act="rollback" data-id="'+p.id+'" title="执行回滚 SQL">↩ 回滚</button>';
        return '<tr><td>#'+p.id+'</td><td>'+(p.name||'')+'</td><td>'+(p.target_engine==='ceyuan'?'策元':'智味')+'</td>' +
          '<td><span class="tag '+p.status+'">'+(STATUS_TEXT[p.status]||p.status)+'</span></td>' +
          '<td style="font-size:11px">'+(p.backup_file?p.backup_file.replace('D:/wnmp/WWW/xianfeng/',''):'—')+'</td>' +
          '<td style="font-size:11.5px">'+(p.created_by||'')+(p.promoted_at?' · '+p.promoted_at:'')+'</td><td>'+actions+'</td></tr>';
      }).join('');
      $('cp-list').innerHTML = '<table><tr><th>ID</th><th>名称</th><th>引擎</th><th>状态</th><th>快照</th><th>创建/转正</th><th>操作</th></tr>' + rows + '</table>';
      document.querySelectorAll('.btn-act').forEach(function(b){ b.addEventListener('click', async function(){
        var act = b.getAttribute('data-act'), id = +b.getAttribute('data-id');
        var confirmMsg = act==='promote' ? '转正将：①备份生产快照 ②应用变更到正式库。确认转正？' : (act==='rollback' ? '将执行回滚 SQL 撤销此变更。确认？' : '');
        if (confirmMsg && !confirm(confirmMsg)) return;
        b.textContent = '⏳…'; b.disabled = true;
        var r = await jpost('/api/sandbox/' + (act==='apply-test'?'apply-test':act), { id: id });
        b.textContent = { 'apply-test':'② 应用测试沙箱', verify:'③ 模拟验证', promote:'④ 转正', rollback:'↩ 回滚' }[act];
        b.disabled = false;
        toast(r.ok ? (r.message||'成功') : (r.error||'失败'));
        loadList();
      });});
    }
    loadList();
    </script>
    </body></html>
    <?php
    exit;
}