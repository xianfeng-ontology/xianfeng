<?php
/**
 * 智味 · Insight —— 智能洞察引擎（P5 深化 · 适配 zhiwei 架构）
 * 来源：参考 plmsys Insight 设计，数据源改为 zhiwei 实体（generic_records）
 * 4 类分析：
 *  1. problem  问题发现（审批卡顿/成本超标/合规风险/任务逾期）
 *  2. trend    趋势分析（配方增长/项目分布）
 *  3. warning  预警推送（留样临期/证书临期/审批超时）
 *  4. rec      方案推荐（替代料/知识关联）
 * 角色：admin 全量 / developer 研发视角 / quality 质量视角 / 其他通用
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/MaterialMatch.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Insight`（平台级治本）。 */
if (class_exists('Insight', false)) { return; }


class Insight
{
    /** 角色中文名 */
    private const ROLE_NAMES = [
        'admin' => '系统管理员', 'developer' => '研发工程师', 'quality' => '质量工程师',
        'purchase' => '采购工程师', 'sales' => '销售专员',
    ];

    /** 主入口：角色驾驶舱完整数据 */
    public static function dashboard(array $user): array
    {
        $role = (string) ($user['role'] ?? 'user');
        $roles = (array) ($user['roles'] ?? [$role]);
        $isAdmin = in_array('admin', $roles, true);
        return [
            'ok' => true,
            'role' => $role,
            'role_name' => self::ROLE_NAMES[$role] ?? '用户',
            'username' => (string) ($user['username'] ?? ''),
            'is_admin' => $isAdmin,
            'kpis' => self::kpis($isAdmin),
            'problems' => self::problems(),
            'warnings' => self::warnings(),
            'trends' => self::trends(),
            'recommendations' => self::recommendations(),
        ];
    }

    /* ============ KPI 指标 ============
     *
     * 🔴 P0-A 跨引擎同型修正（2026-09-12 · 守如铁）
     * ------------------------------------------------------------
     * **病根（衡有据跨引擎核对发现，我独立复跑确认）**：
     *   本文件与 `ceyuan/core/Insight.php` **逐字节相同**（md5 71fcf9caf65c，8921B，141 行），
     *   而它声明的 5 个 entity：`formal_recipe` / `plm_project` / `plm_task` / `app_mat` / `retention_sample`
     *   —— **在本引擎的 `generic_records` 里行数全部 = 0，且真表根本不存在**
     *   （xianfeng 现有实体是 `po_order`/`research_note`/`certificate`/`ac_voucher`…）。
     *
     * ⇒ **后果（我实测）**：`GET /api/insight/dashboard` → `ok:true`，6 个 KPI 全报 **0**，
     *   **且本引擎没有任何闸门**（`TruthGate` 出现次数 = 0）⇒ 这 6 个 0 是**当"可信数字"显示的**。
     *
     * ⇒ **正确处置（与 `recipe_pending` 同一档：口径不适用）**：
     *   这些指标**不是"读到了 0"，是"这个引擎里根本没有这个东西"** ⇒ 判 **`unknown`（⚪ 口径不适用）**，**不得显示 0**。
     *   ⛔ **不照抄 zhiwei 改法**（改成读 `formal_recipe` ⇒ 表不存在 ⇒ 直接报错，更糟）。
     *   ⛔ **不改成本引擎实体**（`po_order`≠"配方"、`research_note`≠"原料" ⇒ 语义不同，属业务裁定）。
     *
     * ⚠️ 判据是**机械的**：entity 在 `generic_records` **零行** 且 同名真表**不存在** ⇒ 语义不成立。
     *   **用"存在性"判，不用"行数是否为 0"判**（0 也可能是诚实的空）。
     */
    private static function kpis(bool $isAdmin): array
    {
        $pdo = Database::pdo();
        $kpis = [];
        $defs = [
            ['formal_recipe',     'recipe_count',     '配方总数',   '🔥', false],
            ['formal_recipe',     'recipe_pending',   '审批中配方', '⏳', true],
            ['plm_project',       'project_count',    '研发项目',   '📁', false],
            ['plm_task',          'task_open',        '进行中任务', '✅', true],
            ['app_mat',           'material_count',   '原料数',     '🌿', false],
            ['retention_sample',  'retention_active', '留样在库',   '🧊', true],
        ];
        foreach ($defs as [$entity, $key, $label, $icon, $needStatus]) {
            // ① 语义存在性：该 entity 在 generic_records 有行 **或** 同名真表存在
            $exists = false;
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM generic_records WHERE entity=?");
                $st->execute([$entity]);
                if ((int) $st->fetchColumn() > 0) { $exists = true; }
                else {
                    $st2 = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table','view') AND name=?");
                    $st2->execute([$entity]);
                    if ((int) $st2->fetchColumn() > 0) { $exists = true; }
                }
            } catch (Throwable $e) { $exists = false; }
            if (!$exists) {
                // ② 语义不成立 ⇒ **不显示数字**
                $kpis[] = ['key' => $key, 'label' => $label, 'icon' => $icon,
                           'value' => null, 'caliber_unknown' => true,
                           'caliber_note' => '本引擎 generic_records 无 entity「' . $entity . '」且无同名真表 ⇒ 该指标在本引擎语义不成立（不是"读到 0"）'];
                continue;
            }
            // ③ 语义成立 ⇒ 正常取数（保持原行为）
            $sql = $needStatus
                ? "SELECT COUNT(*) FROM generic_records WHERE entity=" . $pdo->quote($entity) . " AND json_extract(data_json,'$.status')" . ($key === 'task_open' ? " NOT IN ('done','cancelled')" : "='active'")
                : "SELECT COUNT(*) FROM generic_records WHERE entity=" . $pdo->quote($entity);
            $v = null;
            try { $v = (int) $pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { $v = null; }  // 失败 ⇒ null，**不落 0**
            $kpis[] = ['key' => $key, 'label' => $label, 'value' => $v, 'icon' => $icon];
        }
        // flow_pending：本引擎 flow_instances 存在（7 行）⇒ 语义成立
        try { $kpis[] = ['key' => 'flow_pending', 'label' => '流程待办', 'value' => (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='pending'")->fetchColumn(), 'icon' => '🔄']; } catch (Throwable $e) { $kpis[] = ['key' => 'flow_pending', 'label' => '流程待办', 'value' => null, 'icon' => '🔄']; }
        return $kpis;
    }

    /* ============ 问题发现 ============ */
    private static function problems(): array
    {
        $out = [];
        $pdo = Database::pdo();
        // ① 审批卡顿：pending 超 24h 的流程
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='pending' AND created_at < datetime('now','-24 hours')")->fetchColumn();
            if ((int) $r > 0) { $out[] = ['level' => 'warn', 'title' => '审批卡顿', 'detail' => "{$r} 个流程待办超 24 小时未处理", 'action' => '查看待办中心']; }
        } catch (Throwable $e) {}
        // ② 任务逾期
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='plm_task' AND json_extract(data_json,'$.due_date') != '' AND json_extract(data_json,'$.due_date') < date('now') AND json_extract(data_json,'$.status') NOT IN ('done','cancelled')")->fetchColumn();
            if ((int) $r > 0) { $out[] = ['level' => 'warn', 'title' => '任务逾期', 'detail' => "{$r} 个研发任务已逾期", 'action' => '查看任务管理']; }
        } catch (Throwable $e) {}
        // ③ 配方无审批人（契约 5.2）
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='pending' AND current_step > 1")->fetchColumn();
            $out[] = ['level' => 'info', 'title' => '流程实例', 'detail' => "{$r} 个流程在审批链中段", 'action' => '查看流程监控'];
        } catch (Throwable $e) {}
        return $out;
    }

