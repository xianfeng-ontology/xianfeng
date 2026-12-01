<?php
if ($path === '/api/devcenter' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me) && !hasRole($me, 'developer') && !hasRole($me, 'reporter')) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅开发角色']]);
    }
    $pdo = Database::pdo();
    $domains = ['研发', '销售', '采购', '仓储', '生产', '质量', '财务', '人力', '系统','通用'];
    $fields = $pdo->query('SELECT f.* FROM field_meta f ORDER BY f.domain, f.entity, f.sort')->fetchAll(PDO::FETCH_ASSOC);
    $dicts = $pdo->query('SELECT * FROM dict_meta ORDER BY domain, dict_key, sort')->fetchAll(PDO::FETCH_ASSOC);
    $reports = $pdo->query('SELECT * FROM report_meta ORDER BY domain, name')->fetchAll(PDO::FETCH_ASSOC);
    $forms = $pdo->query('SELECT * FROM form_defs ORDER BY domain, name')->fetchAll(PDO::FETCH_ASSOC);
    json_out(['ok' => true, 'domains' => $domains, 'fields' => $fields, 'dicts' => $dicts, 'reports' => $reports, 'forms' => $forms]);
}
if ($path === '/api/devcenter/save' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = (string) ($d['type'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $domain = (string) ($d['domain'] ?? '');
    $appCode = strtoupper(substr((string) ($d['app_code'] ?? ''), 0, 2));
    $tabCode = substr((string) ($d['tab_code'] ?? ''), 0, 2);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($type === 'field') {
        $entity = trim((string) ($d['entity'] ?? '')); $field = trim((string) ($d['field'] ?? ''));
        $label = trim((string) ($d['label'] ?? ($d['name'] ?? '')));
        if ($entity === '' || $label === '') { json_out(['ok' => false, 'error' => '实体与显示名必填']); }
        if ($id > 0) {
            $pdo->prepare('UPDATE field_meta SET label=?,domain=?,app_code=?,tab_code=?,mask=?,updated_at=? WHERE id=?')->execute([$label, $domain, $appCode, $tabCode, (int) ($d['mask'] ?? 0), $now, $id]);
        } else {
            $pdo->prepare('INSERT INTO field_meta (entity,field,label,ftype,dict_key,required,mask,sort,enabled,domain,app_code,tab_code,created_at,updated_at) VALUES (?,?,?,?,?,0,?,0,1,?,?,?,?,?)')
                ->execute([$entity, $field, $label, (string) ($d['ftype'] ?? 'text'), '', (int) ($d['mask'] ?? 0), $domain, $appCode, $tabCode, $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($type === 'dict') {
        $dictKey = trim((string) ($d['dict_key'] ?? '')); $dictName = trim((string) ($d['dict_name'] ?? ($d['name'] ?? '')));
        if ($dictKey === '' || $dictName === '') { json_out(['ok' => false, 'error' => '字典键与名称必填']); }
        if ($id > 0) {
            $pdo->prepare('UPDATE dict_meta SET dict_name=?,domain=?,app_code=?,tab_code=?,updated_at=? WHERE id=?')->execute([$dictName, $domain, $appCode, $tabCode, $now, $id]);
        } else {
            $pdo->prepare('INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,enabled,domain,app_code,tab_code,created_at,updated_at) VALUES (?,?,?,?,0,0,0,?,1,?,?,?,?,?)')
                ->execute([$dictKey, $dictName, '', '', '', $domain, $appCode, $tabCode, $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($type === 'report') {
        $name = trim((string) ($d['name'] ?? '')); $entity = trim((string) ($d['entity'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '报表名必填']); }
        if ($id > 0) {
            $pdo->prepare('UPDATE report_meta SET domain=?,app_code=?,tab_code=?,updated_at=? WHERE id=?')->execute([$domain, $appCode, $tabCode, $now, $id]);
        } else {
            $pdo->prepare('INSERT INTO report_meta (name,entity,cols,group_by,agg,agg_field,chart,filters,enabled,domain,app_code,tab_code,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?,?,?,?,?)')
                ->execute([$name, $entity, '', '', '', '', '', '', $domain, $appCode, $tabCode, (string) ($me['username'] ?? ''), $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($type === 'form') {
        $name = trim((string) ($d['name'] ?? '')); $code = trim((string) ($d['code'] ?? '')); $entity = trim((string) ($d['entity'] ?? ''));
        if ($name === '' || $entity === '') { json_out(['ok' => false, 'error' => '表单名与实体必填']); }
        $code = $code !== '' ? $code : ('F' . date('ymdHis'));
        if ($id > 0) {
            $pdo->prepare('UPDATE form_defs SET domain=?,app_code=?,tab_code=?,updated_at=? WHERE id=?')->execute([$domain, $appCode, $tabCode, $now, $id]);
        } else {
            $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,enabled,domain,app_code,tab_code,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,1,?,?,?,?,?,?)')
                ->execute([$code, $name, $entity, '[]', '', '', $domain, $appCode, $tabCode, (string) ($me['username'] ?? ''), $now, $now]);
        }
        json_out(['ok' => true]);
    } else {
        json_out(['ok' => false, 'error' => '未知类型']);
    }
}
