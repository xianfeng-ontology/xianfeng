<?php
/* ---------------- 员工中心 API（档案 + 多组织挂名 + 业务域角色） ---------------- */
if ($path === '/api/emps' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $pdo = Database::pdo();
    $emps = $pdo->query('SELECT e.*, u.username, u.display AS uname FROM employees e LEFT JOIN portal_users u ON u.id=e.user_id ORDER BY e.id')->fetchAll(PDO::FETCH_ASSOC);
    $posts = $pdo->query('SELECT uo.*, o.name AS org_name, r.role_name, r.role_code, r.domain, r.action FROM user_orgs uo
        LEFT JOIN orgs o ON o.id=uo.org_id LEFT JOIN org_roles r ON r.id=uo.role_id ORDER BY uo.user_id')->fetchAll(PDO::FETCH_ASSOC);
    $tpl = $pdo->query('SELECT * FROM domain_role_tpl ORDER BY domain, id')->fetchAll(PDO::FETCH_ASSOC);
    $orgs = $pdo->query('SELECT id, name, parent_id, org_type, company_id FROM orgs ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC);
    $users = $pdo->query('SELECT id, username, display FROM portal_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    json_out(['ok' => true, 'emps' => $emps, 'posts' => $posts, 'tpl' => $tpl, 'orgs' => $orgs, 'users' => $users]);
}
if ($path === '/api/emps' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'save_emp') {
        $id = (int) ($d['id'] ?? 0);
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '员工姓名必填']); }
        // 工号：手动填写用填写的；留空自动生成（年度+4流水，如 20260001；并发冲突自动顺延）
        $empNo = trim((string) ($d['emp_no'] ?? ''));
        if ($empNo === '') {
            $year = date('Y');
            for ($try = 0; $try < 5; $try++) {
                $seqSt = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTR(emp_no, 5) AS INTEGER)), 0) FROM employees WHERE emp_no LIKE ?");
                $seqSt->execute([$year . '%']);
                $seq = (int) $seqSt->fetchColumn();
                $cand = $year . str_pad((string) ($seq + 1 + $try), 4, '0', STR_PAD_LEFT);
                $chk = $pdo->prepare('SELECT 1 FROM employees WHERE emp_no=?'); $chk->execute([$cand]);
                if (!$chk->fetchColumn()) { $empNo = $cand; break; }
            }
            if ($empNo === '') { $empNo = $year . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT); }
        }
        // 唯一性检查（排除自身；手动填号重复时提示）
        $dup = $pdo->prepare('SELECT id FROM employees WHERE emp_no=? AND id<>?');
        $dup->execute([$empNo, $id]);
        if ($dup->fetchColumn()) { json_out(['ok' => false, 'error' => '工号已存在：' . $empNo . '（可留空自动生成）']); }
        $uid = (int) ($d['user_id'] ?? 0);
        $posts = (array) ($d['posts'] ?? []);
        $postN = 0;
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $pdo->prepare('UPDATE employees SET name=?,emp_no=?,user_id=?,gender=?,phone=?,email=?,hire_date=?,status=?,remark=?,id_card=?,wechat=?,updated_at=? WHERE id=?')
                    ->execute([$name, $empNo, $uid, (string) ($d['gender'] ?? ''), (string) ($d['phone'] ?? ''), (string) ($d['email'] ?? ''), (string) ($d['hire_date'] ?? ''), (string) ($d['status'] ?? 'active'), (string) ($d['remark'] ?? ''), (string) ($d['id_card'] ?? ''), (string) ($d['wechat'] ?? ''), $now, $id]);
            } else {
                $pdo->prepare('INSERT INTO employees (emp_no,name,user_id,gender,phone,email,hire_date,status,remark,id_card,wechat,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$empNo, $name, $uid, (string) ($d['gender'] ?? ''), (string) ($d['phone'] ?? ''), (string) ($d['email'] ?? ''), (string) ($d['hire_date'] ?? ''), (string) ($d['status'] ?? 'active'), (string) ($d['remark'] ?? ''), (string) ($d['id_card'] ?? ''), (string) ($d['wechat'] ?? ''), (string) ($me['username'] ?? ''), $now, $now]);
                $id = (int) $pdo->lastInsertId();
            }
            // 一步到位：保存员工同时处理组织挂名（多组织多角色）
            if ($uid > 0) {
                $pdo->prepare('DELETE FROM user_orgs WHERE user_id=?')->execute([$uid]);
                $postN = 0;
                foreach ($posts as $p) {
                    $oid = (int) ($p['org_id'] ?? 0);
                    $domain = (string) ($p['domain'] ?? '');
                    $levelCode = (string) ($p['level_code'] ?? '');
                    $isPrimary = !empty($p['is_primary']) ? 1 : 0;
                    if (!$oid || $domain === '' || $levelCode === '') { continue; }
                    // 找/建域角色
                    $tpl = $pdo->prepare('SELECT * FROM domain_role_tpl WHERE domain=? AND level_code=?');
                    $tpl->execute([$domain, $levelCode]);
                    $t = $tpl->fetch(PDO::FETCH_ASSOC);
                    if (!$t) { continue; }
                    $chk = $pdo->prepare('SELECT id, action FROM org_roles WHERE org_id=? AND role_code=? AND domain=?');
                    $chk->execute([$oid, $levelCode, $domain]);
                    $row = $chk->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $rid = (int) $row['id'];
                        if (($row['action'] ?? '') === '') { $pdo->prepare('UPDATE org_roles SET action=? WHERE id=?')->execute([$t['action'], $rid]); }
                    } else {
                        $pdo->prepare('INSERT INTO org_roles (org_id,role_code,role_name,role_type,domain,action,sort,created_at) VALUES (?,?,?,?,?,?,?,?)')
                            ->execute([$oid, $levelCode, $t['level_name'], 'flow', $domain, $t['action'], 0, $now]);
                        $rid = (int) $pdo->lastInsertId();
                    }
                    $pdo->prepare('INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES (?,?,?,?,?,?)')
                        ->execute([$uid, $oid, $rid, $isPrimary, 'active', $now]);
                    $postN++;
                }
            }
            $pdo->commit();
            /* 🔒 审计留痕（2026-09-22 掘其用 · 老路纪律「敏感操作一定要留痕」）：
               保存员工会**重建任职关系**（先删 user_orgs 再插）⇒ 影响"谁能访问什么"，属敏感操作。
               在**动作级**留痕（语义＝"谁改了谁的任职"），比在内部 DELETE 处留痕更可读。 */
            try {
                require_once __DIR__ . '/../core/OpLogService.php';
                OpLogService::log($id > 0 ? 'update' : 'create', 'user_orgs', $id,
                    '保存员工「' . $name . '」（工号 ' . $empNo . ' · 任职 ' . $postN . ' 条 · 关联账号 ' . $uid . '）',
                    ['module' => 'employee']);
            } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
            json_out(['ok' => true, 'id' => $id, 'posts' => $postN]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            $msg = $e->getMessage();
            if (str_contains($msg, 'UNIQUE constraint failed') && str_contains($msg, 'emp_no')) {
                json_out(['ok' => false, 'error' => '工号冲突，请重试（或留空自动生成）']);
            } else {
                json_out(['ok' => false, 'error' => $msg]);
            }
        }
    }
    if ($action === 'del_emp') {
        $pdo->prepare('DELETE FROM employees WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    if ($action === 'add_post') {
        // 员工多组织挂名：user_id + org_id + 角色（role_id 直接指定 或 domain+level_code 自动解析）
        $uid = (int) ($d['user_id'] ?? 0);
        $oid = (int) ($d['org_id'] ?? 0);
        $rid = (int) ($d['role_id'] ?? 0);
        $domain = (string) ($d['domain'] ?? '');
        $levelCode = (string) ($d['level_code'] ?? '');
        $isPrimary = !empty($d['is_primary']) ? 1 : 0;
        if (!$uid || !$oid) { json_out(['ok' => false, 'error' => '人员与组织必填']); }
        // 若给 domain+level_code：在组织下找/建该域角色
        if ($rid === 0 && $domain !== '' && $levelCode !== '') {
            $tpl = $pdo->prepare('SELECT * FROM domain_role_tpl WHERE domain=? AND level_code=?');
            $tpl->execute([$domain, $levelCode]);
            $t = $tpl->fetch(PDO::FETCH_ASSOC);
            if (!$t) { json_out(['ok' => false, 'error' => '业务域角色模板不存在']); }
            $chk = $pdo->prepare('SELECT id, action FROM org_roles WHERE org_id=? AND role_code=? AND domain=?');
            $chk->execute([$oid, $levelCode, $domain]);
            $row = $chk->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $rid = (int) $row['id'];
                // 历史角色无 action → 用模板动作回填
                if (($row['action'] ?? '') === '') {
                    $pdo->prepare('UPDATE org_roles SET action=? WHERE id=?')->execute([$t['action'], $rid]);
                }
            } else {
                $pdo->prepare('INSERT INTO org_roles (org_id,role_code,role_name,role_type,domain,action,sort,created_at) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$oid, $levelCode, $t['level_name'], 'flow', $domain, $t['action'], 0, $now]);
                $rid = (int) $pdo->lastInsertId();
            }
        }
        if (!$rid) { json_out(['ok' => false, 'error' => '角色必填（role_id 或 domain+level_code）']); }
        $pdo->prepare('INSERT INTO user_orgs (user_id,org_id,role_id,is_primary,status,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $oid, $rid, $isPrimary, 'active', $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    if ($action === 'del_post') {
        $postId = (int) ($d['id'] ?? 0);
        /* 🔒 审计留痕（2026-09-22 掘其用 · 老路纪律「敏感操作一定要留痕」）：任职删除属 user_orgs（敏感清单 critical）。
           删前先取被删任职信息，供审计追溯。 */
        $stOld = $pdo->prepare('SELECT user_id, org_id, role_id FROM user_orgs WHERE id=?');
        $stOld->execute([$postId]);
        $oldPost = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
        $pdo->prepare('DELETE FROM user_orgs WHERE id=?')->execute([$postId]);
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('delete', 'user_orgs', $postId,
                '删除任职（user_id=' . (int) ($oldPost['user_id'] ?? 0) . ' · org_id=' . (int) ($oldPost['org_id'] ?? 0) . ' · role_id=' . (int) ($oldPost['role_id'] ?? 0) . '）',
                ['module' => 'employee', 'old_value' => json_encode($oldPost, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
        json_out(['ok' => true]);
    }
    if ($action === 'save_avatar') {
        // 员工头像上传（base64 dataURL）——登录用户传自己的，admin 可代传
        $uid = (int) ($d['user_id'] ?? $me['id'] ?? 0);
        if (!$uid) { json_out(['ok' => false, 'error' => '缺少用户']); }
        if (!isAdmin($me) && (int) $me['id'] !== $uid) { json_out(['ok' => false, 'error' => '只能上传自己的头像']); }
        $b64 = (string) ($d['avatar'] ?? '');
        if ($b64 === '' || !preg_match('#^data:image/(png|jpeg|webp);base64,#', $b64)) { json_out(['ok' => false, 'error' => '图片格式不合法']); }
        $ext = strpos($b64, 'image/png') !== false ? 'png' : (strpos($b64, 'image/webp') !== false ? 'webp' : 'jpg');
        $raw = base64_decode(substr($b64, strpos($b64, ',') + 1), true);
        if ($raw === false || strlen($raw) > 2 * 1024 * 1024) { json_out(['ok' => false, 'error' => '图片过大或解码失败（≤2MB）']); }
        $dir = __DIR__ . '/uploads/avatars';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $name = 'u' . $uid . '_' . time() . '.' . $ext;
        file_put_contents($dir . '/' . $name, $raw);
        $url = '/uploads/avatars/' . $name;
        $pdo->prepare('UPDATE employees SET avatar=? WHERE user_id=?')->execute([$url, $uid]);
        // 兼容 portal_users 无 avatar 列——仅存 employees
        json_out(['ok' => true, 'avatar' => $url]);
    }
    if ($action === 'apply_tpl') {
        // 一键把业务域四级模板落到指定组织（组织内生成 4 级角色）
        $oid = (int) ($d['org_id'] ?? 0);
        $domain = (string) ($d['domain'] ?? '');
        if (!$oid || $domain === '') { json_out(['ok' => false, 'error' => '组织与业务域必填']); }
        $tpls = $pdo->prepare('SELECT * FROM domain_role_tpl WHERE domain=?'); $tpls->execute([$domain]);
        $n = 0;
        foreach ($tpls->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $pdo->prepare('INSERT OR IGNORE INTO org_roles (org_id,role_code,role_name,role_type,domain,action,sort,created_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$oid, $t['level_code'], $t['level_name'], 'flow', $domain, $t['action'], $n, $now]);
            $n++;
        }
        json_out(['ok' => true, 'count' => $n]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---- 引擎反向消费 API（签名鉴权：仅引擎可调，免登录） ---- */
$orgPublic = ['/api/org/tree', '/api/org/user-profile'];
if (in_array($path, $orgPublic, true) && $method === 'GET') {
    $headers = [];
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_X_SIG_')) {
            $name = substr($k, 11); // TS / NONCE / SIGN
            $headers['X-Sig-' . ucfirst(strtolower($name))] = (string) $v;
        }
    }
    if (!EngineAuth::verify('GET', $path, '', $headers)) {
        http_response_code(401);
        json_out(['ok' => false, 'error' => ['code' => 'UNAUTH', 'message' => '签名无效']]);
    }
    $pdo = Database::pdo();
    if ($path === '/api/org/tree') {
        $orgs = $pdo->query('SELECT id, code, name, parent_id, org_type, company_id, domains, sort, status FROM orgs ORDER BY sort ASC, id ASC')->fetchAll();
        $roles = $pdo->query('SELECT id, org_id, role_code, role_name, role_type, domain FROM org_roles ORDER BY sort ASC, id ASC')->fetchAll();
        json_out(['ok' => true, 'orgs' => $orgs, 'roles' => $roles]);
    }
    if ($path === '/api/org/user-profile') {
        $username = (string) ($_GET['username'] ?? '');
        if ($username === '') {
            json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => 'username 必填']]);
        }
        $u = $pdo->prepare('SELECT id, username, display, role FROM portal_users WHERE username = ?');
        $u->execute([$username]);
        $u = $u->fetch();
        if (!$u) {
            json_out(['ok' => false, 'error' => ['code' => 'NOUSER', 'message' => '用户不存在']]);
        }
        $posts = $pdo->prepare('SELECT uo.id AS post_id, uo.org_id, uo.role_id, uo.is_primary, uo.status,
            o.name AS org_name, o.org_type, o.company_id, o.parent_id,
            r.role_code, r.role_name, r.role_type, r.domain
            FROM user_orgs uo
            JOIN orgs o ON o.id = uo.org_id
            LEFT JOIN org_roles r ON r.id = uo.role_id
            WHERE uo.user_id = ? AND uo.status = \'active\'');
        $posts->execute([$u['id']]);
        $u['posts'] = $posts->fetchAll();
        // 数据范围：任职公司的集合（集团级=全范围）
        $companyIds = [];
        $scopeAll = false;
        foreach ($u['posts'] as $p) {
            if ($p['org_type'] === 'group' || $p['org_type'] === 'company') {
                $scopeAll = $scopeAll || $p['org_type'] === 'group';
            }
            if ((int) $p['company_id'] > 0) {
                $companyIds[(int) $p['company_id']] = 1;
            }
            if ($p['org_type'] === 'company') {
                $companyIds[(int) $p['org_id']] = 1;
            }
        }
        $u['data_scope'] = $scopeAll ? ['all'] : array_map('intval', array_keys($companyIds));
        json_out(['ok' => true, 'user' => $u]);
    }
}
