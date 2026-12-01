<?php
/**
 * 认知核 · 关系引擎 + 演化引擎（RelationEngine）
 * 关系引擎：从 query_log/event_log 挖掘实体关联 → 自动建议关联
 * 演化引擎：能力指纹分析 → 细胞分裂建议（轨道自生长）
 * 数字双生：影子沙盒视图（只读虚拟环境，AI 推演在此进行）
 * 铁律：L1 永远确定性（统计规则，禁 AI）、L3 永远草案（AI 建议，人工确认）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class RelationEngine`（平台级治本）。 */
if (class_exists('RelationEngine', false)) { return; }

class RelationEngine
{
    private static ?PDO $pdo = null;

    private static function pdo(): PDO { return self::$pdo ?? Database::pdo(); }

    /** 查询日志：记录每次实体查询 */
    public static function logQuery(string $user, string $action, string $entity, array $filters = [], int $rows = 0, int $ms = 0, string $appCode = '', string $tabCode = '', string $domain = ''): void
    {
        self::pdo()->prepare('INSERT INTO query_log (user_name,action,entity,filter_json,result_row,elapsed_ms,app_code,tab_code,domain) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$user, $action, $entity, json_encode($filters, JSON_UNESCAPED_UNICODE), $rows, $ms, $appCode, $tabCode, $domain]);
    }

    /**
     * 关系发现：找出与目标实体最常关联的其他实体
     * 算法：同一用户在相近时间窗口（5min）内查询的不同实体 → 关联强度 +1
     */
    public static function findRelations(string $entity, int $windowMin = 5, int $limit = 10): array
    {
        $pdo = self::pdo();
        $relations = [];
        // 同用户时间窗口内的相邻查询 → 实体关联
        $st = $pdo->prepare(
            "SELECT q2.entity, COUNT(*) cnt FROM query_log q1
             JOIN query_log q2 ON q1.user_name=q2.user_name AND q2.entity!=q1.entity
               AND ABS(julianday(q1.created_at)-julianday(q2.created_at))*1440 <= ?
             WHERE q1.entity=? AND q2.entity!=''
             GROUP BY q2.entity ORDER BY cnt DESC LIMIT ?"
        );
        $st->execute([$windowMin, $entity, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $relations[] = ['entity' => $r['entity'], 'strength' => (int) $r['cnt'], 'window_min' => $windowMin];
        }
        // 补充 meta_entity 中同 domain 的实体
        $st = $pdo->prepare("SELECT domain FROM meta_entity WHERE code=?");
        $st->execute([$entity]);
        $domain = $st->fetchColumn();
        if ($domain) {
            $st = $pdo->prepare("SELECT code, use_count FROM meta_entity WHERE domain=? AND code!=? ORDER BY use_count DESC LIMIT ?");
            $st->execute([$domain, $entity, 5]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $relations[] = ['entity' => $r['code'], 'strength' => (int) ($r['use_count'] ?? 0), 'source' => 'domain', 'domain' => $domain];
            }
        }
        return array_slice($relations, 0, $limit);
    }

    /**
     * 细胞分裂：分析高频能力组合 → 建议新 APP/页签/字段
     * L2 认知智能（统计驱动 → 出建议，人工确认）
     */
    public static function suggestCells(): array
    {
        $pdo = self::pdo();
        $suggestions = [];

        // 1) 实体已被多个能力引用但无独立 APP → 建议建 APP
        $st = $pdo->query(
            "SELECT m.entity_code e, m.domain, COUNT(*) cnt, SUM(m.use_count) ucnt FROM meta_capability m
             WHERE m.entity_code!='' AND NOT EXISTS(SELECT 1 FROM app_defs a WHERE a.entity=m.entity_code AND a.enabled=1)
             GROUP BY m.entity_code, m.domain HAVING cnt>=1 ORDER BY ucnt DESC LIMIT 5"
        );
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $suggestions[] = [
                'type' => 'split_app', 'entity' => $r['e'], 'domain' => $r['domain'],
                'reason' => "实体 {$r['e']} 被 {$r['cnt']} 个能力引用（使用 {$r['ucnt']} 次），建议独立 APP",
                'action' => 'new_app', 'priority' => 'high',
            ];
        }

        // 2) 休眠 APP → 唤醒建议
        $dormant = $pdo->query("SELECT code, name, domain, life_sign, use_count FROM app_defs WHERE life_sign IN ('settled','new') AND enabled=1 ORDER BY use_count ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dormant as $d) {
            $suggestions[] = [
                'type' => 'awaken', 'app_code' => $d['code'], 'app_name' => $d['name'], 'domain' => $d['domain'],
                'reason' => "APP {$d['name']}({$d['code']}) 处于 {$d['life_sign']} 状态（使用 {$d['use_count']} 次），建议添加页签激活",
                'action' => 'add_tab', 'priority' => 'medium',
            ];
        }

        // 3) 高频关系对 → 建议组合能力
        $rels = $pdo->query(
            "SELECT q1.entity e1, q2.entity e2, COUNT(*) cnt FROM query_log q1
             JOIN query_log q2 ON q1.user_name=q2.user_name AND q2.entity>q1.entity
             WHERE q1.entity!='' AND q2.entity!='' AND ABS(julianday(q1.created_at)-julianday(q2.created_at))*1440<=10
             GROUP BY e1, e2 HAVING cnt>=2 ORDER BY cnt DESC LIMIT 5"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rels as $r) {
            $st4 = $pdo->prepare("SELECT COUNT(*) FROM meta_capability WHERE (entity_code=? AND fingerprint LIKE ?) OR (entity_code=? AND fingerprint LIKE ?)");
            $st4->execute([$r['e1'], '%'.$r['e2'].'%', $r['e2'], '%'.$r['e1'].'%']);
            $has = $st4->fetchColumn();
            if ($has == 0) {
                $suggestions[] = [
                    'type' => 'compose', 'entity1' => $r['e1'], 'entity2' => $r['e2'],
                    'reason' => "实体 {$r['e1']} 与 {$r['e2']} 高频关联（{$r['cnt']} 次），建议组合为复合型 APP",
                    'action' => 'new_composite_app', 'priority' => 'medium',
                ];
            }
        }

        // 4) 能力指纹模式 → 合并相似 APP
        $fpPatterns = $pdo->query(
            "SELECT GROUP_CONCAT(code) codes, auto_type, COUNT(*) cnt FROM meta_capability
             WHERE app_code!='' GROUP BY auto_type, fingerprint HAVING cnt>=2 LIMIT 5"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fpPatterns as $p) {
            $suggestions[] = [
                'type' => 'merge', 'app_codes' => explode(',', $p['codes']),
                'reason' => "{$p['cnt']} 个同类 {$p['auto_type']} APP 指纹相同，建议检查是否可合并",
                'action' => 'review_merge', 'priority' => 'low',
            ];
        }

        return $suggestions;
    }

    /**
     * 模式引擎：从操作轨迹识别业务场景（L2 认知智能：统计驱动→出建议）
     * 算法：时间窗口内的操作序列 → 高频模式 → 场景识别 → 能力组合推荐
     */
    public static function discoverPatterns(int $windowMin = 10, int $limit = 10): array
    {
        $pdo = self::pdo();
        $patterns = [];

        // 1) 用户操作序列模式（最近 24h，窗口内连续操作的实体组合）
        $seqs = $pdo->query(
            "SELECT user_name, GROUP_CONCAT(entity) path, COUNT(*) steps, MAX(created_at) last_at
             FROM (SELECT user_name, entity, created_at,
                   julianday(created_at)-julianday(LAG(created_at,1,'1970-01-01') OVER (PARTITION BY user_name ORDER BY created_at)) diff
                   FROM query_log WHERE created_at > datetime('now','-1 day') ORDER BY user_name, created_at)
             WHERE diff*1440 <= $windowMin
             GROUP BY user_name HAVING steps >= 2 ORDER BY steps DESC LIMIT $limit"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($seqs as $s) {
            $entities = array_unique(explode(',', $s['path']));
            $patterns[] = [
                'type' => 'user_path',
                'user' => $s['user_name'],
                'entities' => $entities,
                'steps' => (int) $s['steps'],
                'reason' => "用户 {$s['user_name']} 高频路径 " . implode('→', $entities),
            ];
        }

        // 2) 全局实体共现热力图（实体对共现频率）
        $co = $pdo->query(
            "SELECT q1.entity e1, q2.entity e2, COUNT(*) cnt FROM query_log q1
             JOIN query_log q2 ON q1.user_name=q2.user_name
               AND q1.entity<q2.entity
               AND ABS(julianday(q1.created_at)-julianday(q2.created_at))*1440 <= 30
             WHERE q1.entity!='' AND q2.entity!=''
             GROUP BY e1,e2 ORDER BY cnt DESC LIMIT 10"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($co as $r) {
            $patterns[] = [
                'type' => 'co_occurrence',
                'entity1' => $r['e1'], 'entity2' => $r['e2'],
                'strength' => (int) $r['cnt'],
                'reason' => "实体 {$r['e1']} 与 {$r['e2']} 共现 {$r['cnt']} 次，建议关联",
            ];
        }

        return $patterns;
    }

    /**
     * 双飞轮·认知飞轮：记录采纳行为
     * @param string $cellType 建议类型（split_app/awaken/compose/merge）
     * @param string $action   动作（viewed/accepted/executed/rejected）
     */
    public static function logAdoption(string $cellType, string $action, string $entity = '', string $appCode = '', string $user = ''): void
    {
        self::pdo()->prepare('INSERT INTO adoption_log (cell_type, action, entity, app_code, result, user_name) VALUES (?,?,?,?,?,?)')
            ->execute([$cellType, $action, $entity, $appCode, $action, $user]);
        if (in_array($action, ['accepted', 'executed', 'rejected'], true)) {
            $delta = $action === 'rejected' ? -0.05 : 0.1;
            $pdo = self::pdo();
            $pdo->prepare('UPDATE meta_capability SET adopt_rate=MAX(0, MIN(1, COALESCE(adopt_rate,0)+?)), weight=MAX(0.1, weight+?) WHERE entity_code=? OR app_code=?')
                ->execute([$delta, $delta, $entity, $appCode]);
        }
    }

    /** 获取采纳率统计 */
    public static function adoptionStats(): array
    {
        $pdo = self::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM adoption_log")->fetchColumn();
        $accepted = (int) $pdo->query("SELECT COUNT(*) FROM adoption_log WHERE action IN ('accepted','executed')")->fetchColumn();
        $rate = $total > 0 ? round($accepted / $total * 100, 1) : 0;
        $byType = $pdo->query("SELECT cell_type, action, COUNT(*) cnt FROM adoption_log GROUP BY cell_type, action")->fetchAll(PDO::FETCH_ASSOC);
        return [
            'total' => $total, 'accepted' => $accepted, 'rate' => $rate,
            'by_type' => $byType,
            'note' => $rate >= 70 ? '认知飞轮运转良好' : ($rate > 0 ? '认知飞轮启动中' : '认知飞轮待启动'),
        ];
    }

    /**
     * 模式引擎 + 经验反馈：从 agent_experiences 挖掘高频场景 → 推荐最佳智能体
     */
    public static function recommendAgents(string $entity = '', int $limit = 5): array
    {
        $pdo = self::pdo();
        $sql = "SELECT agent_key, scene, COUNT(*) cnt, SUM(CASE feedback WHEN 'accepted' THEN 1 ELSE 0 END) accepted
                FROM agent_experiences WHERE feedback != 'rejected'";
        $params = [];
        if ($entity) { $sql .= " AND (scene LIKE ? OR tags LIKE ?)"; $params = ["%$entity%", "%$entity%"]; }
        $sql .= " GROUP BY agent_key ORDER BY accepted DESC, cnt DESC LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute($params);

        $recs = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $recs[] = [
                'agent' => $r['agent_key'],
                'scene' => $r['scene'],
                'uses' => (int) $r['cnt'],
                'accepted' => (int) $r['accepted'],
                'score' => round(($r['accepted'] / max($r['cnt'], 1)) * 100, 1),
            ];
        }
        return $recs;
    }

