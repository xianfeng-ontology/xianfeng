<?php
/* ============================================================
 * 表单设计器 v2（F2 三段式：组件库 / 画布所见即所得 / 属性面板）
 * 用法: /form-designer.php?code=rn-form  编辑现有
 *       /form-designer.php?new=1         新建
 * 核心理念：表单 = HTML 结构 + 控件注入（layout v2）
 * ============================================================ */
session_start();
require __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
/* 🔒 P3 克隆（填无漏 2026-09-16）：设计态页面准入闸（原【无此层】） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('表单设计器');
$editCode = trim((string) ($_GET['code'] ?? ''));
$isNew = (int) ($_GET['new'] ?? 0) === 1;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🛠 表单设计器 v2 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/css/controls.css">
<link rel="stylesheet" href="/assets/form-designer.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="fd-toolbar">
  <a class="back" href="/sysconfig?app=form">‹ 表单建模</a>
  <span class="name">🛠 表单设计器 v2</span>
  <input id="t-code" placeholder="代号（如 po-form）" style="width:120px" value="<?= htmlspecialchars($editCode) ?>" <?= $isNew ? '' : 'readonly style="width:120px;background:#F5F3EE"' ?>>
  <input id="t-name" placeholder="表单名称" style="width:160px">
  <input id="t-entity" placeholder="实体（数据表名）" style="width:140px">
  <span class="spacer"></span>
  <span style="display:flex;align-items:center;gap:5px">
    <span style="font-size:11px;color:var(--sub)">🎨 模式</span>
    <select id="t-dm" onchange="switchDm(this.value)" style="padding:6px 8px;border:1px solid var(--line);border-radius:7px;font-size:12px" title="切换预览模式（不转换已有结构）">
      <option value="entry">📝 录入</option>
      <option value="overlay">🖨 单据套打</option>
      <option value="doc">📄 文档合同</option>
    </select>
  </span>
  <span class="fd-mode">
    <button class="fd-btn fd-m-btn on" data-m="design" onclick="switchMode('design')">🖱 拖拽</button>
    <button class="fd-btn fd-m-btn" data-m="template" onclick="switchMode('template')">📋 模板</button>
    <button class="fd-btn fd-m-btn" data-m="source" onclick="switchMode('source')">💻 源码</button>
  </span>
  <span class="fd-tip" id="t-stat"></span>
  <button class="fd-btn fd-btn-g" onclick="previewForm()">预览</button>
  <button class="fd-btn fd-btn-p" onclick="saveForm()">💾 保存</button>
  <button class="fd-btn" id="btn-pub" onclick="publishForm()" title="发布转正：固化为业务实体（实体+字段+字典+子表），字段描述/长度/唯一/编码生效" style="background:#7B4FA6;color:var(--white);border:none">🚀 发布</button>
</div>

<div class="fd-main">
  <!-- 左：组件库 -->
  <div class="fd-lib" id="lib"></div>
  <!-- 中：画布 / 源码 / 模板 -->
  <div class="fd-canvas-wrap">
    <div class="fd-cw-bar">
      <span style="font-size:11px;color:var(--sub)">🖥 屏宽</span>
      <button class="fd-cw-btn on" data-w="860" onclick="canvasW(860)">💻 PC</button>
      <button class="fd-cw-btn" data-w="768" onclick="canvasW(768)">📱 平板</button>
      <button class="fd-cw-btn" data-w="375" onclick="canvasW(375)">📲 手机</button>
      <span style="flex:1"></span>
      <button class="fd-cw-btn" id="btn-paper" onclick="paperMode()" title="A4 纸张预览：画布呈纸面效果（所见即所得=打印）">📄 纸张</button>
      <button class="fd-cw-btn" id="btn-print" onclick="printPreview()" title="打开表单打印态并调起浏览器打印预览">🖨 打印预览</button>
    </div>
    <div class="fd-canvas" id="canvas"></div>
    <div class="fd-panel hidden" id="source-panel">
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
        <b style="font-size:13px">💻 HTML 源码</b><span style="font-size:11px;color:var(--sub)">锚点 = &lt;span data-ctl="c1"&gt;&lt;/span&gt;，缺失的控件会按锚点自动补齐</span>
        <span style="flex:1"></span>
        <button class="fd-btn fd-btn-p" onclick="applySource()">✅ 应用到画布</button>
      </div>
      <textarea id="source-ta" spellcheck="false" style="width:100%;height:70vh;font-family:Consolas,monospace;font-size:12px;border:1px solid var(--line);border-radius:8px;padding:12px;background:#FBFBF9"></textarea>
    </div>
    <div class="fd-panel hidden" id="template-panel">
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
        <b style="font-size:13px">📋 表格模板导入</b><span style="font-size:11px;color:var(--sub)">粘贴 HTML（Word 另存网页 / 在线转换产出），自动清洗 mso 垃圾标签；点击单元格可插控件（先在模板里放锚点或拖拽添加）</span>
        <span style="flex:1"></span>
        <button class="fd-btn fd-btn-p" onclick="importTemplate()">📥 导入为画布</button>
      </div>
      <textarea id="template-ta" spellcheck="false" placeholder="<table>…<td>物料名称</td>…</table>" style="width:100%;height:70vh;font-family:Consolas,monospace;font-size:12px;border:1px solid var(--line);border-radius:8px;padding:12px;background:#FBFBF9"></textarea>
    </div>
  </div>
  <!-- 右：属性面板 -->
  <div class="fd-prop" id="prop"></div>
</div>

<!-- 🔒 P4-B2（填无漏 2026-09-16）· 拆分第一步：94 KB 内联 JS 抽为外链资产（纯搬迁·零行为改动）；原脚本内 2 处 PHP 插值提升为 window.__FD_BOOT；令牌用 filemtime（遵 P3：禁硬编码）。 -->
<script>window.__FD_BOOT = { code: <?= json_encode($editCode) ?>, isNew: <?= $isNew ? 'true' : 'false' ?> };</script>
<script src="/assets/form-designer.js?v=<?= is_file(__DIR__ . '/assets/form-designer.js') ? filemtime(__DIR__ . '/assets/form-designer.js') : '1' ?>"></script>
</body>
</html>
