<?php
/* ---------------- 7 域 AI 助理（2026-08-07 老路定案） ---------------- */

/** 7 大业务域 agent 配置 */
function assistantDomains(): array
{
    return [
        ['code' => 'rd',       'name' => '研发',       'icon' => '🧪', 'engine' => 'zhiwei',       'color' => '#0e9f6e',
         'quick' => ['本月新增配方与实验进展', '哪些原料低于库存线', '待复核/待核定的配方有哪些', '最近有哪些研发事件']],
        ['code' => 'prod',     'name' => '生产',       'icon' => '🏭', 'engine' => 'ceyuan',  'color' => '#378ADD',
         'quick' => ['当前执行中的工单有哪些', '工单进度与瓶颈', '今天到期的生产任务']],
        ['code' => 'pur',      'name' => '采购',       'icon' => '🛒', 'engine' => 'ceyuan',  'color' => '#BA7517',
         'quick' => ['待审批的采购申请/订单', '哪些供应商需要跟进', '采购预算执行情况']],
        ['code' => 'inv',      'name' => '仓储',   'icon' => '📦', 'engine' => 'zhiwei',       'color' => '#639922',
         'quick' => ['低于库存线的原料', '库存总量与结构', '最近批次出入库动态']],
        ['code' => 'sales',    'name' => '销售',       'icon' => '📈', 'engine' => 'ceyuan',  'color' => '#D4537E',
         'quick' => ['本月客户订单概况', '大客户与重点订单', '待交付订单']],
        ['code' => 'fin',      'name' => '财务',       'icon' => '💰', 'engine' => 'ceyuan',  'color' => '#993C1D',
         'quick' => ['应付款项与账期', '配方成本概览', '预算执行情况']],
        ['code' => 'hr',       'name' => '人力',   'icon' => '🪪', 'engine' => 'ceyuan',  'color' => '#534AB7',
         'quick' => ['组织架构与人员任职', '各部门岗位配置', '行政事项提醒']],
    ];
}

if ($path === '/api/assistant/domains' && $method === 'GET') {
    if (!currentUser()) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'domains' => assistantDomains()]);
}

/* 域统计卡（代理到对应引擎 domain/stats） */
if ($path === '/api/assistant/domain-stats' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $code = (string) ($_GET['domain'] ?? '');
    $engine = null;
    foreach (assistantDomains() as $d) {
        if ($d['code'] === $code) {
            $engine = $d['engine'];
            break;
        }
    }
    if (!$engine) {
        json_out(['ok' => false, 'error' => ['code' => 'DOMAIN', 'message' => '未知业务域']]);
    }
    // 引擎内部签名调用 domain/stats（签名 path 不含 query，与引擎 verify 一致；带 username → 引擎按用户公司范围过滤）
    $ch = curl_init($ENGINE_INTERNAL[$engine] . '/api/v1/domain/stats?domain=' . rawurlencode($code) . '&username=' . rawurlencode($me['username']));
    $sigLines = [];
    foreach (EngineAuth::signHeaders('GET', '/api/v1/domain/stats', '') as $hk => $hv) {
        $sigLines[] = $hk . ': ' . $hv;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $sigLines),
        CURLOPT_TIMEOUT        => 3, // 引擎代理短超时（防并发死锁：宁可失败不占 worker）
    ]);
    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    if ($resp === false || $errno !== 0) {
        json_out(['ok' => false, 'error' => ['code' => 'CONN', 'message' => '引擎不可达']]);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo $resp;
    exit;
}

/* AI 动作确认：生成提醒/待办（写入 ai_reminders，人工确认制） */
if ($path === '/api/assistant/action' && $method === 'POST') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $to = trim((string) ($raw['to'] ?? ''));
    $subject = trim((string) ($raw['subject'] ?? ''));
    $body = trim((string) ($raw['body'] ?? ''));
    $domain = trim((string) ($raw['domain'] ?? ''));
    $actionType = trim((string) ($raw['action_type'] ?? ($raw['type'] ?? ''))); // approve/order/notify/review…
    $targetUrl = trim((string) ($raw['target_url'] ?? ($raw['url'] ?? '')));     // 业务对象 deeplink（点开即办）
    if ($subject === '') {
        json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => '提醒主题必填']]);
    }
    if ($to === '') {
        $to = $me['username'];
    }
    $pdo = Database::pdo();
    $st = $pdo->prepare('INSERT INTO ai_reminders (to_user, subject, body, source, domain, status, created_by, action_type, target_url, from_user) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$to, mb_substr($subject, 0, 100), mb_substr($body, 0, 1000), 'ai', $domain, 'pending', $me['username'], $actionType, $targetUrl, $to !== $me['username'] ? $me['username'] : null]);
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'to' => $to]);
}

/* 鲜锋信：消息列表（AI 提醒 + 分派，未读优先）+ 未读数 */
if ($path === '/api/assistant/reminders' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT *, (CASE WHEN is_read = 0 THEN 0 ELSE 1 END) AS unread FROM ai_reminders WHERE to_user = ? AND status = 'pending' ORDER BY is_read ASC, id DESC LIMIT 50");
    $st->execute([$me['username']]);
    $list = $st->fetchAll();
    $unread = (int) $pdo->query("SELECT count(*) FROM ai_reminders WHERE to_user = " . $pdo->quote($me['username']) . " AND status = 'pending' AND is_read = 0")->fetchColumn();
    json_out(['ok' => true, 'count' => count($list), 'unread' => $unread, 'reminders' => $list]);
}

/* 鲜锋信：标记已读 */
if ($path === '/api/assistant/reminder-read' && $method === 'POST') {    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($raw['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('UPDATE ai_reminders SET is_read = 1 WHERE id = ? AND to_user = ?');
    $st->execute([$id, $me['username']]);
    json_out(['ok' => true, 'read' => $st->rowCount() > 0]);
}

/* 提醒完成/关闭 */
if ($path === '/api/assistant/reminder-done' && $method === 'POST') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($raw['id'] ?? 0);
    $pdo = Database::pdo();
    // 办结：记 done_by/done_at
    $st = $pdo->prepare("SELECT * FROM ai_reminders WHERE id = ? AND to_user = ? AND status = 'pending'");
    $st->execute([$id, $me['username']]);
    $msg = $st->fetch();
    $upd = $pdo->prepare("UPDATE ai_reminders SET status = 'done', done_by = ?, done_at = CURRENT_TIMESTAMP WHERE id = ? AND to_user = ?");
    $upd->execute([$me['username'], $id, $me['username']]);
    $done = $upd->rowCount() > 0;
    // 办结回执：分派的消息完成 → 回执给分派者（动作分派闭环）
    if ($done && $msg && !empty($msg['from_user']) && $msg['from_user'] !== $me['username']) {
        $ins = $pdo->prepare("INSERT INTO ai_reminders (to_user, subject, body, source, domain, status, created_by, action_type) VALUES (?,?,?,?,?,?,?,?)");
        $ins->execute([
            $msg['from_user'],
            '✅ 办结回执：' . mb_substr((string) $msg['subject'], 0, 60),
            ($me['username'] ?? '') . ' 已完成：「' . mb_substr((string) $msg['subject'], 0, 80) . '」',
            'receipt', $msg['domain'] ?? '', 'pending', $me['username'], 'receipt',
        ]);
    }
    json_out(['ok' => true, 'done' => $done]);
}
