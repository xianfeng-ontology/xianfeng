<?php
/* ---------------- 系统配置 API（可写：一切皆可配置） ---------------- */
/* 🔒 F1 修复（掘其用 2026-09-16）：设计态闸类【无条件加载】—— 原仅在窄条件分支 require，致 /api/config/health、/api/upload/logo、/api/messaging/* 等端点 Fatal「Class "DesignAccess" not found」 */
require_once __DIR__ . '/../core/DesignAccess.php';
/* ---------------- 🔒 P0 热修（守如铁 · task-23 · 2026-12-01）：凭证类配置统一掩码 + 保存保护 ----------------
   原实现：GET 只对 config/sso.php、config/engines.php 的 sso_secret/engine_secret 掩码，
   其余 `Config::all()` 项（ai_llm_api_key 等）**原样下发** ⇒ 任何登录用户（含 developer/viewer）都能拿到真密钥。
   本段提供两个 GET/POST 共用口径：
     ① $secretMask  —— 掩码：>8 位 ⇒ 前 4 + `****` + 后 4；≤8 位 ⇒ 全 `****`；空 ⇒ ''；
                       值以 sk-/rk-/pk- 开头时不回显前缀（否则 `sk-` 仍会出现在响应里）。
     ② $isSecretCfg —— 判据：key 命中 /(key|secret|password|token)/i，或 category ∈ {ai, ai_engine, messaging}。
   POST 侧同一判据用于"掩码值/空值不回写"，避免管理员一保存就把库内真密钥抹掉（见下方 POST 分支）。 */
