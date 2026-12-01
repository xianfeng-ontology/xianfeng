<?php
/* ---------------- 引擎代理（浏览器 → portal 同源 → 服务端签名 → 引擎；secret 不出浏览器） ---------------- */
/* 📋 v1 待办统计（智味 todo-summary · 2026-08-18 补全：xianfeng 工作台待办角标聚合）
 * 鉴权：登录用户 或 引擎签名（EngineAuth::verify）双通道
 * 返回结构对齐 portal.js plmKeys：pending_review/pending_audit/pending_approve/unread_mail/allergen_risk */
if ($path === '/api/v1/todo-summary' && $method === 'GET') {
    $me = currentUser();
    $body = '';
    $authed = $me ? true : EngineAuth::verify('GET', $path, $body, getallheaders());
    if (!$authed) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* 🎯 千人千面口径（老路 2026-09-22）：「底栏显示的内容都是当前用户需要响应的应用，数字显示的是响应事项的条数」
       ── 旧实现缺陷（已实测）：pending_review/audit/approve **三键同赋一个值**（全库未完结流程数），
          无"审批人=当前用户"过滤 ⇒ 任何人登录看到的都一样。
       ── 新口径：统一走 core/TodoSummary.php（复用 FlowEngine::todoList 的 nodeAssignees 解析 = 平台既有正确口径）。 */
    $uname = (string) ($me['username'] ?? '');
    $urole = (string) ($me['role'] ?? '');
    if ($uname === '') { $uname = (string) ($_SERVER['HTTP_X_ENGINE_USER'] ?? ''); }
    require_once __DIR__ . '/../core/TodoSummary.php';
    $todo = todoSummaryFor(Database::pdo(), $uname, $urole);
    json_out(['ok' => true, 'todo' => $todo, 'engine' => 'xianfeng', 'user' => $uname]);
}
/* ── 集成中枢·系统清单（甲桥接 2026-09-29：读 integration_contracts·让外部对接见到已配置的契约）── */
if ($path === '/api/v1/integration/systems' && $method === 'GET') {
    $me = currentUser();
    $authed = $me ? true : EngineAuth::verify('GET', $path, '', getallheaders());
    if (!$authed) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    try {
        $rows = Database::pdo()->query('SELECT id, source_name, doc_type, status, created_at FROM integration_contracts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $eB) { json_out(['ok' => false, 'error' => ['code' => 'ERR', 'message' => $eB->getMessage()]]); }
    $systems = [];
    $seen = [];
    foreach ($rows as $r) {
        $sn = (string) $r['source_name'];
        if ($sn === '' || isset($seen[$sn])) { continue; }
        $seen[$sn] = 1;
        $systems[] = ['id' => (int) $r['id'], 'name' => $sn, 'code' => $sn, 'doc_type' => (string) $r['doc_type'], 'status' => (string) $r['status'], 'contracts' => 1];
    }
    /* 统计每系统契约数（第二遍） */
    foreach ($systems as &$s) {
        $n = 0;
        foreach ($rows as $r) { if ((string) $r['source_name'] === $s['name']) { $n++; } }
        $s['contracts'] = $n;
    }
    unset($s);
    json_out(['ok' => true, 'systems' => $systems, 'total' => count($systems)]);
}

/* ── 集成中枢·接口台账（甲桥接 2026-09-29：契约 endpoints JSON 展开）── */
if ($path === '/api/v1/integration/apis' && $method === 'GET') {
    $me = currentUser();
    $authed = $me ? true : EngineAuth::verify('GET', $path, '', getallheaders());
    if (!$authed) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    try {
        $rows = Database::pdo()->query('SELECT id, source_name, doc_type, status, contract FROM integration_contracts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $eB) { json_out(['ok' => false, 'error' => ['code' => 'ERR', 'message' => $eB->getMessage()]]); }
    $apis = [];
    $aid = 0;
    foreach ($rows as $r) {
        $cj = json_decode((string) $r['contract'], true);
        $eps = is_array($cj) ? ($cj['endpoints'] ?? []) : [];
        if (!is_array($eps)) { $eps = []; }
        foreach ($eps as $epi => $ep) {
            if (!is_array($ep)) { continue; }
            $aid++;
            $apis[] = [
                'id' => $aid,
                'contract_id' => (int) $r['id'],
                'ep_index' => (int) $epi,
                'name' => (string) ($ep['entity'] ?? ($ep['desc'] ?? ('端点 ' . $ep['path'] ?? ''))),
                'method' => (string) ($ep['method'] ?? 'GET'),
                'path' => (string) ($ep['path'] ?? ''),
                'system' => (string) $r['source_name'],
                'status' => (string) $r['status'],
            ];
        }
    }
    json_out(['ok' => true, 'apis' => $apis, 'total' => count($apis)]);
}


/* ── 🛠 HTTP 请求构建器·服务端代理（P0-1 2026-09-29 掘其用）──
   admin 专用；SSRF 防护（内网黑名单·已注册引擎白名单除外）；全量留痕 operation_log。 */

/* ── 💾 存为对接契约（P0-1 · httpbuilder 配套）── */
if ($path === '/api/httpbuilder/save-contract' && $method === 'POST') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $name = trim((string) ($d['source_name'] ?? ''));
    if ($name === '') { json_out(['ok' => false, 'error' => ['message' => '源系统名必填']]); }
    $contract = json_encode($d['contract'] ?? new stdClass(), JSON_UNESCAPED_UNICODE);
    $pdo = Database::pdo();
    $st = $pdo->prepare('INSERT INTO integration_contracts (source_name, doc_type, doc_summary, contract, adaptor_code, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([$name, 'httpbuilder', 'HTTP 请求构建器生成（' . (string) ($d['contract']['method'] ?? 'GET') . '）', $contract, '', 'confirmed', (string) ($me['username'] ?? 'admin'), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
}

/* ── 📤 P0-2：发布我方数据为 API（api_registry 0→1 · 鉴权强制·只读 SQL）── */
if ($path === '/api/httpbuilder/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['code'] ?? '')));
    $sql = trim((string) ($d['sql'] ?? ''));
    if ($code === '' || !preg_match('/^[A-Z0-9_]{3,40}$/', $code)) { json_out(['ok' => false, 'error' => ['message' => '编码 3-40 位大写字母数字']]); }
    if ($sql === '') { json_out(['ok' => false, 'error' => ['message' => 'SQL 必填']]); }
    /* 只读 SQL 闸（B.3 对接只读）：禁一切写关键字 */
    if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|REPLACE|ATTACH|DETACH|VACUUM|PRAGMA)\b/i', $sql)) {
        json_out(['ok' => false, 'error' => ['message' => '发布的 SQL 必须只读（检测到写关键字）']]);
    }
    if (!preg_match('/^\s*SELECT\b/i', $sql)) { json_out(['ok' => false, 'error' => ['message' => '发布的 SQL 必须以 SELECT 开头']]); }
    $sql = rtrim($sql, " \t\n\r;");
    /* 先试跑（限 50 行预览） */
    try {
        $pdo = Database::pdo();
        $probe = $pdo->prepare(preg_match('/\bLIMIT\b/i', $sql) ? $sql : ($sql . ' LIMIT 3'));
        $probe->execute();
        $probe->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $eP) {
        json_out(['ok' => false, 'error' => ['message' => 'SQL 试跑失败：' . $eP->getMessage()]]);
    }
    /* 生成对方凭据（token = code 前缀 + 随机；存 hash·明文只此一次展示） */
    $token = 'pub_' . strtolower($code) . '_' . bin2hex(random_bytes(16));
    $tokenHash = hash('sha256', $token);
    $pubPath = '/api/v1/published/' . strtolower($code);
    $pdo->prepare('INSERT INTO api_registry (path, method, module, status, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$pubPath, 'GET', 'httpbuilder:' . $code, 'published', date('Y-m-d H:i:s')]);
    /* 凭据与 SQL 配置落 sys_config（键值对配置化·不建新表：code_sql / code_token_hash / code_limit） */
    $cfg = function (string $k, string $v2) use ($pdo) {
        $ex = $pdo->prepare("SELECT COUNT(*) FROM sys_config WHERE config_key = ?");
        $ex->execute([$k]);
        if ((int) $ex->fetchColumn() > 0) { $pdo->prepare("UPDATE sys_config SET config_value = ? WHERE config_key = ?")->execute([$v2, $k]); }
        else { $pdo->prepare("INSERT INTO sys_config (config_key, config_value, config_type, category, updated_at, updated_by, scope) VALUES (?, ?, 'api_publish', 'integration', ?, ?, 'engine')")->execute([$k, $v2, date('Y-m-d H:i:s'), (string) ($me['username'] ?? 'admin')]); }
    };
    $cfg('published_api.' . $code . '.sql', $sql);
    $cfg('published_api.' . $code . '.token_hash', $tokenHash);
    $cfg('published_api.' . $code . '.row_limit', '200');
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('httpbuilder', 'integration', 0, '发布 API：' . $code . ' ⇒ ' . $pubPath . '（操作人 ' . (string) ($me['username'] ?? 'admin') . '）', ['module' => 'httpbuilder', 'sensitivity' => 'sensitive']);
    } catch (Throwable $eL) { }
    json_out(['ok' => true, 'code' => $code, 'path' => $pubPath, 'token' => $token,
              'note' => '对方调用：GET ' . $pubPath . '?token=<上面token>；token 只显示这一次（服务器只存 sha256）']);
}

/* ── 🌐 对方调用我方发布的 API（鉴权=token·只读·限行·留痕）── */
if (preg_match('#^/api/v1/published/([a-z0-9_]+)$#i', $path, $pm) && $method === 'GET') {
    $code = strtoupper($pm[1]);
    $pdo = Database::pdo();
    $get = function (string $k) use ($pdo) {
        $st = $pdo->prepare("SELECT config_value FROM sys_config WHERE config_key = ?");
        $st->execute([$k]);
        return (string) ($st->fetchColumn() ?: '');
    };
    $tokenHash = $get('published_api.' . $code . '.token_hash');
    if ($tokenHash === '') { json_out(['ok' => false, 'error' => ['message' => 'API 不存在']]); }
    $tok = (string) ($_GET['token'] ?? ($_SERVER['HTTP_X_API_TOKEN'] ?? ''));
    if ($tok === '' || hash('sha256', $tok) !== $tokenHash) { json_out(['ok' => false, 'error' => ['message' => 'token 无效']]); }
    $sql = $get('published_api.' . $code . '.sql');
    if ($sql === '') { json_out(['ok' => false, 'error' => ['message' => 'API 配置缺失']]); }
    $limit = max(1, min(500, (int) ($get('published_api.' . $code . '.row_limit') ?: 200)));
    try {
        $st = $pdo->prepare(preg_match('/\bLIMIT\b/i', $sql) ? $sql : ($sql . ' LIMIT ' . $limit));
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $eR) { json_out(['ok' => false, 'error' => ['message' => '执行失败：' . $eR->getMessage()]]); }
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('httpbuilder', 'integration', 0, '发布 API 被调用：' . $code . '（' . count($rows) . ' 行·token 尾4=' . substr($tok, -4) . '）', ['module' => 'httpbuilder', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    json_out(['ok' => true, 'code' => $code, 'count' => count($rows), 'rows' => $rows]);
}

/* ── 📋 发布 API 管理列表（P1 · 不含 token_hash）── */
if ($path === '/api/httpbuilder/published' && $method === 'GET') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $pdo = Database::pdo();
    $rows = $pdo->query("SELECT path, method, module, status, created_at FROM api_registry WHERE path LIKE '/api/v1/published/%' ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $code = strtoupper(str_replace('/api/v1/published/', '', $r['path']));
        $sql = ''; $limit = 200;
        try {
            $st = $pdo->prepare("SELECT config_value FROM sys_config WHERE config_key = ?");
            $st->execute(['published_api.' . $code . '.sql']);
            $sql = (string) $st->fetchColumn();
            $st->execute(['published_api.' . $code . '.row_limit']);
            $limit = (int) ($st->fetchColumn() ?: 200);
        } catch (Throwable $eC) { }
        $out[] = ['code' => $code, 'path' => $r['path'], 'method' => $r['method'], 'status' => $r['status'], 'sql' => $sql, 'row_limit' => $limit, 'created_at' => $r['created_at']];
    }
    json_out(['ok' => true, 'rows' => $out, 'total' => count($out)]);
}

/* ── 🔄 token 重置（明文一次性·hash 更新）── */
if ($path === '/api/httpbuilder/publish-reset' && $method === 'POST') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['code'] ?? '')));
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT config_value FROM sys_config WHERE config_key = ?");
    $st->execute(['published_api.' . $code . '.token_hash']);
    if (!$st->fetchColumn()) { json_out(['ok' => false, 'error' => ['message' => 'API 不存在：' . $code]]); }
    $token = 'pub_' . strtolower($code) . '_' . bin2hex(random_bytes(16));
    $upd = $pdo->prepare("UPDATE sys_config SET config_value = ?, updated_at = ?, updated_by = ? WHERE config_key = ?");
    $upd->execute([hash('sha256', $token), date('Y-m-d H:i:s'), (string) ($me['username'] ?? 'admin'), 'published_api.' . $code . '.token_hash']);
    try { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::log('httpbuilder', 'integration', 0, 'token 重置：' . $code . '（操作人 ' . (string) ($me['username'] ?? 'admin') . '）', ['module' => 'httpbuilder', 'sensitivity' => 'sensitive']); } catch (Throwable $eL) { }
    json_out(['ok' => true, 'code' => $code, 'token' => $token, 'note' => '新 token 只显示这一次']);
}

