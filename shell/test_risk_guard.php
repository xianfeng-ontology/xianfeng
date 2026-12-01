<?php
/* RiskGuard 单测：蜜罐/设备指纹/IP 封禁与评分/综合判定（测试数据用完清理） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/LoginGuard.php';
require __DIR__ . '/../core/RiskGuard.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$u = 'risk-test-user'; $ip = '203.0.113.88';
$pdo->exec("DELETE FROM login_devices WHERE user_id IN (SELECT id FROM portal_users WHERE username='$u') OR ua='risk-test'");
$pdo->exec("DELETE FROM ip_reputation WHERE ip='$ip'");
$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");

// 1. 蜜罐
$_SESSION = [];
$f = RiskGuard::honeypotField();
ck('蜜罐字段名生成', preg_match('/^hp_[0-9a-f]{8}$/', $f) === 1, $f);
ck('蜜罐空值放行', RiskGuard::honeypotOk([]));
$_SESSION = [];
$f2 = RiskGuard::honeypotField();
ck('蜜罐填值识别机器人', !RiskGuard::honeypotOk([$f2 => 'bot-fill']));
$_SESSION = [];
RiskGuard::honeypotField();
RiskGuard::honeypotOk([]);
ck('蜜罐一次性', RiskGuard::honeypotOk([])); // 已作废 → 放行（不误伤刷新场景）

// 2. 设备指纹
$fp = 'Mozilla/5.0|zh-CN|Win32|-480|1920x1080|24|data:image/png;base64,xxx';
ck('设备指纹 hash 稳定', RiskGuard::deviceHash($fp) === RiskGuard::deviceHash($fp) && strlen(RiskGuard::deviceHash($fp)) === 32);
ck('空指纹返回空', RiskGuard::deviceHash('') === '');
// registerDevice（需要一个真实用户 id）
$uid = (int) $pdo->query("SELECT id FROM portal_users WHERE username='admin'")->fetchColumn();
[$isNew1, $tr1] = RiskGuard::registerDevice($uid, $fp, $ip, 'risk-test');
ck('新设备识别', $isNew1 === true && $tr1 === false);
[$isNew2, ] = RiskGuard::registerDevice($uid, $fp, $ip, 'risk-test');
ck('二次登录已识别', $isNew2 === false);
$pdo->prepare('UPDATE login_devices SET trusted=1 WHERE user_id=?')->execute([$uid]);
[$isNew3, $tr3] = RiskGuard::registerDevice($uid, $fp, $ip, 'risk-test');
ck('信任设备标记', $isNew3 === false && $tr3 === true);

// 3. IP 封禁/评分
ck('IP 默认未封', !RiskGuard::ipBlocked($ip));
RiskGuard::setIpBlocked($ip, true, 'test');
ck('封禁后拦截', RiskGuard::ipBlocked($ip));
ck('回环永不封', !RiskGuard::ipBlocked('127.0.0.1'));
RiskGuard::setIpBlocked($ip, false, '');
ck('解封恢复', !RiskGuard::ipBlocked($ip));
RiskGuard::ipScore($ip);
$row = $pdo->query("SELECT score, fail_count FROM ip_reputation WHERE ip='$ip'")->fetch();
ck('IP 信誉已记录', is_array($row) && $row['fail_count'] == 0);

// 4. 综合判定
$_SESSION = []; $hp = RiskGuard::honeypotField();
$r = RiskGuard::assess($u, $ip, $fp, 'Mozilla/5.0 (Windows NT 10.0) Chrome/126.0', []);
ck('正常请求 low/allow', $r['level'] === 'low' && in_array('allow', $r['actions']), json_encode($r));
$_SESSION = []; $hp2 = RiskGuard::honeypotField();
$r = RiskGuard::assess($u, $ip, $fp, 'Mozilla/5.0', [$hp2 => 'filled']);
ck('蜜罐命中 deny', $r['level'] === 'high' && in_array('deny', $r['actions']));
RiskGuard::setIpBlocked($ip, true, 'test');
$r = RiskGuard::assess($u, $ip, $fp, 'Mozilla/5.0 (Windows NT 10.0) Chrome/126.0', []);
ck('封禁 IP deny', in_array('deny', $r['actions']));
RiskGuard::setIpBlocked($ip, false, '');
$r = RiskGuard::assess($u, $ip, '', 'Mozilla/5.0 (Windows NT 10.0) Chrome/126.0', []);
ck('无指纹 medium+验证码', $r['level'] === 'medium' && in_array('verify_captcha', $r['actions']));

// 清理
$pdo->exec("DELETE FROM login_devices WHERE ua='risk-test'");
$pdo->exec("DELETE FROM ip_reputation WHERE ip='$ip'");
$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
