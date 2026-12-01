<?php
/* AlertPusher 单测：三渠道消息格式 + 节流 + 无渠道容错（不真发外网） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/AlertPusher.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$pdo->exec('DELETE FROM security_alert_config');
$pdo->exec('DELETE FROM security_alerts');

// 1. 三渠道消息格式
$w = AlertPusher::formatBody('wecom', '测试消息');
ck('企微格式', $w['msgtype'] === 'text' && $w['text']['content'] === '测试消息');
$l = AlertPusher::formatBody('lark', '测试消息');
ck('飞书格式', $l['msg_type'] === 'text' && $l['content']['text'] === '测试消息');
$d = AlertPusher::formatBody('dingtalk', '测试消息', '');
ck('钉钉格式（无加签）', $d['msgtype'] === 'text' && $d['text']['content'] === '测试消息' && !isset($d['sign']));
$d2 = AlertPusher::formatBody('dingtalk', '测试消息', 'SEC-abc');
ck('钉钉加签格式', isset($d2['timestamp'], $d2['sign']) && $d2['sign'] !== '', 'sign=' . substr((string) $d2['sign'], 0, 12) . '…');

// 2. 节流：同 event 10 分钟内只推一次
$pdo->prepare('INSERT INTO security_alerts (event_key, level, title, content, pushed_at) VALUES (?,?,?,?,datetime("now","localtime"))')
    ->execute(['test-event', 'warning', 't', 'c']);
ck('节流内同事件跳过', AlertPusher::throttled('test-event') === true);
ck('不同事件不受节流', AlertPusher::throttled('other-event') === false);
$pdo->exec("DELETE FROM security_alerts WHERE event_key='test-event'");
ck('节流解除', AlertPusher::throttled('test-event') === false);

// 3. 无渠道容错（fire 不报错、返回 false、不留痕）
$r = AlertPusher::fire('no-channel', '测试', '无渠道应容错');
ck('无渠道 fire 容错', $r === false);
ck('无渠道不残留记录', (int) $pdo->query("SELECT COUNT(*) FROM security_alerts WHERE event_key='no-channel'")->fetchColumn() === 0);

$pdo->exec('DELETE FROM security_alert_config');
$pdo->exec('DELETE FROM security_alerts');
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
