<?php
/**
 * xianfeng SQLite -> PostgreSQL 迁移脚本
 * 用法：
 *   php -n -d extension_dir=D:/wnmp/php/ext \
 *       -d extension=php_pdo_sqlite.dll -d extension=php_pdo_pgsql.dll \
 *       shell/migrate_sqlite_to_pgsql.php [--dry] [--drop]
 *
 * --dry  只生成 DDL 预览不写库（安全，默认会提示确认）
 * --drop 先 DROP 目标库同名表（危险，默认关闭）
 *
 * 前提：PostgreSQL pg_hba.conf 已放行本机 IP（10.2.0.59）访问 xianfeng/xfadmin。
 * 迁移后 Web 层需把 config/Database.php 的 DSN 从 sqlite 切到 pgsql（另做）。
 */

$SQLITE = __DIR__ . '/../data/xianfeng.db';
$PG_DSN = 'pgsql:host=10.2.0.50;port=5432;dbname=xianfeng';
$PG_USER = getenv('XF_PG_USER') ?: 'xfadmin';
$PG_PASS = getenv('XF_PG_PASS') ?: ''; // 密码只走环境变量，禁止入库
if ($PG_PASS === '') { fwrite(STDERR, "请设置环境变量 XF_PG_PASS\n"); exit(1); }

$dry = in_array('--dry', $argv, true);
$drop = in_array('--drop', $argv, true);

function q(string $s): string { return '"' . str_replace('"', '""', $s) . '"'; }

/** SQLite 类型 -> PostgreSQL 类型 */
function pgType(string $t): string {
    $t = strtoupper(trim($t));
    if (preg_match('/^VARCHAR\s*\(\s*(\d+)\s*\)/', $t, $m)) return 'VARCHAR(' . $m[1] . ')';
    if (preg_match('/^DECIMAL\s*\(([^)]+)\)/', $t, $m)) return 'NUMERIC(' . $m[1] . ')';
    return match (true) {
        $t === 'INTEGER', $t === 'INT', $t === 'BIGINT', $t === 'TINYINT', $t === 'SMALLINT' => 'BIGINT',
        $t === 'REAL', $t === 'FLOAT', $t === 'DOUBLE' => 'DOUBLE PRECISION',
        $t === 'BLOB' => 'BYTEA',
        $t === 'DATETIME', $t === 'TIMESTAMP' => 'TIMESTAMP',
        $t === 'BOOLEAN' => 'BOOLEAN',
        $t === 'TEXT', $t === 'CLOB' => 'TEXT',
        default => 'TEXT', // 未知类型保守用 TEXT，不丢数据
    };
}

/** 把 SQLite schema 里的 DEFAULT 转成 pg 合法形式 */
function pgDefault(?string $d): string {
    if ($d === null || $d === '') return '';
    $d = trim($d);
    if (preg_match('/^CURRENT_TIMESTAMP$/i', $d)) return ' DEFAULT CURRENT_TIMESTAMP';
    if (preg_match('/^\(?\s*-?\d+(\.\d+)?\s*\)?$/', $d)) return ' DEFAULT ' . trim($d, '()');
    if (preg_match('/^NULL$/i', $d)) return '';
    if (preg_match("/^'(.*)'$/s", $d)) return ' DEFAULT ' . $d;
    return ''; // 复杂表达式丢弃默认值，保数据不丢
}

