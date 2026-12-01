<?php
/** 旧 APP/页签 → 指令码全量迁移（2026-08-10 · 冲突自动顺延 · 唯一性保证） */
require __DIR__ . '/../core/Pinyin.php';
$pdo = new PDO('sqlite:' . __DIR__ . '/../data/xianfeng.db');

// 9 域首字母映射 + 辅助域兜底（取域名字首字母）
$DOMAIN_LETTER = [
    '研发' => 'Y', '销售' => 'X', '采购' => 'G', '仓储' => 'K', '生产' => 'C',
    '质量' => 'Z', '财务' => 'F', '人力' => 'R', '系统' => 'B', '大脑' => 'D', '支持' => 'Z',
];
function domainFirst(string $d): string {
    global $DOMAIN_LETTER;
    if (isset($DOMAIN_LETTER[$d])) { return $DOMAIN_LETTER[$d]; }
    $l = Pinyin::head($d);
    return $l !== null ? $l : 'X';
}

// 已占用指令码集合（库内 + 本批生成）
$used = [];
foreach ($pdo->query("SELECT shortcut FROM app_defs WHERE shortcut IS NOT NULL AND shortcut!=''")->fetchAll(PDO::FETCH_COLUMN) as $c) { $used[$c] = true; }
foreach ($pdo->query("SELECT shortcut FROM app_tabs WHERE shortcut IS NOT NULL AND shortcut!=''")->fetchAll(PDO::FETCH_COLUMN) as $c) { $used[$c] = true; }

function genCode(array &$used, string $domain, string $name): string {
    $d = domainFirst($domain);
    $n = Pinyin::head($name);
    if ($n === null) { $n = 'X'; } // 字典未收录 → 兜底 X（用户可后改）
    $seq = 1;
    do { $code = $d . $n . str_pad((string) $seq, 2, '0', STR_PAD_LEFT); $seq++; } while (isset($used[$code]));
    $used[$code] = true;
    return $code;
}

echo "== APP 迁移 ==\n";
$pass = 0;
foreach ($pdo->query("SELECT * FROM app_defs ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $a) {
    if (!empty($a['shortcut'])) { echo "  保留 {$a['code']} → {$a['shortcut']}\n"; continue; }
    $sc = genCode($used, (string) $a['domain'], (string) $a['name']);
    $pdo->prepare('UPDATE app_defs SET shortcut=? WHERE id=?')->execute([$sc, $a['id']]);
    echo "  ✅ {$a['code']}（{$a['name']}·{$a['domain']}）→ {$sc}\n";
    $pass++;
}
echo "== 页签迁移 ==\n";
foreach ($pdo->query("SELECT t.*, a.code app_code, a.domain, a.name app_name FROM app_tabs t JOIN app_defs a ON a.id=t.app_id ORDER BY t.id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
    if (!empty($t['shortcut'])) { echo "  保留 {$t['app_code']}.{$t['tab_no']} → {$t['shortcut']}\n"; continue; }
    $sc = genCode($used, (string) $t['domain'], (string) $t['name']);
    $pdo->prepare('UPDATE app_tabs SET shortcut=? WHERE id=?')->execute([$sc, $t['id']]);
    echo "  ✅ {$t['app_code']}.{$t['tab_no']}（{$t['name']}）→ {$sc}\n";
    $pass++;
}

// 唯一性终检
$dupA = $pdo->query("SELECT shortcut, COUNT(*) c FROM app_defs WHERE shortcut!='' GROUP BY shortcut HAVING c>1")->fetchAll();
$dupT = $pdo->query("SELECT shortcut, COUNT(*) c FROM app_tabs WHERE shortcut!='' GROUP BY shortcut HAVING c>1")->fetchAll();
$cross = $pdo->query("SELECT shortcut, COUNT(*) c FROM (SELECT shortcut FROM app_defs WHERE shortcut!='' UNION ALL SELECT shortcut FROM app_tabs WHERE shortcut!='') GROUP BY shortcut HAVING c>1")->fetchAll();
echo "\n== 唯一性 ==\n";
echo '  app_defs 重复: ' . count($dupA) . " · app_tabs 重复: " . count($dupT) . " · 跨表重复: " . count($cross) . "\n";
echo "迁移完成，生成 $pass 个新指令码\n";
