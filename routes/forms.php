<?php
/* ---------------- 🤖 AI 表单设计 API（智能体按自然语言自动设计表单） ---------------- */
if ($path === '/api/forms/ai-design' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $desc = trim((string) ($d['desc'] ?? ''));
    if ($desc === '') { json_out(['ok' => false, 'error' => '请描述要设计的表单']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');

    /* 1) 尝试 LLM 生成（智能路由 pro，降级候选逐个试——坏模型自动跳过） */
    $design = null;
    $prompt = "你是企业软件的表单设计专家。根据用户的自然语言描述，设计一个业务表单，严格输出 JSON（不要任何其他文字，不要 markdown 包裹）：
"
        . "{\"name\":\"表单中文名\",\"entity\":\"英文实体代号(小写下划线)\",\"submit_label\":\"提交按钮文案\",\"layout\":[{\"title\":\"分区名\",\"cols\":2,\"fields\":[{\"field\":\"字段英文名\",\"label\":\"字段中文名\",\"ftype\":\"text|number|date|textarea|select|bool\",\"dict_key\":\"下拉时字典编码否则空\",\"required\":true}]}],\"list_fields\":[\"列表显示字段\"],\"sub_tables\":[{\"key\":\"items\",\"name\":\"明细子表名\",\"cols\":[{\"field\":\"列英文名\",\"label\":\"列中文名\",\"ftype\":\"text|number|date|calc\",\"width\":120,\"required\":true,\"expr\":\"计算式如 qty*price 否则空\",\"sum\":true}]}],\"print_config\":{\"paper\":\"a4|triplex|voucher\",\"header\":\"页眉如 {{公司名}} · {{表单名}} · {{单据号}}\",\"footer\":\"页脚如 制单：{{用户}} · 第 {{页码}} 页\"},\"code_format\":{\"prefix\":\"单据前缀如 PO\",\"date_format\":\"Ymd\",\"seq_len\":4}}
"
        . "要求：字段 6~12 个，按业务逻辑分 1~3 个分区，含必要字段（申请人/日期/金额等视业务），ftype 用 text/number/date/textarea/select/bool；若描述含'明细/清单/行项目'则生成 sub_tables 明细子表（列含 calc 计算列和 sum 合计）；若描述含'三联/凭证/打印'则 print_config 选 triplex/voucher 纸型；code_format 视单据类型给前缀。用户描述：{$desc}";
    $cands = array_values(array_filter(ModelRouter::pool('llm'), function ($mm) { return (int) ($mm['enabled'] ?? 0) === 1 && $mm['status'] === 'passed'; }));
    // 排序：last_ok（最近成功）优先 → 其次轻量优先（快）——坏模型短超时快速跳过
    // 本地优先（127.0.0.1 无外网超时风险）→ last_ok → 延迟
    usort($cands, function ($x, $y) {
        $xl = str_contains((string) ($x['base_url'] ?? ''), '127.0.0.1') || str_contains((string) ($x['base_url'] ?? ''), 'localhost');
        $yl = str_contains((string) ($y['base_url'] ?? ''), '127.0.0.1') || str_contains((string) ($y['base_url'] ?? ''), 'localhost');
        if ($xl !== $yl) { return $xl ? -1 : 1; }
        $lx = (string) ($x['last_ok'] ?? ''); $ly = (string) ($y['last_ok'] ?? '');
        if ($lx && !$ly) { return -1; } if (!$lx && $ly) { return 1; }
        return ((int) $x['latency_ms']) <=> ((int) $y['latency_ms']);
    });
    $tried = 0;
    foreach (array_slice($cands, 0, 4) as $cm) {
        $tried++;
        if ($tried > 4) { break; }
        // 短超时（15s）：假通过/超时模型快速跳过
        $cm['timeout'] = 25;
        $reply = ModelRouter::ask($cm, [
            ['role' => 'system', 'content' => '你只输出合法 JSON，不输出任何其他内容。'],
            ['role' => 'user', 'content' => $prompt],
        ], ['max_tokens' => 2000]);
        if ($reply) {
            $json = preg_replace('/```json\s*|```\s*/', '', (string) $reply);
            $json = trim((string) preg_replace('/^[^{]*|\s*}\s*$/s', '', $json), " \t\n\r");
            // 找第一个 { 到最后一个 }
            $s = strpos($json, '{'); $e = strrpos($json, '}');
            if ($s !== false && $e !== false && $e > $s) { $json = substr($json, $s, $e - $s + 1); }
            $parsed = json_decode($json, true);
            if (is_array($parsed) && !empty($parsed['name']) && !empty($parsed['layout'])) { $design = $parsed; break; }
        }
    }
    /* 2) LLM 失败降级：关键词启发式模板 */
    if (!$design) {
        $design = fallbackDesign($desc);
    }
    if (!$design) { json_out(['ok' => false, 'error' => 'AI 生成失败，请重试或手动设计']); }

    /* 3) 落库：实体（若不存在）→ field_meta 批量 → form_defs */
    $name = (string) ($design['name'] ?? '自定义表单');
    $entity = strtolower(trim((string) ($design['entity'] ?? '')));
    if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $entity)) {
        $entity = 'form_' . substr(md5($name . time()), 0, 8);
    }
    // 已存在则追加后缀避免冲突
    $cnt = (int) $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?')->execute([$entity]) ? 0 : 0;
    $st = $pdo->prepare('SELECT COUNT(*) c FROM form_defs WHERE entity=?'); $st->execute([$entity]);
    if ((int) $st->fetchColumn() > 0) { $entity .= '_' . rand(10, 99); }

    $sort = 1; $usedFields = [];
    $layout = [];
    foreach ((array) ($design['layout'] ?? []) as $sec) {
        $fields = [];
        foreach ((array) ($sec['fields'] ?? []) as $fd) {
            $field = strtolower(trim((string) ($fd['field'] ?? '')));
            if ($field === '' || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $field)) { $field = 'f' . $sort; }
            $label = (string) ($fd['label'] ?? $field);
            $ftype = in_array((string) ($fd['ftype'] ?? ''), ['text', 'number', 'date', 'textarea', 'select', 'bool'], true) ? (string) $fd['ftype'] : 'text';
            $dk = (string) ($fd['dict_key'] ?? '');
            $req = !empty($fd['required']) ? 1 : 0;
            try {
                $pdo->prepare('INSERT OR IGNORE INTO field_meta (entity,field,label,ftype,dict_key,required,mask,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,0,?,1,?,?)')
                    ->execute([$entity, $field, $label, $ftype, $dk, $req, $sort, $now, $now]);
            } catch (Throwable $e) { /* 已存在跳过 */ }
            $fields[] = $field; $usedFields[] = $field;
            $sort++;
        }
        if ($fields) { $layout[] = ['title' => (string) ($sec['title'] ?? '基本信息'), 'cols' => (int) ($sec['cols'] ?? 2) === 1 ? 1 : 2, 'fields' => $fields]; }
    }
    if (!$layout) { json_out(['ok' => false, 'error' => 'AI 未生成有效字段']); }
    $listFields = array_values(array_intersect((array) ($design['list_fields'] ?? []), $usedFields));
    if (!$listFields) { $listFields = array_slice($usedFields, 0, 3); }
    $code = 'f-' . $entity;
    // P2-11 深化：子表 sub_tables / 打印版式 print_config / 编码 code_format（AI 可选输出）
    $subTables = [];
    foreach ((array) ($design['sub_tables'] ?? []) as $st2) {
        $cols2 = [];
        foreach ((array) ($st2['cols'] ?? []) as $c2) {
            $cols2[] = [
                'field' => (string) ($c2['field'] ?? 'f' . count($cols2)),
                'label' => (string) ($c2['label'] ?? ''),
                'ftype' => in_array((string) ($c2['ftype'] ?? ''), ['text', 'number', 'date', 'calc'], true) ? (string) $c2['ftype'] : 'text',
                'width' => (int) ($c2['width'] ?? 120),
                'required' => !empty($c2['required']) ? 1 : 0,
                'expr' => (string) ($c2['expr'] ?? ''),
                'sum' => !empty($c2['sum']) ? 1 : 0,
            ];
        }
        if ($cols2) {
            $subTables[] = ['key' => (string) ($st2['key'] ?? 'items'), 'name' => (string) ($st2['name'] ?? '明细'), 'min_rows' => 1,
                'max_height' => 360, 'page_size' => 0, 'sum_pos' => 'bottom', 'row_height' => 0, 'max_rows' => 500, 'cols' => $cols2];
        }
    }
    $pc = (array) ($design['print_config'] ?? []);
    $printCfg = ['paper' => (string) ($pc['paper'] ?? 'a4'), 'paper_w' => 210, 'paper_h' => 297, 'orientation' => 'portrait',
        'margin_top' => 12, 'margin_bottom' => 12, 'margin_left' => 10, 'margin_right' => 10,
        'header' => (string) ($pc['header'] ?? ''), 'footer' => (string) ($pc['footer'] ?? ''), 'one_page' => 0];
    $cf = (array) ($design['code_format'] ?? []);
    $codeFmt = ['prefix' => (string) ($cf['prefix'] ?? ''), 'date_format' => (string) ($cf['date_format'] ?? 'Ymd'), 'seq_len' => (int) ($cf['seq_len'] ?? 4)];
    $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,sub_tables,code_format,print_config,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?)')
        ->execute([$code, $name, $entity, json_encode($layout, JSON_UNESCAPED_UNICODE), (string) ($design['submit_label'] ?? '保存'), json_encode($listFields, JSON_UNESCAPED_UNICODE), json_encode($subTables, JSON_UNESCAPED_UNICODE), json_encode($codeFmt, JSON_UNESCAPED_UNICODE), json_encode($printCfg, JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
    json_out(['ok' => true, 'message' => 'AI 已设计表单「' . $name . '」', 'form' => ['code' => $code, 'name' => $name, 'entity' => $entity, 'fields' => count($usedFields), 'subs' => count($subTables), 'layout' => $layout, 'ai_generated' => true]]);
}

/* AI 失败降级：关键词启发式表单模板 */
function fallbackDesign(string $desc): ?array
{
    $fields = [['field' => 'title', 'label' => '标题', 'ftype' => 'text', 'required' => true]];
    $has = [];
    foreach (['日期' => ['date', 'date'], '金额' => ['amount', 'number'], '数量' => ['qty', 'number'], '申请人' => ['applicant', 'text'], '说明' => ['note', 'textarea'], '部门' => ['department', 'text']] as $kw => [$f, $t]) {
        if (mb_strpos($desc, $kw) !== false) { $fields[] = ['field' => $f, 'label' => $kw, 'ftype' => $t, 'required' => $kw === '日期']; $has[] = $f; }
    }
    if (count($fields) <= 1) { return null; }
    return [
        'name' => '自定义表单', 'entity' => 'custom_form', 'submit_label' => '保存',
        'layout' => [['title' => '基本信息', 'cols' => 'eq', 'fields' => $fields]],
        'list_fields' => array_slice($has, 0, 3),
    ];
}

/* ---------------- 📝 表单中心 API（form_meta 业务表单引擎：布局可配置） ---------------- */
if ($path === '/api/forms' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $forms = [];
    foreach ($pdo->query('SELECT * FROM form_defs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $f['layout'] = json_decode((string) $f['layout'], true) ?: [];
        $f['list_fields'] = json_decode((string) $f['list_fields'], true) ?: [];
        $f['sub_tables'] = json_decode((string) ($f['sub_tables'] ?? '[]'), true) ?: [];
        $f['code_format'] = json_decode((string) ($f['code_format'] ?? '{}'), true) ?: [];
        $f['print_config'] = json_decode((string) ($f['print_config'] ?? '{}'), true) ?: [];
        $forms[] = $f;
    }
    $entities = [];
    foreach ($pdo->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $entities[] = ['entity' => $e['entity'], 'fields' => (int) $e['c']];
    }
    json_out(['ok' => true, 'forms' => $forms, 'entities' => $entities]);
}
if ($path === '/api/forms' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        $code = trim((string) ($d['code'] ?? ''));
        $entity = trim((string) ($d['entity'] ?? ''));
        if ($name === '' || $code === '' || $entity === '') { json_out(['ok' => false, 'error' => '代号/名称/实体必填']); }
        $layout = json_encode((array) ($d['layout'] ?? []), JSON_UNESCAPED_UNICODE);
        $listFields = json_encode((array) ($d['list_fields'] ?? []), JSON_UNESCAPED_UNICODE);
        $subTables = json_encode((array) ($d['sub_tables'] ?? []), JSON_UNESCAPED_UNICODE);
        $codeFormat = json_encode((array) ($d['code_format'] ?? []), JSON_UNESCAPED_UNICODE);
        $printConfig = json_encode((array) ($d['print_config'] ?? []), JSON_UNESCAPED_UNICODE);
        // 设计模式三型（2026-08-12 老路定）：entry 录单 / overlay 套打 / doc 合同
        $designMode = in_array((string) ($d['design_mode'] ?? 'entry'), ['entry', 'overlay', 'doc'], true) ? (string) $d['design_mode'] : 'entry';
        if ($action === 'add') {
            try {
                $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,sub_tables,code_format,print_config,design_mode,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
                    ->execute([$code, $name, $entity, $layout, trim((string) ($d['submit_label'] ?? '保存')), $listFields, $subTables, $codeFormat, $printConfig, $designMode, (string) ($me['username'] ?? ''), $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '表单代号已存在']); }
        } else {
            $pdo->prepare('UPDATE form_defs SET code=?,name=?,entity=?,layout=?,submit_label=?,list_fields=?,sub_tables=?,code_format=?,print_config=?,design_mode=?,updated_at=? WHERE id=?')
                ->execute([$code, $name, $entity, $layout, trim((string) ($d['submit_label'] ?? '保存')), $listFields, $subTables, $codeFormat, $printConfig, $designMode, $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE form_defs SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'template') {
        // P2-12 模板库：从已有表单复制创建（form_defs + field_meta，不含业务数据）
        $from = trim((string) ($d['from'] ?? ''));
        $newCode = trim((string) ($d['code'] ?? ''));
        $newName = trim((string) ($d['name'] ?? ''));
        if ($from === '' || $newCode === '' || $newName === '') { json_out(['ok' => false, 'error' => '模板/代号/名称必填']); }
        $exist = $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE code=?'); $exist->execute([$newCode]);
        if ((int) $exist->fetchColumn() > 0) { json_out(['ok' => false, 'error' => '代号已存在']); }
        $ts = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $ts->execute([$from]);
        $src = $ts->fetch(PDO::FETCH_ASSOC);
        if (!$src) { json_out(['ok' => false, 'error' => '模板不存在']); }
        $newEntity = preg_replace('/[^a-z0-9_]/', '', strtolower($newCode));
        if ($newEntity === '') { $newEntity = 'form_' . substr(md5($newCode), 0, 8); }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,sub_tables,code_format,print_config,flow_id,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
                ->execute([$newCode, $newName, $newEntity, (string) $src['layout'], (string) ($src['submit_label'] ?? '保存'), (string) $src['list_fields'], (string) $src['sub_tables'], (string) $src['code_format'], (string) ($src['print_config'] ?? '{}'), (int) ($src['flow_id'] ?? 0), (string) ($me['username'] ?? ''), $now, $now]);
            $newId = (int) $pdo->lastInsertId();
            // 复制字段定义（entity 换新）
            $fs = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? AND enabled=1'); $fs->execute([(string) $src['entity']]);
            foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $pdo->prepare('INSERT INTO field_meta (entity,field,label,ftype,dict_key,required,mask,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?)')
                    ->execute([$newEntity, $f['field'], $f['label'], $f['ftype'], (string) ($f['dict_key'] ?? ''), (int) ($f['required'] ?? 0), (int) ($f['mask'] ?? 0), (int) ($f['sort'] ?? 0), $now, $now]);
            }
            $pdo->commit();
            json_out(['ok' => true, 'id' => $newId, 'code' => $newCode, 'fields' => $fs->rowCount()]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => '创建失败：' . $e->getMessage()]);
        }
    }
    /* 🗑 删除表单（2026-09-12 老路令：无引用才可在界面删除；要留痕）
       判据：先做引用检查，任一引用方命中 ⇒ 拒绝并说明被谁引用；全部为空才允许删。
       引用关系（实测 2026-09-12 · 三库通用，7 个引用方在鲜锋/智味/策元均存在）：
         - app_tabs.entity          按 entity 指（ftype='form' 的页签）
         - flow_nodes.form_code     按 code 指（流程节点绑定）
         - form_comments.form_code  按 code 指（表单评论）
         - perm_rules.entity        按 entity 指（权限规则）
         - generic_records.entity   按 entity 指（业务数据行）
         - field_meta.entity        按 entity 指（字段定义）
         - operation_log.entity     按 entity 指（操作留痕）
    */
    if ($action === 'delete' || $action === 'refcheck') {
        $fst = $pdo->prepare('SELECT id,code,name,entity FROM form_defs WHERE id=?');
        $fst->execute([$id]);
        $form = $fst->fetch(PDO::FETCH_ASSOC);
        if (!$form) { json_out(['ok' => false, 'error' => '表单不存在']); }
        $fCode = (string) $form['code'];
        $fEnt = (string) $form['entity'];
        $refs = [];
        $probe = function (string $label, string $sql, array $args) use ($pdo, &$refs) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute($args);
                $n = (int) $st->fetchColumn();
                if ($n > 0) { $refs[] = ['where' => $label, 'count' => $n]; }
            } catch (Throwable $e) {
                $refs[] = ['where' => $label, 'count' => -1, 'error' => '检查失败'];
            }
        };
        $probe('应用页签 app_tabs', 'SELECT COUNT(*) FROM app_tabs WHERE entity=?', [$fEnt]);
        $probe('流程节点 flow_nodes', 'SELECT COUNT(*) FROM flow_nodes WHERE form_code=?', [$fCode]);
        $probe('表单评论 form_comments', 'SELECT COUNT(*) FROM form_comments WHERE form_code=?', [$fCode]);
        $probe('权限规则 perm_rules', 'SELECT COUNT(*) FROM perm_rules WHERE entity=?', [$fEnt]);
        $probe('业务数据 generic_records', 'SELECT COUNT(*) FROM generic_records WHERE entity=?', [$fEnt]);
        $probe('字段定义 field_meta', 'SELECT COUNT(*) FROM field_meta WHERE entity=?', [$fEnt]);
        $probe('操作留痕 operation_log', 'SELECT COUNT(*) FROM operation_log WHERE entity=?', [$fEnt]);

        if ($action === 'refcheck') {
            json_out(['ok' => true, 'id' => $id, 'code' => $fCode, 'referenced' => (bool) $refs, 'refs' => $refs]);
        }

        if ($refs) {
            $names = [];
            foreach ($refs as $r) { $names[] = $r['where'] . '（' . ($r['count'] < 0 ? '检查失败' : $r['count'] . ' 处') . '）'; }
            json_out(['ok' => false, 'error' => '该表单仍被引用，不可删除：' . implode('、', $names), 'refs' => $refs]);
        }

        /* 🔴 无引用 ⇒ 允许删除。留痕是硬要求（老路 2026-09-12「要留痕」）：
           留痕 + 删除 同一事务，任一步失败 ⇒ 整体回滚，绝不出现「删了但没痕」。
           留痕内容 = 删除前的完整快照（整行 JSON），保证事后可还原、可审计。 */
        $full = $pdo->prepare('SELECT * FROM form_defs WHERE id=?');
        $full->execute([$id]);
        $row = $full->fetch(PDO::FETCH_ASSOC) ?: [];
        $snapshot = json_encode($row, JSON_UNESCAPED_UNICODE);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,ip,created_at,sensitivity,old_value) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    (string) ($me['username'] ?? ''),
                    'DELETE',
                    'form_defs',
                    $fEnt,
                    $id,
                    '删除表单：code=' . $fCode . ' name=' . (string) $row['name'] . '（无引用检查通过）',
                    (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                    $now,
                    2,
                    $snapshot,
                ]);
            $pdo->prepare('DELETE FROM form_defs WHERE id=?')->execute([$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            json_out(['ok' => false, 'error' => '删除失败且未留痕，已整体回滚：' . $e->getMessage()]);
        }
        json_out(['ok' => true, 'id' => $id, 'code' => $fCode, 'logged' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------------- 🤖 AI 审批助手（风险识别 + 审批建议） ---------------- */
if ($path === '/api/forms/ai-review' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $formCode = trim((string) ($d['form'] ?? ''));
    $editId = (int) ($d['edit_id'] ?? 0);
    if ($formCode === '' || $editId <= 0) { json_out(['ok' => false, 'error' => '缺少表单/记录']); }
    $pdo = Database::pdo();
    /* 1. 表单 + 单据数据 */
    $formSt = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $formSt->execute([$formCode]);
    $form = $formSt->fetch(PDO::FETCH_ASSOC);
    if (!$form) { json_out(['ok' => false, 'error' => '表单不存在']); }
    $rec = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?');
    $rec->execute([$editId, (string) $form['entity']]);
    $row = $rec->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '单据不存在']); }
    $data = json_decode((string) $row['data_json'], true) ?: [];
    /* 2. 引用数据摘要（引用控件 → 引用详情，血缘上下文） */
    require_once __DIR__ . '/../core/KbService.php';
    $refsText = KbService::refsText($data);
    /* 3. 知识库 RAG：同类单据历史 + 审批批复（决策参考） */
    $kbText = '';
    try {
        $kw = (string) ($data['title'] ?? ($data['name'] ?? $form['name']));
        $kbDocs = KbService::search($kw . ' ' . implode(' ', array_slice(array_values($data), 0, 6)), 4);
        foreach ($kbDocs as $kd) {
            $kbText .= '[' . $kd['dtype'] . '] ' . $kd['title'] . '：' . mb_substr((string) $kd['content'], 0, 200) . "\n";
        }
    } catch (Throwable $e) {}
    /* 4. 敏感主体识别：供应商/物料/金额等字段（风险扫描重点） */
    $fieldsTxt = [];
    foreach ($data as $k => $v) {
        if (is_string($v) && $v !== '' && !in_array($k, ['code', 'status', '_subs'], true)) {
            if (mb_strlen($v) > 200) { $v = mb_substr($v, 0, 200) . '…'; }
            $fieldsTxt[] = $k . '=' . $v;
        }
    }
    $prompt = "你是企业业务流程的 AI 审批助手。请审查以下单据，识别风险并给出审批建议。\n"
        . "重点风险维度：1)供应商相关：资质是否齐全、经营状况、历史拖欠/信誉/纠纷（结合引用数据与知识库）；2)金额/价格合理性（比价、超预算）；3)物料/数量异常；4)合规性（流程/权限/依据缺失）；5)引用单据的上下文风险。\n"
        . "输出严格 JSON（不要 markdown 包裹）：{\"risks\":[{\"level\":\"high|medium|low\",\"item\":\"风险描述\"}],\"advice\":\"approve|reject|conditional\",\"summary\":\"一句话总评\"}\n"
        . "规则：没有依据的风险不要臆造（标注'建议核实'）；有知识库依据的明确标注来源。\n"
        . "单据（{$form['name']}）：\n" . implode("\n", $fieldsTxt)
        . ($refsText !== '' ? "\n引用上下文：{$refsText}" : '')
        . ($kbText !== '' ? "\n知识库相关历史：\n" . $kbText : '');
    $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.2, 'max_tokens' => 1200], 'pro');
    if (!$llmR) { json_out(['ok' => false, 'error' => 'AI 分析不可用（无可用 LLM 模型，请检查模型池）']); }
    $resp = trim((string) $llmR['content']);
    if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $resp, $m)) { $resp = trim($m[1]); }
    $parsed = json_decode($resp, true);
    if (!is_array($parsed)) {
        json_out(['ok' => false, 'error' => 'AI 输出无法解析，请重试']);
    }
    json_out([
        'ok' => true,
        'risks' => array_slice((array) ($parsed['risks'] ?? []), 0, 8),
        'advice' => (string) ($parsed['advice'] ?? 'conditional'),
        'summary' => (string) ($parsed['summary'] ?? ''),
        'referenced' => $kbText !== '' ? '知识库参考' : '',
    ]);
}