    /**
     * 数字双生：创建影子沙盒（虚拟视图，AI 推演只在此运行）
     * 返回影子环境标识，供 AI Agent 在沙盒中推演
     */
    public static function createShadow(string $entity, int $entityId = 0, array $params = []): array
    {
        $pdo = self::pdo();
        $snapshot = [];
        if ($entity && $entityId > 0) {
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity=? AND id=?");
            $st->execute([$entity, $entityId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) $snapshot = json_decode((string) $row['data_json'], true) ?: [];
        }
        // 查询 meta_entity 获取关联实体
        $relatedEntities = [];
        if ($entity) {
            $rels = self::findRelations($entity, 10, 5);
            $relatedEntities = array_values(array_unique(array_column($rels, 'entity')));
        }
        return [
            'shadow_id' => 'sh_' . uniqid(),
            'entity' => $entity,
            'entity_id' => $entityId,
            'snapshot' => $snapshot,
            'related_entities' => $relatedEntities,
            'params' => $params,
            'created_at' => date('Y-m-d H:i:s'),
            'status' => 'ready',
            'note' => '只读影子 · AI 推演在此进行 · 推演结果出草案后人工确认才落真实系统',
        ];
    }

    /** 执行推演草案（L3 推演智能：AI 在影子上生成草案） */
    public static function simulate(string $shadowId, array $scenario): array
    {
        // 仅返回草案框架——实际 AI 调用由 Agent 执行
        return [
            'ok' => true,
            'shadow_id' => $shadowId,
            'scenario' => $scenario,
            'status' => 'draft',
            'warning' => '此为 AI 推演草案 · 人工确认后才可落真实系统',
            'note' => '请通过 Agent 发起正式推演（/api/agent/run）获取完整草案',
        ];
    }
}
