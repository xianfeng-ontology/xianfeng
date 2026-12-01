<?php
/* ═══════════════════════════════════════════════════════════
   研发知识库中心 · 分类本体式布局（智味 2026-08-21 · 复刻 plmsys 知识管理 + 超越）
   - 左树：知识分类（6大类+子类）+ 类型筛选 + 搜索 + 列表（选中高亮、复用率徽章）
   - 右主：面包屑 + 状态区 + 页签（知识库/草稿评审/转化台账/引用网络）
   - 弹层：新建知识纯净弹层（bare=1 + 高度自适应 + 保存闭环）
   - 权限：APP级 portal_apps + 页签级 action + 行级 scopeSql + 字段级 fieldMode
   - 智治：各模块生成知识草稿（source_biz/source_id 溯源）→ 评审转正式
   ═══════════════════════════════════════════════════════════ */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$pdo = Database::pdo();
/* 🔐 APP 级权限 */
$myRoles = (array) ($me['roles'] ?? [$me['role'] ?? '']);
$isAdmin = in_array('admin', $myRoles, true);
$appChk = $pdo->prepare("SELECT roles FROM portal_apps WHERE code='knowledge-center'"); $appChk->execute();
$appRoles = (string) $appChk->fetchColumn();
if (!$isAdmin && $appRoles !== '') {
    $appAllow = array_map('trim', array_filter(explode(',', $appRoles)));
    if (!in_array('*', $appAllow, true) && $appAllow && !array_intersect($myRoles, $appAllow)) {
        http_response_code(403);
        echo '<div style="padding:80px;text-align:center;font-size:14px;color:#a32d2d">🔐 无权限访问知识库（APP 级权限）<br><a href="/dashboard.php" style="color:#185fa5">← 返回工作台</a></div>';
        exit;
    }
}
/* 🔐 行权限 */
$rowWhere = Perm::scopeSql('kb_entry', $me);
$rowSql = $rowWhere[0] !== '' ? ' AND ' . $rowWhere[0] : '';
$rowParams = $rowWhere[1];
/* 知识列表 */
$st = $pdo->prepare("SELECT id, data_json, created_by, created_at FROM generic_records WHERE entity='kb_entry'" . $rowSql . " ORDER BY id DESC LIMIT 300");
$st->execute($rowParams);
$kbList = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $kbList[] = [
        'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'title' => (string) ($d['title'] ?? ''),
        'type' => (string) ($d['type'] ?? ''), 'category_name' => (string) ($d['category_name'] ?? ''),
        'author' => (string) ($d['author'] ?? ''), 'tags' => (string) ($d['tags'] ?? ''),
        'audit_status' => (string) ($d['audit_status'] ?? 'draft'), 'status' => (string) ($d['status'] ?? 'draft'),
        'content' => (string) ($d['content'] ?? ''), 'version' => (string) ($d['version'] ?? 'v1'), 'updated_at' => (string) ($d['updated_at'] ?? $r['created_at']),
        'created_by' => (string) $r['created_by'], 'created_at' => (string) $r['created_at'],
    ];
}
/* 统计 */
$stat = ['all' => count($kbList)];
foreach ($kbList as $k) { $stat[$k['audit_status']] = ($stat[$k['audit_status']] ?? 0) + 1; $stat['type_' . $k['type']] = ($stat['type_' . $k['type']] ?? 0) + 1; }
$TYPE_CN = ['raw_material' => '原料知识', 'process' => '工艺知识', 'failure' => '失败案例', 'regulation' => '法规标准', 'experience' => '经验沉淀', 'recipe_link' => '配方关联'];
$AUD_CN = ['draft' => '草稿', 'pending' => '待复核', 'reviewed' => '待审定', 'approved' => '已审定', 'rejected' => '已驳回'];
$STAT_DEF = [
    'all' => ['label' => '全部知识', 'icon' => '📚'],
    'draft' => ['label' => '草稿', 'icon' => '📝'],
    'pending' => ['label' => '待复核', 'icon' => '⏳'],
    'reviewed' => ['label' => '待审定', 'icon' => '🔍'],
    'approved' => ['label' => '已审定', 'icon' => '✅'],
    'rejected' => ['label' => '已驳回', 'icon' => '❌'],
];
/* 分类树 */
/* 🔄 G1（2026-10-27）：分类字典母本在策元 ⇒ 先引用；失败降级本地并留痕 */
$cats = null;
try { require_once __DIR__ . '/core/RefReadService.php'; $cats = RefReadService::read('kb_category'); if (is_array($cats)) { usort($cats, fn($a, $b) => [(int)($a['sort'] ?? 0), (int)($a['id'] ?? 0)] <=> [(int)($b['sort'] ?? 0), (int)($b['id'] ?? 0)]); } } catch (Throwable $e) { $cats = null; }
if ($cats === null) {
    error_log('[G1] kb_category 引用失败，降级本地副本');
    $cats = $pdo->query("SELECT * FROM kb_category ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC);
}
$catTree = [];
foreach ($cats as $c) { if ((int) $c['parent_id'] === 0) { $catTree[$c['kind']] = ['cat' => $c, 'subs' => []]; } }
foreach ($cats as $c) { if ((int) $c['parent_id'] > 0) { foreach ($catTree as $k => $t) { if ($t['cat']['id'] == $c['parent_id']) { $catTree[$k]['subs'][] = $c; } } } }
/* 选中 */
$selId = (int) ($_GET['id'] ?? 0);
if ($selId <= 0 && $kbList) { $selId = $kbList[0]['id']; }
$sel = null;
foreach ($kbList as $k) { if ($k['id'] === $selId) { $sel = $k; break; } }
/* 页签权限 */
$canCreate = Perm::can('kb_entry', 'create', $me);
$canEdit = Perm::can('kb_entry', 'edit', $me);
$canReview = Perm::can('kb_entry', 'review', $me);
$canFinal = Perm::can('kb_entry', 'final', $me);
$canArchive = Perm::can('kb_entry', 'archive', $me);
$canComment = Perm::can('kb_entry', 'comment', $me);
$canConvert = Perm::can('kb_entry', 'convert', $me);
$canDelete = Perm::can('kb_entry', 'delete', $me);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📚 知识库中心 · 鲜锋</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/smart-entry.css?v=<?= filemtime(__DIR__.'/assets/smart-entry.css') ?>">
<link rel="stylesheet" href="/assets/form.css?v=<?= filemtime(__DIR__.'/assets/form.css') ?>">
<style>
.kc-wrap{max-width:1500px;margin:10px auto;padding:0 10px}
.kc-body{display:flex;gap:10px;align-items:flex-start}
.kc-tree{width:310px;flex-shrink:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;display:flex;flex-direction:column;max-height:calc(100vh - 30px)}
.kc-tree-head{padding:9px 12px;border-bottom:1px solid #e5e7eb;font-size:12.5px;font-weight:600;display:flex;align-items:center}
.kc-tree-search{padding:8px;border-bottom:1px solid #e5e7eb}
.kc-tree-search input{width:100%;padding:6px 9px;border:1px solid #e5e5e5;border-radius:7px;font-size:12px;box-sizing:border-box}
.kc-tree-nav{padding:6px 4px;border-bottom:1px solid #e5e7eb}
.kc-tree-item{display:flex;align-items:center;gap:6px;padding:5px 10px;border-radius:7px;cursor:pointer;font-size:12.5px}
.kc-tree-item:hover{background:#f3f7f5}
.kc-tree-item.on{background:#e6f0fa;color:#185fa5;font-weight:600}
.kc-tree-item .cnt{font-size:10.5px;color:#6b7280;background:#f1efe8;border-radius:8px;padding:0 6px;margin-left:auto}
/* 🔽 检索导航可折叠分组（老路 2026-08-21：默认只显示工具条，单击展开节点） */
.kc-group{border-bottom:1px solid #e5e7eb}
.kc-group-h{display:flex;align-items:center;gap:6px;padding:8px 12px;cursor:pointer;font-size:12px;font-weight:600;color:#444;user-select:none}
.kc-group-h:hover{background:#f7faf8}
.kc-group-h .ar{font-size:9px;color:#999;transition:transform .15s;width:12px;text-align:center}
.kc-group-h.open .ar{transform:rotate(90deg)}
.kc-group-h .gc{font-size:10.5px;color:#6b7280;background:#f1efe8;border-radius:8px;padding:0 6px;margin-left:auto}
.kc-group-b{display:none;padding:2px 4px 6px}
.kc-group.open .kc-group-b{display:block}
.kc-tree-cat{padding:6px 4px;border-bottom:1px solid #e5e7eb}
.kc-tree-cat .st{font-size:10.5px;color:#6b7280;padding:2px 10px}
.kc-tree-cat .sub{padding-left:16px;font-size:11.5px;color:#555}
.kc-list{overflow-y:auto;flex:1;padding:6px 4px}
.kc-item{display:flex;flex-direction:column;gap:2px;padding:8px 12px;border-radius:8px;cursor:pointer;font-size:12.5px;border-left:3px solid transparent}
.kc-item:hover{background:#f3f7f5}
.kc-item.on{background:#e6f0fa;border-left-color:#185fa5}
.kc-item .ki-t{display:flex;align-items:center;gap:6px;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.kc-item .ki-m{display:flex;align-items:center;gap:6px;font-size:10.5px;color:#6b7280;white-space:nowrap;overflow:hidden}
.kc-main{flex:1;min-width:0}
.kc-breadcrumb{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:7px 12px;margin-bottom:10px;font-size:12px}
.kc-panel{background:#fff;border:1px solid #e5e7eb;border-radius:12px;margin-bottom:10px;overflow:hidden}
.kc-panel-h{display:flex;align-items:center;gap:8px;padding:9px 14px;border-bottom:1px solid #e5e7eb;font-size:13px;font-weight:600}
.kc-tabs{display:flex;gap:4px;flex-wrap:wrap;padding:8px 12px;border-bottom:1px solid #e5e7eb}
.kc-tab{padding:5px 14px;border-radius:14px;font-size:12px;background:#f1efe8;color:#5f5e5a;cursor:pointer;border:none}
.kc-tab.on{background:#0f6e56;color:#fff}
.kc-panel-b{padding:14px}
.badge{padding:2px 10px;border-radius:20px;font-size:11px;font-weight:600;display:inline-block}
.bd-draft{background:#f1efe8;color:#5f5e5a}.bd-pending{background:#fde8c4;color:#854f0b}
.bd-reviewed{background:#e6f0fa;color:#185fa5}.bd-approved{background:#eaf3de;color:#1d6b45}
.bd-rejected{background:#fcebeb;color:#a32d2d}.bd-archived{background:#f1efe8;color:#6b7280}
.btn-p{background:#0f6e56;color:#fff;border:none;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-g{background:#F4F4F1;color:#555;border:1px solid #E5E5E0;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-b{background:#E6F1FB;color:#1D5FA5;border:1px solid #C5DFF5;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-r{background:#fcebeb;color:#a32d2d;border:1px solid #f09595;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.empty{color:#aaa;font-size:13px;padding:24px;text-align:center}
.kc-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:10px}
.kc-stat{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:10px 14px}
.kc-stat .n{font-size:20px;font-weight:600;color:#0f6e56}
.kc-stat .l{font-size:11px;color:#6b7280;margin-top:2px}
.kc-prop{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.kc-prop label{font-size:10.5px;color:#6b7280;display:block;margin-bottom:2px}
.kc-prop .pv{font-size:13px;padding:7px 10px;border:1px solid #e5e7eb;border-radius:7px;background:#f6f7f9;min-height:18px}
.kc-prop .full{grid-column:1/-1}
.kc-rel{font-size:12px;color:#555;padding:6px 0;border-bottom:1px dashed #eee}
.kc-trace{font-size:11.5px;color:#6b7280;padding:5px 0;border-bottom:1px dashed #eee}
.kc-comment{font-size:12px;padding:8px 10px;border:1px solid #e5e7eb;border-radius:8px;margin-bottom:6px}
.kc-draft-item{border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;margin-bottom:8px;font-size:12.5px}
.reuse{font-size:10.5px;color:#854f0b;background:#fdf3e3;border-radius:8px;padding:0 6px}
.reuse-hot{color:#a32d2d;background:#fdeaea}
@media(max-width:900px){.kc-body{flex-direction:column}.kc-tree{width:100%;max-height:300px}.kc-stats{grid-template-columns:repeat(2,1fr)}}
</style>
</head>
<body>
<div class="kc-wrap">
  <div class="kc-stats" id="kc-stats"></div>
  <div class="kc-body">
    <div class="kc-tree">
      <div class="kc-tree-head">📚 知识索引 <span style="flex:1"></span>
        <span style="font-size:10.5px;color:#6b7280"><?= count($kbList) ?> 条</span>
        <?php if ($canCreate): ?><button class="btn-p" style="padding:3px 10px;font-size:11px;margin-left:6px" onclick="kcNew()">📝 新建</button><?php endif; ?>
      </div>
      <div class="kc-tree-search"><input id="kc-skw" placeholder="🔍 搜索知识…" oninput="kcFilter()"></div>
      <!-- 🔽 检索导航：默认折叠工具条，单击展开（老路 2026-08-21） -->
      <div class="kc-group" id="kc-g-status">
        <div class="kc-group-h" onclick="kcToggleGroup('kc-g-status')"><span class="ar">▶</span>📁 全部<span class="gc"><?= $stat['all'] ?? 0 ?></span></div>
        <div class="kc-group-b">
<?php
foreach ($STAT_DEF as $k => $sd) {
    $cnt = $stat[$k] ?? 0;
    echo '<div class="kc-tree-item' . ($k === 'all' ? ' on' : '') . '" data-f="' . $k . '" onclick="kcNav(this)">' . $sd['icon'] . ' ' . $sd['label'] . ' <span class="cnt">' . $cnt . '</span></div>';
}
?>
        </div>
      </div>
      <div class="kc-group" id="kc-g-cat">
        <div class="kc-group-h" onclick="kcToggleGroup('kc-g-cat')"><span class="ar">▶</span>📂 按分类<span class="gc"><?= count($catTree) ?></span></div>
        <div class="kc-group-b">
<?php
foreach ($catTree as $kind => $t) {
    echo '<div class="kc-tree-item" data-f="type:' . e($kind) . '" onclick="kcNav(this)">' . e($TYPE_CN[$kind] ?? $kind) . ' <span class="cnt">' . ($stat['type_' . $kind] ?? 0) . '</span></div>';
}
?>
        </div>
      </div>
      <div class="kc-list" id="kc-list">
<?php
foreach ($kbList as $k) {
    $on = $sel && $sel['id'] === $k['id'] ? ' on' : '';
    echo '<div class="kc-item' . $on . '" data-id="' . $k['id'] . '" data-st="' . e($k['audit_status']) . '" data-type="' . e($k['type']) . '" data-kw="' . e(mb_strtolower($k['title'] . ' ' . $k['code'] . ' ' . $k['tags'])) . '" onclick="kcPick(' . $k['id'] . ')">'
        . '<div class="ki-t">' . e($k['title']) . '</div>'
        . '<div class="ki-m"><span class="badge bd-' . e($k['audit_status']) . '">' . e($AUD_CN[$k['audit_status']] ?? $k['audit_status']) . '</span> ' . e($k['code']) . ' ｜ ' . e($TYPE_CN[$k['type']] ?? $k['type']) . '</div></div>';
}
if (!$kbList) { echo '<div class="empty">暂无知识，点「📝 新建」或由各模块沉淀</div>'; }
?>
      </div>
    </div>
    <div class="kc-main">
<?php if ($sel): ?>
      <div class="kc-breadcrumb">
        <span style="cursor:pointer;color:#185fa5" onclick="kcNavAll()">📚 所有知识</span><span style="color:#b4b2a9">›</span>
        <b><?= e($sel['code']) ?></b>
      </div>
      <div class="kc-views" style="display:flex;gap:4px;margin-bottom:10px">
        <button class="kc-tab on" data-v="entry" onclick="kcView('entry')">📚 知识库</button>
        <button class="kc-tab" data-v="draft" onclick="kcView('draft')">📝 草稿评审</button>
      </div>
      <!-- 草稿评审视图 -->
      <div class="kc-view-draft" style="display:none">
        <div class="kc-panel" style="margin-bottom:10px">
          <div class="kc-panel-h">📝 知识草稿评审 <span style="flex:1"></span>
            <span style="font-size:11px;color:#6b7280">各模块沉淀（项目结题/线索转化）→ 评审转正式知识</span></div>
          <div class="kc-panel-b">
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
              <button class="kc-tab" data-df="all" style="padding:4px 12px" onclick="kcDraftFilter('all',this)">全部</button>
              <button class="kc-tab" data-df="draft" style="padding:4px 12px" onclick="kcDraftFilter('draft',this)">草稿</button>
              <button class="kc-tab" data-df="pending" style="padding:4px 12px" onclick="kcDraftFilter('pending',this)">待审</button>
              <button class="kc-tab" data-df="approved" style="padding:4px 12px" onclick="kcDraftFilter('approved',this)">已转正</button>
              <button class="kc-tab" data-df="rejected" style="padding:4px 12px" onclick="kcDraftFilter('rejected',this)">已驳回</button>
            </div>
            <div id="kc-draft-list"></div>
          </div>
        </div>
      </div>
      <div class="kc-panel" data-view-entry>
        <div class="kc-panel-h">
          <?= e($sel['title']) ?>
          <span class="badge bd-<?= e($sel['audit_status']) ?>"><?= e($AUD_CN[$sel['audit_status']] ?? $sel['audit_status']) ?></span>
          <?php if ($sel['status'] === 'published'): ?><span class="badge bd-approved">已发布</span><?php endif; ?>
          <?php if (!empty($sel['version'])): ?><span class="badge" style="background:#7c3aed;color:#fff" title="版本历史">🏷️ <?= e($sel['version']) ?></span><?php endif; ?>
          <span style="flex:1"></span>
          <button class="btn-b" onclick="kcEval(<?= $sel['id'] ?>,this)">🤖 AI 评估</button>
          <?php if ($canConvert && $sel['audit_status'] === 'approved' && in_array($sel['type'], ['failure', 'experience'], true)): ?>
          <button class="btn-b" onclick="kcConvert(<?= $sel['id'] ?>)">🔄 转化</button>
          <?php endif; ?>
          <?php if ($canArchive && $sel['status'] !== 'archived'): ?>
          <button class="btn-g" onclick="kcArchive(<?= $sel['id'] ?>)">📦 归档</button>
          <?php endif; ?>
        </div>
        <div class="kc-tabs">
          <button class="kc-tab on" data-t="detail" onclick="kcTab('detail')">📄 详情</button>
          <button class="kc-tab" data-t="audit" onclick="kcTab('audit')">📋 审核</button>
          <button class="kc-tab" data-t="rel" onclick="kcTab('rel')">🔗 关联</button>
          <button class="kc-tab" data-t="comment" onclick="kcTab('comment')">💬 点评</button>
          <button class="kc-tab" data-t="trace" onclick="kcTab('trace')">🕘 流转</button>
        </div>
        <div class="kc-panel-b">
          <!-- 详情 -->
          <div class="kc-tabpane" data-t="detail">
            <div class="kc-prop">
              <div><label>知识编号</label><div class="pv"><?= e($sel['code']) ?></div></div>
              <div><label>类型</label><div class="pv"><?= e($TYPE_CN[$sel['type']] ?? $sel['type']) ?></div></div>
              <div><label>分类</label><div class="pv"><?= e($sel['category_name']) ?></div></div>
              <div><label>作者</label><div class="pv"><?= e($sel['author']) ?></div></div>
              <div><label>创建人</label><div class="pv"><?= e($sel['created_by']) ?></div></div>
              <div><label>创建时间</label><div class="pv"><?= e($sel['created_at']) ?></div></div>
              <?php if ($sel['tags']): ?><div class="full"><label>标签</label><div class="pv"><?= e($sel['tags']) ?></div></div><?php endif; ?>
              <div class="full"><label>知识内容</label><div class="pv rt-view" style="min-height:60px;background:#fff;border-color:#EDECE7"><?= (strpos((string) ($sel['content'] ?? ''), '<') !== false) ? $sel['content'] : e($sel['content']) ?></div></div>
              <div class="full" style="font-size:11px;color:#8a8a85;display:flex;gap:16px;flex-wrap:wrap">
                <span>🕐 创建：<?= e($sel['created_at']) ?></span>
                <span>🔄 更新：<?= e($sel['updated_at'] ?? $sel['created_at']) ?></span>
                <span>🏷️ 版本：<b style="color:#7c3aed"><?= e($sel['version'] ?? 'v1') ?></b></span>
              </div>
              <div class="full"><label>📜 版本历史</label><div id="kc-version-list" style="font-size:11.5px;color:#6b7280"></div></div>
            </div>
          </div>
          <!-- 审核 -->
          <div class="kc-tabpane" data-t="audit" style="display:none">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
              <div style="font-size:12.5px;color:#6b7280">当前审核状态：<b><?= e($AUD_CN[$sel['audit_status']] ?? $sel['audit_status']) ?></b></div>
              <button class="btn-b" style="margin-left:auto" onclick="kcReviewAi(<?= $sel['id'] ?>,this)">🤖 AI 评审助手</button>
            </div>
            <div class="ai-box" id="kc-ai-review" style="background:#F7F9FB;border:1px solid #DCE8F5;border-radius:10px;padding:12px;font-size:12px;line-height:1.8;display:none;margin-bottom:10px"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <?php if (in_array($sel['audit_status'], ['draft', 'rejected'], true) && $canReview): ?>
              <button class="btn-p" onclick="kcAudit(<?= $sel['id'] ?>,'submit')">📤 送审</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'pending' && $canReview): ?>
              <button class="btn-p" onclick="kcAudit(<?= $sel['id'] ?>,'review_ok')">✅ 复核通过</button>
              <button class="btn-r" onclick="kcAudit(<?= $sel['id'] ?>,'review_back')">↩ 复核驳回</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'reviewed' && $canFinal): ?>
              <button class="btn-p" onclick="kcAudit(<?= $sel['id'] ?>,'final_ok')">✅ 审定通过</button>
              <button class="btn-r" onclick="kcAudit(<?= $sel['id'] ?>,'final_back')">↩ 审定驳回</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'draft' && $canDelete): ?>
              <button class="btn-r" onclick="kcDelete(<?= $sel['id'] ?>)">🗑 删除</button>
              <?php endif; ?>
            </div>
          </div>
          <!-- 关联 -->
          <div class="kc-tabpane" data-t="rel" style="display:none">
            <div id="kc-rel-list"></div>
            <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap">
              <select id="kc-rel-type" style="padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
                <option value="kb_entry">知识关联</option>
                <option value="project">项目关联</option>
                <option value="clue">线索关联</option>
              </select>
              <input id="kc-rel-target" placeholder="目标ID（知识/项目/线索）" style="width:140px;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <input id="kc-rel-note" placeholder="备注" style="flex:1;min-width:140px;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <button class="btn-p" onclick="kcRelAdd(<?= $sel['id'] ?>)">➕ 建立关联</button>
            </div>
          </div>
          <!-- 点评 -->
          <div class="kc-tabpane" data-t="comment" style="display:none">
            <div id="kc-comment-list"></div>
            <div style="margin-top:10px;display:flex;gap:8px">
              <input id="kc-cm-rating" type="number" min="1" max="5" value="5" style="width:60px;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <input id="kc-cm-content" placeholder="点评内容（≥2字）…" style="flex:1;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <button class="btn-p" onclick="kcComment(<?= $sel['id'] ?>)">💬 提交点评</button>
            </div>
          </div>
          <!-- 流转 -->
          <div class="kc-tabpane" data-t="trace" style="display:none">
            <div id="kc-trace-list"></div>
          </div>
        </div>
      </div>
<?php else: ?>
      <div class="empty">← 左侧选择知识，或点「📝 新建」/由各模块沉淀转档</div>
<?php endif; ?>
    </div>
  </div>
</div>

<script src="/assets/toast.js"></script>
<script>
var KC = { curId: <?= $sel ? $sel['id'] : 0 ?>, curFilter: 'all' };
var KC_ME = <?= json_encode(['can_review' => $canReview, 'can_final' => $canFinal, 'can_comment' => $canComment, 'can_convert' => $canConvert], JSON_UNESCAPED_UNICODE) ?>;
function kcNav(el){
  document.querySelectorAll('.kc-group .kc-tree-item').forEach(function(x){ x.classList.remove('on'); });
  el.classList.add('on');
  KC.curFilter = el.getAttribute('data-f');
  kcFilter();
}
function kcNavAll(){ var el=document.querySelector('.kc-tree-item[data-f="all"]'); if(el) kcNav(el); }
/* 🔽 检索导航分组折叠（老路 2026-08-21：单击工具条展开/收起节点） */
function kcToggleGroup(id){
  var g=document.getElementById(id); if(!g) return;
  g.classList.toggle('open');
  var ar=g.querySelector('.ar'); if(ar) ar.textContent = g.classList.contains('open') ? '▼' : '▶';
}
function kcFilter(){
  var kw=(document.getElementById('kc-skw').value||'').toLowerCase();
  var f=KC.curFilter;
  document.querySelectorAll('#kc-list .kc-item').forEach(function(it){
    var ok=true;
    if(kw && !(it.getAttribute('data-kw')||'').includes(kw)) ok=false;
    if(f==='all'){}
    else if(f.startsWith('type:')){ if(it.getAttribute('data-type')!==f.slice(5)) ok=false; }
    else { if(it.getAttribute('data-st')!==f) ok=false; }
    it.style.display=ok?'':'none';
  });
}
function kcPick(id){ location.href='/knowledge-center.php?id='+id; }
function kcTab(t){
  document.querySelectorAll('.kc-tab').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-t')===t); });
  document.querySelectorAll('.kc-tabpane').forEach(function(p){ p.style.display = p.getAttribute('data-t')===t ? '' : 'none'; });
}
/* 📝 新建知识：纯净弹层（通用规则 5.1-5.2：bare=1 + 高度自适应 + 保存闭环） */
function kcNew(){
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML="<div class='db' style='width:min(860px,94vw)'><div class='dt'>📝 新建知识 <button class='dx' id='kc-new-close'>✕</button></div>"
    +"<iframe id='kc-new-frame' src='/form.php?f=kb-form&new=1&nav=0&bare=1' style='width:100%;height:auto;min-height:300px;border:1px solid #e5e7eb;border-radius:8px'></iframe>"
    +"</div>";
  document.body.appendChild(dlg);
  var ifr=document.getElementById('kc-new-frame');
  function kcFit(){
    try{
      var doc=ifr.contentWindow.document;
      var h=Math.max(doc.body.scrollHeight||0, doc.documentElement.scrollHeight||0, 300);
      ifr.style.height=(h+2)+'px';
    }catch(e){}
  }
  ifr.onload=function(){
    kcFit(); setTimeout(kcFit,120); setTimeout(kcFit,600);
    try{
      if(ifr.contentWindow.location.href.indexOf('saved=1')>=0){
        setTimeout(function(){ dlg.remove(); location.reload(); }, 300);
      }
    }catch(e){}
  };
  window.addEventListener('resize', kcFit);
  document.getElementById('kc-new-close').onclick=function(){ dlg.remove(); };
}
/* 审核动作 */
function kcAudit(id,action){
  var need = action==='review_back' || action==='final_back';
  var comment = need ? prompt('驳回原因（必填）：','') : '';
  if(need && !comment){ toast('必须填写意见'); return; }
  var url='/api/kb/'+(action==='submit'?'submit':(action.indexOf('review')===0?'review':'final'));
  var body={id:id};
  if(action==='submit'){}
  else if(action==='review_ok'){ body.pass=1; body.opinion=comment||'复核通过'; }
  else if(action==='review_back'){ body.pass=0; body.opinion=comment; }
  else if(action==='final_ok'){ body.pass=1; body.opinion=comment||'审定通过'; }
  else if(action==='final_back'){ body.pass=0; body.opinion=comment; }
  fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'操作失败');
    }).catch(function(){ toast('网络错误'); });
}
function kcArchive(id){
  if(!confirm('确认归档该知识？')) return;
  fetch('/api/kb/archive',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,archive:1})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 已归档'); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function kcDelete(id){
  if(!confirm('确认删除该草稿？')) return;
  fetch('/api/kb/delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 已删除'); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function kcEval(id,btn){
  btn.disabled=true; var old=btn.textContent; btn.textContent='🤖 评估中…';
  fetch('/api/kb/evaluate',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      btn.disabled=false; btn.textContent=old;
      if(!d.ok){ toast(d.error||'评估失败'); return; }
      var h='<b style="color:#0f6e56">📌 知识评估（草案）：</b><br>'
        +'<span style="font-size:11px;color:#6b7280">价值分</span> <b style="font-size:16px;color:#0f6e56">'+d.value_score+'</b>'
        +' ｜ <span style="font-size:11px;color:#6b7280">完整度</span> <b style="font-size:16px;color:#185fa5">'+d.completeness+'</b>'
        +(d.category?' ｜ <span style="font-size:11px;color:#6b7280">建议分类</span> <b>'+esc(d.category)+'</b>':'')
        +'<br>'+(d.summary?esc(d.summary)+'<br>':'')+(d.suggest?'<b style="color:#854f0b">💡 改进：</b>'+esc(d.suggest)+'<br>':'')
        +'<span style="color:#aaa;font-size:11px">🤖 AI 只出草案，人工确认后才生效</span>';
      var box=document.createElement('div'); box.style.cssText='background:#F7F9FB;border:1px solid #DCE8F5;border-radius:10px;padding:12px;font-size:12px;line-height:1.8;margin-top:10px';
      box.innerHTML=h;
      var hd=document.querySelector('.kc-panel-h'); hd.parentNode.insertBefore(box, hd.nextSibling);
      setTimeout(function(){ box.scrollIntoView({behavior:'smooth',block:'center'}); },100);
    }).catch(function(){ btn.disabled=false; btn.textContent=old; toast('网络错误'); });
}
function kcReviewAi(id,btn){
  var box=document.getElementById('kc-ai-review'); if(!box) return;
  box.style.display='block'; box.innerHTML='🤖 AI 正在评审…';
  fetch('/api/kb/review-assist',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(!d.ok){ box.innerHTML='❌ '+(d.error||'评审失败'); return; }
      var h='<b style="color:#0f6e56">📌 要点：</b>'+esc(d.summary)+'<br>';
      if(d.risks&&d.risks.length) h+='<b style="color:#a32d2d">🚨 风险：</b>'+d.risks.map(esc).join('；')+'<br>';
      if(d.suggest) h+='<b style="color:#0f6e56">✅ 建议：</b>'+esc(d.suggest)+'<br>';
      h+='<b style="color:#854f0b">💡 AI 结论：</b>'+esc(d.action)+'<br><span style="color:#aaa;font-size:11px">🤖 AI 只出草案，人工确认</span>';
      box.innerHTML=h;
    }).catch(function(){ box.innerHTML='❌ 网络错误'; });
}
function kcConvert(id){
  if(!confirm('转化将生成新类型草稿（失败案例→经验沉淀 / 经验沉淀→法规标准），确认？')) return;
  fetch('/api/kb/convert',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
/* 详情加载（关联/点评/流转） */
function kcLoadDetail(id){
  fetch('/api/kb/get?id='+id).then(function(r){return r.json();}).then(function(d){
    if(!d.ok) return;
    var relBox=document.getElementById('kc-rel-list');
    if(relBox){
      var rels=d.rels||[];
      relBox.innerHTML=rels.length ? rels.map(function(x){
        return '<div class="kc-rel">🔗 '+x.rel_type+' → '+x.target_label+'（'+x.target_code+'）'+(x.note?' ｜ '+x.note:'')+'</div>';
      }).join('') : '<div class="empty">暂无关联</div>';
    }
    var cmBox=document.getElementById('kc-comment-list');
    if(cmBox){
      var cms=d.comments||[];
      cmBox.innerHTML=cms.length ? cms.map(function(c){
        return '<div class="kc-comment"><b>'+c.created_name+'</b> ⭐'+c.rating+'<br>'+c.content+'<br><span style="font-size:10.5px;color:#aaa">'+c.created_at+'</span></div>';
      }).join('') : '<div class="empty">暂无点评</div>';
    }
    // 🏷️ 版本历史
    fetch('/api/kb/versions?id='+id).then(function(r){return r.json();}).then(function(v){
      var vb=document.getElementById('kc-version-list');
      if(vb){
        var vs=v.versions||[];
        vb.innerHTML=vs.length ? vs.map(function(x){
          return '<div style="padding:5px 0;border-bottom:1px dashed #eee"><b style="color:#7c3aed">'+x.version+'</b> '+(x.change_note||'')+' — '+x.created_name+' @ '+(x.created_at||'').slice(0,16)+'</div>';
        }).join('') : '<div style="color:#aaa">暂无版本记录</div>';
      }
    }).catch(function(){});
    var trBox=document.getElementById('kc-trace-list');
    if(trBox){
      var ts=d.traces||[];
      trBox.innerHTML=ts.length ? ts.map(function(t){
        return '<div class="kc-trace"><b>'+t.step+'</b> '+t.result+(t.opinion?' ｜ 💬 '+t.opinion:'')+' — '+t.created_name+' @ '+t.created_at+'</div>';
      }).join('') : '<div class="empty">暂无流转记录</div>';
    }
  }).catch(function(){});
}
function kcRelAdd(id){
  var type=document.getElementById('kc-rel-type').value;
  var target=parseInt(document.getElementById('kc-rel-target').value)||0;
  var note=document.getElementById('kc-rel-note').value.trim();
  if(!target){ toast('请输入目标ID'); return; }
  fetch('/api/kb/relation',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'add',entry_id:id,rel_type:type,target_type:type,target_id:target,note:note})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 关联成功'); kcLoadDetail(id); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function kcComment(id){
  var rating=parseInt(document.getElementById('kc-cm-rating').value)||5;
  var content=document.getElementById('kc-cm-content').value.trim();
  if(content.length<2){ toast('点评至少2字'); return; }
  fetch('/api/kb/comment',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,rating:rating,content:content})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 点评成功'); kcLoadDetail(id); document.getElementById('kc-cm-content').value=''; }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
/* 草稿评审页签数据（初始加载） */
function kcLoadStats(){
  fetch('/api/kb/stats').then(function(r){return r.json();}).then(function(d){
    if(!d.ok) return;
    var s=d.stats||{};
    var html='<div class="kc-stat"><div class="n">'+s.total+'</div><div class="l">📚 知识总数</div></div>'
      +'<div class="kc-stat"><div class="n">'+s.published+'</div><div class="l">✅ 已发布</div></div>'
      +'<div class="kc-stat"><div class="n">'+s.todo+'</div><div class="l">⏳ 待复核/审定</div></div>'
      +'<div class="kc-stat"><div class="n">'+s.drafts+'</div><div class="l">📝 待审草稿</div></div>';
    document.getElementById('kc-stats').innerHTML=html;
  }).catch(function(){});
}
kcLoadStats();
<?php if ($sel): ?>kcLoadDetail(<?= $sel['id'] ?>);<?php endif; ?>
/* 视图切换：知识库 / 草稿评审 */
function kcView(v){
  document.querySelectorAll('.kc-views .kc-tab').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-v')===v); });
  document.querySelectorAll('[data-view-entry]').forEach(function(x){ x.style.display = v==='entry' ? '' : 'none'; });
  document.querySelectorAll('.kc-view-draft').forEach(function(x){ x.style.display = v==='draft' ? '' : 'none'; });
  if(v==='draft') kcDraftFilter('all', document.querySelector('.kc-tab[data-df="all"]'));
}
/* 草稿列表加载 + 评审 */
var KC_DF = 'all';
function kcDraftFilter(s, el){
  KC_DF = s;
  document.querySelectorAll('.kc-tab[data-df]').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-df')===s); });
  fetch('/api/kb/draft',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'list',status:s==='all'?'':s})})
    .then(function(r){return r.json();}).then(function(d){
      var box=document.getElementById('kc-draft-list'); if(!box) return;
      var rows=d.drafts||[];
      if(!rows.length){ box.innerHTML='<div class="empty">暂无草稿</div>'; return; }
      box.innerHTML=rows.map(function(x){
        var stCn={'draft':'草稿','pending':'待审','approved':'已转正','rejected':'已驳回'}[x.status]||x.status;
        var stCls={'draft':'bd-draft','pending':'bd-pending','approved':'bd-approved','rejected':'bd-rejected'}[x.status]||'bd-draft';
        var acts='';
        if(x.status==='draft') acts='<button class="btn-b" style="padding:3px 10px;font-size:11px" onclick="kcDraftAct(\'submit\','+x.id+')">📤 送审</button> <button class="btn-g" style="padding:3px 10px;font-size:11px" onclick="kcDraftAct(\'remove\','+x.id+')">🗑 删除</button>';
        else if(x.status==='pending' && KC_ME.can_review) acts='<button class="btn-p" style="padding:3px 10px;font-size:11px" onclick="kcDraftReview('+x.id+',true)">✅ 通过转正式</button> <button class="btn-r" style="padding:3px 10px;font-size:11px" onclick="kcDraftReview('+x.id+',false)">✕ 驳回</button>';
        return '<div class="kc-draft-item">'
          +'<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap"><b>'+esc(x.title)+'</b> <span class="badge '+stCls+'">'+stCn+'</span>'
          +(x.kb_entry_id?' <span class="badge bd-approved">→ 正式知识 #'+x.kb_entry_id+'</span>':'')
          +'<span style="margin-left:auto;font-size:11px;color:#6b7280">'+esc(x.submitter_name||x.created_name||'')+' · '+esc((x.created_at||'').slice(0,16))+'</span></div>'
          +'<div style="font-size:11.5px;color:#6b7280;margin-top:4px">来源：<b style="color:#0f6e56">'+esc(x.source_biz||'')+'#'+(x.source_id||'')+'</b>'+(x.source_title?'（'+esc(x.source_title)+'）':'')+(x.category_name?' · '+esc(x.category_name):'')+'</div>'
          +(x.review_opinion?'<div style="font-size:11.5px;color:#854f0b;margin-top:4px;background:#fdf3e3;border-radius:5px;padding:4px 8px">意见：'+esc(x.review_opinion)+'</div>':'')
          +'<div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">'
          +'<button class="btn-g" style="padding:3px 10px;font-size:11px" onclick="kcDraftView('+x.id+',this)">👁 查看</button>'+acts
          +'</div><div class="kc-draft-preview" style="display:none;margin-top:8px;border-top:1px dashed #e5e7eb;padding-top:8px;font-size:12.5px;color:#374151;white-space:pre-wrap">'+esc(x.content)+'</div>'
          +'</div>';
      }).join('');
    }).catch(function(){});
}
function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function kcDraftView(id,btn){
  var pre=btn.closest('.kc-draft-item').querySelector('.kc-draft-preview');
  pre.style.display = pre.style.display==='none' ? '' : 'none';
}
function kcDraftAct(act,id){
  fetch('/api/kb/draft',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:act,id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); kcDraftFilter(KC_DF, document.querySelector('.kc-tab[data-df="'+KC_DF+'"]')); }
      else toast(d.error||'操作失败');
    }).catch(function(){ toast('网络错误'); });
}
function kcDraftReview(id,pass){
  var op = pass ? '' : prompt('驳回原因（必填）：','');
  if(!pass && !op){ toast('必须填写意见'); return; }
  fetch('/api/kb/draft',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'review',id:id,pass:pass?1:0,opinion:op||'评审通过'})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); kcDraftFilter(KC_DF, document.querySelector('.kc-tab[data-df="'+KC_DF+'"]')); }
      else toast(d.error||'操作失败');
    }).catch(function(){ toast('网络错误'); });
}
</script>
</body>
</html>
