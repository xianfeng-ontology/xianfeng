<?php
/* ============================================================
 * 安全设置页（/security）：双因素认证 TOTP 管理
 * - GET  /security            设置页（需登录）
 * - POST /api/security/totp/enable   启用（body: code，验证当前动态码）
 * - POST /api/security/totp/disable  关闭（当前用户）
 * 铁律：TOTP 密钥只存服务端（portal_users.totp_secret），永不返回明文
 * ============================================================ */

if ($path === '/security' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    require_once __DIR__ . '/../core/Totp.php';
    $uid = (int) $me['id'];
    $st = db()->prepare('SELECT totp_secret, totp_enabled FROM portal_users WHERE id=?');
    $st->execute([$uid]);
    $row = $st->fetch();
    $enabled = (int) ($row['totp_enabled'] ?? 0);
    $secret = (string) ($row['totp_secret'] ?? '');
    if (!$enabled && $secret === '') {
        // 未启用：优先复用本次会话已生成的待确认密钥（刷新页面不变），否则新生成
        $secret = (string) ($_SESSION['totp_pending'] ?? '');
        if ($secret === '') {
            $secret = Totp::generateSecret();
            $_SESSION['totp_pending'] = $secret;
        }
    }
    $uri = Totp::otpauthUri($secret, (string) $me['username']);
    $err = $_SESSION['security_err'] ?? '';
    $ok = $_SESSION['security_ok'] ?? '';
    unset($_SESSION['security_err'], $_SESSION['security_ok']);
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🔐 安全设置 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/security-page.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="sec-card">
  <h1>🔐 安全设置</h1>
  <div class="sec-sub">双因素认证（TOTP）：密码之外的第二道锁——即使密码泄露，没有动态码也无法登录</div>
  <?php if ($err): ?><div class="sec-msg sec-err">❌ <?= htmlspecialchars($err) ?></div><?php endif; ?>
  <?php if ($ok): ?><div class="sec-msg sec-ok">✅ <?= htmlspecialchars($ok) ?></div><?php endif; ?>
  <div class="sec-status <?= $enabled ? 'sec-on' : 'sec-off' ?>"><?= $enabled ? '● 已启用双因素' : '○ 未启用双因素' ?></div>
  <?php if ($enabled): ?>
    <div class="sec-row"><label>当前状态</label>
      <div class="sec-tip">你的账号已启用 TOTP 双因素认证。登录时输入密码后还需输入验证器中的 6 位动态码。</div>
    </div>
    <button class="btn btn-r" onclick="disableTotp()">关闭双因素认证</button>
  <?php else: ?>
    <div class="sec-row"><label>① 密钥（用 Authenticator 应用扫码或手动录入）</label>
      <div class="sec-key" id="totp-secret"><?= htmlspecialchars($secret) ?></div>
    </div>
    <div class="sec-row"><label>② 手动录入信息（otpauth URI，可复制到 Google Authenticator / 微信小程序「两步验证」）</label>
      <div class="sec-uri" id="totp-uri"><?= htmlspecialchars($uri) ?></div>
    </div>
    <div class="sec-row"><label>③ 输入验证器当前显示的 6 位动态码完成启用</label>
      <input class="sec-inp" id="totp-code" maxlength="6" inputmode="numeric" placeholder="000000">
      <button class="btn btn-p" style="margin-left:10px;vertical-align:top" onclick="enableTotp()">启用</button>
    </div>
    <ol class="sec-steps">
      <li>手机安装验证器（Google Authenticator / Microsoft Authenticator 等）</li>
      <li>扫码或手动录入上方密钥（账号：<?= htmlspecialchars($me['username']) ?>）</li>
      <li>把验证器当前显示的 6 位数字填入输入框，点「启用」</li>
    </ol>
  <?php endif; ?>
  <a class="back" href="/">← 返回工作台</a>
</div>
<script>
function enableTotp(){
  var code=document.getElementById('totp-code').value.trim();
  if(!/^\d{6}$/.test(code)){ toast('请输入 6 位数字动态码'); return; }
  fetch('/api/security/totp/enable',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({code:code})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.href='/security'; } else { toast(j.error||'启用失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function disableTotp(){
  if(!confirm('确定关闭双因素认证？关闭后登录只需密码。')) return;
  fetch('/api/security/totp/disable',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.href='/security'; } else { toast(j.error||'关闭失败'); }
    }).catch(function(){ toast('请求失败'); });
}
</script>
</body>
</html>
<?php exit; }

/* ---- 启用 TOTP ---- */
if ($path === '/api/security/totp/enable' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/Totp.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($in['code'] ?? ''));
    $pending = (string) ($_SESSION['totp_pending'] ?? '');
    if ($pending === '') { json_out(['ok' => false, 'error' => '未生成待启用密钥，请刷新页面']); }
    if (!Totp::verify($pending, $code)) { json_out(['ok' => false, 'error' => '动态码错误，请重试']); }
    db()->prepare('UPDATE portal_users SET totp_secret=?, totp_enabled=1 WHERE id=?')
        ->execute([$pending, (int) $me['id']]);
    unset($_SESSION['totp_pending']);
    require_once __DIR__ . '/../core/LoginGuard.php';
    LoginGuard::audit((string) $me['username'], (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 1, 'totp_enabled');
    json_out(['ok' => true]);
}

/* ---- 关闭 TOTP ---- */
if ($path === '/api/security/totp/disable' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    db()->prepare('UPDATE portal_users SET totp_secret=\'\', totp_enabled=0 WHERE id=?')
        ->execute([(int) $me['id']]);
    require_once __DIR__ . '/../core/LoginGuard.php';
    LoginGuard::audit((string) $me['username'], (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 1, 'totp_disabled');
    json_out(['ok' => true]);
}
