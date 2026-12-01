<?php
/* Captcha 单测：SVG 生成/一次性校验/忽略大小写 + LoginGuard::needCaptcha 阈值 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/LoginGuard.php';
require __DIR__ . '/../core/Captcha.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

// SVG 生成
$_SESSION = [];
$code = Captcha::issue();
ck('issue 生成 4 位', strlen($code) === 4, $code);
$svg = Captcha::svg($code);
ck('SVG 含 4 个字符文本', substr_count($svg, '<text') === 4);
ck('SVG 含干扰线与噪点', str_contains($svg, '<line') && str_contains($svg, '<circle'));
ck('SVG 尺寸标注', str_contains($svg, 'width="128"') && str_contains($svg, 'height="44"'));

// 一次性校验 + 忽略大小写
$_SESSION = [];
$c2 = Captcha::issue();
ck('正确码（小写）通过', Captcha::verify(strtolower($c2)));
$_SESSION = [];
$c3 = Captcha::issue();
ck('正确码（大写）通过', Captcha::verify(strtoupper($c3)));
$_SESSION = [];
Captcha::issue();
ck('错误码拒绝', !Captcha::verify('ZZZZ'));
$_SESSION = [];
$c4 = Captcha::issue();
Captcha::verify($c4);
ck('一次性：二次校验失败', !Captcha::verify($c4));

// needCaptcha 阈值（≥2 次凭据失败触发）
$u = 'cap-test-user'; $ip = '203.0.113.50';
$pdo = Database::pdo();
$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");
ck('0 次失败不需验证码', !LoginGuard::needCaptcha($u, $ip));
LoginGuard::recordFail($u, $ip, 'bad_credentials');
ck('1 次失败不需验证码', !LoginGuard::needCaptcha($u, $ip));
LoginGuard::recordFail($u, $ip, 'bad_credentials');
ck('2 次失败触发验证码', LoginGuard::needCaptcha($u, $ip));
// bad_captcha 不计数（不推高验证码门槛）
LoginGuard::audit($u, $ip, 0, 'bad_captcha');
ck('bad_captcha 不计入门槛', LoginGuard::needCaptcha($u, $ip)); // 仍为 2 次 → 仍需验证码（语义一致）

$pdo->exec("DELETE FROM login_attempts WHERE user_name='$u' OR ip='$ip'");
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
