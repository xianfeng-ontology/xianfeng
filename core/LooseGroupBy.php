<?php
/**
 * SQLite「宽松 GROUP BY」→ PG 严格 GROUP BY 的兼容改写
 * ────────────────────────────────────────────────────────────────────────
 * 来源：智味 core/SqlCompat.php::translateLooseGroupBy（已在生产验证的实现），
 *       2026-12-08 抽为独立类，供四引擎共享（母本在策元，B.10.5）。
 *
 * 场景：SQLite 允许 `SELECT a, b FROM t GROUP BY a`（b 取任意行值）；
 *       PG 要求 b 出现在 GROUP BY 或聚合函数里，否则报错。
 * 策略：把未分组的裸列包成 MAX(expr) 并保留原别名 —— 行数不变，取确定值。
 * 边界：含 UNION / DISTINCT / 子查询 / 占位符 / 通配符时一律原样返回（不猜）。
 */
if (class_exists('LooseGroupBy', false)) { return; }

final class LooseGroupBy
{
    /** 对外入口：非 GROUP BY 语句原样返回 */
    public static function translate(string $sql): string
    {
        return self::translateLooseGroupBy($sql);
    }
    /**
     * SQLite 宽松 GROUP BY → PostgreSQL 合法写法。
     *
     * SQLite 允许 SELECT 中出现「既不在 GROUP BY、也不是聚合」的列（取组内
     * 任意一行），PostgreSQL 会抛 SQLSTATE[42803]。这里把这类列统一包成
     * MAX(expr) 并保留原别名：分组键与结果行数完全不变，只是把「任意值」
     * 变成确定值（同一分组键下这些列通常唯一，语义等价）。
     *
     * 仅改写能完整解析的最外层单条 SELECT；遇 UNION / DISTINCT / SELECT *
     * / 标量子查询 / CASE 表达式 / 解析不确定时原样返回，避免误伤复杂语句。
     */
    private static function translateLooseGroupBy(string $sql): string
    {
        if (!preg_match('/\bGROUP\s+BY\b/i', $sql)) return $sql;
        if (preg_match('/\bUNION\b/i', $sql)) return $sql;
        if (preg_match('/^\s*SELECT\s+DISTINCT\b/i', $sql)) return $sql;
        if (preg_match('/^\s*SELECT\b/i', $sql, $mSel, PREG_OFFSET_CAPTURE) !== 1) return $sql;
        $selectEnd = $mSel[0][1] + strlen($mSel[0][0]);

        // 只在括号深度 0 识别结构关键字，避免命中子查询里的 GROUP BY
        $map = self::sqlDepthMap($sql);
        $kw = [];
        if (preg_match_all('/\b(?:FROM|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|OFFSET)\b/i', $sql, $mKw, PREG_OFFSET_CAPTURE)) {
            foreach ($mKw[0] as $one) {
                $pos = $one[1];
                if (!isset($map[$pos]) || $map[$pos] !== 0) continue;
                $name = strtoupper(preg_replace('/\s+/', ' ', trim($one[0])) ?? trim($one[0]));
                if (!isset($kw[$name])) {
                    $kw[$name] = ['start' => $pos, 'end' => $pos + strlen($one[0])];
                }
            }
        }
        if (!isset($kw['FROM'], $kw['GROUP BY'])) return $sql;
        if ($kw['GROUP BY']['start'] < $kw['FROM']['start']) return $sql;

        $selectList = substr($sql, $selectEnd, $kw['FROM']['start'] - $selectEnd);
        $groupEnd = strlen($sql);
        foreach (['HAVING', 'ORDER BY', 'LIMIT', 'OFFSET'] as $k) {
            if (isset($kw[$k]) && $kw[$k]['start'] > $kw['GROUP BY']['start']) {
                $groupEnd = min($groupEnd, $kw[$k]['start']);
            }
        }
        $groupList = substr($sql, $kw['GROUP BY']['end'], $groupEnd - $kw['GROUP BY']['end']);

        $items = self::splitTopLevel($selectList);
        $groups = self::splitTopLevel($groupList);
        if ($items === [] || $groups === []) return $sql;

        $groupKeys = [];
        foreach ($groups as $g) {
            $g = trim($g, " \t\r\n;");
            if ($g === '') return $sql;
            $groupKeys[] = self::normGroupExpr($g);
        }

        $changed = false;
        foreach ($items as $i => $item) {
            $item = trim($item);
            if ($item === '' || $item === '*' || preg_match('/\.\s*\*$/', $item)) return $sql;

            // 拆出输出别名（显式 AS 或尾部隐式别名），保留它才能不改业务取键
            $expr = $item; $alias = null;
            if (preg_match('/^(.*?)\s+AS\s+([A-Za-z_][A-Za-z0-9_]*)\s*$/is', $item, $ma)) {
                $expr = trim($ma[1]); $alias = $ma[2];
            } elseif (preg_match('/^(.+?)\s+([A-Za-z_][A-Za-z0-9_]*)\s*$/s', $item, $ma)
                && !preg_match('/\b(?:CASE|WHEN|THEN|ELSE|END|SELECT|AND|OR|DESC|ASC|NULL|IS|IN|LIKE)\b/i', $ma[1])) {
                $expr = trim($ma[1]); $alias = $ma[2];
            }
            if ($expr === '') return $sql;

            // 聚合、常量、已在分组键（含输出别名）中：保持原样
            if (preg_match('/\b(?:COUNT|SUM|AVG|MIN|MAX|STRING_AGG|ARRAY_AGG|GROUP_CONCAT|TOTAL|BOOL_AND|BOOL_OR|JSON_AGG)\s*\(/i', $expr)) continue;
            if (preg_match('/^(?:\d+(?:\.\d+)?|\'[^\']*\'|NULL|TRUE|FALSE)\s*$/i', $expr)) continue;
            if (in_array(self::normGroupExpr($expr), $groupKeys, true)
                || ($alias !== null && in_array(strtolower($alias), $groupKeys, true))) continue;

            // 只改写可安全放进 MAX() 的表达式；其余一律原样交回 PG 判定
            if (strpos($expr, '?') !== false) return $sql;
            if (preg_match('/\b(?:SELECT|CASE)\b/i', $expr)) return $sql;
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $expr)
                && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*\(.*\)\s*$/s', $expr)) return $sql;

            $out = 'MAX(' . $expr . ')';
            if ($alias !== null) { $out .= ' AS ' . $alias; }
            elseif (preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\.)?([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $mc)) { $out .= ' AS ' . $mc[1]; }
            else { return $sql; }
            $items[$i] = $out;
            $changed = true;
        }

