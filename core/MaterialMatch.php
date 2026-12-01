<?php
/**
 * 智味 · MaterialMatch —— 替代料推荐引擎（P4 深化 · 适配 zhiwei 架构）
 * 来源：参考 plmsys MaterialMatch 量化相似度设计，
 * 数据源改为 zhiwei：app_mat（物料主数据：分类/价格/规格）
 * 能力：
 *  1. similar(materialId)  推荐相似原料（同分类 + 价格接近 + 名称相似）
 *  2. score(a, b)          两原料相似度 0-100（分类 50% + 价格 30% + 名称 20%）
 *  3. compare(a, b)        替代对比（价格差/规格差）
 * 说明：随 app_mat 量化指标（风味/营养）完善，权重可扩展（骨架论：配置可进化）
 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class MaterialMatch`（平台级治本）。 */
if (class_exists('MaterialMatch', false)) { return; }


class MaterialMatch
{
    /** 权重：分类 50% + 价格 30% + 名称 20% */
    const W = ['category' => 0.50, 'price' => 0.30, 'name' => 0.20];

    /** 取原料向量（app_mat data_json） */
    private static function vector(int $mid): ?array
    {
        try {
            $st = Database::pdo()->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity='app_mat'");
            $st->execute([$mid]);
            $j = $st->fetchColumn();
            if (!$j) { return null; }
            $d = json_decode((string) $j, true) ?: [];
            return [
                'name' => (string) ($d['name'] ?? ''),
                'code' => (string) ($d['code'] ?? ''),
                'category' => (string) ($d['category'] ?? ''),
                'price' => (float) ($d['price'] ?? 0),
                'unit' => (string) ($d['unit'] ?? ''),
                'spec' => (string) ($d['spec'] ?? ''),
                'supplier' => (string) ($d['supplier'] ?? ''),
            ];
        } catch (Throwable $e) { return null; }
    }

    /** 名称相似（bigram 重合度） */
    private static function nameSim(string $a, string $b): float
    {
        $a = trim($a); $b = trim($b);
        if ($a === '' || $b === '') { return 0; }
        if ($a === $b) { return 1; }
        $grams = function (string $s): array {
            $out = [];
            $len = mb_strlen($s, 'UTF-8');
            for ($i = 0; $i < $len - 1; $i++) { $out[] = mb_substr($s, $i, 2, 'UTF-8'); }
            return array_unique($out);
        };
        $ga = $grams($a); $gb = $grams($b);
        if (!$ga || !$gb) { return $a === $b ? 1 : 0; }
        $inter = count(array_intersect($ga, $gb));
        return $inter / max(1, count($ga));
    }

    /** 价格相似（相对差，0-1） */
    private static function priceSim(float $a, float $b): float
    {
        if ($a <= 0 && $b <= 0) { return 1; }
        if ($a <= 0 || $b <= 0) { return 0.3; }
        $ratio = max($a, $b) / max(0.01, min($a, $b));
        return max(0, 1 - ($ratio - 1) / 2); // 价差 2 倍内线性衰减
    }

    /** 相似度 0-100 */
    public static function score(int $aId, int $bId): array
    {
        $va = self::vector($aId);
        $vb = self::vector($bId);
        if (!$va || !$vb) { return ['ok' => false, 'error' => '原料不存在']; }
        $catSim = ($va['category'] !== '' && $va['category'] === $vb['category']) ? 1 : 0;
        $priceSim = self::priceSim($va['price'], $vb['price']);
        $nameSim = self::nameSim($va['name'], $vb['name']);
        $total = self::W['category'] * $catSim + self::W['price'] * $priceSim + self::W['name'] * $nameSim;
        return [
            'ok' => true,
            'score' => round($total * 100, 1),
            'dims' => [
                'category' => round($catSim * 100), 'price' => round($priceSim * 100), 'name' => round($nameSim * 100),
            ],
            'a' => ['id' => $aId, 'name' => $va['name'], 'price' => $va['price'], 'category' => $va['category']],
            'b' => ['id' => $bId, 'name' => $vb['name'], 'price' => $vb['price'], 'category' => $vb['category']],
        ];
    }

    /** 推荐相似原料 TOP N（同分类优先 + 价格接近） */
    public static function similar(int $mid, int $top = 5): array
    {
        $base = self::vector($mid);
        if (!$base) { return ['ok' => false, 'error' => '原料不存在']; }
        try {
            $pdo = Database::pdo();
            $all = $pdo->query("SELECT id, data_json FROM generic_records WHERE entity='app_mat' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            $hits = [];
            foreach ($all as $r) {
                $id = (int) $r['id'];
                if ($id === $mid) { continue; }
                $d = json_decode((string) $r['data_json'], true) ?: [];
                // 同分类优先
                $catBonus = (string) ($d['category'] ?? '') === $base['category'] ? 0.15 : 0;
                $priceSim = self::priceSim($base['price'], (float) ($d['price'] ?? 0));
                $nameSim = self::nameSim($base['name'], (string) ($d['name'] ?? ''));
                $score = min(100, round(($priceSim * 0.6 + $nameSim * 0.25 + $catBonus) * 100, 1));
                $hits[] = [
                    'id' => $id, 'name' => (string) ($d['name'] ?? ''), 'code' => (string) ($d['code'] ?? ''),
                    'price' => (float) ($d['price'] ?? 0), 'category' => (string) ($d['category'] ?? ''),
                    'score' => $score,
                ];
            }
            usort($hits, fn($a, $b) => $b['score'] <=> $a['score']);
            return ['ok' => true, 'base' => $base['name'], 'recommendations' => array_slice($hits, 0, $top)];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 替代对比（价格差/规格差） */
    public static function compare(int $fromId, int $toId): array
    {
        $s = self::score($fromId, $toId);
        if (!$s['ok']) { return $s; }
        $a = $s['a']; $b = $s['b'];
        return [
            'ok' => true,
            'similarity' => $s['score'],
            'from' => $a, 'to' => $b,
            'price_diff' => round($b['price'] - $a['price'], 2),
            'price_pct' => $a['price'] > 0 ? round(($b['price'] - $a['price']) / $a['price'] * 100, 1) : 0,
            'same_category' => $a['category'] !== '' && $a['category'] === $b['category'],
            'suggestion' => $s['score'] >= 70 ? '高度相似，可考虑替代' : ($s['score'] >= 50 ? '部分相似，需验证' : '差异较大，不建议直接替代'),
        ];
    }
}
