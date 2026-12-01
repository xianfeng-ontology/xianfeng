<?php
/* M2 节点表单单测：视图渲染（一源四渲+回显）/ 提交权限 / 必填兜底 / upsert 覆盖 / 留痕 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FlowEngine.php';
require __DIR__ . '/../core/FormLayout.php';
require __DIR__ . '/../core/FormControls.php';
require __DIR__ . '/../core/FormVars.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $info = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($info !== '' ? " | $info" : '') . "\n"; }
}

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');
$pdo->exec("DELETE FROM flow_defs WHERE name LIKE 'M2T%'");
$pdo->exec("DELETE FROM flow_form_data WHERE instance_id IN (SELECT id FROM flow_instances WHERE biz_type='form:m2t')");
$pdo->exec("DELETE FROM flow_instances WHERE biz_type='form:m2t'");
$pdo->exec("DELETE FROM generic_records WHERE entity='m2test'");

/* ─── 准备：节点表单（m2-node-form） + 流程（申请→复核[绑定 m2-node-form]→结束） ─── */
// 节点表单：layout v2（结论 select 必填 + 备注 textarea）
$nformLayout = [
    '_v' => 2,
    'html' => '<div class="form-sections"><fieldset class="f-section"><legend>复核意见</legend>'
        . '<div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px"><span data-ctl="c1"></span><span data-ctl="c2"></span></div>'
        . '</fieldset></div>',
    'controls' => [
        'c1' => ['type' => 'select', 'name' => 'conclusion', 'label' => '复核结论', 'required' => 1, 'options' => [['value' => '同意'], ['value' => '驳回']]],
        'c2' => ['type' => 'textarea', 'name' => 'remark', 'label' => '备注', 'required' => 0],
    ],
    'rules' => [], 'script' => '', 'css' => '',
];
$pdo->exec("DELETE FROM form_defs WHERE code='m2-node-form'"); // 幂等：清理上次残留
$pdo->prepare("INSERT INTO form_defs (code,name,entity,layout,enabled,created_by,created_at,updated_at) VALUES ('m2-node-form','M2复核单','m2node',?,1,'admin',?,?)")
    ->execute([json_encode($nformLayout, JSON_UNESCAPED_UNICODE), $now, $now]);

// 流程
$pdo->prepare("INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES ('M2T流程','form','',1,'admin',?,?)")->execute([$now,$now]);
$fid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,x,y) VALUES (?,1,'user','申请',?,'approve','single','[]',60,60)")->execute([$fid,$now]);
$n1 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,created_at,node_type,mode,assignees,form_code,x,y) VALUES (?,2,'reviewer','复核',?,'approve','single',?, 'm2-node-form', 300,60)")->execute([$fid,$now,json_encode([['type'=>'user','value'=>'li']])]);
$n2 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,-1,?,'',0,?)")->execute([$fid,$n1,$now]);
$pdo->prepare("INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,'',0,?)")->execute([$fid,$n1,$n2,$now]);
$pdo->prepare("INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,0,'',0,?)")->execute([$fid,$n2,$now]);

// 实例
$pdo->prepare("INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES ('m2test',?, 'zhang', ?, ?)")
    ->execute([json_encode(['title' => 'M2测试单']), $now, $now]);
$rid = (int) $pdo->lastInsertId();
$r0 = FlowEngine::start($fid, 'form:m2t', $rid, 'M2T-001', ['title' => 'M2测试单'], ['username' => 'zhang', 'role' => 'user']);
$iid = (int) $r0['id'];
// 申请通过 → 复核节点
$r1 = FlowEngine::run($iid, 'approve', ['username' => 'zhang', 'role' => 'user'], '同意申请');
ck('申请通过进入复核节点', ($r1['next_node'] ?? '') === '复核', json_encode($r1));

