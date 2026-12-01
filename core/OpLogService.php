<?php
/**
 * 策元 · OpLogService —— 操作日志统一服务（2026-08-20 老路要求 + 小八审核落地）
 * 三种日志：
 *  1. 业务单据增删改查 → operation_log（敏感实体强制记录）
 *  2. 异常操作 → event_log（critical 级别触发）
 *  3. 用户习惯 → query_log（观察性，已有）
 *
 * 敏感分级（小八建议）：
 *  - sensitive（强制审计）：证照/成本核算/配方/原料（任何 CRUD 不可跳过）
 *  - critical（触发告警）：批量删除/导出/权限变更 → 写 event_log
 *  - normal（可选记录）：普通数据，可开关
 *
 * 幂等：operation_id（UUID）去重；失败不影响业务（try/catch 吞错）
 * 保留策略：retention_days 字段 + cleanup() 定期清理（小八建议，老路拍板）
 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class OpLogService`（平台级治本）。 */
if (class_exists('OpLogService', false)) { return; }


class OpLogService
{
    /** 敏感实体清单（sensitive = 强制记录；critical = 触发告警） */
    private const SENSITIVE_ENTITIES = [
        // 研发敏感：配方/原料/成本
        'formal_recipe' => 'sensitive', 'recipe_bom' => 'sensitive', 'raw_master' => 'sensitive',
        'app_mat' => 'sensitive', 'raw_material' => 'sensitive',
        // 经营敏感：订单/销售/采购/成本/证照
        'sales_order' => 'sensitive', 'po_order' => 'sensitive', 'sales_invoice' => 'sensitive',
        'certificate' => 'sensitive', 'cost_ledger' => 'sensitive',
        // 生产敏感
        'prod_order' => 'sensitive', 'prod_master' => 'sensitive', 'planned_order' => 'sensitive',
        // 权限/组织（critical：触发告警）
        'portal_users' => 'critical', 'orgs' => 'critical', 'org_roles' => 'critical', 'user_orgs' => 'critical',
    ];