/* ── 🪝 Webhook 创建（secret 一次性展示）── */
if ($path === '/api/httpbuilder/hook-create' && $method === 'POST') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtolower(trim((string) ($d['code'] ?? '')));
    if (!preg_match('/^[a-z0-9_]{3,40}$/', $code)) { json_out(['ok' => false, 'error' => ['message' => '编码 3-40 位小写字母数字']]); }
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT config_value FROM sys_config WHERE config_key = ?");
    $st->execute(['hook.' . $code . '.secret_hash']);
    if ($st->fetchColumn()) { json_out(['ok' => false, 'error' => ['message' => 'hook 已存在：' . $code]]); }
    $secret = 'whk_' . $code . '_' . bin2hex(random_bytes(16));
    $ins = $pdo->prepare("INSERT INTO sys_config (config_key, config_value, config_type, category, updated_at, updated_by, scope) VALUES (?, ?, 'webhook', 'integration', ?, ?, 'engine')");
    $ins->execute(['hook.' . $code . '.secret_hash', hash('sha256', $secret), date('Y-m-d H:i:s'), (string) ($me['username'] ?? 'admin')]);
    $ins2 = $pdo->prepare("INSERT INTO sys_config (config_key, config_value, config_type, category, updated_at, updated_by, scope) VALUES (?, ?, 'webhook', 'integration', ?, ?, 'engine')");
    $ins2->execute(['hook.' . $code . '.source', (string) ($d['source'] ?? ''), date('Y-m-d H:i:s'), (string) ($me['username'] ?? 'admin')]);
    try { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::log('httpbuilder', 'integration', 0, '创建 Webhook：' . $code . '（操作人 ' . (string) ($me['username'] ?? 'admin') . '）', ['module' => 'httpbuilder', 'sensitivity' => 'sensitive']); } catch (Throwable $eL) { }
    json_out(['ok' => true, 'code' => $code, 'path' => '/api/hook/' . $code, 'secret' => $secret,
              'note' => 'secret 只显示这一次；对方每次推送需带 X-Hook-Sign = HMAC-SHA256(secret, 原始body) + X-Hook-Ts']);
}

