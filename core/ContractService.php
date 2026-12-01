<?php
/* ============================================================
 * ContractService — 合同模板自动填入（B3）
 * - 占位符渲染（{{字段}} → 值，A4 HTML 合同）
 * - 金额转中文大写（财务规范：壹贰叁…圆角分整）
 * - 日期转中文大写（贰零贰陆年捌月壹拾壹日）
 * - 占位符完整性校验（缺字段标红，AI 只出草案）
 * - 反向条款提取（LLM 读合同 → 字段）
 * - 到期自动登记（期限 → expiry_track 台账，B4 消费）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ContractService`（平台级治本）。 */
if (class_exists('ContractService', false)) { return; }

class ContractService
{
    /** 金额转中文大写（支持到分 · 财务规范） */
    public static function amountCn($amount): string
    {
        $amount = (float) $amount;
        if ($amount < 0) { return '负' . self::amountCn(-$amount); }
        if ($amount == 0) { return '零元整'; }
        $digits = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'];
        $units = ['', '拾', '佰', '仟'];
        $bigUnits = ['', '万', '亿', '万亿'];
        $amount = round($amount, 2);
        $intPart = (int) floor($amount);
        $decPart = (int) round(($amount - $intPart) * 100);
        // 组内 0-9999 转中文（末尾零省略）
        $seg2str = function (int $n) use ($digits, $units): string {
            if ($n === 0) { return ''; }
            $s = '';
            $zero = false;
            for ($u = 3; $u >= 0; $u--) {
                $d = (int) ($n / (int) pow(10, $u)) % 10;
                if ($d > 0) {
                    if ($zero) { $s .= '零'; $zero = false; }
                    $s .= $digits[$d] . $units[$u];
                } elseif ($s !== '') {
                    $zero = true;
                }
            }
            return $s;
        };
        $s = '';
        $groups = []; // [0]=个组 [1]=万组 [2]=亿组 [3]=万亿组
        $n = $intPart;
        $gi = 0;
        while ($n > 0 && $gi < 4) {
            $groups[$gi] = $n % 10000;
            $n = (int) ($n / 10000);
            $gi++;
        }
        // 从高组往低组拼
        $parts = [];
        for ($g = 3; $g >= 0; $g--) {
            $v = $groups[$g] ?? 0;
            $seg = $seg2str($v);
            if ($seg !== '') {
                // 若前面已有内容且本组最高位是 0（需要补零），或中间跳过整组
                $needZero = false;
                if ($parts) {
                    // 检查本组与上一非空组之间是否隔了空组，或本组首位为 0
                    $prevNonEmpty = null;
                    for ($pg = $g + 1; $pg <= 3; $pg++) { if (($groups[$pg] ?? 0) > 0) { $prevNonEmpty = $pg; break; } }
                    $gap = ($prevNonEmpty !== null) ? ($prevNonEmpty - $g - 1) : 0;
                    if ($gap > 0 || ($v < 1000)) { $needZero = true; }
                }
                if ($needZero) { $parts[] = '零'; }
                $parts[] = $seg . $bigUnits[$g];
            }
        }
        $s = implode('', $parts);
        if ($s === '') { $s = '零'; }
        $s .= '元';
        // 小数部分
        if ($decPart >= 10) {
            $j = (int) ($decPart / 10);
            $f = $decPart % 10;
            $s .= $digits[$j] . '角';
            if ($f > 0) { $s .= $digits[$f] . '分'; }
        } elseif ($decPart > 0) {
            $s .= '零' . $digits[$decPart] . '分';
        }
        if ($decPart <= 0) { $s .= '整'; }
        return $s;
    }

    /** 日期转中文大写（2026-08-11 → 贰零贰陆年捌月壹拾壹日） */
    public static function dateCn(string $date): string
    {
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', trim($date), $m)) { return $date; }
        $digits = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九', '十'];
        $y = '';
        foreach (str_split($m[1]) as $c) { $y .= $digits[(int) $c]; }
        $md = function (int $n) use ($digits): string {
            if ($n <= 10) { return $digits[$n]; }
            if ($n < 20) { return '十' . ($n % 10 > 0 ? $digits[$n % 10] : ''); }
            $t = (int) ($n / 10);
            $o = $n % 10;
            return $digits[$t] . '十' . ($o > 0 ? $digits[$o] : '');
        };
        return $y . '年' . $md((int) $m[2]) . '月' . $md((int) $m[3]) . '日';
    }

