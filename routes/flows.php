<?php
/* ---------------- 🔀 流程中心 API（FlowEngine 流程引擎：边驱动 + 节点/边编排） ---------------- */
require_once __DIR__ . '/../core/FlowEngine.php';
/* 🔒 P3 克隆：流程【定义类】写入强制闸（⛔ 不含使用态 run/transfer/remind/todo/monitor） */if ($method === 'POST' && in_array($path, ['/api/flows', '/api/flows/save-graph', '/api/flows/toggle', '/api/flows/clone'], true)) { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('流程设计器'); }
/* 流程定义 + 节点 */
if ($path === '/api/flows' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $defs = [];
    foreach ($pdo->query("SELECT * FROM flow_defs ORDER BY (created_by='system') DESC, id")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step'); $ns->execute([$d['id']]);
        $d['nodes'] = $ns->fetchAll(PDO::FETCH_ASSOC);
        $defs[] = $d;
    }
    json_out(['ok' => true, 'flows' => $defs]);
}
if ($path === '/api/flows' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '流程名称必填']); }
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
                ->execute([$name, trim((string) ($d['biz_type'] ?? '')), trim((string) ($d['description'] ?? '')), (string) ($me['username'] ?? ''), $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE flow_defs SET name=?,biz_type=?,description=?,updated_at=? WHERE id=?')
                ->execute([$name, trim((string) ($d['biz_type'] ?? '')), trim((string) ($d['description'] ?? '')), $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE flow_defs SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM flow_defs WHERE id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM flow_nodes WHERE flow_id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    /* ⚡ 标准四步流程模板（业务域内表单）：提交 → 复核 → 审核 → 核定（user→reviewer→manager→director） */
    if ($action === 'std_flow') {
        $formCode = trim((string) ($d['form_code'] ?? ''));
        if ($formCode === '') { json_out(['ok' => false, 'error' => '表单代号必填']); }
        $fs = $pdo->prepare('SELECT id, name, flow_id FROM form_defs WHERE code=?');
        $fs->execute([$formCode]);
        $form = $fs->fetch(PDO::FETCH_ASSOC);
        if (!$form) { json_out(['ok' => false, 'error' => '表单不存在']); }
        if ((int) $form['flow_id'] > 0) { json_out(['ok' => false, 'error' => '该表单已绑定流程']); }
        // 幂等：同名标准流程已存在则复用
        $stF = $pdo->prepare("SELECT id FROM flow_defs WHERE name=? AND biz_type=? AND created_by='system'");
        $stF->execute([$form['name'] . '标准流程', $formCode]);
        $fid = (int) $stF->fetchColumn();
        if (!$fid) {
            $pdo->prepare("INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,'system',?,?)")
                ->execute([$form['name'] . '标准流程', $formCode, '业务域标准流程：提交 → 复核 → 审核 → 核定', $now, $now]);
            $fid = (int) $pdo->lastInsertId();
            $stdNodes = [
                [1, 'user', '提交', '发起人提交'],
                [2, 'reviewer', '复核', '主管复核'],
                [3, 'manager', '审核', '经理审核'],
                [4, 'director', '核定', '总监核定'],
            ];
            foreach ($stdNodes as $n) {
                $pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,node_type,mode,assignees,x,y,agent_mode,created_at) VALUES (?,?,?,?,?,'approve','single','[]',?,?, 'suggest', ?)")
                    ->execute([$fid, $n[0], $n[1], $n[2], $n[3], 60 + ($n[0] - 1) * 240, 60, $now]);
            }
        }
        $pdo->prepare('UPDATE form_defs SET flow_id=?, updated_at=? WHERE code=?')->execute([$fid, $now, $formCode]);
        json_out(['ok' => true, 'flow_id' => $fid]);
    }
    /* 节点编排（G1 扩展：node_type/mode/assignees/timeout/坐标/api_config/skip_rules） */
    if ($action === 'node_add' || $action === 'node_update') {
        $flowId = (int) ($d['flow_id'] ?? 0);
        $step = (int) ($d['step'] ?? 1);
        $role = trim((string) ($d['role_key'] ?? 'reviewer'));
        $nodeName = trim((string) ($d['node_name'] ?? ''));
        if ($flowId === 0 || $nodeName === '') { json_out(['ok' => false, 'error' => '流程与节点名必填']); }
        $nodeType = trim((string) ($d['node_type'] ?? 'approve'));
        $mode = trim((string) ($d['mode'] ?? 'single'));
        $assignees = is_array($d['assignees'] ?? null) ? json_encode($d['assignees'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['assignees'] ?? ''));
        $timeout = (int) ($d['timeout_hours'] ?? 0);
        $x = (int) ($d['x'] ?? 0);
        $y = (int) ($d['y'] ?? 0);
        $apiCfg = is_array($d['api_config'] ?? null) ? json_encode($d['api_config'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['api_config'] ?? ''));
        $skipRules = is_array($d['skip_rules'] ?? null) ? json_encode($d['skip_rules'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['skip_rules'] ?? ''));
        if ($action === 'node_add') {
            $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,created_at,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$flowId, $step, $role, $nodeName, trim((string) ($d['note'] ?? '')), $now, $nodeType, $mode, $assignees, $timeout, $x, $y, $apiCfg, $skipRules]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE flow_nodes SET step=?,role_key=?,node_name=?,note=?,node_type=?,mode=?,assignees=?,timeout_hours=?,x=?,y=?,api_config=?,skip_rules=? WHERE id=?')
                ->execute([$step, $role, $nodeName, trim((string) ($d['note'] ?? '')), $nodeType, $mode, $assignees, $timeout, $x, $y, $apiCfg, $skipRules, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'node_delete') {
        $pdo->prepare('DELETE FROM flow_nodes WHERE id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM flow_edges WHERE from_node=? OR to_node=?')->execute([$id, $id]);
        json_out(['ok' => true]);
    }
    /* 边编排（G1：流程连线 + 条件） */
    if ($action === 'edge_add') {
        $flowId = (int) ($d['flow_id'] ?? 0);
        $fromNode = (int) ($d['from_node'] ?? 0);
        $toNode = (int) ($d['to_node'] ?? 0);
        $cond = is_array($d['condition'] ?? null) ? json_encode($d['condition'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['condition'] ?? ''));
        if ($flowId === 0 || $fromNode === 0 || $toNode === 0) { json_out(['ok' => false, 'error' => '流程与起止节点必填']); }
        $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$flowId, $fromNode, $toNode, $cond, (int) ($d['priority'] ?? 0), $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    if ($action === 'edge_update') {
        $toNode = (int) ($d['to_node'] ?? 0);
        $cond = is_array($d['condition'] ?? null) ? json_encode($d['condition'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['condition'] ?? ''));
        $pdo->prepare('UPDATE flow_edges SET to_node=?,condition_json=?,priority=? WHERE id=?')
            ->execute([$toNode, $cond, (int) ($d['priority'] ?? 0), $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'edge_delete') {
        $pdo->prepare('DELETE FROM flow_edges WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 流程实例：发起 / 审批 / 列表 / 待办 */
if ($path === '/api/flows/run' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $insts = [];
    foreach ($pdo->query('SELECT * FROM flow_instances ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $fn = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? AND step=?'); $fn->execute([$it['flow_id'], $it['current_step']]);
        $cur = $fn->fetch(PDO::FETCH_ASSOC);
        $fl = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? ORDER BY id'); $fl->execute([$it['id']]);
        $it['current_node'] = $cur ? $cur['node_name'] : '';
        $it['current_role'] = $cur ? $cur['role_key'] : '';
        $it['logs'] = $fl->fetchAll(PDO::FETCH_ASSOC);
        $insts[] = $it;
    }
    json_out(['ok' => true, 'instances' => $insts]);
}
if ($path === '/api/flows/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $meUser = (string) ($me['username'] ?? '');
    $meRole = (string) ($me['role'] ?? '');
    if ($action === 'start') {
        $flowId = (int) ($d['flow_id'] ?? 0);
        $bizId = (int) ($d['biz_id'] ?? 0);
        if ($flowId === 0) { json_out(['ok' => false, 'error' => '请选择流程']); }
        $pdo->prepare('INSERT INTO flow_instances (flow_id,biz_type,biz_id,biz_code,current_step,status,created_by,created_at,updated_at) VALUES (?,?,?,?,1,?,?,?,?)')
            ->execute([$flowId, trim((string) ($d['biz_type'] ?? '')), $bizId, trim((string) ($d['biz_code'] ?? '')), 'pending', $meUser, $now, $now]);
        $iid = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,1,?,?,?,?,?)')
            ->execute([$iid, 'creator', $meUser, 'approve', '发起流程：' . trim((string) ($d['biz_code'] ?? '')), $now]);
        json_out(['ok' => true, 'id' => $iid]);
    }
    if ($action === 'approve' || $action === 'reject') {
        $iid = (int) ($d['id'] ?? 0);
        $comment = trim((string) ($d['comment'] ?? ''));
        $seal = trim((string) ($d['seal'] ?? ''));
        $source = trim((string) ($d['source'] ?? 'system'));
        // 引擎处理（边驱动 + 权限 + 日志）
        $r = FlowEngine::run($iid, $action, $me, $comment, $seal, $source);
        json_out($r);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 流程图加载（G1：编排器/管理台用，含节点+边+旧线性转换标记） */
if ($path === '/api/flows/graph' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $flowId = (int) ($_GET['id'] ?? 0);
    $graph = FlowEngine::load($flowId);
    if (!$graph) { json_out(['ok' => false, 'error' => '流程不存在']); }
    json_out(['ok' => true, 'flow' => $graph['flow'], 'nodes' => $graph['nodes'], 'edges' => $graph['edges'], 'legacy' => $graph['legacy']]);
}

/* G2 整图保存（事务：edges 重建 + nodes 按 id 更新/新增/安全删除 + 可达性校验） */
if ($path === '/api/flows/save-graph' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => '仅设计态角色（admin/developer）可编辑流程']); }   /* 🔒 P5：放开 developer（原 admin-only） */
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $flowId = (int) ($d['flow_id'] ?? 0);
    $nodes = is_array($d['nodes'] ?? null) ? $d['nodes'] : [];
    $edges = is_array($d['edges'] ?? null) ? $d['edges'] : [];
    $name = trim((string) ($d['name'] ?? ''));
    $startId = (int) ($d['start_id'] ?? -1);
    $endId = (int) ($d['end_id'] ?? -2);
    if ($flowId === 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo = Database::pdo();
    // 流程名更新（新流程先建）
    if ($flowId < 0) {
        $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
            ->execute([$name !== '' ? $name : '未命名流程', 'form', '可视化编排', (string) ($me['username'] ?? ''), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $flowId = (int) $pdo->lastInsertId();
    } elseif ($name !== '') {
        $pdo->prepare('UPDATE flow_defs SET name=?,updated_at=? WHERE id=?')->execute([$name, date('Y-m-d H:i:s'), $flowId]);
    }
    // 虚拟 start/end 节点不入库（仅用于画布），先记录其 id 与真实节点的关系
    $realNodes = array_values(array_filter($nodes, fn($n) => (int) ($n['id'] ?? 0) !== $startId && (int) ($n['id'] ?? 0) !== $endId));
    $virtual = array_values(array_filter($nodes, fn($n) => (int) ($n['id'] ?? 0) === $startId || (int) ($n['id'] ?? 0) === $endId));
    // 可达性校验（用真实节点图 + 虚拟起点补边；新节点负 id 暂用 -1000+i 占位）
    $tmpMap = [];
    $tmpId = -1000;
    foreach ($realNodes as $rn) { $tmpMap[(int) ($rn['id'] ?? 0)] = $tmpId++; }
    $vgNodes = array_map(fn($rn) => ['id' => $tmpMap[(int) ($rn['id'] ?? 0)] ?? (int) ($rn['id'] ?? 0), 'node_name' => (string) ($rn['node_name'] ?? '')], $realNodes);
    $vgEdges = [];
    foreach ($edges as $e) {
        $f = (int) ($e['from_node'] ?? 0); $t = (int) ($e['to_node'] ?? 0);
        if ($f === $startId) { $f = -1; } elseif ($f === $endId) { $f = 0; } else { $f = $tmpMap[$f] ?? $f; }
        if ($t === $startId) { $t = -1; } elseif ($t === $endId) { $t = 0; } else { $t = $tmpMap[$t] ?? $t; }
        $vgEdges[] = ['from_node' => $f, 'to_node' => $t, 'condition_json' => (string) ($e['condition_json'] ?? '')];
    }
    $vg = FlowEngine::validateGraph($vgNodes, $vgEdges);
    if (!$vg['ok']) { json_out(['ok' => false, 'error' => '流程图校验失败：' . implode('；', $vg['errors'])]); }
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // 1. 现有节点：不在提交里的删除（若被进行中实例引用则拒绝）
        $existing = $pdo->prepare('SELECT id FROM flow_nodes WHERE flow_id=?'); $existing->execute([$flowId]);
        $haveIds = [];
        foreach ($nodes as $n) { $id = (int) ($n['id'] ?? 0); if ($id > 0) { $haveIds[$id] = true; } }
        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
            if (!isset($haveIds[(int) $oldId])) {
                $inst = $pdo->prepare('SELECT COUNT(*) FROM flow_instances WHERE flow_id=? AND status="pending" AND current_step=(SELECT step FROM flow_nodes WHERE id=?)');
                $inst->execute([$flowId, (int) $oldId]);
                if ((int) $inst->fetchColumn() > 0) {
                    $pdo->rollBack();
                    json_out(['ok' => false, 'error' => '节点 #' . $oldId . ' 有进行中实例，不能删除']);
                }
                $pdo->prepare('DELETE FROM flow_nodes WHERE id=?')->execute([(int) $oldId]);
            }
        }
        // 2. 保存节点（start_id/end_id 虚拟跳过；其他 id<0 视为新增 INSERT；id>0 更新）
        $idMap = [];
        $upd = $pdo->prepare('UPDATE flow_nodes SET step=?,role_key=?,node_name=?,node_type=?,mode=?,assignees=?,timeout_hours=?,x=?,y=?,api_config=?,skip_rules=?,agent_mode=?,edit_fields=?,readonly_fields=?,hidden_fields=?,node_script=?,ai_kit=?,form_code=? WHERE id=?');
        $ins = $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules,agent_mode,edit_fields,readonly_fields,hidden_fields,node_script,ai_kit,form_code,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stepCounter = 1;
        foreach ($nodes as $n) {
            $id = (int) ($n['id'] ?? 0);
            if ($id === $startId || $id === $endId) { continue; } // 虚拟 start/end 不入库
            $assignees = is_array($n['assignees'] ?? null) ? json_encode($n['assignees'], JSON_UNESCAPED_UNICODE) : (string) ($n['assignees'] ?? '');
            $apiCfg = is_array($n['api_config'] ?? null) ? json_encode($n['api_config'], JSON_UNESCAPED_UNICODE) : (string) ($n['api_config'] ?? '');
            $skipRules = is_array($n['skip_rules'] ?? null) ? json_encode($n['skip_rules'], JSON_UNESCAPED_UNICODE) : (string) ($n['skip_rules'] ?? '');
            $editF = (string) ($n['edit_fields'] ?? '');
            $roF = (string) ($n['readonly_fields'] ?? '');
            $hideF = (string) ($n['hidden_fields'] ?? '');
            $nodeScript = (string) ($n['node_script'] ?? '');
            $aiKit = is_array($n['ai_kit'] ?? null) ? json_encode($n['ai_kit'], JSON_UNESCAPED_UNICODE) : (string) ($n['ai_kit'] ?? '');
            $formCode = (string) ($n['form_code'] ?? '');
            $roleKey = (string) ($n['role_key'] ?? '');
            if ($roleKey === '' && ($n['node_type'] ?? '') === 'approve') { $roleKey = 'reviewer'; }
            if ($id > 0) {
                $upd->execute([(int) ($n['step'] ?? $stepCounter), $roleKey, (string) ($n['node_name'] ?? '节点'), (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), $assignees, (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), $apiCfg, $skipRules, (string) ($n['agent_mode'] ?? 'suggest'), $editF, $roF, $hideF, $nodeScript, $aiKit, $formCode, $id]);
                $idMap[$id] = $id;
            } else {
                $ins->execute([$flowId, (int) ($n['step'] ?? $stepCounter), $roleKey, (string) ($n['node_name'] ?? '节点'), (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), $assignees, (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), $apiCfg, $skipRules, (string) ($n['agent_mode'] ?? 'suggest'), $editF, $roF, $hideF, $nodeScript, $aiKit, $formCode, $now]);
                $idMap[$id] = (int) $pdo->lastInsertId();
            }
            $stepCounter++;
        }
        // 3. 边重建（先删后插；start_id→-1 起点 / end_id→0 终点）
        $pdo->prepare('DELETE FROM flow_edges WHERE flow_id=?')->execute([$flowId]);
        $insE = $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)');
        foreach ($edges as $e) {
            $f = (int) ($e['from_node'] ?? -1);
            $t = (int) ($e['to_node'] ?? 0);
            if ($f === $startId) { $f = -1; } elseif ($f === $endId) { $f = 0; }
            if ($t === $startId) { $t = -1; } elseif ($t === $endId) { $t = 0; }
            $f = $idMap[$f] ?? $f; // 新增节点（负 id）→ 真实 DB id
            $t = $idMap[$t] ?? $t;
            $cond = is_array($e['condition'] ?? null) ? json_encode($e['condition'], JSON_UNESCAPED_UNICODE) : (string) ($e['condition_json'] ?? '');
            $insE->execute([$flowId, $f, $t, $cond, (int) ($e['priority'] ?? 0), $now]);
        }
        $pdo->commit();
        json_out(['ok' => true, 'flow_id' => $flowId, 'nodes' => count($realNodes), 'edges' => count($edges)]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => '保存失败：' . $e->getMessage()]);
    }
}

/* 实例详情（管理台/页面用） */
if ($path === '/api/flows/detail' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $r = FlowEngine::detail((int) ($_GET['id'] ?? 0));
    json_out($r ? ['ok' => true, 'instance' => $r] : ['ok' => false, 'error' => '实例不存在']);
}

/* G3 超时催办（扫描 pending 超时节点 → AlertPusher） */
if ($path === '/api/flows/remind' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'remind' => FlowEngine::remindOverdue()]);
}

/* G3 归档知识库（流程结束 → 语料） */
if ($path === '/api/flows/archive' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(FlowEngine::archiveToKb((int) ($d['id'] ?? 0)));
}

/* G3 补充证据：流程中上传材料（图片/文档）→ 存 uploads + 审批日志留痕 */
if ($path === '/api/flows/evidence' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $iid = (int) ($_POST['instance_id'] ?? 0);
    if ($iid === 0 || empty($_FILES['file']['tmp_name'])) { json_out(['ok' => false, 'error' => '缺少实例或文件']); }
    $dir = __DIR__ . '/../uploads/evidence';
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    $ext = strtolower(pathinfo((string) $_FILES['file']['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt'];
    if (!in_array($ext, $allowed, true)) { json_out(['ok' => false, 'error' => '不支持的文件类型：' . $ext]); }
    $name = 'ev_' . $iid . '_' . time() . '_' . preg_replace('/[^A-Za-z0-9_\-\x{4e00}-\x{9fa5}]/u', '_', basename((string) $_FILES['file']['name']));
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/' . $name)) { json_out(['ok' => false, 'error' => '保存失败']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT current_step FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $step = (int) ($st->fetchColumn() ?: 0);
    $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$iid, $step, '', (string) ($me['username'] ?? ''), 'evidence', '补充证据：' . basename((string) $_FILES['file']['name']) . '（/uploads/evidence/' . $name . '）', $now]);
    json_out(['ok' => true, 'file' => $name, 'url' => '/uploads/evidence/' . $name]);
}

/* ═══════════════ G4 管理台 API ═══════════════ */

/* 我的待办（按当前用户聚合） */
if ($path === '/api/flows/todo' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'items' => FlowEngine::todoList((string) ($me['username'] ?? ''))]);
}

/* 实例监控（全部实例 + 超时标红 + 我发起/我参与标记） */
if ($path === '/api/flows/monitor' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'items' => FlowEngine::monitor((string) ($me['username'] ?? ''))]);
}

/* 流程统计 */
if ($path === '/api/flows/stats' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'stats' => FlowEngine::stats()]);
}

