<?php
/**
 * 鲜锋 · SSO 单点登录服务（多服务器 + SQLite/PostgreSQL）
 *
 * 五引擎统一认证：
 *   鲜锋(portal/sqlite) → 智味(plm/sqlite) → 策元(ontology/sqlite)
 *   → 铸实(zhushi/sqlite) → 灵萃(bi/pgsql)
 *
 * 工作方式：
 *   1. 用户在 Portal 登录 → 获得 portal_user session
 *   2. 访问引擎页面 → 前端调 /api/sso-ticket?engine=plm&url=/recipes
 *   3. Portal 用 HMAC 签名生成 ticket → 写入引擎的 sso_tickets 表
 *   4. 前端带 ticket 跳转 → 引擎 /api/v1/sso/consume 验证 ticket → 创建引擎 session → 跳转目标页
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class SsoService`（平台级治本）。 */
if (class_exists('SsoService', false)) { return; }

class SsoService
{
    private static array $cfg = [];
    private static array $dbs = []; // ['engine_key' => PDO]

    /** 加载配置 */
    private static function cfg(): array
    {
        if (!self::$cfg) {
            $path = __DIR__ . '/../config/sso.php';
            self::$cfg = is_file($path) ? (require $path) : ['enabled' => false, 'engines' => []];
        }
        return self::$cfg;
    }

    /** 获取引擎配置 */
    public static function engine(string $key): ?array
    {
        return self::cfg()['engines'][$key] ?? null;
    }

    /** 列出所有已启用的引擎 */
    public static function engines(): array
    {
        return self::cfg()['engines'] ?? [];
    }

    /** 列出所有活跃引擎（非reserved） */
    public static function activeEngines(): array
    {
        $active = [];
        foreach (self::engines() as $key => $cfg) {
            if (empty($cfg['reserved'])) $active[$key] = $cfg;
        }
        return $active;
    }

    /**
     * SSO 登录端点是否已就绪（P0-3 · fail-closed 闸 · 掘其用 2026-10-27）
     *
     * 背景（实测 · 不是推测）：`issueTicket()` 签出的 sso_url 指向 `<引擎>/api/v1/sso/login`，
     *   而该端点 **三引擎均未实现** —— `curl /api/v1/sso/login?ticket=x` 实测
     *   8080 → 404、8082 → 404、8083 → 401（被 API 闸挡住，同样不可用）。
     *   ⇒ 下发的链接必然打不开；前端 iframe 曾因此指向 404 页（"看着能用的假能力"）。
     *
     * 口径（B.10.2 一切皆可配置，不写死）：
     *   · 全局：`config/sso.php` 的 `endpoint_ready`（**默认 false = 未就绪**）
     *   · 单引擎：`engines.<key>.endpoint_ready`（灰度：某个引擎的端点先补好可单独开）
     *   ⇒ 补端点（另立卡）后**打开开关即恢复下发，无需再改代码**。
     */
    public static function loginEndpointReady(string $engine = ''): bool
    {
        $cfg = self::cfg();
        if (empty($cfg['enabled'])) return false;
        if (!empty($cfg['endpoint_ready'])) return true;
        if ($engine !== '') {
            $eng = self::engine($engine);
            if ($eng && !empty($eng['endpoint_ready'])) return true;
        }
        return false;
    }

