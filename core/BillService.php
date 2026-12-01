<?php
/* ============================================================
 * BillService — 票据智能识别服务（B1 · Schema 注册表 + 类型路由 + 规则提取 + 验真验重）
 * - Schema 注册表：发票/到货单/质检单 字段清单 + 规则提取模式
 * - 视觉懂图（LLM 提文字）、规则抓准（正则/关键词提取关键字段）
 * - 指纹验重 + L1 票面逻辑自校验
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class BillService`（平台级治本）。 */
if (class_exists('BillService', false)) { return; }

class BillService
{
    /** 票据 Schema 注册表（可扩展：加类型即加 Schema） */
    public static function schemas(): array
    {
        return [
            'invoice' => [
                'label' => '发票',
                'hints' => ['发票', '增值税', '税额', '价税合计', '购买方', '销售方'],
                'fields' => [
                    ['key' => 'bill_no',   'label' => '发票号码', 'rules' => ['发票号码', '号码', 'No']],
                    ['key' => 'code',      'label' => '发票代码', 'rules' => ['发票代码', '代码']],
                    ['key' => 'amount',    'label' => '价税合计', 'rules' => ['价税合计', '合计金额', '小写']],
                    ['key' => 'tax',       'label' => '税额',     'rules' => ['税额']],
                    ['key' => 'seller',    'label' => '销售方',   'rules' => ['销售方', '销方']],
                    ['key' => 'buyer',     'label' => '购买方',   'rules' => ['购买方', '购方']],
                    ['key' => 'bill_date', 'label' => '开票日期', 'rules' => ['开票日期', '日期']],
                ],
            ],
            'arrival' => [
                'label' => '到货单',
                'hints' => ['到货', '送货单', '收货', '物料', '数量'],
                'fields' => [
                    ['key' => 'bill_no',  'label' => '单据编号', 'rules' => ['单据编号', '单号', 'No']],
                    ['key' => 'seller',   'label' => '供应商',   'rules' => ['供应商', '供方']],
                    ['key' => 'bill_date','label' => '到货日期', 'rules' => ['到货日期', '日期']],
                    ['key' => 'amount',   'label' => '金额',     'rules' => ['金额', '合计']],
                ],
            ],
            'quality' => [
                'label' => '质检单',
                'hints' => ['质检', '检验', '检测', '合格', '不合格', '批次'],
                'fields' => [
                    ['key' => 'bill_no',   'label' => '检验单号', 'rules' => ['检验单号', '单号', 'No']],
                    ['key' => 'material',  'label' => '物料',     'rules' => ['物料', '品名', '样品']],
                    ['key' => 'result',    'label' => '检验结论', 'rules' => ['结论', '结果', '判定']],
                    ['key' => 'batch',     'label' => '批次',     'rules' => ['批次', '批号']],
                    ['key' => 'bill_date', 'label' => '检验日期', 'rules' => ['检验日期', '日期']],
                ],
            ],
        ];
    }

    /** 类型判定：关键词命中加权 + 置信度 */
    public static function detectType(string $text): array
    {
        $schemas = self::schemas();
        $scores = [];
        foreach ($schemas as $type => $s) {
            $score = 0;
            foreach ($s['hints'] as $h) {
                if (mb_strpos($text, $h) !== false) { $score += 2; }
            }
            // 字段规则命中加分（如"税额"强烈指向发票）
            foreach ($s['fields'] as $f) {
                foreach ($f['rules'] as $r) {
                    if (mb_strpos($text, $r) !== false) { $score += 1; }
                }
            }
            $scores[$type] = $score;
        }
        arsort($scores);
        $top = array_key_first($scores);
        $second = array_keys($scores)[1] ?? null;
        $max = $scores[$top];
        $sec = $scores[$second] ?? 0;
        $conf = 'low';
        if ($max >= 6 && $max - $sec >= 3) { $conf = 'high'; }
        elseif ($max >= 4) { $conf = 'medium'; }
        return ['type' => $top, 'confidence' => $conf, 'score' => $max, 'candidates' => array_slice($scores, 0, 3, true)];
    }