/* ── 🪝 Webhook 列表 ── */
if ($path === '/api/httpbuilder/hook-list' && $method === 'GET') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $pdo = Database::pdo();
    $rows = $pdo->query("SELECT config_key, config_value, updated_at FROM sys_config WHERE config_key LIKE 'hook.%.secret_hash' ORDER BY config_key")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $code = str_replace(['hook.', '.secret_hash'], '', $r['config_key']);
        $st = $pdo->prepare("SELECT COUNT(*) FROM external_inbox WHERE source_system = ?");
        $st->execute(['hook:' . $code]);
        $out[] = ['code' => $code, 'updated_at' => $r['updated_at'], 'inbox_count' => (int) $st->fetchColumn()];
    }
    json_out(['ok' => true, 'rows' => $out, 'total' => count($out)]);
}

/* ── 🪝 Webhook 接收（HMAC-SHA256 验签 → external_inbox pending · 对接只读铁律：不直接进业务库）── */
if (preg_match('#^/api/hook/([a-z0-9_]+)$#i', $path, $hm) && $method === 'POST') {
    $code = strtolower($hm[1]);
    $raw = file_get_contents('php://input');
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT config_value FROM sys_config WHERE config_key = ?");
    $st->execute(['hook.' . $code . '.secret_hash']);
    $secretHash = (string) $st->fetchColumn();
    if ($secretHash === '') { json_out(['ok' => false, 'error' => ['message' => 'hook 不存在']]); }
    /* secret 可被环境变量覆盖（留痕优先：无 env 时用库内 hash 直接比对 impossible ⇒ 拒） */
    $secret = getenv('XF_HOOK_' . strtoupper($code));
    if ($secret === '' || $secret === false) {
        /* 库内存的是 hash 不是明文 ⇒ 无 env 时无法重算 HMAC ⇒ 用 ts+body 的替代校验不可行 ⇒ 拒 */
        json_out(['ok' => false, 'error' => ['message' => 'hook secret 未在服务器环境配置（XF_HOOK_' . strtoupper($code) . '）']]);
    }
    if (hash('sha256', $secret) !== $secretHash) { json_out(['ok' => false, 'error' => ['message' => 'hook secret 配置不一致']]); }
    $sig = (string) ($_SERVER['HTTP_X_HOOK_SIGN'] ?? '');
    $ts = (string) ($_SERVER['HTTP_X_HOOK_TS'] ?? '');
    if ($sig === '' || $ts === '') { json_out(['ok' => false, 'error' => ['message' => '缺少签名头']]); }
    if (abs(time() - (int) $ts) > 300) { json_out(['ok' => false, 'error' => ['message' => '时间戳过期（>5分钟）']]); }
    $calc = hash_hmac('sha256', $ts . '.' . $raw, $secret);
    if (!hash_equals($calc, $sig)) { json_out(['ok' => false, 'error' => ['message' => '签名无效']]); }
    /* 通过 → external_inbox pending（对接只读：等人工确认才进业务库） */
    $j = json_decode($raw, true);
    $ins = $pdo->prepare('INSERT INTO external_inbox (source_system, target_module, payload, summary, status, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    $ins->execute(['hook:' . $code, (string) ($j['target_module'] ?? ''), $raw,
                   mb_substr((string) ($j['summary'] ?? ('来自 ' . $code . ' 的推送')), 0, 200), 'pending', date('Y-m-d H:i:s')]);
    try { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::log('httpbuilder', 'integration', 0, 'Webhook 收到推送：' . $code . '（' . strlen($raw) . 'B·已入收件箱 pending）', ['module' => 'httpbuilder', 'sensitivity' => 'normal']); } catch (Throwable $eL) { }
    json_out(['ok' => true, 'received' => true, 'note' => '已入收件箱待确认（对接只读铁律）']);
}

