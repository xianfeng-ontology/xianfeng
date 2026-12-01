<?php
/* ---------------- 💾 数据备份 API（BackupService · 仅管理员） ---------------- */
require_once __DIR__ . '/../core/BackupService.php';

/* 备份列表（只读） */
if ($path === '/api/backup/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $cfg = BackupService::config();
    json_out(['ok' => true, 'backups' => BackupService::list(), 'config' => $cfg]);
}

/* 立即备份 */
if ($path === '/api/backup/create' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    json_out(BackupService::create());
}

/* 恢复备份（先快照 + 校验） */
if ($path === '/api/backup/restore' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $filename = trim((string) ($d['filename'] ?? ''));
    if ($filename === '') { json_out(['ok' => false, 'error' => '备份文件名必填']); }
    json_out(BackupService::restore($filename));
}

/* 删除备份 */
if ($path === '/api/backup/delete' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $filename = trim((string) ($d['filename'] ?? ''));
    if ($filename === '') { json_out(['ok' => false, 'error' => '备份文件名必填']); }
    json_out(BackupService::delete($filename));
}

/* 保存定时备份配置 */
if ($path === '/api/backup/config' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(BackupService::saveConfig($d));
}

/* 清理备份（手动触发） */
if ($path === '/api/backup/cleanup' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $cfg = BackupService::config();
    $n = BackupService::cleanup($cfg['backup_retention_days'], $cfg['backup_max_count']);
    json_out(['ok' => true, 'cleaned' => $n]);
}
