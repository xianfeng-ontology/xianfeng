<?php
/**
 * 鲜锋 · ChangePackageService（变更包管道：沙箱-测试-转正，隔离+回滚地基）
 * 流程：dev(开发/生成变更包) → 应用测试沙箱 → 模拟验证 → 转正（先备份生产）→ 回滚（逆SQL/快照）
 * 隔离铁律：沙箱库独立文件，永不碰生产；转正前自动备份；唯一通道=变更包+审批
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ChangePackageService`（平台级治本）。 */
if (class_exists('ChangePackageService', false)) { return; }


class ChangePackageService
{
    /** 引擎生产库路径 */
    public static function prodDb(string $engine): string
    {
        return $engine === 'ceyuan'
            ? 'D:/wnmp/WWW/ceyuan/data/ceyuan.db'
            : 'D:/wnmp/WWW/zhiwei/data/zhiwei.db';
    }

    /** 沙箱库路径（data/sandbox/） */
    public static function sandboxDb(string $engine, string $env): string
    {
        $dir = dirname(__DIR__, 2) . '/data/sandbox';
        @mkdir($dir, 0777, true);
        return $dir . '/' . $engine . '_' . $env . '.db';
    }

    /** 克隆生产 → 沙箱（文件级环境克隆，秒级；开发/测试绝不碰生产） */
    public static function cloneToSandbox(string $engine, string $env = 'test'): array
    {
        $prod = self::prodDb($engine);
        $sand = self::sandboxDb($engine, $env);
        if (!is_file($prod)) {
            return ['ok' => false, 'error' => '生产库不存在：' . $prod];
        }
        if (!@copy($prod, $sand)) {
            return ['ok' => false, 'error' => '克隆失败（sandbox 目录不可写）'];
        }
        // 清理 WAL（避免沙箱读到未检查点数据差异）
        @unlink($sand . '-wal');
        @unlink($sand . '-shm');
        return ['ok' => true, 'sandbox' => $sand, 'env' => $env];
    }

