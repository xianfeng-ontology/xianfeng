<?php
/**
 * 鲜锋 · IntegrationBrainService（对接大脑：感知-连接-流动）
 * P1 感知闭环：
 *   parseDocument()  AI 读接口文档 → 结构化对接契约（人工确认制）
 *   generateAdapter() 契约 → 自研轻量适配器代码（可预览可回滚）
 *   run()            执行适配器 → 原生数据落独立湖（data/raw/<source>.db）
 *   list()/runs()    契约与运行日志
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class IntegrationBrainService`（平台级治本）。 */
if (class_exists('IntegrationBrainService', false)) { return; }


class IntegrationBrainService
{
    /** AI 读接口文档 → 对接契约（端点/字段/鉴权），返回 [ok, contract?, error?] */
    public static function parseDocument(string $sourceName, string $docText): array
    {
        $doc = mb_substr(trim($docText), 0, 12000);
        if ($doc === '') {
            return ['ok' => false, 'error' => '请提供接口文档内容'];
        }
        $prompt = <<<PROMPT
你是企业系统对接专家。根据下面的接口文档，提炼出结构化"对接契约"JSON（严格 JSON，无其他文字）：

{
  "source": "源系统名",
  "auth": {"type": "none|basic|bearer|sign", "note": "鉴权说明"},
  "endpoints": [
    {"path": "完整路径", "method": "GET|POST", "params": {"参数名": "说明"},
     "fields": [{"name": "字段名", "desc": "业务含义", "sample": "示例值"}],
     "entity": "数据实体名（如 物料/订单）"}
  ]
}

规则：只提取文档中真实存在的接口；每个接口给出核心返回字段（最多8个）；字段用中文描述业务含义；endpoints 最多8个。不要编造文档里没有的接口。

接口文档如下：
PROMPT;
        $contract = LlmClient::parseToJson([
            ['role' => 'system', 'content' => '你是严谨的 API 契约工程师，只输出 JSON。'],
            ['role' => 'user', 'content' => $prompt . "\n\n" . $doc],
        ]);
        if ($contract === null) {
            // AI 不可用 → 降级：从文档做规则提取（识别 GET/POST 路径与参数）
            $contract = self::ruleExtract($doc);
        }
        if (empty($contract['endpoints'])) {
            return ['ok' => false, 'error' => '未能从文档识别出接口（AI 未应答且规则提取为空）'];
        }
        // 源名以用户输入为准（AI 可能编造 source 字段）
        $contract['source'] = $sourceName;
        $contract['auth'] = $contract['auth'] ?? ['type' => 'none', 'note' => '文档未指定鉴权方式'];
        // 存草稿
        $pdo = Database::pdo();
        $st = $pdo->prepare('INSERT INTO integration_contracts (source_name, doc_type, doc_summary, contract, status, created_by) VALUES (?,?,?,?,?,?)');
        $st->execute([
            $sourceName, 'openapi', mb_substr(preg_replace('/\s+/u', ' ', $doc), 0, 200),
            json_encode($contract, JSON_UNESCAPED_UNICODE), 'draft', currentUser()['username'] ?? 'system',
        ]);
        return ['ok' => true, 'contract_id' => (int) $pdo->lastInsertId(), 'contract' => $contract];
    }

    /** 规则降级提取（AI 不可用时）：正则识别 http 路径/方法/参数 */
    private static function ruleExtract(string $doc): array
    {
        $endpoints = [];
        if (preg_match_all('/(?:GET|POST|PUT|DELETE)\s+([^\s\n]+)/i', $doc, $m)) {
            foreach ($m[1] as $i => $p) {
                if ($i >= 8) {
                    break;
                }
                $endpoints[] = ['path' => trim($p), 'method' => strtoupper($m[0][$i] ? 'GET' : 'GET'), 'params' => [], 'fields' => [], 'entity' => ''];
            }
        }
        return ['source' => '', 'auth' => ['type' => 'none', 'note' => '规则提取'], 'endpoints' => $endpoints];
    }

    /** 契约确认（人工确认制）→ 生成适配器代码 */
    public static function confirm(int $id): array
    {
        $row = self::find($id);
        if (!$row) {
            return ['ok' => false, 'error' => '契约不存在'];
        }
        $contract = json_decode($row['contract'], true);
        $code = self::generateAdapter($contract);
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE integration_contracts SET status = 'confirmed', adaptor_code = ?, confirmed_by = ?, confirmed_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([$code, currentUser()['username'] ?? 'system', $id]);
        return ['ok' => true, 'adaptor_code' => $code];
    }

