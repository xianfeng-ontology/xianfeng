<?php
/* ============================================================
 * B4 到期提醒单测（ExpiryService：扫描分级/去重/推送/日历）
 * 用法: php shell/test_expiry.php
 * ============================================================ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/ExpiryService.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "✅ $name\n"; }
    else { $fail++; echo "❌ $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$pdo = Database::pdo();
$pdo->exec("DELETE FROM expiry_track WHERE subject LIKE 'B4T%' OR subject LIKE 'B4-TEST%'");
$pdo->exec("DELETE FROM expiry_notify WHERE expiry_id NOT IN (SELECT id FROM expiry_track)");

$today = date('Y-m-d');
// 造 5 条：逾期2天/今日/临近10天/安全60天/已处理
$pdo->prepare("INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute(['contract', 'B4T-逾期', 'ref1', date('Y-m-d', strtotime('-2 day')), 30, 'active', date('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute(['cert', 'B4T-今日', '', $today, 30, 'active', date('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute(['invoice', 'B4T-临近', '', date('Y-m-d', strtotime('+10 day')), 30, 'active', date('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute(['contract', 'B4T-安全', '', date('Y-m-d', strtotime('+60 day')), 30, 'active', date('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO expiry_track (etype,subject,entity_ref,expiry_date,remind_days,status,created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute(['other', 'B4T-已处理', '', date('Y-m-d', strtotime('-1 day')), 30, 'done', date('Y-m-d H:i:s')]);

/* ─── 1. 扫描分级 ─── */
$s = ExpiryService::scan();
ck('扫描逾期 1 条', count($s['overdue']) === 1, 'got=' . count($s['overdue']));
ck('扫描今日 1 条', count($s['today']) === 1, 'got=' . count($s['today']));
ck('扫描临近 1 条', count($s['soon']) === 1, 'got=' . count($s['soon']));
ck('扫描安全 1 条', count($s['ok']) === 1, 'got=' . count($s['ok']));
ck('已处理不计入', $s['ok'][0]['subject'] !== 'B4T-已处理');
ck('逾期天数计算正确', $s['overdue'][0]['days'] === -2, 'days=' . $s['overdue'][0]['days']);

/* ─── 2. 待推送去重 ─── */
$n1 = ExpiryService::dueForNotify();
ck('首次待推送 3 条', count($n1) === 3, 'got=' . count($n1));
// 标记通知后
foreach ($n1 as $it) { ExpiryService::markNotified($it['id']); }
$n2 = ExpiryService::dueForNotify();
ck('通知后当日不再推', count($n2) === 0, 'got=' . count($n2)); // 逾期刚推过未超24h
// 手动把逾期通知时间改成 2 天前 → 应重推
$pdo->exec("UPDATE expiry_notify SET notify_at=datetime('now','-2 days') WHERE expiry_id=(SELECT id FROM expiry_track WHERE subject='B4T-逾期')");
$n3 = ExpiryService::dueForNotify();
ck('逾期超24h重推', count($n3) === 1 && $n3[0]['subject'] === 'B4T-逾期', 'got=' . count($n3) . ' ' . ($n3[0]['subject'] ?? ''));

/* ─── 3. 日历 ─── */
$c = ExpiryService::calendar();
ck('日历统计正确', $c['stats']['overdue'] === 1 && $c['stats']['today'] === 1 && $c['stats']['soon'] === 1, json_encode($c['stats']));
ck('日历明细排序（逾期在前）', ($c['items'][0]['level'] ?? '') === 'overdue', json_encode($c['items'][0] ?? []));
ck('日历含等级标记', in_array('overdue', array_column($c['items'], 'level'), true));

/* ─── 4. 推送（AlertPusher 无渠道时容错） ─── */
$r = ExpiryService::push();
ck('推送不崩溃', is_array($r) && isset($r['pushed']), json_encode($r));

/* 清理 */
$pdo->exec("DELETE FROM expiry_track WHERE subject LIKE 'B4T%' OR subject LIKE 'B4-TEST%'");
$pdo->exec("DELETE FROM expiry_notify WHERE expiry_id NOT IN (SELECT id FROM expiry_track)");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
