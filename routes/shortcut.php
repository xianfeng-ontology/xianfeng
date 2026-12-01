<?php
/* ---------------- 指令码解析 API（Shortcut Protocol · 平台基础能力） ---------------- */
if ($path === '/api/shortcut/resolve' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => '未登录']); }
    require_once __DIR__ . '/../core/ShortcutResolver.php';
    $code = (string) ($_GET['code'] ?? '');
    $hit = ShortcutResolver::resolve($code);
    if (!$hit) { json_out(['ok' => true, 'hit' => false, 'code' => $code]); }
    // 授权校验（指令码不绕过权限：admin 放行 + app_grants APP 授权匹配）
    $hasOk = isAdmin($me);
    if (!$hasOk) {
        try {
            $pdo = Database::pdo();
            $rolesRaw = $me['roles'] ?? $me['role'] ?? '';
            $rolesArr = is_array($rolesRaw) ? array_values(array_filter(array_map('trim', $rolesRaw))) : array_filter(array_map('trim', explode(',', (string) $rolesRaw)));
            $ph = implode(',', array_fill(0, count($rolesArr), '?'));
            $gs = $pdo->prepare("SELECT 1 FROM app_grants WHERE enabled=1 AND scope='app' AND app_code=? AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ($ph))) LIMIT 1");
            $gp = [$hit['app_code'], $me['username'] ?? ''];
            foreach ($rolesArr as $r) { $gp[] = $r; }
            $gs->execute($gp);
            $hasOk = (bool) $gs->fetchColumn();
        } catch (Throwable $e) {}
    }
    if (!$hasOk) { json_out(['ok' => true, 'hit' => false, 'code' => $code, 'denied' => true, 'app_code' => $hit['app_code']]); }
    json_out(['ok' => true, 'hit' => true, 'code' => $code, 'target' => $hit]);
}
if ($path === '/api/shortcut/suggest' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => '未登录']); }
    require_once __DIR__ . '/../core/ShortcutResolver.php';
    $q = (string) ($_GET['q'] ?? '');
    $limit = min(12, max(1, (int) ($_GET['limit'] ?? 8)));
    json_out(['ok' => true, 'q' => $q, 'items' => ShortcutResolver::suggest($q, $limit)]);
}
