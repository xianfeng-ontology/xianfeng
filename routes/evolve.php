<?php
/* ---------------- 能力指纹 · 细胞分裂（认知核：关系引擎 + 演化引擎） ---------------- */
if ($path === '/api/capability/fingerprint' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $apps = db()->query("SELECT a.*, (SELECT COUNT(*) FROM app_tabs t WHERE t.app_id=a.id) tabs FROM app_defs a WHERE a.enabled=1 ORDER BY a.id")->fetchAll(PDO::FETCH_ASSOC);
    $list = [];
    foreach ($apps as $a) {
        $tabs = db()->prepare("SELECT ftype,entity,report_id,agent_code FROM app_tabs WHERE app_id=? AND enabled=1 ORDER BY sort");
        $tabs->execute([$a['id']]);
        $tRows = $tabs->fetchAll(PDO::FETCH_ASSOC);
        $ftypes = array_values(array_unique(array_column($tRows, 'ftype')));
        $autoType = 'data';
        if (in_array('report', $ftypes) && !in_array('form', $ftypes)) $autoType = 'report';
        elseif (in_array('func', $ftypes)) $autoType = 'smart';
        elseif (in_array('doc', $ftypes)) $autoType = 'doc';
        elseif (in_array('dash', $ftypes)) $autoType = 'dash';
        elseif (count($ftypes) >= 3) $autoType = 'composite';
        elseif (in_array('report', $ftypes) && in_array('form', $ftypes)) $autoType = 'composite';
        $list[] = [
            'code' => $a['code'], 'name' => $a['name'], 'domain' => $a['domain'],
            'type' => $a['type'], 'auto_type' => $autoType, 'entity' => $a['entity'],
            'life_sign' => $a['life_sign'] ?? 'new', 'use_count' => (int) ($a['use_count'] ?? 0),
            'tabs' => $tRows, 'dna' => $ftypes,
        ];
    }
    json_out(['ok' => true, 'list' => $list]);
}

/* 细胞分裂：分析高频能力组合 → 建议新细胞（草案） */
if ($path === '/api/capability/suggest' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $suggestions = [];
    $hot = $pdo->query("SELECT entity_code entity, COUNT(*) cnt FROM meta_capability WHERE entity_code != '' GROUP BY entity_code HAVING cnt > 1 ORDER BY cnt DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($hot as $h) {
        $exist = $pdo->prepare("SELECT COUNT(*) FROM app_defs WHERE entity=?");
        $exist->execute([$h['entity']]);
        if ($exist->fetchColumn() == 0) {
            $suggestions[] = ['type' => 'new_app', 'entity' => $h['entity'], 'reason' => "高频实体 {$h['entity']}，建议建独立 APP", 'life_sign' => 'new'];
        }
    }
    $dormant = $pdo->query("SELECT code, name, life_sign, use_count FROM app_defs WHERE life_sign IN ('new','settled') AND enabled=1 ORDER BY use_count ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($dormant as $d) {
        $suggestions[] = ['type' => 'awaken', 'app_code' => $d['code'], 'reason' => "APP {$d['name']}({$d['code']}) 处于 {$d['life_sign']} 状态"];
    }
    json_out(['ok' => true, 'suggestions' => $suggestions, 'count' => count($suggestions)]);
}

/* ---------------- 意图流 · 意图解析（说/点/拍 → 语义理解 → 子任务编排） ---------------- */
if ($path === '/api/intent/parse' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $query = trim((string) ($d['query'] ?? $d['intent'] ?? ''));
    if ($query === '') { json_out(['ok' => false, 'error' => '意图为空']); }
    $pdo = Database::pdo();
    $intents = [];
    $st = $pdo->query("SELECT code, name, entity, domain, intro FROM app_defs WHERE enabled=1");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        foreach ([$a['code'], $a['name'], $a['entity']] as $k) {
            if ($k && mb_strpos($query, $k) !== false) {
                $intents[] = ['type' => 'open_app', 'target' => $a['code'], 'label' => "打开 {$a['name']}({$a['code']})", 'domain' => $a['domain']];
                break;
            }
        }
    }
    $ents = $pdo->query("SELECT DISTINCT code entity, domain FROM meta_entity ORDER BY weight DESC");
    foreach ($ents->fetchAll(PDO::FETCH_ASSOC) as $e) {
        if ($e['entity'] && mb_strpos($query, $e['entity']) !== false) {
            $intents[] = ['type' => 'entity_query', 'target' => $e['entity'], 'label' => "查询实体 {$e['entity']}", 'domain' => $e['domain']];
        }
    }
    $actions = ['新增'=>'new','创建'=>'new','审批'=>'approve','对比'=>'compare','报表'=>'report','统计'=>'report','分析'=>'analyze'];
    foreach ($actions as $kw => $act) {
        if (mb_strpos($query, $kw) !== false) { $intents[] = ['type'=>'action','target'=>$act,'label'=>$kw]; }
    }
    $seen = []; $result = [];
    foreach ($intents as $it) { $key = $it['type'].':'.$it['target']; if (!isset($seen[$key])) { $seen[$key]=true; $result[]=$it; } }
    try { require_once __DIR__.'/../core/EventBus.php'; EventBus::publish('intent.parsed','user_intent',0,['query'=>$query,'intents'=>array_slice($result,0,5)],$me['username']??'','user'); } catch (Throwable $e) {}
    json_out(['ok'=>true,'query'=>$query,'intents'=>array_slice($result,0,5)]);
}

