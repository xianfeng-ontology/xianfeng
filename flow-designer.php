<?php
/* ============================================================
 * 可视化流程编排器（G2 · 零依赖原生画布）
 * 用法: /flow-designer.php?fid=1  编辑现有
 *       /flow-designer.php         列表/新建
 * 三段式：左节点库 / 中画布（拖拽+SVG 连线） / 右属性面板
 * ============================================================ */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';
require __DIR__ . '/core/Perm.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
/* 🔒 P3 克隆（填无漏 2026-09-16）：设计态页面准入闸（原【无此层】） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('流程编排器');
$fid = (int) ($_GET['fid'] ?? 0);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🔀 流程编排器</title>
<link rel="stylesheet" href="/assets/flow-designer.css?v=20260818">
</head>
<body>
<div class="fd-toolbar">
  <a class="back" href="/">← 工作台</a>
  <span class="name">🔀 流程编排器</span>
  <input type="text" id="fd-name" placeholder="流程名称">
  <button class="btn-preview" onclick="window.open('/flow-designer.php','_blank')">⟳ 新建</button>
  <span class="spacer"></span>
  <span id="fd-msg" class="fd-msg"></span>
  <button class="btn-save" onclick="saveGraph()">💾 保存流程</button>
</div>

<div class="fd-main">
  <div class="fd-lib">
    <h4>节点库（拖到画布）</h4>
    <div class="lib-item" onclick="addNode('approve')">✅ 审批节点</div>
    <div class="lib-item" onclick="addNode('condition')">🔀 条件节点</div>
    <div class="lib-item" onclick="addNode('cc')">👀 抄送节点</div>
    <div class="lib-item" onclick="addNode('agent')">🤖 智能体节点</div>
    <div class="lib-item" onclick="addNode('end')">🏁 结束节点</div>
    <div class="fd-tip">💡 点节点右侧 ➕ 连线（带条件）<br>点节点选中 → 属性面板编辑<br>拖拽移动 · ✕ 删除</div>
  </div>
  <div class="fd-canvas-wrap" id="canvas-wrap">
    <div id="fd-canvas">
      <svg id="fd-svg" style="position:absolute;top:0;left:0;width:1400px;height:900px;pointer-events:none;z-index:1"></svg>
    </div>
  </div>
  <div class="fd-prop" id="fd-prop">
    <h4>💡 开始编排</h4>
    <div style="font-size:12px;color:var(--gray-3);line-height:1.9">从左侧节点库点击添加节点，<br>点节点上的 ➕ 拉出连线，<br>选中节点/连线在右侧编辑属性。</div>
  </div>
</div>

<script>
var state = { fid: <?= $fid ?>, nodes: [], edges: [], sel: null, selType: '', linkingFrom: null, dragging: null, nextId: -1, forms: [] };
function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
var NODE_ICON = { start: '🚀', approve: '✅', condition: '🔀', cc: '👀', agent: '🤖', end: '🏁' };
var NODE_TAG = { start: '开始', approve: '审批', condition: '条件', cc: '抄送', agent: '智能体', end: '结束' };

/* ─── 加载 ─── */
if (state.fid) { loadGraph(); } else { initEmpty(); }
function initEmpty() {
  state.nodes = [ { id: -1, node_type: 'start', node_name: '开始', x: 80, y: 200 },
                  { id: -2, node_type: 'end', node_name: '结束', x: 1100, y: 200 } ];
  render();
}
function loadGraph() {
  fetch('/api/flows/graph?id=' + state.fid).then(function (r) { return r.json(); }).then(function (j) {
    if (!j.ok) { msg('加载失败：' + (j.error || ''), true); return; }
    $('fd-name').value = j.flow.name || '';
    state.nodes = j.nodes.map(function (n) {
      var aik = parseJson(n.ai_kit) || {};
      return { id: n.id, node_type: n.node_type || 'approve', node_name: n.node_name || '节点', role_key: n.role_key || '', mode: n.mode || 'single', assignees: parseJson(n.assignees), timeout_hours: n.timeout_hours || 0, agent_mode: n.agent_mode || 'suggest', hidden_fields: n.hidden_fields || '', readonly_fields: n.readonly_fields || '', edit_fields: n.edit_fields || '', node_script: n.node_script || '', ai_kit_fields: aik.fields || '', ai_kit_prompt: aik.prompt || '', form_code: n.form_code || '', x: n.x || 0, y: n.y || 0 };
    });
    state.edges = j.edges.filter(function (e) { return e.from_node !== -1 && e.to_node !== 0; }).map(function (e) { return { id: e.id, from_node: e.from_node, to_node: e.to_node, condition: parseJson(e.condition_json), priority: e.priority || 0 }; });
    // 补 start/end 虚拟节点（若无）
    if (!state.nodes.some(function (n) { return n.node_type === 'start'; })) { state.nodes.push({ id: -1, node_type: 'start', node_name: '开始', x: 80, y: 200 }); }
    if (!state.nodes.some(function (n) { return n.node_type === 'end'; })) { state.nodes.push({ id: -2, node_type: 'end', node_name: '结束', x: 1100, y: 200 }); }
    render();
  });
  // 表单列表（节点表单绑定用）
  fetch('/api/forms').then(function (r) { return r.json(); }).then(function (j) {
    state.forms = (j.forms || []).map(function (f) { return { code: f.code, name: f.name }; });
  }).catch(function () {});
}
function parseJson(s) { try { var v = JSON.parse(s); return Array.isArray(v) ? v : []; } catch (e) { return []; } }

