<?php
require_once __DIR__ . '/../core/AppCode.php'; /* P2 编码校验（2026-08-18） */
if ($path === '/api/appframe/wizard' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    $type = (string) ($d['type'] ?? 'business');
    $types = appTypes();
    if (!isset($types[$type])) { json_out(['ok' => false, 'error' => '未知类型']); }
    $code = strtoupper(trim((string) ($d['code'] ?? '')));
    $shortcut = strtoupper(trim((string) ($d['shortcut'] ?? $d['code'] ?? '')));
    $name = trim((string) ($d['name'] ?? ''));
    if (!preg_match('/^[A-Z][A-Z0-9]{3}$/', $shortcut)) { json_out(['ok' => false, 'error' => '指令码需 4 位（域首字母+名称首字母+2 位序号，如 BS01）']); }
    if ($name === '') { json_out(['ok' => false, 'error' => '名称必填']); }
    // 指令码唯一性：APP 与页签共用命名空间（唯一索引兜底 + 友好提示）
    $scA = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE shortcut=?'); $scA->execute([$shortcut]);
    if ($scA->fetchColumn()) { json_out(['ok' => false, 'error' => '指令码已被占用：' . $shortcut]); }
    $scT = $pdo->prepare('SELECT COUNT(*) FROM app_tabs WHERE shortcut=?'); $scT->execute([$shortcut]);
    if ($scT->fetchColumn()) { json_out(['ok' => false, 'error' => '指令码已被页签占用：' . $shortcut]); }
    if (!appCodeValid($code)) { json_out(['ok' => false, 'error' => appCodeHint()]); } /* P2：新建 APP 编码必合规（2026-08-18） */
    $ex = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?'); $ex->execute([$code]);
    if ($ex->fetchColumn()) { json_out(['ok' => false, 'error' => '代号已存在：' . $code]); }
    $entity = trim((string) ($d['entity'] ?? ''));
    $url = trim((string) ($d['url'] ?? ''));
    $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,type,entity,engine,list_cols,status,shortcut,url,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1,?,?)')
        ->execute([$code, $name, (string) ($d['icon'] ?? $types[$type]['icon']), (string) ($d['intro'] ?? ''), (string) ($d['domain'] ?? ''), $type, $entity, (string) ($d['engine'] ?? ''), '[]', 'draft', $shortcut, $url, $now, $now]);
    $aid = (int) $pdo->lastInsertId();
    /* 页签 */
    $tabs = (array) ($d['tabs'] ?? []);
    if (!$tabs) { $tabs = appTabTemplates($type); }
    $sort = 0;
    foreach ($tabs as $i => $t) {
        $tno = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        $ftype = (string) ($t['ftype'] ?? 'form');
        $tname = trim((string) ($t['name'] ?? '页签' . $tno));
        $agent = trim((string) ($t['agent'] ?? ''));
        $rid = (int) ($t['report_id'] ?? 0);
        $tshortcut = strtoupper(trim((string) ($t['shortcut'] ?? '')));
        $turl = trim((string) ($t['url'] ?? ''));
        // 挂载解析：表单 code → entity；报表 code → report_id；外部链接 → url
        $mount = trim((string) ($t['mount'] ?? ''));
        $tEntity = (string) ($t['entity'] ?? $entity);
        if ($mount !== '') {
            if ($ftype === 'form') {
                $fst = $pdo->prepare('SELECT entity FROM form_defs WHERE code=?'); $fst->execute([$mount]);
                $me2 = $fst->fetchColumn();
                if ($me2 !== false) { $tEntity = (string) $me2; }
            } elseif ($ftype === 'report') {
                $rst = $pdo->prepare('SELECT id FROM report_meta WHERE code=?'); $rst->execute([$mount]);
                $ri2 = $rst->fetchColumn();
                if ($ri2 !== false) { $rid = (int) $ri2; }
            } elseif ($ftype === 'url') {
                $turl = $mount;
            }
        }
        if ($ftype === 'url' && $turl === '') { $turl = 'about:blank'; }
        // 页签指令码唯一性（APP/页签共用命名空间）：冲突自动顺延序号
        if ($tshortcut !== '' && preg_match('/^[A-Z][A-Z0-9]{3}$/', $tshortcut)) {
            $trySc = $tshortcut;
            for ($k = 0; $k < 50; $k++) {
                $scT2 = $pdo->prepare('SELECT COUNT(*) FROM app_tabs WHERE shortcut=?'); $scT2->execute([$trySc]);
                $scA2 = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE shortcut=?'); $scA2->execute([$trySc]);
                if (!$scT2->fetchColumn() && !$scA2->fetchColumn()) { break; }
                // 序号 +1 顺延（GP01 → GP02 → …）
                $trySc = substr($trySc, 0, 2) . str_pad((string) ((int) substr($trySc, 2) + 1), 2, '0', STR_PAD_LEFT);
            }
            $tshortcut = $trySc;
        }
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,agent_code,shortcut,url,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?,?)')
            ->execute([$aid, $tno, $tname, (string) ($t['icon'] ?? (($ftype === 'report') ? '📊' : (($ftype === 'func') ? '🤖' : '📝'))), $ftype, $tEntity, $rid, $agent, $tshortcut, $turl, $sort, $now, $now]);
        $sort++;
    }
    /* 授权：默认 admin 全权（admin 豁免）+ 可选 grants */
    foreach ((array) ($d['grants'] ?? []) as $g) {
        $pdo->prepare('INSERT INTO app_grants (app_code,scope,target_type,target,mode,tab_no,enabled,created_by,created_at) VALUES (?,?,?,?,?,?,1,?,?)')
            ->execute([$code, (string) ($g['scope'] ?? 'app'), (string) ($g['target_type'] ?? '*'), (string) ($g['target'] ?? ''), (string) ($g['mode'] ?? 'read'), (string) ($g['tab_no'] ?? ''), (string) ($me['username'] ?? ''), $now]);
    }
    /* 河流订阅：event_sub 注册（五步元开发法·步骤⑤） */
    foreach ((array) ($d['events'] ?? []) as $et) {
        $et = trim((string) $et);
        if ($et) {
            $pdo->prepare('INSERT OR IGNORE INTO event_sub (event_type, handler, config_json) VALUES (?,?,?)')
                ->execute([$et, 'MetaWeightHandler', json_encode(['app_code' => $code, 'entity' => $entity])]);
        }
    }
    /* 发布 APP 创建事件 */
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('app.create', $code, $aid, ['app_code'=>$code,'name'=>$name,'domain'=>(string)($d['domain']??'')]); } catch (Throwable $e) {}
    json_out(['ok' => true, 'app_code' => $code, 'url' => '/appframe.php?code=' . $code]);
}
/* 🚀 报表发布为 APP / APP 页签（appframe 系） */
if ($path === '/api/appframe/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $rid = (int) ($d['report_id'] ?? 0); $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$rid]);
    $rp = $st->fetch(PDO::FETCH_ASSOC);
    if (in_array($action, ['new_app', 'add_tab'], true) && !$rp) { json_out(['ok' => false, 'error' => '报表不存在']); }
    if ($action === 'new_app') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $name = trim((string) ($d['app_name'] ?? ''));
        if (!appCodeValid($code)) { json_out(['ok' => false, 'error' => appCodeHint()]); } /* P2：报表型 APP 编码必合规（2026-08-18） */
        if ($name === '') { json_out(['ok' => false, 'error' => 'APP 名称必填']); }
        $ex = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?'); $ex->execute([$code]);
        if ($ex->fetchColumn()) { json_out(['ok' => false, 'error' => 'APP 代号已存在：' . $code]); }
        $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,entity,list_cols,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,?,?)')
            ->execute([$code, $name, (string) ($d['icon'] ?? '📊'), (string) ($d['intro'] ?? ''), (string) ($rp['domain'] ?? ''), '', '[]', $now, $now]); /* 报表型 APP 无主数据实体 → 纯页签驱动 */
        $aid = (int) $pdo->lastInsertId();
        $tabName = trim((string) ($d['tab_name'] ?? $rp['name']));
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,1,?,?)')
            ->execute([$aid, '01', $tabName, '📊', 'report', '', $rid, $now, $now]);
        $pdo->prepare('UPDATE report_meta SET app_code=?, tab_code=? WHERE id=?')->execute([$code, '01', $rid]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => '01']);
    }
    if ($action === 'add_tab') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $st2 = $pdo->prepare('SELECT id FROM app_defs WHERE code=?'); $st2->execute([$code]);
        $aid = (int) $st2->fetchColumn();
        if (!$aid) { json_out(['ok' => false, 'error' => 'APP 不存在：' . $code]); }
        $st3 = $pdo->prepare('SELECT MAX(tab_no) m FROM app_tabs WHERE app_id=?'); $st3->execute([$aid]);
        $tabNo = str_pad((string) (((int) $st3->fetchColumn()) + 1), 2, '0', STR_PAD_LEFT);
        $tabName = trim((string) ($d['tab_name'] ?? $rp['name']));
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,(SELECT COUNT(*)+1 FROM app_tabs WHERE app_id=?),1,?,?)')
            ->execute([$aid, $tabNo, $tabName, '📊', 'report', '', $rid, $aid, $now, $now]);
        $pdo->prepare('UPDATE report_meta SET app_code=?, tab_code=? WHERE id=?')->execute([$code, $tabNo, $rid]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => $tabNo]);
    }
    /* 🤖 功能推理型页签：添加智能体页签（ftype=func + agent_code） */
    if ($action === 'add_func') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $agentCode = trim((string) ($d['agent_code'] ?? ''));
        $tabName = trim((string) ($d['tab_name'] ?? ''));
        if ($code === '' || $agentCode === '') { json_out(['ok' => false, 'error' => 'APP 代号与智能体必选']); }
        $st2 = $pdo->prepare('SELECT id FROM app_defs WHERE code=?'); $st2->execute([$code]);
        $aid = (int) $st2->fetchColumn();
        if (!$aid) { json_out(['ok' => false, 'error' => 'APP 不存在：' . $code]); }
        $ag = $pdo->prepare('SELECT name FROM agent_defs WHERE code=? AND enabled=1'); $ag->execute([$agentCode]);
        $agName = $ag->fetchColumn();
        if (!$agName) { json_out(['ok' => false, 'error' => '智能体不存在或未启用']); }
        $st3 = $pdo->prepare('SELECT MAX(tab_no) m FROM app_tabs WHERE app_id=?'); $st3->execute([$aid]);
        $tabNo = str_pad((string) (((int) $st3->fetchColumn()) + 1), 2, '0', STR_PAD_LEFT);
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,agent_code,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,(SELECT COUNT(*)+1 FROM app_tabs WHERE app_id=?),1,?,?)')
            ->execute([$aid, $tabNo, $tabName !== '' ? $tabName : $agName, '🤖', 'func', '', 0, $agentCode, $aid, $now, $now]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => $tabNo, 'agent' => $agentCode]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
