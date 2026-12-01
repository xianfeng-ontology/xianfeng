<?php
/**
 * 鲜锋 · ModelRouter — 智能模型池路由（多模型 · 复杂度路由 · 多 Agent 共享）
 * 2026-08-08 老路设计：
 *   - 模型池：每类可配多个模型，单独测试通过才启用，标注能力等级（轻量/标准/优秀）+ 实测延迟
 *   - 智能路由：按任务复杂度自动分配——简单问题走轻量模型（快），复杂问题走优秀模型（强）
 *   - 多 Agent 共享：Agent 配置 model=auto 时经本路由取模型
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ModelRouter`（平台级治本）。 */
if (class_exists('ModelRouter', false)) { return; }

class ModelRouter
{
    public static function pdo(): PDO { return Database::pdo(); }

    /** 模型池列表（按类型） */
    public static function pool(string $mtype = ''): array
    {
        $sql = 'SELECT * FROM model_pool' . ($mtype !== '' ? ' WHERE mtype = ?' : '') . ' ORDER BY priority, id';
        $st = $mtype !== '' ? self::pdo()->prepare($sql) : self::pdo()->query($sql);
        if ($mtype !== '') { $st->execute([$mtype]); }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 添加模型（保存前必须通过测试） */
    public static function add(array $d): array
    {
        $d['name'] = trim((string) ($d['name'] ?? ''));
        $d['model'] = trim((string) ($d['model'] ?? ''));
        if ($d['name'] === '' || $d['model'] === '') {
            return ['ok' => false, 'error' => '名称与模型名必填'];
        }
        $tier = in_array($d['tier'] ?? '', ['lite', 'standard', 'pro'], true) ? $d['tier'] : 'standard';
        self::pdo()->prepare('INSERT INTO model_pool (mtype,name,provider,base_url,api_key,model,temperature,max_tokens,max_input,timeout,tier,status,enabled,priority,role,required,usage,supplier,vision_support,r1_mode,context_window,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $d['mtype'] ?? 'llm', $d['name'], $d['provider'] ?? 'openai_compat', $d['base_url'] ?? '',
                $d['api_key'] ?? '', $d['model'], $d['temperature'] ?? '0.7',
                (int) ($d['max_tokens'] ?? 4096), (int) ($d['max_input'] ?? 32768), (int) ($d['timeout'] ?? 35),
                $tier, 'untested', 0, (int) ($d['priority'] ?? 0),
                (string) ($d['role'] ?? ''), (int) ($d['required'] ?? 0), (string) ($d['usage'] ?? ''),
                (string) ($d['supplier'] ?? ''), (int) ($d['vision_support'] ?? 0), (int) ($d['r1_mode'] ?? 0), (int) ($d['context_window'] ?? 32768),
                date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
            ]);
        return ['ok' => true, 'id' => (int) self::pdo()->lastInsertId()];
    }

