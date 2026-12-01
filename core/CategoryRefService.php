<?php
/**
 * CategoryRefService — 本体引用客户端（鲜锋 · 2026-09-17 掘其用移植自智味并改进）
 * ============================================================================
 * 定位（老路 2026-09-17）：「不迁移本体数据，只建设本体的引用能力」——
 *   **本体数据住在策元**（`cat_category` 等，唯一事实源，不外迁）；
 *   **各引擎只持"引用能力"** = 本类：跨引擎只读 HTTP 拉取策元本体，本地不留一份。
 *
 * 能力（与智味版同源）：
 *   1. tree($type)        拉策元分类树（含字段元数据）→ 前端树/下拉
 *   2. treeList($type)    树 → 扁平列表
 *   3. treeWithPath($type) 树 → 扁平列表 + 名称链（**1 次 HTTP** 本地拼 path，避免逐节点跨引擎）
 *   4. path($code)        编码 → 名称链（面包屑/回显）
 *   5. enum($ref)         枚举项字典（分类:字段）
 *   6. link()             品类联动规则（产品分类 → 配方/工艺分类候选）
 *   7. linkDiff($local)   与策元权威 link 的一致性校验（反硬编码兜底漂移）
 *   8. definition($code)  分类完整属性规则包（供 AI 决策注入）
 *
 * 🔒 边界（承对接只读铁律）：**纯只读 GET**；策元不可达 → 返回空/ok:false + 缓存兜底，**绝不阻塞业务**。
 *
 * ⚙️ 2026-09-17 移植时的改进（相对智味版）：
 *   ① 策元地址**不再硬编码**（智味版写死 `BASE='http://127.0.0.1:8083'`），改读 `config/engines.php` 的 `peers.ceyuan`
 *      —— 落 B.10.2「一切皆可配置」；换端口/换部署不必改代码。
 *   ② 其余（600s 进程内缓存、签名调用、只读边界、方法签名）**保持与智味同源**，便于将来双向收敛。
 *
 * 用法：
 *   require_once __DIR__.'/core/CategoryRefService.php';
 *   $rows = CategoryRefService::treeWithPath('mat');     // 下拉/树
 *   $name = CategoryRefService::path('MAT_01_02');       // 面包屑
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class CategoryRefService`（平台级治本）。 */
if (class_exists('CategoryRefService', false)) { return; }

final class CategoryRefService
{
    /** 缓存：按 key 存，TTL 见下 */
    private static array $cache = [];
    /** 本体分类极少变：10 分钟缓存（沿用智味口径，避免页签切换频繁跨引擎） */
    private const TTL = 600;

    /**
     * 目标引擎 base（改进点①：读配置而非硬编码）
     * 读 config/engines.php → peers.ceyuan；读取失败则退回默认（保持可用性，不抛错）。
     */
    private static function base(): string
    {
        static $base = null;
        if ($base !== null) { return $base; }
        try {
            $f = dirname(__DIR__, 1) . '/config/engines.php';
            $cfg = is_file($f) ? (require $f) : [];
            $b = (string) ($cfg['peers']['ceyuan'] ?? '');
            $base = $b !== '' ? rtrim($b, '/') : 'http://127.0.0.1:8083';
        } catch (Throwable $e) {
            $base = 'http://127.0.0.1:8083';   /* 配置不可读时退回默认（不阻塞业务） */
        }
        return $base;
    }

