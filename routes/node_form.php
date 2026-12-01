<?php
/* ============================================================
 * 节点表单（M2）：流程节点绑定自己的表单，审批时填写提交
 * - GET  /api/flows/node-form-view?id=实例id   服务端渲染节点表单 HTML（一源四渲+回显）
 * - POST /api/flows/node-form                   提交节点表单（权限/收集/必填/upsert/留痕）
 * ============================================================ */
require_once __DIR__ . '/../core/FlowEngine.php';
require_once __DIR__ . '/../core/FormLayout.php';
require_once __DIR__ . '/../core/FormControls.php';
require_once __DIR__ . '/../core/FormVars.php';

/* ─── 节点表单视图（服务端渲染表单 HTML + 已提交回显） ─── */
if ($path === '/api/flows/node-form-view' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $iid = (int) ($_GET['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) { json_out(['ok' => false, 'error' => '实例不存在']); }
    $graph = FlowEngine::load((int) $it['flow_id']);
    $node = null;
    foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $node = $n; break; } }
    if (!$node) { json_out(['ok' => false, 'error' => '节点不存在']); }
    $formCode = (string) ($node['form_code'] ?? '');
    if ($formCode === '') { json_out(['ok' => false, 'error' => '该节点未绑定表单']); }
    // 权限：当前节点审批人可填
    $biz = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
    $assignees = FlowEngine::nodeAssignees($it, $node, $biz, ['username' => (string) $it['created_by']]);
    $actorName = (string) ($me['username'] ?? '');
    $actorRole = (string) ($me['role'] ?? '');
    $canEdit = ($it['status'] === 'pending' && (int) $it['current_step'] === (int) $node['step'])
        && ($actorRole === 'admin' || in_array($actorName, $assignees, true));   /* 🔒 P1 跨引擎：删 role_key 硬比 */
    // 表单定义
    $fs = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $fs->execute([$formCode]);
    $form = $fs->fetch(PDO::FETCH_ASSOC);
    if (!$form) { json_out(['ok' => false, 'error' => '表单不存在：' . $formCode]); }
    $layout = json_decode((string) ($form['layout'] ?? '[]'), true) ?: [];
    if (!FormLayout::isV2($layout)) { json_out(['ok' => false, 'error' => '表单非 v2 布局']); }
    $layout = FormLayout::normalize($layout);
    // 已提交数据回显
    $data = [];
    $ffd = $pdo->prepare('SELECT * FROM flow_form_data WHERE instance_id=? AND node_id=? ORDER BY id DESC LIMIT 1');
    $ffd->execute([$iid, (int) $node['id']]);
    $fdRow = $ffd->fetch(PDO::FETCH_ASSOC);
    if ($fdRow) { $data = json_decode((string) $fdRow['data_json'], true) ?: []; }
    // 渲染（一源四渲：同一渲染器）
    $html = FormVars::resolve($layout['html'], FormVars::makeCtx($me, $data, []));
    $html = FormLayout::injectControls($html, $layout['controls'], function ($cid, $ctl) use ($data, $canEdit) {
        $v = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
        $ctl['id'] = (string) ($ctl['name'] ?? $cid);
        if (!$canEdit) { $ctl['readonly'] = 1; }
        return FormControls::render($ctl['type'], $ctl, $v);
    });
    if ((string) ($layout['css'] ?? '') !== '') { $html .= '<style>' . $layout['css'] . '</style>'; }
    json_out([
        'ok' => true,
        'form_code' => $formCode, 'form_name' => (string) ($form['name'] ?? ''),
        'node_id' => (int) $node['id'], 'instance_id' => $iid,
        'can_edit' => $canEdit, 'submitted' => (bool) $fdRow,
        'submitted_by' => $fdRow ? (string) ($fdRow['submitted_by'] ?? '') : '',
        'submitted_at' => $fdRow ? (string) ($fdRow['submitted_at'] ?? '') : '',
        'html' => $html,
    ]);
}

/* ─── 节点表单提交（仅当前节点审批人：收集 + 必填兜底 + upsert + 留痕） ─── */
if ($path === '/api/flows/node-form' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $iid = (int) ($d['instance_id'] ?? 0);
    $nodeId = (int) ($d['node_id'] ?? 0);
    $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
    if ($iid === 0 || $nodeId === 0) { json_out(['ok' => false, 'error' => '缺少实例或节点']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) { json_out(['ok' => false, 'error' => '实例不存在']); }
    if ($it['status'] !== 'pending') { json_out(['ok' => false, 'error' => '流程已结束，不能提交']); }
    $graph = FlowEngine::load((int) $it['flow_id']);
    $node = null;
    foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nodeId) { $node = $n; break; } }
    if (!$node || (int) $node['step'] !== (int) $it['current_step']) { json_out(['ok' => false, 'error' => '节点不在当前步骤']); }
    $formCode = (string) ($node['form_code'] ?? '');
    if ($formCode === '') { json_out(['ok' => false, 'error' => '该节点未绑定表单']); }
    // 权限：仅当前节点审批人
    $biz = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
    $assignees = FlowEngine::nodeAssignees($it, $node, $biz, ['username' => (string) $it['created_by']]);
    $actorName = (string) ($me['username'] ?? '');
    $actorRole = (string) ($me['role'] ?? '');
    if ($actorRole === 'admin' && !in_array($actorName, $assignees, true)) { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('节点表单提交', 'admin 非本节点审批人仍提交'); }
    if ($actorRole !== 'admin' && !in_array($actorName, $assignees, true)) {   /* 🔒 P1 跨引擎：删 role_key 硬比（对齐策元母本 M2 · 契约 docs/三方统一口径.md L85） */
        json_out(['ok' => false, 'error' => '仅当前节点审批人可提交节点表单']);
    }
    // 表单 layout 收集（v2 控件 name + 必填兜底）
    $fs = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $fs->execute([$formCode]);
    $form = $fs->fetch(PDO::FETCH_ASSOC);
    if (!$form) { json_out(['ok' => false, 'error' => '表单不存在：' . $formCode]); }
    $layout = json_decode((string) ($form['layout'] ?? '[]'), true) ?: [];
    if (!FormLayout::isV2($layout)) { json_out(['ok' => false, 'error' => '表单非 v2 布局']); }
    $layout = FormLayout::normalize($layout);
    $data = [];
    $missing = [];
    foreach ($layout['controls'] as $cid => $ctl) {
        $k = (string) ($ctl['name'] ?? '');
        if ($k === '') { continue; }
        $v = (string) ($fields[$k] ?? '');
        if ((int) ($ctl['required'] ?? 0) === 1 && $v === '') { $missing[] = (string) ($ctl['label'] ?? $k); }
        $data[$k] = $v;
    }
    if ($missing) { json_out(['ok' => false, 'error' => '字段「' . implode('」「', $missing) . '」为必填']); }
    // upsert：同实例同节点覆盖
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
    // 留痕
    $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$iid, (int) $node['step'], (string) ($node['role_key'] ?? ''), $actorName, 'node_form', '提交节点表单「' . (string) ($form['name'] ?? $formCode) . '」', $now]);
    json_out(['ok' => true, 'node_id' => $nodeId, 'form_code' => $formCode, 'fields' => count($data)]);
}