/* ---------------- 🌐 P1-7 远程数据源代理（S1 收口 2026-10-08：api:<cid>.<epi>@<engine> 契约引用 · SSRF 闸 · 留痕） ---------------- */
if ($path === '/api/forms/ds' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }

    /* 主通道：api:<contract_id>.<ep_index>@<engine> —— 引用集成中心已配置契约接口（B.10.2 配置动作；禁手填 URL） */
    $ds = trim((string) ($_GET['ds'] ?? ''));
    if ($ds !== '' && preg_match('/^api:(\d+)\.(\d+)@(\w+)$/', $ds, $m)) {
        $cid = (int) $m[1]; $epi = (int) $m[2]; $engine = (string) $m[3];
        require_once __DIR__ . '/../core/SsoService.php';
        /* ① 引擎白名单（只放行 SsoService 已注册且非 reserved 的引擎，禁任意主机） */
        $engines = SsoService::engines();
        if (!isset($engines[$engine]) || !empty($engines[$engine]['reserved'])) {
            json_out(['ok' => false, 'error' => 'SSRF 防护：引擎 ' . $engine . ' 不在注册表白名单']);
        }
        $base = rtrim((string) $engines[$engine]['base_url'], '/');
        /* ② 契约闸：confirmed 且 endpoint 存在且为 GET（取数=读） */
        $st = db()->prepare('SELECT source_name, status, contract FROM integration_contracts WHERE id = ?');
        $st->execute([$cid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在']); }
        if (($row['status'] ?? '') !== 'confirmed') { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 未确认，禁止取数']); }
        $j = json_decode((string) $row['contract'], true);
        $ep = is_array($j) ? ($j['endpoints'][$epi] ?? null) : null;
        if (!is_array($ep)) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在接口 #' . $epi]); }
        $epPath = (string) ($ep['path'] ?? '');
        if (strtoupper((string) ($ep['method'] ?? 'GET')) !== 'GET') { json_out(['ok' => false, 'error' => '仅支持 GET 取数接口']); }
        /* ③ 端点路径守卫（只允许引擎内只读 API 路径形态；防把契约改造成任意 URL） */
        if (!preg_match('#^/api/v1/[A-Za-z0-9_\-/\.\?=&%]+$#', $epPath)) {
            json_out(['ok' => false, 'error' => '接口路径不在允许形态（须 /api/v1/ 开头只读路径）']);
        }
        /* ④ 服务端执行（EngineAuth 签名·密钥不出服务端）+ 留痕 */
        require_once __DIR__ . '/../core/EngineAuth.php';
        $url = $base . $epPath;
        $t0 = microtime(true);
        $ch = curl_init($url);
        $sigLines = [];
        foreach (EngineAuth::signHeaders('GET', $epPath, '') as $hk => $hv) { $sigLines[] = $hk . ': ' . $hv; }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $sigLines),
            CURLOPT_TIMEOUT        => 6, CURLOPT_CONNECTTIMEOUT => 6,
        ]);
        $body = curl_exec($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = $body === false ? (string) curl_error($ch) : '';
        curl_close($ch);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('forms', 'ds-proxy', $cid,
                '表单数据源取数 api:' . $cid . '.' . $epi . '@' . $engine . ' ' . $epPath . ' ⇒ HTTP ' . $code . ' ' . $ms . 'ms（操作人 ' . (string) ($me['username'] ?? '?') . '）',
                ['module' => 'forms', 'sensitivity' => 'normal']);
        } catch (Throwable $eL) { }
        if ($body === false || $code < 200 || $code >= 400) {
            json_out(['ok' => false, 'error' => '数据源拉取失败（HTTP ' . $code . ($cerr !== '' ? '·' . $cerr : '') . '）']);
        }
        /* ⑤ 只取 items（value/label）——取数=展示性消费，不落业务库 */
        $jj = json_decode($body, true);
        $items = [];
        if (is_array($jj)) {
            $arr = $jj['list'] ?? $jj['data'] ?? $jj['items'] ?? $jj;
            if (!is_array($arr)) { $arr = []; }
            foreach ($arr as $it) {
                if (is_array($it)) {
                    $v = (string) ($it['value'] ?? $it['id'] ?? '');
                    $l = (string) ($it['label'] ?? $it['name'] ?? $it['text'] ?? $v);
                    $items[] = ['value' => $v, 'label' => $l];
                } else {
                    $items[] = ['value' => (string) $it, 'label' => (string) $it];
                }
            }
        }
        json_out(['ok' => true, 'items' => $items]);
    }

    /* 兼容通道：遗留 url= 参数（存量 0 用量，S0 实测）——补 SSRF 闸（对齐 routes/engine.php:371-381 先例） */
    $url = trim((string) ($_GET['url'] ?? ''));
    if (!preg_match('#^https?://#i', $url)) { json_out(['ok' => false, 'error' => '仅支持 http/https 数据源']); }
    $ph = parse_url($url);
    $host = strtolower((string) ($ph['host'] ?? ''));
    if ($host === '') { json_out(['ok' => false, 'error' => 'URL 无主机名']); }
    $ip = gethostbyname($host);
    $isPrivate = preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.|0\.|::1)/', $ip) === 1;
    if ($isPrivate) {
        require_once __DIR__ . '/../core/SsoService.php';
        $okHost = false;
        foreach (SsoService::engines() as $ee) {
            $b = parse_url(rtrim((string) ($ee['base_url'] ?? ''), '/'));
            if (strtolower((string) ($b['host'] ?? '')) === $host) { $okHost = true; break; }
        }
        if (!$okHost) { json_out(['ok' => false, 'error' => 'SSRF 防护：内网地址 ' . $host . ' 不在已注册引擎白名单，禁止请求']); }
    }
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: XianFeng/1.0\r\n", 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        /* file_get_contents 不可用（allow_url_fopen 关闭等）→ 回退 curl（对齐 engine.php 先例） */
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['User-Agent: XianFeng/1.0', 'Accept: application/json']]);
        $body = curl_exec($ch);
        curl_close($ch);
        if ($body === false) { json_out(['ok' => false, 'error' => '数据源拉取失败']); }
    }
    $j = json_decode($body, true);
    $items = [];
    if (is_array($j)) {
        $arr = $j['list'] ?? $j['data'] ?? $j['items'] ?? $j;
        if (!is_array($arr)) { $arr = []; }
        foreach ($arr as $it) {
            if (is_array($it)) {
                $v = (string) ($it['value'] ?? $it['id'] ?? '');
                $l = (string) ($it['label'] ?? $it['name'] ?? $it['text'] ?? $v);
                $items[] = ['value' => $v, 'label' => $l];
            } else {
                $items[] = ['value' => (string) $it, 'label' => (string) $it];
            }
        }
    }
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('forms', 'ds-proxy', 0, '表单数据源取数（url 兼容通道）' . $host . ' ⇒ 操作人 ' . (string) ($me['username'] ?? '?'), ['module' => 'forms', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    json_out(['ok' => true, 'items' => $items]);
}

/* ---------------- 📥 F 线 2026-10-09 · 带参取数回填（老路拍板：表单设计能力·自由配参数取数回填表单） ----------------
 * POST /api/forms/fetch   body: { ds:"api:<cid>.<epi>@<engine>", params:{<契约声明的参数名>:值} }
 * 闸门与甲线 ds 同源五层（引擎白名单→契约 confirmed→GET→路径形态→EngineAuth 签名），另加：
 *   ⑥ 参数白名单：只接受契约 endpoints[epi].params 声明过的键（表单不能拼任意 query）
 *   ⑦ 参数值净化：值仅字符串，长度 ≤200，禁 \r\n（防 header/query 注入）
 * 返回原始 JSON（不裁 items）——回填映射由前端 field_map 配置决定；本端点不落任何业务库（取数=读）。
 */
if ($path === '/api/forms/fetch' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $ds = trim((string) ($d['ds'] ?? ''));
    if (!preg_match('/^api:(\d+)\.(\d+)@(\w+)$/', $ds, $m)) { json_out(['ok' => false, 'error' => 'ds 须为 api:<契约>.<端点>@<引擎> 契约引用（禁裸 URL）']); }
    $cid = (int) $m[1]; $epi = (int) $m[2]; $engine = (string) $m[3];
    /* ① 引擎白名单（同 ds 闸） */
    require_once __DIR__ . '/../core/SsoService.php';
    $engines = SsoService::engines();
    if (!isset($engines[$engine]) || !empty($engines[$engine]['reserved'])) { json_out(['ok' => false, 'error' => 'SSRF 防护：引擎 ' . $engine . ' 不在注册表白名单']); }
    $base = rtrim((string) $engines[$engine]['base_url'], '/');
    /* ② 契约闸 */
    $st = db()->prepare('SELECT source_name, status, contract FROM integration_contracts WHERE id = ?');
    $st->execute([$cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在']); }
    if (($row['status'] ?? '') !== 'confirmed') { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 未确认，禁止取数']); }
    $j = json_decode((string) $row['contract'], true);
    $ep = is_array($j) ? ($j['endpoints'][$epi] ?? null) : null;
    if (!is_array($ep)) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在接口 #' . $epi]); }
    $epPath = (string) ($ep['path'] ?? '');
    if (strtoupper((string) ($ep['method'] ?? 'GET')) !== 'GET') { json_out(['ok' => false, 'error' => '仅支持 GET 取数接口']); }
    /* ③ 路径形态守卫 */
    if (!preg_match('#^/api/v1/[A-Za-z0-9_\-/\.\{\}]+$#', $epPath)) { json_out(['ok' => false, 'error' => '接口路径不在允许形态']); }
    /* ⑥ 参数白名单：契约 params 声明的键（如 {"domain":"域标识"} ⇒ 只放行 domain） */
    $declared = [];
    foreach ((array) ($ep['params'] ?? []) as $pk => $pv) {
        $declared[(string) $pk] = true;
    }
    $reqParams = (array) ($d['params'] ?? []);
    $clean = [];
    foreach ($reqParams as $pk => $pv) {
        if (!isset($declared[(string) $pk])) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 未在契约端点声明，禁止传递']); }
        $sv = (string) $pv;
        if (mb_strlen($sv) > 200) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 超长（>200）']); }
        if (preg_match('/[\r\n]/', $sv)) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 含非法换行']); }
        $clean[(string) $pk] = $sv;
    }
    /* ⑦ 路径模板参数：契约 path 支持 {param} 占位（如 /api/v1/purchase-orders/{po_no}）——同样只认声明键 */
    $finalPath = $epPath;
    if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $epPath, $pm)) {
        foreach ($pm[1] as $phKey) {
            if (!isset($clean[$phKey])) { json_out(['ok' => false, 'error' => '路径参数 ' . $phKey . ' 缺值（契约 path 占位须由表单参数提供）']); }
            $finalPath = str_replace('{' . $phKey . '}', rawurlencode($clean[$phKey]), $finalPath);
        }
    }
    /* ④ 服务端执行（EngineAuth 签名·query 带白名单参数）+ 留痕 */
    require_once __DIR__ . '/../core/EngineAuth.php';
    $url = $base . $finalPath . (strpos($finalPath, '?') === false ? '?' : '&') . http_build_query($clean);
    $sigPath = parse_url($url, PHP_URL_PATH) ?: $finalPath;
    $t0 = microtime(true);
    $ch = curl_init($url);
    $sigLines = [];
    foreach (EngineAuth::signHeaders('GET', $sigPath, '') as $hk => $hv) { $sigLines[] = $hk . ': ' . $hv; }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $sigLines),
        CURLOPT_TIMEOUT        => 8, CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $body = curl_exec($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = $body === false ? (string) curl_error($ch) : '';
    curl_close($ch);
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('forms', 'fetch-fill', $cid,
            '表单带参取数 ' . $ds . ' ' . $finalPath . ' params=' . implode(',', array_keys($clean)) . ' ⇒ HTTP ' . $code . ' ' . $ms . 'ms（操作人 ' . (string) ($me['username'] ?? '?') . '）',
            ['module' => 'forms', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    if ($body === false || $code < 200 || $code >= 400) {
        json_out(['ok' => false, 'error' => '取数失败（HTTP ' . $code . ($cerr !== '' ? '·' . $cerr : '') . '）']);
    }
    $jj = json_decode($body, true);
    if (!is_array($jj)) { json_out(['ok' => false, 'error' => '返回不是 JSON']); }
    /* 对端业务失败透传（对端 ok=false ⇒ 本端 ok=false·错误可见 #1276 禁静默） */
    if (($jj['ok'] ?? true) === false) {
        $peerErr = $jj['error'] ?? '对端拒绝';
        json_out(['ok' => false, 'error' => '对端拒绝：' . (is_array($peerErr) ? ((string) ($peerErr['message'] ?? json_encode($peerErr, JSON_UNESCAPED_UNICODE))) : (string) $peerErr)]);
    }
    /* 返回原 JSON（回填映射由前端 field_map 配置决定·本端点不落库） */
    json_out(['ok' => true, 'data' => $jj, 'source' => ['ds' => $ds, 'path' => $finalPath, 'fetched_at' => date('c')]]);
}
if ($path === '/api/forms/dict' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $key = trim((string) ($_GET['key'] ?? ''));
    if ($key === '') { json_out(['ok' => false, 'error' => '缺少字典键']); }
    $dl = db()->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY weight DESC,sort');
    $dl->execute([$key]);
    $items = [];
    foreach ($dl->fetchAll(PDO::FETCH_ASSOC) as $r) { $items[] = ['value' => (string) $r['code'], 'label' => (string) $r['label']]; }
    json_out(['ok' => true, 'items' => $items]);
}


/* ---------------- 📥 F 线 2026-10-09 · 带参取数回填（老路拍板：表单设计能力·自由配参数取数回填表单） ----------------
 * POST /api/forms/fetch   body: { ds:"api:<cid>.<epi>@<engine>", params:{<契约声明的参数名>:值} }
 * 闸门与甲线 ds 同源五层（引擎白名单→契约 confirmed→GET→路径形态→EngineAuth 签名），另加：
 *   ⑥ 参数白名单：只接受契约 endpoints[epi].params 声明过的键（表单不能拼任意 query）
 *   ⑦ 参数值净化：值仅字符串，长度 ≤200，禁 \r\n（防 header/query 注入）
 * 返回原始 JSON（不裁 items）——回填映射由前端 field_map 配置决定；本端点不落任何业务库（取数=读）。
 */
if ($path === '/api/forms/fetch' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $ds = trim((string) ($d['ds'] ?? ''));
    if (!preg_match('/^api:(\d+)\.(\d+)@(\w+)$/', $ds, $m)) { json_out(['ok' => false, 'error' => 'ds 须为 api:<契约>.<端点>@<引擎> 契约引用（禁裸 URL）']); }
    $cid = (int) $m[1]; $epi = (int) $m[2]; $engine = (string) $m[3];
    /* ① 引擎白名单（同 ds 闸） */
    require_once __DIR__ . '/../core/SsoService.php';
    $engines = SsoService::engines();
    if (!isset($engines[$engine]) || !empty($engines[$engine]['reserved'])) { json_out(['ok' => false, 'error' => 'SSRF 防护：引擎 ' . $engine . ' 不在注册表白名单']); }
    $base = rtrim((string) $engines[$engine]['base_url'], '/');
    /* ② 契约闸 */
    $st = db()->prepare('SELECT source_name, status, contract FROM integration_contracts WHERE id = ?');
    $st->execute([$cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在']); }
    if (($row['status'] ?? '') !== 'confirmed') { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 未确认，禁止取数']); }
    $j = json_decode((string) $row['contract'], true);
    $ep = is_array($j) ? ($j['endpoints'][$epi] ?? null) : null;
    if (!is_array($ep)) { json_out(['ok' => false, 'error' => '契约 #' . $cid . ' 不存在接口 #' . $epi]); }
    $epPath = (string) ($ep['path'] ?? '');
    if (strtoupper((string) ($ep['method'] ?? 'GET')) !== 'GET') { json_out(['ok' => false, 'error' => '仅支持 GET 取数接口']); }
    /* ③ 路径形态守卫 */
    if (!preg_match('#^/api/v1/[A-Za-z0-9_\-/\.\{\}]+$#', $epPath)) { json_out(['ok' => false, 'error' => '接口路径不在允许形态']); }
    /* ⑥ 参数白名单：契约 params 声明的键（如 {"domain":"域标识"} ⇒ 只放行 domain） */
    $declared = [];
    foreach ((array) ($ep['params'] ?? []) as $pk => $pv) {
        $declared[(string) $pk] = true;
    }
    $reqParams = (array) ($d['params'] ?? []);
    $clean = [];
    foreach ($reqParams as $pk => $pv) {
        if (!isset($declared[(string) $pk])) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 未在契约端点声明，禁止传递']); }
        $sv = (string) $pv;
        if (mb_strlen($sv) > 200) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 超长（>200）']); }
        if (preg_match('/[\r\n]/', $sv)) { json_out(['ok' => false, 'error' => '参数 ' . $pk . ' 含非法换行']); }
        $clean[(string) $pk] = $sv;
    }
    /* ⑦ 路径模板参数：契约 path 支持 {param} 占位（如 /api/v1/purchase-orders/{po_no}）——同样只认声明键 */
    $finalPath = $epPath;
    if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $epPath, $pm)) {
        foreach ($pm[1] as $phKey) {
            if (!isset($clean[$phKey])) { json_out(['ok' => false, 'error' => '路径参数 ' . $phKey . ' 缺值（契约 path 占位须由表单参数提供）']); }
            $finalPath = str_replace('{' . $phKey . '}', rawurlencode($clean[$phKey]), $finalPath);
        }
    }
    /* ④ 服务端执行（EngineAuth 签名·query 带白名单参数）+ 留痕 */
    require_once __DIR__ . '/../core/EngineAuth.php';
    $url = $base . $finalPath . (strpos($finalPath, '?') === false ? '?' : '&') . http_build_query($clean);
    $sigPath = parse_url($url, PHP_URL_PATH) ?: $finalPath;
    $t0 = microtime(true);
    $ch = curl_init($url);
    $sigLines = [];
    foreach (EngineAuth::signHeaders('GET', $sigPath, '') as $hk => $hv) { $sigLines[] = $hk . ': ' . $hv; }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $sigLines),
        CURLOPT_TIMEOUT        => 8, CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $body = curl_exec($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = $body === false ? (string) curl_error($ch) : '';
    curl_close($ch);
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('forms', 'fetch-fill', $cid,
            '表单带参取数 ' . $ds . ' ' . $finalPath . ' params=' . implode(',', array_keys($clean)) . ' ⇒ HTTP ' . $code . ' ' . $ms . 'ms（操作人 ' . (string) ($me['username'] ?? '?') . '）',
            ['module' => 'forms', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    if ($body === false || $code < 200 || $code >= 400) {
        json_out(['ok' => false, 'error' => '取数失败（HTTP ' . $code . ($cerr !== '' ? '·' . $cerr : '') . '）']);
    }
    $jj = json_decode($body, true);
    if (!is_array($jj)) { json_out(['ok' => false, 'error' => '返回不是 JSON']); }
    /* 对端业务失败透传（对端 ok=false ⇒ 本端 ok=false·错误可见 #1276 禁静默） */
    if (($jj['ok'] ?? true) === false) {
        $peerErr = $jj['error'] ?? '对端拒绝';
        json_out(['ok' => false, 'error' => '对端拒绝：' . (is_array($peerErr) ? ((string) ($peerErr['message'] ?? json_encode($peerErr, JSON_UNESCAPED_UNICODE))) : (string) $peerErr)]);
    }
    /* 返回原 JSON（回填映射由前端 field_map 配置决定·本端点不落库） */
    json_out(['ok' => true, 'data' => $jj, 'source' => ['ds' => $ds, 'path' => $finalPath, 'fetched_at' => date('c')]]);
}
/* ---------------- 🤖 表单 AI 辅助录入 API（拍照/语音/文本/AI填充 → 提取到字段） ---------------- */
if ($path === '/api/forms/ai-extract' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $formCode = trim((string) ($d['form'] ?? ''));
    $mode = (string) ($d['mode'] ?? 'text'); // image | text | voice | assist
    if ($formCode === '') { json_out(['ok' => false, 'error' => '缺少表单代号']); }
    $pdo = Database::pdo();
    $formSt = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $formSt->execute([$formCode]);
    $form = $formSt->fetch(PDO::FETCH_ASSOC);
    if (!$form) { json_out(['ok' => false, 'error' => '表单不存在或未启用']); }
    $entity = (string) $form['entity'];
    $subDefs = json_decode((string) ($form['sub_tables'] ?? '[]'), true) ?: [];
    /* 字段/子表结构清单 */
    $fd = $pdo->prepare('SELECT field,label,ftype FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort'); $fd->execute([$entity]);
    $fields = $fd->fetchAll(PDO::FETCH_ASSOC);
    if (!$fields) { json_out(['ok' => false, 'error' => '该实体无字段定义，请先到字段中心配置']); }
    $fldLines = [];
    foreach ($fields as $f) { $fldLines[] = "{$f['label']}(键:{$f['field']}, 类型:{$f['ftype']})"; }
    $subLines = [];
    foreach ($subDefs as $sd) {
        $colLines = [];
        foreach ((array) ($sd['cols'] ?? []) as $c) { $colLines[] = "{$c['label']}(键:{$c['field']})"; }
        $subLines[] = "{$sd['name']}(键:{$sd['key']}): " . implode(', ', $colLines);
    }
    $schema = "主表字段：\n" . implode("\n", $fldLines) . ($subLines ? "\n子表明细：\n" . implode("\n", $subLines) : '');
    $extractPrompt = "你是企业业务表单的智能录入助手。根据表单结构从素材提取信息，严格只输出 JSON（不要 markdown 包裹、不要任何其他文字）：\n"
        . "{\"fields\":{\"字段键\":\"值\"},\"sub\":{\"子表键\":[{\"列键\":\"值\"}]}}\n"
        . "规则：1)键必须来自下方结构；2)素材没有的信息填空字符串，绝不编造；3)日期必须提取为 YYYY-MM-DD 填到 date 字段、数字纯数字；4)多条明细填 sub 数组、单条主信息填 fields；5)素材是纯文本说明时，说明类字段放 fields。\n"
        . "表单结构：\n{$schema}\n素材：\n";
    /* 素材采集 */
    $material = '';
    if ($mode === 'image') {
        $img = (string) ($d['image'] ?? '');
        if ($img === '') { json_out(['ok' => false, 'error' => '未收到图片']); }
        if (strlen($img) > 8 && stripos($img, 'data:') !== 0) { $img = 'data:image/jpeg;base64,' . $img; }
        $vision = ModelRouter::route('vision', '识别图片内容并提取文字', 100);
        if (!$vision) { json_out(['ok' => false, 'error' => '视觉识别暂不可用：模型池无可用视觉模型（可先用「📋 文本导入」录入）']); }
        $vR = ModelRouter::ask($vision, [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => '识别这张图片：1)若是二维码/条形码，输出其内容；2)若是单据/标签/实物，提取上面所有文字。输出：二维码内容（如有）+文字内容。'],
                ['type' => 'image_url', 'image_url' => ['url' => $img]],
            ],
        ]], ['temperature' => 0.1, 'max_tokens' => 1500]);
        if ($vR === null || trim($vR) === '') { json_out(['ok' => false, 'error' => '视觉识别暂不可用（模型无返回，可能是账户余额不足）——可先用「📋 文本导入」录入']); }
        $raw = (string) $vR;
        $material = $raw;
    } elseif ($mode === 'assist') {
        $ask = trim((string) ($d['prompt'] ?? ''));
        if ($ask === '') { json_out(['ok' => false, 'error' => '请描述要填充的内容']); }
        $rag = '';
        try {
            $exps = $pdo->prepare('SELECT output FROM agent_experiences WHERE feedback != "rejected" ORDER BY weight DESC, id DESC LIMIT 6');
            $exps->execute();
            $rows = $exps->fetchAll(PDO::FETCH_COLUMN);
            if ($rows) { $rag = "\n\n参考历史经验（可能相关）：\n" . implode("\n---\n", array_slice($rows, 0, 3)); }
        } catch (Throwable $e) { /* 经验库不存在则忽略 */ }
        /* F10 知识库 RAG：全库检索相关语料（审批批复/表单记录/文档）注入 */
        try {
            require_once __DIR__ . '/../core/KbService.php';
            $kbDocs = KbService::search($ask, 3);
            if ($kbDocs) {
                $kbLines = [];
                foreach ($kbDocs as $kd) {
                    $kbLines[] = '[' . $kd['dtype'] . '] ' . $kd['title'] . "\n" . mb_substr((string) $kd['content'], 0, 300);
                }
                $rag .= "\n\n知识库相关参考：\n" . implode("\n---\n", $kbLines);
            }
        } catch (Throwable $e) { /* 知识库不存在则忽略 */ }
        /* 引用链注入：当前编辑记录的引用数据（AI 助手获取引用的上下文） */
        try {
            require_once __DIR__ . '/../core/KbService.php';
            $editId2 = (int) ($_POST['edit_id'] ?? 0);
            if ($editId2 > 0) {
                $rc = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?');
                $rc->execute([$editId2, $entity]);
                $rcRow = $rc->fetch(PDO::FETCH_ASSOC);
                if ($rcRow) {
                    $refTxt = KbService::refsText(json_decode((string) $rcRow['data_json'], true) ?: []);
                    if ($refTxt !== '') { $rag .= "\n\n当前单据引用上下文：" . $refTxt; }
                }
            }
        } catch (Throwable $e) { /* 忽略 */ }
        $material = $ask . $rag;
    } else {
        $material = trim((string) ($d['text'] ?? ''));
        if ($material === '') { json_out(['ok' => false, 'error' => '未收到文字内容']); }
    }
    /* LLM 提取 JSON（候选重试：last_ok 优先，坏模型自动跳过） */
    $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $extractPrompt . $material]], ['temperature' => 0.1, 'max_tokens' => 2000], 'pro');
    if (!$llmR) { json_out(['ok' => false, 'error' => 'AI 提取失败（无可用 LLM 模型，请检查模型池）']); }
    $resp = (string) $llmR['content'];
    $json = trim($resp);
    if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $json, $m)) { $json = trim($m[1]); }
    $pos = strpos($json, '{');
    if ($pos > 0) { $json = substr($json, $pos); }
    $arr = json_decode($json, true);
    if (!is_array($arr)) { json_out(['ok' => false, 'error' => 'AI 返回无法解析：' . mb_substr($resp, 0, 160)]); }
    /* 白名单过滤：只收定义内字段/列 */
    $fieldKeys = array_flip(array_column($fields, 'field'));
    $outFields = [];
    foreach ((array) ($arr['fields'] ?? []) as $k => $v) {
        $k = (string) $k;
        if (!isset($fieldKeys[$k])) { continue; }
        $outFields[$k] = is_scalar($v) ? (string) $v : '';
    }
    $outSub = [];
    foreach ((array) ($arr['sub'] ?? []) as $sk => $rows) {
        $sd = null;
        foreach ($subDefs as $s) { if ((string) ($s['key'] ?? '') === (string) $sk) { $sd = $s; break; } }
        if (!$sd || !is_array($rows)) { continue; }
        $colKeys = array_flip(array_column((array) ($sd['cols'] ?? []), 'field'));
        $cleanRows = [];
        foreach ($rows as $r) {
            if (!is_array($r)) { continue; }
            $clean = [];
            foreach ($r as $k => $v) {
                if (isset($colKeys[(string) $k])) { $clean[(string) $k] = is_scalar($v) ? (string) $v : ''; }
            }
            $nonEmpty = false;
            foreach ($clean as $v) { if ($v !== '') { $nonEmpty = true; break; } }
            if ($nonEmpty) { $cleanRows[] = $clean; }
        }
        if ($cleanRows) { $outSub[$sk] = $cleanRows; }
    }
    /* 日期兜底：LLM 未提取日期且素材含日期 → 正则提取 */
    if (isset($fieldKeys['date']) && ($outFields['date'] ?? '') === '' && $material !== '') {
        $dm = null;
        if (preg_match('/(\d{4})[年\/.\-](\d{1,2})[月\/.\-](\d{1,2})/', $material, $dm)) {
            $outFields['date'] = sprintf('%04d-%02d-%02d', (int) $dm[1], (int) $dm[2], (int) $dm[3]);
        } elseif (preg_match('/(?:日期|时间|date)[:：]?\s*(\d{1,2})[月\/.](\d{1,2})/', $material, $dm)) {
            $outFields['date'] = date('Y') . sprintf('-%02d-%02d', (int) $dm[1], (int) $dm[2]);
        } elseif (preg_match('/(\d{1,2})[月\/.](\d{1,2})/', $material, $dm)) {
            $outFields['date'] = date('Y') . sprintf('-%02d-%02d', (int) $dm[1], (int) $dm[2]);
        }
    }
    json_out(['ok' => true, 'fields' => $outFields, 'sub' => $outSub, 'raw' => mb_substr($material, 0, 200)]);
}

