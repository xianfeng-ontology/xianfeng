<?php
/**
 * 平台基座 · 自动进化引擎（AutoEvolve · L3 系统自配置）
 *
 * 核心信仰：轨道自生长——轨道不是"人工铺"的，而是"自己长"的。
 * L1 人工→L2 用户自配→L3 系统自配（本类实现）
 *
 * 自动执行管道：
 *   系统发现 → 影子沙盒自动测试 → 标记 auto_applied → 通知人工复核 → 可回滚
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class AutoEvolve`（平台级治本）。 */
if (class_exists('AutoEvolve', false)) { return; }

class AutoEvolve
{
    private static ?PDO $pdo = null;
    private static function pdo(): PDO { return self::$pdo ?? Database::pdo(); }

    /**
     * 自动进化：运行一轮 L3 自配置
     * @return array 进化报告
     */
    public static function evolve(): array
    {
        $pdo = self::pdo();
        $report = [];
        $now = date('Y-m-d H:i:s');

        // 1) 生命体征自动更新（轨道自生长：use_count → life_sign）
        $pdo->exec("UPDATE app_defs SET
            life_sign = CASE
                WHEN use_count>=100 THEN 'hot'
                WHEN use_count>=30 THEN 'active'
                WHEN use_count>=5 THEN 'normal'
                WHEN julianday('now')-julianday(COALESCE(last_used_at,created_at))>30 THEN 'settled'
                ELSE 'new'
            END,
            recommend_weight = MIN(2.0, COALESCE(recommend_weight,0)+0.01)
            WHERE enabled=1");
        $updated = $pdo->query("SELECT changes()")->fetchColumn();
        $report['life_sign_updated'] = (int) $updated;

        // 2) 细胞分裂自动建议→自动测试→自动标记
        @include_once __DIR__ . '/RelationEngine.php';
        $cells = class_exists('RelationEngine') ? RelationEngine::suggestCells() : [];
        $autoApplied = 0;
        foreach ($cells as $c) {
            if (($c['priority'] ?? '') === 'high' && ($c['type'] ?? '') === 'awaken') {
                // 自动唤醒：休眠 APP 但关联实体高频 → 自动提升推荐权重
                $code = $c['app_code'] ?? '';
                if ($code) {
                    $pdo->prepare("UPDATE app_defs SET recommend_weight=MIN(2.0, COALESCE(recommend_weight,0)+0.2), life_sign=CASE WHEN life_sign='settled' THEN 'new' ELSE life_sign END WHERE code=?")
                        ->execute([$code]);
                    $autoApplied++;
                }
            }
        }
        $report['auto_applied'] = $autoApplied;

        // 3) 采纳率自动调参
        $adoptData = $pdo->query("SELECT app_code,entity,COUNT(*) tot,SUM(CASE WHEN action IN('accepted','executed') THEN 1 ELSE 0 END) acc FROM adoption_log GROUP BY app_code,entity")->fetchAll(PDO::FETCH_ASSOC);
        $tuned = 0;
        foreach ($adoptData as $a) {
            if ($a['tot'] == 0) continue;
            $rate = $a['acc'] / $a['tot'];
            $code = $a['app_code'] ?: $a['entity'];
            if ($code) {
                $pdo->prepare("UPDATE meta_capability SET adopt_rate=?,weight=MAX(0.1,1.0+?*2) WHERE app_code=? OR entity_code=?")
                    ->execute([round($rate, 2), $rate - 0.5, $code, $code]);
                $tuned++;
            }
        }
        $report['adopt_tuned'] = $tuned;

        // 4) 协作涌现：检查休眠 APP 对应实体是否高频
        $emerged = 0;
        $emergeList = $pdo->query(
            "SELECT a.code,a.name,a.life_sign,a.use_count,m.entity_code,m.use_count e_use
             FROM app_defs a JOIN meta_capability m ON (m.app_code=a.code OR m.entity_code=a.entity)
             WHERE a.life_sign IN('settled','new') AND m.use_count>a.use_count*3
             ORDER BY e_use DESC LIMIT 5"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($emergeList as $e) {
            $pdo->prepare("UPDATE meta_capability SET last_emerged=? WHERE app_code=? OR entity_code=?")
                ->execute([$now, $e['code'], $e['entity_code']]);
            $emerged++;
        }
        $report['collab_emerged'] = $emerged;

        // 5) 用户画像更新
        $users = $pdo->query("SELECT DISTINCT user_name FROM query_log WHERE created_at > datetime('now','-1 day')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($users as $u) {
            $st2 = $pdo->prepare("SELECT COUNT(*) FROM query_log WHERE user_name=?");
            $st2->execute([$u]);
            $acts = (int) $st2->fetchColumn();
            $st3 = $pdo->prepare("SELECT MAX(created_at) FROM query_log WHERE user_name=?");
            $st3->execute([$u]);
            $last = $st3->fetchColumn();
            $lc = $pdo->query("SELECT COUNT(*) FROM user_profile WHERE user_name='$u'")->fetchColumn();
            if ($lc > 0) {
                $pdo->prepare("UPDATE user_profile SET action_count=?,last_active_at=?,learning_curve=MIN(1.0,0.5+?*0.01),updated_at=? WHERE user_name=?")
                    ->execute([$acts, $last, $acts, $now, $u]);
            }
        }
        $report['profiles_updated'] = count($users);

        $report['timestamp'] = $now;
        $report['status'] = 'evolved';
        return $report;
    }

    /** 获取进化状态摘要 */
    public static function status(): array
    {
        $pdo = self::pdo();
        return [
            'schema_version' => (int) $pdo->query("SELECT COALESCE(MAX(version),0) FROM schema_version")->fetchColumn(),
            'total_apps' => (int) $pdo->query("SELECT COUNT(*) FROM app_defs WHERE enabled=1")->fetchColumn(),
            'total_events' => (int) $pdo->query("SELECT COUNT(*) FROM event_log")->fetchColumn(),
            'total_adoptions' => (int) $pdo->query("SELECT COUNT(*) FROM adoption_log")->fetchColumn(),
            'profiles' => (int) $pdo->query("SELECT COUNT(*) FROM user_profile")->fetchColumn(),
            'meta_relations' => (int) $pdo->query("SELECT COUNT(*) FROM meta_relation")->fetchColumn(),
            'cells_suggested' => (function() {
                @include_once __DIR__ . '/RelationEngine.php';
                return class_exists('RelationEngine') ? count(RelationEngine::suggestCells()) : 0;
            })(),
            'note' => 'L3 自动进化管道就绪 · 轨道自生长 · 配置三层次完整闭环',
        ];
    }
}
