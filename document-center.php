<?php
/* ═══════════════════════════════════════════════════════════
   研发文档中心 · 分类本体式布局（智味 2026-08-21 · 迁移 plmsys 文档管理 + 超越）
   - 左树：文档分类（5大类+子类 折叠工具条）+ 列表（选中高亮、版本/借阅/附件徽章）
   - 右主：统计卡 + 面包屑 + 状态区 + 页签（文档台账/模板管理/跨模块文档/借阅台账）
   - 弹层：新建纯净弹层（bare=1 + 高度自适应 + 保存闭环）+ 富文本只读展示（rt-view）
   - 权限：APP级 + 页签级 + 行级 scopeSql + 字段级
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
$appChk = $pdo->prepare("SELECT roles FROM portal_apps WHERE code='document-center'"); $appChk->execute();
$appRoles = (string) $appChk->fetchColumn();
if (!$isAdmin && $appRoles !== '') {
    $appAllow = array_map('trim', array_filter(explode(',', $appRoles)));
    if (!in_array('*', $appAllow, true) && $appAllow && !array_intersect($myRoles, $appAllow)) {
        http_response_code(403);
        echo '<div style="padding:80px;text-align:center;font-size:14px;color:#a32d2d">🔐 无权限访问文档中心（APP 级权限）<br><a href="/dashboard.php" style="color:#185fa5">← 返回工作台</a></div>';
        exit;
    }
}
/* 🔐 行权限 */
$rowWhere = Perm::scopeSql('doc_entry', $me);
$rowSql = $rowWhere[0] !== '' ? ' AND ' . $rowWhere[0] : '';
$rowParams = $rowWhere[1];
/* 文档列表 */
$st = $pdo->prepare("SELECT id, data_json, created_by, created_at FROM generic_records WHERE entity='doc_entry'" . $rowSql . " ORDER BY id DESC LIMIT 300");
$st->execute($rowParams);
$docList = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $docList[] = [
        'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'title' => (string) ($d['title'] ?? ''),
        'category_name' => (string) ($d['category_name'] ?? ''), 'author' => (string) ($d['author'] ?? ''),
        'keywords' => (string) ($d['keywords'] ?? ''), 'version' => (string) ($d['version'] ?? 'v1.0'),
        'summary' => (string) ($d['summary'] ?? ''), 'content' => (string) ($d['content'] ?? ''),
        'audit_status' => (string) ($d['audit_status'] ?? 'draft'), 'status' => (string) ($d['status'] ?? 'draft'),
        'updated_at' => (string) ($d['updated_at'] ?? $r['created_at']),
        'created_by' => (string) $r['created_by'], 'created_at' => (string) $r['created_at'],
    ];
}
/* 统计 */
$stat = ['all' => count($docList)];
foreach ($docList as $d) { $stat[$d['audit_status']] = ($stat[$d['audit_status']] ?? 0) + 1; }
$AUD_CN = ['draft' => '草稿', 'pending' => '待复核', 'reviewed' => '待审定', 'approved' => '已审定', 'rejected' => '已驳回'];
$STAT_DEF = [
    'all' => ['label' => '全部文档', 'icon' => '📄'],
    'draft' => ['label' => '草稿', 'icon' => '📝'],
    'pending' => ['label' => '待复核', 'icon' => '⏳'],
    'reviewed' => ['label' => '待审定', 'icon' => '🔍'],
    'approved' => ['label' => '已审定', 'icon' => '✅'],
    'rejected' => ['label' => '已驳回', 'icon' => '❌'],
];
/* 分类树 */
/* 🔄 G1（2026-10-27）：分类字典母本在策元 ⇒ 先引用；失败降级本地并留痕 */
$cats = null;
try { require_once __DIR__ . '/core/RefReadService.php'; $cats = RefReadService::read('doc_category'); if (is_array($cats)) { usort($cats, fn($a, $b) => [(int)($a['sort'] ?? 0), (int)($a['id'] ?? 0)] <=> [(int)($b['sort'] ?? 0), (int)($b['id'] ?? 0)]); } } catch (Throwable $e) { $cats = null; }
if ($cats === null) {
    error_log('[G1] doc_category 引用失败，降级本地副本');
    $cats = $pdo->query("SELECT * FROM doc_category ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC);
}
$catTree = [];
foreach ($cats as $c) { if ((int) $c['parent_id'] === 0) { $catTree[$c['kind']] = ['cat' => $c, 'subs' => []]; } }
foreach ($cats as $c) { if ((int) $c['parent_id'] > 0) { foreach ($catTree as $k => $t) { if ($t['cat']['id'] == $c['parent_id']) { $catTree[$k]['subs'][] = $c; } } } }
$KIND_CN = ['project_doc' => '立项文件', 'test_doc' => '试验记录', 'spec_doc' => '规格书', 'report_doc' => '项目报告', 'std_doc' => '标准文档'];
/* 选中 */
$selId = (int) ($_GET['id'] ?? 0);
if ($selId <= 0 && $docList) { $selId = $docList[0]['id']; }
$sel = null;
foreach ($docList as $d) { if ($d['id'] === $selId) { $sel = $d; break; } }
/* 权限 */
$canCreate = Perm::can('doc_entry', 'create', $me);
$canEdit = Perm::can('doc_entry', 'edit', $me);
$canReview = Perm::can('doc_entry', 'review', $me);
$canFinal = Perm::can('doc_entry', 'final', $me);
$canArchive = Perm::can('doc_entry', 'archive', $me);
$canComment = Perm::can('doc_entry', 'comment', $me);
$canDelete = Perm::can('doc_entry', 'delete', $me);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📄 文档中心 · 鲜锋</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/smart-entry.css?v=<?= filemtime(__DIR__.'/assets/smart-entry.css') ?>">
<link rel="stylesheet" href="/assets/form.css?v=<?= filemtime(__DIR__.'/assets/form.css') ?>">
<link rel="stylesheet" href="/assets/md-editor.css?v=<?= filemtime(__DIR__.'/assets/md-editor.css') ?>">
<style>
.dc-wrap{max-width:1500px;margin:10px auto;padding:0 10px}
.dc-body{display:flex;gap:10px;align-items:flex-start}
.dc-tree{width:310px;flex-shrink:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;display:flex;flex-direction:column;max-height:calc(100vh - 30px)}
.dc-tree-head{padding:9px 12px;border-bottom:1px solid #e5e7eb;font-size:12.5px;font-weight:600;display:flex;align-items:center}
.dc-tree-search{padding:8px;border-bottom:1px solid #e5e7eb}
.dc-tree-search input{width:100%;padding:6px 9px;border:1px solid #e5e5e5;border-radius:7px;font-size:12px;box-sizing:border-box}
.dc-group{border-bottom:1px solid #e5e7eb}
.dc-group-h{display:flex;align-items:center;gap:6px;padding:8px 12px;cursor:pointer;font-size:12px;font-weight:600;color:#444;user-select:none}
.dc-group-h:hover{background:#f7faf8}
.dc-group-h .ar{font-size:9px;color:#999;width:12px;text-align:center}
.dc-group-h .gc{font-size:10.5px;color:#6b7280;background:#f1efe8;border-radius:8px;padding:0 6px;margin-left:auto}
.dc-group-b{display:none;padding:2px 4px 6px}
.dc-group.open .dc-group-b{display:block}
.dc-tree-item{display:flex;align-items:center;gap:6px;padding:5px 10px;border-radius:7px;cursor:pointer;font-size:12.5px}
.dc-tree-item:hover{background:#f3f7f5}
.dc-tree-item.on{background:#e6f0fa;color:#185fa5;font-weight:600}
.dc-tree-item .cnt{font-size:10.5px;color:#6b7280;background:#f1efe8;border-radius:8px;padding:0 6px;margin-left:auto}
.dc-tree-item.sub{padding-left:22px;font-size:11.5px;color:#555}
.dc-list{overflow-y:auto;flex:1;padding:6px 4px}
.dc-item{display:flex;flex-direction:column;gap:2px;padding:8px 12px;border-radius:8px;cursor:pointer;font-size:12.5px;border-left:3px solid transparent}
.dc-item:hover{background:#f3f7f5}
.dc-item.on{background:#e6f0fa;border-left-color:#185fa5}
.dc-item .di-t{display:flex;align-items:center;gap:6px;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.dc-item .di-m{display:flex;align-items:center;gap:6px;font-size:10.5px;color:#6b7280;white-space:nowrap;overflow:hidden}
.dc-main{flex:1;min-width:0}
.dc-breadcrumb{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:7px 12px;margin-bottom:10px;font-size:12px}
.dc-panel{background:#fff;border:1px solid #e5e7eb;border-radius:12px;margin-bottom:10px;overflow:hidden}
.dc-panel-h{display:flex;align-items:center;gap:8px;padding:9px 14px;border-bottom:1px solid #e5e7eb;font-size:13px;font-weight:600}
.dc-tabs{display:flex;gap:4px;flex-wrap:wrap;padding:8px 12px;border-bottom:1px solid #e5e7eb}
.dc-tab{padding:5px 14px;border-radius:14px;font-size:12px;background:#f1efe8;color:#5f5e5a;cursor:pointer;border:none}
.dc-tab.on{background:#0f6e56;color:#fff}
.dc-panel-b{padding:14px}
.badge{padding:2px 10px;border-radius:20px;font-size:11px;font-weight:600;display:inline-block}
.bd-draft{background:#f1efe8;color:#5f5e5a}.bd-pending{background:#fde8c4;color:#854f0b}
.bd-reviewed{background:#e6f0fa;color:#185fa5}.bd-approved{background:#eaf3de;color:#1d6b45}
.bd-rejected{background:#fcebeb;color:#a32d2d}.bd-archived{background:#f1efe8;color:#6b7280}
.btn-p{background:#0f6e56;color:#fff;border:none;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-g{background:#F4F4F1;color:#555;border:1px solid #E5E5E0;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-b{background:#E6F1FB;color:#1D5FA5;border:1px solid #C5DFF5;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-r{background:#fcebeb;color:#a32d2d;border:1px solid #f09595;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.empty{color:#aaa;font-size:13px;padding:24px;text-align:center}
.dc-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:10px}
.dc-stat{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:10px 14px}
.dc-stat .n{font-size:20px;font-weight:600;color:#0f6e56}
.dc-stat .l{font-size:11px;color:#6b7280;margin-top:2px}
.dc-prop{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.dc-prop label{font-size:10.5px;color:#6b7280;display:block;margin-bottom:2px}
.dc-prop .pv{font-size:13px;padding:7px 10px;border:1px solid #e5e7eb;border-radius:7px;background:#f6f7f9;min-height:18px}
.dc-prop .full{grid-column:1/-1}
.dc-row{font-size:12px;color:#555;padding:5px 0;border-bottom:1px dashed #eee}
.dc-borrow-item{font-size:12px;padding:6px 10px;border:1px solid #e5e7eb;border-radius:8px;margin-bottom:6px}
@media(max-width:900px){.dc-body{flex-direction:column}.dc-tree{width:100%;max-height:300px}.dc-stats{grid-template-columns:repeat(2,1fr)}}
</style>
</head>
<body>
<div class="dc-wrap">
  <div class="dc-stats" id="dc-stats"></div>
  <div class="dc-body">
    <div class="dc-tree">
      <div class="dc-tree-head">📄 文档索引 <span style="flex:1"></span>
        <span style="font-size:10.5px;color:#6b7280"><?= count($docList) ?> 份</span>
        <?php if ($canCreate): ?><button class="btn-p" style="padding:3px 10px;font-size:11px;margin-left:6px" onclick="dcNew()">📝 新建</button><?php endif; ?>
      </div>
      <div class="dc-tree-search"><input id="dc-skw" placeholder="🔍 搜索文档…" oninput="dcFilter()"></div>
      <div class="dc-group" id="dc-g-status">
        <div class="dc-group-h" onclick="dcToggleGroup('dc-g-status')"><span class="ar">▶</span>📁 全部<span class="gc"><?= $stat['all'] ?? 0 ?></span></div>
        <div class="dc-group-b">
<?php
foreach ($STAT_DEF as $k => $sd) {
    $cnt = $stat[$k] ?? 0;
    echo '<div class="dc-tree-item' . ($k === 'all' ? ' on' : '') . '" data-f="' . $k . '" onclick="dcNav(this)">' . $sd['icon'] . ' ' . $sd['label'] . ' <span class="cnt">' . $cnt . '</span></div>';
}
?>
        </div>
      </div>
      <div class="dc-group" id="dc-g-cat">
        <div class="dc-group-h" onclick="dcToggleGroup('dc-g-cat')"><span class="ar">▶</span>📂 按分类<span class="gc"><?= count($catTree) ?></span></div>
        <div class="dc-group-b">
<?php
foreach ($catTree as $kind => $t) {
    echo '<div class="dc-tree-item" data-f="cat:' . e($t['cat']['name']) . '" onclick="dcNav(this)">' . e($KIND_CN[$kind] ?? $kind) . ' <span class="cnt">' . ($stat['cat_' . $kind] ?? 0) . '</span></div>';
    foreach ($t['subs'] as $sub) {
        echo '<div class="dc-tree-item sub" data-f="cat:' . e($sub['name']) . '" onclick="dcNav(this)">↳ ' . e($sub['name']) . ' <span class="cnt">' . ($stat['cat_' . $kind . '_' . $sub['name']] ?? 0) . '</span></div>';
    }
}
?>
        </div>
      </div>
      <div class="dc-list" id="dc-list">
<?php
foreach ($docList as $d) {
    $on = $sel && $sel['id'] === $d['id'] ? ' on' : '';
    echo '<div class="dc-item' . $on . '" data-id="' . $d['id'] . '" data-st="' . e($d['audit_status']) . '" data-cat="' . e($d['category_name']) . '" data-kw="' . e(mb_strtolower($d['title'] . ' ' . $d['code'] . ' ' . $d['keywords'])) . '" onclick="dcPick(' . $d['id'] . ')">'
        . '<div class="di-t">' . e($d['title']) . '</div>'
        . '<div class="di-m"><span class="badge bd-' . e($d['audit_status']) . '">' . e($AUD_CN[$d['audit_status']] ?? $d['audit_status']) . '</span> ' . e($d['code']) . ' ｜ <b style="color:#7c3aed">' . e($d['version']) . '</b> ｜ ' . e($d['category_name']) . '</div></div>';
}
if (!$docList) { echo '<div class="empty">暂无文档，点「📝 新建」或从模板创建</div>'; }
?>
      </div>
    </div>
    <div class="dc-main">
      <div class="dc-views" style="display:flex;gap:4px;margin-bottom:10px">
        <button class="dc-tab on" data-v="entry" onclick="dcView('entry')">📄 文档台账</button>
        <button class="dc-tab" data-v="template" onclick="dcView('template')">📋 模板管理</button>
        <button class="dc-tab" data-v="cross" onclick="dcView('cross')">🔗 跨模块文档</button>
      </div>
      <!-- 📋 模板管理视图 -->
      <div class="dc-view-template" style="display:none">
        <div class="dc-panel">
          <div class="dc-panel-h">📋 文档模板 <span style="flex:1"></span>
            <span style="font-size:11px;color:#6b7280">🤖 AI 生成 / 从文档转模板 / 模板一键建文档</span>
            <?php if ($canCreate): ?><button class="btn-b" style="padding:3px 10px;font-size:11px" onclick="dcTplAi()">🤖 AI 生成模板</button><button class="btn-p" style="padding:3px 10px;font-size:11px" onclick="dcTplNew()">➕ 新建模板</button><?php endif; ?>
          </div>
          <div class="dc-panel-b">
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
              <button class="dc-tab" data-tk="all" style="padding:4px 12px" onclick="dcTplFilter('all',this)">全部</button>
<?php foreach ($KIND_CN as $kk => $kl): ?>
              <button class="dc-tab" data-tk="<?= e($kk) ?>" style="padding:4px 12px" onclick="dcTplFilter('<?= e($kk) ?>',this)"><?= e($kl) ?></button>
<?php endforeach; ?>
            </div>
            <div id="dc-tpl-list"></div>
          </div>
        </div>
      </div>
      <!-- 🔗 跨模块文档视图 -->
      <div class="dc-view-cross" style="display:none">
        <div class="dc-panel">
          <div class="dc-panel-h">🔗 跨模块附件 <span style="flex:1"></span>
            <span style="font-size:11px;color:#6b7280">聚合各业务模块上传的文档附件，统一查阅</span></div>
          <div class="dc-panel-b">
            <div style="display:flex;gap:8px;margin-bottom:10px">
              <input id="dc-cross-q" placeholder="🔍 搜索文件名/模块…" style="flex:1;padding:7px 10px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px" onkeydown="if(event.key==='Enter')dcCrossLoad()">
              <button class="btn-b" onclick="dcCrossLoad()">搜索</button>
            </div>
            <div id="dc-cross-list"></div>
          </div>
        </div>
      </div>
<?php if ($sel): ?>
      <div data-view-entry>
      <div class="dc-breadcrumb">
        <span style="cursor:pointer;color:#185fa5" onclick="dcNavAll()">📄 所有文档</span><span style="color:#b4b2a9">›</span>
        <b><?= e($sel['code']) ?></b>
      </div>
      <div class="dc-panel">
        <div class="dc-panel-h">
          <?= e($sel['title']) ?>
          <span class="badge bd-<?= e($sel['audit_status']) ?>"><?= e($AUD_CN[$sel['audit_status']] ?? $sel['audit_status']) ?></span>
          <?php if ($sel['status'] === 'published'): ?><span class="badge bd-approved">已发布</span><?php endif; ?>
          <span class="badge" style="background:#7c3aed;color:#fff">🏷️ <?= e($sel['version']) ?></span>
          <span style="flex:1"></span>
          <button class="btn-p" onclick="dcMdOpen(<?= $sel['id'] ?>)">✏️ 编辑</button>
          <button class="btn-b" onclick="dcSummary(<?= $sel['id'] ?>,this)">🤖 AI 摘要</button>
          <?php if ($sel['audit_status'] === 'approved'): ?>
          <button class="btn-b" onclick="dcToTpl(<?= $sel['id'] ?>)">📋 转模板</button>
          <?php endif; ?>
          <button class="btn-b" onclick="dcBorrow(<?= $sel['id'] ?>)">📖 借阅</button>
          <?php if ($canArchive && $sel['status'] !== 'archived'): ?>
          <button class="btn-g" onclick="dcArchive(<?= $sel['id'] ?>)">📦 归档</button>
          <?php endif; ?>
        </div>
        <div class="dc-tabs">
          <button class="dc-tab on" data-t="detail" onclick="dcTab('detail')">📄 详情</button>
          <button class="dc-tab" data-t="audit" onclick="dcTab('audit')">📋 审核</button>
          <button class="dc-tab" data-t="borrow" onclick="dcTab('borrow')">📖 借阅</button>
          <button class="dc-tab" data-t="version" onclick="dcTab('version')">🏷️ 版本</button>
          <button class="dc-tab" data-t="rel" onclick="dcTab('rel')">🔗 关联</button>
          <button class="dc-tab" data-t="comment" onclick="dcTab('comment')">💬 点评</button>
        </div>
        <div class="dc-panel-b">
          <!-- 详情 -->
          <div class="dc-tabpane" data-t="detail">
            <div class="dc-prop">
              <div><label>文档编号</label><div class="pv"><?= e($sel['code']) ?></div></div>
              <div><label>分类</label><div class="pv"><?= e($sel['category_name']) ?></div></div>
              <div><label>版本</label><div class="pv"><b style="color:#7c3aed"><?= e($sel['version']) ?></b></div></div>
              <div><label>作者</label><div class="pv"><?= e($sel['author']) ?></div></div>
              <div><label>创建人</label><div class="pv"><?= e($sel['created_by']) ?></div></div>
              <div><label>创建时间</label><div class="pv"><?= e($sel['created_at']) ?></div></div>
              <?php if ($sel['keywords']): ?><div class="full"><label>关键词</label><div class="pv"><?= e($sel['keywords']) ?></div></div><?php endif; ?>
              <?php if ($sel['summary']): ?><div class="full"><label>摘要</label><div class="pv"><?= e($sel['summary']) ?></div></div><?php endif; ?>
<?php
              /* 文档正文：按保存格式渲染（md → mdRender；html → 原样富文本；旧数据启发式判断） */
              $dcFmt = (string) ($sel['content_format'] ?? '');
              $dcContent = (string) ($sel['content'] ?? '');
              if ($dcFmt === '') {
                  $dcFmt = (strpos($dcContent, '<p') !== false || strpos($dcContent, '<div') !== false || strpos($dcContent, '<h1') !== false || strpos($dcContent, '<h2') !== false || strpos($dcContent, '<br') !== false) ? 'html' : 'md';
              }
              ?>
              <div class="full"><label>文档正文 <span style="font-size:10.5px;color:#8a8a85" id="dc-body-flag"></span></label><div class="pv rt-view" id="dc-body" data-src="<?= e($dcContent) ?>" data-fmt="<?= e($dcFmt) ?>" style="min-height:60px;background:#fff;border-color:#EDECE7"><?= $dcFmt === 'html' ? $dcContent : '' ?></div></div>
              <div class="full" style="font-size:11px;color:#8a8a85;display:flex;gap:16px;flex-wrap:wrap">
                <span>🕐 创建：<?= e($sel['created_at']) ?></span><span>🔄 更新：<?= e($sel['updated_at']) ?></span>
                <span>🏷️ 版本：<b style="color:#7c3aed"><?= e($sel['version']) ?></b></span>
              </div>
            </div>
          </div>
          <!-- 审核 -->
          <div class="dc-tabpane" data-t="audit" style="display:none">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
              <div style="font-size:12.5px;color:#6b7280">当前审核状态：<b><?= e($AUD_CN[$sel['audit_status']] ?? $sel['audit_status']) ?></b></div>
              <button class="btn-b" style="margin-left:auto" onclick="dcReviewAi(<?= $sel['id'] ?>,this)">🤖 AI 评审助手</button>
            </div>
            <div class="ai-box" id="dc-ai-review" style="background:#F7F9FB;border:1px solid #DCE8F5;border-radius:10px;padding:12px;font-size:12px;line-height:1.8;display:none;margin-bottom:10px"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <?php if (in_array($sel['audit_status'], ['draft', 'rejected'], true) && $canReview): ?>
              <button class="btn-p" onclick="dcAudit(<?= $sel['id'] ?>,'submit')">📤 送审</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'pending' && $canReview): ?>
              <button class="btn-p" onclick="dcAudit(<?= $sel['id'] ?>,'review_ok')">✅ 复核通过</button>
              <button class="btn-r" onclick="dcAudit(<?= $sel['id'] ?>,'review_back')">↩ 复核驳回</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'reviewed' && $canFinal): ?>
              <button class="btn-p" onclick="dcAudit(<?= $sel['id'] ?>,'final_ok')">✅ 审定通过</button>
              <button class="btn-r" onclick="dcAudit(<?= $sel['id'] ?>,'final_back')">↩ 审定驳回</button>
              <?php endif; ?>
              <?php if ($sel['audit_status'] === 'draft' && $canDelete): ?>
              <button class="btn-r" onclick="dcDelete(<?= $sel['id'] ?>)">🗑 删除</button>
              <?php endif; ?>
            </div>
          </div>
          <!-- 借阅 -->
          <div class="dc-tabpane" data-t="borrow" style="display:none">
            <div id="dc-borrow-list"></div>
          </div>
          <!-- 版本 -->
          <div class="dc-tabpane" data-t="version" style="display:none">
            <div id="dc-version-list"></div>
          </div>
          <!-- 关联 -->
          <div class="dc-tabpane" data-t="rel" style="display:none">
            <div id="dc-rel-list"></div>
            <div style="margin-top:10px;display:flex;gap:6px">
              <input id="dc-rel-target" placeholder="知识ID" style="width:140px;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <input id="dc-rel-note" placeholder="备注" style="flex:1;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <button class="btn-p" onclick="dcRelAdd(<?= $sel['id'] ?>)">➕ 关联知识</button>
            </div>
          </div>
          <!-- 点评 -->
          <div class="dc-tabpane" data-t="comment" style="display:none">
            <div id="dc-comment-list"></div>
            <div style="margin-top:10px;display:flex;gap:8px">
              <input id="dc-cm-rating" type="number" min="1" max="5" value="5" style="width:60px;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <input id="dc-cm-content" placeholder="点评内容…" style="flex:1;padding:7px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px">
              <button class="btn-p" onclick="dcComment(<?= $sel['id'] ?>)">💬 提交点评</button>
            </div>
          </div>
        </div>
      </div>
<?php else: ?>
      <div class="empty" data-view-entry>← 左侧选择文档，或点「📝 新建」</div>
<?php endif; ?>
      </div>
<?php if ($sel): ?></div><?php endif; ?>
    </div>
  </div>
</div>

<script src="/assets/toast.js"></script>
<script src="/assets/js/md-editor.js?v=<?= filemtime(__DIR__.'/assets/js/md-editor.js') ?>"></script>
<script src="/assets/js/rt-enhance.js?v=<?= filemtime(__DIR__.'/assets/js/rt-enhance.js') ?>"></script>
<script>
var DC = { curId: <?= $sel ? $sel['id'] : 0 ?>, curFilter: 'all' };
var DC_ME = <?= json_encode(['can_review' => $canReview, 'can_final' => $canFinal, 'can_comment' => $canComment], JSON_UNESCAPED_UNICODE) ?>;
function dcNav(el){
  document.querySelectorAll('.dc-group .dc-tree-item').forEach(function(x){ x.classList.remove('on'); });
  el.classList.add('on');
  DC.curFilter = el.getAttribute('data-f');
  dcFilter();
}
function dcNavAll(){ var el=document.querySelector('.dc-tree-item[data-f="all"]'); if(el) dcNav(el); }
function dcToggleGroup(id){ var g=document.getElementById(id); if(!g) return; g.classList.toggle('open'); var ar=g.querySelector('.ar'); if(ar) ar.textContent=g.classList.contains('open')?'▼':'▶'; }
function dcFilter(){
  var kw=(document.getElementById('dc-skw').value||'').toLowerCase();
  var f=DC.curFilter;
  document.querySelectorAll('#dc-list .dc-item').forEach(function(it){
    var ok=true;
    if(kw && !(it.getAttribute('data-kw')||'').includes(kw)) ok=false;
    if(f==='all'){}
    else if(f.startsWith('cat:')){ if(it.getAttribute('data-cat')!==f.slice(4)) ok=false; }
    else { if(it.getAttribute('data-st')!==f) ok=false; }
    it.style.display=ok?'':'none';
  });
}
function dcPick(id){ location.href='/document-center.php?id='+id; }
function dcTab(t){
  document.querySelectorAll('.dc-tab').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-t')===t); });
  document.querySelectorAll('.dc-tabpane').forEach(function(p){ p.style.display=p.getAttribute('data-t')===t?'':'none'; });
}
/* 📝 新建文档：双模式（富文本表单 / Markdown 编辑器 v3）——2026-08-25 老路：文档编辑器强大 */
function dcNew(){
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML="<div class='db' style='width:min(1500px,96vw)'><div class='dt'>📝 新建文档 <button class='dx' id='dc-new-close'>✕</button></div>"
    +"<div style='display:flex;gap:6px;padding:8px 12px;border-bottom:1px solid #e5e7eb;background:#fafaf8'>"
    +"<button class='btn-g' id='dc-mode-rt' style='padding:5px 14px;font-size:12px'>📝 富文本表单</button>"
    +"<button class='btn-p' id='dc-mode-md' style='padding:5px 14px;font-size:12px'>✍️ Markdown 编辑器</button></div>"
    +"<div id='dc-new-rt'><iframe id='dc-new-frame' src='/form.php?f=doc-form&new=1&nav=0&bare=1' style='width:100%;height:auto;min-height:300px;border:none'></iframe></div>"
    +"<div id='dc-new-md' style='display:none;padding:12px'>"
    +"<div style='display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px'>"
    +"<input id='dc-md-title' placeholder='📌 文档标题（必填）' style='flex:2;min-width:220px;padding:7px 10px;border:1px solid #e0e0dc;border-radius:8px;font-size:13px'>"
    +"<select id='dc-md-cat' style='flex:1;min-width:140px;padding:7px;border:1px solid #e0e0dc;border-radius:8px;font-size:12.5px'><option value=''>— 文档分类 —</option></select>"
    +"</div>"
    +"<input id='dc-md-summary' placeholder='📋 摘要（可选）' style='width:100%;box-sizing:border-box;padding:6px 10px;border:1px solid #e0e0dc;border-radius:8px;font-size:12.5px;margin-bottom:8px'>"
    +"<div id='dc-md-editor'></div>"
    +"<div style='margin-top:10px;display:flex;justify-content:flex-end;gap:8px'>"
    +"<button class='btn-g' id='dc-md-cancel'>取消</button>"
    +"<button class='btn-p' id='dc-md-save'>💾 保存文档</button></div>"
    +"</div></div>";
  document.body.appendChild(dlg);
  var ifr=document.getElementById('dc-new-frame');
  function dcFit(){
    try{ var doc=ifr.contentWindow.document; var h=Math.max(doc.body.scrollHeight||0,doc.documentElement.scrollHeight||0,300); ifr.style.height=(h+2)+'px'; }catch(e){}
  }
  ifr.onload=function(){
    dcFit(); setTimeout(dcFit,120); setTimeout(dcFit,600);
    try{ if(ifr.contentWindow.location.href.indexOf('saved=1')>=0){ setTimeout(function(){ dlg.remove(); location.reload(); },300); } }catch(e){}
  };
  window.addEventListener('resize', dcFit);
  document.getElementById('dc-new-close').onclick=function(){ dlg.remove(); };
  document.getElementById('dc-mode-rt').onclick=function(){
    document.getElementById('dc-new-rt').style.display='';
    document.getElementById('dc-new-md').style.display='none';
    this.style.background='#185fa5'; this.style.color='#fff';
    document.getElementById('dc-mode-md').style.background=''; document.getElementById('dc-mode-md').style.color='';
    dcFit(); setTimeout(dcFit,300);
  };
  document.getElementById('dc-mode-md').onclick=function(){ dcMdOpen(0); };
  document.getElementById('dc-md-save').onclick=function(){ dcMdSave(); };
  document.getElementById('dc-md-cancel').onclick=function(){ var dlg=document.querySelectorAll('.se-dlg'); dlg.forEach(function(x){ x.remove(); }); if(document.getElementById('dc-new-frame')) dcNew(); else dcNew(); };
  dcMdOpen(0);
}
/* ✍️ Markdown 文档编辑（新建 id=0 / 编辑 id>0）——md-editor v3 全功能 */
var dcMdEd = null, dcMdId = 0;
function dcMdOpen(id){
  if (!document.getElementById('dc-md-editor')) { dcNew(); }
  dcMdId = id;
  var rt = document.getElementById('dc-new-rt');
  var md = document.getElementById('dc-new-md');
  if (rt) rt.style.display='none';
  if (md) md.style.display='';
  document.getElementById('dc-mode-rt').style.background=''; document.getElementById('dc-mode-rt').style.color='';
  document.getElementById('dc-mode-md').style.background='#0f6e56'; document.getElementById('dc-mode-md').style.color='#fff';
  // 分类
  var catSel = document.getElementById('dc-md-cat');
  if (catSel && catSel.options.length <= 1) {
    fetch('/api/doc/cats').then(function(r){return r.json();}).then(function(d){
      if (!d.ok || !d.cats) return;
      (d.cats || []).forEach(function(c){ catSel.appendChild(new Option(c.name, c.name)); });
    }).catch(function(){});
  }
  document.getElementById('dc-md-title').value = '';
  document.getElementById('dc-md-summary').value = '';
  var box = document.getElementById('dc-md-editor');
  if (!box) return;
  if (dcMdEd) { dcMdEd.setValue(''); dcMdEd.clearDraft(); }
  if (id > 0) {
    fetch('/api/doc/get?id='+id).then(function(r){return r.json();}).then(function(d){
      if (!d.ok || !d.doc) { toast('文档不存在'); return; }
      document.getElementById('dc-md-title').value = d.doc.title || '';
      document.getElementById('dc-md-summary').value = d.doc.summary || '';
      var cat = d.doc.category_name || '';
      if (cat) { try { catSel.value = cat; } catch(e2) {} }
      var c = d.doc.content || '';
      if (c.indexOf('<') >= 0) { toast('该文档为富文本格式，已在 Markdown 编辑器中打开源码（可编辑）'); }
      dcMdEd = mdEditor(box, { value: c, saveKey: 'mde-doc-' + id, mode: 'split', fileName: d.doc.title || '文档' });
      dcMdEd.setValue(c);
    }).catch(function(){ toast('加载失败'); });
  } else {
    dcMdEd = mdEditor(box, { value: '', saveKey: 'mde-doc-new', mode: 'split', fileName: '文档' });
  }
}
function dcMdSave(){
  if (!dcMdEd) { toast('编辑器未就绪'); return; }
  var title = document.getElementById('dc-md-title').value.trim();
  if (!title) { toast('请填写文档标题'); return; }
  var cat = document.getElementById('dc-md-cat').value || '';
  var body = { id: dcMdId, title: title, category_name: cat, summary: document.getElementById('dc-md-summary').value.trim(), content: dcMdEd.getValue(), format: 'md' };
  fetch('/api/doc/save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
    .then(function(r){ return r.json(); }).then(function(d){
      if (!d.ok) { toast(d.error || '保存失败'); return; }
      toast('✅ ' + (d.msg || '已保存'));
      dcMdEd.clearDraft();
      document.querySelectorAll('.se-dlg').forEach(function(x){ x.remove(); });
      setTimeout(function(){ location.reload(); }, 700);
    }).catch(function(){ toast('网络错误'); });
}
/* 详情正文 Markdown 渲染（content 非 HTML → mdRender + 编辑按钮） */
function dcMdRenderBody(){
  var body = document.getElementById('dc-body');
  if (!body) return;
  var src = body.getAttribute('data-src') || '';
  var fmt = body.getAttribute('data-fmt') || '';
  if (!src) { body.innerHTML = ''; return; }
  var flag = document.getElementById('dc-body-flag');
  if (fmt === 'html') {
    body.innerHTML = src;
    if (flag) flag.innerHTML = '（富文本格式）';
    return;
  }
  /* md 或未知：启发式——像 HTML 则原样，否则 mdRender */
  if (fmt !== 'md' && /<p|<div|<h[1-6]|<table|<br/i.test(src)) { body.innerHTML = src; if (flag) flag.innerHTML = '（富文本格式）'; return; }
  body.innerHTML = mdRender(src);
  mdEnhance(body);
  if (flag) flag.innerHTML = '（Markdown 渲染 · <a href="javascript:void(0)" onclick="dcMdOpen(' + DC.curId + ')" style="color:#185fa5;cursor:pointer">✏️ 编辑</a>）';
}
function dcAudit(id,action){
  var need=action==='review_back'||action==='final_back';
  var comment=need?prompt('驳回原因（必填）：',''):'';
  if(need&&!comment){ toast('必须填写意见'); return; }
  var url='/api/doc/'+(action==='submit'?'submit':(action.indexOf('review')===0?'review':'final'));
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
function dcArchive(id){
  if(!confirm('确认归档该文档？')) return;
  fetch('/api/doc/archive',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,archive:1})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 已归档'); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcDelete(id){
  if(!confirm('确认删除该草稿？')) return;
  fetch('/api/doc/delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 已删除'); setTimeout(function(){location.reload();},800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcSummary(id,btn){
  btn.disabled=true; var old=btn.textContent; btn.textContent='🤖 摘要中…';
  fetch('/api/doc/summarize',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      btn.disabled=false; btn.textContent=old;
      if(!d.ok){ toast(d.error||'摘要失败'); return; }
      var h='<b style="color:#0f6e56">🤖 AI 摘要（草案）：</b><br>'+esc(d.summary)
        +(d.keywords&&d.keywords.length?'<br><b style="color:#0f6e56">🏷️ 关键词：</b>'+d.keywords.join('、'):'')
        +(d.points&&d.points.length?'<br><b style="color:#854f0b">📌 要点：</b>'+d.points.join('；'):'')
        +'<br><span style="color:#aaa;font-size:11px">🤖 AI 只出草案，人工确认</span>';
      var box=document.createElement('div'); box.style.cssText='background:#F7F9FB;border:1px solid #DCE8F5;border-radius:10px;padding:12px;font-size:12px;line-height:1.8;margin-top:10px';
      box.innerHTML=h;
      var hd=document.querySelector('.dc-panel-h'); hd.parentNode.insertBefore(box, hd.nextSibling);
    }).catch(function(){ btn.disabled=false; btn.textContent=old; toast('网络错误'); });
}
function dcReviewAi(id,btn){
  var box=document.getElementById('dc-ai-review'); if(!box) return;
  box.style.display='block'; box.innerHTML='🤖 AI 正在评审…';
  fetch('/api/doc/review-assist',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(!d.ok){ box.innerHTML='❌ '+(d.error||'评审失败'); return; }
      var h='<b style="color:#0f6e56">📌 要点：</b>'+esc(d.summary)+'<br>';
      if(d.risks&&d.risks.length) h+='<b style="color:#a32d2d">🚨 风险：</b>'+d.risks.map(esc).join('；')+'<br>';
      if(d.suggest) h+='<b style="color:#0f6e56">✅ 建议：</b>'+esc(d.suggest)+'<br>';
      h+='<b style="color:#854f0b">💡 AI 结论：</b>'+esc(d.action)+'<br><span style="color:#aaa;font-size:11px">🤖 AI 只出草案，人工确认</span>';
      box.innerHTML=h;
    }).catch(function(){ box.innerHTML='❌ 网络错误'; });
}
function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function dcToTpl(id){
  if(!confirm('将该文档转为模板（可复用）？')) return;
  fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'from-doc',doc_id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); setTimeout(function(){ dcView('template'); dcTplLoad(); },600); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcBorrow(id){
  var days=prompt('借阅天数（默认7）：','7');
  if(days===null) return;
  var purpose=prompt('借阅用途（可选）：','');
  if(purpose===null) purpose='';
  fetch('/api/doc/borrow',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'borrow',doc_id:id,days:parseInt(days)||7,purpose:purpose})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); dcLoadDetail(id); }
      else toast(d.error||'借阅失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcLoadDetail(id){
  fetch('/api/doc/get?id='+id).then(function(r){return r.json();}).then(function(d){
    if(!d.ok) return;
    var bb=document.getElementById('dc-borrow-list');
    if(bb){
      var bs=d.borrows||[];
      bb.innerHTML=bs.length?bs.map(function(b){
        var stC={'borrowed':'bd-pending','returned':'bd-approved','overdue':'bd-rejected'}[b.status]||'bd-draft';
        var stL={'borrowed':'借阅中','returned':'已归还','overdue':'逾期'}[b.status]||b.status;
        var ret=(b.status==='borrowed')?' <button class="btn-p" style="padding:2px 8px;font-size:11px" onclick="dcReturn('+b.id+','+id+')">归还</button>':'';
        return '<div class="dc-borrow-item"><span class="badge '+stC+'">'+stL+'</span> '+b.borrower+' ｜ '+b.borrow_date+' ~ '+(b.due_date||'')+' ｜ 用途：'+(b.purpose||'-')+ret+'</div>';
      }).join(''):'<div class="empty">暂无借阅记录</div>';
    }
    var vb=document.getElementById('dc-version-list');
    if(vb){
      var vs=d.vers||[];
      vb.innerHTML=vs.length?vs.map(function(v){
        return '<div class="dc-row"><b style="color:#7c3aed">'+v.version+'</b> '+(v.note||'')+' — '+v.created_name+' @ '+(v.created_at||'').slice(0,16)+'</div>';
      }).join(''):'<div class="empty">暂无版本记录</div>';
    }
    var rb=document.getElementById('dc-rel-list');
    if(rb){
      var rs=d.rels||[];
      rb.innerHTML=rs.length?rs.map(function(x){
        return '<div class="dc-row">🔗 '+x.rel_type+' → '+x.target_label+'（'+x.target_code+'）'+(x.note?' ｜ '+x.note:'')+'</div>';
      }).join(''):'<div class="empty">暂无关联</div>';
    }
    var cb=document.getElementById('dc-comment-list');
    if(cb){
      var cs=d.cmts||[];
      cb.innerHTML=cs.length?cs.map(function(c){
        return '<div class="dc-row"><b>'+c.created_name+'</b> ⭐'+c.rating+' '+c.content+'</div>';
      }).join(''):'<div class="empty">暂无点评</div>';
    }
  }).catch(function(){});
}
function dcReturn(bid,docId){
  fetch('/api/doc/borrow',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'return',id:bid})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 已归还'); dcLoadDetail(docId); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcRelAdd(id){
  var target=parseInt(document.getElementById('dc-rel-target').value)||0;
  var note=document.getElementById('dc-rel-note').value.trim();
  if(!target){ toast('请输入知识ID'); return; }
  fetch('/api/doc/relation',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'add',entry_id:id,rel_type:'knowledge',target_id:target,note:note})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 关联成功'); dcLoadDetail(id); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcComment(id){
  var rating=parseInt(document.getElementById('dc-cm-rating').value)||5;
  var content=document.getElementById('dc-cm-content').value.trim();
  if(content.length<2){ toast('点评至少2字'); return; }
  fetch('/api/doc/comment',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,rating:rating,content:content})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ 点评成功'); dcLoadDetail(id); document.getElementById('dc-cm-content').value=''; }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcLoadStats(){
  fetch('/api/doc/stats').then(function(r){return r.json();}).then(function(d){
    if(!d.ok) return;
    var s=d.stats||{};
    var html='<div class="dc-stat"><div class="n">'+s.total+'</div><div class="l">📄 文档总数</div></div>'
      +'<div class="dc-stat"><div class="n">'+s.published+'</div><div class="l">✅ 已发布</div></div>'
      +'<div class="dc-stat"><div class="n">'+s.todo+'</div><div class="l">⏳ 待复核/审定</div></div>'
      +'<div class="dc-stat"><div class="n">'+s.borrow+'</div><div class="l">📖 在借</div></div>';
    document.getElementById('dc-stats').innerHTML=html;
  }).catch(function(){});
}
dcLoadStats();
dcMdRenderBody();
<?php if ($sel): ?>dcLoadDetail(<?= $sel['id'] ?>);<?php endif; ?>
/* 📋 视图切换：文档台账 / 模板管理 / 跨模块文档 */
var DC_VIEW='entry', DC_TK='all';
function dcView(v){
  DC_VIEW=v;
  document.querySelectorAll('.dc-views .dc-tab').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-v')===v); });
  document.querySelectorAll('[data-view-entry]').forEach(function(x){ x.style.display = v==='entry' ? '' : 'none'; });
  document.querySelectorAll('.dc-view-template').forEach(function(x){ x.style.display = v==='template' ? '' : 'none'; });
  document.querySelectorAll('.dc-view-cross').forEach(function(x){ x.style.display = v==='cross' ? '' : 'none'; });
  if(v==='template') dcTplLoad();
  if(v==='cross') dcCrossLoad();
}
/* 📋 模板管理 */
function dcTplFilter(k,el){
  DC_TK=k;
  document.querySelectorAll('.dc-tab[data-tk]').forEach(function(x){ x.classList.toggle('on', x.getAttribute('data-tk')===k); });
  dcTplLoad();
}
function dcTplLoad(){
  fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'list'})})
    .then(function(r){return r.json();}).then(function(d){
      var box=document.getElementById('dc-tpl-list'); if(!box) return;
      var rows=(d.tpls||[]).filter(function(t){ return DC_TK==='all' || (t.category_name||'').includes(DC_TK); });
      if(!rows.length){ box.innerHTML='<div class="empty">暂无模板</div>'; return; }
      box.innerHTML=rows.map(function(t){
        var stCn={'draft':'草稿','pending':'待复核','reviewed':'待审定','approved':'已审定','rejected':'已驳回'}[t.audit_status]||t.audit_status;
        var stCls={'draft':'bd-draft','pending':'bd-pending','reviewed':'bd-reviewed','approved':'bd-approved','rejected':'bd-rejected'}[t.audit_status]||'bd-draft';
        var acts='';
        acts+='<button class="btn-b" style="padding:3px 10px;font-size:11px" onclick="dcTplView('+t.id+')">👁 查看</button>';
        if(t.audit_status==='approved') acts+=' <button class="btn-p" style="padding:3px 10px;font-size:11px" onclick="dcTplUse('+t.id+')">📄 使用模板</button>';
        if(t.audit_status==='draft'||t.audit_status==='rejected') acts+=' <button class="btn-b" style="padding:3px 10px;font-size:11px" onclick="dcTplAct(\'submit\','+t.id+')">📤 送审</button>';
        if(t.audit_status==='pending') acts+=' <button class="btn-p" style="padding:3px 10px;font-size:11px" onclick="dcTplAct(\'final\','+t.id+',1)">✅ 通过</button> <button class="btn-r" style="padding:3px 10px;font-size:11px" onclick="dcTplAct(\'final\','+t.id+',0)">✕ 驳回</button>';
        return '<div class="dc-row" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 12px">'
          +'<b>'+esc(t.name)+'</b> <span class="badge '+stCls+'">'+stCn+'</span>'
          +'<span class="badge" style="background:#7c3aed;color:#fff">🏷️ '+esc(t.version)+'</span>'
          +'<span style="font-size:11px;color:#6b7280">'+esc(t.code)+' ｜ 使用 '+t.usage_count+' 次 ｜ '+esc(t.category_name||'')+'</span>'
          +'<span style="margin-left:auto;display:flex;gap:6px">'+acts+'</span></div>';
      }).join('');
    }).catch(function(){});
}
function dcTplView(id){
  fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'get',id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(!d.ok||!d.tpl){ toast('模板不存在'); return; }
      var t=d.tpl;
      var stCn={'draft':'草稿','pending':'待复核','reviewed':'待审定','approved':'已审定','rejected':'已驳回'}[t.audit_status]||t.audit_status;
      var stCls={'draft':'bd-draft','pending':'bd-pending','reviewed':'bd-reviewed','approved':'bd-approved','rejected':'bd-rejected'}[t.audit_status]||'bd-draft';
      var chaps=[]; try{ chaps=JSON.parse(t.structure||'[]')||[]; }catch(e2){}
      var chapHtml=chaps.length?chaps.map(function(c){
        var tagCls=c.tag==='必填'?'background:#fdeaea;color:#a32d2d':(c.tag==='建议'?'background:#fdf3e3;color:#8a6116':'background:#f1efe8;color:#6b7280');
        return '<div style="display:flex;gap:8px;padding:6px 8px;border:1px solid #eee;border-radius:6px;margin-bottom:4px;align-items:center">'
          +'<b style="color:#7c3aed;min-width:24px">'+esc(c.num||'')+'</b>'
          +'<span style="flex:1"><b>'+esc(c.title||'')+'</b>'+(c.desc?' <span style="font-size:11px;color:#888">'+esc(c.desc)+'</span>':'')+'</span>'
          +'<span style="font-size:10.5px;padding:1px 8px;border-radius:8px;'+tagCls+'">'+esc(c.tag||'')+'</span></div>';
      }).join(''):'<div style="color:#aaa;font-size:12px">暂无章节</div>';
      var dlg=document.createElement('div'); dlg.className='se-dlg on';
      dlg.innerHTML="<div class='db' style='width:min(780px,94vw);max-height:88vh'><div class='dt'>📋 "+esc(t.name)+" <span class='badge' style='background:#7c3aed;color:#fff'>"+esc(t.version)+"</span> <span class='badge "+stCls+"'>"+stCn+"</span> <button class='dx' id='dc-tplv-close'>✕</button></div>"
        +"<div style='font-size:12px;color:#6b7280;margin-bottom:8px'>"+esc(t.code)+" ｜ 累计使用 "+t.usage_count+" 次 ｜ "+esc(t.category_name||'')+(t.biz?' ｜ 🔌 绑定业务表单':'')+"</div>"
        +((t.summary)?'<div style="font-size:12.5px;color:#555;margin-bottom:8px"><b>说明：</b>'+esc(t.summary)+'</div>':'')
        +"<div style='margin-bottom:8px'><b style='font-size:12px'>📋 模板结构（章节）</b>"+chapHtml+"</div>"
        +"<div class='rt-view' style='border:1px solid #e5e7eb;border-radius:8px;padding:12px;max-height:40vh;overflow-y:auto'>"+t.content+"</div>"
        +"<div style='margin-top:12px;display:flex;justify-content:flex-end;gap:8px'>"
        +"<button class='btn-g' id='dc-tplv-cancel'>关闭</button>"
        +((t.audit_status==='draft'||t.audit_status==='rejected')?"<button class='btn-b' id='dc-tplv-edit'>✏️ 编辑</button>":'')
        +((t.audit_status==='approved')?"<button class='btn-p' id='dc-tplv-use'>📄 使用模板</button>":'')
        +"<button class='btn-g' id='dc-tplv-dup'>📋 复制模板</button>"
        +"</div></div>";
      document.body.appendChild(dlg);
      document.getElementById('dc-tplv-close').onclick=function(){ dlg.remove(); };
      document.getElementById('dc-tplv-cancel').onclick=function(){ dlg.remove(); };
      var eb=document.getElementById('dc-tplv-edit');
      if(eb) eb.onclick=function(){ dlg.remove(); dcTplEdit(t.id); };
      var ub=document.getElementById('dc-tplv-use');
      if(ub) ub.onclick=function(){ dlg.remove(); dcTplUse(t.id); };
      var dp=document.getElementById('dc-tplv-dup');
      if(dp) dp.onclick=function(){
        fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'duplicate',id:t.id})})
          .then(function(r){return r.json();}).then(function(d){
            if(d.ok){ toast('✅ '+d.msg); dlg.remove(); dcTplLoad(); }
            else toast(d.error||'复制失败');
          }).catch(function(){ toast('网络错误'); });
      };
    }).catch(function(){ toast('网络错误'); });
}
function dcTplUse(id){
  if(!confirm('基于该模板创建新文档草稿？')) return;
  fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'use',id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); dcView('entry'); setTimeout(function(){ location.href='/document-center.php?id='+d.id; },800); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcTplAct(act,id,pass){
  var op='';
  if(act==='final'&&!pass){ op=prompt('驳回原因（必填）：',''); if(!op){ toast('必须填写意见'); return; } }
  fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:act,id:id,pass:pass||0,opinion:op})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ toast('✅ '+d.msg); dcTplLoad(); }
      else toast(d.error||'失败');
    }).catch(function(){ toast('网络错误'); });
}
function dcTplNew(){
  dcTplEdit(0);
}
/* 📋 模板编辑器（对齐 plmsys：左栏 名称/业务场景/分类/版本/说明/章节结构 + 右栏 富文本内容） */
function dcTplEdit(id){
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML="<div class='db' style='width:min(1550px,96vw);max-height:90vh'><div class='dt'>"+(id?'✏️ 编辑模板':'➕ 新建模板')+" <button class='btn-b' style='padding:2px 10px;font-size:11px;margin-left:auto' onclick='dcTplAiFill()'>🤖 AI 生成</button> <button class='dx' id='dc-te-close'>✕</button></div>"
    +"<div style='display:grid;grid-template-columns:400px 1fr;gap:14px'>"
    +"<div style='border-right:1px solid #eee;padding-right:10px'>"
    +"<label style='font-size:11px;color:#6b7280'>模板名称 <b style='color:#a32d2d'>*</b></label><input id='dc-te-name' class='se-inp' style='margin-bottom:8px'>"
    +"<label style='font-size:11px;color:#6b7280'>业务场景</label><select id='dc-te-biz' class='se-inp' style='margin-bottom:8px'>"
    +"<option value=''>通用文档（不绑定业务表单）</option>"
    +"<option value='clue-form'>研发线索表单</option><option value='proj-form'>研发项目表单</option>"
    +"<option value='kb-form'>研发知识表单</option><option value='doc-form'>研发文档表单</option></select>"
    +"<label style='font-size:11px;color:#6b7280'>模板分类 <b style='color:#a32d2d'>*</b></label><select id='dc-te-cat' class='se-inp' style='margin-bottom:8px'>"
    +"<option value='0'>— 请选择分类 —</option>"
<?php foreach ($catTree as $kind => $t): ?>
    +"<optgroup label='<?= e($KIND_CN[$kind] ?? $kind) ?>'>"
<?php foreach ($t['subs'] as $sub): ?>
    +"<option value='<?= (int) $sub['id'] ?>' data-cat='<?= e($sub['name']) ?>'><?= e($sub['name']) ?></option>"
<?php endforeach; ?>
    +"</optgroup>"
<?php endforeach; ?>
    +"</select>"
    +"<label style='font-size:11px;color:#6b7280'>版本</label><input id='dc-te-ver' class='se-inp' value='v1.0' style='margin-bottom:8px'>"
    +"<label style='font-size:11px;color:#6b7280'>模板说明</label><input id='dc-te-summary' class='se-inp' style='margin-bottom:8px'>"
    +"<label style='font-size:11px;color:#6b7280'>模板结构（章节）</label>"
    +"<div id='dc-te-chaps' style='margin-bottom:6px'></div>"
    +"<button class='btn-b' style='width:100%;padding:4px;font-size:11px' onclick='dcChapAdd()'>＋ 添加章节</button>"
    +"</div>"
    +"<div>"
    +"<div style='display:flex;gap:6px;margin-bottom:6px;align-items:center'><span style='font-size:11px;color:#8a6116;background:#FAEEDA;border-radius:8px;padding:6px 10px;flex:1'>💡 模板内容支持<b>富文本 / Markdown</b> 双模式；用 <b>{{字段名}}</b> 占位——使用模板建文档时自动替换</span>"
    +"<select id='dc-te-fieldpick' style='padding:5px;border:1px solid #e5e5e5;border-radius:8px;font-size:11px' onchange='dcInsertField(this)'><option value=''>📌 插入字段…</option></select></div>"
    +"<div style='display:flex;gap:6px;margin-bottom:6px'><button type='button' id='dc-te-mode-rt' class='btn-p' style='padding:4px 12px;font-size:11.5px'>📝 富文本</button><button type='button' id='dc-te-mode-md' class='btn-g' style='padding:4px 12px;font-size:11.5px'>✍️ Markdown</button></div>"
    +"<div id='dc-te-rt' class='rt-box'><div class='rt-bar'>"
    +"<span class='rt-b' data-cmd='bold'><b>B</b></span><span class='rt-b' data-cmd='italic'><i>I</i></span><span class='rt-b' data-cmd='underline'><u>U</u></span><span class='rt-sep'></span>"
    +"<span class='rt-b' data-block='h2'>H2</span><span class='rt-b' data-block='h3'>H3</span><span class='rt-b' data-block='p'>正文</span><span class='rt-sep'></span>"
    +"<span class='rt-b' data-cmd='insertUnorderedList'>• 列表</span><span class='rt-b' data-cmd='insertOrderedList'>1. 列表</span><span class='rt-sep'></span>"
    +"<span class='rt-b' data-cmd='justifyLeft'>左</span><span class='rt-b' data-cmd='justifyCenter'>中</span><span class='rt-sep'></span>"
    +"<span class='rt-b' data-fn='table'>⊞ 表格</span><span class='rt-b' data-fn='hr'>─</span>"
    +"</div><div id='dc-te-editor' class='rt-editor' contenteditable='true' style='min-height:460px;padding:14px 16px;background:#fff'>请输入模板正文…</div></div>"
    +"<div id='dc-te-md' style='display:none'><div id='dc-te-md-box'></div></div>"
    +"</div></div>"
    +"<div style='margin-top:12px;display:flex;justify-content:flex-end;gap:8px'>"
    +"<button class='btn-g' id='dc-te-cancel'>取消</button>"
    +"<button class='btn-p' id='dc-te-save'>💾 保存模板</button></div></div>";
  document.body.appendChild(dlg);
  document.getElementById('dc-te-close').onclick=function(){ dlg.remove(); };
  document.getElementById('dc-te-cancel').onclick=function(){ dlg.remove(); };
  var dcTeMdEd=null, dcTeMode='rt';
  function dcTeSwitch(mode){
    dcTeMode=mode;
    document.getElementById('dc-te-rt').style.display=mode==='rt'?'':'none';
    document.getElementById('dc-te-md').style.display=mode==='md'?'':'none';
    document.getElementById('dc-te-mode-rt').style.background=mode==='rt'?'#0f6e56':''; document.getElementById('dc-te-mode-rt').style.color=mode==='rt'?'#fff':'';
    document.getElementById('dc-te-mode-md').style.background=mode==='md'?'#0f6e56':''; document.getElementById('dc-te-mode-md').style.color=mode==='md'?'#fff':'';
    if(mode==='md'){
      var box=document.getElementById('dc-te-md-box');
      if(!dcTeMdEd){
        var rt=document.getElementById('dc-te-editor');
        dcTeMdEd=mdEditor(box,{value:'',saveKey:'mde-tpl-'+(editId||'new'),mode:'split',fileName:'模板'});
        dcTeMdEd.setValue(rt.innerHTML);
      }
      dcTeMdEd.focus();
    }
  }
  document.getElementById('dc-te-mode-rt').onclick=function(){ dcTeSwitch('rt'); };
  document.getElementById('dc-te-mode-md').onclick=function(){ dcTeSwitch('md'); };
  dcChapDragInit();
  document.getElementById('dc-te-biz').addEventListener('change', function(){ dcLoadFields(this.value); });
  // 富文本工具栏（复用 rt 事件委托）
  dlg.querySelectorAll('.rt-b').forEach(function(b){
    b.addEventListener('click', function(){
      var ed=document.getElementById('dc-te-editor'); ed.focus();
      var cmd=b.getAttribute('data-cmd'), block=b.getAttribute('data-block'), fn=b.getAttribute('data-fn');
      if(cmd) document.execCommand(cmd);
      else if(block) document.execCommand('formatBlock', false, block==='p'?'p':block);
      else if(fn==='table'){ document.execCommand('insertHTML', false, '<table><tr><td>内容</td><td>内容</td></tr><tr><td>内容</td><td>内容</td></tr></table><p><br></p>'); }
      else if(fn==='hr'){ document.execCommand('insertHTML', false, '<hr>'); }
    });
  });
  // 编辑模式：加载模板
  var editId=id, catCache={};
  if(id){
    fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({act:'get',id:id})})
      .then(function(r){return r.json();}).then(function(d){
        if(!d.ok||!d.tpl){ toast('模板不存在'); return; }
        var t=d.tpl;
        document.getElementById('dc-te-name').value=t.name||'';
        document.getElementById('dc-te-summary').value=t.summary||'';
        document.getElementById('dc-te-ver').value=t.version||'v1.0';
        document.getElementById('dc-te-biz').value=t.biz||'';
        document.getElementById('dc-te-editor').innerHTML=t.content||'';
        if(t.biz) dcLoadFields(t.biz);
        var arr=[]; try{ arr=JSON.parse(t.structure||'[]')||[]; }catch(e2){}
        if(!arr.length) arr=[{num:'1',title:'正文',tag:'必填',desc:''}];
        arr.forEach(function(c){ dcChapAdd(c); });
        // 选中分类
        var cats=[...document.querySelectorAll('#dc-te-cat option')];
        cats.forEach(function(o){ if(o.getAttribute('data-cat')===t.category_name){ o.selected=true; } });
      }).catch(function(){});
  } else {
    dcChapAdd({num:'1',title:'',tag:'必填',desc:''});
  }
  document.getElementById('dc-te-save').onclick=function(){
    var name=document.getElementById('dc-te-name').value.trim();
    if(!name){ toast('请填写模板名称'); return; }
    var catSel=document.getElementById('dc-te-cat');
    var catId=parseInt(catSel.value)||0;
    var catName=catSel.selectedOptions[0]?catSel.selectedOptions[0].getAttribute('data-cat')||'':'';
    var rows=[...document.querySelectorAll('#dc-te-chaps .dc-chap-row')];
    var arr=rows.map(function(r){
      return {num:r.querySelector('.dc-cnum').value,title:r.querySelector('.dc-ctitle').value,tag:r.querySelector('.dc-ctag').value,desc:r.querySelector('.dc-cdesc').value};
    });
    var data={
      act:'create', id:editId||0, name:name,
      biz:document.getElementById('dc-te-biz').value,
      category_id:catId, category_name:catName,
      version:document.getElementById('dc-te-ver').value||'v1.0',
      summary:document.getElementById('dc-te-summary').value,
      structure:JSON.stringify(arr),
      content: dcTeMode==='md' ? dcTeMdEd.getValue() : document.getElementById('dc-te-editor').innerHTML
    };
    fetch('/api/doc/template',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ toast('✅ '+d.msg); dlg.remove(); dcTplLoad(); }
        else toast(d.error||'保存失败');
      }).catch(function(){ toast('网络错误'); });
  };
}
/* 🤖 AI 模板生成（超越 2026-08-21：一句话需求 → 模板草案） */
function dcTplAi(){
  var demand=prompt('描述你需要的模板（如：生成研发立项书模板，含背景/目标/投入/风险）：','');
  if(!demand) return;
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML="<div class='db' style='width:min(480px,90vw)'><div class='dt'>🤖 AI 生成模板 <button class='dx' id='dc-ai-close'>✕</button></div>"
    +"<div style='text-align:center;padding:20px'><div style='font-size:30px'>🤖</div><div style='font-size:13px;color:#6b7280;margin-top:8px'>AI 正在设计模板，请稍候…</div></div></div>";
  document.body.appendChild(dlg);
  document.getElementById('dc-ai-close').onclick=function(){ dlg.remove(); };
  fetch('/api/doc/tpl-generate',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({demand:demand})})
    .then(function(r){return r.json();}).then(function(d){
      dlg.remove();
      if(!d.ok){ toast(d.error||'生成失败'); return; }
      // 填入编辑器
      dcTplEdit(0);
      setTimeout(function(){
        document.getElementById('dc-te-name').value=d.name||'';
        document.getElementById('dc-te-summary').value=d.summary||'';
        document.getElementById('dc-te-editor').innerHTML=d.content||'';
        var chaps=d.structure||[];
        document.getElementById('dc-te-chaps').innerHTML='';
        if(!chaps.length) chaps=[{num:'1',title:'正文',tag:'必填',desc:''}];
        chaps.forEach(function(c){ dcChapAdd(c); });
        toast('🤖 AI 已生成模板草案，请确认后保存');
      },300);
    }).catch(function(){ dlg.remove(); toast('网络错误'); });
}
/* 编辑器内 AI 生成（当前弹层直接填充） */
function dcTplAiFill(){
  var demand=prompt('描述你需要的模板：','');
  if(!demand) return;
  var ed=document.getElementById('dc-te-editor');
  if(!ed){ toast('请先打开模板编辑器'); return; }
  ed.innerHTML='🤖 AI 正在设计…';
  fetch('/api/doc/tpl-generate',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({demand:demand})})
    .then(function(r){return r.json();}).then(function(d){
      if(!d.ok){ toast(d.error||'生成失败'); return; }
      var nm=document.getElementById('dc-te-name'); if(nm) nm.value=d.name||nm.value;
      var sm=document.getElementById('dc-te-summary'); if(sm) sm.value=d.summary||sm.value;
      ed.innerHTML=d.content||'';
      var chaps=d.structure||[];
      document.getElementById('dc-te-chaps').innerHTML='';
      if(!chaps.length) chaps=[{num:'1',title:'正文',tag:'必填',desc:''}];
      chaps.forEach(function(c){ dcChapAdd(c); });
      toast('🤖 AI 已生成模板草案，请确认后保存');
    }).catch(function(){ toast('网络错误'); });
}
/* 章节拖拽排序（超越 2026-08-21） */
function dcChapDragInit(){
  var box=document.getElementById('dc-te-chaps'); if(!box) return;
  box.addEventListener('dragstart', function(ev){
    var row=ev.target.closest('.dc-chap-row'); if(!row) return;
    ev.dataTransfer.setData('text/plain', ''); row.style.opacity='0.4';
  });
  box.addEventListener('dragover', function(ev){ ev.preventDefault(); });
  box.addEventListener('drop', function(ev){
    ev.preventDefault();
    var row=ev.target.closest('.dc-chap-row'); if(!row) return;
    var all=[...box.querySelectorAll('.dc-chap-row')];
    var dragIdx=all.findIndex(function(r){ return r.style.opacity==='0.4'; });
    all.forEach(function(r){ r.style.opacity=''; });
    if(dragIdx<0) return;
    var dropIdx=all.indexOf(row);
    if(dragIdx===dropIdx) return;
    var dragEl=all[dragIdx];
    if(dragIdx<dropIdx){ box.insertBefore(dragEl, row.nextSibling); }
    else { box.insertBefore(dragEl, row); }
    // 重排序号
    [...box.querySelectorAll('.dc-chap-row')].forEach(function(r,i){ r.querySelector('.dc-cnum').value=String(i+1); });
  });
}
/* 📌 插入字段（超越 2026-08-21：模板正文 {{字段}} 占位套打） */
function dcLoadFields(biz){
  var sel=document.getElementById('dc-te-fieldpick'); if(!sel) return;
  sel.innerHTML='<option value="">📌 插入字段…</option>';
  if(!biz){ return; }
  var entityMap={ 'clue-form':'clue','proj-form':'plm_project','kb-form':'kb_entry','doc-form':'doc_entry' };
  var entity=entityMap[biz]||'';
  if(!entity){ return; }
  fetch('/api/entities?entity='+entity).then(function(r){return r.json();}).then(function(d){
    var fields=(d.detail&&(d.detail.fields||d.detail.field_meta))||[];
    fields.forEach(function(f){
      var fn=f.field||f.name; if(!fn) return;
      var op=document.createElement('option'); op.value=fn;
      op.textContent='{{'+fn+'}}'+(f.label?' '+f.label:'');
      sel.appendChild(op);
    });
  }).catch(function(){});
}
function dcInsertField(sel){
  var ed=document.getElementById('dc-te-editor'); if(!ed||!sel.value) return;
  ed.focus();
  var txt='{{'+sel.value+'}}';
  document.execCommand('insertText', false, txt);
  sel.value='';
}
/* 章节行 */
function dcChapAdd(c){
  c=c||{num:'',title:'',tag:'必填',desc:''};
  var box=document.getElementById('dc-te-chaps'); if(!box) return;
  var row=document.createElement('div'); row.className='dc-chap-row'; row.setAttribute('draggable','true');
  row.style.cssText='display:grid;grid-template-columns:36px 1fr 70px 1fr 24px;gap:4px;margin-bottom:4px;align-items:center';
  row.innerHTML='<input class="dc-cnum se-inp" style="padding:4px" placeholder="序号" value="'+esc(c.num)+'">'
    +'<input class="dc-ctitle se-inp" style="padding:4px" placeholder="章节标题" value="'+esc(c.title)+'">'
    +'<select class="dc-ctag se-inp" style="padding:4px"><option value="必填">必填</option><option value="建议">建议</option><option value="选填">选填</option></select>'
    +'<input class="dc-cdesc se-inp" style="padding:4px" placeholder="说明" value="'+esc(c.desc)+'">'
    +'<span class="dc-chap-del" style="color:#a32d2d;cursor:pointer;text-align:center" title="删除">×</span>';
  row.querySelector('.dc-ctag').value=c.tag||'必填';
  row.querySelector('.dc-chap-del').onclick=function(){ row.remove(); };
  box.appendChild(row);
}
/* 🔗 跨模块文档 */
function dcCrossLoad(){
  var q=document.getElementById('dc-cross-q')?(document.getElementById('dc-cross-q').value.trim()):'';
  fetch('/api/doc/cross?q='+encodeURIComponent(q)).then(function(r){return r.json();}).then(function(d){
    var box=document.getElementById('dc-cross-list'); if(!box) return;
    var rows=d.rows||[];
    if(!rows.length){ box.innerHTML='<div class="empty">未检索到其他模块的文档附件</div>'; return; }
    box.innerHTML='<div style="font-size:11px;color:#6b7280;margin-bottom:8px">共 '+rows.length+' 个附件（来自 '+new Set(rows.map(x=>x.src_label)).size+' 个模块）</div>'
      +rows.map(function(x){
        var ico=x.source==='camera'?'📷':(x.source==='scan'?'🔳':'📎');
        return '<div class="dc-row" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 10px">'
          +'<span class="badge bd-approved">'+esc(x.src_label)+'</span>'
          +'<span>'+ico+' '+esc(x.file_name)+'</span>'
          +(x.scan_code?'<span style="font-size:11px;color:#6b7280">🔳 '+esc(x.scan_code)+'</span>':'')
          +'<span style="margin-left:auto;font-size:11px;color:#6b7280">'+esc(x.created_name||'')+' @ '+(x.created_at||'').slice(0,10)+'</span></div>';
      }).join('');
  }).catch(function(){ box.innerHTML='<div class="empty">加载失败</div>'; });
}
</script>
</body>
</html>
