<?php
/* ═══════════════════════════════════════════════════════════
   EntityService · 实体中心统一服务（2026-08-12 老路：先把底层搭好）
   实体（entity_meta）+ 字段（field_meta）+ 子表 + 字典（dict_meta）
   唯一约束校验 / 编码字段生成（应用层）
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class EntityService`（平台级治本）。 */
if (class_exists('EntityService', false)) { return; }


class EntityService
{
    /** 实体列表（含字段数/子表数） */
    public static function listEntities(): array
    {
        $pdo = Database::pdo();
        $ents = [];
        foreach ($pdo->query('SELECT * FROM entity_meta ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM field_meta WHERE entity=? AND enabled=1');
            $st->execute([$e['entity']]);
            $subs = json_decode((string) ($e['sub_tables'] ?? '[]'), true) ?: [];
            $ents[] = [
                'entity' => $e['entity'], 'name' => $e['name'], 'desc' => (string) ($e['desc_text'] ?? ''),
                'icon' => (string) ($e['icon'] ?? '🗃️'),
                'fields' => (int) $st->fetchColumn(), 'subs' => $subs, 'enabled' => (int) ($e['enabled'] ?? 1),
                'created_at' => (string) ($e['created_at'] ?? ''),
            ];
        }
        // 补充：有字段但未注册 entity_meta 的实体（老数据兜底）
        foreach ($pdo->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $exists = false;
            foreach ($ents as $en) { if ($en['entity'] === $f['entity']) { $exists = true; break; } }
            if (!$exists) {
                $ents[] = ['entity' => $f['entity'], 'name' => $f['entity'], 'desc' => '（未注册实体，来自字段数据）',
                    'fields' => (int) $f['c'], 'subs' => [], 'enabled' => 1, 'created_at' => ''];
            }
        }
        usort($ents, fn($a, $b) => strcmp($a['entity'], $b['entity']));
        return $ents;
    }

