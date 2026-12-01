<?php
/**
 * 鲜锋 · ExternalInboxService（发布 API：外部系统写草稿 → 人工确认 → 转业务）
 * 铁律落地：外部数据不直接进业务库——先进草稿池（received），人工确认（confirmed）后才转业务
 * 配合转换管道：confirmed 草稿可走 TransformService 语义转换入库
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ExternalInboxService`（平台级治本）。 */
if (class_exists('ExternalInboxService', false)) { return; }


class ExternalInboxService
{
    /** 接收外部草稿（引擎签名 / admin 调用） */
    public static function receive(array $data): array
    {
        $source = trim((string) ($data['source_system'] ?? ''));
        $module = trim((string) ($data['target_module'] ?? 'materials'));
        $payload = $data['payload'] ?? null;
        if ($source === '') {
            return ['ok' => false, 'error' => 'source_system 必填'];
        }
        if (!is_array($payload) && !is_scalar($payload)) {
            return ['ok' => false, 'error' => 'payload 必须是 JSON 数据'];
        }
        $summary = trim((string) ($data['summary'] ?? ''));
        if ($summary === '') {
            // 自动摘要：取 payload 前几个字段值
            $flat = [];
            foreach (array_slice((array) $payload, 0, 4) as $k => $v) {
                $flat[] = $k . '=' . (is_scalar($v) ? $v : '');
            }
            $summary = implode(' ', $flat);
        }
        $st = Database::pdo()->prepare('INSERT INTO external_inbox (source_system, target_module, payload, summary, status) VALUES (?,?,?,?,?)');
        $st->execute([$source, $module, json_encode($payload, JSON_UNESCAPED_UNICODE), mb_substr($summary, 0, 200), 'received']);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId(), 'status' => 'received', 'note' => '草稿已入池，等待人工确认'];
    }

    /** 待确认草稿列表 */
    public static function list(string $status = 'received'): array
    {
        $st = Database::pdo()->prepare('SELECT id, source_system, target_module, summary, status, confirmed_by, created_at FROM external_inbox WHERE status = ? ORDER BY id DESC LIMIT 50');
        $st->execute([$status]);
        return $st->fetchAll();
    }

    /** 草稿详情 */
    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM external_inbox WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** 人工确认 → 转业务（confirmed；v1：确认后状态流转，可由转换管道消费） */
    public static function confirm(int $id): array
    {
        $row = self::find($id);
        if (!$row || $row['status'] !== 'received') {
            return ['ok' => false, 'error' => '草稿不存在或已处理'];
        }
        $st = Database::pdo()->prepare("UPDATE external_inbox SET status = 'confirmed', confirmed_by = ?, confirmed_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([currentUser()['username'] ?? 'system', $id]);
        return ['ok' => true, 'message' => '已确认，草稿转入业务队列', 'payload' => json_decode($row['payload'], true)];
    }

    /** 驳回 */
    public static function reject(int $id, string $note = ''): array
    {
        $row = self::find($id);
        if (!$row || $row['status'] !== 'received') {
            return ['ok' => false, 'error' => '草稿不存在或已处理'];
        }
        $st = Database::pdo()->prepare("UPDATE external_inbox SET status = 'rejected', note = ?, confirmed_by = ? WHERE id = ?");
        $st->execute([mb_substr($note, 0, 200), currentUser()['username'] ?? 'system', $id]);
        return ['ok' => true, 'message' => '已驳回'];
    }
}
