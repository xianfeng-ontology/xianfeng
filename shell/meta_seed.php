<?php
/** 元层种子脚本：从现有表收编到统一元层（幂等，可重复执行） */
require __DIR__ . '/../core/Database.php';
$pdo = Database::pdo();

echo "=== 元层收编开始 ===\n";

// 1. meta_entity：从 field_meta 收编实体
$ents = $pdo->query("SELECT DISTINCT entity, domain, app_code, tab_code FROM field_meta WHERE entity != '' AND enabled=1 ORDER BY entity")->fetchAll();
$cnt = 0;
foreach ($ents as $e) {
    $code = $e['entity'];
    $name = $e['entity'];
    $pdo->prepare("INSERT OR IGNORE INTO meta_entity (code,name,domain,app_code,tab_code,source_table,source_type,note) VALUES (?,?,?,?,?,?,'record','从 field_meta 收编')")
        ->execute([$code, $name, $e['domain'], $e['app_code'], $e['tab_code'], 'generic_records']);
    $cnt++;
}
echo "  meta_entity: $cnt 个实体收编\n";

// 2. meta_capability：从 app_defs + app_tabs 收编能力指纹
$apps = $pdo->query("SELECT * FROM app_defs WHERE enabled=1 ORDER BY id")->fetchAll();
$capCnt = 0;
foreach ($apps as $app) {
    $tabs = $pdo->prepare("SELECT * FROM app_tabs WHERE app_id=? AND enabled=1 ORDER BY sort")->execute([$app['id']]);
    $tabs = $pdo->prepare("SELECT * FROM app_tabs WHERE app_id=? AND enabled=1 ORDER BY sort");
    $tabs->execute([$app['id']]);
    $tabRows = $tabs->fetchAll(PDO::FETCH_ASSOC);
    if (!$tabRows) continue;

    $ftypes = array_unique(array_map(fn($t) => $t['ftype'] ?? 'form', $tabRows));
    // 能力指纹自动识别：页签组合 → 类型
    $autoType = 'business';
    if (in_array('agent', $ftypes)) { $autoType = 'smart'; }
    elseif (in_array('report', $ftypes) && in_array('form', $ftypes)) { $autoType = 'composite'; }
    elseif (in_array('report', $ftypes)) { $autoType = 'report'; }
    elseif (in_array('doc', $ftypes)) { $autoType = 'doc'; }
    elseif (in_array('dash', $ftypes)) { $autoType = 'dash'; }
    elseif (in_array('form', $ftypes)) { $autoType = 'data'; }

    $fingerprint = implode(',', array_map(fn($t) => ($t['ftype'] ?? 'form') . ':' . ($t['entity'] ?? ''), $tabRows));

    $pdo->prepare("INSERT OR IGNORE INTO meta_capability (code,name,cap_type,auto_type,entity_code,domain,app_code,tabs_json,fingerprint) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([
            $app['code'], $app['name'], $app['type'] ?? 'business', $autoType,
            $app['entity'] ?? '', $app['domain'] ?? '', $app['code'],
            json_encode(array_map(fn($t) => ['tab_no'=>$t['tab_no'],'ftype'=>$t['ftype'],'entity'=>$t['entity'],'report_id'=>$t['report_id'],'agent_code'=>$t['agent_code']], $tabRows)),
            $fingerprint
        ]);
    $capCnt++;
}
echo "  meta_capability: $capCnt 个能力指纹收编\n";

// 3. meta_capability 补充：从 report_meta 收编报表能力
$reps = $pdo->query("SELECT id,name,entity,domain,app_code,tab_code FROM report_meta WHERE enabled=1 ORDER BY id")->fetchAll();
$repCnt = 0;
foreach ($reps as $r) {
    $code = 'REP' . $r['id'];
    $pdo->prepare("INSERT OR IGNORE INTO meta_capability (code,name,cap_type,auto_type,entity_code,domain,app_code) VALUES (?,?,?,?,?,?,?)")
        ->execute([$code, $r['name'], 'report', 'report', $r['entity'] ?? '', $r['domain'] ?? '', $r['app_code'] ?? '']);
    $repCnt++;
}
echo "  meta_capability: $repCnt 个报表能力收编\n";

// 4. meta_capability：补充 dict_meta 字典
$dicts = $pdo->query("SELECT DISTINCT dict_key,dict_name,domain,app_code,tab_code FROM dict_meta WHERE enabled=1 ORDER BY dict_key")->fetchAll();
$dCnt = 0;
foreach ($dicts as $d) {
    $code = 'DICT_' . $d['dict_key'];
    $pdo->prepare("INSERT OR IGNORE INTO meta_capability (code,name,cap_type,auto_type,domain,app_code) VALUES (?,?,?,?,?,?)")
        ->execute([$code, $d['dict_name'] ?? $d['dict_key'], 'config', 'config', $d['domain'] ?? '', $d['app_code'] ?? '']);
    $dCnt++;
}
echo "  meta_capability: $dCnt 个字典能力收编\n";

// 5. 初始事件订阅（核心事件）
$defSubs = [
    ['app.create', 'AppViewHandler', '{"action":"refresh_widget"}'],
    ['app.update', 'AppViewHandler', '{"action":"sync_life_sign"}'],
    ['record.create', 'MetaWeightHandler', '{"action":"incr_entity_weight"}'],
    ['record.update', 'MetaWeightHandler', '{"action":"incr_entity_weight"}'],
    ['flow.change', 'NotifyHandler', '{"action":"push_message"}'],
    ['recipe.change', 'IntegrationHandler', '{"action":"sync_lineage"}'],
];
foreach ($defSubs as $s) {
    $pdo->prepare("INSERT OR IGNORE INTO event_sub (event_type, handler, config_json) VALUES (?,?,?)")
        ->execute([$s[0], $s[1], $s[2]]);
}
echo "  event_sub: " . count($defSubs) . " 个初始订阅\n";

// 6. 初始化 app_defs 的生命体征（已经存在的数据从 created_at 推算）
$pdo->exec("UPDATE app_defs SET life_sign='active' WHERE life_sign='new' AND (julianday('now')-julianday(created_at))>7");
$pdo->exec("UPDATE app_defs SET life_sign='settled' WHERE life_sign='active' AND (julianday('now')-julianday(created_at))>30 AND use_count<10");

echo "=== 元层收编完成 ===\n";