    /** 加载模板 */
    public static function template(string $code): ?array
    {
        $pdo = Database::pdo();
        /* 🔄 G1（2026-10-27）：合同模板母本在策元（本引擎只读、无写点）⇒ 先引用，失败降级本地并留痕 */
        $t = null; $refRows = null;
        try {
            require_once __DIR__ . '/RefReadService.php';
            $refRows = RefReadService::read('contract_tpl', ['tpl_code' => $code]);
        } catch (Throwable $e) { $refRows = null; }
        if (is_array($refRows)) {
            foreach ($refRows as $r) { if ((int)($r['enabled'] ?? 1) === 1) { $t = $r; break; } }
        } else {
            error_log('[G1] contract_tpl 引用失败，降级本地副本 code=' . $code);
            $st = $pdo->prepare('SELECT * FROM contract_tpl WHERE tpl_code=? AND enabled=1');
            $st->execute([$code]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
        }
        if (!$t) { return null; }
        $t['fields'] = json_decode((string) $t['fields_json'], true) ?: [];
        return $t;
    }

    /** 渲染合同：占位符替换 + 完整性校验（缺字段标红） */
    public static function render(string $code, array $values): array
    {
        $tpl = self::template($code);
        if (!$tpl) { return ['ok' => false, 'error' => '模板不存在']; }
        // 计算只读字段：金额大写 / 日期中文
        if (isset($values['amount']) && ($values['amount'] ?? '') !== '' && ($values['amount_cn'] ?? '') === '') {
            $values['amount_cn'] = self::amountCn($values['amount']);
        }
        if (isset($values['sign_date']) && ($values['sign_date'] ?? '') !== '') {
            $values['sign_date_cn'] = self::dateCn((string) $values['sign_date']);
        }
        // 占位符完整性校验
        $missing = [];
        foreach ($tpl['fields'] as $f) {
            if (!empty($f['required']) && (string) ($values[$f['key']] ?? '') === '') { $missing[] = $f['label']; }
        }
        // 渲染：占位符 → 值（html 转义防注入）
        $html = (string) $tpl['content'];
        $found = [];
        preg_match_all('/\{\{([a-zA-Z0-9_]+)\}\}/', $html, $mm);
        $found = array_unique($mm[1] ?? []);
        foreach ($found as $k) {
            $v = (string) ($values[$k] ?? '');
            if ($v === '') {
                $html = str_replace('{{' . $k . '}}', '<span style="color:var(--red-2);background:#FCEBEB;padding:0 4px;border-radius:4px">【待填：' . htmlspecialchars((string) ($tpl['fields'][$k]['label'] ?? $k), ENT_QUOTES) . '】</span>', $html);
            } else {
                $html = str_replace('{{' . $k . '}}', htmlspecialchars($v, ENT_QUOTES), $html);
            }
        }
        return [
            'ok' => true,
            'html' => $html,
            'missing' => $missing,
            'amount_cn' => $values['amount_cn'] ?? '',
            'sign_date_cn' => $values['sign_date_cn'] ?? '',
            'tpl_name' => (string) $tpl['tpl_name'],
        ];
    }

    /** 反向条款提取：LLM 读合同文本 → 结构化字段（甲乙方/金额/期限） */
    public static function extract(string $text, string $tplCode = ''): array
    {
        $tpl = $tplCode !== '' ? self::template($tplCode) : null;
        if ($tpl) {
            $keys = array_column($tpl['fields'], 'key');
            $tplTxt = '按模板字段提取：{"' . implode('": "", "', $keys) . '": ""}';
        } else {
            $tplTxt = '提取通用字段：{"buyer": "甲方", "seller": "乙方", "amount": "合同金额", "sign_date": "签订日期", "end_date": "到期日", "contract_no": "合同编号"}';
        }
        $prompt = '你是合同条款提取助手。从合同文本中提取关键信息，只输出 JSON 不要多余文字：' . "\n"
            . $tplTxt . "\n"
            . '合同文本：' . mb_substr($text, 0, 4000) . "\n"
            . '规则：1)只填文本中明确出现的值；2)金额只填数字；3)日期转 YYYY-MM-DD；4)没有的填空字符串绝不编造。';
        $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.1, 'max_tokens' => 800], 'pro');
        $out = [];
        if ($llmR) {
            $raw = trim((string) $llmR['content']);
            if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $raw, $m)) { $raw = trim($m[1]); }
            $pos = strpos($raw, '{');
            if ($pos > 0) { $raw = substr($raw, $pos); }
            $tmp = json_decode($raw, true);
            if (is_array($tmp)) { $out = $tmp; }
        }
        return $out;
    }

    /** 到期自动登记：合同签订 → 提取 end_date 写入到期台账（expiry_track，B4 消费） */
    public static function registerExpiry(string $subject, string $expiryDate, string $ref = '', int $remindDays = 30): array
    {
        $pdo = Database::pdo();
        if ($expiryDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryDate)) { return ['ok' => false, 'error' => '到期日格式不符']; }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute(['contract', $subject, $ref, $expiryDate, $remindDays, 'active', $now]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }
}
