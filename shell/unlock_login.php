<?php
/* ============================================================
 * unlock_login.php · 解除登录锁定（开发自愈工具）
 * ------------------------------------------------------------
 * 用法:
 *   php shell/unlock_login.php admin        # 解除指定用户名锁定
 *   php shell/unlock_login.php --all        # 清空全部登录审计（含锁定）
 *   php shell/unlock_login.php --ip 1.2.3.4 # 解除指定 IP 维度锁定
 * 原理: 锁定是"1 小时内凭据类失败计数"的查询结果——删除对应失败记录即解锁
 * ============================================================ */
require __DIR__ . '/../core/Database.php';

$arg = $argv[1] ?? '--help';
$pdo = Database::pdo();

if ($arg === '--all') {
    $n = $pdo->exec('DELETE FROM login_attempts');
    echo "✅ 已清空全部登录审计 $n 条，所有锁定解除\n";
} elseif ($arg === '--ip') {
    $ip = (string) ($argv[2] ?? '');
    if ($ip === '') { echo "用法: php shell/unlock_login.php --ip <IP>\n"; exit(1); }
    $st = $pdo->prepare('DELETE FROM login_attempts WHERE ip=?');
    $st->execute([$ip]);
    echo "✅ 已清除 IP $ip 的失败记录 " . $st->rowCount() . " 条\n";
} elseif ($arg === '--help' || $arg === '-h') {
    echo "用法:\n  php shell/unlock_login.php admin        # 解除指定用户锁定\n  php shell/unlock_login.php --all        # 清空全部登录审计\n  php shell/unlock_login.php --ip 1.2.3.4 # 解除指定 IP 锁定\n";
} else {
    $st = $pdo->prepare('DELETE FROM login_attempts WHERE user_name=?');
    $st->execute([$arg]);
    echo "✅ 已清除用户 {$arg} 的失败记录 " . $st->rowCount() . " 条，锁定解除\n";
}
