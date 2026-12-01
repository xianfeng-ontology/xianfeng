<?php
/* ============================================================
 * G2 图校验单测（FlowEngine::validateGraph）
 * 用法: php shell/test_flow_graph.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FlowEngine.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$n = [['id' => 1, 'node_name' => '申请'], ['id' => 2, 'node_name' => '复核'], ['id' => 3, 'node_name' => '结束']];
$e = [['from_node' => -1, 'to_node' => 1], ['from_node' => 1, 'to_node' => 2], ['from_node' => 2, 'to_node' => 3], ['from_node' => 3, 'to_node' => 0]];
ck('合法链通过', FlowEngine::validateGraph($n, $e)['ok']);

$e2 = [['from_node' => -1, 'to_node' => 1], ['from_node' => 1, 'to_node' => 2]];
ck('断链拦截', !FlowEngine::validateGraph($n, $e2)['ok']);

$n3 = [['id' => 1, 'node_name' => '申请'], ['id' => 2, 'node_name' => '死路'], ['id' => 3, 'node_name' => '结束']];
$e3 = [['from_node' => -1, 'to_node' => 1], ['from_node' => 1, 'to_node' => 2], ['from_node' => 1, 'to_node' => 3], ['from_node' => 3, 'to_node' => 0]];
ck('死路拦截', !FlowEngine::validateGraph($n3, $e3)['ok'], implode(',', FlowEngine::validateGraph($n3, $e3)['errors']));

$n4 = [['id' => 1, 'node_name' => '申请'], ['id' => 2, 'node_name' => '大额'], ['id' => 3, 'node_name' => '小额'], ['id' => 4, 'node_name' => '结束']];
$e4 = [
    ['from_node' => -1, 'to_node' => 1],
    ['from_node' => 1, 'to_node' => 2, 'condition_json' => [['field' => 'amount', 'op' => 'gt', 'value' => '100']]],
    ['from_node' => 1, 'to_node' => 3, 'condition_json' => [['field' => 'amount', 'op' => 'lte', 'value' => '100']]],
    ['from_node' => 2, 'to_node' => 4], ['from_node' => 3, 'to_node' => 4], ['from_node' => 4, 'to_node' => 0],
];
ck('条件分支通过', FlowEngine::validateGraph($n4, $e4)['ok']);

$e5 = [['from_node' => -1, 'to_node' => 1], ['from_node' => 1, 'to_node' => 2], ['from_node' => 2, 'to_node' => 3], ['from_node' => 3, 'to_node' => 0], ['from_node' => 2, 'to_node' => 1]];
ck('回流(驳回重提)通过', FlowEngine::validateGraph($n, $e5)['ok'], implode(',', FlowEngine::validateGraph($n, $e5)['errors']));

ck('空图拦截', !FlowEngine::validateGraph([], [])['ok']);
$e6 = [['from_node' => -1, 'to_node' => 999]];
ck('边指向不存在节点拦截', !FlowEngine::validateGraph($n, $e6)['ok']);

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