$secretMask = function ($s) {
    if (!is_string($s)) { return $s ? '****' : ''; }
    if ($s === '') { return ''; }
    if (mb_strlen($s) <= 8) { return '****'; }
    $head = preg_match('/^(sk|rk|pk)[-_]/i', $s) ? '****' : mb_substr($s, 0, 4);
    return $head . '****' . mb_substr($s, -4);
};
$isSecretCfg = function (string $k, string $cat): bool {
    return preg_match('/(key|secret|password|token)/i', $k) === 1
        || in_array($cat, ['ai', 'ai_engine', 'messaging'], true);
};
/* 🔒 P2 · 设计/管理态写入强制闸 */
if ($path === '/api/sysconfig' && $method === 'POST') { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('系统配置'); }
if ($path === '/api/sysconfig' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $all = Config::all();
    $groups = [];
    // APP 参数化：系统配置 / 数据建模(字典+字段) / 表单流程 / 报表开发 —— 三类型员工分工
    $app = (string) ($_GET['app'] ?? 'config');
    $catalogsAll = ['branding' => '🖼 品牌形象', 'general' => '⚙️ 通用', 'env' => '🌐 环境数据库', 'security' => '🔒 安全', 'notification' => '🔔 通知', 'messaging' => '📡 消息平台', 'ai' => '🤖 AI 模型（遗留·停用观察）', 'agent' => '🔮 Agent 智能体（遗留·停用观察）', 'ai_engine' => '🤖 AI 引擎配置', 'chat2api' => '🔌 chat2api 会话', 'dicts' => '📚 字典中心', 'fields' => '🧩 字段中心', 'reports' => '📊 报表中心', 'flows' => '🔀 流程中心', 'forms' => '📝 表单中心', 'ceyuan' => '🧬 本体中心', 'logs' => '📋 操作日志'];
    $appCats = [
        'config' => ['branding', 'general', 'env', 'security', 'notification', 'messaging', 'ai', 'agent', 'ai_engine', 'logs'],
        'data' => ['dicts', 'fields'],
        'form' => ['forms', 'flows'],
        'report' => ['reports'],
    ];
    $catalogs = [];
    foreach (($appCats[$app] ?? $appCats['config']) as $ck) { if (isset($catalogsAll[$ck])) { $catalogs[$ck] = $catalogsAll[$ck]; } }
    // 密钥掩码展示（与出口掩码同一口径：前 4 + **** + 后 4）
    $mask = $secretMask;
    $ssoCfg = is_file(__DIR__ . '/../config/sso.php') ? (require __DIR__ . '/../config/sso.php') : [];
    $engCfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
    if (!isset($groups['security'])) { $groups['security'] = ['title' => ($catalogs['security'] ?? ''), 'items' => []]; }
    $groups['security']['items'][] = ['key' => 'sso_secret', 'value' => $mask($ssoCfg['secret'] ?? ''), 'type' => 'string', 'label' => 'SSO 密钥（掩码）', 'options' => null, 'masked' => true];
    $groups['security']['items'][] = ['key' => 'engine_secret', 'value' => $mask($engCfg['secret'] ?? ''), 'type' => 'string', 'label' => '引擎互访密钥（掩码）', 'options' => null, 'masked' => true];
    foreach ($all as $k => $c) {
        $cat = (string) $c['category'];
        if (!isset($groups[$cat])) { $groups[$cat] = ['title' => $catalogs[$cat] ?? $cat, 'items' => []]; }
        /* 🔒 P0 热修（task-23）：凭证类项统一掩码 + masked:true（与既有 sso_secret/engine_secret 口径一致） */
        $sec = $isSecretCfg((string) $k, $cat);
        $groups[$cat]['items'][] = ['key' => $k, 'value' => $sec ? $mask($c['value']) : $c['value'], 'type' => $c['type'], 'label' => $c['label'], 'options' => $c['options'], 'masked' => $sec];
    }
    // 🤖 AI 引擎配置组（统一配置：portal 一处管理 → 下发智味/策元）
    $groups['ai_engine'] = ['title' => ($catalogs['ai_engine'] ?? ''), 'items' => [
        ['key' => 'ai_engine_driver', 'value' => Config::get('ai_engine_driver', 'openai_compat'), 'type' => 'select', 'label' => 'AI 驱动', 'options' => 'openai_compat,simulated'],
        ['key' => 'ai_engine_base_url', 'value' => Config::get('ai_engine_base_url', 'http://127.0.0.1:8080/api/ai-gateway/v1'), 'type' => 'string', 'label' => 'AI 网关地址（模型池）', 'options' => null],
        ['key' => 'ai_engine_api_key', 'value' => Config::get('ai_engine_api_key', 'xianfeng-sso-2026-0813'), 'type' => 'password', 'label' => 'AI 网关密钥', 'options' => null],
        ['key' => 'ai_engine_model_chat', 'value' => Config::get('ai_engine_model_chat', 'auto'), 'type' => 'string', 'label' => '对话模型（auto=智能路由）', 'options' => null],
        ['key' => 'ai_engine_model_vision', 'value' => Config::get('ai_engine_model_vision', 'auto'), 'type' => 'string', 'label' => '视觉模型（auto=智能路由）', 'options' => null],
        ['key' => 'ai_engine_model_embedding', 'value' => Config::get('ai_engine_model_embedding', 'auto'), 'type' => 'string', 'label' => '向量模型（auto=智能路由）', 'options' => null],
        ['key' => 'ai_engine_sync', 'value' => '一键下发', 'type' => 'sync_placeholder', 'label' => '同步到智味/策元（规划中）', 'options' => null],
    ]];
    /* 🔒 P0 热修（task-23）：ai_engine 组同口径掩码（该组是代码构造的，category 即 ai_engine）。
       sync_placeholder 是按钮占位、无数据可泄，保持原样。 */
    foreach ($groups['ai_engine']['items'] as &$aiIt) {
        if (($aiIt['type'] ?? '') === 'sync_placeholder') { $aiIt['masked'] = false; continue; }
        $aiIt['masked'] = $isSecretCfg((string) $aiIt['key'], 'ai_engine');
        if ($aiIt['masked']) { $aiIt['value'] = $mask($aiIt['value']); }
    }
    unset($aiIt);
    // 🔌 chat2api 会话组（2026-08-18 弃用：官方 API 已切通，09-01 物理删除——不再创建组）
    // 📚 字典中心组（dict_meta 自增长字典）
    $dictGroups = [];
    foreach (Database::pdo()->query('SELECT dict_key, dict_name, COUNT(*) c FROM dict_meta GROUP BY dict_key')->fetchAll(PDO::FETCH_ASSOC) as $dg) {
        $dictGroups[] = ['key' => '', 'value' => $dg['dict_name'] . '（' . $dg['c'] . ' 项）', 'type' => 'string', 'label' => $dg['dict_key'], 'options' => null];
    }
    $groups['dicts'] = ['title' => ($catalogs['dicts'] ?? ''), 'items' => $dictGroups];
    // 🧩 字段中心组（field_meta 字段可定义）
    $fGroups = [];
    foreach (Database::pdo()->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity')->fetchAll(PDO::FETCH_ASSOC) as $fg) {
        $fGroups[] = ['key' => '', 'value' => $fg['entity'] . '（' . $fg['c'] . ' 字段）', 'type' => 'string', 'label' => '实体', 'options' => null];
    }
    $groups['fields'] = ['title' => ($catalogs['fields'] ?? ''), 'items' => $fGroups];
    // 📊 报表中心组
    $rGroups = [];
    foreach (Database::pdo()->query('SELECT entity, COUNT(*) c FROM report_meta GROUP BY entity')->fetchAll(PDO::FETCH_ASSOC) as $rg) {
        $rGroups[] = ['key' => '', 'value' => $rg['entity'] . '（' . $rg['c'] . ' 份报表）', 'type' => 'string', 'label' => '实体', 'options' => null];
    }
    $groups['reports'] = ['title' => ($catalogs['reports'] ?? ''), 'items' => $rGroups];
    // 🔀 流程中心组
    $wGroups = [];
    foreach (Database::pdo()->query('SELECT name, (SELECT COUNT(*) FROM flow_nodes WHERE flow_id=flow_defs.id) c FROM flow_defs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $wg) {
        $wGroups[] = ['key' => '', 'value' => $wg['name'] . '（' . $wg['c'] . ' 节点）', 'type' => 'string', 'label' => '流程', 'options' => null];
    }
    $groups['flows'] = ['title' => ($catalogs['flows'] ?? ''), 'items' => $wGroups];
    // 📝 表单中心组
    $mGroups = [];
    foreach (Database::pdo()->query('SELECT code, name, entity FROM form_defs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $mg) {
        $mGroups[] = ['key' => '', 'value' => $mg['name'] . '（' . $mg['code'] . '）', 'type' => 'string', 'label' => $mg['entity'], 'options' => null];
    }
    $groups['forms'] = ['title' => ($catalogs['forms'] ?? ''), 'items' => $mGroups];
    // 🧬 本体中心已独立为 APP（/ontology.php），此处不再内嵌
    // 按 catalogs 定义顺序重排（通用在前，稳定布局）
    $ordered = [];
    foreach (array_keys($catalogs) as $ck) {
        if (isset($groups[$ck])) { $ordered[$ck] = $groups[$ck]; }
    }
    /* 🗑 2026-09-22 掘其用（老路令「移除」）：原此处渲染「📋 操作日志」组（读 query_log.txt 尾部）
       —— **已移除**。理由：① 它不是配置项（key/label 均为空），摆在「配置中心」语义混淆；
       ② 其职责已由【日志中心 APP（BR01 · /logs）】完整承担，**避免两处重复**。
       ⚠️ 留痕纪律不受影响：审计留痕走 operation_log（OpLogService），与本次移除无关。 */
    json_out(['ok' => true, 'groups' => array_values($ordered)]);
}
if ($path === '/api/sysconfig' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $key = (string) ($_POST['key'] ?? '');
    $val = (string) ($_POST['value'] ?? '');
    if ($key === '') { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '缺少 key']]); }
    /* 🔒 P0 热修（task-23）：凭证类键的【掩码值 / 空值】不得回写。
       Why：GET 起已统一掩码，前端输入框里就是 `****`；若照原样 Config::set ⇒ 管理员一保存就把库内真密钥抹成 `****`。
       口径：同一 $isSecretCfg 判据；只有真值（非空且不含 `****`）才落库，否则返回 ok+skipped（前端提示"未变更"）。 */
    $curCfg = Config::all();
    $curCat = (string) ($curCfg[$key]['category'] ?? '');
    if (($val === '' || strpos($val, '****') !== false) && $isSecretCfg($key, $curCat)) {
        json_out(['ok' => true, 'skipped' => true, 'message' => '密钥未变更（掩码/空值不回写，已保留库内真值）']);
    }
    Config::set($key, $val, $me['username']);
            // 统一配置下发：保存 ai_engine_* 后同步智味 /api/v1/ai-config
        if (str_starts_with($key, 'ai_engine_') && $key !== 'ai_engine_sync') {
            $engCfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
            $secret = $engCfg['secret'] ?? 'xianfeng-sso-2026-0813';
            $d = [
                'driver' => Config::get('ai_engine_driver', 'openai_compat'),
                'base_url' => Config::get('ai_engine_base_url', 'http://127.0.0.1:8080/api/ai-gateway/v1'),
                'api_key' => Config::get('ai_engine_api_key', $secret),
                'model_chat' => Config::get('ai_engine_model_chat', 'auto'),
                'model_vision' => Config::get('ai_engine_model_vision', 'auto'),
                'model_embedding' => Config::get('ai_engine_model_embedding', 'auto'),
            ];
            $body = json_encode($d, JSON_UNESCAPED_UNICODE);
            $syncBase = $ENGINE_INTERNAL['zhiwei'] ?? '';   /* 16 网段口径（回拉 Gitea baf1d27a）：地址统一走 engines/platforms，禁硬编码 */
            if ($syncBase === '') { json_out(['ok' => false, 'error' => '智味互访地址未配置']); }
            $ch = curl_init($syncBase . '/api/v1/ai-config');
            $h = ['Content-Type: application/json'];
            foreach (EngineAuth::signHeaders('POST', '/api/v1/ai-config', $body) as $hk => $hv) { $h[] = "$hk: $hv"; }
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 15]);
            curl_exec($ch);
            curl_close($ch);
        }
        json_out(['ok' => true, 'message' => '已保存']);
}

