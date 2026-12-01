<?php
/* ═══════════════════════════════════════════════════════════
   /api/smart · 智能录入统一网关（SmartEntry 组件后端 · 老路 2026-08-14）
   POST voice-fill  语音转写 AI 拆填：整句话 → 按字段清单拆解多字段
   POST extract     提取录入：图片或无规则文本 → 按勾选控件提取结构化数据
   ───────────────
   原则：AI 只出草案，人确认才落表单（后端只做提取，不写库——GET 无副作用铁律）
   复用 8080 AI 网关（模型池智能路由+降级）；密钥不下发前端（X-AI-Key 服务端持有）
   ═══════════════════════════════════════════════════════════ */
if (str_starts_with($path, '/api/smart/')) {
    require_once __DIR__ . '/../core/ModelRouter.php';
    require_once __DIR__ . '/../core/PromptService.php'; /* 提示词库（可编辑=可学习自增长 · 老路 2026-08-18）：无 key/停用回退代码默认 */
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    @ini_set('max_execution_time', '300');
    @set_time_limit(300);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 网关调用封装：转发到统一 AI 网关（模型池路由+降级；X-AI-Key 服务端持有）
       $modelId: 指定模型池 id（图片提取走 vision 视觉模型，默认 null=智能路由 llm）
       2026-08-18 配置粒度治理：网关地址/密钥从 config/engines.php 读（不硬编码，env 可覆盖） */
    $gatewayAsk = function (array $messages, int $maxTokens = 2048, ?int $modelId = null) {
        $gwCfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        $payload = ['messages' => $messages, 'max_tokens' => $maxTokens];
        if ($modelId !== null) { $payload['model_id'] = $modelId; }
        $base = (string) ($gwCfg['gateway_base'] ?? 'http://127.0.0.1:8080/api/ai-gateway/v1');
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . (string) ($gwCfg['secret'] ?? 'xianfeng-sso-2026-0813')],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        if ($code !== 200 || !$j) { return ['ok' => false, 'error' => '网关无响应（HTTP ' . $code . '）']; }
        $content = $j['choices'][0]['message']['content'] ?? '';
        if ($content === '') { return ['ok' => false, 'error' => '模型无输出']; }
        return ['ok' => true, 'content' => $content];
    };

    /* 从 AI 回复中稳健提取 JSON 对象 */
    $pickJson = function (string $txt): ?array {
        if (preg_match('/\{.*\}/s', $txt, $m)) { $txt = $m[0]; }
        $j = json_decode($txt, true);
        return is_array($j) ? $j : null;
    };

    /* 字段清单清洗：[{name,label,type?,enum_options?}] → 只保留 name/label/type/enum_options 白名单，防注入
       小八核验 2026-08-18：补 type——convert 模板 type 不再恒 text（日期/数字靠 type 语义） */
    $cleanFields = function (array $fields): array {
        $out = [];
        $TYPES = ['text', 'number', 'date', 'select', 'textarea', 'tel', 'email'];
        foreach ($fields as $f) {
            if (!is_array($f)) { continue; }
            $name = trim((string) ($f['name'] ?? ''));
            $label = trim((string) ($f['label'] ?? $name));
            if ($name === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) { continue; }
            $item = ['name' => $name, 'label' => $label, 'type' => in_array((string) ($f['type'] ?? 'text'), $TYPES, true) ? (string) $f['type'] : 'text'];
            $eo = trim((string) ($f['enum_options'] ?? ''));
            if ($eo !== '' && strlen($eo) <= 6000 && json_decode($eo, true) !== null) { $item['enum_options'] = $eo; }
            $out[] = $item;
        }
        return $out;
    };

    /* ① 语音转写 AI 拆填：一句话 → 拆到多个字段（直接录入走前端，无需后端） */
    if ($path === '/api/smart/voice-fill' && $method === 'POST') {
        $text = trim((string) ($body['text'] ?? ''));
        $fields = $cleanFields((array) ($body['fields'] ?? []));
        if ($text === '') { json_out(['ok' => false, 'error' => '转写内容为空']); }
        if (!$fields) { json_out(['ok' => false, 'error' => '无可用字段']); }
        $fList = implode('、', array_map(fn ($f) => $f['label'] . '(' . $f['name'] . ')' . (!empty($f['enum_options']) ? '，可选:' . $f['enum_options'] : ''), $fields));
        /* 提示词库注入（可编辑=可学习自增长 · 老路 2026-08-18）；无配置回退代码默认
           小八核验 2026-08-18：语音/照片/表格识别一贯之——枚举字段值必须从枚举里选（防 LLM 编造枚举外值） */
        $sys = PromptService::get(db(), 'smart_voice_fill',
            '你是鲜锋表单的智能录入助手。用户说出一条内容，请按给定字段拆解填入。'
            . '只输出一个 JSON 对象，键必须用字段的 name，值为对应内容；识别不到的字段不输出；'
            . '字段有枚举可选值时，值**必须从枚举里选最匹配的**（如 申请来源=语音/MRP/手工…），无对应不填；'
            . '数值类字段输出数字；单位/规格等保留原文。不要输出任何解释。');
        $r = $gatewayAsk([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => "字段清单：{$fList}\n用户话术：{$text}"],
        ]);
        if (!$r['ok']) { json_out($r); }
        $vals = $pickJson($r['content']);
        if ($vals === null) { json_out(['ok' => false, 'error' => 'AI 返回格式异常', 'raw' => mb_substr($r['content'], 0, 200)]); }
        /* 只保留清单内字段（白名单过滤） */
        $names = array_flip(array_column($fields, 'name'));
        $vals = array_intersect_key($vals, $names);
        json_out(['ok' => true, 'fields' => $vals]);
    }

    /* ② 提取录入（老路两步人机协作逻辑 2026-08-18）：
       step=ocr     图片 → 视觉模型提取文字（散乱可接受）→ 返回文字给人看（人核对修正）
       step=convert 文字(md) + 表单结构模板(含枚举说明) → LLM 转主子表 JSON → 后台验证 → 返回 fields+sub 回填
       语音/照片/表格识别一贯之：先出文字给人看 → 确认 → 带枚举说明转 JSON → 回填 */
    if ($path === '/api/smart/extract' && $method === 'POST') {
        $fields = $cleanFields((array) ($body['fields'] ?? []));
        $step = (string) ($body['step'] ?? 'convert');
        $image = (string) ($body['image'] ?? '');
        $text = trim((string) ($body['text'] ?? ''));
        if ($image === '' && $text === '') { json_out(['ok' => false, 'error' => '请提供图片或文本']); }
        if ($image !== '' && !str_starts_with($image, 'data:image/')) { json_out(['ok' => false, 'error' => '图片格式须为 data URL']); }
        /* ========== 第一步（ocr）：视觉模型提取文字给人看 ========== */
        $material = '';
        if ($image !== '') {
            $ocrPrompt = PromptService::get(db(), 'smart_extract_ocr',
                '识别这张图片，提取上面**所有**文字，用 Markdown 格式输出（表格用 | 列 | 格式，标题用 #，字段名与值分行）。保留原有排版结构，不要遗漏任何文字。');
            $vAny = ModelRouter::askAny('vision', [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $ocrPrompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $image]],
                ],
            ]], ['temperature' => 0.1, 'max_tokens' => 2000]);
            if (!$vAny) { json_out(['ok' => false, 'error' => '视觉识别暂不可用（模型池全部无返回）']); }
            $material = trim((string) $vAny['content']);
            /* 去除 ```markdown 包裹（视觉可能带代码块标记） */
            $material = preg_replace('/^```(?:markdown|md)?\s*/', '', $material);
            $material = preg_replace('/\s*```$/', '', $material);
            if ($step === 'ocr') {
                json_out(['ok' => true, 'text' => $material, 'step' => 'ocr']);
            }
        } else {
            $material = mb_substr($text, 0, 4000);
        }
        /* ========== 第二步（convert）：文字 + 表单结构模板(含枚举说明) → LLM 转 JSON ========== */
        if (!$fields && !($body['subs'] ?? [])) { json_out(['ok' => false, 'error' => '请先勾选目标控件']); }
        /* 构建表单结构模板（含枚举样例）：{字段: {label,type,enum[]}, 子表: {列: {label,type}}} */
        $tmpl = ['fields' => [], 'sub' => []];
        foreach ($fields as $f) {
            $fn = (string) $f['name'];
            $fl = (string) $f['label'];
            $eo = (string) ($f['enum_options'] ?? ($f['enum'] ?? ''));
            if ($eo !== '' && strpos($eo, 'columns') !== false) {
                /* 子表字段 */
                $cols = json_decode($eo, true);
                $subCols = [];
                foreach ((array) ($cols['columns'] ?? []) as $c) {
                    $subCols[(string) ($c['name'] ?? '')] = ['label' => (string) ($c['label'] ?? ''), 'type' => (string) ($c['type'] ?? 'text')];
                }
                $tmpl['sub'][$fn] = ['label' => $fl, 'columns' => $subCols];
            } else {
                $fld = ['label' => $fl, 'type' => (string) ($f['type'] ?? 'text')];
                if ($eo !== '' && $eo !== '[]') {
                    $ej = json_decode($eo, true);
                    if (is_array($ej) && $ej !== [] && isset($ej[0]) && !is_array($ej[0])) { $fld['enum'] = array_values(array_filter(array_map('strval', $ej))); }
                }
                $tmpl['fields'][$fn] = $fld;
            }
        }
        /* 子表结构（SE_SUBS 注入：master_field_defs subtable 字段定义）并入模板 sub */
        foreach ((array) ($body['subs'] ?? []) as $sb) {
            if (!is_array($sb)) { continue; }
            $sn = trim((string) ($sb['name'] ?? ''));
            if ($sn === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $sn)) { continue; }
            $cols = json_decode((string) ($sb['enum_options'] ?? ''), true);
            if (!is_array($cols) || !isset($cols['columns'])) { continue; }
            $subCols = [];
            foreach ((array) $cols['columns'] as $c) {
                $cn = (string) ($c['name'] ?? '');
                if ($cn === '') { continue; }
                $subCols[$cn] = ['label' => (string) ($c['label'] ?? $cn), 'type' => (string) ($c['type'] ?? 'text')];
            }
            if ($subCols) { $tmpl['sub'][$sn] = ['label' => (string) ($sb['label'] ?? $sn), 'columns' => $subCols]; }
        }
        $sys2 = PromptService::get(db(), 'smart_extract_convert',
            '你是企业业务表单的智能录入助手。下面给出【表单结构模板】（字段 name、含义 label、类型、枚举可选值）和【素材语义文本】。'
            . '请根据素材内容，按模板生成结构化 JSON，严格只输出 JSON（不要 markdown 包裹、不要任何解释）。'
            . '输出格式固定为：{"fields":{"字段name":"值"},"sub":{"子表name":[{列name:"值"},...]}}，没有子表时 sub 为 {}。'
            . '规则：1)fields/sub 的键**必须用模板里的字段 name / 子表列 name**，把素材内容智能填入语义最匹配的字段（如 单据编号→采购申请号、供应商/地址/合计→申请描述，可合并到一个文本字段）；'
            . '2)字段有枚举可选值（enum）时，值**必须从枚举里选最匹配的**（如 申请来源=语音/MRP/手工…），无对应不填；'
            . '3)素材里如果有表格/货物清单（多行明细），**必须**把每行填到 sub 的数组（行数=表格数据行数，这是重点不能省略），列键用子表列 name，素材列名（货品名称/数量/单价）语义对应子表列（物料/需求数量/参考价格）；'
            . '4)素材没有的信息不输出，绝不编造；5)日期提取为 YYYY-MM-DD、数值纯数字；6)单位/规格保留原文。'
            . "\n【输出示例（格式参照，键换成模板里的 name）】\n"
            . '{"fields":{"purchaserequisition":"CGDD-001","creationdate":"2026-08-18"},"sub":{"items":[{"material":"信管飞出纳记账软件","requestedquantity":"1","baseunit":"套","purchaserequisitionprice":"790.00"}]}}');
        $tmplJson = json_encode($tmpl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $llmR = ModelRouter::askAny('llm', [[
            'role' => 'user',
            'content' => $sys2 . "\n【表单结构模板】\n" . $tmplJson . "\n【素材语义文本】\n" . $material,
        ]], ['temperature' => 0.1, 'max_tokens' => 3000], 'pro');
        if (!$llmR) { json_out(['ok' => false, 'error' => 'AI 提取失败（无可用 LLM 模型）']); }
        $json = trim((string) $llmR['content']);
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $json, $m)) { $json = trim($m[1]); }
        $pos = strpos($json, '{');
        if ($pos > 0) { $json = substr($json, $pos); }
        $vals = json_decode($json, true);
        if (!is_array($vals)) { json_out(['ok' => false, 'error' => 'AI 返回无法解析：' . mb_substr($json, 0, 160)]); }
        /* 第三步：后台验证（老路：验证导入）——LLM 已按模板生成，后台做白名单+枚举校验+别名兜底 */
        /* 字段白名单：模板字段 name → 模板定义 */
        $fldDef = $tmpl['fields'];
        $subDef = $tmpl['sub'];
        $rawFields = is_array($vals['fields'] ?? null) ? $vals['fields'] : [];
        $outFields = [];
        foreach ($rawFields as $k => $v) {
            $kk = (string) $k;
            $target = isset($fldDef[$kk]) ? $kk : '';
            /* 兜底：label 模糊匹配到字段 name */
            if ($target === '') {
                foreach ($fldDef as $fn => $fd) {
                    $lb = (string) ($fd['label'] ?? '');
                    if ($lb !== '' && (mb_strpos($kk, $lb) !== false || mb_strpos($lb, $kk) !== false)) { $target = $fn; break; }
                }
            }
            if ($target === '') { continue; } /* 未识别字段丢弃 */
            $val = is_scalar($v) ? (string) $v : '';
            /* 枚举校验：字段有 enum → 值必须命中（未命中则尝试包含匹配，仍不中丢弃） */
            if (isset($fldDef[$target]['enum']) && $val !== '') {
                $enum = $fldDef[$target]['enum'];
                if (!in_array($val, $enum, true)) {
                    $hit = '';
                    foreach ($enum as $ev) { if ($ev !== '' && (mb_strpos($val, $ev) !== false || mb_strpos($ev, $val) !== false)) { $hit = $ev; break; } }
                    $val = $hit; /* 未命中→空（不填） */
                }
            }
            if ($val !== '') { $outFields[$target] = $val; }
        }
        /* 子表验证：sub 行键白名单（子表列 name）+ 值清理 */
        $outSub = [];
        if (is_array($vals['sub'] ?? null)) {
            foreach ($vals['sub'] as $subKey => $rows) {
                if (!is_array($rows) || !isset($subDef[$subKey])) { continue; }
                $colDef = $subDef[$subKey]['columns'];
                $cleanRows = [];
                foreach ($rows as $r) {
                    if (!is_array($r)) { continue; }
                    $clean = [];
                    foreach ($r as $ck => $cv) {
                        $kk = (string) $ck;
                        $target = isset($colDef[$kk]) ? $kk : '';
                        /* 兜底：子表列 label 模糊匹配 */
                        if ($target === '') {
                            foreach ($colDef as $cn => $cd) {
                                $lb = (string) ($cd['label'] ?? '');
                                if ($lb !== '' && (mb_strpos($kk, $lb) !== false || mb_strpos($lb, $kk) !== false)) { $target = $cn; break; }
                            }
                        }
                        if ($target === '') { continue; } /* 未识别列丢弃 */
                        $clean[$target] = is_scalar($cv) ? (string) $cv : '';
                    }
                    if (count($clean) > 0) { $cleanRows[] = $clean; }
                }
                if ($cleanRows) { $outSub[$subKey] = $cleanRows; }
            }
        }
        /* 兜底：LLM 未输出 sub 但素材（md）含表格 → 后台解析 Markdown 表格生成子表行（老路：表格识别一贯之） */
        if (!$outSub && $subDef && $material !== '' && strpos($material, '|') !== false) {
            foreach ($subDef as $subKey => $sd) {
                /* 解析 md 表格：找含 | 的行，首行为表头 */
                $lines = preg_split('/\R/', $material);
                $tableStart = -1;
                foreach ($lines as $li => $ln) {
                    $t = trim($ln);
                    if (strpos($t, '|') !== false && preg_match('/\|.*\|/', $t)) { $tableStart = $li; break; }
                }
                if ($tableStart < 0) { continue; }
                /* 表头行 */
                $headerLine = trim($lines[$tableStart]);
                $headerCells = array_map('trim', explode('|', trim($headerLine, '|')));
                /* 跳过分隔行（---） */
                $dataRows = [];
                for ($li = $tableStart + 1; $li < count($lines); $li++) {
                    $t = trim($lines[$li]);
                    if (strpos($t, '|') === false) { continue; }
                    if (preg_match('/^\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+$/', $t)) { continue; } /* 分隔行 */
                    $cells = array_map('trim', explode('|', trim($t, '|')));
                    if (count($cells) >= 2 && trim(implode('', $cells)) !== '') { $dataRows[] = $cells; }
                }
                $colDef = $sd['columns'];
                foreach ($dataRows as $cells) {
                    $clean = [];
                    foreach ($headerCells as $hi => $hc) {
                        if ($hc === '' || !isset($cells[$hi])) { continue; }
                        /* 表头中文列名 → 子表列 name（label 模糊匹配） */
                        $target = '';
                        foreach ($colDef as $cn => $cd) {
                            $lb = (string) ($cd['label'] ?? '');
                            if ($lb !== '' && (mb_strpos($hc, $lb) !== false || mb_strpos($lb, $hc) !== false)) { $target = $cn; break; }
                        }
                        if ($target === '') {
                            /* 语义映射：货品名称→物料、数量→需求数量、单价→参考价格、金额→金额（无列则丢） */
                            $semMap = ['货品名称' => 'material', '品名' => 'material', '物料' => 'material', '名称' => 'material',
                                '数量' => 'requestedquantity', '需求数量' => 'requestedquantity',
                                '单位' => 'baseunit', '单价' => 'purchaserequisitionprice', '价格' => 'purchaserequisitionprice',
                                '金额' => 'netvalue', '合计' => 'netvalue', '序号' => 'purchaserequisitionitem', '行' => 'purchaserequisitionitem'];
                            foreach ($semMap as $sk => $sv) {
                                if ($sv !== '' && (mb_strpos($hc, $sk) !== false || mb_strpos($sk, $hc) !== false) && isset($colDef[$sv])) { $target = $sv; break; }
                            }
                        }
                        if ($target !== '' && $cells[$hi] !== '') { $clean[$target] = $cells[$hi]; }
                    }
                    if (count($clean) > 0) { $cleanRows2[] = $clean; }
                }
                if (!empty($cleanRows2)) { $outSub[$subKey] = $cleanRows2; }
            }
        }
        json_out(['ok' => true, 'fields' => $outFields, 'sub' => $outSub, 'raw' => $rawFields]);
    }

    /* ③ 子表导入：CSV/TSV/JSON/文本 → AI 转 [{列name:值}] → 预览追加（老路 2026-08-14） */
    if ($path === '/api/smart/sub-import' && $method === 'POST') {
        $content = trim((string) ($body['content'] ?? ''));
        $cols = $cleanFields((array) ($body['columns'] ?? []));
        if ($content === '') { json_out(['ok' => false, 'error' => '内容为空']); }
        if (!$cols) { json_out(['ok' => false, 'error' => '缺少子表列定义']); }
        $cList = implode('、', array_map(fn ($c) => $c['label'] . '(' . $c['name'] . ')', $cols));
        $sys = PromptService::get(db(), 'smart_sub_import',
            '你是鲜锋系统子表数据转换助手。把用户粘贴的 CSV/TSV/表格/JSON/文本内容，转换成子表行数据。'
            . '只输出一个 JSON 数组，每个元素是一个对象，键必须用给定列名的 name；'
            . '首行是表头则按表头对应列，无表头则按顺序对应；数值列输出数字；空行忽略；最多输出 200 行。不要输出任何解释。');
        $r = $gatewayAsk([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => "子表列：{$cList}\n内容：\n" . mb_substr($content, 0, 7000)],
        ], 3000);
        if (!$r['ok']) { json_out($r); }
        $rows = [];
        if (preg_match('/\[.*\]/s', $r['content'], $m)) { $rows = json_decode($m[0], true); }
        if (!is_array($rows)) { json_out(['ok' => false, 'error' => 'AI 返回格式异常', 'raw' => mb_substr($r['content'], 0, 200)]); }
        /* 白名单过滤：只保留列内字段 + 限定 200 行 */
        $names = array_flip(array_column($cols, 'name'));
        $clean = [];
        foreach (array_slice($rows, 0, 200) as $r2) {
            if (!is_array($r2)) { continue; }
            $clean[] = array_intersect_key($r2, $names);
        }
        json_out(['ok' => true, 'rows' => $clean, 'count' => count($clean)]);
    }

    /* ④ 联动回填查主数据：/api/smart/lookup?form=f-raw-master&by=code&val=xxx（只读，GET 无副作用） */
    if ($path === '/api/smart/lookup' && $method === 'GET') {
        $pdo = db();
        $form = trim((string) ($_GET['form'] ?? ''));
        $by = trim((string) ($_GET['by'] ?? 'code'));
        $val = trim((string) ($_GET['val'] ?? ''));
        if ($form === '' || $val === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9\-_]*$/', $form) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $by)) { json_out(['ok' => false, 'error' => '参数非法']); }
        $st = $pdo->prepare('SELECT entity FROM form_defs WHERE code=?'); $st->execute([$form]);
        $entity = $st->fetchColumn();
        if (!$entity) { json_out(['ok' => false, 'error' => '表单不存在']); }
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity=? AND json_extract(data_json, '$." . $by . "')=? ORDER BY id DESC LIMIT 1");
        $st->execute([$entity, $val]);
        $raw = $st->fetchColumn();
        if ($raw === false) { json_out(['ok' => true, 'record' => null]); }
        $rec = json_decode((string) $raw, true) ?: [];
        /* 只返回非数组字段（避免子表/大对象） */
        $rec = array_filter($rec, fn ($v) => !is_array($v));
        json_out(['ok' => true, 'record' => $rec]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
