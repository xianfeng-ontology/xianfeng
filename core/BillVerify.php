<?php
/* ============================================================
 * BillVerify — 票据验真深化引擎（B2 · 企业级风控）
 * - 统一社会信用代码校验（GB 32100-2015 加权因子算法）
 * - 发票票面勾稽（价税合计 = 不含税 + 税额、税率推断）
 * - 日期/号码格式合理性
 * - 验重多级匹配（精确指纹 + 票号模糊 + 历史比对）
 * - 综合验真报告（风险等级 + 逐项明细）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class BillVerify`（平台级治本）。 */
if (class_exists('BillVerify', false)) { return; }

class BillVerify
{
    /** ═══ 统一社会信用代码校验（GB 32100-2015）═══
     * 18 位：登记管理部门(1) + 机构类别(1) + 行政区划(6) + 主体标识码(9) + 校验码(1)
     * 加权因子 1,3,9,27,19,26,16,17,20,29,25,13,8,24,10,30,28
     * 字符集 31 个（0-9 + A-Z 剔除 I O S V Z） */
    public static function verifyCreditCode(string $code): array
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[0-9A-HJ-NPQRTUWXY]{18}$/', $code)) {
            return ['ok' => false, 'issue' => '统一社会信用代码格式不符（需 18 位，不含 I/O/S/V/Z）'];
        }
        $weights = [1, 3, 9, 27, 19, 26, 16, 17, 20, 29, 25, 13, 8, 24, 10, 30, 28];
        $chars = '0123456789ABCDEFGHJKLMNPQRTUWXY'; // 31 字符集
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $pos = strpos($chars, $code[$i]);
            if ($pos === false) { return ['ok' => false, 'issue' => '代码含非法字符：' . $code[$i]]; }
            $sum += $pos * $weights[$i];
        }
        $mod = (31 - ($sum % 31)) % 31;
        $expect = $chars[$mod];
        $ok = $expect === $code[17];
        return ['ok' => $ok, 'issue' => $ok ? '' : ('校验码不符（应为 ' . $expect . '，实际 ' . $code[17] . '）')];
    }

    /** ═══ 发票票面勾稽 ═══
     * 价税合计 = 不含税金额 + 税额；税率推断；税额占比合理性 */
    public static function verifyInvoiceArithmetic(array $fields): array
    {
        $issues = [];
        $amount = (float) ($fields['amount'] ?? 0);        // 价税合计
        $tax = (float) ($fields['tax'] ?? 0);
        $taxExcl = (float) ($fields['tax_excl'] ?? 0);     // 不含税金额（可选）
        $rate = (float) ($fields['rate'] ?? 0);            // 税率（可选）
        if ($amount <= 0) { $issues[] = '价税合计需大于 0'; }
        if ($taxExcl > 0 && $tax > 0) {
            // 勾稽：不含税 + 税额 = 价税合计
            if (abs(($taxExcl + $tax) - $amount) > 0.02) {
                $issues[] = '勾稽不符：不含税(' . $taxExcl . ') + 税额(' . $tax . ') ≠ 价税合计(' . $amount . ')';
            }
            // 税率推断：税额/不含税
            if ($taxExcl > 0) {
                $r = round($tax / $taxExcl * 100, 2);
                $known = [3, 5, 6, 9, 10, 13, 16, 17];
                $found = null;
                foreach ($known as $k) { if (abs($r - $k) < 0.1) { $found = $k; break; } }
                if ($found !== null) {
                    $fields['rate'] = $found;
                } else {
                    $issues[] = '推断税率 ' . $r . '% 不在常见档位（3/5/6/9/10/13/16/17%）';
                }
            }
        } elseif ($rate > 0 && $tax > 0 && $amount > 0) {
            // 无不含税时：校验 税额 ≈ 价税合计 × 税率/(1+税率)
            $expect = $amount * $rate / (100 + $rate);
            if (abs($expect - $tax) > max(0.02, $amount * 0.005)) {
                $issues[] = '税额与税率不符：税率 ' . $rate . '% 应税额 ≈ ' . round($expect, 2) . '，实际 ' . $tax;
            }
        }
        return ['ok' => empty($issues), 'issues' => $issues, 'rate' => (float) ($fields['rate'] ?? 0)];
    }

    /** ═══ 日期合理性 ═══ */
    public static function verifyDate(string $date, string $today = ''): array
    {
        $today = $today !== '' ? $today : date('Y-m-d');
        if ($date === '') { return ['ok' => true, 'issues' => []]; }
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m)) {
            return ['ok' => false, 'issues' => ['日期格式不符（需 YYYY-MM-DD）']];
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ['ok' => false, 'issues' => ['日期不存在（' . $date . '）']];
        }
        $issues = [];
        if ($date > $today) { $issues[] = '开票日期晚于今天（' . $today . '）'; }
        // 超过 180 天（发票抵扣期）
        $ts = strtotime($date);
        if ($ts !== false && (time() - $ts) > 180 * 86400) { $issues[] = '开票超过 180 天（可能已过抵扣期）'; }
        return ['ok' => empty($issues), 'issues' => $issues];
    }

    /** ═══ 发票号码/代码格式 ═══ */
    public static function verifyInvoiceNo(array $fields): array
    {
        $issues = [];
        $no = trim((string) ($fields['bill_no'] ?? ''));
        $code = trim((string) ($fields['code'] ?? ''));
        if ($no !== '' && !preg_match('/^\d{8}$/', $no)) { $issues[] = '发票号码应为 8 位数字（实际：' . $no . '）'; }
        if ($code !== '' && !preg_match('/^\d{10,12}$/', $code)) { $issues[] = '发票代码应为 10-12 位数字（实际：' . $code . '）'; }
        return ['ok' => empty($issues), 'issues' => $issues];
    }

    /** ═══ 综合验真（L1 全项）═══
     * 返回：level pass/warn/fail + checks 逐项明细 + score */
    public static function fullVerify(string $type, array $fields): array
    {
        $checks = [];
        $issues = [];
        if ($type === 'invoice') {
            // 票号/代码格式
            $noR = self::verifyInvoiceNo($fields);
            $checks[] = ['name' => '票号格式', 'ok' => $noR['ok'], 'detail' => implode('；', $noR['issues'])];
            if (!$noR['ok']) { array_push($issues, ...$noR['issues']); }
            // 勾稽
            $ar = self::verifyInvoiceArithmetic($fields);
            $checks[] = ['name' => '金额勾稽', 'ok' => $ar['ok'], 'detail' => implode('；', $ar['issues'])];
            if (!$ar['ok']) { array_push($issues, ...$ar['issues']); }
            // 日期
            $dr = self::verifyDate((string) ($fields['bill_date'] ?? ''));
            $checks[] = ['name' => '日期合理性', 'ok' => $dr['ok'], 'detail' => implode('；', $dr['issues'])];
            if (!$dr['ok']) { array_push($issues, ...$dr['issues']); }
            // 统一社会信用代码（销方/购方）
            $sellerCode = (string) ($fields['seller_code'] ?? '');
            $buyerCode = (string) ($fields['buyer_code'] ?? '');
            if ($sellerCode !== '') {
                $sc = self::verifyCreditCode($sellerCode);
                $checks[] = ['name' => '销方信用代码', 'ok' => $sc['ok'], 'detail' => $sc['issue']];
                if (!$sc['ok']) { $issues[] = $sc['issue']; }
            }
            if ($buyerCode !== '') {
                $bc = self::verifyCreditCode($buyerCode);
                $checks[] = ['name' => '购方信用代码', 'ok' => $bc['ok'], 'detail' => $bc['issue']];
                if (!$bc['ok']) { $issues[] = $bc['issue']; }
            }
            // 必填完整性
            if (($fields['bill_no'] ?? '') === '') { $issues[] = '缺少发票号码'; }
            if (($fields['seller'] ?? '') === '') { $issues[] = '缺少销售方'; }
        } elseif ($type === 'quality') {
            $checks[] = ['name' => '检验结论', 'ok' => ($fields['result'] ?? '') !== '', 'detail' => ($fields['result'] ?? '') === '' ? '缺少检验结论' : ''];
            if (($fields['result'] ?? '') === '') { $issues[] = '缺少检验结论'; }
            if (($fields['bill_no'] ?? '') === '') { $issues[] = '缺少检验单号'; }
        } else {
            if (($fields['bill_no'] ?? '') === '') { $issues[] = '缺少单据编号'; }
            $checks[] = ['name' => '单据编号', 'ok' => ($fields['bill_no'] ?? '') !== '', 'detail' => ($fields['bill_no'] ?? '') === '' ? '缺少单据编号' : ''];
        }
        // 风险分级
        $nFail = count($issues);
        $level = $nFail === 0 ? 'pass' : ($nFail <= 1 ? 'warn' : 'fail');
        return [
            'level' => $level,
            'score' => max(0, 100 - $nFail * 25),
            'checks' => $checks,
            'issues' => $issues,
        ];
    }

    /** ═══ 验重多级匹配 ═══
     * 精确指纹命中 → duplicate（强）
     * 票号相同但金额不同 → mismatch_amount（中，疑似改金额重复报）
     * 仅返回最强一级 */
    public static function deepDup(string $type, array $fields, int $excludeId = 0): ?array
    {
        $pdo = Database::pdo();
        $no = trim((string) ($fields['bill_no'] ?? ''));
        if ($no === '') { return null; }
        // 1. 精确指纹
        $fp = BillService::fingerprint($type, $fields);
        $st = $pdo->prepare('SELECT * FROM bill_track WHERE fingerprint=? AND id!=?');
        $st->execute([$fp, $excludeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return ['level' => 'duplicate', 'id' => (int) $row['id'], 'bill_no' => (string) ($row['bill_no'] ?? ''), 'amount' => (string) ($row['amount'] ?? ''), 'created_at' => (string) ($row['created_at'] ?? ''), 'msg' => '完全重复：同票号同金额同主体'];
        }
        // 2. 票号相同但金额不同（疑似改金额重复报）
        $st2 = $pdo->prepare('SELECT * FROM bill_track WHERE bill_no=? AND id!=? ORDER BY id DESC LIMIT 3');
        $st2->execute([$no, $excludeId]);
        $rows = $st2->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            foreach ($rows as $r2) {
                if (abs((float) ($r2['amount'] ?? 0) - (float) ($fields['amount'] ?? 0)) > 0.01) {
                    return ['level' => 'mismatch_amount', 'id' => (int) $r2['id'], 'bill_no' => (string) ($r2['bill_no'] ?? ''), 'amount' => (string) ($r2['amount'] ?? ''), 'created_at' => (string) ($r2['created_at'] ?? ''), 'msg' => '同票号但金额不同（现 ' . (string) ($fields['amount'] ?? '') . ' vs 历史 ' . (string) ($r2['amount'] ?? '') . '）——疑似改金额重复报'];
                }
            }
            return ['level' => 'repeated_no', 'id' => (int) $rows[0]['id'], 'bill_no' => $no, 'amount' => (string) ($rows[0]['amount'] ?? ''), 'created_at' => (string) ($rows[0]['created_at'] ?? ''), 'msg' => '同票号已登记过（金额一致）'];
        }
        // 3. 历史表单数据比对（generic_records 里引用/录入的票号）
        try {
            $st3 = $pdo->prepare("SELECT id, entity, data_json FROM generic_records WHERE data_json LIKE ? ORDER BY id DESC LIMIT 5");
            $st3->execute(['%' . $no . '%']);
            foreach ($st3->fetchAll(PDO::FETCH_ASSOC) as $r3) {
                $dj = json_decode((string) $r3['data_json'], true) ?: [];
                if (in_array($no, array_values($dj), true) || str_contains((string) ($dj['bill_no'] ?? ''), $no) || str_contains((string) ($dj['invoice_no'] ?? ''), $no)) {
                    return ['level' => 'in_records', 'id' => (int) $r3['id'], 'bill_no' => $no, 'amount' => '', 'created_at' => '', 'msg' => '该票号已出现在历史表单记录（entity=' . (string) $r3['entity'] . ' #' . $r3['id'] . '）'];
                }
            }
        } catch (Throwable $e) { /* 忽略 */ }
        return null;
    }
}