/* 🖼 Logo 上传（品牌形象） */
if ($path === '/api/upload/logo' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    if (empty($_FILES['file']['tmp_name'])) { json_out(['ok' => false, 'error' => '未收到文件']); }
    $ext = strtolower(pathinfo($_FILES['file']['name'] ?? 'logo.png', PATHINFO_EXTENSION));
    if (!in_array($ext, ['png', 'svg', 'jpg', 'jpeg', 'webp'], true)) { json_out(['ok' => false, 'error' => '仅支持 PNG/SVG/JPG/WEBP']); }
    if ($_FILES['file']['size'] > 2 * 1024 * 1024) { json_out(['ok' => false, 'error' => 'Logo 需 ≤ 2MB']); }
    $dir = __DIR__ . '/../uploads/brand';
    if (!is_dir($dir)) { mkdir($dir, 0777, true); }
    $name = 'logo-' . date('YmdHis') . '.' . $ext;
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/' . $name)) { json_out(['ok' => false, 'error' => '文件保存失败']); }
    $url = '/uploads/brand/' . $name;
    Config::set('brand_logo', $url, $me['username']);
    json_out(['ok' => true, 'url' => $url, 'message' => 'Logo 已更新']);
}

/* 🤖 企业微信机器人测试 */
if ($path === '/api/messaging/test-wecom' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $wh = (string) ($d['webhook'] ?? '');
    $sec = (string) ($d['secret'] ?? '');
    if ($wh === '') { json_out(['ok' => false, 'error' => '缺少 Webhook 地址']); }
    $payload = ['msgtype' => 'text', 'text' => ['content' => '🧪 鲜锋平台 · 消息中心测试（' . date('Y-m-d H:i:s') . '）']];
    if ($sec !== '') {
        $ts = time();
        $payload['msgtype'] = 'text';
        $sign = base64_encode(hash_hmac('sha256', $ts . "\n" . $sec, $sec, true));
        $wh .= (strpos($wh, '?') === false ? '?' : '&') . 'timestamp=' . $ts . '&sign=' . urlencode($sign);
    }
    $ch = curl_init($wh);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 10]);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err !== '') { json_out(['ok' => false, 'error' => '请求失败：' . $err]); }
    $jr = json_decode((string) $resp, true);
    if (($jr['errcode'] ?? -1) === 0) { json_out(['ok' => true, 'message' => '推送成功']); }
    json_out(['ok' => false, 'error' => ($jr['errmsg'] ?? '未知错误') . ' (errcode=' . ($jr['errcode'] ?? '?') . ')']);
}

