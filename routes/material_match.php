<?php
/* ---------------- 🔄 替代料推荐 API（MaterialMatch） ---------------- */
require_once __DIR__ . '/../core/MaterialMatch.php';

if ($path === '/api/material/similar' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0);
    $top = max(1, min(10, (int) ($_GET['top'] ?? 5)));
    if ($id <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '原料ID必填']]); }
    json_out(MaterialMatch::similar($id, $top));
}

if ($path === '/api/material/compare' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $a = (int) ($_GET['a'] ?? 0);
    $b = (int) ($_GET['b'] ?? 0);
    if ($a <= 0 || $b <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '两个原料ID必填']]); }
    json_out(MaterialMatch::compare($a, $b));
}
