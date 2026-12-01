<?php
/* ---------------- 📚 研发知识库 API（智味 2026-08-21 · 复刻 plmsys 知识管理 + 超越）
   知识条目（entity=kb_entry）：状态机 audit_status=draft→pending→reviewed→approved/rejected，status=draft/published/archived
   能力：CRUD / 送审 / 复核 / 审定 / 转化 / 关联网络 / 点评 / 附件 / 草稿评审 / 导出
   权限：knowledge:view/create/edit/delete/review/final/comment/convert/archive/export（L1-L4）
   行权限：Perm::scopeSql('kb_entry') ---------------- */
require_once __DIR__ . '/../core/Perm.php';
require_once __DIR__ . '/../core/KbService.php';

function kb_me() { return currentUser(); }
function kb_code(): string {
    $y = date('Y');
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT COUNT(*) FROM generic_records WHERE entity='kb_entry' AND data_json LIKE ?");
    $st->execute(['%"code":"KB-' . $y . '-%']);
    return 'KB-' . $y . '-' . str_pad((string) ((int) $st->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
}
function kb_trace($pdo, $biz, $refId, $step, $result, $opinion = '', $me = null): void {
    $pdo->prepare("INSERT INTO kb_trace (biz,ref_id,step,result,opinion,created_by,created_name,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$biz, $refId, $step, $result, $opinion, (int) ($me['id'] ?? 0), (string) ($me['username'] ?? ($me['name'] ?? '用户')), date('Y-m-d H:i:s')]);
}
function kb_entry_full($pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM generic_records WHERE id=? AND entity='kb_entry'");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $d['id'] = (int) $r['id']; $d['created_by'] = (string) $r['created_by']; $d['created_at'] = (string) $r['created_at'];
    return $d;
}

/* ---------- 列表（分类/类型/审核态/关键词 + 行权限） ---------- */
if ($path === '/api/kb/list' && $method === 'GET') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $rowW = Perm::scopeSql('kb_entry', $me);
    $where = "entity='kb_entry'" . ($rowW[0] !== '' ? ' AND ' . $rowW[0] : '');
    $params = $rowW[1];
    $catId = (int) ($_GET['cat'] ?? 0);
    $type = (string) ($_GET['type'] ?? '');
    $aud = (string) ($_GET['aud'] ?? '');
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($type !== '') { $where .= " AND json_extract(data_json,'$.type')=?"; $params[] = $type; }
    if ($aud !== '') { $where .= " AND json_extract(data_json,'$.audit_status')=?"; $params[] = $aud; }
    if ($q !== '') { $where .= " AND data_json LIKE ?"; $params[] = '%' . $q . '%'; }
    $st = $pdo->prepare("SELECT id, data_json, created_by, created_at FROM generic_records WHERE " . $where . " ORDER BY id DESC LIMIT 300");
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        // 复用率
        $relSt = $pdo->prepare("SELECT COUNT(*) FROM kb_relation WHERE entry_id=? AND deleted_at IS NULL"); $relSt->execute([(int) $r['id']]);
        $rel = (int) $relSt->fetchColumn();
        $trSt = $pdo->prepare("SELECT COUNT(*) FROM kb_trace WHERE biz='entry' AND ref_id=? AND step='转化'"); $trSt->execute([(int) $r['id']]);
        $trans = (int) $trSt->fetchColumn();
        $cmSt = $pdo->prepare("SELECT COUNT(*) FROM kb_comment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL"); $cmSt->execute([(int) $r['id']]);
        $cmt = (int) $cmSt->fetchColumn();
        $rows[] = [
            'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'title' => (string) ($d['title'] ?? ''),
            'type' => (string) ($d['type'] ?? ''), 'category_name' => (string) ($d['category_name'] ?? ''),
            'author' => (string) ($d['author'] ?? ''), 'tags' => (string) ($d['tags'] ?? ''),
            'audit_status' => (string) ($d['audit_status'] ?? 'draft'), 'status' => (string) ($d['status'] ?? 'draft'),
            'reuse' => $rel + $trans, 'rel_cnt' => $rel, 'trans_cnt' => $trans, 'cmt_cnt' => $cmt,
            'created_by' => (string) $r['created_by'], 'created_at' => (string) $r['created_at'],
        ];
    }
    json_out(['ok' => true, 'entries' => $rows]);
}

/* ---------- 详情 ---------- */
if ($path === '/api/kb/get' && $method === 'GET') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '知识不存在']); }
    // 关联
    $rels = [];
    $st = $pdo->prepare("SELECT * FROM kb_relation WHERE entry_id=? AND deleted_at IS NULL ORDER BY id");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rels[] = ['id' => (int) $r['id'], 'rel_type' => $r['rel_type'], 'target_type' => $r['target_type'], 'target_id' => (int) $r['target_id'], 'target_code' => (string) $r['target_code'], 'target_label' => (string) $r['target_label'], 'note' => (string) $r['note']];
    }
    // 流转
    $traces = [];
    $st = $pdo->prepare("SELECT * FROM kb_trace WHERE biz='entry' AND ref_id=? ORDER BY id");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $traces[] = ['step' => (string) $r['step'], 'result' => (string) $r['result'], 'opinion' => (string) $r['opinion'], 'created_name' => (string) $r['created_name'], 'created_at' => (string) $r['created_at']];
    }
    // 点评
    $comments = [];
    $st = $pdo->prepare("SELECT * FROM kb_comment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL ORDER BY id DESC");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $comments[] = ['id' => (int) $r['id'], 'rating' => (int) $r['rating'], 'content' => (string) $r['content'], 'created_name' => (string) $r['created_name'], 'created_at' => (string) $r['created_at']];
    }
    // 附件
    $atts = [];
    $st = $pdo->prepare("SELECT * FROM kb_attachment WHERE biz='entry' AND ref_id=? AND deleted_at IS NULL ORDER BY id DESC");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $atts[] = ['id' => (int) $r['id'], 'file_name' => (string) $r['file_name'], 'source' => (string) $r['source'], 'created_at' => (string) $r['created_at']];
    }
    json_out(['ok' => true, 'entry' => $d, 'rels' => $rels, 'traces' => $traces, 'comments' => $comments, 'atts' => $atts]);
}

