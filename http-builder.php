<?php
/* 🛠 HTTP 请求构建器（P0-1 · 2026-09-29 掘其用 · 三引擎同源）
   ── httprequest.net 式：全方法/Query/Headers/Body/鉴权三型/发送/响应可视化/存为契约
   ── 独立入口页：自 session_start + 显式 charset 头（#yrz 行为位）
   ── admin 闸；JS 抽独立文件（禁嵌 echo 串） */
session_start();
header('Content-Type: text/html; charset=utf-8');
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
if (($user['role'] ?? '') !== 'admin') { echo '<!doctype html><meta charset="utf-8"><div style="padding:40px;color:#b91c1c">仅管理员可访问请求构建器</div>'; exit; }
$pdo = Database::pdo();
/* 已存契约（供"存为契约"下拉复用 source_name） */
$srcs = $pdo->query("SELECT DISTINCT source_name FROM integration_contracts ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$v = function (string $f) { return '?v=' . (string) ((@filemtime(__DIR__ . '/assets/' . $f)) ?: '20260929'); };
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="utf-8">
<title>🛠 HTTP 请求构建器</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,"Microsoft YaHei",sans-serif;background:#f5f4f0;color:#222;font-size:13px}
.top{display:flex;align-items:center;gap:14px;background:#fff;padding:12px 22px;border-bottom:1px solid var(--line,#e5e7eb);position:sticky;top:0;z-index:5}
.top h1{font-size:16px}.top .sub{font-size:11.5px;color:#888780}
.wrap{max-width:1280px;margin:0 auto;padding:14px 18px;display:grid;grid-template-columns:1.15fr .85fr;gap:14px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px;margin-bottom:14px}
.card h3{font-size:13.5px;margin-bottom:10px}
.row{display:flex;gap:8px;margin-bottom:8px;align-items:center}
select,textarea,input[type=text]{font-family:inherit;font-size:12.5px;padding:7px 9px;border:1px solid #d7d5cd;border-radius:8px;outline:none;background:#fff;width:100%}
select:focus,textarea:focus,input[type=text]:focus{border-color:#0f6e56}
textarea{resize:vertical;min-height:88px;font-family:Consolas,monospace}
.btn{padding:8px 16px;border-radius:8px;border:none;cursor:pointer;font-size:12.5px;background:#0f6e56;color:#fff}
.btn.gray{background:#eef0ec;color:#444}
.btn.sm{padding:4px 10px;font-size:12px}
.kv{display:grid;grid-template-columns:1fr 1.4fr 34px;gap:6px;margin-bottom:6px}
.kv input{width:100%}
.tabs{display:flex;gap:6px;margin:10px 0}
.tabs button{padding:6px 14px;border:1px solid #d7d5cd;background:#fff;border-radius:8px 8px 0 0;border-bottom:none;cursor:pointer;font-size:12px;color:#666}
.tabs button.on{background:#0f6e56;color:#fff;border-color:#0f6e56}
.pane{display:none;border:1px solid #e5e7eb;border-radius:0 8px 8px 8px;padding:10px}
.pane.on{display:block}
.st{display:inline-block;padding:2px 10px;border-radius:999px;font-size:11.5px;font-weight:600}
.st.ok{background:#e7f6ef;color:#0f6e56}.st.bad{background:#fde8ef;color:#b91c1c}
pre.out{background:#faf9f6;border:1px solid #e5e7eb;border-radius:8px;padding:10px;font-family:Consolas,monospace;font-size:12px;max-height:340px;overflow:auto;white-space:pre-wrap;word-break:break-all}
.hdr{font-size:11.5px;color:#888780;margin:6px 0 2px;font-weight:600}
.mut{color:#888780;font-size:11.5px}
label.fld{font-size:11.5px;color:#888780;display:block;margin:8px 0 4px}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.hint{font-size:11.5px;color:#888780;margin-top:8px}
.tabs2{display:flex;gap:8px;max-width:1280px;margin:12px auto 0;padding:0 18px}
.tabs2 button{padding:9px 18px;border:1px solid #d7d5cd;background:#fff;border-radius:10px;cursor:pointer;font-size:13px;color:#555}
.tabs2 button.on{background:#0f6e56;color:#fff;border-color:#0f6e56}
.pane2{display:none}.pane2.on{display:block}
.pubok{background:#e7f6ef;border:1px solid #bfe6d4;border-radius:10px;padding:12px;margin-top:10px;font-family:Consolas,monospace;font-size:12px;word-break:break-all}

</style>
</head>
<body>
<div class="top">
  <h1>🔗 集成工作台</h1>
  <span class="sub">双向集成 · 一切皆配置（仅管理员）</span>
  <span style="flex:1"></span>
  <a class="btn gray" href="/desktop" style="text-decoration:none">返回工作台</a>
</div>
<div class="tabs2" id="hbtabs">
  <button class="on" data-t="build">🛠 请求构建器</button>
  <button data-t="pub">📤 发布为 API</button>
  <button data-t="mgr">📋 已发布管理</button>
  <button data-t="hook">🪝 Webhook 接收</button>
  <button data-t="sched">⏰ 同步调度</button>
  <button data-t="lib">📥 接口库（编辑既有）</button>
</div>
<div class="wrap pane2 on" data-w="build">
  <div>
    <div class="card">
      <h3>请求</h3>
      <div class="row">
        <select id="method" style="width:130px;font-weight:600">
          <option>GET</option><option>POST</option><option>PUT</option><option>PATCH</option><option>DELETE</option><option>HEAD</option><option>OPTIONS</option>
        </select>
        <input type="text" id="url" placeholder="https://api.example.com/v1/..." value="">
        <button class="btn" id="send">发送</button>
      </div>
      <div class="tabs">
        <button class="on" data-t="q">Query 参数</button>
        <button data-t="h">请求头</button>
        <button data-t="b">正文</button>
        <button data-t="a">身份验证</button>
      </div>
      <div class="pane on" data-p="q">
        <div id="qrows"></div>
        <button class="btn gray sm" onclick="hbAdd('q')">＋ 参数</button>
      </div>
      <div class="pane" data-p="h">
        <div id="hrows"></div>
        <button class="btn gray sm" onclick="hbAdd('h')">＋ 请求头</button>
      </div>
      <div class="pane" data-p="b">
        <label class="fld">正文类型</label>
        <select id="btype" style="width:200px"><option value="json">JSON</option><option value="text">纯文本</option><option value="form">表单</option></select>
        <label class="fld">正文内容</label>
        <textarea id="body" placeholder='{"key":"value"}'></textarea>
      </div>
      <div class="pane" data-p="a">
        <label class="fld">鉴权方式</label>
        <select id="atype" style="width:240px" onchange="hbAuth()">
          <option value="none">无</option>
          <option value="bearer">Bearer 令牌</option>
          <option value="basic">Basic 认证</option>
          <option value="api_key">API Key（自定义头）</option>
        </select>
        <div id="apane"></div>
        <div class="hint">🔒 密钥只填【环境变量名】（如 XF_SAP_TOKEN），明文存在服务器环境里，不落库、不回显。</div>
      </div>
    </div>
    <div class="card">
      <h3>💾 存为对接契约</h3>
      <div class="row">
        <select id="srcname" style="width:220px">
          <option value="">— 新建源系统名 —</option>
          <?php foreach ($srcs as $s) { echo '<option>' . htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8') . '</option>'; } ?>
        </select>
        <input type="text" id="srcnew" placeholder="或输入新源系统名">
        <button class="btn gray" id="save">保存契约</button>
      </div>
      <div class="hint">保存后出现在「集成中心 → 外部对接」与适配器链里；外部数据仍只进原生湖（对接只读铁律）。</div>
    </div>
  </div>
  <div>
    <div class="card">
      <h3>响应 <span id="respmeta" class="mut"></span></h3>
      <div id="respbody" style="text-align:center;color:#bbb;padding:40px 0">暂无响应 —— 左侧填好请求后点「发送」</div>
      <div id="respheaders"></div>
    </div>
  </div>
</div>
<div class="wrap pane2" data-w="pub">
  <div class="card" style="max-width:760px;margin:0 auto">
    <h3>📤 发布我方数据为 API</h3>
    <label class="fld">API 编码（大写字母数字·如 MAT_LIST）</label>
    <input type="text" id="pub-code" placeholder="MAT_LIST">
    <label class="fld">只读 SQL（必须 SELECT 开头·试跑预检后发布）</label>
    <textarea id="pub-sql" placeholder="SELECT code, name FROM app_defs ORDER BY id"></textarea>
    <div class="row" style="margin-top:10px"><button class="btn" id="pub-go">发布</button></div>
    <div id="pub-result"></div>
  </div>
</div>
<div class="wrap pane2" data-w="mgr">
  <div class="card" style="max-width:900px;margin:0 auto">
    <h3>📋 已发布 API（<span id="mgr-n">0</span>）<button class="btn gray sm" style="float:right" onclick="mgrLoad()">刷新</button></h3>
    <div id="mgr-list">加载中…</div>
  </div>
</div>
<div class="wrap pane2" data-w="hook">
  <div class="card" style="max-width:860px;margin:0 auto">
    <h3>🪝 Webhook 接收端点</h3>
    <div class="row"><input type="text" id="hk-code" placeholder="编码（小写·如 sap_push）" style="flex:1"><button class="btn" id="hk-create">创建</button></div>
    <div id="hk-result"></div>
    <div class="hdr" style="margin-top:12px">已有 Hook</div>
    <div id="hk-list">加载中…</div>
    <div class="hint">对方推送：POST /api/hook/&lt;code&gt;，带 X-Hook-Ts（Unix秒）+ X-Hook-Sign=HMAC-SHA256(secret, ts+'.'+body)。数据只进收件箱（pending），人工确认才进业务库（对接只读铁律）。</div>
  </div>
</div>
<div class="wrap pane2" data-w="sched">
  <div class="card" style="max-width:900px;margin:0 auto">
    <h3>⏰ 同步调度（对接既有 sync_schedules）</h3>
    <div class="row">
      <select id="sc-cid" style="width:220px"><option value="">— 选契约 —</option></select>
      <input type="text" id="sc-name" placeholder="调度名" style="width:160px">
      <input type="text" id="sc-cron" placeholder="cron（0 2 * * *）" style="width:150px">
      <button class="btn" id="sc-create">创建</button>
    </div>
    <div id="sc-list">加载中…</div>
  </div>
</div>
<div class="wrap pane2" data-w="lib">
  <div class="card" style="max-width:980px;margin:0 auto">
    <h3>📥 接口库 —— 契约里的既有接口（点「载入」回填左侧构建器·可编辑）<button class="btn gray sm" style="float:right" onclick="libLoad()">刷新</button></h3>
    <div id="lib-list">加载中…</div>
  </div>
</div><script src="/assets/http-builder.js<?= $v('http-builder.js') ?>"></script>
</body>
</html>
