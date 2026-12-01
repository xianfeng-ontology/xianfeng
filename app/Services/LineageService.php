<?php
/**
 * 鲜锋 · LineageService（数据血缘：谁→改了什么→影响了什么，跨平台溯源）
 * 引擎关键动作（发布/版本/入库/回写/转换）→ 记血缘 → portal 统一图谱
 * 上游 = 谁产生了我（from→me）；下游 = 我影响了谁（me→to）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LineageService`（平台级治本）。 */
if (class_exists('LineageService', false)) { return; }


class LineageService
{
    /** 记血缘（引擎签名调用 / 登录用户调用） */
    public static function add(array $data): array
    {
        $fromType = trim((string) ($data['from_type'] ?? ''));
        $fromId = trim((string) ($data['from_id'] ?? ''));
        $toType = trim((string) ($data['to_type'] ?? ''));
        $toId = trim((string) ($data['to_id'] ?? ''));
        $relation = trim((string) ($data['relation'] ?? 'sync'));
        if ($fromType === '' || $fromId === '' || $toType === '' || $toId === '') {
            return ['ok' => false, 'error' => 'from/to 对象必填'];
        }
        $engine = in_array($data['engine'] ?? '', ['zhiwei', 'ceyuan', 'xianfeng'], true) ? $data['engine'] : 'zhiwei';
        $st = Database::pdo()->prepare('INSERT INTO data_lineage (engine, from_type, from_id, from_name, to_type, to_id, to_name, relation, operator, detail) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $engine, $fromType, $fromId, mb_substr((string) ($data['from_name'] ?? ''), 0, 120),
            $toType, $toId, mb_substr((string) ($data['to_name'] ?? ''), 0, 120),
            $relation, mb_substr((string) ($data['operator'] ?? 'system'), 0, 40), mb_substr((string) ($data['detail'] ?? ''), 0, 500),
        ]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** 查血缘：上游（谁产生我）+ 下游（我影响谁） */
    public static function query(string $type, string $id): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM data_lineage WHERE to_type = ? AND to_id = ? ORDER BY id DESC LIMIT 50");
        $st->execute([$type, $id]);
        $upstream = $st->fetchAll();
        $st = $pdo->prepare("SELECT * FROM data_lineage WHERE from_type = ? AND from_id = ? ORDER BY id DESC LIMIT 50");
        $st->execute([$type, $id]);
        $downstream = $st->fetchAll();
        return ['ok' => true, 'object' => ['type' => $type, 'id' => $id], 'upstream' => $upstream, 'downstream' => $downstream];
    }

    /** 最近血缘（图谱页默认视图） */
    public static function recent(int $limit = 30): array
    {
        return Database::pdo()->query('SELECT * FROM data_lineage ORDER BY id DESC LIMIT ' . (int) $limit)->fetchAll();
    }
}