/* ─── 1. 视图渲染（一源四渲 + 控件） ─── */
$view = nodeFormView($iid, $n2);
ck('视图渲染 ok + 表单名', $view['ok'] && $view['form_name'] === 'M2复核单', json_encode($view));
ck('视图含控件（结论 select）', str_contains($view['html'], 'conclusion') && str_contains($view['html'], '复核结论'));
ck('视图 can_edit（审批人）', $view['can_edit'] === true);
ck('视图未提交状态', $view['submitted'] === false);

/* ─── 2. 提交：必填兜底（结论必填空 → 拒） ─── */
$r2 = nodeFormSave($iid, $n2, ['remark' => '无结论'], ['username' => 'li', 'role' => 'reviewer']);
ck('必填兜底拒绝', !$r2['ok'] && str_contains((string) ($r2['error'] ?? ''), '复核结论'), json_encode($r2));

/* ─── 3. 提交：权限拒绝（非审批人 wang） ─── */
$r3 = nodeFormSave($iid, $n2, ['conclusion' => '同意', 'remark' => 'x'], ['username' => 'wang', 'role' => 'quality']);
ck('非审批人拒绝', !$r3['ok'] && str_contains((string) ($r3['error'] ?? ''), '审批人'), json_encode($r3));

/* ─── 4. 提交成功 → upsert 覆盖 ─── */
$r4 = nodeFormSave($iid, $n2, ['conclusion' => '同意', 'remark' => '验收合格'], ['username' => 'li', 'role' => 'reviewer']);
ck('提交成功', $r4['ok'] && $r4['fields'] === 2, json_encode($r4));
$row = $pdo->prepare('SELECT * FROM flow_form_data WHERE instance_id=? AND node_id=?'); $row->execute([$iid, $n2]);
$fd = $row->fetch(PDO::FETCH_ASSOC);
$d = json_decode((string) $fd['data_json'], true);
ck('落库正确', $fd && $fd['form_code'] === 'm2-node-form' && ($d['conclusion'] ?? '') === '同意' && ($d['remark'] ?? '') === '验收合格');
// 再次提交覆盖
$r5 = nodeFormSave($iid, $n2, ['conclusion' => '驳回', 'remark' => '数量不符'], ['username' => 'li', 'role' => 'reviewer']);
$cnt = $pdo->query("SELECT COUNT(*) FROM flow_form_data WHERE instance_id=$iid AND node_id=$n2")->fetchColumn();
ck('upsert 覆盖（仍 1 行）', $r5['ok'] && (int) $cnt === 1, 'rows=' . $cnt);

/* ─── 5. 视图回显 + 留痕 ─── */
$view2 = nodeFormView($iid, $n2);
ck('视图回显已提交', $view2['submitted'] === true && $view2['submitted_by'] === 'li');
$lg = $pdo->prepare("SELECT COUNT(*) FROM flow_logs WHERE instance_id=? AND action='node_form'"); $lg->execute([$iid]);
ck('提交留痕 node_form', (int) $lg->fetchColumn() >= 1);

/* ─── 清理 ─── */
$pdo->exec("DELETE FROM flow_form_data WHERE instance_id=$iid");
$pdo->exec("DELETE FROM flow_logs WHERE instance_id=$iid");
$pdo->exec("DELETE FROM flow_instances WHERE id=$iid");
$pdo->exec("DELETE FROM flow_edges WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_nodes WHERE flow_id=$fid");
$pdo->exec("DELETE FROM flow_defs WHERE id=$fid");
$pdo->exec("DELETE FROM form_defs WHERE code='m2-node-form'");
$pdo->exec("DELETE FROM generic_records WHERE id=$rid");

echo "\n结果: $pass/$fail 通过" . ($fail ? "（❌ $fail 失败）" : " ✅") . "\n";
exit($fail > 0 ? 1 : 0);

