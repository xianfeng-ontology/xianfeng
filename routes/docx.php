<?php
/* ---------------- 📄 配方报告导出 API（DocxWriter · 零依赖 .docx） ---------------- */
require_once __DIR__ . '/../core/DocxWriter.php';

if ($path === '/api/recipe/export-docx' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '配方ID必填']]); }
    // 取配方数据
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity='formal_recipe'");
    $st->execute([$id]);
    $data = json_decode((string) $st->fetchColumn(), true) ?: [];
    // BOM 行
    $bom = [];
    try {
        $bq = $pdo->prepare("SELECT material_name, quantity, unit, price, cost FROM recipe_bom WHERE parent_id=? ORDER BY id");
        $bq->execute([$id]);
        $bom = $bq->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { /* 无 BOM */ }
    // 生成报告
    $doc = new DocxWriter();
    $doc->title('配方报告：' . ($data['name'] ?? ('#' . $id)))
        ->heading(1, '基本信息')
        ->lines("配方编码：" . ($data['code'] ?? '') . "\n版本：" . ($data['version'] ?? '') . "\n状态：" . ($data['status'] ?? '') . "\n使用范围：" . ($data['usage_scope'] ?? ''))
        ->heading(2, '配料明细');
    if ($bom) {
        $rows = array_map(fn($b) => [$b['material_name'], $b['quantity'] . ($b['unit'] ?? ''), $b['price'] ?? '', $b['cost'] ?? ''], $bom);
        $doc->table(['原料', '用量', '单价', '成本'], $rows);
    } else {
        $doc->paragraph('（无配料明细）');
    }
    $doc->heading(3, '说明')
        ->paragraph($data['remark'] ?? '');
    $tmp = $doc->build('配方报告', sys_get_temp_dir() . '/zhiwei_recipe_' . $id . '.docx');
    if (!is_file($tmp)) { json_out(['ok' => false, 'error' => '生成失败']); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="recipe_' . $id . '.docx"');
    readfile($tmp);
    @unlink($tmp);
    exit;
}
