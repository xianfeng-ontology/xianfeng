<?php
/**
 * 双库结构同步 schema_sync.php（2026-12-08 · 老路策略落地件）
 * ────────────────────────────────────────────────────────────────────────
 * 定位：**服务器拉取代码后，把 SQLite 侧的结构变更同步到 PG**。
 *       SQLite 是书写源；本脚本把它"翻译"成 PG 的 CREATE TABLE / ALTER TABLE。
 *
 * 安全设计：
 *   ① 默认 **dry-run**：只打印计划，不写库；必须显式 --apply 才执行。
 *   ② --apply 全程在**单个事务**内，任一步失败整体回滚（PG 的 DDL 可事务）。
 *   ③ 只做 **加法**：建缺失表 / 补缺失列。**不删表、不改类型、不删列**。
 *      （改类型/删列属高危操作，须人工评审，不由本脚本代劳。）
 *   ④ 翻译失败（残留 SQLite 专用构造）⇒ 该表跳过并计入 failed，不半途写坏。
 *
 * 用法：
 *   php shell/schema_sync.php --pg-user=cyadmin --pg-pass=*** --pg-db=ceyuan            # 看计划
 *   php shell/schema_sync.php --pg-user=cyadmin --pg-pass=*** --pg-db=ceyuan --apply    # 执行
 *   可选：--sqlite=D:/wnmp/WWW/ceyuan/data/ceyuan.db  --tables=a,b  --json=out.json
 *
 * 退出码：0=无待办或全部成功；1=有失败项；2=连接失败
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}

$sqliteFile = $opts['sqlite'] ?? ($root . '/data/' . basename($root) . '.db');
$pgHost = $opts['pg-host'] ?? (getenv('PGHOST') ?: '10.2.64.50');
$pgPort = $opts['pg-port'] ?? (getenv('PGPORT') ?: '5432');
$pgDb   = $opts['pg-db']   ?? basename($root);
$pgUser = $opts['pg-user'] ?? getenv('PGUSER');
$pgPass = $opts['pg-pass'] ?? getenv('PGPASSWORD');
$apply  = isset($opts['apply']);
$only   = isset($opts['tables']) ? array_filter(array_map('trim', explode(',', (string) $opts['tables']))) : [];

if (!$pgUser || !$pgPass) { fwrite(STDERR, "缺少 PG 凭据：--pg-user= --pg-pass= （或 PGUSER/PGPASSWORD）\n"); exit(2); }
if (!is_file($sqliteFile)) { fwrite(STDERR, "SQLite 库不存在: {$sqliteFile}\n"); exit(2); }

require_once $root . '/core/Dialect.php';

try {
    $sl = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pg = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}", $pgUser, $pgPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
} catch (Throwable $e) {
    fwrite(STDERR, "连接失败: " . $e->getMessage() . "\n");
    exit(2);
}

/* ── 读取 SQLite 结构 ── */
$slTables = $sl->query("select name, sql from sqlite_master where type='table' and name not like 'sqlite_%' order by 1")
               ->fetchAll(PDO::FETCH_ASSOC);
$pgTables = $pg->query("select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE'")
               ->fetchAll(PDO::FETCH_COLUMN);
$pgSet = array_flip($pgTables);

$planCreate = [];   // 待建表
$planAddCol = [];   // 待补列
$unsupported = [];  // 无法自动翻译（FTS 虚拟表等）——需 PG 原生实现，不算失败
$failed = [];       // 代码层缺陷导致翻译失败
$skipped = [];      // 已齐或不在范围
$virtualTables = []; // SQLite 虚拟表名（其影子表不往 PG 建）

foreach ($slTables as $t) {
    if (stripos(trim((string) $t['sql']), 'CREATE VIRTUAL TABLE') === 0) { $virtualTables[] = $t['name']; }
}

foreach ($slTables as $t) {
    $name = $t['name'];
    if ($only && !in_array($name, $only, true)) { continue; }
    $ddl = trim((string) $t['sql']);

    /* FTS 虚拟表与它的影子表：PG 不能照搬，单列 unsupported */
    if (stripos($ddl, 'CREATE VIRTUAL TABLE') === 0) {
        $unsupported[] = [$name, 'FTS 虚拟表（PG 需 pg_trgm/GIN 原生实现，不可自动翻译）'];
        continue;
    }
    foreach ($virtualTables as $vt) {
        if (strpos($name, $vt . '_') === 0) {
            $unsupported[] = [$name, 'FTS 影子表（随 ' . $vt . ' 自动生成，不建）'];
            continue 2;
        }
    }

    if (!isset($pgSet[$name])) {
        if ($ddl === '') { $failed[] = [$name, 'SQLite 未保存 DDL（虚拟表/系统表）']; continue; }
        try {
            $translated = Dialect::ddlToPg($ddl);
            $planCreate[$name] = $translated;
        } catch (Throwable $e) {
            $failed[] = [$name, $e->getMessage()];
        }
        continue;
    }

    /* 已存在：比列，缺列则补（只加不改） */
    $slCols = $sl->query("select name, type, \"notnull\", dflt_value from pragma_table_info('" . str_replace("'", "''", $name) . "')")
                 ->fetchAll(PDO::FETCH_ASSOC);
    $st = $pg->prepare("select column_name from information_schema.columns where table_schema='public' and table_name=?");
    $st->execute([$name]);
    $pgCols = array_flip($st->fetchAll(PDO::FETCH_COLUMN));

    $adds = [];
    foreach ($slCols as $c) {
        if (isset($pgCols[$c['name']])) { continue; }
        $type = sg_type_to_pg((string) $c['type']);
        $def  = '';
        $dv = $c['dflt_value'];
        if ($dv !== null && $dv !== '') {
            $dv = trim((string) $dv);
            if (preg_match("/^'(.*)'$/s", $dv, $m)) {
                $def = " DEFAULT '" . str_replace("'", "''", $m[1]) . "'";
            } elseif (preg_match('/^-?\d+(\.\d+)?$/', $dv)) {
                $def = ' DEFAULT ' . $dv;
            } elseif (preg_match('/CURRENT_TIMESTAMP/i', $dv)) {
                $def = " DEFAULT to_char(CURRENT_TIMESTAMP,'YYYY-MM-DD HH24:MI:SS')";
            }
        }
        $nn = ((int) $c['notnull'] === 1 && $def !== '') ? ' NOT NULL' : '';
        $adds[] = 'ALTER TABLE ' . Dialect::qi($name) . ' ADD COLUMN ' . Dialect::qi($c['name']) . ' ' . $type . $def . $nn;
    }
    if ($adds) { $planAddCol[$name] = $adds; }
    else { $skipped[] = $name; }
}

