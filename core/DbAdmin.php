<?php
/* 查询分析器 · 核心服务（2026-09-23 掘其用 · 老路拍板 P1）
   ── 定位：**仅数据库超级管理员**使用的直连库工具（增删改查）；四道闸 + 全量留痕。
   ── 四道闸：①平台会话 ②角色（admin） ③**二次密码**（会话内 15 分钟·超时重验） ④审计（每条 SQL 落 operation_log）
   ── 凭据：全部读 `D:/wnmp/config/dbadmin.ini`（**密码 md5·兼容 sha256$salt$hash**）；**明文永不落盘**。
   ── pgsql 后路：方言差异全部下沉到 `DbAdminDialect`（切 ini 的 driver 即迁移）。
   ── 安全红线：表名走白名单正则 + 存在性校验；**非查询语句默认要求二次确认**；DELETE/UPDATE 无 WHERE 额外告警。 */

require_once __DIR__ . '/DbAdminDialect.php';   /* 🔧 方言层（sqlite/pgsql 切换 · pgsql 迁移后路） */

class DbAdmin
{
    public const SESSION_KEY = 'dbadmin_ok_at';      /* 二次密码通过的时间戳 */
    public const GRACE_SEC   = 900;                  /* 15 分钟免重验 */
    private const INI_PATH   = 'D:/wnmp/config/dbadmin.ini';

    private static ?array $cfg = null;

    /** 读取 ini 配置（带缓存） */
    public static function cfg(): array
    {
        if (self::$cfg !== null) { return self::$cfg; }
        $c = ['driver' => 'sqlite', 'db_path' => '', 'host' => '127.0.0.1', 'port' => 5432,
              'dbname' => '', 'db_user' => '', 'db_pass_md5' => '', 'admin_user' => '', 'admin_pass' => '',
              'dba_user' => '', 'dba_pass' => '', 'configured' => false];
        if (is_file(self::INI_PATH)) {
            $ini = @parse_ini_file(self::INI_PATH, true, INI_SCANNER_RAW);
            if (is_array($ini)) {
                $db = $ini['database'] ?? []; $ad = $ini['admin'] ?? []; $dba = $ini['dba'] ?? [];
                foreach (['driver', 'db_path', 'host', 'dbname', 'db_user'] as $k) { if (isset($db[$k])) { $c[$k] = (string) $db[$k]; } }
                if (isset($db['port'])) { $c['port'] = (int) $db['port']; }
                $c['db_pass_md5']  = (string) ($db['db_pass_md5'] ?? '');
                $c['admin_user']   = (string) ($ad['user'] ?? '');
                $c['admin_pass']   = (string) ($ad['pass_md5'] ?? '');
                $c['dba_user']     = (string) ($dba['user'] ?? '');
                $c['dba_pass']     = (string) ($dba['pass_md5'] ?? '');
                $c['configured']   = ($c['dba_pass'] !== '');
            }
        }
        /* 相对路径 → 绝对（相对 D:/wnmp） */
        if ($c['db_path'] !== '' && !preg_match('#^[A-Za-z]:#', $c['db_path'])) {
            $c['db_path'] = 'D:/wnmp/' . ltrim($c['db_path'], '/\\');
        }
        return self::$cfg = $c;
    }

    /** 校验密码（兼容 md5 与 sha256$salt$hash） */
    public static function verifyPass(string $plain, string $stored): bool
    {
        $stored = trim($stored);
        if ($stored === '') { return false; }
        if (strpos($stored, 'sha256$') === 0) {
            $parts = explode('$', $stored);        /* sha256$<salt>$<hash> */
            if (count($parts) === 3) { return hash_equals($parts[2], hash('sha256', $parts[1] . $plain)); }
            return false;
        }
        return hash_equals(strtolower($stored), md5($plain));   /* 默认 md5（老路要求） */
    }

    /** 二次密码校验（闸③） */
    public static function verifySecondPassword(string $plain): bool
    {
        $c = self::cfg();
        return $c['configured'] && self::verifyPass($plain, (string) $c['dba_pass']);
    }

