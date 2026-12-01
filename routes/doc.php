<?php
/* ---------------- 📄 研发文档中心 API（智味 2026-08-21 · 迁移 plmsys 文档管理 + 超越）
   文档（entity=doc_entry）：audit_status=draft→pending→reviewed→approved/rejected，status=draft/published/archived
   能力：CRUD / 送审 / 复核 / 审定 / 版本 / 借阅 / 关联 / 点评 / 附件 / 模板 / 跨模块聚合 / 转知识库
   权限：document:view/create/edit/delete/review/final/comment/convert/archive/export + borrow
   行权限：Perm::scopeSql('doc_entry') ---------------- */
require_once __DIR__ . '/../core/Perm.php';
require_once __DIR__ . '/../core/KbService.php';

function dc_me() { return currentUser(); }
function dc_code(): string {
    $y = date('Y');
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT COUNT(*) FROM generic_records WHERE entity='doc_entry' AND data_json LIKE ?");
    $st->execute(['%"code":"DOC-' . $y . '-%']);
    return 'DOC-' . $y . '-' . str_pad((string) ((int) $st->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
}
function dc_trace($pdo, $refId, $step, $result, $opinion = '', $me = null): void {
    $pdo->prepare("INSERT INTO doc_trace (biz,ref_id,step,result,opinion,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?,?)")
        ->execute([$refId, $step, $result, $opinion, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? '用户'), date('Y-m-d H:i:s')]);
}
function dc_entry_full($pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM generic_records WHERE id=? AND entity='doc_entry'");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $d['id'] = (int) $r['id']; $d['created_by'] = (string) $r['created_by'];
    return $d;
}

/* ---------- 列表 ---------- */
if ($path === '/api/doc/list' && $method === 'GET') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $rowW = Perm::scopeSql('doc_entry', $me);
    $where = "entity='doc_entry'" . ($rowW[0] !== '' ? ' AND ' . $rowW[0] : '');
    $params = $rowW[1];
    $catId = (int) ($_GET['cat'] ?? 0); $aud = (string) ($_GET['aud'] ?? ''); $q = trim((string) ($_GET['q'] ?? ''));
    if ($aud !== '') { $where .= " AND json_extract(data_json,'$.audit_status')=?"; $params[] = $aud; }
    if ($q !== '') { $where .= " AND data_json LIKE ?"; $params[] = '%' . $q . '%'; }
    $st = $pdo->prepare("SELECT id, data_json, created_by, created_at FROM generic_records WHERE " . $where . " ORDER BY id DESC LIMIT 300");
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $borrowSt = $pdo->prepare("SELECT COUNT(*) FROM doc_borrow WHERE doc_id=? AND status='borrowed' AND deleted_at IS NULL"); $borrowSt->execute([(int) $r['id']]);
        $attSt = $pdo->prepare("SELECT COUNT(*) FROM doc_attachment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL"); $attSt->execute([(int) $r['id']]);
        $rows[] = [
            'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'title' => (string) ($d['title'] ?? ''),
            'category_name' => (string) ($d['category_name'] ?? ''), 'author' => (string) ($d['author'] ?? ''),
            'keywords' => (string) ($d['keywords'] ?? ''), 'version' => (string) ($d['version'] ?? 'v1.0'),
            'audit_status' => (string) ($d['audit_status'] ?? 'draft'), 'status' => (string) ($d['status'] ?? 'draft'),
            'borrow_cnt' => (int) $borrowSt->fetchColumn(), 'att_cnt' => (int) $attSt->fetchColumn(),
            'created_by' => (string) $r['created_by'], 'created_at' => (string) $r['created_at'],
        ];
    }
    json_out(['ok' => true, 'docs' => $rows]);
}

