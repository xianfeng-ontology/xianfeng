<?php
/* ---------------- 报表工坊（Query Studio：SQL 定义驱动 · 只读 · 可发布 API） ---------------- */
/* 🔒 F1 修复（掘其用 2026-09-16）：设计态闸类【无条件加载】—— 原仅在窄条件分支 require，致 /api/reports/execute 等端点 Fatal「Class "DesignAccess" not found」 */
require_once __DIR__ . '/../core/DesignAccess.php';
/* 🔒 P3 克隆：报表【设计类】写入强制闸 */
if ($method === 'POST' && in_array($path, ['/api/reports/save', '/api/reports/publish', '/api/reports/delete'], true)) { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('报表设计器'); }
/* 执行查询（管理员：SQL → 只读结果 + 列推断） */
if ($path === '/api/reports/execute' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $sql = (string) ($raw['sql'] ?? '');
    $engine = (string) ($raw['engine'] ?? 'zhiwei');
    /* CREATE VIEW 识别 → 建视图（报表可复用数据源） */
    if (preg_match('/^\s*create\s+view\b/i', $sql)) {
        json_out(QueryStudioService::createView($sql, $engine));
    }
    json_out(QueryStudioService::execute($sql, $engine));
}
/* 视图列表（报表数据源选择用） */
if ($path === '/api/reports/views' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $engine = (string) ($_GET['engine'] ?? 'zhiwei');
    json_out(['ok' => true, 'views' => QueryStudioService::listViews($engine)]);
}
/* AI 生成 SQL */
if ($path === '/api/reports/ai-generate' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(QueryStudioService::aiGenerate((string) ($raw['natural'] ?? '')));
}
/* 保存报表定义 */
if ($path === '/api/reports/save' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(QueryStudioService::save((string) ($raw['name'] ?? ''), (string) ($raw['sql'] ?? ''), (string) ($raw['engine'] ?? 'zhiwei'), (array) ($raw['columns'] ?? []), (string) ($raw['description'] ?? ''), (array) ($raw['ag_opts'] ?? [])));
}
/* 运行报表定义 */
if ($path === '/api/reports/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(QueryStudioService::run((int) ($raw['id'] ?? 0)));
}
/* 发布只读 API */
if ($path === '/api/reports/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(QueryStudioService::publish((int) ($raw['id'] ?? 0)));
}
/* 报表列表 */
if ($path === '/api/reports/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'reports' => QueryStudioService::list()]);
}
/* 删除报表 */
if ($path === '/api/reports/delete' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(QueryStudioService::remove((int) ($raw['id'] ?? 0)));
}
/* 已发布报表的只读数据端点（引擎签名可调，铁律只读） */
if (preg_match('#^/api/reports/(\d+)/data$#', $path, $m) && $method === 'GET') {
    $id = (int) $m[1];
    $r = QueryStudioService::find($id);
    if (!$r || $r['status'] !== 'published') {
        json_out(['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => '报表未发布']]);
    }
    $authed = ($me = currentUser()) ? true : EngineAuth::verify($method, $path, '', getallheaders());
    if (!$authed) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '无权限（需登录或引擎签名）']]);
    }
    $res = QueryStudioService::execute($r['sql_text'], $r['engine']);
    if (!$res['ok']) {
        json_out($res);
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'report' => $r['name'], 'count' => $res['count'], 'rows' => $res['rows'], 'columns' => $res['columns']], JSON_UNESCAPED_UNICODE);
    exit;
}