/* ---------- 新建/编辑（form.php 保存走 kb-form，这里做提交/审核动作） ---------- */
if ($path === '/api/kb/save' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0);
    $title = trim((string) ($in['title'] ?? ''));
    $type = (string) ($in['type'] ?? '');
    $category_name = trim((string) ($in['category_name'] ?? ''));
    $author = trim((string) ($in['author'] ?? ($me['name'] ?? $me['username'] ?? '')));
    $source = trim((string) ($in['source'] ?? ''));
    $tags = trim((string) ($in['tags'] ?? ''));
    $content = (string) ($in['content'] ?? '');
    if ($title === '' || $type === '') { json_out(['ok' => false, 'error' => '标题和类型必填']); }
    if (!Perm::can('kb_entry', $id > 0 ? 'edit' : 'create', $me)) { json_out(['ok' => false, 'error' => '无权限']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($id > 0) {
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity='kb_entry'"); $st->execute([$id]);
        $old = json_decode((string) $st->fetchColumn(), true) ?: [];
        /* 🏷️ 版本递增（老路 2026-08-21：编辑生成新版本 + 版本历史） */
        $oldVer = (string) ($old['version'] ?? 'v1');
        $verNum = (int) substr($oldVer, 1);  // v1 → 1
        $newVer = 'v' . ($verNum + 1);
        $d = array_merge($old, ['title' => $title, 'type' => $type, 'category_name' => $category_name, 'author' => $author, 'source' => $source, 'tags' => $tags, 'content' => $content, 'updated_at' => $now, 'version' => $newVer]);
        $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $now, $id]);
        /* 写版本历史（仅内容变化时） */
        if (($old['content'] ?? '') !== $content || ($old['title'] ?? '') !== $title) {
            $pdo->prepare("INSERT INTO kb_entry_version (entry_id,version,title,content,change_note,created_by,created_name,created_at) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$id, $newVer, $title, $content, '编辑更新（' . $oldVer . ' → ' . $newVer . '）', (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
        }
        kb_trace($pdo, 'entry', $id, '编辑', '内容更新（' . $newVer . '）', '', $me);
        json_out(['ok' => true, 'msg' => '已保存（' . $newVer . '）', 'id' => $id]);
    } else {
        $code = kb_code();
        $d = ['code' => $code, 'title' => $title, 'type' => $type, 'category_name' => $category_name, 'author' => $author, 'source' => $source, 'tags' => $tags, 'content' => $content, 'audit_status' => 'draft', 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now];
        $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('kb_entry',?,?,?,?)")
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
        $nid = (int) $pdo->lastInsertId();
        kb_trace($pdo, 'entry', $nid, '新建', '创建知识条目', '', $me);
        json_out(['ok' => true, 'msg' => '已创建', 'id' => $nid]);
    }
}