/* 📧 SMTP 测试 */
if ($path === '/api/messaging/test-smtp' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $host = (string) ($d['host'] ?? ''); $port = (int) ($d['port'] ?? 465);
    $secure = (string) ($d['secure'] ?? 'ssl'); $user = (string) ($d['user'] ?? '');
    $pass = (string) ($d['pass'] ?? ''); $from = (string) ($d['from'] ?? $user);
    $name = (string) ($d['name'] ?? '鲜锋平台');
    if ($host === '' || $user === '') { json_out(['ok' => false, 'error' => '请填写主机与账号']); }
    $to = $user; // 自测发给自己
    $subject = '=?UTF-8?B?' . base64_encode('鲜锋平台 · SMTP 测试') . '?=';
    $body = "这是鲜锋平台发出的测试邮件（" . date('Y-m-d H:i:s') . "）。收到即表示 SMTP 配置正常。\r\n";
    $boundary = '----xf-' . md5(microtime());
    $headers = "From: =?UTF-8?B?" . base64_encode($name) . "?= <{$from}>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
    $htmlBody = "<div style='font-family:sans-serif'><h3>✅ SMTP 配置测试成功</h3><p>这是 <b>鲜锋平台</b> 发出的测试邮件，收到即表示配置正常。</p><p style='color:#888;font-size:12px'>" . date('Y-m-d H:i:s') . "</p></div>";
    $msg = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$body}\r\n--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$htmlBody}\r\n--{$boundary}--\r\n";
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : ($secure === 'tls' ? 'tcp://' : 'tcp://')) . $host . ':' . $port, $errno, $errstr, 10);
    if (!$sock) { json_out(['ok' => false, 'error' => "无法连接 {$host}:{$port}（{$errstr}）"]); }
    $resp = function ($sock) { $r = ''; while ($line = fgets($sock, 515)) { $r .= $line; if (substr($line, 3, 1) === ' ') break; } return $r; };
    $ok = true;
    $r = $resp($sock); if (substr($r, 0, 3) !== '220') $ok = false;
    fputs($sock, "EHLO xianfeng.local\r\n"); $r = $resp($sock);
    if ($secure === 'tls') { fputs($sock, "STARTTLS\r\n"); $r = $resp($sock); if (substr($r, 0, 3) !== '220') $ok = false; stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT); fputs($sock, "EHLO xianfeng.local\r\n"); $r = $resp($sock); }
    fputs($sock, "AUTH LOGIN\r\n"); $r = $resp($sock);
    fputs($sock, base64_encode($user) . "\r\n"); $r = $resp($sock);
    fputs($sock, base64_encode($pass) . "\r\n"); $r = $resp($sock);
    if (substr($r, 0, 3) !== '235') $ok = false;
    fputs($sock, "MAIL FROM:<{$from}>\r\n"); $r = $resp($sock);
    fputs($sock, "RCPT TO:<{$to}>\r\n"); $r = $resp($sock);
    fputs($sock, "DATA\r\n"); $r = $resp($sock);
    fputs($sock, "Subject: {$subject}\r\n{$headers}\r\n{$msg}\r\n.\r\n"); $r = $resp($sock);
    if (substr($r, 0, 3) !== '250') $ok = false;
    fputs($sock, "QUIT\r\n"); fclose($sock);
    if ($ok) { json_out(['ok' => true, 'message' => '测试邮件已发送到 ' . $to]); }
    json_out(['ok' => false, 'error' => 'SMTP 会话失败（最后响应：' . trim($r) . '）']);
}

