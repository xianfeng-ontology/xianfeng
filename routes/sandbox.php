<?php
/* ---------------- 变更包管道（沙箱-测试-转正） ---------------- */
$isAdmin2 = fn () => ($me = currentUser()) && isAdmin($me);
if ($path === '/api/sandbox/packages' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'packages' => ChangePackageService::list()]);
}
if ($path === '/api/sandbox/create' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::create((string) ($raw['name'] ?? ''), (string) ($raw['description'] ?? ''), (string) ($raw['engine'] ?? 'zhiwei'), (string) ($raw['forward'] ?? ''), (string) ($raw['rollback'] ?? '')));
}
if ($path === '/api/sandbox/apply-test' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::applyToTest((int) ($raw['id'] ?? 0)));
}
if ($path === '/api/sandbox/verify' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::verify((int) ($raw['id'] ?? 0)));
}
if ($path === '/api/sandbox/promote' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::promote((int) ($raw['id'] ?? 0)));
}
if ($path === '/api/sandbox/rollback' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::rollback((int) ($raw['id'] ?? 0)));
}
if ($path === '/api/sandbox/clone' && $method === 'POST' && $isAdmin2()) {
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(ChangePackageService::cloneToSandbox((string) ($raw['engine'] ?? 'zhiwei'), (string) ($raw['env'] ?? 'test')));
}
