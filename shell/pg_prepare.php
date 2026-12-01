<?php
/**
 * 生产库 PostgreSQL 兼容准备（幂等）
 *
 * 1) 执行 shell/pg_compat.sql：补齐 SQLite 函数在 PG 侧的等价实现
 *    （datetime/date/julianday/json_extract/group_concat/pragma_table_info）
 * 2) 为所有「id 整数列且无默认值」的表补序列，使 PDO::lastInsertId() 可用
 *
 * 连接信息只走环境变量：XF_PG_HOST / XF_PG_PORT / XF_PG_DB / XF_PG_USER / XF_PG_PASS
 * 用法：XF_PG_PASS=xxx php shell/pg_prepare.php [--check]
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('cli only'); }

function q(string $s): string { return '"' . str_replace('"', '""', $s) . '"'; }

$check = in_array('--check', $argv, true);
$host = getenv('XF_PG_HOST') ?: '10.2.0.50';
$port = getenv('XF_PG_PORT') ?: '5432';
$db   = getenv('XF_PG_DB')   ?: 'xianfeng';
$user = getenv('XF_PG_USER') ?: 'xfadmin';
$pass = getenv('XF_PG_PASS');
if ($pass === '' || $pass === false) { fwrite(STDERR, "缺少 XF_PG_PASS\n"); exit(1); }

try {
    $pdo = new PDO("pgsql:host=$host;port=$port;dbname=$db", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec("SET client_encoding = 'UTF8'");
} catch (Throwable $e) {
    fwrite(STDERR, '连接失败: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "目标: $host:$port/$db (user=$user)\n";

/* ---------- 1. 兼容函数 ---------- */
$sqlFile = __DIR__ . '/pg_compat.sql';
$sql = file_get_contents($sqlFile);
if ($check) {
    echo "[check] pg_compat.sql 长度=" . strlen($sql) . " 字节\n";
} else {
    try {
        $pdo->exec($sql);
        echo "[OK] 兼容函数已创建/更新\n";
    } catch (Throwable $e) {
        echo "[FAIL] 兼容函数: " . mb_substr($e->getMessage(), 0, 200) . "\n";
        exit(1);
    }
}

/* ---------- 2. id 序列 ---------- */
$st = $pdo->prepare(
    "SELECT c.table_name, c.column_name, c.data_type
       FROM information_schema.columns c
      WHERE c.table_schema = current_schema()
        AND c.column_name = 'id'
        AND c.data_type IN ('bigint','integer','smallint')
        AND c.column_default IS NULL
      ORDER BY c.table_name"
);
$st->execute();
$cols = $st->fetchAll(PDO::FETCH_ASSOC);
echo "需补序列的表: " . count($cols) . "\n";

$done = 0; $failed = [];
foreach ($cols as $row) {
    $t = $row['table_name'];
    $seq = $t . '_id_seq';
    if ($check) continue;
    try {
        $pdo->exec('CREATE SEQUENCE IF NOT EXISTS ' . q($seq));
        $pdo->exec('ALTER TABLE ' . q($t) . ' ALTER COLUMN ' . q($row['column_name'])
            . ' SET DEFAULT nextval(' . $pdo->quote($seq) . ')');
        $maxId = (int) $pdo->query('SELECT COALESCE(MAX(' . q($row['column_name']) . '), 0) FROM ' . q($t))->fetchColumn();
        // 空表：setval(1,false) ⇒ 下一个 nextval 从 1 开始；非空表：从 max+1 开始
        $pdo->exec('SELECT setval(' . $pdo->quote($seq) . ', '
            . ($maxId > 0 ? $maxId . ', true)' : '1, false)'));
        $done++;
    } catch (Throwable $e) {
        $failed[] = "$t: " . mb_substr($e->getMessage(), 0, 80);
    }
}
if (!$check) echo "[OK] 补序列完成: $done 表\n";
if ($failed) { echo "失败明细:\n  " . implode("\n  ", $failed) . "\n"; exit(1); }

/* ---------- 3. 自检：函数与序列是否可用 ---------- */
$tests = [
    'datetime()'      => "SELECT xf_datetime('now')",
    'date()'          => "SELECT xf_date('now','+1 day')",
    'julianday()'     => "SELECT xf_julianday('now')",
    'json_extract()'  => "SELECT json_extract('{\"title\":\"abc\"}', '$.title')",
    'group_concat()'  => "SELECT group_concat(v) FROM (VALUES ('a'),('b')) AS t(v)",
    'pragma_table_info' => "SELECT count(*) FROM pragma_table_info('portal_users')",
];
echo "=== 兼容函数自检 ===\n";
foreach ($tests as $name => $sqlTest) {
    try { echo "  OK   $name => " . $pdo->query($sqlTest)->fetchColumn() . "\n"; }
    catch (Throwable $e) { echo "  FAIL $name => " . mb_substr($e->getMessage(), 0, 120) . "\n"; }
}
