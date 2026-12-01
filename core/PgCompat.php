<?php
/**
 * PostgreSQL 方言兼容层（只在 XF_DB_DRIVER=pgsql 时启用）
 *
 * 设计原则：
 *  - SQLite 模式下本文件不被加载，现有行为一字不改；
 *  - 在 PDO 层统一改写 SQL，避免逐文件改几十处业务代码；
 *  - 改写失败不影响连接，只让 PG 报原始错误（便于排查）。
 *
 * 覆盖：
 *  - INSERT OR IGNORE  → ON CONFLICT DO NOTHING
 *  - INSERT OR REPLACE → ON CONFLICT DO NOTHING（仅 shell 升级脚本用到，语义降级需知悉）
 *  - PRAGMA table_info(t) → SELECT * FROM pragma_table_info('t')
 *  - datetime()/date()/julianday() → xf_datetime()/xf_date()/xf_julianday()
 *  - IFNULL() → COALESCE()
 *  - json_extract()/GROUP_CONCAT() 由 PG 侧同名函数/聚合实现（shell/pg_compat.sql）
 *  - lastInsertId() 依赖 shell/pg_prepare.php 建立的 id 序列
 */
if (class_exists('PgCompatPDO', false)) { return; }

final class PgCompat
{
    public static function qi(string $table): string
    {
        return '"' . str_replace('"', '""', $table) . '"';
    }

    /** SQL 方言改写（纯字符串处理，不解析语义） */
    public static function sql(string $sql): string
    {
        if ($sql === '') return $sql;

        // INSERT OR IGNORE / REPLACE → PG ON CONFLICT
        if (preg_match('/^\s*INSERT\s+OR\s+(IGNORE|REPLACE)\s+INTO\b/i', $sql, $m)) {
            $sql = preg_replace(
                '/^(\s*)INSERT\s+OR\s+(?:IGNORE|REPLACE)\s+INTO\b/i',
                '$1INSERT INTO',
                $sql,
                1
            );
            // 剥掉尾部空白/分号，把 ON CONFLICT 附在最后
            $tail = '';
            if (preg_match('/(\s*;?\s*)$/s', $sql, $tm) && strlen($tm[1]) > 0) {
                $tail = $tm[1];
                $sql = substr($sql, 0, -strlen($tm[1]));
            }
            $sql .= ' ON CONFLICT DO NOTHING' . $tail;
        }

        // PRAGMA table_info(x) → PG 兼容函数
        $sql = preg_replace(
            '/^\s*PRAGMA\s+table_info\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)\s*;?\s*$/i',
            "SELECT * FROM pragma_table_info('$1')",
            $sql
        );

        // SQLite 时间函数 → PG 兼容函数（先 datetime，避免被 date 规则误伤）
        $sql = preg_replace('/\bdatetime\s*\(/i', 'xf_datetime(', $sql);
        $sql = preg_replace('/\bjulianday\s*\(/i', 'xf_julianday(', $sql);
        $sql = preg_replace('/\bdate\s*\(/i', 'xf_date(', $sql);

        // SQLite 容忍函数参数里的双引号字符串（PG 会当成标识符）
        // 仅在这几个兼容函数的作用域内改成单引号，避免误伤真正的双引号标识符
        $sql = preg_replace_callback(
            '/\bxf_(?:datetime|date|julianday)\s*\(([^)]*)\)/i',
            static function (array $m): string {
                return preg_replace('/"([^"]*)"/', "'$1'", $m[0]);
            },
            $sql
        );

        // IFNULL → COALESCE
        $sql = preg_replace('/\bIFNULL\s*\(/i', 'COALESCE(', $sql);

        // SQLite 允许 HAVING 引用聚合别名；PG 不允许 → 还原成 COUNT(*)
        if (preg_match('/\bCOUNT\s*\(\s*\*\s*\)\s+(?:AS\s+)?(cnt|steps)\b/i', $sql, $hm)) {
            $alias = preg_quote($hm[1], '/');
            $sql = preg_replace('/\bHAVING\s+' . $alias . '\b/i', 'HAVING COUNT(*)', $sql);
        }

        return $sql;
    }
}

/** PDOStatement 子类：保留扩展点，当前不做拦截（SQL 已在 prepare 时改写） */
class PgCompatStatement extends PDOStatement
{
}

/** PDO 子类：统一改写 SQL + lastInsertId 兜底 */
class PgCompatPDO extends PDO
{
    private ?string $lastInsertTable = null;

    public function __construct(string $dsn, ?string $user = null, ?string $pass = null, array $options = [])
    {
        parent::__construct($dsn, $user, $pass, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PgCompatStatement::class]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = PgCompat::sql($query);
        $this->rememberInsertTable($sql);
        return parent::prepare($sql, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $sql = PgCompat::sql($query);
        $this->rememberInsertTable($sql);
        if ($fetchMode === null) return parent::query($sql);
        return parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $sql = PgCompat::sql($statement);
        $this->rememberInsertTable($sql);
        return parent::exec($sql);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        try {
            $v = parent::lastInsertId($name);
            if ($v !== false && $v !== '') return $v;
        } catch (Throwable $e) {
            // 本次会话未走过 nextval 时 lastval() 会报错 → 走兜底
        }
        if ($this->lastInsertTable !== null) {
            try {
                $v = $this->query('SELECT max("id") FROM ' . PgCompat::qi($this->lastInsertTable))->fetchColumn();
                return $v === null ? '0' : (string) $v;
            } catch (Throwable $e) {
                // 忽略，返回 0
            }
        }
        return '0';
    }

    private function rememberInsertTable(string $sql): void
    {
        if (preg_match('/^\s*INSERT\s+INTO\s+([A-Za-z_][A-Za-z0-9_]*)/i', $sql, $m)) {
            $this->lastInsertTable = $m[1];
        }
    }
}
