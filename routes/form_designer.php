<?php
/* ============================================================
 * 表单设计器 API（F2 三段式画布）
 * - GET  /api/form-designer/load?code=xxx  加载表单（layout 旧格式自动转 v2）
 * - POST /api/form-designer/save            保存 layout v2
 * - POST /api/form-designer/create          新建表单（name/entity）
 * - GET  /api/form/history?code=&field=     表单字段历史值（F8 智能检索输入框）
 * ============================================================ */
/* 🔒 P3 克隆：设计态 API 服务端强制闸（原【完全裸奔】） */
if (strpos($path, '/api/form-designer/') === 0) { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('表单设计器'); }

/* ---------------- 表单字段历史值（F8 智能检索输入框数据源） ---------------- */
if ($path === '/api/form/history' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $code = trim((string) ($_GET['code'] ?? ''));
    $field = trim((string) ($_GET['field'] ?? ''));
    if ($code === '' || $field === '') { json_out(['ok' => true, 'values' => []]); }
    $st = db()->prepare('SELECT entity FROM form_defs WHERE code=?');
    $st->execute([$code]);
    $entity = $st->fetchColumn();
    if (!$entity) { json_out(['ok' => true, 'values' => []]); }
    // 从该类表单历史记录取该字段去重值（按最近优先）
    $p = '$.' . $field;
    $st2 = db()->prepare("SELECT DISTINCT json_extract(data_json, ?) v FROM generic_records WHERE entity=? AND json_extract(data_json, ?) IS NOT NULL AND json_extract(data_json, ?) != '' ORDER BY id DESC LIMIT 30");
    $st2->execute([$p, $entity, $p, $p]);
    $values = array_map('strval', $st2->fetchAll(PDO::FETCH_COLUMN));
    json_out(['ok' => true, 'values' => $values]);
}

/* ---------------- 🌐 S2 2026-10-08 · API 数据源支撑（表单设计器「⑧ API」类型） ----------------
 * GET /api/form-designer/contract-apis  集成中心契约接口清单（只读·无敏感字段·继承上方 DesignAccess 设计态闸）
 *   ⇒ 数据源与 /api/httpbuilder/contract-apis 同一底表（integration_contracts.endpoints），
 *     但【不放行 auth/headers 等敏感配置】，只回 id/名称/方法/路径/实体 —— 禁手填 URL 的纯点选数据。
 * GET /api/form-designer/engine-list    引擎清单（SsoService 注册表·key/name/reserved）
 */
if ($path === '/api/form-designer/contract-apis' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = db()->query('SELECT id, source_name, status, contract FROM integration_contracts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $j = json_decode((string) $r['contract'], true);
        if (!is_array($j)) { continue; }
        $eps = is_array($j['endpoints'] ?? null) ? $j['endpoints'] : [];
        foreach ($eps as $idx => $ep) {
            if (!is_array($ep)) { continue; }
            $m = strtoupper((string) ($ep['method'] ?? 'GET'));
            if ($m !== 'GET') { continue; } /* 取数=读：只列 GET 接口 */
            $out[] = [
                'contract_id' => (int) $r['id'],
                'contract_name' => (string) $r['source_name'],
                'status' => (string) $r['status'],
                'ep_index' => (int) $idx,
                'entity' => (string) ($ep['entity'] ?? ''),
                'path' => (string) ($ep['path'] ?? ''),
                'method' => $m,
            ];
        }
    }
    json_out(['ok' => true, 'rows' => $out, 'total' => count($out)]);
}
if ($path === '/api/form-designer/engine-list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/SsoService.php';
    $out = [];
    foreach (SsoService::engines() as $k => $e) {
        $out[] = ['key' => (string) $k, 'name' => (string) ($e['name'] ?? $k), 'reserved' => !empty($e['reserved'])];
    }
    json_out(['ok' => true, 'rows' => $out]);
}

