<?php
/* ============================================================
 * Totp · 双因素认证（RFC 6238 标准实现，零依赖）
 * ------------------------------------------------------------
 * 能力：
 *  1. 密钥生成：random_bytes(20) → Base32 编码（32 字符）
 *  2. OTP 计算：HMAC-SHA1(secret, counter 8字节大端) → dynamic truncation → 6 位
 *  3. 验证：±1 步容差（30 秒窗口）
 *  4. otpauth URI：供 Google Authenticator / 微信小程序等扫码录入
 * 兼容：RFC 6238 官方测试向量（SHA1/6 位）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Totp`（平台级治本）。 */
if (class_exists('Totp', false)) { return; }

final class Totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const PERIOD = 30;   // 30 秒一个窗口
    public const DIGITS = 6;    // 6 位验证码

    /* ================= Base32（RFC 4648） ================= */

    public static function base32Encode(string $bin): string
    {
        $out = '';
        $bits = 0; $val = 0;
        for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
            $val = ($val << 8) | ord($bin[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $out .= self::BASE32[($val >> ($bits - 5)) & 31];
                $bits -= 5;
            }
        }
        if ($bits > 0) { $out .= self::BASE32[($val << (5 - $bits)) & 31]; }
        return $out; // 无 padding（标准 TOTP 密钥常省略 =）
    }

    public static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
        $out = '';
        $bits = 0; $val = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $val = ($val << 5) | strpos(self::BASE32, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $out .= chr(($val >> ($bits - 8)) & 0xFF);
                $bits -= 8;
            }
        }
        return $out;
    }

    /* ================= 密钥 / OTP ================= */

    /** 生成 Base32 密钥（20 字节 → 32 字符，加密安全随机） */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** 计算某时刻的 OTP（6 位） */
    public static function codeAt(string $secret, int $timestamp): string
    {
        $counter = (int) floor($timestamp / self::PERIOD);
        $msg = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF); // 8 字节大端
        $hash = hash_hmac('sha1', $msg, self::base32Decode($secret), true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $bin = ((ord($hash[$offset]) & 0x7F) << 24) | ((ord($hash[$offset + 1]) & 0xFF) << 16)
             | ((ord($hash[$offset + 2]) & 0xFF) << 8) | (ord($hash[$offset + 3]) & 0xFF);
        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** 当前 OTP */
    public static function currentCode(string $secret): string
    {
        return self::codeAt($secret, time());
    }

    /** 验证：±1 步容差（防时钟漂移），通过返回 true */
    public static function verify(string $secret, string $code, int $tolerance = 1): bool
    {
        $code = trim($code);
        if ($code === '' || !preg_match('/^\d{' . self::DIGITS . '}$/', $code)) { return false; }
        $now = time();
        for ($i = -$tolerance; $i <= $tolerance; $i++) {
            if (hash_equals(self::codeAt($secret, $now + $i * self::PERIOD), $code)) { return true; }
        }
        return false;
    }

    /* ================= otpauth URI ================= */

    /** 生成扫码 URI（Authenticator 录入用） */
    public static function otpauthUri(string $secret, string $account, string $issuer = '鲜锋工作台'): string
    {
        $label = rawurlencode($issuer . ':' . $account);
        return 'otpauth://totp/' . $label
            . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }
}
