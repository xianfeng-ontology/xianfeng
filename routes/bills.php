<?php
/* ============================================================
 * 票据智能识别 API（B1 + B2）
 * - POST /api/bill/recognize  识别图片/PDF/文字 -> 类型+字段+验真验重+意图（AI 只出草案）
 * - GET  /api/bill/track      票据台账列表（验重溯源）
 * - POST /api/bill/track      人工登记票据（不入识别管线）
 * - GET  /api/bill/schemas    票据 Schema 清单（设计器/前端配置用）
 * - POST /api/bill/verify     深度验真（企业级：信用代码/勾稽/日期/格式 → 验真报告）
 * ============================================================ */
require_once __DIR__ . '/../core/BillService.php';
require_once __DIR__ . '/../core/BillVerify.php';

if ($path === '/api/bill/recognize' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $mode = (string) ($d['mode'] ?? 'text'); // image | text

    $text = '';
    if ($mode === 'image') {
        $img = (string) ($d['image'] ?? '');
        if ($img === '') { json_out(['ok' => false, 'error' => '未收到图片']); }
        if (strlen($img) > 8 && stripos($img, 'data:') !== 0) { $img = 'data:image/jpeg;base64,' . $img; }
        $vision = ModelRouter::route('vision', '识别图片内容并提取文字', 100);
        if (!$vision) { json_out(['ok' => false, 'error' => '视觉识别暂不可用：模型池无可用视觉模型（可先复制票据文字导入）']); }
        $vR = ModelRouter::ask($vision, [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => '识别这张票据图片，提取上面所有文字（票据号码、金额、日期、购销方、品名、数量等）。只输出提取到的文字，不要解释。'],
                ['type' => 'image_url', 'image_url' => ['url' => $img]],
            ],
        ]], ['temperature' => 0.1, 'max_tokens' => 1500]);
        if ($vR === null || trim($vR) === '') { json_out(['ok' => false, 'error' => '视觉识别暂不可用（模型无返回）——可复制票据文字导入']); }
        $text = trim((string) $vR);
    } else {
        $text = trim((string) ($d['text'] ?? ''));
        if ($text === '') { json_out(['ok' => false, 'error' => '未收到文字内容']); }
    }

    $det = BillService::detectType($text);
    $fields = BillService::extractFields($det['type'], $text);

    /* LLM 补充提取：规则抓准后补全漏字段 */
    $llmFields = [];
    $schema = BillService::schemas()[$det['type']] ?? null;
    if ($schema) {
        $keys = array_column($schema['fields'], 'key');
        $tpl = '{"' . implode('": "", "', $keys) . '": ""}';
        $prompt = '你是票据信息提取助手。从票据文字中提取以下字段，只输出 JSON 不要多余文字：' . "\n" . $tpl . "\n" . '票据文字：' . $text . "\n" . '规则：1)只填票据中明确出现的值；2)没有的填空字符串，绝不编造；3)金额税额只填数字；4)日期转 YYYY-MM-DD。';
        $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.1, 'max_tokens' => 800], 'pro');
        if ($llmR) {
            $raw = trim((string) $llmR['content']);
            if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $raw, $m)) { $raw = trim($m[1]); }
            $pos = strpos($raw, '{');
            if ($pos > 0) { $raw = substr($raw, $pos); }
            $tmp = json_decode($raw, true);
            if (is_array($tmp)) { $llmFields = $tmp; }
        }
    }
    foreach ($llmFields as $k => $v) {
        if (($fields[$k] ?? '') === '' && is_string($v) && trim($v) !== '') { $fields[$k] = trim($v); }
    }

    $verify = BillService::verifyL1($det['type'], $fields);
    $fp = BillService::fingerprint($det['type'], $fields);
    require_once __DIR__ . '/../core/BillVerify.php';
    $dup = BillVerify::deepDup($det['type'], $fields);
    $intent = BillService::intent($det['type']);

    json_out([
        'ok' => true,
        'text' => $text,
        'type' => $det['type'],
        'type_label' => ($intent['label'] !== '' ? $intent['label'] : $det['type']),
        'confidence' => $det['confidence'],
        'fields' => $fields,
        'verify' => $verify,
        'duplicate' => $dup ? ['id' => (int) $dup['id'], 'bill_no' => (string) ($dup['bill_no'] ?? ''), 'amount' => (string) ($dup['amount'] ?? ''), 'created_at' => (string) ($dup['created_at'] ?? ''), 'level' => (string) ($dup['level'] ?? ''), 'msg' => (string) ($dup['msg'] ?? '')] : null,
        'intent' => $intent,
    ]);
}

if ($path === '/api/bill/track' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $rows = $pdo->query('SELECT id,bill_type,bill_no,amount,tax,seller,verify_result,duplicate_of,source_form,source_id,created_at FROM bill_track ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
    json_out(['ok' => true, 'items' => $rows]);
}

if ($path === '/api/bill/track' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = trim((string) ($d['type'] ?? ''));
    $schemas = BillService::schemas();
    if (!isset($schemas[$type])) { json_out(['ok' => false, 'error' => '票据类型不支持']); }
    $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
    $r = BillService::track($type, $fields, trim((string) ($d['raw_text'] ?? '')), (string) ($me['username'] ?? ''), trim((string) ($d['source_form'] ?? '')), (int) ($d['source_id'] ?? 0));
    json_out($r);
}

if ($path === '/api/bill/schemas' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'schemas' => BillService::schemas()]);
}

/* B2 深度验真：独立验真报告（不依赖识别管线，人工录入/核验时用） */
if ($path === '/api/bill/verify' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = trim((string) ($d['type'] ?? 'invoice'));
    $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
    $report = BillVerify::fullVerify($type, $fields);
    $deep = BillVerify::deepDup($type, $fields);
    json_out([
        'ok' => true,
        'type' => $type,
        'verify' => $report,
        'duplicate' => $deep,
    ]);
}
