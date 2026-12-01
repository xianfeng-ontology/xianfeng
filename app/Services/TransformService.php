<?php
/**
 * 鲜锋 · TransformService（P2 语义沉淀：原生湖数据 + 映射字典 → 我方数据 → 批量入库）
 * 流程：读原生湖 payload → 按 confirmed 映射字典提取字段 → 转换预览 → 确认 → 调智味 batch-import
 * 映射字典复用：接过的系统越多，字典越厚，新数据转换越快（轨道自生长）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class TransformService`（平台级治本）。 */
if (class_exists('TransformService', false)) { return; }

require_once dirname(__DIR__, 2) . '/core/EnginePeer.php';


class TransformService
{
    /** 转换预览：某契约的某 endpoint 原生数据 → 我方字段行 */
    public static function preview(int $contractId, string $endpoint = ''): array
    {
        $row = IntegrationBrainService::find($contractId);
        if (!$row) {
            return ['ok' => false, 'error' => '契约不存在'];
        }
        $rawDb = (string) $row['raw_db'];
        if ($rawDb === '' || !is_file($rawDb)) {
            return ['ok' => false, 'error' => '原生湖不存在，请先运行适配器'];
        }
        // 映射字典（confirmed）：target_field → source 字段名（多对一时选"精确主字段"——不含 group/type/desc 的更可信）
        $dict = [];
        foreach (IntegrationBrainService::mappingDict() as $m) {
            if (($m['target_table'] ?? '') !== 'materials') {
                continue;
            }
            $tf = $m['target_field'];
            $src = (string) $m['source'];
            if (!isset($dict[$tf])) {
                $dict[$tf] = $src;
            } elseif (preg_match('/group|type|desc|text|name/i', $dict[$tf]) && !preg_match('/group|type|desc|text|name/i', $src)) {
                $dict[$tf] = $src; // 用更精确的字段替换（Product 优先于 ProductGroup）
            }
        }
        if (!$dict) {
            return ['ok' => false, 'error' => '映射字典为空——先对契约执行"🎯 契合指导"并确认映射'];
        }
        // 读原生湖 payload（取指定 endpoint 或最新一条）
        try {
            $pdo = new PDO('sqlite:' . $rawDb);
            $sql = 'SELECT endpoint, payload FROM raw_payload';
            $p = [];
            if ($endpoint !== '') {
                $sql .= ' WHERE endpoint = ? ORDER BY id DESC LIMIT 1';
                $p[] = $endpoint;
            } else {
                $sql .= ' ORDER BY id DESC LIMIT 1';
            }
            $st = $pdo->prepare($sql);
            $st->execute($p);
            $r = $st->fetch();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '原生湖读取失败：' . $e->getMessage()];
        }
        if (!$r) {
            return ['ok' => false, 'error' => '原生湖无数据'];
        }
        $payload = json_decode((string) $r['payload'], true);
        if (!is_array($payload)) {
            return ['ok' => false, 'error' => 'payload 不是 JSON'];
        }
        // 提取数组行：OData d.results / data / results / 直接数组
        $rows = $payload['d']['results'] ?? $payload['results'] ?? $payload['data'] ?? null;
        if (!is_array($rows)) {
            if (isset($payload['value']) && is_array($payload['value'])) {
                $rows = $payload['value'];
            } else {
                $rows = $payload;
            }
        }
        if (isset($rows[0]) && !is_array($rows[0])) {
            $rows = [$rows]; // 单对象
        }
        $rows = array_slice(array_values($rows), 0, 100);
        // 转换
        $transformed = [];
        foreach ($rows as $src) {
            if (!is_array($src)) {
                continue;
            }
            $out = [];
            foreach ($dict as $targetField => $srcField) {
                $out[$targetField] = self::pick($src, (string) $srcField);
            }
            if (trim((string) ($out['code'] ?? '')) !== '' || trim((string) ($out['name'] ?? '')) !== '') {
                $out['_src'] = array_slice($src, 0, 6);
                $transformed[] = $out;
            }
        }
        return ['ok' => true, 'endpoint' => $r['endpoint'], 'source_rows' => count($rows),
            'transformed' => array_slice($transformed, 0, 50), 'mapping_used' => $dict];
    }

    /** 确认入库：转换结果 → 智味批量建档（签名调用） */
    public static function apply(int $contractId, array $items): array
    {
        if (!$items) {
            return ['ok' => false, 'error' => '没有可入库的数据'];
        }
        $clean = [];
        foreach (array_slice($items, 0, 200) as $it) {
            $clean[] = [
                'code' => (string) ($it['code'] ?? ''), 'name' => (string) ($it['name'] ?? ''),
                'category' => (string) ($it['category'] ?? ''), 'unit' => (string) ($it['unit'] ?? ''),
                'spec' => (string) ($it['spec'] ?? ''), 'price' => (float) ($it['price'] ?? 0),
                'stock' => (float) ($it['stock'] ?? 0), 'origin_type' => (string) ($it['origin_type'] ?? ''),
            ];
        }
        $body = json_encode(['items' => $clean], JSON_UNESCAPED_UNICODE);
        $zhiweiImport = EnginePeer::url('zhiwei', '/api/v1/plm/materials/batch-import');
        if ($zhiweiImport === '') { return ['ok' => false, 'error' => '智味互访地址未配置']; }
        $ch = curl_init($zhiweiImport);
        $sigLines = [];
        foreach (EngineAuth::signHeaders('POST', '/api/v1/plm/materials/batch-import', $body) as $hk => $hv) {
            $sigLines[] = $hk . ': ' . $hv;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Accept: application/json'], $sigLines),
            CURLOPT_TIMEOUT        => 40,
        ]);
        $res = curl_exec($ch);
        $j = json_decode((string) $res, true);
        if (!is_array($j) || empty($j['ok'])) {
            return ['ok' => false, 'error' => '入库失败：' . mb_substr((string) $res, 0, 200)];
        }
        // 数据血缘：原生数据 → 智味物料（转换入库）
        foreach (array_slice($clean, 0, 50) as $it) {
            if (trim((string) ($it['code'] ?? '')) === '') {
                continue;
            }
            LineageService::add([
                'engine' => 'xianfeng', 'from_type' => 'raw', 'from_id' => 'contract_' . $contractId, 'from_name' => '原生湖契约#' . $contractId,
                'to_type' => 'material', 'to_id' => $it['code'], 'to_name' => $it['name'],
                'relation' => 'convert', 'operator' => currentUser()['username'] ?? 'system', 'detail' => '语义转换+人工确认入库',
            ]);
        }
        // 运行留痕
        $st = Database::pdo()->prepare('INSERT INTO integration_runs (contract_id, status, rows, endpoint, error) VALUES (?,?,?,?,?)');
        $st->execute([$contractId, 'ok', (int) $j['inserted'], 'transform->batch-import', '']);
        return ['ok' => true, 'inserted' => (int) $j['inserted'], 'skipped' => (int) ($j['skipped'] ?? 0)];
    }

    /** 从源行按路径取值（支持多级 a.b.c / 数组） */
    private static function pick(array $src, string $path): string
    {
        $v = $src;
        foreach (explode('.', trim($path, '.')) as $seg) {
            if (is_array($v) && array_key_exists($seg, $v)) {
                $v = $v[$seg];
            } else {
                return '';
            }
        }
        if (is_array($v)) {
            return '';
        }
        return (string) $v;
    }
}
