/* 鲜锋 · 组织权限中心交互（组织树 + 角色 + 多任职 + 四级流程） */
(function () {
  'use strict';
  var state = { tree: [], users: [], sel: null, flat: {}, dragId: 0 };
  /* SEL-BRIDGE · 2026-09-24：在【脚本加载时】即定义稳定读取接口
     ── 由来：原实现把 __orgSelId 定义在 selectOrg() 函数内 ⇒ 只有点过节点才存在
        ⇒ 外部模块（如 org-tpl.js）在初始化时读不到 ⇒ 表现为"选了也不管用"。
     ── 修法：加载即定义；内部读 state.sel（点击后会自然更新）。 */
  window.__orgSelId = function () { return state.sel ? state.sel.id : 0; };
  window.__orgSelName = function () { return state.sel ? state.sel.name : ''; };
  var ORG_ICON = { group: '🏢', company: '🏭', department: '🏛', team: '👥', site: '📍' };
  var ORG_TYPE_NAME = { group: '集团', company: '公司', department: '部门', team: '团队', site: '地点' };
  var FLOW_ROLES = [
    { code: 'clerk', name: '职员', duty: '经办' },
    { code: 'supervisor', name: '主管', duty: '复核' },
    { code: 'manager', name: '经理', duty: '审核' },
    { code: 'director', name: '总监', duty: '核定' },
  ];

  function $(id) { return document.getElementById(id); }
  function el(tag, cls, html) { var n = document.createElement(tag); if (cls) n.className = cls; if (html != null) n.innerHTML = html; return n; }
  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
  function api(url, opt) {
    return fetch(url, opt || {}).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { throw new Error((j.error || {}).message || '操作失败'); }
      return j;
    });
  }
  function hint(msg, isErr) {
    var h = $('oc-hint');
    h.textContent = msg;
    h.style.color = isErr ? 'var(--red)' : 'var(--brand)';
    setTimeout(function () { h.textContent = ''; }, 4000);
  }
  function usersOf() {
    return state.users.map(function (u) {
      return '<option value="' + u.id + '">' + esc(u.display || u.username) + '（' + esc(u.username) + '）</option>';
    }).join('');
  }

  /* ===== 组织树渲染 ===== */
  function renderTree() {
    var box = $('oc-tree');
    box.innerHTML = '';
    if (!state.tree.length) {
      box.appendChild(el('div', 'org-none', '暂无组织。点下方「+ 集团/公司」建立集团与公司。'));
      return;
    }
    state.tree.forEach(function (o) { box.appendChild(nodeEl(o, 0)); });
  }
  function nodeEl(o, depth) {
    state.flat[o.id] = o;
    var wrap = el('div', 'org-node');
    var row = el('div', 'org-row' + (state.sel && state.sel.id === o.id ? ' sel' : ''));
    row.setAttribute('data-id', o.id);   /* 供 DOM 兜底读取当前组织 */
    row.style.paddingLeft = (8 + depth * 16) + 'px';
    row.appendChild(el('span', 'org-ico', ORG_ICON[o.org_type] || '📁'));
    row.appendChild(el('span', 'org-name', esc(o.name)));
    row.appendChild(el('span', 'org-type', ORG_TYPE_NAME[o.org_type] || o.org_type));
    var meta = el('span', 'org-meta');
    meta.innerHTML = '<b>' + (o.roles || []).length + '</b>角 <b>' + (o.posts || []).length + '</b>人';
    row.appendChild(meta);
    row.addEventListener('click', function () { selectOrg(o.id); });
    /* 🔀 拖拽移动（2026-09-24 掘其用 · 改善 E）：把节点拖到另一节点上 ⇒ 成为其下级（改 parent_id）。
       ⚠️ 安全：①不允许拖到自己或自己的后代（防环）②松手时二次确认 ③失败即回滚视图（重新拉取）。 */
    row.draggable = true;
    row.addEventListener('dragstart', function (ev) {
      ev.stopPropagation();
      state.dragId = o.id;
      try { ev.dataTransfer.setData('text/plain', String(o.id)); } catch (e) {}
      row.classList.add('dragging');
    });
    row.addEventListener('dragend', function () { row.classList.remove('dragging'); state.dragId = 0; });
    row.addEventListener('dragover', function (ev) {
      if (!state.dragId || state.dragId === o.id || isDescendant(state.dragId, o.id)) { return; }
      ev.preventDefault(); ev.stopPropagation();
      row.classList.add('drop-target');
    });
    row.addEventListener('dragleave', function () { row.classList.remove('drop-target'); });
    row.addEventListener('drop', function (ev) {
      ev.preventDefault(); ev.stopPropagation();
      row.classList.remove('drop-target');
      var fromId = state.dragId;
      if (!fromId || fromId === o.id) { return; }
      if (isDescendant(fromId, o.id)) { hint('不能把组织移动到它自己的下级里', true); return; }
      var from = state.flat[fromId];
      if (!confirm('把「' + (from ? from.name : fromId) + '」移动为「' + o.name + '」的下级？')) { return; }
      api('/api/org/save', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type: 'org', id: fromId, code: (from && from.code) || '', name: (from && from.name) || '', org_type: (from && from.org_type) || 'department', parent_id: o.id })
      }).then(function () { hint('已移动'); return load(); }).catch(function (e) { hint(e.message, true); load(); });
    });
    wrap.appendChild(row);
    if (o.children && o.children.length) {
      var ch = el('div', 'org-children');
      o.children.forEach(function (c) { ch.appendChild(nodeEl(c, depth + 1)); });
      wrap.appendChild(ch);
    }
    return wrap;
  }
  /* 判 b 是否为 a 的后代（防拖拽成环） */
  function isDescendant(aId, bId) {
    var a = state.flat[aId];
    if (!a) { return false; }
    var stack = (a.children || []).slice();
    while (stack.length) {
      var n = stack.pop();
      if (n.id === bId) { return true; }
      if (n.children && n.children.length) { stack = stack.concat(n.children); }
    }
    return false;
  }

  /* ===== 右侧面板 ===== */
  function selectOrg(id) {
    state.sel = state.flat[id];
    state.tree.forEach(function (o) { o.el && false; });
    renderTree();
    renderPanel();
  }
  function renderPanel() {
    var o = state.sel;
    var panel = $('oc-panel');
    if (!o) { return; }
    var p = el('div');
    p.appendChild(el('div', 'sec-title', ORG_ICON[o.org_type] + ' ' + esc(o.name) + '　<span style="font-size:12px;color:var(--sub);font-weight:400">' + esc(o.code) + ' · ' + (ORG_TYPE_NAME[o.org_type] || o.org_type) + (o.org_type === 'company' ? ' · 数据隔离边界' : '') + '</span>'));
    var grid = el('div', 'org-detail-grid');
    grid.innerHTML = '<div><label>编码</label>' + esc(o.code) + '</div>' +
      '<div><label>类型</label>' + esc(ORG_TYPE_NAME[o.org_type] || o.org_type) + '</div>' +
      '<div><label>所属公司</label>' + esc(companyName(o.company_id)) + '</div>' +
      '<div><label>业务域</label>' + esc(o.domains || '—') + '</div>' +
      '<div><label>备注</label>' + esc(o.note || '—') + '</div>';
    p.appendChild(grid);

    /* 编辑表单 */
    var form = el('div', 'form-card');
    form.innerHTML = '<div class="form-row"><label>名称</label><input id="f-name" value="' + esc(o.name) + '"></div>' +
      '<div class="form-row"><label>编码</label><input id="f-code" value="' + esc(o.code) + '"></div>' +
      '<div class="form-row"><label>业务域</label><select id="f-domains"><option value="">— 不限定 —</option>' + domainOptions(o.domains) + '</select></div>' +
      '<div class="form-row"><label>备注</label><input id="f-note" value="' + esc(o.note || '') + '"></div>' +
      '<div class="form-row"><label>状态</label><select id="f-status"><option value="active"' + (o.status !== 'disabled' ? ' selected' : '') + '>启用</option><option value="disabled"' + (o.status === 'disabled' ? ' selected' : '') + '>停用</option></select></div>' +
      '<button class="btn mini" id="f-save">保存修改</button> ';
    p.appendChild(form);

    /* 岗位角色 */
    p.appendChild(el('div', 'sec-title', '岗位角色 <button class="btn mini ghost" id="add-role">+ 添加角色</button>'));
    var chain = el('div', 'flow-chain');
    chain.innerHTML = '四级流程：' + FLOW_ROLES.map(function (r) { return '<span>' + r.name + '（' + r.duty + '）</span>'; }).join('');
    p.appendChild(chain);
    if (!(o.roles || []).length) {
      p.appendChild(el('div', 'org-none', '暂无角色，点「+ 添加角色」配置'));
    }
    (o.roles || []).forEach(function (r) {
      var row = el('div', 'item-row');
      var tagType = r.role_type === 'func' ? '通用职能' : '流程角色';
      row.innerHTML = '<span class="tag ' + (r.role_type === 'func' ? 'func' : 'flow') + '">' + tagType + '</span>' +
        '<div class="grow"><b>' + esc(r.role_name) + '</b> <span class="sub">' + esc(r.role_code) + (r.domain ? ' · ' + esc(r.domain) : '') + '</span></div>' +
        '<button class="btn mini danger" data-del="role:' + r.id + '">删除</button>';
      p.appendChild(row);
    });

    /* 人员任职 */
    p.appendChild(el('div', 'sec-title', '人员任职 <button class="btn mini ghost" id="add-post">+ 分配人员</button>'));
    if (!(o.posts || []).length) {
      p.appendChild(el('div', 'org-none', '暂无任职人员，点「+ 分配人员」'));
    }
    (o.posts || []).forEach(function (po) {
      var row = el('div', 'item-row');
      var roleName = po.role_name ? '<b>' + esc(po.role_name) + '</b>' : '<b>成员</b>';
      row.innerHTML = '<span class="tag flow">' + (po.role_name || '成员') + '</span>' +
        '<div class="grow">' + esc(po.display || po.username) + ' <span class="sub">@' + esc(po.username) + (po.is_primary ? ' · 默认任职' : '') + '</span></div>' +
        '<button class="btn mini danger" data-del="post:' + po.id + '">解任</button>';
      p.appendChild(row);
    });

    panel.innerHTML = '';
    panel.appendChild(p);

    $('f-save').addEventListener('click', function () { saveOrg(); });
    $('add-role').addEventListener('click', function () { roleModal(); });
    $('add-post').addEventListener('click', function () { postModal(); });
    panel.querySelectorAll('[data-del]').forEach(function (b) {
      b.addEventListener('click', function () {
        var kv = b.getAttribute('data-del').split(':');
        if (!confirm('确认删除该' + (kv[0] === 'role' ? '角色（任职同步解除）' : '任职') + '？')) { return; }
        api('/api/org/delete', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ type: kv[0], id: +kv[1] }) })
          .then(load).then(function () { hint('已删除'); }).catch(function (e) { hint(e.message, true); });
      });
    });
  }
  function companyName(cid) {
    if (!cid) { return '—'; }
    var o = state.flat[cid];
    return o ? o.name : ('#' + cid);
  }
  function domainOptions(sel) {
    var D = ['研发', '生产', '采购', '仓储', '销售', '财务', '人力'];
    return D.map(function (d) { return '<option value="' + d + '"' + (String(sel).indexOf(d) >= 0 ? ' selected' : '') + '>' + d + '</option>'; }).join('');
  }

  /* ===== 保存组织 ===== */
  function saveOrg() {
    var o = state.sel;
    api('/api/org/save', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ type: 'org', id: o.id, code: $('f-code').value.trim(), name: $('f-name').value.trim(), org_type: o.org_type, parent_id: o.parent_id, company_id: o.company_id, domains: $('f-domains').value, note: $('f-note').value.trim(), status: $('f-status').value })
    }).then(function () { hint('已保存'); return load(); }).catch(function (e) { hint(e.message, true); });
  }

  /* ===== 弹窗：新建组织 ===== */
  function orgModal(parent, type) {
    var mask = el('div', 'modal-mask');
    var m = el('div', 'modal');
    var typeName = ORG_TYPE_NAME[type] || '组织';
    m.innerHTML = '<h3>新建' + typeName + '</h3>' +
      '<div class="form-row"><label>名称</label><input id="m-name" placeholder="如 ' + (type === 'company' ? '鲜锋调味品公司' : type === 'site' ? '成都工厂' : '研发部') + '"></div>' +
      '<div class="form-row"><label>编码</label><input id="m-code" placeholder="自动生成可不填"></div>' +
      (type === 'company' ? '<div class="form-row"><label>业务域</label><select id="m-domains"><option value="">— 不限定 —</option>' + domainOptions('') + '</select></div>' : '') +
      '<div class="form-row"><label>备注</label><input id="m-note" placeholder="用途说明"></div>' +
      '<button class="btn" id="m-ok">创建</button> <button class="btn cancel" id="m-cancel">取消</button><div class="err-tip"></div>';
    mask.appendChild(m);
    document.body.appendChild(mask);
    $('m-cancel').addEventListener('click', function () { mask.remove(); });
    $('m-ok').addEventListener('click', function () {
      var code = $('m-code').value.trim();
      var name = $('m-name').value.trim();
      if (!name) { mask.querySelector('.err-tip').textContent = '名称必填'; return; }
      api('/api/org/save', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type: 'org', code: code, name: name, org_type: type, parent_id: parent ? parent.id : 0, company_id: parent && parent.org_type !== 'company' ? parent.company_id : 0, domains: $('m-domains') ? $('m-domains').value : '' , note: $('m-note').value.trim() })
      }).then(function (j) { mask.remove(); hint('已创建'); return load(); }).then(function () { selectOrgByType(type); }).catch(function (e) { mask.querySelector('.err-tip').textContent = e.message; });
    });
  }
  function selectOrgByType(type) {
    // 新建后定位：取第一个该类型节点
    var found = null;
    Object.keys(state.flat).forEach(function (id) { if (!found && state.flat[id].org_type === type) { found = state.flat[id]; } });
    if (found) { selectOrg(found.id); }
  }

  /* ===== 弹窗：添加角色 ===== */
  function roleModal() {
    var o = state.sel;
    var mask = el('div', 'modal-mask');
    var m = el('div', 'modal');
    m.innerHTML = '<h3>添加岗位角色 · ' + esc(o.name) + '</h3>' +
      '<div class="form-row"><label>角色类型</label><select id="r-type"><option value="flow">四级流程角色</option><option value="func">通用职能角色</option></select></div>' +
      '<div class="form-row"><label>角色</label><select id="r-code">' + FLOW_ROLES.map(function (r) { return '<option value="' + r.code + '">' + r.name + '（' + r.duty + '）</option>'; }).join('') + '</select></div>' +
      '<div class="form-row" id="r-func-row" style="display:none"><label>职能名</label><input id="r-func-name" placeholder="考勤 / 出纳 / 法律 / 采购…"></div>' +
      '<div class="form-row"><label>业务域</label><select id="r-domain"><option value="">— 不限定 —</option>' + domainOptions('') + '</select></div>' +
      '<button class="btn" id="r-ok">添加</button> <button class="btn cancel" id="r-cancel">取消</button><div class="err-tip"></div>';
    mask.appendChild(m);
    document.body.appendChild(mask);
    var typeSel = $('r-type');
    typeSel.addEventListener('change', function () { $('r-func-row').style.display = typeSel.value === 'func' ? '' : 'none'; });
    $('r-cancel').addEventListener('click', function () { mask.remove(); });
    $('r-ok').addEventListener('click', function () {
      var isFunc = typeSel.value === 'func';
      var code = isFunc ? '' : $('r-code').value;
      var name = isFunc ? $('r-func-name').value.trim() : $('r-code').selectedOptions[0].textContent.split('（')[0];
      if (!name) { mask.querySelector('.err-tip').textContent = '角色名必填'; return; }
      api('/api/org/save', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type: 'role', org_id: o.id, role_code: code, role_name: name, role_type: typeSel.value, domain: $('r-domain').value })
      }).then(function () { mask.remove(); hint('角色已添加'); return load(); }).then(function () { selectOrg(o.id); }).catch(function (e) { mask.querySelector('.err-tip').textContent = e.message; });
    });
  }

  /* ===== 弹窗：分配任职 ===== */
  function postModal() {
    var o = state.sel;
    var mask = el('div', 'modal-mask');
    var m = el('div', 'modal');
    m.innerHTML = '<h3>分配任职 · ' + esc(o.name) + '</h3>' +
      '<div class="form-row"><label>人员</label><select id="p-user">' + usersOf() + '</select></div>' +
      '<div class="form-row"><label>岗位</label><select id="p-role"><option value="0">— 普通成员 —</option>' + (o.roles || []).map(function (r) { return '<option value="' + r.id + '">' + esc(r.role_name) + '（' + esc(r.role_type === 'func' ? '职能' : '流程') + '）</option>'; }).join('') + '</select></div>' +
      '<div class="form-row"><label>默认任职</label><select id="p-primary"><option value="0">否</option><option value="1">是</option></select></div>' +
      '<button class="btn" id="p-ok">分配</button> <button class="btn cancel" id="p-cancel">取消</button><div class="err-tip"></div>';
    mask.appendChild(m);
    document.body.appendChild(mask);
    $('p-cancel').addEventListener('click', function () { mask.remove(); });
    $('p-ok').addEventListener('click', function () {
      api('/api/org/save', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type: 'post', user_id: +$('p-user').value, org_id: o.id, role_id: +$('p-role').value, is_primary: +$('p-primary').value })
      }).then(function () { mask.remove(); hint('任职已分配'); return load(); }).then(function () { selectOrg(o.id); }).catch(function (e) { mask.querySelector('.err-tip').textContent = e.message; });
    });
  }

  /* ===== 加载 ===== */
  function load() {
    state.flat = {};
    return api('/api/org/data').then(function (j) {
      state.tree = j.tree;
      state.users = j.users;
      renderTree();
      if (state.sel) {
        state.sel = state.flat[state.sel.id] || null;
        if (state.sel) { renderPanel(); }
      }
    });
  }

  /* ===== 初始化 ===== */
  $('oc-add-root').addEventListener('click', function () { orgModal(null, 'company'); });
  $('oc-add-child').addEventListener('click', function () {
    if (!state.sel) { hint('先选择左侧组织节点', true); return; }
    orgModal(state.sel, 'department');
  });
  $('oc-add-site').addEventListener('click', function () { orgModal(state.sel, 'site'); });

  load().catch(function (e) { $('oc-tree').innerHTML = '<div class="org-none">加载失败：' + esc(e.message) + '</div>'; });
})();
