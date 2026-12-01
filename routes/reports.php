<?php
/* ---------------- 📊 报表中心 API（展现层可配置：通用报表引擎） ---------------- */
if ($path === '/api/reports' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $reps = [];
    foreach ($pdo->query('SELECT * FROM report_meta ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['cols'] = json_decode((string) $r['cols'], true) ?: [];
        $r['params'] = json_decode((string) ($r['params'] ?? '[]'), true) ?: [];
        $reps[] = $r;
    }
    $entities = [];
    foreach ($pdo->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $entities[] = ['entity' => $e['entity'], 'fields' => (int) $e['c']];
    }
    json_out(['ok' => true, 'reports' => $reps, 'entities' => $entities]);
}
if ($path === '/api/reports' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        $sourceType = (string) ($d['source_type'] ?? 'entity');
        if ($name === '') { json_out(['ok' => false, 'error' => '报表名称必填']); }
        if ($sourceType === 'entity' && trim((string) ($d['entity'] ?? '')) === '') { json_out(['ok' => false, 'error' => '实体数据源需选择实体']); }
        $entity = trim((string) ($d['entity'] ?? ''));
        $cols = json_encode((array) ($d['cols'] ?? []), JSON_UNESCAPED_UNICODE);
        $filters = json_encode((array) ($d['filters'] ?? []), JSON_UNESCAPED_UNICODE);
        $params = json_encode((array) ($d['params'] ?? []), JSON_UNESCAPED_UNICODE);
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO report_meta (name,entity,cols,group_by,agg,agg_field,chart,filters,source_type,view_name,sql_text,params,engine,ag_opts,domain,data_perm,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
                ->execute([$name, $entity, $cols, (string) ($d['group_by'] ?? ''), (string) ($d['agg'] ?? 'count'), (string) ($d['agg_field'] ?? ''), (string) ($d['chart'] ?? 'table'), $filters, $sourceType, (string) ($d['view_name'] ?? ''), (string) ($d['sql_text'] ?? ''), $params, (string) ($d['engine'] ?? 'zhiwei'), json_encode((array) ($d['ag_opts'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($d['domain'] ?? ''), json_encode((array) ($d['data_perm'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? ''), $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE report_meta SET name=?,entity=?,cols=?,group_by=?,agg=?,agg_field=?,chart=?,filters=?,source_type=?,view_name=?,sql_text=?,params=?,engine=?,ag_opts=?,domain=?,data_perm=?,updated_at=? WHERE id=?')
                ->execute([$name, $entity, $cols, (string) ($d['group_by'] ?? ''), (string) ($d['agg'] ?? 'count'), (string) ($d['agg_field'] ?? ''), (string) ($d['chart'] ?? 'table'), $filters, $sourceType, (string) ($d['view_name'] ?? ''), (string) ($d['sql_text'] ?? ''), $params, (string) ($d['engine'] ?? 'zhiwei'), json_encode((array) ($d['ag_opts'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($d['domain'] ?? ''), json_encode((array) ($d['data_perm'] ?? []), JSON_UNESCAPED_UNICODE), $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE report_meta SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM report_meta WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 运行报表：按定义查询 generic_records（JSON 字段 + 分组统计） */
/* 🔒 报表数据权限过滤（强制注入 · admin 豁免 · 不可绕过）
   data_perm: { enabled, mode: owner|org|domain|role, field: 归属字段 }
   返回 ['expr' => '列/表达式 = ?', 'params' => [..]] 或 null（不过滤） */
function reportPermClause($pdo, array $r, array $me): ?array {
    $dp = json_decode((string) ($r['data_perm'] ?? '{}'), true) ?: [];
    if (empty($dp['enabled'])) return null;
    if (($me['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('报表数据范围', 'admin 不限范围（scope=null）'); return null; }
    $mode = (string) ($dp['mode'] ?? 'owner');
    $field = trim((string) ($dp['field'] ?? 'created_by'));
    if ($field === '') return null;
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $field)) return null;
    $uname = (string) ($me['username'] ?? '');
    if ($mode === 'owner') { return ['expr' => ' = ?', 'params' => [$uname], 'field' => $field]; }
    if ($mode === 'role') { return ['expr' => ' = ?', 'params' => [(string) ($me['role'] ?? '')], 'field' => $field]; }
    if ($mode === 'org') {
        $st = $pdo->prepare("SELECT org_id FROM user_orgs WHERE user_id=? AND status='active'" );
        $st->execute([(int) ($me['id'] ?? 0)]);
        $oids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$oids) return null;
        return ['expr' => ' IN (' . implode(',', $oids) . ')', 'params' => [], 'field' => $field];
    }
    if ($mode === 'domain') {
        $st = $pdo->prepare("SELECT o.domains FROM user_orgs u JOIN orgs o ON o.id=u.org_id WHERE u.user_id=? AND u.status='active'" );
        $st->execute([(int) ($me['id'] ?? 0)]);
        $doms = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) { foreach (explode(',', (string) $d) as $x) { $x = trim($x); if ($x !== '') $doms[] = $x; } }
        $doms = array_values(array_unique($doms));
        if (!$doms) return null;
        $ph = implode(',', array_fill(0, count($doms), '?'));
        return ['expr' => ' IN (' . $ph . ')', 'params' => $doms, 'field' => $field];
    }
    return null;
}
/* 🔒 敏感字段授权等级：0 无 / 1 只读 / 2 敏感可见 / 3 可写（write>sec>read 阶梯） */
function reportSecLevel($pdo, array $me, string $appCode = ''): int {
    if (($me['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('报表密级', 'admin 密级=3（最高）'); return 3; }
    if ($appCode === '') return 1; /* 未发布报表：非 admin 默认只读（看不到敏感） */
    $roles = (array) ($me['roles'] ?? []);
    $uname = (string) ($me['username'] ?? '');
    $ph = implode("','", array_map(fn($x) => (string) $x, $roles));
    $st = $pdo->prepare("SELECT MAX(CASE mode WHEN 'write' THEN 3 WHEN 'sec' THEN 2 ELSE 1 END) FROM app_grants WHERE enabled=1 AND app_code=? AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . $ph . "')))");
    $st->execute([$appCode, $uname]);
    return (int) $st->fetchColumn();
}
/* 🔒 敏感字段掩码：fieldCfg.sec=1 的列，用户无 sec 授权 → 值替换 ***（后端强制，前端不可绕过） */
function reportMaskRows(array $r, array $rows, array $me): array {
    $ag = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
    $fc = $ag['fieldCfg'] ?? [];
    $secCols = [];
    foreach ($fc as $f => $c) { if (!empty($c['sec'])) { $secCols[] = (string) $f; } }
    if (!$secCols) return $rows;
    $lvl = reportSecLevel(Database::pdo(), $me, (string) ($r['app_code'] ?? ''));
    if ($lvl >= 2) return $rows;
    foreach ($rows as &$row) { foreach ($secCols as $f) { if (array_key_exists($f, $row)) { $row[$f] = '***'; } } }
    unset($row);
    return $rows;
}

/* 按数据源构建权限字段表达式（entity: json_extract / view+sql: 列名） */
function permFieldExpr(string $field, string $sourceType): string {
    if ($sourceType === 'entity') {
        if ($field === 'created_by') return 'gr.created_by';
        return "json_extract(gr.data_json, '$." . $field . "')";
    }
    return '"' . str_replace('"', '""', $field) . '"';
}

if ($path === '/api/reports/run' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { json_out(['ok' => false, 'error' => '报表不存在']); }
    $entity = (string) $r['entity'];
    $sourceType = (string) ($r['source_type'] ?? 'entity');
    $cols = json_decode((string) $r['cols'], true) ?: [];
    $groupBy = (string) $r['group_by'];
    $agg = (string) $r['agg'];
    $aggField = (string) $r['agg_field'];
    $filters = json_decode((string) $r['filters'], true) ?: [];
    /* 运行参数（GET p_ 前缀） */
    $params = [];
    foreach ($_GET as $k => $v) { if (strpos($k, 'p_') === 0) { $params[substr($k, 2)] = (string) $v; } }
    /* 数据采集：entity（generic_records）/ view（SQL 视图）/ sql（参数化 SQL） */
    $records = []; $fmap = [];
    if ($sourceType === 'view' || $sourceType === 'sql') {
        $engine = (string) ($r['engine'] ?? 'zhiwei');
        $db = QueryStudioService::engineDb($engine);
        if (!is_file($db)) { json_out(['ok' => false, 'error' => '引擎库不存在：' . $db]); }
        $edb = new PDO('sqlite:' . $db);
        $edb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $edb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $edb->exec('PRAGMA busy_timeout = 10000');
        $pdefs = json_decode((string) $r['params'], true) ?: [];
        if ($sourceType === 'view') {
            $view = (string) $r['view_name'];
            if ($view === '') { json_out(['ok' => false, 'error' => '未指定视图']); }
            $sql = 'SELECT * FROM "' . str_replace('"', '""', $view) . '"';
            $wheres = [];
            foreach ($pdefs as $pd) {
                $k = (string) ($pd['key'] ?? '');
                if ($k === '' || !isset($params[$k]) || $params[$k] === '') { continue; }
                $pv = (string) $params[$k];
                if (($pd['type'] ?? 'text') === 'number') { $wheres[] = '"' . str_replace('"', '""', $k) . '"=' . (float) $pv; }
                else { $wheres[] = '"' . str_replace('"', '""', $k) . '"=\'' . str_replace("'", "''", $pv) . '\''; }
            }
            $perm = reportPermClause($pdo, $r, $me);
            if ($perm !== null) { $wheres[] = permFieldExpr($perm['field'], 'view') . $perm['expr']; }
            if ($wheres) { $sql .= ' WHERE ' . implode(' AND ', $wheres); }
            $sql .= ' LIMIT 500';
            try {
                $vs = $edb->prepare($sql);
                $wp = [];
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k === '' || !isset($params[$k]) || $params[$k] === '') { continue; }
                    $pv = (string) $params[$k];
                    if (($pd['type'] ?? 'text') === 'number') { $wp[] = (float) $pv; }
                    else { $wp[] = $pv; }
                }
                if ($perm !== null) { foreach ($perm['params'] as $pp) { $wp[] = $pp; } }
                $vs->execute($wp);
                $records = $vs->fetchAll();
            }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => '视图查询失败：' . $e->getMessage()]); }
        } else {
            $sqlText = (string) $r['sql_text'];
            if (trim($sqlText) === '') { json_out(['ok' => false, 'error' => '未填写参数化 SQL']); }
            try {
                $perm = reportPermClause($pdo, $r, $me);
                $runSql = $sqlText;
                $bindParams = [];
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k !== '' && isset($params[$k]) && $params[$k] !== '') { $bindParams[':' . $k] = $params[$k]; }
                }
                if ($perm !== null) {
                    /* 强制包子查询：SELECT * FROM (<原SQL>) _perm WHERE _perm."field" <expr> —— 参数化绑定不破坏 */
                    $runSql = 'SELECT * FROM (' . $sqlText . ') AS _perm WHERE ' . permFieldExpr($perm['field'], 'sql') . $perm['expr'];
                }
                $stmt = $edb->prepare($runSql);
                foreach ($bindParams as $k => $v) { $stmt->bindValue($k, $v); }
                if ($perm !== null) {
                    $pp = 1;
                    foreach ($perm['params'] as $pv) { $stmt->bindValue($pp++, $pv); }
                }
                $stmt->execute();
                $agO = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
                $records = array_slice($stmt->fetchAll(), 0, (int) ($agO['maxRows'] ?? 20) * 10000);
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '参数化查询失败：' . $e->getMessage()]); }
        }
        /* 列：报表 cols 为空则取视图输出全部列 */
        if (!$cols && $records) { $cols = array_keys($records[0]); }
        foreach ($cols as $cf) { $fmap[$cf] = ['field' => $cf, 'label' => $cf, 'ftype' => 'text', 'dict_key' => '']; }
    } else {
        $fd = $pdo->prepare('SELECT field,label,dict_key FROM field_meta WHERE entity=?'); $fd->execute([$entity]);
        foreach ($fd->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f; }
        $agO = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
        $lim = (int) ($agO['maxRows'] ?? 20) * 10000;
        $perm = reportPermClause($pdo, $r, $me);
        $where = ' WHERE gr.entity=?';
        $wp = [$entity];
        if ($perm !== null) {
            $where .= ' AND ' . permFieldExpr($perm['field'], 'entity') . $perm['expr'];
            foreach ($perm['params'] as $pp) { $wp[] = $pp; }
        }
        $rs = $pdo->prepare('SELECT gr.id, gr.data_json FROM generic_records gr' . $where . ' ORDER BY gr.id DESC LIMIT ' . $lim); $rs->execute($wp);
        $records = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data = json_decode((string) $row['data_json'], true) ?: [];
            $data['_id'] = (int) $row['id']; /* 行 id（编辑保存定位） */
            $ok = true;
            foreach ($filters as $flt) {
                $fv = (string) ($data[$flt['field'] ?? ''] ?? '');
                $op = $flt['op'] ?? '=';
                $vv = (string) ($flt['value'] ?? '');
                if ($op === '=' && $fv !== $vv) { $ok = false; }
                elseif ($op === '!=' && $fv === $vv) { $ok = false; }
            }
            if ($ok) { $records[] = $data; }
        }
    }
    $stats = [];
    if ($groupBy !== '') {
        // 分组字段的字典映射（code → label）
        $gdk = isset($fmap[$groupBy]['dict_key']) ? (string) $fmap[$groupBy]['dict_key'] : '';
        $glabels = [];
        if ($gdk !== '') {
            $gl = $pdo->prepare('SELECT code, label FROM dict_meta WHERE dict_key=?'); $gl->execute([$gdk]);
            foreach ($gl->fetchAll(PDO::FETCH_ASSOC) as $gg) { $glabels[$gg['code']] = $gg['label']; }
        }
        foreach ($records as $data) {
            $raw = (string) ($data[$groupBy] ?? '未分组');
            $k = isset($glabels[$raw]) ? $glabels[$raw] : $raw;
            if (!isset($stats[$k])) { $stats[$k] = ['label' => $k, 'count' => 0, 'sum' => 0.0, 'avg' => 0.0, 'n' => 0]; }
            $stats[$k]['count']++;
            $stats[$k]['n']++;
            if ($aggField !== '') { $stats[$k]['sum'] += (float) ($data[$aggField] ?? 0); }
        }
        foreach ($stats as &$s) { $s['avg'] = $s['n'] ? round($s['sum'] / $s['n'], 2) : 0; }
        unset($s);
        $stats = array_values($stats);
    }
    $rows = [];
    foreach ($records as $data) {
        $row = [];
        foreach ($cols as $cf) {
            $v = $data[$cf] ?? '';
            if ($v !== '' && isset($fmap[$cf]['dict_key']) && $fmap[$cf]['dict_key'] !== '') {
                $dk = $fmap[$cf]['dict_key'];
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$dk, $v]);
                $hit = $dl->fetch(PDO::FETCH_ASSOC);
                if ($hit) { $v = $hit['label']; }
            }
            $row[$cf] = $v; /* 对象键（AG Grid 直接绑定 field） */
        }
        /* 附全量字段（主从详情/自定义模板用 · AG Grid 不显示未配置列） */
        foreach ($data as $k => $v) { if (!array_key_exists($k, $row)) { $row[$k] = $v; } }
        if ($cols) { $rows[] = $row; }
    }
    $rows = reportMaskRows($r, $rows, $me);
    json_out(['ok' => true, 'report' => ['id' => (int) $r['id'], 'name' => $r['name'], 'entity' => $entity, 'chart' => $r['chart'], 'group_by' => $groupBy, 'agg' => $agg, 'agg_field' => $aggField, 'source_type' => $sourceType, 'view_name' => (string) ($r['view_name'] ?? ''), 'params' => json_decode((string) ($r['params'] ?? '[]'), true) ?: [], 'engine' => (string) ($r['engine'] ?? 'zhiwei'), 'ag_opts' => json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: []],
        'fields' => array_values($fmap), 'cols' => array_values($cols),
        'rows' => array_slice($rows, 0, (int) (json_decode((string) ($r['ag_opts'] ?? '{}'), true)['maxRows'] ?? 20) * 10000),
        'stats' => $stats]);
}
/* 📊 报表设计器实时预览（未保存配置直接看效果） */
if ($path === '/api/reports/preview' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $entity = trim((string) ($d['entity'] ?? ''));
    $sourceType = (string) ($d['source_type'] ?? 'entity');
    $cols = (array) ($d['cols'] ?? []);
    $pdo = Database::pdo();
    $rows = [];
    $fmap = [];
    /* 视图 / 参数化 SQL 数据源 */
    if ($sourceType === 'view' || $sourceType === 'sql') {
        $engine = (string) ($d['engine'] ?? 'zhiwei');
        $db = QueryStudioService::engineDb($engine);
        if (!is_file($db)) { json_out(['ok' => false, 'error' => '引擎库不存在']); }
        $edb = new PDO('sqlite:' . $db);
        $edb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $edb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $edb->exec('PRAGMA busy_timeout = 10000');
        $pdefs = (array) ($d['params'] ?? []);
        $pvals = (array) ($d['param_values'] ?? []);
        if ($sourceType === 'view') {
            $view = trim((string) ($d['view_name'] ?? ''));
            if ($view === '') { json_out(['ok' => false, 'error' => '未指定视图']); }
            $sql = 'SELECT * FROM "' . str_replace('"', '""', $view) . '"';
            $wheres = [];
            foreach ($pdefs as $pd) {
                $k = (string) ($pd['key'] ?? '');
                if ($k === '' || !isset($pvals[$k]) || $pvals[$k] === '') { continue; }
                $pv = (string) $pvals[$k];
                if (($pd['type'] ?? 'text') === 'number') { $wheres[] = '"' . str_replace('"', '""', $k) . '"=' . (float) $pv; }
                else { $wheres[] = '"' . str_replace('"', '""', $k) . '"=\'' . str_replace("'", "''", $pv) . '\''; }
            }
            if ($wheres) { $sql .= ' WHERE ' . implode(' AND ', $wheres); }
            $sql .= ' LIMIT 300';
            try { $rows = $edb->query($sql)->fetchAll(); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => '视图查询失败：' . $e->getMessage()]); }
        } else {
            $sqlText = trim((string) ($d['sql_text'] ?? ''));
            if ($sqlText === '') { json_out(['ok' => false, 'error' => '未填写 SQL']); }
            try {
                $stmt = $edb->prepare($sqlText);
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k !== '' && isset($pvals[$k]) && $pvals[$k] !== '') { $stmt->bindValue(':' . $k, $pvals[$k]); }
                }
                $stmt->execute();
                $rows = array_slice($stmt->fetchAll(), 0, 300);
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '参数化查询失败：' . $e->getMessage()]); }
        }
        if (!$cols && $rows) { $cols = array_keys($rows[0]); }
        foreach ($cols as $cf) { $fmap[$cf] = ['field' => $cf, 'label' => $cf, 'ftype' => 'text', 'dict_key' => '']; }
        $rows = reportMaskRows($r, $rows, $me);
        json_out(['ok' => true, 'fields' => array_values($fmap), 'cols' => array_values($cols), 'rows' => $rows]);
    }
    /* entity 数据源 */
    if ($entity === '' || !$cols) { json_out(['ok' => false, 'error' => '缺少实体或列']); }
    $fd = $pdo->prepare('SELECT field,label,ftype,dict_key FROM field_meta WHERE entity=?'); $fd->execute([$entity]);
    foreach ($fd->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f; }
    $rs = $pdo->prepare('SELECT data_json FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 300'); $rs->execute([$entity]);
    $rows = [];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string) $row['data_json'], true) ?: [];
        $out = [];
        foreach ($cols as $cf) {
            $v = (string) ($data[$cf] ?? '');
            if ($v !== '' && isset($fmap[$cf]['dict_key']) && $fmap[$cf]['dict_key'] !== '') {
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$fmap[$cf]['dict_key'], $v]);
                $hit = $dl->fetch(PDO::FETCH_ASSOC);
                if ($hit) { $v = $hit['label']; }
            }
            $out[$cf] = $v;
        }
        $rows[] = $out;
    }
    json_out(['ok' => true, 'fields' => array_values($fmap), 'cols' => array_values($cols), 'rows' => $rows]);
}

