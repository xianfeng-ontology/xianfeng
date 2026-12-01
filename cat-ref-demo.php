<?php
/**
 * 本体引用能力 · L5 可视化验证页（**临时验证件** · 验完即删或转为正式 APP）
 * 目的：用真浏览器证明"鲜锋能显示策元的本体分类"——不是靠 API 返回值自我宣称。
 * 若老路点头做正式「本体引用 APP」，本页即其种子（届时改名 cat-ref.php 并纳入 portal_apps）。
 */
require_once __DIR__ . '/core/CategoryRefService.php';
session_start();
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }

$health = CategoryRefService::health();
$types = ['mat' => '原料', 'prd' => '产品', 'flv' => '风味', 'geo' => '产地'];
$type = (string) ($_GET['type'] ?? 'mat');
if (!isset($types[$type])) { $type = 'mat'; }

$rows = CategoryRefService::treeWithPath($type);
$link = ($type === 'mat') ? [] : CategoryRefService::link();
$t0 = microtime(true);
$rows2 = CategoryRefService::treeWithPath($type);
$cachedMs = round((microtime(true) - $t0) * 1000, 2);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🔗 本体引用 · 鲜锋</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/css/controls.css">
<style>
  body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg,#f5f6f8);margin:0;padding:20px;color:#111827}
  .wrap{max-width:1100px;margin:0 auto}
  h2{margin:0 0 4px}
  .sub{font-size:12px;color:#6b7280}
  .bar{display:flex;gap:8px;align-items:center;margin:14px 0;flex-wrap:wrap}
  .chip{padding:5px 12px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;font-size:12.5px;text-decoration:none;color:#374151}
  .chip.on{background:#0f6e56;color:#fff;border-color:#0f6e56}
  .card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px;margin-bottom:12px}
  .ok{color:#0f6e56}.err{color:#b91c1c}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{text-align:left;padding:7px 8px;border-bottom:1px solid #f0f1f3}
  th{background:#fafbfc;font-weight:600;color:#374151}
  code{background:#f3f4f6;border-radius:4px;padding:1px 5px;font-size:12px}
  .empty{padding:32px;text-align:center;color:#6b7280}
  .empty b{display:block;margin-bottom:6px;color:#374151}
</style>
</head>
<body>
<div class="wrap">
  <h2>🔗 本体引用（鲜锋 · 只读消费策元本体）</h2>
  <div class="sub">本体数据住在<b>策元</b>（唯一事实源，不外迁）；本页演示鲜锋的<b>引用能力</b> —— 跨引擎只读拉取，本地不留一份</div>

  <div class="card">
    <b>连接状态</b>：<?php if ($health['ok']): ?>
      <span class="ok">✅ 已连通</span> · 来源 <code><?= htmlspecialchars($health['base']) ?></code> · 顶层节点 <?= (int) $health['nodes'] ?> 个
    <?php else: ?>
      <span class="err">❌ <?= htmlspecialchars($health['error']) ?></span>
    <?php endif; ?>
    <div class="sub" style="margin-top:6px">缓存命中耗时 <?= $cachedMs ?> ms（首次需跨引擎约 130ms，缓存 600s）</div>
  </div>

  <div class="bar">
    <?php foreach ($types as $k => $label): ?>
      <a class="chip<?= $k === $type ? ' on' : '' ?>" href="?type=<?= urlencode($k) ?>"><?= htmlspecialchars($label) ?>（<?= htmlspecialchars($k) ?>）</a>
    <?php endforeach; ?>
    <span class="sub">共 <b><?= count($rows) ?></b> 个分类节点</span>
  </div>

  <div class="card">
    <?php if (!$rows): ?>
      <div class="empty">
        <b>暂无该类型的本体分类</b>
        <span class="sub">可能原因：策元侧该类型尚未建本体（type=<?= htmlspecialchars($type) ?>），或策元暂不可达</span>
      </div>
    <?php else: ?>
      <table>
        <thead><tr><th>编码</th><th>名称</th><th>名称链（面包屑）</th><th>字段数</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($rows, 0, 60) as $r): ?>
          <tr>
            <td><code><?= htmlspecialchars((string) $r['code']) ?></code></td>
            <td><?= htmlspecialchars((string) $r['name']) ?></td>
            <td class="sub"><?= htmlspecialchars((string) $r['path']) ?></td>
            <td><?= count((array) ($r['fields'] ?? [])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (count($rows) > 60): ?><div class="sub" style="margin-top:8px">（仅显示前 60 条，共 <?= count($rows) ?> 条）</div><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
