<?php
/* ---------------- 🤖 全局问数 API（AskEngine · 只读） ---------------- */
require_once __DIR__ . '/../core/AskEngine.php';
require_once __DIR__ . '/../core/QueryExecutor.php';

if ($path === '/api/ask' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q === '') { json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => '请输入问题']]); }
    $r = AskEngine::route($q, $me);
    if ($r === null) {
        json_out(['ok' => false, 'code' => 'NO_MATCH', 'message' => '未命中问数函数，交还 AI 助手']);
    }
    json_out($r);
}

/* 问数函数列表（前端可展示能力） */
if ($path === '/api/ask/functions' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    // 简单列表：函数名 + 描述
    $r = new ReflectionClass('AskEngine');
    $m = $r->getMethod('functions');
    $m->setAccessible(true);
    $fns = $m->invoke(null);
    $out = [];
    foreach ($fns as $k => $f) {
        $out[] = ['code' => $k, 'name' => $f['name'], 'desc' => $f['desc']];
    }
    json_out(['ok' => true, 'functions' => $out]);
}