/* ─── 渲染 ─── */
function render() {
  var cv = $('fd-canvas');
  // 节点
  cv.querySelectorAll('.fd-node, .edge-label').forEach(function (el2) { el2.remove(); });
  state.nodes.forEach(function (n) {
    var d = document.createElement('div');
    d.className = 'fd-node ' + (n.node_type || 'approve') + (state.sel === n.id && state.selType === 'node' ? ' on' : '');
    d.style.left = n.x + 'px'; d.style.top = n.y + 'px';
    d.dataset.id = n.id;
    d.innerHTML = '<button class="n-del" title="删除">✕</button><button class="n-plus" title="连线">➕</button>'
      + '<div class="n-icon">' + (NODE_ICON[n.node_type] || '✅') + '</div>'
      + '<div class="n-name">' + esc(n.node_name || '节点') + '</div>'
      + '<div class="n-tag">' + (NODE_TAG[n.node_type] || '') + (n.node_type === 'agent' ? ' · ' + (n.agent_mode === 'auto' ? '自动' : '建议') : '') + '</div>';
    d.addEventListener('pointerdown', function (ev) { startDrag(ev, n); });
    d.querySelector('.n-del').addEventListener('click', function (ev) { ev.stopPropagation(); delNode(n.id); });
    d.querySelector('.n-plus').addEventListener('click', function (ev) { ev.stopPropagation(); startLink(n.id); });
    cv.appendChild(d);
  });
  // 边（SVG 贝塞尔）
  drawEdges();
  if (state.sel && state.selType === 'edge') { renderEdgeProp(); }
}

