<?php
/**
 * 智味 · AskEngine —— 全局智能问数编排器（P2 移植 · 适配 zhiwei 架构）
 * 来源：参考 plmsys AskEngine 设计，数据源改为 zhiwei generic_records（entity + data_json）
 * 路由：规则快速通道（正则）→ LLM 函数选择通道 → null（交还 AiAssistant）
 * 安全：全部经 QueryExecutor 只读校验 + Perm 行级过滤（admin 全放行）
 * AI 铁律：AI 只出草案、人工确认才上线；问数只读不写
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/QueryExecutor.php';
require_once __DIR__ . '/EntityService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class AskEngine`（平台级治本）。 */
if (class_exists('AskEngine', false)) { return; }


class AskEngine
{
    /** 通用列名中文映射（结果表头友好化） */
    private const COL = [
        'code' => '编码', 'name' => '名称', 'status' => '状态', 'type' => '类型', 'unit' => '单位',
        'price' => '价格', 'quantity' => '数量', 'category' => '品类', 'contact' => '联系人',
        'supplier' => '供应商', 'buyer' => '采购员', 'date' => '日期', 'remark' => '备注',
        'title' => '标题', 'content' => '内容', 'entity' => '实体', 'created_by' => '创建人',
        'created_at' => '创建时间', 'updated_at' => '更新时间', 'total' => '合计', 'cnt' => '数量',
        'days' => '天数', 'expiry_date' => '到期日', 'issue_date' => '发证日', 'cert_no' => '证书编号',
        'entity_name' => '实体名', 'allergen' => '过敏原', 'allergen_note' => '过敏原说明',
        'spec' => '规格', 'batch_no' => '批次号', 'qty' => '数量', 'amount' => '金额',
    ];

    /** 函数注册表（zhiwei 现有实体） */
    private static function functions(): array
    {
        return [
            'po_list' => [
                'name' => '采购单列表', 'entity' => 'po_order',
                'desc' => '采购订单列表（可选关键词 supplier/buyer，如"xx供应商的采购单"）',
                'sql' => "SELECT id, json_extract(data_json,'$.code') AS code, json_extract(data_json,'$.supplier') AS supplier, json_extract(data_json,'$.buyer') AS buyer, json_extract(data_json,'$.date') AS date, json_extract(data_json,'$.status') AS status FROM generic_records WHERE entity='po_order' {scope} ORDER BY id DESC LIMIT {limit}",
            ],
            'po_by_supplier' => [
                'name' => '供应商采购单', 'entity' => 'po_order',
                'desc' => '按供应商查采购单（参数 keyword 供应商名）',
                'sql' => "SELECT id, json_extract(data_json,'$.code') AS code, json_extract(data_json,'$.supplier') AS supplier, json_extract(data_json,'$.date') AS date, json_extract(data_json,'$.status') AS status FROM generic_records WHERE entity='po_order' AND json_extract(data_json,'$.supplier') LIKE ? {scope} ORDER BY id DESC LIMIT {limit}",
                'params' => fn(array $p) => ['%' . (string) ($p['keyword'] ?? '') . '%'],
            ],
            'research_list' => [
                'name' => '研发台账列表', 'entity' => 'research_note',
                'desc' => '研发记录列表（台账）',
                'sql' => "SELECT id, json_extract(data_json,'$.title') AS title, json_extract(data_json,'$.status') AS status, json_extract(data_json,'$.created_by') AS created_by FROM generic_records WHERE entity='research_note' {scope} ORDER BY id DESC LIMIT {limit}",
            ],
            'cert_list' => [
                'name' => '证书列表', 'entity' => 'certificate',
                'desc' => '证件/证书档案列表（按创建时间倒序）',
                'sql' => "SELECT id, json_extract(data_json,'$.title') AS title, json_extract(data_json,'$.cert_no') AS cert_no, json_extract(data_json,'$.status') AS status FROM generic_records WHERE entity='certificate' {scope} ORDER BY id DESC LIMIT {limit}",
            ],
            'cert_expiry' => [
                'name' => '证书临期', 'entity' => 'certificate',
                'desc' => '证书 30 天内到期或已过期（"哪些证书快到期"）',
                'sql' => "SELECT id, json_extract(data_json,'$.title') AS title, json_extract(data_json,'$.expiry_date') AS expiry_date FROM generic_records WHERE entity='certificate' AND json_extract(data_json,'$.expiry_date') != '' AND json_extract(data_json,'$.expiry_date') <= date('now','+30 days') {scope} ORDER BY json_extract(data_json,'$.expiry_date') LIMIT {limit}",
            ],
            'count_by_entity' => [
                'name' => '数据量统计', 'entity' => '',
                'desc' => '各业务实体记录数统计（"系统有多少数据"）',
                'sql' => "SELECT entity, COUNT(*) AS cnt FROM generic_records GROUP BY entity ORDER BY cnt DESC LIMIT {limit}",
            ],
            'recent_po' => [
                'name' => '最近采购', 'entity' => 'po_order',
                'desc' => '最近的采购订单（"最近采购/最新采购单"）',
                'sql' => "SELECT id, json_extract(data_json,'$.code') AS code, json_extract(data_json,'$.supplier') AS supplier, json_extract(data_json,'$.date') AS date, json_extract(data_json,'$.status') AS status FROM generic_records WHERE entity='po_order' {scope} ORDER BY id DESC LIMIT {limit}",
            ],
            'po_pending' => [
                'name' => '审批中采购', 'entity' => 'po_order',
                'desc' => '审批中/待审的采购订单（"哪些采购单在审批"）',
                'sql' => "SELECT id, json_extract(data_json,'$.code') AS code, json_extract(data_json,'$.supplier') AS supplier, json_extract(data_json,'$.status') AS status FROM generic_records WHERE entity='po_order' AND json_extract(data_json,'$.status')='pending' {scope} ORDER BY id DESC LIMIT {limit}",
            ],
        ];
    }