/* ---------- 详情 ---------- */
if ($path === '/api/doc/get' && $method === 'GET') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $pdo = Database::pdo();
    $d = dc_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '文档不存在']); }
    // 版本
    $vers = [];
    $vst = $pdo->prepare("SELECT version, note, created_name, created_at FROM doc_version WHERE ref_type='entry' AND ref_id=? ORDER BY id DESC"); $vst->execute([$id]);
    foreach ($vst->fetchAll(PDO::FETCH_ASSOC) as $v) $vers[] = $v;
    // 借阅
    $borrows = [];
    $bst = $pdo->prepare("SELECT * FROM doc_borrow WHERE doc_id=? AND deleted_at IS NULL ORDER BY id DESC"); $bst->execute([$id]);
    foreach ($bst->fetchAll(PDO::FETCH_ASSOC) as $b) $borrows[] = $b;
    // 关联
    $rels = [];
    $rst = $pdo->prepare("SELECT * FROM doc_relation WHERE entry_id=? AND deleted_at IS NULL"); $rst->execute([$id]);
    foreach ($rst->fetchAll(PDO::FETCH_ASSOC) as $r) $rels[] = $r;
    // 附件
    $atts = [];
    $ast = $pdo->prepare("SELECT * FROM doc_attachment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL ORDER BY id DESC"); $ast->execute([$id]);
    foreach ($ast->fetchAll(PDO::FETCH_ASSOC) as $a) $atts[] = $a;
    // 点评
    $cmts = [];
    $cst = $pdo->prepare("SELECT * FROM doc_comment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL ORDER BY id DESC"); $cst->execute([$id]);
    foreach ($cst->fetchAll(PDO::FETCH_ASSOC) as $c) $cmts[] = $c;
    // 流转
    $traces = [];
    $tst = $pdo->prepare("SELECT * FROM doc_trace WHERE biz='entry' AND ref_id=? ORDER BY id"); $tst->execute([$id]);
    foreach ($tst->fetchAll(PDO::FETCH_ASSOC) as $t) $traces[] = $t;
    json_out(['ok' => true, 'doc' => $d, 'vers' => $vers, 'borrows' => $borrows, 'rels' => $rels, 'atts' => $atts, 'cmts' => $cmts, 'traces' => $traces]);
}

