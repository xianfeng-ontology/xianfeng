<?php
/* ---------------- 统一查询面板页（/sql：三平台只读查询 · 超越 plmsys） ---------------- */
if ($method === 'GET' && $path === '/sql') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>数据查询 · 鲜锋工作台</title>
    <link rel="stylesheet" href="/assets/sql-page.css?v=20260818"></head><body>
    <div class="side">
      <h3>🔍 数据查询</h3>
      <select id="db" onchange="loadTables()">
        <option value="zhiwei">研发 · 智味</option>
        <option value="ceyuan">本体 · 策元</option>
        <option value="xianfeng">工作台 · portal</option>
      </select>
      <input id="q" placeholder="搜索数据表…" oninput="filterTables()">
      <div id="tcount" class="meta"></div>
      <div class="tbls" id="tbls"></div>
    </div>
    <div class="main">
      <div class="bar">
        <button class="b-pri" onclick="run()">▶ 执行</button>
        <span style="font-size:11px;color:var(--sub)">Ctrl+Enter</span>
        <button onclick="beautify()">美化</button>
        <button onclick="clearSql()">清空</button>
        <span class="hist" style="position:relative"><button onclick="toggleHist()">📚 历史</button><div class="hist-list" id="hist" style="display:none"></div></span>
        <button onclick="exportCsv()">⬇ CSV</button>
        <span style="margin-left:auto;font-size:11px;color:var(--sub)">🔒 只读 · 行级安全 · 审计留痕</span>
      </div>
      <textarea id="sql" spellcheck="false" placeholder="SELECT * FROM recipes LIMIT 100;" onkeydown="if(event.ctrlKey&&event.key==='Enter'){run();}"></textarea>
      <div class="meta" id="meta"></div>
      <div class="err" id="err"></div>
      <div class="wrap"><table><thead id="th"></thead><tbody id="tb"></tbody></table></div>
    </div>
    <script>
    var DB = 'zhiwei';
    var lastCols = [], lastRows = [];
    function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
    function ep(engine,path,payload){return fetch('/api/engine-proxy',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({engine:engine,path:path,payload:payload||{}})}).then(function(r){return r.json();});}
    function loadTables(){
      DB = document.getElementById('db').value;
      var p = DB==='xianfeng' ? fetch('/api/apps').then(function(){return {ok:true,tables:[]};}) : ep(DB,'/api/v1/db/tables',{});
      p.then(function(j){
        if(!j.ok){document.getElementById('tbls').innerHTML='<div style="color:var(--red-2)">'+esc(j.error&&j.error.message||'加载失败')+'</div>';return;}
        var ts = DB==='xianfeng' ? [] : (j.tables||[]);
        if(DB==='xianfeng'){ ts = [{name:'portal_apps',rows:null},{name:'portal_users',rows:null},{name:'orgs',rows:null},{name:'org_roles',rows:null},{name:'user_orgs',rows:null},{name:'messages',rows:null},{name:'notifications',rows:null},{name:'report_defs',rows:null},{name:'actions',rows:null},{name:'data_lineage',rows:null},{name:'dispatch_tasks',rows:null},{name:'sys_logs',rows:null}]; }
        document.getElementById('tcount').textContent = (j.count||ts.length)+' 张表';
        renderTables(ts);
      });
    }
    var allTables=[];
    function renderTables(ts){
      allTables=ts;
      var groups={};
      ts.forEach(function(t){var k=t.name.split('_')[0].toUpperCase();(groups[k]=groups[k]||[]).push(t);});
      var html='';
      Object.keys(groups).sort().forEach(function(k){html+='<div class="g">'+esc(k)+' ('+groups[k].length+')</div>';groups[k].forEach(function(t){html+='<div class="t" onclick="pick(\''+esc(t.name)+'\')"><b>'+esc(t.name)+'</b>'+(t.rows!=null?'<span>'+t.rows+'</span>':'')+'</div>';});});
      document.getElementById('tbls').innerHTML=html;
    }
    function filterTables(){var v=document.getElementById('q').value.toLowerCase();renderTables(allTables.filter(function(t){return t.name.toLowerCase().includes(v);}));}
    function pick(t){
      document.getElementById('sql').value='SELECT * FROM '+t+' LIMIT 100;';
      ep(DB,'/api/v1/db/schema',{table:t}).then(function(j){if(j.ok){document.getElementById('meta').textContent='表结构 '+t+' · '+j.rows+' 行 · 字段: '+j.columns.map(function(c){return c.name;}).join(', ');}});
      run();
    }
    function run(){
      var sql=document.getElementById('sql').value.trim();
      if(!sql){return;}
      document.getElementById('err').textContent='';
      var p = DB==='xianfeng'
        ? fetch('/api/sql/local',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({sql:sql})}).then(function(r){return r.json();})
        : ep(DB,'/api/v1/db/query',{sql:sql});
      p.then(function(j){
        if(!j.ok){document.getElementById('err').textContent=(j.error&&j.error.message)||'查询失败';return;}
        lastCols=j.columns||[];lastRows=j.rows||[];
        document.getElementById('meta').textContent='✔ '+j.count+' 行'+(j.ms!=null?' · '+j.ms+'ms':'');
        document.getElementById('th').innerHTML='<tr>'+lastCols.map(function(c){return '<th>'+esc(c)+'</th>';}).join('')+'</tr>';
        document.getElementById('tb').innerHTML=lastRows.map(function(r){return '<tr>'+r.map(function(v){return '<td>'+esc(v)+'</td>';}).join('')+'</tr>';}).join('');
        // 历史（localStorage 100 条去重）
        var h=JSON.parse(localStorage.getItem('sql_hist')||'[]');
        if(h[0]!==sql){h.unshift(sql);if(h.length>100)h.length=100;localStorage.setItem('sql_hist',JSON.stringify(h));renderHist();}
      });
    }
    function beautify(){
      var s=document.getElementById('sql').value;
      s=s.replace(/\b(select|from|where|join|left join|right join|inner join|group by|order by|limit|and|or|on|as|insert|update|delete|values|set)\b/gi,function(m){return m.toUpperCase();});
      document.getElementById('sql').value=s;
    }
    function clearSql(){document.getElementById('sql').value='';}
    function toggleHist(){var h=document.getElementById('hist');h.style.display=h.style.display==='none'?'block':'none';renderHist();}
    function renderHist(){var h=JSON.parse(localStorage.getItem('sql_hist')||'[]');document.getElementById('hist').innerHTML=h.map(function(s){return '<div onclick="useHist(this)">'+esc(s)+'</div>';}).join('');}
    function useHist(el){document.getElementById('sql').value=el.textContent;document.getElementById('hist').style.display='none';}
    function exportCsv(){
      if(!lastCols.length){return;}
      var csv='\ufeff'+lastCols.join(',')+'\n'+lastRows.map(function(r){return r.map(function(v){return '"'+String(v==null?'':v).replace(/"/g,'""')+'"';}).join(',');}).join('\n');
      var a=document.createElement('a');a.href='data:text/csv;charset=utf-8,'+encodeURIComponent(csv);a.download='query_'+Date.now()+'.csv';a.click();
    }
    loadTables();
    </script></body></html>
    <?php
    exit;
}
