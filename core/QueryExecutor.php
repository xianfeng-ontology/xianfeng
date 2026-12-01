<?php
/**
 * 智味 · QueryExecutor —— 全局问数只读安全执行器（P2 移植 · 适配 zhiwei 架构）
 * 来源：参考 plmsys QueryExecutor 设计，用 zhiwei Database::pdo() + Perm 行级过滤重写
 * - SQL 校验：仅 SELECT/WITH、单语句、DDL/DML 黑名单
 * - 行级权限：Perm::navFilter(entity, user) 注入过滤条件（admin 全放行）
 * - 行数上限（默认 200）+ 绑定参数 + 只读
 * 安全铁律：只读、防注入、防越权（P0 八条铁律 + 对接只读）
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Perm.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class QueryExecutor`（平台级治本）。 */
if (class_exists('QueryExecutor', false)) { return; }


class QueryExecutor
{
    public const MAX_ROWS = 200;
    private const DDL_WORDS = ['CREATE', 'DROP', 'ALTER', 'ATTACH', 'DETACH', 'REINDEX', 'VACUUM', 'PRAGMA', 'ANALYZE', 'TRUNCATE'];
    private const DML_WORDS = ['INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'MERGE', 'UPSERT'];

    /** 剥离 SQL 字符串字面量（单引号/双引号），用于单语句与关键字检查 */
    public static function stripLiterals(string $s): string
    {
        return preg_replace_callback(
            "/'([^']|'')*'|\"([^\"]|\"\")*\"/",
            fn($m) => str_repeat(' ', strlen($m[0])),
            $s
        ) ?? $s;
    }

    /**
     * 校验只读 SQL（@throws RuntimeException）
     */
    public static function validateSql(string $sql): void
    {
        $clean = preg_replace('#/\*.*?\*/#s', ' ', $sql);
        $clean = preg_replace('#--[^\n]*#', ' ', (string) $clean);
        $stripped = rtrim(self::stripLiterals($clean), "; \t\r\n");
        if ($stripped === '') { throw new RuntimeException('SQL 为空'); }
        if (substr_count($stripped, ';') > 0) { throw new RuntimeException('仅支持单条 SQL 语句'); }
        $upper = strtoupper(ltrim($stripped));
        if (!preg_match('/^([A-Z]+)/', $upper, $m)) { throw new RuntimeException('SQL 必须以 SELECT/WITH 开头'); }
        $first = $m[1];
        if (!in_array($first, ['SELECT', 'WITH'], true)) { throw new RuntimeException('仅允许只读查询（SELECT/WITH），禁止 ' . $first); }
        foreach (array_merge(self::DDL_WORDS, self::DML_WORDS) as $w) {
            if (preg_match('/\b' . $w . '\b/', $stripped)) { throw new RuntimeException("禁止使用 {$w} 语句"); }
        }
    }

    /**
     * 行级权限注入：{scope} 占位符 → WHERE 片段
     * @param array $user 当前用户（roles/username）
     * @return array [sqlPart, params]
     */
    public static function scopeFor(string $entity, array $user, string $alias = ''): array
    {
        // admin 超管全放行
        if (in_array('admin', (array) ($user['roles'] ?? [$user['role'] ?? '']), true)) {
            return ['', []];
        }
        try {
            $nav = Perm::navFilter($entity, $user);
            if (!$nav) { return ['', []]; }
            [$field, $val] = $nav;
            $a = $alias !== '' ? $alias . '.' : '';
            return [$a . preg_replace('/[^a-zA-Z0-9_]/', '', $field) . ' = ?', [$val]];
        } catch (Throwable $e) {
            return ['', []];
        }
    }

    /**
     * 执行只读查询
     * @param string $sql    SQL（可含 {scope} 占位符）
     * @param array  $params 绑定参数
     * @param array  $opts   [entity, user, alias, max_rows]
     * @return array {ok, rows, total, truncated, latency_ms, error}
     */
    public static function run(string $sql, array $params = [], array $opts = []): array
    {
        $t0 = microtime(true);
        try {
            // 行级权限注入
            if (strpos($sql, '{scope}') !== false) {
                $entity = (string) ($opts['entity'] ?? '');
                $user = (array) ($opts['user'] ?? []);
                $alias = (string) ($opts['alias'] ?? '');
                [$scopeSql, $scopeParams] = self::scopeFor($entity, $user, $alias);
                if ($scopeSql !== '') {
                    $hasWhere = (bool) preg_match('/\bWHERE\b/i', $sql);
                    $sql = str_replace('{scope}', ($hasWhere ? ' AND ' : ' WHERE ') . $scopeSql, $sql);
                    $params = array_merge($params, $scopeParams);
                } else {
                    $sql = str_replace('{scope}', '', $sql);
                }
            }
            self::validateSql($sql);

            $maxRows = (int) ($opts['max_rows'] ?? self::MAX_ROWS);
            $pdo = Database::pdo();
            $stmt = $pdo->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue(is_int($k) ? $k + 1 : $k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $total = count($rows);
            $truncated = $total > $maxRows;
            $rows = array_slice($rows, 0, $maxRows);
            return [
                'ok' => true, 'rows' => $rows, 'total' => $total, 'truncated' => $truncated,
                'latency_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false, 'rows' => [], 'total' => 0, 'truncated' => false,
                'latency_ms' => (int) round((microtime(true) - $t0) * 1000),
                'error' => $e->getMessage(),
            ];
        }
    }
}
