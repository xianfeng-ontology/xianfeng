<?php
/**
 * 数据备份定时脚本（Windows 计划任务调用）
 * 用法：D:\wnmp\PHP\php.exe D:\wnmp\WWW\zhiwei\shell\backup_cron.php
 * 按 sys_config 的 backup_enabled/interval 自动判断是否执行
 */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
chdir(dirname(__DIR__));
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/BackupService.php';

echo '[' . date('Y-m-d H:i:s') . '] backup cron start\n';
try {
    $cfg = BackupService::config();
    if (!$cfg['backup_enabled']) {
        echo '[skip] 定时备份未启用（backup_enabled=0）\n';
        exit(0);
    }
    $dir = BackupService::dir();
    // 检查距上次备份时间（按间隔）
    $backups = BackupService::list();
    $intervalSec = max(3600, $cfg['backup_interval_hours'] * 3600);
    if ($backups) {
        $lastMtime = filemtime($backups[0]['filepath']);
        if (time() - $lastMtime < $intervalSec) {
            echo '[skip] 距上次备份不足间隔（' . $cfg['backup_interval_hours'] . 'h）\n';
            exit(0);
        }
    }
    $r = BackupService::create();
    if ($r['ok']) {
        echo '[ok] 备份成功：' . $r['file'] . '（' . $r['size_txt'] . '）\n';
    } else {
        echo '[err] 备份失败：' . ($r['error'] ?? '未知') . '\n';
        exit(1);
    }
    // 自动清理（保留天数 + 份数）
    $n = BackupService::cleanup($cfg['backup_retention_days'], $cfg['backup_max_count']);
    if ($n > 0) { echo '[cleanup] 清理 ' . $n . ' 份\n'; }
    exit(0);
} catch (Throwable $e) {
    echo '[err] ' . $e->getMessage() . '\n';
    exit(1);
}
