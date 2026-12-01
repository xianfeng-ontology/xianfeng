<?php
/** 🔌 知识库自进化定时入口（xianfeng 母本版 · 与 ceyuan sync-tick 同步维护）
 * 老路指示：通用枚举/千人千面助录词条定期形成知识库，系统吸收人员知识与习惯越来越聪明
 * 每日 01:30 采集（枚举+助录词条+审批+表单 → kb_docs）；--kb 手动触发
 * 用法：D:/wnmp/PHP/php.exe D:/wnmp/WWW/xianfeng/shell/sync-tick.php
 * 计划任务：schtasks /Create /TN "Xianfeng_KBSync" /TR "D:/wnmp/PHP/php.exe D:/wnmp/WWW/xianfeng/shell/sync-tick.php" /SC MINUTE /MO 1
 * 克隆必带：zhiwei 克隆 xianfeng 时继承本文件（流程引擎契约 5.4 验收线）
 */
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Shanghai');
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';

$t0 = microtime(true);
$kb = ['ok' => false];
if (date('H:i') === '01:30' || (isset($_SERVER['argv'][1]) && $_SERVER['argv'][1] === '--kb')) {
    try {
        require_once __DIR__ . '/../core/KbService.php';
        $kb = KbService::syncAll();
        $kb['ok'] = true;
    } catch (Throwable $e) { $kb = ['ok' => false, 'error' => $e->getMessage()]; }
}
$cost = round((microtime(true) - $t0) * 1000);
$line = date('Y-m-d H:i:s') . " | kb: " . json_encode($kb['ok'] ?? false, JSON_UNESCAPED_UNICODE) . " | " . $cost . "ms" . PHP_EOL;
@file_put_contents(__DIR__ . '/sync-tick.log', $line, FILE_APPEND);
echo $line;