/* ✏️ 报表单元格编辑保存（实体数据源直写 generic_records） */
if ($path === '/api/reports/cell-save' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $rid = (int) ($d['report_id'] ?? 0); $entity = trim((string) ($d['entity'] ?? ''));
    $recId = (int) ($d['record_id'] ?? 0); $field = trim((string) ($d['field'] ?? '')); $value = $d['value'] ?? '';
    $writeBack = (int) ($d['writeBack'] ?? 0); $target = trim((string) ($d['writeTarget'] ?? '')); $keyCol = trim((string) ($d['writeKey'] ?? 'id')); $writeTo = trim((string) ($d['writeTo'] ?? '')); $writeWhere = trim((string) ($d['writeWhere'] ?? '')); $rowData = (array) ($d['row'] ?? []);
    $needRec = !($writeBack && $writeWhere !== ''); /* 条件反写无需 record_id */
    if (($needRec && !$recId) || !$field) { json_out(['ok' => false, 'error' => '参数不全']); }
    $pdo = Database::pdo();
    /* 实体数据源：写回 generic_records（字典 label→code 转换） */
    if ($entity !== '') {
        $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?'); $st->execute([$recId, $entity]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { json_out(['ok' => false, 'error' => '记录不存在']); }
        $data = json_decode((string) $row['data_json'], true) ?: [];
        /* 字典转换：编辑值若匹配某字典 label → 存 code */
        $fs = $pdo->prepare('SELECT dict_key FROM field_meta WHERE entity=? AND field=?'); $fs->execute([$entity, $field]);
        $dk = $fs->fetchColumn();
        if ($dk) {
            $dl = $pdo->prepare('SELECT code FROM dict_meta WHERE dict_key=? AND label=?'); $dl->execute([$dk, $value]);
            $codeHit = $dl->fetchColumn();
            if ($codeHit) { $value = $codeHit; }
        }
        $data[$field] = $value;
        $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $recId]);
    }
    /* 视图/SQL 数据源反写：目标表 UPDATE（writeTo 支持 json列.路径 点分 → JSON 内更新；writeWhere 按条件更新） */
    if ($writeBack && $target !== '') {
        $col = $writeTo !== '' ? $writeTo : $field;
        $keyCol = $keyCol !== '' ? $keyCol : 'id';
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $target) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $col) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $keyCol)) {
            json_out(['ok' => false, 'error' => '表名/列名非法']);
        }
        try {
            /* 条件反写：writeWhere 模板（{字段} 占位 → 参数化 WHERE），如 code={code} */
            if ($writeWhere !== '') {
                if (!preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $writeWhere, $m)) { json_out(['ok' => false, 'error' => '反写条件无 {字段} 占位']); }
                $whereSql = $writeWhere; $whereParams = [];
                foreach ($m[1] as $wf) {
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $wf)) { json_out(['ok' => false, 'error' => '条件字段非法']); }
                    $whereSql = str_replace('{' . $wf . '}', '?', $whereSql);
                    $whereParams[] = (string) ($rowData[$wf] ?? '');
                }
                /* SET 目标支持 JSON 点分（json_set 原子更新） */
                if (strpos($col, '.') !== false) {
                    list($jsonCol, $path) = explode('.', $col, 2);
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $jsonCol) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $path)) { json_out(['ok' => false, 'error' => 'JSON 列/路径非法']); }
                    $setSql = "{$jsonCol} = json_set({$jsonCol}, '$." . $path . "', ?)"; /* sqlite SET 必须 列=表达式 */
                } else {
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $col)) { json_out(['ok' => false, 'error' => '列名非法']); }
                    $setSql = "`{$col}` = ?";
                }
                $pdo->prepare("UPDATE `{$target}` SET {$setSql} WHERE {$whereSql}")->execute(array_merge([$value], $whereParams));
            } else if (strpos($col, '.') !== false) {
                /* JSON 点分路径：如 data_json.unit → 读 JSON 列 → 更新路径 → 写回 */
                list($jsonCol, $path) = explode('.', $col, 2);
                $st = $pdo->prepare("SELECT `{$jsonCol}` FROM `{$target}` WHERE `{$keyCol}`=?"); $st->execute([$recId]);
                $jrow = $st->fetch(PDO::FETCH_ASSOC);
                if (!$jrow) { json_out(['ok' => false, 'error' => '记录不存在']); }
                $jdata = json_decode((string) ($jrow[$jsonCol] ?? ''), true) ?: [];
                $jdata[$path] = $value;
                $pdo->prepare("UPDATE `{$target}` SET `{$jsonCol}`=? WHERE `{$keyCol}`=?")->execute([json_encode($jdata, JSON_UNESCAPED_UNICODE), $recId]);
            } else {
                $pdo->prepare("UPDATE `{$target}` SET `{$col}`=? WHERE `{$keyCol}`=?")->execute([$value, $recId]);
            }
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => '反写失败：' . $e->getMessage()]);
        }
    }
    json_out(['ok' => true]);
}