/* ---------- 送审 ---------- */
if ($path === '/api/kb/submit' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '知识不存在']); }
    if (!in_array($d['audit_status'] ?? '', ['draft', 'rejected'], true)) { json_out(['ok' => false, 'error' => '仅草稿/驳回状态可送审']); }
    if (!Perm::can('kb_entry', 'review', $me)) { json_out(['ok' => false, 'error' => '无送审权限']); }
    $d['audit_status'] = 'pending'; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    kb_trace($pdo, 'entry', $id, '送审', '已提交复核', '', $me);
    json_out(['ok' => true, 'msg' => '已送审，待复核']);
}

/* ---------- 复核（通过→reviewed / 驳回→rejected） ---------- */
if ($path === '/api/kb/review' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
    if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    if (!Perm::can('kb_entry', 'review', $me)) { json_out(['ok' => false, 'error' => '无复核权限']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'pending') { json_out(['ok' => false, 'error' => '仅待复核状态可复核']); }
    $d['audit_status'] = $pass ? 'reviewed' : 'rejected';
    $d['reviewed_by'] = (string) ($me['name'] ?? $me['username'] ?? ''); $d['reviewed_at'] = date('Y-m-d H:i:s'); $d['review_opinion'] = $op; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    kb_trace($pdo, 'entry', $id, $pass ? '复核' : '复核驳回', $pass ? '复核通过，待审定' : '复核驳回', $op, $me);
    json_out(['ok' => true, 'msg' => $pass ? '复核通过，待审定' : '已驳回']);
}

/* ---------- 审定（通过→approved+published / 驳回→rejected） ---------- */
if ($path === '/api/kb/final' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
    if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    if (!Perm::can('kb_entry', 'final', $me)) { json_out(['ok' => false, 'error' => '无审定权限']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'reviewed') { json_out(['ok' => false, 'error' => '仅待审定状态可审定']); }
    $d['audit_status'] = $pass ? 'approved' : 'rejected';
    $d['status'] = $pass ? 'published' : ($d['status'] ?? 'draft');
    $d['final_by'] = (string) ($me['name'] ?? $me['username'] ?? ''); $d['finaled_at'] = date('Y-m-d H:i:s'); $d['final_opinion'] = $op; $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    kb_trace($pdo, 'entry', $id, $pass ? '审定' : '审定驳回', $pass ? '审定通过，正式发布' : '审定驳回', $op, $me);
    json_out(['ok' => true, 'msg' => $pass ? '审定通过，已正式发布' : '已驳回']);
}

/* ---------- 归档/恢复 ---------- */
if ($path === '/api/kb/archive' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $arch = (int) ($in['archive'] ?? 1) === 1;
    if (!Perm::can('kb_entry', 'archive', $me)) { json_out(['ok' => false, 'error' => '无归档权限']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '知识不存在']); }
    $d['status'] = $arch ? 'archived' : ($d['audit_status'] === 'approved' ? 'published' : 'draft');
    $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    kb_trace($pdo, 'entry', $id, $arch ? '归档' : '恢复', $arch ? '已归档保存' : '已恢复', '', $me);
    json_out(['ok' => true, 'msg' => $arch ? '已归档' : '已恢复']);
}

/* ---------- 删除（仅草稿） ---------- */
if ($path === '/api/kb/delete' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0);
    if (!Perm::can('kb_entry', 'delete', $me)) { json_out(['ok' => false, 'error' => '无删除权限']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d) { json_out(['ok' => false, 'error' => '知识不存在']); }
    if (($d['audit_status'] ?? '') !== 'draft') { json_out(['ok' => false, 'error' => '仅草稿状态可删除']); }
    $pdo->prepare("DELETE FROM generic_records WHERE id=?")->execute([$id]);
    kb_trace($pdo, 'entry', $id, '删除', '移除草稿', '', $me);
    json_out(['ok' => true, 'msg' => '已删除']);
}

/* ---------- 转化（approved：failure→experience / experience→regulation） ---------- */
if ($path === '/api/kb/convert' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0);
    if (!Perm::can('kb_entry', 'convert', $me)) { json_out(['ok' => false, 'error' => '无转化权限']); }
    $pdo = Database::pdo();
    $d = kb_entry_full($pdo, $id);
    if (!$d || ($d['audit_status'] ?? '') !== 'approved') { json_out(['ok' => false, 'error' => '仅已审定知识可转化']); }
    $map = [
        'failure' => ['type' => 'experience', 'pre' => '【教训复盘】', 'cat' => '经验沉淀'],
        'experience' => ['type' => 'regulation', 'pre' => '【企业标准草案】', 'cat' => '企业标准'],
    ];
    $t = $map[$d['type'] ?? ''] ?? null;
    if (!$t) { json_out(['ok' => false, 'error' => '当前类型不支持转化（仅失败案例/经验沉淀）']); }
    $now = date('Y-m-d H:i:s');
    $nd = ['code' => kb_code(), 'title' => $t['pre'] . $d['title'], 'type' => $t['type'], 'category_name' => $t['cat'],
        'author' => (string) ($me['name'] ?? $me['username'] ?? ''), 'source' => '转化生成：' . ($d['code'] ?? ''),
        'tags' => (string) ($d['tags'] ?? ''), 'content' => "源自知识 " . ($d['code'] ?? '') . "《" . ($d['title'] ?? '') . "》转化生成。

" . ($d['content'] ?? ''),
        'audit_status' => 'draft', 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now];
    $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('kb_entry',?,?,?,?)")
        ->execute([json_encode($nd, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
    $nid = (int) $pdo->lastInsertId();
    kb_trace($pdo, 'entry', $id, '转化', '已生成' . ($t['type'] === 'experience' ? '经验沉淀' : '法规标准') . '草稿', "生成新知识，待完善后送审", $me);
    kb_trace($pdo, 'entry', $nid, '转化', '由知识转化生成', "源自 " . ($d['code'] ?? '') . "《" . ($d['title'] ?? '') . "》", $me);
    // 血缘
    $pdo->prepare("INSERT INTO kb_lineage (from_biz,from_id,to_biz,to_id,relation,weight,note,created_at) VALUES ('kb_entry',?, 'kb_entry',?, 'derived',1,'知识转化',?)")->execute([$id, $nid, $now]);
    json_out(['ok' => true, 'msg' => '转化成功，已生成新草稿', 'new_id' => $nid]);
}

/* ---------- 关联保存/删除 ---------- */
if ($path === '/api/kb/relation' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $act = (string) ($in['act'] ?? '');
    $pdo = Database::pdo();
    if ($act === 'add') {
        if (!Perm::can('kb_entry', 'edit', $me)) { json_out(['ok' => false, 'error' => '无编辑权限']); }
        $entryId = (int) ($in['entry_id'] ?? 0); $relType = (string) ($in['rel_type'] ?? ''); $targetType = (string) ($in['target_type'] ?? '');
        $targetId = (int) ($in['target_id'] ?? 0); $note = trim((string) ($in['note'] ?? ''));
        if ($entryId <= 0 || $relType === '' || $targetId <= 0) { json_out(['ok' => false, 'error' => '参数不完整']); }
        if ($relType === 'knowledge' && $targetId === $entryId) { json_out(['ok' => false, 'error' => '不能关联自身']); }
        // 目标对象
        if ($targetType === 'kb_entry') {
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=?"); $st->execute([$targetId]);
            $td = json_decode((string) $st->fetchColumn(), true) ?: [];
            $tCode = (string) ($td['code'] ?? ''); $tLabel = (string) ($td['title'] ?? '');
        } else {
            $tCode = (string) ($in['target_code'] ?? ''); $tLabel = (string) ($in['target_label'] ?? '');
        }
        $pdo->prepare("INSERT INTO kb_relation (entry_id,rel_type,target_type,target_id,target_code,target_label,note,created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$entryId, $relType, $targetType, $targetId, $tCode, $tLabel, $note, date('Y-m-d H:i:s')]);
        json_out(['ok' => true, 'msg' => '关联成功']);
    } elseif ($act === 'del') {
        if (!Perm::can('kb_entry', 'edit', $me)) { json_out(['ok' => false, 'error' => '无编辑权限']); }
        $rid = (int) ($in['rel_id'] ?? 0);
        $pdo->prepare("UPDATE kb_relation SET deleted_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $rid]);
        json_out(['ok' => true, 'msg' => '已移除关联']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------- 点评 ---------- */
if ($path === '/api/kb/comment' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('kb_entry', 'comment', $me)) { json_out(['ok' => false, 'error' => '无点评权限']); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); $content = trim((string) ($in['content'] ?? '')); $rating = (int) ($in['rating'] ?? 5);
    if ($id <= 0 || $content === '') { json_out(['ok' => false, 'error' => '内容和知识必填']); }
    if (mb_strlen($content, 'UTF-8') < 2) { json_out(['ok' => false, 'error' => '点评至少 2 个字']); }
    $pdo = Database::pdo();
    $pdo->prepare("INSERT INTO kb_comment (biz,ref_id,rating,content,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?)")
        ->execute([$id, $rating, $content, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? '用户'), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'msg' => '点评成功']);
}

/* ---------- 附件上传 ---------- */
if ($path === '/api/kb/attach' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('kb_entry', 'edit', $me)) { json_out(['ok' => false, 'error' => '无编辑权限']); }
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $upDir = __DIR__ . '/../uploads/knowledge';
    if (!is_dir($upDir)) { @mkdir($upDir, 0777, true); }
    $savedName = ''; $realName = '附件'; $source = 'upload';
    if (!empty($_FILES['file']) && $_FILES['file']['error'] === 0) {
        $realName = basename((string) $_FILES['file']['name']);
        $ext = strtolower(pathinfo($realName, PATHINFO_EXTENSION));
        $savedName = 'kb_' . $id . '_' . time() . '_' . mt_rand(100, 999) . ($ext ? ".$ext" : '');
        move_uploaded_file($_FILES['file']['tmp_name'], $upDir . '/' . $savedName);
    } else {
        json_out(['ok' => false, 'error' => '未检测到文件']);
    }
    $pdo = Database::pdo();
    $pdo->prepare("INSERT INTO kb_attachment (biz,ref_id,file_name,file_path,file_size,source,created_by,created_name,created_at) VALUES ('entry',?,?,?,?,?,?,?,?)")
        ->execute([$id, $realName, $savedName, (int) ($_FILES['file']['size'] ?? 0), $source, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'msg' => '上传成功']);
}
if ($path === '/api/kb/attdel' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('kb_entry', 'edit', $me)) { json_out(['ok' => false, 'error' => '无编辑权限']); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $aid = (int) ($in['att_id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT * FROM kb_attachment WHERE id=?"); $st->execute([$aid]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if ($a && $a['file_path']) { $f = __DIR__ . '/../uploads/knowledge/' . $a['file_path']; if (is_file($f)) @unlink($f); }
    $pdo->prepare("UPDATE kb_attachment SET deleted_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $aid]);
    json_out(['ok' => true, 'msg' => '已删除附件']);
}

/* ---------- 草稿：生成/送审/评审/列表/删除 ---------- */
if ($path === '/api/kb/draft' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $act = (string) ($in['act'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($act === 'create') {
        $title = trim((string) ($in['title'] ?? '')); $content = (string) ($in['content'] ?? '');
        $biz = (string) ($in['source_biz'] ?? ''); $sid = (int) ($in['source_id'] ?? 0);
        if ($title === '' || $content === '' || $biz === '' || $sid <= 0) { json_out(['ok' => false, 'error' => '参数不完整（需标题+内容+来源）']); }
        $pdo->prepare("INSERT INTO kb_draft (title,content,category_name,tags,source_biz,source_id,source_title,status,submitter_id,submitter_name,submitted_at,created_by,created_name,created_at,updated_at) VALUES (?,?,?,?,?,?,?,'draft',?,?,?,?,?,?,?)")
            ->execute([$title, $content, (string) ($in['category_name'] ?? ''), (string) ($in['tags'] ?? ''), $biz, $sid, (string) ($in['source_title'] ?? ''), (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now, (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now, $now]);
        $nid = (int) $pdo->lastInsertId();
        json_out(['ok' => true, 'msg' => '知识草稿已生成，可在「草稿评审」中查看', 'id' => $nid]);
    } elseif ($act === 'submit') {
        $id = (int) ($in['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM kb_draft WHERE id=?"); $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { json_out(['ok' => false, 'error' => '草稿不存在']); }
        if ($d['status'] !== 'draft') { json_out(['ok' => false, 'error' => '仅草稿可提交']); }
        $pdo->prepare("UPDATE kb_draft SET status='pending', submitted_at=? WHERE id=?")->execute([$now, $id]);
        json_out(['ok' => true, 'msg' => '已提交评审']);
    } elseif ($act === 'review') {
        if (!Perm::can('kb_entry', 'review', $me)) { json_out(['ok' => false, 'error' => '无评审权限']); }
        $id = (int) ($in['id'] ?? 0); $pass = (int) ($in['pass'] ?? 0) === 1; $op = trim((string) ($in['opinion'] ?? ''));
        $st = $pdo->prepare("SELECT * FROM kb_draft WHERE id=?"); $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { json_out(['ok' => false, 'error' => '草稿不存在']); }
        if ($d['status'] !== 'pending') { json_out(['ok' => false, 'error' => '仅待审可评审']); }
        if (!$pass) {
            $pdo->prepare("UPDATE kb_draft SET status='rejected', reviewed_by=?, reviewed_at=?, review_opinion=? WHERE id=?")->execute([(string) ($me['name'] ?? $me['username'] ?? ''), $now, $op, $id]);
            json_out(['ok' => true, 'msg' => '已驳回']);
        }
        // 通过 → 转正式知识
        $code = kb_code();
        $ed = ['code' => $code, 'title' => (string) $d['title'], 'type' => 'experience', 'category_name' => (string) $d['category_name'],
            'author' => (string) ($d['submitter_name'] ?? $d['created_name'] ?? ''), 'source' => ($d['source_biz'] ?? '') . '#' . ($d['source_id'] ?? 0) . ($d['source_title'] ? '（' . $d['source_title'] . '）' : ''),
            'tags' => (string) $d['tags'], 'content' => (string) $d['content'],
            'audit_status' => 'approved', 'status' => 'published',
            'reviewed_by' => (string) ($me['name'] ?? $me['username'] ?? ''), 'reviewed_at' => $now, 'review_opinion' => $op,
            'created_at' => (string) $d['created_at'], 'updated_at' => $now];
        $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('kb_entry',?,?,?,?)")
            ->execute([json_encode($ed, JSON_UNESCAPED_UNICODE), (string) $d['created_name'], (string) $d['created_at'], $now]);
        $kbid = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE kb_draft SET status='approved', kb_entry_id=?, reviewed_by=?, reviewed_at=?, review_opinion=? WHERE id=?")->execute([$kbid, (string) ($me['name'] ?? $me['username'] ?? ''), $now, $op, $id]);
        kb_trace($pdo, 'entry', $kbid, '审定', '草稿转正式', '来自草稿#' . $id . '，意见：' . $op, $me);
        // 血缘：来源业务 → 正式知识
        if (!empty($d['source_biz']) && (int) $d['source_id'] > 0) {
            $pdo->prepare("INSERT INTO kb_lineage (from_biz,from_id,to_biz,to_id,relation,weight,note,created_at) VALUES (?,?, 'kb_entry',?, 'derived',1,'知识沉淀转档',?)")->execute([(string) $d['source_biz'], (int) $d['source_id'], $kbid, $now]);
        }
        json_out(['ok' => true, 'msg' => '已转正式知识（' . $code . '）', 'kb_entry_id' => $kbid]);
    } elseif ($act === 'list') {
        $status = (string) ($in['status'] ?? '');
        $sql = "SELECT * FROM kb_draft WHERE deleted_at IS NULL";
        $args = [];
        if ($status !== '') { $sql .= " AND status=?"; $args[] = $status; }
        $sql .= " ORDER BY id DESC LIMIT 200";
        $st = $pdo->prepare($sql); $st->execute($args);
        json_out(['ok' => true, 'drafts' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    } elseif ($act === 'remove') {
        $id = (int) ($in['id'] ?? 0);
        $pdo->prepare("UPDATE kb_draft SET deleted_at=? WHERE id=?")->execute([$now, $id]);
        json_out(['ok' => true, 'msg' => '已删除草稿']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------- AI 综合总结（老路 2026-08-21：转知识库前置——AI 综合文案/评论/评审/附件） ---------- */
if ($path === '/api/kb/summarize-source' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $biz = (string) ($in['source_biz'] ?? ''); $sid = (int) ($in['source_id'] ?? 0);
    if ($biz === '' || $sid <= 0) { json_out(['ok' => false, 'error' => '参数不完整']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::summarizeSource($biz, $sid));
}

/* ---------- AI 增强（P1）：知识评估 / 评审助手 / 标签建议 ---------- */
if ($path === '/api/kb/evaluate' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::evaluate($id));
}
if ($path === '/api/kb/review-assist' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::reviewAssist($id));
}
if ($path === '/api/kb/suggest-tags' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $id = (int) ($in['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    json_out(KbAiService::suggestTags($id));
}

/* ---------- 🧠 转知识库（老路 2026-08-21：线索/项目一键转知识，按类别自动挂载分类） ----------
   source_biz: clue / plm_project —— 从源记录提取内容 → 建正式知识条目（approved+published）
   分类自动映射：按源类型匹配知识库分类（可被前端弹层预览修改，AI 分类建议另走 /api/kb/evaluate）
   血缘：kb_lineage(source→kb_entry) + 检索入库（KbService::collectKbEntries 覆盖 kb:id 幂等） */
if ($path === '/api/kb/from-biz' && $method === 'POST') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!Perm::can('kb_entry', 'create', $me)) { json_out(['ok' => false, 'error' => '无创建知识权限']); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    $biz = (string) ($in['source_biz'] ?? ''); $sid = (int) ($in['source_id'] ?? 0);
    $title = trim((string) ($in['title'] ?? '')); $content = (string) ($in['content'] ?? '');
    $type = (string) ($in['type'] ?? 'experience'); $category = (string) ($in['category_name'] ?? '');
    if ($biz === '' || $sid <= 0 || $title === '') { json_out(['ok' => false, 'error' => '参数不完整（来源+标题必填）']); }
    $pdo = Database::pdo();
    // 查源记录
    $entity = $biz === 'clue' ? 'clue' : ($biz === 'plm_project' ? 'plm_project' : '');
    if ($entity === '') { json_out(['ok' => false, 'error' => '来源类型不支持']); }
    $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity=?");
    $st->execute([$sid, $entity]);
    $srcData = json_decode((string) $st->fetchColumn(), true) ?: [];
    if (!$srcData) { json_out(['ok' => false, 'error' => '源记录不存在']); }
    // 未显式传内容 → 从源自动提取
    if ($content === '') {
        if ($biz === 'clue') {
            $content = "线索「" . (string) ($srcData['title'] ?? '') . "」
来源：" . (string) ($srcData['source'] ?? '') . "
类型：" . (string) ($srcData['type'] ?? '')
                . "
优先级：" . (string) ($srcData['priority'] ?? '') . "
描述：" . (string) ($srcData['description'] ?? '')
                . "
预期目标：" . (string) ($srcData['expect_goal'] ?? '') . "
负责人：" . (string) ($srcData['owner_name'] ?? '') . "
部门：" . (string) ($srcData['dept_name'] ?? '');
        } else {
            $content = "项目「" . (string) ($srcData['name'] ?? '') . "」
类型：" . (string) ($srcData['type'] ?? '') . "
阶段：" . (string) ($srcData['phase'] ?? '')
                . "
优先级：" . (string) ($srcData['priority'] ?? '') . "
目标：" . (string) ($srcData['goal'] ?? '')
                . "
负责人：" . (string) ($srcData['manager'] ?? '') . "
部门：" . (string) ($srcData['department'] ?? '') . "
备注：" . (string) ($srcData['remark'] ?? '');
        }
        $content = nl2br(e($content));
    }
    // 自动分类映射（按源类型匹配知识库分类）
    $typeMap = [
        'raw_material' => ['type' => 'raw_material', 'category' => '基础原料', 'weight' => 1.5],
        'process' => ['type' => 'process', 'category' => '炒制熬制', 'weight' => 1.5],
        'failure' => ['type' => 'failure', 'category' => '微生物', 'weight' => 1.5],
        'regulation' => ['type' => 'regulation', 'category' => '国标', 'weight' => 1.5],
        'experience' => ['type' => 'experience', 'category' => '最佳实践', 'weight' => 1.5],
        'recipe_link' => ['type' => 'recipe_link', 'category' => '配方应用', 'weight' => 1.5],
    ];
    // 源类型 → 知识类型映射
    $srcTypeMap = [
        'clue' => ['pre' => '【线索转化】', 'ktype' => 'experience', 'kcat' => '最佳实践'],
        'plm_project' => ['pre' => '【项目沉淀】', 'ktype' => 'experience', 'kcat' => '最佳实践'],
    ];
    if ($type === '' || $category === '') {
        $m = $srcTypeMap[$biz] ?? ['pre' => '【知识】', 'ktype' => 'experience', 'kcat' => '最佳实践'];
        if ($type === '') { $type = $m['ktype']; }
        if ($category === '') { $category = $m['kcat']; }
    }
    $now = date('Y-m-d H:i:s');
    $code = kb_code();
    $d = [
        'code' => $code, 'title' => $title, 'type' => $type, 'category_name' => $category,
        'author' => (string) ($me['name'] ?? $me['username'] ?? ''), 'source' => $biz . '#' . $sid . '（' . (string) ($srcData['title'] ?? $srcData['name'] ?? '') . '）',
        'tags' => $biz === 'clue' ? '线索,转化' : '项目,沉淀', 'content' => $content,
        'audit_status' => 'approved', 'status' => 'published',
        'created_by' => (string) ($me['username'] ?? ''), 'created_name' => (string) ($me['name'] ?? $me['username'] ?? ''),
        'created_at' => $now, 'updated_at' => $now, 'source_biz' => $biz, 'source_id' => $sid,
        'version' => 'v1',  /* 🏷️ 版本管理（老路 2026-08-21：知识库带时间戳和版本） */
    ];
    // 同源不重复（已有知识则返回提示）
    $dup = $pdo->prepare("SELECT id FROM generic_records WHERE entity='kb_entry' AND json_extract(data_json,'$.source_biz')=? AND json_extract(data_json,'$.source_id')=?");
    $dup->execute([$biz, $sid]);
    if ($dup->fetchColumn()) { json_out(['ok' => false, 'error' => '该' . ($biz === 'clue' ? '线索' : '项目') . '已转过知识库（同源不重复）']); }
    $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('kb_entry',?,?,?,?)")
        ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
    $kbid = (int) $pdo->lastInsertId();
    // 🏷️ 版本历史（v1 初始）
    $pdo->prepare("INSERT INTO kb_entry_version (entry_id,version,title,content,change_note,created_by,created_name,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$kbid, 'v1', $title, $content, '转知识库（' . ($biz === 'clue' ? '线索' : '项目') . '#' . $sid . '）', (int) ($me['id'] ?? 0), (string) ($me['name'] ?? $me['username'] ?? ''), $now]);
    // 血缘
    $pdo->prepare("INSERT INTO kb_lineage (from_biz,from_id,to_biz,to_id,relation,weight,note,created_at) VALUES (?,?, 'kb_entry',?, 'derived',?,?,?)")
        ->execute([$biz, $sid, $kbid, $typeMap[$type]['weight'] ?? 1.0, '线索/项目转知识库', $now]);
    // 检索入库（AI 可调用）
    require_once __DIR__ . '/../core/KbService.php';
    KbService::collectKbEntries();
    kb_trace($pdo, 'entry', $kbid, '转知识库', '由' . ($biz === 'clue' ? '线索' : '项目') . '#' . $sid . '转入', '自动挂载分类：' . $category, $me);
    json_out(['ok' => true, 'msg' => '已转入知识库（' . $code . '），分类：' . $category, 'kb_id' => $kbid]);
}

/* ---------- 🏷️ 版本历史（老路 2026-08-21：知识库带时间戳和版本） ---------- */
if ($path === '/api/kb/versions' && $method === 'GET') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0); if ($id <= 0) { json_out(['ok' => false, 'error' => 'ID必填']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT version, change_note, created_name, created_at FROM kb_entry_version WHERE entry_id=? ORDER BY id DESC");
    $st->execute([$id]);
    json_out(['ok' => true, 'versions' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* ---------- 分类树 ---------- */
if ($path === '/api/kb/cats' && $method === 'GET') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $cats = (function() use ($pdo) { try { require_once __DIR__ . '/../core/RefReadService.php'; $r = RefReadService::read('kb_category'); if (is_array($r)) { usort($r, fn($a,$b)=>[(int)($a['sort']??0),(int)($a['id']??0)]<=>[(int)($b['sort']??0),(int)($b['id']??0)]); return $r; } } catch (Throwable $e) {} error_log('[G1] kb_category 列表引用失败，降级本地'); return $pdo->query("SELECT * FROM kb_category ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC); })();
    json_out(['ok' => true, 'cats' => $cats]);
}

/* ---------- 统计 ---------- */
if ($path === '/api/kb/stats' && $method === 'GET') {
    $me = kb_me(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $total = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='kb_entry'")->fetchColumn();
    $pub = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='kb_entry' AND data_json LIKE '%\"status\":\"published\"%'")->fetchColumn();
    $todo = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='kb_entry' AND (data_json LIKE '%\"audit_status\":\"pending\"%' OR data_json LIKE '%\"audit_status\":\"reviewed\"%')")->fetchColumn();
    $drafts = (int) $pdo->query("SELECT COUNT(*) FROM kb_draft WHERE deleted_at IS NULL AND status IN ('draft','pending')")->fetchColumn();
    json_out(['ok' => true, 'stats' => ['total' => $total, 'published' => $pub, 'todo' => $todo, 'drafts' => $drafts]]);
}
