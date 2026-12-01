<?php
/* ---------------- 🏷️ 标签联动 API（PackLabel · 配方→标签） ---------------- */
require_once __DIR__ . '/../core/PackLabel.php';

if ($path === '/api/label/sync' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $rid = (int) ($d['recipe_id'] ?? 0);
    if ($rid <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '配方ID必填']]); }
    json_out(PackLabel::syncByRecipe($rid, (string) ($me['username'] ?? 'system')));
}

if ($path === '/api/label/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $lid = (int) ($d['label_id'] ?? 0);
    if ($lid <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '标签ID必填']]); }
    json_out(PackLabel::publish($lid, (string) ($me['username'] ?? 'system')));
}

if ($path === '/api/label/for' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rid = (int) ($_GET['recipe_id'] ?? 0);
    if ($rid <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '配方ID必填']]); }
    $l = PackLabel::labelFor($rid);
    json_out(['ok' => true, 'label' => $l]);
}
