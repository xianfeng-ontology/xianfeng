<?php
/* ---------------- 📚 字典中心 API（一切皆可配置 · 第一块底子） ---------------- */
if ($path === '/api/dicts' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = Database::pdo()->query('SELECT * FROM dict_meta ORDER BY dict_key, weight DESC, use_count DESC, sort')->fetchAll(PDO::FETCH_ASSOC);
    $groups = [];
    foreach ($rows as $r) {
        $k = $r['dict_key'];
        if (!isset($groups[$k])) { $groups[$k] = ['dict_key' => $k, 'dict_name' => $r['dict_name'], 'items' => []]; }
        $groups[$k]['items'][] = $r;
    }
    json_out(['ok' => true, 'groups' => array_values($groups), 'total' => count($rows)]);
}
if ($path === '/api/dicts' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');

    if ($action === 'add' || $action === 'update') {
        $key = trim((string) ($d['dict_key'] ?? ''));
        $name = trim((string) ($d['dict_name'] ?? ''));
        $code = trim((string) ($d['code'] ?? ''));
        $label = trim((string) ($d['label'] ?? ''));
        $sort = (int) ($d['sort'] ?? 0);
        $remark = trim((string) ($d['remark'] ?? ''));
        if ($key === '' || $code === '' || $label === '') { json_out(['ok' => false, 'error' => '字典编码/选项值/显示名必填']); }
        if ($action === 'add') {
            try {
                $pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,remark,scope,owner_entity,created_at,updated_at) VALUES (?,?,?,?,?,1,0,?,?,?,?,?,?)')
                    ->execute([$key, $name, $code, $label, $sort, 'user', $remark, (string) ($d['scope'] ?? 'global'), (string) ($d['owner_entity'] ?? ''), $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '字典项已存在（' . $key . '/' . $code . '）']); }
        } else {
            $pdo->prepare('UPDATE dict_meta SET dict_key=?,dict_name=?,code=?,label=?,sort=?,remark=?,scope=?,owner_entity=?,updated_at=? WHERE id=?')
                ->execute([$key, $name, $code, $label, $sort, $remark, (string) ($d['scope'] ?? 'global'), (string) ($d['owner_entity'] ?? ''), $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    /* 🆕 新建字典键（实体中心字段内联：只建键+名+作用域，条目后续在字典中心补充） */
    if ($action === 'new_key') {
        $key = trim((string) ($d['dict_key'] ?? ''));
        $name = trim((string) ($d['dict_name'] ?? $key));
        $scope = in_array((string) ($d['scope'] ?? 'global'), ['global', 'private'], true) ? (string) $d['scope'] : 'global';
        $owner = trim((string) ($d['owner_entity'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $key)) { json_out(['ok' => false, 'error' => '字典键须为英文小写标识符']); }
        $st = $pdo->prepare('SELECT COUNT(*) FROM dict_meta WHERE dict_key=?');
        $st->execute([$key]);
        if ($st->fetchColumn()) { json_out(['ok' => false, 'error' => '字典键已存在：' . $key]); }
        $pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,scope,owner_entity,enabled,created_at,updated_at) VALUES (?,?,?,?,0,1,0,?,?,?,1,?,?)')
            ->execute([$key, $name, '', '', 'user', $scope, $owner, $now, $now]);
        json_out(['ok' => true, 'dict_key' => $key]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE dict_meta SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM dict_meta WHERE id=? AND source != ?')->execute([$id, 'seed']);
        json_out(['ok' => true, 'protected' => $pdo->rowCount() === 0]);
    }
    if ($action === 'use') {
        // 自增长核心：记录一次使用 → 权重按使用次数递增 → 选项自动上浮
        $pdo->prepare('UPDATE dict_meta SET use_count = use_count + 1, weight = 1.0 + (use_count + 1) * 0.05, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
