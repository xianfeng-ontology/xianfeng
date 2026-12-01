<?php
/* ═══════════════════════════════════════════════════════════
   数据备份中心（BackupService · 仅管理员）
   - 立即备份 / 备份列表（恢复/删除）/ 定时配置
   - portal 设计系统（.uf-* 统一场骨架 + 设计令牌）
   ═══════════════════════════════════════════════════════════ */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/BackupService.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
$isAdmin = in_array('admin', (array) ($me['roles'] ?? [$me['role'] ?? '']), true);
if (!$isAdmin) { http_response_code(403); echo '<div style="padding:60px;text-align:center">🔐 仅管理员可访问数据备份中心</div>'; exit; }
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$cfg = BackupService::config();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>💾 数据备份中心 · 鲜锋</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/design-v2.css">
<style>
.bk-wrap{max-width:960px;margin:20px auto;padding:0 16px}
.bk-head{display:flex;align-items:center;gap:12px;margin-bottom:16px}
.bk-card{background:#fff;border:1px solid var(--line-2,#e5e5e0);border-radius:12px;padding:16px;margin-bottom:16px}
.bk-card h3{margin:0 0 12px;font-size:15px;color:#333}
.bk-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:8px}
.bk-row label{font-size:13px;color:#555;display:flex;align-items:center;gap:6px}
.bk-row input[type=number]{width:80px;padding:6px 8px;border:1px solid var(--line-2,#e5e5e0);border-radius:8px;font-size:13px}
.bk-now{display:flex;gap:10px;align-items:center;margin:12px 0}
.bk-item{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border:1px solid var(--line,#f0f0ec);border-radius:10px;margin-bottom:8px;font-size:13px}
.bk-item .bi-meta{color:var(--sub,#8a8a8a);font-size:12px;margin-top:2px}
.bk-item .bi-actions{display:flex;gap:8px}
.bk-empty{color:var(--sub,#aaa);font-size:13px;padding:16px;text-align:center}
.bk-tip{font-size:12px;color:var(--sub,#8a8a8a);margin-top:10px;line-height:1.7}
.bk-msg{padding:10px 14px;border-radius:10px;margin-bottom:14px;font-size:13px}
.bk-ok{background:#f0faf5;border:1px solid #b8e0cc;color:#1d6b45}
.bk-err{background:#fef2f2;border:1px solid #f0b8b8;color:#b02a2a}
.btn-p{background:var(--brand,#0f6e56);color:#fff;border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:13px}
.btn-g{background:#f2f2ef;color:#555;border:1px solid #ddd;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px}
.btn-r{background:none;border:none;color:#dc2626;cursor:pointer;font-size:12px}
</style>
</head>
<body>
<div class="bk-wrap">
  <div class="bk-head">
    <h2 style="margin:0">💾 数据备份中心</h2>
    <span style="font-size:13px;color:var(--sub,#8a8a8a)">数据库 <?= e($cfg['db_size']) ?> · 备份目录 <?= e($cfg['backup_dir']) ?></span>
  </div>
  <div id="bk-msg"></div>

  <div class="bk-card">
    <h3>⚙️ 定时备份配置</h3>
    <div class="bk-row">
      <label><input type="checkbox" id="cfg-enabled" <?= $cfg['backup_enabled'] ? 'checked' : '' ?>> 启用定时备份</label>
      <label>间隔 <input type="number" id="cfg-interval" value="<?= (int) $cfg['backup_interval_hours'] ?>" min="1"> 小时</label>
      <label>保留 <input type="number" id="cfg-days" value="<?= (int) $cfg['backup_retention_days'] ?>" min="1"> 天</label>
      <label>最大 <input type="number" id="cfg-count" value="<?= (int) $cfg['backup_max_count'] ?>" min="1"> 份</label>
      <button class="btn-p" onclick="saveCfg()">保存配置</button>
    </div>
  </div>

  <div class="bk-card">
    <h3>💾 立即备份</h3>
    <div class="bk-now">
      <button class="btn-p" onclick="createBackup()">立即创建备份</button>
      <span style="font-size:13px;color:var(--sub,#8a8a8a)">将当前数据库完整备份到备份目录（VACUUM INTO 原子备份）</span>
    </div>
    <button class="btn-g" onclick="cleanup()">🧹 清理过期备份</button>
  </div>

  <div class="bk-card">
    <h3>📁 备份文件列表 <span id="bk-count" style="font-weight:normal;color:var(--sub,#8a8a8a)"></span></h3>
    <div id="bk-list"><div class="bk-empty">加载中…</div></div>
    <div class="bk-tip">⏰ <b>定时备份</b>：请配置 Windows 计划任务运行定时脚本（php.exe scripts/backup_cron.php），按「间隔」自动备份、按「保留天数/最大份数」自动清理。恢复前会自动创建快照并校验备份完整性。</div>
  </div>
</div>
<script>
function msg(txt, ok) {
  var el = document.getElementById('bk-msg');
  el.className = 'bk-msg ' + (ok ? 'bk-ok' : 'bk-err');
  el.textContent = txt;
  setTimeout(function(){ el.textContent = ''; }, 6000);
}
function api(path, method, body) {
  var opt = { method: method, headers: { 'Content-Type': 'application/json' } };
  if (body) opt.body = JSON.stringify(body);
  return fetch(path, opt).then(function(r){ return r.json(); });
}
function loadList() {
  api('/api/backup/list', 'GET').then(function(j){
    if (!j.ok) { document.getElementById('bk-list').innerHTML = '<div class="bk-empty">加载失败</div>'; return; }
    document.getElementById('bk-count').textContent = '（' + (j.backups||[]).length + ' 份）';
    var bks = j.backups || [];
    if (!bks.length) { document.getElementById('bk-list').innerHTML = '<div class="bk-empty">暂无备份文件，点击「立即创建备份」</div>'; return; }
    document.getElementById('bk-list').innerHTML = bks.map(function(b){
      return '<div class="bk-item"><div><div><b>' + esc(b.filename) + '</b></div><div class="bi-meta">' + esc(b.mtime) + ' · ' + esc(b.size_txt) + '</div></div>' +
        '<div class="bi-actions"><button class="btn-g" onclick="restore(\'' + esc(b.filename) + '\')">恢复</button>' +
        '<button class="btn-r" onclick="del(\'' + esc(b.filename) + '\')">删除</button></div></div>';
    }).join('');
  });
}
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
function createBackup() {
  api('/api/backup/create', 'POST').then(function(j){
    if (j.ok) { msg('✅ 备份成功：' + j.file + '（' + j.size_txt + '）', true); loadList(); }
    else { msg('❌ ' + (j.error||'备份失败'), false); }
  });
}
function restore(fn) {
  if (!confirm('确定从此备份恢复？当前数据库将被覆盖（恢复前会自动创建快照）')) return;
  api('/api/backup/restore', 'POST', { filename: fn }).then(function(j){
    if (j.ok) { msg('✅ 已从备份恢复（快照：' + j.snapshot + '），建议刷新页面', true); setTimeout(function(){ location.reload(); }, 2000); }
    else { msg('❌ ' + (j.error||'恢复失败'), false); }
  });
}
function del(fn) {
  if (!confirm('确定删除此备份文件？')) return;
  api('/api/backup/delete', 'POST', { filename: fn }).then(function(j){
    if (j.ok) { msg('✅ 备份已删除', true); loadList(); } else { msg('❌ ' + (j.error||'删除失败'), false); }
  });
}
function saveCfg() {
  api('/api/backup/config', 'POST', {
    backup_enabled: document.getElementById('cfg-enabled').checked ? 1 : 0,
    backup_interval_hours: parseInt(document.getElementById('cfg-interval').value) || 6,
    backup_retention_days: parseInt(document.getElementById('cfg-days').value) || 30,
    backup_max_count: parseInt(document.getElementById('cfg-count').value) || 50
  }).then(function(j){
    if (j.ok) { msg('✅ 配置已保存', true); } else { msg('❌ ' + (j.error||'保存失败'), false); }
  });
}
function cleanup() {
  api('/api/backup/cleanup', 'POST').then(function(j){
    if (j.ok) { msg('✅ 已清理 ' + j.cleaned + ' 份过期备份', true); loadList(); } else { msg('❌ ' + (j.error||'清理失败'), false); }
  });
}
loadList();
</script>
</body>
</html>