    /** 连接到引擎的数据库（SQLite 或 PostgreSQL） */
    private static function db(string $engineKey): ?PDO
    {
        if (isset(self::$dbs[$engineKey])) return self::$dbs[$engineKey];

        $eng = self::engine($engineKey);
        if (!$eng) return null;

        try {
            if ($eng['db_type'] === 'sqlite') {
                $path = (string) ($eng['db_path'] ?? '');
                /* 🔒 P0-3 拆陷阱（掘其用 2026-10-27）：**缺库文件一律 return null，禁止 touch / 建库**。
                   原实现：`touch($path)` + `new PDO("sqlite:$path")` ⇒ 谁先补 SSO 端点，谁就先在
                   **错误路径造出一个空库**（本引擎 config/sso.php 的 xianfeng peer 走相对路径
                   `data/xianfeng.db`，在该文件缺失的部署上会 touch 出空库 + sso_tickets 表），
                   日后还会被误当真库 —— 比直接报错更坏。
                   现状说明：`db()` 当前**零调用者**（`grep -c self::db = 0`，不含括号 ⇒ 全类无内部调用）⇒ 本处是拆"未来的坑"，
                   不是治"现在的病"；但陷阱留着，下一个补端点的人一定踩。
                   缺库属**配置错**，必须显式暴露（error_log），不得静默降级。 */
                if ($path === '' || !is_file($path)) {
                    error_log("SsoService: 引擎 {$engineKey} 的 SQLite 库文件不存在（{$path}），拒绝自动建库，返回 null");
                    return null;
                }
                $pdo = new PDO("sqlite:$path");
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec('PRAGMA journal_mode=WAL');
            } elseif ($eng['db_type'] === 'pgsql') {
                $dsn = sprintf(
                    'pgsql:host=%s;port=%d;dbname=%s',
                    $eng['db_host'] ?? '127.0.0.1',
                    (int) ($eng['db_port'] ?? 5432),
                    $eng['db_name'] ?? 'bi_db'
                );
                $pdo = new PDO($dsn, $eng['db_user'] ?? '', $eng['db_pass'] ?? '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
            } else {
                return null;
            }

            // 自动创建 sso_tickets 表
            self::initTicketsTable($pdo, $eng['db_type']);
            self::$dbs[$engineKey] = $pdo;
            return $pdo;
        } catch (PDOException $e) {
            error_log("SsoService: 无法连接引擎 {$engineKey} 的数据库 - " . $e->getMessage());
            return null;
        }
    }

    /** 初始化 sso_tickets 表（兼容 SQLite 和 PostgreSQL） */
    private static function initTicketsTable(PDO $pdo, string $dbType): void
    {
        if ($dbType === 'sqlite') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS sso_tickets (
                ticket      TEXT PRIMARY KEY,
                username    TEXT NOT NULL,
                display     TEXT DEFAULT '',
                role        TEXT DEFAULT '',
                engine      TEXT DEFAULT '',
                target_url  TEXT DEFAULT '',
                created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
                consumed    INTEGER DEFAULT 0
            )");
            // 自动补全缺失列（兼容旧表）
            foreach (['display' => "TEXT DEFAULT ''", 'role' => "TEXT DEFAULT ''", 'engine' => "TEXT DEFAULT ''", 'target_url' => "TEXT DEFAULT ''", 'consumed' => 'INTEGER DEFAULT 0', 'expires_at' => 'DATETIME'] as $col => $def) {
                $has = $pdo->query("SELECT COUNT(*) FROM pragma_table_info('sso_tickets') WHERE name='$col'")->fetchColumn();
                if ($has == 0) { $pdo->exec("ALTER TABLE sso_tickets ADD COLUMN $col $def"); }
            }
        } elseif ($dbType === 'pgsql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS sso_tickets (
                ticket      VARCHAR(128) PRIMARY KEY,
                username    VARCHAR(60) NOT NULL,
                display     VARCHAR(120) DEFAULT '',
                role        VARCHAR(20) DEFAULT '',
                engine      VARCHAR(20) DEFAULT '',
                target_url  VARCHAR(500) DEFAULT '',
                created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                consumed    SMALLINT DEFAULT 0
            )");
            foreach (['display' => "VARCHAR(120) DEFAULT ''", 'role' => "VARCHAR(20) DEFAULT ''", 'engine' => "VARCHAR(20) DEFAULT ''", 'consumed' => 'SMALLINT DEFAULT 0'] as $col => $def) {
                try { $pdo->exec("ALTER TABLE sso_tickets ADD COLUMN IF NOT EXISTS $col $def"); } catch (Throwable $e) {}
            }
        }
    }

    /**
     * 签发 ticket（签名模式：不需要写目标引擎DB，引擎用共享secret验证签名即可）
     *
     * ticket格式: base64(json).HMAC_SHA256_signature
     * payload: {username, display, role, ts, ttl}
     *
     * @param string $engine     目标引擎（zhiwei/ceyuan/zhushi/lingcui）
     * @param string $username   用户名
     * @param string $display    显示名
     * @param string $role       角色
     * @param string $redirect   目标URL（如 /recipes）
     * @return array
     */
    public static function issueTicket(string $engine, string $username, string $display, string $role, string $redirect): array
    {
        $cfg = self::cfg();
        if (empty($cfg['enabled'])) {
            return ['ok' => false, 'error' => 'SSO 未启用'];
        }

        $eng = self::engine($engine);
        if (!$eng) {
            return ['ok' => false, 'error' => "未知引擎: $engine"];
        }

        if (!empty($eng['reserved'])) {
            return ['ok' => false, 'error' => "引擎 {$eng['name']} 尚未激活"];
        }

        /* 🔒 P0-3 兜底闸（掘其用 2026-10-27）：**本方法是全站唯一发 sso_url 的地方**，
           故在此处保证"端点未就绪则绝不下发死链"。路由层另有显式判（双保险），
           即便未来新增调用方，也拿不到必然 404 的地址。 */
        if (!self::loginEndpointReady($engine)) {
            return [
                'ok'    => false,
                'code'  => 'SSO_NOT_READY',
                'error' => "单点登录未启用：目标引擎（{$eng['name']}）的 SSO 登录端点尚未实现，请直连打开",
            ];
        }

        $secret = $eng['secret'] ?? $cfg['secret'];
        $ttl = $cfg['ttl'] ?? 60;
        $ts = time();

        // 构建载荷
        $payload = [
            'username' => $username,
            'display'  => $display,
            'role'     => $role,
            'ts'       => $ts,
            'ttl'      => $ttl,
            'engine'   => $engine,
        ];
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $payloadBase64 = rtrim(strtr(base64_encode($payloadJson), '+/', '-_'), '=');

        // HMAC-SHA256 签名
        $signature = hash_hmac('sha256', $payloadBase64, $secret);

        // 组合 ticket: payload.signature
        $ticket = $payloadBase64 . '.' . $signature;

        // 构建 SSO 登录 URL
        $base = $eng['base_url'];
        // 引擎的SSO登录端点 + 密码验证（引擎自己的admin密码）
        $ssoUrl = "$base/api/v1/sso/login?ticket=" . rawurlencode($ticket) . "&redirect=" . rawurlencode($redirect);

        return ['ok' => true, 'ticket' => $ticket, 'sso_url' => $ssoUrl, 'ttl' => $ttl];
    }

    /**
     * 验证 ticket（由目标引擎调用）
     * 引擎有自己的登录密码，双重验证：
     *   1. 验证ticket签名（防伪造）
     *   2. 验证引擎登录密码（引擎自身权限控制）
     *
     * @param string $engine    引擎标识
     * @param string $ticket    票据（payload.signature）
     * @param string $password  引擎登录密码（引擎自己的admin密码）
     * @return array|null
     */
    public static function verifyTicket(string $engine, string $ticket, string $password = ''): ?array
    {
        $eng = self::engine($engine);
        if (!$eng) return null;

        $secret = $eng['secret'] ?? self::cfg()['secret'];

        // 拆分 ticket
        $parts = explode('.', $ticket, 2);
        if (count($parts) !== 2) return null;

        [$payloadBase64, $signature] = $parts;

        // 验证签名
        $expectedSig = hash_hmac('sha256', $payloadBase64, $secret);
        if (!hash_equals($expectedSig, $signature)) return null;

        // 解码载荷
        $payloadJson = base64_decode(strtr($payloadBase64, '-_', '+/'));
        $payload = json_decode($payloadJson, true);
        if (!$payload) return null;

        // 验证TTL
        $ts = (int) ($payload['ts'] ?? 0);
        $ttl = (int) ($payload['ttl'] ?? 60);
        if (time() - $ts > $ttl) return null;

        // 验证引擎（防止跨引擎ticket）
        if (($payload['engine'] ?? '') !== $engine) return null;

        // ⚠️ 密码验证：引擎端实现，Portal只是生成签名ticket
        // 引擎在 /api/v1/sso/login 中额外验证自己的登录密码

        return [
            'username' => $payload['username'],
            'display'  => $payload['display'],
            'role'     => $payload['role'],
            'engine'   => $payload['engine'],
        ];
    }

    /**
     * 生成引擎的 SSO 登录端点响应（供各引擎调用）
     * 引擎在 /api/v1/sso/login 中：
     *   1. 调用此方法验证ticket
     *   2. 验证return为非null后，再验证引擎登录密码
     *   3. 创建引擎session → 302跳转目标页
     */
    public static function handleLogin(string $engine, string $ticket, string $redirect, string $password): ?string
    {
        $user = self::verifyTicket($engine, $ticket, $password);
        if (!$user) return null;

        // 验证引擎登录密码（引擎端自行实现）
        // 此处只返回用户信息，由引擎端创建session

        return $redirect;
    }

    /**
     * 检查引擎连接状态
     * @return array 各引擎的连接状态
     */
    public static function healthCheck(): array
    {
        $status = [];
        foreach (self::engines() as $key => $eng) {
            $host = parse_url($eng['base_url'], PHP_URL_HOST) ?: '127.0.0.1';
            $port = (int) (parse_url($eng['base_url'], PHP_URL_PORT) ?: 80);
            $fp = @fsockopen($host, $port, $errno, $errstr, 1);
            $status[$key] = [
                'name'    => $eng['name'],
                'db_type' => $eng['db_type'],
                'ok'      => $fp !== false || !empty($eng['reserved']),
                'url'     => $eng['base_url'],
            ];
            if ($fp) fclose($fp);
        }
        return $status;
    }
}
