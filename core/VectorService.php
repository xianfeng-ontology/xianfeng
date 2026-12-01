<?php
/**
 * 智味 · VectorService —— 向量检索服务（P4 深化 · 15 项差距补强）
 * 来源：参考 plmsys VectorService 设计，用 zhiwei ModelRouter::embed（模型池 embedding）+ kb_docs 实现
 * - embed(): 文本向量化（模型池 embedding 通道，失败降级 bigram）
 * - index(): 文档/知识入库向量化（kb_docs）
 * - search(): 语义检索 TOP N（余弦相似度；无向量时降级 KbService bigram）
 * - cosine(): 余弦相似度
 * 特性：AI 铁律只读；降级策略系统永远可跑
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ModelRouter.php';
require_once __DIR__ . '/KbService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class VectorService`（平台级治本）。 */
if (class_exists('VectorService', false)) { return; }


class VectorService
{
    private const DIM = 512; // 降级向量维度（无 embedding 模型时用哈希向量）

    /** 取 embedding 模型（模型池 type=embedding 且 last_ok 优先） */
    private static function embedModel(): ?array
    {
        try {
            $pdo = Database::pdo();
            $r = $pdo->query("SELECT * FROM model_pool WHERE type='embedding' AND enabled=1 ORDER BY (last_ok IS NOT NULL) DESC, last_ok DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            return $r ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** 向量化：模型池 embedding 优先，失败降级哈希向量（系统永远可跑） */
    public static function embed(string $text): array
    {
        $text = trim($text);
        if ($text === '') { return []; }
        $m = self::embedModel();
        if ($m) {
            try {
                $v = ModelRouter::embed($m, $text);
                if (is_array($v) && count($v) > 0) { return $v; }
            } catch (Throwable $e) { /* 降级 */ }
        }
        // 降级：哈希向量（bigram 特征，512 维）
        return self::hashVector($text);
    }

    /** 降级哈希向量（bigram 特征哈希，确定性） */
    private static function hashVector(string $text): array
    {
        $v = array_fill(0, self::DIM, 0.0);
        $grams = [];
        $len = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $len - 1; $i++) { $grams[] = mb_substr($text, $i, 2, 'UTF-8'); }
        foreach ($grams as $g) {
            $h = crc32($g);
            $idx = $h % self::DIM;
            $v[$idx] += 1.0;
        }
        $norm = sqrt(array_sum(array_map(fn($x) => $x * $x, $v))) ?: 1;
        foreach ($v as $k => $x) { $v[$k] = $x / $norm; }
        return $v;
    }

    /** 余弦相似度 */
    public static function cosine(array $a, array $b): float
    {
        if (!$a || !$b || count($a) !== count($b)) { return 0.0; }
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        foreach ($a as $i => $x) {
            $dot += $x * $b[$i];
            $na += $x * $x;
            $nb += $b[$i] * $b[$i];
        }
        return $na && $nb ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }

    /** 文档入库（kb_docs 向量化：内容切块 → 每块向量 → 存 kb_docs.v_embed） */
    public static function index(int $docId): array
    {
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT * FROM kb_docs WHERE id=?');
            $st->execute([$docId]);
            $doc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$doc) { return ['ok' => false, 'error' => '文档不存在']; }
            $content = (string) ($doc['content'] ?? '');
            if ($content === '') { return ['ok' => false, 'error' => '文档内容为空']; }
            // 分块（~500 字/块）
            $chunks = [];
            $len = mb_strlen($content, 'UTF-8');
            $step = 500;
            for ($i = 0; $i < $len; $i += $step) {
                $chunks[] = mb_substr($content, $i, $step, 'UTF-8');
            }
            if (!$chunks) { $chunks = [$content]; }
            $vectors = [];
            foreach ($chunks as $ck) {
                $vectors[] = ['chunk' => $ck, 'v' => self::embed($ck)];
            }
            // 存向量（JSON 压缩）
            $hasCol = (int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('kb_docs') WHERE name='v_embed'")->fetchColumn();
            if ($hasCol === 0) {
                $pdo->exec("ALTER TABLE kb_docs ADD COLUMN v_embed TEXT DEFAULT ''");
            }
            $pdo->prepare('UPDATE kb_docs SET v_embed=? WHERE id=?')->execute([json_encode($vectors, JSON_UNESCAPED_UNICODE), $docId]);
            return ['ok' => true, 'chunks' => count($chunks), 'dim' => count($vectors[0]['v'] ?? [])];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 语义检索：查询向量 vs 文档块向量 → TOP N（降级 KbService bigram） */
    public static function search(string $query, int $top = 5): array
    {
        $q = trim($query);
        if ($q === '') { return ['ok' => false, 'rows' => [], 'error' => '查询为空']; }
        $qv = self::embed($q);
        try {
            $pdo = Database::pdo();
            $docs = $pdo->query("SELECT id, dtype, source, biz_id, title, content, v_embed FROM kb_docs WHERE v_embed != '' AND v_embed IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
            $hits = [];
            foreach ($docs as $d) {
                $vecs = json_decode((string) $d['v_embed'], true) ?: [];
                $best = 0.0; $bestChunk = '';
                foreach ($vecs as $ck) {
                    $sim = self::cosine($qv, (array) ($ck['v'] ?? []));
                    if ($sim > $best) { $best = $sim; $bestChunk = (string) ($ck['chunk'] ?? ''); }
                }
                if ($best > 0.05) {
                    $hits[] = [
                        'id' => (int) $d['id'], 'dtype' => (string) $d['dtype'],
                        'title' => (string) $d['title'], 'score' => round($best, 4),
                        'snippet' => mb_substr($bestChunk !== '' ? $bestChunk : (string) $d['content'], 0, 120, 'UTF-8'),
                    ];
                }
            }
            usort($hits, fn($a, $b) => $b['score'] <=> $a['score']);
            $hits = array_slice($hits, 0, $top);
            return ['ok' => true, 'rows' => $hits, 'count' => count($hits), 'method' => 'vector'];
        } catch (Throwable $e) {
            // 降级：KbService bigram
            try {
                $rows = KbService::search($q, $top);
                return ['ok' => true, 'rows' => $rows, 'count' => count($rows), 'method' => 'bigram', 'degraded' => true];
            } catch (Throwable $e2) {
                return ['ok' => false, 'rows' => [], 'error' => $e2->getMessage()];
            }
        }
    }
}
