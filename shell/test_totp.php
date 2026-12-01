<?php
/* Totp 单测：RFC 6238 官方向量 + base32 + 验证容差 + otpauth URI */
require __DIR__ . '/../core/Totp.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

// RFC 6238 官方测试向量（SHA1，6 位）
$sec = Totp::base32Encode('12345678901234567890');
$vec = [
    59          => '287082',
    1111111109  => '081804',
    1111111111  => '050471',
    1234567890  => '005924',
    2000000000  => '279037',
    20000000000 => '353130',
];
foreach ($vec as $t => $exp) {
    ck("RFC6238 T=$t", Totp::codeAt($sec, $t) === $exp, 'got=' . Totp::codeAt($sec, $t));
}

// base32 往返 + 密钥格式
$orig = random_bytes(20);
ck('base32 往返', Totp::base32Decode(Totp::base32Encode($orig)) === $orig);
$s = Totp::generateSecret();
ck('密钥 32 字符 Base32', preg_match('/^[A-Z2-7]{32}$/', $s) === 1);

// 验证容差
$cur = Totp::currentCode($s);
ck('当前码通过', Totp::verify($s, $cur));
ck('错误码拒绝', !Totp::verify($s, '000000'));
ck('空码/非数字拒绝', !Totp::verify($s, '') && !Totp::verify($s, 'abc123'));
// 时间容差：±1 步（当前窗口前后 30 秒的码也应通过）
$prev = Totp::codeAt($s, time() - Totp::PERIOD);
ck('前一步容差通过', Totp::verify($s, $prev));

// otpauth URI
$uri = Totp::otpauthUri($s, 'admin');
ck('otpauth URI', str_starts_with($uri, 'otpauth://totp/') && str_contains($uri, 'secret=') && str_contains($uri, 'period=30'));

echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
