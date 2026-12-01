<?php
/* ═══════════════════════════════════════════════════════════
   /api/apps-manage · 应用中心（APP 管理中心）
   GET  列表（app_defs + 页签数/授权数）
   POST save_app | toggle_app | delete_app | save_tab | delete_tab
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/AppCode.php'; /* P2 编码校验（2026-08-18） */

if ($path !== '/api/apps-manage') { /* 非本路由放行 */ } else {
$me = currentUser();
if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
$admin = in_array($me['role'] ?? '', ['admin'], true);
$pdo = Database::pdo();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = [];
    foreach ($pdo->query('SELECT * FROM app_defs ORDER BY domain, code')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM app_tabs WHERE app_id=?');
        $st->execute([$a['id']]);
        $rows[] = [
            'id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'icon' => $a['icon'],
            'intro' => (string) ($a['intro'] ?? ''), 'domain' => (string) ($a['domain'] ?? '系统'),
            'type' => (string) ($a['type'] ?? 'business'), 'entity' => (string) ($a['entity'] ?? ''),
            'enabled' => (int) ($a['enabled'] ?? 1), 'status' => (string) ($a['status'] ?? 'draft'),
            'shortcut' => (string) ($a['shortcut'] ?? ''), 'url' => (string) ($a['url'] ?? ''),
            'tabs' => (int) $st->fetchColumn(), 'use_count' => (int) ($a['use_count'] ?? 0),
            'life_sign' => (string) ($a['life_sign'] ?? ''), 'updated_at' => (string) ($a['updated_at'] ?? ''),
        ];
    }
    json_out(['ok' => true, 'apps' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$admin) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $now = date('Y-m-d H:i:s');
    $code = strtoupper(trim((string) ($d['code'] ?? '')));
    if ($action === 'save_app') {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => 'APP 名称必填']); }
        /* P2：编码校验——存量编辑(UPDATE)放行旧码，新建(INSERT)强制合规（2026-08-18） */
        $st = $pdo->prepare('SELECT id FROM app_defs WHERE code=?');
        $st->execute([$code]);
        $existing = $st->fetchColumn();
        if (!$existing && !appCodeValid($code)) { json_out(['ok' => false, 'error' => appCodeHint()]); }
        if ($existing) {
            $pdo->prepare('UPDATE app_defs SET name=?, icon=?, intro=?, domain=?, type=?, entity=?, status=?, updated_at=? WHERE code=?')
                ->execute([$name, (string) ($d['icon'] ?? '📦'), (string) ($d['intro'] ?? ''), (string) ($d['domain'] ?? '系统'),
                    (string) ($d['type'] ?? 'business'), (string) ($d['entity'] ?? ''), (string) ($d['status'] ?? 'published'), $now, $code]);
        } else {
            $pdo->prepare('INSERT INTO app_defs (code, name, icon, intro, domain, type, entity, enabled, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,1,?,?,?)')
                ->execute([$code, $name, (string) ($d['icon'] ?? '📦'), (string) ($d['intro'] ?? ''), (string) ($d['domain'] ?? '系统'),
                    (string) ($d['type'] ?? 'business'), (string) ($d['entity'] ?? ''), (string) ($d['status'] ?? 'published'), $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'toggle_app') {
        $pdo->prepare('UPDATE app_defs SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE code=?')->execute([$now, $code]);
        json_out(['ok' => true]);
    } elseif ($action === 'delete_app') {
        $stD = $pdo->prepare('SELECT id FROM app_defs WHERE code=?');
        $stD->execute([$code]);
        $aid = (int) $stD->fetchColumn();
        if ($aid) { $pdo->prepare('DELETE FROM app_tabs WHERE app_id=?')->execute([$aid]); }
        $pdo->prepare('DELETE FROM app_defs WHERE code=?')->execute([$code]);
        json_out(['ok' => true]);
    } elseif ($action === 'save_tab') {
        $stA = $pdo->prepare('SELECT id FROM app_defs WHERE code=?');
        $stA->execute([$code]);
        $aid = (int) $stA->fetchColumn();
        if (!$aid) { json_out(['ok' => false, 'error' => 'APP 不存在']); }
        $tabNo = trim((string) ($d['tab_code'] ?? ''));
        $tabName = trim((string) ($d['tab_name'] ?? ''));
        if (!preg_match('/^[A-Z0-9]{1,6}$/', $tabNo) || $tabName === '') { json_out(['ok' => false, 'error' => '页签代号/名称必填']); }
        $st = $pdo->prepare('SELECT id FROM app_tabs WHERE app_id=? AND tab_no=?');
        $st->execute([$aid, $tabNo]);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE app_tabs SET name=?, updated_at=? WHERE app_id=? AND tab_no=?')
                ->execute([$tabName, $now, $aid, $tabNo]);
        } else {
            $max = $pdo->prepare('SELECT COALESCE(MAX(sort),0)+1 FROM app_tabs WHERE app_id=?');
            $max->execute([$aid]);
            $pdo->prepare('INSERT INTO app_tabs (app_id, tab_no, name, icon, ftype, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,1,?,?)')
                ->execute([$aid, $tabNo, $tabName, '🧩', 'form', (int) $max->fetchColumn(), $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'delete_tab') {
        $stA2 = $pdo->prepare('SELECT id FROM app_defs WHERE code=?');
        $stA2->execute([$code]);
        $aid2 = (int) $stA2->fetchColumn();
        $pdo->prepare('DELETE FROM app_tabs WHERE app_id=? AND tab_no=?')->execute([$aid2, trim((string) ($d['tab_code'] ?? ''))]);
        json_out(['ok' => true]);
    } else {
        json_out(['ok' => false, 'error' => '未知动作']);
    }
}
} /* /api/apps-manage 路由块结束 */
