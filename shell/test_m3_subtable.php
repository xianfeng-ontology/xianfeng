<?php
/* M3 主子表独立建表单测：表名白名单 / 建表列类型 / 写行读行 / 全量重写 / 注入防护 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/SubTableService.php';
require __DIR__ . '/../core/FormControls.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $info = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($info !== '' ? " | $info" : '') . "\n"; }
}

$pdo = Database::pdo();
$pdo->exec('DROP TABLE IF EXISTS "m3_items"');
$pdo->exec('DROP TABLE IF EXISTS "m3_orders"');

/* ─── 1. 表名白名单 ─── */
ck('合法表名', SubTableService::validateTable('po_items'));
ck('合法表名带数字下划线', SubTableService::validateTable('a1_b2'));
ck('拒绝大写开头', !SubTableService::validateTable('PoItems'));
ck('拒绝数字开头', !SubTableService::validateTable('1items'));
ck('拒绝特殊字符', !SubTableService::validateTable('po-items;DROP'));
ck('拒绝空/超长', !SubTableService::validateTable('') && !SubTableService::validateTable(str_repeat('a', 33)));

/* ─── 2. 列类型推断 ─── */
ck('number→NUMERIC', SubTableService::columnType('number') === 'NUMERIC');
ck('int→INTEGER', SubTableService::columnType('int') === 'INTEGER');
ck('text→TEXT', SubTableService::columnType('text') === 'TEXT');

/* ─── 3. 建表 ─── */
$cols = [['name' => 'name', 'label' => '名称', 'type' => 'text'], ['name' => 'qty', 'label' => '数量', 'type' => 'number'], ['name' => 'price', 'label' => '单价', 'type' => 'number']];
SubTableService::ensureTable('m3_items', $cols);
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='m3_items'")->fetchAll(PDO::FETCH_COLUMN);
ck('建表成功', count($tables) === 1);
$colDefs = $pdo->query('PRAGMA table_info(m3_items)')->fetchAll(PDO::FETCH_ASSOC);
$colTypes = [];
foreach ($colDefs as $c) { $colTypes[$c['name']] = $c['type']; }
ck('含基础列 parent_id', isset($colTypes['parent_id']));
ck('用户列类型正确', ($colTypes['qty'] ?? '') === 'NUMERIC' && ($colTypes['name'] ?? '') === 'TEXT');

/* ─── 4. 写行 + 读行 ─── */
$rows = [['name' => '花椒油', 'qty' => '500', 'price' => '28.5'], ['name' => '辣椒酱', 'qty' => '200', 'price' => '15']];
SubTableService::replaceRows('m3_items', 1001, $rows, $cols);
$got = SubTableService::readRows('m3_items', 1001);
ck('写入 2 行', count($got) === 2, 'got=' . count($got));
ck('行数据正确', ($got[0]['name'] ?? '') === '花椒油' && (string) ($got[0]['qty'] ?? '') === '500' && (string) ($got[1]['price'] ?? '') === '15');
ck('parent_id 隔离', count(SubTableService::readRows('m3_items', 1002)) === 0);

/* ─── 5. 全量重写（DELETE+INSERT 语义） ─── */
SubTableService::replaceRows('m3_items', 1001, [['name' => '豆瓣酱', 'qty' => '100', 'price' => '9.9']], $cols);
$got2 = SubTableService::readRows('m3_items', 1001);
ck('重写后仅 1 行', count($got2) === 1, 'got=' . count($got2));
ck('重写内容更新', ($got2[0]['name'] ?? '') === '豆瓣酱');

/* ─── 6. 注入防护：非法表名不建不写 ─── */
SubTableService::ensureTable("m3_x';DROP TABLE m3_items;--", $cols);
$t2 = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'm3_x%'")->fetchColumn();
ck('非法表名不建表', (int) $t2 === 0);
SubTableService::replaceRows("m3_items';DROP TABLE m3_items;--", 1, [['name' => 'x']], $cols);
ck('非法表名不写行', count(SubTableService::readRows('m3_items', 1)) === 0);

/* ─── 7. 子表控件渲染（含行 + 添加按钮 + data-table） ─── */
$np = FormControls::normalizeProps('subtable', ['label' => '采购明细', 'name' => 'items', 'table' => 'm3_items', 'columns' => $cols]);
$html = FormControls::render('subtable', $np, json_encode($rows, JSON_UNESCAPED_UNICODE));
ck('渲染含 st-body 与行', str_contains($html, 'st-body') && str_contains($html, '花椒油'));
ck('渲染含添加行按钮', str_contains($html, 'addRow'));
ck('渲染含 data-table', str_contains($html, 'data-table="m3_items"'));
ck('渲染行 name=_subs', str_contains($html, 'name="_subs[items][0][name]"'));
$np2 = FormControls::normalizeProps('subtable', ['label' => '明细', 'name' => 'x', 'columns' => []]);
$html2 = FormControls::render('subtable', $np2, '');
ck('空行时含模板行', str_contains($html2, 'st-row'));

/* ─── 清理 ─── */
$pdo->exec('DROP TABLE IF EXISTS "m3_items"');
$pdo->exec('DROP TABLE IF EXISTS "m3_orders"');

echo "\n结果: $pass/$fail 通过" . ($fail ? "（❌ $fail 失败）" : " ✅") . "\n";
exit($fail > 0 ? 1 : 0);