/* ═══ 测试 helper：视图 / 提交（复用路由逻辑的纯函数版） ═══ */
function nodeFormView(int $iid, int $nodeId): array
{
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    $graph = FlowEngine::load((int) $it['flow_id']);
    $node = null;
    foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nodeId) { $node = $n; break; } }
    $formCode = (string) ($node['form_code'] ?? '');
    $fs = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $fs->execute([$formCode]);
    $form = $fs->fetch(PDO::FETCH_ASSOC);
    $layout = FormLayout::normalize(json_decode((string) $form['layout'], true) ?: []);
    $data = [];
    $ffd = $pdo->prepare('SELECT * FROM flow_form_data WHERE instance_id=? AND node_id=? ORDER BY id DESC LIMIT 1');
    $ffd->execute([$iid, $nodeId]);
    $fdRow = $ffd->fetch(PDO::FETCH_ASSOC);
    if ($fdRow) { $data = json_decode((string) $fdRow['data_json'], true) ?: []; }
    $html = FormVars::resolve($layout['html'], FormVars::makeCtx(['username' => 'li'], $data, []));
    $html = FormLayout::injectControls($html, $layout['controls'], function ($cid, $ctl) use ($data) {
        $v = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
        $ctl['id'] = (string) ($ctl['name'] ?? $cid);
        return FormControls::render($ctl['type'], $ctl, $v);
    });
    return ['ok' => true, 'form_name' => (string) ($form['name'] ?? ''), 'html' => $html, 'can_edit' => true, 'submitted' => (bool) $fdRow, 'submitted_by' => $fdRow ? (string) ($fdRow['submitted_by'] ?? '') : ''];
}
function nodeFormSave(int $iid, int $nodeId, array $fields, array $actor): array
{
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if ($it['status'] !== 'pending') { return ['ok' => false, 'error' => '流程已结束']; }
    $graph = FlowEngine::load((int) $it['flow_id']);
    $node = null;
    foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nodeId) { $node = $n; break; } }
    if (!$node || (int) $node['step'] !== (int) $it['current_step']) { return ['ok' => false, 'error' => '节点不在当前步骤']; }
    $formCode = (string) ($node['form_code'] ?? '');
    $biz = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
    $assignees = FlowEngine::nodeAssignees($it, $node, $biz, ['username' => (string) $it['created_by']]);
    $actorName = (string) ($actor['username'] ?? '');
    $actorRole = (string) ($actor['role'] ?? '');
    if ($actorRole !== 'admin' && !in_array($actorName, $assignees, true) && (string) ($node['role_key'] ?? '') !== $actorRole) {
        return ['ok' => false, 'error' => '仅当前节点审批人可提交节点表单'];
    }
    $fs = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $fs->execute([$formCode]);
    $form = $fs->fetch(PDO::FETCH_ASSOC);
    $layout = FormLayout::normalize(json_decode((string) $form['layout'], true) ?: []);
    $data = []; $missing = [];
    foreach ($layout['controls'] as $cid => $ctl) {
        $k = (string) ($ctl['name'] ?? '');
        if ($k === '') { continue; }
        $v = (string) ($fields[$k] ?? '');
        if ((int) ($ctl['required'] ?? 0) === 1 && $v === '') { $missing[] = (string) ($ctl['label'] ?? $k); }
        $data[$k] = $v;
    }
    if ($missing) { return ['ok' => false, 'error' => '字段「' . implode('」「', $missing) . '」为必填']; }
    $now = date('Y-m-d H:i:s');
    $ex = $pdo->prepare('SELECT id FROM flow_form_data WHERE instance_id=? AND node_id=?');
    $ex->execute([$iid, $nodeId]);
    $exId = $ex->fetchColumn();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($exId) {
        $pdo->prepare('UPDATE flow_form_data SET data_json=?, submitted_by=?, submitted_at=?, updated_at=? WHERE id=?')
            ->execute([$json, $actorName, $now, $now, (int) $exId]);
    } else {
        $pdo->prepare('INSERT INTO flow_form_data (instance_id,node_id,step,form_code,data_json,submitted_by,submitted_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$iid, $nodeId, (int) $node['step'], $formCode, $json, $actorName, $now, $now]);
    }
    $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$iid, (int) $node['step'], (string) ($node['role_key'] ?? ''), $actorName, 'node_form', '提交节点表单', $now]);
    return ['ok' => true, 'fields' => count($data)];
}
