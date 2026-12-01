<?php
/**
 * PromptService.php — 提示词管理（老路 2026-08-18：提示词非常重要，不能写死在代码里——要有提示词编辑 APP，才是可学习自增长的系统）
 * v1 收敛（小八审核 2026-08-18）：prompt_defs 表 + 运行时按 key 注入（无 key/未启用**无缝回退代码默认**）+ 版本历史行一键回退
 * 能力：
 *   1. get($key, $default)：取启用版提示词；无/停用 → 返回 $default（删库不断业务=灰度安全垫）
 *   2. listAll()：每个 key 的当前启用版 + 元信息（供编辑 APP 列表）
 *   3. history($key)：版本历史行（供回退/对比）
 *   4. save()：保存新版本（旧版 enabled=0，历史行保留可一键回退）
 *   5. toggle($id)：启用指定版本（同 key 其他版本停用）
 *   6. disable($key)：停用整个 key → 消费方回退代码默认
 * 消费方范式：$sys = PromptService::get($pdo, 'smart_extract_convert', '内置默认提示词');
 * 边界：只读写 prompt_defs（配置资产），不碰业务库；GET 无副作用铁律照守
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class PromptService`（平台级治本）。 */
if (class_exists('PromptService', false)) { return; }

class PromptService
{
    /** 建表（幂等）——过「建表三条」：明确需求✓（老路指示）有代码消费✓（试点 2 处）有 UI 操作✓（编辑 APP）
     *  小八核验 2026-08-18：加 locked 列——安全敏感 key（query_sql 等）锁定禁改，防提示词被篡改绕过安全防线 */
    public static function ensureTable(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS prompt_defs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pkey TEXT NOT NULL,
            name TEXT NOT NULL DEFAULT '',
            scene TEXT NOT NULL DEFAULT '',
            version INTEGER NOT NULL DEFAULT 1,
            content TEXT NOT NULL DEFAULT '',
            enabled INTEGER NOT NULL DEFAULT 1,
            locked INTEGER NOT NULL DEFAULT 0,
            created_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT ''
        )");
        /* 存量表补 locked 列（幂等） */
        try { $pdo->exec("ALTER TABLE prompt_defs ADD COLUMN locked INTEGER NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* 已存在则忽略 */ }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_prompt_pkey ON prompt_defs (pkey, enabled, version DESC)");
    }

    /** 取启用版提示词；无 key/未启用 → 返回 $default（无缝回退，删库不断业务）
     *  小八核验 2026-08-18：static 数组缓存——同 key 同请求只查一次（ensureTable 不重复 DDL，热路径零浪费） */
    public static function get(\PDO $pdo, string $key, string $default = ''): string
    {
        if ($key === '') { return $default; }
        static $cache = [];
        if (isset($cache[$key])) { return $cache[$key]; }
        try {
            self::ensureTable($pdo);
            $st = $pdo->prepare('SELECT content FROM prompt_defs WHERE pkey=? AND enabled=1 ORDER BY version DESC LIMIT 1');
            $st->execute([$key]);
            $c = $st->fetchColumn();
            $cache[$key] = is_string($c) && $c !== '' ? $c : $default;
            return $cache[$key];
        } catch (Throwable $e) {
            $cache[$key] = $default; /* 表不存在/异常 → 回退默认，绝不抛错断业务 */
            return $cache[$key];
        }
    }

