<?php
/**
 * 智味 · 智能问数页（AskEngine 界面 · 只读）
 * 输入问题 → 规则/关键词通道命中 → 表格结果；未命中提示交还 AI 助手
 */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$askError = '';
$result = null;
$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    require_once __DIR__ . '/core/AskEngine.php';
    $result = AskEngine::route($q, $me);
    if ($result === null) {
        $askError = '未命中问数函数，交还 AI 助手（可尝试："采购订单列表""哪些证书快到期""系统有多少数据"）';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🤖 智能问数 · 鲜锋</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/design-v2.css">
<style>
.ask-wrap{max-width:960px;margin:24px auto;padding:0 16px}
.ask-bar{display:flex;gap:8px;margin-bottom:16px}
.ask-bar input{flex:1;padding:10px 14px;border:1px solid var(--line-2);border-radius:10px;font-size:14px}
.ask-bar button{padding:10px 20px;border:none;border-radius:10px;background:var(--brand,#0f6e56);color:#fff;font-size:14px;cursor:pointer}
.ask-hint{font-size:12px;color:var(--sub,#8a8a8a);margin-bottom:16px}
.ask-table-wrap{overflow:auto;border:1px solid var(--line-2);border-radius:10px}
.ask-table{width:100%;border-collapse:collapse;font-size:13px}
.ask-table th{background:var(--cream,#f7f7f5);padding:8px 10px;text-align:left;font-weight:600;border-bottom:1px solid var(--line-2)}
.ask-table td{padding:8px 10px;border-bottom:1px solid var(--line, #eee)}
.ask-meta{font-size:12px;color:var(--sub,#8a8a8a);margin-top:10px}
.ask-err{background:#FDF3E3;border:1px solid #E8C37E;color:#8A6116;border-radius:10px;padding:12px;font-size:13px;margin-bottom:16px}
.ask-examples{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}
.ask-examples a{font-size:12px;padding:5px 12px;border:1px solid var(--line-2);border-radius:20px;text-decoration:none;color:var(--brand,#0f6e56);cursor:pointer}
.ask-examples a:hover{background:var(--cream,#f7f7f5)}
</style>
</head>
<body>
<div class="ask-wrap">
  <h2 style="margin:20px 0 8px">🤖 智能问数</h2>
  <p class="ask-hint">自然语言查询业务数据（只读·安全护栏·AI 只出草案）</p>
  <div class="ask-examples">
    <a href="/ask.php?q=采购订单列表">📋 采购订单列表</a>
    <a href="/ask.php?q=最近的采购单">🕐 最近的采购单</a>
    <a href="/ask.php?q=哪些证书快到期">⚠️ 哪些证书快到期</a>
    <a href="/ask.php?q=系统有多少数据">📊 系统有多少数据</a>
    <a href="/ask.php?q=审批中的采购单">⏳ 审批中的采购单</a>
  </div>
  <form class="ask-bar" method="get" action="/ask.php">
    <input name="q" value="<?= e($q) ?>" placeholder="输入问题，如：成都供应商的采购单、最近的采购单…" autofocus>
    <button type="submit">🔍 问数</button>
  </form>
  <?php if ($askError): ?><div class="ask-err">💡 <?= e($askError) ?></div><?php endif; ?>
  <?php if ($result && $result['ok']): ?>
    <div class="ask-meta"><?= e($result['fn_name'] ?? '') ?> · <?= (int) ($result['total'] ?? 0) ?> 条<?= !empty($result['truncated']) ? '（已截断）' : '' ?> · <?= (int) ($result['latency_ms'] ?? 0) ?>ms</div>
    <div class="ask-table-wrap">
      <table class="ask-table">
        <thead><tr><?php foreach (($result['headers'] ?? []) as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach (($result['rows'] ?? []) as $row): ?>
          <tr><?php foreach (($result['columns'] ?? []) as $col): ?><td><?= e((string) ($row[$col] ?? '')) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
</body>
</html>