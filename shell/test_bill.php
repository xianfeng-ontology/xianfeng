<?php
/* ============================================================
 * B1 票据识别单测（BillService：类型判定/字段提取/验真/验重/意图）
 * 用法: php shell/test_bill.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/BillService.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();

/* ─── 1. 类型判定 ─── */
$t1 = BillService::detectType('增值税专用发票 发票代码 310001 发票号码 12345678 价税合计 ¥12,800.00 税额 1472.57 购买方 上海食品 销售方 北京原料 开票日期 2026-08-01');
ck('发票判定', $t1['type'] === 'invoice' && $t1['confidence'] === 'high', json_encode($t1));
$t2 = BillService::detectType('到货单 单据编号 DH20260801001 供应商 上海调味品厂 物料 花椒油 数量 500kg 到货日期 2026-08-11');
ck('到货单判定', $t2['type'] === 'arrival', json_encode($t2));
$t3 = BillService::detectType('质检报告 检验单号 ZJ20260811002 物料 藤椒油 批次 PL2026-0801 检验结论 合格 检验日期 2026-08-11');
ck('质检单判定', $t3['type'] === 'quality', json_encode($t3));
$t4 = BillService::detectType('随便一段日常记录文字没有票据特征');
ck('无票据文字 → 兜底类型', in_array($t4['type'], array_keys(BillService::schemas()), true));

/* ─── 2. 字段提取 ─── */
$f1 = BillService::extractFields('invoice', '发票号码 12345678 价税合计 ¥12,800.00 税额 1472.57 销售方 北京原料 购买方 上海食品 开票日期 2026-08-01');
ck('发票提取票号', ($f1['bill_no'] ?? '') === '12345678', json_encode($f1));
ck('发票提取金额(去千分位)', ($f1['amount'] ?? '') === '12800.00', json_encode($f1));
ck('发票提取日期', ($f1['bill_date'] ?? '') === '2026-08-01', json_encode($f1));
$f3 = BillService::extractFields('quality', '检验单号 ZJ20260811002 物料 藤椒油 批次 PL2026-0801 检验结论 合格');
ck('质检提取单号', ($f3['bill_no'] ?? '') === 'ZJ20260811002', json_encode($f3));
ck('质检提取批次', ($f3['batch'] ?? '') === 'PL2026-0801', json_encode($f3));

/* ─── 3. 验真 L1 ─── */
$v1 = BillService::verifyL1('invoice', ['bill_no' => '12345678', 'amount' => '12800', 'tax' => '1472.57', 'seller' => '北京', 'buyer' => '上海']);
ck('验真通过(税比11.5%)', $v1['ok'], json_encode($v1));
$v2 = BillService::verifyL1('invoice', ['bill_no' => '', 'amount' => '12800', 'tax' => '8000']);
ck('验真可疑(缺号+税比62%)', !$v2['ok'] && count($v2['issues']) >= 2, json_encode($v2));
$v3 = BillService::verifyL1('quality', ['bill_no' => 'ZJ1', 'result' => '']);
ck('质检缺结论可疑', !$v3['ok']);

/* ─── 4. 验重（指纹+台账） ─── */
$pdo->exec("DELETE FROM bill_track WHERE created_by='bill_test'");
BillService::track('invoice', ['bill_no' => 'T888', 'amount' => '100', 'tax' => '11', 'seller' => 'S', 'buyer' => 'B'], '测试', 'bill_test');
$fp = BillService::fingerprint('invoice', ['bill_no' => 'T888', 'amount' => '100', 'seller' => 'S']);
$dup = BillService::checkDuplicate($fp);
ck('验重命中', $dup !== null && ($dup['bill_no'] ?? '') === 'T888');
$r2 = BillService::track('invoice', ['bill_no' => 'T888', 'amount' => '100', 'tax' => '11', 'seller' => 'S', 'buyer' => 'B'], '测试2', 'bill_test');
ck('重复登记被拦(ok=false+duplicate)', $r2['ok'] === false && !empty($r2['duplicate']), json_encode($r2));
$fp2 = BillService::fingerprint('invoice', ['bill_no' => 'T999', 'amount' => '200', 'seller' => 'S']);
ck('不同票不误伤', BillService::checkDuplicate($fp2) === null);
$pdo->exec("DELETE FROM bill_track WHERE created_by='bill_test'");

/* ─── 5. 意图路由 ─── */
$it = BillService::intent('invoice');
ck('发票意图动作≥2', count($it['actions']) >= 2 && $it['label'] === '发票', json_encode($it));
$it2 = BillService::intent('contract');
ck('合同意图含审批', count($it2['actions']) >= 1, json_encode($it2));

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
