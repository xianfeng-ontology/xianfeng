<?php
/* ---------------- 智能体中心（数字员工：可配置 · 可灵活增加） ---------------- */
if ($path === '/api/agents' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* 🔄 G1（2026-10-27）：Agent 定义母本在策元（宪法 T1）⇒ 先引用；失败降级本地 */
    $rows = null;
    try {
        require_once __DIR__ . '/../core/RefReadService.php';
        $r = RefReadService::read('agent_defs');
        if (is_array($r)) {
            usort($r, fn($a, $b) => [(string)($a['domain'] ?? ''), (int)($a['id'] ?? 0)] <=> [(string)($b['domain'] ?? ''), (int)($b['id'] ?? 0)]);
            $rows = $r;
        }
    } catch (Throwable $e) { $rows = null; }
    if ($rows === null) {
        error_log('[G1] agent_defs 引用失败，降级本地');
        $st = Database::pdo()->query('SELECT * FROM agent_defs ORDER BY domain, id');
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    // 附加经验统计
    foreach ($rows as &$r) {
        $es = Database::pdo()->prepare('SELECT COUNT(*) c FROM agent_experiences WHERE agent_key=?');
        $es->execute([$r['code']]);
        $r['exp_count'] = (int) $es->fetchColumn();
    }
    json_out(['ok' => true, 'agents' => $rows]);
}
if ($path === '/api/agents' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    if ($action === 'add') {
        $code = trim((string) ($d['code'] ?? ''));
        $name = trim((string) ($d['name'] ?? ''));
        if ($code === '' || $name === '') { json_out(['ok' => false, 'error' => '代号与名称必填']); }
        $row = [
            'code' => $code, 'name' => $name, 'icon' => $d['icon'] ?? '🤖', 'domain' => $d['domain'] ?? '研发',
            'module' => $d['module'] ?? '', 'role' => $d['role'] ?? '', 'enabled' => (int) ($d['enabled'] ?? 1),
            'model' => $d['model'] ?? 'auto', 'tier' => $d['tier'] ?? 'auto', 'temperature' => $d['temperature'] ?? '0.7',
            'max_tokens' => (int) ($d['max_tokens'] ?? 4096), 'context_window' => (int) ($d['context_window'] ?? 32768),
            'prompt' => $d['prompt'] ?? '', 'output_format' => $d['output_format'] ?? 'markdown',
            'knowledge_domain' => $d['knowledge_domain'] ?? '', 'learn_enabled' => (int) ($d['learn_enabled'] ?? 1),
            'learn_reference' => (int) ($d['learn_reference'] ?? 1), 'shortcut' => $d['shortcut'] ?? '',
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        /* 🔄 G1：Agent 定义写策元（宪法 T1）；失败降级本地并留痕 */
        $newId = null;
        try {
            require_once __DIR__ . '/../core/RefWriteService.php';
            $newId = RefWriteService::insert('agent_defs', $row, ['code']);
            if ($newId === null) { error_log('[G1] agent_defs 新增失败，降级本地'); }
        } catch (Throwable $e) { $newId = null; }
        if ($newId === null) {
            $pdo->prepare('INSERT INTO agent_defs (code,name,icon,domain,module,role,enabled,model,tier,temperature,max_tokens,context_window,prompt,output_format,knowledge_domain,learn_enabled,learn_reference,shortcut,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$code, $name, $row['icon'], $row['domain'], $row['module'], $row['role'], $row['enabled'],
                    $row['model'], $row['tier'], $row['temperature'], $row['max_tokens'], $row['context_window'], $row['prompt'],
                    $row['output_format'], $row['knowledge_domain'], $row['learn_enabled'], $row['learn_reference'],
                    $row['shortcut'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            $newId = (int) $pdo->lastInsertId();
        }
        json_out(['ok' => true, 'id' => $newId]);
    }
    if ($action === 'update') {
        $fields = ['name','icon','domain','module','role','model','tier','temperature','output_format','knowledge_domain','prompt','shortcut'];
        $sets = []; $vals = [];
        foreach ($fields as $f) { if (array_key_exists($f, $d)) { $sets[] = "$f = ?"; $vals[] = (string) $d[$f]; } }
        foreach (['enabled','max_tokens','context_window','learn_enabled','learn_reference'] as $f) { if (array_key_exists($f, $d)) { $sets[] = "$f = ?"; $vals[] = (int) $d[$f]; } }
        if (!$sets) { json_out(['ok' => false, 'error' => '无更新字段']); }
        $sets[] = 'updated_at = ?'; $vals[] = date('Y-m-d H:i:s'); $vals[] = $id;
        /* 🔄 G1：先写策元；失败降级本地 */
        $fields2 = [];
        foreach ($fields as $f) { if (array_key_exists($f, $d)) $fields2[$f] = (string) $d[$f]; }
        foreach (['enabled','max_tokens','context_window','learn_enabled','learn_reference'] as $f) { if (array_key_exists($f, $d)) $fields2[$f] = (int) $d[$f]; }
        $fields2['updated_at'] = date('Y-m-d H:i:s');
        $aff = null;
        try {
            require_once __DIR__ . '/../core/RefWriteService.php';
            $aff = RefWriteService::update('agent_defs', $id, $fields2);
            if ($aff === null) { error_log('[G1] agent_defs 更新失败，降级本地'); }
        } catch (Throwable $e) { $aff = null; }
        if ($aff === null) {
            $pdo->prepare("UPDATE agent_defs SET " . implode(',', $sets) . " WHERE id = ?")->execute($vals);
        }
        json_out(['ok' => true, 'message' => '已更新']);
    }
    if ($action === 'toggle') {
        /* 🔄 G1：当前状态也要从母本读（否则本地副本为空 ⇒ 永远只往一个方向翻） */
        $cur = null;
        try {
            require_once __DIR__ . '/../core/RefReadService.php';
            $rr = RefReadService::read('agent_defs', ['id' => $id]);
            if (is_array($rr) && $rr) { $cur = (int)($rr[0]['enabled'] ?? 0); }
        } catch (Throwable $e2) { $cur = null; }
        if ($cur === null) {
            $st = $pdo->prepare('SELECT enabled FROM agent_defs WHERE id=?'); $st->execute([$id]);
            $cur = (int) ($st->fetchColumn() ?: 0);
        }
        $next = $cur ? 0 : 1;
        /* 🔄 G1：先写策元；失败降级本地 */
        $aff = null;
        try {
            require_once __DIR__ . '/../core/RefWriteService.php';
            $aff = RefWriteService::update('agent_defs', $id, ['enabled' => $next, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($aff === null) { error_log('[G1] agent_defs 启停失败，降级本地'); }
        } catch (Throwable $e) { $aff = null; }
        if ($aff === null) {
            $pdo->prepare('UPDATE agent_defs SET enabled=?,updated_at=? WHERE id=?')->execute([$next, date('Y-m-d H:i:s'), $id]);
        }
        json_out(['ok' => true, 'enabled' => $next]);
    }
    if ($action === 'delete') {
        /* 🔄 G1：先删策元；失败降级本地 */
        $aff = null;
        try {
            require_once __DIR__ . '/../core/RefWriteService.php';
            $aff = RefWriteService::delete('agent_defs', $id);
            if ($aff === null) { error_log('[G1] agent_defs 删除失败，降级本地'); }
        } catch (Throwable $e) { $aff = null; }
        if ($aff === null) {
            $pdo->prepare('DELETE FROM agent_defs WHERE id=?')->execute([$id]);
        }
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------------- 智能体经验库（数字员工学习闭环：记录→检索→反馈） ---------------- */
function exp_embed(string $text): ?array
{
    $m = ModelRouter::route('embedding', '', 0);
    if (!$m) { return null; }
    return ModelRouter::embed($m, $text);
}
function exp_cosim(array $a, array $b): float
{
    $n = min(count($a), count($b));
    $dot = 0.0; $na = 0.0; $nb = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dot += $a[$i] * $b[$i];
        $na += $a[$i] * $a[$i];
        $nb += $b[$i] * $b[$i];
    }
    if ($na == 0 || $nb == 0) { return 0.0; }
    return $dot / (sqrt($na) * sqrt($nb));
}
if ($path === '/api/agent/experience' && $method === 'POST') {
    $me = currentUser();
    // 支持智味/策元引擎签名调用（Agent 自动沉淀经验）
    if (!$me && !EngineAuth::verify($method, $path, file_get_contents('php://input'), getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? 'record');
    $pdo = Database::pdo();
    if ($action === 'record') {
        $agent = (string) ($d['agent'] ?? 'general');
        $scene = trim((string) ($d['scene'] ?? ''));
        $output = trim((string) ($d['output'] ?? ''));
        if ($scene === '' || $output === '') { json_out(['ok' => false, 'error' => '场景与输出必填']); }
        $inputSummary = trim((string) ($d['input'] ?? ''));
        $tags = trim((string) ($d['tags'] ?? ''));
        // 向量化（bge-m3）
        $vec = exp_embed($scene . ' ' . $inputSummary);
        $pdo->prepare('INSERT INTO agent_experiences (agent_key,scene,input_summary,output,feedback,weight,tags,embedding,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$agent, $scene, $inputSummary, $output, 'accepted', 1.0, $tags, $vec ? json_encode($vec) : '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        // 智能体标签同步到 Agent 配置（下次调用可见）
        json_out(['ok' => true, 'id' => $id, 'embedded' => $vec !== null]);
    }
    if ($action === 'search') {
        $agent = (string) ($d['agent'] ?? '');
        $query = trim((string) ($d['query'] ?? ''));
        $top = min(10, (int) ($d['top'] ?? 5));
        $qvec = $query !== '' ? exp_embed($query) : null;
        $sql = 'SELECT * FROM agent_experiences' . ($agent !== '' ? ' WHERE agent_key = ?' : '') . ' ORDER BY id DESC LIMIT 200';
        $st = $agent !== '' ? $pdo->prepare($sql) : $pdo->query($sql);
        if ($agent !== '') { $st->execute([$agent]); }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $scored = [];
        foreach ($rows as $r) {
            $score = 0.0;
            if ($qvec !== null && !empty($r['embedding'])) {
                $ev = json_decode($r['embedding'], true);
                if (is_array($ev)) { $score += exp_cosim($qvec, $ev) * 0.8; }
            }
            if ($query !== '') {
                if (mb_strpos($r['scene'], $query) !== false) { $score += 0.3; }
                if (mb_strpos($r['tags'], $query) !== false) { $score += 0.2; }
            }
            $score *= (float) $r['weight'];
            $scored[] = ['id' => (int) $r['id'], 'agent' => $r['agent_key'], 'scene' => $r['scene'], 'output' => $r['output'], 'feedback' => $r['feedback'], 'weight' => (float) $r['weight'], 'tags' => $r['tags'], 'score' => round($score, 4)];
        }
        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
        json_out(['ok' => true, 'hits' => array_slice($scored, 0, $top)]);
    }
    if ($action === 'feedback') {
        $id = (int) ($d['id'] ?? 0);
        $fb = in_array($d['feedback'] ?? '', ['accepted', 'modified', 'rejected'], true) ? $d['feedback'] : 'accepted';
        $weight = match ($fb) { 'accepted' => 1.5, 'modified' => 1.0, 'rejected' => 0.2 };
        $pdo->prepare('UPDATE agent_experiences SET feedback=?,weight=?,updated_at=? WHERE id=?')
            ->execute([$fb, $weight, date('Y-m-d H:i:s'), $id]);
        json_out(['ok' => true, 'weight' => $weight]);
    }
    if ($action === 'list') {
        $agent = (string) ($d['agent'] ?? '');
        $sql = 'SELECT id,agent_key,scene,feedback,weight,tags,created_at FROM agent_experiences' . ($agent !== '' ? ' WHERE agent_key = ?' : '') . ' ORDER BY id DESC LIMIT 50';
        $st = $agent !== '' ? $pdo->prepare($sql) : $pdo->query($sql);
        if ($agent !== '') { $st->execute([$agent]); }
        json_out(['ok' => true, 'list' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
