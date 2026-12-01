<?php
/**
 * MasterDataService — 主数据服务（P1 主数据建设 · 对标 GB/T 47854-2026）
 * 职责：统一编码生成（前缀表对齐 docs/主数据编码规范.md）+ 生命周期状态机 + CRUD + 版本/历史
 * 规范：纯类、不输出 HTML、不读超全局、异常返回数组（数组 [ok=>bool, error/code/data]）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class MasterDataService`（平台级治本）。 */
if (class_exists('MasterDataService', false)) { return; }

class MasterDataService
{
    /** 编码前缀表（对齐 docs/主数据编码规范.md · 2026-08-16） */
    public const PREFIX = [
        'org'       => 'GRP-',   // 组织-集团
        'company'   => 'CMP-',   // 组织-公司
        'dept'      => 'DEPT-',  // 组织-部门
        'site'      => 'SITE-',  // 组织-工厂/场地
        'material'  => 'MAT-',   // 物料
        'person'    => 'EMP-',   // 人员
        'customer'  => 'CUS-',   // 客户
        'supplier'  => 'SUP-',   // 供应商
        'project'   => 'PRJ-',   // 项目
        'equipment' => 'EQP-',   // 设备
        'process'   => 'PRC-',   // 工艺
    ];

    /** 状态机：当前状态 → 允许流转的目标状态（draft→申请→发布；变更/停用受控） */
    public const STATUS_FLOW = [
        'draft'   => ['pending', 'retired'],
        'pending' => ['active', 'retired'],
        'active'  => ['pending', 'retired'],
        'retired' => ['active'], // 停用可复活（经重新发布）
    ];

    /** 序号位数（对齐编码规范：定长补零） */
    public const SEQ_LEN = 5;

    /** 类别合法 + 前缀 */
    public static function prefix(string $category): ?string
    {
        return self::PREFIX[$category] ?? null;
    }

