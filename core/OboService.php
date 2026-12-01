<?php
/* 🪪 OboService（鲜锋侧副本）· 验 AI 调用的发起人签名（K0）
 * 与策元同算法：HMAC(secret, ts|actor)；仅服务端持密钥，客户端不可伪造。 */
require_once __DIR__ . '/Config.php';

class OboService
{
    private static function secret(): string
    {
        $cfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        return (string) ($cfg['secret'] ?? 'xianfeng-engine');
    }

    public static function verify(?string $actor, ?string $ts, ?string $sig, int $skew = 300): ?string
    {
        $actor = trim((string) $actor);
        if ($actor === '' || !preg_match('/^[\w@.:-]{1,64}$/u', $actor)) { return null; }
        $t = (int) $ts;
        if ($t <= 0 || abs(time() - $t) > $skew) { return null; }
        $expect = hash_hmac('sha256', $t . '|' . $actor, self::secret());
        return hash_equals($expect, (string) $sig) ? $actor : null;
    }

    public static function fromServer(): ?string
    {
        return self::verify($_SERVER['HTTP_X_ACT_AS'] ?? '', $_SERVER['HTTP_X_ACT_TS'] ?? '', $_SERVER['HTTP_X_ACT_SIG'] ?? '');
    }
}
