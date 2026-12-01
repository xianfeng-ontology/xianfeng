<?php
/* ---------------- 系统配置中心（管理员：聚合各配置文件，只读展示+修改指引） ---------------- */
if ($path === '/api/config' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $mask = fn ($s) => is_string($s) && $s !== '' ? mb_substr($s, 0, 4) . '****' . mb_substr($s, -4) : ($s ?: '');
    $cfg = ['groups' => []];

    // ① 三平台环境（platforms.ini）
    $items = [];
    $pcfg = is_file('D:/wnmp/config/platforms.ini') ? parse_ini_file('D:/wnmp/config/platforms.ini', true) : [];
    $items[] = ['name' => '全局协议', 'value' => $pcfg['global']['protocol'] ?? 'http', 'file' => 'D:/wnmp/config/platforms.ini', 'note' => 'http 稳定；https 需证书（见 spec 20）'];
    foreach (['xianfeng' => '工作台·鲜锋', 'ceyuan' => '本体·策元', 'zhiwei' => '研发·智味', 'zhushi' => '数仓·铸实'] as $k => $label) {
        if (isset($pcfg[$k])) {
            $items[] = ['name' => "{$label}（{$k}）", 'value' => "{$pcfg[$k]['host']}:{$pcfg[$k]['http_port']}" . (($pcfg[$k]['https_port'] ?? 0) ? " (https:{$pcfg[$k]['https_port']})" : ''), 'file' => 'D:/wnmp/config/platforms.ini', 'note' => '独立部署改 host 即可'];
        }
    }
    $cfg['groups'][] = ['title' => '🌐 三平台环境（platforms.ini）', 'items' => $items, 'tip' => '换部署/换协议只改这一个文件，不碰代码'];

    // ② AI 引擎（智味 ai.php）
    $items = [];
    $ai = [];
    $aiFile = 'D:/wnmp/WWW/xianfeng/config/ai.php';
    if (is_file($aiFile)) {
        $ai = require $aiFile;
    }
    $items[] = ['name' => 'AI 驱动', 'value' => $ai['driver'] ?? 'simulated', 'file' => $aiFile, 'note' => 'simulated=模拟（现）；openai_compat=接真 LLM（改 env XF_AI_DRIVER）'];
    $items[] = ['name' => 'LLM 端点', 'value' => $ai['base_url'] ?? '', 'file' => $aiFile, 'note' => 'OpenAI 兼容端点（如 Ollama/DeepSeek/通义）'];
    $items[] = ['name' => 'API Key', 'value' => $mask($ai['api_key'] ?? ''), 'file' => $aiFile, 'note' => 'env XF_AI_API_KEY 覆盖'];
    if (isset($ai['model'])) {
        $items[] = ['name' => '模型', 'value' => is_array($ai['model']) ? implode(', ', array_keys($ai['model'])) : $ai['model'], 'file' => $aiFile];
    }
    $cfg['groups'][] = ['title' => '🤖 AI 引擎（智味 config/ai.php）', 'items' => $items, 'tip' => '真 LLM 接入点：改 driver=openai_compat + 端点 + key（spec 07）'];

    // ③ 视觉识别
    $items = [];
    $visFile = 'D:/wnmp/WWW/xianfeng/config/ai.php';
    $vis = $ai;
    $items[] = ['name' => '视觉模式', 'value' => $vis['vision_mode'] ?? ($vis['mode'] ?? 'mock'), 'file' => $visFile, 'note' => 'llm=真识别（需 ModelScope key）/ mock=模拟'];
    $items[] = ['name' => '视觉 Key', 'value' => $mask($vis['vision_key'] ?? ($vis['modelscope_key'] ?? '')), 'file' => $visFile, 'note' => 'ModelScope 视觉识别 key'];
    $cfg['groups'][] = ['title' => '📷 视觉识别（拍照录入）', 'items' => $items];

    // ④ SSO + 引擎互访
    $items = [];
    $ssoFile = 'D:/wnmp/WWW/xianfeng/config/sso.php';
    $sso = is_file($ssoFile) ? (require $ssoFile) : [];
    $items[] = ['name' => 'SSO 单点登录', 'value' => !empty($sso['enabled']) ? '已启用' : '停用', 'file' => $ssoFile, 'note' => 'portal 与三平台统一登录'];
    $items[] = ['name' => 'SSO 密钥', 'value' => $mask($sso['secret'] ?? ''), 'file' => $ssoFile, 'note' => '与引擎互访密钥同源'];
    $engFile = 'D:/wnmp/WWW/xianfeng/config/engines.php';
    $eng = is_file($engFile) ? (require $engFile) : [];
    $items[] = ['name' => '引擎互访密钥', 'value' => $mask($eng['secret'] ?? ($eng['engines']['secret'] ?? '')), 'file' => $engFile, 'note' => 'env XF_ENGINE_SECRET 覆盖；三平台必须一致'];
    $cfg['groups'][] = ['title' => '🔐 安全与 SSO', 'items' => $items, 'tip' => '密钥三平台一致；改后需重启 php-cgi（restart.bat）'];

    // ⑤ 数据库
    $items = [
        ['name' => '研发库（智味）', 'value' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db', 'file' => '-', 'note' => '研发数据'],
        ['name' => '本体库（策元）', 'value' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db', 'file' => '-', 'note' => '经营数据'],
        ['name' => '工作台库（鲜锋）', 'value' => 'D:/wnmp/WWW/xianfeng/data/xianfeng.db', 'file' => '-', 'note' => '磁贴/消息/报表/血缘'],
    ];
    $cfg['groups'][] = ['title' => '🗄️ 数据库', 'items' => $items];

    // ⑥ PHP 运行时
    $items = [
        ['name' => '会话目录', 'value' => ini_get('session.save_path') ?: '(默认 temp)', 'file' => 'D:/wnmp/PHP/php.ini', 'note' => '已显式指定（SSO 依赖）'],
        ['name' => '请求超时', 'value' => ini_get('max_execution_time') . 's', 'file' => 'D:/wnmp/PHP/php.ini', 'note' => '短超时防 worker 挂死'],
        ['name' => 'PHP-FPM', 'value' => 'xxfpm × 10 worker (:9000)', 'file' => 'D:/wnmp/scripts/start-php.bat', 'note' => 'worker 自动重建'],
    ];
    $cfg['groups'][] = ['title' => '⚙️ PHP 运行时', 'items' => $items];

    json_out(['ok' => true, 'cfg' => $cfg]);
}

/* ---------------- 工作台本地只读查询（/sql 面板 portal 库，仅管理员） P0-2：非 admin 拒 + PRAGMA 一律拒 ---------------- */
if ($path === '/api/sql/local' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'ADMIN_REQUIRED', 'message' => '仅管理员可用 SQL 面板']]);
    }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $sql = trim((string) ($in['sql'] ?? ''));
    $clean = preg_replace('#/\*.*?\*/#s', ' ', $sql);
    $clean = preg_replace('#--[^\n]*#', ' ', $clean);
    $head = strtoupper(trim((string) preg_split('#\s+#', $clean, 2)[0]));
    if (!in_array($head, ['SELECT', 'WITH'], true)) {
        json_out(['ok' => false, 'error' => ['code' => 'READONLY', 'message' => '工作台仅允许 SELECT/WITH 只读查询']]);
    }
    if (substr_count($clean, ';') > 1) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '仅单语句']]); }
    if ($head === 'SELECT' && !preg_match('#\bLIMIT\b#i', $clean)) { $clean .= ' LIMIT 500'; }
    try {
        $st = db()->query($clean);
        $cols = []; $rows = [];
        foreach ($st as $i => $r) { if ($i === 0) { $cols = array_keys($r); } if ($i >= 500) { break; } $rows[] = array_values($r); }
        json_out(['ok' => true, 'columns' => $cols, 'rows' => $rows, 'count' => count($rows)]);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => ['code' => 'SQL', 'message' => $e->getMessage()]]);
    }
}
