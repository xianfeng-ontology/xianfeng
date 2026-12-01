<?php
/* ============================================================
 * B6 智能体审批节点单测（FlowAgentService + FlowEngine agent 穿透）
 * 用法: php shell/test_flow_agent.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FormLayout.php';
require __DIR__ . '/../core/FlowEngine.php';
require __DIR__ . '/../core/FlowAgentService.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');

/* ─── 0. 造测试流程：申请 → 智能体复核(agent) → 主管确认(approve) ─── */
$pdo->exec("DELETE FROM flow_edges WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'B6测试%')");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id IN (SELECT id FROM flow_defs WHERE name LIKE 'B6测试%')");
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'B6测试%'");
$pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
    ->execute(['B6测试-智能体流程', 'form', 'agent 节点测试', 'admin', $now, $now]);
$fid = (int) $pdo->lastInsertId();
$nids = [];
foreach ([['申请', 'approve', 'user', 'suggest'], ['智能体复核', 'agent', 'admin', 'suggest'], ['主管确认', 'approve', 'reviewer', 'suggest']] as $i => $d) {
    $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y,agent_mode) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$fid, $i + 1, $d[2], $d[0], $now, $d[1], 'single', json_encode([['type' => 'org_role', 'value' => $d[2]]]), 60, 60 + $i * 100, $d[3]]);
    $nids[] = (int) $pdo->lastInsertId();
}
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, -1, $nids[0], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[0], $nids[1], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[1], $nids[2], '', 0, $now]);
$pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')->execute([$fid, $nids[2], 0, '', 0, $now]);

/* ─── 1. 全绿单据：智能体自动通过 → 主管确认 ─── */
$r0 = FlowEngine::start($fid, 'form:b6', 9001, 'B6-001', ['title' => '全绿单', 'content' => '正常', '_form_code' => ''], ['username' => 'zhang', 'role' => 'user']);
$iid1 = (int) $r0['id'];
$pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')->execute([json_encode(['title' => '全绿单', 'content' => '正常']), $iid1]);
// 申请节点通过 → 进入 agent 节点（自动核实）
$r1 = FlowEngine::run($iid1, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
ck('全绿→agent 自动通过到主管', !empty($r1['ok']) && ($r1['next_node'] ?? '') === '主管确认', json_encode($r1));
$lg = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? AND actor="agent"');
$lg->execute([$iid1]);
$agentLog = $lg->fetch(PDO::FETCH_ASSOC);
ck('智能体留痕(核验日志)', $agentLog !== false && str_contains((string) ($agentLog['comment'] ?? ''), '智能体核验'), json_encode($agentLog));
ck('智能体日志含核验项', $agentLog && str_contains((string) ($agentLog['comment'] ?? ''), '必填齐全'), (string) ($agentLog['comment'] ?? ''));

/* ─── 2. 疑点单据（suggest 模式）：agent 停下待人工 ─── */
$r0b = FlowEngine::start($fid, 'form:b6', 9002, 'B6-002', ['title' => '疑点单', 'content' => ''], ['username' => 'zhang', 'role' => 'user']);
$iid2 = (int) $r0b['id'];
$pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')->execute([json_encode(['title' => '疑点单', 'content' => '']), $iid2]);
// 造一个不存在的引用 → 引用有效 check 失败 → red/yellow
// （用带引用 JSON 的字段模拟）
$pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')->execute([json_encode(['title' => '疑点单', 'content' => '', 'ref_field' => json_encode([['id' => 999999, 'title' => '不存在']])]), $iid2]);
$r2 = FlowEngine::run($iid2, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意');
ck('疑点→agent 停下待人工(agent_pending)', !empty($r2['ok']) && ($r2['status'] ?? '') === 'agent_pending', json_encode($r2));
ck('agent 报告含疑点', !empty($r2['agent']) && in_array($r2['agent']['level'], ['red', 'yellow'], true), json_encode($r2['agent'] ?? []));

/* ─── 3. 直接 evaluate 单测 ─── */
$ev = FlowAgentService::evaluate(0, ['agent_mode' => 'suggest'], ['title' => '正常', 'content' => '有内容']);
ck('evaluate 全绿', $ev['level'] === 'green' && !$ev['need_human'], json_encode(['level' => $ev['level']]));
$ev2 = FlowAgentService::evaluate(0, ['agent_mode' => 'suggest'], ['title' => '', 'content' => '', 'ref_field' => json_encode([['id' => 888888, 'title' => 'x']])]);
ck('evaluate 疑点转人工', in_array($ev2['level'], ['red', 'yellow'], true) && $ev2['need_human'], json_encode(['level' => $ev2['level'], 'comment' => mb_substr($ev2['comment'], 0, 60)]));
$ev3 = FlowAgentService::evaluate(0, ['agent_mode' => 'auto'], ['title' => '正常', 'content' => '有']);
ck('auto 模式全绿', !$ev3['need_human']);

/* ─── 清理 ─── */
$pdo->exec("DELETE FROM flow_instances WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id NOT IN (SELECT id FROM flow_instances)");
$pdo->exec("DELETE FROM flow_edges WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_defs WHERE id=$fid");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
