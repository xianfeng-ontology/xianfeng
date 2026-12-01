<?php
/* ---------------- 图形验证码（S2b：失败 ≥2 次后出现，自动化爆破第二道） ---------------- */
if ($path === '/api/captcha' && $method === 'GET') {
    require_once __DIR__ . '/../core/Captcha.php';
    Captcha::output();
}

/* ---------------- 登录（S1 防入侵加固：nonce + 锁定 + 限速 + Argon2id + 审计） ---------------- */
if ($path === '/login' && $method === 'POST' && empty($_SESSION['pending_totp'])) {
    require_once __DIR__ . '/../core/LoginGuard.php';
    require_once __DIR__ . '/../core/Captcha.php';
    $u = trim((string) ($_POST['username'] ?? ''));
    $p = (string) ($_POST['password'] ?? '');
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

    // ① 一次性 nonce：防重放登录包（用过即废）
    if (!LoginGuard::verifyNonce((string) ($_POST['nonce'] ?? ''))) {
        LoginGuard::audit($u, $ip, 0, 'bad_nonce');
        $_SESSION['portal_error'] = '登录会话已过期，请刷新页面重试';
        redirect('/login');
    }
    // ② 渐进式锁定：用户名/IP 双维度（未锁定时 0）
    $lockMin = LoginGuard::lockedMinutes($u, $ip);
    if ($lockMin > 0) {
        LoginGuard::audit($u, $ip, 0, 'locked');
        try { require_once __DIR__ . '/../core/AlertPusher.php'; AlertPusher::fire('account_locked:' . $u, '⚠️ 账号疑似被暴力破解', "用户 {$u} 触发渐进锁定（剩余约 {$lockMin} 分钟），来源 IP: {$ip}", 'critical'); } catch (Throwable $e) {}
        $_SESSION['portal_error'] = "尝试次数过多，账号已临时锁定约 {$lockMin} 分钟";
        redirect('/login');
    }
    // ②b 验证码动态升级：失败 ≥2 次后必须带验证码（自动化爆破第二道）
    // ④c 风控综合判定（S4：蜜罐命中/IP 封禁 → deny；无指纹/异常 UA → 强制验证码）
    require_once __DIR__ . '/../core/RiskGuard.php';
    $risk = RiskGuard::assess($u, $ip, (string) ($_POST['device_fp'] ?? ''), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $_POST);
    if (in_array('deny', $risk['actions'])) {
        LoginGuard::audit($u, $ip, 0, 'risk_deny');
        try { require_once __DIR__ . '/../core/AlertPusher.php'; AlertPusher::fire('risk_deny:' . $ip, '🚨 异常请求被风控拦截', "IP {$ip} 触发风控拦截（" . implode('、', $risk['reasons']) . "），目标用户: {$u}", 'critical'); } catch (Throwable $e) {}
        $_SESSION['portal_error'] = '访问被安全策略拦截（检测到异常请求特征）';
        redirect('/login');
    }
    $forceCap = in_array('verify_captcha', $risk['actions']);
    if ((LoginGuard::needCaptcha($u, $ip) || $forceCap) && !Captcha::verify((string) ($_POST['captcha'] ?? ''))) {
        LoginGuard::audit($u, $ip, 0, 'bad_captcha');
        $_SESSION['portal_error'] = '验证码错误，请重试';
        redirect('/login');
    }
    // ③ IP 速率限制：滑动窗口防爆破
    if (LoginGuard::rateLimited($ip)) {
        LoginGuard::audit($u, $ip, 0, 'rate_limited');
        $_SESSION['portal_error'] = '请求过于频繁，请稍后再试';
        redirect('/login');
    }
    // ④ 密码校验：Argon2id 优先，旧 md5 兼容并自动升级
    $st = db()->prepare('SELECT * FROM portal_users WHERE username = ?');
    $st->execute([$u]);
    $user = $st->fetch();
    $ok = false;
    if ($user) {
        [$ok, $needUp] = LoginGuard::verifyPassword($p, (string) $user['password']);
        if ($ok && $needUp) { // 老密码首登自动升级 Argon2id（骨架论：配置可进化）
            db()->prepare('UPDATE portal_users SET password=? WHERE id=?')
                ->execute([LoginGuard::hashPassword($p), (int) $user['id']]);
        }
    }
    if ($ok && $user) {
        // ⑧ 单机登录限制 + 敏感业务设备绑定（老路 2026-08-16）：同一电脑近 30 分钟仅一账号；敏感账号仅绑定设备
        $devChk = RiskGuard::checkDevicePolicy((int) $user['id'], (string) $user['username'], (string) ($_POST['device_fp'] ?? ''), $ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (!$devChk['ok']) {
            LoginGuard::audit($u, $ip, 0, 'device_policy');
            $_SESSION['portal_error'] = $devChk['error'];
            redirect('/login');
        }
        // ⑤ 双因素：已启用 TOTP → 进入第二步（密码正确但还需动态码）
        if ((int) ($user['totp_enabled'] ?? 0) === 1) {
            $_SESSION['pending_totp'] = ['uid' => (int) $user['id'], 'username' => $user['username'], 'display' => $user['display'] ?: $user['username']];
            redirect('/login');
        }
        LoginGuard::recordSuccess($u, $ip);
        // ⑥ 设备台账：新设备识别（首次出现 → 审计标记 + 告警提醒）
        try {
            [$isNew, ] = RiskGuard::registerDevice((int) $user['id'], (string) ($_POST['device_fp'] ?? ''), $ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            if ($isNew) {
                LoginGuard::audit($u, $ip, 1, 'new_device');
                try { require_once __DIR__ . '/../core/AlertPusher.php'; AlertPusher::fire('new_device:' . $u, '🖥 新设备登录提醒', "用户 {$u} 首次从新设备登录（IP: {$ip}），如非本人操作请及时改密", 'warning'); } catch (Throwable $e) {}
            }
        } catch (Throwable $e) { /* 设备台账失败不阻断登录 */ }
        // 多角色：portal_users.role（单）+ user_roles（多）合并去重
        $roleCodes = [$user['role']];
        $rr = db()->prepare('SELECT r.code FROM user_roles ur JOIN sys_roles r ON r.id=ur.role_id WHERE ur.user_id=?');
        $rr->execute([(int) $user['id']]);
        foreach ($rr->fetchAll(PDO::FETCH_COLUMN) as $rc) { if ($rc) { $roleCodes[] = $rc; } }
        $_SESSION['portal_user'] = ['id' => (int) $user['id'], 'username' => $user['username'], 'role' => $user['role'],
            'roles' => array_values(array_unique($roleCodes)), 'display' => $user['display'] ?: $user['username']];
        /* 🧹 登录后的低频维护（老路 2026-09-22 拍）：概率触发日志清理 + 会话活跃打标
           —— 让 sys_config.log_retention_days 真生效（原 cleanup() 硬编码 365 且零调用方）。 */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::maybeCleanup();
            require_once __DIR__ . '/../core/SessionGuard.php';
            SessionGuard::touch();
        } catch (Throwable $e) { /* 维护失败绝不阻断登录 */ }
        redirect('/');
    }
    LoginGuard::recordFail($u, $ip, $user ? 'bad_credentials' : 'no_such_user');
    $_SESSION['portal_error'] = '用户名或密码错误';
    redirect('/login');
}

/* ---------------- 登录第二步：TOTP 动态码验证（双因素） ---------------- */
if ($path === '/login' && $method === 'POST' && !empty($_SESSION['pending_totp'])) {
    require_once __DIR__ . '/../core/LoginGuard.php';
    require_once __DIR__ . '/../core/Totp.php';
    require_once __DIR__ . '/../core/Captcha.php';
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $pt = $_SESSION['pending_totp'];
    // ① 一次性 nonce（防重放）
    if (!LoginGuard::verifyNonce((string) ($_POST['nonce'] ?? ''))) {
        LoginGuard::audit((string) ($pt['username'] ?? ''), $ip, 0, 'bad_nonce');
        $_SESSION['portal_error'] = '登录会话已过期，请刷新页面重试';
        redirect('/login');
    }
    // ② 锁定检查（动态码试错同样防爆破：6 位码 100 万组合，必须锁）
    $lockMin = LoginGuard::lockedMinutes((string) ($pt['username'] ?? ''), $ip);
    if ($lockMin > 0) {
        LoginGuard::audit((string) ($pt['username'] ?? ''), $ip, 0, 'locked');
        $_SESSION['portal_error'] = "尝试次数过多，账号已临时锁定约 {$lockMin} 分钟";
        redirect('/login');
    }
    // ②b 风控判定（蜜罐命中/IP 封禁 → deny）
    require_once __DIR__ . '/../core/RiskGuard.php';
    $risk = RiskGuard::assess((string) ($pt['username'] ?? ''), $ip, (string) ($_POST['device_fp'] ?? ''), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $_POST);
    if (in_array('deny', $risk['actions'])) {
        LoginGuard::audit((string) ($pt['username'] ?? ''), $ip, 0, 'risk_deny');
        try { require_once __DIR__ . '/../core/AlertPusher.php'; AlertPusher::fire('risk_deny:' . $ip, '🚨 异常请求被风控拦截', "IP {$ip} 触发风控拦截（" . implode('、', $risk['reasons']) . "），目标用户: " . ($pt['username'] ?? ''), 'critical'); } catch (Throwable $e) {}
        $_SESSION['portal_error'] = '访问被安全策略拦截（检测到异常请求特征）';
        redirect('/login');
    }
    // ②c 验证码动态升级（第二步同样启用）
    if (LoginGuard::needCaptcha((string) ($pt['username'] ?? ''), $ip) && !Captcha::verify((string) ($_POST['captcha'] ?? ''))) {
        LoginGuard::audit((string) ($pt['username'] ?? ''), $ip, 0, 'bad_captcha');
        $_SESSION['portal_error'] = '验证码错误，请重试';
        redirect('/login');
    }
    // ③ 校验动态码
    $code = trim((string) ($_POST['totp_code'] ?? ''));
    $st = db()->prepare('SELECT * FROM portal_users WHERE id=? AND totp_enabled=1');
    $st->execute([(int) ($pt['uid'] ?? 0)]);
    $user = $st->fetch();
    if ($user && Totp::verify((string) $user['totp_secret'], $code)) {
        unset($_SESSION['pending_totp']);
        LoginGuard::recordSuccess((string) ($pt['username'] ?? ''), $ip);
        $roleCodes = [$user['role']];
        $rr = db()->prepare('SELECT r.code FROM user_roles ur JOIN sys_roles r ON r.id=ur.role_id WHERE ur.user_id=?');
        $rr->execute([(int) $user['id']]);
        foreach ($rr->fetchAll(PDO::FETCH_COLUMN) as $rc) { if ($rc) { $roleCodes[] = $rc; } }
        $_SESSION['portal_user'] = ['id' => (int) $user['id'], 'username' => $user['username'], 'role' => $user['role'],
            'roles' => array_values(array_unique($roleCodes)), 'display' => $user['display'] ?: $user['username']];
        /* 🧹 登录后的低频维护（老路 2026-09-22 拍）：概率触发日志清理 + 会话活跃打标
           —— 让 sys_config.log_retention_days 真生效（原 cleanup() 硬编码 365 且零调用方）。 */
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::maybeCleanup();
            require_once __DIR__ . '/../core/SessionGuard.php';
            SessionGuard::touch();
        } catch (Throwable $e) { /* 维护失败绝不阻断登录 */ }
        redirect('/');
    }
    LoginGuard::recordFail((string) ($pt['username'] ?? ''), $ip, 'bad_totp');
    $_SESSION['portal_error'] = '动态验证码错误';
    redirect('/login');
}

if ($path === '/logout') {
    unset($_SESSION['portal_user']);
    redirect('/login');
}
