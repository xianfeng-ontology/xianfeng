<?php
/**
 * 🏭 APP 通用引擎 v2（布局引擎 L=F(页签集) + 能力指纹自动识别）
 * APP = app_defs 配置 + app_tabs 页签 DNA（单据/报表/智能/文档/看板）
 * 统一场：头（简介+状态）· 主区（页签驱动形态）· 侧翼（评论/流程链）· 底（操作条）
 * 生命体征：use_count/life_sign 轨道自生长 · 能力指纹自动推导类型
 * 访问：/appframe.php?code=YG （code=APP 代号）
 * 开发 APP：配置中心配 app_defs+app_tabs → 引擎自动生成布局
 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/EventBus.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
function je4(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$pdo = Database::pdo();
$code = (string) ($_GET['code'] ?? '');
$st = $pdo->prepare('SELECT * FROM app_defs WHERE code=? AND enabled=1'); $st->execute([$code]);
$app = $st->fetch(PDO::FETCH_ASSOC);
if (!$app) { echo '<h2 style="padding:40px;color:var(--red-2)">APP 不存在或未启用：' . je4($code) . '</h2>'; exit; }
/* url 型 APP（单页直跳型）：直接跳转页面，不走页签容器（2026-09-23 掘其用 补全·与策元对齐） */
if (!empty($app['url'])) { header('Location: ' . $app['url']); exit; }
// 🧬 能力指纹：页签 DNA 集合自动推导类型与布局（L3 系统自配置）
/* 五大页签 DNA：form(单据) report(报表) func(智能) doc(文档) dash(看板) */
$st = $pdo->prepare('SELECT * FROM app_tabs WHERE app_id=? AND enabled=1 ORDER BY sort,id'); $st->execute([$app['id']]);
$tabs = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$tabs) { echo '<h2 style="padding:40px;color:var(--red-2)">APP 未配置页签</h2>'; exit; }
// 🧬 能力指纹计算（页签 DNA → 自动类型 + 布局模式）
$tabFtypes = array_unique(array_map(fn($t) => $t['ftype'] ?? 'form', $tabs));
$hasForm   = in_array('form', $tabFtypes);
$hasReport = in_array('report', $tabFtypes);
$hasFunc   = in_array('func', $tabFtypes);
$hasDoc    = in_array('doc', $tabFtypes);
$hasDash   = in_array('dash', $tabFtypes);
$autoType  = 'data'; $layoutMode = 'data';
if ($hasReport && !$hasForm) { $autoType = 'report'; $layoutMode = 'report'; }
elseif ($hasFunc && !$hasForm && !$hasReport) { $autoType = 'smart'; $layoutMode = 'smart'; }
elseif ($hasDoc && !$hasForm) { $autoType = 'doc'; $layoutMode = 'doc'; }
elseif ($hasDash && !$hasForm) { $autoType = 'dash'; $layoutMode = 'dash'; }
elseif (count($tabFtypes) >= 3) { $autoType = 'composite'; $layoutMode = 'composite'; }
elseif ($hasReport && $hasForm) { $autoType = 'composite'; $layoutMode = 'composite'; }
$dnaLabels = ['form'=>'📦单据','report'=>'📊报表','func'=>'🤖智能','doc'=>'📄文档','dash'=>'📈看板'];
$dnaBadges = array_map(fn($ft) => $dnaLabels[$ft] ?? $ft, $tabFtypes);
$appTypesMap = [
    'config'=>['name'=>'配置类','icon'=>'⚙️'],'dev'=>['name'=>'开发类','icon'=>'🧰'],'report'=>['name'=>'报表类','icon'=>'📊'],
    'ontology'=>['name'=>'本体类','icon'=>'🧬'],'business'=>['name'=>'业务类','icon'=>'📦'],'masterdata'=>['name'=>'主数据','icon'=>'📚'],
    'integration'=>['name'=>'集成','icon'=>'🔌'],'org'=>['name'=>'组织','icon'=>'🏛️'],'person'=>['name'=>'人员','icon'=>'👥'],
    'flow'=>['name'=>'流程','icon'=>'🔀'],'query'=>['name'=>'查询','icon'=>'🔍'],'task'=>['name'=>'任务','icon'=>'⏱️'],'log'=>['name'=>'日志','icon'=>'📜'],
    'smart'=>['name'=>'智能','icon'=>'🤖'],'doc'=>['name'=>'文档','icon'=>'📄'],'dash'=>['name'=>'看板','icon'=>'📈'],'composite'=>['name'=>'复合','icon'=>'🧩'],'data'=>['name'=>'数据','icon'=>'📋'],
];
// 🫀 生命体征（轨道自生长：use_count 上浮 + life_sign 更新）
$pdo->prepare('UPDATE app_defs SET use_count=use_count+1,last_used_at=?,last_active_at=?,life_sign=CASE WHEN use_count>=100 THEN \'hot\' WHEN use_count>=30 THEN \'active\' WHEN use_count>=5 THEN \'normal\' ELSE \'new\' END WHERE id=?')
    ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $app['id']]);