    /** 规则提取：按 Schema 从文本抓关键字段（正则/关键词定位） */
    public static function extractFields(string $type, string $text): array
    {
        $schema = self::schemas()[$type] ?? null;
        if (!$schema) { return []; }
        $out = [];
        foreach ($schema['fields'] as $f) {
            $key = $f['key'];
            // 通用：号码/No → 连续数字（长度 6-20）
            if ($key === 'bill_no' || $key === 'code') {
                if (preg_match('/(?:号码|单号|编号|检验单号|检验号|报告编号|No\.?|NO\.?)[:：\s]*([0-9A-Za-z\-]{6,30})/', $text, $m)) { $out[$key] = $m[1]; }
                elseif (preg_match('/\b([0-9]{8,20})\b/', $text, $m)) { $out[$key] = $m[1]; }
                continue;
            }
            // 金额/税额：数字（可带千分位/小数点）
            if ($key === 'amount' || $key === 'tax') {
                $label = $f['label'];
                foreach ($f['rules'] as $r) {
                    if (preg_match('/' . preg_quote($r, '/') . '[:：\s]*[¥￥]?\s*([0-9][0-9,]*\.?[0-9]*)/u', $text, $m)) { $out[$key] = str_replace(',', '', $m[1]); break; }
                }
                continue;
            }
            // 日期：YYYY[-/.]MM[-/.]DD
            if ($key === 'bill_date') {
                if (preg_match('#(?:日期|时间|Date)[:：\s]*([0-9]{4}[-/\.][0-9]{1,2}[-/\.][0-9]{1,2})#u', $text, $m)) {
                    $out[$key] = str_replace(['/', '.'], '-', $m[1]);
                } elseif (preg_match('#([0-9]{4}[-/\.][0-9]{1,2}[-/\.][0-9]{1,2})#u', $text, $m)) {
                    $out[$key] = str_replace(['/', '.'], '-', $m[1]);
                }
                continue;
            }
            // 一般字段：标签后取到换行/分隔符的文本
            foreach ($f['rules'] as $r) {
                if (preg_match('/' . preg_quote($r, '/') . '[:：\s]*([^\s,:：]{2,60})/', $text, $m)) { $out[$key] = $m[1]; break; }
            }
        }
        return $out;
    }

    /** 指纹（验重用）：票号|金额|主体 */
    public static function fingerprint(string $type, array $fields): string
    {
        $parts = [$type];
        $parts[] = (string) ($fields['bill_no'] ?? '');
        $parts[] = (string) ($fields['amount'] ?? '');
        $parts[] = (string) ($fields['seller'] ?? '');
        return hash('sha256', implode('|', $parts));
    }

