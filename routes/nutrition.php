<?php
/* ---------------- 🥗 营养计算 API（NutritionCalc · GB28050） ---------------- */
require_once __DIR__ . '/../core/NutritionCalc.php';

if ($path === '/api/nutrition/calc' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $items = (array) ($d['items'] ?? []);
    $custom = (array) ($d['custom'] ?? []);
    $perKg = (array) ($d['per_kg'] ?? []);
    $r = NutritionCalc::calc($items, $custom, $perKg);
    json_out(['ok' => true] + $r);
}

/* 内置原料营养库（前端可选原料） */
if ($path === '/api/nutrition/builtin' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $builtin = NutritionCalc::builtin();
    $out = [];
    foreach ($builtin as $name => $nut) {
        $out[] = ['name' => $name] + $nut;
    }
    json_out(['ok' => true, 'items' => $out]);
}
