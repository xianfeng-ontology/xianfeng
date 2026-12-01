<?php
/* ============================================================
 * FlowEngine — 流程引擎核心（G1 · 边驱动）
 * - 模型：flow_defs + flow_nodes（扩展）+ flow_edges（边+条件）+ flow_instances + flow_logs
 * - 边驱动：节点审批通过 → 读出边 → 条件求值 → 下一节点
 * - 兼容：旧线性流程（nodes 有 step 无 node_type）自动转链式 start→n1→…→end
 * - 五类审批人：org_role / user / special / related / form_field / creator
 * - 会签/或签：active_nodes 运行时（G3 完整实现，G1 先支持 single/any 语义）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FlowEngine`（平台级治本）。 */
if (class_exists('FlowEngine', false)) { return; }

class FlowEngine
{
    /** 加载流程定义（nodes+edges），旧线性自动补链式边 */
    public static function load(int $flowId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM flow_defs WHERE id=?');
        $st->execute([$flowId]);
        $flow = $st->fetch(PDO::FETCH_ASSOC);
        if (!$flow) { return []; }
        $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY id');
        $ns->execute([$flowId]);
        $nodes = $ns->fetchAll(PDO::FETCH_ASSOC);
        $es = $pdo->prepare('SELECT * FROM flow_edges WHERE flow_id=? ORDER BY priority, id');
        $es->execute([$flowId]);
        $edges = $es->fetchAll(PDO::FETCH_ASSOC);
        // 旧线性检测：无任何边记录（G1 前的手工流程）→ 按 step 补链式边
        $isLegacy = false;
        if ($nodes && !$edges) {
            $hasStepOrder = false;
            foreach ($nodes as $n) { if (isset($n['step']) && (int) $n['step'] > 0) { $hasStepOrder = true; break; } }
            if ($hasStepOrder) { $isLegacy = true; }
        }
        if ($isLegacy && $nodes) {
            usort($nodes, fn($a, $b) => (int) $a['step'] <=> (int) $b['step']);
            $edges = [];
            $prev = null;
            foreach ($nodes as $n) {
                $n['node_type'] = 'approve';
                if ($prev !== null) {
                    $edges[] = ['id' => 0, 'flow_id' => $flowId, 'from_node' => (int) $prev, 'to_node' => (int) $n['id'],
                        'condition_json' => '', 'priority' => 0, 'created_at' => date('Y-m-d H:i:s')];
                }
                $prev = (int) $n['id'];
            }
            // 首节点前补 start，末节点后补 end（虚拟，id 0 / -1 表示）
            $edges = array_merge(
                [['id' => 0, 'flow_id' => $flowId, 'from_node' => -1, 'to_node' => (int) $nodes[0]['id'], 'condition_json' => '', 'priority' => 0, 'created_at' => '']],
                $edges,
                [['id' => 0, 'flow_id' => $flowId, 'from_node' => (int) $nodes[count($nodes) - 1]['id'], 'to_node' => 0, 'condition_json' => '', 'priority' => 0, 'created_at' => '']]
            );
        }
        return ['flow' => $flow, 'nodes' => $nodes, 'edges' => $edges, 'legacy' => $isLegacy];
    }

    /** 图校验（G2 保存用）：start 可达 + 无死路 + 节点存在性 */
    public static function validateGraph(array $nodes, array $edges): array
    {
        $nodeIds = array_column($nodes, 'id');
        $idSet = array_fill_keys(array_map('intval', $nodeIds), true);
        $errors = [];
        if (!$nodes) { return ['ok' => false, 'errors' => ['流程至少需要一个节点']]; }
        // 1. 节点存在性（边的端点必须在节点集合）
        foreach ($edges as $e) {
            $f = (int) ($e['from_node'] ?? 0);
            $t = (int) ($e['to_node'] ?? 0);
            if ($f !== -1 && !isset($idSet[$f])) { $errors[] = '边起点节点不存在：' . $f; }
            if ($t !== 0 && !isset($idSet[$t])) { $errors[] = '边终点节点不存在：' . $t; }
        }
        // 2. 可达性：从 start(-1) 出发 BFS，必须能到 end(0)
        $adj = [];
        foreach ($edges as $e) { $adj[(int) ($e['from_node'] ?? 0)][] = (int) ($e['to_node'] ?? 0); }
        $seen = [-1 => true];
        $queue = [-1];
        while ($queue) {
            $cur = array_shift($queue);
            foreach ($adj[$cur] ?? [] as $nx) {
                if (!isset($seen[$nx])) { $seen[$nx] = true; $queue[] = $nx; }
            }
        }
        if (!isset($seen[0])) { $errors[] = '流程不可达结束（存在断链，无法走完）'; }
        // 3. 死路检测：每个节点正向可达虚拟终点 0（终点节点=有边直接指向 0 的节点，视为合法）
        $endNodes = [];
        foreach ($edges as $e) { if ((int) ($e['to_node'] ?? 0) === 0) { $endNodes[(int) ($e['from_node'] ?? 0)] = true; } }
        foreach ($nodes as $n) {
            $nid = (int) $n['id'];
            if (isset($endNodes[$nid])) { continue; } // 终点节点无需出边
            // 从该节点 BFS
            $vseen = [$nid => true];
            $vqueue = [$nid];
            while ($vqueue) {
                $cur = array_shift($vqueue);
                foreach ($adj[$cur] ?? [] as $nx) {
                    if (!isset($vseen[$nx])) { $vseen[$nx] = true; $vqueue[] = $nx; }
                }
            }
            if (!isset($vseen[0])) {
                $errors[] = '节点「' . (string) ($n['node_name'] ?? $nid) . '」无法走到流程结束（死路）';
            }
        }
        return $errors ? ['ok' => false, 'errors' => $errors] : ['ok' => true, 'errors' => []];
    }

    /** 节点出边：按条件求值选边（priority 优先，未命中走无条件兜底） */
    public static function nextNode(array $graph, int $nodeId, array $bizData): ?int
    {
        $outs = array_values(array_filter($graph['edges'], fn($e) => (int) $e['from_node'] === (int) $nodeId));
        if (!$outs) { return null; }
        $fallback = null;
        foreach ($outs as $e) {
            $cond = json_decode((string) $e['condition_json'], true) ?: [];
            if (!$cond) { $fallback = (int) $e['to_node']; continue; }
            if (self::evalConditions($cond, $bizData)) { return (int) $e['to_node']; }
        }
        return $fallback;
    }

