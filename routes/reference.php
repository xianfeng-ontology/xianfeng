<?php
/* ============================================================
 * 引用控件 API（form/kb/report 引用 · 上下文血脉）
 * - GET /api/ref/options?type=&src=  可选引用列表（当前用户数据域权限过滤）
 * - GET /api/ref/detail?type=&id=&src=  引用详情（数据域权限 + 敏感字段 secLevel 掩码）
 * 权限铁律：列表=申请者权限内；详情=当前用户权限（审批人有权限显示原始数据）
 * ============================================================ */

/* ---------------- 可选引用列表（申请者选择时） ---------------- */
if ($path === '/api/ref/options' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $type = (string) ($_GET['type'] ?? 'form');
    $src = trim((string) ($_GET['src'] ?? ''));
    $kw = trim((string) ($_GET['kw'] ?? ''));
    $pdo = Database::pdo();
    $items = [];

    if ($type === 'form' && $src !== '') {
        $st = $pdo->prepare('SELECT code, name, entity FROM form_defs WHERE code=? AND enabled=1');
        $st->execute([$src]);
        $form = $st->fetch(PDO::FETCH_ASSOC);
        if ($form) {
            $entity = (string) $form['entity'];
            require_once __DIR__ . '/../core/Perm.php';
            $perm = Perm::navFilter($entity, $me); // 数据域权限：null=全见 / [field, value]
            $sql = 'SELECT id, data_json FROM generic_records WHERE entity=?';
            $args = [$entity];
            if (is_array($perm)) {
                // 参数化 json_extract（field 来自配置，白名单化：仅 alnum/下划线）
                $field = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $perm[0]);
                if ($field !== '') { $sql .= ' AND json_extract(data_json, ?) = ?'; $args[] = '$.' . $field; $args[] = (string) $perm[1]; }
            }
            $sql .= ' ORDER BY id DESC LIMIT 50';
            $recs = $pdo->prepare($sql); $recs->execute($args);
            foreach ($recs->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['data_json'], true) ?: [];
                $title = (string) ($d['title'] ?? ($d['name'] ?? ('#' . $r['id'])));
                $code = (string) ($d['code'] ?? '');
                $sum = '';
                foreach ($d as $k => $v) { if (is_string($v) && $v !== '' && !in_array($k, ['code', 'status', '_subs'], true)) { $sum .= $v . ' '; if (mb_strlen($sum) > 60) { break; } } }
                $items[] = ['id' => (int) $r['id'], 'code' => $code, 'title' => mb_substr($title, 0, 40), 'summary' => mb_substr(trim($sum), 0, 80), 'type' => 'form', 'src' => $src];
            }
        }
    } elseif ($type === 'kb') {
        require_once __DIR__ . '/../core/KbService.php';
        $docs = KbService::search($kw !== '' ? $kw : '知识', 30);
        foreach ($docs as $d) {
            $items[] = ['id' => (int) $d['id'], 'code' => '', 'title' => mb_substr((string) $d['title'], 0, 40), 'summary' => mb_substr((string) $d['content'], 0, 80), 'type' => 'kb', 'src' => 'kb'];
        }
    } elseif ($type === 'report') {
        try {
            $rps = $pdo->query('SELECT id, code, name FROM report_meta WHERE enabled=1 ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rps as $r) {
                $items[] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'title' => (string) $r['name'], 'summary' => '', 'type' => 'report', 'src' => 'report'];
            }
        } catch (Throwable $e) {}
    }
    json_out(['ok' => true, 'items' => $items]);
}

/* ---------------- 引用详情（审批人/申请者查看，敏感字段按权限掩码） ---------------- */
if ($path === '/api/ref/detail' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $type = (string) ($_GET['type'] ?? 'form');
    $id = (int) ($_GET['id'] ?? 0);
    $src = trim((string) ($_GET['src'] ?? ''));
    $pdo = Database::pdo();

    if ($type === 'form' && $src !== '') {
        $st = $pdo->prepare('SELECT code, name, entity FROM form_defs WHERE code=? AND enabled=1');
        $st->execute([$src]);
        $form = $st->fetch(PDO::FETCH_ASSOC);
        if (!$form) { json_out(['ok' => false, 'error' => '引用的表单不存在']); }
        $entity = (string) $form['entity'];
        require_once __DIR__ . '/../core/Perm.php';
        $perm = Perm::navFilter($entity, $me);
        $sql = 'SELECT data_json FROM generic_records WHERE id=? AND entity=?';
        $args = [$id, $entity];
        if (is_array($perm)) {
            $field = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $perm[0]);
            if ($field !== '') { $sql .= ' AND json_extract(data_json, ?) = ?'; $args[] = '$.' . $field; $args[] = (string) $perm[1]; }
        }
        $rec = $pdo->prepare($sql); $rec->execute($args);
        $row = $rec->fetch(PDO::FETCH_ASSOC);
        if (!$row) { json_out(['ok' => false, 'error' => '无权查看该引用或数据不存在']); }
        $d = json_decode((string) $row['data_json'], true) ?: [];
        // 字段渲染：field_meta + fieldMode 敏感掩码（write/read=原始，mask=***，hidden=隐藏）
        $fields = [];
        try {
            $fm = $pdo->prepare('SELECT field, label, ftype, sec_level FROM field_meta WHERE entity=? AND enabled=1');
            $fm->execute([$entity]);
            foreach ($fm->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $mode = Perm::fieldMode($entity, (string) $f['field'], $me);
                if ($mode === 'hidden') { continue; }
                $val = (string) ($d[$f['field']] ?? '');
                if ($mode === 'mask' && $val !== '') { $val = '••••••'; }
                if ($val === '') { continue; }
                $fields[] = ['label' => (string) ($f['label'] ?: $f['field']), 'value' => $val, 'masked' => $mode === 'mask'];
            }
        } catch (Throwable $e) { /* 无字段定义时退化为键值 */ }
        if (!$fields) {
            foreach ($d as $k => $v) { if (is_string($v) && $v !== '' && !in_array($k, ['code', 'status', '_subs'], true)) { $fields[] = ['label' => $k, 'value' => $v, 'masked' => false]; } }
        }
        json_out(['ok' => true, 'type' => 'form', 'title' => (string) ($d['title'] ?? ($d['name'] ?? ('#' . $id))), 'code' => (string) ($d['code'] ?? ''), 'form_name' => (string) $form['name'], 'fields' => $fields]);
    } elseif ($type === 'kb') {
        $st = $pdo->prepare('SELECT title, content, dtype FROM kb_docs WHERE id=?');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { json_out(['ok' => false, 'error' => '知识库条目不存在']); }
        json_out(['ok' => true, 'type' => 'kb', 'title' => (string) $d['title'], 'code' => '', 'form_name' => '知识库', 'fields' => [['label' => '内容', 'value' => (string) $d['content'], 'masked' => false]]]);
    } elseif ($type === 'report') {
        $st = $pdo->prepare('SELECT code, name FROM report_meta WHERE id=?');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { json_out(['ok' => false, 'error' => '报表不存在']); }
        json_out(['ok' => true, 'type' => 'report', 'title' => (string) $d['name'], 'code' => (string) $d['code'], 'form_name' => '报表', 'fields' => []]);
    }
    json_out(['ok' => false, 'error' => '无效引用']);
}
