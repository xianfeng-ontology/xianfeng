/* 鲜锋 · 相关 APP 导航统一跳转工具（跨引擎克隆件 · 承 B.10.5 母本与克隆铁律）
 * ============================================================================
 * 母本：`WWW/zhiwei/assets/open-app-tab.js`（1,355 B · 赋值式 `window.openAppTab`）
 * 克隆：填无漏 2026-09-16（表单中心架构链 B-1 ③「补 openAppTab」）
 * 原则（APP 设计原则 2026-09-01 · 老路定调）：与当前 APP 相关的 APP 放顶部右侧工具栏，
 *   点击 = 与桌面打开 APP 同样效果（工作台开新页签 / 已开激活）。
 * 铁律：页面内打开其他 APP 一律走本封装，⛔ 不在当前 APP 框架内导航（iframe 不换 src、不 location 跳）。
 *
 * ── 收敛清单（B.10.5 要求：克隆后逐项核对并改写）────────────────────────────
 * ① 系统名/品牌：本件为通用工具，无品牌串 ⇒ 无需改写 ✅
 * ② 路径/端口：无硬编码 ✅
 * ③ 宿主能力差异（**本项为鲜锋特有，必须如实登记**）：
 *      智味宿主  `window.openTabByCode = function (code, url)`  ← **2 参，支持深度链接**
 *      鲜锋宿主  `window.openTabByCode = function (code)`       ← **1 参，仅按磁贴代号开页签**
 *      ⇒ 本件做**能力探测**：`fn.length >= 2` ⇒ 传 url（智味型）；否则传 code（鲜锋型）
 *      ⇒ 鲜锋型下 **url 无法消费**（深度链接缺口），本件**不静默丢弃**：
 *         `console.info` 明示缺口，且 **不额外开新标签页**（避免"双开"）
 *      ⇒ **待补宿主能力**：建议增强 `WWW/ceyuan/assets/portal.js` 的 `openTabByCode` 接受 url
 *         （属共享件改动 ⇒ 单独立项，见交差件「待裁项」）
 * ④ APP 注册：无（本件不注册 APP）✅   ⑤ 种子数据：无 ✅
 *
 * 用法：
 *   <script src="/assets/open-app-tab.js?v=<?= @filemtime(__DIR__.'/assets/open-app-tab.js') ?: '1' ?>"></script>
 *   <a href="javascript:void(0)" onclick="openAppTab('BB01','表单中心','/sysconfig?app=form')">📝 表单中心</a>
 */
(function () {
  'use strict';
  if (window.openAppTab) { return; }
  window.openAppTab = function (code, name, url) {
    var P = null;
    try { P = window.parent; } catch (e) { P = null; }          /* 跨源访问 parent 会抛错 */
    if (P && P !== window && typeof P.openTabByCode === 'function') {
      var supportsUrl = P.openTabByCode.length >= 2;             /* 能力探测（不靠猜） */
      try {
        P.openTabByCode(code, supportsUrl ? url : undefined);
      } catch (e) {
        P.openTabByCode(code);
      }
      if (url && !supportsUrl) {
        /* 鲜锋宿主仅按代号开页签 ⇒ url 未消费。如实提示，不静默丢弃、不双开 */
        try { console.info('[openAppTab] 鲜锋宿主 openTabByCode(code) 暂不支持深度链接 url：' + url + '（已按 ' + code + ' 打开对应 APP 页签）'); } catch (e) {}
      }
      return;
    }
    /* 直连 / 跨源（无工作台父级）⇒ 新标签页兜底 */
    if (url) { window.open(url, '_blank'); }
  };
})();
