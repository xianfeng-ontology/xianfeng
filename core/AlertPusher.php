<?php
/* ============================================================
 * AlertPusher · 安全告警推送（S5b：企微/飞书/钉钉机器人）
 * ------------------------------------------------------------
 * - 三渠道 webhook 机器人：企微 / 飞书 / 钉钉（钉钉支持加签 secret）
 * - 节流：同事件 10 分钟内只推一次（防锁定刷屏）
 * - 失败静默：推送失败不影响业务（try-catch + security_alerts 留痕）
 * - 消息：标题 + 明细 + 时间，前缀 🛡 安全告警
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class AlertPusher`（平台级治本）。 */
if (class_exists('AlertPusher', false)) { return; }

final class AlertPusher
{
    private const THROTTLE_SEC = 600; // 同事件 10 分钟节流

    /* ================= 配置 ================= */

    /** 已启用渠道列表 */
    public static function channels(): array
    {
        try {
            $st = Database::pdo()->query('SELECT * FROM security_alert_config WHERE enabled=1');
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            return array_map(static fn($r) => [
                'channel' => (string) $r['channel'], 'webhook' => (string) $r['webhook'],
                'secret' => (string) ($r['secret'] ?? ''),
            ], $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /* ================= 消息格式 ================= */

    /** 渠道消息体（零依赖拼装） */
    public static function formatBody(string $channel, string $content, string $secret = ''): array
    {
        $q = PHP_OS_FAMILY === 'Windows' ? '"' : "'";
        switch ($channel) {
            case 'wecom': // 企微机器人
                return ['msgtype' => 'text', 'text' => ['content' => $content]];
            case 'lark': // 飞书机器人
                return ['msg_type' => 'text', 'content' => ['text' => $content]];
            case 'dingtalk': // 钉钉机器人（支持加签）
                if ($secret !== '') {
                    $ts = (string) (time() * 1000);
                    $sign = base64_encode(hash_hmac('sha256', $ts . "\n" . $secret, $secret, true));
                    return ['msgtype' => 'text', 'text' => ['content' => $content], 'timestamp' => $ts, 'sign' => $sign];
                }
                return ['msgtype' => 'text', 'text' => ['content' => $content]];
        }
        return ['msgtype' => 'text', 'text' => ['content' => $content]]; // 兜底企微格式
    }

    /* ================= 节流 ================= */

    /** 节流：同事件窗口内已推过 → true（跳过） */
    public static function throttled(string $eventKey): bool
    {
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM security_alerts WHERE event_key=? AND pushed_at >= datetime('now','localtime','-" . self::THROTTLE_SEC . " seconds')");
        $st->execute([$eventKey]);
        return (int) $st->fetchColumn() > 0;
    }

    /* ================= 推送 ================= */

    /**
     * 触发安全告警（节流 + 全渠道推送 + 留痕）
     * $eventKey：同事件 10 分钟内去重（如 account_locked:admin）
     */
    public static function fire(string $eventKey, string $title, string $content, string $level = 'warning'): bool
    {
        try {
            if (self::throttled($eventKey)) { return false; } // 节流：不重复刷屏
            $channels = self::channels();
            if (!$channels) { return false; } // 未配置任何渠道
            $msg = "🛡 " . $title . "\n" . $content . "\n🕐 " . date('Y-m-d H:i:s');
            $pushed = 0;
            foreach ($channels as $ch) {
                try {
                    $body = self::formatBody($ch['channel'], $msg, $ch['secret']);
                    $curl = curl_init($ch['webhook']);
                    curl_setopt_array($curl, [
                        CURLOPT_POST => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 5,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
                    ]);
                    curl_exec($curl);
                    unset($curl);
                    $pushed++;
                } catch (Throwable $e) { /* 单渠道失败不影响其他 */ }
            }
            // 留痕（含未配置渠道的尝试）
            $st = Database::pdo()->prepare('INSERT INTO security_alerts (event_key, level, title, content, pushed_at) VALUES (?,?,?,?,datetime("now","localtime"))');
            $st->execute([$eventKey, $level, $title, $content]);
            return $pushed > 0;
        } catch (Throwable $e) {
            return false; // 告警失败绝不阻断业务
        }
    }

    /* ================= 配置管理 ================= */

    /** 保存渠道配置（UPSERT） */
    public static function saveConfig(string $channel, string $webhook, string $secret = '', int $enabled = 1, string $note = ''): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO security_alert_config (channel, webhook, secret, enabled, note, updated_at) VALUES (?,?,?,?,?,datetime("now","localtime"))
            ON CONFLICT(channel) DO UPDATE SET webhook=?, secret=?, enabled=?, note=?, updated_at=datetime("now","localtime")')
            ->execute([$channel, $webhook, $secret, $enabled, $note, $webhook, $secret, $enabled, $note]);
    }
}
