<?php
/**
 * 📜 统一日志中心 v2（指挥舱布局）
 * 顶部：日志洞察 · 左侧：日志类型 · 右上：查询检索 · 右下：分页详细信息
 */
/* 🔒 P1 跨引擎收尾：本页原缺 session_start() ⇒ $_SESSION 恒空 ⇒ 连 admin 都 403（既有缺陷） */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$me = $_SESSION['portal_user'] ?? null;
if (!$me || ($me['role'] ?? '') !== 'admin') { http_response_code(403); exit('仅管理员'); }
if ((($me['role'] ?? '') === 'admin')) { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::adminOverride('日志中心', '管理员通过专属页闸'); }

function je4(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$pdo = Database::pdo();

// 日志类型定义
$tabs = [
    'event'     => ['⚡', '事件河流', 'event_log', '数据河流：发布→消费→标记，全链路追踪'],
    'query'     => ['🔍', '查询日志', 'query_log', '每次数据查询：用户/实体/耗时/结果行数'],
    'operation' => ['📝', '操作日志', 'operation_log', '用户操作：增删改查/配置变更/审批流转'],
    'adoption'  => ['📈', '采纳率',   'adoption_log', '双飞轮反馈：采纳/修改/拒绝/执行'],
    'login'     => ['🔑', '登录审计', 'login_attempts', '登录尝试：成功/失败/IP/时间'],
    'slow'      => ['🐢', '慢查询',   'slow_query_log', '慢查询检测：SQL/耗时/调用位置'],
    'error'     => ['💥', '错误聚合', 'error_aggregation', '错误统计：类型/模块/首次/末次/次数'],
    'flow'      => ['🔀', '流程日志', 'flow_logs', '审批流程节点流转记录'],
    'change'    => ['📦', '变更包',   'change_packages', '数据库变更：正向/回滚/状态'],
    'code'      => ['💻', '代码变更', 'code_changelog', '代码文件变更记录'],
];

$range = (int) ($_GET['days'] ?? 1);
$ranges = [1 => '今天', 3 => '3天', 7 => '7天', 30 => '30天', 90 => '90天'];
$active = isset($tabs[$_GET['tab'] ?? '']) ? (string) $_GET['tab'] : 'event';
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 20;
$kw = trim((string) ($_GET['kw'] ?? ''));
$sens = trim((string) ($_GET['sens'] ?? '')); // 敏感筛选（operation 页）
$table = $tabs[$active][2];

// 统计（左侧计数）
$stats = [];
foreach ($tabs as $k => $info) {
    $t = $info[2];
    try {
        $all = (int) $pdo->query("SELECT COUNT(*) FROM [$t]")->fetchColumn();
        $recent = (int) $pdo->query("SELECT COUNT(*) FROM [$t] WHERE created_at > datetime('now','-$range day')")->fetchColumn();
        $stats[$k] = ['all' => $all, 'recent' => $recent];
    } catch (Throwable $e) {
        $stats[$k] = ['all' => 0, 'recent' => 0];
    }
}

// 关键词搜索列（对每个表挑 2-3 个文本列）
$searchCols = [
    'event_log' => ['event_type', 'entity', 'trace_id'],
    'query_log' => ['user_name', 'entity', 'action'],
    'operation_log' => ['user_name', 'module', 'detail'],
    'adoption_log' => ['user_name', 'action'],
    'login_attempts' => ['user_name', 'ip'],
    'slow_query_log' => ['sql_text', 'called_from'],
    'error_aggregation' => ['error_key', 'module', 'sample'],
    'flow_logs' => ['action', 'operator'],
    'change_packages' => ['title', 'status'],
    'code_changelog' => ['file', 'description'],
];
$scols = $searchCols[$table] ?? [];

// 加载数据（关键词 + 分页）
function loadTablePaged(string $table, int $range, string $kw, array $scols, int $limit, int $offset, string $sens = ''): array {
    global $pdo;
    try {
        $where = "created_at > datetime('now', ?)";
        $params = ["-{$range} day"];
        if ($kw !== '' && $scols) {
            $conds = [];
            foreach ($scols as $c) { $conds[] = "[$c] LIKE ?"; $params[] = "%{$kw}%"; }
            $where .= ' AND (' . implode(' OR ', $conds) . ')';
        }
        if ($sens !== '' && $table === 'operation_log') {
            $where .= $sens === 'all' ? " AND sensitivity IN ('sensitive','critical')" : " AND sensitivity = ?";
            if ($sens !== 'all') { $params[] = $sens; }
        }
        $st = $pdo->prepare("SELECT * FROM [$table] WHERE $where ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}
function countPaged(string $table, int $range, string $kw, array $scols, string $sens = ''): int {
    global $pdo;
    try {
        $where = "created_at > datetime('now', ?)";
        $params = ["-{$range} day"];
        if ($kw !== '' && $scols) {
            $conds = [];
            foreach ($scols as $c) { $conds[] = "[$c] LIKE ?"; $params[] = "%{$kw}%"; }
            $where .= ' AND (' . implode(' OR ', $conds) . ')';
        }
        if ($sens !== '' && $table === 'operation_log') {
            $where .= $sens === 'all' ? " AND sensitivity IN ('sensitive','critical')" : " AND sensitivity = ?";
            if ($sens !== 'all') { $params[] = $sens; }
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM [$table] WHERE $where");
        $st->execute($params);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}
$total = countPaged($table, $range, $kw, $scols, $sens);
$pages = max(1, (int) ceil($total / $per));
if ($page > $pages) { $page = $pages; }
$rows = loadTablePaged($table, $range, $kw, $scols, $per, ($page - 1) * $per, $sens);
$cols = $rows ? array_keys($rows[0]) : [];
$showCols = array_values(array_diff($cols, ['id']));

// 顶部洞察统计
$insight = [];
try {
    $insight['events_today'] = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE created_at > datetime('now','-1 day')")->fetchColumn();
    $insight['events_pub'] = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE status='pub'")->fetchColumn();
    $insight['queries_today'] = (int) $pdo->query("SELECT COUNT(*) FROM query_log WHERE created_at > datetime('now','-1 day')")->fetchColumn();
    $insight['ops_today'] = (int) $pdo->query("SELECT COUNT(*) FROM operation_log WHERE created_at > datetime('now','-1 day')")->fetchColumn();
    $insight['slow_cnt'] = (int) $pdo->query("SELECT COUNT(*) FROM slow_query_log")->fetchColumn();
    $insight['err_cnt'] = (int) $pdo->query("SELECT COUNT(*) FROM error_aggregation")->fetchColumn();
    $insight['adopt_cnt'] = (int) $pdo->query("SELECT COUNT(*) FROM adoption_log")->fetchColumn();
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>📜 日志中心 · 鲜锋</title>
<script src="/assets/toast.js"></script>
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<link rel="stylesheet" href="/assets/logs.css?v=20260818">
</head>
<body>

<!-- 左侧：日志类型 -->
<nav class="side">
  <div class="st">📜 日志中心</div>
  <?php foreach ($tabs as $k => $info): $st = $stats[$k]; ?>
  <a class="si <?= $active === $k ? 'on' : '' ?>" href="?tab=<?= $k ?>&days=<?= $range ?><?= $kw !== '' ? '&kw=' . urlencode($kw) : '' ?>">
    <span class="ic"><?= $info[0] ?></span><?= $info[1] ?><span class="cnt"><?= $st['recent'] ?>/<?= $st['all'] ?></span>
  </a>
  <?php endforeach; ?>
  <div style="margin-top:auto;padding:12px 10px;font-size:10.5px;color:var(--sub);border-top:1px solid var(--line);line-height:1.6">trace_id 全链路追踪<br>查询 ↔ 事件 ↔ 操作</div>
</nav>

<!-- 主区 -->
<div class="main">
  <!-- 顶部：日志洞察 -->
  <div class="insight">
    <div class="in-cell g"><span class="v"><?= (int)($insight['events_today'] ?? 0) ?></span><span class="l">今日事件</span></div>
    <div class="in-cell y"><span class="v"><?= (int)($insight['events_pub'] ?? 0) ?></span><span class="l">待消费事件</span></div>
    <div class="in-cell b"><span class="v"><?= (int)($insight['queries_today'] ?? 0) ?></span><span class="l">今日查询</span></div>
    <div class="in-cell g"><span class="v"><?= (int)($insight['ops_today'] ?? 0) ?></span><span class="l">今日操作</span></div>
    <div class="in-cell y"><span class="v"><?= (int)($insight['slow_cnt'] ?? 0) ?></span><span class="l">慢查询</span></div>
    <div class="in-cell r"><span class="v"><?= (int)($insight['err_cnt'] ?? 0) ?></span><span class="l">错误聚合</span></div>
    <div class="in-cell b"><span class="v"><?= (int)($insight['adopt_cnt'] ?? 0) ?></span><span class="l">采纳反馈</span></div>
  </div>

  <!-- 右上：查询检索 -->
  <div class="search-bar">
    <form method="get" action="/logs" style="display:flex;gap:10px;flex:1">
      <input type="hidden" name="tab" value="<?= je4($active) ?>">
      <input type="hidden" name="days" value="<?= $range ?>">
      <?php if ($active === 'operation'): ?>
      <select name="sens" onchange="this.form.submit()" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px">
        <option value="" <?= $sens === '' ? 'selected' : '' ?>>全部操作</option>
        <option value="all" <?= $sens === 'all' ? 'selected' : '' ?>>🔒 敏感操作</option>
        <option value="sensitive" <?= $sens === 'sensitive' ? 'selected' : '' ?>>敏感</option>
        <option value="critical" <?= $sens === 'critical' ? 'selected' : '' ?>>🚨 关键</option>
      </select>
      <?php endif; ?>
      <input type="text" name="kw" value="<?= je4($kw) ?>" placeholder="🔍 搜索 <?= $tabs[$active][1] ?>（<?= implode(' / ', $scols) ?>）…">
      <span class="rg">
        <?php foreach ($ranges as $d => $label): ?>
        <a href="?tab=<?= $active ?>&days=<?= $d ?><?= $kw !== '' ? '&kw=' . urlencode($kw) : '' ?>" class="<?= $range === $d ? 'on' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
      </span>
    </form>
  </div>

  <!-- 右下：分页详细信息 -->
  <div class="table-area">
    <?php if ($rows): ?>
    <div class="tbl-wrap">
      <table>
        <thead><tr><?php foreach ($showCols as $c): ?><th><?= je4($c) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <?php foreach ($showCols as $c): $v = $r[$c] ?? ''; ?>
          <td><?php
            if (is_null($v) || $v === '') echo '<span style="color:#ccc">—</span>';
            elseif (strlen((string)$v) > 80) echo '<code title="'.je4((string)$v).'">'.je4(substr((string)$v,0,80)).'…</code>';
            elseif (in_array($c, ['status','action','event_type','cell_type','result_row'])) {
              $cls = str_contains((string)$v, 'fail')||str_contains((string)$v, 'error') ? 'tag-err'
                   : (str_contains((string)$v, 'done')||str_contains((string)$v, 'pub')||str_contains((string)$v, 'success') ? 'tag-ok'
                   : (str_contains((string)$v, 'warn') ? 'tag-warn' : 'tag-info'));
              echo '<span class="tag '.$cls.'">'.je4((string)$v).'</span>';
            }
            elseif (in_array($c, ['payload','filter_json','sample','sql_text','sql_forward','sql_rollback','detail'])) {
              $preview = is_string($v) ? je4(substr($v, 0, 60)) : je4(json_encode($v, JSON_UNESCAPED_UNICODE));
              echo '<code title="'.je4(is_string($v)?$v:json_encode($v,JSON_UNESCAPED_UNICODE)).'">'.$preview.'…</code>';
            }
            else echo je4((string)$v);
          ?></td>
          <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="pager">
      <span class="info">共 <?= $total ?> 条 · <?= $pages ?> 页<?= $kw !== '' ? ' · 关键词「' . je4($kw) . '」' : '' ?></span>
      <?php if ($page > 1): ?><a href="?tab=<?= $active ?>&days=<?= $range ?>&page=<?= $page - 1 ?><?= $kw !== '' ? '&kw=' . urlencode($kw) : '' ?>">‹ 上一页</a><?php endif; ?>
      <?php
      $start = max(1, min($page - 2, $pages - 4));
      $end = min($pages, $start + 4);
      for ($i = $start; $i <= $end; $i++):
      ?>
      <?php if ($i === $page): ?><span class="cur"><?= $i ?></span>
      <?php else: ?><a href="?tab=<?= $active ?>&days=<?= $range ?>&page=<?= $i ?><?= $kw !== '' ? '&kw=' . urlencode($kw) : '' ?>"><?= $i ?></a><?php endif; ?>
      <?php endfor; ?>
      <?php if ($page < $pages): ?><a href="?tab=<?= $active ?>&days=<?= $range ?>&page=<?= $page + 1 ?><?= $kw !== '' ? '&kw=' . urlencode($kw) : '' ?>">下一页 ›</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="empty">📭 <?= $tabs[$active][1] ?><?= $range ?>天内<?= $kw !== '' ? '匹配「' . je4($kw) . '」' : '' ?>暂无数据</div>
    <?php endif; ?>
  </div>
</div>

</body>
</html>
