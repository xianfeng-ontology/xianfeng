<?php
/* 证件实体+字典 种子脚本（全链路演示：营业执照/生产许可证/高新企业证书） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/EntityService.php';

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');

/* 1. 实体 */
EntityService::saveEntity('certificate', '证件档案', '企业资质证件档案：营业执照/生产许可证/高新企业证书，含有效期与状态管理', [], '🪪');

/* 2. 字段（实体中心规范：描述/长度/唯一/编码/字典） */
$fields = [
    ['cert_code',    '证件编号',   'text',   '系统生成的证件唯一编号（编码字段）', 24, 0, 1, ''],
    ['cert_type',    '证件类型',   'dict',   '营业执照/生产许可证/高新企业证书（枚举）', 0, 0, 0, 'cert_type'],
    ['cert_name',    '证件名称',   'text',   '证件全称，如 XX 食品生产许可证', 100, 0, 0, ''],
    ['holder',       '持证主体',   'text',   '持证企业/主体名称', 80, 0, 0, ''],
    ['reg_no',       '证号/注册号', 'text',   '证件上的注册号或许可证编号', 40, 1, 0, ''],
    ['issue_date',   '发证日期',   'date',   '证件签发日期', 0, 0, 0, ''],
    ['expire_date',  '有效期至',   'date',   '证件到期日，用于到期预警', 0, 0, 0, ''],
    ['status',       '证件状态',   'dict',   '有效/即将到期/已过期', 0, 0, 0, 'cert_status'],
    ['remark',       '备注',       'text',   '补充说明', 200, 0, 0, ''],
    ['file',         '证件附件',   'file',   '证件扫描件/照片', 0, 0, 0, ''],
];
foreach ($fields as $f) {
    EntityService::saveField('certificate', $f[0], [
        'label' => $f[1], 'ftype' => $f[2], 'fd_desc' => $f[3], 'f_len' => $f[4],
        'is_unique' => $f[5], 'is_code' => $f[6], 'dict_key' => $f[7], 'enabled' => 1,
    ]);
}

/* 3. 字典：cert_type（证件类型 · 通用） */
$pdo->prepare('DELETE FROM dict_meta WHERE dict_key IN (?,?)')->execute(['cert_type', 'cert_status']);
$pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,scope,enabled,created_at,updated_at) VALUES (?,?,?,?,?,1,0,?,?,1,?,?)')
    ->execute(['cert_type', '证件类型', '', '', 0, 'user', 'global', $now, $now]);
$types = [
    ['biz_license', '营业执照', 1], ['prod_license', '生产许可证', 2], ['high_tech', '高新企业证书', 3],
];
foreach ($types as $t) {
    $pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,scope,enabled,created_at,updated_at) VALUES (?,?,?,?,?,1,0,?,?,1,?,?)')
        ->execute(['cert_type', '证件类型', $t[0], $t[1], $t[2], 'user', 'global', $now, $now]);
}
/* 4. 字典：cert_status（证件状态 · 通用） */
$pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,scope,enabled,created_at,updated_at) VALUES (?,?,?,?,?,1,0,?,?,1,?,?)')
    ->execute(['cert_status', '证件状态', '', '', 0, 'user', 'global', $now, $now]);
$statuses = [
    ['valid', '有效', 1], ['expiring', '即将到期', 2], ['expired', '已过期', 3],
];
foreach ($statuses as $s) {
    $pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,scope,enabled,created_at,updated_at) VALUES (?,?,?,?,?,1,0,?,?,1,?,?)')
        ->execute(['cert_status', '证件状态', $s[0], $s[1], $s[2], 'user', 'global', $now, $now]);
}

echo "✅ 实体 certificate + 10 字段 + 字典 cert_type(3项)/cert_status(3项) 已建" . PHP_EOL;
