<?php
/* 单据编码生成器测试：MAX 防重 + 满号自动进位（2026-08-10 老路规则） */
$pdo = new PDO('sqlite:' . __DIR__ . '/../data/xianfeng.db');
$entity = 'test_bill_code';
$pdo->exec("DELETE FROM generic_records WHERE entity='$entity'");

function genCode(PDO $pdo, string $entity, string $base, int $seqLen): string {
    $maxSt = $pdo->prepare("SELECT MAX(json_extract(data_json, '$.code')) FROM generic_records WHERE entity=? AND json_extract(data_json, '$.code') LIKE ?");
    $maxSt->execute([$entity, $base . '-%']);
    $maxCode = (string) $maxSt->fetchColumn();
    $seq = 1;
    if ($maxCode !== '' && strpos($maxCode, $base . '-') === 0) {
        $numPart = substr($maxCode, strlen($base) + 1);
        if (ctype_digit($numPart)) { $seq = (int) $numPart + 1; }
    }
    $seqStr = (string) $seq;
    $padLen = max($seqLen, strlen($seqStr));
    return $base . '-' . str_pad($seqStr, $padLen, '0', STR_PAD_LEFT);
}
function insert(PDO $pdo, string $entity, string $code): void {
    $pdo->prepare('INSERT INTO generic_records (entity,data_json,created_by,created_at) VALUES (?,?,?,datetime("now"))')
        ->execute([$entity, json_encode(['code' => $code], JSON_UNESCAPED_UNICODE), 'tester']);
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail): void {
    global $pass, $fail;
    echo ($ok ? '✅' : '❌') . " $name — $detail\n";
    $ok ? $pass++ : $fail++;
}

$base = 'CG-20260810';
// 1. 首条 → 000001（默认 6 位）
$c1 = genCode($pdo, $entity, $base, 6);
check('首条 6 位流水', $c1 === 'CG-20260810-000001', "实际: $c1");
insert($pdo, $entity, $c1);
// 2. 第二条递增
$c2 = genCode($pdo, $entity, $base, 6);
check('第二条递增', $c2 === 'CG-20260810-000002', "实际: $c2");
insert($pdo, $entity, $c2);
// 3. 删除第一条后 → 仍 000003（MAX 防重，非 COUNT）
$pdo->exec("DELETE FROM generic_records WHERE entity='$entity' AND data_json LIKE '%000001%'");
$c3 = genCode($pdo, $entity, $base, 6);
check('删除后 MAX 防重', $c3 === 'CG-20260810-000003', "实际: $c3");
insert($pdo, $entity, $c3);
// 4. 满号进位：塞 999999 → 下一条 1000000（7 位）
$pdo->exec("UPDATE generic_records SET data_json='" . json_encode(['code' => 'CG-20260810-999999']) . "' WHERE entity='$entity' AND data_json LIKE '%000003%'");
$c4 = genCode($pdo, $entity, $base, 6);
check('满号自动加位', $c4 === 'CG-20260810-1000000', "实际: $c4");
// 5. 兼容 seq_len=4（旧配置）
$c5 = genCode($pdo, $entity, 'PR-20260810', 4);
check('旧 4 位配置兼容', $c5 === 'PR-20260810-0001', "实际: $c5");

$pdo->exec("DELETE FROM generic_records WHERE entity='$entity'");
echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
