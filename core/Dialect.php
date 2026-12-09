<?php
/**
 * 双方言层 Dialect（2026-12-08 · 老路策略）
 * ────────────────────────────────────────────────────────────────────────
 * 策略原文：「本地只用 SQLite 测试；服务器 PG 正式 + SQLite 测试；
 *           Gitea 要满足 sqlite + pgsql 语法；建表/改表要同时更新两边。」
 *
 * 落地方式（单一书写源 + 翻译）：
 *   ① **SQLite 方言是唯一书写源** —— 开发照旧写 SQLite SQL，不写第二份 PG DDL。
 *   ② PG 由本类【翻译生成】—— 规则服从服务器既有 215 张表的口径：
 *        id            INTEGER PRIMARY KEY AUTOINCREMENT  →  BIGSERIAL PRIMARY KEY
 *        DATETIME                                         →  TEXT（服务器既有口径）
 *        REAL                                             →  DOUBLE PRECISION
 *        DEFAULT CURRENT_TIMESTAMP                        →  DEFAULT to_char(CURRENT_TIMESTAMP,'YYYY-MM-DD HH24:MI:SS')
 *        保留字列名（user 等）                            →  "user"
 *   ③ **翻译失败一律抛异常（fail-closed）** —— 禁静默降级成"看起来能跑"。
 *   ④ 未识别的 SQLite 专用构造会被 assertTranslatable() 拦下，逼开发者走本层。
 */
if (class_exists('Dialect', false)) { return; }

