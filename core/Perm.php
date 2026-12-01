<?php
/**
 * 鲜锋工作台 · Perm 权限服务（三级权限：字段/页签/导航数据）
 * 原理：
 *   · perm_rules 通用规则表（obj_type=field/section/nav × obj_key × roles × mode）
 *   · 多角色匹配：用户任一角色命中 roles 列表即应用该规则（空 roles = 所有人）
 *   · mode：hidden 隐藏 / read 只读 / mask 掩码 / write 可写
 * 用法（form.php）：
 *   · Perm::fieldMode($entity, $field, $user) → 'write'|'read'|'mask'|'hidden'
 *   · Perm::sectionVisible($entity, $sectionKey, $user) → bool
 *   · Perm::navFilter($entity, $user) → 返回记录过滤闭包/条件
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Perm`（平台级治本）。 */
if (class_exists('Perm', false)) { return; }


class Perm
{
    private static ?array $_cache = null;
    /** 缓存 key：entity 维度（不同实体规则不同），按需构建 */
    private static array $_byEntity = [];

    /** 载入实体全部规则（进程内缓存，但每次调用重新校验——php-cgi 常驻，避免跨请求串缓存） */
    private static function rules(string $entity): array
    {
        // php-cgi 常驻进程：规则可能被别的请求改了，这里用"每次构建+缓存"折中——
        // 实际上直接每次查库最稳（SQLite 本地极快），不做进程级缓存
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM perm_rules WHERE entity=? AND enabled=1');
        $st->execute([$entity]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 用户是否命中角色列表（空=所有人） */
    private static function hit(array $u, string $roles): bool
    {
        $rs = array_map('trim', array_filter(explode(',', $roles)));
        if (!$rs) { return true; }
        $mine = (array) ($u['roles'] ?? [$u['role'] ?? '']);
        return (bool) array_intersect($mine, $rs);
    }

    /** 取实体某对象的第一条命中规则 */
    private static function rule(string $entity, string $type, string $key, array $u): ?array
    {
        foreach (self::rules($entity) as $r) {
            if ($r['obj_type'] === $type && $r['obj_key'] === $key && self::hit($u, (string) $r['roles'])) {
                return $r;
            }
        }
        return null;
    }

    /**
     * 字段权限模式（write/read/mask/hidden）
     * 规则叠加：后配置优先（表序）；无规则 → write
     */
    public static function fieldMode(string $entity, string $field, array $u): string
    {
        $r = self::rule($entity, 'field', $field, $u);
        return $r ? (string) $r['mode'] : 'write';
    }

    /** 页签是否可见 */
    public static function sectionVisible(string $entity, string $sectionKey, array $u): bool
    {
        $r = self::rule($entity, 'section', $sectionKey, $u);
        if (!$r) { return true; }
        return (string) $r['mode'] !== 'hidden';
    }

    /**
     * 导航数据过滤：返回 [字段, 值] 或 null（不过滤）
     * 规则 mode 存过滤表达式，如 "created_by:{user}" 或 "department:{user}"
     * 简化 v1：obj_key = 数据字段名，mode 存匹配值（{user}=当前用户名 / {role}=当前角色）
     * admin 永远不受 nav 限制（超管看全部）
     */
    public static function navFilter(string $entity, array $u): ?array
    {
        if (in_array('admin', (array) ($u['roles'] ?? [$u['role'] ?? '']), true)) {
            return null;
        }
        foreach (self::rules($entity) as $r) {
            if ($r['obj_type'] === 'nav' && self::hit($u, (string) $r['roles'])) {
                $val = (string) $r['mode'];
                $val = str_replace('{user}', (string) ($u['username'] ?? ''), $val);
                $val = str_replace('{role}', (string) ($u['role'] ?? ''), $val);
                return [(string) $r['obj_key'], $val];
            }
        }
        return null;
    }

    /** 清除缓存（配置变更后调用） */
    public static function flush(): void
    {
        self::$_cache = null;
    }
    /* ================= P0 研发系统四级权限（2026-08-20 老路拍板） ================= */
    /** 动作权限点（对标 plmsys project）：view/create/edit/comment/review/final/convert/archive/ai_assess
        数据源：perm_rules obj_type='action' obj_key=动作名，roles=有权限角色（空=所有人）
        admin 永远有全部动作权 */
    public static function can(string $entity, string $action, array $u): bool
    {
        if (in_array('admin', (array) ($u['roles'] ?? [$u['role'] ?? '']), true)) { return true; }
        $r = self::rule($entity, 'action', $action, $u);
        return $r ? (string) $r['mode'] !== 'deny' : true; /* 无规则默认允许，配置 deny 才禁 */
    }

    /** 动作强制（页面/接口入口调用，无权限直接抛错） */
    public static function enforce(string $entity, string $action, array $u): void
    {
        if (!self::can($entity, $action, $u)) {
            http_response_code(403);
            json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '无权限执行：' . $action]]);
            exit;
        }
    }

    /** 行权限范围（研发系统铁律 2026-08-20：只能看自己或下属创建的数据，超范围需定向授权）
        scope: SELF(默认=只看自己) / DEPT / DEPT_SUB / ALL(admin) / CUSTOM(定向授权)
        返回 [sqlWhere, params]；sqlWhere='' 表示不过滤（admin）
        规则：perm_rules obj_type='scope' obj_key='clue' mode='SELF|DEPT|...' */
    public static function scopeSql(string $entity, array $u): array
    {
        /* admin 超管看全部（研发铁律例外：管理员） */
        if (in_array('admin', (array) ($u['roles'] ?? [$u['role'] ?? '']), true)) { return ['', []]; }
        $uk = (string) ($u['username'] ?? '');
        /* 默认 SELF（研发保密铁律：只能看自己创建的） */
        $scope = 'SELF';
        $r = self::rule($entity, 'scope', $entity, $u);
        if ($r) { $scope = strtoupper((string) $r['mode']); }
        if ($scope === 'ALL') { return ['', []]; }
        /* 基线：创建者永远可见自己的数据 */
        $parts = ["created_by = ?"]; $params = [$uk];
        if ($scope === 'DEPT' || $scope === 'DEPT_SUB') {
            /* 本部门/本部门及下级：按部门主管→下属映射（简化：同 domain 角色可见） */
            $myDomain = self::userDomain($u);
            if ($myDomain !== '') {
                $parts[] = 'created_by IN (SELECT username FROM portal_users WHERE id IN (SELECT user_id FROM employees WHERE id IN (SELECT e2.id FROM employees e2 WHERE e2.domain = ?)))';
                $params[] = $myDomain;
            }
        } elseif ($scope === 'PROJECT') {
            /* 参与项目相关（线索转化项目成员可见）——简化：同部门 */
        }
        /* 定向授权：sys_data_grant 明确授权给当前用户的记录（超范围可见的唯一通道）
           🔒 D1 修（填无漏 2026-09-16）：**先查表在不在**（承 #424/#425 行为位）。
           实测：策元/鲜锋 **无 sys_data_grant 表**（仅智味有）⇒ 无条件引用该表会让 `/api/kb/list`
           等按数据域过滤的接口 **500**（真缺陷，实测 Fatal error: no such table）。
           口径：缺表 = 该引擎未启用"定向授权"通道 ⇒ **跳过该子句**（fail-closed：少一条"超范围可见"
           的加成，**不放宽**可见性）；不作 AUTO CREATE（不建"可能用到"的表，B.5）。 */
        static $__hasDataGrant = null;
        if ($__hasDataGrant === null) {
            try { $__hasDataGrant = (bool) Database::pdo()->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='sys_data_grant'")->fetchColumn(); }
            catch (Throwable $e) { $__hasDataGrant = false; }
        }
        if ($__hasDataGrant) {
            $parts[] = "id IN (SELECT record_id FROM sys_data_grant WHERE grantee=? AND module=? AND (revoked_at IS NULL OR revoked_at='') AND (expires_at IS NULL OR expires_at='' OR expires_at > datetime('now')))";
            array_push($params, $uk, $entity);
        }
        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /** 用户业务域（从角色/部门推断，简化：取 role 对应 domain） */
    private static function userDomain(array $u): string
    {
        try {
            $pdo = Database::pdo();
            $role = (string) ($u['role'] ?? '');
            $st = $pdo->prepare('SELECT domain FROM org_roles WHERE role_code=? LIMIT 1'); $st->execute([$role]);
            $d = $st->fetchColumn();
            return $d ? (string) $d : '';
        } catch (Throwable $e) { return ''; }
    }

    /** 字段掩码（P1：secLevel 阶梯掩码 + field_meta.mask，渲染时检查）
        value: 原始值；field: 字段定义（mask/sec_level）；mode: fieldMode 结果
        返回渲染值（mask 时按密级掩码） */
    public static function maskValue(string $value, array $field, string $mode = ''): string
    {
        if ($value === '' || $mode === 'hidden') { return $mode === 'hidden' ? '' : $value; }
        if ($mode === 'read') { return $value; }
        if ($mode === 'mask' || (int) ($field['mask'] ?? 0) === 1) {
            $len = mb_strlen($value);
            if ($len <= 4) { return str_repeat('*', $len); }
            return mb_substr($value, 0, 2) . str_repeat('*', max(3, $len - 4)) . mb_substr($value, -1);
        }
        return $value;
    }

}