function drawEdges() {
  var svg = $('fd-svg');
  svg.innerHTML = '';
  var paths = [];
  state.edges.forEach(function (e) {
    var a = nodeById(e.from_node), b = nodeById(e.to_node);
    if (!a || !b) { return; }
    var ax = a.x + 130, ay = a.y + 30, bx = b.x, by = b.y + 30;
    var mx = (ax + bx) / 2;
    var d = 'M ' + ax + ' ' + ay + ' C ' + mx + ' ' + ay + ', ' + mx + ' ' + by + ', ' + bx + ' ' + by;
    paths.push('<path d="' + d + '" stroke="#B9B7B0" stroke-width="2" fill="none" ' + (e.condition && e.condition.length ? 'stroke-dasharray="5,3"' : '') + '/>');
    // 箭头
    var ang = Math.atan2(by - ay, bx - ax);
    var p1x = bx - 10 * Math.cos(ang - 0.4), p1y = by - 10 * Math.sin(ang - 0.4);
    var p2x = bx - 10 * Math.cos(ang + 0.4), p2y = by - 10 * Math.sin(ang + 0.4);
    paths.push('<polygon points="' + bx + ',' + by + ' ' + p1x + ',' + p1y + ' ' + p2x + ',' + p2y + '" fill="#B9B7B0"/>');
    // 条件标签（点击选中边）
    if (e.condition && e.condition.length) {
      var lx = (ax + bx) / 2, ly = (ay + by) / 2 - 8;
      var lbl = document.createElement('div');
      lbl.className = 'edge-label';
      lbl.style.left = lx + 'px'; lbl.style.top = ly + 'px';
      lbl.textContent = e.condition.map(function (c) { return c.field + ' ' + c.op + ' ' + c.value; }).join(' 且 ');
      lbl.dataset.eid = e.id;
      lbl.addEventListener('click', function () { state.sel = e.id; state.selType = 'edge'; render(); });
      $('fd-canvas').appendChild(lbl);
    }
  });
  svg.innerHTML = paths.join('');
  svg.querySelectorAll('path, polygon').forEach(function (p) { p.style.pointerEvents = 'none'; });
}

function nodeById(id) { return state.nodes.find(function (n) { return n.id === id; }); }

/* ─── 节点增删 ─── */
function addNode(type) {
  var n = { id: state.nextId--, node_type: type, node_name: NODE_TAG[type] || '节点', role_key: 'reviewer', mode: 'single', assignees: [], timeout_hours: 0, agent_mode: 'suggest', x: 400 + Math.random() * 200, y: 150 + Math.random() * 300 };
  state.nodes.push(n);
  state.sel = n.id; state.selType = 'node';
  render(); renderNodeProp();
}
function delNode(id) {
  state.nodes = state.nodes.filter(function (n) { return n.id !== id; });
  state.edges = state.edges.filter(function (e) { return e.from_node !== id && e.to_node !== id; });
  state.sel = null;
  render();
}

/* ─── 连线 ─── */
function startLink(fromId) {
  state.linkingFrom = fromId;
  $('canvas-wrap').classList.add('linking');
  msg('点目标节点完成连线…');
}
$('canvas-wrap').addEventListener('click', function (ev) {
  if (!state.linkingFrom) { return; }
  var nodeEl = ev.target.closest('.fd-node');
  if (nodeEl) {
    var toId = parseInt(nodeEl.dataset.id, 10);
    if (toId === state.linkingFrom) { msg('不能连到自己'); return; }
    // 已存在同向边则选中
    var exist = state.edges.find(function (e) { return e.from_node === state.linkingFrom && e.to_node === toId; });
    if (exist) { state.sel = exist.id; state.selType = 'edge'; }
    else {
      var e = { id: 'e' + Date.now(), from_node: state.linkingFrom, to_node: toId, condition: [], priority: 0 };
      state.edges.push(e);
      state.sel = e.id; state.selType = 'edge';
    }
    state.linkingFrom = null;
    $('canvas-wrap').classList.remove('linking');
    render(); renderEdgeProp();
  }
});

/* ─── 拖拽 ─── */
function startDrag(ev, n) {
  if (state.linkingFrom) { return; }
  if (ev.target.classList.contains('n-del') || ev.target.classList.contains('n-plus')) { return; }
  state.dragging = { id: n.id, dx: ev.clientX - n.x, dy: ev.clientY - n.y };
  state.sel = n.id; state.selType = 'node';
  render(); renderNodeProp();
  ev.preventDefault();
}
document.addEventListener('pointermove', function (ev) {
  if (!state.dragging) { return; }
  var n = nodeById(state.dragging.id);
  if (n) {
    var wrap = $('canvas-wrap');
    var r = wrap.getBoundingClientRect();
    n.x = Math.max(0, Math.min(1300, ev.clientX - r.left - state.dragging.dx));
    n.y = Math.max(0, Math.min(850, ev.clientY - r.top - state.dragging.dy));
    render();
  }
});
document.addEventListener('pointerup', function () { state.dragging = null; });

