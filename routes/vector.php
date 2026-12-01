<?php
/* ---------------- 🔍 向量检索 API（VectorService · 语义搜索） ---------------- */
require_once __DIR__ . '/../core/VectorService.php';
require_once __DIR__ . '/../core/KbService.php';

if ($path === '/api/vector/search' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $q = trim((string) ($_GET['q'] ?? ''));
    $top = max(1, min(20, (int) ($_GET['top'] ?? 5)));
    if ($q === '') { json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => '请输入查询']]); }
    $r = VectorService::search($q, $top);
    json_out(['ok' => true] + $r);
}

if ($path === '/api/vector/index' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可索引']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $docId = (int) ($d['doc_id'] ?? 0);
    if ($docId <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => 'doc_id 必填']]); }
    json_out(VectorService::index($docId));
}