    /** 列表：每个 key 的当前生效行（小八核验 2026-08-18：取启用行优先——回退旧版后显示「启用」而非「默认回退」；无启用行取最新版标停用） */
    public static function listAll(\PDO $pdo): array
    {
        try {
            self::ensureTable($pdo);
            $rows = $pdo->query("SELECT a.id, a.pkey, a.name, a.scene, a.version, a.enabled, a.locked, a.created_by, a.created_at, a.content,
                (SELECT COUNT(*) FROM prompt_defs b WHERE b.pkey=a.pkey) AS ver_count,
                (SELECT COUNT(*) FROM prompt_defs c WHERE c.pkey=a.pkey AND c.enabled=1) AS enabled_count
                FROM prompt_defs a
                WHERE a.id = (SELECT x.id FROM prompt_defs x WHERE x.pkey=a.pkey ORDER BY x.enabled DESC, x.version DESC LIMIT 1)
                ORDER BY a.pkey")->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /** 历史版本行（回退用）：按版本倒序 */
    public static function history(\PDO $pdo, string $key): array
    {
        try {
            self::ensureTable($pdo);
            $st = $pdo->prepare('SELECT id, version, content, enabled, created_by, created_at FROM prompt_defs WHERE pkey=? ORDER BY version DESC');
            $st->execute([$key]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** 保存新版本：同 key 旧版全部停用，新版本号=max+1；返回 ['ok','id','version']
     *  $locked：安全敏感 key 标记锁定（configure 时从 defaults 带出；已锁定 key 禁再次 save） */
    public static function save(\PDO $pdo, string $key, string $name, string $scene, string $content, string $by, int $locked = 0): array
    {
        if ($key === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) { return ['ok' => false, 'error' => 'key 非法（须字母开头，字母数字下划线）']; }
        if (trim($content) === '') { return ['ok' => false, 'error' => '提示词内容不能为空']; }
        if (mb_strlen($content) > 20000) { return ['ok' => false, 'error' => '提示词过长（≤20000 字）']; }
        try {
            self::ensureTable($pdo);
            /* 🔒 locked 校验（小八核验 2026-08-18：安全敏感 key 锁定禁改） */
            $lk = $pdo->prepare('SELECT MAX(locked) FROM prompt_defs WHERE pkey=?');
            $lk->execute([$key]);
            if ((int) $lk->fetchColumn() === 1) { return ['ok' => false, 'error' => '该提示词已锁定（安全敏感，禁修改）——请管理员解锁或联系维护']; }
            $pdo->beginTransaction();
            /* 同 key 全部停用（旧版历史行保留 enabled=0） */
            $pdo->prepare('UPDATE prompt_defs SET enabled=0 WHERE pkey=?')->execute([$key]);
            $st = $pdo->prepare('SELECT COALESCE(MAX(version),0) FROM prompt_defs WHERE pkey=?');
            $st->execute([$key]);
            $ver = (int) $st->fetchColumn() + 1;
            $ins = $pdo->prepare('INSERT INTO prompt_defs (pkey,name,scene,version,content,enabled,locked,created_by,created_at) VALUES (?,?,?,?,?,1,?,?,?)');
            $ins->execute([$key, mb_substr($name, 0, 80), mb_substr($scene, 0, 200), $ver, $content, $locked, mb_substr($by, 0, 40), date('Y-m-d H:i:s')]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
            return ['ok' => true, 'id' => $id, 'version' => $ver];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            return ['ok' => false, 'error' => '保存失败：' . $e->getMessage()];
        }
    }

    /** 启用指定版本（回退：同 key 其他版本停用，该行 enabled=1）；返回 ['ok','version'] */
    public static function toggle(\PDO $pdo, int $id): array
    {
        try {
            self::ensureTable($pdo);
            $st = $pdo->prepare('SELECT pkey FROM prompt_defs WHERE id=?');
            $st->execute([$id]);
            $pkey = (string) $st->fetchColumn();
            if ($pkey === '') { return ['ok' => false, 'error' => '版本不存在']; }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE prompt_defs SET enabled=0 WHERE pkey=?')->execute([$pkey]);
            $pdo->prepare('UPDATE prompt_defs SET enabled=1 WHERE id=?')->execute([$id]);
            $pdo->commit();
            return ['ok' => true];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            return ['ok' => false, 'error' => '切换失败：' . $e->getMessage()];
        }
    }

    /** 停用整个 key → 消费方回退代码默认；返回 ['ok'] */
    public static function disable(\PDO $pdo, string $key): array
    {
        try {
            self::ensureTable($pdo);
            $pdo->prepare('UPDATE prompt_defs SET enabled=0 WHERE pkey=?')->execute([$key]);
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '停用失败：' . $e->getMessage()];
        }
    }

    /** 已接入消费方的 key（消费方代码已调 PromptService::get）——单一事实源（小八建议 2026-08-18：勿在页面硬编码漂移） */
    public const LIVE_KEYS = ['smart_extract_ocr', 'smart_extract_convert', 'assist_suggest', 'assist_risk'];

    public static function liveKeys(): array
    {
        return self::LIVE_KEYS;
    }

    /**
     * 全部已知提示词消费点登记（老路 2026-08-18：提示词 APP 要能看见所有入口——含代码写死未接入的）
     * 每项：key / name / scene / content（代码内置默认，'配置'时抄入 prompt_defs）
     * 已接入（走 PromptService::get）：smart_extract_ocr/smart_extract_convert/assist_suggest/assist_risk
     * 未接入（代码写死，登记为入口，配置后改消费方接入——见 6.83 迁移清单）
     */
    public static function defaults(): array
    {
        return [
            /* ══ 已接入试点（改即生效） ══ */
            'smart_extract_ocr' => [
                'name' => '拍照提取·OCR 出文字', 'scene' => '视觉模型把图片文字提取为 Markdown 给人看（两步法第一步）',
                'content' => '识别这张图片，提取上面**所有**文字，用 Markdown 格式输出（表格用 | 列 | 格式，标题用 #，字段名与值分行）。保留原有排版结构，不要遗漏任何文字。',
            ],
            'smart_extract_convert' => [
                'name' => '拍照/文本提取·转表单 JSON', 'scene' => 'OCR 文字（人确认后）→ 按表单结构模板+枚举转主子表 JSON（两步法第二步）',
                'content' => '你是企业业务表单的智能录入助手。下面给出【表单结构模板】（字段 name、含义 label、类型、枚举可选值）和【素材语义文本】。'
                    . '请根据素材内容，按模板生成结构化 JSON，严格只输出 JSON（不要 markdown 包裹、不要任何解释）。'
                    . '输出格式固定为：{"fields":{"字段name":"值"},"sub":{"子表name":[{列name:"值"},...]}}，没有子表时 sub 为 {}。'
                    . '规则：1)fields/sub 的键**必须用模板里的字段 name / 子表列 name**，把素材内容智能填入语义最匹配的字段（如 单据编号→采购申请号、供应商/地址/合计→申请描述，可合并到一个文本字段）；'
                    . '2)字段有枚举可选值（enum）时，值**必须从枚举里选最匹配的**（如 申请来源=语音/MRP/手工…），无对应不填；'
                    . '3)素材里如果有表格/货物清单（多行明细），**必须**把每行填到 sub 的数组（行数=表格数据行数，这是重点不能省略），列键用子表列 name，素材列名（货品名称/数量/单价）语义对应子表列（物料/需求数量/参考价格）；'
                    . '4)素材没有的信息不输出，绝不编造；5)日期提取为 YYYY-MM-DD、数值纯数字；6)单位/规格保留原文。'
                    . "\n【输出示例（格式参照，键换成模板里的 name）】\n"
                    . '{"fields":{"purchaserequisition":"CGDD-001","creationdate":"2026-08-18"},"sub":{"items":[{"material":"信管飞出纳记账软件","requestedquantity":"1","baseunit":"套","purchaserequisitionprice":"790.00"}]}}',
            ],
            'assist_suggest' => [
                'name' => '填报助手·智能补全建议', 'scene' => 'AI 按已填字段为未填字段给建议值（草案，人确认）',
                'content' => '你是企业订单填报助手。以下是表单字段清单与用户已填内容，请为【未填字段】给出合理建议值（贴合该业务单据语义；枚举字段用枚举值；无法确定留空）。',
            ],
            'assist_risk' => [
                'name' => 'AI 风险预判', 'scene' => '评审业务单据风险（数据异常/合规/不合理），输出三态',
                'content' => '你是企业风控助手。评审下面业务单据，判断是否存在风险（数据异常/合规问题/明显不合理），只输出 JSON：{"risk":"无风险|低风险|高风险","reason":"一句原因"}。不要解释。',
            ],
            /* ══ 未接入（代码写死 · 登记入口 · 配置后需消费方接入） ══ */
            'smart_voice_fill' => [
                'name' => '语音转写·AI 拆填', 'scene' => '一句话 → 按字段清单拆解多字段（smart.php voice-fill）',
                'content' => '你是鲜锋表单的智能录入助手。用户说出一条内容，请按给定字段拆解填入。'
                    . '只输出一个 JSON 对象，键必须用字段的 name，值为对应内容；识别不到的字段不输出；'
                    . '数值类字段输出数字；单位/规格等保留原文。不要输出任何解释。',
            ],
            'smart_sub_import' => [
                'name' => '子表导入·AI 转行数据', 'scene' => 'CSV/文本/JSON → 子表行（smart.php sub-import）',
                'content' => '你是鲜锋系统子表数据转换助手。把用户粘贴的 CSV/TSV/表格/JSON/文本内容，转换成子表行数据。'
                    . '只输出一个 JSON 数组，每个元素是一个对象，键必须用给定列名的 name；'
                    . '首行是表头则按表头对应列，无表头则按顺序对应；数值列输出数字；空行忽略；最多输出 200 行。不要输出任何解释。',
            ],
            'forms_ai_approve' => [
                'name' => 'AI 审批助手', 'scene' => '审查单据风险+审批建议（forms.php）',
                'content' => "你是企业业务流程的 AI 审批助手。请审查以下单据，识别风险并给出审批建议。\n"
                    . "重点风险维度：1)供应商相关：资质是否齐全、经营状况、历史拖欠/信誉/纠纷（结合引用数据与知识库）；2)金额/价格合理性（比价、超预算）；3)物料/数量异常；4)合规性（流程/权限/依据缺失）；5)引用单据的上下文风险。\n"
                    . "输出严格 JSON（不要 markdown 包裹）：{\"risks\":[{\"level\":\"high|medium|low\",\"item\":\"风险描述\"}],\"advice\":\"approve|reject|conditional\",\"summary\":\"一句话总评\"}\n"
                    . "规则：没有依据的风险不要臆造（标注'建议核实'）；有知识库依据的明确标注来源。",
            ],
            'forms_extract_convert' => [
                'name' => '通用表单·AI 提取 JSON', 'scene' => '按表单结构从素材提取字段+子表（forms.php extract）',
                'content' => "你是企业业务表单的智能录入助手。根据表单结构从素材提取信息，严格只输出 JSON（不要 markdown 包裹、不要任何其他文字）：\n"
                    . "{\"fields\":{\"字段键\":\"值\"},\"sub\":{\"子表键\":[{\"列键\":\"值\"}]}}\n"
                    . "规则：1)键必须来自下方结构；2)素材没有的信息填空字符串，绝不编造；3)日期必须提取为 YYYY-MM-DD 填到 date 字段、数字纯数字；4)多条明细填 sub 数组、单条主信息填 fields；5)素材是纯文本说明时，说明类字段放 fields。",
            ],
            'forms_extract_vision' => [
                'name' => '通用表单·图片识别文字', 'scene' => '视觉提取图片内容/文字（forms.php image 模式）',
                'content' => '识别这张图片：1)若是二维码/条形码，输出其内容；2)若是单据/标签/实物，提取上面所有文字。输出：二维码内容（如有）+文字内容。',
            ],
            'forms_polish' => [
                'name' => '文档润色', 'scene' => '逐段润色文档（forms.php polish）',
                'content' => '你是企业文档润色助手。对下面的文档段落逐段润色：优化措辞、修正语病、统一风格（{tone}），不改变原意与信息、不增删事实。严格按段落顺序输出润色后的文本，段与段之间用两个换行分隔，不要任何解释文字。',
            ],
            'chat_guide' => [
                'name' => '功能导览助手', 'scene' => '一句话说明功能+当前要做什么（chat.php）',
                'content' => '你是鲜锋系统的功能导览助手。用一句话告诉用户这个功能是做什么的、当前需要他做什么（如填写哪些信息、保存）。30-60 字，口语化，不要解释。',
            ],
            'master_cognition' => [
                'name' => '主数据 AI 认知', 'scene' => '按分类画像回答主数据问题（master_smart.php）',
                'content' => '你是鲜锋大主数据的 AI 认知助手。下面是某条主数据记录的字段摘要（中文标签：值）及其所属分类画像。请结合分类特征回答用户问题，只讲事实、不编造、不确定就说不确定。',
            ],
            'master_vision' => [
                'name' => '主数据拍照识别', 'scene' => '图片识别原料信息 → 字段 JSON（master_smart.php）',
                'content' => '你是鲜锋主数据的智能识别助手。根据图片识别原料信息，只输出 JSON 对象，键用字段中文名，值用识别到的内容；识别不到的字段省略。',
            ],
            'voice_cmd_parse' => [
                'name' => '语音指令解析', 'scene' => '语音 → 结构化动作 JSON（voice-cmd.php）',
                'content' => '你是鲜锋智能语音助手的指令解析器。把用户语音指令解析成结构化 JSON 对象，只输出 JSON，不要解释。'
                    . '动作类型：'
                    . '1) 打开某个功能/表单/页面 → {"action":"open","target":"功能中文名，如 原料主数据"}；'
                    . '2) 要填写某个字段 → {"action":"fill","target":"字段中文名，如 原料名称"}；'
                    . '3) 点击提交/保存/确定/下一步 → {"action":"click","target":"提交"}；'
                    . '4) 新建某类业务单据 → {"action":"create","doc_type":"单据中文名","fields":{"物料":"牛肉","数量":"500","单位":"kg"}}；'
                    . '5) 其他问答或听不清 → {"action":"ask","value":"你的回答或转述"}。',
            ],
            'bills_extract' => [
                'name' => '票据信息提取', 'scene' => '票据文字 → 模板字段 JSON（bills.php）',
                'content' => '你是票据信息提取助手。从票据文字中提取以下字段，只输出 JSON 不要多余文字：'
                    . "\n{tpl}\n" . '票据文字：{text}' . "\n" . '规则：1)只填票据中明确出现的值；2)没有的填空字符串，绝不编造；3)金额税额只填数字；4)日期转 YYYY-MM-DD。',
            ],
            'contract_extract' => [
                'name' => '合同条款提取', 'scene' => '合同文本 → 关键信息 JSON（ContractService.php）',
                'content' => '你是合同条款提取助手。从合同文本中提取关键信息，只输出 JSON 不要多余文字：'
                    . "\n{tpl}\n" . '合同文本：{text}' . "\n" . '规则：1)只填文本中明确出现的值；2)金额只填数字；3)日期转 YYYY-MM-DD；4)没有的填空字符串绝不编造。',
            ],
            'query_sql' => [
                'name' => 'SQL 专家', 'scene' => '自然语言 → SQLite 查询（QueryStudioService.php）', 'locked' => 1, /* 🔒 安全敏感：只 SELECT 防线 */
                'content' => '你是 SQL 专家。根据用户需求生成 SQLite 查询，只输出 SQL（以 SELECT 开头，表名用单数形式，猜不到的表名用常见业务表 recipes/materials/recipe_bom_items/purchase_orders/ontology_materials）。',
            ],
            'integration_contract' => [
                'name' => '集成·API 契约工程师', 'scene' => '外部接口 → 契约 JSON（IntegrationBrainService.php）', 'locked' => 1, /* 🔒 安全敏感：契约错误→下游映射错乱 */
                'content' => '你是严谨的 API 契约工程师，只输出 JSON。',
            ],
            'integration_fieldmap' => [
                'name' => '集成·字段映射', 'scene' => '外部字段 → 我方主数据字段映射（IntegrationBrainService.php）', 'locked' => 1, /* 🔒 安全敏感：字段映射错→数据进错位 */
                'content' => '你是数据集成专家。把外部系统字段映射到我方主数据字段，只输出 JSON。',
            ],
            'cat_ai_classify' => [
                'name' => '物料/文档智能分类', 'scene' => '物料/文档 → 分类树叶子编码（cat-ai.php）', 'locked' => 1, /* 🔒 安全敏感：分类规则被改→数据分错类目 */
                'content' => '你是食品行业物料分类专家。请为以下物料从分类树中选择最合适的分类（只能选叶子分类编码）。'
                    . "\n分类树（编码|完整路径）：\n{tree}\n\n物料清单：\n{list}\n"
                    . "对每个物料返回一行 JSON：{\"id\":物料ID,\"category\":\"分类编码\",\"confidence\":0-1,\"reason\":\"理由\"}\n整体返回 JSON 数组，不要其他文字。",
            ],
        ];
    }

    /** 已知消费点 key 集合（编辑 APP 展示全部入口用） */
    public static function knownKeys(): array
    {
        return array_keys(self::defaults());
    }
}