/* ─── 属性面板 ─── */
function renderNodeProp() {
  var n = nodeById(state.sel);
  var el = $('fd-prop');
  if (!n) { return; }
  var h = '<h4>📍 ' + (NODE_TAG[n.node_type] || '节点') + ' 属性</h4>';
  h += row('节点名称', '<input type="text" value="' + esc(n.node_name) + '" oninput="setN(\\'node_name\\',this.value)">');
  if (n.node_type === 'approve' || n.node_type === 'agent') {
    h += row('审批人类型', '<select onchange="setAssigneeType(this.value)">'
      + '<option value="org_role" ' + (n.assignees[0] && n.assignees[0].type === 'org_role' ? 'selected' : '') + '>组织角色</option>'
      + '<option value="user" ' + (n.assignees[0] && n.assignees[0].type === 'user' ? 'selected' : '') + '>指定人员</option>'
      + '<option value="special" ' + (n.assignees[0] && n.assignees[0].type === 'special' ? 'selected' : '') + '>特殊角色</option>'
      + '<option value="related" ' + (n.assignees[0] && n.assignees[0].type === 'related' ? 'selected' : '') + '>与创建者有关系</option>'
      + '<option value="form_field" ' + (n.assignees[0] && n.assignees[0].type === 'form_field' ? 'selected' : '') + '>表单中定义的人</option>'
      + '</select>');
    var ph = n.assignees[0] && n.assignees[0].type === 'related' ? 'dept_leader/direct_manager/peer' : '角色码或用户名（如 reviewer）';
    h += row('审批人值', '<input type="text" placeholder="' + esc(ph) + '" value="' + esc(n.assignees[0] ? (n.assignees[0].value || '') : '') + '" oninput="setAssigneeValue(this.value)">');
    h += row('审批模式', '<select onchange="setN(\\'mode\\',this.value)">'
      + '<option value="single" ' + (n.mode === 'single' ? 'selected' : '') + '>单人</option>'
      + '<option value="any" ' + (n.mode === 'any' ? 'selected' : '') + '>或签（任一通过）</option>'
      + '<option value="all" ' + (n.mode === 'all' ? 'selected' : '') + '>会签（全部通过）</option></select>');
    h += row('超时（小时，0=不限）', '<input type="number" min="0" value="' + (n.timeout_hours || 0) + '" oninput="setN(\\'timeout_hours\\',parseInt(this.value)||0)">');
    h += row('隐藏字段（逗号分隔）', '<input type="text" value="' + esc((n.hidden_fields||'')) + '" oninput="setN(\\'hidden_fields\\',this.value)" placeholder="如 f_amount, remark">');
    h += row('只读字段（逗号分隔）', '<input type="text" value="' + esc((n.readonly_fields||'')) + '" oninput="setN(\\'readonly_fields\\',this.value)" placeholder="审批视图锁定这些字段">');
    h += row('可编辑字段（留空=全只读）', '<input type="text" value="' + esc((n.edit_fields||'')) + '" oninput="setN(\\'edit_fields\\',this.value)" placeholder="审批时可改这些字段">');
    h += row('📄 节点表单（该节点自己的表单）', '<select onchange="setN(\\'form_code\\',this.value)"><option value="">同发起表单</option>' + state.forms.map(function(f){ return '<option value="' + esc(f.code) + '"' + (n.form_code === f.code ? ' selected' : '') + '>' + esc(f.name) + '</option>'; }).join('') + '</select>');
    h += row('节点 JS 脚本（进入即执行）', '<textarea rows="4" oninput="setN(\\'node_script\\',this.value)" placeholder="Form.set(\'f_status\',\'已复核\'); Form.hide(\'f_remark\');">' + esc((n.node_script||'')) + '</textarea>');
    h += row('🤖 AI 录入套件（此节点录入内容）', '<input type="text" value="' + esc((n.ai_kit_fields||'')) + '" oninput="setN(\\'ai_kit_fields\\',this.value)" placeholder="字段名，逗号分隔：备注,金额,复核结论">');
    h += row('AI 录入指引', '<textarea rows="2" oninput="setN(\\'ai_kit_prompt\\',this.value)" placeholder="AI 按此指引生成录入草案：如 根据单据内容生成复核结论与备注">' + esc((n.ai_kit_prompt||'')) + '</textarea>');
  }
  if (n.node_type === 'agent') {
    h += row('智能体模式', '<select onchange="setN(\\'agent_mode\\',this.value)">'
      + '<option value="suggest" ' + (n.agent_mode === 'suggest' ? 'selected' : '') + '>建议提交（疑点转人工）</option>'
      + '<option value="auto" ' + (n.agent_mode === 'auto' ? 'selected' : '') + '>自动提交（全自动）</option></select>');
    h += '<div class="fd-tip">🤖 智能体节点：进入即自动核实（必填/引用/金额/知识库）+ AI 疑点分析，全绿自动通过，疑点按模式转人工。</div>';
  }
  if (n.node_type === 'condition') {
    h += '<div class="fd-tip">🔀 条件节点：由流入它的条件边决定走向（无需审批）。</div>';
  }
  if (n.node_type === 'cc') {
    h += row('知会对象', '<input type="text" value="' + esc(n.assignees[0] ? (n.assignees[0].value || '') : '') + '" oninput="setAssigneeValue(this.value)">');
    h += '<div class="fd-tip">👀 抄送节点：只读知会，不产生待办。</div>';
  }
  h += '<div style="height:8px"></div><button style="width:100%;padding:8px;border:1px solid #F7C1C1;border-radius:7px;background:#FCEBEB;color:var(--red-2);font-size:12px;cursor:pointer" onclick="delNode(' + n.id + ')">🗑 删除节点</button>';
  el.innerHTML = h;
}
function renderEdgeProp() {
  var e = state.edges.find(function (x) { return x.id === state.sel; });
  var el = $('fd-prop');
  if (!e) { return; }
  var a = nodeById(e.from_node), b = nodeById(e.to_node);
  var h = '<h4>🔗 连线：' + esc(a ? a.node_name : '?') + ' → ' + esc(b ? b.node_name : '?') + '</h4>';
  h += '<div class="fd-tip">条件为空 = 默认边（无条件走这条）。多条条件边按优先级匹配，未命中走默认边。</div>';
  h += '<div style="margin-top:8px" id="cond-list">' + (e.condition || []).map(function (c, i) {
    return '<div class="p-row">条件 ' + (i + 1) + '<button style="float:right;color:var(--red-2);border:none;background:none;cursor:pointer" onclick="delCond(' + i + ')">✕</button></div>'
      + '<div class="p-row"><input type="text" placeholder="字段（如 amount）" value="' + esc(c.field) + '" oninput="setCond(' + i + ',\\'field\\',this.value)"></div>'
      + '<div class="p-row"><select onchange="setCond(' + i + ',\\'op\\',this.value)">'
      + ['eq=等于','neq=不等于','gt=大于','gte=大于等于','lt=小于','lte=小于等于','contains=包含','empty=为空','not_empty=非空']
        .map(function (o) { var kv = o.split('='); return '<option value="' + kv[0] + '" ' + (c.op === kv[0] ? 'selected' : '') + '>' + kv[1] + '</option>'; }).join('')
      + '</select></div>'
      + '<div class="p-row"><input type="text" placeholder="值" value="' + esc(c.value || '') + '" oninput="setCond(' + i + ',\\'value\\',this.value)"></div>';
  }).join('') + '</div>';
  h += '<button style="padding:6px 12px;border:1px solid #BFDCCD;background:var(--white);color:var(--brand);border-radius:7px;font-size:12px;cursor:pointer" onclick="addCond()">＋ 加条件</button>'
    + '<div style="height:10px"></div><button style="width:100%;padding:8px;border:1px solid #F7C1C1;border-radius:7px;background:#FCEBEB;color:var(--red-2);font-size:12px;cursor:pointer" onclick="delEdge()">🗑 删除连线</button>';
  el.innerHTML = h;
}
function row(label, inner) { return '<div class="p-row"><label>' + label + '</label>' + inner + '</div>'; }
function setN(k, v) { var n = nodeById(state.sel); if (n) { n[k] = v; render(); } }
function setAssigneeType(t) { var n = nodeById(state.sel); if (n) { n.assignees = [{ type: t, value: '' }]; render(); renderNodeProp(); } }
function setAssigneeValue(v) { var n = nodeById(state.sel); if (n) { if (!n.assignees.length) { n.assignees = [{ type: 'org_role', value: '' }]; } n.assignees[0].value = v; } }
function setCond(i, k, v) { var e = state.edges.find(function (x) { return x.id === state.sel; }); if (e) { if (!e.condition) { e.condition = []; } if (!e.condition[i]) { e.condition[i] = { field: '', op: 'eq', value: '' }; } e.condition[i][k] = v; } }
function addCond() { var e = state.edges.find(function (x) { return x.id === state.sel; }); if (e) { if (!e.condition) { e.condition = []; } e.condition.push({ field: '', op: 'eq', value: '' }); renderEdgeProp(); } }
function delCond(i) { var e = state.edges.find(function (x) { return x.id === state.sel; }); if (e) { e.condition.splice(i, 1); renderEdgeProp(); } }
function delEdge() { state.edges = state.edges.filter(function (x) { return x.id !== state.sel; }); state.sel = null; render(); }