try {
    $src = new PDO('sqlite:' . $SQLITE);
    $src->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dst = new PDO($PG_DSN, $PG_USER, $PG_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dst->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    fwrite(STDERR, "连接失败: " . iconv('GBK', 'UTF-8//IGNORE', $e->getMessage()) . "\n");
    exit(1);
}

$tables = $src->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
              ->fetchAll(PDO::FETCH_COLUMN);

echo "源表数: " . count($tables) . "\n";
if ($dry) echo "[DRY RUN] 只预览，不写库\n";
elseif (!$drop) {
    echo "目标库将创建表（不 DROP 已有表）。如需先删表加 --drop。继续? [y/N]: ";
    $ans = trim(fgets(STDIN) ?: '');
    if (strtolower($ans) !== 'y') { echo "已取消\n"; exit(0); }
}

$dst->beginTransaction();
$okTables = 0; $totalRows = 0; $skipped = []; $warns = [];
foreach ($tables as $t) {
    $cols = $src->query('PRAGMA table_info(' . q($t) . ')')->fetchAll(PDO::FETCH_ASSOC);
    if (!$cols) { $skipped[] = "$t(no cols)"; continue; }

    $exists = $dst->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?");
    $exists->execute([$t]);
    if ($exists->fetchColumn()) {
        if ($drop) {
            $dst->exec('DROP TABLE IF EXISTS ' . q($t) . ' CASCADE');
        } else {
            $n = $dst->query('SELECT count(*) FROM ' . q($t))->fetchColumn();
            echo "  SKIP $t (目标已存在 $n 行)\n";
            $skipped[] = "$t(exists)";
            continue;
        }
    }

    // 计算每列实际最大字节长度（SQLite 不强制 VARCHAR(n)，pg 强制；按实测扩列保数据）
    $maxLen = [];
    foreach ($src->query('SELECT * FROM ' . q($t))->fetchAll(PDO::FETCH_ASSOC) as $r) {
        foreach ($r as $k => $v) {
            if (is_string($v)) $maxLen[$k] = max($maxLen[$k] ?? 0, strlen($v));
        }
    }
    $defs = []; $pkCols = []; $colsByName = [];
    foreach ($cols as $c) {
        $colsByName[$c['name']] = $c;
        $col = $c['name'];
        $type = pgType((string) $c['type']);
        // VARCHAR(n) 若实测超出声明长度，自动扩到实测值（如 argon2 哈希 97 字符 vs 声明 64）
        if (preg_match('/^VARCHAR\((\d+)\)$/i', $type, $m) && ($maxLen[$col] ?? 0) > (int) $m[1]) {
            $type = 'VARCHAR(' . $maxLen[$col] . ')';
            $warns[] = "$t.$col 扩列 VARCHAR({$m[1]}→{$maxLen[$col]})";
        }
        $def = q($col) . ' ' . $type;
        if ((int) $c['notnull'] === 1) $def .= ' NOT NULL';
        $def .= pgDefault($c['dflt_value'] ?? null);
        $defs[] = $def;
        if ((int) $c['pk'] > 0) $pkCols[] = q($col);
    }
    if ($pkCols) $defs[] = 'PRIMARY KEY (' . implode(',', $pkCols) . ')';

    $ddl = 'CREATE TABLE ' . q($t) . ' (' . implode(', ', $defs) . ')';
    if ($dry) { echo "  $ddl\n"; continue; }

    // 每表用 SAVEPOINT：单表失败不影响其它表，避免整个事务进入 aborted 状态
    $sp = 'sp_' . preg_replace('/[^a-z0-9_]/i', '_', $t);
    $dst->exec('SAVEPOINT ' . $sp);
    try {
        $dst->exec($ddl);
        // 搬数据
        $rows = $src->query('SELECT * FROM ' . q($t))->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $names = array_keys($rows[0]);
            $colsSql = implode(',', array_map('q', $names));
            $ph = implode(',', array_fill(0, count($names), '?'));
            $ins = $dst->prepare('INSERT INTO ' . q($t) . " ($colsSql) VALUES ($ph)");
            foreach ($rows as $r) {
                $vals = [];
                foreach ($names as $n) {
                    $v = $r[$n];
                    $declType = strtoupper((string) ($colsByName[$n]['type'] ?? ''));
                    // 空串 DATETIME -> NULL
                    if ($v === '' && preg_match('/^(DATETIME|TIMESTAMP)/i', $declType)) $v = null;
                    // SQLite INTEGER 列混存日期/文本 -> BIGINT 列放 NULL（不阻断，记警告）
                    if ($v !== null && preg_match('/^(BIGINT|NUMERIC|DOUBLE)/', pgType($declType)) && !is_numeric($v)) {
                        if (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v)) $warns[] = "$t.$n(日期文本→NULL)";
                        $v = null;
                    }
                    $vals[] = $v;
                }
                $ins->execute($vals);
            }
            $totalRows += count($rows);
        }
        $dst->exec('RELEASE SAVEPOINT ' . $sp);
        $okTables++;
        echo "  OK $t (" . count($rows ?? []) . " 行)\n";
    } catch (Throwable $e) {
        $dst->exec('ROLLBACK TO SAVEPOINT ' . $sp);
        $dst->exec('RELEASE SAVEPOINT ' . $sp);
        $skipped[] = "$t(" . substr($e->getMessage(), 0, 60) . ")";
        echo "  FAIL $t: " . substr($e->getMessage(), 0, 100) . "\n";
    }
}

if ($dry) { $dst->rollBack(); echo "[DRY] 完成，未写库\n"; exit(0); }
$dst->commit();

echo "\n迁移完成: 成功 $okTables 表 / $totalRows 行；跳过 " . count($skipped) . " 表\n";
if ($skipped) echo "跳过明细:\n  " . implode("\n  ", array_slice($skipped, 0, 30)) . "\n";
if ($warns) echo "数据警告(" . count($warns) . "处，日期文本→NULL):\n  " . implode("\n  ", array_slice($warns, 0, 30)) . "\n";

// 行校验
echo "\n=== 行数校验（源 vs 目标）===\n";
$diff = 0;
foreach ($tables as $t) {
    if (in_array($t, array_map(fn($s) => explode('(', $s)[0], $skipped), true)) continue;
    $s = (int) $src->query('SELECT count(*) FROM ' . q($t))->fetchColumn();
    $d = (int) $dst->query('SELECT count(*) FROM ' . q($t))->fetchColumn();
    if ($s !== $d) { echo "  DIFF $t: src=$s dst=$d\n"; $diff++; }
}
echo $diff === 0 ? "  ✅ 所有已迁移表行数一致\n" : "  ⚠️ $diff 表行数不一致\n";
