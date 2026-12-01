<?php
/** 鲜锋 · 对接适配器（AI 读文档生成 · 人工确认 · 自动执行）
 * 源系统：智味引擎 | 生成：IntegrationBrainService
 * 说明：本脚本由对接契约生成，拉取原生数据落独立原生湖。
 */
$base  = getenv('XF_RAW_智味引擎_BASE') ?: 'http://127.0.0.1:8082';
$rawDb = __DIR__ . '/../../data/raw/' . basename('智味引擎') . '.db';
@mkdir(dirname($rawDb), 0777, true);
$pdo = new PDO('sqlite:' . $rawDb);
$pdo->exec('CREATE TABLE IF NOT EXISTS raw_payload (id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint TEXT, method TEXT, payload TEXT, fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$endpoints = [
    ['GET', '/api/v1/status'],
    ['GET', '/api/v1/todo-summary'],
    ['GET', '/api/v1/me'],
    ['GET', '/api/v1/habits'],
    ['GET', '/api/v1/domain/stats'],
    ['GET', '/api/v1/search/semantic'],
];
$rows = 0;
foreach ($endpoints as [$method, $path]) {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, '{}'); }
    $body = curl_exec($ch);
    if ($body === false) { continue; }
    $st = $pdo->prepare('INSERT INTO raw_payload (endpoint, method, payload) VALUES (?,?,?)');
    $st->execute([$path, $method, mb_substr($body, 0, 4000)]);
    $rows++;
}
echo json_encode(['ok' => true, 'rows' => $rows, 'raw_db' => $rawDb], JSON_UNESCAPED_UNICODE);