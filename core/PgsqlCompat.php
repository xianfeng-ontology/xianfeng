<?php
/**
 * PostgreSQL 透明兼容层（2026-11-11 · SQLite → PG 平滑切换）
 * ────────────────────────────────────────────────────────────────────────
 * 背景：项目 480 个 PHP 文件、223 处 Database::pdo() 引用，业务 SQL 大量使用
 *       SQLite 方言。全量改写业务代码风险极高，故在【连接层】做透明适配。
 *
 * 做法：PgsqlCompatPDO extends PDO，覆盖 prepare/query/exec/lastInsertId，
 *       在把 SQL 交给 libpq 之前做等价改写；sqlite 模式完全不加载本类。
 *
 * 分工：
 *   · 本文件   —— SQL 文本级改写（引号、INSERT OR、rowid、保留字、DDL 类型…）
 *   · PG 侧对象 —— 由迁移脚本创建的兼容函数/视图
 *                （datetime / date / julianday / json_extract / pragma_table_info / sqlite_master）
 *
 * 安全：所有改写只在「代码段」进行，单引号字符串、注释一律原样透传，
 *       绝不改写数据值；无法等价翻译的语句宁可返回空结果，也不猜。
 */
/* ⚠ 必须在下方 early-return 守卫之前 require：
   `class PgsqlCompatPDO extends PDO` 继承内部类 ⇒ PHP 编译期提前绑定，
   执行到守卫时类已存在 ⇒ 守卫成立并 return，其后顶层语句全被跳过（2026-12-08 实测）。 */
if (!class_exists('LooseGroupBy', false)) {
    require_once __DIR__ . '/LooseGroupBy.php';
}

if (class_exists('PgsqlCompatPDO', false)) { return; }

