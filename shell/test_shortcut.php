<?php
/** ShortcutResolver 指令码解析器单测（2026-08-10 · 平台基础能力） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/Pinyin.php';
require __DIR__ . '/../core/ShortcutResolver.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d): void { global $pass, $fail; echo ($ok ? '✅' : '❌') . " $n — $d\n"; $ok ? $pass++ : $fail++; }

// 1. APP 级解析
$r = ShortcutResolver::resolve('RY01');
ck('APP 级 RY01', $r && $r['level'] === 'app' && $r['app_code'] === 'EM', '实际: ' . json_encode($r ? ['level' => $r['level'], 'app' => $r['app_code']] : null, JSON_UNESCAPED_UNICODE));
// 2. 页签级解析
$r = ShortcutResolver::resolve('DA01');
ck('页签级 DA01', $r && $r['level'] === 'tab' && $r['app_code'] === 'GC', '实际: ' . json_encode($r ? ['level' => $r['level'], 'tab' => $r['tab_name']] : null, JSON_UNESCAPED_UNICODE));
// 3. 单据级解析（页签码 + 流水）
$r = ShortcutResolver::resolve('DA01000001');
ck('单据级 DA01000001', $r && $r['level'] === 'doc' && $r['doc_code'] === 'DA01000001', '实际: ' . json_encode($r ? ['level' => $r['level'], 'doc' => $r['doc_code']] : null, JSON_UNESCAPED_UNICODE));
// 4. 未知码
ck('未知码 ZZZZ', ShortcutResolver::resolve('ZZZZ') === null, '');
// 5. 非法格式
ck('非法码 A1', ShortcutResolver::resolve('A1') === null, '');
// 6. 联想（指令码前缀）
$s = ShortcutResolver::suggest('RY');
ck('联想 RY', count($s) > 0 && $s[0]['shortcut'] === 'RY01', '实际: ' . json_encode(array_slice($s, 0, 2), JSON_UNESCAPED_UNICODE));
// 7. 联想（中文名）
$s = ShortcutResolver::suggest('本体');
ck('联想 本体', count($s) > 0 && $s[0]['app_code'] === 'GC', '实际: ' . json_encode(array_slice($s, 0, 2), JSON_UNESCAPED_UNICODE));
// 8. 生成 APP 指令码（冲突顺延）
$g = ShortcutResolver::genAppShortcut('人力', '员工中心');
ck('生成顺延', strpos($g, 'RY') === 0, "实际: $g");
// 9. 生成页签码（格式）
$g2 = ShortcutResolver::genTabShortcut('研发', '配方管理');
ck('生成页签码格式', preg_match('/^Y[A-Z]\d{2}$/', $g2) === 1, "实际: $g2");

echo "\n结果: $pass 通过 / $fail 失败\n";
exit($fail > 0 ? 1 : 0);