/* ---------- 新建/编辑（form.php doc-form 保存走这里做版本） ---------- */
if ($path === '/api/doc/save' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0);
    $title = trim((string) ($in['title'] ?? '')); $category_name = trim((string) ($in['category_name'] ?? ''));
    $author = trim((string) ($in['author'] ?? ($me['name'] ?? $me['username'] ?? ''))); $source = trim((string) ($in['source'] ?? '内部'));
    $keywords = trim((string) ($in['keywords'] ?? '')); $summary = (string) ($in['summary'] ?? ''); $content = (string) ($in['content'] ?? '');
    $format = (string) ($in['format'] ?? '');
    if ($format === '') { $format = (strpos($content, '<p') !== false || strpos($content, '<div') !== false || strpos($content, '<h1') !== false || strpos($content, '<h2') !== false || strpos($content, '<br') !== false) ? 'html' : 'md'; }
    if ($title === '') { json_out(['ok' => false, 'error' => '标题必填']); }
    if (!Perm::can('doc_entry', $id > 0 ? 'edit' : 'create', $me)) { json_out(['ok' => false, 'error' => '无权限']); }
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    if ($id > 0) {
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity='doc_entry'"); $st->execute([$id]);
        $old = json_decode((string) $st->fetchColumn(), true) ?: [];
        $oldVer = (string) ($old['version'] ?? 'v1.0');
        $vn = (int) substr($oldVer, 1); $newVer = 'v' . ($vn + 1) . '.0';
        $d = array_merge($old, ['title' => $title, 'category_name' => $category_name, 'author' => $author, 'source' => $source, 'keywords' => $keywords, 'summary' => $summary, 'content' => $content, 'content_format' => $format, 'version' => $newVer, 'updated_at' => $now]);
        $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $now, $id]);
        if (($old['content'] ?? '') !== $content) {
            $pdo->prepare("INSERT INTO doc_version (ref_type,ref_id,version,note,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?)")
                ->execute([$id, $newVer, '编辑更新（' . $oldVer . ' → ' . $newVer . '）', (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
        }
        dc_trace($pdo, $id, '编辑', '内容更新（' . $newVer . '）', '', $me);
        json_out(['ok' => true, 'msg' => '已保存（' . $newVer . '）', 'id' => $id]);
    } else {
        $code = dc_code();
        $d = ['code' => $code, 'title' => $title, 'category_name' => $category_name, 'author' => $author, 'source' => $source,
            'keywords' => $keywords, 'summary' => $summary, 'content' => $content, 'content_format' => $format, 'version' => 'v1.0',
            'audit_status' => 'draft', 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now];
        $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('doc_entry',?,?,?,?)")
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
        $nid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO doc_version (ref_type,ref_id,version,note,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?)")
            ->execute([$nid, 'v1.0', '初始版本', (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
        dc_trace($pdo, $nid, '新建', '创建文档', '', $me);
        json_out(['ok' => true, 'msg' => '已创建', 'id' => $nid]);
    }
}

/* ---------- 送审/复核/审定 ---------- */
if ($path === '/api/doc/submit' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $pdo = Database::pdo(); $d = dc_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '文档不存在']); }
    if (!in_array($d['audit_status'] ?? '', ['draft', 'rejected'], true)) { json_out(['ok' => false, 'error' => '仅草稿/驳回可送审']); }
    $d['audit_status'] = 'pending'; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    dc_trace($pdo, $id, '送审', '已提交复核', '', $me);
    json_out(['ok' => true, 'msg' => '已送审']);
}
if ($path === '/api/doc/review' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('doc_entry', 'review', $me)) { json_out(['ok' => false, 'error' => '无复核权限']); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
    $pdo = Database::pdo(); $d = dc_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'pending') { json_out(['ok' => false, 'error' => '仅待复核可复核']); }
    $d['audit_status'] = $pass ? 'reviewed' : 'rejected'; $d['reviewed_by'] = (string) ($me['name'] ?? $me['username'] ?? ''); $d['reviewed_at'] = date('Y-m-d H:i:s'); $d['review_opinion'] = $op; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    dc_trace($pdo, $id, $pass ? '复核' : '复核驳回', $pass ? '复核通过，待审定' : '复核驳回', $op, $me);
    json_out(['ok' => true, 'msg' => $pass ? '复核通过' : '已驳回']);
}
if ($path === '/api/doc/final' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('doc_entry', 'final', $me)) { json_out(['ok' => false, 'error' => '无审定权限']); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
    $pdo = Database::pdo(); $d = dc_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'reviewed') { json_out(['ok' => false, 'error' => '仅待审定可审定']); }
    $d['audit_status'] = $pass ? 'approved' : 'rejected'; $d['status'] = $pass ? 'published' : ($d['status'] ?? 'draft');
    $d['final_by'] = (string) ($me['name'] ?? $me['username'] ?? ''); $d['final_at'] = date('Y-m-d H:i:s'); $d['final_opinion'] = $op; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    dc_trace($pdo, $id, $pass ? '审定' : '审定驳回', $pass ? '审定通过，正式发布' : '审定驳回', $op, $me);
    json_out(['ok' => true, 'msg' => $pass ? '审定通过，已发布' : '已驳回']);
}

/* ---------- 归档/删除 ---------- */
if ($path === '/api/doc/archive' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $arch = (int) ($in['archive'] ?? 1) === 1;
    $pdo = Database::pdo(); $d = dc_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '文档不存在']); }
    $d['status'] = $arch ? 'archived' : 'draft'; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    dc_trace($pdo, $id, $arch ? '归档' : '恢复', $arch ? '已归档' : '已恢复', '', $me);
    json_out(['ok' => true, 'msg' => $arch ? '已归档' : '已恢复']);
}
if ($path === '/api/doc/delete' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0);
    $pdo = Database::pdo(); $d = dc_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'draft') { json_out(['ok' => false, 'error' => '仅草稿可删除']); }
    $pdo->prepare("DELETE FROM generic_records WHERE id=?")->execute([$id]);
    json_out(['ok' => true, 'msg' => '已删除']);
}

