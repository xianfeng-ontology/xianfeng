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
    json_out(['ok' => true, 'pool' => ModelRouter::pool()]);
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
    if ($action === 'update') { json_out(ModelRouter::update($id, $raw)); }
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