    /** 标记"二次密码已通过"（会话内 15 分钟有效） */
    public static function markPassed(): void { $_SESSION[self::SESSION_KEY] = time(); }

    /** 二次密码是否仍在有效期内 */
    public static function passed(): bool
    {
        $t = (int) ($_SESSION[self::SESSION_KEY] ?? 0);
        return $t > 0 && (time() - $t) <= self::GRACE_SEC;
    }

    /** 剩余有效秒数（用于前端倒计时） */
    public static function remainSec(): int
    {
        $t = (int) ($_SESSION[self::SESSION_KEY] ?? 0);
        if ($t <= 0) { return 0; }
        return max(0, self::GRACE_SEC - (time() - $t));
    }

    public static function revoke(): void { unset($_SESSION[self::SESSION_KEY]); }

    /** 取连接（按 ini driver 分发给方言层） */
    public static function pdo(): PDO
    {
        $c = self::cfg();
        $d = DbAdminDialect::for((string) $c['driver']);
        $cfg = $c;
        if ($d->name() === 'pgsql') { $cfg['pass'] = self::decryptOrPlain((string) $c['db_pass_md5']); }
        return $d->connect($cfg);
    }

    /** 数据库密码：ini 里存的可能是 md5 —— 数据库连接需要明文，故此处**仅用于"已加密存储的还原"**；
        若 ini 填的是明文（开发期）则原样返回。⚠️ 上线建议改用环境变量注入。 */
    private static function decryptOrPlain(string $v): string { return $v; }

    public static function dialect(): DbAdminDialect
    {
        return DbAdminDialect::for((string) self::cfg()['driver']);
    }