$lifeSign = $app['life_sign'] ?? 'new';
$lifeLabels = ['new'=>'新建','normal'=>'常用','active'=>'活跃','hot'=>'高频','settled'=>'沉淀'];
// 🔐 授权校验：admin 放行 · APP 授权/业务域授权/用户授权/角色授权（可写授权）
$isAdmin = (($user['role'] ?? '') === 'admin');
$canWrite = $isAdmin;
$hasGrant = $isAdmin;
$tabGrants = []; /* 页签级授权：tab_no => mode（空=APP 级授权全开） */
if (!$isAdmin) {
    $uname = (string) ($user['username'] ?? '');
    $roles = (array) ($user['roles'] ?? []);
    $g = $pdo->prepare("SELECT tab_no, mode FROM app_grants WHERE enabled=1 AND ((scope='app' AND app_code=?) OR (scope='domain' AND app_code=?)) AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . implode("','", array_map(fn($r) => (string) $r, $roles)) . "')))");
    $g->execute([$code, (string) ($app['domain'] ?? ''), $uname]);
    foreach ($g->fetchAll(PDO::FETCH_ASSOC) as $gm) {
        $tn = (string) ($gm['tab_no'] ?? '');
        if ($tn === '') { $hasGrant = true; $canWrite = ($gm['mode'] === 'write'); if (!isset($tabGrants['*'])) { $tabGrants['*'] = $gm['mode']; } }
        else { $tabGrants[$tn] = $gm['mode']; if ($gm['mode'] === 'write') { $canWrite = true; } }
    }
    if (count($tabGrants) > 0) { $hasGrant = true; }
}
/* 页签可见性：APP 级授权（*）或该页签级授权 */
$tabVisible = function (string $tabNo) use ($tabGrants, $isAdmin): bool {
    if ($isAdmin) return true;
    return isset($tabGrants['*']) || isset($tabGrants[$tabNo]);
};
/* 🔒 敏感字段可见等级：admin 3 · write 3 · sec 2 · read 1 · 无 0 */
$canSeeSec = false;
if ($isAdmin) { $canSeeSec = true; }
else {
    $g2 = $pdo->prepare("SELECT MAX(CASE mode WHEN 'write' THEN 3 WHEN 'sec' THEN 2 ELSE 1 END) FROM app_grants WHERE enabled=1 AND ((scope='app' AND app_code=?) OR (scope='domain' AND app_code=?)) AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . implode("','", array_map(fn($r) => (string) $r, (array) ($user['roles'] ?? []))) . "')))");
    $g2->execute([$code, (string) ($app['domain'] ?? ''), (string) ($user['username'] ?? '')]);
    $canSeeSec = ((int) $g2->fetchColumn()) >= 2;
}
if (!$hasGrant) {
    echo '<div style="max-width:420px;margin:80px auto;text-align:center;padding:32px;border:1px solid #EFEEE9;border-radius:14px;background:var(--white)"><div style="font-size:38px">🔒</div><h2 style="margin:12px 0 6px">无访问权限</h2><div style="color:var(--sub);font-size:13px;margin-bottom:16px">APP ' . je4($code) . ' 未对你开放（APP 授权 / 业务域授权 / 用户授权均未匹配）。请联系管理员授权。</div><a class="btn btn-g" href="/" style="padding:8px 18px;border-radius:8px;background:#eef0ec;color:#444;text-decoration:none">← 返回工作台</a></div>';
    exit;
}
$entity = (string) ($app['entity'] ?? '');
$hasEntity = ($entity !== '');
// 实体字段（field_meta）
$fields = [];
if ($entity !== '') { $st = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort,id'); $st->execute([$entity]); $fields = $st->fetchAll(PDO::FETCH_ASSOC); }
// 列表列（app_defs.list_cols 或实体全部）
$listCols = json_decode((string) $app['list_cols'], true) ?: [];
if (!$listCols) { $listCols = array_map(fn($f) => $f['field'], $fields); $listCols = array_slice($listCols, 0, 4); }
// 敏感字段映射（field_meta.mask=1 → 无敏感授权显示 ***）
$maskFields = [];
foreach ($fields as $f) { if (!empty($f['mask'])) { $maskFields[$f['field']] = 1; } }
// 列表/详情取值（敏感字段掩码）
$mv = fn($c, $v) => (isset($maskFields[$c]) && !$canSeeSec) ? '***' : $v;
// 状态字段（字段名含 status 的，或 ftype=select 且名含状态）
$statusField = '';
foreach ($fields as $f) { if (stripos($f['field'], 'status') !== false || stripos($f['field'], 'state') !== false) { $statusField = $f['field']; break; } }
// 记录 + 状态统计
$records = [];
$statusCount = [];
if ($entity !== '') {
    try {
        $rs = $pdo->prepare('SELECT id, data_json FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 500'); $rs->execute([$entity]);
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $d['_id'] = (int) $r['id'];
            $records[] = $d;
            if ($statusField !== '' && isset($d[$statusField])) { $v = (string) $d[$statusField]; $statusCount[$v] = ($statusCount[$v] ?? 0) + 1; }
        }
    } catch (Throwable $e) { /* 表不存在等 */ }
}
$curRecId = (int) ($_GET['rid'] ?? 0);
$curRec = null;
foreach ($records as $r) { if (($r['_id'] ?? 0) === $curRecId) { $curRec = $r; break; } }
if (!$curRec && $records) { $curRec = $records[0]; $curRecId = (int) ($curRec['_id'] ?? 0); }
// 赞评 + 流程链
$comments = []; $statusLogs = [];
if ($curRecId > 0) {
    $st = $pdo->prepare('SELECT * FROM app_comments WHERE app_code=? AND entity=? AND record_id=? ORDER BY id'); $st->execute([$code, $entity, $curRecId]);
    $comments = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT * FROM app_status_logs WHERE app_code=? AND entity=? AND record_id=? ORDER BY id'); $st->execute([$code, $entity, $curRecId]);
    $statusLogs = $st->fetchAll(PDO::FETCH_ASSOC);
}
// 🫀 数据河流：发布 APP 访问事件（轨道自生长原料）
try { EventBus::publish('app.access', $code, (int) ($app['id'] ?? 0), ['app_code'=>$code,'user'=>$user['username'],'layout_mode'=>$layoutMode,'auto_type'=>$autoType], (string) ($user['username'] ?? '')); } catch (Throwable $e) {}
// 📊 关系引擎：记录查询日志（实体关联挖掘原料）
if ($entity !== '') {
    try { require_once __DIR__ . '/core/RelationEngine.php'; RelationEngine::logQuery((string) ($user['username'] ?? ''), 'view', $entity, ['app_code'=>$code], count($records), 0, $code, '', (string) ($app['domain'] ?? '')); } catch (Throwable $e) {}
}
$avgRating = 0; $ratingSum = 0; $ratingN = 0;
foreach ($comments as $c) { if ($c['rating'] > 0) { $ratingSum += (int) $c['rating']; $ratingN++; } }
if ($ratingN) { $avgRating = round($ratingSum / $ratingN, 1); }
// 字典映射（下拉字段）
$dictMap = [];
foreach ($fields as $f) { if (!empty($f['dict_key'])) { $st = $pdo->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? ORDER BY sort'); $st->execute([$f['dict_key']]); $dictMap[$f['field']] = $st->fetchAll(PDO::FETCH_ASSOC); } }
// 字段字典 label 映射（显示中文）
$labelMap = [];
foreach ($dictMap as $fk => $opts) {
  foreach ($opts as $o) { $labelMap[$fk][$o['code']] = $o['label']; }
}
$lb = function ($field, $v) use ($labelMap) { return isset($labelMap[$field][$v]) ? $labelMap[$field][$v] : (string) $v; };
$ftypes = ['text' => '文本', 'number' => '数字', 'date' => '日期', 'textarea' => '多行文本', 'select' => '下拉', 'bool' => '开关', 'person' => '人员', 'dept' => '部门'];
?>
<!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= je4($app['icon'] . ' ' . $app['name']) ?> · 鲜锋</title>
<link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}
.top h1{font-size:19px}
/* 左上：APP 简介 */
.intro{background:linear-gradient(135deg,var(--brand) 0%,var(--brand2) 100%);color:var(--white);border-radius:14px;padding:14px 18px;margin-bottom:12px;display:flex;align-items:center;gap:14px}
.intro .ic{font-size:30px}
.intro .tt{font-size:15px;font-weight:600}
.intro .dd{font-size:12px;opacity:.9;margin-top:2px;line-height:1.5}
.intro .tg{display:flex;gap:6px;margin-left:auto;flex-wrap:wrap}
.intro .tg span{background:rgba(255,255,255,.18);border-radius:10px;padding:2px 10px;font-size:11px}
/* 右上：状态角标条 */
.stats{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.stat{padding:8px 16px;border-radius:12px;border:1px solid var(--line);background:var(--white);cursor:pointer;display:flex;align-items:center;gap:8px;font-size:12px;transition:all .15s}
.stat:hover{border-color:var(--brand)}
.stat.on{border-color:var(--brand);background:#E1F5EE}
.stat .n{font-size:18px;font-weight:700;color:var(--brand)}
.stat .l{color:var(--sub)}
/* 底部：赞评 + 流程链 */
.btm{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:12px}
@media(max-width:1000px){.btm{grid-template-columns:1fr}}
.rate-stars{cursor:pointer;font-size:22px;letter-spacing:2px;color:#d8d6ce}
.rate-stars .on{color:#F5A623}
.cmt{padding:8px 0;border-bottom:1px dashed var(--line);font-size:12px}
.cmt .cu{color:var(--brand);font-weight:500}
.cmt .stars{color:#F5A623;font-size:11px}
.tl{padding:4px 0;font-size:12px;display:flex;gap:8px;align-items:center;border-bottom:1px dashed var(--line)}
.tl .dot{width:8px;height:8px;border-radius:50%;background:var(--brand);flex-shrink:0;margin-top:1px}
.tl .st{font-weight:600;color:var(--brand)}
.tl .ts{color:var(--warm-gray);font-size:10.5px;margin-left:auto}
/* 表单 */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.form-grid .fi{display:flex;flex-direction:column;gap:4px}
.form-grid .fi label{font-size:11.5px;color:var(--sub)}
.form-grid input,.form-grid select,.form-grid textarea{padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px;outline:none;background:var(--white)}
.form-grid .full{grid-column:1/-1}
.btn{padding:7px 16px;border-radius:8px;border:none;cursor:pointer;font-size:12.5px}
.btn-p{background:var(--brand);color:var(--white)}.btn-g{background:#eef0ec;color:#444}
.btn-p:hover{background:#0b5242}
.detail-card{background:var(--white);border:1px solid var(--line);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.detail-card h3{font-size:14px;margin-bottom:10px;display:flex;align-items:center;gap:8px}
.rec-no{font-size:11px;color:var(--warm-gray);background:var(--cream);border-radius:8px;padding:2px 8px}
</style></head><body>
<div class="top">
  <h1><?= je4($app['icon'] . ' ' . $app['name']) ?>
    <span style="font-size:11px;color:var(--sub)"><?= je4(($appTypesMap[$autoType]['icon'] ?? '📋') . ' ' . ($appTypesMap[$autoType]['name'] ?? '数据')) ?> · <?= je4($code) ?> · 配置驱动</span>
    <?php if (!empty($app['engine'])): ?><span style="font-size:10.5px;background:#534AB7;color:var(--white);padding:1px 8px;border-radius:6px;margin-left:6px">🔗 <?= je4($app['engine']) ?></span><?php endif; ?>
    <span style="font-size:10.5px;background:#E1F5EE;color:#085041;padding:1px 8px;border-radius:6px;margin-left:6px">🧬 <?= je4(implode(' ', $dnaBadges)) ?></span>
    <span style="font-size:10.5px;background:#D3D1C7;color:#444441;padding:1px 8px;border-radius:6px;margin-left:4px" title="生命体征"><?= je4($lifeLabels[$lifeSign] ?? $lifeSign) ?></span>
  </h1>
  <span style="flex:1"></span>
  <?php if ($isAdmin): ?><a class="btn btn-g" href="/app-wizard.php" style="margin-right:8px;padding:7px 14px;background:#eef0ec;color:#444;border-radius:8px;text-decoration:none">🧭 新建 APP</a><button class="btn btn-p" onclick="openGrantModal()" style="margin-right:8px;padding:7px 14px;background:var(--brand);color:var(--white);border:none;border-radius:8px;cursor:pointer">🔐 授权</button><a class="btn btn-g" href="/app-grants.php" style="margin-right:8px;padding:7px 14px;background:#eef0ec;color:#444;border-radius:8px;text-decoration:none">📋 授权中心</a><?php endif; ?>
</div>

<!-- 🧱 统一场 · 布局引擎 L=F(页签集) · layoutMode = <?= $layoutMode ?> -->
<div class="appf">
  <!-- 左：检索 + 新增 + 列表（数据型） / 描述（报表/智能/文档/看板型） -->
  <div class="appf-side">
    <?php if ($layoutMode === 'data' || $layoutMode === 'composite'): if ($hasEntity): ?><div class="as-head">📋 <?= je4($app['name']) ?>清单 <span style="flex:1"></span><span style="font-size:11px;color:var(--warm-gray)"><?= count($records) ?></span></div>
    <div class="as-bar">
      <input class="as-s" id="app-kw" placeholder="🔍 检索…" oninput="appFilter()">
      <button class="as-a" onclick="newRec()"<?= $canWrite ? '' : ' disabled title="无写授权"' ?>>＋ 新增</button>
    </div>
    <div class="as-list" id="app-list">
      <?php foreach ($records as $r): $rid = (int) ($r['_id'] ?? 0); ?>
      <div class="as-item<?= $rid === $curRecId ? ' on' : '' ?>" data-kw="<?= je4(strtolower(implode(' ', array_map(fn($c) => (string) $mv($c, $r[$c] ?? ''), $listCols)))) ?>" onclick="pickRec(<?= $rid ?>)">
        <div class="ai-t"><?= je4((string) $mv($listCols[0] ?? 'name', $r[$listCols[0] ?? 'name'] ?? ('#' . $rid))) ?></div>
        <div class="ai-s"><?= je4(implode(' · ', array_slice(array_map(fn($c) => (string) $lb($c, $mv($c, $r[$c] ?? '')), array_slice($listCols, 1)), 0, 3))) ?></div>
      </div>
      <?php endforeach; if (!$records) echo '<div class="empty">暂无数据 — 点「＋ 新增」</div>'; ?>
    </div>
    <?php else: ?><div class="as-head">📊 报表型 APP</div>
    <div style="padding:14px;font-size:12px;color:var(--sub);line-height:1.8">🔗 本 APP 由报表发布生成（无主数据实体）<br>功能在右侧页签：每页签 = 一个报表</div>
    <?php endif; elseif ($layoutMode === 'report'): ?><div class="as-head">📊 <?= je4($app['name']) ?></div>
    <div style="padding:14px;font-size:12px;color:var(--sub);line-height:1.8"><?= je4($app['intro']) ?><br>🔗 <?= count($tabs) ?> 个报表页签</div>
    <?php elseif ($layoutMode === 'smart'): ?><div class="as-head">🤖 <?= je4($app['name']) ?></div>
    <div style="padding:14px;font-size:12px;color:var(--sub);line-height:1.8"><?= je4($app['intro']) ?><br>🤖 <?= count($tabs) ?> 个智能体页签</div>
    <?php else: ?><div class="as-head"><?= je4($app['icon']) ?> <?= je4($app['name']) ?></div>
    <div style="padding:14px;font-size:12px;color:var(--sub);line-height:1.8"><?= je4($app['intro']) ?><br>需升级配置以启用更多视图</div>
    <?php endif; ?>
  </div>
  <!-- 右：状态看板 + 页签 + 详情表单 + 赞评/流程链 -->
  <div class="appf-main">
    <!-- 右上：状态角标条（数据型 APP） -->
    <?php if ($hasEntity): ?>
    <div class="stats">
      <div class="stat on" data-s="" onclick="pickStat('')"><div class="n"><?= count($records) ?></div><div class="l">全部</div></div>
      <?php foreach ($statusCount as $s => $n): ?>
      <div class="stat" data-s="<?= je4($s) ?>" onclick="pickStat('<?= je4($s) ?>')"><div class="n"><?= (int) $n ?></div><div class="l"><?= je4($lb($statusField, $s)) ?></div></div>
      <?php endforeach; ?>
      <?php if ($statusField === ''): ?><div class="stat" style="border-style:dashed"><div class="l" style="font-size:11px">💡 配置 status 字段显示状态角标</div></div><?php endif; ?>
    </div>
    <?php endif; ?>
    <!-- 右中：页签选项卡（代号=指令码，未配则 APP码+页签号） -->
    <div class="appf-tabs">
      <?php foreach ($tabs as $i => $t): ?>
      <a class="appf-tab<?= $i === 0 ? ' on' : '' ?>" data-i="<?= $i ?>" onclick="appTab(<?= $i ?>)"><?= $t['icon'] ?> <?= je4($t['name']) ?><span class="at-code"><?= je4((string) ($t['shortcut'] ?: $code . $t['tab_no'])) ?></span></a>
      <?php endforeach; ?>
    </div>
    <!-- 右下：详情表单（可查可改）+ 赞评 + 流程链（数据型 APP） -->
    <?php if ($hasEntity): ?>
    <div class="appf-sec on" data-i="0" id="sec-detail">
      <?php if ($curRec): ?>
      <div class="detail-card">
        <h3>📝 <?= je4($app['name']) ?>详情 <span class="rec-no">#<?= $curRecId ?></span><span style="flex:1"></span>
          <button class="btn btn-p" onclick="saveRec()"<?= $canWrite ? '' : ' disabled title="无写授权"' ?>>💾 保存</button></h3>
        <form id="rec-form" onsubmit="return false">
        <div class="form-grid">
          <?php foreach ($fields as $f): $fv = (string) ($curRec[$f['field']] ?? ''); $full = $f['ftype'] === 'textarea' ? ' full' : ''; $secMask = isset($maskFields[$f['field']]) && !$canSeeSec; $fvD = $secMask ? '***' : $fv; ?>
          <div class="fi<?= $full ?>">
            <label><?= je4($f['label']) ?><?= $f['required'] ? ' *' : '' ?><?php if ($secMask): ?><span style="color:var(--red-2);font-size:10.5px"> 敏感</span><?php endif; ?></label>
            <?php if ($secMask): ?>
              <input data-f="<?= je4($f['field']) ?>" value="***" disabled title="敏感字段 · 需敏感可见授权" style="color:var(--warm-gray);background:#F8F7F4">
            <?php elseif ($f['ftype'] === 'textarea'): ?>
              <textarea rows="3" data-f="<?= je4($f['field']) ?>"><?= je4($fv) ?></textarea>
            <?php elseif ($f['ftype'] === 'select' && isset($dictMap[$f['field']])): ?>
              <select data-f="<?= je4($f['field']) ?>"><option value="">—</option>
                <?php foreach ($dictMap[$f['field']] as $o): ?><option value="<?= je4($o['code']) ?>"<?= $fv === $o['code'] ? ' selected' : '' ?>><?= je4($o['label']) ?></option><?php endforeach; ?>
              </select>
            <?php elseif ($f['ftype'] === 'select'): ?>
              <input data-f="<?= je4($f['field']) ?>" value="<?= je4($fv) ?>" placeholder="字典键：<?= je4($f['dict_key'] ?? '') ?>">
            <?php elseif ($f['ftype'] === 'bool'): ?>
              <select data-f="<?= je4($f['field']) ?>"><option value="1"<?= $fv === '1' ? ' selected' : '' ?>>是</option><option value="0"<?= $fv === '0' || $fv === '' ? ' selected' : '' ?>>否</option></select>
            <?php elseif ($f['ftype'] === 'date'): ?>
              <input type="date" data-f="<?= je4($f['field']) ?>" value="<?= je4($fv) ?>">
            <?php elseif ($f['ftype'] === 'number'): ?>
              <input type="number" data-f="<?= je4($f['field']) ?>" value="<?= je4($fv) ?>">
            <?php else: ?>
              <input data-f="<?= je4($f['field']) ?>" value="<?= je4($fv) ?>">
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <?php if (!$fields): ?><div class="fi full"><div class="empty" style="padding:10px">实体无字段 — 在字段中心配置</div></div><?php endif; ?>
        </div>
        </form>
      </div>
      <!-- 底部：赞评 + 流程链 -->
      <div class="btm">
        <div class="detail-card">
          <h3>⭐ 赞评 <span style="font-size:11px;color:var(--sub)"><?= $ratingN ? '平均 ' . $avgRating . ' 星 · ' . $ratingN . ' 人评价' : '尚无评价' ?></span></h3>
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
            <div class="rate-stars" id="rate-stars" data-v="0"><span>★</span><span>★</span><span>★</span><span>★</span><span>★</span></div>
            <button class="btn btn-p" style="padding:4px 12px;font-size:11.5px" onclick="submitRating()">提交评价</button>
          </div>
          <div style="display:flex;gap:8px;margin-bottom:6px">
            <input id="cmt-txt" placeholder="写评论…" style="flex:1;padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px;outline:none">
            <button class="btn btn-g" style="padding:4px 12px;font-size:11.5px" onclick="submitComment()">评论</button>
          </div>
          <div id="cmt-list">
            <?php foreach ($comments as $c): ?>
            <div class="cmt"><span class="cu"><?= je4($c['user']) ?></span> <?php if ($c['rating'] > 0): ?><span class="stars"><?= str_repeat('★', (int) $c['rating']) ?></span><?php endif; ?> <?= je4($c['comment']) ?><span style="float:right;color:var(--warm-gray);font-size:10.5px"><?= je4($c['created_at']) ?></span></div>
            <?php endforeach; if (!$comments) echo '<div style="font-size:11px;color:var(--warm-gray)">暂无评论</div>'; ?>
          </div>
        </div>
        <div class="detail-card">
          <h3>🔗 流程状态链 <span style="font-size:11px;color:var(--sub)">状态变更全程留痕</span>
            <?php if ($statusField !== ''): ?><span style="flex:1"></span>
            <select id="flow-to" style="padding:5px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px">
              <?php $curStatus = (string) ($curRec[$statusField] ?? ''); foreach (array_keys($statusCount) as $s): ?><option value="<?= je4($s) ?>"<?= $s === $curStatus ? ' selected' : '' ?>><?= je4($lb($statusField, $s)) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-p" style="padding:4px 12px;font-size:11.5px" onclick="changeStatus()"<?= $canWrite ? '' : ' disabled title="无写授权"' ?>>⚡ 流转</button>
            <?php endif; ?>
          </h3>
          <div id="flow-list">
            <?php if (!$statusLogs): ?><div style="font-size:11px;color:var(--warm-gray)">尚无状态变更记录</div><?php endif; ?>
            <?php foreach ($statusLogs as $i => $lg): ?>
            <div class="tl"><span class="dot"></span>
              <?php if ($lg['from_status'] !== ''): ?><span class="st"><?= je4($lb($statusField, $lg['from_status'])) ?></span> → <?php endif; ?>
              <span class="st"><?= je4($lb($statusField, $lg['to_status'])) ?></span>
              <span style="color:var(--sub)">by <?= je4($lg['operator']) ?></span>
              <?php if ($lg['remark']): ?><span style="color:var(--sub)">「<?= je4($lg['remark']) ?>」</span><?php endif; ?>
              <span class="ts"><?= je4($lg['created_at']) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <?php else: ?>
      <div class="detail-card"><div class="empty">← 选择左侧记录查看详情（或点「＋ 新增」创建）</div></div>
      <?php endif; ?>
    </div>
    <?php endif; /* hasEntity */ ?>
    <?php foreach ($tabs as $i => $t): if ($i === 0 && $hasEntity) continue; ?>
    <div class="appf-sec" data-i="<?= $i ?>">
      <div class="detail-card">
        <h3><?= $t['icon'] ?> <?= je4($t['name']) ?> <span class="rec-no"><?= je4((string) ($t['shortcut'] ?: $code . $t['tab_no'])) ?></span></h3>
        <?php if (!$tabVisible((string) $t['tab_no'])): ?>
        <div class="empty">🔒 该页签未对你授权 — 请联系管理员在「授权中心」按页签授权</div>
        <?php elseif (($t['ftype'] ?? '') === 'report' && (int) $t['report_id'] > 0): ?>
        <iframe src="/api/reports/view?id=<?= (int) $t['report_id'] ?>" style="width:100%;height:62vh;border:1px solid #EFEEE9;border-radius:10px;background:var(--white)"></iframe>
        <?php elseif (($t['ftype'] ?? '') === 'func' && !empty($t['agent_code'])): ?>
        <?php
          $agSt = $pdo->prepare('SELECT * FROM agent_defs WHERE code=? AND enabled=1'); $agSt->execute([$t['agent_code']]);
          $agRow = $agSt->fetch(PDO::FETCH_ASSOC);
        ?>
        <?php if ($agRow): ?>
        <div class="func-ai" data-agent="<?= je4($t['agent_code']) ?>" data-i="<?= $i ?>">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;flex-wrap:wrap">
            <b style="font-size:14px"><?= je4($agRow['icon'] ?? '🤖') ?> <?= je4($agRow['name']) ?></b>
            <span style="font-size:11px;color:var(--sub);background:var(--cream);padding:2px 8px;border-radius:8px"><?= je4($agRow['role'] ?? '') ?></span>
            <span style="flex:1"></span>
            <span style="font-size:11px;color:var(--sub)">模型 <?= je4($agRow['model'] ?? 'auto') ?> · 经验 <?= (int) ($agRow['exp_count'] ?? 0) ?> 条</span>
          </div>
          <div class="func-conv" id="func-<?= $i ?>-conv" style="height:38vh;overflow:auto;border:1px solid var(--line);border-radius:10px;background:#FBFAF7;padding:12px;margin-bottom:10px">
            <div class="empty" style="font-size:11.5px">💡 给智能体下达任务开始推理（如「基于现有配方生成一个香辣牛肉酱新配方」）</div>
          </div>
          <div style="display:flex;gap:8px">
            <textarea id="func-<?= $i ?>-in" rows="2" placeholder="任务输入…" style="flex:1;padding:8px 12px;border:1px solid var(--line);border-radius:10px;font-size:12.5px;outline:none;resize:vertical"></textarea>
            <button class="btn btn-p" onclick="runFuncAgent(<?= $i ?>)" style="padding:8px 18px;background:var(--brand);color:var(--white);border:none;border-radius:10px;cursor:pointer;white-space:nowrap">🚀 执行</button>
          </div>
        </div>
        <?php else: ?>
        <div class="empty">智能体不存在或未启用：<?= je4($t['agent_code']) ?></div>
        <?php endif; ?>
        <?php elseif (($t['ftype'] ?? '') === 'doc'): ?>
        <!-- 📄 文档页签：富文本 A4 查看/编辑（复用 PLM 文档编辑器模式） -->
        <div class="doc-viewer" data-tab="<?= $i ?>" style="min-height:50vh">
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
            <b style="font-size:13px">📄 文档中心</b>
            <span style="flex:1"></span>
            <button class="btn btn-p" onclick="this.closest('.doc-viewer').querySelector('.doc-editor').contentDocument.designMode='on'" style="padding:4px 12px;font-size:11.5px">✏️ 编辑</button>
            <button class="btn btn-g" onclick="window.print()" style="padding:4px 12px;font-size:11.5px">🖨 打印</button>
          </div>
          <iframe class="doc-editor" style="width:100%;height:50vh;border:1px solid var(--line);border-radius:10px;background:var(--white)" src="about:blank" onload="this.contentDocument.body.innerHTML='<div style=\'padding:40px;font-family:SimSun;line-height:2;max-width:210mm;margin:0 auto\'><h2 style=\'text-align:center\'><?= je4($t['name']) ?></h2><p style=\'text-indent:2em\'>文档页签 · 富文本 A4 打印就绪</p><p style=\'text-indent:2em\'>配置实体字段：{{字段名}} 占位符自动套打替换</p><p style=\'text-align:right;margin-top:40px\'>— 鲜锋·智味</p></div>'; this.contentDocument.designMode='off'; "></iframe>
        </div>
        <?php elseif (($t['ftype'] ?? '') === 'dash'): ?>
        <!-- 📈 看板页签：实时监控可视化（复用 ReportCap 报表引擎） -->
        <div class="dash-viewer" data-tab="<?= $i ?>">
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
            <b style="font-size:13px">📈 数据看板</b>
            <span style="flex:1"></span>
            <span style="font-size:11px;color:var(--sub)"><?= (int) $t['report_id'] > 0 ? '关联报表 #' . $t['report_id'] : '未配置报表' ?></span>
          </div>
          <?php if ((int) $t['report_id'] > 0): ?>
          <iframe src="/api/reports/view?id=<?= (int) $t['report_id'] ?>" style="width:100%;height:52vh;border:1px solid var(--line);border-radius:10px;background:var(--white)"></iframe>
          <?php else: ?>
          <div style="padding:40px;text-align:center;border:1px dashed var(--line);border-radius:10px;background:#FBFAF7">
            <div style="font-size:24px;margin-bottom:8px">📈</div>
            <div style="font-size:13px;color:var(--sub);margin-bottom:4px">看板未配置数据源</div>
            <div style="font-size:11px;color:var(--warm-gray)">在③能力元中为看板页签关联一个报表（report_id）</div>
          </div>
          <?php endif; ?>
        </div>
        <?php elseif (($t['ftype'] ?? '') === 'url'):
          /* 🔗 url 型页签（2026-09-23 掘其用 补全平台能力）：内嵌外部/特殊开发页为 iframe
             ── 由来：候选清单里早有 `ftype='url'`（见 /api/appframe/candidates 的"外部链接/特殊开发页"），
                但渲染层从未实现 ⇒ 落到兜底、只显示提示文字。
             ── 用法：app_tabs.ftype='url' + app_tabs.url='<页面地址>'（如 /dbadmin）。
             ── 安全：仅允许站内相对路径（以 / 开头）或 http(s) 绝对地址；其他一律拒绝并提示。 */
          $tabUrl = trim((string) ($t['url'] ?? ''));
          $urlOk = ($tabUrl !== '') && (strpos($tabUrl, '/') === 0 || preg_match('#^https?://#i', $tabUrl));
        ?>
        <?php if ($urlOk): ?>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
          <b style="font-size:14px"><?= je4((string) ($t['icon'] ?: '🔗')) ?> <?= je4((string) $t['name']) ?></b>
          <span style="font-size:11px;color:var(--sub);background:var(--cream);padding:2px 8px;border-radius:8px"><?= je4($tabUrl) ?></span>
          <span style="flex:1"></span>
          <a href="<?= je4($tabUrl) ?>" target="_blank" rel="noopener" style="font-size:12px;color:var(--brand);text-decoration:none">↗ 在新窗口打开</a>
        </div>
        <iframe src="<?= je4($tabUrl) ?>" style="width:100%;height:76vh;border:1px solid var(--line);border-radius:10px;background:var(--white)"></iframe>
        <?php else: ?>
        <div class="empty">页签功能：url（未配置地址）<br>
        <span style="font-size:11px">请在配置中心为该页签填写 url（站内相对路径如 /dbadmin，或 http(s) 绝对地址）</span></div>
        <?php endif; ?>
        <?php else: ?><div class="empty">页签功能：<?= je4($t['ftype']) ?>（数据源：<?= je4($t['entity'] ?: ($t['report_id'] ? '报表#' . $t['report_id'] : '主实体')) ?>）<br>
        <span style="font-size:11px">在配置中心为页签配置数据源与视图后生效</span></div>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<script>
var APP = { code: <?= json_encode($code) ?>, entity: <?= json_encode($entity) ?>, rid: <?= $curRecId ?>, statusField: <?= json_encode($statusField) ?>, canWrite: <?= $canWrite ? 'true' : 'false' ?>, isAdmin: <?= $isAdmin ? 'true' : 'false' ?> };
/* 指令码直达页签：?tab=DA01 激活对应页签（Shortcut Protocol） */
var ACT_TAB = <?= json_encode((string) ($_GET['tab'] ?? '')) ?>;
var TABS_SC = <?= json_encode(array_map(fn($t) => (string) ($t['shortcut'] ?? ''), $tabs), JSON_UNESCAPED_UNICODE) ?>;
if (ACT_TAB) {
  var _ti = TABS_SC.indexOf(ACT_TAB);
  if (_ti >= 0) { appTab(_ti); }
}
/* 🤖 功能推理页签：调智能体执行 */
function mdEsc(s){return String(s==null?'':s).replace(/[&<>]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;'}[c];});}
function runFuncAgent(i){
  var box=document.querySelector('.func-ai[data-i="'+i+'"]');
  var agent=box?box.dataset.agent:'';
  var inp=document.getElementById('func-'+i+'-in');
  var conv=document.getElementById('func-'+i+'-conv');
  var btn=document.getElementById('func-'+i+'-btn');
  var msg=(inp?inp.value:'').trim();
  if(!agent||!msg){toast('请选择智能体并输入任务');return;}
  if(btn)btn.disabled=true;
  var userBubble='<div style="display:flex;justify-content:flex-end;margin-bottom:8px"><div style="background:var(--brand2);color:var(--white);padding:8px 12px;border-radius:12px 12px 2px 12px;font-size:12.5px;max-width:82%;white-space:pre-wrap">'+mdEsc(msg)+'</div></div>';
  conv.insertAdjacentHTML('beforeend',userBubble);
  conv.scrollTop=conv.scrollHeight;
  var wait='<div style="margin-bottom:8px"><div style="background:var(--white);border:1px solid var(--line);padding:10px 12px;border-radius:12px 12px 12px 2px;font-size:12.5px;color:var(--sub)">🤖 推理中…（智能体 <?= je4($code) ?> · 模型路由）</div></div>';
  conv.insertAdjacentHTML('beforeend',wait);
  conv.scrollTop=conv.scrollHeight;
  fetch('/api/agent/run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({agent:agent,message:msg})})
    .then(r=>r.json()).then(j=>{
      conv.querySelector('div:last-child').remove();
      var html;
      if(j.ok){
        html='<div style="margin-bottom:8px"><div style="background:var(--white);border:1px solid var(--line);padding:10px 12px;border-radius:12px 12px 12px 2px;font-size:12.5px;white-space:pre-wrap;line-height:1.7">'+mdEsc(j.answer)+'<div style="margin-top:6px;color:var(--warm-gray);font-size:10.5px">'+(j.name||'')+' · '+(j.model||'')+(j.learned?' · 经验已沉淀':'')+'</div></div></div>';
      }else{
        html='<div style="margin-bottom:8px;color:var(--red-2);font-size:12px">❌ '+(j.error||'执行失败')+'</div>';
      }
      conv.insertAdjacentHTML('beforeend',html);
      conv.scrollTop=conv.scrollHeight;
      if(btn)btn.disabled=false;
    }).catch(function(){ conv.querySelector('div:last-child').remove(); if(btn)btn.disabled=false; });
}
/* 🔐 授权管理弹窗（admin） */
function openGrantModal(){
  var mk='<div id="grant-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:100"><div style="background:var(--white);border-radius:14px;padding:22px;width:560px;max-width:94vw;max-height:88vh;overflow:auto">';
  mk+='<h3 style="margin:0 0 4px;font-size:15px">🔐 APP 授权管理 · '+esc(APP.code)+'</h3>';
  mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">授权类型：APP 授权（本 APP）· 业务域授权（同域所有 APP）· 目标：所有人/用户/角色 · 可写授权=可保存/流转</div>';
  mk+='<div id="grant-list" style="margin-bottom:12px"><div class="empty" style="padding:14px;color:var(--sub)">加载中…</div></div>';
  mk+='<div style="background:#FAF9F6;border:1px solid var(--line);border-radius:10px;padding:12px">';
  mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px">';
  mk+='<select id="gr-scope"><option value="app">APP 授权</option><option value="domain">业务域授权</option></select>';
  mk+='<select id="gr-ttype"><option value="*">所有人</option><option value="user">指定用户</option><option value="role">指定角色</option></select>';
  mk+='<input id="gr-target" placeholder="用户名 / 角色码（所有人留空）" style="padding:6px;border:1px solid var(--line);border-radius:8px">';
  mk+='<select id="gr-mode"><option value="read">只读</option><option value="sec">敏感可见</option><option value="write">可写</option></select>';
  mk+='</div>';
  mk+='<div style="display:flex;gap:8px;justify-content:flex-end"><button class="btn btn-p" onclick="addGrant()" style="padding:6px 14px;background:var(--brand);color:var(--white);border:none;border-radius:8px;cursor:pointer">＋ 添加授权</button></div>';
  mk+='</div>';
  mk+='<div style="text-align:right;margin-top:12px"><button class="btn btn-g" onclick="document.getElementById(\'grant-modal\').remove()" style="padding:7px 16px;border:1px solid var(--line);border-radius:8px;background:var(--white);cursor:pointer">关闭</button></div>';
  mk+='</div></div>';
  var dv=document.createElement('div');dv.innerHTML=mk;
  document.body.appendChild(dv.firstElementChild);
  loadGrants();
}
function loadGrants(){
  fetch('/api/appframe/grant?app_code='+APP.code).then(function(r){return r.json();}).then(function(j){
    var box=document.getElementById('grant-list'); if(!box)return;
    if(!j.ok){box.innerHTML='<div class="empty">加载失败</div>';return;}
    var gs=j.grants||[];
    box.innerHTML=gs.length?'':'<div class="empty">暂无授权 — 未授权用户无法访问本 APP</div>';
    gs.forEach(function(g){
      var scope=g.scope==='domain'?'🌐 业务域':'📦 APP';
      var tt=g.target_type==='*'?'所有人':(g.target_type==='user'?'👤 '+esc(g.target):'🎭 '+esc(g.target));
      var mode=g.mode==='write'?'<span style="color:var(--brand);font-weight:600">可写</span>':'<span style="color:var(--sub)">只读</span>';
      box.innerHTML+='<div style="display:flex;align-items:center;gap:10px;padding:7px 10px;border:1px solid var(--line);border-radius:8px;margin-bottom:6px;font-size:12.5px;background:var(--white)"><span>'+scope+'</span><b>'+esc(g.app_code)+'</b><span style="color:var(--sub)">→</span>'+tt+'<span style="flex:1"></span>'+mode+'<button onclick="delGrant('+g.id+')" style="border:none;background:none;cursor:pointer;color:var(--red-2);font-size:12px">✕</button></div>';
    });
  });
}
function addGrant(){
  var d={action:'add',app_code:APP.code,scope:document.getElementById('gr-scope').value,target_type:document.getElementById('gr-ttype').value,target:document.getElementById('gr-target').value.trim(),mode:document.getElementById('gr-mode').value};
  fetch('/api/appframe/grant',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
    if(j.ok)loadGrants(); else toast(j.error||'添加失败');
  });
}
function delGrant(id){
  fetch('/api/appframe/grant',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'del',id:id})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok)loadGrants(); else toast(j.error||'删除失败');
  });
}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function appTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t){t.classList.toggle('on',parseInt(t.dataset.i,10)===i);});
  document.querySelectorAll('.appf-sec').forEach(function(s){s.classList.toggle('on',parseInt(s.dataset.i,10)===i);});
}
function appFilter(){
  var kw=(document.getElementById('app-kw').value||'').toLowerCase();
  document.querySelectorAll('#app-list .as-item').forEach(function(it){it.style.display=!kw||(it.dataset.kw||'').indexOf(kw)>=0?'':'none';});
}
function pickStat(s){
  document.querySelectorAll('.stat').forEach(function(x){x.classList.toggle('on',x.dataset.s===s);});
  if(s===''){document.querySelectorAll('#app-list .as-item').forEach(function(x){x.style.display='';});return;}
  document.querySelectorAll('#app-list .as-item').forEach(function(x){
    var txt=(x.textContent||'').toLowerCase(); x.style.display=txt.indexOf(s.toLowerCase())>=0?'':'none';
  });
}
function pickRec(id){ location.href='/appframe.php?code='+APP.code+'&rid='+id; }
function newRec(){ location.href='/appframe.php?code='+APP.code+'&new=1'; }
function formData(){
  var d={};
  document.querySelectorAll('#rec-form [data-f]:not([disabled])').forEach(function(n){ d[n.dataset.f]=n.value; });
  return d;
}
function saveRec(){
  var d=formData();
  fetch('/api/appframe/save',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({app_code:APP.code,entity:APP.entity,id:APP.rid,data:d})})
    .then(r=>r.json()).then(j=>{ if(j.ok){location.reload();} else toast(j.error||'保存失败'); });
}
/* 赞评 */
var rating=0;
document.querySelectorAll('#rate-stars span').forEach(function(s,i){
  s.addEventListener('click',function(){ rating=i+1; document.querySelectorAll('#rate-stars span').forEach(function(x,j){x.classList.toggle('on',j<rating);}); });
});
function submitRating(){
  fetch('/api/appframe/comment',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({app_code:APP.code,entity:APP.entity,id:APP.rid,rating:rating,comment:''})})
    .then(r=>r.json()).then(function(j){ if(j.ok)location.reload(); });
}
function submitComment(){
  var t=document.getElementById('cmt-txt').value.trim(); if(!t)return;
  fetch('/api/appframe/comment',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({app_code:APP.code,entity:APP.entity,id:APP.rid,rating:0,comment:t})})
    .then(r=>r.json()).then(function(j){ if(j.ok)location.reload(); });
}
/* 流程流转 */
function changeStatus(){
  var to=document.getElementById('flow-to').value;
  fetch('/api/appframe/status',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({app_code:APP.code,entity:APP.entity,id:APP.rid,to_status:to})})
    .then(r=>r.json()).then(function(j){ if(j.ok)location.reload(); else toast(j.error||'流转失败'); });
}
</script></body></html>