if ($path === '/api/form-designer/load' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormVars.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $code = trim((string) ($_GET['code'] ?? ''));
    if ($code === '') { json_out(['ok' => false, 'error' => '表单代号必填']); }
    $st = db()->prepare('SELECT * FROM form_defs WHERE code=?');
    $st->execute([$code]);
    $f = $st->fetch();
    if (!$f) { json_out(['ok' => false, 'error' => '表单不存在']); }
    $rawLayout = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
    // 旧格式自动转 v2（拖拽模式字段列表 → html + controls）
    if (!FormLayout::isV2($rawLayout)) {
        $fields = [];
        try {
            $fs = db()->prepare('SELECT field, ftype, label FROM field_meta WHERE entity=? AND enabled=1');
            $fs->execute([(string) $f['entity']]);
            $fields = $fs->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
        $rawLayout = FormLayout::fromLegacy($rawLayout, $fields);
    }
    $rawLayout = FormLayout::normalize($rawLayout);
    // 流程定义列表（设计器流程绑定用）
    $flows = [];
    try {
        $fs2 = db()->query('SELECT id, name, biz_type FROM flow_defs WHERE enabled=1 ORDER BY id');
        foreach ($fs2->fetchAll(PDO::FETCH_ASSOC) as $fl2) { $flows[] = $fl2; }
    } catch (Throwable $e) {}
    json_out([
        'ok' => true,
        'form' => [
            'id' => (int) $f['id'], 'code' => $f['code'], 'name' => $f['name'],
            'entity' => (string) $f['entity'], 'submit_label' => (string) ($f['submit_label'] ?? ''),
            'domain' => (string) ($f['domain'] ?? ''), 'tab_code' => (string) ($f['tab_code'] ?? ''),
            'flow_id' => (int) ($f['flow_id'] ?? 0),
            'design_mode' => in_array((string) ($f['design_mode'] ?? 'entry'), ['entry', 'overlay', 'doc'], true) ? (string) $f['design_mode'] : 'entry',
            'print_config' => json_decode((string) ($f['print_config'] ?? '{}'), true) ?: [],
        ],
        'layout' => $rawLayout,
        'controls_all' => FormControls::all(),
        'vars' => FormVars::list(),
        'flows' => $flows,
    ]);
}

if ($path === '/api/form-designer/save' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormVars.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($in['code'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $layout = (array) ($in['layout'] ?? []);
    if ($code === '' || $name === '') { json_out(['ok' => false, 'error' => '代号/名称必填']); }
    $layout = FormLayout::normalize($layout);
    [$okV, $errsV] = FormLayout::validate($layout);
    if (!$okV) { json_out(['ok' => false, 'error' => '布局校验失败：' . implode('；', $errsV)]); }
    $ex = db()->prepare('SELECT COUNT(*) FROM form_defs WHERE code=?');
    $ex->execute([$code]);
    $json = json_encode($layout, JSON_UNESCAPED_UNICODE);
    $flowId = max(0, (int) ($in['flow_id'] ?? 0));
    $printConfig = json_encode((array) ($in['print_config'] ?? []), JSON_UNESCAPED_UNICODE);
    $designMode = in_array((string) ($in['design_mode'] ?? 'entry'), ['entry', 'overlay', 'doc'], true) ? (string) $in['design_mode'] : 'entry';
    if ($ex->fetchColumn()) {
        db()->prepare('UPDATE form_defs SET name=?, layout=?, flow_id=?, print_config=?, design_mode=?, updated_at=datetime("now","localtime") WHERE code=?')
            ->execute([$name, $json, $flowId, $printConfig, $designMode, $code]);
    } else {
        db()->prepare('INSERT INTO form_defs (code, name, entity, layout, flow_id, print_config, design_mode, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,1,?,datetime("now","localtime"),datetime("now","localtime"))')
            ->execute([$code, $name, (string) ($in['entity'] ?? $code), $json, $flowId, $printConfig, $designMode, (string) ($me['username'] ?? '')]);
    }
    /* 📦 创建实体：控件字段自动注册到 field_meta（Word 模式：设计完表格控件，实体+字段即建立，数据可存可查） */
    $entity = (string) ($in['entity'] ?? $code);
    if ($entity !== '') {
        $ftypeMap = ['text' => 'text', 'textarea' => 'text', 'password' => 'text', 'email' => 'text', 'tel' => 'text', 'url' => 'text', 'search' => 'text', 'icon_input' => 'text', 'autocomplete' => 'text', 'hidden_data' => 'text', 'label' => 'text', 'note' => 'text', 'mark' => 'text', 'link' => 'text', 'user_pick' => 'text', 'signature' => 'text',
            'number' => 'number', 'slider' => 'number', 'rating' => 'number',
            'date' => 'date', 'datetime' => 'date', 'time' => 'date', 'month' => 'date', 'week' => 'date',
            'select' => 'dict', 'select_multi' => 'dict', 'radio' => 'dict', 'bool' => 'dict', 'tree' => 'dict', 'cascade' => 'dict', 'segment' => 'dict', 'multi_select' => 'dict',
            'file' => 'file', 'image' => 'file', 'color' => 'text'];
        $now = date('Y-m-d H:i:s');
        $stCnt = db()->prepare('SELECT COUNT(*) FROM field_meta WHERE entity=? AND field=?');
        $stUp = db()->prepare('UPDATE field_meta SET label=?, ftype=?, updated_at=? WHERE entity=? AND field=?');
        $stIn = db()->prepare('INSERT INTO field_meta (entity, field, label, ftype, dict_key, required, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,1,?,?)');
        $sort = 10;
        foreach ((array) ($layout['controls'] ?? []) as $cld) {
            $fname = (string) ($cld['name'] ?? '');
            if ($fname === '' || isset($fname[64])) { continue; }
            $flabel = (string) ($cld['label'] ?? $fname);
            $ftype = $ftypeMap[(string) ($cld['type'] ?? '')] ?? 'text';
            $stCnt->execute([$entity, $fname]);
            if ($stCnt->fetchColumn()) {
                $stUp->execute([$flabel, $ftype, $now, $entity, $fname]);
            } else {
                $stIn->execute([$entity, $fname, $flabel, $ftype, (string) ($cld['dict_key'] ?? ''), (int) !empty($cld['required']), $sort, $now, $now]);
                $sort += 10;
            }
        }
    }
    json_out(['ok' => true, 'code' => $code, 'controls' => count($layout['controls']), 'anchors' => count(FormLayout::anchors($layout['html']))]);
}

/* 🚀 发布转正：固化为业务实体（entity_meta + field_meta 完整字段 + 子表实体 + 字典关联） */
if ($path === '/api/form-designer/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($in['code'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $entity = trim((string) ($in['entity'] ?? $code));
    $layout = FormLayout::normalize((array) ($in['layout'] ?? []));
    if ($code === '' || $name === '' || $entity === '') { json_out(['ok' => false, 'error' => '代号/名称/实体必填']); }
    $now = date('Y-m-d H:i:s');
    $uname = (string) ($me['username'] ?? '');
    /* 1) 表单标记已发布 */
    db()->prepare('UPDATE form_defs SET published=1, updated_at=? WHERE code=?')->execute([$now, $code]);
    /* 2) 实体注册（entity_meta：实体名/用途描述/子表清单） */
    $subs = [];
    foreach ((array) ($layout['controls'] ?? []) as $cld) {
        if (($cld['type'] ?? '') === 'subtable' && !empty($cld['table'])) { $subs[] = (string) $cld['table']; }
    }
    $subJson = json_encode(array_values(array_unique($subs)), JSON_UNESCAPED_UNICODE);
    $stE = db()->prepare('SELECT id FROM entity_meta WHERE entity=?');
    $stE->execute([$entity]);
    if ($stE->fetchColumn()) {
        db()->prepare('UPDATE entity_meta SET name=?, desc_text=?, sub_tables=?, updated_at=? WHERE entity=?')
            ->execute([$name, (string) ($in['desc'] ?? ''), $subJson, $now, $entity]);
    } else {
        db()->prepare('INSERT INTO entity_meta (entity, name, desc_text, sub_tables, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
            ->execute([$entity, $name, (string) ($in['desc'] ?? ''), $subJson, $uname, $now, $now]);
    }
    /* 3) 字段固化（field_meta 完整：描述/长度/唯一/编码/字典） */
    $ftypeMap = ['text' => 'text', 'textarea' => 'text', 'password' => 'text', 'email' => 'text', 'tel' => 'text', 'url' => 'text', 'search' => 'text', 'icon_input' => 'text', 'autocomplete' => 'text', 'hidden_data' => 'text', 'label' => 'text', 'note' => 'text', 'mark' => 'text', 'link' => 'text', 'user_pick' => 'text', 'signature' => 'text', 'color' => 'text',
            'number' => 'number', 'slider' => 'number', 'rating' => 'number',
            'date' => 'date', 'datetime' => 'date', 'time' => 'date', 'month' => 'date', 'week' => 'date',
            'select' => 'dict', 'select_multi' => 'dict', 'radio' => 'dict', 'bool' => 'dict', 'tree' => 'dict', 'cascade' => 'dict', 'segment' => 'dict', 'multi_select' => 'dict',
            'file' => 'file', 'image' => 'file'];
    $stC = db()->prepare('SELECT COUNT(*) FROM field_meta WHERE entity=? AND field=?');
    $stUp = db()->prepare('UPDATE field_meta SET label=?, ftype=?, dict_key=?, fd_desc=?, f_len=?, is_unique=?, is_code=?, updated_at=? WHERE entity=? AND field=?');
    $stIn = db()->prepare('INSERT INTO field_meta (entity, field, label, ftype, dict_key, fd_desc, f_len, is_unique, is_code, required, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?,?)');
    $sort = 10; $count = 0;
    foreach ((array) ($layout['controls'] ?? []) as $cld) {
        $fname = (string) ($cld['name'] ?? '');
        if ($fname === '' || isset($fname[64])) { continue; }
        $flabel = (string) ($cld['label'] ?? $fname);
        $ftype = $ftypeMap[(string) ($cld['type'] ?? '')] ?? 'text';
        $dict = (string) ($cld['dict_key'] ?? '');
        $desc = (string) ($cld['fd_desc'] ?? '');
        $len = max(0, (int) ($cld['f_len'] ?? 0));
        $uniq = !empty($cld['is_unique']) ? 1 : 0;
        $iscode = !empty($cld['is_code']) ? 1 : 0;
        $stC->execute([$entity, $fname]);
        if ($stC->fetchColumn()) {
            $stUp->execute([$flabel, $ftype, $dict, $desc, $len, $uniq, $iscode, $now, $entity, $fname]);
        } else {
            $stIn->execute([$entity, $fname, $flabel, $ftype, $dict, $desc, $len, $uniq, $iscode, (int) !empty($cld['required']), $sort, $now, $now]);
            $sort += 10;
        }
        $count++;
    }
    /* 4) 子表实体注册（entity_dtN 独立实体） */
    foreach ($subs as $stn) {
        $stS = db()->prepare('SELECT id FROM entity_meta WHERE entity=?');
        $stS->execute([$stn]);
        if (!$stS->fetchColumn()) {
            db()->prepare('INSERT INTO entity_meta (entity, name, desc_text, sub_tables, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
                ->execute([$stn, $name . '·明细', '', '[]', $uname, $now, $now]);
        }
    }
    json_out(['ok' => true, 'code' => $code, 'entity' => $entity, 'fields' => $count, 'subs' => count($subs)]);
}