/** SQLite 类型 → PG 类型（服从服务器既有口径：时间为 TEXT、浮点为 DOUBLE PRECISION） */
function sg_type_to_pg(string $t): string
{
    $t = strtolower(trim($t));
    if ($t === '') { return 'TEXT'; }
    if (str_contains($t, 'int')) { return 'BIGINT'; }
    if (str_contains($t, 'datetime') || str_contains($t, 'timestamp') || str_contains($t, 'date')) { return 'TEXT'; }
    if (str_contains($t, 'real') || str_contains($t, 'float') || str_contains($t, 'double')) { return 'DOUBLE PRECISION'; }
    if (str_contains($t, 'numeric') || str_contains($t, 'decimal')) { return 'NUMERIC'; }
    if (str_contains($t, 'blob')) { return 'BYTEA'; }
    if (preg_match('/varchar\s*\((\d+)\)/', $t, $m)) { return 'VARCHAR(' . $m[1] . ')'; }
    return 'TEXT';
}

/* ── 输出计划 ── */
echo "── schema_sync" . ($apply ? '（APPLY 模式）' : '（dry-run，不写库）') . " ──\n";
echo "SQLite: {$sqliteFile}\nPG    : {$pgHost}:{$pgPort}/{$pgDb}\n";
printf("SQLite 表 %d / PG 表 %d\n", count($slTables), count($pgTables));
printf("待建表 %d / 待补列 %d / 已齐 %d / 不可自动翻译 %d / 翻译失败 %d\n",
    count($planCreate), count($planAddCol), count($skipped), count($unsupported), count($failed));

foreach ($planCreate as $name => $ddl) {
    echo "\n[CREATE] {$name}\n";
    echo preg_replace('/^/m', '    ', substr($ddl, 0, 400)) . (strlen($ddl) > 400 ? "\n    ..." : '') . "\n";
}
foreach ($planAddCol as $name => $adds) {
    echo "\n[ALTER] {$name}  (+" . count($adds) . " 列)\n";
    foreach ($adds as $a) { echo "    {$a}\n"; }
}
foreach ($failed as $f) { echo "\n[FAIL] {$f[0]}: {$f[1]}\n"; }
foreach ($unsupported as $u) { echo "\n[SKIP-FTS] {$u[0]}: {$u[1]}\n"; }

if (isset($opts['json'])) {
    file_put_contents((string) $opts['json'], json_encode([
        'sqlite' => $sqliteFile, 'pg' => "{$pgHost}:{$pgPort}/{$pgDb}",
        'create' => array_keys($planCreate), 'add_col' => array_keys($planAddCol),
        'failed' => $failed, 'at' => date('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "\n计划已写入: {$opts['json']}\n";
}

if (!$apply) { echo "\n未写库。确认无误后加 --apply 执行。\n"; exit($failed ? 1 : 0); }

/* ── 执行（单事务） ── */
$ok = 0;
try {
    $pg->beginTransaction();
    foreach ($planCreate as $name => $ddl) {
        try {
            $pg->exec($ddl);
            $ok++;
            echo "  ✔ CREATE {$name}\n";
        } catch (Throwable $e) {
            throw new RuntimeException("CREATE {$name} 失败: " . $e->getMessage());
        }
    }
    foreach ($planAddCol as $name => $adds) {
        foreach ($adds as $a) {
            try {
                $pg->exec($a);
                echo "  ✔ {$a}\n";
            } catch (Throwable $e) {
                throw new RuntimeException("ALTER {$name} 失败: " . $e->getMessage());
            }
        }
    }
    $pg->commit();
    echo "\n✅ 已提交：建表 {$ok} 张，补列 " . array_sum(array_map('count', $planAddCol)) . " 个\n";
} catch (Throwable $e) {
    if ($pg->inTransaction()) { $pg->rollBack(); }
    echo "\n❌ 已整体回滚（未留半成品）: " . $e->getMessage() . "\n";
    exit(1);
}

exit($failed ? 1 : 0);
