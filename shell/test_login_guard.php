<?php
/* LoginGuard 单测：哈希/兼容升级/渐进锁定/限速/nonce 一次性（测试数据用完清理） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/LoginGuard.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

// 1. Argon2id 哈希往返
$h = LoginGuard::hashPassword('Admin@123');
ck('Argon2id 前缀', str_starts_with($h, '$argon2id$'), substr($h, 0, 16));
[$ok, $up] = LoginGuard::verifyPassword('Admin@123', $h);
ck('正确密码通过', $ok && $up === false);
[$ok2, ] = LoginGuard::verifyPassword('Wrong@999', $h);
ck('错误密码拒绝', !$ok2);

// 2. 旧 md5 兼容 + 需升级标记
[$ok3, $up3] = LoginGuard::verifyPassword('admin123', md5('admin123'));
ck('md5 兼容通过并标记升级', $ok3 && $up3 === true, "md5=" . md5('admin123'));

// 3. 渐进锁定（用户名维度 5 次触发）
$u = 'unit-test-user'; $ip = '203.0.113.1';
$pdo = Database::pdo();
$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");
for ($i = 0; $i < 4; $i++) { LoginGuard::recordFail($u, $ip, 'bad_credentials'); }
ck('4 次失败未锁定', LoginGuard::lockedMinutes($u, $ip) === 0, 'locked=' . LoginGuard::lockedMinutes($u, $ip));
LoginGuard::recordFail($u, $ip, 'bad_credentials');
$lm = LoginGuard::lockedMinutes($u, $ip);
ck('5 次失败触发锁定(15min)', $lm > 0 && $lm <= 15, "locked={$lm}min");

// 3.1 防毒化：bad_nonce 不计数（攻击者无法用受害者用户名打坏请求锁定账号）
$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");
for ($i = 0; $i < 20; $i++) { LoginGuard::audit($u, $ip, 0, 'bad_nonce'); }
ck('20 次 bad_nonce 不触发锁定', LoginGuard::lockedMinutes($u, $ip) === 0, 'locked=' . LoginGuard::lockedMinutes($u, $ip));

// 4. IP 维度（10 次触发）+ 速率限制
$ip2 = '203.0.113.2';
$pdo->exec("DELETE FROM login_attempts WHERE ip='$ip2'");
for ($i = 0; $i < 9; $i++) { LoginGuard::recordFail('other-user', $ip2, 'bad_credentials'); }
ck('IP 9 次未锁', LoginGuard::lockedMinutes('x', $ip2) === 0);
LoginGuard::recordFail('other-user', $ip2, 'bad_credentials');
ck('IP 10 次锁定', LoginGuard::lockedMinutes('x', $ip2) > 0, 'locked=' . LoginGuard::lockedMinutes('x', $ip2));
// 限速：当前已 10 条 → 不触发；补到 30
for ($i = 10; $i < 30; $i++) { LoginGuard::recordFail('other-user', $ip2, 'bad_credentials'); }
ck('30 次限速触发', LoginGuard::rateLimited($ip2) === true);
ck('低流量 IP 不限速', LoginGuard::rateLimited('203.0.113.9') === false);

// 5. nonce 一次性
$_SESSION = [];
$n1 = LoginGuard::issueNonce();
ck('nonce 校验通过', LoginGuard::verifyNonce($n1));
ck('nonce 二次校验失败(一次性)', !LoginGuard::verifyNonce($n1));
ck('伪造 nonce 拒绝', !LoginGuard::verifyNonce('deadbeef'));

// 清理测试数据
$pdo->exec("DELETE FROM login_attempts WHERE user_name='unit-test-user' OR ip LIKE '203.0.113.%'");
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