    /**
     * 主路由：问数命中返回结果数组，未命中返回 null（交还 AiAssistant）
     */
    public static function route(string $query, array $user = []): ?array
    {
        $q = trim($query);
        if ($q === '') { return null; }

        // ① 规则快速通道
        $rule = self::ruleMatch($q);
        if ($rule !== null) {
            return self::dispatch($rule['fn'], $rule['params'], $q, $user, 'rules');
        }

        // ② 关键词通道：函数描述匹配（免 LLM，快速可用）
        $fn = self::keywordMatch($q);
        if ($fn !== null) {
            return self::dispatch($fn['fn'], $fn['params'], $q, $user, 'keyword');
        }
        return null;
    }

    /* ================= ① 规则通道 ================= */
    private static function ruleMatch(string $q): ?array
    {
        // 证书临期
        if (preg_match('/(证书|证件|资质)/u', $q) && preg_match('/(到期|临期|快到期|过期|即将到期)/u', $q)) {
            return ['fn' => 'cert_expiry', 'params' => []];
        }
        // 最近采购（优先：先于供应商匹配，避免"最近的采购单"被当供应商）
        if (preg_match('/(最近|最新|近期的?)(?:的)?(?:采购|订单|采购单)/u', $q)) {
            return ['fn' => 'recent_po', 'params' => []];
        }
        // 审批中采购
        if (preg_match('/(采购|订单).*?(审批中|待审|待批|pending)/u', $q) || preg_match('/(审批中|待审|待批).*?(采购|订单)/u', $q)) {
            return ['fn' => 'po_pending', 'params' => []];
        }
        // 供应商采购单（明确"XX的采购单"或"XX供应商的采购"才匹配）
        if (preg_match('/^(.{2,20}?供应商)?(?:的)?(?:采购|订单|采购单|采购订单)/u', $q, $m) && !preg_match('/(列表|全部|所有|统计|多少|最近|最新)/u', $q)) {
            $kw = trim((string) ($m[1] ?? ''));
            if ($kw !== '' && mb_strlen($kw) >= 2) {
                $kw = str_replace('供应商', '', $kw);
                return ['fn' => 'po_by_supplier', 'params' => ['keyword' => $kw]];
            }
        }
        return null;
    }

    /* ================= ② 关键词通道 ================= */
    private static function keywordMatch(string $q): ?array
    {
        $map = [
            '采购' => 'po_list', '订单' => 'po_list', '采购单' => 'po_list',
            '研发' => 'research_list', '台账' => 'research_list',
            '证书' => 'cert_list', '证件' => 'cert_list',
            '多少' => 'count_by_entity', '统计' => 'count_by_entity', '数据量' => 'count_by_entity',
        ];
        foreach ($map as $kw => $fn) {
            if (mb_strpos($q, $kw) !== false) {
                return ['fn' => $fn, 'params' => []];
            }
        }
        return null;
    }

    /* ================= 执行 ================= */
    private static function dispatch(string $fnName, array $params, string $q, array $user, string $via): array
    {
        $fns = self::functions();
        if (!isset($fns[$fnName])) {
            return ['ok' => false, 'error' => '函数不存在：' . $fnName];
        }
        $def = $fns[$fnName];
        $sql = (string) ($def['sql'] ?? '');
        $limit = 20;
        if (preg_match('/前s*(d+)/u', $q, $m)) { $limit = min(100, max(1, (int) $m[1])); }
        $sql = str_replace('{limit}', (string) $limit, $sql);
        $bind = [];
        if (isset($def['params'])) { $bind = $def['params']($params); }
        $r = QueryExecutor::run($sql, $bind, [
            'entity' => (string) ($def['entity'] ?? ''),
            'user' => $user,
        ]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?? '查询失败'];
        }
        // 表头中文化
        $cols = [];
        if ($r['rows']) { $cols = array_keys($r['rows'][0]); }
        $heads = array_map(fn($c) => self::COL[$c] ?? $c, $cols);
        return [
            'ok' => true,
            'fn' => $fnName, 'fn_name' => $def['name'], 'via' => $via,
            'columns' => $cols, 'headers' => $heads,
            'rows' => $r['rows'], 'total' => $r['total'], 'truncated' => $r['truncated'],
            'latency_ms' => $r['latency_ms'],
            'hint' => $def['desc'] ?? '',
        ];
    }
}
