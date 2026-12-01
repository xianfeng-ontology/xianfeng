<?php
/* ============================================================
 * G1 流程引擎单测（FlowEngine：边驱动/条件求值/审批人解析/旧线性兼容）
 * 用法: php shell/test_flow_engine.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FlowEngine.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');

/* ─── 0. 准备测试流程（全新：分支条件流程） ─── */
$pdo->exec("DELETE FROM flow_edges WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G1测试%')");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G1测试%')");
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'G1测试%'");
$pdo->exec("DELETE FROM flow_tokens");

$pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
    ->execute(['G1测试-分支流程', 'test', '条件边测试', 'admin', $now, $now]);
$testFlow = (int) $pdo->lastInsertId();

// 节点：start(-1 虚拟) → n1 申请(step1) → n2 小额直批(step2) / n3 大额复核(step2) → end
$nodes = [];
$defs = [
    ['node_name' => '申请', 'node_type' => 'approve', 'role_key' => 'user', 'mode' => 'single', 'assignees' => [['type' => 'org_role', 'value' => 'user']], 'x' => 40, 'y' => 40],
    ['node_name' => '小额直批', 'node_type' => 'approve', 'role_key' => 'reviewer', 'mode' => 'single', 'assignees' => [['type' => 'org_role', 'value' => 'reviewer']], 'x' => 40, 'y' => 140],
    ['node_name' => '大额复核', 'node_type' => 'approve', 'role_key' => 'manager', 'mode' => 'single', 'assignees' => [['type' => 'org_role', 'value' => 'manager']], 'x' => 260, 'y' => 140],
];
foreach ($defs as $i => $d) {
    $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$testFlow, $i + 1, $d['role_key'], $d['node_name'], $now, $d['node_type'], $d['mode'], json_encode($d['assignees'], JSON_UNESCAPED_UNICODE), $d['x'], $d['y']]);
    $nodes[] = (int) $pdo->lastInsertId();
}
// 边：start→n1；n1→n2(金额<=5000)；n1→n3(金额>5000，priority 1)；n2→end；n3→end
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
    ->execute([$testFlow, -1, $nodes[0], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
    ->execute([$testFlow, $nodes[0], $nodes[1], json_encode([['field' => 'amount', 'op' => 'lte', 'value' => '5000']]), 1, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
    ->execute([$testFlow, $nodes[0], $nodes[2], json_encode([['field' => 'amount', 'op' => 'gt', 'value' => '5000']]), 1, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
    ->execute([$testFlow, $nodes[1], 0, '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
    ->execute([$testFlow, $nodes[2], 0, '', 0, $now]);

/* ─── 1. 图加载 + 边驱动条件求值 ─── */
$g = FlowEngine::load($testFlow);
ck('图加载节点3+边5', count($g['nodes']) === 3 && count($g['edges']) === 5, 'nodes=' . count($g['nodes']) . ' edges=' . count($g['edges']));
ck('非旧线性标记', !$g['legacy']);

$n2 = FlowEngine::nextNode($g, $nodes[0], ['amount' => '3000']);
ck('金额3000→小额直批', $n2 === $nodes[1], "got=$n2 exp={$nodes[1]}");
$n3 = FlowEngine::nextNode($g, $nodes[0], ['amount' => '80000']);
ck('金额80000→大额复核', $n3 === $nodes[2], "got=$n3 exp={$nodes[2]}");
$n4 = FlowEngine::nextNode($g, $nodes[0], ['amount' => '5000']);
ck('金额5000(=边界)→小额直批', $n4 === $nodes[1], "got=$n4");
$n5 = FlowEngine::nextNode($g, $nodes[0], ['amount' => 'abc']);
ck('非数字金额→兜底小额直批', $n5 === $nodes[1], "got=$n5");

/* ─── 2. 条件求值 op 白名单 ─── */
ck('evalConditions eq', FlowEngine::evalConditions([['field' => 'a', 'op' => 'eq', 'value' => 'x']], ['a' => 'x']));
ck('evalConditions gt', FlowEngine::evalConditions([['field' => 'n', 'op' => 'gt', 'value' => '10']], ['n' => '15']));
ck('evalConditions contains', FlowEngine::evalConditions([['field' => 't', 'op' => 'contains', 'value' => '藤']], ['t' => '藤椒油']));
ck('evalConditions not_empty', FlowEngine::evalConditions([['field' => 't', 'op' => 'not_empty', 'value' => '']], ['t' => '有值']));
ck('evalConditions 多条件 AND', FlowEngine::evalConditions([['field' => 'a', 'op' => 'eq', 'value' => 'x'], ['field' => 'n', 'op' => 'gt', 'value' => '5']], ['a' => 'x', 'n' => '9']));
ck('evalConditions 多条件之一不符→false', !FlowEngine::evalConditions([['field' => 'a', 'op' => 'eq', 'value' => 'x'], ['field' => 'n', 'op' => 'gt', 'value' => '5']], ['a' => 'y', 'n' => '9']));

/* ─── 3. 五类审批人解析 ─── */
$creator = ['username' => 'zhang', 'role' => 'user', 'dept_id' => 1];
$nA = ['assignees' => json_encode([['type' => 'org_role', 'value' => 'admin']])];
$as = FlowEngine::resolveAssignees($nA, [], $creator);
ck('org_role 解析', in_array('admin', $as, true), implode(',', $as));
$nU = ['assignees' => json_encode([['type' => 'user', 'value' => 'li']])];
ck('user 解析', FlowEngine::resolveAssignees($nU, [], $creator) === ['li']);
$nC = ['assignees' => json_encode([['type' => 'creator', 'value' => '']])];
ck('creator 解析', FlowEngine::resolveAssignees($nC, [], $creator) === ['zhang']);
$nF = ['assignees' => json_encode([['type' => 'form_field', 'value' => 'approver']])];
ck('form_field 解析', FlowEngine::resolveAssignees($nF, ['approver' => 'wang'], $creator) === ['wang']);
$nR = ['assignees' => json_encode([['type' => 'related', 'value' => 'peer']])];
$peers = FlowEngine::resolveAssignees($nR, [], $creator);
ck('related peer 解析（数组）', is_array($peers), json_encode($peers));

/* ─── 4. 引擎 run：start → approve 条件流转（走大额复核路径） ─── */
$r0 = FlowEngine::start($testFlow, 'test', 9001, 'T-9001', ['amount' => '80000', 'title' => '大额单'], $creator);
ck('start 启动实例', !empty($r0['ok']) && !empty($r0['id']), json_encode($r0));
$iid = (int) $r0['id'];
$it = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?'); $it->execute([$iid]);
$inst = $it->fetch(PDO::FETCH_ASSOC);
ck('实例 pending step1', $inst['status'] === 'pending' && (int) $inst['current_step'] === 1);
$pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')->execute([json_encode(['amount' => '80000', 'title' => '大额单']), $iid]);

// 申请节点（role=user）审批通过 → 应走大额复核
$r1 = FlowEngine::run($iid, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意申请');
ck('申请节点通过→大额复核', !empty($r1['ok']) && $r1['status'] === 'pending' && ($r1['next_node'] ?? '') === '大额复核', json_encode($r1));
$it2 = $pdo->prepare('SELECT current_step FROM flow_instances WHERE id=?'); $it2->execute([$iid]);
ck('current_step 到 step3', (int) $it2->fetchColumn() === 3);

// 权限：user 不能批大额复核（manager）
$r2 = FlowEngine::run($iid, 'approve', ['username' => 'zhang', 'role' => 'user'], '越权尝试');
ck('越权被拒', empty($r2['ok']), json_encode($r2));
// manager 通过 → end
$r3 = FlowEngine::run($iid, 'approve', ['username' => 'wang', 'role' => 'manager'], '复核通过');
ck('大额复核通过→approved', !empty($r3['ok']) && $r3['status'] === 'approved', json_encode($r3));
$lg = $pdo->prepare('SELECT COUNT(*) FROM flow_logs WHERE instance_id=?'); $lg->execute([$iid]);
ck('日志完整(发起+2审批)', (int) $lg->fetchColumn() === 3, (string) $lg->fetchColumn());

/* ─── 5. 驳回路径 ─── */
$r4 = FlowEngine::start($testFlow, 'test', 9002, 'T-9002', ['amount' => '3000'], $creator);
$iid2 = (int) $r4['id'];
$pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')->execute([json_encode(['amount' => '3000']), $iid2]);
$r5 = FlowEngine::run($iid2, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
ck('小额路径→小额直批', !empty($r5['ok']) && ($r5['next_node'] ?? '') === '小额直批', json_encode($r5));
$r6 = FlowEngine::run($iid2, 'reject', ['username' => 'li', 'role' => 'reviewer'], '材料不全驳回');
ck('小额直批驳回→rejected', !empty($r6['ok']) && $r6['status'] === 'rejected', json_encode($r6));

/* ─── 6. 旧线性兼容：配方审定流程（flow 1）─── */
$old = FlowEngine::load(1);
ck('旧线性流程加载', count($old['nodes']) === 4, 'nodes=' . count($old['nodes']));
ck('旧线性自动补边', count($old['edges']) >= 5, 'edges=' . count($old['edges']));
if ($old['nodes']) {
    $fn = $old['nodes'][0];
    $nn = FlowEngine::nextNode($old, (int) $fn['id'], []);
    ck('旧线性 nextNode 指向下一节点', $nn === (int) $old['nodes'][1]['id'], "got=$nn");
}

/* ─── 清理 ─── */
$pdo->exec("DELETE FROM flow_instances WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G1测试%')");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id NOT IN (SELECT id FROM flow_instances)");
$pdo->exec("DELETE FROM flow_edges WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G1测试%')");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G1测试%')");
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'G1测试%'");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