/* 🧭 APP 类型注册表（13 类 · 类型=框架识别维度：渲染模板/权限模型/入口） */
function appTypes(): array {
    return [
        'config'      => ['name' => '配置类',       'icon' => '⚙️', 'desc' => '系统配置中心（字典/字段/参数）', 'template' => 'config'],
        'dev'         => ['name' => '开发类',       'icon' => '🧰', 'desc' => '数据中心（字段/字典/查询分析）', 'template' => 'dev'],
        'report'      => ['name' => '报表类',       'icon' => '📊', 'desc' => '报表中心/查询分析', 'template' => 'report'],
        'ontology'    => ['name' => '分类本体类',   'icon' => '🧬', 'desc' => '分类本体建模（树+属性+AI）', 'template' => 'ontology'],
        'business'    => ['name' => '业务类',       'icon' => '📦', 'desc' => '业务单据/台账（数据型 APP）', 'template' => 'data'],
        'masterdata'  => ['name' => '主数据类',     'icon' => '📚', 'desc' => '企业主数据（物料/客户/供应商）', 'template' => 'data'],
        'integration' => ['name' => '数据集成类',   'icon' => '🔌', 'desc' => 'API 集成/ETL 数据管道', 'template' => 'integration'],
        'org'         => ['name' => '组织类',       'icon' => '🏛️', 'desc' => '组织架构/权限体系', 'template' => 'org'],
        'person'      => ['name' => '人员类',       'icon' => '👥', 'desc' => '员工/人员档案管理', 'template' => 'data'],
        'flow'        => ['name' => '流程类',       'icon' => '🔀', 'desc' => '流程定义/审批流引擎', 'template' => 'flow'],
        'query'       => ['name' => '查询分析类',   'icon' => '🔍', 'desc' => '查询/分析器', 'template' => 'report'],
        'task'        => ['name' => '后台任务类',   'icon' => '⏱️', 'desc' => '定时任务/批处理', 'template' => 'task'],
        'log'         => ['name' => '日志类',       'icon' => '📜', 'desc' => '消息/操作/行为日志', 'template' => 'log'],
    ];
}
/* 🧭 页签模板（按类型推荐） */
function appTabTemplates(string $type): array {
    $tpl = [
        'business' => [['name' => '详情', 'ftype' => 'form'], ['name' => '报表', 'ftype' => 'report'], ['name' => 'AI 推理', 'ftype' => 'func']],
        'masterdata' => [['name' => '主数据', 'ftype' => 'form'], ['name' => '报表', 'ftype' => 'report']],
        'person' => [['name' => '人员', 'ftype' => 'form'], ['name' => 'AI 推理', 'ftype' => 'func']],
        'report' => [['name' => '报表', 'ftype' => 'report']],
        'query' => [['name' => '查询', 'ftype' => 'report']],
        'org' => [['name' => '组织', 'ftype' => 'form']],
        'flow' => [['name' => '流程', 'ftype' => 'form']],
        'integration' => [['name' => '数据管道', 'ftype' => 'report']],
        'task' => [['name' => '任务', 'ftype' => 'form']],
        'log' => [['name' => '日志', 'ftype' => 'report']],
    ];
    return $tpl[$type] ?? [['name' => '详情', 'ftype' => 'form']];
}

/* 🧭 APP 发布向导：一键建 APP（类型+信息+页签+授权） */