/* 节点移交（请假/离职批量转办：from → to） */
if ($path === '/api/flows/transfer' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $from = trim((string) ($d['from'] ?? ''));
    $to = trim((string) ($d['to'] ?? ''));
    $reason = trim((string) ($d['reason'] ?? ''));
    if ($from === '' || $to === '') { json_out(['ok' => false, 'error' => '移交人与接收人必填']); }
    $st = $pdo->prepare('SELECT COUNT(*) FROM portal_users WHERE username=?'); $st->execute([$to]);
    if ((int) $st->fetchColumn() === 0) { json_out(['ok' => false, 'error' => '接收人不存在：' . $to]); }
    $r = FlowEngine::transfer($from, $to, (string) ($me['username'] ?? 'admin'), $reason);
    json_out($r);
}

/* 流程启停 */
if ($path === '/api/flows/toggle' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $fid = (int) ($d['id'] ?? 0);
    if ($fid === 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo->prepare('UPDATE flow_defs SET enabled=? WHERE id=?')->execute([(int) ($d['enabled'] ?? 0), $fid]);
    json_out(['ok' => true]);
}

/* 克隆流程（定义+节点+边） */
if ($path === '/api/flows/clone' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $fid = (int) ($d['id'] ?? 0);
    if ($fid === 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo->beginTransaction();
    $f = $pdo->prepare('SELECT * FROM flow_defs WHERE id=?'); $f->execute([$fid]);
    $src = $f->fetch(PDO::FETCH_ASSOC);
    if (!$src) { $pdo->rollBack(); json_out(['ok' => false, 'error' => '流程不存在']); }
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(string) $src['name'] . '（副本）', (string) $src['biz_type'], (string) $src['description'], 0, (string) ($me['username'] ?? ''), $now, $now]);
    $newId = (int) $pdo->lastInsertId();
    $map = [];
    $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=?'); $ns->execute([$fid]);
    foreach ($ns->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,created_at,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules,agent_mode,node_script,ai_kit,edit_fields,readonly_fields,hidden_fields) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$newId, (int) $n['step'], (string) $n['role_key'], (string) $n['node_name'], (string) ($n['note'] ?? ''), $now, (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), (string) ($n['assignees'] ?? ''), (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), (string) ($n['api_config'] ?? ''), (string) ($n['skip_rules'] ?? ''), (string) ($n['agent_mode'] ?? 'suggest'), (string) ($n['node_script'] ?? ''), (string) ($n['ai_kit'] ?? ''), (string) ($n['edit_fields'] ?? ''), (string) ($n['readonly_fields'] ?? ''), (string) ($n['hidden_fields'] ?? '')]);
        $map[(int) $n['id']] = (int) $pdo->lastInsertId();
    }
    foreach ($pdo->query('SELECT * FROM flow_edges WHERE flow_id=' . $fid)->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $f = (int) $e['from_node']; $t = (int) $e['to_node'];
        $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$newId, $f < 0 ? $f : ($map[$f] ?? $f), $t <= 0 ? $t : ($map[$t] ?? $t), (string) ($e['condition_json'] ?? ''), (int) ($e['priority'] ?? 0), $now]);
    }
    $pdo->commit();
    json_out(['ok' => true, 'id' => $newId, 'name' => (string) $src['name'] . '（副本）']);
}