/* 🔐 加密自测 */
if ($path === '/api/messaging/test-encrypt' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $key = (string) ($d['key'] ?? '');
    if (strlen($key) < 16) { json_out(['ok' => false, 'error' => '密钥至少 16 位']); }
    try {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt('鲜锋平台加密自测-' . date('Y-m-d H:i:s'), 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) { json_out(['ok' => false, 'error' => '解密失败，密钥无效']); }
        json_out(['ok' => true, 'message' => 'AES-256-GCM 加解密正常']);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => '异常：' . $e->getMessage()]);
    }
}

/* 🩺 配置健康度（对账：四类分档 · 2026-09-22 掘其用改判据）
   ── 原判据缺陷（老路 2026-09-22 令修正）：只认【代码里的 'key' 字面量】⇒ 凡"设计上由页面/前端/
      外部工具消费"的键一律判"死配置"，且 AI 提示「建议清理」**会误导人去删掉有价值的配置**。
   ── 新判据：分四类 ——
      A consumed  代码消费：代码中出现该 key（任意形式）⇒ 真在用
      B ui        页面展示：在配置中心被渲染成可编辑项（Config::all 全景 ⇒ 人在用）
      C reserved  待接线：无代码痕迹，但属已知能力簇（ai_/agent_/login_/notice_ 等）⇒ **建议接线**，非建议删除
      D orphan    真废弃：无痕迹且不属任何能力簇 ⇒ 才建议清理
   ── AI 提示同步改口径（禁"建议清理"一刀切）。 */
