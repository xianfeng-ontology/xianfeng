<?php
/* ---------------- 🏷️ 标签合规校验 API（LabelChecker · 规则引擎） ---------------- */
require_once __DIR__ . '/../core/LabelChecker.php';

if ($path === '/api/label/check' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $r = LabelChecker::check($d);
    json_out(['ok' => true] + $r);
}