        if (!$changed) return $sql;
        return substr($sql, 0, $selectEnd) . ' ' . implode(', ', $items) . ' ' . substr($sql, $kw['FROM']['start']);
    }

    /** 每个字符所处的括号深度；引号内记为 -1，用于只解析最外层 SQL 结构 */
    private static function sqlDepthMap(string $s): array
    {
        $d = 0; $q = ''; $map = [];
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($q !== '') {
                $map[$i] = -1;
                if ($c === $q) {
                    if ($i + 1 < $n && $s[$i + 1] === $q) { $map[++$i] = -1; continue; }
                    $q = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"') { $q = $c; $map[$i] = -1; continue; }
            if ($c === '(') { $map[$i] = $d; $d++; continue; }
            if ($c === ')') { $d = max(0, $d - 1); $map[$i] = $d; continue; }
            $map[$i] = $d;
        }
        return $map;
    }

    /** 按最外层逗号切分（忽略引号与括号内逗号） */
    private static function splitTopLevel(string $s): array
    {
        $out = []; $buf = ''; $d = 0; $q = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($q !== '') {
                $buf .= $c;
                if ($c === $q) {
                    if ($i + 1 < $n && $s[$i + 1] === $q) { $buf .= $s[++$i]; continue; }
                    $q = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"') { $q = $c; $buf .= $c; continue; }
            if ($c === '(') { $d++; $buf .= $c; continue; }
            if ($c === ')') { $d = max(0, $d - 1); $buf .= $c; continue; }
            if ($c === ',' && $d === 0) { $out[] = $buf; $buf = ''; continue; }
            $buf .= $c;
        }
        if (trim($buf) !== '' || $out !== []) $out[] = $buf;
        return $out;
    }

    /** 分组表达式归一化：去大小写/空白/双引号/成对外层括号 */
    private static function normGroupExpr(string $e): string
    {
        $e = preg_replace('/\s+/', ' ', strtolower(trim($e, " \t\r\n;"))) ?? strtolower(trim($e, " \t\r\n;"));
        while (strlen($e) > 1 && $e[0] === '(' && $e[strlen($e) - 1] === ')') {
            $inner = substr($e, 1, -1);
            $depth = 0; $balanced = true; $q = '';
            for ($i = 0, $n = strlen($inner); $i < $n; $i++) {
                $c = $inner[$i];
                if ($q !== '') { if ($c === $q) $q = ''; continue; }
                if ($c === "'" || $c === '"') { $q = $c; continue; }
                if ($c === '(') $depth++;
                elseif ($c === ')') { $depth--; if ($depth < 0) { $balanced = false; break; } }
            }
            if (!$balanced || $depth !== 0) break;
            $e = trim($inner);
        }
        return str_replace('"', '', $e);
    }

    /** 按逗号切分函数参数（忽略引号内逗号） */
    private static function splitArgs(string $s): array
    {
        $out = []; $buf = ''; $q = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $ch = $s[$i];
            if ($q !== '') {
                $buf .= $ch;
                if ($ch === $q) { $q = ''; }
                continue;
            }
            if ($ch === "'" || $ch === '"') { $q = $ch; $buf .= $ch; continue; }
            if ($ch === ',') { $out[] = $buf; $buf = ''; continue; }
            $buf .= $ch;
        }
        if (trim($buf) !== '' || $out !== []) { $out[] = $buf; }
        return $out;
    }
}

