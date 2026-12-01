<?php
/* ═══════════════════════════════════════════════════════════
   /api/features · 功能中心（功能目录）
   GET  列表（全字段：描述/细分清单/域/现状/待改善/提升日志/修改人时间）
   POST save | delete | log（追加共同提升日志）
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/Database.php';

if ($path !== '/api/features') { /* 非本路由放行 */ } else {
$me = currentUser();
if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
$admin = in_array($me['role'] ?? '', ['admin'], true);
$meUser = (string) ($me['username'] ?? '');
$pdo = Database::pdo();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = [];
    foreach ($pdo->query('SELECT * FROM feature_meta ORDER BY domain, code')->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $rows[] = [
            'id' => (int) $f['id'], 'code' => $f['code'], 'name' => $f['name'],
            'desc' => (string) ($f['desc_text'] ?? ''), 'domain' => (string) ($f['domain'] ?? '系统'),
            'status' => (string) ($f['status'] ?? '规划'),
            'sub_items' => json_decode((string) ($f['sub_items'] ?? '[]'), true) ?: [],
            'improvements' => (string) ($f['improvements'] ?? ''),
            'changelog' => (string) ($f['changelog'] ?? ''),
            'updated_by' => (string) ($f['updated_by'] ?? ''), 'updated_at' => (string) ($f['updated_at'] ?? ''),
        ];
    }
    json_out(['ok' => true, 'features' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $now = date('Y-m-d H:i:s');
    if ($action === 'save') {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $name = trim((string) ($d['name'] ?? ''));
        if (!preg_match('/^[A-Z0-9-]{1,12}$/', $code) || $name === '') { json_out(['ok' => false, 'error' => '功能代号/名称必填']); }
        $subItems = json_encode(array_values(array_filter(array_map('trim', (array) ($d['sub_items'] ?? [])))), JSON_UNESCAPED_UNICODE);
        $st = $pdo->prepare('SELECT id FROM feature_meta WHERE code=?');
        $st->execute([$code]);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE feature_meta SET name=?, desc_text=?, sub_items=?, domain=?, status=?, improvements=?, changelog=?, updated_by=?, updated_at=? WHERE code=?')
                ->execute([$name, (string) ($d['desc'] ?? ''), $subItems, (string) ($d['domain'] ?? '系统'), (string) ($d['status'] ?? '规划'),
                    (string) ($d['improvements'] ?? ''), (string) ($d['changelog'] ?? ''), $meUser, $now, $code]);
        } else {
            $pdo->prepare('INSERT INTO feature_meta (code, name, desc_text, sub_items, domain, status, improvements, changelog, updated_by, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$code, $name, (string) ($d['desc'] ?? ''), $subItems, (string) ($d['domain'] ?? '系统'), (string) ($d['status'] ?? '规划'),
                    (string) ($d['improvements'] ?? ''), (string) ($d['changelog'] ?? ''), $meUser, $meUser, $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'delete') {
        $pdo->prepare('DELETE FROM feature_meta WHERE code=?')->execute([strtoupper(trim((string) ($d['code'] ?? '')))]);
        json_out(['ok' => true]);
    } elseif ($action === 'log') {
        /* 追加共同提升日志（保历史） */
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $entry = trim((string) ($d['entry'] ?? ''));
        if ($entry === '') { json_out(['ok' => false, 'error' => '日志内容必填']); }
        $st = $pdo->prepare('SELECT changelog FROM feature_meta WHERE code=?');
        $st->execute([$code]);
        $cur = (string) $st->fetchColumn();
        $line = '[' . $now . '] ' . $meUser . '：' . $entry;
        $new = $cur !== '' ? $cur . "\n" . $line : $line;
        $pdo->prepare('UPDATE feature_meta SET changelog=?, updated_by=?, updated_at=? WHERE code=?')->execute([$new, $meUser, $now, $code]);
        json_out(['ok' => true]);
    } else {
        json_out(['ok' => false, 'error' => '未知动作']);
    }
}
} /* /api/features 路由块结束 */
