<?php
/**
 * 鲜锋 · 数据源配置中心（连接信息只走环境变量，禁止写死）
 * 2026-12-01 老路拍板：pgsql 是正式环境，sqlite 是测试环境；单写 pgsql。
 *
 * env 变量（全部可选，缺省退回测试环境 sqlite）：
 *   XF_DB_DRIVER   = sqlite | pgsql       默认 sqlite（零影响，显式设 pgsql 才切正式）
 *   XF_PG_HOST     = 10.2.0.50            默认 127.0.0.1
 *   XF_PG_PORT     = 5432                 默认 5432
 *   XF_PG_DB       = xianfeng             默认按引擎目录名
 *   XF_PG_USER     = xfadmin              默认 ''
 *   XF_PG_PASS     = <secret>             默认 ''（无密码则不连，报错明确）
 *   XF_PG_SSLMODE  = disable|require      默认 disable
 *   XF_SQLITE_PATH = /abs/path/x.db       默认 data/<engine>.db
 */
if (class_exists('DataSource', false)) { return; }

final class DataSource
{
    private static function env(string $k, string $d = ''): string
    {
        $v = getenv($k);
        return ($v === false || $v === '') ? $d : $v;
    }

    /** 当前驱动：sqlite（测试/默认）或 pgsql（正式） */
    public static function driver(): string
    {
        return strtolower(self::env('XF_DB_DRIVER', 'sqlite')) === 'pgsql' ? 'pgsql' : 'sqlite';
    }

    public static function isPg(): bool
    {
        return self::driver() === 'pgsql';
    }

    /** 引擎名（core 的上一级目录名），用于默认库名/文件名 */
    public static function engineName(): string
    {
        return basename(dirname(__DIR__));
    }

    /** SQLite 测试库绝对路径 */
    public static function sqlitePath(): string
    {
        $p = self::env('XF_SQLITE_PATH');
        return $p !== '' ? $p : dirname(__DIR__) . '/data/' . self::engineName() . '.db';
    }

    /** PostgreSQL DSN */
    public static function pgDsn(): string
    {
        $host = self::env('XF_PG_HOST', '127.0.0.1');
        $port = self::env('XF_PG_PORT', '5432');
        $db   = self::env('XF_PG_DB', self::engineName());
        $ssl  = self::env('XF_PG_SSLMODE', 'disable');
        return "pgsql:host={$host};port={$port};dbname={$db};sslmode={$ssl}";
    }

    public static function pgUser(): string { return self::env('XF_PG_USER'); }
    public static function pgPass(): string { return self::env('XF_PG_PASS'); }

    /** 组装 PDO 选项（统一异常模式 + 关联数组） */
    public static function options(): array
    {
        $opts = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        /* 性能 S1（2026-12-10）：PG 连接实测 78ms/次（TCP+认证），
           FCGI worker 生命周期内复用 ⇒ 1.56ms（实测 50×；端到端 100×）。
           仅 PG 模式开启；SQLite 零影响。XF_PG_PERSISTENT=0 可关闭。 */
        if (self::isPg() && self::env('XF_PG_PERSISTENT', '1') !== '0') {
            $opts[PDO::ATTR_PERSISTENT] = true;
        }
        return $opts;
    }

    /** 连接摘要（脱敏，供日志/健康检查显示；不含密码） */
    public static function label(): string
    {
        return self::isPg()
            ? 'pgsql://' . self::env('XF_PG_USER') . '@' . self::env('XF_PG_HOST', '127.0.0.1') . ':' . self::env('XF_PG_PORT', '5432') . '/' . self::env('XF_PG_DB', self::engineName())
            : 'sqlite:' . self::sqlitePath();
    }
}
