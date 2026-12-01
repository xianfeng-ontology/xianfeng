<?php
/* ---------------- API ---------------- */
/* 🔒 密码最小长度：统一从 sys_config.password_min_length 读取（默认 6）
   ⚠️ 2026-09-22 掘其用修正：原为两处**互不一致的硬编码**（reset 用 4 / 自助改密用 6），
   而配置中心里 `password_min_length` 摆着却无人读 ⇒ "配置中心在撒谎"（违 B.10.2）。
   现统一读配置：**改一个配置值，全站密码策略即生效**。 */
if (!function_exists('userPwMinLen')) {
    function userPwMinLen(): int
    {
        $d = 6;
        try {
            require_once __DIR__ . '/../core/Config.php';
            if (!class_exists('Config')) { return $d; }
            $v = (int) (Config::get('password_min_length', $d) ?? $d);
            return $v > 0 ? $v : $d;          /* 非法/0/负 ⇒ 回退默认，绝不放行过短口令 */
        } catch (Throwable $e) {
            return $d;                         /* 读不到 ⇒ 用默认（安全兜底） */
        }
    }
}
/* 用户清单（动作分派选人；?all=1 返回完整字段给用户管理） */
if ($path === '/api/users' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    if (($_GET['all'] ?? '') === '1' && !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $st = ($_GET['all'] ?? '') === '1'
        ? db()->query('SELECT id, username, role, display AS display_name, status, leave_until, totp_enabled FROM portal_users ORDER BY id')
        : db()->query('SELECT username, display AS display_name FROM portal_users ORDER BY id');
    $users = $st->fetchAll();
    // 附角色列表 + 全部角色定义 + 组织 + 任职（all=1 时）· 2026-09-22 掘其用 扩容
    if (($_GET['all'] ?? '') === '1') {
        foreach ($users as &$u) {
            $ur = db()->prepare('SELECT r.code, r.name, r.description FROM user_roles ur JOIN sys_roles r ON r.id=ur.role_id WHERE ur.user_id=? ORDER BY r.sort');
            $ur->execute([(int) $u['id']]);
            $u['roles'] = $ur->fetchAll(PDO::FETCH_ASSOC);
            /* 任职（组织 + 岗位 + 主职）—— 直接对应 user_orgs，喂 FlowEngine 审批人解析 */
            $up = db()->prepare('SELECT uo.id, uo.org_id, uo.role_id, uo.is_primary, o.name AS org_name, r.role_name, r.role_code, r.domain
                                 FROM user_orgs uo LEFT JOIN orgs o ON o.id=uo.org_id LEFT JOIN org_roles r ON r.id=uo.role_id
                                 WHERE uo.user_id=? ORDER BY uo.is_primary DESC, uo.id');
            $up->execute([(int) $u['id']]);
            $u['posts'] = $up->fetchAll(PDO::FETCH_ASSOC);
            /* 📇 员工档案（工号/手机号）· 2026-09-22 掘其用 · 老路路线 A
               ── 口径：`portal_users` = 登录账号（母本）｜`employees` = 人事档案（母本）—— **零 DDL·不双写同义字段**。
               ── 用途：**工号 = 与 ERP 等系统集成的稳定键**；**手机号 = 企业微信扫码验证的身份凭据**。 */
            $ep = db()->prepare('SELECT id, emp_no, phone, email, id_card, wechat, hire_date, status FROM employees WHERE user_id=? ORDER BY id LIMIT 1');
            $ep->execute([(int) $u['id']]);
            $emp = $ep->fetch(PDO::FETCH_ASSOC);
            $u['has_emp'] = $emp ? 1 : 0;
            $u['emp_id']  = $emp ? (int) $emp['id'] : 0;
            $u['emp_no']  = $emp ? (string) $emp['emp_no'] : '';
            $u['phone']   = $emp ? (string) $emp['phone'] : '';
            $u['email']   = $emp ? (string) $emp['email'] : '';
            $u['wechat']  = $emp ? (string) $emp['wechat'] : '';
        }
        unset($u);
        $roles = db()->query('SELECT * FROM sys_roles ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC);
        $orgs  = db()->query('SELECT id, name, parent_id FROM orgs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $orgRoles = db()->query('SELECT id, org_id, role_code, role_name, domain FROM org_roles ORDER BY org_id, sort')->fetchAll(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'users' => $users, 'roles' => $roles, 'orgs' => $orgs, 'org_roles' => $orgRoles]);
    }
    json_out(['ok' => true, 'users' => $users]);
}
/* 用户管理（admin）：新增 / 改角色 / 重置密码 / 删除 */
if ($path === '/api/users' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $action = (string) ($_POST['action'] ?? '');
    $uid = (int) ($_POST['id'] ?? 0);
    $username = trim((string) ($_POST['username'] ?? ''));
    $display = trim((string) ($_POST['display'] ?? ''));
    $role = (string) ($_POST['role'] ?? 'user');
    $password = (string) ($_POST['password'] ?? '');
    if (!preg_match('#^[a-zA-Z0-9_]{2,24}$#', $username) && ($action === 'create' || $action === 'update')) {
        json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '用户名须 2-24 位字母数字下划线']]);
    }
    /* 🎯 角色白名单改为**读库校验**（2026-09-22 掘其用 · P0-2）
       ── 旧实现：`in_array($role, ['admin','user','viewer'])` 硬编码 3 个
          ⇒ 而 sys_roles 有 **15 个角色**（purchase/quality/sales/reporter/rd_admin…）
          ⇒ 选这些角色会被误拒「角色不合法」（老路报的"角色显示异常"根因之一）。
       ── 新实现：校验 sys_roles.code 是否存在 ⇒ **新增角色 = 数据动作**（符 B.10.2 一切皆可配置）。 */
    if (($action === 'create' || $action === 'update') && $role !== '') {
        $chk = db()->prepare('SELECT COUNT(*) FROM sys_roles WHERE code=?');
        $chk->execute([$role]);
        if ((int) $chk->fetchColumn() === 0) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '角色不合法：' . $role . '（可选范围见 sys_roles）']]);
        }
    }
    if ($action === 'create') {
        $st = db()->prepare('SELECT count(*) FROM portal_users WHERE username = ?');
        $st->execute([$username]);
        if ((int) $st->fetchColumn() > 0) {
            json_out(['ok' => false, 'error' => ['code' => 'DUP', 'message' => '用户名已存在']]);
        }
        /* 🔑 默认密码 = 手机号后 8 位（老路 2026-09-22 口径）
           ── 规则：密码框**留空**时，若手机号有效 ⇒ 自动取【后 8 位】作为初始密码；
                   手机号也空 ⇒ 报错提示；密码框**手动填写** ⇒ 以手填为准（可覆盖默认）。
           ── 便于新员工入职：只录手机号即可开通账号，密码记忆成本低（后 8 位）。 */
        $phoneInit = trim((string) ($_POST['phone'] ?? ''));
        $pwAuto = false;
        if ($password === '') {
            if ($phoneInit !== '' && preg_match('/^1[3-9]\d{9}$/', $phoneInit)) {
                $password = substr($phoneInit, -8);
                $pwAuto = true;
            } else {
                json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '密码留空时需填写有效手机号（默认密码取手机号后 8 位）']]);
            }
        }
        $minLen = userPwMinLen();
        if (mb_strlen($password) < $minLen) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '初始密码至少 ' . $minLen . ' 位' . ($pwAuto ? '（手机号后 8 位为 ' . mb_strlen($password) . ' 位）' : '')]]);
        }
        /* 手机号若填写则校验格式（create 场景） */
        if ($phoneInit !== '' && !preg_match('/^1[3-9]\d{9}$/', $phoneInit)) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '手机号格式不正确（应为 11 位，1 开头）']]);
        }
        /* 单/多角色归一（P0-3）：`portal_users.role` = 兼容用主角色；`user_roles` = 权威多角色。
           两者**同时写**，避免此前"两套各写各的 ⇒ 显示不一致"。 */
        db()->prepare('INSERT INTO portal_users (username, password, role, display) VALUES (?,?,?,?)')
            ->execute([$username, md5($password), $role, $display !== '' ? $display : $username]);
        $newId = (int) db()->lastInsertId();
        if ($role !== '' && $newId > 0) {
            $rid = db()->prepare('SELECT id FROM sys_roles WHERE code=?');
            $rid->execute([$role]);
            $roleId = (int) ($rid->fetchColumn() ?: 0);
            if ($roleId > 0) {
                db()->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?,?)')->execute([$newId, $roleId]);
            }
        }
        /* 📇 新建用户时**同步建员工档案**（工号 + 手机号）—— 使"新建即完整"，避免"有人无档案"。
           ── 零 DDL：写既有的 employees（人事档案母本）。工号留空则沿用 emps.php 同款自动生成。 */
        $empNoInit = trim((string) ($_POST['emp_no'] ?? ''));
        if ($newId > 0 && ($phoneInit !== '' || $empNoInit !== '')) {
            if ($empNoInit !== '') {
                $chk = db()->prepare('SELECT COUNT(*) FROM employees WHERE emp_no=?');
                $chk->execute([$empNoInit]);
                if ((int) $chk->fetchColumn() > 0) {
                    json_out(['ok' => false, 'error' => ['code' => 'DUP', 'message' => '工号已存在：' . $empNoInit . '（用户已创建，请另行补录工号）']]);
                }
            } else {
                $year = date('Y');
                $seq = db()->prepare("SELECT COALESCE(MAX(CAST(SUBSTR(emp_no, 5) AS INTEGER)), 0) FROM employees WHERE emp_no LIKE ?");
                $seq->execute([$year . '%']);
                $empNoInit = $year . str_pad((string) ((int) $seq->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
            }
            $now2 = date('Y-m-d H:i:s');
            db()->prepare('INSERT INTO employees (emp_no, name, user_id, gender, phone, email, hire_date, status, remark, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$empNoInit, $display !== '' ? $display : $username, $newId, '', $phoneInit, '', date('Y-m-d'), 'active', '', 'user-management', $now2, $now2]);
        }
        /* 🔒 审计留痕（老路纪律：敏感操作一定要留痕）—— 密码来源与手机号脱敏入痕 */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('create', 'portal_users', $newId,
                '创建用户「' . $username . '」（主角色 ' . $role . '·初始密码' . ($pwAuto ? '自动取手机号后 8 位' : '手动指定')
                . ($phoneInit !== '' ? '·手机 ' . substr($phoneInit, 0, 3) . '****' . substr($phoneInit, -4) : '')
                . ($empNoInit !== '' ? '·工号 ' . $empNoInit : '') . '）',
                ['module' => 'users', 'sensitivity' => 'critical']);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => "用户 {$username} 已创建"]);
    }
    if ($action === 'update' && $uid > 0) {
        $stOld = db()->prepare('SELECT username, role, display FROM portal_users WHERE id=?');
        $stOld->execute([$uid]);
        $old = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
        db()->prepare('UPDATE portal_users SET role = ?, display = ? WHERE id = ?')->execute([$role, $display, $uid]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'portal_users', $uid, '更新用户「' . (string) ($old['username'] ?? $uid) . '」为主角色 ' . $role,
                ['module' => 'users', 'old_value' => json_encode($old, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '已更新']);
    }
    /* 📇 员工档案：工号 + 手机号（2026-09-22 掘其用 · 老路路线 A）
       ── 口径：**零 DDL** —— 不往 portal_users 加列；工号/手机号落在既有的 `employees`（人事档案母本）。
       ── 用途：**工号 = 与 ERP 等系统集成的稳定键**；**手机号 = 企业微信扫码验证的身份凭据**。
       ── 无档案时**自动补建**（解决"有人无档案"）；工号留空时**沿用 emps.php 既有规则自动生成**。 */
    if ($action === 'save_emp') {
        $empNo = trim((string) ($_POST['emp_no'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        /* 手机号格式校验（中国手机号；空=允许暂缺，但会提示） */
        if ($phone !== '' && !preg_match('/^1[3-9]\d{9}$/', $phone)) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '手机号格式不正确（应为 11 位，1 开头）']]);
        }
        $stU = db()->prepare('SELECT username, display FROM portal_users WHERE id=?');
        $stU->execute([$uid]);
        $uRow = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$uRow) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '用户不存在']]); }
        $uname = (string) $uRow['username'];

        $stE = db()->prepare('SELECT id, emp_no, phone, email FROM employees WHERE user_id=? ORDER BY id LIMIT 1');
        $stE->execute([$uid]);
        $emp = $stE->fetch(PDO::FETCH_ASSOC);

        /* 工号唯一性校验（排除自身）—— 与 emps.php 既有范式一致 */
        if ($empNo !== '') {
            if ($emp) {
                $chk = db()->prepare('SELECT COUNT(*) FROM employees WHERE emp_no=? AND id<>?');
                $chk->execute([$empNo, (int) $emp['id']]);
            } else {
                $chk = db()->prepare('SELECT COUNT(*) FROM employees WHERE emp_no=?');
                $chk->execute([$empNo]);
            }
            if ((int) $chk->fetchColumn() > 0) {
                json_out(['ok' => false, 'error' => ['code' => 'DUP', 'message' => '工号已存在：' . $empNo]]);
            }
        }
        $now = date('Y-m-d H:i:s');
        if ($emp) {
            /* 工号留空 ⇒ 保留原值（不误清） */
            $setNo = $empNo !== '' ? $empNo : (string) $emp['emp_no'];
            db()->prepare('UPDATE employees SET emp_no=?, phone=?, email=?, updated_at=? WHERE id=?')
                ->execute([$setNo, $phone, $email, $now, (int) $emp['id']]);
            $empId = (int) $emp['id'];
            $act = 'update';
        } else {
            /* 无档案 ⇒ 自动补建（工号留空则用 emps.php 同款规则：年度+4 位流水） */
            if ($empNo === '') {
                $year = date('Y');
                $seq = db()->prepare("SELECT COALESCE(MAX(CAST(SUBSTR(emp_no, 5) AS INTEGER)), 0) FROM employees WHERE emp_no LIKE ?");
                $seq->execute([$year . '%']);
                $next = (int) $seq->fetchColumn() + 1;
                $empNo = $year . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            }
            db()->prepare('INSERT INTO employees (emp_no, name, user_id, gender, phone, email, hire_date, status, remark, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$empNo, (string) $uRow['display'], $uid, '', $phone, $email, date('Y-m-d'), 'active', '', 'user-management', $now, $now]);
            $empId = (int) db()->lastInsertId();
            $act = 'create';
        }
        /* 🔒 审计留痕（老路纪律：敏感操作一定要留痕）—— 工号/手机号影响 ERP 集成与企微验证身份 */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log($act, 'employees', $empId,
                '用户「' . $uname . '」员工档案：工号=' . $empNo . ' 手机=' . ($phone !== '' ? substr($phone, 0, 3) . '****' . substr($phone, -4) : '（空）'),
                ['module' => 'users', 'sensitivity' => 'critical']);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '已保存（工号 ' . $empNo . '）', 'emp_no' => $empNo]);
    }
    /* 🏢 任职管理（P1-2）：写 user_orgs —— 直接决定 FlowEngine 能否解析到审批人 */
    if ($action === 'add_post' && $uid > 0) {
        $orgId = (int) ($_POST['org_id'] ?? 0);
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $isPrim = (int) ($_POST['is_primary'] ?? 0) === 1 ? 1 : 0;
        if ($orgId <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '请选择组织']]); }
        if ($isPrim === 1) { db()->prepare('UPDATE user_orgs SET is_primary=0 WHERE user_id=?')->execute([$uid]); }
        db()->prepare('INSERT INTO user_orgs (user_id, org_id, role_id, is_primary, status, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $orgId, $roleId > 0 ? $roleId : null, $isPrim, 'active', date('Y-m-d H:i:s')]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('create', 'user_orgs', (int) db()->lastInsertId(), '为用户 #' . $uid . ' 添加任职（org=' . $orgId . ' role=' . $roleId . ($isPrim ? ' 主职' : '') . '）', ['module' => 'users']);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '任职已添加']);
    }
    if ($action === 'del_post') {
        $postId = (int) ($_POST['id'] ?? 0);
        if ($postId <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '缺少任职 id']]); }
        $stOld = db()->prepare('SELECT user_id, org_id, role_id FROM user_orgs WHERE id=?');
        $stOld->execute([$postId]);
        $oldPost = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
        db()->prepare('DELETE FROM user_orgs WHERE id=?')->execute([$postId]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('delete', 'user_orgs', $postId, '移除任职（user_id=' . (int) ($oldPost['user_id'] ?? 0) . ' org=' . (int) ($oldPost['org_id'] ?? 0) . '）',
                ['module' => 'users', 'old_value' => json_encode($oldPost, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '任职已移除']);
    }
    /* ⚙️ 状态管理（P1-3）：status / leave_until */
    if ($action === 'set_status' && $uid > 0) {
        $st = (string) ($_POST['status'] ?? 'active');
        if (!in_array($st, ['active', 'disabled', 'leave'], true)) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '状态不合法']]);
        }
        $lv = trim((string) ($_POST['leave_until'] ?? ''));
        $stOld = db()->prepare('SELECT username, status FROM portal_users WHERE id=?');
        $stOld->execute([$uid]);
        $old = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
        db()->prepare('UPDATE portal_users SET status = ?, leave_until = ? WHERE id = ?')->execute([$st, $lv, $uid]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'portal_users', $uid,
                '用户「' . (string) ($old['username'] ?? $uid) . '」状态 ' . (string) ($old['status'] ?? '-') . ' → ' . $st . ($lv !== '' ? '（日期 ' . $lv . '）' : ''),
                ['module' => 'users', 'sensitivity' => 'critical']);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '状态已更新']);
    }
    if ($action === 'reset' && $uid > 0) {
        $minLen = userPwMinLen();
        if (mb_strlen($password) < $minLen) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '新密码至少 ' . $minLen . ' 位']]);
        }
        db()->prepare('UPDATE portal_users SET password = ? WHERE id = ?')->execute([md5($password), $uid]);
        json_out(['ok' => true, 'message' => '密码已重置']);
    }
    if ($action === 'delete' && $uid > 0) {
        if ($uid === (int) $me['id']) {
            json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '不能删除自己']]);
        }
        /* 🔒 审计留痕（2026-09-22 掘其用 · 老路纪律「敏感操作一定要留痕」）：
           删用户属 portal_users（OpLogService 敏感清单 = critical ⇒ 同时写 event_log 触发告警）。
           删前先取被删对象信息（删后查不到），供审计追溯。 */
        $stOld = db()->prepare('SELECT username, role, display FROM portal_users WHERE id=?');
        $stOld->execute([$uid]);
        $oldUser = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
        db()->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$uid]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('delete', 'portal_users', $uid,
                '删除用户「' . (string) ($oldUser['username'] ?? ('#' . $uid)) . '」（角色 ' . (string) ($oldUser['role'] ?? '-') . '）',
                ['module' => 'users', 'old_value' => json_encode($oldUser, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) { /* 留痕失败不阻断业务（但 OpLogService 自身已 try/catch） */ }
        json_out(['ok' => true, 'message' => '用户已删除']);
    }
    /* 多角色分配：roles = 角色代码数组（JSON） */
    if ($action === 'set_roles' && $uid > 0) {
        $codes = (array) json_decode((string) ($_POST['roles'] ?? '[]'), true);
        $ids = [];
        $valid = db()->prepare('SELECT id FROM sys_roles WHERE code=?');
        foreach ($codes as $c) {
            $valid->execute([trim((string) $c)]);
            $rid = $valid->fetchColumn();
            if ($rid) { $ids[] = (int) $rid; }
        }
        $ids = array_values(array_unique($ids));
        $exists = db()->query('SELECT 1 FROM portal_users WHERE id=' . (int) $uid)->fetchColumn();
        if (!$exists) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '用户不存在']]); }
        db()->beginTransaction();
        db()->prepare('DELETE FROM user_roles WHERE user_id=?')->execute([$uid]);
        $ins = db()->prepare('INSERT OR IGNORE INTO user_roles (user_id,role_id) VALUES (?,?)');
        foreach ($ids as $rid) { $ins->execute([$uid, $rid]); }
        // 主角色（portal_users.role）跟随第一个角色，保持兼容
        if ($ids) {
            $rc = db()->prepare('SELECT code FROM sys_roles WHERE id=?'); $rc->execute([$ids[0]]);
            $first = (string) $rc->fetchColumn();
            if ($first !== '') { db()->prepare('UPDATE portal_users SET role=? WHERE id=?')->execute([$first, $uid]); }
        }
        db()->commit();
        /* 🔒 审计留痕（老路纪律：敏感操作一定要留痕）—— 角色变更直接影响权限，属 critical */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            $rc2 = db()->prepare('SELECT username FROM portal_users WHERE id=?');
            $rc2->execute([$uid]);
            OpLogService::log('perm', 'user_roles', $uid,
                '变更用户「' . (string) ($rc2->fetchColumn() ?: $uid) . '」角色为：' . (implode(',', array_map('strval', $codes)) ?: '（清空）'),
                ['module' => 'users', 'sensitivity' => 'critical']);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'message' => '角色已更新（' . count($ids) . ' 个）']);
    }
    json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '未知操作']]);
}
if ($path === '/api/apps') {
    $me = currentUser();
    if (!$me) {
        // 对齐全平台约定：未登录统一返回 NOAUTH（前端 boot() 仅识别 NOAUTH 才跳 /login）
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    $role = (string) ($me['role'] ?? '');
    /* 🛡 2026-09-24：portal_apps 的列在个别库可能缺失（如 domain）⇒ 先探测可用列，
       缺列时用常量 '' 占位，保证 SELECT 不报错、下游 `?? ` 兜底即可正常工作。 */
    $paCols = [];
    try { foreach (db()->query('PRAGMA table_info(portal_apps)') as $c) { $paCols[] = (string) $c['name']; } } catch (Throwable $e) { $paCols = []; }
    $pick = static function (string $col, string $fallback = "''") use ($paCols): string {
        return in_array($col, $paCols, true) ? $col : ($fallback . ' AS ' . $col);
    };
    $selApps = implode(', ', [
        $pick('code'), $pick('name'), $pick('icon'), $pick('url'), $pick('engine'),
        $pick('category'), $pick('hotkey'), $pick('roles'), $pick('sort', '0'), $pick('domain'),
    ]);
    $st = db()->query("SELECT $selApps FROM portal_apps ORDER BY " . (in_array('sort', $paCols, true) ? 'sort, id' : 'id'));
    $myRoles = (array) ($me['roles'] ?? [$role]);
    // 🫀 加载 app_defs 生命体征数据（认知工作台·生长轨道）
    $adMap = [];
    try { $adSt = db()->query('SELECT code,name,life_sign,use_count,domain,entity FROM app_defs WHERE enabled=1'); foreach ($adSt->fetchAll(PDO::FETCH_ASSOC) as $ad) { $adMap[$ad['code']] = $ad; } } catch (Throwable $e) {}
    $lifeOrder = ['hot' => 0, 'active' => 1, 'normal' => 2, 'new' => 3, 'settled' => 4];
    $apps = [];
    /* 🆕 APP 待办角标（2026-08-16 同步 portal · 老路：APP 有待办消息显示角标） */
    require_once __DIR__ . '/../core/FlowEngine.php';
    $flowTodo = null;
    foreach ($st->fetchAll() as $a) {
        $aRoles = array_map('trim', explode(',', (string) ($a['roles'] ?? '')));
        // 多角色匹配：任一角色命中 或 roles=*（所有人）
        if ((string) ($a['roles'] ?? '') === '*' || array_intersect($myRoles, $aRoles)) {
            // 引擎 URL 动态化：dev 走 10.2.16.x:8080/8443；生产沿用 entryHost
            $url = (string) ($a['url'] ?? '');
            $legacyUrls = [
                'zhiwei' => 'http://127.0.0.1:8082',
                'ceyuan' => 'http://127.0.0.1:8083',
                'zhushi' => 'http://127.0.0.1:8084',
            ];
            $proto = $isHttps ? 'https' : 'http';
            $engineUrlMap = [];
            foreach ($legacyUrls as $pk => $legacyUrl) {
                $p = $PLATFORMS[$pk];
                $host = $engineProfile === 'dev' ? $p['host'] : $entryHost;
                $port = $isHttps ? ((int) ($p['https_port'] ?? 0) ?: 8443) : ((int) ($p['http_port'] ?? 0) ?: 8080);
                $engineUrlMap[$legacyUrl] = $proto . '://' . $host . ':' . $port;
            }
            $url = str_replace(array_keys($engineUrlMap), array_values($engineUrlMap), $url);
            if (!$isHttps) { $url = str_replace('127.0.0.1', $entryHost, $url); }
            /* 角标计数（按 APP code）：待办/流程中心 = 我的流程待办（2026-08-27 编码治理 v2：2+2 码） */
            $todoCount = 0;
            if (($a['code'] ?? '') === 'BD01' || ($a['code'] ?? '') === 'BL01') {
                if ($flowTodo === null) { $flowTodo = count(FlowEngine::todoList((string) ($me['username'] ?? ''))); }
                $todoCount = $flowTodo;
            }
            /* 🛡 2026-09-24 掘其用 · 桌面加载失败修复：
               ── 根因：某些库（鲜锋/智味实际连的副本）的 portal_apps **缺 domain 列**，
                  `$a['domain']` 触发 PHP Warning ⇒ **Warning 文本泄漏进 JSON** ⇒ 前端 r.json() 解析失败
                  ⇒ boot() 失败 ⇒「桌面加载失败」+ **桌面 APP 全带不出来**。
               ── 修法：**所有列访问一律走 `??` 兜底**（列缺失/值为空都不再抛 Warning）。 */
            $apps[] = [
                'code' => (string) ($a['code'] ?? ''), 'name' => (string) ($a['name'] ?? ''), 'icon' => (string) ($a['icon'] ?? ''), 'url' => $url,
                'engine' => strpos($url, 'http') === 0 ? (string) ($a['engine'] ?? '') : '',
                'category' => (string) ($a['category'] ?? ''), 'hotkey' => (string) ($a['hotkey'] ?? ''),
                'roles' => in_array($role, ['admin'], true) ? (string) ($a['roles'] ?? '') : null,
                'life_sign' => (string) ($adMap[$a['code']]['life_sign'] ?? ''),
                'use_count' => (int) ($adMap[$a['code']]['use_count'] ?? 0),
                'todo_count' => $todoCount,
                'domain' => (string) (($a['domain'] ?? '') ?: ($adMap[$a['code']]['domain'] ?? '') ?: '系统'),
            ];
        }
    }
    // 🫀 智能排序：综合评分 = use_count×0.4 + recency×0.3 + 域权重×0.3
    $smartSort = function (array $a, array $b) use ($lifeOrder): int {
        $now = time();
        $score = function (array $app) use ($now): float {
            $last = strtotime((string) ($app['last_used_at'] ?? ''));
            $hours = $last ? max(0.1, ($now - $last) / 3600) : 999;
            $recency = min(1, 24 / $hours);
            return ($app['use_count'] ?? 0) * 0.4 + $recency * 0.3 + ($app['recommend_weight'] ?? 0) * 0.3;
        };
        $lsA = $lifeOrder[$a['life_sign'] ?? 'new'] ?? 99;
        $lsB = $lifeOrder[$b['life_sign'] ?? 'new'] ?? 99;
        return $lsA <=> $lsB ?: ($score($b) <=> $score($a));
    };
    usort($apps, $smartSort);
    json_out(['ok' => true, 'user' => $me, 'apps' => $apps, 'engines' => $ENGINES]);
}

/* 🫀 认知工作台 · 今日之我（首页智能预置） */
if ($path === '/api/desktop/brief') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    // ① 待你处理：ai_reminders 未读 + 待审批流程
    $pending = (int) $pdo->query("SELECT COUNT(*) FROM ai_reminders WHERE (to_user='*' OR to_user='" . ($me['username'] ?? '') . "') AND (is_read=0 OR is_read IS NULL) AND status='pending'")->fetchColumn();
    $flowPending = 0;
    try { $flowPending = (int) $pdo->query("SELECT COUNT(*) FROM flow_instances WHERE status NOT IN ('done','approved','rejected')")->fetchColumn(); } catch (Throwable $e) {}
    $todo = $pending + $flowPending;
    // ② 你可能要打开：最近使用 + 同域高频 APP
    $recent = $pdo->query("SELECT code,name,icon,life_sign FROM app_defs WHERE enabled=1 AND last_used_at IS NOT NULL ORDER BY last_used_at DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    $hotApps = $pdo->query("SELECT code,name,icon,life_sign FROM app_defs WHERE enabled=1 AND life_sign IN ('hot','active') AND use_count>0 ORDER BY use_count DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    // ③ 系统在学什么：细胞分裂建议摘要
    $cells = [];
    try { require_once __DIR__ . '/../core/RelationEngine.php'; $cells = RelationEngine::suggestCells(); } catch (Throwable $e) {}
    json_out(['ok' => true, 'today' => date('Y-m-d'), 'user' => $me['display'],
        'todo' => $todo, 'pending_count' => $pending, 'flow_pending' => $flowPending,
        'recent_apps' => $recent, 'hot_apps' => $hotApps,
        'learnings' => array_slice(array_filter($cells, fn($c) => ($c['priority'] ?? '') === 'high'), 0, 2),
        'cell_count' => count($cells)]);
}

if ($path === '/api/change-password' && $method === 'POST') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $old = (string) ($_POST['old'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    $minLen = userPwMinLen();
    if (mb_strlen($new) < $minLen) {
        json_out(['ok' => false, 'error' => ['code' => 'WEAK', 'message' => '新密码至少 ' . $minLen . ' 位']]);
    }
    $st = db()->prepare('SELECT password FROM portal_users WHERE id = ?');
    $st->execute([$me['id']]);
    if (!hash_equals((string) $st->fetchColumn(), md5($old))) {
        json_out(['ok' => false, 'error' => ['code' => 'OLD', 'message' => '原密码错误']]);
    }
    db()->prepare('UPDATE portal_users SET password = ? WHERE id = ?')->execute([md5($new), $me['id']]);
    json_out(['ok' => true, 'message' => '密码已更新']);
}
