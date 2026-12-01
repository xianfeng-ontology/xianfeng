<?php
/**
 * 鲜锋 · QueryStudioService（报表工坊：SQL 定义驱动——无代码，管理员定义/AI 生成，可发布只读 API）
 * 安全铁律：只读白名单（仅 SELECT/WITH，禁写语句）；SQL 只在服务端，不暴露前端
 * 列配置：字段/表头/类型/宽度/分组/聚合——自动推断 + 手工调整
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class QueryStudioService`（平台级治本）。 */
if (class_exists('QueryStudioService', false)) { return; }


class QueryStudioService
{
    /** 目标引擎库路径（SQLite 现役） */
    public static function engineDb(string $engine): string
    {
        return match ($engine) {
            'ceyuan' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db',
            'xianfeng'   => 'D:/wnmp/WWW/xianfeng/data/xianfeng.db',
            default    => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db',
        };
    }

    /* ═══ 🔒 只读通道（跨数据库可移植 · 2026-09-16 掘其用 · 老路：「将来迁 PG，也需要只读」） ═══
       定性：本通道【连接层】真只读——不以文本白名单作唯一保证（原实现可被注释粘连关键字绕过，已证伪）。
       · SQLite（现役）：SQLITE_OPEN_READONLY 打开 + PRAGMA query_only=1（双保险）
       · PostgreSQL（迁移就绪）：DSN 走 `pgsql:`；会话强制只读
         （SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY + default_transaction_read_only=on），
         且【必须】配只读账号（DBA 侧最小权限授权）
       · DSN 覆盖：环境变量 DSH_DB_DSN_<ENGINE> / DSH_DB_USER_<ENGINE> / DSH_DB_PASS_<ENGINE>
         （<ENGINE> = CEYUAN|XIANFENG|ZHIWEI）；未提供则回落 SQLite 文件路径
       · 复跑判据：openReadOnly() 后 SQLite `PRAGMA query_only` 必须 = 1 / PG `SHOW transaction_read_only` 必须 = on；
         且须做"写语句在只读连接上必被拒"的反证（证据见交付件） */
    public static function engineDsn(string $engine, ?string $sqliteFileOverride = null): array
    {
        $key = strtoupper((string) preg_replace('/[^a-z]/i', '', $engine));
        $dsn = (string) (getenv('DSH_DB_DSN_' . $key) ?: '');
        if ($dsn !== '') {
            return [$dsn, (string) (getenv('DSH_DB_USER_' . $key) ?: ''), (string) (getenv('DSH_DB_PASS_' . $key) ?: '')];
        }
        return ['sqlite:' . ($sqliteFileOverride ?: self::engineDb($engine)), '', ''];
    }

    /** 开【只读】连接：连接层强制 + 事务级兜底（写语句在此连接上必被拒） */
    public static function openReadOnly(string $engine = 'zhiwei', ?string $sqliteFileOverride = null): PDO
    {
        [$dsn, $user, $pass] = self::engineDsn($engine, $sqliteFileOverride);
        $isSqlite = str_starts_with($dsn, 'sqlite:');
        if ($isSqlite) {
            $file = substr($dsn, strlen('sqlite:'));
            if (!is_file($file)) { throw new RuntimeException('引擎库不存在：' . $file); }
        }
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        if ($isSqlite && defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) {
            $opts[constant('PDO::SQLITE_ATTR_OPEN_FLAGS')] = 1; /* SQLITE_OPEN_READONLY */
        }
        $pdo = ($user !== '' || $pass !== '') ? new PDO($dsn, $user, $pass, $opts) : new PDO($dsn, null, null, $opts);
        if ($isSqlite) {
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec('PRAGMA query_only = 1');
        } else {
            $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
            $pdo->exec('SET default_transaction_read_only = on');
        }
        return $pdo;
    }

