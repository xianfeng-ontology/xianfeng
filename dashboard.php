<?php
/* ═══════════════════════════════════════════════════════════
   智能洞察 · 角色驾驶舱（Insight · 只读）
   - KPI 卡片 + 问题发现 + 预警推送 + 趋势 + 方案推荐
   ═══════════════════════════════════════════════════════════ */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Insight.php';
require_once __DIR__ . '/core/MaterialMatch.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$d = Insight::dashboard($me);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📊 智能洞察 · 鲜锋</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/design-v2.css">
<style>
.dash-wrap{max-width:1100px;margin:20px auto;padding:0 16px}
.dash-head{display:flex;align-items:center;gap:12px;margin-bottom:16px}
.dash-role{font-size:14px;color:var(--sub,#8a8a8a)}
.kpi-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-bottom:20px}
.kpi-card{background:#fff;border:1px solid var(--line-2,#e5e5e0);border-radius:12px;padding:14px;text-align:center}
.kpi-icon{font-size:22px}.kpi-val{font-size:24px;font-weight:700;color:var(--brand,#0f6e56)}
.kpi-label{font-size:12px;color:var(--sub,#8a8a8a);margin-top:4px}
.section{background:#fff;border:1px solid var(--line-2,#e5e5e0);border-radius:12px;padding:16px;margin-bottom:16px}
.section h3{margin:0 0 12px;font-size:15px;color:#333}
.alert-item{display:flex;gap:10px;padding:8px 0;border-bottom:1px solid var(--line,#f0f0ec);font-size:13px}
.alert-item:last-child{border-bottom:none}
.alert-level{font-size:12px;padding:2px 8px;border-radius:10px;flex-shrink:0}
.alert-danger{background:#FDECEC;color:#C0392B}.alert-warn{background:#FDF3E3;color:#8A6116}.alert-info{background:#E8F1FD;color:#2C5F9E}
.trend-row{display:flex;gap:8px;align-items:center;font-size:12px;margin:4px 0}
.trend-bar{height:14px;background:var(--brand,#0f6e56);border-radius:3px;min-width:2px}
.rec-item{padding:6px 0;font-size:13px;border-bottom:1px solid var(--line,#f0f0ec)}
.rec-item:last-child{border-bottom:none}
.empty{color:var(--sub,#aaa);font-size:12px;padding:8px 0}
</style>
</head>
<body>
<div class="dash-wrap">
  <div class="dash-head">
    <h2 style="margin:0">📊 智能洞察</h2>
    <span class="dash-role"><?= e($d['role_name']) ?> · <?= e($d['username']) ?></span>
  </div>

  <div class="kpi-grid">
    <?php foreach (($d['kpis'] ?? []) as $k): ?>
    <?php
      /* 🔴 P0-A 渲染层诚实化（2026-09-12 · 守如铁）：
         原写法 `<?= (int) $k['value'] ?>` 会把 **null 强转成 0** ——
         ⇒ 即使上层判了"语义不成立"（value=null），到渲染层**又变回 0** ⇒ **伪 0 在最后一米复活**。
         判据：value === null ⇒ 显「⚪ 口径不适用」**不显数字**。 */
      $__unknown = array_key_exists('value', $k) && $k['value'] === null;
    ?>
    <div class="kpi-card"<?= $__unknown ? ' title="' . e((string) ($k['caliber_note'] ?? '')) . '" style="opacity:.72"' : '' ?>><div class="kpi-icon"><?= e($k['icon']) ?></div><div class="kpi-val"<?= $__unknown ? ' style="font-size:12px;line-height:1.3;color:#6b7280"' : '' ?>><?= $__unknown ? '⚪ 口径不适用' : (int) $k['value'] ?></div><div class="kpi-label"><?= e($k['label']) ?></div></div>
    <?php endforeach; ?>
  </div>

  <div class="section">
    <h3>⚠️ 问题发现</h3>
    <?php if (empty($d['problems'])): ?><div class="empty">暂无问题</div><?php endif; ?>
    <?php foreach (($d['problems'] ?? []) as $p): ?>
    <div class="alert-item"><span class="alert-level alert-<?= e($p['level']) ?>"><?= $p['level'] === 'danger' ? '🔴' : ($p['level'] === 'warn' ? '🟡' : '🔵') ?></span><div><b><?= e($p['title']) ?></b> — <?= e($p['detail']) ?> <span style="color:var(--brand)">→ <?= e($p['action']) ?></span></div></div>
    <?php endforeach; ?>
  </div>

  <div class="section">
    <h3>🚨 预警推送</h3>
    <?php if (empty($d['warnings'])): ?><div class="empty">暂无预警</div><?php endif; ?>
    <?php foreach (($d['warnings'] ?? []) as $w): ?>
    <div class="alert-item"><span class="alert-level alert-<?= e($w['level']) ?>"><?= $w['level'] === 'danger' ? '🔴' : '🟡' ?></span><div><b><?= e($w['title']) ?></b> — <?= e($w['detail']) ?> <span style="color:var(--brand)">→ <?= e($w['action']) ?></span></div></div>
    <?php endforeach; ?>
  </div>

  <div class="section">
    <h3>📈 趋势分析</h3>
    <?php foreach (($d['trends'] ?? []) as $t): ?>
      <div style="margin-bottom:10px"><b><?= e($t['label']) ?></b>
      <?php if ($t['data']): foreach ($t['data'] as $r): $max = max(1, max(array_column($t['data'], 'count'))); ?>
        <div class="trend-row"><span style="width:80px"><?= e((string) ($r['date'] ?? $r['status'] ?? '')) ?></span><div class="trend-bar" style="width:<?= (int) round((int) $r['count'] / $max * 200) ?>px"></div><span><?= (int) $r['count'] ?></span></div>
      <?php endforeach; else: ?><div class="empty">暂无数据</div><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="section">
    <h3>💡 方案推荐</h3>
    <?php if (empty($d['recommendations'])): ?><div class="empty">暂无推荐</div><?php endif; ?>
    <?php foreach (($d['recommendations'] ?? []) as $r): ?>
      <div class="rec-item"><b><?= e($r['title']) ?></b><br><?= e($r['detail']) ?><?php foreach (($r['items'] ?? []) as $it): ?><div style="padding-left:16px;color:var(--sub,#666)">· <?= e($it) ?></div><?php endforeach; ?></div>
    <?php endforeach; ?>
  </div>
</div>
</body>
</html>