    /** 生成统一编码：前缀 + 5 位定长序号（同类别最大序号 +1，查重防冲突） */
    public static function generateCode(PDO $pdo, string $category): string
    {
        $prefix = self::prefix($category);
        if ($prefix === null) {
            throw new RuntimeException('未知主数据类别：' . $category);
        }
        $st = $pdo->prepare("SELECT code FROM master_data WHERE category=? AND code LIKE ? ORDER BY code DESC LIMIT 1");
        $st->execute([$category, $prefix . '%']);
        $last = $st->fetchColumn();
        $seq = 1;
        if ($last !== false) {
            $num = (int) substr((string) $last, strlen($prefix));
            $seq = $num + 1;
        }
        $code = $prefix . str_pad((string) $seq, self::SEQ_LEN, '0', STR_PAD_LEFT);
        // 查重（并发兜底：唯一约束 + 生成冲突则递增）
        $try = 0;
        while ($try < 50) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM master_data WHERE code=?');
            $chk->execute([$code]);
            if ((int) $chk->fetchColumn() === 0) { break; }
            $seq++;
            $code = $prefix . str_pad((string) $seq, self::SEQ_LEN, '0', STR_PAD_LEFT);
            $try++;
        }
        return $code;
    }

    /** 新建主数据（draft 态，自动生成编码 + 初始历史） */
    public static function create(PDO $pdo, string $category, string $name, string $owner = '', string $createdBy = '', string $categoryCode = ''): array
    {
        $name = trim($name);
        if ($name === '') { return ['ok' => false, 'error' => '名称不能为空']; }
        if (self::prefix($category) === null) { return ['ok' => false, 'error' => '未知类别：' . $category]; }
        /* 🧬 本体分类（引用策元本体 · 外挂只读库 · 2026-09-17 掘其用 S3）
           口径：category = 本地枚举（决定编码前缀）；category_code = 策元本体分类编码（可选·引用）。
           校验：给了就须能在策元本体内找到（防挂错）；策元不可达 ⇒ 降级为不挂（**不阻断业务**）。 */
        $categoryCode = trim($categoryCode);
        if ($categoryCode !== '') {
            try {
                require_once __DIR__ . '/ExternalRef.php';
                $found = false;
                foreach (ExternalRef::options('mat') as $o) {
                    if (($o['code'] ?? '') === $categoryCode) { $found = true; break; }
                }
                if (!$found) { return ['ok' => false, 'error' => '本体分类不存在：' . $categoryCode . '（请从策元本体重选）']; }
            } catch (Throwable $e) {
                $categoryCode = '';
            }
        }
        $code = self::generateCode($pdo, $category);
        $history = [[
            'action' => 'create', 'status' => 'draft', 'version' => 1,
            'by' => $createdBy, 'at' => date('Y-m-d H:i:s'),
            'note' => '新建主数据' . ($categoryCode !== '' ? ('（本体分类 ' . $categoryCode . '）') : ''),
        ]];
        $st = $pdo->prepare('INSERT INTO master_data (category, code, name, status, version, owner, history, created_by, category_code) VALUES (?,?,?,?,?,?,?,?,?)');
        $st->execute([$category, $code, $name, 'draft', 1, $owner, json_encode($history, JSON_UNESCAPED_UNICODE), $createdBy, $categoryCode]);
        $id = (int) $pdo->lastInsertId();
        return ['ok' => true, 'id' => $id, 'code' => $code, 'name' => $name, 'status' => 'draft', 'category_code' => $categoryCode];
    }

    /** 列表（按类别/状态筛选） */
    public static function list(PDO $pdo, string $category = '', string $status = ''): array
    {
        $sql = 'SELECT * FROM master_data WHERE 1=1';
        $params = [];
        if ($category !== '') { $sql .= ' AND category=?'; $params[] = $category; }
        if ($status !== '') { $sql .= ' AND status=?'; $params[] = $status; }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 详情 */
    public static function get(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM master_data WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 状态流转（状态机 + 版本递增 + 历史记录；停用=retired 不删除防断链） */
    public static function transition(PDO $pdo, int $id, string $to, string $by = '', string $note = ''): array
    {
        $row = self::get($pdo, $id);
        if (!$row) { return ['ok' => false, 'error' => '主数据不存在']; }
        $allowed = self::STATUS_FLOW[$row['status']] ?? [];
        if (!in_array($to, $allowed, true)) {
            return ['ok' => false, 'error' => '状态流转非法：' . $row['status'] . ' → ' . $to];
        }
        $history = json_decode((string) $row['history'], true) ?: [];
        $version = (int) $row['version'];
        if ($to === 'active' && $row['status'] !== 'active') { $version++; } // 发布/再发布递增版本
        $history[] = [
            'action' => $row['status'] . '→' . $to, 'status' => $to, 'version' => $version,
            'by' => $by, 'at' => date('Y-m-d H:i:s'), 'note' => $note,
        ];
        $now = date('Y-m-d H:i:s');
        $activeAt = (string) ($row['active_at'] ?? '');
        $retiredAt = (string) ($row['retired_at'] ?? '');
        if ($to === 'active' && $activeAt === '') { $activeAt = $now; }          // 首次发布记生效时间
        if ($to === 'active' && $row['status'] === 'retired') { $retiredAt = ''; } // 重新发布清失效
        if ($to === 'retired') { $retiredAt = $now; }                            // 停用记失效时间
        $st = $pdo->prepare('UPDATE master_data SET status=?, version=?, history=?, active_at=?, retired_at=?, updated_at=? WHERE id=?');
        $st->execute([$to, $version, json_encode($history, JSON_UNESCAPED_UNICODE), $activeAt, $retiredAt, $now, $id]);
        return ['ok' => true, 'id' => $id, 'code' => $row['code'], 'status' => $to, 'version' => $version];
    }

    /** 质量报告（对标国标：完整性/准确性/唯一性/及时性/一致性） */
    public static function qualityReport(PDO $pdo): array
    {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM master_data')->fetchColumn();
        $byStatus = [];
        foreach ($pdo->query('SELECT status, COUNT(*) c FROM master_data GROUP BY status') as $r) { $byStatus[$r['status']] = (int) $r['c']; }
        $noOwner = (int) $pdo->query("SELECT COUNT(*) FROM master_data WHERE owner='' OR owner IS NULL")->fetchColumn();
        $noName = (int) $pdo->query("SELECT COUNT(*) FROM master_data WHERE name='' OR name IS NULL")->fetchColumn();
        $dupNames = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT category, name FROM master_data GROUP BY category, name HAVING COUNT(*) > 1)")->fetchColumn();
        $dupCodes = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT code FROM master_data GROUP BY code HAVING COUNT(*) > 1)")->fetchColumn();
        $stale = (int) $pdo->query("SELECT COUNT(*) FROM master_data WHERE status IN ('draft','pending') AND updated_at < datetime('now','-7 day')")->fetchColumn();
        return [
            'total' => $total,
            'by_status' => $byStatus,
            'completeness' => ['total' => $total, 'no_owner' => $noOwner, 'no_name' => $noName, 'rate' => $total > 0 ? round((int) $pdo->query("SELECT COUNT(*) FROM master_data WHERE owner!='' AND name!=''")->fetchColumn() / $total * 100, 1) : 100],
            'accuracy' => ['note' => '准确性口径待定义：主数据值与权威源一致性的业务校验规则（P2 落地）'],
            'uniqueness' => ['dup_names' => $dupNames, 'dup_codes' => $dupCodes],
            'timeliness' => ['stale_over_7d' => $stale],
            'consistency' => ['note' => '跨引擎一致性待 ontology/xianfeng 接入 master_data 后比对'],
        ];
    }

    /** 一致性检查（对标国标：跨系统一致）。内部：主数据自身无重复/状态合法；跨引擎：待引擎接入比对 */
    public static function consistencyCheck(PDO $pdo): array
    {
        $issues = [];
        // 内部：编码重复（库约束兜底，双保险）
        $dupCodes = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT code FROM master_data GROUP BY code HAVING COUNT(*) > 1)")->fetchColumn();
        if ($dupCodes > 0) { $issues[] = "编码重复 {$dupCodes} 组"; }
        // 内部：状态合法性（非法状态值）
        $badStatus = (int) $pdo->query("SELECT COUNT(*) FROM master_data WHERE status NOT IN ('draft','pending','active','retired')")->fetchColumn();
        if ($badStatus > 0) { $issues[] = "非法状态 {$badStatus} 条"; }
        // 跨引擎：ontology/xianfeng 接入 master_data 后比对同编码值（当前未接入）
        $engines = [];
        foreach (['ceyuan' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db', 'zhiwei' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db'] as $name => $path) {
            if (is_file($path)) {
                try {
                    $ep = new PDO('sqlite:' . $path);
                    $has = $ep->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='master_data'")->fetchColumn();
                    $engines[$name] = (int) $has > 0 ? '已接入' : '未接入';
                } catch (Throwable $e) { $engines[$name] = '读取失败'; }
            } else { $engines[$name] = '库不存在'; }
        }
        return [
            'internal' => ['issues' => $issues, 'status' => count($issues) === 0 ? 'ok' : 'has_issues'],
            'cross_engine' => $engines,
            'note' => '跨引擎比对：接入 master_data 的引擎将按 code 与 portal 主数据逐条比对（值一致=通过）',
        ];
    }

    /** 修改名称/责任人（draft/pending 可改；active 需走变更申请 = 转 pending） */
    public static function update(PDO $pdo, int $id, string $name = '', string $owner = ''): array
    {
        $row = self::get($pdo, $id);
        if (!$row) { return ['ok' => false, 'error' => '主数据不存在']; }
        if ($row['status'] === 'retired') { return ['ok' => false, 'error' => '已停用不可改']; }
        if ($row['status'] === 'active') { return ['ok' => false, 'error' => '已发布主数据不可直接修改，请先转 pending（变更申请）']; }
        $history = json_decode((string) $row['history'], true) ?: [];
        $changed = [];
        if ($name !== '' && $name !== $row['name']) { $changed['name'] = $row['name'] . '→' . $name; }
        if ($owner !== '' && $owner !== $row['owner']) { $changed['owner'] = $row['owner'] . '→' . $owner; }
        if ($changed) {
            $history[] = ['action' => 'update', 'status' => $row['status'], 'version' => $row['version'], 'by' => '', 'at' => date('Y-m-d H:i:s'), 'note' => json_encode($changed, JSON_UNESCAPED_UNICODE)];
            $st = $pdo->prepare('UPDATE master_data SET name=COALESCE(NULLIF(?,\'\'), name), owner=COALESCE(NULLIF(?,\'\'), owner), history=?, updated_at=? WHERE id=?');
            $st->execute([$name, $owner, json_encode($history, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
        }
        return ['ok' => true];
    }

    /**
     * P4 AI 智能归类（2026-08-18 · 草案→人工确认范式）
     * 输入名称 → LLM 建议类别（11 类闭集，来自 PREFIX 常量单一事实源）→ 严格校验 ∈ PREFIX
     * 非法/无法归类 → 返回"无法归类请人工选择"（禁 AI 自造类别）
     * 纯读：不写任何表（GET 无副作用铁律）
     */
    public static function suggestCategory(PDO $pdo, string $name): array
    {
        $name = trim($name);
        if ($name === '') { return ['ok' => false, 'error' => '名称不能为空']; }
        $cats = array_keys(self::PREFIX);
        $catLabel = [
            'org' => '组织-集团', 'company' => '组织-公司', 'dept' => '组织-部门', 'site' => '组织-工厂/场地',
            'material' => '物料', 'person' => '人员', 'customer' => '客户', 'supplier' => '供应商',
            'project' => '项目', 'equipment' => '设备', 'process' => '工艺',
        ];
        $prompt = "你是主数据分类专家。根据主数据名称，从以下 11 类闭集中选最合适的类别（只输出 JSON）：\n"
            . implode(' / ', array_map(fn($c) => "{$c}（" . ($catLabel[$c] ?? $c) . "）", $cats)) . "\n"
            . "名称：{$name}\n"
            . '只输出 JSON：{"category":"类别英文键","confidence":0-1}。若无法判断，category 输出 "unknown"，confidence 0。';
        try {
            @set_time_limit(120); // P6-LLM: 本地 GLM/chat2api 响应慢（网关 30-60s），放宽 PHP 执行上限
            require_once __DIR__ . '/Config.php';
            $base = Config::get('ai_engine_base_url', 'http://127.0.0.1:8080/api/ai-gateway/v1');
            $key = Config::get('ai_engine_api_key', '');
            $model = Config::get('ai_engine_model_chat', 'auto');
            $ch = curl_init(rtrim($base, '/') . '/chat/completions');
            $payload = ['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]], 'max_tokens' => 80];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $key],
                CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $resp = curl_exec($ch);
            curl_close($ch);
            $j = json_decode((string) $resp, true);
            $content = $j['choices'][0]['message']['content'] ?? null;
            // 网关（GLM/chat2api）可能返回双重转义 JSON（\"），先反转义再解析
            if (is_string($content) && strpos($content, '\\\"') !== false) {
                $content = stripslashes($content);
            }
            if (!is_string($content) || trim($content) === '') {
                return ['ok' => false, 'error' => 'AI 暂时无法判断，请人工选择类别'];
            }
            // 提取 JSON（容忍包裹文本）
            $body = $content;
            if (preg_match('/\{[^{}]*"category"[^{}]*\}/', $body, $m)) { $body = $m[0]; }
            $j2 = json_decode($body, true);
            $cat = (string) ($j2['category'] ?? '');
            $conf = (float) ($j2['confidence'] ?? 0);
            // 闭集严格校验：不在 PREFIX 内 → 无法归类（禁 AI 自造类别）
            if ($cat === '' || $cat === 'unknown' || !isset(self::PREFIX[$cat])) {
                return ['ok' => false, 'error' => '无法归类，请人工选择类别', 'hint' => '建议人工选择'];
            }
            return ['ok' => true, 'category' => $cat, 'label' => ($catLabel[$cat] ?? $cat), 'confidence' => $conf];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'AI 归类服务暂不可用：' . $e->getMessage()];
        }
    }
}
