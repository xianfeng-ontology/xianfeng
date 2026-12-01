<?php
/* ---------------- 🧮 配方计算 API（RecipeCalc · 只读） ---------------- */
require_once __DIR__ . '/../core/RecipeCalc.php';

if ($path === '/api/recipe/calc' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0);
    $type = (string) ($_GET['type'] ?? 'cost'); // cost/ingredients/compliance/stats
    if ($id <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '配方ID必填']]); }
    $r = match ($type) {
        'cost' => RecipeCalc::cost($id),
        'ingredients' => RecipeCalc::ingredients($id),
        'compliance' => RecipeCalc::compliance($id),
        'stats' => RecipeCalc::stats($id),
        default => ['ok' => false, 'error' => '未知计算类型'],
    };
    json_out($r);
}
