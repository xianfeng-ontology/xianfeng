<?php
/* ---------------- 🧩 字段中心 API（字段可定义可配置 + 通用 CRUD） ---------------- */
/* 🔒 F1 修复（掘其用 2026-09-16）：设计态闸类【无条件加载】—— 原仅在窄条件分支 require，致 /api/perms 等端点 Fatal「Class "DesignAccess" not found」 */
require_once __DIR__ . '/../core/DesignAccess.php';
/* 🔒 P3 克隆：字段【定义类】写入强制闸 */
if ($path === '/api/fields' && $method === 'POST') { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('字段管理'); }
if ($path === '/api/fields' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $entities = [];
    foreach ($pdo->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $entities[] = ['entity' => $e['entity'], 'fields' => (int) $e['c']];
    }
    json_out(['ok' => true, 'entities' => $entities]);
}
if ($path === '/api/fields' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $entity = trim((string) ($d['entity'] ?? ''));
        $field = trim((string) ($d['field'] ?? ''));
        $label = trim((string) ($d['label'] ?? ''));
        $ftype = (string) ($d['ftype'] ?? 'text');
        $dk = trim((string) ($d['dict_key'] ?? ''));
        $req = (int) ($d['required'] ?? 0);
        $mask = (int) ($d['mask'] ?? 0);
        $sort = (int) ($d['sort'] ?? 0);
        if ($entity === '' || $field === '' || $label === '') { json_out(['ok' => false, 'error' => '实体/字段/显示名必填']); }
        if ($action === 'add') {
            try {
                $pdo->prepare('INSERT INTO field_meta (entity,field,label,ftype,dict_key,required,mask,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?)')
                    ->execute([$entity, $field, $label, $ftype, $dk, $req, $mask, $sort, $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '字段已存在（' . $entity . '/' . $field . '）']); }
        } else {
            $pdo->prepare('UPDATE field_meta SET entity=?,field=?,label=?,ftype=?,dict_key=?,required=?,mask=?,sort=?,updated_at=? WHERE id=?')
                ->execute([$entity, $field, $label, $ftype, $dk, $req, $mask, $sort, $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE field_meta SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM field_meta WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 通用 CRUD：数据完全由 field_meta 驱动（加字段=自动增列） */
if ($path === '/api/gen-data' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $entity = (string) ($_GET['entity'] ?? '');
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort');
    $st->execute([$entity]);
    $fields = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$fields) { json_out(['ok' => true, 'entity' => $entity, 'fields' => [], 'records' => [], 'dicts' => []]); }
    $dkList = [];
    foreach ($fields as $f) { if ($f['dict_key'] !== '') { $dkList[] = $f['dict_key']; } }
    $dicts = [];
    if ($dkList) {
        $ph = implode(',', array_fill(0, count($dkList), '?'));
        $ds = $pdo->prepare("SELECT dict_key, code, label FROM dict_meta WHERE dict_key IN ($ph) AND enabled=1");
        $ds->execute($dkList);
        foreach ($ds->fetchAll(PDO::FETCH_ASSOC) as $dd) { $dicts[$dd['dict_key']][] = $dd; }
    }
    $rs = $pdo->prepare('SELECT * FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200');
    $rs->execute([$entity]);
    $records = [];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $records[] = ['id' => (int) $r['id'], 'data' => json_decode((string) $r['data_json'], true) ?: [], 'created_at' => $r['created_at'], 'created_by' => $r['created_by']];
    }
    json_out(['ok' => true, 'entity' => $entity, 'fields' => $fields, 'records' => $records, 'dicts' => $dicts]);
}
/* 🔐 三级权限规则 API（字段/页签/导航数据） */
if ($path === '/api/perms' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $entity = (string) ($_GET['entity'] ?? '');
    $pdo = Database::pdo();
    if ($entity === '') { json_out(['ok' => true, 'rules' => []]); }
    $st = $pdo->prepare('SELECT * FROM perm_rules WHERE entity=? ORDER BY id'); $st->execute([$entity]);
    json_out(['ok' => true, 'rules' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}
if ($path === '/api/perms' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add') {
        $pdo->prepare('INSERT INTO perm_rules (obj_type,obj_key,entity,roles,mode,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,1,?,?,?)')
            ->execute([
                (string) ($d['obj_type'] ?? 'field'), (string) ($d['obj_key'] ?? ''),
                (string) ($d['entity'] ?? ''), (string) ($d['roles'] ?? ''),
                (string) ($d['mode'] ?? 'write'), (string) ($me['username'] ?? ''), $now, $now,
            ]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM perm_rules WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

if ($path === '/api/gen-data' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $entity = trim((string) ($d['entity'] ?? ''));
    $id = (int) ($d['id'] ?? 0);
    $data = (array) ($d['data'] ?? []);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $meUser = (string) ($me['username'] ?? '');
    if ($action === 'add' || $action === 'update') {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES (?,?,?,?,?)')
                ->execute([$entity, $json, $meUser, $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE generic_records SET data_json=?,updated_at=? WHERE id=? AND entity=?')
                ->execute([$json, $now, $id, $entity]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM generic_records WHERE id=? AND entity=?')->execute([$id, $entity]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
