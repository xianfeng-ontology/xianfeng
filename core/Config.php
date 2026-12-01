<?php
/**
 * 鲜锋 · Config — 集中配置存储（sys_config 键值表）
 * 原则（老路 08-08）：一切皆可配置——代码不写死；AI 产物可人工调；卓越能力可配置化
 * 用法：Config::get('key', '默认值') —— 读配置（带内存缓存）
 *       Config::set('key', 'value') —— 保存配置（admin，写审计）
 *
 * 🔒 类存在守卫（2026-09-22 掘其用 · 修 P0）：
 *   背景：`index.php` 用**普通 `require`** 加载本文件；一旦有别的代码（如 `core/SessionGuard.php`）
 *   用 `require_once` **先行**加载过，随后那次普通 `require` 会**再次执行本文件**
 *   ⇒ `Fatal error: Cannot redeclare class Config`。
 *   修法：本文件改为**幂等加载**（已声明即直接返回），从此「require / require_once 混用」不再致命。
 *   ⚠️ 这是**兜底**；同时已把 `index.php` 的该行改为 `require_once`（治标 + 治本双保险）。
 */
if (class_exists('Config', false)) { return; }

class Config
{
    private static ?array $cache = null;

    /** 获取所有配置（按 key => [value, type, label, category, options, sort]）
     *
     * 🔒 空缓存防线（2026-09-22 掘其用 · 修 P0 教训）：
     *   背景：若本方法在 `Database`/`Config` 就绪**之前**被调用（如加载序写错），
     *   查询会读不到行 ⇒ 旧实现在此把 `$cache` 写成**空数组** ⇒ 之后
     *   `if (self::$cache === null)` 永不成立 ⇒ **整个请求内配置恒为空**
     *   （实测后果：配置中心从 10 组塌成 3 组）。
     *   现改为：**读到 0 行时不写缓存**（保持 null）⇒ 下次调用可重试；
     *   若表本身确实是 0 行，行为不变（每次重查，代价可忽略）。 */
    public static function all(): array
    {
        if (self::$cache === null) {
            $acc = [];
            $st = Database::pdo()->query('SELECT config_key, config_value, config_type, label, category, options, sort FROM sys_config ORDER BY sort, id');
            foreach ($st as $r) {
                $v = self::castValue($r['config_value'], $r['config_type']);
                $acc[$r['config_key']] = [
                    'value'    => $v,
                    'type'     => $r['config_type'],
                    'label'    => $r['label'],
                    'category' => $r['category'],
                    'options'  => $r['options'],
                    'sort'     => (int) $r['sort'],
                ];
            }
            if ($acc !== []) { self::$cache = $acc; }   /* 只有真读到行才落缓存（空结果不缓存·可重试） */
            return $acc;
        }
        return self::$cache;
    }

    /** 读单项 */
    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        return $all[$key]['value'] ?? $default;
    }

    /** 保存（仅 admin） */
    public static function set(string $key, mixed $value, string $updatedBy = ''): bool
    {
        $pdo = Database::pdo();
        $str = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        $pdo->prepare('UPDATE sys_config SET config_value = ?, updated_at = ?, updated_by = ? WHERE config_key = ?')
            ->execute([$str, date('Y-m-d H:i:s'), $updatedBy, $key]);
        if ($pdo->query('SELECT changes()')->fetchColumn() == 0) {
            $pdo->prepare('INSERT INTO sys_config (config_key, config_value, config_type, label, category, sort, updated_at, updated_by) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$key, $str, 'string', '', 'general', 99, date('Y-m-d H:i:s'), $updatedBy]);
        }
        self::$cache = null; // 清缓存
        return true;
    }

    private static function castValue(string $raw, string $type): mixed
    {
        return match ($type) {
            'bool'   => $raw === 'true' || $raw === '1',
            'int'    => (int) $raw,
            'json'   => json_decode($raw, true) ?? $raw,
            default  => $raw,
        };
    }
}