    /** 实体详情：实体 + 字段列表 + 子表实体 */
    public static function entityDetail(string $entity): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM entity_meta WHERE entity=?');
        $st->execute([$entity]);
        $e = $st->fetch(PDO::FETCH_ASSOC) ?: ['entity' => $entity, 'name' => $entity, 'desc_text' => '', 'sub_tables' => '[]'];
        $stF = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? ORDER BY sort, id');
        $stF->execute([$entity]);
        $subs = [];
        foreach (json_decode((string) ($e['sub_tables'] ?? '[]'), true) ?: [] as $sn) {
            $stS = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? ORDER BY sort, id');
            $stS->execute([$sn]);
            $subs[] = ['entity' => $sn, 'fields' => $stS->fetchAll(PDO::FETCH_ASSOC)];
        }
        return [
            'entity' => $e['entity'], 'name' => (string) ($e['name'] ?? $entity), 'desc' => (string) ($e['desc_text'] ?? ''),
            'icon' => (string) ($e['icon'] ?? '🗃️'),
            'fields' => $stF->fetchAll(PDO::FETCH_ASSOC), 'subs' => $subs,
        ];
    }

    /** 保存实体（entity_meta UPSERT） */
    public static function saveEntity(string $entity, string $name, string $desc = '', array $subs = [], string $icon = '🗃️'): void
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $subJson = json_encode(array_values(array_unique(array_filter($subs))), JSON_UNESCAPED_UNICODE);
        $st = $pdo->prepare('SELECT id FROM entity_meta WHERE entity=?');
        $st->execute([$entity]);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE entity_meta SET name=?, desc_text=?, sub_tables=?, icon=?, updated_at=? WHERE entity=?')
                ->execute([$name, $desc, $subJson, $icon, $now, $entity]);
        } else {
            $pdo->prepare('INSERT INTO entity_meta (entity, name, desc_text, sub_tables, icon, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,?,1,?,?,?)')
                ->execute([$entity, $name, $desc, $subJson, $icon, (string) ($_SESSION['user'] ?? 'admin'), $now, $now]);
        }
    }

    /** 保存字段（field_meta UPSERT：含实体字段完整属性） */
    public static function saveField(string $entity, string $field, array $p): void
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $label = (string) ($p['label'] ?? $field);
        $ftype = (string) ($p['ftype'] ?? 'text');
        $st = $pdo->prepare('SELECT id FROM field_meta WHERE entity=? AND field=?');
        $st->execute([$entity, $field]);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE field_meta SET label=?, ftype=?, dict_key=?, fd_desc=?, f_len=?, is_unique=?, is_code=?, required=?, mask=?, sort=?, enabled=?, updated_at=? WHERE entity=? AND field=?')
                ->execute([$label, $ftype, (string) ($p['dict_key'] ?? ''), (string) ($p['fd_desc'] ?? ''), max(0, (int) ($p['f_len'] ?? 0)),
                    !empty($p['is_unique']) ? 1 : 0, !empty($p['is_code']) ? 1 : 0, !empty($p['required']) ? 1 : 0,
                    !empty($p['mask']) ? 1 : 0, max(0, (int) ($p['sort'] ?? 0)), !empty($p['enabled']) ? 1 : 1, $now, $entity, $field]);
        } else {
            $pdo->prepare('INSERT INTO field_meta (entity, field, label, ftype, dict_key, fd_desc, f_len, is_unique, is_code, required, mask, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$entity, $field, $label, $ftype, (string) ($p['dict_key'] ?? ''), (string) ($p['fd_desc'] ?? ''), max(0, (int) ($p['f_len'] ?? 0)),
                    !empty($p['is_unique']) ? 1 : 0, !empty($p['is_code']) ? 1 : 0, !empty($p['required']) ? 1 : 0,
                    !empty($p['mask']) ? 1 : 0, max(0, (int) ($p['sort'] ?? 0)), !empty($p['enabled']) ? 1 : 1, $now, $now]);
        }
    }

    /** 删除字段 */
    public static function deleteField(string $entity, string $field): void
    {
        Database::pdo()->prepare('UPDATE field_meta SET enabled=0, updated_at=datetime("now","localtime") WHERE entity=? AND field=?')->execute([$entity, $field]);
    }

    /** 唯一约束校验（保存数据前）：同实体同字段同值 → 重复返回 false */
    public static function uniqueValidate(string $entity, string $field, string $value, int $excludeId = 0): bool
    {
        if ($value === '') { return true; }
        $st = Database::pdo()->prepare("SELECT id FROM generic_records WHERE entity=? AND json_extract(data_json, '$." . $field . "')=? AND id<>?");
        $st->execute([$entity, $value, $excludeId]);
        return !$st->fetchColumn();
    }

    /** 编码字段生成：取实体 is_code 字段，{前缀}{YYYYMMDD}{6位流水}（MAX 数字流水防重复，满号进位） */
    public static function codeGen(string $entity): string
    {
        $st = Database::pdo()->prepare("SELECT field FROM field_meta WHERE entity=? AND is_code=1 AND enabled=1 LIMIT 1");
        $st->execute([$entity]);
        $field = $st->fetchColumn();
        if (!$field) { return ''; }
        $prefix = strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', $entity), 0, 6));
        $ymd = date('Ymd');
        $base = $prefix . $ymd;
        $len = strlen($base);
        // 数字流水 MAX（CAST 转整数，避免字符串排序与脏数据干扰；substr 截取流水段）
        $st2 = Database::pdo()->prepare("SELECT MAX(CAST(substr(json_extract(data_json, '$." . $field . "'), ?) AS INTEGER)) FROM generic_records WHERE entity=? AND json_extract(data_json, '$." . $field . "') LIKE ?");
        $st2->execute([$len + 1, $entity, $base . '%']);
        $maxSeq = (int) $st2->fetchColumn();
        $seq = $maxSeq + 1;
        $digits = 6;
        if ($seq > 999999) { $digits = 7; } // 满号进位
        return $base . str_pad((string) $seq, $digits, '0', STR_PAD_LEFT);
    }

    /** 字典列表（薄封装） */
    public static function listDicts(): array
    {
        return Database::pdo()->query('SELECT * FROM dict_meta ORDER BY dict_key, weight DESC, sort, id')->fetchAll(PDO::FETCH_ASSOC);
    }
}
