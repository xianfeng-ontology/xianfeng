<?php
/* 鲜锋 · 部门级 Agent 交付面（试点 · 2026-10-24）
   定位：鲜锋只做「交付面/门面」，运行时归策元——本文件只做 API 代理，不建 agent 表、不存轨迹。
   GET  /api/dept/agents      → 代理策元 五件套检查（/api/agent/orchestrate/onboard-check）
   GET  /api/dept/actions     → 代理策元 动作清单（/api/onto/actions）
   POST /api/dept/action-run  → 代理策元 动作执行（/api/onto/action/run）
   GET  /api/dept/tasks       → 代理策元 编排台账（/api/agent/orchestrate/list）
   鉴权：鲜锋登录 + 双通道（会话 Cookie 透传 / EngineAuth 签名） */
require_once __DIR__ . '/../core/EngineAuth.php';
require_once __DIR__ . '/../core/EnginePeer.php';

if (str_starts_with($path, '/api/dept/')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }

    $map = [
        '/api/dept/agents' => ['GET', '/api/onto/dept-agents', ''],
        '/api/dept/actions' => ['GET', '/api/onto/actions', ''],
        '/api/dept/tasks' => ['GET', '/api/onto/dept-tasks', ''],
        '/api/dept/action-run' => ['POST', '/api/onto/action/run', 'body'],
    ];
    if (!isset($map[$path])) { json_out(['ok' => false, 'error' => '未知部门代理操作']); }
    [$m, $target, $mode] = $map[$path];
    $body = $mode === 'body' ? (string) file_get_contents('php://input') : '';
    $headers = ['Content-Type: application/json'];
    /* ⚠️ 不转发 Cookie：两引擎共享 PHPSESSID 存储，转发会让策元请求等本请求的 session 文件锁（P0-2 同款）；
       只走 EngineAuth 机器身份（策元 /api/onto 已开双通道）。 */
    foreach (EngineAuth::signHeaders($m, $target, $body) as $hk => $hv) { $headers[] = "$hk: $hv"; }
    $url = EnginePeer::url('ceyuan', $target) . ($path === '/api/dept/tasks' ? '?limit=30' : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($m === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode((string) $raw, true);
    if (!is_array($j)) { json_out(['ok' => false, 'error' => '策元代理失败 HTTP ' . $http . '：' . mb_substr((string) $raw, 0, 160)]); }
    json_out(['ok' => (bool) ($j['ok'] ?? false)] + $j);
}
