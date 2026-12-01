<?php
/**
 * RefReadService — 跨引擎只读引用客户端（鲜锋 · G1 第一批 · 2026-10-27）
 * ============================================================================
 * 定位：**母本表住在策元**，本引擎不再各自存一份克隆；需要时按签名 GET 拉取。
 * 范式照抄 `CategoryRefService`（同源、同缓存、同失败不阻塞业务）。
 *
 * 🔒 边界：
 *   · 纯只读 GET（策元 `/api/ref/read`，表名白名单）；
 *   · 策元不可达 ⇒ 返回 null，**调用方自行决定降级**（本类不抛错、不阻塞）；
 *   · 缓存 600s（这些是低频变更的注册表）。
 *
 * 用法：
 *   $rows = RefReadService::read('intent_map', ['doc_type' => 'invoice']);
 */
if (class_exists('RefReadService', false)) { return; }

final class RefReadService
{
    private static array $cache = [];
    private const TTL = 600;

    private static function base(): string
    {
        static $base = null;
        if ($base !== null) return $base;
        try {
            $f = dirname(__DIR__) . '/config/engines.php';
            $cfg = is_file($f) ? (require $f) : [];
            $b = (string) ($cfg['peers']['ceyuan'] ?? '');
            $base = $b !== '' ? rtrim($b, '/') : 'http://127.0.0.1:8083';
        } catch (Throwable $e) {
            $base = 'http://127.0.0.1:8083';
        }
        return $base;
    }

    /**
     * @param string $table 必须与策元 /api/ref/read 的白名单一致
     * @param array  $filter 只有一个键：列名 => 值
     * @return array|null null = 拉取失败（调用方应降级）
     */
    public static function read(string $table, array $filter = []): ?array
    {
        $q = ['table' => $table, 'limit' => 200];
        if ($filter) { $k = array_key_first($filter); $q['where'] = $k . ':' . $filter[$k]; }
        $key = $table . '?' . http_build_query($q);
        if (isset(self::$cache[$key]) && self::$cache[$key]['exp'] > time()) {
            return self::$cache[$key]['data'];
        }
        try {
            require_once __DIR__ . '/EngineAuth.php';
            $headers = EngineAuth::signHeaders('GET', '/api/ref/read');
        } catch (Throwable $e) {
            self::recordFallback($table, 'sign_failed');
            return null;
        }
        $harr = ['Content-Type: application/json'];
        foreach ($headers as $hk => $hv) { $harr[] = "$hk: $hv"; }
        $url = self::base() . '/api/ref/read?' . http_build_query($q);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => $harr]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resp === false || $http !== 200) { self::recordFallback($table, 'http_' . $http); return null; }
        $d = json_decode((string) $resp, true);
        if (!is_array($d) || !($d['ok'] ?? false)) { self::recordFallback($table, 'bad_response'); return null; }
        $rows = (array) ($d['rows'] ?? []);
        self::$cache[$key] = ['data' => $rows, 'exp' => time() + self::TTL];
        return $rows;
    }
    /** 分类字典：id → 名称（引用失败返回 null，由调用方降级） */
    public static function nameById(string $table, int $id): ?string
    {
        $rows = self::read($table);
        if (!is_array($rows)) return null;
        foreach ($rows as $r) { if ((int)($r['id'] ?? 0) === $id) return (string)($r['name'] ?? ''); }
        return '';
    }

    /** 分类字典：名称 → id（引用失败返回 null，由调用方降级） */
    public static function idByName(string $table, string $name): ?int
    {
        $rows = self::read($table);
        if (!is_array($rows)) return null;
        foreach ($rows as $r) { if (trim((string)($r['name'] ?? '')) === trim($name)) return (int)($r['id'] ?? 0); }
        return 0;
    }
    /** 📉 降级计量：引用不成功时记一笔（表不存在则懒建）。绝不抛错、绝不影响主流程。 */
    private static function recordFallback(string $table, string $reason): void
    {
        try {
            $pdo = Database::pdo();
            $pdo->exec("CREATE TABLE IF NOT EXISTS ref_fallback_hit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tbl TEXT NOT NULL,
                reason TEXT NOT NULL,
                at TEXT NOT NULL
            )");
            $pdo->prepare('INSERT INTO ref_fallback_hit (tbl,reason,at) VALUES (?,?,?)')
                ->execute([$table, mb_substr($reason, 0, 40), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { /* 计量失败不影响业务 */ }
    }
}
