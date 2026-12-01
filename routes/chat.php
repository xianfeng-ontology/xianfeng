<?php
/* ═══════════════════════════════════════════════════════════
   /api/chat · 鲜锋 AI 对话助手（老路 2026-08-14 对话模式升级）
   POST /api/chat/ask {messages:[{role,content}], voice:bool}
   ① 指令预判：VoiceCmd 解析——open → 导航 + 功能 intro；fill/click → command
   ② 问答路径：检索知识库（KbService bigram RAG）+ 本体（分类/字段）→ 注入上下文 → AI 解答
   原则：AI 只出草案、人确认；上下文只在请求内传递（不持久化，隐私优先）
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/voice-cmd.php';
require_once __DIR__ . '/../core/KbService.php';
require_once __DIR__ . '/../core/PromptService.php';

if (str_starts_with($path, '/api/chat/')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    @ini_set('max_execution_time', '300');
    @set_time_limit(300);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $cfgFile = __DIR__ . '/../config/engines.php';
    $ekey = is_file($cfgFile) ? ((require $cfgFile)['secret'] ?? 'xianfeng-sso-2026-0813') : 'xianfeng-sso-2026-0813';

    $gatewayAsk = function (array $messages, int $maxTokens = 2000) use ($ekey) {
        $base = 'http://127.0.0.1:8080/api/ai-gateway/v1';
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $ekey],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        if ($code !== 200 || !$j) { return ['ok' => false, 'error' => '网关无响应（HTTP ' . $code . '）']; }
        $content = $j['choices'][0]['message']['content'] ?? '';
        if ($content === '') { return ['ok' => false, 'error' => '模型无输出']; }
        return ['ok' => true, 'content' => $content];
    };

    /* ── AI 就绪检测（老路 2026-08-14：对话前先检测 AI 是否到位，避免白说）── */
    if ($path === '/api/chat/status' && $method === 'GET') {
        $base = 'http://127.0.0.1:8080/api/ai-gateway/v1';
        $ch = curl_init($base . '/models');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['X-AI-Key: ' . $ekey],
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        $models = is_array($j['data'] ?? null) ? $j['data'] : (is_array($j['models'] ?? null) ? $j['models'] : []);
        $ok = $code === 200 && count($models) > 0;
        json_out(['ok' => $ok, 'gateway' => $code, 'models' => count($models), 'error' => $ok ? '' : ($err !== '' ? $err : ('HTTP ' . $code . (count($models) === 0 ? '，模型池无可用模型' : '')))]);
    }

    if ($path === '/api/chat/ask' && $method === 'POST') {
        $pdo = db();
        $messages = (array) ($body['messages'] ?? []);
        /* 清洗消息（只保留 role/content 字符串） */
        $hist = [];
        foreach ($messages as $m) {
            if (!is_array($m)) { continue; }
            $role = (string) ($m['role'] ?? '');
            $content = trim((string) ($m['content'] ?? ''));
            if (in_array($role, ['system', 'user', 'assistant'], true) && $content !== '') { $hist[] = ['role' => $role, 'content' => $content]; }
        }
        $lastUser = '';
        for ($i = count($hist) - 1; $i >= 0; $i--) { if ($hist[$i]['role'] === 'user') { $lastUser = $hist[$i]['content']; break; } }
        if ($lastUser === '') { json_out(['ok' => false, 'error' => '没有可处理的发言']); }

        /* ── ① 指令预判（VoiceCmd：open/fill/click/ask） ── */
        $openResolve = function (string $t) use ($pdo): array {
            $url = ''; $found = '';
            /* 0️⃣ 语音学习记忆（口语词→目标 URL，越用越准——老路 2026-08-14：对了就记住，下次不错） */
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS voice_memory (id INTEGER PRIMARY KEY AUTOINCREMENT, phrase TEXT NOT NULL, target_url TEXT NOT NULL, target_name TEXT NOT NULL DEFAULT '', hit_count INTEGER DEFAULT 1, last_hit TEXT, status INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)");
                $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_voice_mem ON voice_memory(phrase, target_url)");
                $st = $pdo->prepare('SELECT target_url, target_name FROM voice_memory WHERE status=1 AND phrase=? LIMIT 1'); $st->execute([$t]);
                if ($m = $st->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->prepare('UPDATE voice_memory SET hit_count=hit_count+1, last_hit=datetime(\'now\',\'localtime\'), updated_at=datetime(\'now\',\'localtime\') WHERE phrase=? AND target_url=?')->execute([$t, $m['target_url']]);
                    return ['url' => $m['target_url'], 'found' => $m['target_name']];
                }
            } catch (Throwable $e) {}
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9\-_]*$/', $t)) {
                $st = $pdo->prepare('SELECT code, name FROM form_defs WHERE code=?'); $st->execute([$t]);
                if ($f = $st->fetch(PDO::FETCH_ASSOC)) { $url = '/form.php?f=' . $f['code']; $found = $f['name']; }
            }
            if ($url === '') {
                $st = $pdo->prepare("SELECT code, name FROM form_defs WHERE name LIKE ? ORDER BY code LIMIT 8"); $st->execute(['%' . $t . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($cand) { $f = $cand[0]; $url = '/form.php?f=' . $f['code']; $found = $f['name'] . (count($cand) > 1 ? '（共' . count($cand) . '个匹配）' : ''); }
            }
            /* ③ APP 直达（app_defs——与 voice.php 对齐，老路 2026-08-14 实测对话窗找不到 APP）
               url 型 APP 直跳页面；页签型 APP 走 appframe 引擎 */
            if ($url === '') {
                $st = $pdo->prepare("SELECT code, name, url FROM app_defs WHERE name LIKE ? OR code LIKE ? ORDER BY code LIMIT 6"); $st->execute(['%' . $t . '%', '%' . strtoupper($t) . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($cand) { $f = $cand[0]; $url = !empty($f['url']) ? $f['url'] : '/appframe.php?code=' . $f['code']; $found = $f['name'] . '（APP）'; }
            }
            /* 系统页面映射（平台通用：工作台/应用中心/报表/日志等——对话窗语音直达系统页，老路 2026-08-14）
               存在性探测：DOCUMENT_ROOT 有对应文件/路由才映射（portal/ontology 页面集合不同，共享文件自动适配）；
               顺序在表单匹配后、主数据兜底前——"工作台"必须命中 / 不被劫持 */
            if ($url === '') {
                $docRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
                $hasPage = function (string $p) use ($docRoot): bool {
                    if ($p === '' || $p === '/') { return true; } /* 工作台根路径恒存在 */
                    if ($docRoot === '') { return true; }
                    $base = rtrim($docRoot, '/\\');
                    return is_file($base . $p . '.php') || is_file($base . $p) || is_file($base . '/routes/' . basename($p) . '.php');
                };
                $pages = [
                    '工作台' => '/', '桌面' => '/', '应用中心' => '/', '表单设计' => '/form-designer.php', '流程' => '/flow-center.php',
                    '授权' => '/app-grants.php', '模型' => '/models', '报表' => '/reports',
                    '安全中心' => '/security_center', '日志' => '/logs.php', '实体' => '/form-biz-center.php', '主数据' => '/master-center.php',
                ];
                foreach ($pages as $k => $vs) {
                    if (mb_strpos($t, $k) === false) { continue; }
                    foreach ((array) $vs as $v) {
                        if ($hasPage($v)) { $url = $v; $found = $k; break 2; }
                    }
                }
            }
            /* 沉淀：标准匹配命中（表单/APP/页面映射）→ 记入语音记忆，下次直达（老路 2026-08-14：对了就记住） */
            if ($url !== '' && $t !== '') {
                try {
                    $pdo->prepare("INSERT INTO voice_memory (phrase,target_url,target_name,hit_count,last_hit,status,created_at,updated_at) VALUES (?,?,?,1,datetime('now','localtime'),1,datetime('now','localtime'),datetime('now','localtime')) ON CONFLICT(phrase,target_url) DO UPDATE SET hit_count=hit_count+1, last_hit=datetime('now','localtime'), updated_at=datetime('now','localtime'), status=1")
                        ->execute([$t, $url, $found]);
                } catch (Throwable $e) {}
            }
            return ['url' => $url, 'found' => $found];
        };
        $vc = VoiceCmd::parse($lastUser, $ekey, $openResolve);
        $cmd = $vc['cmd'] ?? [];
        $action = (string) ($cmd['action'] ?? 'ask');

        if ($action === 'open') {
            /* 指令：打开功能 → 查表单字段生成 intro（这个功能做什么 / 需要你做什么） */
            $url = (string) ($cmd['url'] ?? '');
            if ($url !== '') {
                $intro = '';
                if (preg_match('/f=([a-zA-Z0-9\-_]+)/', $url, $mm)) {
                    $st = $pdo->prepare('SELECT code, name, entity FROM form_defs WHERE code=?'); $st->execute([$mm[1]]);
                    if ($frm = $st->fetch(PDO::FETCH_ASSOC)) {
                        $fl = $pdo->prepare('SELECT label FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort LIMIT 8'); $fl->execute([$frm['entity']]);
                        $fnames = array_map(fn ($r) => (string) $r['label'], $fl->fetchAll(PDO::FETCH_ASSOC));
                        $r2 = $gatewayAsk([
                            ['role' => 'system', 'content' => \PromptService::get(db(), 'chat_guide',
                                '你是鲜锋系统的功能导览助手。用一句话告诉用户这个功能是做什么的、当前需要他做什么（如填写哪些信息、保存）。30-60 字，口语化，不要解释。')],
                            ['role' => 'user', 'content' => '功能：' . ($frm['name'] ?? $mm[1]) . '；主要字段：' . ($fnames ? implode('、', array_slice($fnames, 0, 6)) : '（无）')],
                        ], 300);
                        $intro = $r2['ok'] ? trim($r2['content']) : '请按页面字段填写信息，保存后生效。';
                    }
                } elseif (preg_match('/app=([A-Za-z0-9\-_]+)/', $url, $ma)) {
                    /* APP 直达的导览（app_defs.intro 简介，无需调 AI） */
                    $st = $pdo->prepare('SELECT name, intro FROM app_defs WHERE code=?'); $st->execute([$ma[1]]);
                    if ($app = $st->fetch(PDO::FETCH_ASSOC)) {
                        $intro = '已打开「' . ($app['name'] ?? $ma[1]) . '」应用' . ((string) ($app['intro'] ?? '') !== '' ? '，' . mb_substr($app['intro'], 0, 90) : '，请直接使用。');
                    }
                }
                if ($intro === '') { $intro = '请按页面字段填写信息，保存后生效。'; }
                json_out(['ok' => true, 'type' => 'command', 'action' => 'open', 'url' => $url, 'found' => (string) ($cmd['found'] ?? ''), 'intro' => $intro]);
            }
            json_out(['ok' => true, 'type' => 'command', 'action' => 'open', 'url' => '', 'found' => (string) ($cmd['found'] ?? ''), 'intro' => '未找到该功能，试试说全名。']);
        }
        if ($action === 'fill' || $action === 'click') {
            json_out(['ok' => true, 'type' => 'command', 'action' => $action, 'target' => (string) ($cmd['target'] ?? '')]);
        }

        /* ── ② 问答路径：检索知识库 + 本体 → RAG 上下文 → AI 解答 ──
           （知识库/本体表是各引擎自有数据——共享文件需跨系统降级：表缺失/异常时跳过检索纯 AI 解答，老路 2026-08-14 实测 portal 无本体表致 fatal） */
        $kbDocs = [];
        try { $kbDocs = KbService::search($lastUser, 5); } catch (Throwable $e) { $kbDocs = []; }
        $kbCtx = '';
        foreach ($kbDocs as $d) {
            $kbCtx .= '【知识】' . (string) ($d['title'] ?? '') . '：' . mb_substr((string) ($d['content'] ?? ''), 0, 300) . "\n";
        }
        /* 🔗 订单知识图谱注入：问题含订单号（SO-xxx）→ 自动拉取订单全貌（客户/料品/配方类别链 + 执行 + 统计）
           老路 2026-08-15「活知识图谱」战略：AI 员工掌握订单全部相关资源 */
        if (preg_match('/SO[-_]?\d{8}[-_][A-Za-z0-9]+/', $lastUser, $gm)) {
            try {
                $soNo = strtoupper((string) $gm[0]);
                $kgLine = null;
                foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'sales_order\'')->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                    $od = json_decode((string) $gr['data_json'], true) ?: [];
                    if ((string) ($od['salesorder'] ?? '') === $soNo) { $kgLine = $od; break; }
                }
                if ($kgLine) {
                    $catMap = [];
                    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $cr) { $catMap[$cr['category_code']] = $cr; }
                    $chain = function (string $code) use ($catMap): string {
                        $names = []; $g = 0;
                        while ($code !== '' && isset($catMap[$code]) && $g++ < 8) { array_unshift($names, (string) $catMap[$code]['category_name']); $code = (string) $catMap[$code]['parent_code']; }
                        return implode('>', $names);
                    };
                    $kgTxt = '【订单知识图谱·' . $soNo . '】订单类型=' . (string) ($kgLine['salesordertype'] ?? '') . ' 客户=' . (string) ($kgLine['soldtoparty'] ?? '') . ' 状态=' . (string) ($kgLine['status'] ?? '') . ' 金额=' . (string) ($kgLine['totalnetamount'] ?? '');
                    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'cus_master\'')->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                        $cd = json_decode((string) $cr['data_json'], true) ?: [];
                        if (in_array((string) ($cd['code'] ?? ''), [(string) ($kgLine['soldtoparty'] ?? '')], true) || (string) ($cd['erp_code'] ?? '') === (string) ($kgLine['soldtoparty'] ?? '')) {
                            $kgTxt .= '；客户类别=' . $chain((string) ($cd['resource_category'] ?? '')) . ' 信用=' . (string) ($cd['credit_status'] ?? '正常'); break;
                        }
                    }
                    foreach ((array) ($kgLine['_subs']['items'] ?? []) as $it) {
                        $im = (string) ($it['material'] ?? ''); if ($im === '') continue;
                        $ic = '';
                        foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity IN (\'raw_master\',\'pkg_master\',\'wip_master\',\'prod_master\')')->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                            $md = json_decode((string) $mr['data_json'], true) ?: [];
                            if ((string) ($md['code'] ?? '') === $im) { $ic = $chain((string) ($md['resource_category'] ?? '')); break; }
                        }
                        $kgTxt .= '；物料=' . $im . ' x' . (string) ($it['quantity'] ?? '') . (string) ($it['salesunit'] ?? '') . ' 类别=' . ($ic ?: '未分类');
                        foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'frm_master\'')->fetchAll(PDO::FETCH_ASSOC) as $fr) {
                            $fd = json_decode((string) $fr['data_json'], true) ?: [];
                            if ((string) ($fd['product_code'] ?? '') !== $im) continue;
                            $boms = [];
                            foreach ((array) ($fd['_subs']['components'] ?? []) as $c2) { $boms[] = (string) ($c2['comp_code'] ?? '') . ':' . (string) ($c2['comp_qty'] ?? '') . (string) ($c2['comp_unit'] ?? ''); }
                            if ($boms) $kgTxt .= '；配方BOM=' . implode(',', $boms);
                            break;
                        }
                    }
                    $kgTxt .= '。AI 回答此订单问题必须基于以上真实数据。' . "\n";
                    $kbCtx .= $kgTxt;
                }
            } catch (Throwable $e) { /* 图谱注入失败不影响问答 */ }
        }
        /* 📊 主数据动态指标注入：问题含主数据编码（PRD/RAW/PKG/WIP/CUS/SUP/K0xxx）→ 注入活状态摘要
           老路 2026-08-15：动态数据是系统自增长/自增智慧的关键——AI 掌握主数据活状态而非原始流水 */
        require_once __DIR__ . '/../core/DynStatService.php';
        $dynMap = [
            '/\bPRD-\d{8}-\d{3}\b/' => 'prod_master', '/\bRAW-\d{8}-\d{3}\b/' => 'raw_master',
            '/\bPKG-\d{8}-\d{3}\b/' => 'pkg_master', '/\bWIP-\d{8}-\d{3}\b/' => 'wip_master',
            '/\bCUS-\d{8}-\d{3}\b/' => 'cus_master', '/\bK\d{4,5}\b/' => 'cus_master',
            '/\bSUP-\d{8}-\d{3}\b/' => 'sup_master',
        ];
        foreach ($dynMap as $pat => $ent) {
            if (preg_match($pat, $lastUser, $dm)) {
                $dt = DynStatService::dynText($ent, strtoupper((string) $dm[0]));
                if ($dt !== '') { $kbCtx .= '【动态状态·' . $ent . '】' . $dt . "\n"; }
            }
        }
        /* 🏷 AI 标注注入：问题含主数据编码 → 注入该对象已确认的标注台账（③ 数据标注 AI 员工的知识沉淀，活知识图谱） */
        if (preg_match('/\b(PRD|RAW|PKG|WIP|CUS|SUP)-\d{8}-\d{3}\b|\bK\d{4,5}\b/', $lastUser, $am)) {
            try {
                $code = strtoupper((string) $am[0]);
                $entMap = ['PRD' => 'prod_master', 'RAW' => 'raw_master', 'PKG' => 'pkg_master', 'WIP' => 'wip_master', 'CUS' => 'cus_master', 'SUP' => 'sup_master'];
                $ent = '';
                foreach ($entMap as $p => $e) { if (str_starts_with($code, $p)) { $ent = $e; break; } }
                if ($ent === '' && preg_match('/^K\d{4,5}$/', $code)) { $ent = 'cus_master'; }
                if ($ent !== '') {
                    $tid = 0; $tname = '';
                    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=' . $pdo->quote($ent))->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                        $gd = json_decode((string) $gr['data_json'], true) ?: [];
                        if ((string) ($gd['code'] ?? '') === $code) { $tid = (int) $gr['id']; $tname = (string) ($gd['name'] ?? ''); break; }
                    }
                    if ($tid > 0) {
                        $st = $pdo->prepare("SELECT annot_type, key, value, confidence FROM annot_items WHERE target_type=? AND target_id=? AND status='confirmed' ORDER BY id");
                        $st->execute([$ent, $tid]);
                        $anns = $st->fetchAll(PDO::FETCH_ASSOC);
                        if ($anns) {
                            $parts = [];
                            foreach ($anns as $a) { $parts[] = (string) $a['key'] . '=' . (string) $a['value'] . '(' . round((float) $a['confidence'] * 100) . '%)'; }
                            $kbCtx .= '【AI标注·' . ($tname ?: $code) . '】' . implode('；', $parts) . "。AI 回答该对象问题时参考以上已确认标注。\n";
                        }
                    }
                }
            } catch (Throwable $e) { /* 标注注入失败不影响问答 */ }
        }
        /* 📚 知识文档图谱注入：问题涉及 知识/文档/手册/标准/培训/规则/规范/SOP 等词
           → 注入知识文档分类全貌（② 知识文档域挂载后的图谱消费：AI 知道企业有哪些知识资产、归属哪类） */
        if (preg_match('/知识|文档|手册|标准|培训|规则|规范|指南|SOP|制度/', $lastUser)) {
            try {
                $kbCats = [];
                foreach ($pdo->query("SELECT resource_category, COUNT(*) c FROM kb_docs WHERE resource_category IS NOT NULL GROUP BY resource_category") as $kr) {
                    $kbCats[(string) $kr['resource_category']] = (int) $kr['c'];
                }
                if ($kbCats) {
                    $cm = [];
                    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $cr) { $cm[$cr['category_code']] = $cr; }
                    $chn = function (string $code) use ($cm): string {
                        $names = []; $g = 0;
                        while ($code !== '' && isset($cm[$code]) && $g++ < 8) { array_unshift($names, (string) $cm[$code]['category_name']); $code = (string) $cm[$code]['parent_code']; }
                        return implode('>', $names);
                    };
                    $parts = [];
                    foreach ($kbCats as $c2 => $n) { $parts[] = $chn($c2) . '×' . $n; }
                    $kbCtx .= '【知识文档图谱】企业知识库共 ' . array_sum($kbCats) . ' 篇已分类文档：' . implode('，', $parts) . '。AI 回答知识/规范/操作类问题优先参考对应分类文档内容。' . "\n";
                }
            } catch (Throwable $e) { /* 文档图谱注入失败不影响问答 */ }
        }
        /* 🚨 AI 推演预警注入：问题涉及 库存/预警/风险/缺货/断货/信用 等词 → 注入系统预警（从查数到预判） */
        if (preg_match('/预警|风险|缺货|断货|库存|信用|异常|告警/', $lastUser)) {
            try {
                $alTxt = DynStatService::alertsText();
                if ($alTxt !== '') { $kbCtx .= $alTxt . "\n"; }
            } catch (Throwable $e) { /* 预警注入失败不影响问答 */ }
        }
        /* 本体检索：分类 + 字段定义按 bigram 词匹配（cat_category/cat_field 为本体特有表，先查存在性） */
        $ontCtx = '';
        $hasOnt = false;
        try {
            $ontT = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('cat_category','cat_field')")->fetchAll(PDO::FETCH_COLUMN);
            $hasOnt = count($ontT) === 2;
        } catch (Throwable $e) { $hasOnt = false; }
        $terms = array_values(array_filter(explode(' ', KbService::bigram($lastUser))));
        if ($hasOnt && $terms) {
            $catHits = [];
            foreach ($terms as $tt) {
                $st = $pdo->prepare("SELECT category_name, description FROM cat_category WHERE ont_type='mat' AND (category_name LIKE ? OR description LIKE ?) LIMIT 6");
                $st->execute(['%' . $tt . '%', '%' . $tt . '%']);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) { $catHits[(string) $c['category_name']] = (string) $c['description']; }
            }
            foreach (array_slice($catHits, 0, 5, true) as $cn => $cd) {
                $ontCtx .= '【分类】' . $cn . ($cd !== '' ? '：' . mb_substr($cd, 0, 120) : '') . "\n";
            }
            $fldHits = [];
            foreach ($terms as $tt) {
                $st = $pdo->prepare("SELECT field_name, description FROM cat_field WHERE (field_name LIKE ? OR description LIKE ?) LIMIT 6");
                $st->execute(['%' . $tt . '%', '%' . $tt . '%']);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) { $fldHits[(string) $f['field_name']] = (string) $f['description']; }
            }
            foreach (array_slice($fldHits, 0, 5, true) as $fn2 => $fd2) {
                $ontCtx .= '【字段】' . $fn2 . ($fd2 !== '' ? '：' . mb_substr($fd2, 0, 100) : '') . "\n";
            }
        }
        $sys = '你是「鲜锋」的企业 AI 助手，熟悉食品行业研发/生产/经营体系（本体分类、主数据、知识库）。'
            . '结合下方检索到的知识库与本体系信息回答用户问题；只讲事实、不编造，不确定就说不确定；'
            . '回答简洁实用（100 字内），口语化，可直接念出来。';
        if ($kbCtx === '' && $ontCtx === '') {
            /* 检索为空：明确禁止编造（老路 2026-08-14 实测：AI 编造"健康巡检在 生产>巡检管理"等不存在的路径） */
            $sys .= "\n\n重要：本次未检索到任何相关资料。若用户询问系统功能/数据位置，必须如实回答「未检索到相关资料」，并建议确认功能名称或联系管理员；严禁编造功能模块、路径或数据。";
        }
        /* 功能存在性清单：注入系统真实表单/APP 名，AI 对照判断防编造（老路 2026-08-14 实测 AI 编造不存在功能的位置） */
        try {
            $fnNames = $pdo->query('SELECT name FROM form_defs ORDER BY code LIMIT 50')->fetchAll(PDO::FETCH_COLUMN);
            $fnNames2 = $pdo->query('SELECT name FROM app_defs ORDER BY code LIMIT 30')->fetchAll(PDO::FETCH_COLUMN);
            $fnList = implode('、', array_filter(array_unique(array_merge($fnNames, $fnNames2))));
        } catch (Throwable $e) { $fnList = ''; }
        $sys .= "\n\n系统中真实存在的功能（表单/APP）：" . ($fnList !== '' ? $fnList : '（当前系统暂无表单/APP）') . "。"
            . "\n重要规则：用户询问的功能若不在上述清单中，必须如实回答「未检索到该功能」并建议确认名称；严禁编造该功能存在、所在模块或操作路径。";
        if ($kbCtx !== '') { $sys .= "\n\n" . $kbCtx; }
        if ($ontCtx !== '') { $sys .= "\n" . $ontCtx; }
        /* 最近 8 条对话作上下文 */
        $ctxMsgs = array_merge([['role' => 'system', 'content' => $sys]], array_slice($hist, -8));
        $r = $gatewayAsk($ctxMsgs, 800);
        if (!$r['ok']) { json_out($r); }
        json_out(['ok' => true, 'type' => 'answer', 'text' => trim($r['content'])]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
