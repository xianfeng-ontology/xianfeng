/* ============================================================
 * toast.js — 统一轻量提示（章程 P1-7：用 toast 替代 alert）
 * 用法: toast('消息')           普通提示
 *       toast('消息', 1)        错误提示（红）
 *       toast('消息', 0, 3500)  自定义时长 ms
 * 自包含：无需外部依赖，重复引入安全
 * ============================================================ */
(function () {
  if (window.__xfToast) { return; }
  var t = document.createElement('div');
  t.id = 'xf-toast';
  t.style.cssText = 'position:fixed;left:50%;bottom:48px;transform:translateX(-50%) translateY(20px);'
    + 'background:rgba(30,30,28,0.94);color:#fff;padding:10px 22px;border-radius:10px;font-size:13px;'
    + 'z-index:99999;opacity:0;transition:opacity .25s,transform .25s;pointer-events:none;'
    + 'font-family:"Segoe UI","Microsoft YaHei",sans-serif;box-shadow:0 6px 24px rgba(0,0,0,.18);'
    + 'max-width:80vw;word-break:break-word;line-height:1.5';
  document.addEventListener('DOMContentLoaded', function () {
    if (!document.getElementById('xf-toast')) { document.body.appendChild(t); }
  });
  if (document.body) { document.body.appendChild(t); }
  var timer = null;
  window.__xfToast = true;
  window.toast = function (msg, isError, duration) {
    t.textContent = msg == null ? '' : String(msg);
    t.style.background = isError ? 'rgba(163,45,45,.95)' : 'rgba(30,30,28,.94)';
    t.style.opacity = '1';
    t.style.transform = 'translateX(-50%) translateY(0)';
    if (timer) { clearTimeout(timer); }
    timer = setTimeout(function () {
      t.style.opacity = '0';
      t.style.transform = 'translateX(-50%) translateY(20px)';
    }, duration || 2600);
  };
})();
