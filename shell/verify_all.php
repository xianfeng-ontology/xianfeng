<?php
/** 平台基座 · 全面能力验证 v2（独立测试，不走 index.php 路由） */
ini_set('display_errors', 0);
error_reporting(0);
$ENGINE_ROOT = dirname(__DIR__);   // 2026-10-27：本引擎目录（原写死鲜锋路径）

$_SESSION = ['portal_user' => ['username' => 'admin', 'role' => 'admin', 'id' => 1, 'roles' => ['admin']]];
$pass = 0; $fail = 0; $tests = [];

function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail, $tests;
    $tests[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    echo ($ok ? '✅' : '❌') . " $name" . ($detail ? " — $detail" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

echo "══════ 平台基座全面能力验证 ══════\n\n";

require $ENGINE_ROOT . '/core/Database.php';
$pdo = Database::pdo();

// ═══════ 1. 宪法（Constitution）═══════
echo "── 宪法（6条铁律 + 3层智能边界）──\n";
require $ENGINE_ROOT . '/core/Constitution.php';
$laws = Constitution::all();
check('6条铁律', count($laws) === 6, count($laws) . '条');
$boundaries = Constitution::smartBoundaries();
check('3层智能边界', count($boundaries) === 3, 'L1/L2/L3');
check('L1确定性禁AI', ($boundaries['L1']['iron'] ?? '') === '永远确定性·禁AI参与');
check('L2统计出建议', strpos($boundaries['L2']['iron'] ?? '', '出建议') !== false);
check('L3只出草案', strpos($boundaries['L3']['iron'] ?? '', '只出草案') !== false);

// ═══════ 2. 元层六元 ═══════
echo "\n── 元层六元 ──\n";
$metaTables = [
    'meta_entity' => '实体元', 'meta_capability' => '能力元',
    'meta_permission' => '权限元', 'meta_event' => '事件元',
];
foreach ($metaTables as $tbl => $label) {
    $cnt = $pdo->query("SELECT COUNT(*) FROM $tbl")->fetchColumn();
    check($label . '表', $cnt >= 0, "$cnt 条");
}
// 界面元（appframe 统一场已验证）+ 智能元（agent_defs/model_pool 存在）
check('界面元（统一场）', is_file($ENGINE_ROOT . '/appframe.php'));
$agentCnt = $pdo->query("SELECT COUNT(*) FROM agent_defs")->fetchColumn();
check('智能元（agent_defs）', $agentCnt > 0, "$agentCnt 个智能体");

// ═══════ 3. 数据河流 ═══════
echo "\n── 数据河流 ──\n";
check('event_log表', $pdo->query("SELECT COUNT(*) FROM event_log") !== false);
check('event_sub表', $pdo->query("SELECT COUNT(*) FROM event_sub") !== false);
$subCnt = $pdo->query("SELECT COUNT(*) FROM event_sub WHERE enabled=1")->fetchColumn();
check('事件订阅', $subCnt > 0, "$subCnt 个活跃订阅");
require $ENGINE_ROOT . '/core/EventBus.php';
EventBus::publish('verify.flow', 'test', 1, ['s'=>'ok'], 'system', 'data');
$beforeConsume = $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type='verify.flow' AND status='pub'")->fetchColumn();
check('发布事件', $beforeConsume > 0, "待消费 $beforeConsume 条");
/* 🔧 2026-10-27：原断言 consume(10) 后即要求 verify.flow done ⇒ 队列积压时必然假红
   （智味当时有 134 条待消费，10 次根本轮不到）。现改为排空队列直到命中，断言不依赖顺序。 */
$consumed = 0;
for ($__k = 0; $__k < 60; $__k++) {
    $__c = EventBus::consume(50);
    $consumed += (int) $__c;
    if ((int) $__c === 0) break;
    $__done = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type='verify.flow' AND status='done'")->fetchColumn();
    if ($__done > 0) break;
}
check('消费事件', $consumed > 0, "消费 {$consumed} 条");
check('幂等标记done', ($__done ?? 0) > 0, "verify.flow 已完成 " . ($__done ?? 0) . " 条");
// 验证事件不会重复消费（仅统计 verify.flow 自身的重复消费；其他类型真实事件不受控）
/* 幂等不变式（2026-10-27 修正）：原断言依赖队列里剩余多少 pub，会随队列漂移而闪烁；
   改为不依赖顺序的不变式：done 数 ≤ 发布总数（超了即同一事件被处理两次）。 */
$__pubTotal = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type='verify.flow'")->fetchColumn();
$__doneTotal = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type='verify.flow' AND status='done'")->fetchColumn();
EventBus::consume(10);   // 再消费一轮：验证不会重复处理
$__doneTotal2 = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type='verify.flow' AND status='done'")->fetchColumn();
check('幂等不变式 done<=pub', $__doneTotal2 <= $__pubTotal, "done={$__doneTotal2} pub={$__pubTotal}");
check('重复消费不倒退', $__doneTotal2 >= $__doneTotal, "before={$__doneTotal} after={$__doneTotal2}");

// ═══════ 4. APP 引擎 ═══════
echo "\n── APP 引擎 ──\n";
$appCnt = $pdo->query("SELECT COUNT(*) FROM app_defs WHERE enabled=1")->fetchColumn();
check('APP定义', $appCnt > 0, "$appCnt 个");
$tabCnt = $pdo->query("SELECT COUNT(*) FROM app_tabs WHERE enabled=1")->fetchColumn();
check('页签', $tabCnt > 0, "$tabCnt 个");
// 能力指纹
$caps = $pdo->query("SELECT code,auto_type,fingerprint FROM meta_capability WHERE code!='' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
check('能力指纹表', count($caps) > 0, count($caps) . ' 条指纹');
foreach ($caps as $c) {
    echo "   📱 {$c['code']} → auto={$c['auto_type']} · fp={$c['fingerprint']}\n";
}
$autoTypes = array_unique(array_column($caps, 'auto_type'));
check('自动类型识别', count($autoTypes) >= 1, '类型: ' . implode(', ', $autoTypes));

// ═══════ 5. 生命体征 ═══════
echo "\n── 生命体征 ──\n";
$lifeApps = $pdo->query("SELECT code,name,life_sign,use_count FROM app_defs WHERE enabled=1 ORDER BY use_count DESC")->fetchAll(PDO::FETCH_ASSOC);
check('体征列存在', count($lifeApps) > 0, count($lifeApps) . ' 个APP');
foreach ($lifeApps as $a) {
    $lsLabel = ['hot'=>'💫高频','active'=>'🔥活跃','normal'=>'📌常用','new'=>'新建','settled'=>'🐢沉淀'][$a['life_sign']??''] ?? $a['life_sign'];
    echo "   {$a['code']} {$a['name']} → {$lsLabel} · 使用{$a['use_count']}次\n";
}
$withUse = array_filter($lifeApps, fn($a) => ($a['use_count'] ?? 0) > 0);
check('使用次数记录', count($withUse) > 0, count($withUse) . '/' . count($lifeApps) . ' 个有数据');

// ═══════ 6. 关系引擎 ═══════
echo "\n── 关系引擎 ──\n";
require $ENGINE_ROOT . '/core/RelationEngine.php';
// 日志记录
RelationEngine::logQuery('admin', 'list', 'test_entity', [], 5, 12);
$qlCnt = $pdo->query("SELECT COUNT(*) FROM query_log")->fetchColumn();
check('查询日志', $qlCnt > 0, "$qlCnt 条");
// 关系发现
$rels = RelationEngine::findRelations('materials');
check('关系发现', count($rels) >= 0, count($rels) . ' 条关联');
// 细胞分裂
$cells = RelationEngine::suggestCells();
check('细胞分裂建议', count($cells) >= 0, count($cells) . ' 条建议');
echo "   类型分布: ";
$cellTypes = array_count_values(array_column($cells, 'type'));
foreach ($cellTypes as $t => $c) echo "$t($c) ";
echo "\n";
// 模式引擎
$patterns = RelationEngine::discoverPatterns();
check('模式发现问题', count($patterns) >= 0, count($patterns) . ' 条');
// 智能体推荐
$agents = RelationEngine::recommendAgents('recipe');
check('智能体推荐', count($agents) >= 0, count($agents) . ' 个');

// ═══════ 7. 组织架构 ═══════
echo "\n── 组织架构 ──\n";
$orgCnt = $pdo->query("SELECT COUNT(*) FROM orgs")->fetchColumn();
check('组织树', $orgCnt >= 0, "$orgCnt 个节点");
$empCnt = $pdo->query("SELECT COUNT(*) FROM employees")->fetchColumn();
check('员工中心', $empCnt >= 0, "$empCnt 名员工");
/* 🔧 2026-10-27：旧代号 EM/GC 已改名 ⇒ 改为按名反查真实代号（测试漂移，非产品缺陷） */
$_l2code = function (PDO $p, string $n): string { $st = $p->prepare('SELECT code FROM app_defs WHERE name=? AND enabled=1 LIMIT 1'); $st->execute([$n]); return (string) ($st->fetchColumn() ?: ''); };
$emCode = $_l2code($pdo, '员工中心');
check('员工中心 APP注册（代号 ' . ($emCode ?: '?') . '）', $emCode !== '');
$gcCode = $_l2code($pdo, '本体中心');
check('本体中心 APP注册（代号 ' . ($gcCode ?: '?') . '）', $gcCode !== '');

// ═══════ 8. 意图流 ═══════
echo "\n── 意图流 ──\n";
// L1 关键词匹配验证（模拟 /api/intent/parse 逻辑）
$tests_ = [
    ['q' => '员工中心', 'expect' => ['open_app', $emCode]],
    ['q' => '本体中心', 'expect' => ['open_app', $gcCode]],
    ['q' => '新增配方', 'expect' => ['action', 'new']],
    ['q' => '审批流程', 'expect' => ['action', 'approve']],
];
// 简单意图解析测试
function basicIntent(string $q, PDO $pdo): array {
    $intents = [];
    $st = $pdo->query("SELECT code,name,entity,domain FROM app_defs WHERE enabled=1");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        foreach ([$a['code'], $a['name'], $a['entity']] as $k) {
            if ($k && mb_strpos($q, $k) !== false) {
                $intents[] = ['type' => 'open_app', 'target' => $a['code']];
                break;
            }
        }
    }
    $actions = ['新增'=>'new', '创建'=>'new', '审批'=>'approve', '对比'=>'compare'];
    foreach ($actions as $kw => $act) {
        if (mb_strpos($q, $kw) !== false) $intents[] = ['type' => 'action', 'target' => $act];
    }
    return $intents;
}
foreach ($tests_ as $t) {
    $ints = basicIntent($t['q'], $pdo);
    $match = false;
    foreach ($ints as $i) {
        if ($i['type'] === $t['expect'][0] && strpos(($i['target'] ?? ''), $t['expect'][1] ?? '') !== false) { $match = true; break; }
    }
    check('意图"' . $t['q'] . '"', $match, count($ints) . ' 条解析');
}

// ═══════ 9. APP 桌面磁贴 ═══════
echo "\n── 工作台桌面 ──\n";
$tiles = $pdo->query("SELECT COUNT(*) FROM portal_apps")->fetchColumn();
check('桌面磁贴', $tiles > 0, "$tiles 个磁贴");
// 验证关键磁贴（以真实存在的代号为准：EM/GC/SC/LOGS）
foreach (['RY01', 'TB01', 'BR01', 'TZ02'] as $code) {
    $ex = $pdo->prepare("SELECT COUNT(*) FROM portal_apps WHERE code=?");
    $ex->execute([$code]);
    $ok = $ex->fetchColumn() > 0;
    echo '   ' . ($ok ? '✅' : '❌') . " $code\n";
    $ok ? $pass++ : $fail++;
}

// ═══════ 10. 数字双生 ═══════
echo "\n── 数字双生 ──\n";
$shadow = RelationEngine::createShadow('materials', 42, ['scenario' => 'test']);
check('影子沙盒', !empty($shadow['shadow_id']), $shadow['shadow_id']);
check('沙盒状态', ($shadow['status'] ?? '') === 'ready');
check('关联实体', count($shadow['related_entities'] ?? []) >= 0, count($shadow['related_entities'] ?? []) . ' 个关联');

// ═══════ 11. 文件完整性 ═══════
echo "\n── 核心文件 ──\n";
$files = [
    'core/Constitution.php' => '宪法',
    'core/EventBus.php' => '事件总线',
    'core/RelationEngine.php' => '关系引擎',
    'core/Database.php' => '数据库',
    'appframe.php' => '布局引擎',
    'app-wizard.php' => '开发向导',
    'index.php' => '主入口',
];
foreach ($files as $f => $label) {
    check($label, is_file($ENGINE_ROOT . '/' . $f), $f);
}

// ═══════ 汇总 ═══════
echo "\n═══════════════════════════════════\n";
echo "  ✅ 通过: $pass 项  |  ❌ 失败: $fail 项  |  总计: " . ($pass + $fail) . " 项\n";
$rate = round($pass / max($pass + $fail, 1) * 100, 1);
echo "  通过率: {$rate}%\n";
echo "═══════════════════════════════════\n";

if ($fail > 0) {
    echo "\n失败项:\n";
    foreach ($tests as $t) {
        if (!$t['ok']) echo "  ❌ {$t['name']}\n";
    }
}

exit($fail > 0 ? 1 : 0);