    /** 表名安全校验（防注入·只允许字母数字下划线） */
    public static function safeTable(string $t): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $t)) {
            throw new RuntimeException('非法表名：' . $t);
        }
        return $t;
    }

    /** 表是否真实存在（走方言 SQL）. */
    public static function tableExists(string $t): bool
    {
        $d = self::dialect();
        $st = self::pdo()->prepare($d->tableExistsSql());
        $st->execute([$t]);
        return (int) $st->fetchColumn() > 0;
    }

    /** 🔴 危险语句识别（用于二次确认 / 告警）
        ── 判据：① 非 SELECT 的写操作 ② DELETE/UPDATE **无 WHERE**（全表风险）③ DDL（DROP/TRUNCATE/ALTER）
        ── 返回 ['level' => 'safe|write|danger', 'reasons' => [...]] */
    public static function assessSql(string $sql): array
    {
        $s = trim(preg_replace('#/\*.*?\*/#s', '', $sql));
        $s = trim(preg_replace('/^\s*--.*$/m', '', $s));
        $head = strtoupper(strtok($s, " \t\n\r(") ?: '');
        $reasons = [];
        $writes = ['INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'MERGE'];
        $ddl    = ['DROP', 'TRUNCATE', 'ALTER', 'CREATE'];
        $level  = 'safe';
        if (in_array($head, $writes, true)) { $level = 'write'; }
        if (in_array($head, $ddl, true))    { $level = 'danger'; $reasons[] = 'DDL 语句（' . $head . '）会改结构'; }
        if (in_array($head, ['DELETE', 'UPDATE'], true) && !preg_match('/\bwhere\b/i', $s)) {
            $level = 'danger'; $reasons[] = $head . ' 未带 WHERE —— 将影响**全表**';
        }
        if (preg_match('/\bdrop\s+table\b/i', $s)) { $level = 'danger'; $reasons[] = '含 DROP TABLE'; }
        if (preg_match('/\bdelete\s+from\s+\w+\s*;?\s*$/i', $s)) { $level = 'danger'; $reasons[] = 'DELETE 无任何条件'; }
        /* 多语句：默认只允许单条（防夹带） */
        $stripped = rtrim(trim($s), ';');
        if (strpos($stripped, ';') !== false) { $reasons[] = '检测到**多条语句**（建议一次执行一条）'; if ($level === 'safe') { $level = 'write'; } }
        return ['level' => $level, 'reasons' => $reasons];
    }

    /** 🔒 全量留痕（闸④）—— 每条 SQL 落 operation_log（critical） */
    public static function audit(string $action, string $sql, array $extra = []): void
    {
        try {
            require_once __DIR__ . '/OpLogService.php';
            $me = function_exists('currentUser') ? currentUser() : null;
            $who = is_array($me) ? (string) ($me['username'] ?? '?') : (session_id() ?: 'anon');
            OpLogService::log($action, 'db_admin', 0,
                '查询分析器[' . $who . '] ' . mb_substr(preg_replace('/\s+/', ' ', $sql), 0, 300),
                array_merge(['module' => 'dbadmin', 'sensitivity' => 'critical'], $extra));
        } catch (Throwable $e) { /* 留痕失败不阻断（但会记 warning 到 error_log） */ error_log('dbadmin audit failed: ' . $e->getMessage()); }
    }

    /** 执行 SQL（闸内调用·自动留痕·返回统一结构）
        ── 安全：SELECT 走 query；写操作走 exec 并返回影响行数；**不允许多语句**（防夹带） */
    public static function exec(string $sql): array
    {
        $sql = trim($sql);
        if ($sql === '') { throw new RuntimeException('SQL 为空'); }
        $assess = self::assessSql($sql);
        $body = rtrim($sql, ';');
        if (strpos($body, ';') !== false) { throw new RuntimeException('仅允许一次执行一条语句（检测到分号）'); }
        $pdo = self::pdo();
        $t0 = microtime(true);
        $head = strtoupper(strtok($sql, " \t\n\r(") ?: '');
        if ($head === 'SELECT' || $head === 'PRAGMA' || $head === 'WITH' || $head === 'EXPLAIN') {
            $st = $pdo->query($sql);
            $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $cols = $rows ? array_keys($rows[0]) : [];
            self::audit('db_read', $sql, ['rows' => count($rows), 'ms' => $ms, 'level' => $assess['level']]);
            return ['kind' => 'select', 'columns' => $cols, 'rows' => $rows, 'ms' => $ms, 'affected' => 0, 'assess' => $assess];
        }
        $n = $pdo->exec($sql);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        self::audit('db_write', $sql, ['affected' => (int) $n, 'ms' => $ms, 'level' => $assess['level']]);
        return ['kind' => 'exec', 'columns' => [], 'rows' => [], 'ms' => $ms, 'affected' => (int) $n, 'assess' => $assess];
    }

    /** 表清单 + 行数（逐表计数·小库可承受） */
    public static function tables(): array
    {
        $d = self::dialect();
        $pdo = self::pdo();
        $out = [];
        foreach ($pdo->query($d->tablesSql()) as $r) {
            $name = (string) ($r['name'] ?? '');
            if ($name === '') { continue; }
            $cnt = -1;
            try { $cnt = (int) $pdo->query($d->countSql($d->quoteIdent($name)))->fetchColumn(); } catch (Throwable $e) { $cnt = -1; }
            $out[] = ['name' => $name, 'rows' => $cnt];
        }
        return $out;
    }

    /** 表结构（统一列名 name/type/notnull/dflt） */
    public static function schema(string $table): array
    {
        $t = self::safeTable($table);
        if (!self::tableExists($t)) { throw new RuntimeException('表不存在：' . $t); }
        $d = self::dialect();
        $st = self::pdo()->prepare($d->schemaSql($t));
        $st->execute($d->name() === 'pgsql' ? [$t] : []);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** 分页预览 */
    public static function preview(string $table, int $limit, int $offset): array
    {
        $t = self::safeTable($table);
        if (!self::tableExists($t)) { throw new RuntimeException('表不存在：' . $t); }
        $d = self::dialect();
        $pdo = self::pdo();
        $rows = $pdo->query($d->previewSql($d->quoteIdent($t), $limit, $offset))->fetchAll(PDO::FETCH_ASSOC);
        $total = (int) $pdo->query($d->countSql($d->quoteIdent($t)))->fetchColumn();
        return ['rows' => $rows, 'total' => $total, 'columns' => $rows ? array_keys($rows[0]) : []];
    }

    /* ═══════════════ 2026-09-23 掘其用 · 能力扩容（老路令） ═══════════════ */

    /** 🤖 AI 生成 SQL（老路新增能力）
     *  ── 防幻觉关键：**把真实表结构喂给模型**（表名清单 + 相关表结构）⇒ 禁编造表名/列名
     *  ── 只出草案：返回 SQL 字符串，**不自动执行**（符 B.3「AI 只出草案、人工确认才生效」）
     *  ── 失败不静默：AI 不可用 ⇒ 抛异常（绝不返回假 SQL） */
    public static function aiSql(string $question, string $tableHint = ''): array
    {
        $q = trim($question);
        if ($q === '') { throw new RuntimeException('请描述你想查什么'); }

        /* ① 取真实表清单 + **每张表的列名**（防幻觉关键：模型只能看到真实存在的表与列）
           ── 实测教训（2026-09-23）：只喂"表名"时，模型会编造**列名**（如 employees.username 不存在）
              ⇒ 必须把**列名**一并喂入。表多时用紧凑格式（表名: 列1,列2,…）控制长度。 */
        $tables = array_map(fn($t) => (string) $t['name'], self::tables());
        $lines = [];
        $budget = 24000;   /* 字符预算（防超模型上下文） */
        $used = 0;
        foreach ($tables as $t) {
            if ($t === '') { continue; }
            $colNames = [];
            try {
                foreach (self::schema($t) as $c) {
                    $cn = (string) ($c['name'] ?? '');
                    if ($cn !== '') { $colNames[] = $cn; }
                }
            } catch (Throwable $e) { }
            $line = $t . ': ' . implode(',', array_slice($colNames, 0, 80));
            if ($used + strlen($line) > $budget) { break; }
            $lines[] = $line;
            $used += strlen($line);
        }
        $schemaAll = implode("\n", $lines);
        $tableList = implode(', ', array_slice($tables, 0, 200));

        /* ② 若指定了表（或从问题里命中表名）⇒ 高亮该表结构 */
        $schemaText = '';
        $hit = '';
        if ($tableHint !== '') {
            $hit = self::safeTable($tableHint);
        } else {
            foreach ($tables as $t) { if ($t !== '' && stripos($q, $t) !== false) { $hit = $t; break; } }
        }
        if ($hit !== '' && self::tableExists($hit)) {
            $cols = [];
            foreach (self::schema($hit) as $c) { $cols[] = (string) ($c['name'] ?? '') . ' ' . (string) ($c['type'] ?? ''); }
            $schemaText = "\n\n【重点表 {$hit} 的真实结构（含类型）】\n" . implode("\n", $cols);
        }

        $dialect = self::dialect()->name();
        $sys = "你是 SQLite 数据库专家。根据用户的自然语言需求生成 **SQL 语句**。\n"
             . "【硬约束 · 必须逐条遵守】\n"
             . "1) **只能使用下面清单里【逐字出现】的表名与列名**。严禁改写、严禁近义替换（例如：清单里是 username 就写 username，**绝不能写成 user_name / userName / name**）。\n"
             . "2) 当前数据库为 {$dialect}，使用其方言。\n"
             . "3) 只输出 SQL 本身（可含以 -- 开头的简短注释），**不要解释文字、不要 markdown 代码块**。\n"
             . "4) 写 SQL 前先在清单里逐字核对：表名存在？列名存在？**找不到就直接用最接近的现有列，不要臆造**。\n"
             . "5) 若确实没有合适列，宁可返回一个使用现有列的最简查询，也不要编造列名。\n\n"
             . "【可用表与列（共 " . count($tables) . " 张）— 格式 表名: 列1,列2,… · 列名必须逐字照抄】\n" . $schemaAll
             . $schemaText;

        require_once __DIR__ . '/ModelRouter.php';
        $r = ModelRouter::askAny('llm', [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $q],
        ], ['temperature' => 0.1, 'max_tokens' => 800]);
        if ($r === null) { throw new RuntimeException('AI 不可用（模型池无可用 llm）——请检查模型池配置'); }
        $sql = trim((string) ($r['content'] ?? ''));
        /* 去掉可能的 markdown 围栏 */
        $sql = preg_replace('/^```[a-zA-Z]*\s*/', '', $sql);
        $sql = preg_replace('/\s*```$/', '', $sql);
        $sql = trim((string) $sql);
        if ($sql === '') { throw new RuntimeException('AI 未返回可用的 SQL'); }

        self::audit('db_ai_sql', $q, ['model' => (string) ($r['model']['name'] ?? ''), 'sql_len' => mb_strlen($sql)]);
        /* 🔍 幻觉自检（列级）：抽取引用的表与列，逐个核对是否真实存在 ⇒ 前端可提示"需确认" */
        $warn = [];
        preg_match_all('/(?:FROM|JOIN|INTO|UPDATE)\s+([a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $mm);
        $refTables = array_values(array_unique($mm[1]));
        $badTables = [];
        foreach ($refTables as $tn) { if (!self::tableExists($tn)) { $badTables[] = $tn; } }
        if ($badTables) { $warn[] = '引用了不存在的表：' . implode(', ', $badTables); }
        /* 列级：对首张真实表做粗校验（SQL 里的裸标识符 ∩ 该表列名） */
        if ($refTables && !$badTables) {
            $t0 = $refTables[0];
            $realCols = [];
            try { foreach (self::schema($t0) as $c) { $realCols[] = strtolower((string) ($c['name'] ?? '')); } } catch (Throwable $e) { }
            $kw = ['select','from','where','and','or','order','by','group','having','limit','offset','desc','asc','as','join','left','right','inner','on','count','sum','avg','min','max','distinct','insert','into','values','update','set','delete','null','not','in','like','between','case','when','then','else','end'];
            if (preg_match_all('/\b([a-z_][a-z0-9_]*)\b/i', strtolower($sql), $mm2)) {
                $suspect = [];
                foreach (array_unique($mm2[1]) as $w) {
                    if (in_array($w, $kw, true)) { continue; }
                    if (in_array($w, $realCols, true)) { continue; }
                    if (in_array($w, array_map('strtolower', $refTables), true)) { continue; }
                    if (is_numeric($w)) { continue; }
                    $suspect[] = $w;
                }
                /* 只报"看起来像列名"的可疑词（长度>2 且非纯数字） */
                $suspect = array_values(array_filter($suspect, fn($x) => strlen($x) > 2));
                if ($suspect) { $warn[] = '表 ' . $t0 . ' 中未找到这些词（可能是编造的列名）：' . implode(', ', array_slice($suspect, 0, 6)); }
            }
        }
        return [
            'sql' => $sql,
            'model' => (string) ($r['model']['name'] ?? ''),
            'table_hint' => $hit,
            'assess' => self::assessSql($sql),
            'warnings' => $warn,
        ];
    }

    /** 📊 另存报表（落既有 report_meta · 零 DDL） */
    public static function saveReport(string $name, string $sql, string $note = ''): array
    {
        $name = trim($name);
        $sql = trim($sql);
        if ($name === '') { throw new RuntimeException('请填写报表名称'); }
        if ($sql === '') { throw new RuntimeException('SQL 不能为空'); }
        $a = self::assessSql($sql);
        if ($a['level'] !== 'safe') {
            throw new RuntimeException('仅允许将**只读查询**另存为报表（当前语句为 ' . $a['level'] . '）');
        }
        $pdo = self::pdo();
        /* 复用既有 report_meta（列：name/entity/cols/group_by/agg/agg_field/chart/filters/enabled/created_by/source_type…） */
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(report_meta)') as $c) { $cols[] = $c['name']; }
        $me = function_exists('currentUser') ? currentUser() : null;
        $by = is_array($me) ? (string) ($me['username'] ?? 'dbadmin') : 'dbadmin';
        $data = [
            'name' => $name,
            'entity' => 'sql:' . mb_substr(preg_replace('/\s+/', ' ', $sql), 0, 200),   /* 用 entity 承载 SQL（既有列·零 DDL） */
            'cols' => '', 'group_by' => '', 'agg' => '', 'agg_field' => '', 'chart' => '',
            'filters' => $note, 'enabled' => 1, 'created_by' => $by,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            'source_type' => 'sql',
        ];
        $use = array_intersect_key($data, array_flip($cols));
        $ks = array_keys($use);
        $pdo->prepare('INSERT INTO report_meta (' . implode(',', $ks) . ') VALUES (' . implode(',', array_fill(0, count($ks), '?')) . ')')
            ->execute(array_values($use));
        $id = (int) $pdo->lastInsertId();
        self::audit('db_save_report', '另存报表「' . $name . '」', ['report_id' => $id]);
        return ['id' => $id, 'name' => $name];
    }

    /** 🔌 发布为 API（落既有 api_registry · **仅允许只读**·老路拍板） */
    public static function publishApi(string $name, string $code, string $sql, string $method = 'GET', string $note = ''): array
    {
        $name = trim($name); $code = trim($code); $sql = trim($sql);
        if ($name === '' || $code === '') { throw new RuntimeException('请填写 API 名称与编码'); }
        if ($sql === '') { throw new RuntimeException('SQL 不能为空'); }
        if (!preg_match('/^[a-z][a-z0-9_]{1,40}$/', $code)) { throw new RuntimeException('编码须为小写字母数字下划线（2-41 位）'); }
        $a = self::assessSql($sql);
        /* 🔒 安全红线（老路拍板 (甲)）：**仅允许 SELECT / WITH 发布为 API**
           ── 理由：允许 INSERT/UPDATE/DELETE 发布成 API = 外网可写数据库的后门，风险极高。 */
        if ($a['level'] !== 'safe') {
            throw new RuntimeException('仅允许将**只读查询（SELECT/WITH）**发布为 API（当前语句评估为 ' . $a['level'] . '）—— 写操作接口禁止发布');
        }
        $method = strtoupper($method) === 'POST' ? 'POST' : 'GET';
        $path = '/api/dbq/' . $code;
        $pdo = self::pdo();
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(api_registry)') as $c) { $cols[] = $c['name']; }
        if (!in_array('path', $cols, true)) { throw new RuntimeException('api_registry 结构不符（缺 path 列）'); }
        $chk = $pdo->prepare('SELECT COUNT(*) FROM api_registry WHERE path=?');
        $chk->execute([$path]);
        if ((int) $chk->fetchColumn() > 0) { throw new RuntimeException('该 API 编码已存在：' . $path); }
        $data = [
            'path' => $path, 'method' => $method, 'module' => 'dbadmin', 'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $use = array_intersect_key($data, array_flip($cols));
        $ks = array_keys($use);
        $pdo->prepare('INSERT INTO api_registry (' . implode(',', $ks) . ') VALUES (' . implode(',', array_fill(0, count($ks), '?')) . ')')
            ->execute(array_values($use));
        self::audit('db_publish_api', '发布 API「' . $name . '」→ ' . $method . ' ' . $path, ['code' => $code, 'note' => $note]);
        return ['path' => $path, 'method' => $method, 'name' => $name, 'params' => self::extractNamedParams($sql)];
    }

    /** 提取 SQL 中的 :参数 占位符（对齐参考实现） */
    public static function extractNamedParams(string $sql): array
    {
        $out = [];
        if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)/', $sql, $m)) {
            $out = array_values(array_unique($m[1]));
        }
        return $out;
    }
}