/* ── 📥 契约接口清单（回填进构建器 · 老路令 2026-09-29）── */
if ($path === '/api/httpbuilder/contract-apis' && $method === 'GET') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $pdo = Database::pdo();
    $rows = $pdo->query('SELECT id, source_name, doc_type, status, contract FROM integration_contracts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $j = json_decode((string) $r['contract'], true);
        if (!is_array($j)) { continue; }
        $eps = is_array($j['endpoints'] ?? null) ? $j['endpoints'] : [];
        foreach ($eps as $idx => $ep) {
            if (!is_array($ep)) { continue; }
            $out[] = [
                'contract_id' => (int) $r['id'],
                'contract_name' => (string) $r['source_name'],
                'doc_type' => (string) $r['doc_type'],
                'status' => (string) $r['status'],
                'ep_index' => (int) $idx,
                'entity' => (string) ($ep['entity'] ?? ''),
                'path' => (string) ($ep['path'] ?? ''),
                'method' => strtoupper((string) ($ep['method'] ?? 'GET')),
                'params' => is_array($ep['params'] ?? null) ? $ep['params'] : [],
            ];
        }
    }
    json_out(['ok' => true, 'rows' => $out, 'total' => count($out)]);
}

/* ── 💾 编辑后的接口存回契约（更新 endpoints[ep_index]）── */
if ($path === '/api/httpbuilder/save-contract-endpoint' && $method === 'POST') {
    $me = currentUser();
    if (!$me || ($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $cid = (int) ($d['contract_id'] ?? 0);
    $idx = (int) ($d['ep_index'] ?? -1);
    if ($cid <= 0 || $idx < 0) { json_out(['ok' => false, 'error' => ['message' => 'contract_id / ep_index 必填']]); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT contract FROM integration_contracts WHERE id = ?');
    $st->execute([$cid]);
    $raw = (string) $st->fetchColumn();
    $j = json_decode($raw, true);
    if (!is_array($j) || !isset($j['endpoints'][$idx])) { json_out(['ok' => false, 'error' => ['message' => '契约或接口不存在']]); }
    /* 更新 method/path/params/entity（auth 全契约级·不动） */
    $j['endpoints'][$idx]['method'] = strtoupper(trim((string) ($d['method'] ?? $j['endpoints'][$idx]['method'] ?? 'GET')));
    $j['endpoints'][$idx]['path'] = trim((string) ($d['path'] ?? $j['endpoints'][$idx]['path'] ?? ''));
    if (is_array($d['params'] ?? null)) {
        $j['endpoints'][$idx]['params'] = $d['params'];
    }
    if (isset($d['entity']) && trim((string) $d['entity']) !== '') {
        $j['endpoints'][$idx]['entity'] = trim((string) $d['entity']);
    }
    $upd = $pdo->prepare('UPDATE integration_contracts SET contract = ? WHERE id = ?');
    $upd->execute([json_encode($j, JSON_UNESCAPED_UNICODE), $cid]);
    try { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::log('httpbuilder', 'integration', $cid, '编辑契约接口：契约#' . $cid . ' endpoints[' . $idx . ']（' . $j['endpoints'][$idx]['method'] . ' ' . $j['endpoints'][$idx]['path'] . '·操作人 ' . (string) ($me['username'] ?? 'admin') . '）', ['module' => 'httpbuilder', 'sensitivity' => 'normal']); } catch (Throwable $eL) { }
    json_out(['ok' => true, 'contract_id' => $cid, 'ep_index' => $idx]);
}
/* ── 📤 对外调用计数（消费链可视化 2026-09-29）：发布的 API 被调用次数（operation_log）── */
if ($path === '/api/httpbuilder/call-count' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $n = 0;
    try {
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM operation_log WHERE module = 'httpbuilder' AND action LIKE '%被调用%'");
        $st->execute();
        $n = (int) $st->fetchColumn();
    } catch (Throwable $eC) { }
    json_out(['ok' => true, 'count' => $n]);
}
if ($path === '/api/httpbuilder/send' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可用请求构建器']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $m = strtoupper((string) ($d['method'] ?? 'GET'));
    if (!in_array($m, ['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'], true)) { json_out(['ok' => false, 'error' => ['message' => '非法方法']]); }
    $url = trim((string) ($d['url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) { json_out(['ok' => false, 'error' => ['message' => 'URL 必须以 http(s):// 开头']]); }
    $ph = parse_url($url);
    $host = strtolower((string) ($ph['host'] ?? ''));
    if ($host === '') { json_out(['ok' => false, 'error' => ['message' => 'URL 无主机名']]); }
    /* SSRF 防护：内网网段黑名单（已注册引擎 base_url 除外） */
    $ip = gethostbyname($host);
    $isPrivate = preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.|0\.|::1)/', $ip) === 1;
    if ($isPrivate) {
        require_once __DIR__ . '/../core/SsoService.php';
        $okHost = false;
        foreach (SsoService::engines() as $ee) {
            $b = parse_url(rtrim((string) ($ee['base_url'] ?? ''), '/'));
            if (strtolower((string) ($b['host'] ?? '')) === $host) { $okHost = true; break; }
        }
        if (!$okHost) { json_out(['ok' => false, 'error' => ['message' => 'SSRF 防护：内网地址 ' . $host . ' 不在已注册引擎白名单，禁止请求']]); }
    }
    $headers = [];
    foreach ((array) ($d['headers'] ?? []) as $h) {
        if (is_array($h) && ($h['key'] ?? '') !== '') { $headers[] = (string) $h['key'] . ': ' . (string) $h['value']; }
    }
    $headers[] = 'Accept: application/json, text/*;q=0.9, */*;q=0.8';
    $bodyStr = (string) ($d['body'] ?? '');
    if ($bodyStr !== '' && $m !== 'GET' && $m !== 'HEAD') {
        $bt = (string) ($d['body_type'] ?? 'json');
        $ct = $bt === 'form' ? 'application/x-www-form-urlencoded' : ($bt === 'text' ? 'text/plain' : 'application/json');
        $has = false;
        foreach ($headers as $hh) { if (stripos($hh, 'content-type:') === 0) { $has = true; break; } }
        if (!$has) { $headers[] = 'Content-Type: ' . $ct; }
    }
    $auth = (array) ($d['auth'] ?? []);
    $atype = (string) ($auth['type'] ?? 'none');
    if ($atype === 'bearer') {
        $tok = getenv((string) ($auth['token_env'] ?? ''));
        if ($tok !== '') { $headers[] = 'Authorization: Bearer ' . $tok; }
    } elseif ($atype === 'basic') {
        $uu = getenv((string) ($auth['username_env'] ?? '')); $pp = getenv((string) ($auth['password_env'] ?? ''));
        if ($uu !== '') { $headers[] = 'Authorization: Basic ' . base64_encode($uu . ':' . $pp); }
    } elseif ($atype === 'api_key') {
        $kk = getenv((string) ($auth['token_env'] ?? ''));
        if ($kk !== '') { $headers[] = ((string) ($auth['api_key_header'] ?? 'X-API-Key')) . ': ' . $kk; }
    }
    $t0 = microtime(true);
    $ch = curl_init($url);
    $hCollect = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $m,
        CURLOPT_NOBODY         => $m === 'HEAD',
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 8, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HEADERFUNCTION => function ($ch2, $line) use (&$hCollect) { $hCollect[] = trim($line); return strlen($line); },
    ]);
    if ($m !== 'GET' && $m !== 'HEAD' && $bodyStr !== '') { curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyStr); }
    $resp = curl_exec($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = $resp === false ? (string) curl_error($ch) : '';
    curl_close($ch);
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('httpbuilder', 'integration', 0,
            '请求构建器 ' . $m . ' ' . $url . ' ⇒ HTTP ' . $code . ' ' . $ms . 'ms（auth=' . $atype . '·操作人 ' . (string) ($me['username'] ?? '?') . '）',
            ['module' => 'httpbuilder', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    json_out(['ok' => ($resp !== false && $code >= 200 && $code < 400), 'status' => $code, 'ms' => $ms,
              'headers' => $hCollect, 'body' => $resp === false ? '' : mb_substr((string) $resp, 0, 20000), 'error' => $cerr]);
}
if ($path === '/api/engine-proxy' && $method === 'POST') {
    $me = currentUser();
    if (!$me) {
        // 对齐全平台约定：未登录统一返回 NOAUTH（前端仅识别 NOAUTH 才跳 /login）
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true);
    if (!is_array($raw)) {
        $raw = [];
    }
    $engine = (string) ($raw['engine'] ?? '');
    $ep = (string) ($raw['path'] ?? '');           // 引擎内相对路径，如 /api/v1/todo-summary
    $payload = $raw['payload'] ?? [];
    if (!isset($ENGINE_INTERNAL[$engine])) {
        json_out(['ok' => false, 'error' => ['code' => 'ENGINE', 'message' => '未知引擎']]);
    }
    // 代理路径白名单（只允许 portal 场景的只读/轻量 API）+ 方法映射
    $allow = [
        '/api/v1/todo-summary' => 'GET', '/api/v1/status' => 'GET', '/api/v1/version' => 'GET',
        '/api/v1/search/semantic' => 'GET', '/api/v1/md/index-data' => 'GET', '/api/v1/domain/stats' => 'GET',
        '/api/v1/habits' => 'GET',
        '/api/v1/assistant' => 'POST', '/api/v1/scan/command' => 'POST',
        // 只读数据查询（统一查询面板）
        '/api/v1/db/tables' => 'GET', '/api/v1/db/schema' => 'GET', '/api/v1/db/query' => 'POST',
        // 集成中枢（策元 IntegrationApiController · 集成中心统一界面）
        '/api/v1/integration/systems' => 'GET', '/api/v1/integration/apis' => 'GET',
        '/api/v1/integration/logs' => 'GET', '/api/v1/integration/jobs' => 'GET',
    ];
    // 动态 id 路径：正则匹配（集成中枢：详情 apis/{id} / 测试 apis/{id}/test）
    $epMethod = null;
    if (isset($allow[$ep])) {
        $epMethod = $allow[$ep];
    } elseif (preg_match('#^/api/v1/integration/apis/\d+$#', $ep)) {
        $epMethod = 'GET';
    } elseif (preg_match('#^/api/v1/integration/apis/\d+/test$#', $ep)) {
        $epMethod = 'POST';
    }
    if ($epMethod === null) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '路径不在代理白名单']]);
    }
    $isPost = $epMethod === 'POST';
    $body = $isPost ? json_encode($payload, JSON_UNESCAPED_UNICODE) : ''; // GET 无 body：签名与引擎一致
    $url = $ENGINE_INTERNAL[$engine] . $ep . ($isPost ? '' : (strpos($ep, '?') === false ? '?' : '&') . http_build_query($payload));
    $ch = curl_init($url);
    $sigLines = [];
    foreach (EngineAuth::signHeaders($epMethod, $ep, $body) as $hk => $hv) {
        $sigLines[] = $hk . ': ' . $hv;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(
            ['Content-Type: application/json', 'Accept: application/json'],
            $sigLines
        ),
        CURLOPT_TIMEOUT => 8, // 内部调用短超时（防并发死锁：宁可失败不占 worker）
    ]);
    if ($isPost) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    if ($resp === false || $errno !== 0) {
        json_out(['ok' => false, 'error' => ['code' => 'CONN', 'message' => '引擎不可达（' . $ENGINE_INTERNAL[$engine] . '）']]);
    }
    header('Content-Type: application/json');
    http_response_code($httpCode);
    echo $resp;
    exit;
}

