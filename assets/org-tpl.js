/* 按业务域铺设角色（B 项 · 2026-09-24 掘其用）
   ── 独立文件（不嵌 PHP echo）⇒ 避开"PHP 字符串引号地狱"
   ── 依赖：window.__orgSelId / __orgSelName（由 org.js 提供）+ #dtpl-mask 弹窗 DOM（org.php 内）
   ── 2026-09-24 修：脚本执行时 DOM 可能尚未解析（脚本在弹窗 DOM 之前）⇒ 等 DOM 就绪再初始化；
      并把原来的"静默 return"改为显式告警（原静默 return 导致"点不动且无提示"）*/
(function () {
  function init() {
    var mask = document.getElementById('dtpl-mask');
    var list = document.getElementById('dtpl-list');
    var orgLab = document.getElementById('dtpl-org');
    var btn = document.getElementById('oc-domain-tpl');

    if (!btn) {
      console.warn('[org-tpl] 未找到按钮 #oc-domain-tpl — 功能不可用');
      return;
    }
    if (!mask || !list) {
      console.warn('[org-tpl] 未找到弹窗 DOM #dtpl-mask / #dtpl-list — 功能不可用');
      return;
    }

    function openTpl() {
      var sel = 0;
      /* 三重兜底：①稳定桥 ②DOM 选中态 ③提示 */
      var diagS = [];
      diagS.push('bridge=' + (typeof window.__orgSelId));
      if (window.__orgSelId) { sel = window.__orgSelId() || 0; diagS.push('bridgeVal=' + sel); }
      if (!sel) {
        var hit = document.querySelector('.org-row.sel');
        diagS.push('selRow=' + (hit ? 'yes' : 'no'));
        if (hit) diagS.push('dataId=' + hit.getAttribute('data-id'));
        if (hit && hit.getAttribute('data-id')) { sel = parseInt(hit.getAttribute('data-id'), 10) || 0; }
      }
      diagS.push('rows=' + document.querySelectorAll('.org-row').length);
      diagS.push('selRows=' + document.querySelectorAll('.org-row.sel').length);
      console.log('[org-tpl] 诊断: ' + diagS.join(' · '));
      if (!sel) { alert('请先在左侧选择一个组织节点（点一下组织树里的节点）'); return; }
      if (window.__orgSelName && orgLab) {
        orgLab.textContent = '「' + (window.__orgSelName() || ('#' + sel)) + '」';
      }
      list.innerHTML = '<div style="color:#6b6a64;font-size:12px">加载模板…</div>';
      mask.style.display = 'block';
      fetch('/api/org/domain_tpl').then(function (r) { return r.json(); }).then(function (j) {
        if (!j.ok) {
          list.innerHTML = '<div style="color:#b91c1c;font-size:12px">加载失败：' +
            String((j.error && j.error.message) || '') + '</div>';
          return;
        }
        var ds = j.domains || {};
        var keys = Object.keys(ds);
        if (!keys.length) {
          list.innerHTML = '<div style="color:#6b6a64;font-size:12px">无模板</div>';
          return;
        }
        list.innerHTML = keys.map(function (d) {
          var chips = (ds[d] || []).map(function (x) {
            return '<span style="display:inline-block;padding:1px 8px;border-radius:8px;font-size:11px;background:#e1f5ee;color:#0f6e56;margin:2px">' +
              x.level_name + '·' + x.action + '</span>';
          }).join('');
          return '<div style="border:1px solid #e4e2da;border-radius:10px;padding:10px 12px;display:flex;align-items:center;gap:10px">' +
            '<div style="flex:1"><b style="font-size:13px">' + d + '</b><br>' + chips + '</div>' +
            '<button class="btn" data-apply="' + sel + '" data-domain="' + d + '">铺设</button></div>';
        }).join('');
        Array.prototype.forEach.call(list.querySelectorAll('[data-apply]'), function (b) {
          b.addEventListener('click', function () {
            applyTpl(parseInt(b.getAttribute('data-apply'), 10), b.getAttribute('data-domain'));
          });
        });
      }).catch(function (e) {
        list.innerHTML = '<div style="color:#b91c1c;font-size:12px">加载失败：' + String(e.message || '') + '</div>';
      });
    }

    function applyTpl(orgId, domain) {
      if (!confirm('把「' + domain + '」的标准四级角色铺到该组织？已存在的会自动跳过。')) { return; }
      fetch('/api/org/domain_tpl', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ org_id: orgId, domain: domain })
      }).then(function (r) { return r.json(); }).then(function (j) {
        if (j.ok) {
          alert('已铺设：' + j.message);
          mask.style.display = 'none';
          location.reload();
        } else {
          alert('失败：' + String((j.error && j.error.message) || ''));
        }
      }).catch(function (e) { alert('失败：' + e.message); });
    }

    window.__orgCloseTpl = function () { mask.style.display = 'none'; };
    btn.addEventListener('click', openTpl);
  }

  /* 等 DOM 就绪（脚本可能先于弹窗 DOM 执行） */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();