    /** 测试模型连通（chat/completions 探测 + 测速） */
    public static function test(int $id): array
    {
        $m = self::get($id);
        if (!$m) { return ['ok' => false, 'error' => '模型不存在']; }
        $mtype = (string) ($m['mtype'] ?? '');
        // 图像生成较慢（Agnes 实测 ~160s），放宽执行上限
        @ini_set("max_execution_time", $mtype === 'imagegen' ? '240' : '90');
        $key = (string) $m['api_key'];
        $isEmbed = $mtype === 'embedding';
        $isRerank = $mtype === 'rerank';
        $isImageGen = $mtype === 'imagegen';
        $url = rtrim((string) $m['base_url'], '/') . ($isEmbed ? '/embeddings' : ($isRerank ? '/rerank' : ($isImageGen ? '/images/generations' : '/chat/completions')));
        $body = $isEmbed
            ? json_encode(['model' => $m['model'], 'input' => 'ping'])
            : ($isRerank
                ? json_encode(['model' => $m['model'], 'query' => '测试', 'documents' => ['测试文档一', '测试文档二']], JSON_UNESCAPED_UNICODE)
                : ($isImageGen
                    ? json_encode(['model' => $m['model'], 'prompt' => 'a red square', 'n' => 1])
                    : json_encode(['model' => $m['model'], 'messages' => [['role' => 'user', 'content' => 'ping']], 'max_tokens' => 4])));
        $t0 = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_TIMEOUT => $isImageGen ? 200 : (int) $m['timeout'],
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        $ms = (int) round((microtime(true) - $t0) * 1000);
        $ok = $code >= 200 && $code < 300;
        $status = $ok ? 'passed' : 'failed';
        self::pdo()->prepare('UPDATE model_pool SET status = ?, latency_ms = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $ms, date('Y-m-d H:i:s'), $id]);
        return ['ok' => $ok, 'latency_ms' => $ms, 'status' => $status, 'detail' => $ok ? '' : ($err !== '' ? $err : "HTTP $code")];
    }

    public static function get(int $id): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM model_pool WHERE id = ?');
        $st->execute([$id]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        return $m ?: null;
    }

    /** 启用/禁用（仅测试通过可启用） */
    public static function toggle(int $id): array
    {
        $m = self::get($id);
        if (!$m) { return ['ok' => false, 'error' => '模型不存在']; }
        $want = (int) ($m['enabled'] ?? 0) === 0 ? 1 : 0;
        if ($want === 1 && ($m['status'] ?? '') !== 'passed') {
            return ['ok' => false, 'error' => '未通过测试的模型不能启用（先点测试）'];
        }
        self::pdo()->prepare('UPDATE model_pool SET enabled = ?, updated_at = ? WHERE id = ?')
            ->execute([$want, date('Y-m-d H:i:s'), $id]);
        return ['ok' => true, 'enabled' => $want];
    }

    /** 更新模型配置（编辑保存） */
    public static function update(int $id, array $d): array
    {
        $m = self::get($id);
        if (!$m) { return ['ok' => false, 'error' => '模型不存在']; }
        $fields = ['name','provider','base_url','api_key','model','temperature','tier','role','usage','supplier'];
        $sets = []; $vals = [];
        foreach ($fields as $f) {
            if (array_key_exists($f, $d)) { $sets[] = "{$f} = ?"; $vals[] = (string) $d[$f]; }
        }
        foreach (['max_tokens','max_input','timeout','required','vision_support','r1_mode','context_window','priority','weight'] as $f) {
            if (array_key_exists($f, $d)) { $sets[] = "{$f} = ?"; $vals[] = (int) $d[$f]; }
        }
        if (!$sets) { return ['ok' => false, 'error' => '没有要更新的字段']; }
        $sets[] = 'updated_at = ?'; $vals[] = date('Y-m-d H:i:s');
        $vals[] = $id;
        self::pdo()->prepare("UPDATE model_pool SET " . implode(',', $sets) . " WHERE id = ?")->execute($vals);
        return ['ok' => true, 'message' => '已更新'];
    }

    public static function remove(int $id): void
    {
        self::pdo()->prepare('DELETE FROM model_pool WHERE id = ?')->execute([$id]);
    }

    /**
     * 自动发现（自动配置模式）：扫描池内已启用模型的网关 → 枚举 /v1/models
     * → 发现不在池中的新模型 → 自动添加 → 自动测试 → 通过即启用
     */
    public static function autoDiscover(): array
    {
        @ini_set('max_execution_time', '180');
        $log = ['scanned' => [], 'added' => [], 'failed' => []];
        $enabled = array_values(array_filter(self::pool(), fn ($m) => (int) ($m['enabled'] ?? 0) === 1));
        $bases = [];
        foreach ($enabled as $m) {
            $b = rtrim((string) $m['base_url'], '/');
            if ($b !== '' && !isset($bases[$b])) { $bases[$b] = ['key' => (string) $m['api_key'], 'provider' => (string) ($m['provider'] ?? ''), 'supplier' => (string) ($m['supplier'] ?? '')]; }
        }
        if (!$bases) { return ['ok' => false, 'error' => '没有已启用的模型网关，先手动配置并启用一个种子模型']; }
        foreach ($bases as $base => $cfg) {
            $ch = curl_init($base . '/models');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['key']],
                CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($code < 200 || $code >= 300) { $log['scanned'][] = $base . ' (HTTP ' . $code . ')'; continue; }
            $j = json_decode((string) $resp, true);
            $models = array_values(array_unique(array_map(fn ($x) => is_string($x) ? $x : (string) ($x['id'] ?? ''), $j['data'] ?? ($j['models'] ?? []))));
            $log['scanned'][] = $base . ' -> ' . count($models) . ' 模型';
            $existing = [];
            foreach ($enabled as $em) { if (rtrim((string) $em['base_url'], '/') === $base) { $existing[] = (string) $em['model']; } }
            foreach ($models as $modelName) {
                if ($modelName === '' || in_array($modelName, $existing, true)) { continue; }
                $type = self::guessType($modelName);
                $tier = self::guessTier($modelName, $type);
                $role = ['llm' => '智能对话', 'embedding' => '向量', 'rerank' => '重排序', 'vision' => '图像分析', 'imagegen' => '图片生成', 'local_llm' => '本地推理'][$type] ?? '智能对话';
                $r = self::add([
                    'mtype' => $type, 'name' => '自动发现-' . $modelName,
                    'provider' => $cfg['provider'], 'supplier' => $cfg['supplier'],
                    'base_url' => $base, 'api_key' => $cfg['key'], 'model' => $modelName,
                    'tier' => $tier, 'role' => $role, 'required' => $type === 'llm' ? 1 : 0,
                    'temperature' => '0.7', 'max_tokens' => 4096, 'max_input' => 32768, 'timeout' => 35,
                ]);
                if (isset($r['id'])) {
                    $t = self::test((int) $r['id']);
                    if ($t['ok']) {
                        self::pdo()->prepare('UPDATE model_pool SET enabled = 1 WHERE id = ?')->execute([$r['id']]);
                        $log['added'][] = $type . ' ' . $modelName . ' OK ' . $t['latency_ms'] . 'ms';
                    } else {
                        $log['failed'][] = $modelName . ' FAIL ' . $t['detail'];
                    }
                }
            }
        }
        return ['ok' => true, 'log' => $log];
    }

