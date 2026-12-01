<?php
/* ============================================================
 * 主子表独立建表服务（M3）
 * - validateTable：表名白名单（防注入）
 * - ensureTable：按子表列定义建表（不存在时），列类型推断
 * - readRows / replaceRows：读行 / 全量重写（DELETE + INSERT 事务）
 * 兼容：无 table 属性的 subtable 走老行为（data_json._subs 内嵌）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class SubTableService`（平台级治本）。 */
if (class_exists('SubTableService', false)) { return; }

class SubTableService
{
    /** 表名白名单：小写字母开头，仅 [a-z0-9_]，最长 32 */
    public static function validateTable(string $t): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/', $t) === 1;
    }

    /** 列类型推断：number→NUMERIC（SQLite 亲和：整数存整数、小数存小数），int→INTEGER，date/其余→TEXT */
    public static function columnType(string $type): string
    {
        $t = strtolower(trim($type));
        if ($t === 'number' || $t === 'float' || $t === 'price' || $t === 'amount') { return 'NUMERIC'; }
        if ($t === 'int' || $t === 'integer') { return 'INTEGER'; }
        return 'TEXT';
    }

    /** 建表（不存在）：id, parent_id, created_at + 用户列（列名白名单） */
    public static function ensureTable(string $table, array $columns): void
    {
        if (!self::validateTable($table)) { return; }
        $colDefs = ['id INTEGER PRIMARY KEY', 'parent_id INTEGER', 'created_at TEXT'];
        $seen = [];
        foreach ($columns as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name === '' || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) || isset($seen[$name])) { continue; }
            $seen[$name] = 1;
            $colDefs[] = self::quoteIdent($name) . ' ' . self::columnType((string) ($c['type'] ?? 'text'));
        }
        $sql = 'CREATE TABLE IF NOT EXISTS ' . self::quoteIdent($table) . ' (' . implode(', ', $colDefs) . ')';
        Database::pdo()->exec($sql);
    }

    /** 读行（主记录 id → 行数组） */
    public static function readRows(string $table, int $parentId): array
    {
        if (!self::validateTable($table)) { return []; }
        try {
            $st = Database::pdo()->prepare('SELECT * FROM ' . self::quoteIdent($table) . ' WHERE parent_id=? ORDER BY id');
            $st->execute([$parentId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return []; // 子表不存在（尚未建）→ 空
        }
    }

    /** 全量重写（DELETE 旧行 + INSERT 新行，事务） */
    public static function replaceRows(string $table, int $parentId, array $rows, array $columns): void
    {
        if (!self::validateTable($table)) { return; }
        $pdo = Database::pdo();
        $names = [];
        foreach ($columns as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name !== '' && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) { $names[] = $name; }
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM ' . self::quoteIdent($table) . ' WHERE parent_id=?')->execute([$parentId]);
            if ($names) {
                $place = implode(',', array_fill(0, count($names) + 1, '?'));
                $ins = $pdo->prepare('INSERT INTO ' . self::quoteIdent($table) . ' (parent_id, ' . implode(', ', array_map([self::class, 'quoteIdent'], $names)) . ') VALUES (' . $place . ')');
                foreach ($rows as $r) {
                    if (!is_array($r)) { continue; }
                    $vals = [$parentId];
                    foreach ($names as $nm) { $vals[] = (string) ($r[$nm] ?? ''); }
                    $ins->execute($vals);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
        }
    }

    private static function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }
}
