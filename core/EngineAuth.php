<?php
/**
 * 鲜锋 · EngineAuth（引擎互访签名鉴权，双引擎共用）
 * 签名：hmac_sha256(secret, ts|nonce|method|path|sha256(body))
 * 防重放：ts 窗口 300s + nonce 一次性（临时表校验）
 * 客户端：EngineAuth::signHeaders($method, $path, $body)
 * 服务端：EngineAuth::verify($method, $path, $body, $headers) → bool
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class EngineAuth`（平台级治本）。 */
if (class_exists('EngineAuth', false)) { return; }


class EngineAuth
{
    private static function cfg(): array
    {
        $file = dirname(__DIR__, 1) . '/config/engines.php';
        return is_file($file) ? (require $file) : ['enabled' => false, 'secret' => '', 'ttl' => 300];
    }

    /** 客户端：生成签名头 */
    public static function signHeaders(string $method, string $path, string $body = ''): array
    {
        $c = self::cfg();
        $ts = time();
        $nonce = bin2hex(random_bytes(8));
        $sign = hash_hmac('sha256', $ts . '|' . $nonce . '|' . strtoupper($method) . '|' . $path . '|' . hash('sha256', $body), (string) $c['secret']);
        return [
            'X-Sig-Ts'    => (string) $ts,
            'X-Sig-Nonce' => $nonce,
            'X-Sig-Sign'  => $sign,
        ];
    }

    /** 服务端：校验签名（时间戳窗口 + HMAC 比对） */
    public static function verify(string $method, string $path, string $body = '', array $headers = []): bool
    {
        $c = self::cfg();
        if (empty($c['enabled'])) {
            return true; // 未启用则放行（开发模式）
        }
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower((string) $k)] = $v;
        }
        $ts = (int) ($norm['x-sig-ts'] ?? 0);
        $nonce = (string) ($norm['x-sig-nonce'] ?? '');
        $sign = (string) ($norm['x-sig-sign'] ?? '');
        if ($ts <= 0 || $nonce === '' || $sign === '') {
            return false;
        }
        if (abs(time() - $ts) > (int) $c['ttl']) {
            return false; // 时间戳超窗（防重放）
        }
        $expect = hash_hmac('sha256', $ts . '|' . $nonce . '|' . strtoupper($method) . '|' . $path . '|' . hash('sha256', $body), (string) $c['secret']);
        if (!hash_equals($expect, $sign)) {
            return false;
        }
        // nonce 一次性（防重放）：INSERT OR IGNORE 影响 0 行 = nonce 已用过
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare('INSERT OR IGNORE INTO sig_nonces (nonce, used_at) VALUES (?, ?)');
            $st->execute([$nonce, time()]);
            if ($st->rowCount() === 0) {
                return false; // nonce 已存在（重放请求）
            }
            $pdo->exec('DELETE FROM sig_nonces WHERE used_at < ' . (int) (time() - 600));
        } catch (Throwable $e) {
            // nonce 表不可用时仅靠时间戳窗口（降级）
        }
        return true;
    }
}