        /** 用模型池中的模型直接对话（OpenAI 兼容） */
    public static function ask(array $m, array $messages, array $opts = []): ?string
    {
        @ini_set('max_execution_time', '180');
        $url = rtrim((string) $m['base_url'], '/') . '/chat/completions';
        $payload = [
            'model' => $m['model'],
            'messages' => array_slice($messages, 0, 12),
            'temperature' => (float) ($opts['temperature'] ?? ($m['temperature'] ?? 0.7)),
            'max_tokens' => (int) ($opts['max_tokens'] ?? 4096),
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) $m['api_key']],
            CURLOPT_TIMEOUT => (int) ($m['timeout'] ?? 90),
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);

        $j = json_decode((string) $resp, true);
        $content = $j['choices'][0]['message']['content'] ?? null;
        if (is_string($content) && trim($content) !== '') {
            // 记录最近成功时间（降级排序依据：优先最近可用的模型）
            self::pdo()->prepare('UPDATE model_pool SET last_ok = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $m['id']]);
            return trim($content);
        }
        return null;
    }

    /** 用模型池 embedding 向量化 */
    public static function embed(array $m, string $input): ?array
    {
        $url = rtrim((string) $m['base_url'], '/') . '/embeddings';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['model' => $m['model'], 'input' => $input], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) $m['api_key']],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);

        $j = json_decode((string) $resp, true);
        return $j['data'][0]['embedding'] ?? null;
    }

