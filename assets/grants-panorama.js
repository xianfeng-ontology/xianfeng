/* 📊 授权全景矩阵 + 覆盖率体检 + 越权检测（P0 · 2026-09-28 掘其用）
   ── 独立文件（不嵌 PHP echo）⇒ 避开"PHP 字符串引号地狱"（本项目已多次踩坑）
   ── 依赖：页面内已定义的全局 APPS / USERS / TABS / GRANTS / MODES / esc()
   ── 三个能力：
      ① 全景矩阵：用户 × APP × 页签 × 模式，一屏看全"谁有什么"
      ② 覆盖率体检：显示"配了但未接入"的比例（防"看起来配了"·借衡有据反形式尺子）
      ③ 越权检测：列出"portal_apps.roles 声明可见 > app_grants 实际授权"的项（借守如铁越权视角） */
(function () {
  function ready(fn) {
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
    else { fn(); }
  }

  ready(function () {
    var btn = document.getElementById('dm-pan');
    if (!btn) { console.warn('[grants-panorama] 未找到 #dm-pan 按钮'); return; }
    btn.addEventListener('click', function () {
      window.curDim = 2;
      window.curKey = '';
      var r = document.getElementById('dm-res'), s = document.getElementById('dm-sub');
      if (r) { r.className = ''; }
      if (s) { s.className = ''; }
      btn.className = 'on';
      var kw = document.getElementById('kw'); if (kw) { kw.value = ''; }
      renderPanorama();
    });

    // 供 dim() 复位时使用（点其它维度时清掉全景态）
    window.__grantsPanoramaReset = function () { var b = document.getElementById('dm-pan'); if (b) { b.className = ''; } };
  });

  function esc2(s) { return (typeof window.esc === 'function') ? window.esc(s) : String(s == null ? '' : s); }

  function renderPanorama() {
    var APPS = window.APPS || [], USERS = window.USERS || [], TABS = window.TABS || [], GRANTS = window.GRANTS || [], MODES = window.MODES || {};
    var main = document.getElementById('main');

    /* ===== ① 授权全景矩阵（用户 × APP）===== */
    var byUserApp = {};
    GRANTS.forEach(function (g) {
      var targets = [];
      if (g.target_type === '*') {
        USERS.forEach(function (u) { targets.push(u.username); });
      } else if (g.target_type === 'user') {
        targets.push(g.target);
      } else if (g.target_type === 'role') {
        USERS.forEach(function (u) { if (u.role === g.target) { targets.push(u.username); } });
      }
      targets.forEach(function (un) {
        var k = un + '|' + g.app_code;
        if (!byUserApp[k] || lvl(g.mode) > lvl(byUserApp[k].mode)) {
          byUserApp[k] = { mode: g.mode, scope: g.scope, tab_no: g.tab_no, src: g.target_type };
        }
      });
    });

    var h = '';
    h += '<h3>📊 授权全景矩阵 <span class="tag">' + USERS.length + ' 用户 × ' + APPS.length + ' APP</span></h3>';

    h += '<div style="overflow:auto;max-height:60vh;border:1px solid var(--line);border-radius:10px">';
    h += '<table style="border-collapse:collapse;font-size:11.5px;width:max-content;min-width:100%">';
    h += '<thead><tr><th style="position:sticky;left:0;background:#FAF9F6;padding:6px 8px;border-bottom:1px solid var(--line);text-align:left">用户 \\ APP</th>';
    APPS.forEach(function (a) {
      h += '<th title="' + esc2(a.code + ' ' + a.name) + '" style="padding:4px 6px;border-bottom:1px solid var(--line);background:#FAF9F6;white-space:nowrap">' + esc2(a.code) + '</th>';
    });
    h += '</tr></thead><tbody>';
    USERS.forEach(function (u) {
      h += '<tr><td style="position:sticky;left:0;background:#fff;padding:5px 8px;border-bottom:1px solid #f2f0ea;white-space:nowrap"><b>' + esc2(u.username) + '</b> <span style="color:var(--sub)">' + esc2(u.role) + '</span></td>';
      APPS.forEach(function (a) {
        var g = byUserApp[u.username + '|' + a.code];
        if (g) {
          var cls = 'mode-' + g.mode[0];
          h += '<td class="' + cls + '" style="text-align:center;padding:4px 6px;border-bottom:1px solid #f2f0ea" title="' + esc2(MODES[g.mode] || g.mode) + (g.tab_no ? ' · 页签' + g.tab_no : '') + '">' + esc2((MODES[g.mode] || g.mode).slice(0, 2)) + '</td>';
        } else {
          h += '<td style="text-align:center;padding:4px 6px;border-bottom:1px solid #f2f0ea;color:#d1d5db">·</td>';
        }
      });
      h += '</tr>';
    });
    h += '</tbody></table></div>';
    h += '<div class="hint" style="margin:6px 0 18px">图例：<span class="mode-r">只读</span> <span class="mode-s">敏感</span> <span class="mode-w">可写</span> · 悬停看详情</div>';

    /* ===== ② 覆盖率体检（借衡有据"反形式六把尺子"）===== */
    var appsWithGrant = {};
    var appCodeSet = {};
    APPS.forEach(function (a) { appCodeSet[a.code] = 1; });
    GRANTS.forEach(function (g) {
      /* 只统计【真实存在的 APP】·排除孤儿授权（否则会出现分子>分母）*/
      if (appCodeSet[g.app_code]) { appsWithGrant[g.app_code] = 1; }
    });
    var covered = Object.keys(appsWithGrant).length;
    var covPct = APPS.length ? Math.round(covered * 100 / APPS.length) : 0;
    var tabGranted = {};
    GRANTS.forEach(function (g) { if (g.tab_no) { tabGranted[g.app_code + g.tab_no] = 1; } });
    var tabCovered = Object.keys(tabGranted).length;
    var tabPct = TABS.length ? Math.round(tabCovered * 100 / TABS.length) : 0;

    h += '<h3>🔍 覆盖率体检 <span class="tag">防"看起来配了"</span></h3>';
    h += '<div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:18px">';
    h += card('APP 授权覆盖', covered + ' / ' + APPS.length, covPct, '有授权记录的 APP 占比');
    h += card('页签级授权覆盖', tabCovered + ' / ' + TABS.length, tabPct, '有页签级授权的页签占比');
    h += card('未授权 APP', (APPS.length - covered) + ' 个', 100 - covPct, '无任何授权记录（仅 admin/roles 声明的可见）', true);
    h += card('授权记录总数', GRANTS.length + ' 条', null, '含 APP 级 / 页签级 / 业务域级');
    h += '</div>';
    h += '<div class="hint" style="margin-bottom:18px">⚠️ 说明：<b>覆盖率低 ≠ 一定有问题</b> —— 平台另有 <code>portal_apps.roles</code>（按角色声明可见）作为主闸；本表反映的是<b>授权中心这条通道</b>的使用情况。</div>';

    /* ===== ③ 越权检测（借守如铁越权视角）===== */
    /* 判据：portal_apps.roles 声明"某角色可见"，但 app_grants 里该角色/用户无对应授权 ⇒ 潜在不一致 */
    var issues = [];
    APPS.forEach(function (a) {
      var rolesDeclared = (a.roles || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
      if (!rolesDeclared.length) { return; }
      if (rolesDeclared.indexOf('*') >= 0) { return; }   /* 全员可见 ⇒ 无需授权 */
      var grantedRoles = {};
      GRANTS.forEach(function (g) {
        if (g.app_code !== a.code) { return; }
        if (g.target_type === '*' || g.target_type === 'role') { grantedRoles[g.target] = g.mode; }
      });
      var gaps = rolesDeclared.filter(function (rc) { return !(rc in grantedRoles); });
      if (gaps.length) {
        issues.push({ code: a.code, name: a.name, roles: rolesDeclared, gaps: gaps });
      }
    });

    /* ===== ④ 孤儿授权检测（2026-09-28 新增·实测发现 D5）===== */
    var appCodes = {};
    APPS.forEach(function (a) { appCodes[a.code] = 1; });
    var orphans = [];
    var seenOrphan = {};
    GRANTS.forEach(function (g) {
      if (g.scope === 'domain') { return; }   /* 业务域授权另论 */
      if (appCodes[g.app_code]) { return; }
      var key = g.app_code + '|' + g.mode;
      if (seenOrphan[key]) { return; }
      seenOrphan[key] = 1;
      orphans.push(g);
    });
    h += '<h3>👻 孤儿授权检测 <span class="tag">指向不存在的对象</span></h3>';
    if (!orphans.length) {
      h += '<div class="empty" style="padding:14px">✅ 未发现孤儿授权</div>';
    } else {
      h += '<div class="hint" style="margin-bottom:8px">共 <b>' + orphans.length + '</b> 条授权指向的 <code>app_code</code> <b>既不在 portal_apps、也不在 sys_roles</b> ⇒ 悬空记录，建议清理。</div>';
      h += '<table style="width:100%;border-collapse:collapse;font-size:12px"><thead><tr><th style="text-align:left;padding:6px 8px">id</th><th style="text-align:left;padding:6px 8px">app_code</th><th style="text-align:left;padding:6px 8px">scope</th><th style="text-align:left;padding:6px 8px">target</th><th style="text-align:left;padding:6px 8px">mode</th></tr></thead><tbody>';
      orphans.forEach(function (g) {
        h += '<tr><td style="padding:5px 8px;border-top:1px solid #f2f0ea">#' + esc2(g.id) + '</td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea;color:#b91c1c"><b>' + esc2(g.app_code) + '</b></td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea">' + esc2(g.scope) + '</td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea">' + esc2(g.target_type + '=' + g.target) + '</td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea">' + esc2(g.mode) + '</td></tr>';
      });
      h += '</tbody></table>';
    }
    h += '<div style="height:14px"></div>';
    h += '<h3>🛡 越权/不一致检测 <span class="tag">守如铁视角</span></h3>';
    if (!issues.length) {
      h += '<div class="empty" style="padding:14px">✅ 未发现"角色声明可见但无授权记录"的项</div>';
    } else {
      h += '<div class="hint" style="margin-bottom:8px">共 <b>' + issues.length + '</b> 个 APP 存在"<b>roles 声明可见、但授权中心无对应记录</b>"的情形 —— 这类 APP 实际由 <code>portal_apps.roles</code> 主闸放行，<b>授权中心管不到</b>。</div>';
      h += '<table style="width:100%;border-collapse:collapse;font-size:12px"><thead><tr><th style="text-align:left;padding:6px 8px">APP</th><th style="text-align:left;padding:6px 8px">declared roles</th><th style="text-align:left;padding:6px 8px">缺授权记录的角色</th></tr></thead><tbody>';
      issues.slice(0, 30).forEach(function (it) {
        h += '<tr><td style="padding:5px 8px;border-top:1px solid #f2f0ea"><b>' + esc2(it.code) + '</b> ' + esc2(it.name) + '</td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea;color:var(--sub)">' + esc2(it.roles.join(', ')) + '</td>';
        h += '<td style="padding:5px 8px;border-top:1px solid #f2f0ea;color:#b45309">' + esc2(it.gaps.join(', ')) + '</td></tr>';
      });
      h += '</tbody></table>';
      if (issues.length > 30) { h += '<div class="hint" style="margin-top:6px">… 另有 ' + (issues.length - 30) + ' 项未列出</div>'; }
    }

    main.innerHTML = h;
  }

  function lvl(m) { return m === 'write' ? 3 : (m === 'sec' ? 2 : 1); }

  function card(title, value, pct, desc, warn) {
    var bar = '';
    if (pct !== null && pct !== undefined) {
      var color = pct >= 80 ? '#15803d' : (pct >= 40 ? '#b45309' : '#b91c1c');
      bar = '<div style="height:5px;background:#eee;border-radius:3px;margin-top:6px"><div style="height:5px;width:' + pct + '%;background:' + color + ';border-radius:3px"></div></div>';
    }
    return '<div style="flex:1;min-width:190px;border:1px solid var(--line);border-radius:10px;padding:10px 12px">' +
      '<div style="font-size:11.5px;color:var(--sub)">' + esc2(title) + '</div>' +
      '<div style="font-size:19px;font-weight:600;margin:3px 0;' + (warn ? 'color:#b91c1c' : '') + '">' + esc2(value) + '</div>' +
      bar +
      '<div style="font-size:11px;color:var(--sub);margin-top:5px">' + esc2(desc || '') + '</div></div>';
  }

  window.__grantsRenderPanorama = renderPanorama;
  /* 全局入口（页面按钮 onclick 调用）*/
  window.__grantsShowPanorama = function () {
    window.curDim = 2; window.curKey = '';
    var r = document.getElementById('dm-res'), s = document.getElementById('dm-sub'), b = document.getElementById('dm-pan');
    if (r) { r.className = ''; }
    if (s) { s.className = ''; }
    if (b) { b.className = 'on'; }
    var kw = document.getElementById('kw'); if (kw) { kw.value = ''; }
    var sl = document.getElementById('side-list'); if (sl) { sl.innerHTML = '<div class="hint" style="padding:10px">全景视图请看右侧主区</div>'; }
    renderPanorama();
  };
})();