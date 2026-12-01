/* ============================================================
 * 🧩 通用 人员/部门 选择器（单选/多选 · 搜索 · 弹窗）
 * 用法：
 *   openPicker({ type:'person', multi:true, selected:[5,6], onPick:function(ids, names){} })
 *   openPicker({ type:'dept', multi:false, selected:[4], onPick:function(ids, names){} })
 * 数据源：person=/api/emps（员工+账号）/ dept=组织树（orgs）
 * 适用：任何页面 <script src="/assets/picker.js"></script> 后调用
 * ============================================================ */
var Picker = (function () {
  var _data = { person: [], dept: [] };
  var _opts = null;
  var _sel = []; // 已选 id[]
  var _kw = '';

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function load(cb) {
    var p1 = fetch('/api/emps').then(function (r) { return r.json(); }).then(function (j) {
      _data.person = (j.emps || []).map(function (e) {
        return { id: e.id, name: e.name, sub: (e.emp_no || '') + (e.uname ? ' · ' + e.uname : ''), type: 'person', ref: e };
      });
      // 补充：未建档的 portal 用户也能选
      (j.users || []).forEach(function (u) {
        if (!_data.person.some(function (x) { return x.ref.user_id === u.id; })) {
          _data.person.push({ id: -u.id, name: u.display || u.username, sub: '账号 · ' + u.username + '（未建档）', type: 'person', ref: { user_id: u.id } });
        }
      });
    }).catch(function () {});
    var p2 = fetch('/api/org/data').then(function (r) { return r.json(); }).then(function (j) {
      // org/data 返回 tree（嵌套）→ 扁平化；兼容 orgs 数组
      var list = j.orgs || [];
      if (j.tree) { list = []; (function walk(ns){ ns.forEach(function(n){ list.push(n); walk(n.children || []); }); })(j.tree); }
      _data.dept = list.map(function (o) {
        return { id: o.id, name: o.name, sub: '组织 · ' + (o.org_type || ''), type: 'dept', ref: o };
      });
    }).catch(function () {});
    Promise.all([p1, p2]).then(function () { cb && cb(); });
  }

  function renderList() {
    var box = document.getElementById('pk-list'); if (!box) return;
    var src = _data[_opts.type] || [];
    var kw = _kw.toLowerCase();
    var hit = src.filter(function (x) {
      return !kw || (x.name + ' ' + x.sub).toLowerCase().indexOf(kw) >= 0;
    });
    var isMulti = !!_opts.multi;
    box.innerHTML = '';
    if (!hit.length) { box.innerHTML = '<div style="padding:26px;text-align:center;color:#B4B2A9;font-size:12px">无匹配结果</div>'; return; }
    hit.slice(0, 200).forEach(function (x) { // 上限 200，防卡
      var on = _sel.indexOf(x.id) >= 0;
      var d = document.createElement('div');
      d.style.cssText = 'display:flex;align-items:center;gap:10px;padding:9px 12px;cursor:pointer;border-bottom:1px solid #F5F5F2;font-size:12.5px;background:' + (on ? '#E1F5EE' : '#fff') + ';border-radius:8px;margin:2px 6px';
      d.innerHTML = '<input type="' + (isMulti ? 'checkbox' : 'radio') + '" ' + (on ? 'checked' : '') + ' style="accent-color:#0f6e56" onclick="event.stopPropagation()">' +
        '<span style="flex:1"><b>' + esc(x.name) + '</b> <span style="color:#B4B2A9;font-size:11px">' + esc(x.sub) + '</span></span>' +
        (on ? '<span style="color:#0F6E56;font-size:11px">✓ 已选</span>' : '');
      d.onclick = function () { toggle(x); };
      box.appendChild(d);
    });
    if (hit.length > 200) { var m = document.createElement('div'); m.style.cssText = 'padding:8px;text-align:center;color:#B4B2A9;font-size:11px'; m.textContent = '匹配 ' + hit.length + ' 项，仅显示前 200（请细化搜索）'; box.appendChild(m); }
  }

  function toggle(x) {
    var isMulti = !!_opts.multi;
    var idx = _sel.indexOf(x.id);
    if (idx >= 0) { _sel.splice(idx, 1); }
    else {
      if (isMulti) { _sel.push(x.id); }
      else { _sel = [x.id]; }
    }
    renderList(); renderSel();
  }

  function renderSel() {
    var box = document.getElementById('pk-sel'); if (!box) return;
    var src = _data[_opts.type] || [];
    box.innerHTML = '';
    _sel.forEach(function (id) {
      var x = null; src.forEach(function (s) { if (s.id === id) x = s; });
      if (!x) return;
      var t = document.createElement('span');
      t.style.cssText = 'display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:14px;background:#E1F5EE;color:#0F6E56;font-size:12px;border:1px solid #9FE1CB';
      t.innerHTML = esc(x.name) + '<b style="cursor:pointer;color:#A32D2D" onclick="Picker.remove(' + id + ')">×</b>';
      box.appendChild(t);
    });
  }

  function ok() {
    var src = _data[_opts.type] || [];
    var picked = _sel.map(function (id) {
      var x = null; src.forEach(function (s) { if (s.id === id) x = s; });
      return x;
    }).filter(Boolean);
    var ids = picked.map(function (x) { return x.type === 'person' ? (x.ref.user_id || x.ref.id || -x.id) : x.id; });
    var names = picked.map(function (x) { return x.name; });
    close();
    _opts.onPick && _opts.onPick(ids, names, picked);
  }

  function close() {
    var m = document.getElementById('pk-modal');
    if (m) m.remove();
  }

  return {
    remove: function (id) { var i = _sel.indexOf(id); if (i >= 0) { _sel.splice(i, 1); renderList(); renderSel(); } },
    open: function (opts) {
      _opts = opts || {};
      _sel = (_opts.selected || []).slice();
      _kw = '';
      load(function () {
        var title = (_opts.type === 'person' ? '👤 选择人员' : '🏛️ 选择部门') + (opts.multi ? '（多选）' : '（单选）');
        var mk = '<div id="pk-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;z-index:200">' +
          '<div style="background:#fff;border-radius:14px;padding:18px;width:560px;max-width:94vw;max-height:84vh;display:flex;flex-direction:column">' +
          '<div style="display:flex;align-items:center;gap:8px;margin-bottom:10px"><h3 style="margin:0;font-size:15px">' + title + '</h3><span style="flex:1"></span>' +
          '<input id="pk-kw" placeholder="🔍 搜索（姓名/工号/账号/部门名）" style="flex:1;padding:6px 10px;border:1px solid #E4E2DA;border-radius:8px;font-size:12px;outline:none" oninput="Picker.kw(this.value)">' +
          '<button onclick="Picker.close()" style="padding:6px 12px;border:1px solid #E4E2DA;border-radius:8px;background:none;cursor:pointer;font-size:12px">×</button></div>' +
          '<div id="pk-list" style="flex:1;overflow-y:auto;border:1px solid #F0EFEC;border-radius:10px;min-height:240px;max-height:44vh"></div>' +
          '<div style="display:flex;align-items:center;gap:6px;margin-top:10px;min-height:26px"><span style="font-size:11px;color:#B4B2A9">已选：</span><span id="pk-sel" style="display:flex;gap:5px;flex-wrap:wrap;flex:1"></span></div>' +
          '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px">' +
          '<button onclick="Picker.close()" style="padding:7px 18px;border:1px solid #E4E2DA;border-radius:8px;background:none;cursor:pointer;font-size:12.5px">取消</button>' +
          '<button onclick="Picker.ok()" style="padding:7px 18px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:12.5px">✓ 确定</button></div>' +
          '</div></div>';
        document.body.insertAdjacentHTML('beforeend', mk);
        renderList(); renderSel();
      });
    },
    kw: function (v) { _kw = v || ''; renderList(); },
    close: close,
    ok: ok
  };
})();
