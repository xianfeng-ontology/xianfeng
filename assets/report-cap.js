/* ============================================================
 * 🎛 报表能力面板（AG Grid 30.2 超级可配置 · 鲜锋工作台）
 * 把 AG Grid 几百个参数收敛为 6 组直观配置，每个有默认值（约定优先）
 * 用法：
 *   1) 渲染面板：reportCapPanel(containerEl, opts)  → 返回当前配置
 *   2) 读取配置：reportCapCollect()                 → 配置 JSON
 *   3) 应用配置：reportCapApply(gridOpts, cfg)      → 注入 AG Grid options
 * 配置项默认值即"常用最优"，用户按需调整（参数太多 → 只露常用）
 * ============================================================ */
var ReportCap = (function () {
  var DEFAULTS = {
    base: { pagination: 1, pageSize: 25, statusBar: ['count', 'sum', 'avg'], rowSelect: 'multiple', cellSelect: 1, quickFilter: 1, inlineEdit: 0, saveOnEdit: 0, drillUrl: '', refreshSec: 0, flashOnRefresh: 1, autoFill: 0 },
    display: { theme: 'alpine', autoSize: 1, zebra: 0, rowHeight: 28, domLayout: 'auto', maxRows: 20, showRowNumbers: 0, wrapText: 0, gridLines: 1 },
    group: { groupCols: [], groupTotalRow: 1, groupExpand: 'all' },
    agg: { aggMode: 'sum', aggCols: [] },
    pivot: { pivotMode: 0 },
    export: { csv: 1, excel: 1, excelStyle: 1, editableCols: '', print: 0 },
    chart: { chartType: 'none', chartCols: '' },
    master: { masterDetail: 0, detailCols: '', detailView: 'grid', detailTemplate: '' },
    calc: { formulaCols: '' },
    wb: { writeBack: 0, writeTarget: '', writeKey: 'id', writeWhere: '', fieldUpdate: 0, uniqueKey: '' }
  };
  var GRP_DEFS = [
    { g: 'base', k: 'pagination', t: 'sw', label: '分页显示', def: 1 },
    { g: 'base', k: 'pageSize', t: 'num', label: '每页行数', def: 25, min: 5, max: 1000 },
    { g: 'base', k: 'statusBar', t: 'mchk', label: '状态栏合计', opts: [['count', '计数'], ['sum', '合计'], ['avg', '平均'], ['min', '最小'], ['max', '最大']], def: ['count', 'sum', 'avg'] },
    { g: 'base', k: 'rowSelect', t: 'sel', label: '行选择', opts: [['none', '无'], ['single', '单选'], ['multiple', '多选']], def: 'multiple' },
    { g: 'base', k: 'cellSelect', t: 'sw', label: '单元格选择（图表/导出用）', def: 1 },
    { g: 'base', k: 'quickFilter', t: 'sw', label: '快速过滤框', def: 1 },
    { g: 'base', k: 'inlineEdit', t: 'sw', label: '行内编辑（点单元格改）', def: 0 },
    { g: 'base', k: 'saveOnEdit', t: 'sw', label: '编辑后保存（实体数据源）', def: 0 },
    { g: 'base', k: 'drillUrl', t: 'text', label: '行点击钻取 URL', def: '', ph: '如 /form.php?id={id} 或 /appframe.php?code=WL&rid={id}' },
    { g: 'base', k: 'refreshSec', t: 'num', label: '自动刷新(秒，0=不刷新)', def: 0, min: 0, max: 3600 },
    { g: 'base', k: 'flashOnRefresh', t: 'sw', label: '刷新变更高亮（闪烁）', def: 1 },
    { g: 'base', k: 'autoFill', t: 'sw', label: '自动填充句柄（30.2 UMD 暂不支持）', def: 0 },
    { g: 'display', k: 'theme', t: 'sel', label: '主题', opts: [['alpine', 'Alpine 浅色'], ['quartz', 'Quartz 深色']], def: 'alpine' },
    { g: 'display', k: 'autoSize', t: 'sw', label: '自动列宽', def: 1 },
    { g: 'display', k: 'zebra', t: 'sw', label: '斑马纹', def: 0 },
    { g: 'display', k: 'rowHeight', t: 'num', label: '行高(px)', def: 28, min: 20, max: 80 },
    { g: 'display', k: 'showRowNumbers', t: 'sw', label: '显示行号', def: 0 },
    { g: 'display', k: 'wrapText', t: 'sw', label: '自动换行', def: 0 },
    { g: 'display', k: 'gridLines', t: 'sw', label: '网格线', def: 1 },
    { g: 'display', k: 'maxRows', t: 'num', label: '渲染上限(万)', def: 20, min: 1, max: 100, ph: '20万行流畅渲染' },
    { g: 'group', k: 'groupCols', t: 'text', label: '分组列（逗号分隔字段）', def: '', ph: '如 category,spec' },
    { g: 'group', k: 'groupTotalRow', t: 'sel', label: '组内合计行', opts: [['0', '不显示'], ['1', '每组底部'], ['top', '每组顶部']], def: 1 },
    { g: 'group', k: 'groupExpand', t: 'sel', label: '分组展开', opts: [['all', '全部展开'], ['none', '全部收起'], ['first', '仅第一层']], def: 'all' },
    { g: 'agg', k: 'aggMode', t: 'sel', label: '聚合方式', opts: [['sum', '合计'], ['avg', '平均'], ['min', '最小'], ['max', '最大'], ['count', '计数']], def: 'sum' },
    { g: 'agg', k: 'aggCols', t: 'text', label: '聚合列（逗号分隔字段）', def: '', ph: '如 amount,qty' },
    { g: 'pivot', k: 'pivotMode', t: 'sw', label: '透视模式（列标签）', def: 0 },
    { g: 'export', k: 'csv', t: 'sw', label: '导出 CSV', def: 1 },
    { g: 'export', k: 'excel', t: 'sw', label: '导出 Excel', def: 1 },
    { g: 'export', k: 'excelStyle', t: 'sw', label: 'Excel 带样式（表头/边框）', def: 1 },
    { g: 'export', k: 'editableCols', t: 'text', label: 'Excel 模板可填列（其余锁定）', def: '', ph: '如 price,qty,remark —— 下载模板只有这些列可填' },
    { g: 'export', k: 'print', t: 'sw', label: '打印', def: 0 },
    { g: 'chart', k: 'chartType', t: 'sel', label: '集成图表', opts: [['none', '无'], ['bar', '柱状图'], ['line', '折线图'], ['pie', '饼图'], ['scatter', '散点图']], def: 'none' },
    { g: 'chart', k: 'chartCols', t: 'text', label: '图表列（数值列，逗号分隔）', def: '', ph: '如 amount,qty' },
    { g: 'master', k: 'masterDetail', t: 'sw', label: '主从视图（行展开详情）', def: 0 },
    { g: 'master', k: 'detailCols', t: 'text', label: '从视图列（逗号分隔字段）', def: '', ph: '如 code,spec,remark' },
    { g: 'master', k: 'detailView', t: 'sel', label: '从视图样式', opts: [['grid', '子表格'], ['form', '表单字段对'], ['custom', '自定义模板']], def: 'grid' },
    { g: 'master', k: 'detailTemplate', t: 'rt', label: '自定义详情模板（富文本 · 📌插入字段）', def: '', ph: '如 <b>{name}</b> · ¥{price}' },
    { g: 'calc', k: 'formulaCols', t: 'textarea', label: '计算列（每行：列名=表达式）', def: '', ph: '金额={price}*{qty}\n占比=ROUND({amount}/{total}*100,2)\n状态=IF({stock}>0,\"有货\",\"缺货\")' },
    { g: 'fcfg', k: 'fieldCfg', t: 'fcfg', label: '字段级设置（宽度/类型/可编辑/冻结）', def: {} },
    { g: 'wb', k: 'writeBack', t: 'sw', label: '编辑反写（实体自动/视图配目标表）', def: 0 },
    { g: 'wb', k: 'writeTarget', t: 'text', label: '反写目标表（视图/SQL 源）', def: '', ph: '如 materials —— 编辑字段 UPDATE 该表' },
    { g: 'wb', k: 'writeKey', t: 'text', label: '主键字段', def: 'id', ph: '行主键列（默认 id）' },
    { g: 'wb', k: 'writeWhere', t: 'text', label: '反写条件（WHERE，支持{字段}）', def: '', ph: '如 code={code} —— 按关键字更新' },
    { g: 'wb', k: 'fieldUpdate', t: 'sw', label: '字段更新模式（只读→编辑→变色→确认提交）', def: 0 },
    { g: 'wb', k: 'uniqueKey', t: 'text', label: '唯一关键字（查询须含，默认隐藏）', def: '', ph: '如 code —— 更新按此定位' },
  ];
  var GROUPS = [['base', '① 基础'], ['display', '② 显示'], ['group', '③ 分组'], ['agg', '④ 聚合'], ['pivot', '⑤ 透视'], ['export', '⑥ 导出'], ['chart', '⑦ 图表'], ['master', '⑧ 主从'], ['calc', '⑨ 计算列'], ['fcfg', '⑩ 字段设置'], ['wb', '⑪ 编辑反写']];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function deep(m, d) { var o = {}; Object.keys(d).forEach(function (k) { o[k] = (m && m[k] !== undefined) ? m[k] : JSON.parse(JSON.stringify(d[k])); }); return o; }
  function norm(cfg) {
    var out = {};
    GRP_DEFS.forEach(function (g) {
      var k = g.k;
      if (g.t === 'sw') out[k] = cfg && cfg[k] !== undefined ? (cfg[k] === 1 || cfg[k] === '1' ? 1 : 0) : g.def;
      else if (g.t === 'mchk') out[k] = cfg && cfg[k] ? (Array.isArray(cfg[k]) ? cfg[k] : [cfg[k]]) : g.def;
      else out[k] = (cfg && cfg[k] !== undefined && cfg[k] !== null) ? cfg[k] : g.def;
    });
    return out;
  }
  function controlHtml(g) {
    var v = g.def;
    if (g.t === 'sw') return '<label style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;cursor:pointer"><input type="checkbox" data-k="' + g.k + '" ' + (v ? 'checked' : '') + '> ' + esc(g.label) + '</label>';
    if (g.t === 'num') return '<label style="font-size:11.5px">' + esc(g.label) + ' <input type="number" data-k="' + g.k + '" value="' + v + '" min="' + g.min + '" max="' + g.max + '" style="width:64px;padding:3px 6px;border:1px solid var(--line);border-radius:6px;font-size:12px"></label>';
    if (g.t === 'sel') return '<label style="font-size:11.5px">' + esc(g.label) + ' <select data-k="' + g.k + '" style="padding:3px 6px;border:1px solid var(--line);border-radius:6px;font-size:12px">' + g.opts.map(function (o) { return '<option value="' + o[0] + '"' + (String(v) === String(o[0]) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select></label>';
    if (g.t === 'mchk') return '<div style="font-size:11.5px">' + esc(g.label) + '：' + g.opts.map(function (o) { return '<label style="margin-right:8px;cursor:pointer"><input type="checkbox" data-k="' + g.k + '" data-v="' + o[0] + '" ' + (v.indexOf(o[0]) >= 0 ? 'checked' : '') + '> ' + esc(o[1]) + '</label>'; }).join('') + '</div>';
    if (g.t === 'fcfg') {
      return '<div style="font-size:11.5px"><div style="margin-bottom:3px">' + esc(g.label) + ' <span style="color:#B4B2A9;font-size:10.5px">选择实体后按字段配置</span></div>' +
        '<div style="border:1px solid var(--line);border-radius:8px;overflow:auto;max-height:280px">' +
        '<table style="width:100%;border-collapse:collapse;font-size:11.5px;min-width:980px"><thead>' +
        '<tr style="background:#F6F5F1;position:sticky;top:0"><th style="padding:5px 8px;text-align:left;font-weight:600">字段</th><th style="padding:5px 4px">显示</th><th style="padding:5px 4px">宽度</th><th style="padding:5px 4px">类型</th><th style="padding:5px 4px">可编辑</th><th style="padding:5px 4px">冻结</th><th style="padding:5px 4px">对齐</th><th style="padding:5px 4px">颜色</th><th style="padding:5px 4px">背景</th><th style="padding:5px 4px">字号</th><th style="padding:5px 4px">链接</th><th style="padding:5px 4px">HTML</th><th style="padding:5px 4px">反写列</th><th style="padding:5px 4px">汇总</th><th style="padding:5px 4px">敏感</th></tr></thead>' +
        '<tbody class="rp-fcfg-body"></tbody></table></div>' +
        '<div style="color:#B4B2A9;font-size:10.5px;margin-top:2px">宽度留空=自适应 · 冻结=滚动固定 · 链接=点击跳转(支持{字段}) · HTML=值按富文本渲染 · 类型=数字/百分比/货币</div></div>';
    }
    if (g.t === 'textarea') {
      return '<div style="font-size:11.5px"><div style="margin-bottom:3px">' + esc(g.label) + '</div><textarea data-k="' + g.k + '" rows="3" placeholder="' + esc(g.ph || '') + '" style="width:100%;padding:5px 8px;border:1px solid var(--line);border-radius:8px;font-size:11.5px;font-family:Consolas,monospace">' + esc(v) + '</textarea><div style="color:#B4B2A9;font-size:10.5px;margin-top:2px">支持 {字段} 引用 + 函数 SUM/AVG/MAX/MIN/ROUND/IF</div></div>';
    }
    if (g.t === 'rt') {
      var RT = window.RP_RT_STYLE || { btn: 'padding:2px 8px;border:1px solid var(--line);border-radius:6px;background:#fff;font-size:11px;cursor:pointer;line-height:1.6', sel: 'padding:2px 6px;border:1px solid var(--line);border-radius:6px;background:#fff;font-size:11px;cursor:pointer' };
      return '<div style="font-size:11.5px"><div style="margin-bottom:3px">' + esc(g.label) + '</div>' +
        '<div style="border:1px solid var(--line);border-radius:8px;overflow:hidden">' +
        '<div style="display:flex;gap:3px;flex-wrap:wrap;padding:4px 6px;background:#F6F5F1;border-bottom:1px solid var(--line);align-items:center">' +
        '<button type="button" onclick="document.execCommand(\'bold\');this.closest(\'.rp-rt\').querySelector(\'.rp-rt-ed\').focus()" style="' + RT.btn + '"><b>B</b></button>' +
        '<button type="button" onclick="document.execCommand(\'italic\');this.closest(\'.rp-rt\').querySelector(\'.rp-rt-ed\').focus()" style="' + RT.btn + '"><i>I</i></button>' +
        '<button type="button" onclick="document.execCommand(\'underline\');this.closest(\'.rp-rt\').querySelector(\'.rp-rt-ed\').focus()" style="' + RT.btn + '"><u>U</u></button>' +
        '<input type="color" value="#185FA5" title="字体颜色" style="width:22px;height:22px;border:none;padding:0;cursor:pointer" onchange="document.execCommand(\'foreColor\',false,this.value)">' +
        '<input type="color" value="#E1F5EE" title="背景色" style="width:22px;height:22px;border:none;padding:0;cursor:pointer" onchange="document.execCommand(\'hiliteColor\',false,this.value)">' +
        '<select style="' + RT.sel + '" onchange="if(this.value){document.execCommand(\'fontSize\',false,this.value);this.value=\'\';}"><option value="">字号</option><option value="3">大</option><option value="2">中</option><option value="1">小</option></select>' +
        '<button type="button" onclick="document.execCommand(\'justifyLeft\')" style="' + RT.btn + '">左</button>' +
        '<button type="button" onclick="document.execCommand(\'justifyCenter\')" style="' + RT.btn + '">中</button>' +
        '<select class="rp-rt-field" style="' + RT.sel + ';max-width:120px" onchange="if(this.value){document.execCommand(\'insertText\',false,this.value);this.value=\'\';}"><option value="">📌 插入字段</option></select>' +
        '</div>' +
        '<div class="rp-rt rp-rt-ed" contenteditable="true" data-k="' + g.k + '" style="min-height:64px;padding:6px 8px;font-size:12.5px;line-height:1.7;outline:none">' + v + '</div>' +
        '</div></div>';
    }
    return '<label style="font-size:11.5px">' + esc(g.label) + ' <input type="text" data-k="' + g.k + '" value="' + esc(v) + '" placeholder="' + esc(g.ph || '') + '" style="width:150px;padding:3px 6px;border:1px solid var(--line);border-radius:6px;font-size:12px"></label>';
  }
  return {
    render: function (el, cfg) {
      cfg = norm(cfg);
      var h = '<div style="display:flex;flex-wrap:wrap;gap:10px">';
      GROUPS.forEach(function (g) {
        var items = GRP_DEFS.filter(function (d) { return d.g === g[0]; });
        h += '<div style="border:1px solid var(--line);border-radius:10px;padding:8px 10px;min-width:150px"><div style="font-size:11.5px;font-weight:600;color:var(--brand);margin-bottom:6px">' + g[1] + '</div>';
        h += items.map(function (it) { it.def = cfg[it.k]; return '<div style="margin:4px 0">' + controlHtml(it) + '</div>'; }).join('');
        h += '</div>';
      });
      h += '</div>';
      el.innerHTML = h;
    },
    collect: function (el) {
      var out = {};
      el.querySelectorAll('[data-k]').forEach(function (n) {
        var k = n.dataset.k, v;
        if (n.type === 'checkbox' && !n.dataset.v) { v = n.checked ? 1 : 0; }
        else if (n.type === 'checkbox' && n.dataset.v) { v = n.checked ? n.dataset.v : ''; }
        else if (n.type === 'number') { v = parseInt(n.value, 10) || 0; }
        else v = n.value;
        if (n.classList && n.classList.contains('rp-rt-ed')) { v = n.innerHTML; }
        if (n.dataset.fk) {
          var fk = n.dataset.fk;
          if (!out.fieldCfg) out.fieldCfg = {};
          if (!out.fieldCfg[fk]) out.fieldCfg[fk] = {};
          if (n.dataset.k === 'visible' || n.dataset.k === 'editable' || n.dataset.k === 'html') out.fieldCfg[fk][n.dataset.k] = n.checked ? 1 : 0;
          else if (n.dataset.k === 'writeTo') { if (n.value.trim()) out.fieldCfg[fk][n.dataset.k] = n.value.trim(); }
          else if (n.dataset.k === 'sec') { if (n.checked) out.fieldCfg[fk].sec = 1; else delete out.fieldCfg[fk].sec; }
          else out.fieldCfg[fk][n.dataset.k] = n.value;
        }
        if (k === 'statusBar' || k === 'groupCols' || k === 'aggCols' || k === 'chartCols' || k === 'detailCols') {
          if (!out[k]) out[k] = [];
          if (k === 'statusBar') { if (v !== '') out[k].push(v); }
          else { v.split(',').map(function (x) { return x.trim(); }).filter(Boolean).forEach(function (x) { if (out[k].indexOf(x) < 0) out[k].push(x); }); }
        } else { out[k] = v; }
      });
      return out;
    },
    /* 应用配置到 AG Grid options（返回增强后的 opts） */
    apply: function (opts, cfg, colDefs) {
      cfg = norm(cfg);
      opts.pagination = !!cfg.pagination;
      if (cfg.pagination) opts.paginationPageSize = cfg.pageSize;
      opts.animateRows = true;
      opts.rowSelection = cfg.rowSelect;
      opts.enableRangeSelection = !!cfg.cellSelect;
      if (cfg.domLayout === 'autoHeight') opts.domLayout = 'autoHeight';
      if (cfg.inlineEdit) {
        (colDefs || []).forEach(function (d) {
          if (d.aggFunc || d.rowGroup) return;
          d.editable = true; /* 30.2 UMD 的 number/date 编辑器 getValue 有 bug → 统一用默认文本编辑器（可靠），格式化交给 cellRenderer */
        });
      }
      if (cfg.saveOnEdit) {
        opts.onCellValueChanged = function (p) {
          window.__cv=(window.__cv||0)+1; window.__cvLast={f:p.colDef.field, from:p.oldValue, to:p.newValue};
          var ctx = window.__rvReport || {};
          var wb = cfg.writeBack ? 1 : 0;
          var fc2 = (cfg.fieldCfg && cfg.fieldCfg[p.colDef.field]) || {};
          var recId = p.data && p.data._id != null ? p.data._id : (p.data && p.data.id != null ? p.data.id : 0);
          var payload = { report_id: ctx.id || 0, entity: ctx.entity || '', record_id: recId, field: p.colDef.field, value: p.newValue, writeBack: wb, writeTarget: cfg.writeTarget || '', writeKey: cfg.writeKey || 'id', writeTo: fc2.writeTo || '', writeWhere: cfg.writeWhere || '', row: p.data || {} };
          if (!wb && !ctx.entity) return;
          fetch('/api/reports/cell-save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
            .then(function (r) { return r.json(); }).then(function (j) {
              if (!j.ok) { alert(j.error || '保存失败'); }
            }).catch(function () {});
        };
      }
      if (cfg.showRowNumbers) opts.rowNumbers = true;
      if (cfg.wrapText) { (colDefs || []).forEach(function(d){ d.wrapText = true; d.autoHeight = true; }); }
      if (cfg.gridLines === 0) { (colDefs || []).forEach(function(d){ d.cellStyle = Object.assign({border:'none'}, d.cellStyle||{}); }); }
      if (cfg.zebra) opts.rowClass = 'ag-row-zebra';
      // 状态栏（30.2 UMD 无 AggregationModule 时降级跳过，避免组件缺失崩 grid）
      var sb = cfg.statusBar.filter(Boolean);
      if (sb.length && window.agGrid && agGrid.AggregationModule) {
        opts.statusBar = { statusPanels: sb.map(function (s) { return { statusPanel: 'agAggregationStatusPanel', key: s, statusPanelParams: { aggFuncs: [s] } }; }) };
      }
      // 分组
      if (cfg.groupCols.length) {
        opts.groupDisplayType = 'groupRows';
        opts.groupDefaultExpanded = cfg.groupExpand === 'all' ? -1 : (cfg.groupExpand === 'first' ? 1 : 0);
        (colDefs || []).forEach(function (d) { if (cfg.groupCols.indexOf(d.field) >= 0) { d.rowGroup = true; } });
      }
      if (cfg.groupTotalRow === '1' || cfg.groupTotalRow === 'top') { opts.groupTotalRow = cfg.groupTotalRow === 'top' ? 'top' : 'bottom'; }
      // 聚合
      if (cfg.aggCols.length) {
        (colDefs || []).forEach(function (d) { if (cfg.aggCols.indexOf(d.field) >= 0) { d.aggFunc = cfg.aggMode; } });
      }
      // 透视
      opts.pivotMode = !!cfg.pivotMode;
      if (cfg.pivotMode) { opts.sideBar = { toolPanels: ['columns'] }; }
      // 图表
      if (cfg.chartType !== 'none') { opts.enableCharts = true; }
      // 主从视图（form 表单字段对 / grid 子表格 · getDetailRowData 懒加载，30.2 可靠）
      if (cfg.masterDetail) {
        opts.masterDetail = true;
        opts.isRowMaster = function () { return true; };
        // 30.2 展开图标渲染有 bug → 点击行直接展开/收起详情（未配钻取时）
        if (!cfg.drillUrl) {
          opts.onRowClicked = function (p) { var n = p.node; if (n && n.setExpanded) n.setExpanded(!n.expanded); };
        }
        var dfs = cfg.detailCols || [];
        if (cfg.detailView === 'form') {
          opts.detailCellRendererParams = {
            getDetailRowData: function (params) {
              var d = params.data || {};
              params.successCallback(dfs.map(function (f) {
                var v = d[f];
                return { _label: f, _value: (v === null || v === undefined || v === '') ? '—' : String(v) };
              }));
            },
            detailGridOptions: {
              columnDefs: [
                { field: '_label', headerName: '', width: 170, sortable: false, filter: false, cellStyle: { color: '#6b6a64', background: '#FBFAF7' } },
                { field: '_value', headerName: '', flex: 1, sortable: false, filter: false, cellStyle: { background: '#FBFAF7' } }
              ],
              defaultColDef: { cellStyle: { border: 'none' } }
            }
          };
        } else if (cfg.detailView === 'custom') {
          var tpl = cfg.detailTemplate || '';
          opts.detailCellRendererParams = {
            getDetailRowData: function (params) {
              window.__cdCalled = (window.__cdCalled||0)+1;
              window.__cdData = params.data;
              var d = params.data || {};
              var html = tpl.replace(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g, function (m, f) {
                var v = d[f]; return (v === null || v === undefined) ? '' : String(v);
              });
              params.successCallback([{ _html: html || '<div style="color:#B4B2A9">配置详情模板后显示</div>' }]);
            },
            detailGridOptions: {
              columnDefs: [{ field: '_html', headerName: '', flex: 1, sortable: false, filter: false, cellClass: 'cd-html' }],
              defaultColDef: { cellStyle: { border: 'none' } }
            }
          };
        } else {
          opts.detailCellRendererParams = {
            detailGridOptions: { columnDefs: dfs.map(function (f) { return { field: f, headerName: f, sortable: true, filter: true }; }) }
          };
        }
      }
      // 钻取：按行字段值/id 打开 URL（{id}/{字段} 占位符替换）
      if (cfg.drillUrl) {
        opts.onRowClicked = function (p) {
          var url = cfg.drillUrl.replace(/\{id\}/g, (p.data && p.data.id != null ? p.data.id : (p.node && p.node.data && p.node.data.id != null ? p.node.data.id : '')));
          (cfg.drillUrl.match(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g) || []).forEach(function (ph) {
            var f = ph.slice(1, -1);
            var v = p.data ? p.data[f] : '';
            url = url.replace(ph, v == null ? '' : encodeURIComponent(v));
          });
          if (url) { window.open(url, '_blank'); }
        };
      }
      // ⑨ 计算列（自研 Excel 风格公式：列名=表达式）
      var fc = cfg.formulaCols || '';
      if (fc) {
        fc.split(/\r?\n/).forEach(function (line) {
          var eq = line.split('=');
          if (eq.length < 2) return;
          var col = eq.shift().trim();
          var expr = eq.join('=').trim();
          if (!col || !expr) return;
          (colDefs || []).push({
            field: col, headerName: col, sortable: true, filter: true, resizable: true, minWidth: 100,
            valueGetter: function (p) { return ReportCap.evalFormula(expr, p.data || {}); }
          });
        });
      }
      // ⑩ 字段级配置（宽度/类型/可编辑/冻结/隐藏）
      if (cfg.fieldCfg) {
        (colDefs || []).forEach(function (d) {
          var fc = cfg.fieldCfg[d.field];
          if (!fc) return;
          if (fc.width) d.width = parseInt(fc.width, 10) || undefined;
          if (fc.pinned) d.pinned = fc.pinned;
          if (fc.visible === 0) d.hide = true;
          if (fc.editable) d.editable = true;
          if (fc.ftype && fc.ftype !== 'text') {
            d.valueFormatter = function (p) {
              var v = p.value;
              if (v === null || v === undefined || v === '') return '';
              var n = parseFloat(v);
              if (isNaN(n)) return String(v);
              if (fc.ftype === 'currency') return '¥' + n.toLocaleString('zh-CN', { minimumFractionDigits: 2 });
              if (fc.ftype === 'percent') return (n * 100).toFixed(1) + '%';
              return n.toLocaleString('zh-CN');
            };
          }
          // 样式：对齐/颜色/背景/字号
          var cs = {};
          if (fc.align) cs.textAlign = fc.align;
          if (fc.color) cs.color = fc.color;
          if (fc.bgColor) cs.backgroundColor = fc.bgColor;
          if (fc.fontSize) cs.fontSize = parseInt(fc.fontSize, 10) + 'px';
          if (Object.keys(cs).length) d.cellStyle = Object.assign(cs, d.cellStyle || {});
          // 链接（点击跳转，{字段} 占位符替换）
          if (fc.link) {
            d.cellClass = (d.cellClass ? d.cellClass + ' ' : '') + 'rp-link-cell';
            d.cellRenderer = function (p) {
              var el = document.createElement('a');
              el.href = 'javascript:void(0)';
              el.style.cssText = 'color:#185FA5;text-decoration:underline;cursor:pointer';
              el.textContent = p.value === null || p.value === undefined ? '' : String(p.value);
              el.onclick = function (ev) {
                ev.stopPropagation();
                var url = fc.link.replace(/\{id\}/g, p.data && p.data.id != null ? p.data.id : (p.data && p.data._id != null ? p.data._id : ''));
                (fc.link.match(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g) || []).forEach(function (ph) {
                  var k = ph.slice(1, -1);
                  var v = p.data ? p.data[k] : '';
                  url = url.replace(ph, v == null ? '' : encodeURIComponent(v));
                });
                window.open(url, '_blank');
              };
              return el;
            };
          }
          // HTML 内容（字段值按富文本渲染）
          if (fc.html) {
            d.cellRenderer = function (p) {
              var el = document.createElement('div');
              el.innerHTML = p.value === null || p.value === undefined ? '' : String(p.value);
              return el;
            };
          }
        });
      }
      // 分组默认展开
      opts.groupDefaultExpanded = cfg.expandGroups ? 1 : 0;
      // 自动填充句柄（30.2 UMD 无 AutofillModule 时自动忽略）
      if (cfg.autoFill) opts.enableFillHandle = true;
      // ⑪ 字段更新模式：只读→编辑→变色→确认提交（唯一关键字定位）
      if (cfg.fieldUpdate) {
        var uk = cfg.uniqueKey || '';
        // 唯一关键字列默认隐藏（查询必须含该列）
        if (uk) { (colDefs || []).forEach(function (d) { if (d.field === uk) d.hide = true; }); }
        // editable 函数式：编辑模式开关控制
        (colDefs || []).forEach(function (d) {
          if (d.aggFunc || d.rowGroup || d.field === uk || d.field === '__update') return;
          if (cfg.fieldCfg && cfg.fieldCfg[d.field] && cfg.fieldCfg[d.field].editable === 0) return;
          d.editable = function () { return !!window.__editMode; };
        });
        // 更新按钮列
        (colDefs || []).push({
          field: '__update', headerName: '🔄 更新', width: 76, sortable: false, filter: false, pinned: 'right',
          cellClass: 'rp-update-cell', cellStyle: { textAlign: 'center', cursor: 'pointer' },
          cellRenderer: function (p) {
            var el = document.createElement('button');
            var key = p.data ? (p.data[uk] != null ? p.data[uk] : p.data._id) : null;
            var has = window.__rowChanges && key != null && window.__rowChanges[key] && Object.keys(window.__rowChanges[key]).length > 0;
            el.textContent = '🔄 更新';
            el.style.cssText = 'padding:3px 10px;border:none;border-radius:6px;font-size:11px;cursor:pointer;' + (has ? 'background:#2e7d32;color:#fff' : 'background:#E4E2DA;color:#A8A69E');
            el.disabled = !has;
            el.onclick = function () { if (has && ReportCap.commitRow) ReportCap.commitRow(p.data, cfg); };
            return el;
          }
        });
        // 变更跟踪：onCellValueChanged 记录 + 变色 + 按钮点亮
        opts.onCellValueChanged = function (p) {
          window.__cv = (window.__cv || 0) + 1;
          if (p.colDef.field === '__update') return;
          var key = p.data ? (p.data[uk] != null ? p.data[uk] : p.data._id) : null;
          if (key == null) return;
          window.__rowChanges = window.__rowChanges || {};
          if (!window.__rowChanges[key]) window.__rowChanges[key] = {};
          window.__rowChanges[key][p.colDef.field] = p.newValue;
          // 单元格变色（待提交黄）
          var rowEl = p.node && p.node.rowIndex != null ? document.querySelector('#rv-grid .ag-center-cols-container .ag-row[row-index="' + p.node.rowIndex + '"]') : null;
          if (rowEl) { rowEl.classList.add('rp-dirty'); }
          // 刷新更新按钮列
          var ga = window.__rvGridApi;
          if (ga && ga.refreshCells) ga.refreshCells({ columns: ['__update'], force: true });
        };
      }
      // Excel 模板保护：默认全锁 + 指定可填列解锁（cellProtection.lock）
      if (cfg.editableCols) {
        var _ec = String(cfg.editableCols).split(',').map(function (x) { return x.trim(); }).filter(Boolean);
        (colDefs || []).forEach(function (d) { if (_ec.indexOf(d.field) >= 0) d.cellProtection = { lock: 'false' }; });
        opts.defaultCellProtection = { lock: 'true' };
      }
      // ⑩ 字段级底部汇总（求和/计数/平均/最大/最小 → pinnedBottomRowData）
      var aggFields = (cfg.fieldCfg ? Object.keys(cfg.fieldCfg).filter(function (f) { return cfg.fieldCfg[f].agg; }) : []);
      if (aggFields.length) {
        opts.onFirstDataRendered = function () {
          var ga = window.__rvGridApi || opts.api;
          if (ga && ga.forEachNode) {
            var rows = [];
            ga.forEachNode(function (n) { if (n.data) rows.push(n.data); });
            ReportCap.calcFooter(ga, cfg, rows);
          }
        };
      }
      opts._capCfg = cfg;
      return opts;
    },
    /* Excel 导出参数（30.2 UMD 回调只认纯值，{value,style} 会序列化成 [object Object]） */
    excelStyleParams: function (cfg, colDefs) {
      return {
        processHeaderCallback: function (params) {
          return params.column.getColDef().headerName || params.column.getColId() || '';
        },
        processCellCallback: function (params) {
          var v = params.value;
          return v === null || v === undefined ? '' : v;
        }
      };
    },
    /* 集成图表创建（bar/line/pie/scatter）——需已渲染 grid + enableRangeSelection */
    createChart: function (api, cfg) {
      var type = cfg.chartType;
      if (!api || !api.createRangeChart || type === 'none') return null;
      var cols = (cfg.chartCols || []).filter(Boolean);
      if (!cols.length) return null;
      try {
        var chartParams = {
          cellRange: { columns: cols, rows: 0 },
          chartType: type === 'bar' ? 'groupedBar' : type === 'line' ? 'line' : type === 'scatter' ? 'scatter' : 'pie',
          chartThemeOverrides: {
            common: { title: { enabled: true, text: (cfg._chartTitle || '') } }
          },
          width: 560, height: 300
        };
        return api.createRangeChart(chartParams);
      } catch (e) { return null; }
    },
    defaults: DEFAULTS,
    esc: esc,
    /* 安全公式求值（Excel 风格：{字段} 引用 + SUM/AVG/MAX/MIN/ROUND/IF/ABS） */
    evalFormula: function (expr, row) {
      if (!expr) return '';
      var e = String(expr);
      // 字段替换（先替换为数值或字符串字面量）
      e = e.replace(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g, function (m, f) {
        var v = row[f];
        if (v === null || v === undefined || v === '') return '0';
        var n = parseFloat(v);
        return isNaN(n) ? JSON.stringify(String(v)) : String(n);
      });
      try {
        // 函数处理（小写统一）
        var fns = { sum: 0, avg: 0, max: 0, min: 0, round: 0, abs: 0, if: 0 };
        var body = e.replace(/\b(SUM|AVG|MAX|MIN|ROUND|ABS|IF)\b/g, function (m) { fns[m.toLowerCase()] = 1; return m.toLowerCase(); });
        body = body.replace(/\bsum\((.*?)\)/gi, function (m, a) { return '(' + a.split(',').reduce(function (x, y) { return x + '+' + y; }) + ')'; });
        body = body.replace(/\bavg\((.*?)\)/gi, function (m, a) { var ps = a.split(','); return '(' + ps.reduce(function (x, y) { return x + '+' + y; }) + ')/' + ps.length; });
        body = body.replace(/\bmax\((.*?)\)/gi, function (m, a) { var ps = a.split(','); return 'Math.max(' + ps.join(',') + ')'; });
        body = body.replace(/\bmin\((.*?)\)/gi, function (m, a) { var ps = a.split(','); return 'Math.min(' + ps.join(',') + ')'; });
        body = body.replace(/\bround\((.*?)\)/gi, function (m, a) { var ps = a.split(','); var d = parseInt(ps[1], 10) || 0; var p = Math.pow(10, d); return 'Math.round((' + ps[0] + ')*' + p + ')/' + p; });
        body = body.replace(/\babs\((.*?)\)/gi, function (m, a) { return 'Math.abs(' + a + ')'; });
        window.__fdbg = { e: e, before: body };
        body = body.replace(/\bif\((.*?)\)/gi, function (m, a) { var ps = a.split(','); window.__fdbg.ifArgs = ps; return '(' + ps[0] + '?' + ps[1] + ':' + (ps[2] || '\"\"') + ')'; });
        // 安全校验：仅允许数字/运算符/括号/逗号/引号/字母（函数已替换完，残余字母=非法）
        window.__fdbg.after = body;
        if (!/^[0-9+\-*/().,\s\"'A-Za-z_\u0080-\uFFFF?:<>!=]+$/.test(body)) { window.__fdbg.fail = 'chars'; return expr; }
        if (/[A-Za-z]/.test(body.replace(/Math\.(max|min|round|abs)/g, ''))) { window.__fdbg.fail = 'alpha'; return expr; }
        var fn = new Function('return (' + body + ');');
        var r = fn();
        return (typeof r === 'number' && !isNaN(r)) ? Math.round(r * 10000) / 10000 : r;
      } catch (err) { window.__fdbg.err = String(err && err.message || err).slice(0, 100); return expr; }
    },
    setFieldCfgFields: function (fields, savedCfg) {
      var body = document.querySelector('.rp-fcfg-body');
      if (!body) return;
      body.innerHTML = (fields || []).map(function (f) {
        var fc = (savedCfg && savedCfg[f]) || {};
        var w = fc.width ? ' value="' + esc(fc.width) + '"' : '';
        var ftype = fc.ftype || 'text';
        var css = 'padding:3px 4px;border:1px solid var(--line);border-radius:5px';
        var col = function (v, d) { return v ? ' value="' + esc(v) + '"' : (d ? ' value="' + esc(d) + '"' : ''); };
        return '<tr style="border-bottom:1px solid #F1EFE8;white-space:nowrap">' +
          '<td style="padding:4px 8px;font-weight:500">' + esc(f) + '</td>' +
          '<td style="padding:4px 2px;text-align:center"><input type="checkbox" data-fk="' + esc(f) + '" data-k="visible"' + (fc.visible === 0 ? '' : ' checked') + '></td>' +
          '<td style="padding:4px 2px"><input type="number" min="40" max="500" data-fk="' + esc(f) + '" data-k="width"' + w + ' placeholder="auto" style="width:52px;' + css + '"></td>' +
          '<td style="padding:4px 2px"><select data-fk="' + esc(f) + '" data-k="ftype" style="' + css + '"><option value="text"' + (ftype === 'text' ? ' selected' : '') + '>文本</option><option value="number"' + (ftype === 'number' ? ' selected' : '') + '>数字</option><option value="percent"' + (ftype === 'percent' ? ' selected' : '') + '>百分比</option><option value="currency"' + (ftype === 'currency' ? ' selected' : '') + '>货币</option><option value="date"' + (ftype === 'date' ? ' selected' : '') + '>日期</option></select></td>' +
          '<td style="padding:4px 2px;text-align:center"><input type="checkbox" data-fk="' + esc(f) + '" data-k="editable"' + (fc.editable ? ' checked' : '') + '></td>' +
          '<td style="padding:4px 2px"><select data-fk="' + esc(f) + '" data-k="pinned" style="' + css + '"><option value="">无</option><option value="left"' + (fc.pinned === 'left' ? ' selected' : '') + '>左</option><option value="right"' + (fc.pinned === 'right' ? ' selected' : '') + '>右</option></select></td>' +
          '<td style="padding:4px 2px"><select data-fk="' + esc(f) + '" data-k="align" style="' + css + '"><option value="">默认</option><option value="left"' + (fc.align === 'left' ? ' selected' : '') + '>左</option><option value="center"' + (fc.align === 'center' ? ' selected' : '') + '>中</option><option value="right"' + (fc.align === 'right' ? ' selected' : '') + '>右</option></select></td>' +
          '<td style="padding:4px 2px"><input type="color" data-fk="' + esc(f) + '" data-k="color"' + col(fc.color, '#333333') + ' title="字体色"></td>' +
          '<td style="padding:4px 2px"><input type="color" data-fk="' + esc(f) + '" data-k="bgColor"' + col(fc.bgColor, '#FFFFFF') + ' title="背景色"></td>' +
          '<td style="padding:4px 2px"><input type="number" min="10" max="24" data-fk="' + esc(f) + '" data-k="fontSize"' + col(fc.fontSize, '') + ' placeholder="12" style="width:44px;' + css + '"></td>' +
          '<td style="padding:4px 2px"><input data-fk="' + esc(f) + '" data-k="link"' + col(fc.link, '') + ' placeholder="/form.php?id={id}" title="点击跳转链接" style="width:120px;' + css + '"></td>' +
          '<td style="padding:4px 2px;text-align:center"><input type="checkbox" data-fk="' + esc(f) + '" data-k="html"' + (fc.html ? ' checked' : '') + ' title="值按HTML渲染"></td>' +
          '<td style="padding:4px 2px"><input data-fk="' + esc(f) + '" data-k="writeTo"' + col(fc.writeTo, '') + ' placeholder="列名" title="反写目标列(默认同字段名)" style="width:64px;' + css + '"></td>' +
          '<td style="padding:4px 2px"><select data-fk="' + esc(f) + '" data-k="agg" style="' + css + '"><option value="">—</option><option value="sum"' + (fc.agg === 'sum' ? ' selected' : '') + '>求和</option><option value="count"' + (fc.agg === 'count' ? ' selected' : '') + '>计数</option><option value="avg"' + (fc.agg === 'avg' ? ' selected' : '') + '>平均</option><option value="max"' + (fc.agg === 'max' ? ' selected' : '') + '>最大</option><option value="min"' + (fc.agg === 'min' ? ' selected' : '') + '>最小</option></select></td>' +
          '<td style="padding:4px 2px;text-align:center"><input type="checkbox" data-fk="' + esc(f) + '" data-k="sec"' + (fc.sec ? ' checked' : '') + ' title="敏感字段：无授权用户显示 ***"></td>' +
          '</tr>';
      }).join('') || '<tr><td colspan="15" style="padding:12px;color:#B4B2A9;text-align:center">选择实体/数据源后显示字段</td></tr>';
    },
    /* 字段级底部汇总：按 fieldCfg.agg 聚合 rows → pinnedBottomRowData */
    calcFooter: function (api, cfg, rows) {
      if (!api || !api.setPinnedBottomRowData) return;
      var fc = (cfg.fieldCfg) || {};
      var foot = { __footer: '汇总' };
      Object.keys(fc).forEach(function (f) {
        var agg = fc[f].agg; if (!agg) return;
        var vals = (rows || []).map(function (r) { var v = parseFloat(r[f]); return isNaN(v) ? null : v; }).filter(function (v) { return v !== null; });
        if (!vals.length) return;
        if (agg === 'sum') foot[f] = Math.round(vals.reduce(function (a, b) { return a + b; }, 0) * 100) / 100;
        else if (agg === 'count') foot[f] = vals.length;
        else if (agg === 'avg') foot[f] = Math.round(vals.reduce(function (a, b) { return a + b; }, 0) / vals.length * 100) / 100;
        else if (agg === 'max') foot[f] = Math.max.apply(null, vals);
        else if (agg === 'min') foot[f] = Math.min.apply(null, vals);
      });
      api.setPinnedBottomRowData([foot]);
      api.refreshCells && api.refreshCells({ force: true });
    },
    /* 字段更新提交：按唯一关键字写库 → 成功恢复只读 + 清变更色 */
    commitRow: function (rowData, cfg) {
      var uk = cfg.uniqueKey || '';
      var key = rowData && (rowData[uk] != null ? rowData[uk] : rowData._id);
      if (key == null) { alert('无唯一关键字'); return; }
      var changes = (window.__rowChanges && window.__rowChanges[key]) || {};
      var fields = Object.keys(changes);
      if (!fields.length) return;
      var ctx = window.__rvReport || {};
      var seq = fields.map(function (f, i) {
        var fc = (cfg.fieldCfg && cfg.fieldCfg[f]) || {};
        var ww = cfg.writeWhere || (uk ? (uk + ' = {' + uk + '}') : '');
        var payload = { record_id: 0, field: f, value: changes[f], writeBack: 1, writeTarget: cfg.writeTarget || '', writeKey: cfg.writeKey || 'id', writeTo: fc.writeTo || '', writeWhere: ww, row: rowData };
        return fetch('/api/reports/cell-save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }).then(function (r) { return r.json(); });
      });
      Promise.all(seq).then(function (results) {
        var failed = results.filter(function (j) { return !j.ok; });
        if (failed.length) { alert('更新失败：' + (failed[0].error || '未知')); return; }
        // 成功：清变更 + 恢复颜色 + 关闭编辑模式（恢复只读）
        delete window.__rowChanges[key];
        window.__editMode = false;
        var rowEls = document.querySelectorAll('#rv-grid .ag-row.rp-dirty');
        rowEls.forEach(function (el) { el.classList.remove('rp-dirty'); });
        var ga = window.__rvGridApi;
        if (ga) { ga.refreshCells({ force: true }); if (ga.setGridOption) ga.setGridOption('editable', false); }
        var tog = document.getElementById('rv-edit-toggle');
        if (tog) tog.textContent = '✏️ 编辑模式';
        var tip = document.getElementById('rv-refresh-tip');
        if (tip) tip.textContent = '✅ 更新成功 ' + fields.length + ' 字段 · ' + new Date().toLocaleTimeString();
      }).catch(function (e) { alert('更新失败：' + e.message); });
    },
    setFields: function (fields) {
      document.querySelectorAll('.rp-rt-field').forEach(function (sel) {
        var cur = sel.value;
        sel.innerHTML = '<option value="">📌 插入字段</option>' + (fields || []).map(function (f) { return '<option value="{'+f+'}">{'+f+'}</option>'; }).join('');
        sel.value = cur;
      });
    },
    norm: norm
  };
})();
