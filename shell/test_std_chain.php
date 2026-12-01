<?php
/* 默认流程策略单测：标准审批链存在 / 业务域四级角色解析 / 完整流转 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FlowEngine.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $info = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($info !== '' ? " | $info" : '') . "\n"; }
}

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');

/* ─── 1. 标准审批链流程存在（4 节点 5 边） ─── */
$fid = (int) $pdo->query("SELECT id FROM flow_defs WHERE name LIKE '标准审批链%'")->fetchColumn();
ck('标准审批链存在', $fid > 0, 'fid=' . $fid);
$nodes = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step'); $nodes->execute([$fid]);
$ns = $nodes->fetchAll(PDO::FETCH_ASSOC);
ck('标准链 4 节点', count($ns) === 4, 'got=' . count($ns));
$names = array_column($ns, 'node_name');
ck('节点顺序正确', str_contains($names[0], '经办') && str_contains($names[1], '复核') && str_contains($names[2], '审核') && str_contains($names[3], '核定'), implode(',', $names));
$edges = $pdo->prepare('SELECT * FROM flow_edges WHERE flow_id=?'); $edges->execute([$fid]);
ck('标准链 5 边（含起终点）', count($edges->fetchAll()) === 5);
// 节点 assignees 用 related 业务域类型
$as1 = json_decode((string) ($ns[0]['assignees'] ?? ''), true);
$as2 = json_decode((string) ($ns[1]['assignees'] ?? ''), true);
ck('经办=发起人类型', ($as1[0]['type'] ?? '') === 'creator', json_encode($as1));
ck('复核=业务域主管', ($as2[0]['value'] ?? '') === 'domain_supervisor', json_encode($as2));

/* ─── 2. 业务域角色解析：自建部门+四级角色+任职 → 解析正确人员 ─── */
// 临时组织：公司(父) → 质量部(domains=质量)
$pdo->prepare("INSERT INTO orgs (code,name,parent_id,org_type,company_id,domains,status,created_at) VALUES ('stdcomp','STD测试公司',1,'company',999,'',1,?)")->execute([$now]);
$compId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO orgs (code,name,parent_id,org_type,company_id,domains,status,created_at) VALUES ('stddept','质量部',?, 'department',?, '质量',1,?)")->execute([$compId, $compId, $now]);
$deptId = (int) $pdo->lastInsertId();
// 四级角色 + 任职
$roleIds = [];
foreach (['clerk' => '职员', 'supervisor' => '主管', 'manager' => '经理', 'director' => '总监'] as $code => $rname) {
    $pdo->prepare("INSERT INTO org_roles (org_id,role_code,role_name,role_type,domain,created_at) VALUES (?,?,?, 'flow','质量',?)")->execute([$deptId, $code, $rname, $now]);
    $roleIds[$code] = (int) $pdo->lastInsertId();
}
// 用户：发起人 u_std（新建，仅质量部职员）；主管/经理/总监用 wang/li/chen
$pdo->prepare("INSERT INTO portal_users (username,password,role,display,created_at) VALUES ('u_std','x','clerk','标准链测试员',?)")->execute([$now]);
$pdo->prepare("INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES ((SELECT id FROM portal_users WHERE username='u_std'),?,?,1,1,?)")->execute([$deptId, $roleIds['clerk'], $now]);
$pdo->prepare("INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES ((SELECT id FROM portal_users WHERE username='wang'),?,?,1,1,?)")->execute([$deptId, $roleIds['supervisor'], $now]);
$pdo->prepare("INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES ((SELECT id FROM portal_users WHERE username='li'),?,?,1,1,?)")->execute([$deptId, $roleIds['manager'], $now]);
$pdo->prepare("INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES ((SELECT id FROM portal_users WHERE username='chen'),?,?,1,1,?)")->execute([$deptId, $roleIds['director'], $now]);
// 解析（发起人 u_std 业务域=质量部）
$nodeCtl = ['assignees' => json_encode([['type' => 'related', 'value' => 'domain_supervisor']])];
$sup = FlowEngine::resolveAssignees($nodeCtl, [], ['username' => 'u_std']);
ck('业务域主管解析=wang', in_array('wang', $sup, true), implode(',', $sup));
$nodeMgr = ['assignees' => json_encode([['type' => 'related', 'value' => 'domain_manager']])];
$mgr = FlowEngine::resolveAssignees($nodeMgr, [], ['username' => 'u_std']);
ck('业务域经理解析=li', in_array('li', $mgr, true), implode(',', $mgr));
$nodeDir = ['assignees' => json_encode([['type' => 'related', 'value' => 'domain_director']])];
$dir = FlowEngine::resolveAssignees($nodeDir, [], ['username' => 'u_std']);
ck('业务域总监解析=chen', in_array('chen', $dir, true), implode(',', $dir));
// 发起人自己不是审批人（排除）
$nodeOwn = ['assignees' => json_encode([['type' => 'related', 'value' => 'domain_supervisor']])];
$sup2 = FlowEngine::resolveAssignees($nodeOwn, [], ['username' => 'wang']); // wang 是主管 → 查主管应排除 wang
ck('审批人排除自己', !in_array('wang', $sup2, true), implode(',', $sup2));

