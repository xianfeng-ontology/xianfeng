<?php
/* 🎤 VoiceCmd · 语音指令解析核心（平台共享 · 参数化目标解析器 · 老路 2026-08-14）
   ─────────────────────────────────────────────────────────────
   B 止血：消除各系统 routes/voice.php 复制漂移——指令解析逻辑一份，
   open 目标匹配由各系统注入回调（各自的目标清单不同）。
   用法（各系统 routes/voice.php）：
     require_once __DIR__ . '/../core/voice-cmd.php';
     $result = VoiceCmd::parse($text, $engineKey, function(string $target) use ($pdo): array {
         // 返回 ['url'=>..,'found'=>..]（找不到 url 给空）
     });
     json_out($result);
   返回：['ok'=>true, 'cmd'=>[action,target,value,url], 'plain'=>..]
   ───────────────────────────────────────────────────────────── */
if (!class_exists('VoiceCmd', false)) {

require_once __DIR__ . '/PromptService.php'; /* 提示词库注入（可编辑=可学习自增长） */

class VoiceCmd
{
    /** 解析语音指令 → 结构化动作；$resolveOpen 回调做 open 目标匹配 */
    public static function parse(string $text, string $engineKey, callable $resolveOpen): array
    {
        if (trim($text) === '') { return ['ok' => false, 'error' => '指令为空']; }
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);
        $r = self::gatewayAsk($engineKey, [
            ['role' => 'system', 'content' => \PromptService::get(\Database::pdo(), 'voice_cmd_parse',
                '你是鲜锋智能语音助手的指令解析器。把用户语音指令解析成结构化 JSON 对象，只输出 JSON，不要解释。'
                . '动作类型：'
                . '1) 打开某个功能/表单/页面 → {"action":"open","target":"功能中文名，如 原料主数据"}；'
                . '2) 要填写某个字段 → {"action":"fill","target":"字段中文名，如 原料名称"}；'
                . '3) 点击提交/保存/确定/下一步 → {"action":"click","target":"提交"}；'
                . '4) 新建某类业务单据（说了一句完整业务内容：今天/采购/销售/生产 + 物料/数量/单位/条件等）→ {"action":"create","doc_type":"单据中文名，如 采购订单","fields":{"物料":"牛肉","数量":"500","单位":"kg","存储条件":"冷藏"}}——fields 用业务中文名做键，值从语句中提取；'
                . '5) 其他问答或听不清 → {"action":"ask","value":"你的回答或转述"}。'
                . 'target 一律用自然语言中文名称，不要用字段编码。')],
            ['role' => 'user', 'content' => '用户指令：' . mb_substr($text, 0, 200)],
        ]);
        if (!$r['ok']) { return $r; }
        $cmd = [];
        if (preg_match('/\{.*\}/s', $r['content'], $m)) { $cmd = json_decode($m[0], true); }
        if (!is_array($cmd) || empty($cmd['action'])) { return ['ok' => false, 'error' => 'AI 无法解析该指令', 'raw' => mb_substr($r['content'], 0, 120)]; }
        $action = (string) $cmd['action'];
        /* 🔴 create 已加入白名单（2026-08-18 语音→智能填报）：漏加则被静默降级为 ask */
        if (!in_array($action, ['open', 'fill', 'click', 'create', 'ask'], true)) { $action = 'ask'; }
        $cmd['action'] = $action;
        $cmd['target'] = trim((string) ($cmd['target'] ?? ''));
        $cmd['value'] = trim((string) ($cmd['value'] ?? ''));
        $plain = '';

        if ($action === 'open') {
            $t = (string) $cmd['target'];
            $hit = ['url' => '', 'found' => ''];
            if ($t !== '') {
                $hit = $resolveOpen($t);          /* 各系统注入目标解析（form_defs/app_defs/页面） */
                $hit = is_array($hit) ? $hit : [];
            }
            $url = (string) ($hit['url'] ?? '');
            $found = (string) ($hit['found'] ?? '');
            $cmd['url'] = $url;
            $plain = $url !== '' ? '打开「' . ($found ?: $t) . '」' : '未找到功能「' . $t . '」——试试说全名';
        } elseif ($action === 'fill') {
            $plain = '填写「' . ($cmd['target'] ?: '目标字段') . '」——已定位控件，请说内容';
        } elseif ($action === 'click') {
            $plain = '点击「' . ($cmd['target'] ?: '提交') . '」';
        } elseif ($action === 'create') {
            /* 语音→智能填报：doc_type 中文名 + fields 实体 → 由各系统注入回调解析成目标表单+预填
               （doc_type→本体叶子→f-code 用确定性 PHP 查表，非 LLM） */
            $dt = (string) ($cmd['doc_type'] ?? '');
            $fields = is_array($cmd['fields'] ?? null) ? $cmd['fields'] : [];
            $hit = ['url' => '', 'found' => '', 'prefill' => []];
            if ($dt !== '') {
                $hit = $resolveOpen('__CREATE__' . $dt . '__' . json_encode($fields, JSON_UNESCAPED_UNICODE));
                $hit = is_array($hit) ? $hit : [];
            }
            $cmd['url'] = (string) ($hit['url'] ?? '');
            $cmd['prefill'] = (array) ($hit['prefill'] ?? $fields);
            $cmd['found'] = (string) ($hit['found'] ?? '');
            $plain = $cmd['url'] !== ''
                ? '新建「' . ($cmd['found'] ?: $dt) . '」：已预填 ' . implode('、', array_map(fn($k, $v) => $k . '=' . $v, array_keys($cmd['prefill']), $cmd['prefill'])) . '，请确认后保存'
                : '未找到单据类型「' . $dt . '」——试试说「采购订单/销售订单/生产订单」';
        } else {
            $plain = $cmd['value'] !== '' ? $cmd['value'] : '你说的是：' . $text;
        }
        return ['ok' => true, 'cmd' => $cmd, 'plain' => $plain];
    }

    /** AI 网关调用封装（X-AI-Key 服务端持有，复用 8080 模型池智能路由） */
    private static function gatewayAsk(string $engineKey, array $messages, int $maxTokens = 1000): array
    {
        $base = 'http://127.0.0.1:8080/api/ai-gateway/v1';
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $engineKey],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        if ($code !== 200 || !$j) { return ['ok' => false, 'error' => '网关无响应（HTTP ' . $code . '）']; }
        $content = $j['choices'][0]['message']['content'] ?? '';
        if ($content === '') { return ['ok' => false, 'error' => '模型无输出']; }
        return ['ok' => true, 'content' => $content];
    }

    /* ================= 语音→智能填报（create 动作 · 2026-08-18） ================= */

    /** 单位别名归一：口语单位 → 标准单位（公斤/kg/千克→kg；箱/件→箱；吨/t→t…）
     *  预填时单位字段若是下拉字典，必须命中字典值，否则预填静默失败 */
    private static $UNIT_ALIAS = [
        '公斤' => 'kg', '千克' => 'kg', 'kg' => 'kg', 'KG' => 'kg', 'Kg' => 'kg',
        '克' => 'g', 'g' => 'g',
        '吨' => 't', 't' => 't', 'T' => 't',
        '升' => 'L', 'l' => 'L', 'L' => 'L', '毫升' => 'ml', 'ml' => 'ml',
        '箱' => '箱', '件' => '箱', '盒' => '盒', '包' => '包', '袋' => '袋', '个' => '个', '瓶' => '瓶',
    ];

    /** 字段名别名归一：业务口语 → 表单字段中文名（实体提取的键 → master_field_defs field_label）
     *  生产订单字段天然含 物料/总数量/生产单位；采购单据头为 供应商/订单名称（明细在子表，暂不预填） */
    private static $FIELD_ALIAS = [
        '物料' => '物料', '材料' => '物料', '品名' => '物料', '商品' => '物料',
        '数量' => '数量', '斤数' => '数量', '总数量' => '数量',
        '单位' => '单位', '计量单位' => '单位', '生产单位' => '单位',
        '存储条件' => '存储条件', '存储方式' => '存储条件', '储存条件' => '存储条件',
        '供应商' => '供应商', '供货商' => '供应商',
        '客户' => '客户', '售达方' => '客户', '货物接收方' => '货物接收方',
        '价格' => '价格', '单价' => '价格', '金额' => '金额', '总金额' => '金额',
        '日期' => '日期', '交货日期' => '交货日期', '工厂' => '工厂', '存储位置' => '存储位置',
    ];

    /**
     * create 动作的确定性解析（🔴 非 LLM——doc_type 中文 → 表单 f-code 用 PHP 查表）
     * @param PDO $pdo
     * @param string $docType  LLM 输出的单据中文名（如「采购订单」）
     * @param array $fields    LLM 输出的实体（业务中文键 → 值，如 物料=牛肉/数量=500/单位=kg）
     * @param array $opts      ['form_codes' => [f-code => 表单中文名], 'category_map' => [doc_type中文 => 叶子code], 'form_fields' => [f-code => [字段中文名 => 字段名]]]
     * @return array ['url'=>..,'found'=>..,'prefill'=>[字段名=>值],'warns'=>[提示]]
     */
    public static function resolveCreate(\PDO $pdo, string $docType, array $fields, array $opts): array
    {
        $formCodes = (array) ($opts['form_codes'] ?? []);
        $catMap = (array) ($opts['category_map'] ?? []);
        $formFields = (array) ($opts['form_fields'] ?? []);
        $ret = ['url' => '', 'found' => '', 'prefill' => [], 'warns' => [], 'category' => ''];

        /* 1) doc_type 中文 → 表单 f-code（确定性查表） */
        $fCode = '';
        foreach ($formCodes as $code => $name) {
            if (mb_strpos($docType, $name) !== false || mb_strpos($name, $docType) !== false) { $fCode = $code; $ret['found'] = $name; break; }
        }
        if ($fCode === '') { $ret['warns'][] = '未找到单据类型「' . $docType . '」（支持：' . implode('/', array_values($formCodes)) . '）'; return $ret; }
        $ret['url'] = '/form.php?f=' . $fCode;
        /* 2) doc_type → 分类本体叶子（孙项归属用） */
        foreach ($catMap as $cn => $leaf) { if (mb_strpos($docType, $cn) !== false) { $ret['category'] = $leaf; break; } }
        /* 3) 实体字段映射：业务中文键 → 表单字段名（field_label 匹配）+ 值归一 */
        $fmap = (array) ($formFields[$fCode] ?? []);
        foreach ($fields as $k => $v) {
            $vk = self::$FIELD_ALIAS[$k] ?? $k;
            $fn = '';
            foreach ($fmap as $label => $name) { if ($vk === $label || mb_strpos($label, $vk) !== false) { $fn = $name; break; } }
            if ($fn === '') { $ret['warns'][] = '字段「' . $k . '」在表单无对应项，已忽略'; continue; }
            $vv = trim((string) $v);
            /* 单位归一：键含「单位」或值命中单位别名 */
            if (mb_strpos($k, '单位') !== false || isset(self::$UNIT_ALIAS[$vv])) {
                $vv = self::$UNIT_ALIAS[$vv] ?? $vv;
            }
            $ret['prefill'][$fn] = $vv;
        }
        return $ret;
    }
}
}
