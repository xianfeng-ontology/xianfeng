<?php
/**
 * 拉取后收口 after_pull.php（2026-12-08 · 老路策略落地件）
 * ────────────────────────────────────────────────────────────────────────
 * 策略原文：「服务器拉取的时候要更新 pgsql 环境。」
 * 本脚本 = 服务器上拉完代码后**唯一需要执行的一条命令**，与用什么方式拉取无关
 * （git pull / 解压覆盖 / 同步工具都行）。
 *
 * 它按顺序做三件事：
 *   ① schema_sync  —— 把 SQLite（书写源）的结构变更同步到 PG（加法，事务内）
 *   ② schema_gate --parity —— 双库对账，确认没有缺表/缺列
 *   ③ 汇总 —— 任一步失败即非 0 退出，部署流水线据此中止
 *
 * 用法（在服务器上，引擎目录内执行）：
 *   php shell/after_pull.php --pg-user=cyadmin --pg-pass=*** --pg-db=ceyuan            # 只检查，不写库
 *   php shell/after_pull.php --pg-user=cyadmin --pg-pass=*** --pg-db=ceyuan --apply    # 真正同步
 *
 * 退出码：0=通过；1=同步/对账有差异；2=环境问题（缺凭据/脚本缺失）
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$apply = isset($opts['apply']);
$php = PHP_BINARY;

$passArgs = '';
foreach (['pg-host', 'pg-port', 'pg-db', 'pg-user', 'pg-pass', 'sqlite'] as $k) {
    if (isset($opts[$k]) && $opts[$k] !== true) {
        $passArgs .= ' --' . $k . '=' . escapeshellarg((string) $opts[$k]);
    }
}

function run(string $php, string $script, string $args, string $title): array
{
    echo "\n══ {$title} ══\n";
    if (!is_file($script)) { echo "  ❌ 脚本缺失: {$script}\n"; return [2, '']; }
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script) . $args . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    echo implode("\n", $out) . "\n";
    return [$code, implode("\n", $out)];
}

$exit = 0;

/* ① 结构同步（dry-run 时只出计划） */
[$c1, $o1] = run($php, $root . '/shell/schema_sync.php', $passArgs . ($apply ? ' --apply' : ''), '① schema_sync（SQLite → PG）');
if ($c1 === 2) { echo "\n环境问题，终止。\n"; exit(2); }
if ($c1 !== 0) { $exit = 1; }

/* ② 对账 */
[$c2, $o2] = run($php, $root . '/shell/schema_gate.php', ' --parity' . $passArgs . ' --scan', '② schema_gate（对账 + 棘轮）');
if ($c2 === 3) { echo "\n环境问题，终止。\n"; exit(2); }
if ($c2 !== 0) { $exit = 1; }

echo "\n" . str_repeat('─', 60) . "\n";
if ($exit === 0) {
    echo "✅ after_pull 通过" . ($apply ? '（已同步 PG）' : '（dry-run：未写库）') . "\n";
} else {
    echo "❌ after_pull 未通过 —— 部署应中止，手工处理后重跑。\n";
    echo "   提示：不可自动翻译项（FTS 虚拟表等）需 PG 原生实现，见 schema_sync 的 SKIP-FTS 清单。\n";
}
exit($exit);
