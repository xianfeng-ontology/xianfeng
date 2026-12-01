<?php
/* ============================================================
 * 安全中心（/security-center）：风控看板 + 人工复核台（S5）
 * - 看板：今日登录/成功率/锁定数 · 近 7 天趋势 · 失败原因分布 · 风险 IP Top
 * - 台账：登录设备列表 · 锁定账号
 * - 复核：解锁用户 / 封禁解封 IP / 信任设备（限 admin）
 * 数据源：login_attempts + login_devices + ip_reputation
 * ============================================================ */

if ($path === '/security-center' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    $isAdmin = isAdmin($me);
    $pdo = Database::pdo();

    // 看板统计
    $today = $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE date(created_at)=date('now','localtime')")->fetchColumn();
    $todayOk = $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE date(created_at)=date('now','localtime') AND success=1")->fetchColumn();
    $todayFail = (int) $today - (int) $todayOk;
    $lockedCnt = 0;
    try {
        $lockedCnt = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT user_name FROM login_attempts WHERE success=0 AND reason IN ('bad_credentials','no_such_user','bad_totp') AND created_at >= datetime('now','localtime','-60 minutes') GROUP BY user_name HAVING COUNT(*) >= 5)")->fetchColumn();
    } catch (Throwable $e) {}
    $blockedIps = (int) $pdo->query("SELECT COUNT(*) FROM ip_reputation WHERE blocked=1")->fetchColumn();
    $devices = (int) $pdo->query("SELECT COUNT(*) FROM login_devices")->fetchColumn();

    // 近 7 天趋势
    $trend = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $n = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE date(created_at)='$d'")->fetchColumn();
        $trend[] = ['d' => mb_substr($d, 5), 'n' => $n];
    }
    $maxN = max(1, max(array_column($trend, 'n')));

    // 失败原因分布
    $reasons = $pdo->query("SELECT reason, COUNT(*) c FROM login_attempts WHERE success=0 GROUP BY reason ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC);
    $reasonMax = max(1, ...array_map(fn($r) => (int) $r['c'], $reasons ?: [['c' => 1]]));

    // 风险 IP Top
    $riskIps = $pdo->query("SELECT ip, SUM(CASE WHEN success=0 THEN 1 ELSE 0 END) fail, COUNT(*) total FROM login_attempts WHERE created_at >= datetime('now','localtime','-7 days') GROUP BY ip ORDER BY fail DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    // 设备台账
    $devRows = $pdo->query("SELECT d.*, u.username FROM login_devices d LEFT JOIN portal_users u ON u.id=d.user_id ORDER BY d.last_seen DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

    // 封禁 IP 表
    $blockedRows = $pdo->query("SELECT * FROM ip_reputation WHERE blocked=1 ORDER BY updated_at DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

    // 告警配置 + 最近告警
    require_once __DIR__ . '/../core/AlertPusher.php';
    $alertCfg = [];
    try { $alertCfg = $pdo->query('SELECT * FROM security_alert_config')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    $alertMap = [];
    foreach ($alertCfg as $a) { $alertMap[$a['channel']] = $a; }
    $alertLog = [];
    try { $alertLog = $pdo->query('SELECT * FROM security_alerts ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    $chDefs = ['wecom' => '企业微信机器人', 'lark' => '飞书机器人', 'dingtalk' => '钉钉机器人'];
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🛡 安全中心 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/security-center-page.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="wrap">
  <h1>🛡 安全中心</h1>
  <div class="sub">登录风控全景：审计 / 趋势 / 风险 IP / 设备台账 / 人工复核（数据来自 login_attempts + login_devices + ip_reputation）</div>

  <div class="grid">
    <div class="stat"><b><?= $today ?></b><span>今日登录尝试</span></div>
    <div class="stat"><b style="color:var(--brand)"><?= $todayOk ?></b><span>今日成功</span></div>
    <div class="stat"><b style="color:#E24B4A"><?= $todayFail ?></b><span>今日失败</span></div>
    <div class="stat"><b style="color:var(--red-2)"><?= $lockedCnt ?></b><span>锁定中账号</span></div>
    <div class="stat"><b style="color:var(--red-2)"><?= $blockedIps ?></b><span>封禁 IP</span></div>
    <div class="stat"><b><?= $devices ?></b><span>设备台账</span></div>
  </div>

  <div class="card"><h3>📈 近 7 天登录尝试趋势</h3>
    <?php foreach ($trend as $t): ?>
    <div class="bar-row"><span style="width:44px"><?= $t['d'] ?></span>
      <div class="bar" style="width:<?= max(2, (int) ($t['n'] / $maxN * 100)) ?>%"></div><span><?= $t['n'] ?></span></div>
    <?php endforeach; ?>
  </div>

  <div class="card"><h3>🚨 失败原因分布</h3>
    <?php foreach ($reasons as $r): $rname = $r['reason'] ?: '(空)'; ?>
    <div class="bar-row"><span style="width:110px"><?= htmlspecialchars($rname) ?></span>
      <div class="bar bar-red" style="width:<?= max(2, (int) ($r['c'] / $reasonMax * 100)) ?>%"></div><span><?= $r['c'] ?></span></div>
    <?php endforeach; if (!$reasons): ?><span style="font-size:12px;color:var(--sub)">暂无失败记录</span><?php endif; ?>
  </div>

  <div class="card"><h3>⚠️ 风险 IP Top（近 7 天失败最多）</h3>
    <table><tr><th>IP</th><th>失败</th><th>总尝试</th><th>操作</th></tr>
    <?php foreach ($riskIps as $r): ?>
    <tr><td><?= htmlspecialchars($r['ip']) ?></td><td style="color:var(--red-2)"><?= $r['fail'] ?></td><td><?= $r['total'] ?></td>
      <td><?php if ($isAdmin && $r['ip'] !== '127.0.0.1'): ?><button class="btn btn-r" onclick="toggleIp('<?= htmlspecialchars($r['ip'], ENT_QUOTES) ?>',1)">封禁 IP</button><?php else: ?><span class="badge">—</span><?php endif; ?></td></tr>
    <?php endforeach; if (!$riskIps): ?><tr><td colspan="4" style="color:var(--sub)">近 7 天无失败记录</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card"><h3>🔒 封禁 IP 清单</h3>
    <table><tr><th>IP</th><th>备注</th><th>更新时间</th><th>操作</th></tr>
    <?php foreach ($blockedRows as $r): ?>
    <tr><td><?= htmlspecialchars($r['ip']) ?></td><td><?= htmlspecialchars((string) $r['note']) ?></td><td><?= $r['updated_at'] ?></td>
      <td><button class="btn btn-g" onclick="toggleIp('<?= htmlspecialchars($r['ip'], ENT_QUOTES) ?>',0)">解封</button></td></tr>
    <?php endforeach; if (!$blockedRows): ?><tr><td colspan="4" style="color:var(--sub)">暂无封禁</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card"><h3>💻 登录设备台账</h3>
    <table><tr><th>用户</th><th>设备指纹</th><th>最近 IP</th><th>首次</th><th>最近</th><th>状态</th><th>操作</th></tr>
    <?php foreach ($devRows as $r): ?>
    <tr><td><?= htmlspecialchars((string) ($r['username'] ?? '#' . $r['user_id'])) ?></td>
      <td style="font-family:monospace"><?= htmlspecialchars(substr((string) $r['device_hash'], 0, 12)) ?>…</td>
      <td><?= htmlspecialchars((string) $r['last_ip']) ?></td><td><?= $r['first_seen'] ?></td><td><?= $r['last_seen'] ?></td>
      <td><?= (int) $r['trusted'] ? '<span class="badge" style="background:#E1F5EE;color:var(--brand)">已信任</span>' : '<span class="badge badge-new">新设备</span>' ?></td>
      <td><?php if ($isAdmin): ?><button class="btn" onclick="trustDev(<?= (int) $r['id'] ?>,<?= (int) $r['trusted'] ? 0 : 1 ?>)"><?= (int) $r['trusted'] ? '取消信任' : '信任' ?></button><?php endif; ?></td></tr>
    <?php endforeach; if (!$devRows): ?><tr><td colspan="7" style="color:var(--sub)">暂无设备记录</td></tr><?php endif; ?>
    </table>
  </div>

  <?php if ($isAdmin): ?>
  <div class="card"><h3>🔔 安全告警推送（锁定 / 新设备 / 风控拦截 / IP 封禁时自动通知，10 分钟节流防刷屏）</h3>
    <table><tr><th>渠道</th><th>Webhook 地址</th><th>加签 Secret（钉钉）</th><th>启用</th></tr>
    <?php foreach ($chDefs as $chKey => $chName): $cfg = $alertMap[$chKey] ?? null; ?>
    <tr>
      <td><?= $chName ?></td>
      <td><input id="ac-<?= $chKey ?>" value="<?= htmlspecialchars((string) ($cfg['webhook'] ?? '')) ?>" placeholder="https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=…" style="width:100%;padding:5px 8px;border:1px solid var(--line);border-radius:6px;font-size:11px"></td>
      <td><input id="acs-<?= $chKey ?>" value="<?= htmlspecialchars((string) ($cfg['secret'] ?? '')) ?>" placeholder="（可选）" style="width:140px;padding:5px 8px;border:1px solid var(--line);border-radius:6px;font-size:11px"></td>
      <td><input type="checkbox" id="ace-<?= $chKey ?>" <?= (!$cfg || (int) $cfg['enabled'] === 1) ? 'checked' : '' ?>></td>
    </tr>
    <?php endforeach; ?>
    </table>
    <button class="btn" style="margin-top:8px;padding:7px 16px" onclick="saveAlertCfg()">保存告警配置</button>
  </div>
  <?php endif; ?>

  <div class="card"><h3>📤 最近安全告警</h3>
    <table><tr><th>时间</th><th>级别</th><th>事件</th></tr>
    <?php foreach ($alertLog as $a): ?>
    <tr><td><?= $a['pushed_at'] ?></td>
      <td><?= $a['level'] === 'critical' ? '<span class="badge badge-block">严重</span>' : '<span class="badge badge-new">提醒</span>' ?></td>
      <td><?= htmlspecialchars((string) $a['title']) ?></td></tr>
    <?php endforeach; if (!$alertLog): ?><tr><td colspan="3" style="color:var(--sub)">暂无告警（配置 webhook 后，安全事件将自动推送）</td></tr><?php endif; ?>
    </table>
  </div>

  <?php if ($isAdmin): ?>
  <div class="card"><h3>🔓 人工解锁（清空指定用户的失败计数）</h3>
    <form onsubmit="unlockUser(event)">
      <input id="unlock-name" placeholder="用户名（如 admin）" style="padding:7px 10px;border:1px solid var(--line);border-radius:6px;font-size:12px">
      <button class="btn" style="padding:7px 14px">解锁</button>
      <span id="unlock-msg" style="font-size:11px;color:var(--sub);margin-left:8px"></span>
    </form>
  </div>
  <?php endif; ?>

  <a class="back" href="/">← 返回工作台</a>
</div>
<script>
function post(url, body, done){
  fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ done && done(); location.reload(); } else { toast(j.error||'操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function toggleIp(ip, blocked){ post('/api/security/ip-block', {ip:ip, blocked:blocked}); }
function trustDev(id, trusted){ post('/api/security/trust-device', {id:id, trusted:trusted}); }
function unlockUser(ev){
  ev.preventDefault();
  var u = document.getElementById('unlock-name').value.trim();
  if(!u){ return; }
  post('/api/security/unlock-user', {username:u});
}
function saveAlertCfg(){
  var cfg = {};
  ['wecom','lark','dingtalk'].forEach(function(ch){
    cfg[ch] = {
      webhook: document.getElementById('ac-'+ch).value.trim(),
      secret: document.getElementById('acs-'+ch).value.trim(),
      enabled: document.getElementById('ace-'+ch).checked ? 1 : 0
    };
  });
  fetch('/api/security/alert-config',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(cfg)})
    .then(function(r){return r.json();}).then(function(j){
      toast(j.ok ? '告警配置已保存' : (j.error||'保存失败'));
    }).catch(function(){ toast('请求失败'); });
}
</script>
</body>
</html>
<?php exit; }

/* ---- 告警配置保存 ---- */
if ($path === '/api/security/alert-config' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/AlertPusher.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $saved = 0;
    foreach (['wecom', 'lark', 'dingtalk'] as $ch) {
        if (!isset($in[$ch])) { continue; }
        $c = $in[$ch];
        AlertPusher::saveConfig($ch, trim((string) ($c['webhook'] ?? '')), trim((string) ($c['secret'] ?? '')), (int) ($c['enabled'] ?? 1) === 1 ? 1 : 0);
        $saved++;
    }
    json_out(['ok' => true, 'saved' => $saved]);
}

/* ---- 封禁/解封 IP ---- */
if ($path === '/api/security/ip-block' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/RiskGuard.php';
    require_once __DIR__ . '/../core/LoginGuard.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $ip = trim((string) ($in['ip'] ?? ''));
    if ($ip === '' || $ip === '127.0.0.1') { json_out(['ok' => false, 'error' => '无效 IP']); }
    RiskGuard::setIpBlocked($ip, (int) ($in['blocked'] ?? 0) === 1, (string) ($in['blocked'] ? '安全中心人工封禁' : ''));
    LoginGuard::audit('admin', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 1, 'ip_' . ((int) ($in['blocked'] ?? 0) ? 'blocked' : 'unblocked'));
    try {
        require_once __DIR__ . '/../core/AlertPusher.php';
        if ((int) ($in['blocked'] ?? 0)) {
            AlertPusher::fire('ip_manual_block:' . $ip, '⛔ IP 已被封禁', "管理员封禁 IP {$ip}，其后续登录请求将被直接拒绝", 'warning');
        }
    } catch (Throwable $e) {}
    json_out(['ok' => true]);
}

/* ---- 信任/取消信任设备 ---- */
if ($path === '/api/security/trust-device' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $devId = (int) ($in['id'] ?? 0);
    $trusted = (int) ($in['trusted'] ?? 0) === 1 ? 1 : 0;
    /* 🔒 审计留痕（2026-09-22 掘其用 · 老路纪律「敏感操作一定要留痕」）：
       登录设备信任变更属**安全设置变更**（放开/收紧设备准入）⇒ 必须留痕。
       置于 UPDATE 之前取旧值，便于审计看到"从什么改成了什么"。 */
    $stOld = db()->prepare('SELECT user_name, device_hash, trusted FROM login_devices WHERE id=?');
    $stOld->execute([$devId]);
    $oldDev = $stOld->fetch(PDO::FETCH_ASSOC) ?: [];
    db()->prepare('UPDATE login_devices SET trusted=? WHERE id=?')
        ->execute([$trusted, $devId]);
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('update', 'login_devices', $devId,
            ($trusted ? '信任' : '取消信任') . '登录设备（账号 ' . (string) ($oldDev['user_name'] ?? '-') . '）',
            ['module' => 'security', 'old_value' => json_encode($oldDev, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
    json_out(['ok' => true]);
}

/* ---- 解锁用户（清失败计数） ---- */
if ($path === '/api/security/unlock-user' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $u = trim((string) ($in['username'] ?? ''));
    if ($u === '') { json_out(['ok' => false, 'error' => '用户名必填']); }
    require_once __DIR__ . '/../core/LoginGuard.php';
    $st = db()->prepare('DELETE FROM login_attempts WHERE user_name=? AND success=0');
    $st->execute([$u]);
    LoginGuard::audit($u, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 1, 'unlocked_by_admin');
    json_out(['ok' => true, 'cleared' => $st->rowCount()]);
}
