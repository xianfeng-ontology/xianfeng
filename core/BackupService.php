<?php
/**
 * 智味/鲜锋 · BackupService —— 数据库备份与恢复服务（2026-08-20 落地）
 * 参考 plmsys Backup.php 设计，修复其 sqlite_sequence 缺陷，用 VACUUM INTO 原生备份
 *
 * 能力：
 *  - create()   立即备份（VACUUM INTO 原子备份，自动 checkpoint + 解决 sqlite_sequence）
 *  - list()     备份列表（文件名/时间/大小/类型）
 *  - restore()  恢复（恢复前自动快照 + integrity_check 校验 + schema 版本检查）
 *  - delete()   删除备份
 *  - cleanup()  双策略清理（保留天数 + 最大份数）
 *  - config()   定时备份配置（sys_config）
 * 铁律：备份优先（恢复前自动快照）；只读安全；审计留痕（sys_logs/operation_log）
 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class BackupService`（平台级治本）。 */
if (class_exists('BackupService', false)) { return; }


class BackupService
{
    /** 备份目录（相对 data/） */
    public static function dir(): string
    {
        $d = __DIR__ . '/../data/backups';
        if (!is_dir($d)) { @mkdir($d, 0755, true); }
        return $d;
    }

    /** 数据库路径（动态探测引擎库：zhiwei/xianfeng/ceyuan 兼容） */
    public static function dbPath(): string
    {
        $dataDir = __DIR__ . '/../data';
        foreach (['zhiwei.db', 'xianfeng.db', 'ceyuan.db'] as $f) {
            if (is_file($dataDir . '/' . $f)) { return $dataDir . '/' . $f; }
        }
        return $dataDir . '/zhiwei.db';
    }

    /** 备份文件名前缀（对齐平台：{engine}_backup_时间戳.db） */
    private static function prefix(): string
    {
        $db = basename(self::dbPath());   // zhiwei.db / xianfeng.db / ceyuan.db
        return str_replace('.db', '_backup_', $db);
    }

    /**
     * 立即备份（VACUUM INTO 原子备份）
     * @return array {ok, file?, size?, error?}
     */
    public static function create(): array
    {
        $db = self::dbPath();
        if (!is_file($db)) { return ['ok' => false, 'error' => '数据库不存在']; }
        $file = rtrim(self::dir(), '/') . DIRECTORY_SEPARATOR
              . self::prefix() . date('Ymd_His') . '.db';
        try {
            // VACUUM INTO：SQLite 原生原子备份（自动 checkpoint WAL、保留序列、无逐表问题）
            $pdo = new PDO('sqlite:' . $db);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec("VACUUM INTO " . $pdo->quote($file));
            $pdo = null;
        } catch (Throwable $e) {
            // 回退：文件级 copy（VACUUM 不支持/权限问题）
            if (!@copy($db, $file)) {
                return ['ok' => false, 'error' => '备份失败：' . $e->getMessage()];
            }
        }
        if (!is_file($file)) { return ['ok' => false, 'error' => '备份文件未生成']; }
        $size = filesize($file);
        self::audit('backup_create', '创建备份：' . basename($file) . '（' . self::formatSize($size) . '）');
        self::cleanup();
        return ['ok' => true, 'file' => basename($file), 'size' => $size, 'size_txt' => self::formatSize($size)];
    }

    /** 备份列表（最新在前） */
    public static function list(): array
    {
        $dir = self::dir();
        $files = glob(rtrim($dir, '/') . DIRECTORY_SEPARATOR . self::prefix() . '*.db') ?: [];
        rsort($files);
        $out = [];
        foreach ($files as $f) {
            $out[] = [
                'filename' => basename($f),
                'filepath' => $f,
                'size' => filesize($f),
                'size_txt' => self::formatSize(filesize($f)),
                'mtime' => date('Y-m-d H:i:s', filemtime($f)),
            ];
        }
        return $out;
    }

    /**
     * 恢复备份（先快照 + 校验）
     * @return array {ok, error?}
     */
    public static function restore(string $filename): array
    {
        $file = rtrim(self::dir(), '/') . DIRECTORY_SEPARATOR . basename($filename);
        if (!is_file($file)) { return ['ok' => false, 'error' => '备份文件不存在']; }

        // ① 校验备份文件合法性（PRAGMA integrity_check）
        try {
            $pdo = new PDO('sqlite:' . $file);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $r = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            if ($r !== 'ok') { return ['ok' => false, 'error' => '备份文件完整性校验失败：' . $r]; }
            // ② schema 版本检查（防新旧引擎恢复错乱）
            try {
                $ver = $pdo->query('SELECT COALESCE(MAX(version),0) FROM schema_version')->fetchColumn();
                $cur = Database::pdo()->query('SELECT COALESCE(MAX(version),0) FROM schema_version')->fetchColumn();
                if ((int) $ver > (int) $cur) {
                    return ['ok' => false, 'error' => "备份 schema 版本（v{$ver}）高于当前（v{$cur}），请先升级系统再恢复"];
                }
            } catch (Throwable $e) { /* 备份无 schema_version 表则跳过版本检查 */ }
            $pdo = null;
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '备份文件无法打开：' . $e->getMessage()];
        }