    /** 契约 → 生成自研轻量 PHP 适配器（HTTP 拉取脚本，可预览；auth=sign 自动注入引擎签名） */
    public static function generateAdapter(array $contract): string
    {
        $ep = array_map(function ($e) {
            $path = addslashes((string) ($e['path'] ?? ''));
            $method = strtoupper((string) ($e['method'] ?? 'GET'));
            return "    ['{$method}', '{$path}'],";
        }, array_slice($contract['endpoints'] ?? [], 0, 8));
        $epCode = implode("\n", $ep);
        $src = addslashes($contract['source'] ?? 'source');
        $authType = (string) ($contract['auth']['type'] ?? 'none');
        // 鉴权注入（凭证一律从环境变量读取，不写死进代码/库）
        $authCode = '';
        if ($authType === 'sign') {
            $authCode = <<<'AUTH'
    // 引擎签名鉴权（EngineAuth：ts+nonce+hmac 防重放）
    require_once __DIR__ . '/../../core/EngineAuth.php';
    $sigLines = [];
    foreach (EngineAuth::signHeaders($method, preg_replace('/\?.*/', '', $path), '') as $hk => $hv) {
        $sigLines[] = $hk . ': ' . $hv;
    }
    $headers = array_merge(['Accept: application/json'], $sigLines);
AUTH;
        } elseif ($authType === 'oauth2' || $authType === 'bearer') {
            $authCode = <<<'AUTH'
    // OAuth2 / Bearer 鉴权（凭证从环境变量读取）
    $headers = ['Accept: application/json'];
    $tokenUrl = getenv('XF_RAW_OAUTH_TOKEN_URL');
    $clientId = getenv('XF_RAW_OAUTH_CLIENT_ID');
    $clientSecret = getenv('XF_RAW_OAUTH_CLIENT_SECRET');
    $staticToken = getenv('XF_RAW_BEARER_TOKEN');
    $token = $staticToken ?: '';
    if ($token === '' && $tokenUrl !== '' && $clientId !== '') {
        $ch = curl_init($tokenUrl);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $clientSecret]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'], CURLOPT_TIMEOUT => 30]);
        $tj = json_decode((string) curl_exec($ch), true);
        $token = $tj['access_token'] ?? '';
    }
    if ($token !== '') { $headers[] = 'Authorization: Bearer ' . $token; }
AUTH;
        } elseif ($authType === 'basic') {
            $authCode = <<<'AUTH'
    // HTTP Basic 鉴权（凭证从环境变量读取）
    $headers = ['Accept: application/json'];
    $bUser = getenv('XF_RAW_BASIC_USER'); $bPass = getenv('XF_RAW_BASIC_PASS');
    if ($bUser !== '') { $headers[] = 'Authorization: Basic ' . base64_encode($bUser . ':' . $bPass); }
AUTH;
        } else {
            $authCode = "    \$headers = ['Accept: application/json'];\n";
        }
        return <<<CODE
<?php
/** 鲜锋 · 对接适配器（AI 读文档生成 · 人工确认 · 自动执行）
 * 源系统：{$src}（鉴权：{$authType}）| 生成：IntegrationBrainService
 */
\$base  = getenv('XF_RAW_{$src}_BASE') ?: 'http://127.0.0.1:8082';
\$rawDb = __DIR__ . '/../../data/raw/' . basename('{$src}') . '.db';
@mkdir(dirname(\$rawDb), 0777, true);
\$pdo = new PDO('sqlite:' . \$rawDb);
\$pdo->exec('CREATE TABLE IF NOT EXISTS raw_payload (id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint TEXT, method TEXT, payload TEXT, fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
\$endpoints = [
{$epCode}
];
\$rows = 0;
foreach (\$endpoints as [\$method, \$path]) {
{$authCode}
    \$ch = curl_init(\$base . \$path);
    curl_setopt_array(\$ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => \$headers]);
    if (\$method === 'POST') { curl_setopt(\$ch, CURLOPT_POST, true); curl_setopt(\$ch, CURLOPT_POSTFIELDS, '{}'); }
    \$body = curl_exec(\$ch);
    if (\$body === false) { continue; }
    \$st = \$pdo->prepare('INSERT INTO raw_payload (endpoint, method, payload) VALUES (?,?,?)');
    \$st->execute([\$path, \$method, mb_substr(\$body, 0, 4000)]);
    \$rows++;
}
echo json_encode(['ok' => true, 'rows' => \$rows, 'raw_db' => \$rawDb], JSON_UNESCAPED_UNICODE);
CODE;
    }

    /** 执行适配器 → 落原生湖 + 运行日志留痕 */
    public static function run(int $id): array
    {
        $row = self::find($id);
        if (!$row) {
            return ['ok' => false, 'error' => '契约不存在'];
        }
        if ($row['status'] !== 'confirmed') {
            return ['ok' => false, 'error' => '契约未确认，不能运行（人工确认制）'];
        }
        $code = (string) $row['adaptor_code'];
        if ($code === '') {
            return ['ok' => false, 'error' => '适配器代码为空'];
        }
        // 写入临时适配器并执行（web 进程可写）
        $dir = dirname(__DIR__, 1) . '/generated_adapters';
        @mkdir($dir, 0777, true);
        $file = $dir . '/adapter_' . $id . '.php';
        file_put_contents($file, $code);
        $out = [];
        $exit = 0;
        exec(DIRECTORY_SEPARATOR === '\\' ? 'D:/wnmp/PHP/php.exe ' . escapeshellarg($file) . ' 2>&1' : 'php ' . escapeshellarg($file) . ' 2>&1', $out, $exit);
        $raw = implode("\n", $out);
        $j = json_decode($raw, true);
        $ok = is_array($j) && !empty($j['ok']);
        // 记录原生湖路径
        $rawDb = $j['raw_db'] ?? '';
        if ($rawDb !== '') {
            Database::pdo()->prepare('UPDATE integration_contracts SET raw_db = ? WHERE id = ?')->execute([$rawDb, $id]);
        }
        // 运行日志
        $st = Database::pdo()->prepare('INSERT INTO integration_runs (contract_id, status, rows, endpoint, error) VALUES (?,?,?,?,?)');
        $st->execute([$id, $ok ? 'ok' : 'error', (int) ($j['rows'] ?? 0), $row['source_name'], $ok ? '' : mb_substr($raw, 0, 300)]);
        return ['ok' => true, 'run' => ['status' => $ok ? 'ok' : 'error', 'rows' => (int) ($j['rows'] ?? 0), 'raw_db' => $rawDb, 'output' => mb_substr($raw, 0, 500)]];
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM integration_contracts WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function list(): array
    {
        return Database::pdo()->query('SELECT id, source_name, doc_type, status, raw_db, created_by, confirmed_by, created_at, (SELECT count(*) FROM integration_runs r WHERE r.contract_id = integration_contracts.id) AS run_count FROM integration_contracts ORDER BY id DESC LIMIT 30')->fetchAll();
    }

    public static function runs(int $contractId = 0): array
    {
        $sql = 'SELECT * FROM integration_runs';
        $p = [];
        if ($contractId > 0) {
            $sql .= ' WHERE contract_id = ?';
            $p[] = $contractId;
        }
        $sql .= ' ORDER BY id DESC LIMIT 30';
        $st = Database::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    /* ================= 语义映射（P2 前奏：AI 提案 → 人工确认 → 字典沉淀） ================= */

    /** 我方主数据目标字段（契合指导的目标） */
    public const TARGET_FIELDS = [
        'materials' => ['code' => '料号', 'name' => '品名', 'category' => '分类', 'unit' => '单位', 'spec' => '规格',
            'origin_type' => '来源类型', 'origin' => '产地', 'price' => '价格', 'stock' => '库存'],
    ];

    /** AI 读契约字段 → 映射提案（源字段 → 我们主数据字段） */
    public static function proposeMappings(int $contractId): array
    {
        $row = self::find($contractId);
        if (!$row) {
            return ['ok' => false, 'error' => '契约不存在'];
        }
        $contract = json_decode($row['contract'], true);
        // 收集源字段（带中文含义）
        $fields = [];
        foreach ($contract['endpoints'] ?? [] as $e) {
            foreach ($e['fields'] ?? [] as $f) {
                if (!in_array($f['name'], array_column($fields, 'name'), true)) {
                    $fields[] = ['name' => $f['name'], 'desc' => $f['desc'] ?? ''];
                }
            }
        }
        if (!$fields) {
            return ['ok' => false, 'error' => '契约无字段信息，无法映射'];
        }
        // AI 提案
        $targets = [];
        foreach (self::TARGET_FIELDS as $tbl => $cols) {
            foreach ($cols as $c => $cdesc) {
                $targets[] = "{$tbl}.{$c}（{$cdesc}）";
            }
        }
        $fieldList = implode("\n", array_map(fn ($f) => '- ' . $f['name'] . ' ' . $f['desc'], $fields));
        $mappings = LlmClient::parseToJson([
            ['role' => 'system', 'content' => '你是数据集成专家。把外部系统字段映射到我方主数据字段，只输出 JSON。'],
            ['role' => 'user', 'content' => "外部系统字段：\n$fieldList\n\n我方主数据目标字段：\n" . implode("\n", $targets) . "\n\n输出映射 JSON：[{\"source\":\"外部字段名\",\"target\":\"materials.我方字段\",\"confidence\":0-100,\"note\":\"理由\"}]。只映射语义明确对应的字段，最多8条；无对应的不输出。"],
        ]);
        if (!is_array($mappings)) {
            // 降级：规则关键词映射（AI 不可用时保证可用）
            $mappings = self::ruleMapFields($fields);
        }
        if (!$mappings) {
            return ['ok' => false, 'error' => '未能生成映射（AI 未应答且规则匹配为空）'];
        }
        // 落 proposed
        $pdo = Database::pdo();
        /* 🔄 G1（2026-10-27）：映射母本在策元 ⇒ 先写策元；失败降级本地并留痕（观察期后再删副本） */
        $ins = null;
        try { require_once __DIR__ . '/../../core/RefWriteService.php'; } catch (Throwable $e) {}
        if (!class_exists('RefWriteService')) {
            $ins = $pdo->prepare('INSERT INTO field_mappings (source, source_desc, target_table, target_field, confidence, note, status, contract_id) VALUES (?,?,?,?,?,?,?,?)');
        }
        $proposals = [];
        foreach (array_slice($mappings, 0, 8) as $m) {
            [$tbl, $col] = array_pad(explode('.', (string) ($m['target'] ?? '')), 2, '');
            if ($tbl === '' || $col === '') {
                continue;
            }
            /* 🔄 G1（2026-10-27）：先写策元；失败降级本地并留痕 */
            $row = ['source' => $m['source'] ?? '', 'source_desc' => '', 'target_table' => $tbl,
                'target_field' => $col, 'confidence' => (int) ($m['confidence'] ?? 60),
                'note' => (string) ($m['note'] ?? ''), 'status' => 'proposed', 'contract_id' => $contractId];
            $newId = null;
            if ($ins === null) {
                $newId = RefWriteService::insert('field_mappings', $row);
                if ($newId === null) { error_log('[G1] field_mappings 写入失败，降级本地'); }
            }
            if ($newId === null) {
                $ins2 = $pdo->prepare('INSERT INTO field_mappings (source, source_desc, target_table, target_field, confidence, note, status, contract_id) VALUES (?,?,?,?,?,?,?,?)');
                $ins2->execute([$row['source'], '', $tbl, $col, $row['confidence'], $row['note'], 'proposed', $contractId]);
                $newId = (int) $pdo->lastInsertId();
            }
            $proposals[] = ['id' => $newId, 'source' => $row['source'], 'target' => $m['target'] ?? '',
                'confidence' => $row['confidence'], 'note' => $row['note']];
        }
        return ['ok' => true, 'proposals' => $proposals];
    }

    /** 人工确认映射 → 沉淀字典（confirmed） */
    public static function confirmMappings(array $ids): array
    {
        $n = 0;
        $pdo = Database::pdo();
        foreach ($ids as $id) {
            $who = currentUser()['username'] ?? 'system';
            $aff = null;
            try {
                require_once __DIR__ . '/../../core/RefWriteService.php';
                if (class_exists('RefWriteService')) {
                    $aff = RefWriteService::update('field_mappings', (int) $id,
                        ['status' => 'confirmed', 'confirmed_by' => $who, 'confirmed_at' => date('Y-m-d H:i:s')],
                        ['status' => 'proposed']);
                    if ($aff === null) { error_log('[G1] field_mappings 确认推送失败，降级本地'); }
                }
            } catch (Throwable $e) { $aff = null; }
            if ($aff === null) {
                $st = $pdo->prepare("UPDATE field_mappings SET status = 'confirmed', confirmed_by = ?, confirmed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'proposed'");
                $st->execute([$who, (int) $id]);
                $aff = (int) $st->rowCount();
            }
            $n += (int) $aff;
        }
        return ['ok' => true, 'confirmed' => $n];
    }

    /** 映射字典（confirmed）—— 未来对接复用（越接越快） */
    public static function mappingDict(): array
    {
        /* 🔄 G1：映射字典母本在策元 ⇒ 先引用；失败降级本地 */
        try {
            require_once __DIR__ . '/../../core/RefReadService.php';
            $rows = RefReadService::read('field_mappings', ['status' => 'confirmed']);
            if (is_array($rows)) {
                usort($rows, fn($a, $b) => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
                return array_slice(array_map(fn($r) => [
                    'source' => $r['source'] ?? '', 'source_desc' => $r['source_desc'] ?? '',
                    'target_table' => $r['target_table'] ?? '', 'target_field' => $r['target_field'] ?? '',
                    'note' => $r['note'] ?? '',
                ], $rows), 0, 100);
            }
        } catch (Throwable $e) { }
        error_log('[G1] field_mappings 字典引用失败，降级本地');
        return Database::pdo()->query("SELECT source, source_desc, target_table, target_field, note FROM field_mappings WHERE status = 'confirmed' ORDER BY id DESC LIMIT 100")->fetchAll();
    }

    /** 规则降级映射（关键词匹配：字段名+描述；category 优先于 code，避免 group 误入 code） */
    private static function ruleMapFields(array $fields): array
    {
        $rules = [
            'category' => ['分类', '类别', '组', 'category', 'class'],
            'code'   => ['料号', '物料号', '编码', 'material', 'product', 'number'],
            'name'   => ['品名', '名称', '描述', 'description', 'name', 'text'],
            'unit'   => ['单位', '计量', 'unit', 'measure'],
            'spec'   => ['规格', '重量', 'weight', 'spec', 'size'],
            'price'  => ['价格', '成本', '单价', 'price', 'cost'],
            'stock'  => ['库存', '数量', 'stock', 'quantity', 'qty'],
            'origin' => ['产地', 'origin', 'source'],
        ];
        $out = [];
        foreach ($fields as $f) {
            $name = (string) ($f['name'] ?? '');
            $desc = (string) ($f['desc'] ?? '');
            $n = mb_strtolower($name);
            $hay = mb_strtolower($name . ' ' . $desc);
            // 名称类优先（描述/文本 → name），避免被 code 规则抢走
            if ((preg_match('/description|desc|text|品名|名称|描述/i', $n) || mb_strpos($hay, '品名') !== false || mb_strpos($hay, '名称') !== false || mb_strpos($hay, '描述') !== false)
                && !preg_match('/(number|code|no)$|料号|物料号/i', $n)) {
                $out[] = ['source' => $name, 'target' => 'materials.name', 'confidence' => 88, 'note' => '描述/名称字段'];
                continue;
            }
            // 编码类（物料号/料号，或 Product/Material 结尾/加 number 后缀）
            if (preg_match('/(material|product)(number|id|_?no)?$|料号|物料号|编码|code$/i', $n)) {
                $out[] = ['source' => $name, 'target' => 'materials.code', 'confidence' => 90, 'note' => '料号字段'];
                continue;
            }
            foreach ($rules as $target => $kws) {
                if (($target === 'code' || $target === 'name') && preg_match('/group|type|kind/i', $name)) {
                    continue;
                }
                foreach ($kws as $kw) {
                    if (mb_strpos($hay, mb_strtolower($kw)) !== false) {
                        $out[] = ['source' => $name, 'target' => 'materials.' . $target, 'confidence' => 85, 'note' => '关键词匹配：' . $kw];
                        break 2;
                    }
                }
            }
        }
        return array_slice($out, 0, 8);
    }

    /* ================= P3 双向供给（他们调我们 · 只读铁律） ================= */

    /** 我方只读 API 白名单（双向只读铁律：只列 GET，外部无写入口） */
    public const READONLY_APIS = [
        '智味' => [
            ['GET', '/api/v1/status', '引擎健康检查（ok/platform/ai/配方总数）'],
            ['GET', '/api/v1/todo-summary', '待办统计（待复核/待审核/待核定/未读邮件/过敏风险）'],
            ['GET', '/api/v1/me', '当前用户与组织上下文'],
            ['GET', '/api/v1/habits', '习惯画像与主动预判（predict）'],
            ['GET', '/api/v1/ingredients', '原料清单（料号/品名/分类/单位/库存）'],
            ['GET', '/api/v1/domain/stats?domain=rd', '研发域统计卡'],
            ['GET', '/api/v1/search/semantic?q=', '语义检索（相关文档）'],
        ],
        '策元' => [
            ['GET', '/api/v1/status', '引擎健康'],
            ['GET', '/api/v1/todo-summary', '待办统计（采购审批/工单/低库存）'],
            ['GET', '/api/v1/domain/stats?domain=pur', '采购域统计卡'],
        ],
    ];

    /** 生成供给契约（direction=out：我们向外部提供的数据面，全部只读） */
    public static function supplyGenerate(): array
    {
        $endpoints = [];
        foreach (self::READONLY_APIS as $engine => $eps) {
            foreach ($eps as [$method, $path, $desc]) {
                $endpoints[] = ['path' => $path, 'method' => 'GET', 'entity' => $engine,
                    'summary' => $desc, 'fields' => [['name' => '', 'desc' => $desc]]];
            }
        }
        $contract = [
            'source' => '鲜锋（智味×策元）对外供给',
            'auth' => ['type' => 'sign', 'note' => '引擎签名鉴权（HMAC-SHA256 + nonce 防重放）'],
            'direction' => 'out',
            'readonly' => true,
            'endpoints' => $endpoints,
        ];
        $pdo = Database::pdo();
        $st = $pdo->prepare("INSERT INTO integration_contracts (source_name, doc_type, contract, status, direction, created_by) VALUES ('对外供给·只读', 'supply', ?, 'confirmed', 'out', ?)");
        $st->execute([json_encode($contract, JSON_UNESCAPED_UNICODE), currentUser()['username'] ?? 'system']);
        return ['ok' => true, 'contract_id' => (int) $pdo->lastInsertId(), 'contract' => $contract, 'endpoint_count' => count($endpoints)];
    }

    /** 供给对接文档（给外部系统的对接说明，Markdown） */
    public static function supplyDoc(int $contractId): array
    {
        $row = self::find($contractId);
        if (!$row || ($row['direction'] ?? '') !== 'out') {
            return ['ok' => false, 'error' => '供给契约不存在'];
        }
        $c = json_decode($row['contract'], true);
        $lines = [
            '# 鲜锋 · 对外数据供给（只读对接说明）',
            '',
            '> 双向只读铁律：本对接面**只提供只读（GET）接口**，无任何写入入口。外部系统只能读取鲜锋数据，不能写入。',
            '> 鉴权：' . ($c['auth']['note'] ?? '签名鉴权') . '（由企业工作台签名代理统一签发，凭证不出浏览器）',
            '',
            '## 可用数据面（' . count($c['endpoints'] ?? []) . ' 个只读接口）',
            '',
            '| 引擎 | 方法 | 路径 | 说明 |',
            '|------|------|------|------|',
        ];
        foreach ($c['endpoints'] ?? [] as $e) {
            $lines[] = '| ' . ($e['entity'] ?? '') . ' | GET | `' . ($e['path'] ?? '') . '` | ' . ($e['summary'] ?? '') . ' |';
        }
        $lines[] = '';
        $lines[] = '## 调用示例（智味待办统计）';
        $lines[] = '```bash';
        $lines[] = 'curl -H "X-Sig-Ts: <ts>" -H "X-Sig-Nonce: <nonce>" -H "X-Sig-Sign: <hmac>" \'https://<host>/api/v1/todo-summary\'';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '> 数据落地的唯一合法路径：外部数据 → 原生数据湖 →（加工+二次权限验证确认）→ 业务库。任何不经湖、不经确认的直接写入均被禁止。';
        return ['ok' => true, 'markdown' => implode("\n", $lines), 'contract_id' => $contractId];
    }

    /** 供给契约列表（direction=out） */
    public static function supplyList(): array
    {
        return Database::pdo()->query("SELECT id, source_name, status, created_at FROM integration_contracts WHERE direction = 'out' ORDER BY id DESC LIMIT 20")->fetchAll();
    }
}