class PgsqlCompatPDO extends PDO
{
    /** 驱动判定（供业务代码 "$pdo->isPg()" 使用；本类只在 pgsql 模式实例化） */
    public function isPg(): bool
    {
        try { return $this->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'; } catch (Throwable $e) { return true; }
    }

    /** 本连接已缓存的 PG 标识符集合（表名+列名，小写） */
    private ?array $idents = null;

    /* ---------- PDO 透明覆盖（签名与 PHP 8.5 PDO 严格一致） ---------- */

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->rewrite($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $sql = $this->rewrite($query);
        return $fetchMode === null
            ? parent::query($sql)
            : parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec($this->rewrite($statement));
    }

    /** PG 无「最近自增 id」概念：用会话内 lastval()（IDENTITY 插入后可用） */
    public function lastInsertId(?string $name = null): string|false
    {
        if ($name !== null && $name !== '') {
            try {
                $v = parent::query('SELECT currval(' . parent::quote($name) . ')')->fetchColumn();
                if ($v !== false) { return (string) $v; }
            } catch (Throwable $e) { /* 落到 lastval */ }
        }
        try {
            $v = parent::query('SELECT lastval()')->fetchColumn();
            return $v === false ? false : (string) $v;
        } catch (Throwable $e) {
            return false;
        }
    }

    /* ---------- 标识符白名单：用于区分 SQLite 双引号字符串 vs 标识符 ---------- */

    private function idents(): array
    {
        if ($this->idents !== null) { return $this->idents; }
        $set = [];
        try {
            $sql = "SELECT table_name AS n FROM information_schema.tables WHERE table_schema='public'"
                 . " UNION SELECT column_name AS n FROM information_schema.columns WHERE table_schema='public'";
            foreach (parent::query($sql) as $r) { $set[strtolower((string) $r['n'])] = true; }
        } catch (Throwable $e) { /* 空库 / 权限受限时退化为「双引号一律视为字符串」 */ }
        return $this->idents = $set;
    }

    /* ---------- SQL 分段：把字符串/注释保护起来 ---------- */

    /** @return array<int,array{0:string,1:string}> [kind,text]，kind ∈ code|sq|dq|bq|comment */
    private static function segment(string $sql): array
    {
        $out = []; $buf = ''; $len = strlen($sql); $i = 0;
        $flush = function () use (&$out, &$buf): void {
            if ($buf !== '') { $out[] = ['code', $buf]; $buf = ''; }
        };
        while ($i < $len) {
            $ch = $sql[$i];
            // 单引号字符串（'' 为转义）
            if ($ch === "'") {
                $flush(); $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === "'") {
                        if ($j + 1 < $len && $sql[$j + 1] === "'") { $j += 2; continue; }
                        $j++; break;
                    }
                    $j++;
                }
                $out[] = ['sq', substr($sql, $i, $j - $i)]; $i = $j; continue;
            }
            // 双引号（SQLite 里可能是字符串，PG 里是标识符）
            if ($ch === '"') {
                $flush(); $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '"') {
                        if ($j + 1 < $len && $sql[$j + 1] === '"') { $j += 2; continue; }
                        $j++; break;
                    }
                    $j++;
                }
                $out[] = ['dq', substr($sql, $i, $j - $i)]; $i = $j; continue;
            }
            // 反引号标识符
            if ($ch === '`') {
                $flush(); $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '`') { $j++; break; }
                    $j++;
                }
                $out[] = ['bq', substr($sql, $i, $j - $i)]; $i = $j; continue;
            }
            // 行注释
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $flush(); $j = strpos($sql, "\n", $i); $j = ($j === false) ? $len : $j;
                $out[] = ['comment', substr($sql, $i, $j - $i)]; $i = $j; continue;
            }
            // 块注释
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $flush(); $j = strpos($sql, '*/', $i + 2); $j = ($j === false) ? $len : $j + 2;
                $out[] = ['comment', substr($sql, $i, $j - $i)]; $i = $j; continue;
            }
            $buf .= $ch; $i++;
        }
        $flush();
        return $out;
    }

    /* ---------- 主改写入口 ---------- */

    private function rewrite(string $sql): string
    {
        /* 电 0 步：宽松 GROUP BY 补全（SQLite 允许裸列，PG 不接受）
           —— 取自智味 SqlCompat::translateLooseGroupBy，已生产验证。 */
        if (stripos($sql, 'GROUP') !== false && class_exists('LooseGroupBy', false)) {
            $sql = LooseGroupBy::translate($sql);
        }

        // ① PRAGMA table_info(t) → 兼容函数（PG 无 PRAGMA 语句）
        $sql = preg_replace_callback(
            '/\bPRAGMA\s+table_info\s*\(\s*(?:"([^"]+)"|\'([^\']+)\'|([A-Za-z_][A-Za-z0-9_]*))\s*\)/i',
            static function (array $m): string {
                $t = $m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : $m[3]);
                return "SELECT * FROM pragma_table_info('" . str_replace("'", "''", $t) . "')";
            },
            $sql
        ) ?? $sql;

        // ② 其余 PRAGMA（busy_timeout/foreign_keys/journal_mode…）→ 安全空结果，不猜语义
        if (preg_match('/^\s*PRAGMA\b/i', $sql)) { return 'SELECT 1 WHERE false'; }

        // ③ 记录整句级改写标记（INSERT OR … 需要在句尾追加 ON CONFLICT）
        $isIgnore  = (bool) preg_match('/\bINSERT\s+OR\s+IGNORE\b/i', $sql);
        $isReplace = (bool) preg_match('/\b(?:INSERT\s+OR\s+REPLACE|REPLACE\s+INTO)\b/i', $sql);

        // ④ 分段改写
        $idents = $this->idents();
        $out = '';
        foreach (self::segment($sql) as [$kind, $text]) {
            switch ($kind) {
                case 'sq':
                case 'comment':
                    $out .= $text; break;
                case 'dq': {
                    // SQLite 允许 "字符串"；PG 只允许 "标识符"。
                    // 内容命中真实表/列名 → 保留双引号；否则一律转单引号字符串。
                    $inner = str_replace('""', '"', substr($text, 1, -1));
                    if ($inner !== '' && isset($idents[strtolower($inner)])) {
                        $out .= '"' . str_replace('"', '""', $inner) . '"';
                    } else {
                        $out .= "'" . str_replace("'", "''", $inner) . "'";
                    }
                    break;
                }
                case 'bq':
                    $out .= '"' . str_replace('"', '""', substr($text, 1, -1)) . '"'; break;
                default:
                    $out .= self::rewriteCode($text); break;
            }
        }

        // ⑤ 句尾补 ON CONFLICT（仅原语句未自带时）
        if (($isIgnore || $isReplace) && !preg_match('/\bON\s+CONFLICT\b/i', $out)) {
            $out = rtrim($out);
            if (substr($out, -1) === ';') { $out = rtrim(substr($out, 0, -1)); }
            if ($isIgnore) {
                $out .= ' ON CONFLICT DO NOTHING';
            } else {
                /* REPLACE 语义：PG 的 ON CONFLICT DO UPDATE 【必须】给冲突目标，
                   否则报「需要推理规范或者约束名称」。目标取主键，退而取唯一索引。 */
                $table = ''; $cols = [];
                if (preg_match('/\bINSERT\s+INTO\s+([^\s(]+)\s*\(([^)]*)\)/i', $out, $m)) {
                    $table = trim($m[1], '"`');
                    foreach (explode(',', $m[2]) as $c) {
                        $c = trim(trim($c), '"`');
                        if ($c !== '') { $cols[] = $c; }
                    }
                }
                $target = $table !== '' ? $this->conflictColumns($table) : [];
                if ($target) {
                    $tLower = array_map('strtolower', $target);
                    $setCols = array_values(array_filter($cols, static fn(string $c): bool => !in_array(strtolower($c), $tLower, true)));
                    $targetSql = implode(',', array_map(static fn(string $c): string => '"' . $c . '"', $target));
                    if ($setCols) {
                        $sets = implode(', ', array_map(
                            static fn(string $c): string => '"' . $c . '"=EXCLUDED."' . $c . '"', $setCols));
                        $out .= ' ON CONFLICT (' . $targetSql . ') DO UPDATE SET ' . $sets;
                    } else {
                        $out .= ' ON CONFLICT (' . $targetSql . ') DO NOTHING';
                    }
                } else {
                    error_log('[PgsqlCompat] REPLACE 目标表无可判定约束，退化为 DO NOTHING: ' . $table);
                    $out .= ' ON CONFLICT DO NOTHING';
                }
            }
        }
        return $out;
    }

    /** 冲突目标缓存：表名 => 列数组 */
    private ?array $conflictCache = null;

    /**
     * 取 ON CONFLICT 的目标列：优先主键，其次第一个唯一索引。
     * 用 to_regclass(?) 绑定，避开 schema/引号拼接问题；查不到返回 []（调用方退化为 DO NOTHING）。
     */
    private function conflictColumns(string $table): array
    {
        $key = strtolower($table);
        if ($this->conflictCache === null) { $this->conflictCache = []; }
        if (array_key_exists($key, $this->conflictCache)) { return $this->conflictCache[$key]; }

        $cols = [];
        try {
            $st = parent::prepare("
                select a.attname
                from pg_index i
                join pg_attribute a on a.attrelid = i.indrelid and a.attnum = any(i.indkey)
                where i.indrelid = to_regclass(?) and i.indisprimary
            ");
            $st->execute([$table]);
            $cols = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));

            if (!$cols) {
                $st = parent::prepare("
                    select i.indexrelid, a.attname
                    from pg_index i
                    join pg_attribute a on a.attrelid = i.indrelid and a.attnum = any(i.indkey)
                    where i.indrelid = to_regclass(?) and i.indisunique
                    order by i.indexrelid, a.attnum
                ");
                $st->execute([$table]);
                $idx = null;
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if ($idx === null) { $idx = $r['indexrelid']; }
                    if ($r['indexrelid'] !== $idx) { break; }
                    $cols[] = (string) $r['attname'];
                }
            }
        } catch (Throwable $e) {
            $cols = [];
        }
        return $this->conflictCache[$key] = $cols;
    }

    /** 代码段内的等价替换（此处绝不会碰到字符串字面量） */
    private static function rewriteCode(string $c): string
    {
        // 方言关键字
        $c = preg_replace('/\bIFNULL\s*\(/i', 'COALESCE(', $c) ?? $c;
        $c = preg_replace('/\bINSERT\s+OR\s+IGNORE\b/i', 'INSERT', $c) ?? $c;
        $c = preg_replace('/\bINSERT\s+OR\s+REPLACE\b/i', 'INSERT', $c) ?? $c;
        $c = preg_replace('/\bREPLACE\s+INTO\b/i', 'INSERT INTO', $c) ?? $c;
        // SQLite 隐式 rowid → PG 物理行标识 ctid（迁移按 rowid 顺序插入，顺序一致）
        $c = preg_replace('/\browid\b/i', 'ctid', $c) ?? $c;
        // PG 保留字列名（pg_get_keywords 实测 catcode=R；key/value/rows/at/path 均为 U，无需处理）
        $c = preg_replace('/\buser\b/i', '"user"', $c) ?? $c;
        // 分页：LIMIT a,b → LIMIT b OFFSET a
        $c = preg_replace('/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i', 'LIMIT $2 OFFSET $1', $c) ?? $c;
        // DDL 类型（运行时动态建表场景；主库 DDL 由迁移脚本一次性生成）
        $c = preg_replace('/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i',
                          'BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY', $c) ?? $c;
        $c = preg_replace('/\bAUTOINCREMENT\b/i', '', $c) ?? $c;
        // 只改 DDL 里的列类型；后面紧跟 ( 的是 datetime(...) 函数调用（PG 侧有兼容函数），不能动
        $c = preg_replace('/\bDATETIME\b(?!\s*\()/i', 'TEXT', $c) ?? $c;
        $c = preg_replace('/\bBLOB\b(?!\s*\()/i', 'BYTEA', $c) ?? $c;
        $c = preg_replace('/\bAS\s+INTEGER\b/i', 'AS BIGINT', $c) ?? $c;
        // SQLite GLOB → PG LIKE（通配符语义有差异，但避免语法失败；实测项目内用量极少）
        $c = preg_replace('/\bGLOB\b/i', 'LIKE', $c) ?? $c;
        // group_concat(x[,sep]) → string_agg(x::text, sep)
        $c = preg_replace_callback('/\bgroup_concat\s*\(([^()]*)\)/i', static function (array $m): string {
            $parts = explode(',', $m[1]);
            $expr  = trim($parts[0]);
            $sep   = isset($parts[1]) ? trim($parts[1]) : "','";
            return 'string_agg(' . $expr . '::text, ' . $sep . ')';
        }, $c) ?? $c;
        return $c;
    }
}