        $db = self::dbPath();
        // ③ 恢复前快照（备份优先铁律：恢复可回滚）
        $snap = rtrim(self::dir(), '/') . DIRECTORY_SEPARATOR
              . 'pre_restore_' . date('Ymd_His') . '.db';
        @copy($db, $snap);
        // ④ 覆盖恢复（先重置静态连接，再 copy）
        try {
            // 重置 Database 静态 PDO（否则旧连接指向已覆盖的文件句柄）
            $ref = new ReflectionClass('Database');
            $prop = $ref->getProperty('pdo');
            $prop->setValue(null, null);
            $ref2 = new ReflectionClass('Database');
            $prop2 = $ref2->getProperty('migrated');
            $prop2->setValue(null, false);
        } catch (Throwable $e) { /* 反射失败则忽略（下次 pdo() 重新初始化） */ }
        if (!@copy($file, $db)) {
            return ['ok' => false, 'error' => '恢复失败（文件覆盖失败）'];
        }
        self::audit('backup_restore', '从备份恢复：' . basename($file) . '（恢复前快照：' . basename($snap) . '）');
        return ['ok' => true, 'snapshot' => basename($snap)];
    }

    /** 删除备份 */
    public static function delete(string $filename): array
    {
        $file = rtrim(self::dir(), '/') . DIRECTORY_SEPARATOR . basename($filename);
        if (!is_file($file)) { return ['ok' => false, 'error' => '备份文件不存在']; }
        if (!@unlink($file)) { return ['ok' => false, 'error' => '删除失败']; }
        self::audit('backup_delete', '删除备份：' . basename($file));
        return ['ok' => true];
    }

    /** 双策略清理（保留天数 + 最大份数） */
    public static function cleanup(int $retentionDays = 30, int $maxCount = 50): int
    {
        $retentionDays = max(1, $retentionDays);
        $maxCount = max(1, $maxCount);
        $backups = self::list();
        $deleted = 0;
        $cutoff = time() - $retentionDays * 86400;
        foreach ($backups as $i => $b) {
            $shouldDelete = (filemtime($b['filepath']) < $cutoff) || ($i >= $maxCount);
            if ($shouldDelete && @unlink($b['filepath'])) { $deleted++; }
        }
        if ($deleted > 0) { self::audit('backup_cleanup', "清理过期备份 {$deleted} 份"); }
        return $deleted;
    }

    /** 定时配置（sys_config） */
    public static function saveConfig(array $cfg): array
    {
        $pdo = Database::pdo();
        $keys = ['backup_enabled' => '0', 'backup_interval_hours' => '6', 'backup_retention_days' => '30', 'backup_max_count' => '50'];
        foreach ($keys as $k => $dft) {
            $v = isset($cfg[$k]) ? (string) $cfg[$k] : $dft;
            if ($k === 'backup_enabled') { $v = isset($cfg['backup_enabled']) && $cfg['backup_enabled'] ? '1' : '0'; }
            $st = $pdo->prepare('SELECT COUNT(*) FROM sys_config WHERE config_key=?');
            $st->execute([$k]);
            if ($st->fetchColumn()) {
                $pdo->prepare('UPDATE sys_config SET config_value=?, updated_at=datetime("now") WHERE config_key=?')->execute([$v, $k]);
            } else {
                $pdo->prepare("INSERT INTO sys_config (config_key, config_value, config_type, label, category, sort, updated_at, updated_by) VALUES (?,?,?,?,?,?,datetime('now'),'system')")
                    ->execute([$k, $v, 'string', '备份配置', 'backup', 0]);
            }
        }
        self::audit('backup_config', '保存备份配置');
        return ['ok' => true];
    }

    /** 读配置 */
    public static function config(): array
    {
        $pdo = Database::pdo();
        $get = fn(string $k, string $dft) => (string) (($pdo->query("SELECT config_value FROM sys_config WHERE config_key='" . $k . "'")->fetchColumn() ?: $dft));
        return [
            'backup_enabled' => $get('backup_enabled', '0') === '1',
            'backup_interval_hours' => (int) $get('backup_interval_hours', '6'),
            'backup_retention_days' => (int) $get('backup_retention_days', '30'),
            'backup_max_count' => (int) $get('backup_max_count', '50'),
            'backup_dir' => self::dir(),
            'db_size' => self::formatSize(filesize(self::dbPath())),
            'db_size_bytes' => filesize(self::dbPath()),
        ];
    }

    /** 审计留痕（sys_logs） */
    private static function audit(string $action, string $detail): void
    {
        try {
            $pdo = Database::pdo();
            $user = '';
            if (session_status() === PHP_SESSION_ACTIVE) { $user = (string) ($_SESSION['portal_user']['username'] ?? ''); }
            $pdo->prepare("INSERT INTO sys_logs (user_name, action, module, detail, ip, created_at) VALUES (?,?,?,?,?,datetime('now','localtime'))")
                ->execute([$user, $action, 'backup', $detail, (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
        } catch (Throwable $e) { /* 审计失败不阻断 */ }
    }

    /** 格式化大小 */
    public static function formatSize(int $bytes): string
    {
        if ($bytes < 1024) { return $bytes . ' B'; }
        if ($bytes < 1048576) { return round($bytes / 1024, 1) . ' KB'; }
        return round($bytes / 1048576, 2) . ' MB';
    }
}
