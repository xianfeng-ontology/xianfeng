<?php
/**
 * 本体引用（本体引用 APP）· 鲜锋 · 2026-09-17 掘其用
 * ============================================================================
 * 定位：**本体引用的统一入口与消费范例** —— 鲜锋各页从策元"引用"本体（只读），本地不留一份。
 * 依据：老路 2026-09-17「不迁移本体数据，只建设本体的引用能力」+ 宪法级纠正 #1207
 *       （本体/血缘/图谱/运行态统一策元维护，他引擎只做 API 引用）。
 *
 * 设计要点：
 *   · **类型清单动态拉取**（不写死）：从 CategoryRefService 逐个探测策元侧有哪些本体类型有数据
 *     —— 遵 B.10.2「一切皆可配置」，策元加一个类型，本页自动多一个页签。
 *   · **只读**：全程走 CategoryRefService（跨引擎 GET + 签名 + 600s 缓存），无任何写操作。
 *   · **连接状态可见**：策元不可达时显式告知 + 给出业务指引（不静默、不阻塞）。
 *   · **三态必现**：加载态 / 空态（给指引）/ 错态（持久显示原因）。
 *   · **样式令牌化**：用 var(--*) 令牌，不写裸色值（承颜如栅口径）。
 */
require_once __DIR__ . '/core/CategoryRefService.php';
require_once __DIR__ . '/core/ExternalRef.php';
require_once __DIR__ . '/core/DesignAccess.php';
session_start();
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }

/* 🩺 外挂只读库自检（S3 · 2026-09-17）：一页看清"鲜锋能引用策元什么、通不通" */
$lib = ExternalRef::health();

/* 本体类型候选（**探测用清单**：仅用于"问策元有没有这一类"，不是写死的展示清单；
   页面实际展示的页签 = 探测后有数据的那些 + 当前选中项，避免露出"空类型"页签） */
const TYPE_CANDIDATES = [
    'mat' => '原料', 'prd' => '产品', 'flv' => '风味', 'geo' => '产地', 'equ' => '设备',
    'pkg' => '包材', 'qlt' => '质量', 'prc' => '工艺', 'org' => '组织', 'kb' => '知识',
    'doc' => '订单', 'equ_cat' => '设备分类',
];

$health = CategoryRefService::health();

/* 动态探测：哪些类型真有数据（一次拉齐；treeWithPath 走 600s 缓存，不构成压力） */
$typeCounts = [];
foreach (TYPE_CANDIDATES as $t => $label) {
    $rows = CategoryRefService::treeWithPath($t);
    $typeCounts[$t] = ['label' => $label, 'count' => count($rows)];
}
$available = array_filter($typeCounts, fn($v) => $v['count'] > 0);

/* 当前类型：URL 指定 → 否则第一个有数据的 */
$type = (string) ($_GET['type'] ?? '');
if ($type === '' || !isset($typeCounts[$type])) {
    $type = $available ? (string) array_key_first($available) : 'mat';
}

$rows = CategoryRefService::treeWithPath($type);
$kw = trim((string) ($_GET['kw'] ?? ''));
if ($kw !== '') {
    $rows = array_values(array_filter($rows, function ($r) use ($kw) {
        return mb_stripos((string) $r['code'], $kw) !== false
            || mb_stripos((string) $r['name'], $kw) !== false
            || mb_stripos((string) $r['path'], $kw) !== false;
    }));
}
$isFiltered = $kw !== '';
$totalAll = $typeCounts[$type]['count'] ?? 0;