    /* ============ 预警推送 ============ */
    private static function warnings(): array
    {
        $out = [];
        $pdo = Database::pdo();
        // ① 留样临期（30 天内到期）
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='retention_sample' AND json_extract(data_json,'$.expiry_date') != '' AND json_extract(data_json,'$.expiry_date') <= date('now','+30 days')")->fetchColumn();
            if ((int) $r > 0) { $out[] = ['level' => 'danger', 'title' => '留样临期', 'detail' => "{$r} 个留样 30 天内到期", 'action' => '查看留样管理']; }
        } catch (Throwable $e) {}
        // ② 证书临期
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='certificate' AND json_extract(data_json,'$.expiry_date') != '' AND json_extract(data_json,'$.expiry_date') <= date('now','+30 days')")->fetchColumn();
            if ((int) $r > 0) { $out[] = ['level' => 'danger', 'title' => '证书临期', 'detail' => "{$r} 个证书 30 天内到期", 'action' => '查看证件档案']; }
        } catch (Throwable $e) {}
        // ③ 包材报告到期
        try {
            $r = $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='packaging' AND json_extract(data_json,'$.report_expiry') != '' AND json_extract(data_json,'$.report_expiry') <= date('now','+30 days')")->fetchColumn();
            if ((int) $r > 0) { $out[] = ['level' => 'warn', 'title' => '包材报告到期', 'detail' => "{$r} 个包材检测报告 30 天内到期", 'action' => '查看包材管理']; }
        } catch (Throwable $e) {}
        return $out;
    }

    /* ============ 趋势分析 ============ */
    private static function trends(): array
    {
        $pdo = Database::pdo();
        $out = [];
        // 配方创建趋势（近 7 天按日）
        try {
            $rows = $pdo->query("SELECT date(created_at) d, COUNT(*) c FROM generic_records WHERE entity='formal_recipe' AND created_at >= date('now','-7 days') GROUP BY d ORDER BY d")->fetchAll(PDO::FETCH_ASSOC);
            $out[] = ['key' => 'recipe_trend', 'label' => '配方创建（近7天）', 'data' => array_map(fn($r) => ['date' => $r['d'], 'count' => (int) $r['c']], $rows)];
        } catch (Throwable $e) {}
        // 项目状态分布
        try {
            $rows = $pdo->query("SELECT json_extract(data_json,'$.status') st, COUNT(*) c FROM generic_records WHERE entity='plm_project' GROUP BY st")->fetchAll(PDO::FETCH_ASSOC);
            $out[] = ['key' => 'project_status', 'label' => '项目状态分布', 'data' => array_map(fn($r) => ['status' => $r['st'] ?: '未设置', 'count' => (int) $r['c']], $rows)];
        } catch (Throwable $e) {}
        return $out;
    }

    /* ============ 方案推荐 ============ */
    private static function recommendations(): array
    {
        $out = [];
        // 替代料推荐（白砂糖类原料）
        try {
            $pdo = Database::pdo();
            $st = $pdo->query("SELECT id, json_extract(data_json,'$.name') name FROM generic_records WHERE entity='app_mat' AND json_extract(data_json,'$.category')='甜味剂' ORDER BY id LIMIT 1");
            $base = $st->fetch(PDO::FETCH_ASSOC);
            if ($base) {
                $rec = MaterialMatch::similar((int) $base['id'], 3);
                if ($rec['ok'] && $rec['recommendations']) {
                    $out[] = ['title' => '替代料推荐', 'detail' => "「{$rec['base']}」可考虑替代：", 'items' => array_map(fn($r) => $r['name'] . '（相似度 ' . $r['score'] . '）', $rec['recommendations'])];
                }
            }
        } catch (Throwable $e) {}
        return $out;
    }
}