/* 📊 报表纯 HTML 视图（APP 页签 iframe 用 · 轻量渲染不含 AG Grid） */
if ($path === '/api/reports/view' && $method === 'GET') {
    $me = currentUser(); if (!$me) { header('Content-Type:text/html;charset=utf-8'); echo '<div style="padding:20px;color:#999">未登录</div>'; exit; }
    $rid = (int) ($_GET['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$rid]);
    $rp = $st->fetch(PDO::FETCH_ASSOC);
    header('Content-Type:text/html;charset=utf-8');
    if (!$rp) { echo '<div style="padding:20px;color:#999">报表不存在</div>'; exit; }
    /* 取数 */
        $rows = []; $cols = json_decode((string) ($rp['cols'] ?? '[]'), true) ?: [];
        try {
            $meU = $_SESSION['portal_user'] ?? [];
            if (($rp['source_type'] ?? '') === 'entity' && $rp['entity'] !== '') {
                $ent = (string) $rp['entity'];
                $perm = reportPermClause($pdo, $rp, $meU);
                $where = ' WHERE gr.entity=?'; $wp = [$ent];
                if ($perm !== null) { $where .= ' AND ' . permFieldExpr($perm['field'], 'entity') . $perm['expr']; foreach ($perm['params'] as $pp) { $wp[] = $pp; } }
                $rs = $pdo->prepare('SELECT gr.id, gr.data_json FROM generic_records gr' . $where . ' ORDER BY gr.id DESC LIMIT 500'); $rs->execute($wp);
                foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $rw) {
                    $d = json_decode((string) $rw['data_json'], true) ?: [];
                    $d['_id'] = (int) $rw['id'];
                    $rows[] = $d;
                }
            } elseif (!empty($rp['sql_text'])) {
                $perm = reportPermClause($pdo, $rp, $meU);
                $sqlText = (string) $rp['sql_text'];
                if ($perm !== null) { $sqlText = 'SELECT * FROM (' . $sqlText . ') AS _perm WHERE ' . permFieldExpr($perm['field'], 'sql') . $perm['expr']; }
                $q = $pdo->prepare($sqlText);
                if ($perm !== null) { $pp = 1; foreach ($perm['params'] as $pv) { $q->bindValue($pp++, $pv); } }
                $q->execute();
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) { $rows = []; }
    $rows = reportMaskRows($rp, $rows, $meU);
    /* 字典 label */
    $fmap = [];
    if (($rp['source_type'] ?? '') === 'entity') {
        foreach ($pdo->query('SELECT field,dict_key FROM field_meta WHERE entity=' . $pdo->quote((string) $rp['entity']))->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f['dict_key']; }
    }
    $agg = json_decode((string) ($rp['ag_opts'] ?? '{}'), true) ?: [];
    $fc = $agg['fieldCfg'] ?? [];
    echo '<!DOCTYPE html><html><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><meta charset="utf-8"><title>' . htmlspecialchars((string) $rp['name']) . '</title>';
    echo '<link rel="stylesheet" href="/assets/appframe-page.css?v=20260818"></head><body>';
    echo '<div style="padding:10px 14px;font-size:13px;font-weight:600">📊 ' . htmlspecialchars((string) $rp['name']) . ' <span style="font-weight:400;color:#999;font-size:11px">' . count($rows) . ' 行 · 报表视图</span></div>';
    if (!$cols && $rows) { $cols = array_keys($rows[0]); }
    $show = array_values(array_filter($cols, function ($c) use ($fc) { $cf = $fc[$c] ?? null; return !(is_array($cf) && isset($cf['visible']) && !$cf['visible']); }));
    echo '<div style="overflow:auto;max-height:70vh"><table><thead><tr>';
    foreach ($show as $c) { $w = $fc[$c]['width'] ?? ''; echo '<th' . ($w ? ' style="min-width:' . (int) $w . 'px"' : '') . '>' . htmlspecialchars((string) $c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($show as $c) {
            $v = $r[$c] ?? '';
            if ($v !== '' && isset($fmap[$c]) && $fmap[$c] !== '') {
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$fmap[$c], $v]);
                $hit = $dl->fetchColumn(); if ($hit) $v = $hit;
            }
            $cf = $fc[$c] ?? [];
            $style = '';
            if (!empty($cf['align'])) $style .= 'text-align:' . $cf['align'] . ';';
            if (!empty($cf['color'])) $style .= 'color:' . $cf['color'] . ';';
            if (!empty($cf['bgColor'])) $style .= 'background:' . $cf['bgColor'] . ';';
            if (!empty($cf['fontSize'])) $style .= 'font-size:' . (int) $cf['fontSize'] . 'px;';
            if (($cf['ftype'] ?? '') === 'currency' && is_numeric($v)) $v = '¥' . number_format((float) $v, 2);
            echo '<td style="' . $style . '">' . htmlspecialchars((string) $v) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody>';
    /* 汇总行 */
    $hasAgg = false; foreach ($fc as $cf) { if (!empty($cf['agg'])) { $hasAgg = true; break; } }
    if ($hasAgg && $rows) {
        echo '<tfoot><tr>';
        foreach ($show as $c) {
            $cf = $fc[$c] ?? []; $a = $cf['agg'] ?? '';
            $vals = array_map(function ($r) use ($c) { return is_numeric($r[$c] ?? null) ? (float) $r[$c] : null; }, $rows);
            $vals = array_filter($vals, function ($x) { return $x !== null; });
            $txt = '';
            if ($a === 'sum') $txt = number_format(array_sum($vals), 2);
            elseif ($a === 'count') $txt = (string) count($rows);
            elseif ($a === 'avg') $txt = $vals ? number_format(array_sum($vals) / count($vals), 2) : '';
            elseif ($a === 'max') $txt = $vals ? number_format(max($vals), 2) : '';
            elseif ($a === 'min') $txt = $vals ? number_format(min($vals), 2) : '';
            echo '<td class="tfoot">' . ($txt !== '' ? ($a === 'count' ? $txt : ($txt . ($a === 'sum' ? '' : ''))) : '') . '</td>';
        }
        echo '</tr></tfoot>';
    }
    echo '</table></div></body></html>';
    exit;
}
/* ✅ 可用 APP 列表（发布用） */
if ($path === '/api/appframe/apps' && $method === 'GET') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $apps = [];
    foreach ($pdo->query('SELECT a.*, (SELECT COUNT(*) FROM app_tabs t WHERE t.app_id=a.id) tabs FROM app_defs a ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $apps[] = ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'domain' => $a['domain'] ?? '', 'type' => $a['type'] ?? 'business', 'icon' => $a['icon'] ?? '📦', 'entity' => (string) ($a['entity'] ?? ''), 'tabs' => (int) $a['tabs']];
    }
    json_out(['ok' => true, 'apps' => $apps]);
}

/* 🏭 APP 引擎 API（配置驱动 APP · 保存记录/赞评/流程流转） */
/* 🔄 APP 生命周期：删除/停用/发布 */
if ($path === '/api/appframe/lifecycle' && $method === 'POST') {
    $me = currentUser(); if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
    $action = (string) ($d['action'] ?? '');
    if (!preg_match('/^[A-Z]{2}$/', $code)) { json_out(['ok' => false, 'error' => '无效代码']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM app_defs WHERE code=?'); $st->execute([$code]);
    $app = $st->fetch(PDO::FETCH_ASSOC);
    if (!$app) { json_out(['ok' => false, 'error' => 'APP不存在']); }
    $status = (string) ($app['status'] ?? 'draft');
    if ($action === 'delete') {
        if ($status === 'published') { json_out(['ok' => false, 'error' => '已发布APP不可删除，请先停用']); }
        $pdo->prepare('DELETE FROM app_tabs WHERE app_id=?')->execute([$app['id']]);
        $pdo->prepare('DELETE FROM app_grants WHERE app_code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM meta_capability WHERE app_code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM portal_apps WHERE code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM app_defs WHERE id=?')->execute([$app['id']]);
        json_out(['ok' => true, 'action' => 'deleted']);
    }
    if ($action === 'disable') {
        $pdo->prepare("UPDATE app_defs SET enabled=0,status='draft' WHERE code=?")->execute([$code]);
        json_out(['ok' => true, 'action' => 'disabled']);
    }
    if ($action === 'publish') {
        $pdo->prepare("UPDATE app_defs SET enabled=1,status='published' WHERE code=?")->execute([$code]);
        // 发布时同步到portal_apps磁贴
        $has = $pdo->prepare('SELECT COUNT(*) FROM portal_apps WHERE code=?')->execute([$code]);
        $has = (int) $pdo->query("SELECT COUNT(*) FROM portal_apps WHERE code='$code'")->fetchColumn();
        if ($has == 0) {
            $pdo->prepare("INSERT INTO portal_apps (code,name,icon,url,engine,category,roles,sort) VALUES (?,?,?,?,?,?,?,28)")
                ->execute([$code, $app['name'], $app['icon'], '/appframe.php?code='.$code, (string)($app['engine'] ?? ''), (string)($app['domain'] ?? ''), '*']);
        }
        json_out(['ok' => true, 'action' => 'published']);
    }
    json_out(['ok' => false, 'error' => '未知操作: '.$action]);
}
/* 🔄 修改APP业务域 */
if ($path === '/api/appframe/domain' && $method === 'POST') {
    $me = currentUser(); if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
    $domain = trim((string) ($d['domain'] ?? ''));
    $pdo = Database::pdo();
    $pdo->prepare('UPDATE app_defs SET domain=? WHERE code=?')->execute([$domain, $code]);
    $pdo->prepare('UPDATE portal_apps SET category=? WHERE code=?')->execute([$domain, $code]);
    json_out(['ok' => true, 'domain' => $domain]);
}
/* 🔐 APP 授权 API（查询/添加/删除授权） */
if ($path === '/api/appframe/grant' && $method === 'GET') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $code = strtoupper(trim((string) ($_GET['app_code'] ?? '')));
    $pdo = Database::pdo();
    $grants = [];
    if ($code !== '') {
        $gs = $pdo->prepare('SELECT * FROM app_grants WHERE app_code=? ORDER BY id DESC');
        $gs->execute([$code]);
        foreach ($gs->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $grants[] = ['id' => (int) $g['id'], 'app_code' => $g['app_code'], 'scope' => $g['scope'], 'target_type' => $g['target_type'], 'target' => $g['target'], 'mode' => $g['mode'], 'tab_no' => (string) ($g['tab_no'] ?? '')];
        }
    }
    json_out(['ok' => true, 'grants' => $grants]);
}
if ($path === '/api/appframe/grant' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    if ($action === 'del') {
        $pdo->prepare('DELETE FROM app_grants WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    if ($action === 'add') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $scope = (string) ($d['scope'] ?? 'app');
        $tt = (string) ($d['target_type'] ?? '*');
        $target = trim((string) ($d['target'] ?? ''));
        $mode = (string) ($d['mode'] ?? 'read');
        $tabNo = substr(trim((string) ($d['tab_no'] ?? '')), 0, 2); /* 页签级授权（空=整个 APP） */
        if ($tabNo !== '' && !preg_match('/^\d{2}$/', $tabNo)) { json_out(['ok' => false, 'error' => '页签号格式：2 数字']); }
        if (!in_array($scope, ['app', 'domain'], true) || !in_array($tt, ['*', 'user', 'role'], true) || !in_array($mode, ['read', 'sec', 'write'], true)) { json_out(['ok' => false, 'error' => '参数非法']); }
        if ($tt !== '*' && $target === '') { json_out(['ok' => false, 'error' => '指定用户/角色需填目标']); }
        if ($scope === 'domain') { $code = (string) ($d['domain'] ?? $code); $tabNo = ''; }
        /* P0-4 idempotent dedup (2026-09-28): skip if identical grant exists.
           key = app_code+scope+target_type+target+tab_no+mode; different mode = upgrade, allowed. */
        $dupChk = $pdo->prepare("SELECT id FROM app_grants WHERE app_code=? AND scope=? AND target_type=? AND target=? AND IFNULL(tab_no,'')=? AND mode=? LIMIT 1");
        $dupChk->execute([$code, $scope, $tt, $target, $tabNo, $mode]);
        $dupId = $dupChk->fetchColumn();
        if ($dupId !== false && $dupId !== null) {
            json_out(['ok' => true, 'id' => (int) $dupId, 'duplicated' => true, 'message' => '相同授权已存在·未重复添加']);
        }
        $pdo->prepare('INSERT INTO app_grants (app_code,scope,target_type,target,mode,tab_no,enabled,created_by,created_at) VALUES (?,?,?,?,?,?,1,?,?)')
            ->execute([$code, $scope, $tt, $target, $mode, $tabNo, (string) ($me['username'] ?? ''), $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
/* 🏭 APP 引擎写权限校验（非 admin 需 write 授权） */
function appCanWrite(string $code): bool {
    $u = $_SESSION['portal_user'] ?? null;
    if (!$u) return false;
    if (($u['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('APP 访问权', 'admin 一票放行'); return true; }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT domain FROM app_defs WHERE code=?'); $st->execute([$code]);
    $domain = (string) $st->fetchColumn();
    $roles = (array) ($u['roles'] ?? []);
    $g = $pdo->prepare("SELECT mode FROM app_grants WHERE enabled=1 AND ((scope='app' AND app_code=?) OR (scope='domain' AND app_code=?)) AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . implode("','", array_map(fn($r) => (string) $r, $roles)) . "'))) AND mode='write' LIMIT 1");
    $g->execute([$code, $domain, (string) ($u['username'] ?? '')]);
    return (bool) $g->fetchColumn();
}

if ($path === '/api/appframe/save' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $appCode = strtoupper(trim((string) ($d['app_code'] ?? '')));
    if (!appCanWrite($appCode)) { json_out(['ok' => false, 'error' => ['code' => 'DENY_WRITE']]); }
    $entity = trim((string) ($d['entity'] ?? '')); $id = (int) ($d['id'] ?? 0);
    $data = (array) ($d['data'] ?? []);
    if ($entity === '') { json_out(['ok' => false, 'error' => '实体为空']); }
    $pdo = Database::pdo();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($id > 0) { $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([$json, date('Y-m-d H:i:s'), $id]); }
    else {
        $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES (?,?,?,?,?)')
            ->execute([$entity, $json, (string) ($me['username'] ?? ''), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
    }
    // 🫀 数据河流：保存事件（轨道自生长原料）
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('record.save', $entity, $id, ['app_code' => $appCode, 'user' => (string) ($me['username'] ?? '')]); } catch (Throwable $e) {}
    json_out(['ok' => true, 'id' => $id]);
}
if ($path === '/api/appframe/comment' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO app_comments (app_code,entity,record_id,user,rating,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(string) ($d['app_code'] ?? ''), (string) ($d['entity'] ?? ''), (int) ($d['id'] ?? 0), (string) ($me['username'] ?? ''), (int) ($d['rating'] ?? 0), (string) ($d['comment'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true]);
}
if ($path === '/api/appframe/status' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $appCode = strtoupper(trim((string) ($d['app_code'] ?? '')));
    if (!appCanWrite($appCode)) { json_out(['ok' => false, 'error' => ['code' => 'DENY_WRITE']]); }
    $entity = trim((string) ($d['entity'] ?? '')); $id = (int) ($d['id'] ?? 0); $to = trim((string) ($d['to_status'] ?? ''));
    if ($entity === '' || $id <= 0 || $to === '') { json_out(['ok' => false, 'error' => '参数不全']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?'); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '记录不存在']); }
    $data = json_decode((string) $row['data_json'], true) ?: [];
    // 状态字段（字段名含 status）
    $statusField = '';
    $fs = $pdo->prepare('SELECT field FROM field_meta WHERE entity=?'); $fs->execute([$entity]);
    foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $f) { if (stripos($f['field'], 'status') !== false) { $statusField = $f['field']; break; } }
    if ($statusField === '') { json_out(['ok' => false, 'error' => '实体无状态字段']); }
    $from = (string) ($data[$statusField] ?? '');
    $data[$statusField] = $to;
    $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    $pdo->prepare('INSERT INTO app_status_logs (app_code,entity,record_id,from_status,to_status,operator,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(string) ($d['app_code'] ?? ''), $entity, $id, $from, $to, (string) ($me['username'] ?? ''), date('Y-m-d H:i:s')]);
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('flow.change', $entity, $id, ['app_code' => $appCode, 'from' => $from, 'to' => $to, 'user' => (string) ($me['username'] ?? '')]); } catch (Throwable $e) {}
    json_out(['ok' => true]);
}

/* 🧰 数据中心清单 API（字段/字典/查询分析 · 8 域分类 · APP/页签代号） */