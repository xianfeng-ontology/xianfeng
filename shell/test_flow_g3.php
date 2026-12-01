<?php
/* ============================================================
 * G3 复杂审批单测（会签 all/any + 加签 + 转签 + 撤回）
 * 用法: php shell/test_flow_g3.php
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

/* ─── 0. 造会签测试流程：申请 → 会签(all 采购+财务+法务) → 终审 ─── */
$pdo->exec("DELETE FROM flow_edges WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G3测试%')");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'G3测试%')");
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'G3测试%'");
$pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
    ->execute(['G3测试-会签流程', 'form', '会签/加签/转签/撤回测试', 'admin', $now, $now]);
$fid = (int) $pdo->lastInsertId();
$nids = [];
// 节点1 申请(single user) 节点2 会签(all 三人) 节点3 终审(single reviewer)
$defs = [
    ['申请', 'approve', 'single', 'user', ''],
    ['三方会签', 'approve', 'all', 'purchase', json_encode([['type' => 'user', 'value' => 'li'], ['type' => 'user', 'value' => 'wang'], ['type' => 'user', 'value' => 'zhao']])],
    ['终审', 'approve', 'single', 'reviewer', ''],
];
foreach ($defs as $i => $d) {
    // 列序: flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y
    $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$fid, $i + 1, $d[3], $d[0], $now, $d[1], $d[2], $d[4], 60, 60 + $i * 120]);
    $nids[] = (int) $pdo->lastInsertId();
}
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, -1, $nids[0], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[0], $nids[1], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[1], $nids[2], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[2], 0, '', 0, $now]);

/* 用户角色（测试用：purchase/quality/sales 各有 admin 之外的测试用户？直接模拟 role 匹配） */
// 说明：run 权限 admin 全过；会签 assignees 是 role 解析（purchase/quality/sales 角色的人），admin 可批任意节点

/* ─── 1. 会签 all：三人全过才推进 ─── */
$r0 = FlowEngine::start($fid, 'form:g3', 9101, 'G3-001', [], ['username' => 'zhang', 'role' => 'user']);
$iid = (int) $r0['id'];
// 申请通过 → 会签节点
$r1 = FlowEngine::run($iid, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
ck('申请通过→进入会签', !empty($r1['ok']) && ($r1['next_node'] ?? '') === '三方会签', json_encode($r1));
// 会签第一人（admin 模拟 purchase 角色）
$r2 = FlowEngine::run($iid, 'approve', ['username' => 'li', 'role' => 'purchase'], '采购同意');
ck('会签第1人未推进(等2人)', !empty($r2['ok']) && ($r2['status'] ?? '') === 'pending' && !empty($r2['countersign']), json_encode($r2));
ck('会签进度 1/3', ($r2['countersign']['done'] ?? 0) === 1 && ($r2['countersign']['total'] ?? 0) === 3, json_encode($r2['countersign'] ?? []));
// 第二人
$r3 = FlowEngine::run($iid, 'approve', ['username' => 'wang', 'role' => 'quality'], '财务同意');
ck('会签第2人仍等(1/3→2/3)', !empty($r3['ok']) && ($r3['countersign']['done'] ?? 0) === 2, json_encode($r3['countersign'] ?? []));
// 第三人 → 会签完成 → 终审
$r4 = FlowEngine::run($iid, 'approve', ['username' => 'zhao', 'role' => 'sales'], '法务同意');
ck('会签第三人完成→终审', !empty($r4['ok']) && ($r4['next_node'] ?? '') === '终审', json_encode($r4));

/* ─── 2. 加签（add_cc） ─── */
$r5 = FlowEngine::run($iid, 'add_cc', ['username' => 'admin', 'role' => 'admin'], 'li');
ck('加签成功', !empty($r5['ok']), json_encode($r5));
$lg = $pdo->prepare('SELECT comment FROM flow_logs WHERE instance_id=? AND action="add_cc"');
$lg->execute([$iid]);
ck('加签留痕', str_contains((string) $lg->fetchColumn(), '加签知会'), (string) $lg->fetchColumn());

/* ─── 3. 转签（transfer） ─── */
$r6 = FlowEngine::run($iid, 'transfer', ['username' => 'admin', 'role' => 'admin'], 'wang');
ck('转签成功', !empty($r6['ok']), json_encode($r6));
$nd = $pdo->prepare('SELECT assignees FROM flow_nodes WHERE id=?');
$nd->execute([$nids[2]]);
ck('转签后审批人=wang', str_contains((string) $nd->fetchColumn(), 'wang'), (string) $nd->fetchColumn());

/* ─── 4. 撤回（withdraw：仅发起人 + 首节点内） ─── */
// 新实例：发起人 zhang，当前在申请节点（step1）→ 可撤回
$r0b = FlowEngine::start($fid, 'form:g3', 9102, 'G3-002', [], ['username' => 'zhang', 'role' => 'user']);
$iid2 = (int) $r0b['id'];
$r7 = FlowEngine::run($iid2, 'withdraw', ['username' => 'zhang', 'role' => 'user'], '填错了');
ck('发起人首节点撤回', !empty($r7['ok']) && ($r7['status'] ?? '') === 'withdrawn', json_encode($r7));
// 非发起人不能撤
$r0c = FlowEngine::start($fid, 'form:g3', 9103, 'G3-003', [], ['username' => 'zhang', 'role' => 'user']);
$iid3 = (int) $r0c['id'];
$r8 = FlowEngine::run($iid3, 'withdraw', ['username' => 'li', 'role' => 'user'], '越权');
ck('非发起人撤回被拒', empty($r8['ok']), json_encode($r8));
// 已流转不能撤（先批申请）
$r0d = FlowEngine::start($fid, 'form:g3', 9104, 'G3-004', [], ['username' => 'zhang', 'role' => 'user']);
$iid4 = (int) $r0d['id'];
FlowEngine::run($iid4, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
$r9 = FlowEngine::run($iid4, 'withdraw', ['username' => 'zhang', 'role' => 'user'], '晚了');
ck('已流转不能撤回', empty($r9['ok']), json_encode($r9));

/* ─── 5. or签（any）：任一通过即推进 ─── */
$pdo->prepare('UPDATE flow_nodes SET mode="any" WHERE id=?')->execute([$nids[1]]);
$r0e = FlowEngine::start($fid, 'form:g3', 9105, 'G3-005', [], ['username' => 'zhang', 'role' => 'user']);
$iid5 = (int) $r0e['id'];
FlowEngine::run($iid5, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
$rA = FlowEngine::run($iid5, 'approve', ['username' => 'admin', 'role' => 'admin'], '任一通过');
ck('or签任一通过即推进', !empty($rA['ok']) && ($rA['next_node'] ?? '') === '终审', json_encode($rA));

/* ─── 清理 ─── */
$pdo->exec("DELETE FROM flow_instances WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id NOT IN (SELECT id FROM flow_instances)");
$pdo->exec("DELETE FROM flow_edges WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_defs WHERE id=$fid");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
