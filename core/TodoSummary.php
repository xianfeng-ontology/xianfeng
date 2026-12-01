<?php
/* 千人千面待办角标 · 统一取数实现（三引擎共用同一逻辑）
   ── 口径（老路 2026-09-22）：
        ① 千人千面：只统计【当前登录用户】需要响应的事项
        ② 数字 = 该用户【待响应事项的条数】
        ③ 显示位置/呈现不动（前端门户照旧渲染）
   ── 数据源（复用既有正确实现，不重复造轮子）：
        · 流程类：FlowEngine::todoList($username) —— 已按 nodeAssignees 解析"谁能审批当前节点"
        · 单据类：generic_records 按 entity + 状态
        · 集成类：integration_runs.status='error'（真失败）
        · 邮件类：ai_reminders 未读 pending（只算"与我相关"）
   ── 返回键与前端 portal.js NB_APPS 对齐（10 项）：
        pending_review 待复核配方 / pending_approve 待核定配方 / unread_mail 未读邮件
        allergen_risk 合规阻断 / pr_approve 待审批采购申请 / po_approve 待审批采购订单
        wo_open 草稿工单 / low_stock 低库存物料 / integration_fail 集成失败任务 / releases 配方发布待办
*/

/** 取"与我相关"的待办统计（$pdo + $username + $role） */
function todoSummaryFor(PDO $pdo, string $username, string $role): array
{
    $todo = [
        'pending_review' => 0, 'pending_audit' => 0, 'pending_approve' => 0, 'unread_mail' => 0, 'allergen_risk' => 0,
        'pr_approve' => 0, 'po_approve' => 0, 'wo_open' => 0, 'low_stock' => 0, 'integration_fail' => 0, 'releases' => 0,
    ];

    /* ① 流程类：复用既有正确口径 FlowEngine::todoList（按 nodeAssignees 判定"是否与我相关"） */
    try {
        if (!class_exists('FlowEngine')) { require_once __DIR__ . '/FlowEngine.php'; }
        $items = FlowEngine::todoList($username);
        foreach ($items as $it) {
            $nn = (string) ($it['node_name'] ?? '');
            $bt = (string) ($it['biz_type'] ?? '');      /* 实测取值如 recipe / cert-form / form:po-order / form */
            /* 归口规则：**先按业务类型定大类，再按节点名定环节**（禁"一个数当几个用"）
               ⚠️ 2026-09-22 修正：biz_type 可能是 `form:xxx` 前缀形式（实测 `form:po-order`），
                  早期只判 `'form'` 全等 ⇒ 采购订单待办被整批丢弃（缺陷已修）。 */
            $isPo = (strpos($bt, 'po-order') !== false || strpos($bt, 'purchase') !== false);
            $isPr = (strpos($bt, 'pr-') !== false || strpos($bt, 'pr_master') !== false);
            $isWo = (strpos($bt, 'prod') !== false || strpos($bt, 'work-order') !== false);
            if ($isPo) {
                /* 采购订单流程：待响应即"待我审批的采购订单" */
                if (strpos($nn, '经办') === false) { $todo['po_approve']++; }   /* 经办提交=待我方发起·不计入审批 */
            } elseif ($isPr) {
                if (strpos($nn, '经办') === false) { $todo['pr_approve']++; }
            } elseif ($isWo) {
                if (strpos($nn, '经办') === false) { $todo['wo_open']++; }
            } else {
                /* 通用审批链（配方/证件/表单）：按环节名细分（复核 / 审核 / 核定） */
                if (strpos($nn, '核定') !== false)      { $todo['pending_approve']++; }
                elseif (strpos($nn, '复核') !== false)  { $todo['pending_review']++; }
                elseif (strpos($nn, '审核') !== false)  { $todo['pending_audit']++; }
                elseif (strpos($nn, '经办') !== false)  { /* 待我方提交·不计入"待审批" */ }
                else { $todo['pending_audit']++; }
            }
        }
    } catch (Throwable $e) { /* 流程引擎不可用则该类为 0（不放大成假数） */ }

    /* ② 单据类：generic_records 按 entity + 状态
       —— 「千人千面」原则（老路 2026-09-22）：**能按人过滤的必须按人过滤**。
          实测：`pr_master` 有 `requisitionername`（请购人）⇒ 非 admin 只数自己请购的；
                `purchase_order` / `production_order` **无归属字段**（示例数据）⇒ 如实按平台级计数，
                待真实数据接入后补按人过滤（B.10.1：开发期不为存量示例数据做工程）。 */
    $entStat = static function (PDO $pdo, string $entity, string $ownerKey, string $username, bool $isAdmin): array {
        /* ownerKey 为空 = 该实体无归属字段（平台级计数）；否则按归属人过滤（admin 看全量） */
        $out = ['total' => 0, 'pending' => 0];
        try {
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity=?");
            $st->execute([$entity]);
            foreach ($st as $r) {
                $d = json_decode((string) $r['data_json'], true);
                if (!is_array($d)) { continue; }
                if ($ownerKey !== '' && !$isAdmin) {
                    $owner = (string) ($d[$ownerKey] ?? '');
                    if ($owner !== '' && $owner !== $username) { continue; }   /* 不属于我的 ⇒ 不计 */
                }
                $out['total']++;
                $s = strtolower((string) ($d['status'] ?? $d['state'] ?? ''));
                if ($s === '' || strpos($s, 'pend') !== false || strpos($s, '待') !== false || strpos($s, 'draft') !== false) { $out['pending']++; }
            }
        } catch (Throwable $e) { }
        return $out;
    };
    $isAdmin = ($role === 'admin');
    try {
        /* ⚠️ 2026-09-22 修正：此处必须 **+=**（累加），不可 `=`（覆盖）
           —— 流程类待办（上面 ① 已按"待我审批"计数）与单据类待办（本段按状态计数）
              是**两类不同来源**，覆盖会把流程待办整批抹掉（实测：鲜锋 zhang 的采购订单审核待办被抹成 0）。 */
        $todo['pr_approve'] += $entStat($pdo, 'pr_master', 'requisitionername', $username, $isAdmin)['pending'];
        $todo['po_approve'] += $entStat($pdo, 'purchase_order', '', $username, $isAdmin)['pending'];
        $todo['wo_open']    += $entStat($pdo, 'production_order', '', $username, $isAdmin)['pending'];
    } catch (Throwable $e) { }

    /* ③ 集成类：真失败（integration_runs.status='error'）—— 不是"待发送" */
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM integration_runs WHERE status='error'");
        $st->execute();
        $todo['integration_fail'] = (int) $st->fetchColumn();
    } catch (Throwable $e) { }

    /* ④ 邮件/提醒：只算"与我相关"的未读（admin 视为全量·其余按归属人） */
    try {
        if ($role === 'admin') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM ai_reminders WHERE (is_read=0 OR is_read IS NULL) AND status='pending'");
            $st->execute();
        } else {
            $st = $pdo->prepare("SELECT COUNT(*) FROM ai_reminders WHERE (is_read=0 OR is_read IS NULL) AND status='pending' AND (user_name=? OR user_name='' OR user_name IS NULL)");
            $st->execute([$username]);
        }
        $todo['unread_mail'] = (int) $st->fetchColumn();
    } catch (Throwable $e) { }

    /* ⑤ 发布待办：release_notes 未发布（草稿）
       🔄 G1（2026-10-27）：母本在策元 ⇒ 先引用；失败降级本地并留痕（本表运行期零写，可删副本） */
    try {
        $rows = null;
        try {
            require_once __DIR__ . '/RefReadService.php';
            $rows = RefReadService::read('release_notes');
        } catch (Throwable $e) { $rows = null; }
        if (is_array($rows)) {
            $n = 0;
            foreach ($rows as $r) { if (trim((string)($r['released_at'] ?? '')) === '') $n++; }
            $todo['releases'] = $n;
        } else {
            error_log('[G1] release_notes 引用失败，降级本地副本');
            $st = $pdo->prepare("SELECT COUNT(*) FROM release_notes WHERE released_at IS NULL OR released_at=''");
            $st->execute();
            $todo['releases'] = (int) $st->fetchColumn();
        }
    } catch (Throwable $e) { }

    /* ⑥ 合规阻断：物料主数据含过敏原标记（保留原口径·属平台级提示） */
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM generic_records WHERE entity='raw_master' AND data_json LIKE '%allergen%'");
        $st->execute();
        $todo['allergen_risk'] = (int) $st->fetchColumn();
    } catch (Throwable $e) { }

    /* ⑦ low_stock：无既定口径 ⇒ **如实置 0 并由前端不显示**（禁假数；前端 n>0 才渲染） */
    $todo['low_stock'] = 0;

    return $todo;
}
