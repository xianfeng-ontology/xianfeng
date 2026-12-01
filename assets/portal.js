/* 鲜锋 · 企业工作台交互（桌面网格 / 页签 / 命令框 / 扫码 / 头像菜单 / 待办角标） */
(function () {
  'use strict';

  var state = { apps: [], tabs: [], activeTab: null, domains: [], domain: null };

  /* ===== 工具 ===== */
  function el(id) { return document.getElementById(id); }
  function escHtml(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  /* 每页签独立 iframe（保活：隐藏不销毁，切换不重载） */
  function ensureFrame(tab) {
    if (tab.frame) { return tab.frame; }
    var f = document.createElement('iframe');
    f.className = 'tab-frame';
    f.setAttribute('data-tab', tab.id);
    el('frame-stack').appendChild(f);
    tab.frame = f;
    // SSO：引擎页签经 ticket 自动登录（secret 不出浏览器，服务端换票）
    if (tab.engine) {
      f.src = 'about:blank';
      var hint = document.createElement('div');
      hint.style.cssText = 'position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#6b7280;font-size:13px;background:#f6f7f9';
      hint.textContent = '⏳ 正在单点登录…';
      el('frame-stack').appendChild(hint);
      fetch('/api/sso-ticket?engine=' + encodeURIComponent(tab.engine) + '&url=' + encodeURIComponent(tab.url))
        .then(function (r) { return r.json(); })
        .then(function (j) {
          hint.remove();
          if (j.ok && j.sso_url) {
            f.src = j.sso_url;
          } else {
            f.src = tab.url; // 换票失败降级：直连（引擎内再登录一次）
          }
        })
        .catch(function () { hint.remove(); f.src = tab.url; });
    } else {
      f.src = tab.url;
    }
    return f;
  }
  function showFrame(id) {
    el('frame-stack').querySelectorAll('iframe').forEach(function (f) {
      var show = f.getAttribute('data-tab') === id;
      f.style.visibility = show ? 'visible' : 'hidden';
      f.style.pointerEvents = show ? 'auto' : 'none';
    });
  }

  function openTab(app) {
    // 同 app 已开 → 激活
    var exist = state.tabs.find(function (t) { return t.code === app.code; });
    if (exist) { activateTab(exist.id); return; }
    /* 🛡️ url 空/根路径的 app 不允许开 iframe（防桌面套桌面/空白页）——2026-08-17 */
    var u = (app.url || '').trim();
    if (u === '' || u === '/' || u === '/index.php' || u === 'null') {
      toast('该应用暂无直达地址（' + (app.name || app.code || '?') + '），请从表单中心进入');
      return;
    }
    var tab = { id: 't' + Date.now(), code: app.code, name: app.name, icon: app.icon, url: u, engine: app.engine || '', frame: null };
    state.tabs.push(tab);
    if (state.activeTab) { state.activeTab = null; }
    renderTabs();
    refreshDesktopMarks();
    activateTab(tab.id);
  }
  function activateTab(id) {
    var tab = state.tabs.find(function (t) { return t.id === id; });
    if (!tab) { return; }
    state.activeTab = tab.id;
    ensureFrame(tab);
    showFrame(tab.id);
    el('tab-view').classList.remove('hidden');
    el('desktop-view').classList.add('hidden');
    renderTabs();
  }
  function closeTab(id) {
    var idx = state.tabs.findIndex(function (t) { return t.id === id; });
    if (idx < 0) { return; }
    var tab = state.tabs[idx];
    if (tab.frame) { tab.frame.remove(); }
    state.tabs.splice(idx, 1);
    if (state.activeTab === id) {
      state.activeTab = null;
      if (state.tabs.length) {
        activateTab(state.tabs[Math.max(0, idx - 1)].id);
      } else {
        el('tab-view').classList.add('hidden');
        el('desktop-view').classList.remove('hidden');
      }
    }
    renderTabs();
    refreshDesktopMarks();
  }
  function renderTabs() {
    var box = el('tabs');
    box.innerHTML = '';
    state.tabs.forEach(function (t) {
      var d = document.createElement('div');
      d.className = 'tab' + (t.id === state.activeTab ? ' active' : '');
      d.innerHTML = '<span>' + t.icon + '</span><span class="tab-name">' + t.name + '</span><button class="tab-close" title="关闭">×</button>';
      d.querySelector('.tab-name').addEventListener('click', function () { activateTab(t.id); });
      d.querySelector('.tab-close').addEventListener('click', function (ev) { ev.stopPropagation(); closeTab(t.id); });
      box.appendChild(d);
    });
  }

  /* ===== 桌面层（九大业务域分组磁贴 + 运行标记） ===== */
  function renderDesktop() {
    if (typeof hideBootHint === 'function') { hideBootHint(); } /* renderDesktop 强制清重连提示 */
    var box = el('desktop-grid');
    box.innerHTML = '';
    var doms = ['研发', '销售', '采购', '仓储', '生产', '质量', '财务', '人力', '系统'];
    var icons = { '研发': '🧪', '销售': '💰', '采购': '🛒', '仓储': '📦', '生产': '🏭', '质量': '✅', '财务': '🧾', '人力': '👥', '系统': '🔧' };
    var groups = {};
    state.apps.forEach(function (a) {
      var d = a.domain || '';
      (groups[d] = groups[d] || []).push(a);
    });
    doms.concat(Object.keys(groups).filter(function (d) { return doms.indexOf(d) < 0; })).forEach(function (d) {
      var list = groups[d];
      if (!list || !list.length) { return; }
      var grp = document.createElement('div');
      grp.className = 'desk-group';
      grp.setAttribute('data-domain', d);
      var title = document.createElement('div');
      title.className = 'desk-group-title';
      title.textContent = (icons[d] || '📦') + ' ' + d + '域 · ' + list.length + ' 个应用';
      grp.appendChild(title);
      var grid = document.createElement('div');
      grid.className = 'desk-grid';
      /* 🆕 磁贴排序（2026-08-16 · 小八纠偏）：域内按 life_sign 生命体征 + use_count 使用频次排序（常用上浮·轨道自生长） */
      var lo = { 'hot': 0, 'active': 1, 'normal': 2, 'new': 3, 'settled': 4 };
      list = list.slice().sort(function (a, b) {
        var la = lo[a.life_sign || ''] !== undefined ? lo[a.life_sign || ''] : 9;
        var lb = lo[b.life_sign || ''] !== undefined ? lo[b.life_sign || ''] : 9;
        if (la !== lb) { return la - lb; }
        return (b.use_count || 0) - (a.use_count || 0);
      });
      list.forEach(function (a) {
        var tile = document.createElement('div');
        var running = state.tabs.some(function (t) { return t.code === a.code; });
        var ls = a.life_sign || '';
        var lsBadge = '';
        if (ls === 'hot') lsBadge = '<span class="ls-badge ls-hot" title="高频">💫</span>';
        else if (ls === 'active') lsBadge = '<span class="ls-badge ls-active" title="活跃">🔥</span>';
        else if (ls === 'normal') lsBadge = '<span class="ls-badge ls-normal" title="常用">📌</span>';
        else if (ls === 'new') lsBadge = '<span class="ls-badge ls-new" title="新建">🆕</span>';
        tile.className = 'app-tile cat-' + d + (running ? ' running' : '');
        /* 🆕 APP 待办角标（2026-08-16 · 老路：有待办消息显示角标） */
        var tBadge = (a.todo_count || 0) > 0 ? '<span class="app-badge" title="' + a.todo_count + ' 条待办">' + ((a.todo_count) > 99 ? '99+' : a.todo_count) + '</span>' : '';
        tile.innerHTML = '<div class="at-icon">' + a.icon + tBadge + '</div><div class="at-name">' + a.name + lsBadge + '</div><div class="at-code">' + a.code + (a.hotkey ? ' · ' + a.hotkey : '') + '</div>';
        tile.title = a.name + '（' + a.code + '）' + (running ? ' · 已打开' : ' · 点击打开');
        tile.addEventListener('click', function () {
          if (a.code === 'health') { runHealthCheck(); return; }
          openTab(a);
        });
        grid.appendChild(tile);
      });
      grp.appendChild(grid);
      box.appendChild(grp);
    });
  }
  // 页签开/关后刷新桌面的运行标记
  function refreshDesktopMarks() { renderDesktop(); }

  /** 域呼吸灯点击过滤：默认全亮=不过滤；点某域→该域亮+只显示该域 APP；点「全部」→全亮+恢复 */
  window.filterDomain = function (domain) {
    // 亮灭切换：全部=全亮；具体域=仅该域亮
    document.querySelectorAll('.dh-item').forEach(function (d) {
      d.classList.toggle('on', domain === '' || d.getAttribute('data-domain') === domain);
    });
    // 过滤桌面分组（按分组 data-domain 精确匹配）
    var visible = 0;
    document.querySelectorAll('.desk-group').forEach(function (g) {
      var show = !domain || g.getAttribute('data-domain') === domain;
      g.style.display = show ? '' : 'none';
      if (show) { visible++; }
    });
    // 无匹配分组时给出友好提示（避免整页空白）
    var tip = el('domain-empty');
    if (domain && visible === 0) {
      if (!tip) {
        tip = document.createElement('div');
        tip.id = 'domain-empty';
        tip.className = 'domain-empty';
        tip.textContent = '该业务域暂无应用（可在「APP 发布向导」发布该域 APP，或点击「全部」返回完整桌面）。';
        var grid = el('desktop-grid');
        grid.parentNode.insertBefore(tip, grid);
      }
      tip.style.display = '';
    } else if (tip) {
      tip.style.display = 'none';
    }
  };

  /* ===== 命令框（代号 → APP） ===== */
  function cmdCandidates(q) {
    q = (q || '').trim().toUpperCase();
    if (!q) { return []; }
    var all = state.apps.slice();
    var hit = [];
    all.forEach(function (a) {
      var name = a.name.toUpperCase(), code = a.code.toUpperCase(), hot = (a.hotkey || '').toUpperCase();
      if (code === q || hot === q) { hit.unshift(a); return; }
      if (code.indexOf(q) === 0 || hot.indexOf(q) === 0 || name.indexOf(q) !== -1) { hit.push(a); }
    });
    return hit.slice(0, 8);
  }

  /* ===== 健康巡检（红绿灯弹窗） ===== */
  function runHealthCheck() {
    fetch('/api/health').then(function (r) { return r.json(); }).then(function (j) {
      var lines = (j.checks || []).map(function (c) {
        return (c.ok ? '🟢' : '🔴') + ' ' + c.name;
      }).join('\n');
      var title = j.ok ? '✅ 全部健康' : '⚠️ ' + j.fail + ' 项异常（可运行 D:\\wnmp\\scripts\\restart.bat）';
      alert(title + '\n\n' + lines);
    }).catch(function () { alert('巡检失败：请先确认工作台本身可达'); });
  }

  /* ===== 全局搜索（向量模糊搜功能+数据）：顶栏常驻 🔍 ===== */
  function initSearch() {
    var input = el('gsearch-input'), panel = el('gsearch-panel'), cur = -1, timer = null;
    if (!input) { return; }
    input.addEventListener('input', function () {
      var q = input.value.trim();
      clearTimeout(timer);
      cur = -1;
      if (q.length < 1) { panel.classList.add('hidden'); return; }
      timer = setTimeout(function () { runSearch(q); }, 260);
    });
    input.addEventListener('keydown', function (ev) {
      var items = panel.querySelectorAll('.gsp-item');
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault(); cur = Math.min(Math.max(cur + (ev.key === 'ArrowDown' ? 1 : -1), 0), items.length - 1);
        items.forEach(function (d, i) { d.classList.toggle('active', i === cur); });
        if (items[cur]) { items[cur].scrollIntoView({ block: 'nearest' }); }
      } else if (ev.key === 'Enter' && items[cur]) { items[cur].click(); }
      else if (ev.key === 'Escape') { panel.classList.add('hidden'); input.blur(); }
    });
    document.addEventListener('click', function (ev) {
      if (!ev.target.closest('.gsearch-wrap')) { panel.classList.add('hidden'); }
    });
  }
  function runSearch(q) {
    var panel = el('gsearch-panel');
    q = q.trim().toLowerCase();
    if (!q) { panel.classList.add('hidden'); return; }
    var html = '';
    // ① 本地功能（APP 磁贴模糊匹配）
    var funcs = (state.apps || []).filter(function (a) {
      var hay = (a.name + ' ' + a.code + ' ' + (a.hotkey || '')).toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    if (funcs.length) {
      html += '<div class="gsp-group">🔧 功能</div>' + funcs.slice(0, 4).map(function (a) {
        return '<div class="gsp-item gsp-fn" data-code="' + a.code + '"><span class="gi-icon">' + a.icon + '</span><span class="gi-title">' + escHtml(a.name) + '</span><span class="gi-sub">' + a.code + '</span></div>';
      }).join('');
    }
    // ② 数据（智味语义检索 → 相关文档/知识）
    engineProxy('zhiwei', '/api/v1/search/semantic', { q: q }).then(function (j) {
      var dataItems = (j && j.hits) || [];
      var extra = '';
      if (dataItems.length) {
        extra = '<div class="gsp-group">📄 数据 · 知识</div>' + dataItems.slice(0, 5).map(function (h) {
          var url = h.deeplink || h.url || '';
          if (!url) {
            var t = (h.type || '').toLowerCase();
            if (t.indexOf('recipe') !== -1) { url = '/recipes/' + (h.id || ''); }
            else if (t.indexOf('material') !== -1 || t.indexOf('ingredient') !== -1) { url = '/materials'; }
            else if (t.indexOf('doc') !== -1) { url = '/knowledge'; }
            else { url = '/'; }
          }
          return '<div class="gsp-item gsp-data" data-url="' + escHtml(url) + '"><span class="gi-icon">📄</span><span class="gi-title">' + escHtml(h.title || h.name || '') + '</span><span class="gi-sub">' + escHtml(h.type || '') + ' · ' + (h.score || '') + '</span></div>';
        }).join('');
      }
      var body = html + extra;
      if (!body) { body = '<div class="gsp-empty">没有匹配的功能或数据 —— 试试别的词，或让 🤖 助理帮你找</div>'; }
      panel.innerHTML = body + '<div class="gsp-hint">↑↓ 选择 · Enter 打开 · Esc 关闭 · 数据为语义向量检索</div>';
      // ③ 意图解析（说/点 → 智能建议）
      fetch('/api/intent/parse', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ query: q }) })
        .then(function (r) { return r.json(); }).then(function (ij) {
          if (ij.ok && ij.intents && ij.intents.length) {
            var intentHtml = '<div class="gsp-group">🎯 意图</div>' + ij.intents.slice(0, 3).map(function (it) {
              return '<div class="gsp-item gsp-intent" data-code="' + (it.target || '') + '" data-type="' + it.type + '"><span class="gi-icon">🎯</span><span class="gi-title">' + escHtml(it.label) + '</span><span class="gi-sub">' + escHtml(it.type) + '</span></div>';
            }).join('');
            panel.querySelector('.gsp-hint').insertAdjacentHTML('beforebegin', intentHtml);
            panel.querySelectorAll('.gsp-intent').forEach(function (d) {
              d.addEventListener('click', function () {
                if (d.dataset.type === 'open_app') {
                  var app = state.apps.filter(function (a) { return a.code === d.dataset.code; })[0];
                  if (app) { openTab(app); }
                } else if (d.dataset.type === 'entity_query') {
                  // 全局问数：跳转报表工坊查询
                  openTab({ code: 'GQ', name: '全局查询', icon: '🔍', url: '/reports' });
                }
                panel.classList.add('hidden'); el('gsearch-input').value = '';
              });
            });
          }
        }).catch(function () {});
      panel.classList.remove('hidden');
      panel.querySelectorAll('.gsp-fn').forEach(function (d) {
        d.addEventListener('click', function () {
          var app = state.apps.filter(function (a) { return a.code === d.getAttribute('data-code'); })[0];
          if (app) { openTab(app); }
          panel.classList.add('hidden'); el('gsearch-input').value = '';
        });
      });
      panel.querySelectorAll('.gsp-data').forEach(function (d) {
        d.addEventListener('click', function () {
          var url = d.getAttribute('data-url');
          if (url) { openTab({ code: 'GS', name: '搜索结果', icon: '🔍', url: '' + (window.PORTAL_ENGINES ? window.PORTAL_ENGINES.plm : 'http://127.0.0.1:8082') + url }); }
          panel.classList.add('hidden'); el('gsearch-input').value = '';
        });
      });
    }).catch(function () {
      if (html) {
        panel.innerHTML = html + '<div class="gsp-hint">↑↓ 选择 · Enter 打开 · 数据检索暂不可用</div>';
        panel.classList.remove('hidden');
      }
    });
  }
  function initCmd() {
    var input = el('cmd-input'), box = el('cmd-suggest'), cur = -1, timer = null;
    function doSuggest() {
      var q = input.value.trim();
      if (!q) { box.classList.add('hidden'); return; }
      fetch('/api/shortcut/suggest?q=' + encodeURIComponent(q))
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (input.value.trim() !== q) { return; } /* 防抖竞态 */
          var list = j.items || [];
          cur = -1;
          if (!list.length) { box.classList.add('hidden'); return; }
          box.innerHTML = '';
          list.forEach(function (it, i) {
            var d = document.createElement('div');
            d.className = 'cmd-item' + (it.type === 'tab' ? ' cmd-tab' : '');
            d.innerHTML = '<span class="ci-code">' + escHtml(it.shortcut || '') + '</span><span>' + (it.icon || '📦') + ' ' + escHtml(it.name) + '</span><span class="ci-hot">' + (it.type === 'tab' ? '页签' : 'APP') + '</span>';
            d.addEventListener('click', function () { shortcutGo(it); box.classList.add('hidden'); input.value = ''; });
            box.appendChild(d);
          });
          box.classList.remove('hidden');
        })
        .catch(function () { box.classList.add('hidden'); });
    }
    /* 指令码直达（Shortcut Protocol）：APP 级 / 页签级（开 APP+激活页签） */
    function shortcutGo(it) {
      var app = state.apps.find(function (a) { return a.code === it.app_code; });
      if (!app) { app = { code: it.app_code, name: String(it.name).split(' · ')[0], icon: it.icon || '📦', url: '/appframe.php?code=' + it.app_code, engine: '' }; }
      if (it.type === 'tab' && it.shortcut) {
        app = Object.assign({}, app, { url: app.url + (app.url.indexOf('?') >= 0 ? '&' : '?') + 'tab=' + it.shortcut });
      }
      openTab(app);
    }
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(doSuggest, 180); });
    input.addEventListener('keydown', function (ev) {
      var items = box.querySelectorAll('.cmd-item');
      if (ev.key === 'ArrowDown' && items.length) { cur = Math.min(cur + 1, items.length - 1); mark(items); }
      if (ev.key === 'ArrowUp' && items.length) { cur = Math.max(cur - 1, 0); mark(items); }
      if (ev.key === 'Enter') {
        if (cur >= 0 && items[cur]) { items[cur].click(); }
        else {
          var q = input.value.trim();
          if (q) {
            fetch('/api/shortcut/resolve?code=' + encodeURIComponent(q))
              .then(function (r) { return r.json(); })
              .then(function (j) {
                if (j && j.hit) { shortcutGo(j.target); box.classList.add('hidden'); input.value = ''; }
                else { doSuggest(); }
              });
          }
        }
      }
      if (ev.key === 'Escape') { box.classList.add('hidden'); }
    });
    document.addEventListener('click', function (ev) {
      if (!ev.target.closest('.cmd-wrap')) { box.classList.add('hidden'); }
    });
    function mark(items) {
      items.forEach(function (d, i) { d.classList.toggle('active', i === cur); });
      if (items[cur]) { items[cur].scrollIntoView({ block: 'nearest' }); }
    }
    // Ctrl+K 唤起
    document.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') { ev.preventDefault(); input.focus(); }
    });
  }

  /* ===== 扫码（摄像头 jsQR + 输入编码 → 识别 → 跳转/回填） ===== */
  var scanStream = null, scanTimer = null;
  function startCamScan() {
    var cam = el('scan-cam'), video = el('scan-video'), canvas = el('scan-canvas');
    cam.style.display = 'block';
    el('scan-cam-btn').style.display = 'none';
    el('scan-cam-stop').style.display = 'inline-block';
    var out = el('scan-result');
    out.className = 'scan-result';
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      out.textContent = '❌ 此环境不支持摄像头（非 HTTPS 或非 localhost 访问，或浏览器过旧）';
      out.classList.add('err');
      stopCamScan();
      return;
    }
    if (window.isSecureContext !== true) {
      out.textContent = '❌ 非安全上下文：摄像头仅支持 localhost 或 HTTPS 访问（当前 ' + location.hostname + '）。请用本机 127.0.0.1 访问，或配置 HTTPS。';
      out.classList.add('err');
      stopCamScan();
      return;
    }
    out.textContent = '⏳ 请将二维码/条码对准摄像头…';
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
      .then(function (stream) {
        scanStream = stream;
        video.srcObject = stream;
        video.play();
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        function tick() {
          if (!scanStream || video.readyState < 2) { return; }
          try {
            canvas.width = video.videoWidth; canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
            var code = jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
            if (code && code.data) {
              stopCamScan();
              runScan(code.data, true);
              return;
            }
          } catch (e) { /* 解码异常忽略 */ }
          scanTimer = setTimeout(tick, 300);
        }
        tick();
      })
      .catch(function (e) {
        var msg = e && e.name === 'NotAllowedError' ? '摄像头权限被拒——请点击地址栏的摄像头图标允许访问'
          : e && e.name === 'NotFoundError' ? '未找到摄像头设备'
          : e && e.name === 'NotReadableError' ? '摄像头被其他程序占用（关闭后重试）'
          : (e && e.message) || '未知错误';
        out.textContent = '❌ 摄像头不可用：' + msg;
        out.className = 'scan-result err';
        stopCamScan();
      });
  }
  function stopCamScan() {
    if (scanStream) { scanStream.getTracks().forEach(function (t) { t.stop(); }); scanStream = null; }
    if (scanTimer) { clearTimeout(scanTimer); scanTimer = null; }
    el('scan-cam').style.display = 'none';
    el('scan-cam-btn').style.display = 'inline-block';
    el('scan-cam-stop').style.display = 'none';
  }
  /* ⏰ B4 到期提醒：日历/登记/推送 */
  function initExpiry() {
    el('btn-expiry').addEventListener('click', function () { el('expiry-modal').classList.remove('hidden'); loadExpiry(); });
    el('expiry-close').addEventListener('click', function () { el('expiry-modal').classList.add('hidden'); });
    el('expiry-add-btn').addEventListener('click', addExpiry);
    el('expiry-push-btn').addEventListener('click', pushExpiry);
    refreshExpiryBadge();
  }
  function refreshExpiryBadge() {
    fetch('/api/expiry/calendar').then(function (r) { return r.json(); }).then(function (j) {
      var c = j.calendar || {};
      var n = (c.stats.overdue || 0) + (c.stats.today || 0) + (c.stats.soon || 0);
      var b = el('expiry-badge');
      if (n > 0) { b.textContent = n; b.hidden = false; b.style.background = (c.stats.overdue > 0 ? '#A32D2D' : '#D97706'); }
      else { b.hidden = true; }
    }).catch(function () {});
  }
  function loadExpiry() {
    fetch('/api/expiry/calendar').then(function (r) { return r.json(); }).then(function (j) {
      var c = j.calendar || {};
      el('expiry-date').textContent = '（' + c.today + '）';
      var st = c.stats || {};
      el('expiry-stats').innerHTML =
        '<span style="background:#FCEBEB;color:#A32D2D;padding:3px 10px;border-radius:10px">🔴 逾期 ' + (st.overdue || 0) + '</span>'
        + '<span style="background:#FDF3E3;color:#D97706;padding:3px 10px;border-radius:10px">🟠 今日 ' + (st.today || 0) + '</span>'
        + '<span style="background:#EAF3DE;color:#3B6D11;padding:3px 10px;border-radius:10px">🟢 临近 ' + (st.soon || 0) + '</span>';
      var items = c.items || [];
      if (!items.length) { el('expiry-list').innerHTML = '<div style="color:#B4B2A9;text-align:center;padding:20px">🎉 没有到期事项，安心工作</div>'; return; }
      var h = '';
      items.forEach(function (it) {
        var color = it.level === 'overdue' ? '#A32D2D' : (it.level === 'today' ? '#D97706' : '#B7791F');
        var tag = it.level === 'overdue' ? '已逾期 ' + Math.abs(it.days) + ' 天' : (it.level === 'today' ? '今日到期' : '还剩 ' + it.days + ' 天');
        var icon = { contract: '📄', cert: '📜', invoice: '🧾', other: '📌' }[it.etype] || '📌';
        h += '<div style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-bottom:1px solid #F5F5F2">'
          + '<span>' + icon + '</span><b style="flex:1">' + escHtml(it.subject) + '</b>'
          + '<span style="color:var(--sub)">' + it.expiry_date + '</span>'
          + '<span style="color:' + color + ';border:1px solid ' + color + ';border-radius:10px;padding:1px 8px;font-size:11px">' + tag + '</span>'
          + '<button class="btn-ghost" style="font-size:11px;padding:2px 8px" onclick="expiryDone(' + it.id + ')">✓ 处理</button></div>';
      });
      el('expiry-list').innerHTML = h;
    }).catch(function () { el('expiry-list').innerHTML = '<span style="color:#A32D2D">加载失败</span>'; });
  }
  window.expiryDone = function (id) {
    fetch('/api/expiry/done', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: id }) })
      .then(function (r) { return r.json(); }).then(function (j) { if (j.ok) { loadExpiry(); refreshExpiryBadge(); } });
  };
  function addExpiry() {
    var subject = el('expiry-subject').value.trim();
    var date = el('expiry-date-input').value;
    if (!subject || !date) { el('expiry-msg').textContent = '请填写事项名称与到期日期'; return; }
    fetch('/api/expiry/add', { method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ etype: el('expiry-etype').value, subject: subject, expiry_date: date }) })
      .then(function (r) { return r.json(); }).then(function (j) {
        if (j.ok) { el('expiry-msg').textContent = '✅ 已登记'; el('expiry-subject').value = ''; el('expiry-date-input').value = ''; loadExpiry(); refreshExpiryBadge(); }
        else { el('expiry-msg').textContent = j.error || '登记失败'; }
      });
  }
  function pushExpiry() {
    el('expiry-msg').textContent = '📤 推送中…';
    fetch('/api/expiry/push', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .then(function (r) { return r.json(); }).then(function (j) {
        el('expiry-msg').textContent = '✅ 已推送 ' + (j.push ? j.push.pushed : 0) + ' 条提醒';
        refreshExpiryBadge();
      }).catch(function () { el('expiry-msg').textContent = '推送失败'; });
  }
  function initScan() {
    el('btn-scan').addEventListener('click', function () { el('scan-modal').classList.remove('hidden'); el('scan-input').value = ''; el('scan-input').focus(); });
    el('scan-close').addEventListener('click', function () { stopCamScan(); el('scan-modal').classList.add('hidden'); });
    el('scan-cam-btn').addEventListener('click', startCamScan);
    el('scan-cam-stop').addEventListener('click', stopCamScan);
    el('scan-go').addEventListener('click', function () { runScan(el('scan-input').value, false); });
    el('scan-input').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { runScan(el('scan-input').value, false); } });
    // B5 票据智能识别：上传 → recognize → 意图卡（拍一下·系统就懂你）
    el('bill-file-btn').addEventListener('click', function () { el('bill-file-input').click(); });
    el('bill-file-input').addEventListener('change', function (ev) {
      var f = ev.target.files[0];
      if (!f) { return; }
      var out = el('scan-result');
      out.className = 'scan-result';
      el('bill-file-name').textContent = f.name;
      if (f.type === 'application/pdf') {
        out.innerHTML = '<span style="color:#0F6E56">📄 PDF：暂用文字模式（复制票据文字粘贴到输入框识别）</span>';
        return;
      }
      out.textContent = '🤖 正在识别票据…';
      out.classList.add('ok');
      var rd = new FileReader();
      rd.onload = function () {
        var b64 = String(rd.result).split(',')[1] || '';
        fetch('/api/bill/recognize', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ mode: 'image', image: b64 }) })
          .then(function (r) { return r.json(); })
          .then(function (j) { renderIntentCard(out, j); })
          .catch(function () { out.className = 'scan-result err'; out.textContent = '识别请求失败'; });
      };
      rd.readAsDataURL(f);
    });
    // 壳级全局扫码接口（aardio 热键触发）：window.XFScan.open() / .send(code)
    window.XFScan = {
      open: function () { el('scan-modal').classList.remove('hidden'); startCamScan(); },
      close: stopCamScan,
      send: function (code) { runScan(String(code), true); }
    };
    // 意图卡渲染：识别结果 → 类型徽标 + 字段预览 + 验真验重 + 可发起动作（AI 只出草案）
    function renderIntentCard(out, j) {
      if (!j || !j.ok) {
        out.className = 'scan-result err';
        out.textContent = (j && j.error) || '识别失败';
        return;
      }
      var confColor = j.confidence === 'high' ? '#0F6E56' : (j.confidence === 'medium' ? '#B7791F' : '#A32D2D');
      var confTxt = j.confidence === 'high' ? '高置信' : (j.confidence === 'medium' ? '中置信' : '低置信，请核对');
      var h = '<div style="font-size:12px;line-height:1.8">'
        + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">'
        + '<b style="font-size:14px">📄 识别为：' + escHtml(j.type_label || j.type) + '</b>'
        + '<span style="font-size:11px;color:' + confColor + ';border:1px solid ' + confColor + ';border-radius:10px;padding:1px 8px">' + confTxt + '</span>'
        + '</div>';
      // 字段表
      var fkeys = Object.keys(j.fields || {});
      if (fkeys.length) {
        h += '<table style="width:100%;border-collapse:collapse;margin-top:6px">';
        var flabel = { bill_no: '票号', code: '代码', amount: '金额', tax: '税额', seller: '销售方', buyer: '购买方', bill_date: '日期', material: '物料', result: '结论', batch: '批次' };
        fkeys.forEach(function (k) {
          var v = j.fields[k];
          if (!v) { return; }
          h += '<tr><td style="padding:2px 6px;color:var(--sub);width:70px">' + (flabel[k] || k) + '</td>'
            + '<td style="padding:2px 6px;font-weight:500">' + escHtml(String(v)) + '</td></tr>';
        });
        h += '</table>';
      }
      // 验真
      if (j.verify) {
        h += '<div style="margin-top:4px">🔍 验真：' + (j.verify.ok
          ? '<span style="color:#0F6E56">✅ 票面逻辑通过</span>'
          : '<span style="color:#A32D2D">⚠️ ' + escHtml((j.verify.issues || []).join('；') || '存疑') + '</span>') + '</div>';
      }
      // 验重
      if (j.duplicate) {
        h += '<div style="margin-top:2px">🔁 验重：<span style="color:#A32D2D">❌ 该票据已登记（#' + j.duplicate.id + ' ' + escHtml(j.duplicate.bill_no || '') + '）</span></div>';
      }
      // 意图动作
      var acts = (j.intent && j.intent.actions) || [];
      if (acts.length) {
        h += '<div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">';
        acts.forEach(function (a, i) {
          h += '<button class="btn-ghost" style="color:#0F6E56;border-color:#BFDCCD;font-size:12px" onclick="intentGo(\'' + i + '\', \'' + j.type + '\')">⚡ ' + escHtml(a.label || '发起') + '</button>';
        });
        h += '</div><div style="font-size:10px;color:#B4B2A9;margin-top:4px">🤖 AI 只出草案——动作确认后人工核对</div>';
      }
      h += '</div>';
      out.innerHTML = h;
      out.classList.remove('err');
      out.classList.add('ok');
      // 暂存识别结果供 intentGo 使用
      window.__billIntent = { type: j.type, fields: j.fields || {}, actions: acts };
    }
    // 意图动作：识别字段回填表单并自动发起流程（AI 只出草案）
    window.intentGo = function (idx, type) {
      var bi = window.__billIntent;
      if (!bi) { return; }
      var act = (bi.actions || [])[parseInt(idx, 10)];
      if (!act) { return; }
      var targetForm = act.form || '';
      if (!targetForm) {
        alert('该意图动作暂未配置目标表单（intent_map 可配置：form/flow）——示例：发起报销等');
        return;
      }
      // 跳转表单并携带识别字段（form.php 侧按 ai_bill 预填）
      var q = '/form.php?f=' + encodeURIComponent(targetForm) + '&ai_bill=1&bill_type=' + encodeURIComponent(type)
        + '&fields=' + encodeURIComponent(JSON.stringify(bi.fields));
      window.open(q, '_blank');
    };
    // 壳（aardio webview）消息监听：{type:'scan', code:'...'}
    if (window.chrome && window.chrome.webview) {
      window.chrome.webview.addEventListener('message', function (ev) {
        var m = ev.data || {};
        if (m && m.type === 'scan' && m.code) { runScan(String(m.code), true); }
      });
    }
    function runScan(q, fromCam) {
      q = (q || '').trim();
      var out = el('scan-result');
      out.className = 'scan-result';
      if (!q) { out.textContent = '请输入编码'; out.classList.add('err'); return; }
      out.textContent = '✅ 识别：' + q + '，处理中…';
      out.classList.add('ok');
      // 消息码回传壳（aardio external / WebView2 postMessage）
      try {
        if (window.external && window.external.reportScan) { window.external.reportScan(q); }
        if (window.chrome && window.chrome.webview) { window.chrome.webview.postMessage({ type: 'scan', code: q }); }
      } catch (e) { /* 非壳环境忽略 */ }
      if (/^https?:\/\//i.test(q)) { window.open(q, '_blank'); out.textContent = '已打开链接'; return; }
      // 指令码本地优先（Shortcut Protocol）：APP/页签/单据三级直达
      fetch('/api/shortcut/resolve?code=' + encodeURIComponent(q))
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.hit && j.target) {
            var t = j.target;
            if (t.level === 'app' && t.url) { window.open(t.url, '_blank'); }
            else {
              var url = '/appframe.php?code=' + encodeURIComponent(t.app_code);
              if (t.level === 'tab') { url += '&tab=' + encodeURIComponent(t.shortcut || ''); }
              else if (t.level === 'doc') { url += '&tab=' + encodeURIComponent(t.shortcut || '') + '&code=' + encodeURIComponent(t.doc_code || ''); }
              openUrl(url);
            }
            out.innerHTML = '✅ 直达：' + escHtml(t.app_name || '') + (t.tab_name ? ' · ' + escHtml(t.tab_name) : '') + (t.doc_code ? ' #' + escHtml(t.doc_code) : '');
            return;
          }
          if (j && j.denied) { out.innerHTML = '🔒 无权限访问该 APP（' + escHtml(j.app_code || '') + '）'; return; }
          engineScan(q, out); /* 本地未命中 → 引擎扫码 */
        })
        .catch(function () { engineScan(q, out); });
    }
    /* 引擎规则解析：std 编码 → 对应引擎扫码接口（走同源代理+服务端签名） */
    function engineScan(q, out) {
      out.textContent = '⏳ 识别中…';
      var engine = q.indexOf('FRM-') === 0 || q.indexOf('RAW-') === 0 || /^RC\d{2}/.test(q) ? 'zhiwei' : 'ceyuan';
      engineProxy(engine, '/api/v1/scan/command', { q: q })
        .then(function (j) {
          if (j && j.ok && j.action === 'navigate') {
            out.innerHTML = '✅ 识别：' + (j.label || '') + '，已打开';
            openUrl(j.url);
          } else {
            out.textContent = '已识别（' + (j.label || '编码') + '），可手动粘贴使用';
          }
        })
        .catch(function () {
          out.textContent = '识别服务不可达，编码已识别';
        });
    }
    function openUrl(u) {
      if (!u || u === '#') { return; }
      if (u.indexOf('http') === 0) {
        var app = { code: 'SCAN', name: '扫码直达', icon: '📱', url: u };
        openTab(app);
        stopCamScan();
        el('scan-modal').classList.add('hidden');
      } else {
        window.location.href = u;
      }
    }
  }

  /* ===== 待办角标（真实计数：双引擎 todo-summary 聚合，30s 轮询） ===== */
    /* ===== 鲜锋信（消息中心：AI 提醒/分派/通知，未读轮询） ===== */
  function initBell() {
    window.openBell = function () {
      var panel = el('bell-panel'), mask = el('bell-mask');
      panel.classList.remove('hidden');
      mask.classList.remove('hidden');
      renderBell();
    };
    loadBell();
    setInterval(loadBell, 30000);
    el('btn-bell').addEventListener('click', function () {
      var panel = el('bell-panel'), mask = el('bell-mask');
      var opening = panel.classList.contains('hidden');
      panel.classList.toggle('hidden', !opening);
      mask.classList.toggle('hidden', !opening);
      if (opening) { renderBell(); }
    });
    el('bell-close').addEventListener('click', function () {
      el('bell-panel').classList.add('hidden');
      el('bell-mask').classList.add('hidden');
    });
    el('bell-mask').addEventListener('click', function () {
      el('bell-panel').classList.add('hidden');
      el('bell-mask').classList.add('hidden');
    });
  }
  function loadBell() {
    var badge = el('bell-badge');
    fetch('/api/assistant/reminders').then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { return; }
      var n = parseInt(j.unread, 10) || 0;
      if (n > 0) {
        badge.textContent = n > 99 ? '99+' : String(n);
        badge.removeAttribute('hidden');
        badge.title = '鲜锋信 ' + n + ' 条未读';
      } else {
        badge.setAttribute('hidden', '');
        badge.title = '鲜锋信：暂无未读';
      }
    }).catch(function () {});
  }
  function renderBell() {
    var list = el('bell-list');
    list.innerHTML = '<div class="bell-empty">⏳ 加载消息…</div>';
    fetch('/api/assistant/reminders').then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok || !j.reminders || !j.reminders.length) {
        list.innerHTML = '<div class="bell-empty">🔔 暂无消息。让 AI 助理给你发一条提醒试试。</div>';
        return;
      }
      list.innerHTML = '';
      j.reminders.forEach(function (m) {
        var item = document.createElement('div');
        item.className = 'bell-item' + (!m.is_read ? ' unread' : '');
        var domMap = { rd: '研发', prod: '生产', pur: '采购', inv: '库存', sales: '销售', fin: '财务', hr: '人事' };
        var typeMap = { approve: '审批', review: '复核', order: '补采', notify: '提醒', receipt: '回执' };
        var typeTag = typeMap[m.action_type] ? '<span class="bi-domain" style="background:' + (m.action_type === 'receipt' ? '#eaf3de;color:#3b6d11' : '#fef3c7;color:#b45309') + '">' + typeMap[m.action_type] + '</span>' : '';
        item.innerHTML = '<div class="bi-top"><span class="bi-subject">' + escHtml(m.subject) + '</span>' + typeTag +
          '<span class="bi-domain">' + escHtml(domMap[m.domain] || m.domain || '通用') + '</span></div>' +
          (m.body ? '<div class="bi-body">' + escHtml(m.body) + '</div>' : '') +
          (m.from_user ? '<div class="bi-body" style="color:#8a5a00">分派自：' + escHtml(m.from_user) + '</div>' : '') +
          '<div class="bi-meta"><span>' + escHtml(m.created_at || '') + '</span>' +
          '<span>来自 ' + escHtml(m.created_by || 'AI') + '</span>' +
          (m.target_url ? '<button class="bi-go" data-url="' + escHtml(m.target_url) + '" data-engine="' + (m.domain === 'pur' || m.domain === 'prod' || m.domain === 'sales' || m.domain === 'inv' || m.domain === 'fin' ? 'ceyuan' : 'zhiwei') + '">📍 去办理</button>' : '') +
          '<button class="bi-act" data-id="' + m.id + '" data-act="' + (m.is_read ? 'done' : 'read') + '">' + (m.is_read ? '✅ 完成' : '✓ 标已读') + '</button></div>';
        list.appendChild(item);
      });
      list.querySelectorAll('.bi-go').forEach(function (b) {
        b.addEventListener('click', function () {
          var eng = b.getAttribute('data-engine');
          openTab({ code: 'BELLGO', name: '去办理', icon: '📍', url: '' + (window.PORTAL_ENGINES ? window.PORTAL_ENGINES[eng] : (eng === 'ceyuan' ? 'http://127.0.0.1:8083' : 'http://127.0.0.1:8082')) + b.getAttribute('data-url') });
        });
      });
      list.querySelectorAll('.bi-act').forEach(function (b) {
        b.addEventListener('click', function () {
          var id = b.getAttribute('data-id'), act = b.getAttribute('data-act');
          fetch('/api/assistant/' + (act === 'done' ? 'reminder-done' : 'reminder-read'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: +id })
          }).then(function (r) { return r.json(); }).then(function () {
            renderBell(); loadBell(); loadTodoBadge();
          });
        });
      });
    }).catch(function () { list.innerHTML = '<div class="bell-empty">❌ 消息加载失败</div>'; });
  }
  function loadTodoBadge() {
    var badge = el('todo-badge');
    var plmKeys = ['pending_review', 'pending_audit', 'pending_approve', 'unread_mail', 'allergen_risk'];
    var ontoKeys = ['pr_approve', 'po_approve', 'wo_open', 'low_stock', 'integration_fail', 'releases'];
    Promise.allSettled([
      engineProxy('zhiwei', '/api/v1/todo-summary', {}),
      engineProxy('ceyuan', '/api/v1/todo-summary', {}),
      fetch('/api/assistant/reminders').then(function (r) { return r.json(); }),
    ]).then(function (res) {
      var total = 0, parts = [];
      res.forEach(function (r, i) {
        var keys = i === 0 ? plmKeys : ontoKeys;
        if (r.status === 'fulfilled' && r.value && r.value.ok && r.value.todo) {
          keys.forEach(function (k) { total += (parseInt(r.value.todo[k], 10) || 0); });
          parts.push(i === 0 ? '智味' : '策元');
        }
        if (i === 2 && r.status === 'fulfilled' && r.value && r.value.ok) {
          total += (parseInt(r.value.count, 10) || 0);
          if ((parseInt(r.value.count, 10) || 0) > 0) { parts.push('AI提醒'); }
        }
      });
      if (total > 0) {
        badge.textContent = total > 99 ? '99+' : String(total);
        badge.style.background = 'var(--red)';
        badge.removeAttribute('hidden');
        badge.title = '待办合计 ' + total + ' 项（' + parts.join(' + ') + '）· 点击进计划中枢';
      } else {
        badge.setAttribute('hidden', '');
        badge.title = '暂无待办';
      }
    }).catch(function () {
      badge.setAttribute('hidden', '');
    });
  }

  /* ===== 晨间智能摘要（主动预判 v3 · 2026-08-16 改：不覆盖三行模板，增量更新待办数 + 尾部追加智能提示） ===== */
  function loadBrief() {
    var card = el('brief-card');
    if (!card) { return; }
    Promise.allSettled([
      engineProxy('zhiwei', '/api/v1/habits', { user: (window.PORTAL_USER || {}).username || '' }),
      engineProxy('zhiwei', '/api/v1/todo-summary', {}),
      engineProxy('ceyuan', '/api/v1/todo-summary', {}),
      fetch('/api/assistant/reminders').then(function (r) { return r.json(); }),
    ]).then(function (res) {
      /* 行1：待办合计更新（双引擎 + AI 提醒）——红色语义守护：N=0 降级灰胶囊"暂无待办"（小八建议） */
      var plmKeys = ['pending_review', 'pending_audit', 'pending_approve', 'unread_mail', 'allergen_risk'];
      var ontoKeys = ['pr_approve', 'po_approve', 'wo_open', 'low_stock', 'integration_fail', 'releases'];
      var total = 0, warnItems = [];
      [res[1], res[2]].forEach(function (r, i) {
        if (r.status === 'fulfilled' && r.value && r.value.ok && r.value.todo) {
          var keys = i === 0 ? plmKeys : ontoKeys;
          keys.forEach(function (k) {
            var n = parseInt(r.value.todo[k], 10) || 0;
            total += n;
            if (n > 0 && (k === 'allergen_risk' || k === 'low_stock')) { warnItems.push((k === 'allergen_risk' ? '⚠️ 合规风险 ' : '⚠️ 低库存 ') + n); }
          });
        }
      });
      if (res[3].status === 'fulfilled' && res[3].value && res[3].value.ok) { total += (parseInt(res[3].value.count, 10) || 0); }
      var nEl = card.querySelector('#bc-todo-n');
      if (nEl) {
        var nowTxt = total > 0 ? (total > 99 ? '99+' : String(total)) : '暂无待办';
        var prevTxt = nEl.getAttribute('data-n') || '';
        nEl.classList.toggle('has', total > 0);
        nEl.classList.toggle('zero', total <= 0);
        nEl.textContent = nowTxt;
        if (nowTxt !== prevTxt) { nEl.classList.remove('pop'); void nEl.offsetWidth; nEl.classList.add('pop'); } /* 200ms 微弹，仅 N 变化 */
        nEl.setAttribute('data-n', nowTxt);
      }
      var link = card.querySelector('#bc-todo-link');
      if (link) { link.style.display = total > 0 ? '' : 'none'; }
      /* 尾部追加智能提示（习惯预测 / 预警）——不破坏三行结构 */
      var oldExtra = card.querySelector('.bc-extra');
      if (oldExtra) { oldExtra.remove(); }
      var extra = document.createElement('div');
      extra.className = 'bc-row bc-extra';
      var eh = '<span class="bc-label">✨</span><span class="bc-title">智能提示</span><span class="bc-val">';
      var hab = res[0].status === 'fulfilled' ? res[0].value : null;
      var items = [];
      if (hab && hab.ok && hab.predict) {
        items.push('现在（' + escHtml(hab.predict.weekday) + '·' + escHtml(hab.predict.slot) + '）你常做 <button class="bc-btn" data-url="' + escHtml(hab.predict.url) + '">' + escHtml(hab.predict.label) + '</button>');
      } else if (hab && hab.ok && hab.top_actions && hab.top_actions.length) {
        items.push('你常做 <button class="bc-btn" data-url="' + escHtml(hab.top_actions[0].url) + '">' + escHtml(hab.top_actions[0].label) + '</button>');
      }
      warnItems.forEach(function (w) { items.push(w); });
      if (items.length) {
        extra.innerHTML = eh + items.join(' 丨 ') + '</span>'; /* 分隔点，不黏坨（小八建议） */
        card.appendChild(extra);
        extra.querySelectorAll('.bc-btn').forEach(function (b) {
          b.addEventListener('click', function () {
            openTab({ code: 'BRIEF', name: '习惯直达', icon: '✨', url: '' + (window.PORTAL_ENGINES ? window.PORTAL_ENGINES.plm : 'http://127.0.0.1:8082') + b.getAttribute('data-url') });
          });
        });
      }
      card.classList.remove('hidden');
    }).catch(function () { card.classList.remove('hidden'); });
  }
  /* 按磁贴代号打开（brief 最近使用可点 · 2026-08-16） */
  /* 🔁 P3-B5（填无漏 2026-09-16）· 宿主 arity 补齐：+url 参数（与智味逐字同源）
     改前只有 1 参 ⇒ open-app-tab.js 的深链能力在本站【静默不可用】。
     判据：openTabByCode(code,url) 能开出指向 url 的页签；证伪：仍只开应用首页。 */
  window.openTabByCode = function (code, url) {
    var a = findApp(code);
    if (!a) { toast('未找到应用：' + code); return; }
    var u = (url && String(url).trim()) ? String(url).trim() : (a.url || '').trim();
    // 已开 → 激活；url 不同则刷新该页签到目标地址（保持工作台页签语义）
    var exist = state.tabs.find(function (t) { return t.code === code; });
    if (exist) {
      if (u && u !== exist.url) {
        exist.url = u;
        if (exist.frame) { exist.frame.src = u; }
      }
      activateTab(exist.id);
      return;
    }
    openTab({ code: code, name: a.name, icon: a.icon, url: u, engine: a.engine || '' });
  };

  /* ===== 引擎代理（同源 + 服务端签名：secret 不出浏览器） ===== */
  function engineProxy(engine, path, payload) {
    var ctl = new AbortController();
    var tm = setTimeout(function () { ctl.abort(); }, 8000); /* 引擎代理 8s 超时，防 8082 未部署无限等 */
    return fetch('/api/engine-proxy', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ engine: engine, path: path, payload: payload || {} }),
      signal: ctl.signal
    }).then(function (r) { clearTimeout(tm); return r.json(); }).catch(function () { clearTimeout(tm); return { ok: false }; });
  }

  /* ===== 底部通知/预警栏（聚合双引擎待办/预警） ===== */
  var NB_APPS = {
    'pending_review': { label: '待复核配方', app: 'YP02' }, 'pending_approve': { label: '待核定配方', app: 'YP02' },
    'unread_mail': { label: '未读邮件', app: 'RY01' }, 'allergen_risk': { label: '合规阻断', app: 'YP02' },
    'pr_approve': { label: '待审批采购申请', app: 'GC01' }, 'po_approve': { label: '待审批采购订单', app: 'GF01' },
    'wo_open': { label: '草稿工单', app: 'BD01' }, 'low_stock': { label: '低库存物料', app: 'KK01' },
    'integration_fail': { label: '集成失败任务', app: 'BJ01' }, 'releases': { label: '配方发布待办', app: 'YP02' },
  };
  function initNotifybar() {
    var timer = setInterval(function () { loadNotify(); }, 30000);
    loadNotify();
    window.addEventListener('beforeunload', function () { clearInterval(timer); });
  }
  function loadNotify() {
    var box = el('nb-items');
    Promise.allSettled([
      engineProxy('zhiwei', '/api/v1/todo-summary', {}),
      engineProxy('ceyuan', '/api/v1/todo-summary', {}),
    ]).then(function (res) {
      var items = [];
      res.forEach(function (r) {
        if (!r.value || !r.value.ok || !r.value.todo) { return; }
        Object.keys(r.value.todo).forEach(function (k) {
          var n = r.value.todo[k], meta = NB_APPS[k];
          if (meta && n > 0) { items.push({ label: meta.label, n: n, code: meta.app, engine: r.value.platform }); }
        });
      });
      box.innerHTML = '';
      if (!items.length) {
        box.innerHTML = '<span class="nb-empty">✅ 暂无待办与预警</span>';
        return;
      }
      items.forEach(function (it) {
        var d = document.createElement('button');
        d.className = 'nb-item' + (it.n > 0 ? ' warn' : '');
        d.innerHTML = '<b>' + it.n + '</b> ' + it.label;
        d.addEventListener('click', function () { var app = findApp(it.code); if (app) { openTab(app); } });
        box.appendChild(d);
      });
    }).catch(function () {
      box.innerHTML = '<span class="nb-empty">通知服务暂不可达</span>';
    });
  }
  function findApp(code) {
    for (var i = 0; i < state.apps.length; i++) { if (state.apps[i].code === code) { return state.apps[i]; } }
    return null;
  }

  /* ===== 智能助手（右侧抽屉 + Markdown 渲染） ===== */
  /* 轻量 Markdown 渲染（先转义 HTML 防 XSS，再渲染语法） */
  function mdRender(src) {
    var s = String(src || '');
    s = s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    var codeBlocks = [];
    s = s.replace(/```(\w*)\r?\n?([\s\S]*?)```/g, function (m, lang, code) {
      codeBlocks.push('<pre><code>' + code + '</code></pre>');
      return '\u0000CB' + (codeBlocks.length - 1) + '\u0000';
    });
    s = s.replace(/`([^`\n]+)`/g, '<code>$1</code>');
    s = s.replace(/\|(.+)\|\s*\n\|[\s:\-|]+\|\s*\n((?:\|.+\|(?:\r?\n|$))+)/g, function (m, head, body) {
      var cols = head.split('|').filter(function (x) { return x.trim() !== ''; });
      var rows = body.trim().split(/\r?\n/).filter(function (r) { return r.trim() !== ''; }).map(function (r) {
        var c = r.split('|').filter(function (x) { return x.trim() !== ''; });
        while (c.length < cols.length) { c.push(''); }
        return '<tr>' + c.map(function (x) { return '<td>' + x.trim() + '</td>'; }).join('') + '</tr>';
      });
      return '<table><thead><tr>' + cols.map(function (x) { return '<th>' + x.trim() + '</th>'; }).join('') + '</tr></thead><tbody>' + rows.join('') + '</tbody></table>';
    });
    s = s.replace(/^###\s+(.+)$/gm, '<h3>$1</h3>');
    s = s.replace(/^##\s+(.+)$/gm, '<h2>$1</h2>');
    s = s.replace(/^#\s+(.+)$/gm, '<h1>$1</h1>');
    s = s.replace(/^&gt;\s?(.*)$/gm, '<blockquote>$1</blockquote>');
    var listStack = null;
    s = s.split(/\r?\n/).map(function (line) {
      var u = line.match(/^\s*[-*·•]\s+(.+)$/);
      var o = line.match(/^\s*\d+[.)]\s+(.+)$/);
      if (u || o) {
        var tag = u ? 'ul' : 'ol', item = u ? u[1] : o[1];
        var open = listStack !== tag ? '<' + tag + '>' : '';
        listStack = tag;
        return open + '<li>' + item + '</li>';
      }
      if (listStack) { var c2 = '</' + listStack + '>'; listStack = null; return c2 + line; }
      return line;
    }).join('\n');
    if (listStack) { s += '</' + listStack + '>'; }
    s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    s = s.replace(/\*([^*\n]+)\*/g, '<em>$1</em>');
    s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '<a href="$2" target="_blank">$1</a>');
    s = s.replace(/^---+\s*$/gm, '<hr>');
    s = s.replace(/\u0000CB(\d+)\u0000/g, function (m, i) { return codeBlocks[parseInt(i, 10)]; });
    s = s.replace(/^(?!<(?:h\d|ul|ol|li|blockquote|table|pre|hr|p\b))(.+)$/gm, function (m, line) {
      var t = line.trim();
      if (!t || /^<(?:h\d|ul|ol|li|blockquote|table|pre|hr|p\b)/.test(t)) { return line; }
      if (/<\/?(?:h\d|ul|ol|li|blockquote|table|pre|hr|p|strong|em|code|a)>$/.test(t)) { return t; }
      return '<p>' + t + '</p>';
    });
    return '<div class="md">' + s + '</div>';
  }
  function currentTabApp() {
    if (!state.activeTab) { return null; }
    var t = state.tabs.find(function (x) { return x.id === state.activeTab; });
    return t ? { code: t.code, name: t.name, engine: t.engine } : null;
  }
  var QUICK = {
    'RCP': ['最近审定了哪些配方？', '哪些配方有合规阻断？', '成本最高的配方是哪个？'],
    'PUR': ['有哪些待审批的采购申请？', '本月采购总额多少？'],
    'PO': ['待审批的采购订单有几单？', '最近采购了哪些物料？'],
    'INV': ['哪些物料低于库存线？', '库存分布情况如何？'],
    'WO': ['有多少草稿工单？', '最近的生产工单是什么？'],
    'REL': ['最近发布了哪些配方？', '配方发布有什么待办？'],
    'INT': ['集成任务有失败的么？', '最近的数据集成情况？'],
    'default': ['哪些物料低于库存线？', '最近审定了哪些配方？', '知识图谱有多少风味标签？'],
  };
  function initAssistant() {
    el('btn-assist').addEventListener('click', function () { toggleAssist(true); });
    el('ap-close').addEventListener('click', function () { toggleAssist(false); });
    el('assist-mask').addEventListener('click', function () { toggleAssist(false); });
    el('ap-send').addEventListener('click', function () { askAssistant(); });
    el('ap-input').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { askAssistant(); } });
    initVoice();
    // 7 域 agent 配置
    fetch('/api/assistant/domains').then(function (r) { return r.json(); }).then(function (j) {
      if (j.ok) { state.domains = j.domains; renderDomains(); }
    }).catch(function () {});
    loadHabits();
  }
  /* ===== 习惯画像（"猜你想做" + 主动预判——越用越顺手 v2）===== */
  function loadHabits() {
    var box = el('ap-habits');
    if (!box) { return; }
    engineProxy('zhiwei', '/api/v1/habits', { user: (window.PORTAL_USER || {}).username || '' }).then(function (j) {
      if (!j.ok || (!j.top_actions || !j.top_actions.length) && !j.predict) {
        box.innerHTML = '';
        return;
      }
      var html = '';
      // 主动预判：现在（周几·时段）你常做 X —— 越用越顺手 v2
      if (j.predict) {
        html += '<span class="hb-tag">✨ 现在（' + escHtml(j.predict.weekday) + '·' + escHtml(j.predict.slot) + '）你常做</span>' +
          '<button class="hb-btn" data-url="' + escHtml(j.predict.url) + '">' + escHtml(j.predict.label) + '</button>';
      } else {
        html += '<span class="hb-tag">🔮 猜你想做</span>';
        (j.top_actions || []).forEach(function (a) {
          html += '<button class="hb-btn" data-url="' + escHtml(a.url) + '">' + escHtml(a.label) + '</button>';
        });
      }
      if (j.slot && !j.predict) {
        html += '<span class="hb-slot">· 你常在' + escHtml(j.slot) + '忙这些</span>';
      }
      if (j.weekday && !j.predict) {
        html += '<span class="hb-slot">· 最活跃于' + escHtml(j.weekday) + '</span>';
      }
      box.innerHTML = html;
      box.querySelectorAll('.hb-btn').forEach(function (b) {
        b.addEventListener('click', function () {
          openTab({ code: 'HBT', name: '习惯直达', icon: '🔮', url: '' + (window.PORTAL_ENGINES ? window.PORTAL_ENGINES.plm : 'http://127.0.0.1:8082') + b.getAttribute('data-url') });
        });
      });
    }).catch(function () { box.innerHTML = ''; });
  }
  /* ===== 语音：Web Speech（ASR 听 + TTS 说）===== */
  var voice = { enabled: true, rec: null, speaking: false, supported: false };
  function initVoice() {
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    voice.supported = !!SR && !!window.speechSynthesis;
    if (!voice.supported) {
      // 浏览器不支持：隐藏麦克风，保留输入问答
      el('ap-mic').style.display = 'none';
      el('ap-voice').style.display = 'none';
      return;
    }
    voice.rec = new SR();
    voice.rec.lang = 'zh-CN';
    voice.rec.interimResults = true;
    voice.rec.continuous = false;
    var listening = false;
    el('ap-mic').addEventListener('click', function () {
      if (listening) { voice.rec.stop(); return; }
      try {
        voice.rec.start();
        listening = true;
        el('ap-mic').classList.add('rec');
        el('ap-mic').title = '正在听…（再点停止）';
        el('ap-input').placeholder = '🎤 正在听，请说…';
      } catch (e) { /* 已启动时忽略 */ }
    });
    voice.rec.onresult = function (ev) {
      var text = '';
      for (var i = 0; i < ev.results.length; i++) {
        text += ev.results[i][0].transcript;
      }
      el('ap-input').value = text;
    };
    voice.rec.onend = function () {
      listening = false;
      el('ap-mic').classList.remove('rec');
      el('ap-mic').title = '语音输入（动动嘴就问）';
      el('ap-input').placeholder = '问我当前板块的业务…（🎤 按住说话或输入）';
      var q = el('ap-input').value.trim();
      if (q) { askAssistant(); } // 识别完成自动发问
    };
    voice.rec.onerror = function (ev) {
      listening = false;
      el('ap-mic').classList.remove('rec');
      if (ev.error === 'not-allowed') {
        el('ap-input').placeholder = '⚠ 麦克风被拒绝：请在浏览器地址栏允许麦克风权限';
      }
    };
    el('ap-voice').addEventListener('click', function () {
      voice.enabled = !voice.enabled;
      el('ap-voice').classList.toggle('off', !voice.enabled);
      el('ap-voice').title = voice.enabled ? '语音播报：开' : '语音播报：关';
      if (!voice.enabled) { window.speechSynthesis.cancel(); }
    });
  }
  /* 回答 → 语音播报（结论摘要，去 Markdown、截断 120 字） */
  function speakAnswer(text) {
    if (!voice.enabled || !voice.supported) { return; }
    var s = String(text || '')
      .replace(/^\s*[-·•]\s+/gm, '，')      // 行首列表 → 顿号感（先于空白合并）
      .replace(/[#*`>|]/g, '')              // 去 markdown 符号
      .replace(/-{2,}/g, ' ')               // 表格分隔线 ----- → 空格
      .replace(/\s+/g, ' ')                 // 合并空白
      .trim();
    if (s.length > 120) { s = s.slice(0, 120) + '，更多内容请看屏幕。'; }
    if (!s) { return; }
    window.speechSynthesis.cancel();
    var u = new SpeechSynthesisUtterance(s);
    u.lang = 'zh-CN';
    u.rate = 1.05;
    voice.speaking = true;
    var tip = el('ap-voice-tip');
    tip.classList.remove('hidden');
    u.onend = u.onerror = function () {
      voice.speaking = false;
      tip.classList.add('hidden');
    };
    window.speechSynthesis.speak(u);
  }
  function toggleAssist(open) {
    el('assist-panel').classList.toggle('hidden', !open);
    el('assist-mask').classList.toggle('hidden', !open);
    if (open) { syncScene(); el('ap-input').focus(); }
  }
  function renderDomains() {
    var box = el('ap-domains');
    box.innerHTML = '';
    (state.domains || []).forEach(function (d) {
      var b = document.createElement('button');
      b.className = 'ap-domain' + (state.domain === d.code ? ' on' : '');
      b.innerHTML = d.icon + ' ' + d.name;
      b.title = d.name + '业务域 AI 助理';
      b.addEventListener('click', function () { switchDomain(d.code); });
      box.appendChild(b);
    });
  }
  function switchDomain(code) {
    state.domain = code;
    renderDomains();
    var d = (state.domains || []).find(function (x) { return x.code === code; });
    el('ap-scene').textContent = d ? d.name + '助理' : '工作台';
    // 快捷问题
    var box = el('ap-quick');
    box.innerHTML = '';
    (d ? d.quick : []).forEach(function (q) {
      var qb = document.createElement('button');
      qb.className = 'ap-q';
      qb.textContent = q;
      qb.addEventListener('click', function () { el('ap-input').value = q; askAssistant(); });
      box.appendChild(qb);
    });
    el('ap-hint').textContent = d ? '「' + d.name + '」AI 助理就绪：统计 · 分析 · 汇报 · 提醒。问我关于' + d.name + '的业务吧。' : '';
    // 统计卡
    var stats = el('ap-stats');
    stats.innerHTML = '<div class="ap-stat" style="grid-column:span 3"><b>⏳</b><span>统计中…</span></div>';
    engineProxy(d.engine, '/api/v1/domain/stats', { domain: code }).then(function (j) {
      if (!j.ok) { stats.innerHTML = '<div class="ap-alert warn">统计不可达</div>'; return; }
      stats.innerHTML = '';
      (j.cards || []).forEach(function (c) {
        stats.appendChild(statsCard(c));
      });
      // 预警/提醒
      var prev = el('ap-alerts') || document.createElement('div');
      prev.id = 'ap-alerts';
      prev.innerHTML = '';
      (j.alerts || []).forEach(function (a) {
        var t = document.createElement('div');
        t.className = 'ap-alert ' + a.level;
        t.textContent = (a.level === 'warn' ? '⚠ ' : 'ℹ ') + a.msg;
        prev.appendChild(t);
      });
      stats.appendChild(prev);
    }).catch(function () { stats.innerHTML = '<div class="ap-alert warn">统计不可达</div>'; });
  }
  function statsCard(c) {
    var s = document.createElement('div');
    s.className = 'ap-stat';
    s.innerHTML = '<b>' + c.value + '</b><span>' + c.icon + ' ' + c.label + '</span>';
    return s;
  }
  function syncScene() {
    // 优先域模式；无域时按当前 APP 场景给默认域
    if (state.domain && (state.domains || []).length) { switchDomain(state.domain); return; }
    var app = currentTabApp();
    el('ap-scene').textContent = app ? app.name : '工作台';
    var quick = QUICK[app ? app.code : 'default'] || QUICK['default'];
    var box = el('ap-quick');
    box.innerHTML = '';
    quick.forEach(function (q) {
      var d = document.createElement('button');
      d.className = 'ap-q';
      d.textContent = q;
      d.addEventListener('click', function () { el('ap-input').value = q; askAssistant(); });
      box.appendChild(d);
    });
    if (!state.activeTab) {
      el('ap-hint').textContent = '选择上方业务域（研发/生产/采购/库存/销售/财务/人事），AI 助理将聚焦该域。';
    } else {
      el('ap-hint').textContent = '正在聚焦「' + (app ? app.name : '') + '」板块，问我关于它的业务吧。';
    }
  }
  function askAssistant() {
    var q = el('ap-input').value.trim();
    if (!q) { return; }
    // 引擎路由：优先当前业务域配置，其次当前 APP，默认智味
    var dom = state.domains.find(function (x) { return x.code === state.domain; });
    var app = currentTabApp();
    var engine = dom ? dom.engine : (app && app.engine ? app.engine : 'zhiwei');
    var payload = { question: q };
    if (dom) { payload.domain = dom.code; }
    var body = el('ap-body');
    var qBlock = document.createElement('div');
    qBlock.className = 'ap-msg ap-q-msg';
    qBlock.textContent = (dom ? dom.icon + ' ' + dom.name + ' · ' : '') + q;
    body.appendChild(qBlock);
    el('ap-input').value = '';
    var aBlock = document.createElement('div');
    aBlock.className = 'ap-msg ap-a-msg';
    aBlock.textContent = '⏳ 正在分析…';
    body.appendChild(aBlock);
    body.scrollTop = body.scrollHeight;
    engineProxy(engine, '/api/v1/assistant', payload)
      .then(function (j) {
        aBlock.innerHTML = '';
        if (!j.ok) { aBlock.innerHTML = '<div class="ap-err">❌ ' + ((j.error || {}).message || '无应答') + '</div>'; return; }
        // 回答 → Markdown 渲染（表格/加粗/列表/代码块全支持）
        var answerHtml = mdRender(j.answer || '（无答案）');
        aBlock.innerHTML = answerHtml;
        speakAnswer(j.answer || ''); // 🔊 语音播报结论摘要
        // 预警徽标
        (j.warn || []).forEach(function (w) {
          var tag = document.createElement('span');
          tag.className = 'ap-warn';
          tag.textContent = '⚠ ' + w;
          aBlock.appendChild(tag);
        });
        // AI 动作建议（确认后生成提醒/待办——人工确认制；v2：类型+直达链接+分派）
        (j.actions || []).forEach(function (ac) {
          var act = document.createElement('div');
          act.className = 'ap-action';
          var typeTxt = { approve: '审批', review: '复核', order: '补采', notify: '提醒', receipt: '回执' }[ac.type] || '提醒';
          act.innerHTML = '📌 <b>[' + typeTxt + ']</b> ' + escHtml(ac.subject || '') +
            (ac.body ? '<div style="color:var(--sub);margin-top:3px">' + escHtml(ac.body) + '</div>' : '') +
            '<div style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap">' +
            '<button class="act-btn" data-t="self">✅ 确认</button>' +
            '<button class="act-btn act-dispatch" data-t="dispatch">🚚 分派给…</button>' +
            (ac.url ? '<button class="act-btn act-go" data-url="' + escHtml(ac.url) + '">📍 直达办理</button>' : '') +
            '</div>';
          // 确认 → 生成自己的提醒
          act.querySelector('[data-t="self"]').addEventListener('click', function () {
            var b = this; b.disabled = true; b.textContent = '⏳…';
            fetch('/api/assistant/action', {
              method: 'POST', headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ to: '', subject: ac.subject || '', body: ac.body || '', domain: state.domain || '', action_type: ac.type || '', target_url: ac.url || '' })
            }).then(function (r) { return r.json(); }).then(function (rj) {
              if (rj.ok) { b.textContent = '✅ 已生成'; loadTodoBadge(); loadBell(); }
              else { b.textContent = '❌ 失败'; }
            }).catch(function () { b.textContent = '❌ 网络错误'; });
          });
          // 分派 → 选择同事
          act.querySelector('[data-t="dispatch"]').addEventListener('click', function () {
            var b = this;
            fetch('/api/users').then(function (r) { return r.json(); }).then(function (uj) {
              var users = uj.users || [];
              var names = users.map(function (u) { return u.username; });
              var to = prompt('分派给（输入用户名）：\n' + names.join(' / '), (ac.to || ''));
              if (!to) return;
              b.disabled = true; b.textContent = '⏳…';
              fetch('/api/assistant/action', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ to: to, subject: ac.subject || '', body: ac.body || '', domain: state.domain || '', action_type: ac.type || '', target_url: ac.url || '' })
              }).then(function (r) { return r.json(); }).then(function (rj) {
                if (rj.ok) { b.textContent = '✅ 已分派给 ' + to; loadBell(); }
                else { b.textContent = '❌ 失败'; }
              }).catch(function () { b.textContent = '❌ 网络错误'; });
            }).catch(function () { alert('加载用户失败'); });
          });
          // 直达办理
          var go = act.querySelector('.act-go');
          if (go) go.addEventListener('click', function () {
            openTab({ code: 'ACT', name: '直达办理', icon: '📍', url: '' + (window.PORTAL_ENGINES ? window.PORTAL_ENGINES.plm : 'http://127.0.0.1:8082') + go.getAttribute('data-url') });
          });
          aBlock.appendChild(act);
        });
        // 结构化表格数据（引擎 data.table）→ 追加表格
        if (j.data && j.data.table) {
          var tbl = document.createElement('table');
          tbl.className = 'md-table-extra';
          var head = '<tr>' + j.data.table.columns.map(function (c) { return '<th>' + c + '</th>'; }).join('') + '</tr>';
          var rows = j.data.table.rows.map(function (r) { return '<tr>' + r.map(function (c) { return '<td>' + c + '</td>'; }).join('') + '</tr>'; }).join('');
          tbl.innerHTML = head + rows;
          aBlock.appendChild(tbl);
        }
        body.scrollTop = body.scrollHeight;
      })
      .catch(function () { aBlock.innerHTML = '<div class="ap-err">❌ 助手服务不可达</div>'; });
  }

  /* ===== 头像菜单 ===== */
  function initAvatar() {
    var btn = el('btn-avatar'), menu = el('avatar-menu');
    btn.addEventListener('click', function (ev) { ev.stopPropagation(); menu.classList.toggle('hidden'); });
    document.addEventListener('click', function () { menu.classList.add('hidden'); });
    menu.addEventListener('click', function (ev) { ev.stopPropagation(); });
    menu.querySelectorAll('.am-item[data-act]').forEach(function (it) {
      it.addEventListener('click', function () {
        var act = it.getAttribute('data-act');
        menu.classList.add('hidden');
        if (act === 'pwd') { el('pwd-modal').classList.remove('hidden'); }
        if (act === 'admin') { openTab({ code: 'ADM', name: '系统设置', icon: '🛠', url: '' + (window.PORTAL_ENGINES?window.PORTAL_ENGINES.plm:'http://127.0.0.1:8082') + '/admin' }); }
      });
    });
    // 改密
    el('pwd-save').addEventListener('click', function () {
      var old = el('pwd-old').value, nw = el('pwd-new').value, out = el('pwd-result');
      out.className = 'scan-result';
      fetch('/api/change-password', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'old=' + encodeURIComponent(old) + '&new=' + encodeURIComponent(nw) })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.ok) { out.textContent = '✅ ' + j.message; out.classList.add('ok'); el('pwd-old').value = ''; el('pwd-new').value = ''; }
          else { out.textContent = '❌ ' + ((j.error || {}).message || '失败'); out.classList.add('err'); }
        });
    });
    document.querySelectorAll('[data-close]').forEach(function (b) {
      b.addEventListener('click', function () { el(b.getAttribute('data-close')).classList.add('hidden'); });
    });
    // Esc 关弹窗
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') { document.querySelectorAll('.modal').forEach(function (m) { m.classList.add('hidden'); }); }
    });
  }

  /* ===== 启动（失败重试，仅会话失效才跳登录——防循环刷新） ===== */
  function boot() {
    var attempts = 0;
    function tryBoot() {
      fetch('/api/apps')
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.ok) {
            hideBootHint(); /* 重连成功移除提示 */
            state.apps = j.apps || [];
            renderDesktop();
            initCmd(); initSearch(); initExpiry(); initScan(); initBell(); initAvatar(); initNotifybar(); initAssistant();
            loadBrief();
            el('btn-home').addEventListener('click', function () {
              // 回桌面：先同步渲染现有磁贴（零等待，防慢 fetch 造成"点了没反应"），再后台刷新
              el('tab-view').classList.add('hidden');
              el('desktop-view').classList.remove('hidden');
              renderDesktop();
              fetch('/api/apps').then(function (r) { return r.json(); }).then(function (j) {
                if (j.ok) { state.apps = j.apps || []; renderDesktop(); loadBrief(); }
              }).catch(function () {});
            });
            // Ctrl+Tab 循环切换页签（浏览器习惯，灵活切换）
            document.addEventListener('keydown', function (ev) {
              if (ev.ctrlKey && ev.key === 'Tab') {
                ev.preventDefault();
                if (!state.tabs.length) { return; }
                var idx = state.tabs.findIndex(function (t) { return t.id === state.activeTab; });
                var next = state.tabs[(idx + 1) % state.tabs.length];
                activateTab(next.id);
              }
            });
            // 双击 logo 区域回桌面（点 logo 弹出桌面层）
            var brand = document.querySelector('.tb-btn#btn-home');
            if (brand) { brand.title = '点我回到桌面（APP 桌面层）'; }
            return;
          }
          if (j.error && j.error.code === 'NOAUTH') { window.location.href = '/login'; return; }
          retryOrHint();
        })
        .catch(retryOrHint);
    }
    function showBootHint() {
      if (document.getElementById('boot-hint')) { return; }
      var d = document.createElement('div');
      d.id = 'boot-hint';
      d.style.cssText = 'position:fixed;left:50%;bottom:18px;transform:translateX(-50%);display:flex;gap:8px;align-items:center;padding:9px 16px;background:#fff7dc;border:1px solid #e8c37e;border-radius:10px;color:#8a6116;font-size:12.5px;z-index:999;box-shadow:0 4px 16px rgba(0,0,0,.12)';
      d.innerHTML = '⚠️ 桌面加载失败（服务繁忙或网络异常）<span style="font-size:11px;color:#9ca3af" id="boot-hint-sub">正在自动重连…</span>';
      document.body.appendChild(d);
    }
    function hideBootHint() {
      var h = document.getElementById('boot-hint');
      if (h) { h.remove(); }
    }
    function retryOrHint() {
      showBootHint(); /* 首失败即提示，不黑屏等 9s */
      if (attempts < 12) {
        attempts++;
        setTimeout(tryBoot, 1200); // 后台 1.2s 重试（服务自愈窗口），提示保持
        return;
      }
      /* 12 次后：保持提示 + 每 5s 后台重试（恢复后自动进桌面，不循环跳登录） */
      var bg = setInterval(function () {        fetch('/api/apps').then(function (r) { return r.json(); }).then(function (j) {
          if (j.ok) {
            clearInterval(bg);
            hideBootHint();
            boot2(); // 恢复后进入桌面
          }
        }).catch(function () {});
      }, 5000);
    }
    function boot2() {
      fetch('/api/apps').then(function (r) { return r.json(); }).then(function (j) {
        if (!j.ok) { window.location.href = '/login'; return; }
        state.apps = j.apps || [];
        renderDesktop();
        initCmd(); initSearch(); initExpiry(); initScan(); initBell(); initAvatar(); initNotifybar(); initAssistant();
        loadBrief();
        el('btn-home').addEventListener('click', function () {
          el('tab-view').classList.add('hidden');
          el('desktop-view').classList.remove('hidden');
        });
        document.addEventListener('keydown', function (ev) {
          if (ev.ctrlKey && ev.key === 'Tab') {
            ev.preventDefault();
            if (!state.tabs.length) { return; }
            var idx = state.tabs.findIndex(function (t) { return t.id === state.activeTab; });
            var next = state.tabs[(idx + 1) % state.tabs.length];
            activateTab(next.id);
          }
        });
      });
    }
    tryBoot();
  }
  boot();
})();