    /** 验重：查历史台账 → 命中返回原记录 */
    public static function checkDuplicate(string $fp, int $excludeId = 0): ?array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM bill_track WHERE fingerprint=? AND id!=?');
        $st->execute([$fp, $excludeId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** L1 验真：企业级综合验真（B2 升级：票号格式/金额勾稽/日期/信用代码 + 风险分级） */
    public static function verifyL1(string $type, array $fields): array
    {
        require_once __DIR__ . '/BillVerify.php';
        $r = BillVerify::fullVerify($type, $fields);
        return [
            'ok' => $r['level'] === 'pass',
            'level' => $r['level'],           // pass/warn/fail
            'score' => $r['score'],
            'issues' => $r['issues'],
            'checks' => $r['checks'],         // 逐项明细（验真报告）
        ];
    }

    /** 识别入库（B1 核心：保存识别结果到台账，含指纹/验真/验重） */
    public static function track(string $type, array $fields, string $rawText, string $creator, string $sourceForm = '', int $sourceId = 0): array
    {
        $pdo = Database::pdo();
        $fp = self::fingerprint($type, $fields);
        $dup = self::checkDuplicate($fp);
        $verify = self::verifyL1($type, $fields);
        // B2 多级验重：精确指纹 → 同票号金额不同 → 历史记录比对
        require_once __DIR__ . '/BillVerify.php';
        $deep = BillVerify::deepDup($type, $fields);
        if ($deep && $deep['level'] === 'duplicate') {
            // 完全重复 → 拦截（强提示可放行语义）
            return [
                'ok' => false,
                'duplicate' => ['id' => (int) $deep['id'], 'bill_no' => (string) ($deep['bill_no'] ?? ''), 'amount' => (string) ($deep['amount'] ?? ''), 'created_at' => (string) ($deep['created_at'] ?? '')],
                'verify' => $verify,
                'msg' => $deep['msg'],
            ];
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO bill_track (bill_type,fingerprint,bill_no,amount,tax,seller,buyer,bill_date,verify_level,verify_result,duplicate_of,raw_text,fields_json,source_form,source_id,created_by,created_at,seller_code,buyer_code,tax_excl,rate,verify_report) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $type, $fp,
                (string) ($fields['bill_no'] ?? ''), (string) ($fields['amount'] ?? ''), (string) ($fields['tax'] ?? ''),
                (string) ($fields['seller'] ?? ''), (string) ($fields['buyer'] ?? ''), (string) ($fields['bill_date'] ?? ''),
                $verify['level'], $verify['level'] === 'pass' ? 'pass' : 'suspect',
                $deep ? (string) ($deep['bill_no'] ?? $deep['id']) : '',
                $rawText, json_encode($fields, JSON_UNESCAPED_UNICODE),
                $sourceForm, $sourceId, $creator, $now,
                (string) ($fields['seller_code'] ?? ''), (string) ($fields['buyer_code'] ?? ''),
                (string) ($fields['tax_excl'] ?? ''), (string) ($fields['rate'] ?? ''),
                json_encode(['checks' => $verify['checks'] ?? [], 'score' => $verify['score'] ?? 0], JSON_UNESCAPED_UNICODE),
            ]);
        return [
            'ok' => true,
            'id' => (int) $pdo->lastInsertId(),
            'fingerprint' => $fp,
            'verify' => $verify,
            'duplicate' => $deep ? ['id' => (int) $deep['id'], 'bill_no' => (string) ($deep['bill_no'] ?? ''), 'amount' => (string) ($deep['amount'] ?? ''), 'created_at' => (string) ($deep['created_at'] ?? '')] : null,
        ];
    }

    /** 意图路由：类型 → 可发起动作（intent_map 注册表） */
    public static function intent(string $docType): array
    {
        /* 🔄 G1（2026-10-27）：意图注册表母本在策元 ⇒ 先走只读引用；
           拉不到（策元不可达/未部署）再降级读本地副本，并留痕——降级期间禁止删本地副本。 */
        $row = null;
        try {
            require_once __DIR__ . '/RefReadService.php';
            $rows = RefReadService::read('intent_map', ['doc_type' => $docType]);
            if (is_array($rows)) {
                foreach ($rows as $r) { if ((int)($r['enabled'] ?? 1) === 1) { $row = $r; break; } }
                if ($row === null) { return ['label' => $docType, 'actions' => []]; }   // 母本没有该类型：不再回落本地
            }
        } catch (Throwable $e) { $row = null; }
        if ($row === null) {
            error_log('[G1] intent_map 引用失败，降级本地副本（本表暂不可删） docType=' . $docType);
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT label, actions_json FROM intent_map WHERE doc_type=? AND enabled=1');
            $st->execute([$docType]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { return ['label' => $docType, 'actions' => []]; }
        }
        return ['label' => $row['label'], 'actions' => json_decode((string) $row['actions_json'], true) ?: []];
    }
}
