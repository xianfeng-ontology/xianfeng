<?php
/* ═══════════════════════════════════════════════════════════
   /api/entities · 实体中心接口（实体/字段/子表/字典）
   GET  /api/entities?entity=xxx   实体列表 / 实体详情
   POST {action: save_entity|delete_entity|save_field|delete_field}
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/EntityService.php';

if ($path !== '/api/entities') { /* 非本路由，放行 */ } else {
$me = currentUser();
if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
$admin = in_array($me['role'] ?? '', ['admin'], true);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $entity = trim((string) ($_GET['entity'] ?? ''));
    if ($entity !== '') {
        json_out(['ok' => true, 'detail' => EntityService::entityDetail($entity)]);
    }
    json_out(['ok' => true, 'entities' => EntityService::listEntities()]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$admin) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($in['action'] ?? '');
    try {
        if ($action === 'save_entity') {
            $entity = trim((string) ($in['entity'] ?? ''));
            $name = trim((string) ($in['name'] ?? ''));
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $entity) || $name === '') { json_out(['ok' => false, 'error' => '实体名(英文小写)/中文名必填']); }
            EntityService::saveEntity($entity, $name, (string) ($in['desc'] ?? ''), (array) ($in['subs'] ?? []), (string) ($in['icon'] ?? '🗃️'));
            json_out(['ok' => true]);
        } elseif ($action === 'delete_entity') {
            $entity = trim((string) ($in['entity'] ?? ''));
            Database::pdo()->prepare('UPDATE entity_meta SET enabled=0, updated_at=datetime("now","localtime") WHERE entity=?')->execute([$entity]);
            json_out(['ok' => true]);
        } elseif ($action === 'save_field') {
            $entity = trim((string) ($in['entity'] ?? ''));
            $field = trim((string) ($in['field'] ?? ''));
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $field)) { json_out(['ok' => false, 'error' => '字段名须为英文标识符']); }
            EntityService::saveField($entity, $field, $in);
            json_out(['ok' => true]);
        } elseif ($action === 'delete_field') {
            EntityService::deleteField(trim((string) ($in['entity'] ?? '')), trim((string) ($in['field'] ?? '')));
            json_out(['ok' => true]);
        } else {
            json_out(['ok' => false, 'error' => '未知动作']);
        }
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
}
} /* /api/entities 路由块结束 */