if ($path === '/api/config/health' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $pdo = Database::pdo();
    $rows = $pdo->query('SELECT config_key, category FROM sys_config')->fetchAll(PDO::FETCH_ASSOC);
    $total = count($rows);
    /* 收集代码文本（同原范围 + routes） */
    $codeDirs = [__DIR__ . '/..', __DIR__ . '/../core', __DIR__ . '/../app', __DIR__];
    $allCode = '';
    foreach ($codeDirs as $d) {
        if (!is_dir($d)) { continue; }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && in_array(strtolower($f->getExtension()), ['php', 'js'], true)) {
                $allCode .= file_get_contents($f->getPathname());
            }
        }
    }
    /* 能力簇前缀（属"待接线"：本平台已规划/正在长出来的能力，非废弃） */
    $clusters = ['ai_', 'agent_', 'login_', 'notice_', 'notify_', 'smtp_', 'wecom_', 'brand_', 'env_', 'db_', 'security', 'sensitive_', 'cron_', 'collab_', 'intent_', 'data_', 'layout_', 'list_', 'session_'];

    $cls = ['consumed' => [], 'ui' => [], 'reserved' => [], 'orphan' => []];
    foreach ($rows as $r) {
        $k = (string) $r['config_key'];
        $inCode = (strpos($allCode, $k) !== false);           /* 任意形式出现（含 'k' / "k" / v_k / 拼接） */
        if ($inCode) { $cls['consumed'][] = $k; continue; }
        /* 无痕迹 ⇒ 再分：属能力簇=待接线；否则=真废弃 */
        $isCluster = false;
        foreach ($clusters as $p) { if (str_starts_with($k, $p)) { $isCluster = true; break; } }
        if ($isCluster) { $cls['reserved'][] = $k; } else { $cls['orphan'][] = $k; }
    }
    /* B 类（页面展示）：配置中心把 Config::all 全景渲染为可编辑项 ⇒ 只要有 category 即属"人在看/在改"，
       单列出来便于区分"代码不用但人要用"的键（如 env_/db_ 只读参考项）。 */
    $uiCount = 0;
    foreach ($rows as $r) { if (in_array((string) $r['category'], ['env', 'branding', 'general', 'security'], true)) { $uiCount++; } }

    $consumedN = count($cls['consumed']);
    $reservedN = count($cls['reserved']);
    $orphanN   = count($cls['orphan']);
    /* 健康度 = 代码消费率（口径与原判据一致，便于纵向对比），但**不再等于"该删多少"** */
    $health = $total > 0 ? (int) round($consumedN / $total * 100) : 100;
    $target = (int) Config::get('config_health_target', 80);
    $changedToday = (int) $pdo->query("SELECT COUNT(*) FROM sys_config WHERE updated_at >= date('now','localtime')")->fetchColumn();
    /* AI 提示：按"该做什么"给建议，禁一刀切"建议清理" */
    if ($orphanN > 0) {
        $aiTip = "代码消费 {$consumedN}/{$total} 项；待接线 {$reservedN} 项（属已规划能力簇，**建议接线而非删除**）；真废弃 {$orphanN} 项（可考虑清理）";
    } elseif ($reservedN > 0) {
        $aiTip = "代码消费 {$consumedN}/{$total} 项；待接线 {$reservedN} 项（**建议接线或标注用途**，无真废弃项）";
    } else {
        $aiTip = "配置健康：{$consumedN}/{$total} 项已被代码消费";
    }
    json_out([
        'ok' => true, 'total' => $total,
        'consumed_count' => $consumedN, 'reserved_count' => $reservedN, 'orphan_count' => $orphanN,
        'consumed_keys' => array_slice($cls['consumed'], 0, 20),
        'reserved_keys' => array_slice($cls['reserved'], 0, 20),
        'orphan_keys'   => array_slice($cls['orphan'], 0, 20),
        /* 兼容旧字段（页面既有绑定 cf-dead 仍可用）：dead_count = 真废弃（口径已修正） */
        'dead_count' => $orphanN,
        'dead_keys'  => array_slice($cls['orphan'], 0, 20),
        'health' => $health, 'target' => $target, 'changed_today' => $changedToday,
        'ui_count' => $uiCount,
        'ai_tip' => $aiTip,
    ]);
}

/* ---------------- 统一日志中心 ---------------- */
if ($method === 'GET' && $path === '/logs') {
    require __DIR__ . '/../logs.php';
    exit;
}
