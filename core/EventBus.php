<?php
/**
 * 平台基座 · 事件总线（EventBus）
 * 数据河流：publish 发事件 / subscribe 订事件 / consume 消费（惰性消费+幂等防重）
 * 意图流：intent=user 时走意图解析（复用 AskEngine 函数库）
 * 铁律：L1 感知智能=确定性规则，禁 AI 参与
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class EventBus`（平台级治本）。 */
if (class_exists('EventBus', false)) { return; }

class EventBus
{
    private static ?PDO $pdo = null;

    private static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = Database::pdo();
        }
        return self::$pdo;
    }

    /**
     * 发布事件（带 trace_id 操作链跟踪）
     * @param string $traceId 可选，为空自动生成
     */
    public static function publish(string $type, string $entity = '', int $eid = 0, array $payload = [], string $origin = 'system', string $intent = 'data', string $traceId = ''): string
    {
        $pdo = self::pdo();
        $tid = $traceId ?: ('tr_' . uniqid());
        $ctx = ($payload['app_code'] ?? '') ?: $entity;
        $dom = ($payload['domain'] ?? '');
        $pdo->prepare('INSERT INTO event_log (event_type,event_sub,entity,entity_id,origin,intent,payload,status,trace_id,context,domain) VALUES (?,?,?,?,?,?,?,\'pub\',?,?,?)')
            ->execute([$type, '', $entity, $eid, $origin, $intent, json_encode($payload, JSON_UNESCAPED_UNICODE), $tid, $ctx, $dom]);
        return $tid;
    }

    /**
     * 注册处理器（注册表模式，去硬编码 match）
     * @param callable $handler 处理器回调
     */
    public static function register(string $handlerName, callable $handler): void
    {
        self::$handlers[$handlerName] = $handler;
    }

    private static array $handlers = [];

    /**
     * 订阅事件（注册处理器）
     */
    public static function subscribe(string $type, string $handler, array $config = []): void
    {
        $pdo = self::pdo();
        $pdo->prepare('INSERT OR IGNORE INTO event_sub (event_type,handler,config_json) VALUES (?,?,?)')
            ->execute([$type, $handler, json_encode($config, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * 消费待处理事件（惰性消费，请求内处理，幂等防重）
     * @param int $limit 每批处理上限
     * @return int 消费数量
     */
    public static function consume(int $limit = 20): int
    {
        $pdo = self::pdo();
        // 取 pub 状态事件（最早的最先处理，FIFO）
        $events = $pdo->query("SELECT * FROM event_log WHERE status='pub' ORDER BY id ASC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $consumed = 0;

        foreach ($events as $ev) {
            $pdo->beginTransaction();
            try {
                $subs = $pdo->prepare('SELECT * FROM event_sub WHERE event_type=? AND enabled=1 ORDER BY priority DESC');
                $subs->execute([$ev['event_type']]);
                $matched = $subs->fetchAll(PDO::FETCH_ASSOC);

                $handled = false;
                foreach ($matched as $sub) {
                    $config = json_decode($sub['config_json'] ?? '[]', true) ?: [];
                    $result = self::dispatch($sub['handler'], $ev, $config);
                    if ($result) {
                        $pdo->prepare('UPDATE event_sub SET last_run=?, run_count=run_count+1 WHERE id=?')
                            ->execute([date('Y-m-d H:i:s'), $sub['id']]);
                        $handled = true;
                    }
                }
                // 标记已消费（幂等：同一条事件只处理一次）
                $pdo->prepare("UPDATE event_log SET status='done', consumed_at=? WHERE id=?")
                    ->execute([date('Y-m-d H:i:s'), $ev['id']]);
                $pdo->commit();
                $consumed++;
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log("EventBus consume error: event#{$ev['id']} {$ev['event_type']} - {$e->getMessage()}");
            }
        }
        return $consumed;
    }

    /**
     * 分发到处理器（当前为内置处理器，后续可扩展为类名加载）
     */
    private static function dispatch(string $handler, array $event, array $config): bool
    {
        $payload = json_decode($event['payload'] ?? '[]', true) ?: [];
        if (isset(self::$handlers[$handler])) {
            return (bool) call_user_func(self::$handlers[$handler], $event, $payload, $config);
        }
        return match ($handler) {
            'AppViewHandler'      => self::hAppView($event, $payload),
            'MetaWeightHandler'   => self::hMetaWeight($event, $payload),
            'NotifyHandler'       => self::hNotify($event, $payload),
            'IntegrationHandler'  => self::hIntegration($event, $payload),
            default               => false,
        };
    }

    /** 应用视图刷新 */
    private static function hAppView(array $ev, array $p): bool
    {
        if ($ev['entity'] === 'app_defs' && $ev['event_type'] === 'app.create') {
            // 新 APP 创建 → 同步到 meta_capability（已在业务逻辑中处理）
            return true;
        }
        return true;
    }

    /** 元层权重上浮（轨道自生长：使用即加权） */
    private static function hMetaWeight(array $ev, array $p): bool
    {
        $pdo = self::pdo();
        $entity = $ev['entity'];
        if ($entity) {
            $pdo->prepare('UPDATE meta_entity SET use_count=use_count+1, last_used=?, weight=1.0+(use_count*0.05) WHERE code=?')
                ->execute([date('Y-m-d H:i:s'), $entity]);
        }
        if (($p['app_code'] ?? '') !== '') {
            $pdo->prepare('UPDATE app_defs SET use_count=use_count+1, last_used_at=?, last_active_at=? WHERE code=?')
                ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $p['app_code']]);
            // 生命体征更新
            $pdo->prepare("UPDATE app_defs SET life_sign=CASE WHEN use_count>=100 THEN 'hot' WHEN use_count>=30 THEN 'active' WHEN use_count>=5 THEN 'normal' ELSE 'new' END WHERE code=?")
                ->execute([$p['app_code']]);
        }
        return true;
    }

    /** 通知处理 */
    private static function hNotify(array $ev, array $p): bool
    {
        $pdo = self::pdo();
        $subject = ($p['subject'] ?? '') ?: ($ev['event_type'] . ' @ ' . $ev['entity']);
        $pdo->prepare('INSERT INTO ai_reminders (to_user,subject,body,source,domain,action_type,target_url,from_user) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([
                $p['to_user'] ?? 'admin',
                $subject,
                json_encode($p, JSON_UNESCAPED_UNICODE),
                'event_bus',
                $p['domain'] ?? '',
                $ev['event_type'],
                $p['url'] ?? '',
                $ev['origin']
            ]);
        return true;
    }

    /** 集成/血缘同步 */
    private static function hIntegration(array $ev, array $p): bool
    {
        $pdo = self::pdo();
        $pdo->prepare('INSERT INTO data_lineage (engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $p['engine'] ?? 'zhiwei',
                $p['from_type'] ?? $ev['entity'],
                $p['from_id'] ?? (string) $ev['entity_id'],
                $p['from_name'] ?? '',
                $p['to_type'] ?? '',
                $p['to_id'] ?? '',
                $p['to_name'] ?? '',
                $ev['event_type'],
                $ev['origin'],
                json_encode($p, JSON_UNESCAPED_UNICODE),
            ]);
        return true;
    }

    /** 快捷方法：业务动作的一条龙（发布+消费，调用方一行搞定） */
    public static function fire(string $type, string $entity = '', int $eid = 0, array $payload = [], string $origin = 'system'): string
    {
        $tid = self::publish($type, $entity, $eid, $payload, $origin);
        self::consume(5);
        return $tid;
    }
}
