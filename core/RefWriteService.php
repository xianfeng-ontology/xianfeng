<?php
/**
 * RefWriteService — 跨引擎写入客户端（鲜锋/智味 · G1 写迁移，2026-10-27）
 * ============================================================================
 * 与 RefReadService 同源范式：读配置 base、EngineAuth 签名、失败返回 null。
 * 但**写不允许静默丢失**：
 *   · 返回 null ⇒ 调用方必须**降级本地写 + error_log 留痕**（并计入 ref_fallback_hit 的姊妹表）；
 *   · 这样"迁移期"业务不断，等观测到降级=0 再删本地副本。
 */
if (class_exists('RefWriteService', false)) { return; }

final class RefWriteService
{
    private static function base(): string
    {
        static $base = null;
        if ($base !== null) return $base;
        try {
            $f = dirname(__DIR__) . '/config/engines.php';
            $cfg = is_file($f) ? (require $f) : [];
            $b = (string) ($cfg['peers']['ceyuan'] ?? '');
            $base = $b !== '' ? rtrim($b, '/') : 'http://127.0.0.1:8083';
        } catch (Throwable $e) { $base = 'http://127.0.0.1:8083'; }
        return $base;
    }

    /** @return array|null null=远端失败（调用方降级本地） */
    public static function call(array $payload): ?array
    {
        try {
            require_once __DIR__ . '/EngineAuth.php';
            $path = '/api/ref/write';
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $headers = EngineAuth::signHeaders('POST', $path, $body);
        } catch (Throwable $e) { return null; }
        $harr = ['Content-Type: application/json'];
        foreach ($headers as $k => $v) { $harr[] = "$k: $v"; }
        $ch = curl_init(self::base() . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $harr, CURLOPT_POSTFIELDS => $body,
        ]);
        $raw = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false || $http !== 200) return null;
        $d = json_decode((string)$raw, true);
        return (is_array($d) && ($d['ok'] ?? false)) ? $d : null;
    }

    /** 插入一行；失败返回 null（调用方降级本地） */
    public static function insert(string $table, array $row, array $dedupe = []): ?int
    {
        $r = self::call(['table' => $table, 'action' => 'insert', 'row' => $row, 'dedupe' => $dedupe]);
        if ($r === null) return null;
        return (int)($r['id'] ?? 0);
    }

    /** 更新；返回受影响行数，失败返回 null */
    public static function update(string $table, int $id, array $fields, array $require = []): ?int
    {
        $r = self::call(['table' => $table, 'action' => 'update', 'id' => $id, 'fields' => $fields, 'require' => $require]);
        if ($r === null) return null;
        return (int)($r['affected'] ?? 0);
    }

    /** 删除；返回受影响行数，失败返回 null */
    public static function delete(string $table, int $id): ?int
    {
        $r = self::call(['table' => $table, 'action' => 'delete', 'id' => $id]);
        if ($r === null) return null;
        return (int)($r['affected'] ?? 0);
    }
}
