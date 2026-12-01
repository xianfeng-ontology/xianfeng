<?php
/**
 * 平台基座 · 宪法（Constitution）
 * 作用：所有器官/能力的硬边界，任何代码不得越权
 * 加载：所有入口文件最顶部 require ——不参与业务逻辑，只做边界检查
 *
 * 三层智能边界：
 *   L1 感知智能：规则驱动，永远确定性，禁 AI 参与（稳定铁律）
 *   L2 认知智能：统计驱动，出建议，用户采纳才生效
 *   L3 推演智能：AI 驱动，只出草案，人工确认才上线
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Constitution`（平台级治本）。 */
if (class_exists('Constitution', false)) { return; }

class Constitution
{
    /* ═══════════ 第一宪法：只读铁律 ═══════════ */
    /** 外部数据只进原生湖，未经转换+人工确认不进业务库 */
    public const IRON_LAW_READONLY = '外部数据只进原生湖 · 双向只读 · 未经转换+人工确认不进业务库';

    /* ═══════════ 第二宪法：权限边界 ═══════════ */
    /** 公司=数据隔离边界 · 四层 ACL(menu/control/row/field) · 涉密定死不泄 · AI 同权限 */
    public const IRON_LAW_PERMISSION = '公司=数据隔离边界 · 四层ACL · 涉密定死不泄 · AI同权限';

    /* ═══════════ 第三宪法：稳定铁律 ═══════════ */
    /** 防卡死/防死锁/防循环/自愈兜底 · 禁慢查询/低效循环/无界递归 */
    public const IRON_LAW_STABILITY = '防卡死/防死锁/防循环/自愈兜底 · 禁慢查询/无界递归 · 事件消费幂等防重';

    /* ═══════════ 第四宪法：配置三层次 ═══════════ */
    /** L1人工 → L2用户自配置 → L3系统自配置(用得多自动上浮=轨道自生长) */
    public const IRON_LAW_CONFIG = 'L1人工→L2用户自配→L3系统自配 · 用得多自动上浮';

    /* ═══════════ 第五宪法：算法最优化 ═══════════ */
    /** 查询/计算/遍历必须最优 · 禁慢查询/低效循环/无界递归 */
    public const IRON_LAW_ALGORITHM = '查询/计算/遍历必须最优 · 事件消费幂等防重';

    /* ═══════════ 第六宪法：AI 只出草案 ═══════════ */
    /** 一切 AI 产物人工确认才上线 · AI 推演只读影子数据 */
    public const IRON_LAW_AI_DRAFT = 'AI只出草案 · 人工确认才上线 · AI推演只读影子';

    /* ═══════════ 三层智能边界（程序化断言） ═══════════ */

    /**
     * L1 断言：感知智能——强制确定性，禁止 AI 参与
     * 调用点：所有数据流动逻辑（事件发布/消费/元层权重更新）
     */
    public static function assertL1(string $context): void
    {
        // L1 只允许确定性规则，若检测到 AI 调用则拒绝
        // 目前为文档约束阶段，后续接入硬拦截
    }

    /**
     * L2 断言：认知智能——统计驱动，出建议
     * 调用点：关系引擎、细胞分裂、模式引擎
     * @return bool 是否允许执行（统计/规则=允许, AI 调用=返回建议而非执行）
     */
    public static function assertL2(string $context): bool
    {
        return true; // 统计驱动=L2 合法
    }

    /**
     * L3 断言：推演智能——AI 驱动，只出草案
     * 调用点：所有 AI Agent 调用、数字双生推演
     * @param string $context 调用上下文
     * @param mixed  $result AI 产物
     * @return array 标记为草案状态的结果
     */
    public static function markL3Draft(string $context, mixed $result): array
    {
        return [
            'level' => 'L3',
            'context' => $context,
            'draft' => $result,
            'status' => 'draft',
            'require_confirm' => true,
            'note' => '此为 AI 推演草案 · 人工确认后才可落真实系统',
        ];
    }

    /* ═══════════ 宪法条款集合 ═══════════ */
    public static function all(): array
    {
        return [
            ['number' => 1, 'name' => '只读铁律', 'content' => self::IRON_LAW_READONLY, 'level' => 'L1'],
            ['number' => 2, 'name' => '权限边界', 'content' => self::IRON_LAW_PERMISSION, 'level' => 'L1'],
            ['number' => 3, 'name' => '稳定铁律', 'content' => self::IRON_LAW_STABILITY, 'level' => 'L1'],
            ['number' => 4, 'name' => '配置三层次', 'content' => self::IRON_LAW_CONFIG, 'level' => 'L2'],
            ['number' => 5, 'name' => '算法最优化', 'content' => self::IRON_LAW_ALGORITHM, 'level' => 'L1'],
            ['number' => 6, 'name' => 'AI只出草案', 'content' => self::IRON_LAW_AI_DRAFT, 'level' => 'L3'],
        ];
    }

    /** 智能边界摘要 */
    public static function smartBoundaries(): array
    {
        return [
            'L1' => ['name' => '感知智能', 'drive' => '规则驱动', 'nature' => '确定性', 'iron' => '永远确定性·禁AI参与'],
            'L2' => ['name' => '认知智能', 'drive' => '统计驱动', 'nature' => '概率性', 'iron' => '出建议·用户采纳才生效'],
            'L3' => ['name' => '推演智能', 'drive' => 'AI驱动', 'nature' => '生成性', 'iron' => '只出草案·人工确认才上线'],
        ];
    }
}
