<?php
/* ============================================================
 * B3 合同模板单测（ContractService：金额大写/日期中文/渲染/提取/到期）
 * 用法: php shell/test_contract.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/ContractService.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();

/* ─── 1. 金额大写（财务规范边界） ─── */
$cases = [
    [12800, '壹万贰仟捌佰元整'], [100, '壹佰元整'], [11300.5, '壹万壹仟叁佰元伍角'],
    [0.05, '零元零伍分'], [50000, '伍万元整'], [123456789, '壹亿贰仟叁佰肆拾伍万陆仟柒佰捌拾玖元整'],
    [10005, '壹万零伍元整'], [100000000, '壹亿元整'], [100500, '壹拾万零伍佰元整'],
    [1000005, '壹佰万零伍元整'], [10001.01, '壹万零壹元零壹分'], [1010, '壹仟零壹拾元整'],
    [0, '零元整'], [9999.99, '玖仟玖佰玖拾玖元玖角玖分'],
];
$nOk = 0;
foreach ($cases as $c) { if (ContractService::amountCn($c[0]) === $c[1]) { $nOk++; } }
ck('金额大写 14/14', $nOk === count($cases), "$nOk/" . count($cases));

/* ─── 2. 日期中文 ─── */
ck('日期中文', ContractService::dateCn('2026-08-11') === '二零二六年八月十一日');
ck('日期十位', ContractService::dateCn('2026-01-10') === '二零二六年一月十日');
ck('日期二十', ContractService::dateCn('2026-12-20') === '二零二六年十二月二十日');
ck('非法日期原样返回', ContractService::dateCn('abc') === 'abc');

/* ─── 3. 渲染 + 完整性 ─── */
$r1 = ContractService::render('CT-PURCHASE', ['buyer' => '上海食品', 'seller' => '北京原料', 'contract_no' => 'HT-001', 'amount' => 12800, 'goods_name' => '花椒油', 'sign_date' => '2026-08-11', 'end_date' => '2027-08-10']);
ck('渲染成功', $r1['ok'], json_encode($r1));
ck('金额大写自动生成', $r1['amount_cn'] === '壹万贰仟捌佰元整', $r1['amount_cn']);
ck('HTML 含大写', str_contains($r1['html'], '壹万贰仟捌佰元整'));
ck('必填齐全无缺', empty($r1['missing']), implode(',', $r1['missing']));
$r2 = ContractService::render('CT-PURCHASE', ['buyer' => '上海食品']);
ck('缺必填被识别', count($r2['missing']) >= 3, implode(',', $r2['missing']));
ck('缺字段标红渲染', str_contains($r2['html'], '【待填'), substr($r2['html'], 0, 120));
$r3 = ContractService::render('CT-PURCHASE', []);
ck('空值不崩', $r3['ok']);

/* ─── 4. 到期自动登记 ─── */
$pdo->exec("DELETE FROM expiry_track WHERE subject LIKE 'B3-TEST%'");
$e1 = ContractService::registerExpiry('B3-TEST-1', '2027-08-10', 'contract:B3-TEST-1', 30);
ck('到期登记成功', $e1['ok'] && !empty($e1['id']), json_encode($e1));
$row = $pdo->query("SELECT * FROM expiry_track WHERE subject='B3-TEST-1'")->fetch(PDO::FETCH_ASSOC);
ck('台账字段正确', $row && $row['expiry_date'] === '2027-08-10' && $row['status'] === 'active', json_encode($row));
$e2 = ContractService::registerExpiry('B3-TEST-2', 'bad-date');
ck('非法到期日拒绝', !$e2['ok'], json_encode($e2));
$pdo->exec("DELETE FROM expiry_track WHERE subject LIKE 'B3-TEST%'");

/* ─── 5. 模板加载 ─── */
$t = ContractService::template('CT-PURCHASE');
ck('模板加载+字段清单', $t !== null && count($t['fields']) >= 15, json_encode(['fields' => count($t['fields'] ?? [])]));
ck('模板不存在返回 null', ContractService::template('NOPE') === null);

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