final class Dialect
{
    /** 运行时驱动名：优先用传入 PDO，避免依赖 DbConfig 是否已加载 */
    public static function driver(?PDO $pdo = null): string
    {
        try {
            $p = $pdo ?? Database::pdo();
            return strtolower((string) $p->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $e) {
            return 'sqlite';
        }
    }

    public static function isPg(?PDO $pdo = null): bool
    {
        return self::driver($pdo) === 'pgsql';
    }

    /** 当前时间表达式（SQL 片段，直接拼进语句） */
    public static function now(string $modifier = ''): string
    {
        if (self::isPg()) {
            $base = ($modifier === 'utc') ? "(CURRENT_TIMESTAMP AT TIME ZONE 'UTC')" : 'CURRENT_TIMESTAMP';
            return "to_char({$base}, 'YYYY-MM-DD HH24:MI:SS')";
        }
        return $modifier !== '' ? "datetime('now','{$modifier}')" : "datetime('now','localtime')";
    }

    /** 表是否存在（跨方言） */
    public static function tableExists(PDO $pdo, string $table): bool
    {
        if (self::isPg($pdo)) {
            $st = $pdo->prepare("select count(*) from information_schema.tables where table_schema='public' and table_name=?");
        } else {
            $st = $pdo->prepare("select count(*) from sqlite_master where type='table' and name=?");
        }
        $st->execute([$table]);
        return (int) $st->fetchColumn() > 0;
    }

    /** INSERT OR IGNORE 的跨方言写法（返回 SQL，参数按 $cols 顺序绑定） */
    public static function insertIgnore(string $table, array $cols): string
    {
        $q  = implode(',', array_map([self::class, 'qi'], $cols));
        $ph = implode(',', array_fill(0, count($cols), '?'));
        return self::isPg()
            ? "INSERT INTO {$table} ({$q}) VALUES ({$ph}) ON CONFLICT DO NOTHING"
            : "INSERT OR IGNORE INTO {$table} ({$q}) VALUES ({$ph})";
    }

    /** 标识符引用：PG 保留字必须加引号（SQLite 加双引号同样合法） */
    public static function qi(string $ident): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $ident)) {
            return $ident;
        }
        static $reserved = [
            'user', 'order', 'group', 'check', 'default', 'references', 'end', 'limit',
            'offset', 'primary', 'unique', 'table', 'column', 'select', 'from', 'where',
            'all', 'null', 'true', 'false', 'case', 'when', 'then', 'else', 'do', 'in',
            'is', 'not', 'and', 'or', 'as', 'by', 'to', 'desc', 'asc',
        ];
        return in_array(strtolower($ident), $reserved, true) ? '"' . $ident . '"' : $ident;
    }

    /**
     * SQLite DDL → PG DDL（仅翻译已知构造；未知构造抛异常）
     * 只用于【建表/改表】，不用于把任意查询语句整体翻译。
     */
    public static function ddlToPg(string $sqliteDdl): string
    {
        /* 🔒 第一道：原文里若有【无法翻译】的构造（函数调用/元数据查询），直接拒绝 */
        /* 🔒 第零道：把【可机械翻译】的时间默认值先归一——`DEFAULT datetime('now'[,localtime])`
           → DEFAULT CURRENT_TIMESTAMP；其余 datetime(...) 用法仍由第一道拒绝。 */
        $s = preg_replace(
            "/DEFAULT\\s*\\(?\\s*datetime\\s*\\(\\s*'now'\\s*(?:,\\s*'[^']*'\\s*)?\\)\\s*\\)?/i",
            'DEFAULT CURRENT_TIMESTAMP',
            $sqliteDdl
        );
        self::assertNoUntranslatable($s);
        $s = preg_replace('/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i', 'BIGSERIAL PRIMARY KEY', $s);
        /* DATETIME 只作【类型】替换，不能误伤 datetime('now') 函数调用 */
        $s = preg_replace('/\bDATETIME\b(?!\s*\()/i', 'TEXT', $s);
        $s = preg_replace('/\bREAL\b/i', 'DOUBLE PRECISION', $s);
        $s = preg_replace(
            "/DEFAULT\s+CURRENT_TIMESTAMP/i",
            "DEFAULT to_char(CURRENT_TIMESTAMP,'YYYY-MM-DD HH24:MI:SS')",
            $s
        );
        /* 保留字列名（行首 "user  TEXT" 形态）→ "user" TEXT */
        $s = preg_replace_callback(
            '/(?<=[(,\n])\s*([A-Za-z_][A-Za-z0-9_]*)\s+(TEXT|BIGINT|INTEGER|SMALLINT|DOUBLE PRECISION|VARCHAR\(\d+\))/i',
            function ($m) { return ' ' . self::qi($m[1]) . ' ' . $m[2]; },
            $s
        );
        /* 🔒 第二道：译文里若仍残留 SQLite 专用构造 ⇒ 规则漏了，fail-closed */
        self::assertNoResidual($s);
        return $s;
    }

    /** 第一道：原文含【不可机械翻译】的构造则拒绝 */
    private static function assertNoUntranslatable(string $sqliteSql): void
    {
        $bad = [
            '/\bdatetime\s*\(\s*[\'\"]now/i'       => "datetime('now') 时间函数",
            '/\bPRAGMA\b/i'                         => 'PRAGMA',
            '/\bsqlite_master\b/i'                  => 'sqlite_master',
            '/\bINSERT\s+OR\s+(IGNORE|REPLACE)\b/i' => 'INSERT OR IGNORE/REPLACE',
        ];
        foreach ($bad as $re => $name) {
            if (preg_match($re, $sqliteSql)) {
                throw new RuntimeException(
                    'Dialect: 该构造无法翻译到 PG [' . $name . ']；'
                    . '请改用 Dialect::now() / Dialect::insertIgnore() / Dialect::tableExists()'
                );
            }
        }
    }

    /** 第二道：译文不得残留任何 SQLite 专用构造 */
    private static function assertNoResidual(string $pgSql): void
    {
        $bad = [
            '/\bAUTOINCREMENT\b/i' => 'AUTOINCREMENT',
            '/\bdatetime\s*\(/i'  => 'datetime(',
            '/\bPRAGMA\b/i'        => 'PRAGMA',
            '/\bsqlite_master\b/i' => 'sqlite_master',
            '/\bINSERT\s+OR\s+/i'  => 'INSERT OR',
        ];
        foreach ($bad as $re => $name) {
            if (preg_match($re, $pgSql)) {
                throw new RuntimeException('Dialect: 翻译后仍残留 SQLite 构造 [' . $name . ']，规则需补全');
            }
        }
    }

    /** 按当前方言建表（幂等）；返回实际执行的 SQL，便于审计 */
    public static function createTable(PDO $pdo, string $sqliteDdl): string
    {
        $sql = self::isPg($pdo) ? self::ddlToPg($sqliteDdl) : $sqliteDdl;
        $pdo->exec($sql);
        return $sql;
    }
}
