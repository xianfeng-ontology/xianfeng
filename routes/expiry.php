<?php
/* ============================================================
 * 到期提醒 API（B4）
 * - GET  /api/expiry/calendar   工作台日历（分级+标色）
 * - POST /api/expiry/scan       扫描台账（分级统计）
 * - POST /api/expiry/push       执行推送（AlertPusher + 去重）
 * - POST /api/expiry/add        人工登记到期事项
 * - POST /api/expiry/done       标记完成（续期/处理完毕）
 * ============================================================ */
require_once __DIR__ . '/../core/ExpiryService.php';

if ($path === '/api/expiry/calendar' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'calendar' => ExpiryService::calendar()]);
}

if ($path === '/api/expiry/scan' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $scan = ExpiryService::scan();
    json_out([
        'ok' => true,
        'stats' => ['overdue' => count($scan['overdue']), 'today' => count($scan['today']), 'soon' => count($scan['soon']), 'ok' => count($scan['ok'])],
        'overdue' => array_slice($scan['overdue'], 0, 50),
        'today' => $scan['today'],
        'soon' => array_slice($scan['soon'], 0, 50),
    ]);
}

if ($path === '/api/expiry/push' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $r = ExpiryService::push();
    json_out(['ok' => true, 'push' => $r]);
}

if ($path === '/api/expiry/add' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $etype = trim((string) ($d['etype'] ?? 'other'));
    $subject = trim((string) ($d['subject'] ?? ''));
    $expiryDate = trim((string) ($d['expiry_date'] ?? ''));
    if ($subject === '' || $expiryDate === '') { json_out(['ok' => false, 'error' => '主体与到期日必填']); }
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_by,created_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$etype, $subject, trim((string) ($d['ref'] ?? '')), $expiryDate, (int) ($d['remind_days'] ?? 30), 'active', (string) ($me['username'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
}

if ($path === '/api/expiry/done' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($d['id'] ?? 0);
    if ($id === 0) { json_out(['ok' => false, 'error' => '缺少 ID']); }
    $pdo = Database::pdo();
    $pdo->prepare("UPDATE expiry_track SET status='done' WHERE id=?")->execute([$id]);
    json_out(['ok' => true]);
}
