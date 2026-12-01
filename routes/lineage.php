<?php
/* ---------------- 数据血缘 + AI 督办 ---------------- */
/* 血缘记录（引擎签名调用 / 登录用户） */
if ($path === '/api/lineage/add' && $method === 'POST') {
    $me = currentUser();
    $authed = $me && isAdmin($me);
    if (!$authed) {
        $body = file_get_contents('php://input') ?: '';
        $authed = EngineAuth::verify($method, $path, $body, getallheaders()); // 引擎签名调用
    }
    if (!$authed) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '无权限']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(LineageService::add($raw));
}
/* 血缘查询（按对象查上下游） */
if ($path === '/api/lineage/query' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(LineageService::query((string) ($_GET['type'] ?? ''), (string) ($_GET['id'] ?? '')));
}
/* 最近血缘 */
if ($path === '/api/lineage/recent' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'lineage' => LineageService::recent()]);
}
/* AI 督办扫描 */
if ($path === '/api/supervise/scan' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(SuperviseService::scan((int) ($raw['hours'] ?? 24)));
}
