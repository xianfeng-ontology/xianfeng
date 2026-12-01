<?php
/* ============================================================
 * B2 验真验重深化单测（BillVerify：信用代码/勾稽/日期/多级验重）
 * 用法: php shell/test_bill_verify.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/BillService.php';
require __DIR__ . '/../core/BillVerify.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();

/* ─── 1. 统一社会信用代码（GB 32100-2015）─── */
// 已知有效示例：生成一个合法代码测试（用算法构造）
$chars = '0123456789ABCDEFGHJKLMNPQRTUWXY';
$weights = [1, 3, 9, 27, 19, 26, 16, 17, 20, 29, 25, 13, 8, 24, 10, 30, 28];
$base = '91310000MA1FL4XH8';  // 17 位主体标识（第 18 位为校验位）
$sum = 0;
for ($i = 0; $i < 17; $i++) {
    $pos = strpos($chars, $base[$i]);
    $sum += $pos * $weights[$i];
}
$check = $chars[(31 - ($sum % 31)) % 31];
$validCode = $base . $check;
$r1 = BillVerify::verifyCreditCode($validCode);
ck('信用代码有效码通过', $r1['ok'], $r1['issue']);
$r2 = BillVerify::verifyCreditCode(substr($validCode, 0, 17) . ($check === 'A' ? 'B' : 'A'));
ck('信用代码错校验码拦截', !$r2['ok'], json_encode($r2));
$r3 = BillVerify::verifyCreditCode('91310000MA1FL4XH');
ck('信用代码长度不符拦截', !$r3['ok']);
$r4 = BillVerify::verifyCreditCode('91310000MA1FL4XH' . 'I');
ck('信用代码含 I 拦截', !$r4['ok']);

/* ─── 2. 金额勾稽 ─── */
$a1 = BillVerify::verifyInvoiceArithmetic(['amount' => '11300', 'tax' => '1300', 'tax_excl' => '10000']);
ck('勾稽正确(10000+1300=11300)', $a1['ok'], json_encode($a1));
$a2 = BillVerify::verifyInvoiceArithmetic(['amount' => '11300', 'tax' => '1300', 'tax_excl' => '9000']);
ck('勾稽错误(9000+1300≠11300)拦截', !$a2['ok'], json_encode($a2));
$a3 = BillVerify::verifyInvoiceArithmetic(['amount' => '11300', 'tax' => '1300', 'rate' => '13']);
ck('按税率校验通过(11300×13/113=1300)', $a3['ok'], json_encode($a3));
$a4 = BillVerify::verifyInvoiceArithmetic(['amount' => '11300', 'tax' => '2000', 'rate' => '13']);
ck('按税率校验不符拦截', !$a4['ok'], json_encode($a4));

/* ─── 3. 日期合理性 ─── */
$d1 = BillVerify::verifyDate('2026-08-01', '2026-08-11');
ck('正常日期通过', $d1['ok'], json_encode($d1));
$d2 = BillVerify::verifyDate('2026-08-20', '2026-08-11');
ck('未来日期拦截', !$d2['ok'], json_encode($d2));
$d3 = BillVerify::verifyDate('2026-02-30', '2026-08-11');
ck('不存在日期拦截', !$d3['ok']);
$d4 = BillVerify::verifyDate('2025-01-01', '2026-08-11');
ck('超180天提示(过抵扣期)', !$d4['ok'] || str_contains(json_encode($d4), '180'), json_encode($d4));

/* ─── 4. 票号格式 ─── */
$n1 = BillVerify::verifyInvoiceNo(['bill_no' => '12345678', 'code' => '3100013100']);
ck('票号格式正确', $n1['ok']);
$n2 = BillVerify::verifyInvoiceNo(['bill_no' => '1234', 'code' => '31']);
ck('票号格式错误拦截', !$n2['ok'], json_encode($n2));

/* ─── 5. 综合验真报告 ─── */
$full = BillVerify::fullVerify('invoice', ['bill_no' => '12345678', 'code' => '3100013100', 'amount' => '11300', 'tax' => '1300', 'tax_excl' => '10000', 'seller' => '北京', 'buyer' => '上海', 'bill_date' => '2026-08-01', 'seller_code' => $validCode]);
ck('综合验真 pass', $full['level'] === 'pass' && $full['score'] === 100, json_encode(['level' => $full['level'], 'score' => $full['score'], 'issues' => $full['issues']]));
ck('验真报告逐项≥4', count($full['checks']) >= 4, 'checks=' . count($full['checks']));
$full2 = BillVerify::fullVerify('invoice', ['bill_no' => '12345678', 'amount' => '11300', 'tax' => '3000', 'bill_date' => '2026-08-20']);
ck('综合验真 fail(税额异常+未来日期)', $full2['level'] === 'fail', json_encode(['level' => $full2['level'], 'issues' => $full2['issues']]));

/* ─── 6. 多级验重 ─── */
$pdo->exec("DELETE FROM bill_track WHERE created_by='b2_test'");
BillService::track('invoice', ['bill_no' => 'B200001', 'amount' => '5000', 'tax' => '575', 'seller' => 'S', 'buyer' => 'B', 'bill_date' => '2026-08-01'], '测试', 'b2_test');
// 完全重复
$d1 = BillVerify::deepDup('invoice', ['bill_no' => 'B200001', 'amount' => '5000', 'tax' => '575', 'seller' => 'S', 'buyer' => 'B']);
ck('完全重复→duplicate 级', $d1 && $d1['level'] === 'duplicate', json_encode($d1));
// 同票号金额不同（改金额）
$d2 = BillVerify::deepDup('invoice', ['bill_no' => 'B200001', 'amount' => '8000', 'tax' => '920', 'seller' => 'S', 'buyer' => 'B']);
ck('同票号改金额→mismatch_amount 级', $d2 && $d2['level'] === 'mismatch_amount', json_encode($d2));
// 新票不误伤
$d3 = BillVerify::deepDup('invoice', ['bill_no' => 'B200002', 'amount' => '5000', 'tax' => '575', 'seller' => 'S', 'buyer' => 'B']);
ck('新票不误伤', $d3 === null, json_encode($d3));
$pdo->exec("DELETE FROM bill_track WHERE created_by='b2_test'");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
