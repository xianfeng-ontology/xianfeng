<?php
/* ---------------- 📊 智能洞察 API（Insight · 角色驾驶舱） ---------------- */
require_once __DIR__ . '/../core/Insight.php';
require_once __DIR__ . '/../core/MaterialMatch.php';

if ($path === '/api/insight/dashboard' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(Insight::dashboard($me));
}