    /** 签名 GET 策元引用 API（纯只读 · 失败返回 null） */
    private static function get(string $apiPath, array $query = []): ?array
    {
        $key = $apiPath . '?' . http_build_query($query);
        if (isset(self::$cache[$key]) && self::$cache[$key]['exp'] > time()) {
            return self::$cache[$key]['data'];
        }
        try {
            require_once __DIR__ . '/EngineAuth.php';
            $headers = EngineAuth::signHeaders('GET', $apiPath);
        } catch (Throwable $e) {
            return null;
        }
        $harr = ['Content-Type: application/json'];
        foreach ($headers as $hk => $hv) { $harr[] = "$hk: $hv"; }
        $url = self::base() . $apiPath . ($query ? '?' . http_build_query($query) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $harr]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resp === false || $http !== 200) {
            return null;
        }
        $d = json_decode((string) $resp, true);
        if (!is_array($d) || !($d['ok'] ?? false)) {
            return null;
        }
        self::$cache[$key] = ['data' => $d, 'exp' => time() + self::TTL];
        return $d;
    }

    /** 分类树（扁平数组，含字段） */
    public static function tree(string $type): array
    {
        $d = self::get('/api/cat/ref/tree', ['type' => $type]);
        return $d ? (array) ($d['tree'] ?? []) : [];
    }

    /** 分类树 → 扁平列表（code/name/parent/fields） */
    public static function treeList(string $type): array
    {
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out) {
            foreach ($nodes as $n) {
                $out[] = ['code' => $n['code'], 'name' => $n['name'], 'parent' => (string) ($n['parent'] ?? ''), 'fields' => $n['fields'] ?? []];
                if (!empty($n['children'])) { $walk($n['children']); }
            }
        };
        $walk(self::tree($type));
        return $out;
    }

    /** 分类树 → 扁平列表 + 名称链（一次 tree 调用，本地拼 path）· 性能：N 次 HTTP → 1 次 */
    public static function treeWithPath(string $type): array
    {
        $rows = [];
        $walk = function (array $nodes, array $parentChain) use (&$walk, &$rows) {
            foreach ($nodes as $n) {
                $chain = array_merge($parentChain, [$n['name']]);
                $rows[] = [
                    'code' => $n['code'], 'name' => $n['name'],
                    'parent' => (string) ($n['parent'] ?? ''),
                    'path' => implode('>', $chain),
                    'desc' => (string) ($n['desc'] ?? ''),
                    'fields' => $n['fields'] ?? [],
                ];
                if (!empty($n['children'])) { $walk($n['children'], $chain); }
            }
        };
        $walk(self::tree($type), []);
        return $rows;
    }

    /** 分类完整属性规则包（供 AI 决策注入） */
    public static function definition(string $code): ?array
    {
        foreach (self::treeWithPath('mat') as $tc) {
            if (($tc['code'] ?? '') === $code) {
                return [
                    'code' => $code,
                    'name' => (string) ($tc['name'] ?? ''),
                    'path' => (string) ($tc['path'] ?? ''),
                    'desc' => (string) ($tc['desc'] ?? ''),
                    'fields' => $tc['fields'] ?? [],
                ];
            }
        }
        return null;
    }

    /** 编码 → 名称链 */
    public static function path(string $code): string
    {
        $d = self::get('/api/cat/ref/path', ['code' => $code]);
        return $d ? (string) ($d['path'] ?? '') : '';
    }

    /** 枚举项（分类:字段） */
    public static function enum(string $ref): array
    {
        $d = self::get('/api/cat/ref/enum', ['ref' => $ref]);
        return $d ? (array) ($d['items'] ?? []) : [];
    }

    /** 品类联动规则（产品分类 → 配方/工艺分类候选 · 品类即规则 · 规则权威源在策元本体） */
    public static function link(): array
    {
        $d = self::get('/api/cat/ref/link');
        return $d ? (array) ($d['link'] ?? []) : [];
    }

    /** 与策元权威 link 的一致性校验（本地硬编码兜底可能随策元维护漂移） */
    public static function linkDiff(array $local): array
    {
        $onto = self::link();
        if (!$onto) { return ['ok' => false, 'error' => '策元不可达或规则为空——无法校验一致性']; }
        $missing = []; $extra = []; $diff = [];
        foreach ($onto as $pc => $r) {
            if (!isset($local[$pc])) { $missing[] = $pc; continue; }
            $fOnly = array_values(array_diff((array) ($r['formula'] ?? []), (array) ($local[$pc]['f'] ?? [])));
            $pOnly = array_values(array_diff((array) ($r['proc'] ?? []), (array) ($local[$pc]['p'] ?? [])));
            if ($fOnly || $pOnly) { $diff[$pc] = ['f_only_onto' => $fOnly, 'p_only_onto' => $pOnly]; }
        }
        foreach ($local as $pc => $r) { if (!isset($onto[$pc])) { $extra[] = $pc; } }
        return ['ok' => true, 'onto_count' => count($onto), 'local_count' => count($local), 'missing' => $missing, 'extra' => $extra, 'diff' => $diff];
    }

    /** 连通性自检（供页面/API 显示"本体引用是否可用"） */
    public static function health(): array
    {
        $t = self::tree('mat');
        return [
            'ok'     => (bool) $t,
            'base'   => self::base(),
            'nodes'  => count($t),
            'error'  => $t ? '' : '策元不可达或未授权——本体引用暂不可用（业务应继续，不做阻塞）',
        ];
    }

    /** 清理缓存（调试用） */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
