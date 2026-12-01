<?php
/**
 * 智味 · PackLabel —— 包装标签版本联动服务（P5 深化 · 适配 zhiwei 架构）
 * 来源：参考 plmsys PackLabel 设计，数据源改为 zhiwei：formal_recipe + recipe_bom + packaging
 * 核心能力：
 *  - autofill(recipeId)    配方 → 标签内容自动取数（配料表/过敏原/营养）
 *  - syncByRecipe(recipeId) 配方变更后联动生成标签草稿（配料变化 → 新版本草稿 + 旧版标 outdated）
 *  - labelFor(recipeId)    取配方当前在用标签
 * 数据表：recipe_label（标签记录：配方/版本/内容/状态）
 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class PackLabel`（平台级治本）。 */
if (class_exists('PackLabel', false)) { return; }


class PackLabel
{
    /** 建表（幂等） */
    public static function ensureTable(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS recipe_label (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            recipe_id INTEGER NOT NULL,
            recipe_version TEXT DEFAULT '',
            product_name TEXT DEFAULT '',
            ingredient_list TEXT DEFAULT '',
            nutrition_data TEXT DEFAULT '[]',
            allergen_info TEXT DEFAULT '',
            exec_std TEXT DEFAULT '',
            status TEXT DEFAULT 'draft',   -- draft草稿/published在用/outdated已过时
            created_by TEXT DEFAULT 'system',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rl_recipe ON recipe_label(recipe_id, status)");
    }

    /** 配方 → 标签内容自动取数（配料表按用量降序 + 过敏原） */
    public static function autofill(int $recipeId): array
    {
        $pdo = Database::pdo();
        // 配方主数据
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity='formal_recipe'");
        $st->execute([$recipeId]);
        $fr = json_decode((string) $st->fetchColumn(), true) ?: [];
        // BOM 配料（按用量降序）
        $bom = [];
        try {
            $bq = $pdo->prepare("SELECT material_name, quantity, unit FROM recipe_bom WHERE parent_id=? ORDER BY quantity DESC");
            $bq->execute([$recipeId]);
            $bom = $bq->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
        $ing = implode('、', array_values(array_unique(array_filter(array_map(fn($b) => (string) ($b['material_name'] ?? ''), $bom)))));
        // 过敏原（app_mat.allergen_flag）
        $allergens = [];
        foreach ($bom as $b) {
            $code = (string) ($b['material_code'] ?? '');
            if ($code === '') { continue; }
            $ms = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='app_mat' AND json_extract(data_json, '$.code')=?");
            $ms->execute([$code]);
            $mj = json_decode((string) $ms->fetchColumn(), true) ?: [];
            $af = (string) ($mj['allergen_flag'] ?? '');
            if ($af !== '' && $af !== '无' && $af !== 'none') { $allergens[$af] = $af; }
        }
        $allergenInfo = $allergens ? '含' . implode('、', array_keys($allergens)) . '，过敏体质者慎用' : '';
        return [
            'product_name' => (string) ($fr['name'] ?? ''),
            'ingredient_list' => $ing,
            'allergen_info' => $allergenInfo,
            'allergens' => array_values($allergens),
            'exec_std' => 'GB 7718 · GB 28050',
            'version' => (string) ($fr['version'] ?? 'v1.0'),
        ];
    }

    /** 取配方当前在用标签 */
    public static function labelFor(int $recipeId): ?array
    {
        self::ensureTable();
        $st = Database::pdo()->prepare("SELECT * FROM recipe_label WHERE recipe_id=? ORDER BY CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END, id DESC LIMIT 1");
        $st->execute([$recipeId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 配方变更联动：生成新版本草稿 + 旧在用置 outdated */
    public static function syncByRecipe(int $recipeId, string $by = 'system'): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $auto = self::autofill($recipeId);
        // 检查是否变化（对比当前最新标签：published 或 draft 都查）
        $cur = self::labelFor($recipeId);
        if ($cur) {
            $same = ($cur['ingredient_list'] === $auto['ingredient_list'])
                && ($cur['allergen_info'] === $auto['allergen_info']);
            if ($same) { return ['ok' => true, 'changed' => false, 'msg' => '配料无变化，无需联动']; }
            // 旧在用 → outdated（仅 published 置 outdated；draft 直接覆盖删除）
            if ($cur['status'] === 'published') {
                $pdo->prepare("UPDATE recipe_label SET status='outdated', updated_at=datetime('now') WHERE id=?")->execute([(int) $cur['id']]);
            } else {
                $pdo->prepare("DELETE FROM recipe_label WHERE id=?")->execute([(int) $cur['id']]);
            }
        }
        // 生成新版草稿
        $pdo->prepare("INSERT INTO recipe_label (recipe_id, recipe_version, product_name, ingredient_list, nutrition_data, allergen_info, exec_std, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,datetime('now'))")
            ->execute([
                $recipeId, $auto['version'], $auto['product_name'], $auto['ingredient_list'],
                json_encode([], JSON_UNESCAPED_UNICODE), $auto['allergen_info'], $auto['exec_std'], 'draft', $by,
            ]);
        $newId = (int) $pdo->lastInsertId();
        return ['ok' => true, 'changed' => true, 'id' => $newId, 'msg' => '配方变更，已生成新标签草稿', 'label' => $auto];
    }

    /** 标签发布（draft → published） */
    public static function publish(int $labelId, string $by = 'system'): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT recipe_id FROM recipe_label WHERE id=?");
        $st->execute([$labelId]);
        $rid = (int) $st->fetchColumn();
        if ($rid <= 0) { return ['ok' => false, 'msg' => '标签不存在']; }
        // 该配方其他在用 → outdated
        $pdo->prepare("UPDATE recipe_label SET status='outdated', updated_at=datetime('now') WHERE recipe_id=? AND status='published'")->execute([$rid]);
        $pdo->prepare("UPDATE recipe_label SET status='published', updated_at=datetime('now') WHERE id=?")->execute([$labelId]);
        return ['ok' => true, 'msg' => '标签已发布'];
    }
}