    /** 只读自证（验收/运维可复跑）：SQLite 读 query_only / PG 读 transaction_read_only */
    public static function readOnlyProof(PDO $pdo): array
    {
        $drv = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($drv === 'sqlite') {
            $v = (string) $pdo->query('PRAGMA query_only')->fetchColumn();
            return ['driver' => 'sqlite', 'query_only' => $v, 'read_only' => ($v === '1')];
        }
        try {
            $v = (string) $pdo->query('SHOW transaction_read_only')->fetchColumn();
            return ['driver' => $drv, 'transaction_read_only' => $v, 'read_only' => ($v === 'on')];
        } catch (Throwable $e) {
            return ['driver' => $drv, 'read_only' => false, 'error' => $e->getMessage()];
        }
    }

    /** 只读校验（铁律：报表工坊只能读，绝不写）
     *  2026-09-16 掘其用：判据【统一走 core/QueryExecutor::validateSql】——剥注释 → 剥字符串字面量 →
     *  单语句 → 首词 SELECT/WITH → DDL/DML 黑名单。取代原"就地正则"实现：
     *  原实现要求关键字前是 行首/分号/空白，可在关键字之前插入一个块注释即可绕过（如 WITH 子句与 INSERT 之间夹注释），已实证放行 ⇒ 已证伪。 */
    public static function assertReadOnly(string $sql): void
    {
        if (!class_exists('QueryExecutor', false)) { require_once __DIR__ . '/../../core/QueryExecutor.php'; }
        try {
            QueryExecutor::validateSql($sql);
        } catch (Throwable $e) {
            throw new RuntimeException('只读校验未通过：' . $e->getMessage(), 0, $e);
        }
    }

    /** 创建视图白名单校验（唯一允许的写操作：CREATE VIEW ... AS SELECT/WITH；禁其他一切写） */
    public static function assertCreateView(string $sql): bool
    {
        $clean = strtolower(trim((string) preg_replace('/\s+/', ' ', $sql)));
        if (!preg_match('/^create\s+view\s+(if\s+not\s+exists\s+)?[a-z_][a-z0-9_]*\s+as\s+(select|with)\b/i', $clean)) {
            throw new RuntimeException('仅允许 CREATE VIEW 名称 AS SELECT/WITH（建视图专用）');
        }
        foreach (['insert', 'update', 'delete', 'drop', 'alter', 'replace', 'truncate', 'attach', 'detach', 'vacuum', 'reindex', 'pragma', ';'] as $kw) {
            if (preg_match('/(?:^|[;\s])' . $kw . '\b/i', $clean)) {
                throw new RuntimeException('建视图语句包含被禁止的关键字：' . $kw);
            }
        }
        return true;
    }