/* ─── 3. 完整流转（标准链 + 业务域审批人，发起人 u_std） ─── */
$pdo->prepare("INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES ('stdtest',?, 'u_std', ?, ?)")
    ->execute([json_encode(['title' => '标准链单']), $now, $now]);
$rid = (int) $pdo->lastInsertId();
$r0 = FlowEngine::start($fid, 'form:std', $rid, 'STD-001', ['title' => '标准链单'], ['username' => 'u_std', 'role' => 'clerk']);
$iid = (int) $r0['id'];
$r1 = FlowEngine::run($iid, 'approve', ['username' => 'u_std', 'role' => 'clerk'], '经办提交');
ck('经办提交 → 复核', ($r1['next_node'] ?? '') === '复核（业务域主管）', json_encode($r1));
$r2 = FlowEngine::run($iid, 'approve', ['username' => 'wang', 'role' => 'quality'], '复核通过');
ck('主管复核 → 审核', ($r2['next_node'] ?? '') === '审核（业务域经理）', json_encode($r2));
$r3 = FlowEngine::run($iid, 'approve', ['username' => 'li', 'role' => 'purchase'], '审核通过');
ck('经理审核 → 核定', ($r3['next_node'] ?? '') === '核定（业务域总监）', json_encode($r3));
$r4 = FlowEngine::run($iid, 'approve', ['username' => 'chen', 'role' => 'sales'], '核定通过');
ck('总监核定 → approved', ($r4['status'] ?? '') === 'approved', json_encode($r4));
// 越权：非业务域主管不能批复核
$pdo->prepare("INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES ('stdtest',?, 'u_std', ?, ?)")
    ->execute([json_encode(['title' => '标准链单2']), $now, $now]);
$rid2 = (int) $pdo->lastInsertId();
$r02 = FlowEngine::start($fid, 'form:std', $rid2, 'STD-002', ['title' => '标准链单2'], ['username' => 'u_std', 'role' => 'clerk']);
$iid2 = (int) $r02['id'];
FlowEngine::run($iid2, 'approve', ['username' => 'u_std', 'role' => 'clerk'], '经办');
$rb = FlowEngine::run($iid2, 'approve', ['username' => 'li', 'role' => 'purchase'], 'li 想批复核');
ck('越权拒绝（li 非主管）', !($rb['ok'] ?? false), json_encode($rb));

/* ─── 清理 ─── */
$pdo->exec("DELETE FROM flow_instances WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id NOT IN (SELECT id FROM flow_instances)");
$pdo->exec("DELETE FROM generic_records WHERE entity='stdtest'");
$pdo->exec("DELETE FROM user_orgs WHERE org_id=$deptId");
$pdo->exec("DELETE FROM org_roles WHERE org_id=$deptId");
$pdo->exec("DELETE FROM orgs WHERE id=$deptId OR id=$compId");
$pdo->exec("DELETE FROM portal_users WHERE username='u_std'");

echo "\n结果: $pass/$fail 通过" . ($fail ? "（❌ $fail 失败）" : " ✅") . "\n";
exit($fail > 0 ? 1 : 0);
