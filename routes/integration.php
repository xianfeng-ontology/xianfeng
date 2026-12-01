<?php
/* ---------------- 对接大脑（异构系统自主对接 P1：感知-连接-流动） ---------------- */
/* 文档源抓取器：给 URL（+可选 Basic 登录）→ 自动抓接口文档 → 文档文本 */
if ($path === '/api/integration/fetch-doc' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $auth = [
        'basic_user' => (string) ($raw['basic_user'] ?? ''),
        'basic_pass' => (string) ($raw['basic_pass'] ?? ''),
        'cookie'     => (string) ($raw['cookie'] ?? ''),
        'bearer'     => (string) ($raw['bearer'] ?? ''),
    ];
    json_out(DocFetcher::fetch((string) ($raw['url'] ?? ''), $auth));
}
/* AI 读接口文档 → 契约草案 */
if ($path === '/api/integration/parse' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可创建对接契约']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::parseDocument((string) ($raw['source_name'] ?? ''), (string) ($raw['doc'] ?? '')));
}
/* 契约确认（人工确认制 → 生成适配器） */
if ($path === '/api/integration/confirm' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可确认']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::confirm((int) ($raw['id'] ?? 0)));
}
/* 运行适配器 → 原生湖 */
if ($path === '/api/integration/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可运行']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::run((int) ($raw['id'] ?? 0)));
}
/* 契约列表 + 运行日志 */
if ($path === '/api/integration/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'contracts' => IntegrationBrainService::list(), 'runs' => IntegrationBrainService::runs()]);
}
/* 语义映射：AI 提案（契合指导） */
if ($path === '/api/integration/mapping-propose' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::proposeMappings((int) ($raw['contract_id'] ?? 0)));
}
/* 语义映射：人工确认沉淀 */
if ($path === '/api/integration/mapping-confirm' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::confirmMappings(array_map('intval', (array) ($raw['ids'] ?? []))));
}
/* 映射字典 */
if ($path === '/api/integration/mappings' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'dict' => IntegrationBrainService::mappingDict()]);
}
/* P2 数据转换：预览（原生湖 + 映射字典 → 我方字段） */
if ($path === '/api/integration/transform' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(TransformService::preview((int) ($raw['contract_id'] ?? 0), (string) ($raw['endpoint'] ?? '')));
}
/* P2 数据转换：确认入库（调智味批量建档） */
if ($path === '/api/integration/transform-apply' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(TransformService::apply((int) ($raw['contract_id'] ?? 0), (array) ($raw['items'] ?? [])));
}
/* P3 双向供给：生成供给契约（只读白名单） */
if ($path === '/api/integration/supply-generate' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    json_out(IntegrationBrainService::supplyGenerate());
}
/* P3 双向供给：生成对接文档 */
if ($path === '/api/integration/supply-doc' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(IntegrationBrainService::supplyDoc((int) ($raw['contract_id'] ?? 0)));
}
/* P3 双向供给：供给契约列表 */
if ($path === '/api/integration/supply-list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'supply' => IntegrationBrainService::supplyList()]);
}
/* 🧩 集成中心 · 引擎连接检查（服务端代理，规避跨端口 CORS） */
if ($path === '/api/integration/engine-check' && $method === 'GET') {
$me = currentUser();
if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
require_once __DIR__ . '/../core/SsoService.php';
$engines = SsoService::engines();
/* P0: parallel engine check (2026-09-28) - was serial 4.4s (zhushi/lingcui not built,
   each ~2s connect timeout) so UI stuck at checking. curl_multi + 1s timeout. */
$handles = []; $meta = [];
$mh = curl_multi_init();
foreach ($engines as $k => $e2) {
    $base = rtrim((string) ($e2['base_url'] ?? ''), '/');
    $meta[$k] = ['name' => (string) ($e2['name'] ?? $k), 'base_url' => $base];
    if ($base === '') { continue; }
    $h2 = curl_init($base . '/api/health');
    curl_setopt_array($h2, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_SSL_VERIFYPEER => false]);
    curl_multi_add_handle($mh, $h2);
    $handles[$k] = $h2;
}
if ($handles) {
    do { $mstat = curl_multi_exec($mh, $mrun); if ($mrun) { curl_multi_select($mh, 0.2); } } while ($mrun && $mstat === CURLM_OK);
}
$out = [];
foreach ($meta as $k => $mm) {
    $status = 'down'; $latency = 0; $err = '';
    if (isset($handles[$k])) {
        $h2 = $handles[$k];
        $body = curl_multi_getcontent($h2);
        $latency = (int) round(curl_getinfo($h2, CURLINFO_TOTAL_TIME) * 1000);
        $code = (int) curl_getinfo($h2, CURLINFO_HTTP_CODE);
        if ($body === false || $body === null) { $err = (string) curl_error($h2); }
        elseif ($code >= 200 && $code < 500) { $status = 'up'; }
        curl_multi_remove_handle($mh, $h2);
        curl_close($h2);
    } else { $err = 'not configured'; }
    $out[] = ['code' => $k, 'name' => $mm['name'], 'base_url' => $mm['base_url'], 'status' => $status, 'latency' => $latency, 'err' => $err];
}
if ($mh) { curl_multi_close($mh); }
json_out(['ok' => true, 'engines' => $out]);
}