    /** 建表（幂等） */
    public static function ensureTable(): void
    {
        $pdo = Database::pdo();
        // 敏感分级列（已有表则补）
        try {
            $cols = $pdo->query("PRAGMA table_info(operation_log)")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('sensitivity', $cols, true)) {
                $pdo->exec("ALTER TABLE operation_log ADD COLUMN sensitivity VARCHAR(10) DEFAULT 'normal'");
            }
            if (!in_array('operation_id', $cols, true)) {
                $pdo->exec("ALTER TABLE operation_log ADD COLUMN operation_id VARCHAR(40) DEFAULT ''");
            }
            if (!in_array('old_value', $cols, true)) {
                $pdo->exec("ALTER TABLE operation_log ADD COLUMN old_value TEXT DEFAULT ''");
            }
            if (!in_array('new_value', $cols, true)) {
                $pdo->exec("ALTER TABLE operation_log ADD COLUMN new_value TEXT DEFAULT ''");
            }
            if (!in_array('retention_days', $cols, true)) {
                $pdo->exec("ALTER TABLE operation_log ADD COLUMN retention_days INTEGER DEFAULT 365");
            }
        } catch (Throwable $e) { /* 已存在则跳过 */ }
    }

    /** 实体敏感级别 */
    public static function sensitivityOf(string $entity): string
    {
        return self::SENSITIVE_ENTITIES[$entity] ?? 'normal';
    }

    /**
     * 记录操作（核心入口）
     * @param string $action  create/update/delete/view/export/approve/reject
     * @param string $entity  实体（form code / entity 名）
     * @param int    $entityId 记录 ID
     * @param string $detail  详情（可含摘要）
     * @param array  $extra   [old_value, new_value, module, domain, force]
     */
    public static function log(string $action, string $entity, int $entityId = 0, string $detail = '', array $extra = []): void
    {
        try {
            self::ensureTable();
            $pdo = Database::pdo();
            $user = '';
            if (session_status() === PHP_SESSION_ACTIVE) { $user = (string) ($_SESSION['portal_user']['username'] ?? ''); }
            $sensitivity = self::sensitivityOf($entity);
            // 幂等：同一 operation_id 不重复写
            $opId = (string) ($extra['operation_id'] ?? '');
            if ($opId !== '') {
                $st = $pdo->prepare("SELECT COUNT(*) FROM operation_log WHERE operation_id=?");
                $st->execute([$opId]);
                if ((int) $st->fetchColumn() > 0) { return; }
            }
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("INSERT INTO operation_log (user_name, action, module, entity, entity_id, detail, ip, app_code, domain, sensitivity, operation_id, old_value, new_value, retention_days, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([
                    $user, $action, (string) ($extra['module'] ?? ''), $entity, $entityId,
                    mb_substr($detail, 0, 500), (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                    (string) ($extra['app_code'] ?? ''), (string) ($extra['domain'] ?? ''),
                    $sensitivity, $opId,
                    (string) ($extra['old_value'] ?? ''), (string) ($extra['new_value'] ?? ''),
                    (int) ($extra['retention_days'] ?? ($sensitivity === 'critical' ? 3650 : 365)),
                    $now,
                ]);
            // critical：写 event_log 触发告警（小八建议）
            if ($sensitivity === 'critical') {
                try {
                    $pdo->prepare("INSERT INTO event_log (event_type, entity, entity_id, origin, intent, payload, status, created_at) VALUES ('security.critical_op',?,?,?,?,?, 'pub', ?)")
                        ->execute([$entity, $entityId, $user, 'security', json_encode(['action' => $action, 'detail' => mb_substr($detail, 0, 200)], JSON_UNESCAPED_UNICODE), $now]);
                } catch (Throwable $e) { /* 告警失败不阻断 */ }
            }
        } catch (Throwable $e) { /* 日志失败不影响业务（铁律：日志不能阻断业务） */ }
    }

    /* ═══════════════ admin 特权放行留痕【单一出口】（P1 · 平台底座能力 B.10.8 · 与策元母本逐字同源）═══════════════
       由来：②环 M2-b / ③环口径 —— admin 走最宽松路径时【必须可追溯】，不得是隐形旁路。
       口径：① action 恒为 admin_override ② 【每请求 每区域 去重】防日志刷屏 ③ 失败不阻断。
       ⚠️ 收敛项：母本该 helper 的 log() 上下文 module=admin、app_code 为空；本引擎同源未改。 */
    private static $adminOverrideSeen = [];
    public static function adminOverride(string $area, string $detail = '', array $extra = []): void
    {
        try {
            $key = $area . '|' . (int) ($extra['entity_id'] ?? 0);
            if (isset(self::$adminOverrideSeen[$key])) { return; }
            self::$adminOverrideSeen[$key] = 1;
            self::log('admin_override', (string) ($extra['entity'] ?? 'admin_gate'), (int) ($extra['entity_id'] ?? 0),
                'admin 特权放行 @' . $area . ($detail !== '' ? '：' . $detail : ''),
                ['module' => (string) ($extra['module'] ?? 'admin'), 'app_code' => (string) ($extra['app_code'] ?? '')]);
        } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
    }

    /** 清理过期日志（保留策略） */
    /** 清理过期日志（保留策略）
     *  🔒 2026-09-22 掘其用接线（老路令）：原 `$defaultDays = 365` 硬编码且**三引擎零调用方**
     *     ⇒ 配置中心 `log_retention_days`（值 90）改了不生效、日志永不清理。
     *     现改为：**优先读 sys_config.log_retention_days**，读不到才用默认值。
     *     ⚠️ 保留底线不变：`sensitivity='critical'`（权限/组织类）**永不按此清理**。 */
    public static function cleanup(int $defaultDays = 365): int
    {
        try {
            $pdo = Database::pdo();
            $days = self::retentionDays($defaultDays);
            if ($days <= 0) { return 0; }            /* 0/负 = 不清理（显式关闭） */
            // 按 retention_days 清理；critical 保留 10 年（不随本配置变动）
            $st = $pdo->prepare("DELETE FROM operation_log WHERE created_at < datetime('now', ?) AND sensitivity != 'critical'");
            $st->execute(['-' . $days . ' days']);
            return $st->rowCount();
        } catch (Throwable $e) { return 0; }
    }

    /** 读保留天数：sys_config.log_retention_days → 回退 $default */
    private static function retentionDays(int $default): int
    {
        try {
            require_once __DIR__ . '/Config.php';
            if (!class_exists('Config')) { return $default; }
            $v = Config::get('log_retention_days', $default);
            $n = (int) $v;
            if ($n === 0) { return 0; }
            return $n > 0 ? $n : $default;
        } catch (Throwable $e) {
            return $default;
        }
    }

    /**
     * 低频自动清理（老路 2026-09-22 拍：挂在"登录成功"时概率触发，不引入 cron）
     * 概率默认 1/50（`sys_config.log_cleanup_rate` 可调，0=关闭）
     */
    public static function maybeCleanup(): int
    {
        try {
            $rate = 50;
            try {
                require_once __DIR__ . '/Config.php';
                $v = (int) (Config::get('log_cleanup_rate', 50) ?? 50);
                if ($v >= 0) { $rate = $v; }
            } catch (Throwable $e) { }
            if ($rate <= 0) { return 0; }
            if ($rate > 1 && random_int(1, $rate) !== 1) { return 0; }
            return self::cleanup();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** 最近敏感操作（日志中心用） */
    public static function recentSensitive(int $limit = 20): array
    {
        try {
            $st = Database::pdo()->prepare("SELECT * FROM operation_log WHERE sensitivity IN ('sensitive','critical') ORDER BY id DESC LIMIT ?");
            $st->execute([$limit]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
    }
}