    /** 创建视图（报表工坊唯一写能力：视图 = 可复用报表数据源） */
    public static function createView(string $sql, string $engine = 'zhiwei'): array
    {
        try {
            self::assertCreateView($sql);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $db = self::engineDb($engine);
        if (!is_file($db)) {
            return ['ok' => false, 'error' => '引擎库不存在：' . $db];
        }
        try {
            $pdo = new PDO('sqlite:' . $db);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec($sql);
            /* 提取视图名 */
            $name = '';
            if (preg_match('/create\s+view\s+(?:if\s+not\s+exists\s+)?([a-z_][a-z0-9_]*)/i', $sql, $m)) { $name = $m[1]; }
            /* 视图列表（验证存在） */
            $views = [];
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='view' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $v) { $views[] = $v; }
            return ['ok' => true, 'view' => $name, 'views' => $views];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '创建视图失败：' . $e->getMessage()];
        }
    }

    /** 列出引擎库的视图（报表数据源选择用） */
    public static function listViews(string $engine = 'zhiwei'): array
    {
        try {
            $pdo = self::openReadOnly($engine);   /* 🔒 只读连接（跨库可移植 · PG 迁移时本查询改走 information_schema.views） */
            return $pdo->query("SELECT name FROM sqlite_master WHERE type='view' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** 执行只读查询 → 行 + 自动推断列 */
    public static function execute(string $sql, string $engine = 'zhiwei', int $maxRows = 1000): array
    {
        try {
            self::assertReadOnly($sql);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        try {
            $pdo = self::openReadOnly($engine);   /* 🔒 只读连接（连接层强制 · 跨库可移植） */
            $rows = $pdo->query($sql, PDO::FETCH_ASSOC)->fetchAll();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '执行失败：' . $e->getMessage()];
        }
        // 自动推断列（类型 + 列名）
        $columns = [];
        if ($rows) {
            foreach (array_keys($rows[0]) as $field) {
                $sample = null;
                foreach ($rows as $r) {
                    if (isset($r[$field]) && $r[$field] !== null && $r[$field] !== '') {
                        $sample = $r[$field];
                        break;
                    }
                }
                $type = 'text';
                if (is_int($sample) || is_float($sample) || (is_string($sample) && preg_match('/^-?\d+(\.\d+)?$/', $sample))) {
                    $type = 'number';
                } elseif (is_string($sample) && preg_match('#^\d{4}[-/]\d{1,2}[-/]\d{1,2}#', $sample)) {
                    $type = 'date';
                }
                $columns[] = ['field' => $field, 'header' => $field, 'type' => $type, 'width' => 120, 'group' => false, 'agg' => ''];
            }
        }
        return ['ok' => true, 'rows' => array_slice($rows, 0, $maxRows), 'columns' => $columns, 'count' => count($rows)];
    }

    /** 保存报表定义（SQL + 列配置） */
    public static function save(string $name, string $sql, string $engine, array $columns, string $desc = '', array $agOpts = []): array
    {
        if (trim($name) === '' || trim($sql) === '') {
            return ['ok' => false, 'error' => '名称和 SQL 必填'];
        }
        self::assertReadOnly($sql);
        $cleanCols = array_map(function ($c) {
            return [
                'field' => (string) ($c['field'] ?? ''), 'header' => (string) ($c['header'] ?? ($c['field'] ?? '')),
                'type' => (string) ($c['type'] ?? 'text'), 'width' => (int) ($c['width'] ?? 120),
                'group' => !empty($c['group']), 'agg' => (string) ($c['agg'] ?? ''),
            ];
        }, array_slice($columns, 0, 40));
        $st = Database::pdo()->prepare('INSERT INTO reports (name, description, engine, sql_text, columns, status, ag_opts, created_by) VALUES (?,?,?,?,?,?,?,?)');
        $st->execute([trim($name), mb_substr($desc, 0, 300), $engine, $sql, json_encode($cleanCols, JSON_UNESCAPED_UNICODE), 'draft', json_encode($agOpts, JSON_UNESCAPED_UNICODE), currentUser()['username'] ?? 'system']);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** 运行报表定义 */
    public static function run(int $id): array
    {
        $r = self::find($id);
        if (!$r) {
            return ['ok' => false, 'error' => '报表不存在'];
        }
        $res = self::execute($r['sql_text'], $r['engine']);
        if (!$res['ok']) {
            return $res;
        }
        // 应用定义列配置（表头/类型/分组/聚合）
        $defCols = json_decode((string) $r['columns'], true) ?: [];
        $byField = [];
        foreach ($defCols as $c) {
            $byField[$c['field']] = $c;
        }
        foreach ($res['columns'] as &$col) {
            if (isset($byField[$col['field']])) {
                $col = array_merge($col, array_intersect_key($byField[$col['field']], array_flip(['header', 'type', 'width', 'group', 'agg'])));
            }
        }
        unset($col);
        $agOpts = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
        return ['ok' => true, 'rows' => $res['rows'], 'columns' => $res['columns'], 'count' => $res['count'], 'report' => ['id' => $r['id'], 'name' => $r['name'], 'ag_opts' => $agOpts]];
    }

    /** 发布只读 API（/api/reports/{id}/data —— 签名可调，铁律只读） */
    public static function publish(int $id): array
    {
        $r = self::find($id);
        if (!$r) {
            return ['ok' => false, 'error' => '报表不存在'];
        }
        $api = '/api/reports/' . $id . '/data';
        $st = Database::pdo()->prepare("UPDATE reports SET status = 'published', published_api = ? WHERE id = ?");
        $st->execute([$api, $id]);
        return ['ok' => true, 'api' => $api, 'message' => '已发布为只读 API（引擎签名可调）'];
    }

    /** 报表列表 */
    public static function list(): array
    {
        return Database::pdo()->query('SELECT id, name, description, engine, status, published_api, created_by, created_at FROM reports ORDER BY id DESC LIMIT 50')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM reports WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** 删除报表（软删：仅移除台账，不碰数据） */
    public static function remove(int $id): array
    {
        Database::pdo()->prepare('DELETE FROM reports WHERE id = ?')->execute([$id]);
        return ['ok' => true];
    }

    /** AI 生成：自然语言 → SQL + 列配置（真 LLM 自动升级；模拟驱动走规则模板） */
    public static function aiGenerate(string $naturalLang): array
    {
        $nl = trim($naturalLang);
        if ($nl === '') {
            return ['ok' => false, 'error' => '请描述你想查什么'];
        }
        $sql = LlmClient::chat([
            ['role' => 'system', 'content' => '你是 SQL 专家。根据用户需求生成 SQLite 查询，只输出 SQL（以 SELECT 开头，表名用单数形式，猜不到的表名用常见业务表 recipes/materials/recipe_bom_items/purchase_orders/ontology_materials）。'],
            ['role' => 'user', 'content' => $nl],
        ], 0.2, 400);
        if ($sql === null || !preg_match('/^\s*select/i', (string) $sql)) {
            // 规则降级：关键词 → 模板 SQL
            $sql = self::ruleSql($nl);
        }
        $sql = trim($sql);
        if (!preg_match('/^\s*select/i', $sql)) {
            return ['ok' => false, 'error' => '未能生成查询，请换个说法或手写 SQL'];
        }
        return ['ok' => true, 'sql' => $sql];
    }

    /** 规则降级 SQL 模板（自然语言 → 常用报表） */
    private static function ruleSql(string $nl): string
    {
        $n = mb_strtolower($nl);
        if (mb_strpos($n, '配方') !== false && (mb_strpos($n, '原料') !== false || mb_strpos($n, '物料') !== false)) {
            return "SELECT r.code, r.name AS recipe_name, m.name AS material_name, b.qty, b.unit\nFROM recipes r\nJOIN recipe_bom_items b ON b.recipe_id = r.id\nJOIN materials m ON m.id = b.material_id\nLIMIT 200";
        }
        if (mb_strpos($n, '配方') !== false && mb_strpos($n, '状态') !== false) {
            return "SELECT status, count(*) AS cnt FROM recipes GROUP BY status ORDER BY cnt DESC";
        }
        if (mb_strpos($n, '原料') !== false && (mb_strpos($n, '库存') !== false || mb_strpos($n, '缺') !== false)) {
            return "SELECT code, name, category, unit, stock FROM materials ORDER BY stock ASC LIMIT 200";
        }
        if (mb_strpos($n, '采购') !== false) {
            return "SELECT po_no, supplier_name, total_amount, status, created_at FROM purchase_orders ORDER BY id DESC LIMIT 200";
        }
        if (mb_strpos($n, '审批') !== false || mb_strpos($n, '待办') !== false) {
            return "SELECT code, name, status, created_by, created_at FROM recipes WHERE status = 'pending' ORDER BY created_at DESC LIMIT 200";
        }
        return "SELECT id, code, name, created_at FROM recipes ORDER BY id DESC LIMIT 200";
    }
}
