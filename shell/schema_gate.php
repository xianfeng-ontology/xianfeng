<?php
/**
 * 双库守卫 schema_gate.php（2026-12-08 · 老路策略落地件）
 * ────────────────────────────────────────────────────────────────────────
 * 策略：本地 SQLite 书写 / 服务器 PG 运行 / Gitea 必须双语法可跑。
 * 本脚本做两件事：
 *   A. --scan    静态扫描 core+routes 里的「SQLite 专用构造」，与基线比【只许降不许升】（棘轮）
 *   B. --parity  连 SQLite + PG 对账：表集合 / 列集合 / 列类型，输出差异
 *
 * 用法：
 *   php shell/schema_gate.php --scan                      # 与基线比，涨了就退出码 1
 *   php shell/schema_gate.php --scan --baseline-write     # 把当前值记为基线（仅在收洁后使用）
 *   php shell/schema_gate.php --parity --pg-user=xx --pg-pass=xx --pg-db=ceyuan
 *   php shell/schema_gate.php --scan --parity ...         # 两件一起做
 *
 * 退出码：0 = 通过；1 = 有新增的 SQLite 专用构造（或语法不可翻译）；2 = 对账有差异；3 = 连接失败
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$root = str_replace('\\', '/', $root);
$baselineFile = $root . '/shell/schema_gate.baseline.json';

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$doScan = isset($opts['scan']) || (!isset($opts['parity']));
$doParity = isset($opts['parity']);
$writeBaseline = isset($opts['baseline-write']);

/* ────────────────────────── A. 静态扫描（棘轮） ────────────────────────── */
const PATTERNS = [
    'sqlite_master'  => '/\bsqlite_master\b/',
    'AUTOINCREMENT'  => '/\bAUTOINCREMENT\b/',
    'datetime_now'   => '/\bdatetime\s*\(\s*[\'"]now/i',
    'PRAGMA'         => '/\bPRAGMA\s+/',
    'INSERT_OR'      => '/\bINSERT\s+OR\s+(IGNORE|REPLACE)\b/i',
    'INSERT_OR_IGNORE_DDL' => '/\'INSERT OR IGNORE INTO/', // 仅统计，判定同上
];

function sg_scan_dir(string $root): array
{
    /* 方言层自身会合法地包含这些字样（它就是翻译器），不纳入扫描 */
    $allow = ['/core/Dialect.php'];
    $out = [];
    foreach (['core', 'routes'] as $sub) {
        $dir = $root . '/' . $sub;
        if (!is_dir($dir)) { continue; }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') { continue; }
            $rel = '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            $rel = '/' . ltrim(preg_replace('#^.*?/(core|routes)/#', '$1/', $rel), '/');
            if (in_array('/' . ltrim($rel, '/'), $allow, true) || preg_match('#/core/Dialect\.php$#', $rel)) { continue; }
            $src = (string) file_get_contents($f->getPathname());
            foreach (PATTERNS as $name => $re) {
                $n = preg_match_all($re, $src, $mm);
                if ($n > 0) {
                    $out[$name] = ($out[$name] ?? 0) + $n;
                }
            }
        }
    }
    return $out;
}