/* ---------------- ✨ 富文本 AI 润色 API（段落级保结构） ---------------- */
if ($path === '/api/forms/ai-polish' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $text = trim((string) ($d['text'] ?? ''));
    $tone = trim((string) ($d['tone'] ?? '正式'));
    if ($text === '') { json_out(['ok' => false, 'error' => '内容为空']); }
    /* 段落级润色：按空行分段，逐段提交（段落 ≤30 段，超长截断） */
    $paras = preg_split('/\n{2,}/', $text);
    $paras = array_map('trim', $paras);
    $paras = array_values(array_filter($paras, fn ($p) => $p !== ''));
    $paras = array_slice($paras, 0, 30);
    if (!$paras) { json_out(['ok' => false, 'error' => '无可润色内容']); }
    $prompt = "你是企业文档润色助手。对下面的文档段落逐段润色：优化措辞、修正语病、统一风格（{$tone}），不改变原意与信息、不增删事实。严格按段落顺序输出润色后的文本，段与段之间用两个换行分隔，不要任何解释文字。\n\n原文：\n" . implode("\n\n", $paras);
    $r = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.3, 'max_tokens' => 3000], 'pro');
    if (!$r) { json_out(['ok' => false, 'error' => 'AI 润色失败（无可用 LLM 模型）']); }
    json_out(['ok' => true, 'text' => (string) $r['content']]);
}

