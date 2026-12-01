<?php
/* ---------------- 发布 API（外部联动：写草稿 → 人工确认 → 转业务） ---------------- */
/* 接收外部草稿（签名 / admin） */
if ($path === '/api/publish/draft' && $method === 'POST') {
    $me = currentUser();
    $authed = $me && isAdmin($me);
    if (!$authed) {
        $body = file_get_contents('php://input') ?: '';
        $authed = EngineAuth::verify($method, $path, $body, getallheaders());
    }
    if (!$authed) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '无权限']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ExternalInboxService::receive($raw));
}
/* 待确认草稿列表 */
if ($path === '/api/publish/inbox' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    json_out(['ok' => true, 'inbox' => ExternalInboxService::list('received')]);
}
/* 草稿详情 */
if ($path === '/api/publish/detail' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    json_out(['ok' => true, 'draft' => ExternalInboxService::find((int) ($_GET['id'] ?? 0))]);
}
/* 确认草稿 */
if ($path === '/api/publish/confirm' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ExternalInboxService::confirm((int) ($raw['id'] ?? 0)));
}
/* 驳回草稿 */
if ($path === '/api/publish/reject' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ExternalInboxService::reject((int) ($raw['id'] ?? 0), (string) ($raw['note'] ?? '')));
}