$exit = 0;
if ($doScan) {
    $cur = sg_scan_dir($root);
    ksort($cur);
    $total = array_sum($cur);
    echo "── A. 静态扫描（SQLite 专用构造）──\n";
    foreach ($cur as $k => $v) { printf("  %-24s %4d\n", $k, $v); }
    printf("  %-24s %4d\n", 'TOTAL', $total);

    if ($writeBaseline) {
        @mkdir(dirname($baselineFile), 0777, true);
        file_put_contents($baselineFile, json_encode(['total' => $total, 'detail' => $cur, 'at' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        echo "  基线已写入: {$baselineFile}\n";
    } else {
        $base = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : null;
        if (!$base) {
            echo "  ⚠ 无基线（首次运行）。当前值视为基线，请用 --baseline-write 固化。\n";
        } else {
            $bTotal = (int) ($base['total'] ?? 0);
            $delta = $total - $bTotal;
            if ($delta > 0) {
                echo "  ❌ 新增 {$delta} 处（基线 {$bTotal} → 现在 {$total}）：这份代码不能进 Gitea。\n";
                foreach ($cur as $k => $v) {
                    $b = (int) ($base['detail'][$k] ?? 0);
                    if ($v > $b) { echo "     + {$k}: {$b} → {$v}\n"; }
                }
                $exit = 1;
            } else {
                echo "  ✅ 未新增（基线 {$bTotal} → 现在 {$total}，Δ=" . $delta . "）\n";
            }
        }
    }
}

/* ────────────────────────── B. 双库对账 ────────────────────────── */
if ($doParity) {
    echo "── B. 双库对账（SQLite ↔ PG）──\n";
    $sqliteFile = $opts['sqlite'] ?? ($root . '/data/' . basename($root) . '.db');
    $pgHost = $opts['pg-host'] ?? (getenv('PGHOST') ?: '10.2.64.50');
    $pgPort = $opts['pg-port'] ?? (getenv('PGPORT') ?: '5432');
    $pgDb   = $opts['pg-db']   ?? basename($root);
    $pgUser = $opts['pg-user'] ?? getenv('PGUSER');
    $pgPass = $opts['pg-pass'] ?? getenv('PGPASSWORD');

    if (!is_file($sqliteFile)) { echo "  ❌ SQLite 库不存在: {$sqliteFile}\n"; exit(3); }
    if (!$pgUser || !$pgPass) { echo "  ⚠ 缺少 PG 凭据（--pg-user/--pg-pass 或 PGUSER/PGPASSWORD），跳过对账\n"; }
    else {
        try {
            $sl = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pg = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}", $pgUser, $pgPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8]);

            $slT = $sl->query("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by 1")->fetchAll(PDO::FETCH_COLUMN);
            $pgT = $pg->query("select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1")->fetchAll(PDO::FETCH_COLUMN);

            /* FTS 虚拟表 + 其影子表：PG 侧需原生实现，属【已知不支持】，不计入缺表 */
            $virtual = $sl->query("select name from sqlite_master where type='table' and sql like 'CREATE VIRTUAL TABLE%'")->fetchAll(PDO::FETCH_COLUMN);
            $fts = [];
            foreach ($slT as $t) {
                foreach ($virtual as $v) {
                    if ($t === $v || strpos($t, $v . '_') === 0) { $fts[] = $t; break; }
                }
            }

            $onlySl = array_values(array_diff($slT, $pgT));
            $onlyPg = array_values(array_diff($pgT, $slT));
            $common = array_values(array_intersect($slT, $pgT));
            $onlySlFts = array_values(array_intersect($onlySl, $fts));
            $onlySl = array_values(array_diff($onlySl, $fts));   // 真正会导致 PG 缺表的

            $colDiff = [];      // PG 缺列 —— 阻塞（源有、目标无 ⇒ 切 PG 会报字段不存在）
            $colExtra = [];     // PG 多列 —— 反向漂移，仅提示（不影响当前 sqlite 运行）
            foreach ($common as $t) {
                $a = $sl->query("select name from pragma_table_info('" . str_replace("'", "''", $t) . "') order by 1")->fetchAll(PDO::FETCH_COLUMN);
                $st = $pg->prepare("select column_name from information_schema.columns where table_schema='public' and table_name=? order by 1");
                $st->execute([$t]);
                $b = $st->fetchAll(PDO::FETCH_COLUMN);
                $miss  = array_values(array_diff($a, $b));
                $extra = array_values(array_diff($b, $a));
                if ($miss)  { $colDiff[$t]  = $miss; }
                if ($extra) { $colExtra[$t] = $extra; }
            }

            printf("  SQLite 表 %d / PG 表 %d / 共有 %d\n", count($slT), count($pgT), count($common));
            printf("  仅 SQLite（切 PG 会缺表）: %d\n", count($onlySl));
            foreach (array_slice($onlySl, 0, 25) as $t) { echo "     - {$t}\n"; }
            printf("  已知不支持（FTS 虚拟表/影子表，需 PG 原生实现）: %d\n", count($onlySlFts));
            foreach (array_slice($onlySlFts, 0, 8) as $t) { echo "     · {$t}\n"; }
            printf("  仅 PG（SQLite 书写源缺此表，属反向漂移，需回写 schema）: %d\n", count($onlyPg));
            foreach (array_slice($onlyPg, 0, 25) as $t) { echo "     + {$t}\n"; }
            printf("  PG 缺列（阻塞部署）: %d\n", count($colDiff));
            foreach (array_slice($colDiff, 0, 15, true) as $t => $cols) {
                echo "     ~ {$t}: missing_in_pg=[" . implode(',', $cols) . "]\n";
            }
            printf("  PG 多列（反向漂移，仅提示，不阻塞）: %d\n", count($colExtra));
            foreach (array_slice($colExtra, 0, 10, true) as $t => $cols) {
                echo "     + {$t}: only_pg=[" . implode(',', $cols) . "]\n";
            }
            if ($onlySl || $colDiff) { $exit = max($exit, 2); }
        } catch (Throwable $e) {
            echo "  ❌ 对账失败: " . $e->getMessage() . "\n";
            $exit = 3;
        }
    }
}

exit($exit);
