<?php
/* M1 多表单模型单测：form_code 节点绑定 / flow_form_data 存取 / subtable.table 配置 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FormControls.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $info = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($info !== '' ? " | $info" : '') . "\n"; }
}

$pdo = Database::pdo();

/* ─── 1. subtable 控件 table 属性 ─── */
$def = FormControls::get('subtable');
ck('subtable 注册含 table 属性', array_key_exists('table', $def['default']));
$np = FormControls::normalizeProps('subtable', ['label' => '采购明细', 'table' => 'po_items', 'columns' => [['name' => 'name', 'label' => '名称'], ['name' => 'qty', 'label' => '数量']]]);
ck('normalizeProps 保留 table', ($np['table'] ?? '') === 'po_items');
$html = FormControls::render('subtable', $np);
ck('渲染含 data-table 属性', str_contains($html, 'data-table="po_items"'));
$np2 = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => []]);
$html2 = FormControls::render('subtable', $np2);
ck('无 table 时不渲染 data-table', !str_contains($html2, 'data-table='));

/* ─── 2. flow_form_data 表结构 ─── */
$cols = array_column($pdo->query('PRAGMA table_info(flow_form_data)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$need = ['instance_id', 'node_id', 'step', 'form_code', 'data_json', 'submitted_by', 'submitted_at'];
$okC = true;
foreach ($need as $c) { if (!in_array($c, $cols)) { $okC = false; } }
ck('flow_form_data 表结构完整', $okC, implode(',', $cols));

/* ─── 3. flow_form_data 存取 ─── */
$pdo->prepare('INSERT INTO flow_form_data (instance_id,node_id,step,form_code,data_json,submitted_by,submitted_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
    ->execute([9901, 8801, 2, 'po-check', json_encode(['结论' => '同意', '备注' => '验收合格'], JSON_UNESCAPED_UNICODE), 'li', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$ffdId = (int) $pdo->lastInsertId();
$row = $pdo->prepare('SELECT * FROM flow_form_data WHERE id=?'); $row->execute([$ffdId]);
$r = $row->fetch(PDO::FETCH_ASSOC);
ck('flow_form_data 写入可读', $r && $r['form_code'] === 'po-check' && $r['instance_id'] == 9901 && $r['node_id'] == 8801);
$d = json_decode((string) $r['data_json'], true);
ck('data_json 存取完整', ($d['结论'] ?? '') === '同意');
// upsert 语义：同实例同节点覆盖
$pdo->prepare('INSERT INTO flow_form_data (instance_id,node_id,step,form_code,data_json,submitted_by,submitted_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
    ->execute([9901, 8801, 2, 'po-check', json_encode(['结论' => '驳回', '备注' => '数量不符'], JSON_UNESCAPED_UNICODE), 'li', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$cnt = $pdo->query("SELECT COUNT(*) FROM flow_form_data WHERE instance_id=9901 AND node_id=8801")->fetchColumn();
ck('同节点多次提交为多行（M2 做 upsert）', (int) $cnt === 2, 'got=' . $cnt);

/* ─── 4. flow_nodes.form_code 列存在 ─── */
$nc = array_column($pdo->query('PRAGMA table_info(flow_nodes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
ck('flow_nodes.form_code 列', in_array('form_code', $nc));

/* ─── 5. subtable 渲染含列头（columns 传递）─── */
ck('子表渲染列头', str_contains($html, '>名称</th>') && str_contains($html, '>数量</th>'));

/* ─── 6. 子表显示模式：超高滚动 + 分页（行多不拉长表格）─── */
$def6 = FormControls::get('subtable');
ck('subtable 注册含 max_height/page_size 默认', array_key_exists('max_height', $def6['default']) && array_key_exists('page_size', $def6['default']));
// 滚动模式：max_height=240 → sub-scroll 容器
$np6 = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => [['name' => 'a', 'label' => 'A']], 'max_height' => 240]);
$h6 = FormControls::render('subtable', $np6);
ck('滚动模式渲染 max-height 容器', str_contains($h6, 'class="sub-scroll"') && str_contains($h6, 'max-height:240px'));
// 分页模式：page_size=2 + 5 行 → 分页条 + 非首页行 st-hide
$np7 = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => [['name' => 'a', 'label' => 'A']], 'page_size' => 2]);
$rows7 = json_encode([['a' => 1], ['a' => 2], ['a' => 3], ['a' => 4], ['a' => 5]], JSON_UNESCAPED_UNICODE);
$h7 = FormControls::render('subtable', $np7, $rows7);
ck('分页模式渲染分页条 data-pg-size', str_contains($h7, 'st-pagebar') && str_contains($h7, 'data-pg-size="2"'));
ck('分页模式渲染页码信息', str_contains($h7, 'class="st-pg-tot">3</b>') && str_contains($h7, '共 <b class="st-pg-rows">5</b>'));
ck('分页模式首页行显示/非首页 st-hide', substr_count($h7, 'class="st-row"') === 2 && substr_count($h7, 'st-row st-hide') === 3, substr_count($h7, 'st-row st-hide') . ' hide');
ck('分页模式行带 data-pg', str_contains($h7, 'data-pg="3"'));
// 默认值：max_height 默认 360 滚动容器
$np8 = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => [['name' => 'a', 'label' => 'A']]]);
$h8 = FormControls::render('subtable', $np8);
ck('默认 max_height=360 渲染滚动容器', str_contains($h8, 'max-height:360px'));
// 关闭滚动：max_height=0 → 无 sub-scroll
$np9 = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => [['name' => 'a', 'label' => 'A']], 'max_height' => 0]);
$h9 = FormControls::render('subtable', $np9);
ck('max_height=0 不渲染滚动容器', !str_contains($h9, 'sub-scroll') && !str_contains($h9, 'st-pagebar'));

/* ─── 7. S2/S3 列能力：calc 计算列 / sum 合计 / 汇总位置 / 行高 / 列宽 / max_rows ─── */
$colsS = [
    ['name' => 'name', 'label' => '物料', 'width' => 160],
    ['name' => 'qty', 'label' => '数量', 'type' => 'number', 'width' => 90],
    ['name' => 'price', 'label' => '单价', 'type' => 'number'],
    ['name' => 'amount', 'label' => '金额', 'type' => 'calc', 'expr' => 'qty*price', 'sum' => 1],
];
$npS = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => $colsS, 'sum_pos' => 'page', 'row_height' => 40, 'max_rows' => 300]);
$hS = FormControls::render('subtable', $npS, json_encode([['name' => '花椒油', 'qty' => 2, 'price' => 5, 'amount' => 10]], JSON_UNESCAPED_UNICODE));
ck('列宽渲染 min-width', str_contains($hS, 'min-width:160px') && str_contains($hS, 'min-width:90px'));
ck('calc 列渲染 data-expr', str_contains($hS, 'data-calc="amount"') && str_contains($hS, 'data-expr="qty*price"'));
ck('sum 合计渲染 st-sum', str_contains($hS, 'class="st-sum" data-sum="amount"'));
ck('data-sums 汇总列清单', str_contains($hS, 'data-sums="amount"'));
ck('sum_pos=page 标记', str_contains($hS, 'data-sum-pos="page"'));
ck('行高渲染', str_contains($hS, 'height:40px'));
ck('max_rows 渲染', str_contains($hS, 'data-max-rows="300"'));
// sum_pos=top 顶部汇总行
$npT = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => $colsS, 'sum_pos' => 'top']);
$hT = FormControls::render('subtable', $npT);
ck('sum_pos=top 渲染顶部汇总行', str_contains($hT, 'st-sumrow-top') && str_contains($hT, 'st-sum-top'));
// 无 sum 列时不输出 data-sums / 汇总行
$npN = FormControls::normalizeProps('subtable', ['label' => '明细', 'columns' => [['name' => 'a', 'label' => 'A']], 'sum_pos' => 'page']);
$hN = FormControls::render('subtable', $npN);
ck('无 sum 列不输出 data-sums', !str_contains($hN, 'data-sums=') && !str_contains($hN, 'st-sumrow-top'));

/* ─── 清理 ─── */
$pdo->exec('DELETE FROM flow_form_data WHERE instance_id=9901');

echo "\n结果: $pass/$fail 通过" . ($fail ? "（❌ $fail 失败）" : " ✅") . "\n";
exit($fail > 0 ? 1 : 0);
