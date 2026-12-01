<?php
/* KbService 单测：bigram 分词 / upsert / 检索相关度 / 权重自进化 / 采集器 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/KbService.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$pdo->exec("DELETE FROM kb_docs WHERE source LIKE 'test%'");

// 1. bigram 分词
$bg = KbService::bigram('配方成本控制');
ck('bigram 中文双字切分', str_contains($bg, '配方') && str_contains($bg, '方成') && str_contains($bg, '成本') && str_contains($bg, '本控') && str_contains($bg, '控制'));
$bg2 = KbService::bigram('Hello 世界 test');
ck('bigram 英文单词保留', str_contains($bg2, 'hello') && str_contains($bg2, 'test') && str_contains($bg2, '世界'));

// 2. upsert（同 source 不重复）
KbService::add('doc', 'test:1', 0, '测试文档', '这是关于配方成本控制的知识内容');
KbService::add('doc', 'test:1', 0, '测试文档v2', '更新后的内容');
$n1 = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE source='test:1'")->fetchColumn();
ck('upsert 不重复', $n1 === 1, "count=$n1");

// 3. 检索相关度（命中词越多越靠前）
KbService::add('doc', 'test:2', 0, '成本分析', '成本 控制 配方 优化');
KbService::add('doc', 'test:3', 0, '无关文档', '天气 很好 今天 出门');
$res = KbService::search('配方成本', 5);
$titles = array_column($res, 'title');
ck('检索命中相关文档', in_array('测试文档v2', $titles) || in_array('成本分析', $titles), implode(',', $titles));
$top = $res[0]['title'] ?? '';
ck('高相关排前', $top === '成本分析' || $top === '测试文档v2', "top=$top");

// 4. 自进化：使用沉淀（检索已计一次）+ 权重调整
$docId = (int) $pdo->query("SELECT id FROM kb_docs WHERE source='test:2'")->fetchColumn();
KbService::bumpUsed($docId);
KbService::adjustWeight($docId, 0.5);
$row = $pdo->query("SELECT weight, used_count FROM kb_docs WHERE id=$docId")->fetch();
ck('使用沉淀+权重调整', (int) $row['used_count'] >= 1 && abs((float) $row['weight'] - 1.5) < 0.01, json_encode($row));

// 5. 采集器（approval/form 从现有数据）
$a = KbService::collectApprovals();
$f = KbService::collectForms();
ck('采集器不报错', is_int($a) && is_int($f), "approvals=$a forms=$f");
$total = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE dtype IN ('approval','form')")->fetchColumn();
ck('采集产生语料', $total > 0, "total=$total");

// 清理
$pdo->exec("DELETE FROM kb_docs WHERE source LIKE 'test%' OR dtype IN ('approval','form')");
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
