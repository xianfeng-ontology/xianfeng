<?php
/* G4 管理台单测：待办聚合 / 实例监控 / 统计 / 节点移交（override 生效） */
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
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'G4T%'");
$pdo->exec("DELETE FROM generic_records WHERE entity='g4test'");

// ─── 造流程：申请→复核(li)→终审 ───
$pdo->prepare("INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES ('G4T流程','form','',1,'admin',?,?)")->execute([$now,$now]);
$fid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y,timeout_hours) VALUES (?,1,'user','申请',?,'approve','single','[]',60,60,0)")->execute([$fid,$now]);
$n1 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y,timeout_hours) VALUES (?,2,'reviewer','复核',?,'approve','single',?,300,60,1)")->execute([$fid,$now,json_encode([['type'=>'user','value'=>'li']])]);
$n2 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y) VALUES (?,3,'admin','终审',?,'approve','single','[]',600,60)")->execute([$fid,$now]);
$n3 = (int) $pdo->lastInsertId();
foreach ([[-1,$n1],[$n1,$n2],[$n2,$n3],[$n3,0]] as $e) {
    $pdo->prepare("INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,'',0,?)")->execute([$fid,$e[0],$e[1],$now]);
}

// ─── 起 3 个实例：li 复核待办 ×2 + admin 终审待办 ×1 ───
$ids = [];
for ($i = 1; $i <= 3; $i++) {
    $pdo->prepare("INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES ('g4test',?, 'zhang', ?, ?)")
        ->execute([json_encode(['title' => 'G4T单' . $i]), $now, $now]);
    $rid = (int) $pdo->lastInsertId();
    $step = $i <= 2 ? 2 : 3; // 前 2 个在复核（li），第 3 个在终审
    $pdo->prepare("INSERT INTO flow_instances (flow_id,biz_type,biz_id,biz_code,current_step,status,created_by,created_at,updated_at,orig_biz) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$fid, 'form:g4', $rid, 'G4T-' . $i, $step, 'pending', 'zhang', $now, $now, json_encode(['title' => 'G4T单' . $i])]);
    $ids[] = (int) $pdo->lastInsertId();
}

// ─── 1. 待办聚合 ───
$todoLi = FlowEngine::todoList('li');
ck('待办：li 有 2 条', count($todoLi) === 2, 'got=' . count($todoLi));
$todoAdmin = FlowEngine::todoList('admin');
ck('待办：admin 有 1 条（终审）', count($todoAdmin) === 1, 'got=' . count($todoAdmin));
ck('待办：zhang 无（不是审批人）', count(FlowEngine::todoList('zhang')) === 0, 'got=' . count(FlowEngine::todoList('zhang')));

// ─── 2. 监控 + 超时（复核节点 timeout_hours=1，把 updated_at 改旧）───
$mon = FlowEngine::monitor();
$myMon = array_values(array_filter($mon, fn($m) => $m['flow_name'] === 'G4T流程'));
ck('监控包含本流程 3 条', count($myMon) === 3, 'got=' . count($myMon));
// 制造超时：实例1 的 updated_at 改为 2 小时前
$pdo->prepare("UPDATE flow_instances SET updated_at=datetime('now','-2 hours') WHERE id=?")->execute([$ids[0]]);
$mon2 = FlowEngine::monitor();
$ov1 = false;
foreach ($mon2 as $m) { if ($m['id'] === $ids[0] && $m['overdue']) { $ov1 = true; } }
ck('超时标红：实例1 复核超时', $ov1);

// ─── 3. 统计 ───
$st = FlowEngine::stats();
ck('统计：总量 >= 3', (int) $st['total'] >= 3, 'got=' . $st['total']);
ck('统计：pending >= 3', (int) $st['pending'] >= 3, 'got=' . $st['pending']);

// ─── 4. 节点移交：li → wang（请假）───
$r = FlowEngine::transfer('li', 'wang', 'admin', '请假');
ck('移交移动 2 个节点', $r['moved'] === 2, 'got=' . $r['moved']);
ck('移交后 li 待办清空', count(FlowEngine::todoList('li')) === 0, 'got=' . count(FlowEngine::todoList('li')));
$todoWang = FlowEngine::todoList('wang');
ck('移交后 wang 待办 2 条', count($todoWang) === 2, 'got=' . count($todoWang));
// 移交后 wang 可批（override 生效）
$okRun = false;
foreach ($todoWang as $t) {
    $rr = FlowEngine::run($t['id'], 'approve', ['username' => 'wang', 'role' => 'quality'], '代为审批');
    if ($rr['ok'] ?? false) { $okRun = true; break; }
}
ck('移交后 wang 能审批（override 权限）', $okRun, json_encode($rr ?? []));
// 移交留痕
$lg = $pdo->prepare("SELECT COUNT(*) FROM flow_logs WHERE action='transfer' AND instance_id=?");
$lg->execute([$ids[0]]);
ck('移交留痕 flow_logs', (int) $lg->fetchColumn() >= 1);
// 原 li 再批 → 应被拒（已移交）
$lr = FlowEngine::run($ids[0], 'approve', ['username' => 'li', 'role' => 'reviewer'], 'x');
ck('原 li 无权再批（移交后）', !($lr['ok'] ?? false), json_encode($lr));

// ─── 清理 ───
$pdo->exec("DELETE FROM flow_instances WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id NOT IN (SELECT id FROM flow_instances)");
$pdo->exec("DELETE FROM flow_edges WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_defs WHERE id=$fid");
$pdo->exec("DELETE FROM generic_records WHERE entity='g4test'");

echo "\n结果: $pass/$fail 通过" . ($fail ? "（❌ $fail 失败）" : " ✅") . "\n";
exit($fail > 0 ? 1 : 0);