/* ---------- 借阅 ---------- */
if ($path === '/api/doc/borrow' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $act = (string) ($in['act'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    if ($act === 'borrow') {
        $docId = (int) ($in['doc_id'] ?? 0); $days = max(1, (int) ($in['days'] ?? 7)); $purpose = trim((string) ($in['purpose'] ?? ''));
        $d = dc_entry_full($pdo, $docId);
        if (!$d || ($d['status'] ?? '') !== 'published') { json_out(['ok' => false, 'error' => '仅已发布文档可借阅']); }
        $due = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
        $pdo->prepare("INSERT INTO doc_borrow (doc_id,borrower,borrower_id,borrow_date,due_date,status,purpose,created_by,created_name,created_at) VALUES (?,?,?,?,?,'borrowed',?,?,?,?)")
            ->execute([$docId, (string) ($me['name'] ?? $me['username'] ?? ''), (int) ($me['id'] ?? 0), $now, $due, $purpose, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
        dc_trace($pdo, $docId, '借阅', '借出（' . $days . ' 天）', $purpose, $me);
        json_out(['ok' => true, 'msg' => '借阅成功，应还 ' . $due]);
    } elseif ($act === 'return') {
        $bid = (int) ($in['id'] ?? 0);
        $pdo->prepare("UPDATE doc_borrow SET status='returned', return_date=? WHERE id=?")->execute([$now, $bid]);
        $bst = $pdo->prepare("SELECT doc_id FROM doc_borrow WHERE id=?"); $bst->execute([$bid]);
        $docId = (int) $bst->fetchColumn();
        dc_trace($pdo, $docId, '借阅', '已归还', '', $me);
        json_out(['ok' => true, 'msg' => '已归还']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------- 关联 ---------- */
if ($path === '/api/doc/relation' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $act = (string) ($in['act'] ?? '');
    $pdo = Database::pdo();
    if ($act === 'add') {
        $entryId = (int) ($in['entry_id'] ?? 0); $relType = (string) ($in['rel_type'] ?? 'knowledge'); $targetId = (int) ($in['target_id'] ?? 0); $note = trim((string) ($in['note'] ?? ''));
        if ($entryId <= 0 || $targetId <= 0) { json_out(['ok' => false, 'error' => '参数不完整']); }
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=?"); $st->execute([$targetId]);
        $td = json_decode((string) $st->fetchColumn(), true) ?: [];
        $pdo->prepare("INSERT INTO doc_relation (entry_id,rel_type,target_type,target_id,target_code,target_label,note,created_at) VALUES (?,?,'kb_entry',?,?,?,?,?)")
            ->execute([$entryId, $relType, $targetId, (string) ($td['code'] ?? ''), (string) ($td['title'] ?? ''), $note, date('Y-m-d H:i:s')]);
        json_out(['ok' => true, 'msg' => '关联成功']);
    } elseif ($act === 'del') {
        $rid = (int) ($in['rel_id'] ?? 0);
        $pdo->prepare("UPDATE doc_relation SET deleted_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $rid]);
        json_out(['ok' => true, 'msg' => '已移除']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------- 点评 ---------- */
if ($path === '/api/doc/comment' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $content = trim((string) ($in['content'] ?? '')); $rating = (int) ($in['rating'] ?? 5);
    if ($id <= 0 || $content === '') { json_out(['ok' => false, 'error' => '内容和文档必填']); }
    $pdo = Database::pdo();
    $pdo->prepare("INSERT INTO doc_comment (biz,ref_id,rating,content,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?)")
        ->execute([$id, $rating, $content, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'msg' => '点评成功']);
}

/* ---------- 附件 ---------- */
if ($path === '/api/doc/attach' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $upDir = __DIR__ . '/../uploads/doc';
    if (!is_dir($upDir)) { @mkdir($upDir, 0777, true); }
    $savedName = ''; $realName = '附件'; $source = 'upload';
    if (!empty($_FILES['file']) && $_FILES['file']['error'] === 0) {
        $realName = basename((string) $_FILES['file']['name']);
        $ext = strtolower(pathinfo($realName, PATHINFO_EXTENSION));
        $savedName = 'doc_' . $id . '_' . time() . '_' . mt_rand(100, 999) . ($ext ? ".$ext" : '');
        move_uploaded_file($_FILES['file']['tmp_name'], $upDir . '/' . $savedName);
    } else { json_out(['ok' => false, 'error' => '未检测到文件']); }
    $pdo = Database::pdo();
    $pdo->prepare("INSERT INTO doc_attachment (biz,ref_id,file_name,file_path,file_size,source,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?,?,?)")
        ->execute([$id, $realName, $savedName, (int) ($_FILES['file']['size'] ?? 0), $source, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'msg' => '上传成功']);
}
if ($path === '/api/doc/attdel' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $aid = (int) ($in['att_id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT * FROM doc_attachment WHERE id=?"); $st->execute([$aid]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if ($a && $a['file_path']) { $f = __DIR__ . '/../uploads/doc/' . $a['file_path']; if (is_file($f)) @unlink($f); }
    $pdo->prepare("UPDATE doc_attachment SET deleted_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $aid]);
    json_out(['ok' => true, 'msg' => '已删除']);
}

/* ---------- 模板：列表/建/用/转模板 ---------- */
if ($path === '/api/doc/template' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $act = (string) ($in['act'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    if ($act === 'list') {
        $rows = $pdo->query("SELECT * FROM doc_template WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'tpls' => $rows]);
    } elseif ($act === 'create') {
        /* 模板保存（对齐 plmsys：名称/业务场景/分类/版本/说明/章节结构/富文本内容） */
        $id = (int) ($in['id'] ?? 0);
        $name = trim((string) ($in['name'] ?? '')); $summary = (string) ($in['summary'] ?? ''); $content = (string) ($in['content'] ?? '');
        $structure = (string) ($in['structure'] ?? '[]'); $version = trim((string) ($in['version'] ?? 'v1.0')) ?: 'v1.0';
        $catId = (int) ($in['category_id'] ?? 0); $biz = trim((string) ($in['biz'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '请填写模板名称']); }
        $catName = (string) ($in['category_name'] ?? '');
        if ($catId > 0) {
            try { require_once __DIR__ . '/../core/RefReadService.php'; $__nm = RefReadService::nameById('doc_category', $catId); $catName = $__nm !== null ? $__nm : ""; error_log(""); } catch (Throwable $e) {}
            if ($catName === "" || $catName === null) { $cs = $pdo->prepare("SELECT name FROM doc_category WHERE id=?"); $cs->execute([$catId]); $catName = (string) $cs->fetchColumn(); }
        }
        $structArr = json_decode($structure, true);
        if (!is_array($structArr)) { $structArr = []; }
        if ($id > 0) {
            $pdo->prepare("UPDATE doc_template SET name=?, category_id=?, category_name=?, summary=?, structure=?, content=?, version=?, biz=?, updated_at=? WHERE id=?")
                ->execute([$name, $catId, $catName, $summary, json_encode($structArr, JSON_UNESCAPED_UNICODE), $content, $version, $biz, $now, $id]);
            json_out(['ok' => true, 'msg' => '模板已保存']);
        } else {
            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM doc_template WHERE code LIKE 'TPL-%'")->fetchColumn() + 1;
            $code = 'TPL-' . str_pad((string) $cnt, 3, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO doc_template (code,name,category_id,category_name,summary,structure,content,version,biz,audit_status,status,created_by,created_name,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,'draft','draft',?,?,?,?)")
                ->execute([$code, $name, $catId, $catName, $summary, json_encode($structArr, JSON_UNESCAPED_UNICODE), $content, $version, $biz, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now, $now]);
            json_out(['ok' => true, 'msg' => '模板已建（' . $code . '）', 'id' => (int) $pdo->lastInsertId()]);
        }
    } elseif ($act === 'get') {
        $tid = (int) ($in['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM doc_template WHERE id=?"); $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'tpl' => $t]);
    } elseif ($act === 'submit' || $act === 'review' || $act === 'final' || $act === 'archive' || $act === 'delete') {
        $tid = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
        $st = $pdo->prepare("SELECT * FROM doc_template WHERE id=?"); $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { json_out(['ok' => false, 'error' => '模板不存在']); }
        if ($act === 'submit') {
            if (!in_array($t['audit_status'], ['draft', 'rejected'], true)) { json_out(['ok' => false, 'error' => '仅草稿/驳回可送审']); }
            $pdo->prepare("UPDATE doc_template SET audit_status='pending', updated_at=? WHERE id=?")->execute([$now, $tid]);
        } elseif ($act === 'review') {
            $pdo->prepare("UPDATE doc_template SET audit_status=?, reviewed_by=?, reviewed_at=?, review_opinion=? WHERE id=?")
                ->execute([$pass ? 'reviewed' : 'rejected', (string) ($me['name'] ?? $me['username'] ?? ''), $now, $op, $tid]);
        } elseif ($act === 'final') {
            $pdo->prepare("UPDATE doc_template SET audit_status=?, status=?, final_by=?, final_at=?, final_opinion=? WHERE id=?")
                ->execute([$pass ? 'approved' : 'rejected', $pass ? 'published' : 'draft', (string) ($me['name'] ?? $me['username'] ?? ''), $now, $op, $tid]);
        } elseif ($act === 'archive') {
            $pdo->prepare("UPDATE doc_template SET status='archived', updated_at=? WHERE id=?")->execute([$now, $tid]);
        } elseif ($act === 'delete') {
            $pdo->prepare("UPDATE doc_template SET deleted_at=? WHERE id=?")->execute([$now, $tid]);
        }
        json_out(['ok' => true, 'msg' => '模板操作成功']);
    } elseif ($act === 'duplicate') {
        $tid = (int) ($in['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM doc_template WHERE id=?"); $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { json_out(['ok' => false, 'error' => '模板不存在']); }
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM doc_template WHERE code LIKE 'TPL-%'")->fetchColumn() + 1;
        $code = 'TPL-' . str_pad((string) $cnt, 3, '0', STR_PAD_LEFT);
        $pdo->prepare("INSERT INTO doc_template (code,name,category_id,category_name,summary,structure,content,version,biz,audit_status,status,created_by,created_name,created_at,updated_at) VALUES (?,?,?,?,?,?,?,'v1.0',?,'draft','draft',?,?,?,?)")
            ->execute([$code, (string) ($t['name'] ?? '') . ' 副本', (int) ($t['category_id'] ?? 0), (string) ($t['category_name'] ?? ''), (string) ($t['summary'] ?? ''), (string) ($t['structure'] ?? '[]'), (string) ($t['content'] ?? ''), (string) ($t['biz'] ?? ''), (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now, $now]);
        json_out(['ok' => true, 'msg' => '已复制模板（' . $code . '）']);
    } elseif ($act === 'use') {
        $tid = (int) ($in['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM doc_template WHERE id=?"); $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { json_out(['ok' => false, 'error' => '模板不存在']); }
        // 基于模板建文档草稿（{{字段}} 占位替换：绑定业务表单时按控件默认/空值填充）
        $content = (string) ($t['content'] ?? '');
        $biz = (string) ($t['biz'] ?? '');
        if ($biz !== '' && strpos($content, '{{') !== false) {
            try {
                $fst = $pdo->prepare("SELECT layout FROM form_defs WHERE code=? AND enabled=1"); $fst->execute([$biz]);
                $fl = json_decode((string) $fst->fetchColumn(), true) ?: [];
                $ctrls = (array) ($fl['controls'] ?? []);
                $placeholders = [];
                if (preg_match_all('/\{\{([^}]+)\}\}/', $content, $m)) {
                    foreach ($m[1] as $fname) {
                        $found = '';
                        foreach ($ctrls as $c) {
                            if (($c['name'] ?? '') === $fname) { $found = (string) ($c['label'] ?? $fname); break; }
                        }
                        if ($found === '') { $found = $fname; }
                        $placeholders['{{' . $fname . '}}'] = '【' . $found . '：待填写】';
                    }
                }
                if ($placeholders) { $content = strtr($content, $placeholders); }
            } catch (Throwable $e2) {}
        }
        $code = dc_code();
        $d = ['code' => $code, 'title' => '【' . ($t['name'] ?? '模板') . '】', 'category_name' => (string) ($t['category_name'] ?? ''), 'author' => (string) ($me['name'] ?? $me['username'] ?? ''),
            'source' => '模板：' . ($t['code'] ?? ''), 'keywords' => '', 'summary' => (string) ($t['summary'] ?? ''), 'content' => $content,
            'version' => 'v1.0', 'audit_status' => 'draft', 'status' => 'draft', 'from_tpl' => (int) $tid, 'created_at' => $now, 'updated_at' => $now];
        $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('doc_entry',?,?,?,?)")
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
        $nid = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE doc_template SET usage_count=usage_count+1 WHERE id=?")->execute([$tid]);
        $pdo->prepare("INSERT INTO doc_version (ref_type,ref_id,version,note,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?)")
            ->execute([$nid, 'v1.0', '由模板 ' . ($t['code'] ?? '') . ' 创建', (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
        json_out(['ok' => true, 'msg' => '已基于模板创建文档', 'id' => $nid]);
    } elseif ($act === 'from-doc') {
        /* 文档转模板（对齐 plmsys：自动生成章节结构 + 进入模板审批流） */
        $docId = (int) ($in['doc_id'] ?? 0);
        $d = dc_entry_full($pdo, $docId);
        if (!$d) { json_out(['ok' => false, 'error' => '文档不存在']); }
        if (($d['audit_status'] ?? '') !== 'approved') { json_out(['ok' => false, 'error' => '仅已审定文档可转模板']); }
        // 从富文本正文按块级标签提取章节（h1-h4/p/div/li）
        $html = (string) ($d['content'] ?? '');
        $lines = [];
        if (preg_match_all('/<(h[1-4]|p|div|li)[^>]*>(.*?)<\/\1>/is', $html, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $txt = trim(strip_tags((string) $m[2]));
                if ($txt === '') { continue; }
                $lines[] = (str_starts_with($m[1], 'h') ? '【' . strtoupper((string) $m[1]) . '】' : '') . mb_substr($txt, 0, 200);
            }
        }
        $lines = array_values(array_filter($lines, fn($l) => trim((string) $l) !== ''));
        $chaps = [];
        $n = 1;
        foreach (array_slice($lines, 0, 8) as $l) {
            $tt = preg_replace('/^【H[1-4]】/', '', (string) $l);
            $chaps[] = ['num' => (string) $n, 'title' => mb_substr((string) $tt, 0, 24, 'UTF-8'), 'tag' => '建议', 'desc' => (string) $l];
            $n++;
        }
        if (!$chaps) { $chaps[] = ['num' => '1', 'title' => '正文', 'tag' => '必填', 'desc' => (string) ($d['content'] ?? '')]; }
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM doc_template WHERE code LIKE 'TPL-%'")->fetchColumn() + 1;
        $code = 'TPL-' . str_pad((string) $cnt, 3, '0', STR_PAD_LEFT);
        $pdo->prepare("INSERT INTO doc_template (code,name,category_id,category_name,summary,structure,content,version,biz,audit_status,status,created_by,created_name,created_at,updated_at) VALUES (?,?,0,?,?,?,?,'v1.0','','draft','draft',?,?,?,?)")
            ->execute([$code, '【模板】' . (string) ($d['title'] ?? ''), (string) ($d['category_name'] ?? ''), '由文档 ' . (string) ($d['code'] ?? '') . '《' . (string) ($d['title'] ?? '') . '》转化生成。', json_encode($chaps, JSON_UNESCAPED_UNICODE), (string) ($d['content'] ?? ''), (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now, $now]);
        $nid = (int) $pdo->lastInsertId();
        dc_trace($pdo, $docId, '转化', '已生成模板草稿', '源自文档 ' . (string) ($d['code'] ?? ''), $me);
        json_out(['ok' => true, 'msg' => '已转模板（' . $code . '），进入模板审批流', 'id' => $nid]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------- 跨模块文档聚合（*_attachment 全扫描） ---------- */
if ($path === '/api/doc/cross' && $method === 'GET') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $modLabel = [
        'kb_attachment' => '知识库', 'doc_attachment' => '研发文档', 'clue_attachment' => '线索', 'project_attachment' => '项目',
    ];
    $tabs = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE '%_attachment' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $rows = [];
    foreach ($tabs as $tn) {
        if (!isset($modLabel[$tn])) continue;
        try {
            $cols = array_column($pdo->query("PRAGMA table_info('$tn')")->fetchAll(PDO::FETCH_ASSOC), 'name');
            $sel = [];
            foreach (['id','ref_id','file_name','file_path','source','created_name','created_at','deleted_at'] as $c) {
                $sel[] = in_array($c, $cols, true) ? $c : "NULL AS $c";
            }
            $sel[] = "'$tn' AS src_table"; $sel[] = "'" . $modLabel[$tn] . "' AS src_label";
            $rs = $pdo->query("SELECT " . implode(',', $sel) . " FROM $tn WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rs as $r) $rows[] = $r;
        } catch (Throwable $e) {}
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') { $rows = array_values(array_filter($rows, fn($r) => stripos((string) ($r['file_name'] ?? ''), $q) !== false || stripos((string) ($r['src_label'] ?? ''), $q) !== false)); }
    usort($rows, fn($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    json_out(['ok' => true, 'rows' => array_slice($rows, 0, 200)]);
}

/* ---------- AI 增强（P1）：摘要 / 评审助手 ---------- */
if ($path === '/api/doc/summarize' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    require_once __DIR__ . '/../core/DocAiService.php';
    json_out(DocAiService::summarize($id));
}
if ($path === '/api/doc/review-assist' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    require_once __DIR__ . '/../core/DocAiService.php';
    json_out(DocAiService::reviewAssist($id));
}

/* ---------- 🤖 AI 模板生成（超越 2026-08-21：一句话需求 → 模板草案） ---------- */
if ($path === '/api/doc/tpl-generate' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $demand = trim((string) ($in['demand'] ?? ''));
    if ($demand === '') { json_out(['ok' => false, 'error' => '请输入模板需求']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::generateTemplate($demand, (string) ($in['category'] ?? '')));
}

/* ---------- 🤖 AI 复杂表格生成（2026-08-25：一句话需求 → HTML 表格） ---------- */
if ($path === '/api/doc/table-generate' && $method === 'POST') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $demand = trim((string) ($in['demand'] ?? ''));
    if ($demand === '') { json_out(['ok' => false, 'error' => '请输入表格需求']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::generateTable($demand));
}

/* ---------- 分类树 ---------- */
if ($path === '/api/doc/cats' && $method === 'GET') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    json_out(['ok' => true, 'cats' => (function() use ($pdo) { try { require_once __DIR__ . '/../core/RefReadService.php'; $r = RefReadService::read('doc_category'); if (is_array($r)) { usort($r, fn($a,$b)=>[(int)($a['sort']??0),(int)($a['id']??0)]<=>[(int)($b['sort']??0),(int)($b['id']??0)]); return $r; } } catch (Throwable $e) {} error_log('[G1] doc_category 列表引用失败，降级本地'); return $pdo->query("SELECT * FROM doc_category ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC); })()]);
}

/* ---------- 统计 ---------- */
if ($path === '/api/doc/stats' && $method === 'GET') {
    $me = dc_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $total = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='doc_entry'")->fetchColumn();
    $pub = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='doc_entry' AND data_json LIKE '%\"status\":\"published\"%'")->fetchColumn();
    $todo = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='doc_entry' AND (data_json LIKE '%\"audit_status\":\"pending\"%' OR data_json LIKE '%\"audit_status\":\"reviewed\"%')")->fetchColumn();
    $borrow = (int) $pdo->query("SELECT COUNT(*) FROM doc_borrow WHERE status='borrowed' AND deleted_at IS NULL")->fetchColumn();
    json_out(['ok' => true, 'stats' => ['total' => $total, 'published' => $pub, 'todo' => $todo, 'borrow' => $borrow]]);
}
/* ---------- 🖼 通用图片上传（富文本编辑器用，返回可访问 URL） ---------- */
if ($path === '/api/upload/image' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $upDir = __DIR__ . '/../uploads/editor';
    if (!is_dir($upDir)) { @mkdir($upDir, 0777, true); }
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== 0) { json_out(['ok' => false, 'error' => '未检测到文件']); }
    $f = $_FILES['file'];
    $ext = strtolower(pathinfo((string) basename((string) $f['name']), PATHINFO_EXTENSION));
    $allow = ['png','jpg','jpeg','gif','webp','svg','bmp'];
    if (!in_array($ext, $allow, true)) { json_out(['ok' => false, 'error' => '仅支持图片格式（png/jpg/gif/webp/svg）']); }
    $name = 'img_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
    if (!move_uploaded_file((string) $f['tmp_name'], $upDir . '/' . $name)) { json_out(['ok' => false, 'error' => '保存失败']); }
    json_out(['ok' => true, 'url' => '/uploads/editor/' . $name, 'msg' => '上传成功']);
}