/** 模型名启发式类型判断 */
    private static function guessType(string $name): string
    {
        $low = strtolower($name);
        if (str_contains($low, 'embed') || str_contains($low, 'minilm') || str_contains($low, 'bge')) { return 'embedding'; }
        if (str_contains($low, 'rerank')) { return 'rerank'; }
        if (str_contains($low, 'vl') || str_contains($low, 'vision') || str_contains($low, 'internvl') || str_contains($low, '4o')) { return 'vision'; }
        if (str_contains($low, 'image') || str_contains($low, 'dall') || str_contains($low, 'flux') || str_contains($low, 'sd3') || str_contains($low, 'sdxl')) { return 'imagegen'; }
        return 'llm';
    }

    /** 模型名启发式等级 */
    private static function guessTier(string $name, string $type): string
    {
        if ($type === 'embedding' || $type === 'rerank') { return 'standard'; }
        if ($type === 'vision') { return 'pro'; }
        $low = strtolower($name);
        if (str_contains($low, 'mini') || str_contains($low, 'lite') || str_contains($low, 'flash') || str_contains($low, '3b') || str_contains($low, '7b') || str_contains($low, '8b')) { return 'lite'; }
        if (str_contains($low, 'max') || str_contains($low, 'pro') || str_contains($low, 'thinking') || str_contains($low, 'reason') || str_contains($low, '235b') || str_contains($low, '241b')) { return 'pro'; }
        return 'standard';
    }

    /**
     * AI 自主配置（老路 08-08）：
     * 用第一个测试通过的种子 LLM，自动完成其余模型配置——
     * 枚举其 /v1/models → LLM 判断各类型适合的模型 → 自动入池 → 自动测试 → 通过即启用
     */
    public static function autoConfig(): array
    {
        // 找种子模型：测试通过的 LLM（优先已启用）
        $seed = null;
        $cands = array_values(array_filter(self::pool('llm'), fn ($m) => $m['status'] === 'passed'));
        foreach ($cands as $m) { if ((int) ($m['enabled'] ?? 0) === 1) { $seed = $m; break; } }
        if (!$seed) { $seed = $cands[0] ?? null; }
        if (!$seed) {
            return ['ok' => false, 'error' => '请先手动添加一个 LLM 模型并测试通过（种子模型），再使用 AI 自主配置'];
        }

        $base = rtrim((string) $seed['base_url'], '/');
        $key = (string) $seed['api_key'];
        $log = ['seed' => $seed['name'] . ' / ' . $seed['model'], 'results' => []];

        // 1) 枚举模型
        $models = [];
        $ch = curl_init($base . '/models');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
            CURLOPT_TIMEOUT => 20,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($code >= 200 && $code < 300 && ($j = json_decode((string) $resp, true))) {
            $models = array_values(array_unique(array_map(
                fn ($m) => is_string($m) ? $m : (string) ($m['id'] ?? ($m['name'] ?? '')),
                $j['data'] ?? ($j['models'] ?? [])
            )));
        }
        if (!$models) {
            return ['ok' => false, 'error' => "枚举模型失败（{$base}/models HTTP $code）——检查地址后重试"];
        }
        $log['enumerated'] = $models;

        // 2) LLM 判断：从枚举结果中推荐各类型模型
        $prompt = "你是模型配置专家。以下是同一 API 服务可用的模型列表：\n" . implode("\n", $models) .
            "\n请为以下 4 个用途各推荐最合适的模型（只能从上面列表选；若某用途无合适模型则 model 留空）：" .
            "\n1. chat 通用对话（能力均衡）" .
            "\n2. vision 图片识别（多模态）" .
            "\n3. embedding 向量（embed/嵌入类）" .
            "\n4. imagegen 图片生成（image/dall-e 类）" .
            "\n只输出 JSON：{\"chat\":{\"model\":\"\",\"tier\":\"standard\"},\"vision\":{\"model\":\"\",\"tier\":\"standard\"},\"embedding\":{\"model\":\"\"},\"imagegen\":{\"model\":\"\"}}  tier 取值 lite/standard/pro";
        $answer = self::llmAsk($seed, $prompt);
        if ($answer === null) {
            return ['ok' => false, 'error' => '种子模型对话失败（LLM 未响应）——请检查种子模型可用性', 'log' => $log];
        }
        $rec = json_decode(preg_replace('/```json|```/', '', (string) $answer), true);
        if (!is_array($rec)) {
            // 降级：关键词启发式
            $rec = self::heuristicRecommend($models);
        }
        $log['recommend'] = $rec;

        // 3) 自动入池 + 测试 + 启用
        foreach (['chat' => 'llm', 'vision' => 'vision', 'embedding' => 'embedding', 'imagegen' => 'imagegen'] as $k => $mtype) {
            $model = (string) ($rec[$k]['model'] ?? ($rec[$k] ?? ''));
            if ($model === '') { continue; }
            $tier = (string) ($rec[$k]['tier'] ?? 'standard');
            // 已存在同名模型则跳过
            $dup = self::pdo()->prepare('SELECT id FROM model_pool WHERE mtype = ? AND model = ? AND base_url = ?');
            $dup->execute([$mtype, $model, $seed['base_url']]);
            if ($dup->fetch()) { continue; }
            $id = self::add([
                'mtype' => $mtype, 'name' => 'AI-自配-' . $model,
                'provider' => $seed['provider'], 'base_url' => $seed['base_url'], 'api_key' => $seed['api_key'],
                'model' => $model, 'tier' => $tier, 'temperature' => '0.7',
                'max_tokens' => 4096, 'max_input' => 32768, 'timeout' => 35,
            ]);
            $r = self::test((int) ($id['id'] ?? 0));
            if ($r['ok']) {
                self::pdo()->prepare('UPDATE model_pool SET enabled = 1, tier = ? WHERE id = ?')->execute([$tier, $id['id']]);
                $log['results'][] = "✅ {$mtype} → {$model}（{$tier}）测试通过已启用";
            } else {
                $log['results'][] = "❌ {$mtype} → {$model} 测试失败（{$r['detail']}）";
            }
        }
        if (!$log['results']) {
            $log['results'][] = '未新增（枚举结果中没有可用的其他类型模型，或均已存在）';
        }
        return ['ok' => true, 'log' => $log];
    }

    /** 用指定模型直接调用 chat/completions */
    private static function llmAsk(array $m, string $prompt): ?string
    {
        $url = rtrim((string) $m['base_url'], '/') . '/chat/completions';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $m['model'], 'temperature' => 0.2, 'max_tokens' => 800,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) $m['api_key']],
            CURLOPT_TIMEOUT => (int) $m['timeout'],
        ]);
        $resp = curl_exec($ch);

        $j = json_decode((string) $resp, true);
        $content = $j['choices'][0]['message']['content'] ?? null;
        if (is_string($content) && trim($content) !== '') {
            // 记录最近成功时间（降级排序依据：优先最近可用的模型）
            self::pdo()->prepare('UPDATE model_pool SET last_ok = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $m['id']]);
            return trim($content);
        }
        return null;
    }

    /** 降级：按模型名关键词启发式推荐（LLM 不可用时的兜底） */
    private static function heuristicRecommend(array $models): array
    {
        $rec = ['chat' => [], 'vision' => [], 'embedding' => [], 'imagegen' => []];
        foreach ($models as $m) {
            $low = strtolower($m);
            if (str_contains($low, 'embed') || str_contains($low, '3-large') || str_contains($low, 'minilm')) { $rec['embedding'] = ['model' => $m, 'tier' => 'standard']; }
            elseif (str_contains($low, 'llava') || str_contains($low, 'vision') || str_contains($low, '4o') || str_contains($low, 'gemini')) { $rec['vision'] = ['model' => $m, 'tier' => 'pro']; }
            elseif (str_contains($low, 'dall') || str_contains($low, 'image') || str_contains($low, 'sd') || str_contains($low, 'flux')) { $rec['imagegen'] = ['model' => $m, 'tier' => 'standard']; }
            elseif (str_contains($low, 'chat') || str_contains($low, 'qwen') || str_contains($low, 'deepseek') || str_contains($low, 'gpt') || str_contains($low, 'llama')) { $rec['chat'] = ['model' => $m, 'tier' => 'standard']; }
        }
        return $rec;
    }

    /** 智能路由：按任务复杂度选模型（tier: lite/standard/pro） */
    public static function route(string $mtype, string $task = '', int $inputLen = 0, string $preferTier = ''): ?array
    {
        $enabled = array_values(array_filter(self::pool($mtype), fn ($m) => (int) ($m['enabled'] ?? 0) === 1 && $m['status'] === 'passed'));
        if (!$enabled) { return null; }
        $complex = self::complexity($task, $inputLen);
        // 智能体指定等级 → 优先；否则按复杂度：复杂 → pro；简单 → lite；标准 → standard
        $tier = $preferTier !== '' ? $preferTier : ($complex > 0.6 ? 'pro' : ($complex < 0.35 ? 'lite' : 'standard'));
        $pool = array_values(array_filter($enabled, fn ($m) => $m['tier'] === $tier));
        if (!$pool) { $pool = $enabled; } // 无对应等级 → 回退全部
        // 排序：最近成功(last_ok)优先，未成功过沉底；同 last_ok 再按实测延迟
        /* 🎯 路由策略层（2026-09-22 掘其用）：priority（默认·旧行为）/ weighted（按权重比例分流） */
        $strat = self::routeCfg($mtype);
        if ($strat['mode'] === 'weighted') {
            $first = self::pickByWeight($pool);
            if ($first !== null) { return $first; }
        }
        usort($pool, [self::class, 'legacyCompare']);
        return $pool[0];
    }


    /* ───────────────────────── 路由策略层（老路 2026-09-22：模型与路由是两个东西） ─────────────────────────
       口径：**模型层** = model_pool（多类型·每类型多模型·`weight` 权重）；**路由层** = 策略（模式/降级）。
       策略载体：sys_config 的 `route_<mtype>_mode`（priority|weighted）与 `route_<mtype>_fallback`（1|0）。
       🔒 零回归保证：`weight` 全为 0 或 mode=priority（**默认**）⇒ 行为与改造前**逐值一致**。
       ⚠️ 本引擎旧序 = **仅 last_ok → latency**（与策元含 priority 的版本不同·此处按本引擎原语义保留）。 */
    private static ?array $routeCfg = null;

    private static function routeCfg(string $mtype): array
    {
        if (self::$routeCfg === null) {
            self::$routeCfg = [];
            try {
                require_once __DIR__ . '/Database.php';
                foreach (self::pdo()->query("SELECT config_key, config_value FROM sys_config WHERE config_key LIKE 'route\\_%' ESCAPE '\\'") as $r) {
                    self::$routeCfg[(string) $r['config_key']] = (string) $r['config_value'];
                }
            } catch (Throwable $e) { self::$routeCfg = []; }
        }
        $mode = strtolower(trim((string) (self::$routeCfg["route_{$mtype}_mode"] ?? 'priority')));
        if (!in_array($mode, ['priority', 'weighted'], true)) { $mode = 'priority'; }
        $fbRaw = self::$routeCfg["route_{$mtype}_fallback"] ?? '1';
        $fallback = !(trim((string) $fbRaw) === '0' || strtolower(trim((string) $fbRaw)) === 'false');
        return ['mode' => $mode, 'fallback' => $fallback];
    }

    /** 旧排序比较器（本引擎原语义：last_ok 新 → latency 低） */
    private static function legacyCompare(array $a, array $b): int
    {
        $la = (string) ($a['last_ok'] ?? '');
        $lb = (string) ($b['last_ok'] ?? '');
        if ($la !== $lb) {
            if ($la === '') { return 1; }
            if ($lb === '') { return -1; }
            return strcmp($lb, $la);
        }
        return ((int) $a['latency_ms']) <=> ((int) $b['latency_ms']);
    }

    /** 按权重做加权随机选一个（池内 weight 全 0 ⇒ null ⇒ 调用方回退旧逻辑 ⇒ 零回归） */
    private static function pickByWeight(array $pool): ?array
    {
        $total = 0;
        foreach ($pool as $m) { $w = (int) ($m['weight'] ?? 0); if ($w > 0) { $total += $w; } }
        if ($total <= 0) { return null; }
        $hit = random_int(1, $total);
        $acc = 0;
        foreach ($pool as $m) {
            $w = (int) ($m['weight'] ?? 0);
            if ($w <= 0) { continue; }
            $acc += $w;
            if ($hit <= $acc) { return $m; }
        }
        return null;
    }

    /** 取候选模型列表（同类型 enabled+passed，按 last_ok 优先 + 延迟升序），用于故障重试 */
    public static function candidates(string $mtype, string $tier = '', int $limit = 8): array
    {
        $enabled = array_values(array_filter(self::pool($mtype), fn ($m) => (int) ($m['enabled'] ?? 0) === 1 && $m['status'] === 'passed'));
        if ($tier !== '') {
            $pool = array_values(array_filter($enabled, fn ($m) => $m['tier'] === $tier));
            if ($pool) { $enabled = $pool; }
        }
        /* ① 先按旧序排好（降级链顺序）；② weighted 模式首位按权重定（其余不变 ⇒ 仍可依次降级） */
        usort($enabled, [self::class, 'legacyCompare']);
        $strat = self::routeCfg($mtype);
        if ($strat['mode'] === 'weighted') {
            $first = self::pickByWeight($enabled);
            if ($first !== null) {
                $rest = []; $matched = false;
                foreach ($enabled as $m) {
                    if (!$matched && (int) $m['id'] === (int) $first['id']) { $matched = true; continue; }
                    $rest[] = $m;
                }
                $enabled = array_merge([$first], $rest);
            }
        }
        if (!$strat['fallback']) { return array_slice($enabled, 0, 1); }
        return array_slice($enabled, 0, max(1, $limit));
    }

    /** 逐个尝试候选模型直到成功（最近可用优先，坏模型自动跳过） */
    public static function askAny(string $mtype, array $messages, array $opts = [], string $tier = ''): ?array
    {
        foreach (self::candidates($mtype, $tier) as $m) {
            $r = self::ask($m, $messages, $opts);
            if ($r !== null && trim($r) !== '') {
                return ['model' => $m, 'content' => $r];
            }
        }
        return null;
    }

    /** 复杂度评估：任务关键词 + 输入长度 → 0~1 */
    private static function complexity(string $task, int $inputLen): float
    {
        $proWords = ['配方', '工艺', '分析', '代码', 'SQL', '生成', '报告', '推演', '预测', '对比', '优化', '设计', '评审', '翻译', '总结', '方案'];
        $liteWords = ['你好', 'hi', '在吗', '谢谢', '是什么', '日期', '时间', '好的', '确认'];
        $score = 0.4;
        foreach ($proWords as $w) { if (mb_strpos($task, $w) !== false) { $score += 0.25; break; } }
        foreach ($liteWords as $w) { if (mb_strpos($task, $w) !== false) { $score -= 0.3; break; } }
        if ($inputLen > 8000) { $score += 0.15; }
        if ($inputLen > 20000) { $score += 0.15; }
        return max(0, min(1, $score));
    }
}