/* ⚡ 性能：本次实测跨引擎耗时（首次 vs 缓存） */
$t0 = microtime(true);
CategoryRefService::treeWithPath($type);
$elapsedMs = round((microtime(true) - $t0) * 1000, 2);

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🔗 本体引用 · 鲜锋</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<!-- 令牌源：鲜锋惯例 = /assets/css/controls.css（定义 :root 令牌；portal.css 无令牌定义，仅作补充） -->
<link rel="stylesheet" href="/assets/css/controls.css?v=<?= is_file(__DIR__.'/assets/css/controls.css') ? filemtime(__DIR__.'/assets/css/controls.css') : '1' ?>">
<link rel="stylesheet" href="/assets/portal.css?v=<?= is_file(__DIR__.'/assets/portal.css') ? filemtime(__DIR__.'/assets/portal.css') : '1' ?>">
<style>
  /* 令牌化样式（不写裸色值 · 承颜如栅口径：单一令牌源） */
  body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);margin:0;padding:18px;color:var(--text, #1f2937)}
  .wrap{max-width:1180px;margin:0 auto}
  .hdr{display:flex;align-items:baseline;gap:10px;margin-bottom:4px}
  .hdr h2{margin:0;font-size:19px}
  .sub{font-size:12px;color:var(--sub)}
  .card{background:var(--white);border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin:12px 0}
  .bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .chip{padding:5px 12px;border:1px solid var(--line);border-radius:8px;background:var(--white);font-size:12.5px;text-decoration:none;color:var(--text, #374151);display:inline-flex;gap:6px;align-items:center}
  .chip:hover{border-color:var(--brand)}
  .chip.on{background:var(--brand);color:var(--white);border-color:var(--brand)}
  .chip .n{font-size:11px;opacity:.75}
  .inp{padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px;min-width:200px}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{text-align:left;padding:7px 8px;border-bottom:1px solid var(--line)}
  th{background:var(--bg);font-weight:600;color:var(--sub);font-size:12px;position:sticky;top:0}
  code{background:var(--bg);border-radius:4px;padding:1px 6px;font-size:12px}
  .pill{display:inline-block;padding:1px 7px;border-radius:6px;font-size:11px;background:var(--bg);color:var(--sub);border:1px solid var(--line)}
  .ok{color:var(--brand)}
  .err{color:var(--red-2, #b91c1c)}
  .empty{padding:34px 16px;text-align:center;color:var(--sub)}
  .empty b{display:block;margin-bottom:8px;color:var(--text, #374151);font-size:14px}
  .empty .guide{margin-top:10px;font-size:12px;line-height:1.9;text-align:left;display:inline-block;background:var(--bg);border-radius:8px;padding:10px 14px}
  .scroll{max-height:62vh;overflow:auto;border:1px solid var(--line);border-radius:10px}
  .fld{font-size:11px;color:var(--sub)}
</style>
</head>
<body>
<div class="wrap">
  <div class="hdr">
    <h2>🔗 本体引用 <span class="pill">TA01</span></h2>
    <span class="sub">外挂只读库 · 只读消费策元本体 · 本地不留一份</span>
  </div>
  <div class="sub">鲜锋把策元的本体当作<b>自己的库</b>引用（经 <code>ExternalRef</code> 门面）；本体数据住在 <b>策元</b>（唯一事实源），鲜锋不落地</div>

  <!-- ⓪ 外挂库状态（S3 · 一眼看通不通） -->
  <div class="card">
    <b>🔌 外挂只读库状态</b>
    <table style="margin-top:8px">
      <thead><tr><th style="width:160px">外挂面</th><th style="width:90px">状态</th><th>说明</th></tr></thead>
      <tbody>
        <tr>
          <td>🧬 本体分类</td>
          <td><?= $lib['peers']['ontology']['ok'] ? '<span class="ok">✅ 可用</span>' : '<span class="err">❌ 不可用</span>' ?></td>
          <td class="sub">
            <?php if ($lib['peers']['ontology']['ok']): ?>
              来源 <code><?= $h($lib['peers']['ontology']['base']) ?></code> · 接口 <code>/api/cat/ref/*</code>（tree·path·enum·link）+ <code>ExternalRef::options()/label()</code>
            <?php else: ?>
              <?= $h($lib['peers']['ontology']['error']) ?>
            <?php endif; ?>
          </td>
        </tr>
        <tr>
          <td>🕸 知识图谱/血缘</td>
          <td><?= $lib['peers']['graph']['ok'] ? '<span class="ok">✅ 可用</span>' : '<span class="err">❌ 不可用</span>' ?></td>
          <td class="sub">
            <?php if ($lib['peers']['graph']['ok']): ?>
              来源 <code><?= $h($lib['peers']['ontology']['base']) ?></code> · 接口 <code>/api/graph/ref/*</code>（board·trace·node·health）+ <code>ExternalRef::graph()</code>
              · 库内：边 <b><?= (int) ($lib['peers']['graph']['counts']['meta_relation'] ?? 0) ?></b> ｜ 血缘 <b><?= (int) ($lib['peers']['graph']['counts']['data_lineage'] ?? 0) ?></b> ｜ 知识 <b><?= (int) ($lib['peers']['graph']['counts']['kb_entry'] ?? 0) ?></b>
            <?php else: ?>
              <?= $h($lib['peers']['graph']['error']) ?>
            <?php endif; ?>
          </td>
        </tr>
      </tbody>
    </table>
    <div class="sub" style="margin-top:6px">自检时间 <?= $h($lib['checked_at']) ?> · 门面类 <code>core/ExternalRef.php</code>（各业务页经它引用，不直连策元）</div>
  </div>

  <!-- ① 连接状态（可见 + 不可达时给指引） -->
  <div class="card">
    <?php if ($health['ok']): ?>
      <span class="ok">✅ 本体引用已连通</span>
      <span class="sub">· 来源 <code><?= $h($health['base']) ?></code> · 本次取数 <?= $elapsedMs ?> ms<?= $elapsedMs < 5 ? '（缓存命中）' : '（跨引擎首次）' ?></span>
    <?php else: ?>
      <span class="err">❌ 本体引用暂不可用</span>
      <span class="sub">· <?= $h($health['error']) ?></span>
      <div class="sub" style="margin-top:6px">👉 指引：请确认策元（<code><?= $h($health['base'] ?? '') ?></code>）在运行且 `config/engines.php` 的 `peers.ceyuan` 地址正确。本页不会阻塞——策元恢复后刷新即可。</div>
    <?php endif; ?>
  </div>

  <!-- ② 类型切换（动态：只列有数据的） -->
  <div class="card">
    <div class="bar">
      <?php if ($available): ?>
        <?php foreach ($available as $t => $v): ?>
          <a class="chip<?= $t === $type ? ' on' : '' ?>" href="?type=<?= $h($t) ?>">
            <?= $h($v['label']) ?><span class="n"><?= (int) $v['count'] ?></span>
          </a>
        <?php endforeach; ?>
      <?php else: ?>
        <span class="sub">（策元侧暂无可展示的本体类型）</span>
      <?php endif; ?>
    </div>
    <div class="bar" style="margin-top:10px">
      <form method="get" style="display:flex;gap:8px;align-items:center;margin:0">
        <input type="hidden" name="type" value="<?= $h($type) ?>">
        <input class="inp" name="kw" value="<?= $h($kw) ?>" placeholder="🔍 搜编码 / 名称 / 名称链…">
        <button class="chip" type="submit">查询</button>
        <?php if ($isFiltered): ?><a class="chip" href="?type=<?= $h($type) ?>">清除</a><?php endif; ?>
      </form>
      <span class="sub" style="margin-left:auto">
        <?php if ($isFiltered): ?>
          筛选命中 <b><?= count($rows) ?></b> / 共 <?= (int) $totalAll ?> 个
        <?php else: ?>
          共 <b><?= count($rows) ?></b> 个分类节点
        <?php endif; ?>
      </span>
    </div>
  </div>

  <!-- ③ 内容（三态必现：空态给指引 / 错态持久 / 有数据给表） -->
  <div class="card" style="padding:0;overflow:hidden">
    <?php if (!$health['ok']): ?>
      <div class="empty">
        <b>❌ 无法读取本体分类</b>
        <span>原因：策元不可达或未授权</span>
        <div class="guide">
          <b>可以这样处理：</b><br>
          1. 确认策元服务在运行（<code><?= $h($health['base'] ?? '') ?></code>）<br>
          2. 确认 <code>config/engines.php</code> → <code>peers.ceyuan</code> 地址正确<br>
          3. 确认三引擎 <code>secret</code> 一致（签名鉴权）<br>
          4. 修复后刷新本页即可
        </div>
      </div>
    <?php elseif (!$rows): ?>
      <div class="empty">
        <b><?= $isFiltered ? '没有匹配「' . $h($kw) . '」的分类' : '该类型暂无可展示的分类' ?></b>
        <span><?= $isFiltered ? '试试换个关键词，或清除筛选看全部' : '策元侧尚未为「' . $h($typeCounts[$type]['label'] ?? $type) . '」建立本体分类' ?></span>
        <div class="guide">
          <b>本体分类在哪里维护？</b><br>
          · 统一在 <b>策元</b> 维护（宪法级纠正 #1207：本体/血缘/图谱/运行态归策元）<br>
          · 入口：策元「本体中心」（<code>/category-builder.php</code>）<br>
          · 本页只做<b>引用展示</b>，不在此新建/修改分类
        </div>
      </div>
    <?php else: ?>
      <div class="scroll">
        <table>
          <thead><tr><th style="width:150px">编码</th><th style="width:180px">名称</th><th>名称链（面包屑）</th><th style="width:70px">字段</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td><code><?= $h($r['code']) ?></code></td>
              <td><?= $h($r['name']) ?></td>
              <td class="fld"><?= $h($r['path']) ?></td>
              <td><?= count((array) ($r['fields'] ?? [])) ?: '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="sub" style="margin-top:10px">
    数据来源：策元 <code>/api/cat/ref/tree</code>（只读 · 签名鉴权 · 600s 缓存）｜
    本页为「本体引用」消费范例：各业务页可用 <code>CategoryRefService::treeWithPath($type)</code> 取下拉/树，用 <code>::path($code)</code> 取面包屑
  </div>
</div>
</body>
</html>
