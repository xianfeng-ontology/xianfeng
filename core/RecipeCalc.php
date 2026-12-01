<?php
/**
 * 智味 · RecipeCalc —— 配方计算引擎（P3 移植 · 适配 zhiwei 架构）
 * 来源：参考 plmsys RecipeCalc 四连设计（nutrition/ingredients/compliance/flavor），
 * 数据源改为 zhiwei：generic_records（formal_recipe）+ recipe_bom 子表 + app_mat（物料）
 * 能力：
 *  1. cost()        配方成本汇总（BOM 行成本 = 用量×(1+损耗率)×单价；总成本 + 各原料占比）
 *  2. ingredients() 产品配料表（按用量降序，展示/导出）
 *  3. compliance()  合规自检（过敏原汇总预警——基于 app_mat.allergen_flag）
 *  4. stats()       配方用量统计（原料用量排行）
 * AI 铁律：只读计算，不写数据；AI 只出草案人工确认
 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class RecipeCalc`（平台级治本）。 */
if (class_exists('RecipeCalc', false)) { return; }


class RecipeCalc
{
    /** 取配方主数据（generic_records） */
    private static function recipe(int $recipeId): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM generic_records WHERE id=? AND entity='formal_recipe'");
        $st->execute([$recipeId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 取配方 BOM 行（recipe_bom 子表） */
    private static function bom(int $recipeId): array
    {
        $st = Database::pdo()->prepare("SELECT * FROM recipe_bom WHERE parent_id=? ORDER BY id");
        $st->execute([$recipeId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $q = (float) ($r['quantity'] ?? 0);
            $unit = strtolower(trim((string) ($r['unit'] ?? '')));
            if ($unit === 'kg') { $q *= 1000; $unit = 'g'; }
            $out[] = [
                'material_code' => (string) ($r['material_code'] ?? ''),
                'material_name' => (string) ($r['material_name'] ?? ''),
                'quantity' => $q,
                'unit' => $unit,
                'wastage_rate' => (float) ($r['wastage_rate'] ?? 0),
                'price' => (float) ($r['price'] ?? 0),
                'cost' => (float) ($r['cost'] ?? 0),
                'func_note' => (string) ($r['func_note'] ?? ''),
            ];
        }
        return $out;
    }

    /** ① 成本汇总：每行成本（用量×损耗×单价）+ 总成本 + 占比 */
    public static function cost(int $recipeId): array
    {
        $recipe = self::recipe($recipeId);
        if (!$recipe) { return ['ok' => false, 'error' => '配方不存在']; }
        $rows = self::bom($recipeId);
        $items = [];
        $total = 0.0;
        foreach ($rows as $r) {
            $lineCost = $r['cost'] > 0
                ? $r['cost']
                : round($r['quantity'] * (1 + $r['wastage_rate'] / 100) * $r['price'], 4);
            $items[] = array_merge($r, ['line_cost' => $lineCost]);
            $total += $lineCost;
        }
        foreach ($items as &$it) {
            $it['pct'] = $total > 0 ? round($it['line_cost'] / $total * 100, 1) : 0;
        }
        unset($it);
        return [
            'ok' => true,
            'recipe_id' => $recipeId,
            'recipe_name' => json_decode((string) ($recipe['data_json'] ?? '{}'), true)['name'] ?? ('#' . $recipeId),
            'code' => json_decode((string) ($recipe['data_json'] ?? '{}'), true)['code'] ?? '',
            'items' => $items,
            'total_cost' => round($total, 2),
            'material_count' => count($items),
        ];
    }

    /** ② 配料表：按用量降序 */
    public static function ingredients(int $recipeId): array
    {
        $recipe = self::recipe($recipeId);
        if (!$recipe) { return ['ok' => false, 'error' => '配方不存在']; }
        $rows = self::bom($recipeId);
        usort($rows, fn($a, $b) => $b['quantity'] <=> $a['quantity']);
        return [
            'ok' => true,
            'recipe_id' => $recipeId,
            'ingredients' => array_map(fn($r) => [
                'name' => $r['material_name'], 'quantity' => $r['quantity'], 'unit' => $r['unit'],
            ], $rows),
            'total_g' => round(array_sum(array_column($rows, 'quantity')), 1),
        ];
    }

    /** ③ 合规自检：过敏原汇总（app_mat.allergen_flag）+ 空成本预警 */
    public static function compliance(int $recipeId): array
    {
        $recipe = self::recipe($recipeId);
        if (!$recipe) { return ['ok' => false, 'error' => '配方不存在']; }
        $rows = self::bom($recipeId);
        $allergens = [];
        $pdo = Database::pdo();
        foreach ($rows as $r) {
            if (trim((string) $r['material_code']) === '') { continue; }
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='app_mat' AND json_extract(data_json, '$.code')=?");
            $st->execute([$r['material_code']]);
            $mj = $st->fetchColumn();
            if ($mj) {
                $mat = json_decode((string) $mj, true) ?: [];
                $af = (string) ($mat['allergen_flag'] ?? '');
                if ($af !== '' && $af !== '无' && $af !== 'none') {
                    $allergens[] = ['material' => $r['material_name'], 'flag' => $af];
                }
            }
        }
        // 去重过敏原
        $uniq = [];
        foreach ($allergens as $a) { $uniq[$a['flag']] = $a['flag']; }
        $noPrice = array_filter($rows, fn($r) => $r['price'] <= 0);
        return [
            'ok' => true,
            'recipe_id' => $recipeId,
            'allergens' => $allergens,
            'allergen_summary' => array_values($uniq),
            'has_allergen' => count($allergens) > 0,
            'warn_no_price' => count($noPrice) > 0 ? count($noPrice) . ' 个原料未填单价（成本计算不完整）' : '',
        ];
    }

    /** ④ 用量统计：原料用量排行（前 N） */
    public static function stats(int $recipeId, int $topN = 10): array
    {
        $rows = self::bom($recipeId);
        usort($rows, fn($a, $b) => $b['quantity'] <=> $a['quantity']);
        $top = array_slice($rows, 0, max(1, $topN));
        return [
            'ok' => true,
            'recipe_id' => $recipeId,
            'top_materials' => array_map(fn($r, $i) => [
                'rank' => $i + 1, 'name' => $r['material_name'],
                'quantity' => $r['quantity'], 'unit' => $r['unit'], 'pct' => 0,
            ], $top, array_keys($top)),
            'total_materials' => count($rows),
        ];
    }
}
