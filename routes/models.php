<?php
/* ---------------- 模型供应商映射（添加模型弹窗用） ---------------- */
if ($path === '/api/suppliers' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $sup = [
        ['name' => 'Agnes AI 国际', 'base' => 'https://apihub.agnes-ai.com/v1'],
        ['name' => 'Agnes AI 中国', 'base' => 'https://api.agnes-ai.cn/v1'],
        ['name' => 'DeepSeek', 'base' => 'https://api.deepseek.com/v1'],
        ['name' => '百智云', 'base' => 'https://model-square.app.baizhi.cloud/v1'],
        ['name' => '魔搭 ModelScope', 'base' => 'https://api-inference.modelscope.cn/v1'],
        ['name' => 'Ollama（本地）', 'base' => 'http://127.0.0.1:11434/v1'],
        ['name' => 'OpenAI', 'base' => 'https://api.openai.com/v1'],
        ['name' => '智谱', 'base' => 'https://open.bigmodel.cn/api/paas/v4'],
        ['name' => '阿里云百炼', 'base' => 'https://dashscope.aliyuncs.com/compatible-mode/v1'],
        ['name' => '腾讯混元', 'base' => 'https://api.hunyuan.cloud.tencent.com/v1'],
        ['name' => '火山引擎', 'base' => 'https://ark.cn-beijing.volces.com/api/v3'],
        ['name' => '硅基流动', 'base' => 'https://api.siliconflow.cn/v1'],
        ['name' => '月之暗面 Kimi', 'base' => 'https://api.moonshot.cn/v1'],
        ['name' => 'Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai'],
        ['name' => '零一万物', 'base' => 'https://api.lingyiwanwu.com/v1'],
        ['name' => '百度千帆', 'base' => 'https://qianfan.baidubce.com/v2'],
        ['name' => '无问芯穹', 'base' => 'https://api.infini-ai.com/maas/v1'],
        ['name' => '302.AI', 'base' => 'https://api.302.ai/v1'],
        ['name' => '英伟达 NIM', 'base' => 'https://integrate.api.nvidia.com/v1'],
        ['name' => 'Fireworks', 'base' => 'https://api.fireworks.ai/inference/v1'],
        ['name' => 'Azure OpenAI', 'base' => 'https://<资源名>.openai.azure.com/openai/v1'],
        ['name' => '七牛云', 'base' => 'https://api-llm.qiniu.com/v1'],
        ['name' => 'Xinference', 'base' => 'http://127.0.0.1:9997/v1'],
        ['name' => 'GPUStack', 'base' => 'http://127.0.0.1:8089/v1'],
        ['name' => '其他（自定义）', 'base' => ''],
    ];
    json_out(['ok' => true, 'suppliers' => $sup]);
}

