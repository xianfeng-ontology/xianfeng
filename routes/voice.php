<?php
/* ═══════════════════════════════════════════════════════════
   /api/voice · 鲜锋语音助手后端（Portal 版 · 老路 2026-08-14）
   指令解析逻辑在共享核心 core/voice-cmd.php（平台一致，防漂移）；
   本文件只注入本系统的 open 目标解析（form_defs + app_defs + 常用页面）
   ═══════════════════════════════════════════════════════════ */
$voiceCmdShared = __DIR__ . '/../core/voice-cmd.php';
if (is_file($voiceCmdShared)) { require_once $voiceCmdShared; }

if (str_starts_with($path, '/api/voice') && class_exists('VoiceCmd', false)) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }

    if ($path === '/api/voice/command' && $method === 'POST') {
        $pdo = db();
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $text = trim((string) ($body['text'] ?? ''));
        $cfgFile = __DIR__ . '/../config/engines.php';
        $ekey = is_file($cfgFile) ? ((require $cfgFile)['secret'] ?? 'xianfeng-sso-2026-0813') : 'xianfeng-sso-2026-0813';
        $result = VoiceCmd::parse($text, $ekey, function (string $t) use ($pdo): array {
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
            /* ⭐ 语音→智能填报（create）：t = __CREATE__docType__fieldsJson（共享核心 VoiceCmd::resolveCreate） */
            if (str_starts_with($t, '__CREATE__')) {
                $rest = substr($t, 10);
                $p1 = strpos($rest, '__');
                if ($p1 === false) { return ['url' => '', 'found' => '', 'prefill' => []]; }
                $dt = substr($rest, 0, $p1);
                $fields = json_decode(substr($rest, $p1 + 2), true) ?: [];
                $formCodes = [];
                $st = $pdo->query("SELECT code, name FROM form_defs WHERE code IN ('f-po-master','f-sales-order','f-prod-order') AND enabled=1");
                foreach ($st as $f) { $formCodes[$f['code']] = $f['name']; }
                $catMap = ['采购' => 'DOC_PO_NB', '销售' => 'DOC_SO_OR', '生产' => 'DOC_PP_YBSM'];
                $formFields = [];
                foreach (array_keys($formCodes) as $fc) {
                    $fm = [];
                    $mst = $pdo->prepare("SELECT field_name, COALESCE(field_label,'') fl FROM master_field_defs WHERE master_code=?");
                    $mst->execute([$fc]);
                    foreach ($mst as $mf) { if ($mf['fl'] !== '') { $fm[$mf['fl']] = $mf['field_name']; } }
                    $formFields[$fc] = $fm;
                }
                return VoiceCmd::resolveCreate($pdo, $dt, $fields, [
                    'form_codes' => $formCodes, 'category_map' => $catMap, 'form_fields' => $formFields,
                ]);
            }
            /* ① 表单码直查 */
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9\-_]*$/', $t)) {
                $st = $pdo->prepare('SELECT code, name FROM form_defs WHERE code=?'); $st->execute([$t]);
                if ($f = $st->fetch(PDO::FETCH_ASSOC)) { $url = '/form.php?f=' . $f['code']; $found = $f['name']; }
            }
            /* ② form_defs 名称模糊匹配 */
            if ($url === '') {
                $st = $pdo->prepare("SELECT code, name FROM form_defs WHERE name LIKE ? ORDER BY code LIMIT 6"); $st->execute(['%' . $t . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($cand) { $f = $cand[0]; $url = '/form.php?f=' . $f['code']; $found = $f['name'] . (count($cand) > 1 ? '（共' . count($cand) . '个匹配）' : ''); }
            }
            /* ③ APP 直达（app_defs） */
            if ($url === '') {
                $st = $pdo->prepare("SELECT code, name FROM app_defs WHERE name LIKE ? OR code LIKE ? ORDER BY code LIMIT 6"); $st->execute(['%' . $t . '%', '%' . strtoupper($t) . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($cand) { $f = $cand[0]; $url = '/appframe.php?app=' . $f['code']; $found = $f['name'] . '（APP）'; }
            }
            /* ④ 常用页面兜底 */
            if ($url === '') {
                $pages = [
                    '工作台' => '/', '桌面' => '/', '应用中心' => '/', '表单设计' => '/form-designer.php',
                    '流程' => '/flow-center.php', '授权' => '/app-grants.php',
                    '模型' => '/models', '报表' => '/reports', '安全中心' => '/security_center',
                    '日志' => '/logs.php', '实体' => '/ontology.php', '主数据' => '/master-center.php',
                ];
                foreach ($pages as $k => $v) { if (mb_strpos($t, $k) !== false) { $url = $v; $found = $k; break; } }
            }
            /* 沉淀：标准匹配命中（表单/APP/页面映射）→ 记入语音记忆，下次直达（老路 2026-08-14：对了就记住） */
            if ($url !== '' && $t !== '') {
                try {
                    $pdo->prepare("INSERT INTO voice_memory (phrase,target_url,target_name,hit_count,last_hit,status,created_at,updated_at) VALUES (?,?,?,1,datetime('now','localtime'),1,datetime('now','localtime'),datetime('now','localtime')) ON CONFLICT(phrase,target_url) DO UPDATE SET hit_count=hit_count+1, last_hit=datetime('now','localtime'), updated_at=datetime('now','localtime'), status=1")
                        ->execute([$t, $url, $found]);
                } catch (Throwable $e) {}
            }
            return ['url' => $url, 'found' => $found];
        });
        json_out($result);
    }

    /* ── 语音记忆管理 + 纠错（v1.1 · 老路 2026-08-14：管理页 + 说"不对"就停用）── */
    $pdo = db();
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS voice_memory (id INTEGER PRIMARY KEY AUTOINCREMENT, phrase TEXT NOT NULL, target_url TEXT NOT NULL, target_name TEXT NOT NULL DEFAULT '', hit_count INTEGER DEFAULT 1, last_hit TEXT, status INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_voice_mem ON voice_memory(phrase, target_url)");
    } catch (Throwable $e) {}

    if ($path === '/api/voice-memory' && $method === 'GET') {
        /* 列表 + 统计（GET 无副作用） */
        $kw = trim((string) ($_GET['kw'] ?? ''));
        $sql = 'SELECT id, phrase, target_url, target_name, hit_count, last_hit, status, created_at FROM voice_memory';
        $args = [];
        if ($kw !== '') { $sql .= ' WHERE phrase LIKE ? OR target_name LIKE ? OR target_url LIKE ?'; $args = ['%' . $kw . '%', '%' . $kw . '%', '%' . $kw . '%']; }
        $sql .= ' ORDER BY status DESC, hit_count DESC, last_hit DESC LIMIT 200';
        $st = $pdo->prepare($sql); $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $stat = $pdo->query('SELECT COUNT(*) total, COALESCE(SUM(status=1),0) active, COALESCE(SUM(hit_count),0) hits FROM voice_memory')->fetch(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'rows' => $rows, 'stat' => $stat]);
    }
    if ($path === '/api/voice-memory/toggle' && $method === 'POST') {
        $b = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int) ($b['id'] ?? 0); $st2 = (int) ($b['status'] ?? 1);
        if ($id <= 0) { json_out(['ok' => false, 'error' => '缺少 id']); }
        $pdo->prepare('UPDATE voice_memory SET status=?, updated_at=datetime(\'now\',\'localtime\') WHERE id=?')->execute([$st2 === 0 ? 0 : 1, $id]);
        json_out(['ok' => true]);
    }
    if ($path === '/api/voice-memory/delete' && $method === 'POST') {
        $b = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int) ($b['id'] ?? 0);
        if ($id <= 0) { json_out(['ok' => false, 'error' => '缺少 id']); }
        $pdo->prepare('DELETE FROM voice_memory WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    if ($path === '/api/voice/forget' && $method === 'POST') {
        /* 纠错：用户说"不对" → 停用该口语词的所有记忆（下次不再直连） */
        $b = json_decode(file_get_contents('php://input'), true) ?: [];
        $phrase = trim((string) ($b['phrase'] ?? ''));
        if ($phrase === '') { json_out(['ok' => false, 'error' => '缺少 phrase']); }
        $n = $pdo->prepare('UPDATE voice_memory SET status=0, updated_at=datetime(\'now\',\'localtime\') WHERE phrase=?')->execute([$phrase]);
        json_out(['ok' => true, 'disabled' => $n]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