/* ---------------- 💬 表单记录评论区（小星星评价） ---------------- */
if ($path === '/api/forms/comments' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $formCode = (string) ($_GET['form'] ?? '');
    $recordId = (int) ($_GET['record_id'] ?? 0);
    if ($formCode === '' || $recordId <= 0) { json_out(['ok' => false, 'error' => '缺少参数']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT id,rating,content,created_by,created_at FROM form_comments WHERE form_code=? AND record_id=? AND parent_id=0 ORDER BY id ASC');
    $st->execute([$formCode, $recordId]);
    $comments = $st->fetchAll(PDO::FETCH_ASSOC);
    $sum = 0; $cnt = count($comments);
    foreach ($comments as $c) { $sum += (int) $c['rating']; }
    json_out(['ok' => true, 'comments' => $comments, 'avg' => $cnt ? round($sum / $cnt, 1) : 0, 'count' => $cnt]);
}
if ($path === '/api/forms/comments' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $formCode = trim((string) ($d['form'] ?? ''));
    $recordId = (int) ($d['record_id'] ?? 0);
    $rating = max(0, min(5, (int) ($d['rating'] ?? 0)));
    $content = trim((string) ($d['content'] ?? ''));
    $parentId = (int) ($d['parent_id'] ?? 0);
    if ($formCode === '' || $recordId <= 0) { json_out(['ok' => false, 'error' => '缺少参数']); }
    if ($content === '' && $rating <= 0) { json_out(['ok' => false, 'error' => '评论内容或星级至少填一项']); }
    if (mb_strlen($content) > 2000) { json_out(['ok' => false, 'error' => '评论过长（≤2000字）']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO form_comments (form_code,record_id,parent_id,rating,content,created_by,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$formCode, $recordId, $parentId, $rating, $content, (string) ($me['username'] ?? ''), $now]);
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
}
if ($path === '/api/forms/comments' && $method === 'DELETE') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($d['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => '缺少评论 ID']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT created_by FROM form_comments WHERE id=?'); $st->execute([$id]);
    $owner = $st->fetchColumn();
    if ($owner === false) { json_out(['ok' => false, 'error' => '评论不存在']); }
    if ((string) $owner !== (string) ($me['username'] ?? '') && ($me['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('表单评论删除', '删除他人评论（owner 不符）'); }
    if ((string) $owner !== (string) ($me['username'] ?? '') && ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => '只能删除自己的评论']); }
    $pdo->prepare('DELETE FROM form_comments WHERE id=?')->execute([$id]);
    json_out(['ok' => true]);
}