/* ---------------- 模型池 API（多模型 · 测试 · 启用 · 路由） ---------------- */
if ($path === '/api/models' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* ---------------- 🔒 P0 热修（守如铁 · task-23 · 2026-12-01）：api_key 禁止明文下发 ----------------
       原实现：`json_out(ModelRouter::pool())` ⇒ `SELECT *` 的 api_key 列原样回传，任何登录用户都能拿到模型密钥。
       修法（最小手术）：**不动 ModelRouter::pool()**（内部调模型要用真 key），只在【出口】逐行掩码：
         · 长度 > 8 ⇒ 前 4 + `****` + 后 4；长度 ≤ 8 ⇒ 全部 `****`；空 ⇒ `''`；
         · 值以已知凭证前缀（sk-/rk-/pk-）开头时不回显前缀（否则 `sk-` 仍会出现在响应里）；
         · 另给 `api_key_set` 布尔，供前端显示"已配置"而无需任何真 key。
       配套：POST action=update 的保存保护见下方（掩码值/空值不回写）。 */
    $maskKey = function ($s): string {
        if (!is_string($s)) { return $s ? '****' : ''; }
        if ($s === '') { return ''; }
        if (mb_strlen($s) <= 8) { return '****'; }
        $head = preg_match('/^(sk|rk|pk)[-_]/i', $s) ? '****' : mb_substr($s, 0, 4);
        return $head . '****' . mb_substr($s, -4);
    };
    $poolOut = [];
    foreach (ModelRouter::pool() as $row) {
        $k = (string) ($row['api_key'] ?? '');
        $row['api_key_set'] = $k !== '';
        $row['api_key'] = $maskKey($k);
        $poolOut[] = $row;
    }
    json_out(['ok' => true, 'pool' => $poolOut]);
}
if ($path === '/api/models' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($raw['action'] ?? '');
    $id = (int) ($raw['id'] ?? 0);
    if ($action === 'add') { json_out(ModelRouter::add($raw)); }
    if ($action === 'test') { json_out(ModelRouter::test($id)); }
    if ($action === 'toggle') { json_out(ModelRouter::toggle($id)); }
    if ($action === 'delete') { ModelRouter::remove($id); json_out(['ok' => true]); }
    if ($action === 'update') {
        /* 🔒 P0 热修（task-23）：前端 GET 拿到的是掩码 ⇒ **掩码值 / 空值不得覆盖库内真 key**
           （否则管理员在模型弹窗里一保存，就把密钥抹成 `****`）。只有真 key（非空且不含 ****）才允许改写。 */
        if (array_key_exists('api_key', $raw)) {
            $ak = (string) $raw['api_key'];
            if ($ak === '' || strpos($ak, '****') !== false) { unset($raw['api_key']); }
        }
        json_out(ModelRouter::update($id, $raw));
    }
    if ($action === 'autoconfig') { json_out(ModelRouter::autoConfig()); }
    if ($action === 'discover') { json_out(ModelRouter::autoDiscover()); }
    if ($action === 'route') {
        $m = ModelRouter::route((string) ($raw['mtype'] ?? 'llm'), (string) ($raw['task'] ?? ''), (int) ($raw['len'] ?? 0));
        json_out(['ok' => $m !== null, 'model' => $m]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------------- 智能体执行引擎（按配置取模型/提示词/经验 → 干活 → 自动沉淀） ---------------- */
if ($path === '/api/agent/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me && !EngineAuth::verify($method, $path, file_get_contents('php://input'), getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    @ini_set('max_execution_time', '200');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = (string) ($d['agent'] ?? '');
    $message = (string) ($d['message'] ?? '');
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM agent_defs WHERE code=? AND enabled=1');
    $st->execute([$code]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) { json_out(['ok' => false, 'error' => '智能体不存在或未启用: ' . $code]); }
    if (trim($message) === '') { json_out(['ok' => false, 'error' => '消息为空']); }

    // 1) 组装消息：系统提示词（智能体人设）
    $messages = [];
    if (!empty($a['prompt'])) { $messages[] = ['role' => 'system', 'content' => $a['prompt']]; }
    $messages[] = ['role' => 'user', 'content' => $message];

    // 2) 经验检索增强（RAG）：智能体学习开关 learn_reference
    if ((int) ($a['learn_reference'] ?? 1) === 1) {
        $ev = ModelRouter::route('embedding', '', 0);
        $qvec = $ev ? ModelRouter::embed($ev, $message) : null;
        if ($qvec) {
            $es = $pdo->prepare('SELECT scene,output,weight FROM agent_experiences WHERE agent_key=? ORDER BY id DESC LIMIT 200');
            $es->execute([$code]);
            $scored = [];
            foreach ($es->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $score = (float) $r['weight'] * 0.5;
                if (mb_strpos($message, $r['scene']) !== false) { $score += 0.5; }
                $scored[] = ['scene' => $r['scene'], 'output' => $r['output'], 'score' => $score];
            }
            usort($scored, fn ($x, $y) => $y['score'] <=> $x['score']);
            $top = array_slice($scored, 0, 3);
            if ($top) {
                $ctx = "\n\n【历史经验参考（来自该智能体过往任务）】\n" . implode("\n", array_map(fn ($e) => '- ' . $e['scene'] . ': ' . $e['output'], $top));
                $messages[0]['content'] .= $ctx;
            }
        }
    }

    // 3) 选模型（智能体 tier 偏好 → 模型池路由）
    $preferTier = in_array($a['tier'] ?? '', ['lite', 'standard', 'pro'], true) ? $a['tier'] : '';
    $model = ModelRouter::route('llm', $message, mb_strlen($message), $preferTier);
    if (!$model) { json_out(['ok' => false, 'error' => '模型池无可用 LLM']); }

    // 4) 调用模型（降级重试同类型）
    $cands = array_values(array_filter(ModelRouter::pool('llm'), fn ($m) => (int) ($m['enabled'] ?? 0) === 1 && $m['status'] === 'passed'));
    usort($cands, fn ($x, $y) => ($y['last_ok'] ?? '') <=> ($x['last_ok'] ?? '') ?: (((int) $x['latency_ms']) <=> ((int) $y['latency_ms'])));
    $answer = null; $used = null;
    foreach (array_slice($cands, 0, 10) as $cand) {
        $answer = ModelRouter::ask($cand, $messages, ['temperature' => (float) ($a['temperature'] ?? 0.7), 'max_tokens' => (int) ($a['max_tokens'] ?? 4096)]);
        if ($answer !== null) { $used = $cand; break; }
    }
    if ($answer === null) { json_out(['ok' => false, 'error' => '模型池全部无响应']); }

    // 5) 自动沉淀经验（智能体学习开关 learn_enabled）
    $expId = 0;
    if ((int) ($a['learn_enabled'] ?? 1) === 1) {
        $vec = null;
        $ev = ModelRouter::route('embedding', '', 0);
        if ($ev) { $vec = ModelRouter::embed($ev, $message); }
        $pdo->prepare('INSERT INTO agent_experiences (agent_key,scene,input_summary,output,feedback,weight,tags,embedding,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$code, mb_substr($message, 0, 200), $message, $answer, 'accepted', 1.0, (string) ($a['knowledge_domain'] ?: $a['domain']), $vec ? json_encode($vec) : '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $expId = (int) $pdo->lastInsertId();
    }

    json_out(['ok' => true, 'answer' => $answer, 'agent' => $code, 'name' => $a['name'], 'model' => $used['name'], 'exp_id' => $expId, 'learned' => $expId > 0]);
}

/* ==================== 📊 T1 · AI 用量摘要（只读 · admin） ====================
   归属：凝百川 2026-12-01 · task-9「度量地基」。
   契约：
     · **只读** —— 本端点只 SELECT：不建表、不写行、不 checkpoint（GET 无副作用铁律）；
       台账表不存在 ⇒ 返回空摘要（不报错、不偷偷建表）。
     · 鉴权复用既有 isAdmin()（不新造判定）。
     · 100% prepared statement：所有条件走 ? 占位；ORDER BY 用两段**常量字面量** SQL 二选一，
       不做任何字符串拼接（含枚举/排序键）。
     · 口径如实：token 只统计上游真返回 usage 的行（coverage 报覆盖率）；
       单价未配置 ⇒ cost 记 null 而非 0（0 会被误读成"免费"）。 */
if ($path === '/api/ai/usage/summary' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }

    $days = (int) ($_GET['days'] ?? 7);
    if ($days < 1) { $days = 1; }
    if ($days > 90) { $days = 90; }
    $since = date('Y-m-d H:i:s', time() - $days * 86400);
    $engine = basename(dirname(__DIR__));

    /* 分位：只对**成功且有耗时**的行算 p50/p95（失败行耗时被超时主导，混入会失真） */
    $pct = function (array $sorted, float $p) {
        $n = count($sorted);
        if ($n === 0) { return null; }
        $i = (int) ceil($p / 100 * $n) - 1;
        if ($i < 0) { $i = 0; }
        if ($i > $n - 1) { $i = $n - 1; }
        return (int) $sorted[$i];
    };

    $pdo = Database::pdo();
    $has = false;
    try {
        if (strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql') {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public' AND table_name='ai_usage'");
        } else {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='ai_usage'");
        }
        $chk->execute();
        $has = (int) $chk->fetchColumn() > 0;
    } catch (Throwable $e) {
        $has = false;
    }

    if (!$has) {
        json_out([
            'ok' => true, 'engine' => $engine, 'days' => $days, 'since' => $since,
            'window' => ['calls' => 0, 'ok' => 0, 'fail' => 0, 'success_rate' => null],
            'latency_ms' => ['p50' => null, 'p95' => null, 'avg' => null, 'max' => null, 'basis' => 'ok_only'],
            'tokens' => ['in' => 0, 'out' => 0, 'total' => 0, 'rows_with_usage' => 0, 'coverage' => null],
            'cost' => ['est_cny' => null, 'rows_with_cost' => 0, 'price_configured' => false],
            'by_model' => [], 'by_scene' => [], 'by_day' => [], 'top10' => [],
            'rank_basis' => 'tokens', 'errors' => [],
            'note' => 'ai_usage 表尚未建立 —— 还没有任何 AI 调用被记账',
        ]);
    }

    /* ① 窗口总量 */
    $st = $pdo->prepare('SELECT COUNT(*) AS calls, COALESCE(SUM(CASE WHEN ok = 1 THEN 1 ELSE 0 END), 0) AS ok_calls
        FROM ai_usage WHERE created_at >= ?');
    $st->execute([$since]);
    $w = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $calls = (int) ($w['calls'] ?? 0);
    $okCalls = (int) ($w['ok_calls'] ?? 0);

    /* ② 时延（仅成功行） */
    $st = $pdo->prepare('SELECT latency_ms FROM ai_usage WHERE created_at >= ? AND ok = 1 AND latency_ms > 0 ORDER BY latency_ms');
    $st->execute([$since]);
    $lat = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $latN = count($lat);
    $latAvg = $latN > 0 ? (int) round(array_sum($lat) / $latN) : null;
    $latMax = $latN > 0 ? (int) $lat[$latN - 1] : null;

    /* ③ token（只统计上游真给了 usage 的行） */
    $st = $pdo->prepare('SELECT COALESCE(SUM(tokens_in), 0) AS tin, COALESCE(SUM(tokens_out), 0) AS tout,
        COUNT(tokens_in) AS nin, COUNT(tokens_out) AS nout, COUNT(*) AS n
        FROM ai_usage WHERE created_at >= ?');
    $st->execute([$since]);
    $tk = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $tin = (int) ($tk['tin'] ?? 0);
    $tout = (int) ($tk['tout'] ?? 0);
    $withUsage = max((int) ($tk['nin'] ?? 0), (int) ($tk['nout'] ?? 0));

    /* ④ 成本（单价未配置 ⇒ 全 NULL） */
    $st = $pdo->prepare('SELECT COALESCE(SUM(cost_est), 0) AS c, COUNT(cost_est) AS nc FROM ai_usage WHERE created_at >= ?');
    $st->execute([$since]);
    $cs = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $costRows = (int) ($cs['nc'] ?? 0);

    $priceConfigured = false;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM sys_config WHERE config_key = 'ai_price_map' OR config_key LIKE 'ai_price%'");
        $st->execute();
        $priceConfigured = (int) $st->fetchColumn() > 0;
    } catch (Throwable $e) {
        $priceConfigured = false;
    }

    /* ⑤ 按模型 / 场景 / 天 */
    $st = $pdo->prepare('SELECT model, mtype, COUNT(*) AS calls,
            COALESCE(SUM(CASE WHEN ok = 1 THEN 1 ELSE 0 END), 0) AS ok_calls,
            COALESCE(SUM(COALESCE(tokens_in, 0) + COALESCE(tokens_out, 0)), 0) AS tokens,
            COALESCE(SUM(COALESCE(cost_est, 0)), 0) AS cost_est
        FROM ai_usage WHERE created_at >= ? GROUP BY model, mtype ORDER BY calls DESC, tokens DESC LIMIT 20');
    $st->execute([$since]);
    $byModel = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare('SELECT scene, COUNT(*) AS calls,
            COALESCE(SUM(COALESCE(tokens_in, 0) + COALESCE(tokens_out, 0)), 0) AS tokens
        FROM ai_usage WHERE created_at >= ? GROUP BY scene ORDER BY calls DESC LIMIT 20');
    $st->execute([$since]);
    $byScene = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("SELECT substr(created_at, 1, 10) AS day, COUNT(*) AS calls,
            COALESCE(SUM(CASE WHEN ok = 0 THEN 1 ELSE 0 END), 0) AS fail,
            COALESCE(SUM(COALESCE(tokens_in, 0) + COALESCE(tokens_out, 0)), 0) AS tokens
        FROM ai_usage WHERE created_at >= ? GROUP BY day ORDER BY day DESC LIMIT 90");
    $st->execute([$since]);
    $byDay = $st->fetchAll(PDO::FETCH_ASSOC);

    /* ⑥ Top10「最贵」：有价才有"贵"，无价则按 token 排序并在 rank_basis 里如实标注 */
    $useCost = $costRows > 0;
    $topSql = $useCost
        ? 'SELECT CASE WHEN agent_code <> \'\' THEN agent_code ELSE route END AS agent, COUNT(*) AS calls,
                COALESCE(SUM(COALESCE(tokens_in, 0) + COALESCE(tokens_out, 0)), 0) AS tokens,
                COALESCE(SUM(COALESCE(cost_est, 0)), 0) AS cost_est
            FROM ai_usage WHERE created_at >= ? GROUP BY agent ORDER BY cost_est DESC, tokens DESC LIMIT 10'
        : 'SELECT CASE WHEN agent_code <> \'\' THEN agent_code ELSE route END AS agent, COUNT(*) AS calls,
                COALESCE(SUM(COALESCE(tokens_in, 0) + COALESCE(tokens_out, 0)), 0) AS tokens,
                COALESCE(SUM(COALESCE(cost_est, 0)), 0) AS cost_est
            FROM ai_usage WHERE created_at >= ? GROUP BY agent ORDER BY tokens DESC, calls DESC LIMIT 10';
    $st = $pdo->prepare($topSql);
    $st->execute([$since]);
    $top10 = $st->fetchAll(PDO::FETCH_ASSOC);

    /* ⑦ 失败原因分布 */
    $st = $pdo->prepare('SELECT error_code, COUNT(*) AS n FROM ai_usage WHERE created_at >= ? AND ok = 0 GROUP BY error_code ORDER BY n DESC LIMIT 10');
    $st->execute([$since]);
    $errors = $st->fetchAll(PDO::FETCH_ASSOC);

    json_out([
        'ok' => true,
        'engine' => $engine,
        'days' => $days,
        'since' => $since,
        'window' => [
            'calls' => $calls,
            'ok' => $okCalls,
            'fail' => $calls - $okCalls,
            'success_rate' => $calls > 0 ? round($okCalls / $calls, 4) : null,
        ],
        'latency_ms' => [
            'p50' => $pct($lat, 50), 'p95' => $pct($lat, 95),
            'avg' => $latAvg, 'max' => $latMax,
            'basis' => 'ok_only',   /* 只对成功行算，避免超时行拉偏 p50/p95 */
        ],
        'tokens' => [
            'in' => $tin, 'out' => $tout, 'total' => $tin + $tout,
            'rows_with_usage' => $withUsage,
            'coverage' => $calls > 0 ? round($withUsage / $calls, 4) : null,   /* 上游给 usage 的覆盖率 */
        ],
        'cost' => [
            'est_cny' => $costRows > 0 ? round((float) ($cs['c'] ?? 0), 6) : null,
            'rows_with_cost' => $costRows,
            'price_configured' => $priceConfigured,
        ],
        'by_model' => $byModel,
        'by_scene' => $byScene,
        'by_day' => $byDay,
        'top10' => $top10,
        'rank_basis' => $useCost ? 'cost_est' : 'tokens',
        'errors' => $errors,
        'note' => $priceConfigured ? '' : '未配置单价 ⇒ cost_est 为 NULL（不编数）；在 sys_config 配 ai_price_map 或 ai_price_<model>="输入,输出"（元/百万 token）后，新调用即开始估算',
    ]);
}

