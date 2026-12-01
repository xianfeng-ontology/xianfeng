<?php
/* ---------------- 🧬 本体中心 API（分类本体建模：树无限层级 + 节点多域属性 + 属性模板 + AI 建模 + APP 权限） ---------------- */
if ($path === '/api/ontology' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $u = (string) ($me['username'] ?? '');
    $isAdmin = ($me['role'] ?? '') === 'admin';
    $defs = [];
    foreach ($pdo->query('SELECT * FROM ontology_defs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $d) {
        /* 权限：admin 全见；viewable 空=公开；否则仅可见用户 */
        $view = json_decode((string) ($d['viewable'] ?? '[]'), true) ?: [];
        if (!$isAdmin && $view && !in_array($u, $view, true)) { continue; }
        $d['domain'] = json_decode((string) $d['domain'], true) ?: [];
        $d['viewable'] = $view;
        $nodes = $pdo->prepare('SELECT * FROM ontology_nodes WHERE ontology_id=? ORDER BY sort, id'); $nodes->execute([$d['id']]);
        $d['nodes'] = $nodes->fetchAll(PDO::FETCH_ASSOC);
        foreach ($d['nodes'] as &$n) { $n['attrs'] = json_decode((string) ($n['attrs_json'] ?? '{}'), true) ?: []; unset($n['attrs_json']); }
        $tpl = $pdo->prepare('SELECT * FROM ontology_attr_tpl WHERE ontology_id=? ORDER BY domain, sort'); $tpl->execute([$d['id']]);
        $d['tpl'] = $tpl->fetchAll(PDO::FETCH_ASSOC);
        $defs[] = $d;
    }
    /* 用户列表（权限配置用，admin 才返回） */
    $users = [];
    if ($isAdmin) {
        foreach ($pdo->query('SELECT username FROM portal_users ORDER BY username')->fetchAll(PDO::FETCH_COLUMN) as $x) { $users[] = $x; }
    }
    json_out(['ok' => true, 'ontologies' => $defs, 'users' => $users, 'is_admin' => $isAdmin]);
}
if ($path === '/api/ontology' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $u = (string) ($me['username'] ?? '');
    if ($action === 'add_onto' || $action === 'update_onto') {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '本体名称必填']); }
        $id = (int) ($d['id'] ?? 0);
        $domain = json_encode((array) ($d['domain'] ?? []), JSON_UNESCAPED_UNICODE);
        $viewable = json_encode((array) ($d['viewable'] ?? []), JSON_UNESCAPED_UNICODE);
        if ($action === 'add_onto') {
            try {
                $pdo->prepare('INSERT INTO ontology_defs (code,name,description,icon,domain,viewable,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,1,?,?,?)')
                    ->execute([trim((string) ($d['code'] ?? ('onto_' . time()))), $name, trim((string) ($d['description'] ?? '')), trim((string) ($d['icon'] ?? '🧬')), $domain, $viewable, $u, $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '本体代号已存在']); }
        } else {
            $pdo->prepare('UPDATE ontology_defs SET name=?,description=?,icon=?,domain=?,viewable=?,updated_at=? WHERE id=?')
                ->execute([$name, trim((string) ($d['description'] ?? '')), trim((string) ($d['icon'] ?? '🧬')), $domain, $viewable, $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle_onto') {
        $pdo->prepare('UPDATE ontology_defs SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, (int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete_onto') {
        $id = (int) ($d['id'] ?? 0);
        $pdo->prepare('DELETE FROM ontology_nodes WHERE ontology_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM ontology_attr_tpl WHERE ontology_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM ontology_defs WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    if ($action === 'add_node' || $action === 'update_node') {
        $ontoId = (int) ($d['ontology_id'] ?? 0);
        $name = trim((string) ($d['name'] ?? ''));
        if ($ontoId <= 0 || $name === '') { json_out(['ok' => false, 'error' => '本体与节点名称必填']); }
        $id = (int) ($d['id'] ?? 0);
        $parentId = (int) ($d['parent_id'] ?? 0);
        $fields = [$name, trim((string) ($d['code'] ?? '')), trim((string) ($d['description'] ?? '')), trim((string) ($d['icon'] ?? '')), trim((string) ($d['color'] ?? '')), (int) ($d['sort'] ?? 0)];
        if ($action === 'add_node') {
            $pdo->prepare('INSERT INTO ontology_nodes (ontology_id,parent_id,code,name,description,icon,color,sort,status,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$ontoId, $parentId, ...$fields, 'N', $u, $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE ontology_nodes SET name=?,code=?,description=?,icon=?,color=?,sort=?,updated_at=? WHERE id=?')
                ->execute([...$fields, $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'delete_node') {
        $id = (int) ($d['id'] ?? 0);
        $ids = [$id];
        /* 级联收集子孙 */
        do {
            $st = $pdo->prepare('SELECT id FROM ontology_nodes WHERE parent_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $children = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            if (!$children) { break; }
            $ids = array_merge($ids, $children);
        } while (true);
        $pdo->prepare('DELETE FROM ontology_nodes WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
        json_out(['ok' => true, 'deleted' => count($ids)]);
    }
    if ($action === 'save_attrs') {
        $pdo->prepare('UPDATE ontology_nodes SET attrs_json=?,updated_at=? WHERE id=?')
            ->execute([json_encode((array) ($d['attrs'] ?? []), JSON_UNESCAPED_UNICODE), $now, (int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    if ($action === 'save_tpl') {
        $ontoId = (int) ($d['ontology_id'] ?? 0);
        $pdo->prepare('DELETE FROM ontology_attr_tpl WHERE ontology_id=?')->execute([$ontoId]);
        $st = $pdo->prepare('INSERT INTO ontology_attr_tpl (ontology_id,domain,attr_key,attr_label,attr_type,required,sort) VALUES (?,?,?,?,?,?,?)');
        foreach ((array) ($d['tpl'] ?? []) as $i => $t) {
            if (trim((string) ($t['attr_key'] ?? '')) === '') { continue; }
            $st->execute([$ontoId, trim((string) ($t['domain'] ?? '通用')), trim((string) $t['attr_key']), trim((string) ($t['attr_label'] ?? $t['attr_key'])), trim((string) ($t['attr_type'] ?? 'text')), (int) ($t['required'] ?? 0) ? 1 : 0, $i]);
        }
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
/* 🤖 本体 AI：生成分类树 / 节点解释 / JSON 修复 */
if ($path === '/api/ontology/ai' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $u = (string) ($me['username'] ?? '');
    if ($action === 'gen_tree') {
        $desc = trim((string) ($d['desc'] ?? ''));
        $ontoId = (int) ($d['ontology_id'] ?? 0);
        if ($desc === '' || $ontoId <= 0) { json_out(['ok' => false, 'error' => '缺少参数']); }
        $prompt = "你是分类本体建模专家。根据用户描述，设计一个分类树（分类标注与解释用），严格输出 JSON（不要任何其他文字/markdown）：\n"
            . "{\"tree\":[{\"name\":\"节点名\",\"description\":\"该分类的说明/解释\",\"children\":[{\"name\":\"...\",\"description\":\"...\",\"children\":[]}]}]}\n"
            . "规则：1)层级 2~4 层、每层 3~8 个节点，符合实际业务；2)每个节点必须有 description（解释该分类的含义/边界）；3)名称简短准确。\n用户描述：{$desc}";
        $r = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.3, 'max_tokens' => 3000], 'pro');
        if (!$r) { json_out(['ok' => false, 'error' => 'AI 生成失败（无可用 LLM）']); }
        $json = trim((string) $r['content']);
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $json, $m)) { $json = trim($m[1]); }
        $pos = strpos($json, '{');
        if ($pos > 0) { $json = substr($json, $pos); }
        $arr = json_decode($json, true);
        if (!is_array($arr) || !isset($arr['tree'])) { json_out(['ok' => false, 'error' => 'AI 返回无法解析：' . mb_substr((string) $r['content'], 0, 160)]); }
        /* 建节点（递归） */
        $st = $pdo->prepare('INSERT INTO ontology_nodes (ontology_id,parent_id,code,name,description,icon,sort,status,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $nCount = 0;
        $build = function (array $nodes, int $parentId) use (&$build, &$st, &$nCount, $ontoId, $u, $now, $pdo) {
            $sort = 10;
            foreach ($nodes as $nd) {
                $st->execute([$ontoId, $parentId, '', trim((string) ($nd['name'] ?? '未命名')), trim((string) ($nd['description'] ?? '')), '📁', $sort, 'N', $u, $now, $now]);
                $nid = (int) $pdo->lastInsertId();
                $nCount++;
                if (!empty($nd['children']) && is_array($nd['children'])) { $build($nd['children'], $nid); }
                $sort += 10;
            }
        };
        $build($arr['tree'], (int) ($d['parent_id'] ?? 0));
        json_out(['ok' => true, 'nodes' => $nCount]);
    }
    if ($action === 'explain') {
        $name = trim((string) ($d['name'] ?? ''));
        $ontoName = trim((string) ($d['ontology_name'] ?? '分类'));
        if ($name === '') { json_out(['ok' => false, 'error' => '缺少节点名']); }
        $prompt = "你是分类本体专家。为「{$ontoName}」中的分类节点「{$name}」写一段解释（50~120字）：说明它的含义、包含范围、与相邻分类的区别。直接输出文字，不要标题。";
        $r = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.4, 'max_tokens' => 500]);
        json_out($r ? ['ok' => true, 'text' => (string) $r['content']] : ['ok' => false, 'error' => 'AI 解释失败']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
