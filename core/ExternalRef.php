<?php
/**
 * ExternalRef — 外挂只读库门面（鲜锋）
 * ============================================================================
 * 老路 2026-09-17 定调：「让鲜锋**自由地引用策元的本体和知识图谱**数据，
 *   **当成鲜锋的 API 外挂只读库，可以当成自己的库引用**」。
 *
 * ⇒ 本类就是那个"库"的门面：**各业务页只跟它打交道，不关心跨引擎细节**。
 *   用法（像调本地库一样）：
 *     require_once __DIR__.'/core/ExternalRef.php';
 *     $rows = ExternalRef::ontology()->treeWithPath('mat');      // 本体分类
 *     $path = ExternalRef::ontology()->path('MAT_01_02');        // 名称链
 *     $h    = ExternalRef::health();                              // 整库连通自检
 *
 * 🔒 边界：**只读**（承对接只读铁律）；**策元不可达 ⇒ 返回空/报 error，业务照跑不阻塞**。
 * ⚙️ 一切皆可配置：地址读 config/engines.php → peers.ceyuan。
 *
 * 📐 为什么需要门面（而不是各页直接调 CategoryRefService）：
 *   ① 各页只依赖"一个入口"，将来策元新增能力（图谱/血缘/知识）只改这里，页面零改动；
 *   ② 统一做**可用性降级 + 缓存 + 留痕**，避免每个页面各写一遍；
 *   ③ 让"外挂库"这件事在代码里有**单一事实源**（B.10.5 能力同源）。
 *
 * 现行可用的外挂面（实测 2026-09-17）：
 *   ✅ ontology() 本体分类（策元 /api/cat/ref/* 6 接口）
 *   ⏭ graph()    知识图谱/血缘 —— **策元尚未开放对外只读接口**（实测 12/13 被 session 闸拦），
 *                待策元侧建 /api/graph/ref/* 后在此接入（另立任务）。
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ExternalRef`（平台级治本）。 */
if (class_exists('ExternalRef', false)) { return; }

final class ExternalRef
{
    private static ?CategoryRefService $onto = null;

    /** 🧬 本体（策元 /api/cat/ref/*）—— 已通 */
    public static function ontology(): CategoryRefService
    {
        if (self::$onto === null) {
            require_once __DIR__ . '/CategoryRefService.php';
            self::$onto = new CategoryRefService();
        }
        return self::$onto;
    }

    /**
     * 🕸 知识图谱/血缘（策元 /api/graph/ref/*）—— **2026-09-19 S5 起已通**
     *
     * 变更记录：S3 时策元只开放了 /api/cat/ref/*（本体），图谱/血缘的 12 个接口全被 session 闸拦
     *   ⇒ 本方法当时是**占位**（返回 ok:false + 说明）。
     *   S5（2026-09-19）策元新建 `/api/graph/ref/*` 只读外挂接口 ⇒ **本方法改为真调用**。
     *
     * @param string $sub board|trace|node|health
     * @param array  $q   查询参数（如 ['type'=>'app_mat','depth'=>2]）
     */
    public static function graph(string $sub = 'health', array $q = []): array
    {
        try {
            require_once __DIR__ . '/CategoryRefService.php';
            $base = self::graphBase();
            if ($base === '') {
                return ['ok' => false, 'error' => '未配置策元地址（config/engines.php → peers.ceyuan）'];
            }
            $path = '/api/graph/ref/' . $sub;
            $hdr = EngineAuth::signHeaders('GET', $path);
            $hh = [];
            foreach ($hdr as $k => $v) { $hh[] = "$k: $v"; }
            $url = rtrim($base, '/') . $path . ($q ? ('?' . http_build_query($q)) : '');
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $hh),
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $b = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $j = json_decode((string) $b, true);
            if ($code !== 200 || !is_array($j)) {
                return ['ok' => false, 'error' => '图谱引用失败（HTTP ' . $code . '）', 'raw' => mb_substr((string) $b, 0, 200)];
            }
            return $j;
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 图谱外挂库基址（与本体同一策元主机；读 config peers.ceyuan） */
    private static function graphBase(): string
    {
        try {
            $f = dirname(__DIR__) . '/config/engines.php';
            $c = is_file($f) ? (array) (require $f) : [];
            $peers = (array) ($c['peers'] ?? []);
            $cy = $peers['ceyuan'] ?? '';
            if (is_array($cy)) { $cy = (string) ($cy['base'] ?? ''); }
            return (string) $cy;
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * 🩺 整库连通自检（供页面/自检页显示"外挂库通不通"）
     * @return array{ok:bool, peers:array, checked_at:string}
     */
    public static function health(): array
    {
        $onto = self::ontology()->health();
        $graph = self::graph('health');
        return [
            'ok' => (bool) ($onto['ok'] ?? false) && (bool) ($graph['ok'] ?? false),
            'peers' => [
                'ontology' => [
                    'ok' => (bool) ($onto['ok'] ?? false),
                    'base' => (string) ($onto['base'] ?? ''),
                    'nodes' => (int) ($onto['nodes'] ?? 0),
                    'error' => (string) ($onto['error'] ?? ''),
                ],
                'graph' => [
                    'ok' => (bool) ($graph['ok'] ?? false),
                    'error' => (string) ($graph['error'] ?? ''),
                    'note' => (string) ($graph['note'] ?? ''),
                    'counts' => (array) ($graph['counts'] ?? []),
                ],
            ],
            'checked_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 业务语义快捷方法：给"分类字段"用的**候选列表**（下拉/树直接用）
     * 目的：让业务页一行拿到"该字段可选哪些本体分类"，无需关心 type 细节。
     */
    public static function options(string $type, string $labelKey = 'name'): array
    {
        $out = [];
        foreach (self::ontology()->treeWithPath($type) as $r) {
            $out[] = [
                'code' => (string) ($r['code'] ?? ''),
                'name' => (string) ($r[$labelKey] ?? $r['name'] ?? ''),
                'path' => (string) ($r['path'] ?? ''),
            ];
        }
        return $out;
    }

    /** 业务语义快捷方法：编码 → 显示名（回显/面包屑） */
    public static function label(string $code): string
    {
        if ($code === '') { return ''; }
        $p = self::ontology()->path($code);
        return $p !== '' ? $p : $code;
    }
}