    /** 条件求值（与表单 rules 同语义 op 白名单） */
    public static function evalConditions(array $conds, array $bizData): bool
    {
        foreach ($conds as $c) {
            $f = (string) ($c['field'] ?? '');
            $op = (string) ($c['op'] ?? 'eq');
            $want = (string) ($c['value'] ?? '');
            $got = (string) ($bizData[$f] ?? '');
            switch ($op) {
                case 'eq':        if ($got !== $want) { return false; } break;
                case 'neq':       if ($got === $want) { return false; } break;
                case 'gt':        if (!((float) $got > (float) $want)) { return false; } break;
                case 'gte':       if (!((float) $got >= (float) $want)) { return false; } break;
                case 'lt':        if (!((float) $got < (float) $want)) { return false; } break;
                case 'lte':       if (!((float) $got <= (float) $want)) { return false; } break;
                case 'contains':  if (!str_contains($got, $want)) { return false; } break;
                case 'empty':     if ($got !== '') { return false; } break;
                case 'not_empty': if ($got === '') { return false; } break;
                default:          if ($got !== $want) { return false; }
            }
        }
        return true;
    }

    /** 五类审批人解析 → 用户名列表 */
    /* 🔒 P0 跨引擎同步（策元母本 → 本引擎 · 填无漏 2026-09-16）· 无审批人/无域部门告警的【单一出口】
       层①子查询不放宽（refs06 §5.3 域隔离）⇒ 解析不到时【不静默】：记原因 + 落 operation_log。
       ⚠️ 收敛项：母本（策元）的 OpLogService 上下文带 app_code=BL01；本引擎无该 APP 码 ⇒ 只带 module=flow。 */
    protected static $lastResolveReason = '';
    public static function lastResolveReason(): string { return self::$lastResolveReason; }
    public static function logNoAssignee(?PDO $pdo, string $detail, int $nodeId = 0): void
    {
        if (!$pdo) { try { $pdo = Database::pdo(); } catch (Throwable $e) { return; } }
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('flow_no_assignee', 'flow_node', $nodeId, $detail, ['module' => 'flow']);
        } catch (Throwable $e) {
            try { $pdo->prepare('INSERT INTO operation_log (action,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?)')->execute(['flow_no_assignee', 'flow_node', $nodeId, $detail, date('Y-m-d H:i:s')]); } catch (Throwable $e2) {}
        }
    }

    /* 🔒 P0-1（节节通 2026-10-27）组织树继承：orgs 的"有域组织"链 = 自身 → 沿 parent_id 向上最多 $maxHops 层。
       只做"哪个组织算域部门"，不改"谁能审"（M3-a 仍要求角色挂在该组织上）。带防环。 */
    private static function domainOrgChain(PDO $pdo, int $orgId, int $maxHops = 5): array
    {
        $out = [];
        $cur = $orgId;
        $seen = [];
        for ($hop = 0; $hop <= $maxHops && $cur > 0; $hop++) {
            if (isset($seen[$cur])) { break; }
            $seen[$cur] = 1;
            $st = $pdo->prepare('SELECT id, name, parent_id, domains FROM orgs WHERE id = ?');
            $st->execute([$cur]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o) { break; }
            if (trim((string) ($o['domains'] ?? '')) !== '') {
                $out[] = ['id' => (int) $o['id'], 'name' => (string) $o['name'], 'domains' => trim((string) $o['domains'])];
            }
            $cur = (int) ($o['parent_id'] ?? 0);
        }
        return $out;
    }

    /* 某组织内挂该域角色的人（排除发起人）+ 候选总数（区分"仅本人"与"无人"两种真因） */
    private static function domainRoleHolders(PDO $pdo, int $orgId, string $roleCode, string $exclude = ''): array
    {
        $st = $pdo->prepare('SELECT u.username FROM user_orgs uo
            JOIN orgs o ON o.id=uo.org_id
            JOIN org_roles r ON r.id=uo.role_id
            JOIN portal_users u ON u.id=uo.user_id
            WHERE uo.org_id=? AND r.role_code=? AND r.role_type=\'flow\' AND r.org_id = uo.org_id AND u.username != ?');
        $st->execute([$orgId, $roleCode, $exclude]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        $st2 = $pdo->prepare('SELECT COUNT(*) FROM user_orgs uo JOIN org_roles r ON r.id=uo.role_id WHERE uo.org_id=? AND r.role_code=? AND r.role_type=\'flow\' AND r.org_id = uo.org_id');
        $st2->execute([$orgId, $roleCode]);
        return ['rows' => $rows, 'cand' => (int) $st2->fetchColumn()];
    }

    public static function resolveAssignees(array $node, array $bizData, array $creator, string $orgName = '', bool $logWarn = true): array
    {
        $pdo = Database::pdo();
        $list = [];
        self::$lastResolveReason = '';   /* 🔒 P0：每次解析重置真因 */
        $assignees = json_decode((string) ($node['assignees'] ?? ''), true) ?: [];
        foreach ($assignees as $a) {
            $type = (string) ($a['type'] ?? '');
            $val = (string) ($a['value'] ?? '');
            switch ($type) {
                case 'org_role':
                    $st = $pdo->prepare('SELECT username FROM portal_users WHERE role=?');
                    $st->execute([$val]);
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) { $list[] = (string) $u; }
                    break;
                case 'user':
                    if ($val !== '') { $list[] = $val; }
                    break;
                case 'special':
                    $list[] = $val; // admin / 流程管理员（代码内校验）
                    break;
                case 'creator':
                    $list[] = (string) ($creator['username'] ?? '');
                    break;
                case 'related':
                    // dept_leader: 发起人所在组织的上级组织 leader 角色；direct_manager: 同组织 leader；peer: 同组织成员
                    $cu = (string) ($creator['username'] ?? '');
                    $stU = $pdo->prepare('SELECT id FROM portal_users WHERE username=?');
                    $stU->execute([$cu]);
                    $uid = (int) ($stU->fetchColumn() ?: 0);
                    $orgId = 0;
                    if ($uid > 0) {
                        $st = $pdo->prepare('SELECT org_id FROM user_orgs WHERE user_id=? AND is_primary=1');
                        $st->execute([$uid]);
                        $orgId = (int) ($st->fetchColumn() ?: 0);
                    }
                    if ($val === 'peer' && $orgId > 0) {
                        $st = $pdo->prepare('SELECT u.username FROM user_orgs uo JOIN portal_users u ON u.id=uo.user_id WHERE uo.org_id=?');
                        $st->execute([$orgId]);
                        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) { if ($u !== $cu) { $list[] = (string) $u; } }
                    } elseif (($val === 'dept_leader' || $val === 'direct_manager') && $orgId > 0) {
                        // 上级组织（parent 链）+ 同组织 中带 leader/manager 角色的人
                        $seen = [];
                        $curOrg = $orgId;
                        for ($i = 0; $i < 6 && $curOrg > 0; $i++) {
                            $st = $pdo->prepare('SELECT o.parent_id, o.name FROM orgs o WHERE id=?');
                            $st->execute([$curOrg]);
                            $o = $st->fetch(PDO::FETCH_ASSOC);
                            if (!$o) { break; }
                            $st2 = $pdo->prepare('SELECT u.username FROM user_orgs uo JOIN org_roles r ON r.id=uo.role_id JOIN portal_users u ON u.id=uo.user_id WHERE uo.org_id=? AND (r.role_code LIKE "%leader%" OR r.role_code LIKE "%manager%" OR r.role_name LIKE "%负责%" OR r.role_name LIKE "%领导%" OR r.role_name LIKE "%经理%")');
                            $st2->execute([$curOrg]);
                            foreach ($st2->fetchAll(PDO::FETCH_COLUMN) as $u) {
                                if (!isset($seen[$u])) { $seen[$u] = 1; $list[] = (string) $u; }
                            }
                            $curOrg = (int) ($o['parent_id'] ?? 0);
                            if ($val === 'direct_manager') { break; } // 只查同组织
                        }
                    } elseif (in_array($val, ['domain_supervisor', 'domain_manager', 'domain_director'], true) && $uid > 0) {
                        /* 🔒 P0-1（2026-10-27）域角色解析 = 自身 → 沿 parent_id 向上（最多 5 层），命中即停：
                           原实现只取"直接归属组织"的 domains（domains 空 ⇒ 直接 logNoAssignee），
                           组织树上的父部门/公司有域也解析不到人 ⇒ 曾累计 flow_no_assignee 154/289（53%）。
                           保 M3 三条不放松：M3-a 角色必须挂在该组织（r.org_id = uo.org_id，只换"哪个组织"不换"谁能审"）；
                           M3-b 仍排除发起人（禁自审＝红线）；M3-c 子查询不放宽；无域/无人 ⇒ 不静默，记真因交 M1 统一出口。
                           $logWarn=false 供【只读面】（待办列表/发起前置校验）使用 —— GET 不写日志（P0-6）。 */
                        $roleCode = str_replace('domain_', '', $val); // supervisor/manager/director
                        $domainOrgId = 0;
                        $chain = [];
                        try {
                            $stO = $pdo->prepare('SELECT uo.org_id, o.domains FROM user_orgs uo JOIN orgs o ON o.id = uo.org_id WHERE uo.user_id = ? ORDER BY uo.is_primary DESC, uo.id');
                            $stO->execute([$uid]);
                            $seenOrg = [];
                            foreach ($stO->fetchAll(PDO::FETCH_ASSOC) as $ro) {
                                foreach (self::domainOrgChain($pdo, (int) $ro['org_id']) as $c) {
                                    if (!isset($seenOrg[$c['id']])) { $seenOrg[$c['id']] = 1; $chain[] = $c; }
                                }
                            }
                        } catch (Throwable $e) { $chain = []; }
                        if (!$chain) {
                            self::$lastResolveReason = '发起人无业务域部门（自身及上级 5 层组织 domains 均为空）';
                            if ($logWarn) {
                                self::logNoAssignee($pdo, '发起人 ' . $cu . ' 无业务域部门（自身及上级 5 层组织 orgs.domains 均为空）⇒ 节点「' . (string) ($node['node_name'] ?? '') . '」域角色 ' . $roleCode . ' 无法解析', (int) ($node['id'] ?? 0));
                            }
                        } else {
                            $rows = [];
                            $selfOnlyOrg = '';
                            foreach ($chain as $c) {
                                $hit = self::domainRoleHolders($pdo, (int) $c['id'], $roleCode, $cu);
                                if ($hit['rows']) { $domainOrgId = (int) $c['id']; $rows = $hit['rows']; break; }
                                if ($hit['cand'] > 0 && $selfOnlyOrg === '') { $selfOnlyOrg = (string) $c['name']; }
                            }
                            if ($rows) {
                                foreach ($rows as $u) { $list[] = (string) $u; }
                            } elseif ($selfOnlyOrg !== '') {
                                self::$lastResolveReason = '该槽仅发起人本人（禁自审）';
                                if ($logWarn) {
                                    self::logNoAssignee($pdo, '节点「' . (string) ($node['node_name'] ?? '') . '」域角色槽（' . $roleCode . '）仅发起人 ' . $cu . ' 本人（' . $selfOnlyOrg . '）⇒ 不外放自批，请转签或另配审批人', (int) ($node['id'] ?? 0));
                                }
                            } else {
                                self::$lastResolveReason = '该域部门（' . $chain[0]['name'] . ' 等 ' . count($chain) . ' 个有域组织）无对应角色人员';
                            }
                        }
                    }
                    break;
                case 'form_field':
                    // 单据某字段值 = 审批人（支持用户名或角色名）
                    $fv = (string) ($bizData[$val] ?? '');
                    if ($fv !== '') {
                        $st = $pdo->prepare('SELECT COUNT(*) FROM portal_users WHERE username=?');
                        $st->execute([$fv]);
                        $list[] = $fv;
                    }
                    break;
            }
        }
        return array_values(array_unique($list));
    }

    /* ═══════════ P0-1 发起前置校验（2026-10-27）═══════════
       按【本单实际会走的路径】逐节点探域角色槽：解析不到人 ⇒ 立即返回可读错误。
       · 只拦"域角色"槽（domain_supervisor/manager/director），其余审批人类型不拦（用户/角色/字段/发起人各有兜底）
       · 用 $logWarn=false 探测 ⇒ 前置校验本身不写 operation_log（否则"拦住"也会留 flow_no_assignee 噪声）
       · 路径沿真实边求值（nextNode + bizData）⇒ 未走到的条件分支不会误拦
       · 已知边界：若运行期数据被智能体节点改写（agent filled_data）导致实际分支与本单预测不同，需在下一节点再兜底（assertNodeAssignee 仍在） */
    public static function preflightStart(int $flowId, array $bizData, array $creator): array
    {
        $graph = self::load($flowId);
        if (!$graph || !$graph['nodes']) { return ['ok' => false, 'error' => '流程不存在或无节点', 'code' => 'NO_FLOW']; }
        return self::preflightStartGraph($graph, $bizData, $creator);
    }

    private static function preflightStartGraph(array $graph, array $bizData, array $creator): array
    {
        $roleCn = ['domain_supervisor' => '主管', 'domain_manager' => '经理', 'domain_director' => '总监'];
        $node = $graph['nodes'][0] ?? null;
        $guard = 0;
        $biz = $bizData;
        while ($node && ++$guard <= 50) {
            $nt = (string) ($node['node_type'] ?? 'approve');
            if (!in_array($nt, ['cc', 'condition', 'api', 'agent'], true)) {
                $slots = json_decode((string) ($node['assignees'] ?? ''), true);
                if (is_array($slots)) {
                    foreach ($slots as $a) {
                        if ((string) ($a['type'] ?? '') !== 'related') { continue; }
                        $v = (string) ($a['value'] ?? '');
                        if (!isset($roleCn[$v])) { continue; }
                        $probe = $node;
                        $probe['assignees'] = json_encode([$a], JSON_UNESCAPED_UNICODE);
                        $who = self::resolveAssignees($probe, $biz, $creator, '', false);
                        if (!$who) {
                            $nodeName = (string) ($node['node_name'] ?? ('#' . (int) ($node['step'] ?? 0)));
                            $why = self::$lastResolveReason !== '' ? self::$lastResolveReason : '未解析到审批人';
                            return [
                                'ok' => false,
                                'code' => 'DOMAIN_UNRESOLVED',
                                'node' => $nodeName,
                                'error' => '发起失败：节点「' . $nodeName . '」需要业务域「' . $roleCn[$v] . '」审批，但按你的组织（自身及上级最多 5 层）未解析到人。真因：' . $why
                                    . '。请联系管理员补齐「组织业务域」与「该业务域的主管/经理/总监角色人员」后再提交。',
                            ];
                        }
                    }
                }
            }
            $nextId = self::nextNode($graph, (int) $node['id'], $biz);
            if ($nextId === null || $nextId === 0) { break; }
            $node = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nextId) { $node = $n; break; } }
        }
        return ['ok' => true];
    }

    /** 启动实例 */
    public static function start(int $flowId, string $bizType, int $bizId, string $bizCode, array $bizData, array $creator): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $graph = self::load($flowId);
        if (!$graph || !$graph['nodes']) { return ['ok' => false, 'error' => '流程不存在或无节点']; }
        /* 🔒 P0-1 前置校验：注定发不出去的提交，当场退回可读错误（不建实例、不落 flow_no_assignee）
           判据：无域/无域角色人员 ⇒ ok:false + code=DOMAIN_UNRESOLVED + 中文可读原因；
           证伪：仍能建实例（flow_instances 行数不变为正确）或 response 无 error 文案。 */
        $pf = self::preflightStartGraph($graph, $bizData, $creator);
        if (($pf['ok'] ?? false) !== true) { return $pf; }
        $first = $graph['nodes'][0];
        // 第一个真实审批节点（跳过 start 虚拟）
        $curNode = $first;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO flow_instances (flow_id,biz_type,biz_id,biz_code,current_step,status,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$flowId, $bizType, $bizId, $bizCode, (int) $curNode['step'], 'pending', (string) ($creator['username'] ?? ''), $now, $now]);
            $iid = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$iid, (int) $curNode['step'], 'creator', (string) ($creator['username'] ?? ''), 'approve', '发起流程：' . $bizCode, $now]);
            $pdo->commit();
            return ['ok' => true, 'id' => $iid];
        } catch (Throwable $e) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 通过/驳回/加签/转签/撤回（G3 会签 or签 + 动作扩展） */
    public static function run(int $iid, string $action, array $actor, string $comment = '', string $seal = '', string $source = 'system'): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?');
        $st->execute([$iid]);
        $it = $st->fetch(PDO::FETCH_ASSOC);
        if (!$it) { return ['ok' => false, 'error' => '实例不存在']; }
        if ($it['status'] !== 'pending') { return ['ok' => false, 'error' => '流程已结束']; }
        $graph = self::load((int) $it['flow_id']);
        $node = null;
        foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $node = $n; break; } }
        if (!$node) { return ['ok' => false, 'error' => '节点不存在']; }
        $bizData = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
        $actorName = (string) ($actor['username'] ?? '');
        $actorRole = (string) ($actor['role'] ?? '');
        $active = json_decode((string) ($it['active_nodes'] ?? '[]'), true) ?: [];

        /* ─── G3 动作：撤回（发起人） ─── */
        if ($action === 'withdraw') {
            if ($actorRole === 'admin' && $actorName !== (string) $it['created_by']) { require_once __DIR__ . '/OpLogService.php'; OpLogService::adminOverride('流程撤回', 'admin 撤回非本人发起的实例 instance#' . (int) $iid); }
            if ($actorName !== (string) $it['created_by'] && $actorRole !== 'admin') { return ['ok' => false, 'error' => '仅发起人可撤回']; }
            if ((int) $it['current_step'] > 1) { return ['ok' => false, 'error' => '流程已流转超过首节点，无法撤回']; }
            $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$iid, (int) $it['current_step'], 'creator', $actorName, 'withdraw', '发起人撤回：' . $comment, $now]);
            $pdo->prepare("UPDATE flow_instances SET status='withdrawn',updated_at=? WHERE id=?")->execute([$now, $iid]);
            return ['ok' => true, 'status' => 'withdrawn'];
        }

        /* ─── G3 动作：加签（知会他人，不阻塞） ─── */
        if ($action === 'add_cc') {
            $target = trim((string) $comment);
            if ($target === '') { return ['ok' => false, 'error' => '缺少加签对象']; }
            $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$iid, (int) $it['current_step'], $node['role_key'] ?? '', $actorName, 'add_cc', '加签知会：' . $target, $now]);
            return ['ok' => true, 'status' => 'pending', 'next_node' => (string) ($node['node_name'] ?? '')];
        }

        /* ─── G3 动作：转签（把审批权转给他人） ─── */
        if ($action === 'transfer') {
            $target = trim((string) $comment);
            if ($target === '') { return ['ok' => false, 'error' => '缺少转签对象']; }
            $st2 = $pdo->prepare('SELECT COUNT(*) FROM portal_users WHERE username=?');
            $st2->execute([$target]);
            if ((int) $st2->fetchColumn() === 0) { return ['ok' => false, 'error' => '转签对象不存在：' . $target]; }
            // 更新节点审批人为目标人（assignees 替换）
            $newAs = json_encode([['type' => 'user', 'value' => $target]], JSON_UNESCAPED_UNICODE);
            $pdo->prepare('UPDATE flow_nodes SET assignees=? WHERE id=?')->execute([$newAs, (int) $node['id']]);
            $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$iid, (int) $it['current_step'], $node['role_key'] ?? '', $actorName, 'transfer', '转签给：' . $target . ($comment !== '' ? '｜' . $comment : ''), $now]);
            return ['ok' => true, 'status' => 'pending', 'next_node' => (string) ($node['node_name'] ?? '')];
        }

        /* ─── 会签运行时：恢复当前节点 active 状态（进入节点时初始化） ─── */
        $curAct = null;
        foreach ($active as $a) { if ((int) ($a['node'] ?? 0) === (int) $node['id']) { $curAct = $a; break; } }
        if (!$curAct) {
            // 首次进入：解析审批人 → 若多审批人或会签模式 → 初始化 active（override 优先）
            $mode = (string) ($node['mode'] ?? 'single');
            $assignees = self::nodeAssignees($it, $node, $bizData, ['username' => (string) $it['created_by']]);
            if (($mode === 'all' || $mode === 'any') && count($assignees) > 1) {
                $curAct = ['node' => (int) $node['id'], 'step' => (int) $node['step'], 'mode' => $mode, 'assignees' => $assignees, 'done' => []];
                $active[] = $curAct;
                $pdo->prepare('UPDATE flow_instances SET active_nodes=? WHERE id=?')->execute([json_encode($active, JSON_UNESCAPED_UNICODE), $iid]);
            } else {
                $curAct = ['node' => (int) $node['id'], 'step' => (int) $node['step'], 'mode' => 'single', 'assignees' => $assignees, 'done' => []];
            }
        }

        /* 权限：admin / 当前节点审批人（会签时任一 assignee） */
        $assignees = $curAct['assignees'] ?? self::nodeAssignees($it, $node, $bizData, ['username' => (string) $it['created_by']]);
        $assignees = is_array($assignees) ? $assignees : [];
        /* 🔒 B-2 M1：审批人解析必过 assertNodeAssignee —— 空必须显式失败 + 落告警，禁静默放行/静默卡死
           判据：空 assignees 节点提交 ⇒ operation_log 有 flow_no_assignee 且返回「该节点未配置审批人」
           证伪：提交后 operation_log 无 flow_no_assignee，或仍被放行/静默卡死 */
        if (!$assignees) {
            $__asg = self::assertNodeAssignee($it, $node, $bizData, ['username' => (string) $it['created_by']], 'flow_instance', (int) $iid);
            if (($__asg['ok'] ?? false) !== true) {
                return ['ok' => false, 'error' => (string) ($__asg['error'] ?? '该节点未配置审批人，请联系管理员')];
            }
            $assignees = (array) ($__asg['assignees'] ?? []);
        }
        /* 🔒 B-2 M2：删去 role_key 单角色硬比（在册契约 docs/三方统一口径.md L85 明禁）
           🔒 B-2 M2-b：admin 特权放行【必须留痕】（不是删特权，是让它显式可追溯） */
        $inAs = in_array($actorName, $assignees, true);
        if ($actorRole !== 'admin' && !$inAs) {
            return ['ok' => false, 'error' => '无权操作（当前节点审批人：' . ($assignees ? implode('/', $assignees) : '未配置') . '）'];
        }
        if ($actorRole === 'admin' && !$inAs) {
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('admin_override', 'flow_instance', (int) $iid, 'admin 特权放行（该节点审批人不含 admin）：action=' . $action . ' node=' . (string) ($node['node_name'] ?? '') . ' step=' . (int) $node['step'], ['module' => 'flow']);
            } catch (Throwable $e) {
                try { $pdo->prepare('INSERT INTO operation_log (action,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?)')->execute(['admin_override', 'flow_instance', (int) $iid, 'admin 特权放行：action=' . $action, date('Y-m-d H:i:s')]); } catch (Throwable $e2) {}
            }
        }
        // 已批过的人不能重复批（会签场景）
        if (in_array($actorName, $curAct['done'] ?? [], true)) { return ['ok' => false, 'error' => '您已在本节点审批过']; }
        // 写日志（来源 email 时标注）
        $commentFull = $comment . ($source === 'email' ? '（邮件批复）' : '');
        $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,seal,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$iid, (int) $it['current_step'], $node['role_key'] ?? '', $actorName, $action, $commentFull, $seal, $now]);
        if ($action === 'reject') {
            $pdo->prepare("UPDATE flow_instances SET status='rejected',updated_at=? WHERE id=?")->execute([$now, $iid]);
            self::archiveToKb($iid); // G3 归档知识库（人脑决策样本）
            return ['ok' => true, 'status' => 'rejected'];
        }
        /* ─── G3 会签计票：all 全过才推进 / any 一过即推进 ─── */
        if (($curAct['mode'] ?? 'single') !== 'single' && count($curAct['assignees'] ?? []) > 1) {
            $curAct['done'][] = $actorName;
            // 更新 active_nodes
            foreach ($active as &$a) { if ((int) ($a['node'] ?? 0) === (int) $node['id']) { $a['done'] = $curAct['done']; break; } }
            unset($a);
            $pdo->prepare('UPDATE flow_instances SET active_nodes=? WHERE id=?')->execute([json_encode($active, JSON_UNESCAPED_UNICODE), $iid]);
            $allDone = count($curAct['done']) >= count($curAct['assignees']);
            $anyDone = count($curAct['done']) >= 1;
            $canAdvance = ($curAct['mode'] === 'all' && $allDone) || ($curAct['mode'] === 'any' && $anyDone);
            if (!$canAdvance) {
                return ['ok' => true, 'status' => 'pending', 'next_node' => (string) ($node['node_name'] ?? ''), 'countersign' => ['done' => count($curAct['done']), 'total' => count($curAct['assignees']), 'waiting' => array_diff($curAct['assignees'], $curAct['done'])]];
            }
            // 会签完成 → 清 active 继续推进
            $active = array_values(array_filter($active, fn($a) => (int) ($a['node'] ?? 0) !== (int) $node['id']));
            $pdo->prepare('UPDATE flow_instances SET active_nodes=? WHERE id=?')->execute([json_encode($active, JSON_UNESCAPED_UNICODE), $iid]);
        }
        // 通过 → 找下一节点
        $bizData = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
        $nextId = self::nextNode($graph, (int) $node['id'], $bizData);
        if ($nextId === null || $nextId === 0) {
            $pdo->prepare("UPDATE flow_instances SET status='approved',updated_at=? WHERE id=?")->execute([$now, $iid]);
            self::archiveToKb($iid); // G3 归档知识库
            return ['ok' => true, 'status' => 'approved'];
        }
        // 条件/抄送/智能体节点连续穿透到下一个审批节点
        $guard = 0;
        while ($nextId !== null && $nextId !== 0) {
            $nxt = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nextId) { $nxt = $n; break; } }
            if (!$nxt) { break; }
            $nt = (string) ($nxt['node_type'] ?? 'approve');
            if ($nt === 'cc') {
                $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$iid, (int) $nxt['step'], $nxt['role_key'] ?? '', 'system', 'cc', '抄送知会：' . (string) ($nxt['node_name'] ?? ''), $now]);
                $nextId = self::nextNode($graph, $nextId, $bizData);
            } elseif ($nt === 'condition') {
                $nextId = self::nextNode($graph, $nextId, $bizData);
            } elseif ($nt === 'api') {
                /* G3 API 提交节点：调用外部系统（配置契约） */
                $ap = self::runApiNode($iid, $nxt, $bizData);
                if (!$ap['ok']) {
                    // API 失败 → 打回（或按配置转人工，先打回）
                    $pdo->prepare("UPDATE flow_instances SET status='rejected',updated_at=? WHERE id=?")->execute([$now, $iid]);
                    self::archiveToKb($iid); // G3 归档知识库
                    return ['ok' => true, 'status' => 'rejected', 'api' => ['ok' => false, 'resp' => $ap['resp']]];
                }
                $nextId = self::nextNode($graph, $nextId, $bizData);
            } elseif ($nt === 'agent') {
                /* B6 智能体审批节点：进入即自动核实 → 决策 */
                require_once __DIR__ . '/FlowAgentService.php';
                $ag = FlowAgentService::evaluate($iid, $nxt, $bizData);
                // 智能体日志（核验过程+结论 → 知识库语料）
                $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$iid, (int) $nxt['step'], $nxt['role_key'] ?? '', 'agent', $ag['level'] === 'red' ? 'reject' : 'approve', $ag['comment'], $now]);
                if ($ag['need_human']) {
                    // 需要人工确认：停在智能体节点（表单显示核验报告供人决策）
                    $pdo->prepare('UPDATE flow_instances SET current_step=?,updated_at=? WHERE id=?')
                        ->execute([(int) $nxt['step'], $now, $iid]);
                    return ['ok' => true, 'status' => 'agent_pending', 'next_node' => (string) ($nxt['node_name'] ?? ''), 'agent' => ['level' => $ag['level'], 'comment' => $ag['comment'], 'checks' => $ag['checks'], 'fills' => $ag['fills']]];
                }
                if ($ag['level'] === 'red') {
                    // 规则失败 → 打回
                    $pdo->prepare("UPDATE flow_instances SET status='rejected',updated_at=? WHERE id=?")->execute([$now, $iid]);
                    self::archiveToKb($iid); // G3 归档知识库
                    return ['ok' => true, 'status' => 'rejected', 'agent' => ['level' => 'red', 'comment' => $ag['comment']]];
                }
                // 全绿 或 黄(auto 模式) → 自动通过，继续走
                if (!empty($ag['filled_data']) && $ag['filled_data'] !== $bizData) {
                    // 补填数据回写实例（供后续节点/审批人查看）
                    $pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')
                        ->execute([json_encode($ag['filled_data'], JSON_UNESCAPED_UNICODE), $iid]);
                    $bizData = $ag['filled_data'];
                }
                $nextId = self::nextNode($graph, $nextId, $bizData);
            } else {
                break; // 审批节点，停下
            }
            if (++$guard > 20) { break; }
        }
        if ($nextId === null || $nextId === 0) {
            $pdo->prepare("UPDATE flow_instances SET status='approved',updated_at=? WHERE id=?")->execute([$now, $iid]);
            self::archiveToKb($iid); // G3 归档知识库
            return ['ok' => true, 'status' => 'approved'];
        }
        $nxt2 = null;
        foreach ($graph['nodes'] as $n) { if ((int) $n['id'] === $nextId) { $nxt2 = $n; break; } }
        $pdo->prepare('UPDATE flow_instances SET current_step=?,updated_at=? WHERE id=?')
            ->execute([(int) ($nxt2['step'] ?? $nextId), $now, $iid]);
        return ['ok' => true, 'status' => 'pending', 'next_node' => (string) ($nxt2['node_name'] ?? '')];
    }

    /** 实例详情（管理台/页面用） */
    public static function detail(int $iid): ?array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM flow_instances WHERE id=?');
        $st->execute([$iid]);
        $it = $st->fetch(PDO::FETCH_ASSOC);
        if (!$it) { return null; }
        $graph = self::load((int) $it['flow_id']);
        $curName = '';
        foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $curName = (string) ($n['node_name'] ?? ''); break; } }
        $lg = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? ORDER BY id');
        $lg->execute([$iid]);
        return [
            'id' => (int) $it['id'], 'flow_id' => (int) $it['flow_id'], 'biz_type' => $it['biz_type'],
            'biz_id' => (int) $it['biz_id'], 'biz_code' => $it['biz_code'], 'status' => $it['status'],
            'current_step' => (int) $it['current_step'], 'current_node' => $curName,
            'created_by' => $it['created_by'], 'created_at' => $it['created_at'],
            'logs' => $lg->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** G3 超时催办：扫描 pending 实例，节点超时 → AlertPusher 推送（只提醒不代决） */
    public static function remindOverdue(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM flow_instances WHERE status='pending'")->fetchAll(PDO::FETCH_ASSOC);
        $pushed = 0;
        foreach ($rows as $it) {
            $graph = self::load((int) $it['flow_id']);
            $node = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $node = $n; break; } }
            if (!$node) { continue; }
            $timeout = (int) ($node['timeout_hours'] ?? 0);
            if ($timeout <= 0) { continue; }
            $updated = strtotime((string) $it['updated_at']);
            if ($updated === false) { continue; }
            $hours = (time() - $updated) / 3600;
            if ($hours >= $timeout) {
                try {
                    require_once __DIR__ . '/AlertPusher.php';
                    AlertPusher::fire('flow_timeout:' . $it['id'], '⏰ 流程超时催办',
                        '单据 ' . (string) $it['biz_code'] . ' 在节点「' . (string) ($node['node_name'] ?? '?') . '」已停留 ' . round($hours, 1) . ' 小时（超时 ' . $timeout . 'h），请及时处理', 'warning');
                    $pushed++;
                } catch (Throwable $e) { /* 推送失败不阻断 */ }
            }
        }
        return ['pushed' => $pushed, 'total' => count($rows)];
    }

    /** G3 归档知识库：流程结束后，单据+审批轨迹 → 知识库语料（自进化闭环） */
    public static function archiveToKb(int $iid): array
    {
        try {
            require_once __DIR__ . '/KbService.php';
            $detail = self::detail($iid);
            if (!$detail) { return ['ok' => false, 'error' => '实例不存在']; }
            $pdo = Database::pdo();
            $rec = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?');
            $rec->execute([$detail['biz_id']]);
            $data = json_decode((string) ($rec->fetchColumn() ?: '[]'), true) ?: [];
            $title = (string) ($data['title'] ?? ($data['name'] ?? ('单据 ' . $detail['biz_code'])));
            // 审批轨迹摘要（人脑决策样本）
            $trail = [];
            foreach ($detail['logs'] as $lg) {
                $trail[] = $lg['actor'] . '（' . $lg['action'] . '）：' . (string) ($lg['comment'] ?? '');
            }
            $content = '单据 ' . $title . '（' . $detail['biz_code'] . '，结果：' . $detail['status'] . '）' . "\n" . implode("\n", $trail);
            KbService::add('approval', 'flow:' . $detail['biz_type'] . ':' . $detail['biz_id'], $detail['biz_id'], $title . '（审批归档）', $content);
            return ['ok' => true, 'kbid' => 'flow:' . $detail['biz_type'] . ':' . $detail['biz_id']];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** G3 API 提交节点：node_type=api，到达时调用集成中心出接口（只读铁律外，提交走配置契约） */
    public static function runApiNode(int $iid, array $node, array $bizData): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $cfg = json_decode((string) ($node['api_config'] ?? ''), true) ?: [];
        $contract = (string) ($cfg['contract'] ?? '');
        $params = is_array($cfg['params'] ?? null) ? $cfg['params'] : [];
        if ($contract === '') { return ['ok' => false, 'error' => 'API 节点未配置契约']; }
        // 参数映射：{target: 单据字段名}
        $payload = [];
        foreach ($params as $p) {
            $t = (string) ($p['target'] ?? '');
            $from = (string) ($p['from'] ?? '');
            if ($t === '') { continue; }
            if (str_starts_with($from, 'field:')) {
                $payload[$t] = (string) ($bizData[substr($from, 6)] ?? '');
            } else {
                $payload[$t] = $from;
            }
        }
        // 调用同源出接口（只读）或配置的 POST 地址
        $ok = false; $resp = '';
        try {
            $req = json_encode(['contract' => $contract, 'params' => $payload], JSON_UNESCAPED_UNICODE);
            // 先尝试同源 /api/out
            $ch = curl_init('http://127.0.0.1:8080/api/out/' . urlencode($contract) . '?q=' . urlencode(json_encode($payload, JSON_UNESCAPED_UNICODE)));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            $resp = (string) (curl_exec($ch) ?: '');
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $ok = $code === 200 && $resp !== '';
        } catch (Throwable $e) { $resp = $e->getMessage(); }
        $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$iid, (int) $node['step'], $node['role_key'] ?? '', 'api', $ok ? 'approve' : 'reject', 'API 提交「' . $contract . '」' . ($ok ? '成功' : '失败：' . mb_substr($resp, 0, 80)), $now]);
        return ['ok' => $ok, 'resp' => $resp];
    }

    /* ═══════════════ G4 管理台：待办 / 监控 / 统计 / 节点移交 ═══════════════ */

    /** 当前节点审批人（含实例级 override）· $logWarn=false 供只读面（待办/前置校验）不写日志（P0-6） */
    public static function nodeAssignees(array $instance, array $node, array $bizData, array $creator, bool $logWarn = true): array
    {
        $ov = json_decode((string) ($instance['assignee_overrides'] ?? ''), true) ?: [];
        $step = (int) ($instance['current_step'] ?? 0);
        $list = (array) ($ov[(string) $step] ?? []);
        if (!$list) { $list = self::resolveAssignees($node, $bizData, $creator, '', $logWarn); }
        return array_values(array_unique($list));
    }

    /* ═══════════════ G4 公共契约 §5.2：无审批人显式告警 ═══════════════
       在流程推进的每个节点，必须先用本方法解析审批人；返回空数组即「无审批人」，
       此时严禁静默通过/静默卡死：写入 operation_log 可见告警，并返回明确错误。
       @return array ['ok'=>true,'assignees'=>[...]] | ['ok'=>false,'error'=>string]（已落告警） */
    public static function assertNodeAssignee(array $instance, array $node, array $bizData, array $creator, string $bizType, int $bizId): array
    {
        $assignees = self::nodeAssignees($instance, $node, $bizData, $creator);
        if ($assignees === []) {
            $roleKey = (string) ($node['role_key'] ?? '');
            $nodeName = (string) ($node['node_name'] ?? '节点#' . (int) ($node['step'] ?? 0));
            $creatorName = (string) ($creator['username'] ?? ($instance['created_by'] ?? '?'));
            $__why = self::$lastResolveReason;
            $msg = "⚠️ 当前节点「{$nodeName}」无审批人（节点角色：{$roleKey}）——请管理员为发起人 {$creatorName} 配置所在业务域部门的对应角色，或使用「↪ 转签」指定审批人。"
                 . ($__why !== '' ? "｜真因：{$__why}" : '');
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('flow_no_assignee', $bizType, $bizId, $msg, [
                    'flow_instance' => (int) ($instance['id'] ?? 0),
                    'step'          => (int) ($instance['current_step'] ?? 0),
                    'role_key'      => $roleKey,
                    'node_name'     => $nodeName,
                ]);
            } catch (Throwable $e) {
                try {
                    $pdo = Database::pdo();
                    $pdo->prepare('INSERT INTO operation_log (action,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?)')
                        ->execute(['flow_no_assignee', $bizType, $bizId, $msg, date('Y-m-d H:i:s')]);
                } catch (Throwable $e2) { /* 告警通道异常不阻断主流程 */ }
            }
            return ['ok' => false, 'error' => '该节点未配置审批人，请联系管理员' . ($__why !== '' ? '（真因：' . $__why . '）' : '')];
        }
        return ['ok' => true, 'assignees' => $assignees];
    }

    /** 节点是否超时（timeout_hours 配置 + updated_at 兜底） */
    public static function isOverdue(array $instance, ?array $node): bool
    {
        $h = (int) ($node['timeout_hours'] ?? 0);
        if ($h <= 0 || ($instance['status'] ?? '') !== 'pending') { return false; }
        $base = strtotime((string) ($instance['timeout_at'] ?: $instance['updated_at']));
        return time() - $base > $h * 3600;
    }

    /** G4 我的待办：pending 实例 + 当前节点审批人含当前用户 */
    public static function todoList(string $username): array
    {
        $pdo = Database::pdo();
        $items = [];
        $st = $pdo->prepare('SELECT i.*, f.name AS flow_name FROM flow_instances i JOIN flow_defs f ON f.id=i.flow_id WHERE i.status=? ORDER BY i.updated_at DESC LIMIT 100');
        $st->execute(['pending']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $graph = self::load((int) $it['flow_id']);
            $node = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $node = $n; break; } }
            if (!$node) { continue; }
            $biz = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
            /* P0-1：只读面不写日志（P0-6 GET 无副作用）—— 原实现每次刷新待办都写一条 flow_no_assignee，
               是 154 条噪声的主源（同一 pending 实例被轮询反复记）；真告警交给推进/校验路径（assertNodeAssignee）。 */
            $assignees = self::nodeAssignees($it, $node, $biz, ['username' => (string) $it['created_by']], false);
            // 待办判定：审批人列表含我，或节点 role_key 匹配我的角色（空 assignees 场景）
            $uRole = '';
            try {
                $ur = $pdo->prepare('SELECT role FROM portal_users WHERE username=?'); $ur->execute([$username]);
                $uRole = (string) ($ur->fetchColumn() ?: '');
            } catch (Throwable $e) { /* 无用户表则仅按 assignees */ }
            $isMine = in_array($username, $assignees, true)
                || ($assignees === [] && (string) ($node['role_key'] ?? '') !== '' && (string) ($node['role_key'] ?? '') === $uRole);
            if (!$isMine) { continue; }
            $items[] = [
                'id' => (int) $it['id'],
                'biz_type' => (string) $it['biz_type'],
                'biz_id' => (int) $it['biz_id'],
                'biz_code' => (string) $it['biz_code'],
                'flow_name' => (string) $it['flow_name'],
                'node_name' => (string) ($node['node_name'] ?? ''),
                'node_type' => (string) ($node['node_type'] ?? 'approve'),
                'mode' => (string) ($node['mode'] ?? 'single'),
                'title' => (string) ($biz['title'] ?? $biz['name'] ?? $it['biz_code']),
                'created_by' => (string) $it['created_by'],
                'created_at' => (string) $it['created_at'],
                'updated_at' => (string) $it['updated_at'],
                'overdue' => self::isOverdue($it, $node),
            ];
        }
        return $items;
    }

    /** G4 实例监控：全部实例 + 当前节点 + 超时标红（+ 我发起/我参与标记，2026-08-16） */
    public static function monitor(?string $meUser = null): array
    {
        $pdo = Database::pdo();
        $myInst = [];
        if ($meUser !== null && $meUser !== '') {
            $st = $pdo->prepare('SELECT DISTINCT instance_id FROM flow_logs WHERE actor=?');
            $st->execute([$meUser]);
            $myInst = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $rows = [];
        $st = $pdo->query('SELECT i.*, f.name AS flow_name FROM flow_instances i JOIN flow_defs f ON f.id=i.flow_id ORDER BY i.id DESC LIMIT 200');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $graph = self::load((int) $it['flow_id']);
            $node = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === (int) $it['current_step']) { $node = $n; break; } }
            $rows[] = [
                'id' => (int) $it['id'],
                'flow_name' => (string) $it['flow_name'],
                'biz_code' => (string) $it['biz_code'],
                'status' => (string) $it['status'],
                'current_step' => (int) $it['current_step'],
                'node_name' => (string) ($node['node_name'] ?? ''),
                'node_type' => (string) ($node['node_type'] ?? ''),
                'created_by' => (string) $it['created_by'],
                'created_at' => (string) $it['created_at'],
                'updated_at' => (string) $it['updated_at'],
                'overdue' => $it['status'] === 'pending' ? self::isOverdue($it, $node) : false,
                'mine' => $meUser !== null && (string) $it['created_by'] === $meUser,
                'participated' => in_array((int) $it['id'], $myInst, true),
            ];
        }
        return $rows;
    }

    /** G4 统计：总量/状态分布/驳回率/平均时长/节点耗时 Top */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM flow_instances')->fetchColumn();
        $pending = (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='pending'")->fetchColumn();
        $approved = (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='approved'")->fetchColumn();
        $rejected = (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='rejected'")->fetchColumn();
        $withdrawn = (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status='withdrawn'")->fetchColumn();
        $rejectRate = ($approved + $rejected) > 0 ? round($rejected / ($approved + $rejected) * 100, 1) : 0;
        // 平均审批时长（小时）：approved/rejected 实例 创建 → 最后日志
        $avgH = 0;
        try {
            $avgH = round((float) $pdo->query("SELECT AVG(julianday(l.maxts) - julianday(i.created_at)) * 24 FROM flow_instances i JOIN (SELECT instance_id, MAX(created_at) maxts FROM flow_logs GROUP BY instance_id) l ON l.instance_id=i.id WHERE i.status IN ('approved','rejected')")->fetchColumn(), 1);
        } catch (Throwable $e) { $avgH = 0; }
        // 节点耗时 Top（相邻日志 step 差）
        $nodeTime = [];
        $prev = [];
        foreach ($pdo->query("SELECT instance_id, step, created_at FROM flow_logs WHERE action IN ('approve','reject') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $lg) {
            $k = (int) $lg['instance_id'];
            if (isset($prev[$k])) {
                $h = (strtotime((string) $lg['created_at']) - strtotime((string) $prev[$k]['ts'])) / 3600;
                if ($h > 0) { $nodeTime[(int) $prev[$k]['step']][] = $h; }
            }
            $prev[$k] = ['step' => (int) $lg['step'], 'ts' => (string) $lg['created_at']];
        }
        $nodeAvg = [];
        foreach ($nodeTime as $step => $hs) { $nodeAvg[$step] = round(array_sum($hs) / count($hs), 1); }
        arsort($nodeAvg);
        $topSlow = [];
        foreach (array_slice($nodeAvg, 0, 5, true) as $step => $h) { $topSlow[] = ['step' => (int) $step, 'hours' => (float) $h]; }
        return [
            'total' => $total, 'pending' => $pending, 'approved' => $approved,
            'rejected' => $rejected, 'withdrawn' => $withdrawn,
            'reject_rate' => $rejectRate, 'avg_hours' => $avgH, 'top_slow' => $topSlow,
        ];
    }

    /** G4 节点移交：某人（请假/离职）的待办节点批量转给他人（不动流程定义，实例级生效） */
    public static function transfer(string $fromUser, string $toUser, string $operator, string $reason = ''): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $moved = 0;
        $st = $pdo->prepare("SELECT * FROM flow_instances WHERE status='pending'");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $changed = false;
            $step = (int) $it['current_step'];
            // ① active_nodes（会签/或签）运行时替换
            $active = json_decode((string) ($it['active_nodes'] ?? ''), true) ?: [];
            foreach ($active as &$a) {
                if ((int) ($a['step'] ?? 0) !== $step) { continue; }
                $a['done'] = array_values(array_filter((array) ($a['done'] ?? []), fn($u) => $u !== $fromUser));
                $a['assignees'] = array_map(fn($u) => $u === $fromUser ? $toUser : $u, (array) ($a['assignees'] ?? []));
                $changed = true;
            }
            unset($a);
            // ② 单签：节点审批人含 from → 实例级 override
            $graph = self::load((int) $it['flow_id']);
            $node = null;
            foreach ($graph['nodes'] as $n) { if ((int) $n['step'] === $step) { $node = $n; break; } }
            if ($node) {
                $biz = json_decode((string) ($it['orig_biz'] ?? '[]'), true) ?: [];
                $cur = self::nodeAssignees($it, $node, $biz, ['username' => (string) $it['created_by']]);
                if (in_array($fromUser, $cur, true)) {
                    $ov = json_decode((string) ($it['assignee_overrides'] ?? ''), true) ?: [];
                    $ov[(string) $step] = array_values(array_filter(array_map(fn($u) => $u === $fromUser ? $toUser : $u, $cur)));
                    $it2 = $it; $it2['assignee_overrides'] = json_encode($ov, JSON_UNESCAPED_UNICODE);
                    $pdo->prepare('UPDATE flow_instances SET assignee_overrides=? WHERE id=?')
                        ->execute([json_encode($ov, JSON_UNESCAPED_UNICODE), (int) $it['id']]);
                    $changed = true;
                }
            }
            if (!$changed) { continue; }
            $transferred = trim((string) ($it['transferred_from'] ?? ''));
            $pdo->prepare('UPDATE flow_instances SET active_nodes=?, transferred_from=?, updated_at=? WHERE id=?')
                ->execute([json_encode($active, JSON_UNESCAPED_UNICODE), $transferred !== '' ? $transferred . ',' . $fromUser : $fromUser, $now, (int) $it['id']]);
            $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([(int) $it['id'], $step, '', $operator, 'transfer', '节点移交：' . $fromUser . ' → ' . $toUser . ($reason !== '' ? '（' . $reason . '）' : ''), $now]);
            $moved++;
        }
        return ['ok' => true, 'moved' => $moved];
    }
}
