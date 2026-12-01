<?php
/* EngineAuth 单测：签名往返/同 nonce 重放拒绝/篡改拒绝/超窗拒绝/缺头拒绝 + TTL 清理 */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/EngineAuth.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$pdo->exec('DELETE FROM sig_nonces'); // 干净起点

// 1. 正常签名往返
$h = EngineAuth::signHeaders('GET', '/api/health', '');
ck('正常签名通过', EngineAuth::verify('GET', '/api/health', '', $h));

// 2. 同 nonce 重放 → 拒绝（防重放核心）
ck('同 nonce 重放拒绝', !EngineAuth::verify('GET', '/api/health', '', $h), 'nonce=' . substr((string) $h['X-Sig-Nonce'], 0, 8));

// 3. 篡改签名 → 拒绝
$h2 = EngineAuth::signHeaders('GET', '/api/health', '');
$h2['X-Sig-Sign'] = str_repeat('0', 64);
ck('篡改签名拒绝', !EngineAuth::verify('GET', '/api/health', '', $h2));

// 4. 时间戳超窗 → 拒绝
$h3 = EngineAuth::signHeaders('GET', '/api/health', '');
$h3['X-Sig-Ts'] = (string) (time() - 600);
ck('超窗时间戳拒绝', !EngineAuth::verify('GET', '/api/health', '', $h3));

// 5. 缺头 → 拒绝
ck('缺头拒绝', !EngineAuth::verify('GET', '/api/health', '', []));

// 6. body 参与签名：同头不同 body → 拒绝
$h4 = EngineAuth::signHeaders('POST', '/api/x', '{"a":1}');
ck('body 篡改拒绝', !EngineAuth::verify('POST', '/api/x', '{"a":2}', $h4));

// 7. TTL 清理：造一条过期记录 → 下次 verify 后应被清
$pdo->prepare('INSERT OR IGNORE INTO sig_nonces (nonce, used_at) VALUES (?, ?)')
    ->execute(['test-old-nonce', time() - 3600]);
EngineAuth::verify('GET', '/api/health', '', EngineAuth::signHeaders('GET', '/api/health', ''));
$left = (int) $pdo->query("SELECT COUNT(*) FROM sig_nonces WHERE nonce='test-old-nonce'")->fetchColumn();
ck('过期 nonce 已清理', $left === 0);

$pdo->exec('DELETE FROM sig_nonces');
echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