/* ─── 保存 ─── */
function saveGraph() {
  // 组装完整图（含 start→第一个节点、末节点→end 的隐含边由后端处理）
  var nodes = state.nodes.map(function (n) { return { id: n.id, node_type: n.node_type, node_name: n.node_name, role_key: n.role_key, mode: n.mode, assignees: n.assignees, timeout_hours: n.timeout_hours, agent_mode: n.agent_mode, hidden_fields: n.hidden_fields || '', readonly_fields: n.readonly_fields || '', edit_fields: n.edit_fields || '', node_script: n.node_script || '', ai_kit: { fields: n.ai_kit_fields || '', prompt: n.ai_kit_prompt || '' }, form_code: n.form_code || '', x: n.x, y: n.y }; });
  var edges = state.edges.map(function (e) { return { from_node: e.from_node, to_node: e.to_node, condition: e.condition || [], priority: e.priority || 0 }; });
  // 找 start/end 虚拟节点 id
  var startN = nodes.find(function (n) { return n.node_type === 'start'; });
  var endN = nodes.find(function (n) { return n.node_type === 'end'; });
  if (!startN || !endN) { msg('需要开始和结束节点', true); return; }
  // 后端拼 start/end 边
  var body = { flow_id: state.fid, name: $('fd-name').value, nodes: nodes, edges: edges, start_id: startN.id, end_id: endN.id };
  msg('保存中…');
  fetch('/api/flows/save-graph', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j.ok) { msg('✅ 已保存 ' + j.nodes + ' 节点 ' + j.edges + ' 边'); if (!state.fid) { state.fid = j.flow_id; } }
      else { msg(j.error || '保存失败', true); }
    })
    .catch(function () { msg('网络错误', true); });
}
function msg(t, isErr) { var m = $('fd-msg'); m.textContent = t; m.className = 'fd-msg' + (isErr ? ' fd-err' : ''); }
</script>
</body>
</html>