    /** 生成变更包（dev 状态） */
    public static function create(string $name, string $desc, string $engine, string $forward, string $rollback = ''): array
    {
        if (trim($name) === '' || trim($forward) === '') {
            return ['ok' => false, 'error' => '名称和前向 SQL 必填'];
        }
        // 变更包必须可回滚（地基纪律）：forward 必须配 rollback
        if (trim($rollback) === '') {
            return ['ok' => false, 'error' => '变更包必须携带回滚 SQL（可回滚是底线）'];
        }
        $st = Database::pdo()->prepare('INSERT INTO change_packages (name, description, target_engine, sql_forward, sql_rollback, status, created_by) VALUES (?,?,?,?,?,?,?)');
        $st->execute([trim($name), trim($desc), $engine === 'ceyuan' ? 'ceyuan' : 'zhiwei', $forward, $rollback, 'dev', currentUser()['username'] ?? 'system']);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** 应用到测试沙箱（tested 前奏：在沙箱库执行 forward，验证隔离环境可用） */
    public static function applyToTest(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg) {
            return ['ok' => false, 'error' => '变更包不存在'];
        }
        if ($pkg['status'] !== 'dev' && $pkg['status'] !== 'tested') {
            return ['ok' => false, 'error' => '状态「' . $pkg['status'] . '」不可应用到测试沙箱'];
        }
        // 确保测试沙箱 = 生产克隆（每次从最新生产克隆，测试环境永远对表生产）
        self::cloneToSandbox($pkg['target_engine'], 'test');
        $sand = self::sandboxDb($pkg['target_engine'], 'test');
        try {
            self::execSqlFile($sand, $pkg['sql_forward']);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '测试沙箱应用失败：' . $e->getMessage()];
        }
        self::setStatus($id, 'tested');
        return ['ok' => true, 'sandbox' => $sand, 'message' => '已应用到测试沙箱（生产克隆），SQL 执行成功'];
    }

    /** 模拟验证（tested → verified：人工确认测试结果） */
    public static function verify(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'tested') {
            return ['ok' => false, 'error' => '需先通过测试沙箱验证'];
        }
        self::setStatus($id, 'verified');
        return ['ok' => true, 'message' => '模拟验证通过，可转正'];
    }

    /** 转正（verified → promoted：先备份生产，再应用 forward 到生产库） */
    public static function promote(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'verified') {
            return ['ok' => false, 'error' => '需先完成模拟验证（状态 verified）才能转正'];
        }
        $prod = self::prodDb($pkg['target_engine']);
        if (!is_file($prod)) {
            return ['ok' => false, 'error' => '生产库不存在'];
        }
        // 1) 备份生产（快照：转正前必须）
        $backupDir = dirname(__DIR__, 2) . '/data/backups';
        @mkdir($backupDir, 0777, true);
        $backup = $backupDir . '/' . $pkg['target_engine'] . '_' . date('Ymd_His') . '_pkg' . $id . '.db';
        if (!@copy($prod, $backup)) {
            return ['ok' => false, 'error' => '生产备份失败（转正已中止，未动生产）'];
        }
        // 2) 应用 forward 到生产
        try {
            self::execSqlFile($prod, $pkg['sql_forward']);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '生产应用失败（已备份，可回滚）：' . $e->getMessage(), 'backup' => $backup];
        }
        // 3) 记录
        $st = Database::pdo()->prepare("UPDATE change_packages SET status = 'promoted', backup_file = ?, promoted_by = ?, promoted_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([$backup, currentUser()['username'] ?? 'system', $id]);
        return ['ok' => true, 'message' => '转正成功（生产已应用 + 快照已存）', 'backup' => $backup];
    }

    /** 回滚（promoted → rolled_back：应用逆 SQL；或从快照恢复） */
    public static function rollback(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'promoted') {
            return ['ok' => false, 'error' => '仅已转正的变更包可回滚'];
        }
        $prod = self::prodDb($pkg['target_engine']);
        try {
            if (trim((string) $pkg['sql_rollback']) !== '') {
                self::execSqlFile($prod, $pkg['sql_rollback']);
                $way = '逆SQL';
            } else {
                return ['ok' => false, 'error' => '变更包无回滚 SQL'];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '回滚失败：' . $e->getMessage()];
        }
        $st = Database::pdo()->prepare("UPDATE change_packages SET status = 'rolled_back', rolled_back_by = ?, rolled_back_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([currentUser()['username'] ?? 'system', $id]);
        return ['ok' => true, 'message' => '已回滚（' . $way . '）', 'backup' => $pkg['backup_file']];
    }

    /** 从快照恢复生产（终极回滚：备份文件覆盖生产） */
    public static function restoreFromBackup(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['backup_file'] === '' || !is_file($pkg['backup_file'])) {
            return ['ok' => false, 'error' => '快照不存在'];
        }
        $prod = self::prodDb($pkg['target_engine']);
        if (!@copy($pkg['backup_file'], $prod)) {
            return ['ok' => false, 'error' => '快照恢复失败'];
        }
        self::setStatus($id, 'rolled_back');
        return ['ok' => true, 'message' => '已从快照恢复生产库'];
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM change_packages WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function list(): array
    {
        return Database::pdo()->query('SELECT id, name, target_engine, status, backup_file, created_by, promoted_by, promoted_at, created_at FROM change_packages ORDER BY id DESC LIMIT 30')->fetchAll();
    }

    private static function setStatus(int $id, string $status): void
    {
        Database::pdo()->prepare('UPDATE change_packages SET status = ? WHERE id = ?')->execute([$status, $id]);
    }

    /** 在指定 sqlite 库执行 SQL（多语句分割，事务包裹） */
    private static function execSqlFile(string $dbFile, string $sql): void
    {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->beginTransaction();
        try {
            foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))) as $stmt) {
                if ($stmt !== '') {
                    $pdo->exec($stmt);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
