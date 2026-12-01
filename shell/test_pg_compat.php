<?php
/**
 * PG 方言兼容层自检（在 pgsql 模式下运行，使用临时表，不碰业务数据）
 * 用法：XF_DB_DRIVER=pgsql XF_PG_PASS=... php shell/test_pg_compat.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('cli only'); }
require __DIR__ . '/../core/Database.php';

$p = Database::pdo();
echo 'class=' . get_class($p) . "\n";
if (!($p instanceof PgCompatPDO)) { echo "⚠️ 当前非 pg 模式，跳过\n"; exit(0); }

$p->exec('CREATE TEMP TABLE _xf_compat_test (id bigserial PRIMARY KEY, name text, created_at timestamp, payload text)');

$st = $p->prepare("INSERT INTO _xf_compat_test (name,created_at,payload) VALUES (?,datetime('now'),?)");
$st->execute(['alpha', '{"title":"ok"}']);
echo 'lastInsertId=' . $p->lastInsertId() . "\n";

$st2 = $p->prepare('INSERT OR IGNORE INTO _xf_compat_test (id,name) VALUES (?,?)');
$st2->execute([1, 'dup']);
echo 'INSERT OR IGNORE rowCount=' . $st2->rowCount() . " (0=正确忽略)\n";

echo 'datetime=' . $p->query("SELECT datetime('now','localtime')")->fetchColumn() . "\n";
echo 'date=' . $p->query("SELECT date('now','+1 day')")->fetchColumn() . "\n";
echo 'julianday=' . $p->query("SELECT julianday('now')")->fetchColumn() . "\n";
echo 'json_extract=' . $p->query("SELECT json_extract(payload,'$.title') FROM _xf_compat_test LIMIT 1")->fetchColumn() . "\n";
echo 'group_concat=' . $p->query('SELECT GROUP_CONCAT(name) FROM _xf_compat_test')->fetchColumn() . "\n";
echo 'pragma_cols=' . $p->query('PRAGMA table_info(portal_users)')->rowCount() . "\n";
echo 'rows=' . $p->query('SELECT COUNT(*) FROM _xf_compat_test')->fetchColumn() . "\n";

$p->exec('DROP TABLE _xf_compat_test');
echo "✅ 兼容层自检完成\n";