/* ---------------- 元层 API ---------------- */
if ($path === '/api/meta/entity' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $domain = (string) ($_GET['domain'] ?? '');
    $sql = 'SELECT * FROM meta_entity' . ($domain ? ' WHERE domain=?' : '') . ' ORDER BY weight DESC, use_count DESC LIMIT 100';
    $st = Database::pdo()->prepare($sql);
    if ($domain) $st->execute([$domain]); else $st->execute();
    json_out(['ok' => true, 'list' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* ---------------- 关系引擎 API（实体关联发现） ---------------- */
if ($path === '/api/relation/discover' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $entity = trim((string) ($_GET['entity'] ?? ''));
    if ($entity === '') { json_out(['ok' => false, 'error' => '实体为空']); }
    require_once __DIR__ . '/../core/RelationEngine.php';
    $rels = RelationEngine::findRelations($entity);
    json_out(['ok' => true, 'entity' => $entity, 'relations' => $rels, 'count' => count($rels)]);
}

/* 细胞分裂建议（加强版：关系引擎 + 演化引擎联合分析） */
if ($path === '/api/cell/suggest' && $method === 'GET') {
    $me = currentUser();
    if (!$me && !EngineAuth::verify($method, $path, '', getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    require_once __DIR__ . '/../core/RelationEngine.php';
    $cells = RelationEngine::suggestCells();
    json_out(['ok' => true, 'suggestions' => $cells, 'count' => count($cells)]);
}

/* 模式引擎：操作轨迹 → 场景识别 + 智能体推荐 */
if ($path === '/api/pattern/discover') {
    $me = currentUser();
    if (!$me && !EngineAuth::verify($method, $path, '', getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    require_once __DIR__ . '/../core/RelationEngine.php';
    $patterns = RelationEngine::discoverPatterns();
    $entity = (string) ($_GET['entity'] ?? '');
    $agents = RelationEngine::recommendAgents($entity);
    json_out(['ok' => true, 'patterns' => $patterns, 'agents' => $agents, 'count' => count($patterns)]);
}

/* 双飞轮·采纳率 API */
if ($path === '/api/adoption' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    require_once __DIR__ . '/../core/RelationEngine.php';
    RelationEngine::logAdoption(
        (string) ($d['cell_type'] ?? ''),
        (string) ($d['action'] ?? 'viewed'),
        (string) ($d['entity'] ?? ''),
        (string) ($d['app_code'] ?? ''),
        (string) ($me['username'] ?? '')
    );
    $stats = RelationEngine::adoptionStats();
    json_out(['ok' => true, 'stats' => $stats]);
}
if ($path === '/api/adoption' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/RelationEngine.php';
    json_out(['ok' => true, 'stats' => RelationEngine::adoptionStats()]);
}

/* 🧬 L3 自动进化 */
if ($path === '/api/evolve' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    require_once __DIR__ . '/../core/AutoEvolve.php';
    json_out(['ok' => true, 'report' => AutoEvolve::evolve()]);
}
if ($path === '/api/evolve/status') {
    require_once __DIR__ . '/../core/AutoEvolve.php';
    json_out(['ok' => true, 'status' => AutoEvolve::status()]);
}

/* ---------------- 宪法 API（智能边界全景） ---------------- */
if ($path === '/api/constitution' && $method === 'GET') {
    require_once __DIR__ . '/../core/Constitution.php';
    json_out(['ok' => true, 'laws' => Constitution::all(), 'boundaries' => Constitution::smartBoundaries()]);
}

/* 数字双生：创建影子沙盒 */
if ($path === '/api/shadow/create' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    require_once __DIR__ . '/../core/RelationEngine.php';
    $shadow = RelationEngine::createShadow(
        (string) ($d['entity'] ?? ''),
        (int) ($d['entity_id'] ?? 0),
        (array) ($d['params'] ?? [])
    );
    json_out(['ok' => true, 'shadow' => $shadow]);
}
