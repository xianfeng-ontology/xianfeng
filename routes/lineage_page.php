<?php

/* ---------------- 系统配置中心页（旧） -------------- *//* ---------------- 系统配置中心页（旧） -------------- */
/* 已升级为上面的可写 Tab 表单版 */
/* ---------------- 数据血缘页 ---------------- */
if ($method === 'GET' && $path === '/lineage') {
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
    <title>数据血缘 · 鲜锋</title>
    <link rel="stylesheet" href="/assets/lineage-page.css?v=20260818">
    </head>
    <body>
    <div class="head">
      <h1>🔗 数据血缘图谱</h1>
      <span>谁→改了什么→影响了什么 · 跨平台溯源（配方→物料→成本 / 申请→订单→入库）</span>
    </div>
    <div class="card">
      <h3>按对象查血缘</h3>
      <div class="row">
        <input type="text" id="q-type" placeholder="对象类型 recipe/material/po" value="recipe">
        <input type="text" id="q-id" placeholder="对象 ID（如 7）">
        <button class="btn-p" id="btn-query">查上下游</button>
        <button class="btn-w" id="btn-supervise" title="AI 督办：扫描超时未办事项">⏰ 一键督办</button>
      </div>
      <div id="q-result" style="margin-top:10px"></div>
    </div>
    <div class="card">
      <h3>最近血缘（谁影响了谁）</h3>
      <div id="recent"></div>
    </div>
    <script>
    function $(id){ return document.getElementById(id); }
    function renderTable(rows, title){
      if (!rows.length) return '<div class="hint">无记录</div>';
      return '<h3 style="font-size:13px">' + title + '</h3><table><tr><th>时间</th><th>引擎</th><th>关系</th><th>对象</th><th>操作人</th></tr>' +
        rows.map(function(r){
          return '<tr><td style="font-size:11px">'+(r.created_at||'')+'</td><td>'+(r.engine==='ceyuan'?'策元':(r.engine==='xianfeng'?'工作台':'智味'))+'</td>' +
            '<td><span class="tag rel">'+esc(r.relation)+'</span></td>' +
            '<td>'+esc(r.from_type)+':'+esc(r.from_name||r.from_id)+' <b>→</b> '+esc(r.to_type)+':'+esc(r.to_name||r.to_id)+'</td>' +
            '<td>'+esc(r.operator||'')+'</td></tr>';
        }).join('') + '</table>';
    }
    function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
    $('btn-query').addEventListener('click', async function(){
      var type = $('q-type').value.trim(), id = $('q-id').value.trim();
      if (!type || !id) { toast('请填写对象类型和 ID'); return; }
      var j = await (await fetch('/api/lineage/query?type='+encodeURIComponent(type)+'&id='+encodeURIComponent(id))).json();
      $('q-result').innerHTML = '<div class="chain"><span class="node">☝ 上游（谁产生了我）</span></div>' + renderTable(j.upstream||[], '上游：影响这个对象的人/系统') +
        '<div style="height:10px"></div>' + renderTable(j.downstream||[], '下游：这个对象影响了谁');
    });
    $('btn-supervise').addEventListener('click', async function(){
      this.textContent = '⏳ 扫描中…';
      var r = await (await fetch('/api/supervise/scan', {method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})).json();
      this.textContent = '⏰ 一键督办';
      toast('督办完成：扫描 ' + (r.scanned||0) + ' 条逾期，生成 ' + (r.supervised||0) + ' 条督办消息（鲜锋信 ⏰）');
    });
    async function loadRecent(){
      var j = await (await fetch('/api/lineage/recent')).json();
      $('recent').innerHTML = renderTable(j.lineage||[], '');
    }
    loadRecent();
    </script>
    </body></html>
    <?php
    exit;
}