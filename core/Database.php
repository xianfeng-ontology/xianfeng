<?php
/**
 * 鲜锋 · 企业工作台（Portal）数据层
 * 轻量 Database 兼容层：供 EngineAuth（sig_nonces 校验）与组织中心共用
 * 组织权限体系（2026-08-07 老路定案）：组织树 + 岗位角色 + 用户多任职
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Database`（平台级治本）。 */
/* 数据源配置中心（env 唯一入口）——必须在 Database 守卫之前加载：
   PHP 会编译期提前声明本文件的 class Database，若守卫先 return，
   则守卫之后的 require 永远不执行（坑）。故 DataSource 加载放在守卫前。 */
if (!class_exists('DataSource', false)) { require __DIR__ . '/DataSource.php'; }
/* PG 方言兼容层：仅 pgsql 模式实际使用；sqlite 模式下加载也不产生任何行为变化。 */
if (!class_exists('PgCompatPDO', false)) { require __DIR__ . '/PgCompat.php'; }

if (class_exists('Database', false)) { return; }


class Database
{
    private static ?PDO $pdo = null;
    private static bool $migrated = false;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            /* ═══ 2026-12-01 老路拍板：pgsql 正式 / sqlite 测试，连接信息只走 env ═══
               默认 XF_DB_DRIVER=sqlite ⇒ 下面原有逻辑一字不改（零影响）。
               显式 XF_DB_DRIVER=pgsql ⇒ 连服务器 pgsql（127 表已由迁移脚本建立）。
               配置见 core/DataSource.php（禁止写死 host/user/pass）。 */
            if (class_exists('DataSource', false) && DataSource::isPg()) {
                return self::pgPdo();
            }
            /* 🔧 2026-09-24 掘其用 · P0 修复（克隆未收敛）：
               ── 根因：本行原为硬编码 '/../data/ceyuan.db'（三引擎逐字相同）
                  ⇒ 鲜锋/智味实际连的是【自己目录下的 ceyuan 副本】，各自的"正库"
                    （xianfeng.db / zhiwei.db）从未被使用 ⇒ 桌面只显示残缺副本里的出厂种子。
               ── 修法：**按引擎目录名动态取名** ⇒ 各连各库，且**克隆到新引擎时自动正确**（治本）。 */
            $engineName = basename(dirname(__DIR__));            /* core 的上一级 = 引擎目录名 */
            $file = __DIR__ . '/../data/' . $engineName . '.db';

