<?php
/* ============================================================
 * ExpiryService — 到期提醒服务（B4）
 * - 扫描引擎：扫 expiry_track → 今日到期/30 天内/已逾期 分级
 * - 提醒去重：按 id+级别 记录 last_notified（避免重复推送）
 * - 推送：AlertPusher（企微/钉钉/飞书）+ 邮件接口预留
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ExpiryService`（平台级治本）。 */
if (class_exists('ExpiryService', false)) { return; }

class ExpiryService
{
    /** 扫描到期台账（分级统计 + 明细） */
    public static function scan(string $today = ''): array
    {
        $pdo = Database::pdo();
        $today = $today !== '' ? $today : date('Y-m-d');
        $rows = $pdo->query("SELECT * FROM expiry_track WHERE status='active' ORDER BY expiry_date")->fetchAll(PDO::FETCH_ASSOC);
        $result = ['overdue' => [], 'today' => [], 'soon' => [], 'ok' => []];
        foreach ($rows as $r) {
            $days = (int) ((strtotime($r['expiry_date']) - strtotime($today)) / 86400);
            $item = ['id' => (int) $r['id'], 'etype' => (string) $r['etype'], 'subject' => (string) $r['subject'],
                'ref' => (string) ($r['entity_ref'] ?? ''), 'expiry_date' => (string) $r['expiry_date'],
                'days' => $days, 'remind_days' => (int) ($r['remind_days'] ?? 30)];
            if ($days < 0) { $result['overdue'][] = $item; }
            elseif ($days === 0) { $result['today'][] = $item; }
            elseif ($days <= $item['remind_days']) { $result['soon'][] = $item; }
            else { $result['ok'][] = $item; }
        }
        return $result;
    }

    /** 需要推送的项（到期/逾期 + 未通知过 或 已过 remind 但 距上次通知超 7 天） */
    public static function dueForNotify(string $today = ''): array
    {
        $pdo = Database::pdo();
        $today = $today !== '' ? $today : date('Y-m-d');
        $scan = self::scan($today);
        $need = array_merge($scan['overdue'], $scan['today'], $scan['soon']);
        $out = [];
        foreach ($need as $it) {
            $st = $pdo->prepare('SELECT notify_at FROM expiry_notify WHERE expiry_id=? ORDER BY id DESC LIMIT 1');
            $st->execute([$it['id']]);
            $last = (string) ($st->fetchColumn() ?: '');
            if ($last === '') { $out[] = $it; } // 从未通知
            else {
                // 已通知过：逾期每日提醒一次（超过 24h 再提醒）；未到期只提醒一次
                if ($it['days'] < 0) {
                    if ((time() - strtotime($last)) >= 86400) { $out[] = $it; }
                }
            }
        }
        return $out;
    }

    /** 记录通知（去重用） */
    public static function markNotified(int $expiryId, string $channel = 'im'): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO expiry_notify (expiry_id, channel, notify_at) VALUES (?,?,?)')
            ->execute([$expiryId, $channel, date('Y-m-d H:i:s')]);
    }

    /** 执行推送（AlertPusher 企微/钉钉/飞书 + 邮件预留） */
    public static function push(string $today = ''): array
    {
        $today = $today !== '' ? $today : date('Y-m-d');
        $list = self::dueForNotify($today);
        $pushed = 0;
        foreach ($list as $it) {
            $etype = ['contract' => '📄 合同', 'cert' => '📜 证书', 'invoice' => '🧾 票据', 'other' => '📌 事项'][$it['etype']] ?? '📌 事项';
            $daysTxt = $it['days'] < 0 ? ('已逾期 ' . abs($it['days']) . ' 天') : ($it['days'] === 0 ? '今日到期' : ('还剩 ' . $it['days'] . ' 天'));
            $title = '⏰ ' . $etype . '到期提醒';
            $content = '【' . $etype . '】' . $it['subject'] . ' 于 ' . $it['expiry_date'] . ' 到期（' . $daysTxt . '），请及时处理！';
            try {
                require_once __DIR__ . '/AlertPusher.php';
                AlertPusher::fire('expiry:' . $it['id'] . ':' . date('Y-m-d'), $title, $content, $it['days'] < 0 ? 'critical' : 'warning');
                self::markNotified($it['id']);
                $pushed++;
            } catch (Throwable $e) { /* 推送失败不阻断 */ }
        }
        return ['pushed' => $pushed, 'total' => count($list), 'today' => $today];
    }

    /** 工作台日历数据（标色 + 链接） */
    public static function calendar(string $today = ''): array
    {
        $pdo = Database::pdo();
        $today = $today !== '' ? $today : date('Y-m-d');
        $scan = self::scan($today);
        $items = [];
        foreach (['overdue' => 'overdue', 'today' => 'today', 'soon' => 'soon'] as $key => $level) {
            foreach ($scan[$key] as $it) {
                $items[] = ['level' => $level, 'id' => $it['id'], 'etype' => $it['etype'], 'subject' => $it['subject'],
                    'ref' => $it['ref'], 'expiry_date' => $it['expiry_date'], 'days' => $it['days']];
            }
        }
        // 统计
        $stats = [
            'overdue' => count($scan['overdue']),
            'today' => count($scan['today']),
            'soon' => count($scan['soon']),
        ];
        return ['items' => $items, 'stats' => $stats, 'today' => $today];
    }
}
