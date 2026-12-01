<?php
/* ---------------- 报表工坊页 ---------------- */
if ($method === 'GET' && $path === '/reports') {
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
    <title>报表工坊 · 鲜锋</title>
    <link rel="stylesheet" href="/assets/reportstudio-page.css?v=20260818">
    <!-- AG Grid CSS 本地化（离线可用 · 2026-09-16 掘其用修：原走 unpkg 外网，离线必挂） -->
    <link rel="stylesheet" href="/assets/ag-grid/ag-grid.min.css?v=<?= @filemtime(__DIR__ . '/../assets/ag-grid/ag-grid.min.css') ?: '20260812' ?>">
    <link rel="stylesheet" href="/assets/ag-grid/ag-theme-alpine.min.css?v=<?= @filemtime(__DIR__ . '/../assets/ag-grid/ag-theme-alpine.min.css') ?: '20260812' ?>">
    </head>
    <body>
    <div class="head">
      <h1>📊 报表工坊</h1>
      <span>SQL 定义驱动 · 不写代码 · AI 生成 · 只读白名单 · 可发布 API</span>
    </div>

    <div class="card">
      <h3>查询器（只读 SELECT · 服务端执行 · SQL 不暴露）</h3>
      <div class="row" style="margin-bottom:8px">
        <select id="q-engine"><option value="zhiwei">智味库</option><option value="ceyuan">策元库</option><option value="xianfeng">工作台库</option></select>
        <input type="text" id="ai-nl" style="flex:1;min-width:260px" placeholder="🤖 用自然语言描述：如「配方用了哪些原料」">
        <button class="btn-p" id="btn-ai">AI 生成 SQL</button>
        <button class="btn-g" id="btn-run">▶ 执行</button>
      </div>
      <textarea id="q-sql" placeholder="SELECT code, name, stock FROM materials ORDER BY stock ASC LIMIT 100;"></textarea>
      <div class="hint">只读白名单：仅 SELECT/WITH，禁写语句（insert/update/delete/drop…）· 结果最多 1000 行 <span id="rep-count"></span></div>
      <div id="gridWrap" class="ag-theme-alpine" style="margin-top:10px"></div>
      <div id="col-cfg" style="margin-top:10px"></div>
      <div style="margin-top:12px;border-top:1px solid var(--line);padding-top:10px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
          <b style="font-size:13px">🎛 报表能力（AG Grid 超级可配置）</b>
          <span style="font-size:11px;color:var(--sub)">分页 · 状态栏合计 · 分组 · 聚合 · 透视 · 图表 · 导出 — 参数收敛为常用配置</span>
          <button class="btn-g" style="margin-left:auto;padding:4px 12px;border:none;border-radius:8px;cursor:pointer;font-size:11.5px" onclick="document.getElementById('rep-cap').style.display=document.getElementById('rep-cap').style.display==='none'?'block':'none'">⚙ 展开/收起</button>
        </div>
        <div id="rep-cap"></div>
      </div>
      <div class="row" style="margin-top:10px">
        <input type="text" id="rep-name" placeholder="报表名称（保存后成为定义，可发布 API）" style="flex:1">
        <button class="btn-p" id="btn-save">💾 保存报表定义</button>
      </div>
    </div>

    <div class="card">
      <h3>报表台账（定义驱动 · 可发布只读 API）</h3>
      <div id="rep-list"></div>
    </div>

    <script src="/assets/ag-grid-enterprise.min.js"></script>
<script>if(window.agGrid&&agGrid.LicenseManager){agGrid.LicenseManager.setLicenseKey('[30.2]QHhpYW5mZW5n_NDA4OTk3NDM5OTAwMA==86bf8b03d5fbd9f110354dcd6b238bc2');}</script>
<script>if(window.agGrid&&agGrid.ModuleRegistry){var ms=[];if(agGrid.AllModule){ms.push(agGrid.AllModule);}else{var MK=["AllCommunityModule","AllEnterpriseModule","MasterDetailModule","RowGroupingModule","RangeSelectionModule","ExcelExportModule","SetFilterModule","GridChartsModule","RichSelectModule","SideBarModule","MenuModule","ClipboardModule"];MK.forEach(function(m){if(agGrid[m])ms.push(agGrid[m]);});}if(ms.length)agGrid.ModuleRegistry.registerModules(ms);}</script>
<script src="/assets/ag-grid-zh.js"></script>
<script src="/assets/report-cap.js"></script>
<script src="/assets/report-cap.js"></script>

    <script>
    function $(id){ return document.getElementById(id); }
    function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
    var gridApi = null, lastCols = [], lastRows = [];
    var _zh = window.AG_ZH_LOCALE || {};
    var localeText = Object.assign({}, _zh, { copy:'复制', ctrlC:'Ctrl+C', copyWithHeaders:'复制带标题', export:'导出', csvExport:'导出 CSV', excelExport:'导出 Excel', groupBy:'按分组：', columns:'列', filters:'筛选器', pivotMode:'透视模式', groups:'行组', values:'值', rowGroupColumnsEmptyMessage:'拖到此处设置行组', valueColumnsEmptyMessage:'拖到此处聚合', pivots:'列标签', pivotColumnsEmptyMessage:'拖到此处设列标签', autosizeThiscolumn:'自动调整此列', autosizeAllColumns:'自动调整所有列' });
    function renderGrid(cols, rows){
      lastCols = cols || []; lastRows = rows || [];
      var colDefs = cols.map(function(c){
        var def = { headerName: c.header || c.field, field: c.field, minWidth: 90, sortable: true, resizable: true, filter: true, flex: 1 };
        if (c.type === 'number') { def.filter = 'agNumberColumnFilter'; }
        if (c.type === 'date') { def.filter = 'agDateColumnFilter'; }
        if (c.group) { def.rowGroup = true; }
        if (c.agg) { def.aggFunc = c.agg; }
        return def;
      });
      if (gridApi) { gridApi.destroy(); }
      var gopts = {
        columnDefs: colDefs, rowData: rows, localeText: localeText,
        defaultColDef: { flex: 1, minWidth: 90, sortable: true, resizable: true, filter: true, enableRowGroup: true, enableValue: true, enablePivot: true },
        sideBar: true, groupDisplayType: 'multipleColumns', animateRows: true,
        enableRangeSelection: true, rowSelection: 'multiple',
      };
      // 🎛 应用报表能力配置（ReportCap 参数收敛）
      var capEl = $('rep-cap');
      if (capEl && capEl._cfg && window.ReportCap) { ReportCap.apply(gopts, capEl._cfg, colDefs); }
      new agGrid.Grid($('gridWrap'), gopts);
      gridApi = gopts.api;
      if (gridApi) { gridApi.sizeColumnsToFit(); }
      renderColCfg();
    }
    /* 🎛 报表能力面板初始化（默认配置 + 变更收集） */
    (function(){
      var el = $('rep-cap');
      if (el && window.ReportCap) {
        ReportCap.render(el, {});
        el._cfg = ReportCap.collect(el);
        el.addEventListener('change', function(){ el._cfg = ReportCap.collect(el); });
      }
    })();
    function renderColCfg(){
      var html = '<b style="font-size:12.5px">列配置（表头/类型/分组/聚合——保存后成为定义）</b>';
      lastCols.forEach(function(c, i){
        html += '<div class="col-cfg"><span style="width:110px">' + esc(c.field) + '</span>' +
          '<input type="text" value="' + esc(c.header) + '" data-i="' + i + '" data-k="header" placeholder="表头">' +
          '<select data-i="' + i + '" data-k="type"><option value="text"' + (c.type==='text'?' selected':'') + '>文本</option><option value="number"' + (c.type==='number'?' selected':'') + '>数字</option><option value="date"' + (c.type==='date'?' selected':'') + '>日期</option></select>' +
          '<label><input type="checkbox" data-i="' + i + '" data-k="group"' + (c.group?' checked':'') + '> 分组</label>' +
          '<select data-i="' + i + '" data-k="agg"><option value="">—</option><option value="sum"' + (c.agg==='sum'?' selected':'') + '>合计</option><option value="avg"' + (c.agg==='avg'?' selected':'') + '>均值</option><option value="count"' + (c.agg==='count'?' selected':'') + '>计数</option></select></div>';
      });
      $('col-cfg').innerHTML = html || '<div class="hint">执行查询后自动生成列配置</div>';
      $('col-cfg').querySelectorAll('input[data-k]').forEach(function(el){ el.addEventListener('change', function(){
        var i = +el.getAttribute('data-i'), k = el.getAttribute('data-k'), v = el.type === 'checkbox' ? el.checked : el.value;
        lastCols[i][k] = v;
      });});
      $('col-cfg').querySelectorAll('select[data-k]').forEach(function(el){ el.addEventListener('change', function(){
        var i = +el.getAttribute('data-i'), k = el.getAttribute('data-k');
        lastCols[i][k] = el.value;
      });});
    }
    async function jpost(url, data){ var r = await fetch(url, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data||{})}); return r.json(); }
    $('btn-run').addEventListener('click', async function(){
      var j = await jpost('/api/reports/execute', { sql: $('q-sql').value, engine: $('q-engine').value });
      if (!j.ok) { toast(j.error||'执行失败'); return; }
      var rc = $('rep-count'); if (rc) rc.textContent = '共 ' + j.count + ' 行（展示前 ' + j.rows.length + ' 行）';  /* 🔒 F5 修复 2026-09-16 掘其用：原 $('rep-count') 元素不存在 → TypeError → renderGrid 从不执行 ⇒ 补元素 + 空值守卫 */
      renderGrid(j.columns, j.rows);
      toast('查询完成：' + j.count + ' 行（展示前 ' + j.rows.length + ' 行）');
    });
    $('btn-ai').addEventListener('click', async function(){
      var nl = $('ai-nl').value.trim();
      if (!nl) { toast('请描述你想查什么'); return; }
      this.textContent = '⏳ AI 生成中…';
      var j = await jpost('/api/reports/ai-generate', { natural: nl });
      this.textContent = 'AI 生成 SQL';
      if (!j.ok) { toast(j.error||'生成失败'); return; }
      $('q-sql').value = j.sql;
      $('btn-run').click();
    });
    $('btn-save').addEventListener('click', async function(){
      var name = $('rep-name').value.trim();
      if (!name) { toast('请填写报表名称'); return; }
      var capEl = $('rep-cap');
      var agOpts = (capEl && capEl._cfg) ? capEl._cfg : {};
      var j = await jpost('/api/reports/save', { name: name, sql: $('q-sql').value, engine: $('q-engine').value, columns: lastCols, description: $('ai-nl').value, ag_opts: agOpts });
      if (j.ok) { toast('报表已保存 #' + j.id + '（能力配置已存）'); $('rep-name').value=''; loadList(); } else toast(j.error||'保存失败');
    });
    async function loadList(){
      var j = await (await fetch('/api/reports/list')).json();
      var rows = (j.reports||[]).map(function(r){
        return '<tr><td>#'+r.id+'</td><td>'+esc(r.name)+'</td><td>'+r.engine+'</td>' +
          '<td><span class="tag '+r.status+'">'+(r.status==='published'?'已发布':'草稿')+'</span></td>' +
          '<td style="font-size:11px">'+(r.published_api||'—')+'</td><td style="font-size:11.5px">'+(r.created_by||'')+'</td>' +
          '<td><button class="btn-g rp-run" data-id="'+r.id+'">运行</button> ' +
          (r.status==='draft' ? '<button class="btn-w rp-pub" data-id="'+r.id+'">发布 API</button> ' : '') +
          '<button class="btn-r rp-del" data-id="'+r.id+'">删除</button></td></tr>';
      }).join('');
      $('rep-list').innerHTML = '<table><tr><th>ID</th><th>名称</th><th>库</th><th>状态</th><th>发布 API</th><th>创建</th><th>操作</th></tr>' + rows + '</table>';
      document.querySelectorAll('.rp-run').forEach(function(b){ b.addEventListener('click', async function(){
        var j = await jpost('/api/reports/run', { id: +b.getAttribute('data-id') });
        if (!j.ok) { toast(j.error||'失败'); return; }
        $('q-sql').value = ''; $('q-engine').value = j.report.engine;
        renderGrid(j.columns, j.rows);
        toast('报表「' + j.report.name + '」：' + j.count + ' 行');
      });});
      document.querySelectorAll('.rp-pub').forEach(function(b){ b.addEventListener('click', async function(){
        var j = await jpost('/api/reports/publish', { id: +b.getAttribute('data-id') });
        toast(j.ok ? ('已发布只读 API：' + j.api + '（引擎签名可调）') : (j.error||'失败'));
        loadList();
      });});
      document.querySelectorAll('.rp-del').forEach(function(b){ b.addEventListener('click', async function(){
        if (!confirm('删除报表定义？数据不受影响')) return;
        await jpost('/api/reports/delete', { id: +b.getAttribute('data-id') });
        loadList();
      });});
    }
    loadList();
    </script>
    </body></html>
    <?php
    exit;
}