/* ---------------- SSO：多服务器多数据库单点登录 ----------------
   🔒 P0-3 入口 fail-closed（掘其用 2026-10-27）—— **不再下发必然 404 的链接**
   原实现：恒返回 ok:true + sso_url=`<目标引擎>/api/v1/sso/login?ticket=…`，
   而该端点在**三引擎均未实现**（实测 8080 → 404、8082 → 404、8083 → 401）
   ⇒ assets/portal.js 会把跨引擎 iframe 指向死链（F7「看着能用的假能力」）。
   现实现：端点未就绪 ⇒ ok:false + code=SSO_NOT_READY，**响应体里不含 sso_url**。
   前端零改：portal.js:26 已有 `else { f.src = tab.url }` 兜底 ⇒ 自动直连引擎首页。
   恢复正常：另立卡补 /api/v1/sso/* 端点后，在 config/sso.php 打开 endpoint_ready。 */
if ($path === '/api/sso-ticket' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $engine = (string) ($_GET['engine'] ?? '');
    $url = (string) ($_GET['url'] ?? '/');
    require_once __DIR__ . '/../core/SsoService.php';
    if (!SsoService::loginEndpointReady($engine)) {
        json_out(['ok' => false, 'error' => ['code' => 'SSO_NOT_READY', 'message' => '单点登录未启用（目标引擎 SSO 登录端点未实现），已改为直连打开']]);
    }
    $result = SsoService::issueTicket($engine, $me['username'], $me['display'] ?? $me['username'], $me['role'] ?? '', $url);
    if ($result['ok']) {
        json_out(['ok' => true, 'sso_url' => $result['sso_url']]);
    }
    // 错误码由 SsoService 给出（SSO_NOT_READY / 未知引擎等），未标则沿用 SSO
    json_out(['ok' => false, 'error' => ['code' => $result['code'] ?? 'SSO', 'message' => $result['error'] ?? 'SSO失败']]);
}

if ($path === '/api/sso/engines') {
    require_once __DIR__ . '/../core/SsoService.php';
    $engines = SsoService::engines();
    $health = SsoService::healthCheck();
    // 🔐 安全：引擎密钥只用于服务端签名，前端 API 一律打码（不泄漏明文）
    foreach ($engines as &$e) { if (isset($e['secret'])) { $e['secret'] = '******'; } }
    unset($e);
    json_out(['ok' => true, 'engines' => $engines, 'health' => $health]);
}
