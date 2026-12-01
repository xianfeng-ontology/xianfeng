<?php
/* ============================================================
 * 合同模板 API（B3）
 * - GET  /api/contract/templates  模板列表（含字段清单）
 * - POST /api/contract/render     渲染合同（占位符填入 → HTML）
 * - POST /api/contract/extract    反向条款提取（LLM 读合同文本 → 字段）
 * - POST /api/contract/expiry     到期自动登记（end_date → expiry_track）
 * ============================================================ */
require_once __DIR__ . '/../core/ContractService.php';

if ($path === '/api/contract/templates' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    /* 🔄 G1：模板清单走策元引用；失败降级本地 */
    $rows = null;
    try {
        require_once __DIR__ . '/../core/RefReadService.php';
        $rl = RefReadService::read('contract_tpl');
        if (is_array($rl)) {
            $rows = array_values(array_filter($rl, fn($r) => (int)($r['enabled'] ?? 1) === 1));
            usort($rows, fn($a, $b) => (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
        }
    } catch (Throwable $e) { $rows = null; }
    if ($rows === null) {
        error_log('[G1] contract_tpl 列表引用失败，降级本地副本');
        $rows = $pdo->query('SELECT id, tpl_code, tpl_name, tpl_type, fields_json FROM contract_tpl WHERE enabled=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($rows as &$r) { $r['fields'] = json_decode((string) $r['fields_json'], true) ?: []; unset($r['fields_json']); }
    json_out(['ok' => true, 'templates' => $rows]);
}

if ($path === '/api/contract/render' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($d['tpl'] ?? ''));
    $values = is_array($d['values'] ?? null) ? $d['values'] : [];
    $r = ContractService::render($code, $values);
    if (!$r['ok']) { json_out($r); }
    // 渲染成功且到期日有效 → 自动登记到期（幂等：按 subject+到期日查重）
    if (!empty($values['end_date']) && !empty($values['contract_no'])) {
        $pdo = Database::pdo();
        $ex = $pdo->prepare('SELECT COUNT(*) FROM expiry_track WHERE subject=? AND expiry_date=?');
        $ex->execute([(string) $values['contract_no'], (string) $values['end_date']]);
        if ((int) $ex->fetchColumn() === 0) {
            ContractService::registerExpiry((string) $values['contract_no'], (string) $values['end_date'], 'contract:' . (string) $values['contract_no']);
        }
    }
    json_out($r);
}

if ($path === '/api/contract/extract' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $text = trim((string) ($d['text'] ?? ''));
    if ($text === '') { json_out(['ok' => false, 'error' => '未收到合同文本']); }
    $tpl = trim((string) ($d['tpl'] ?? ''));
    $fields = ContractService::extract($text, $tpl);
    json_out(['ok' => true, 'fields' => $fields]);
}

if ($path === '/api/contract/expiry' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $r = ContractService::registerExpiry(
        trim((string) ($d['subject'] ?? '')),
        trim((string) ($d['expiry_date'] ?? '')),
        trim((string) ($d['ref'] ?? '')),
        (int) ($d['remind_days'] ?? 30)
    );
    json_out($r);
}
