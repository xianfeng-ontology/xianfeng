<?php
/**
 * 鲜锋 · SuperviseService（AI 督办：谁还没办——主动催办，系统活起来的灵魂）
 * 扫描：①鲜锋信 pending 消息超时未办 ②引擎审批待办超时 → 生成督办消息（action_type=supervise）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class SuperviseService`（平台级治本）。 */
if (class_exists('SuperviseService', false)) { return; }


class SuperviseService
{
    /** 督办扫描：返回督办结果（生成的消息数） */
    public static function scan(int $hours = 24): array
    {
        $pdo = Database::pdo();
        $results = [];
        // ① 鲜锋信 pending 超时（非回执类、非督办类本身）；hours<=0 = 全部 pending
        $cutoff = $hours > 0 ? "datetime('now', '-" . (int) $hours . " hours')" : "datetime('now')";
        $st = $pdo->prepare("SELECT * FROM ai_reminders WHERE status = 'pending' AND (action_type IS NULL OR action_type NOT IN ('receipt','supervise')) AND datetime(created_at) <= " . $cutoff);
        $st->execute();
        $overdue = $st->fetchAll();
        foreach ($overdue as $m) {
            // 已督办过的（最近 12h 内有该主题的 supervise）不再重复
            $dup = $pdo->prepare("SELECT count(*) FROM ai_reminders WHERE to_user = ? AND action_type = 'supervise' AND body LIKE ? AND datetime(created_at) >= datetime('now', '-12 hours')");
            $dup->execute([$m['to_user'], '%' . mb_substr((string) $m['subject'], 0, 30) . '%']);
            if ((int) $dup->fetchColumn() > 0) {
                continue;
            }
            $ins = $pdo->prepare("INSERT INTO ai_reminders (to_user, subject, body, source, domain, status, created_by, action_type, target_url, from_user) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $ins->execute([
                $m['to_user'],
                '⏰ 督办：「' . mb_substr((string) $m['subject'], 0, 60) . '」已超时',
                '这条事项已 ' . $hours . ' 小时未办理，请尽快处理。原事项：' . mb_substr((string) $m['body'], 0, 120),
                'supervise', $m['domain'] ?? '', 'pending', 'AI督办', 'supervise', (string) $m['target_url'], $m['from_user'] ?: null,
            ]);
            $results[] = ['type' => 'message', 'to' => $m['to_user'], 'subject' => $m['subject'], 'id' => (int) $pdo->lastInsertId()];
        }
        // ② 引擎审批待办超时（智味待复核/待审核/待核定 超时 + 策元采购审批超时）→ 督办给相关负责人
        $results = array_merge($results, self::engineOverdue($hours));
        return ['ok' => true, 'scanned' => count($overdue), 'supervised' => count($results), 'results' => array_slice($results, 0, 20)];
    }

    /** 引擎审批待办超时督办（按待办量生成提醒给相关角色用户） */
    private static function engineOverdue(int $hours): array
    {
        $results = [];
        $pdo = Database::pdo();
        // 智味：待复核 pending（超时）
        $plmDb = 'D:/wnmp/WWW/zhiwei/data/zhiwei.db';
        if (is_file($plmDb)) {
            try {
                $ep = new PDO('sqlite:' . $plmDb);
                $ep->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $n = (int) $ep->query("SELECT count(*) FROM recipes WHERE status IN ('pending','reviewed','audited') AND datetime(created_at) <= datetime('now', '-" . $hours . " hours')")->fetchColumn();
                if ($n > 0) {
                    $ins = $pdo->prepare("INSERT INTO ai_reminders (to_user, subject, body, source, domain, status, created_by, action_type) VALUES (?,?,?,?,?,?,?,?)");
                    $ins->execute(['admin', '⏰ 督办：' . $n . ' 个配方审批超时', '智味有 ' . $n . ' 个配方卡在审批流超 ' . $hours . ' 小时，请及时处理。', 'supervise', 'rd', 'pending', 'AI督办', 'supervise']);
                    $results[] = ['type' => 'engine', 'engine' => 'zhiwei', 'count' => $n, 'id' => (int) $pdo->lastInsertId()];
                }
            } catch (Throwable $e) {
                // 库不可读跳过
            }
        }
        // 策元：采购待审批超时
        $ontoDb = 'D:/wnmp/WWW/ceyuan/data/ceyuan.db';
        if (is_file($ontoDb)) {
            try {
                $eo = new PDO('sqlite:' . $ontoDb);
                $eo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $n = (int) $eo->query("SELECT count(*) FROM purchase_orders WHERE status = 'pending' AND datetime(created_at) <= datetime('now', '-" . $hours . " hours')")->fetchColumn();
                if ($n > 0) {
                    $ins = $pdo->prepare("INSERT INTO ai_reminders (to_user, subject, body, source, domain, status, created_by, action_type) VALUES (?,?,?,?,?,?,?,?)");
                    $ins->execute(['admin', '⏰ 督办：' . $n . ' 张采购订单审批超时', '策元有 ' . $n . ' 张采购订单待审批超 ' . $hours . ' 小时，请及时处理。', 'supervise', 'pur', 'pending', 'AI督办', 'supervise']);
                    $results[] = ['type' => 'engine', 'engine' => 'ceyuan', 'count' => $n, 'id' => (int) $pdo->lastInsertId()];
                }
            } catch (Throwable $e) {
                // 跳过
            }
        }
        return $results;
    }
}
