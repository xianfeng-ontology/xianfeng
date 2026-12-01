<?php
/**
 * 配置中心 · 新配置项种子（08-10 老路点名）
 * 运行: php shell/seed_config_branding.php
 * 幂等：已存在则跳过（不覆盖现有值）
 */
require __DIR__ . '/../core/Database.php';

$pdo = Database::pdo();
$items = [
    // 🎨 品牌形象（branding）
    ['branding', 'brand_logo', '/assets/portal.svg', 'text', '品牌 Logo（URL 或上传 /uploads/brand/logo.png）', '🖼 平台 Logo', 1],
    ['branding', 'brand_slogan', '让工厂拥有生命', 'text', '品牌标语（登录页/工作台展示）', '🖼 品牌标语', 2],
    ['branding', 'brand_site_name', '鲜锋平台', 'text', '平台名称（浏览器标题/系统内称呼）', '🖼 平台名称', 3],

    // 🔔 局部通知（local notice）
    ['notification', 'notice_enabled', '0', 'bool', '是否启用局部通知横幅', '🔔 局部通知', 4],
    ['notification', 'notice_text', '', 'text', '通知横幅内容（支持少量 HTML）', '🔔 通知内容', 5],
    ['notification', 'notice_level', 'info', 'select', '通知级别（info/warn/err）', '🔔 通知级别', 6],

    // 🤖 消息平台：企业微信机器人
    ['messaging', 'wecom_bot_enabled', '0', 'bool', '启用企业微信机器人推送', '🤖 企微机器人', 7],
    ['messaging', 'wecom_bot_webhook', '', 'text', '企业微信群机器人 Webhook 地址', '🤖 Webhook', 8],
    ['messaging', 'wecom_bot_secret', '', 'password', '机器人加签密钥（可选）', '🤖 加签密钥', 9],

    // 📧 消息平台：SMTP 邮件
    ['messaging', 'smtp_enabled', '0', 'bool', '启用 SMTP 邮件发送', '📧 SMTP 邮件', 10],
    ['messaging', 'smtp_host', '', 'text', 'SMTP 服务器地址（如 smtp.qq.com）', '📧 SMTP 主机', 11],
    ['messaging', 'smtp_port', '465', 'int', 'SMTP 端口（465 SSL / 587 TLS）', '📧 SMTP 端口', 12],
    ['messaging', 'smtp_secure', 'ssl', 'select', '加密方式（ssl/tls/none）', '📧 加密方式', 13],
    ['messaging', 'smtp_user', '', 'text', 'SMTP 账号', '📧 邮箱账号', 14],
    ['messaging', 'smtp_password', '', 'password', 'SMTP 密码/授权码', '📧 邮箱密码', 15],
    ['messaging', 'smtp_from', '', 'text', '发件人地址（默认同账号）', '📧 发件人', 16],
    ['messaging', 'smtp_from_name', '鲜锋平台', 'text', '发件人名称', '📧 发件人名', 17],

    // 🔐 业务域敏感字段加密
    ['security', 'sensitive_encrypt_key', '', 'password', '业务域敏感字段加密密钥（AES-256-GCM；留空=不启用加密存储）', '🔐 敏感加密', 18],
    ['security', 'sensitive_encrypt_algo', 'AES-256-GCM', 'select', '加密算法', '🔐 加密算法', 19],

    // 📋 配置中心自身
    ['general', 'config_health_target', '80', 'int', '配置健康度目标分', '⚙ 配置中心', 20],
];

$ins = 0; $skip = 0;
foreach ($items as [$cat, $key, $val, $type, $label, $hint, $sort]) {
    $ex = $pdo->prepare('SELECT COUNT(*) FROM sys_config WHERE config_key=?');
    $ex->execute([$key]);
    if ((int) $ex->fetchColumn() > 0) { $skip++; continue; }
    $pdo->prepare('INSERT INTO sys_config (config_key, config_value, config_type, label, category, sort, updated_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$key, $val, $type, $label, $cat, $sort, date('Y-m-d H:i:s')]);
    $ins++;
}
echo "✅ 新增 {$ins} 项配置，跳过（已存在）{$skip} 项\n";