            if (!is_file($file)) {
                /* 🛡 自动建库护栏（防"库文件缺失 ⇒ 静默重置为空库"再次发生）：
                   ① 若存在同名 .bak 或历史文件，**先告警并留痕**（绝不静默覆盖用户数据）；
                   ② 建库动作写入 error_log，便于事后追溯。 */
                $bakCandidates = glob($file . '*');
                if ($bakCandidates) {
                    error_log('[Database] WARNING 主库缺失，将新建空库: ' . $file
                        . ' · 同目录已有 ' . count($bakCandidates) . ' 个同名文件待人工核对');
                } else {
                    error_log('[Database] WARNING 主库缺失，将新建空库（无历史副本）: ' . $file);
                }
                $pdo = new PDO('sqlite:' . $file);
                $pdo->exec((string) file_get_contents(__DIR__ . '/../data/schema.sql'));
                $pdo = null;
            }
            self::$pdo = new PDO('sqlite:' . $file);
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            self::$pdo->exec('PRAGMA busy_timeout = 10000');
            self::migrate();
        }
        return self::$pdo;
    }

    /**
     * PostgreSQL 正式环境连接（2026-12-01）
     * - 连接信息只读 DataSource（env），密码不落盘
     * - 127 表已由 shell/migrate_sqlite_to_pgsql.php 全量建立 ⇒ 不跑 SQLite 的 migrate()
     *   （migrate() 内 PRAGMA/AUTOINCREMENT/INSERT OR IGNORE 均为 SQLite 方言）
     */
    private static function pgPdo(): PDO
    {
        if (DataSource::pgPass() === '') {
            throw new RuntimeException('[Database] XF_DB_DRIVER=pgsql 但 XF_PG_PASS 未设置（密码只走环境变量，禁止写死）');
        }
        error_log('[Database] 连接正式环境 ' . DataSource::label());
        $dsn = DataSource::pgDsn();
        $user = DataSource::pgUser();
        $pass = DataSource::pgPass();
        $opts = DataSource::options();
        // 方言改写只在 PG 模式挂上；SQLite 仍走原生 PDO（零影响）
        $pdo = class_exists('PgCompatPDO', false)
            ? new PgCompatPDO($dsn, $user, $pass, $opts)
            : new PDO($dsn, $user, $pass, $opts);
        $pdo->exec("SET client_encoding = 'UTF8'");
        self::$pdo = $pdo;
        // 不调用 migrate()：pg 表结构以迁移脚本为准
        return self::$pdo;
    }

    /** 组织权限体系 migrate（幂等） */
    private static function migrate(): void
    {
        if (self::$migrated) {
            return;
        }
        self::$migrated = true;
        $pdo = self::$pdo;

        // 签名 nonce（EngineAuth 引擎→portal 反向调用校验）
        $pdo->exec('CREATE TABLE IF NOT EXISTS sig_nonces (
            nonce   VARCHAR(64) PRIMARY KEY,
            used_at INTEGER
        )');

        // 组织树：集团 group → 公司 company（数据隔离边界）→ 部门 department → 团队 team；工作地点 site 平行维度
        $pdo->exec('CREATE TABLE IF NOT EXISTS orgs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code       VARCHAR(20) NOT NULL UNIQUE,
            name       VARCHAR(60) NOT NULL,
            parent_id  INTEGER DEFAULT 0,
            org_type   VARCHAR(16) NOT NULL,
            company_id INTEGER DEFAULT 0,
            domains    VARCHAR(100) DEFAULT \'\',
            sort       INTEGER DEFAULT 0,
            status     VARCHAR(10) DEFAULT \'active\',
            note       VARCHAR(255) DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 岗位角色：flow=部门四级流程角色（clerk/supervisor/manager/director）/ func=通用职能角色（考勤/出纳/法律/采购…）
        $pdo->exec('CREATE TABLE IF NOT EXISTS org_roles (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            org_id    INTEGER NOT NULL,
            role_code VARCHAR(24) NOT NULL,
            role_name VARCHAR(40) NOT NULL,
            role_type VARCHAR(10) DEFAULT \'flow\',
            domain    VARCHAR(20) DEFAULT \'\',
            sort      INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 用户多任职 N:N（一个用户可在多个组织下担任职责）
        $pdo->exec('CREATE TABLE IF NOT EXISTS user_orgs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            org_id     INTEGER NOT NULL,
            role_id    INTEGER DEFAULT 0,
            is_primary INTEGER DEFAULT 0,
            status     VARCHAR(10) DEFAULT \'active\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orgs_parent ON orgs(parent_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orgs_company ON orgs(company_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_orgs_user ON user_orgs(user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_orgs_org ON user_orgs(org_id)');
        /* 🔒 防重复（2026-09-24 掘其用 · 组织权限中心改善 C）：同一组织下同一角色代码只能有一行。
           背景：实测策元 org=4 的 supervisor/manager/director 各重复一条（08-20 重复插入）⇒ 已清理并建唯一索引。 */
        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS uniq_org_roles ON org_roles(org_id, role_code)'); } catch (Throwable $e) { /* 存量重复时建不上·不阻断启动 */ }

        // 7 域 AI 助理：动作建议确认后生成的提醒/待办（人工确认制）
        $pdo->exec('CREATE TABLE IF NOT EXISTS ai_reminders (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            to_user    VARCHAR(40) NOT NULL,
            subject    VARCHAR(100) NOT NULL,
            body       TEXT DEFAULT \'\',
            source     VARCHAR(40) DEFAULT \'ai\',
            domain     VARCHAR(20) DEFAULT \'\',
            status     VARCHAR(10) DEFAULT \'pending\',
            created_by VARCHAR(40) DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 鲜锋信：消息已读标记（v1 复用 ai_reminders 作消息流）
        $hasRead = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('ai_reminders') WHERE name = 'is_read'")->fetchColumn();
        if ($hasRead === 0) {
            $pdo->exec('ALTER TABLE ai_reminders ADD COLUMN is_read INTEGER DEFAULT 0');
        }
        // 鲜锋信 v2（动作分派闭环）：动作类型/直达链接/分派者/办结回执
        foreach (['action_type', 'target_url', 'from_user', 'done_by', 'done_at'] as $col) {
            $hasCol = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('ai_reminders') WHERE name = '$col'")->fetchColumn();
            if ($hasCol === 0) {
                $pdo->exec("ALTER TABLE ai_reminders ADD COLUMN $col TEXT");
            }
        }

        // 对接大脑：对接契约（AI 读接口文档 → 结构化契约 → 生成适配器，人工确认制）
        $pdo->exec('CREATE TABLE IF NOT EXISTS integration_contracts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            source_name  VARCHAR(80) NOT NULL,
            doc_type     VARCHAR(20) DEFAULT \'openapi\',
            doc_summary  TEXT DEFAULT \'\',
            contract     TEXT NOT NULL,
            adaptor_code TEXT DEFAULT \'\',
            status       VARCHAR(12) DEFAULT \'draft\',   -- draft(待确认) / confirmed(已确认可运行) / archived
            raw_db       VARCHAR(120) DEFAULT \'\',        -- 原生数据湖库路径（data/raw/xxx.db）
            created_by   VARCHAR(40) DEFAULT \'\',
            confirmed_by VARCHAR(40) DEFAULT \'\',
            confirmed_at DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 兼容：direction（in=我们取外部数据 / out=外部调我们·只读供给）
        $hasDir = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('integration_contracts') WHERE name = 'direction'")->fetchColumn();
        if ($hasDir === 0) {
            $pdo->exec("ALTER TABLE integration_contracts ADD COLUMN direction VARCHAR(4) DEFAULT 'in'");
        }
        // 对接运行日志（每次拉取留痕）
        $pdo->exec('CREATE TABLE IF NOT EXISTS integration_runs (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            contract_id INTEGER NOT NULL,
            status      VARCHAR(10) DEFAULT \'ok\',
            rows        INTEGER DEFAULT 0,
            endpoint    VARCHAR(200) DEFAULT \'\',
            error       TEXT DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 语义映射字典（AI 提案 → 人工确认 → 沉淀，越接越快）
        $pdo->exec('CREATE TABLE IF NOT EXISTS field_mappings (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            source      VARCHAR(120) NOT NULL,
            source_desc VARCHAR(200) DEFAULT \'\',
            target_table VARCHAR(40) NOT NULL,
            target_field VARCHAR(40) NOT NULL,
            confidence  INTEGER DEFAULT 0,
            note        VARCHAR(200) DEFAULT \'\',
            status      VARCHAR(10) DEFAULT \'proposed\',  -- proposed(待确认) / confirmed(已沉淀)
            contract_id INTEGER DEFAULT 0,
            confirmed_by VARCHAR(40) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 兼容：confirmed_at 列（早期建表可能缺失）
        $hasConfirmedAt = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('field_mappings') WHERE name = 'confirmed_at'")->fetchColumn();
        if ($hasConfirmedAt === 0) {
            $pdo->exec('ALTER TABLE field_mappings ADD COLUMN confirmed_at DATETIME');
        }

        // 变更包管道（沙箱-测试-转正：开发→测试→模拟验证→转正，回滚=逆SQL/快照）
        $pdo->exec('CREATE TABLE IF NOT EXISTS change_packages (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        VARCHAR(120) NOT NULL,
            description TEXT DEFAULT \'\',
            target_engine VARCHAR(8) DEFAULT \'plm\',   -- plm(智味) / ontology(策元)
            sql_forward TEXT NOT NULL,
            sql_rollback TEXT DEFAULT \'\',
            status      VARCHAR(12) DEFAULT \'dev\',    -- dev(开发) / tested(测试通过) / verified(模拟验证) / promoted(已转正) / rolled_back(已回滚)
            backup_file VARCHAR(200) DEFAULT \'\',
            created_by  VARCHAR(40) DEFAULT \'\',
            promoted_by VARCHAR(40) DEFAULT \'\',
            promoted_at DATETIME,
            rolled_back_by VARCHAR(40) DEFAULT \'\',
            rolled_back_at DATETIME,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 数据血缘（谁→改了什么→影响了什么，跨平台溯源）
        $pdo->exec('CREATE TABLE IF NOT EXISTS data_lineage (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            engine     VARCHAR(10) DEFAULT \'plm\',
            from_type  VARCHAR(30) NOT NULL,      -- recipe/material/pr/po/raw…
            from_id    VARCHAR(40) NOT NULL,
            from_name  VARCHAR(120) DEFAULT \'\',
            to_type    VARCHAR(30) NOT NULL,
            to_id      VARCHAR(40) NOT NULL,
            to_name    VARCHAR(120) DEFAULT \'\',
            relation   VARCHAR(20) NOT NULL,       -- create/update/approve/publish/sync/convert/archive…
            operator   VARCHAR(40) DEFAULT \'system\',
            detail     TEXT DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lineage_from ON data_lineage(from_type, from_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lineage_to ON data_lineage(to_type, to_id)');

        // 报表工坊（Query Studio：SQL 定义驱动报表——无代码，管理员定义/AI 生成，可发布只读 API）
        $pdo->exec('CREATE TABLE IF NOT EXISTS reports (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            name         VARCHAR(120) NOT NULL,
            description  TEXT DEFAULT \'\',
            engine       VARCHAR(10) DEFAULT \'plm\',
            sql_text     TEXT NOT NULL,
            columns      TEXT DEFAULT \'[]\',      -- [{field,header,type,width,group,agg}]
            status       VARCHAR(10) DEFAULT \'draft\',  -- draft / published
            published_api VARCHAR(60) DEFAULT \'\',
            created_by   VARCHAR(40) DEFAULT \'\',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 外部联动草稿池（发布 API：外部系统写草稿 → 人工确认 → 转业务；铁律：外部数据不直接进业务库）
        $pdo->exec('CREATE TABLE IF NOT EXISTS external_inbox (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            source_system VARCHAR(80) NOT NULL,
            target_module VARCHAR(40) DEFAULT \'materials\',
            payload      TEXT NOT NULL,
            summary      VARCHAR(200) DEFAULT \'\',
            status       VARCHAR(12) DEFAULT \'received\',  -- received(待确认) / confirmed(已确认) / rejected(已驳回)
            note         VARCHAR(200) DEFAULT \'\',
            confirmed_by VARCHAR(40) DEFAULT \'\',
            confirmed_at DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ═══════════ 平台基座 v2：统一元层（认知核·六元）+ 数据河流 + 认知工作台 ═══════════
        self::migrateSchemaVersion($pdo);
        self::migrateMetaCenter($pdo);
        self::migrateEventBus($pdo);
        self::migrateDataGranularity($pdo);
        self::migrateAppFields($pdo);
        self::migrateUserProfile($pdo);
    }

    /** Schema 版本管理（延展度） */
    private static function migrateSchemaVersion(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (
            version INTEGER PRIMARY KEY, name VARCHAR(80) DEFAULT '', description TEXT DEFAULT '',
            applied_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $current = (int) $pdo->query("SELECT COALESCE(MAX(version),0) FROM schema_version")->fetchColumn();
        // 版本记录幂等
        $versions = [
            [1, 'v1_base', '初始 portal 表：portal_users/portal_apps'],
            [2, 'v2_org', '组织权限体系：orgs/org_roles/user_orgs'],
            [3, 'v3_app_engine', 'APP引擎：app_defs/app_tabs/app_grants'],
            [4, 'v4_meta_center', '统一元层：meta_entity/capability/permission/event'],
            [5, 'v5_event_bus', '数据河流：event_log/event_sub+EventBus'],
            [6, 'v6_cognitive', '认知生命体：宪法/关系引擎/模式引擎/双飞轮/数字双生'],
            [7, 'v7_granularity', '数据颗粒度：trace_id+fields_json+meta_relation+op_log'],
            [8, 'v8_philosophy', '哲学级提升：用户画像/智能排序/L3自动执行/统一场组件'],
        ];
        foreach ($versions as $v) {
            if ($v[0] > $current) {
                $pdo->prepare("INSERT OR IGNORE INTO schema_version (version,name,description) VALUES (?,?,?)")
                    ->execute([$v[0], $v[1], $v[2]]);
            }
        }
    }

    /** 用户画像（数据颗粒度·丰富度+灵活性） */
    private static function migrateUserProfile(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_profile (
            user_name VARCHAR(40) PRIMARY KEY,
            pref_domains TEXT DEFAULT '[]',
            pref_apps TEXT DEFAULT '[]',
            pref_hours TEXT DEFAULT '[]',
            learning_curve REAL DEFAULT 0.5,
            action_count INTEGER DEFAULT 0,
            last_active_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        // 种子：从 query_log 自动生成初始用户画像
        $users = $pdo->query("SELECT DISTINCT user_name FROM query_log WHERE user_name!=''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($users as $u) {
            $domains = $pdo->prepare("SELECT DISTINCT domain FROM query_log WHERE user_name=? AND domain!='' ORDER BY domain")->execute([$u]);
            $domains = $pdo->prepare("SELECT DISTINCT domain FROM query_log WHERE user_name=? AND domain!=''");
            $domains->execute([$u]);
            $domList = $domains->fetchAll(PDO::FETCH_COLUMN);
            $apps = $pdo->prepare("SELECT DISTINCT app_code FROM query_log WHERE user_name=? AND app_code!=''")->execute([$u]);
            $apps = $pdo->prepare("SELECT DISTINCT app_code FROM query_log WHERE user_name=? AND app_code!=''");
            $apps->execute([$u]);
            $appList = $apps->fetchAll(PDO::FETCH_COLUMN);
            $acts = $pdo->prepare("SELECT COUNT(*) FROM query_log WHERE user_name=?")->execute([$u]);
            $acts = (int) $pdo->query("SELECT COUNT(*) FROM query_log WHERE user_name='$u'")->fetchColumn();
            $pdo->prepare("INSERT OR IGNORE INTO user_profile (user_name,pref_domains,pref_apps,action_count,last_active_at) VALUES (?,?,?,?,?)")
                ->execute([$u, json_encode($domList), json_encode($appList), $acts, date('Y-m-d H:i:s')]);
        }
    }

    /** 元层收编：meta_entity / meta_field / meta_capability / meta_permission / meta_interface */
    private static function migrateMetaCenter(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_entity (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL UNIQUE,
            name        VARCHAR(120) NOT NULL,
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tab_code    VARCHAR(12) DEFAULT \'\',
            source_table VARCHAR(60) DEFAULT \'\',
            source_type VARCHAR(20) DEFAULT \'record\',
            note        TEXT DEFAULT \'\',
            use_count   INTEGER DEFAULT 0,
            last_used   DATETIME,
            weight      REAL DEFAULT 1.0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_ent_domain ON meta_entity(domain)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_ent_weight ON meta_entity(weight DESC)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_capability (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL UNIQUE,
            name        VARCHAR(120) NOT NULL,
            cap_type    VARCHAR(20) DEFAULT \'data\',
            auto_type   VARCHAR(20) DEFAULT \'\',
            entity_code VARCHAR(60) DEFAULT \'\',
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tabs_json   TEXT DEFAULT \'[]\',
            fingerprint TEXT DEFAULT \'\',
            use_count   INTEGER DEFAULT 0,
            last_used   DATETIME,
            adopt_rate  REAL DEFAULT 0.0,
            weight      REAL DEFAULT 1.0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_cap_app ON meta_capability(app_code)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_cap_type ON meta_capability(cap_type)');

        // 查询日志（关系引擎原料）
        $pdo->exec('CREATE TABLE IF NOT EXISTS query_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            user_name   VARCHAR(40) DEFAULT \'\',
            action      VARCHAR(20) DEFAULT \'query\',
            entity      VARCHAR(60) DEFAULT \'\',
            filter_json TEXT DEFAULT \'[]\',
            result_row  INTEGER DEFAULT 0,
            elapsed_ms  INTEGER DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ql_entity ON query_log(entity)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ql_user ON query_log(user_name)');

        // 六元补全：meta_permission（权限元）+ meta_event（事件元）+ meta_relation（关系元）
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_permission (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL,
            scope       VARCHAR(20) DEFAULT \'app\',
            target_type VARCHAR(20) DEFAULT \'*\',
            target      VARCHAR(80) DEFAULT \'\',
            mode        VARCHAR(10) DEFAULT \'read\',
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tab_no      VARCHAR(12) DEFAULT \'\',
            enabled     INTEGER DEFAULT 1,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 关系元：实体间关联（多对多），数据颗粒度的关键补充
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_relation (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            from_entity   VARCHAR(60) NOT NULL,
            to_entity     VARCHAR(60) NOT NULL,
            relation_type VARCHAR(20) DEFAULT \'related\',
            strength      REAL DEFAULT 1.0,
            source        VARCHAR(20) DEFAULT \'manual\',
            domain        VARCHAR(20) DEFAULT \'\',
            note          TEXT DEFAULT \'\',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mrel_from ON meta_relation(from_entity)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mrel_to ON meta_relation(to_entity)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_event (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL UNIQUE,
            name        VARCHAR(80) DEFAULT \'\',
            category    VARCHAR(20) DEFAULT \'data\',
            description TEXT DEFAULT \'\',
            domain      VARCHAR(20) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 预置核心事件类型
        $coreEvents = [
            ['record.save', '记录保存', 'data', '实体记录增删改'],
            ['record.create', '记录创建', 'data', '新建实体记录'],
            ['record.update', '记录更新', 'data', '更新实体记录'],
            ['flow.change', '流程流转', 'data', '状态变更/审批流转'],
            ['app.create', 'APP创建', 'capability', '新建APP能力'],
            ['app.publish', 'APP发布', 'capability', '发布APP到工作台'],
            ['app.access', 'APP访问', 'usage', '用户访问APP'],
            ['report.publish', '报表发布', 'capability', '报表发布为API'],
            ['recipe.change', '配方变更', 'data', '配方版本变更'],
            ['intent.parsed', '意图解析', 'intent', '用户意图被解析'],
        ];
        foreach ($coreEvents as $ev) {
            $pdo->prepare('INSERT OR IGNORE INTO meta_event (event_type, name, category, description) VALUES (?,?,?,?)')
                ->execute([$ev[0], $ev[1], $ev[2], $ev[3]]);
        }
    }

    /** 数据河流：event_log / event_sub（事件流+意图流） */
    private static function migrateEventBus(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS event_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL,
            event_sub   VARCHAR(40) DEFAULT \'\',
            entity      VARCHAR(60) DEFAULT \'\',
            entity_id   INTEGER DEFAULT 0,
            origin      VARCHAR(20) DEFAULT \'system\',
            intent      VARCHAR(20) DEFAULT \'data\',
            payload     TEXT DEFAULT \'[]\',
            status      VARCHAR(10) DEFAULT \'pub\',
            consumed_at DATETIME,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_type ON event_log(event_type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_status ON event_log(status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_entity ON event_log(entity, entity_id)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS event_sub (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL,
            handler     VARCHAR(80) NOT NULL,
            config_json TEXT DEFAULT \'[]\',
            priority    INTEGER DEFAULT 0,
            enabled     INTEGER DEFAULT 1,
            last_run    DATETIME,
            run_count   INTEGER DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_evsub_key ON event_sub(event_type, handler)');
    }

    /** 数据颗粒度增强：trace_id 上下文 + 字段级元数据 + 实体关系 */
    private static function migrateDataGranularity(PDO $pdo): void
    {
        foreach (['trace_id', 'context', 'domain'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('event_log') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE event_log ADD COLUMN $col TEXT DEFAULT ''"); }
        }
        foreach (['app_code', 'tab_code', 'domain'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('query_log') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE query_log ADD COLUMN $col TEXT DEFAULT ''"); }
        }
        $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('meta_entity') WHERE name = 'fields_json'")->fetchColumn();
        if ($has === 0) { $pdo->exec("ALTER TABLE meta_entity ADD COLUMN fields_json TEXT DEFAULT '[]'"); }
        foreach (['fields_json', 'sec_fields'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('meta_capability') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE meta_capability ADD COLUMN $col TEXT DEFAULT '[]'"); }
        }
        $ents = $pdo->query("SELECT DISTINCT entity FROM field_meta WHERE enabled=1 AND entity!=''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ents as $ent) {
            $fields = $pdo->prepare("SELECT field, label, ftype, dict_key, mask, sort FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort");
            $fields->execute([$ent]);
            $fRows = $fields->fetchAll(PDO::FETCH_ASSOC);
            if ($fRows) {
                $pdo->prepare("UPDATE meta_entity SET fields_json=? WHERE code=?")->execute([json_encode($fRows, JSON_UNESCAPED_UNICODE), $ent]);
            }
        }
    }

    /** APP 引擎增强：生命体征 + 智能预置 */
    private static function migrateAppFields(PDO $pdo): void
    {
        // app_defs 生命体征列（认知工作台·生长轨道）
        foreach (['use_count', 'last_used_at', 'last_active_at', 'life_sign', 'recommend_weight'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('app_defs') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) {
                $type = $col === 'life_sign' ? 'VARCHAR(12) DEFAULT \'new\'' : ($col === 'recommend_weight' ? 'REAL DEFAULT 0.0' : 'INTEGER DEFAULT 0');
                $dft = in_array($col, ['use_count', 'last_used_at', 'last_active_at', 'recommend_weight']) ? " DEFAULT 0" : ($col === 'life_sign' ? " DEFAULT 'new'" : '');
                $pdo->exec("ALTER TABLE app_defs ADD COLUMN $col $type$dft");
            }
        }
        // app_tabs 增强：页签 DNA 扩展字段
        foreach (['info', 'source_id'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('app_tabs') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) {
                $pdo->exec("ALTER TABLE app_tabs ADD COLUMN $col TEXT DEFAULT ''");
            }
        }
        // 初始化 app_defs 的生命体征
        $pdo->exec("UPDATE app_defs SET life_sign='new', use_count=COALESCE(use_count,0) WHERE life_sign IS NULL OR life_sign=''");

        // 双飞轮·认知飞轮：采纳率跟踪
        $pdo->exec('CREATE TABLE IF NOT EXISTS adoption_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            cell_type   VARCHAR(20) NOT NULL,
            action      VARCHAR(20) NOT NULL,
            entity      VARCHAR(60) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            result      VARCHAR(10) DEFAULT \'viewed\',
            user_name   VARCHAR(40) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_adopt_cell ON adoption_log(cell_type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_adopt_action ON adoption_log(action)');
    }
}
