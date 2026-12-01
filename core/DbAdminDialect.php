<?php
/* 查询分析器 · 数据库方言适配层（2026-09-23 掘其用）
   ── 目的：**SQL 不写死方言** ⇒ 现在跑 SQLite，将来可平滑迁 PostgreSQL（老路硬要求）。
   ── 设计：所有"方言差异"集中在本文件；业务/UI 层只调接口，不拼方言。
   ── 差异清单（实测对照）：
      ① 标识符引号：SQLite `"` 与 MySQL `` ` `` 不同；PG 用 `"`
      ② 分页：SQLite/PG 均 `LIMIT n OFFSET m`（MySQL 也兼容）⇒ 统一即可
      ③ 表清单：SQLite `sqlite_master` ↔ PG `information_schema.tables`
      ④ 表结构：SQLite `PRAGMA table_info(t)` ↔ PG `information_schema.columns`
      ⑤ 计数：`SELECT COUNT(*) FROM t` 两者通用
      ⑥ 自增：SQLite `INTEGER PRIMARY KEY AUTOINCREMENT` ↔ PG `SERIAL/GENERATED`
   ── 用法：`DbAdminDialect::for($driver)` 取实现；**禁在别处写死 driver 判断**。 */

abstract class DbAdminDialect
{
    /** @return DbAdminDialect */
    public static function for(string $driver): DbAdminDialect
    {
        return strtolower($driver) === 'pgsql' ? new DbAdminPgsqlDialect() : new DbAdminSqliteDialect();
    }

    /** 标识符加引号（防注入·并处理大小写） */
    public function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }

    /** 值占位（统一 prepared statement） */
    public function placeholder(): string { return '?'; }

    /** 表清单 SQL（返回列名统一为 name / rows_hint） */
    abstract public function tablesSql(): string;

    /** 表结构 SQL（返回统一列：name / type / notnull / pk / dflt） */
    abstract public function schemaSql(string $table): string;

    /** 该表是否存在于系统表（用于安全校验·防任意表名） */
    abstract public function tableExistsSql(): string;

    /** 计数 SQL（统一） */
    public function countSql(string $quotedTable): string
    {
        return 'SELECT COUNT(*) AS c FROM ' . $quotedTable;
    }

    /** 分页预览 SQL（SQLite/PG 语法一致·统一实现） */
    public function previewSql(string $quotedTable, int $limit, int $offset): string
    {
        return 'SELECT * FROM ' . $quotedTable . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
    }

    /** driver 名 */
    abstract public function name(): string;

    /** 建立 PDO（按 ini 配置） */
    public function connect(array $cfg): PDO
    {
        throw new RuntimeException('未实现');
    }
}

/** SQLite 方言 */
class DbAdminSqliteDialect extends DbAdminDialect
{
    public function name(): string { return 'sqlite'; }

    public function tablesSql(): string
    {
        return "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
    }

    public function schemaSql(string $table): string
    {
        /* 用 PRAGMA（表名经白名单正则校验后拼接·见 DbAdmin::safeTable） */
        return 'PRAGMA table_info(' . $this->quoteIdent($table) . ')';
    }

    public function tableExistsSql(): string
    {
        return "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?";
    }

    public function connect(array $cfg): PDO
    {
        $path = (string) ($cfg['db_path'] ?? '');
        if ($path === '' || !is_file($path)) {
            throw new RuntimeException('SQLite 库文件不存在：' . $path);
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    }
}

/** PostgreSQL 方言（**迁移后路**·当前未启用但已实现，切 driver 即生效） */
class DbAdminPgsqlDialect extends DbAdminDialect
{
    public function name(): string { return 'pgsql'; }

    public function tablesSql(): string
    {
        return "SELECT table_name AS name FROM information_schema.tables WHERE table_schema='public' AND table_type='BASE TABLE' ORDER BY table_name";
    }

    public function schemaSql(string $table): string
    {
        /* PG 用 information_schema（表名走参数化 where，不拼串） */
        return "SELECT column_name AS name, data_type AS type, is_nullable AS notnull, column_default AS dflt, '' AS pk
                FROM information_schema.columns WHERE table_schema='public' AND table_name=?"
                . " ORDER BY ordinal_position";
    }

    public function tableExistsSql(): string
    {
        return "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public' AND table_name=?";
    }

    public function connect(array $cfg): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s',
            (string) ($cfg['host'] ?? '127.0.0.1'),
            (int) ($cfg['port'] ?? 5432),
            (string) ($cfg['dbname'] ?? '')
        );
        $pdo = new PDO($dsn, (string) ($cfg['user'] ?? ''), (string) ($cfg['pass'] ?? ''));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    }
}
