<?php
/* ============================================================================
 * 查询分析器（DB Admin）· 路由与页面（2026-09-23 掘其用 · 老路拍板 P1）
 * ── 定位：**仅数据库超级管理员**使用的直连库工具（**含增删改查**）
 * ── 四道闸：①平台会话 ②角色(admin) ③**二次密码**（会话 15 分钟）④审计（每条 SQL 留痕）
 * ── 凭据：`config/dbadmin.ini`（md5）· pgsql 迁移后路已预留（方言层下沉）
 * ── 说明：本文件只做"路由 + 渲染 + 调 core/DbAdmin"；**不拼任何方言 SQL**。
 * ============================================================================ */

require_once __DIR__ . '/../core/DbAdmin.php';

/* ---------------- AJAX API ---------------- */
if ($path === '/api/dbadmin' && ($method === 'GET' || $method === 'POST')) {
    header('Content-Type: application/json; charset=utf-8');
    $me = currentUser();
    /* 闸① 平台会话 */
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]); }
    /* 闸② 角色（仅管理员） */
    if (($me['role'] ?? '') !== 'admin') { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅系统管理员可使用查询分析器']]); }

    $act = (string) ($_GET['act'] ?? $_POST['act'] ?? '');
    $cfg = DbAdmin::cfg();

    /* --- 状态查询（不需二次密码）--- */
    if ($act === 'status') {
        json_out(['ok' => true, 'configured' => $cfg['configured'], 'driver' => $cfg['driver'],
                  'db' => basename((string) $cfg['db_path']), 'passed' => DbAdmin::passed(),
                  'remain' => DbAdmin::remainSec(), 'grace' => DbAdmin::GRACE_SEC]);
    }
    /* --- 闸③ 二次密码 --- */
    if ($act === 'gate') {
        $pw = (string) ($_POST['password'] ?? '');
        if (!DbAdmin::verifySecondPassword($pw)) {
            DbAdmin::audit('db_gate_fail', '二次密码校验失败');
            json_out(['ok' => false, 'error' => ['code' => 'BADPASS', 'message' => '二次密码不正确']]);
        }
        DbAdmin::markPassed();
        DbAdmin::audit('db_gate_ok', '二次密码校验通过（会话 ' . DbAdmin::GRACE_SEC . ' 秒内免重验）');
        json_out(['ok' => true, 'remain' => DbAdmin::remainSec(), 'message' => '已验证']);
    }
    if ($act === 'lock') { DbAdmin::revoke(); DbAdmin::audit('db_lock', '手动锁定查询分析器'); json_out(['ok' => true]); }

    /* --- 以下动作均需二次密码在有效期内 --- */
    if (!DbAdmin::passed()) { json_out(['ok' => false, 'error' => ['code' => 'NEEDGATE', 'message' => '请先输入二次密码']]); }

    try {
        if ($act === 'tables') {
            json_out(['ok' => true, 'tables' => DbAdmin::tables(), 'driver' => $cfg['driver']]);
        }
        if ($act === 'schema') {
            json_out(['ok' => true, 'schema' => DbAdmin::schema((string) ($_POST['table'] ?? $_GET['table'] ?? ''))]);
        }
        if ($act === 'preview') {
            $lim = max(1, min(200, (int) ($_POST['limit'] ?? 50)));
            $off = max(0, (int) ($_POST['offset'] ?? 0));
            json_out(['ok' => true] + DbAdmin::preview((string) ($_POST['table'] ?? ''), $lim, $off));
        }
        if ($act === 'assess') {
            json_out(['ok' => true, 'assess' => DbAdmin::assessSql((string) ($_POST['sql'] ?? ''))]);
        }
        if ($act === 'exec') {
            $sql = (string) ($_POST['sql'] ?? '');
            $assess = DbAdmin::assessSql($sql);
            /* 危险语句需显式确认（前端二次确认后带 confirm=1） */
            if ($assess['level'] === 'danger' && (string) ($_POST['confirm'] ?? '') !== '1') {
                json_out(['ok' => false, 'error' => ['code' => 'NEEDCONFIRM', 'message' => '危险语句需二次确认：' . implode('；', $assess['reasons'])], 'assess' => $assess]);
            }
            $r = DbAdmin::exec($sql);
            json_out(['ok' => true] + $r);
        }
        /* 🤖 AI 生成 SQL（2026-09-23 扩容）*/
        if ($act === 'ai_sql') {
            $r = DbAdmin::aiSql((string) ($_POST['question'] ?? ''), (string) ($_POST['table'] ?? ''));
            json_out(['ok' => true] + $r);
        }
        /* 📊 另存报表 */
        if ($act === 'save_report') {
            $r = DbAdmin::saveReport((string) ($_POST['name'] ?? ''), (string) ($_POST['sql'] ?? ''), (string) ($_POST['note'] ?? ''));
            json_out(['ok' => true, 'message' => '报表「' . $r['name'] . '」已保存（可在报表工坊查看）'] + $r);
        }
        /* 🔌 发布为 API（仅只读）*/
        if ($act === 'publish_api') {
            $r = DbAdmin::publishApi(
                (string) ($_POST['name'] ?? ''), (string) ($_POST['code'] ?? ''),
                (string) ($_POST['sql'] ?? ''), (string) ($_POST['method'] ?? 'GET'), (string) ($_POST['note'] ?? '')
            );
            json_out(['ok' => true, 'message' => 'API 已发布：' . $r['method'] . ' ' . $r['path']] + $r);
        }
        /* 🧩 参数提取（发布 API 弹窗用）*/
        if ($act === 'params') {
            json_out(['ok' => true, 'params' => DbAdmin::extractNamedParams((string) ($_POST['sql'] ?? ''))]);
        }
    } catch (Throwable $e) {
        DbAdmin::audit('db_error', (string) ($_POST['sql'] ?? ($_POST['table'] ?? '')), ['error' => $e->getMessage()]);
        json_out(['ok' => false, 'error' => ['code' => 'ERR', 'message' => $e->getMessage()]]);
    }
    json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => '未知操作：' . $act]]);
}

/* ---------------- 页面 ---------------- */
if ($method === 'GET' && $path === '/dbadmin') {
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    if (($me['role'] ?? '') !== 'admin') { http_response_code(403); exit('仅系统管理员可使用查询分析器'); }
    $cfg = DbAdmin::cfg();
    ?>
<!DOCTYPE html><html lang="zh-CN"><head>
<script src="/assets/toast.js"></script><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>查询分析器 · <?= e((string) Config::get('brand_name', '策元工作台')) ?></title>
<style>
@import url(/assets/tokens.css);
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;height:100vh;display:flex;flex-direction:column}
.hdr{padding:10px 16px;background:var(--white);border-bottom:1px solid var(--line);display:flex;align-items:center;gap:14px}
.hdr h1{font-size:16px}
.badge{font-size:11px;padding:2px 8px;border-radius:8px;background:#fee2e2;color:#b91c1c;font-weight:600}
.badge.ok{background:#dcfce7;color:#15803d}
.badge.info{background:#e1f5ee;color:var(--brand)}
.spacer{flex:1}
button{padding:6px 12px;border-radius:8px;border:none;cursor:pointer;font-size:12.5px;background:#eef0ec;color:#444}
.b-pri{background:var(--brand);color:var(--white)}
.b-danger{background:#b91c1c;color:#fff}
.wrap{flex:1;display:flex;min-height:0}
.side{width:260px;background:var(--white);border-right:1px solid var(--line);display:flex;flex-direction:column;min-height:0}
.side .sch{padding:8px}
.side input{width:100%;padding:6px 8px;border:1px solid var(--line);border-radius:8px;font-size:12.5px}
.tlist{flex:1;overflow:auto}
.titem{padding:6px 12px;font-size:12.5px;cursor:pointer;display:flex;justify-content:space-between;gap:8px;border-bottom:1px solid #f2f0ea}
.titem:hover{background:#f6f5f1}
.titem.on{background:#e1f5ee;color:var(--brand);font-weight:600}
.titem .n{color:var(--sub);font-size:11px;font-variant-numeric:tabular-nums}
.main{flex:1;display:flex;flex-direction:column;min-height:0}
.editor{padding:10px;display:flex;flex-direction:column;gap:8px;border-bottom:1px solid var(--line);background:var(--white)}
textarea{width:100%;height:120px;padding:10px;border:1px solid var(--line);border-radius:10px;font-family:Consolas,monospace;font-size:13px;resize:vertical;background:var(--white)}
.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.hint{font-size:11.5px;color:var(--sub)}
.result{flex:1;overflow:auto;padding:10px}
table{width:100%;border-collapse:collapse;background:var(--white);border:1px solid var(--line);border-radius:10px;overflow:hidden;font-size:12.5px}
th,td{text-align:left;padding:6px 10px;border-bottom:1px solid var(--line);white-space:nowrap;max-width:420px;overflow:hidden;text-overflow:ellipsis}
th{background:#f6f5f1;position:sticky;top:0}
.msg{padding:10px 12px;border-radius:10px;font-size:13px}
.msg.ok{background:#dcfce7;color:#15803d}
.msg.err{background:#fee2e2;color:#b91c1c}
.msg.warn{background:#fef3c7;color:#92400e}
.gate-mask{position:fixed;inset:0;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;z-index:99}
.gate{background:var(--white);border-radius:14px;padding:22px;width:380px}
.gate h3{font-size:15px;margin-bottom:6px}
.gate input{width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px;margin:10px 0;font-size:14px}
/* ── 2026-09-23 能力扩容样式 ── */
.ai-box{display:flex;gap:8px;align-items:center;background:#f6f5f1;border:1px solid var(--line);border-radius:10px;padding:8px 10px}
.ai-box input{flex:1;border:none;background:transparent;font-size:13px;outline:none}
.tabs-bar{display:flex;gap:4px;border-bottom:1px solid var(--line);margin-bottom:8px}
.tabs-bar button{background:transparent;border:none;border-bottom:2px solid transparent;border-radius:0;padding:6px 12px;font-size:12.5px;color:var(--sub)}
.tabs-bar button.on{color:var(--brand);border-bottom-color:var(--brand);font-weight:600}
.modal-mask{position:fixed;inset:0;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;z-index:98}
.modal{background:var(--white);border-radius:14px;padding:18px;width:520px;max-height:86vh;overflow:auto}
.modal h3{font-size:15px;margin-bottom:10px}
.modal label{display:block;font-size:12px;margin:8px 0 4px}
.modal input,.modal textarea,.modal select{width:100%;padding:7px 9px;border:1px solid var(--line);border-radius:8px;font-size:13px;background:var(--white)}
.modal .row-end{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
.hist-item{padding:6px 10px;border-bottom:1px solid var(--line);font-size:12px;cursor:pointer;font-family:Consolas,monospace;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.hist-item:hover{background:#f6f5f1}
</style></head><body>
<div class="hdr">
  <h1>🗄 查询分析器</h1>
  <span class="badge info" id="drv"><?= e((string) $cfg['driver']) ?></span>
  <span class="badge" id="gateBadge">🔒 未验证</span>
  <span class="hint" id="dbname"><?= e(basename((string) $cfg['db_path'])) ?></span>
  <span class="spacer"></span>
  <span class="hint">⚠️ 超级权限 · 所有操作全量留痕</span>
  <button id="btnLock" onclick="lockIt()">🔒 立即锁定</button>
</div>
<div class="wrap">
  <div class="side">
    <div class="sch"><input id="tsearch" type="search" placeholder="🔍 过滤表名" oninput="renderTables()" autocomplete="off" name="dbadmin-tfilter" readonly onfocus="this.removeAttribute('readonly')"></div>
    <div class="tlist" id="tlist"></div>
  </div>
  <div class="main">
    <div class="editor">
      <!-- 🤖 AI 生成 SQL（2026-09-23 扩容·老路令） -->
      <div class="ai-box">
        <span style="font-size:13px">🤖</span>
        <input id="aiQ" placeholder="用大白话说你想查什么（如：列出最近 10 个用户及其角色）…" autocomplete="off" name="dbadmin-aiq"
               onkeydown="if(event.key==='Enter'){event.preventDefault();aiGen();}">
        <button class="b-pri" onclick="aiGen()">✨ AI 生成 SQL</button>
      </div>
      <textarea id="sql" placeholder="输入 SQL（Ctrl+Enter 执行）
例：SELECT * FROM portal_users LIMIT 10
增删改查均可；危险语句会要求二次确认"></textarea>
      <div class="row">
        <button class="b-pri" onclick="runSql()">▶ 执行 (Ctrl+Enter)</button>
        <button onclick="assessIt()">🔍 语句评估</button>
        <button onclick="formatSql()">🎨 美化</button>
        <button onclick="clearSql()">清空</button>
        <button onclick="openSaveReport()">📊 另存报表</button>
        <button onclick="openPublishApi()">🔌 发布为 API</button>
        <button onclick="toggleHistory()">📚 历史记录 (<span id="histCount">0</span>)</button>
        <span class="spacer"></span>
        <span class="hint" id="stat"></span>
      </div>
      <div id="assessBox"></div>
      <div id="aiBox"></div>
    </div>
    <!-- 三视图：结果 / 消息 / 结构 -->
    <div style="padding:0 10px">
      <div class="tabs-bar">
        <button id="tb-result" class="on" onclick="showView('result')">结果</button>
        <button id="tb-msg" onclick="showView('msg')">消息</button>
        <button id="tb-schema" onclick="showView('schema')">结构</button>
      </div>
    </div>
    <div class="result" id="result"><div class="msg">选择左侧表查看数据，或直接写 SQL 执行。</div></div>
    <div class="result" id="msgView" style="display:none"></div>
    <div class="result" id="schemaView" style="display:none"></div>
    <div class="result" id="histView" style="display:none"></div>
  </div>
</div>

<!-- 📊 另存报表弹窗 -->
<div class="modal-mask" id="rptMask" style="display:none">
  <div class="modal">
    <h3>📊 另存为报表</h3>
    <div class="hint" style="font-size:11.5px;color:var(--sub);margin-bottom:6px">仅允许把**只读查询**另存为报表；保存后可在「报表工坊」查看。</div>
    <label>报表名称</label><input id="rptName" placeholder="如：用户角色清单" autocomplete="off">
    <label>说明（可选）</label><input id="rptNote" placeholder="用途备注" autocomplete="off">
    <label>SQL（只读）</label><textarea id="rptSql" rows="4" readonly></textarea>
    <div class="row-end">
      <button onclick="document.getElementById('rptMask').style.display='none'">取消</button>
      <button class="b-pri" onclick="doSaveReport()">💾 保存报表</button>
    </div>
  </div>
</div>

<!-- 🔌 发布为 API 弹窗 -->
<div class="modal-mask" id="apiMask" style="display:none">
  <div class="modal">
    <h3>🔌 发布为 API</h3>
    <div class="hint" style="font-size:11.5px;color:var(--red-2);margin-bottom:6px">🔒 仅允许发布**只读查询（SELECT/WITH）** —— 写操作接口禁止发布（防外网可写库后门）。</div>
    <label>API 名称</label><input id="apiName" placeholder="如：用户角色清单接口" autocomplete="off">
    <label>编码（生成路径 /api/dbq/&lt;编码&gt;）</label><input id="apiCode" placeholder="如：user_role_list" autocomplete="off">
    <label>方法</label>
    <select id="apiMethod"><option value="GET">GET</option><option value="POST">POST</option></select>
    <label>检测到的参数（:参数名 语法）</label>
    <div id="apiParams" class="hint" style="font-size:11.5px;color:var(--sub)"></div>
    <label>SQL（只读）</label><textarea id="apiSql" rows="4" readonly></textarea>
    <div class="row-end">
      <button onclick="document.getElementById('apiMask').style.display='none'">取消</button>
      <button class="b-pri" onclick="doPublishApi()">🚀 发布</button>
    </div>
  </div>
</div>

<div class="gate-mask" id="gateMask" style="display:none">
  <div class="gate">
    <h3>🔐 二次密码验证</h3>
    <div class="hint">查询分析器为超级权限工具，需输入<b>二次密码</b>（配置于后端 ini）。<br>验证后 <?= (int) (DbAdmin::GRACE_SEC / 60) ?> 分钟内免重验。</div>
    <input type="password" id="gatePw" placeholder="二次密码" autocomplete="off" onkeydown="if(event.key==='Enter')doGate()">
    <div class="row" style="justify-content:flex-end">
      <button onclick="document.getElementById('gateMask').style.display='none'">取消</button>
      <button class="b-pri" onclick="doGate()">验证</button>
    </div>
    <div id="gateErr" class="msg err" style="display:none;margin-top:8px"></div>
  </div>
</div>

<script>
var CFG = <?= json_encode(['configured' => $cfg['configured'], 'driver' => $cfg['driver'], 'passed' => DbAdmin::passed(), 'remain' => DbAdmin::remainSec()], JSON_UNESCAPED_UNICODE) ?>;
var TABLES = [], CURRENT = '';
/* 🛡 防浏览器自动填充污染（2026-09-23）：autocomplete=off 对部分浏览器不可靠，
   故【首次加载时清空过滤框】（若它被 autofill 填了值）。此后用户手动输入不再清。 */
var __firstLoad = true;
function purgeAutofill(){
  if(!__firstLoad){return;}
  __firstLoad = false;
  var f=document.getElementById('tsearch');
  if(f && f.value){ f.value=''; }
}
/* 用户一旦手动输入 ⇒ 标记 dirty（此后不再自动清空） */
document.addEventListener('input', function(e){ if(e.target && e.target.id==='tsearch'){ e.target.dataset.dirty='1'; } }, true);
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function api(act,data){var fd=new FormData();fd.append('act',act);for(var k in (data||{}))fd.append(k,data[k]);
  return fetch('/api/dbadmin',{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json();});}

function setGate(on,remain){
  var b=document.getElementById('gateBadge');
  if(on){b.className='badge ok';b.textContent='🔓 已验证（剩 '+Math.round(remain/60)+' 分）';}
  else{b.className='badge';b.textContent='🔒 未验证';}
}
function needGate(){document.getElementById('gateMask').style.display='flex';document.getElementById('gatePw').focus();}
function doGate(){
  var pw=document.getElementById('gatePw').value;
  if(!pw){return;}
  api('gate',{password:pw}).then(function(j){
    if(j.ok){document.getElementById('gateMask').style.display='none';document.getElementById('gatePw').value='';
      document.getElementById('gateErr').style.display='none';setGate(true,j.remain);loadTables();}
    else{var e=document.getElementById('gateErr');e.style.display='block';e.textContent=j.error.message;DbAdminAuditFail();}
  });
}
function DbAdminAuditFail(){/* 失败已由后端留痕 */ }
function lockIt(){api('lock',{}).then(function(){setGate(false,0);document.getElementById('tlist').innerHTML='';document.getElementById('result').innerHTML='<div class="msg warn">已锁定，请重新验证二次密码。</div>';needGate();});}

function loadTables(){
  api('tables',{}).then(function(j){
    if(!j.ok){if(j.error&&j.error.code==='NEEDGATE'){needGate();return;}toast(j.error.message);return;}
    TABLES=j.tables||[];document.getElementById('drv').textContent=j.driver;
    purgeAutofill();          /* 🛡 先清 autofill 污染，再渲染 */
    renderTables();
    if(!TABLES.length){document.getElementById('tlist').innerHTML='<div class="hint" style="padding:10px">（库中无表）</div>';}
  });
}
function renderTables(){
  var box=document.getElementById('tsearch');
  /* 🛡 防自动填充（2026-09-23）：若过滤框的值来自浏览器 autofill（用户从未聚焦过），
     则忽略它 —— 否则 153 张表会被整批滤掉、误显示"（无表）"。 */
  if(box && !box.dataset.dirty && box.value){ box.value=''; }
  var kw=(box ? box.value : '').toLowerCase();
  var html=TABLES.filter(function(t){return !kw||t.name.toLowerCase().indexOf(kw)>=0;}).map(function(t){
    return '<div class="titem'+(CURRENT===t.name?' on':'')+'" onclick="openTable(\''+esc(t.name)+'\')">'+
      '<span>'+esc(t.name)+'</span><span class="n">'+(t.rows<0?'?':t.rows)+'</span></div>';
  }).join('');
  document.getElementById('tlist').innerHTML=html||'<div class="hint" style="padding:10px">（无表）</div>';
}
function openTable(name){
  CURRENT=name;
  document.getElementById('sql').value='SELECT * FROM '+name+' LIMIT 50;';
  renderTables();
  api('preview',{table:name,limit:50,offset:0}).then(function(j){
    if(!j.ok){toast(j.error.message);return;}
    renderRows(j.columns,j.rows,'表 '+name+' · 共 '+j.total+' 行（显示前 '+j.rows.length+'）');
  });
  /* 结构视图（2026-09-23 扩容）*/
  api('schema',{table:name}).then(function(j){
    if(!j.ok){ document.getElementById('schemaView').innerHTML='<div class="msg err">'+esc(j.error.message)+'</div>'; return; }
    var sc=j.schema||[];
    var h='<div class="hint" style="margin-bottom:6px">表 '+esc(name)+' 结构（'+sc.length+' 列）</div><table><thead><tr><th>列名</th><th>类型</th><th>非空</th><th>默认</th></tr></thead><tbody>';
    sc.forEach(function(c){ h+='<tr><td>'+esc(c.name)+'</td><td>'+esc(c.type)+'</td><td>'+esc(c.notnull||'')+'</td><td>'+esc(c.dflt||'')+'</td></tr>'; });
    h+='</tbody></table>';
    document.getElementById('schemaView').innerHTML=h;
  });
}
function runSql(){
  var sql=document.getElementById('sql').value.trim();
  if(!sql){toast('请输入 SQL');return;}
  api('assess',{sql:sql}).then(function(a){
    var need = a.ok && a.assess.level==='danger';
    if(need){
      var r=a.assess.reasons.join('；');
      if(!confirm('⚠️ 危险语句：\n'+r+'\n\n确认执行？')){return;}
    }
    var payload={sql:sql}; if(need){payload.confirm='1';}
    api('exec',payload).then(function(j){
      if(!j.ok){
        if(j.error.code==='NEEDGATE'){needGate();return;}
        document.getElementById('result').innerHTML='<div class="msg err">❌ '+esc(j.error.message)+'</div>';
        msgView('❌ 执行失败：'+esc(j.error.message),'err');
        showView('msg');
        histPush(sql,0,0,'error');
        return;
      }
      var a2=j.assess||{level:'safe',reasons:[]};
      if(j.kind==='select'){
        renderRows(j.columns,j.rows,'查询完成 · '+j.rows.length+' 行 · '+j.ms+' ms');
        msgView('✅ 查询成功<br>行数：<b>'+j.rows.length+'</b>　耗时：<b>'+j.ms+' ms</b>　语句评估：<b>'+esc(a2.level)+'</b>'+
                (a2.reasons&&a2.reasons.length?('<br>提示：'+esc(a2.reasons.join('；'))):''),'ok');
      } else {
        document.getElementById('result').innerHTML='<div class="msg ok">✅ 执行成功 · 影响 '+j.affected+' 行 · '+j.ms+' ms</div>';
        msgView('✅ 执行成功<br>影响行数：<b>'+j.affected+'</b>　耗时：<b>'+j.ms+' ms</b>　语句评估：<b>'+esc(a2.level)+'</b>','ok');
        loadTables();
      }
      histPush(sql, j.ms, (j.kind==='select'? j.rows.length : j.affected), j.kind);
    });
  });
}
function assessIt(){
  var sql=document.getElementById('sql').value.trim();
  if(!sql){toast('请输入 SQL');return;}
  api('assess',{sql:sql}).then(function(j){
    if(!j.ok){toast(j.error.message);return;}
    var a=j.assess, cls=a.level==='danger'?'err':(a.level==='write'?'warn':'ok');
    var txt='语句评估：'+a.level+(a.reasons.length?(' —— '+a.reasons.join('；')):'（安全只读）');
    document.getElementById('assessBox').innerHTML='<div class="msg '+cls+'">'+esc(txt)+'</div>';
  });
}
function renderRows(cols,rows,title){
  if(!rows||!rows.length){document.getElementById('result').innerHTML='<div class="msg">'+esc(title)+'（无数据）</div>';return;}
  var h='<div class="hint" style="margin-bottom:6px">'+esc(title)+'</div><table><thead><tr>';
  cols.forEach(function(c){h+='<th>'+esc(c)+'</th>';});
  h+='</tr></thead><tbody>';
  rows.forEach(function(r){h+='<tr>';cols.forEach(function(c){var v=r[c];h+='<td title="'+esc(v)+'">'+esc(v==null?'':v)+'</td>';});h+='</tr>';});
  h+='</tbody></table>';
  document.getElementById('result').innerHTML=h;
}
document.addEventListener('keydown',function(e){if((e.ctrlKey||e.metaKey)&&e.key==='Enter'){e.preventDefault();runSql();}});

/* ═══════════ 2026-09-23 掘其用 · 能力扩容（老路令） ═══════════ */

/* 三视图切换 */
function showView(v){
  ['result','msg','schema','hist'].forEach(function(k){
    var el=document.getElementById(k+(k==='result'?'':'View'));
    if(el){el.style.display=(k===v?'block':'none');}
    var tb=document.getElementById('tb-'+k);
    if(tb){tb.classList.toggle('on',k===v);}
  });
}
function msgView(html,cls){ document.getElementById('msgView').innerHTML='<div class="msg '+(cls||'')+'">'+html+'</div>'; }

/* 🎨 美化（纯前端简易格式化） */
function formatSql(){
  var ed=document.getElementById('sql');
  var s=ed.value.trim(); if(!s){return;}
  var kw=['SELECT','FROM','WHERE','AND','OR','LEFT JOIN','RIGHT JOIN','INNER JOIN','JOIN','GROUP BY','ORDER BY','HAVING','LIMIT','OFFSET','INSERT INTO','VALUES','UPDATE','SET','DELETE FROM'];
  s=s.replace(/\s+/g,' ');
  kw.forEach(function(k){
    s=s.replace(new RegExp('\\b'+k.replace(/ /g,'\\s+')+'\\b','gi'),function(m){return '\n'+m.toUpperCase();});
  });
  s=s.replace(/^\n+/,'').replace(/\n{2,}/g,'\n');
  ed.value=s;
  toast('已美化');
}

/* 清空 */
function clearSql(){ document.getElementById('sql').value=''; document.getElementById('assessBox').innerHTML=''; document.getElementById('aiBox').innerHTML=''; }

/* 📚 历史记录（localStorage · 纯前端） */
var HIST_KEY='dbadmin_history_v1';
function histLoad(){ try{ return JSON.parse(localStorage.getItem(HIST_KEY)||'[]'); }catch(e){ return []; } }
function histSave(h){ try{ localStorage.setItem(HIST_KEY, JSON.stringify(h.slice(0,50))); }catch(e){} renderHist(); }
function histPush(sql, ms, aff, kind){
  var h=histLoad();
  h.unshift({sql:sql, ms:ms||0, aff:aff||0, kind:kind||'', t:new Date().toLocaleString()});
  histSave(h);
}
function renderHist(){
  var h=histLoad();
  document.getElementById('histCount').textContent=h.length;
  document.getElementById('histView').innerHTML = h.length
    ? '<div class="hint" style="margin-bottom:6px">最近 '+h.length+' 条（点击回填编辑器）　<button onclick="histClear()" style="font-size:11px">清空历史</button></div>'+
      h.map(function(x,i){ return '<div class="hist-item" onclick="histUse('+i+')" title="'+esc(x.t)+'">'+esc(x.sql.slice(0,120))+'</div>'; }).join('')
    : '<div class="msg">暂无历史记录</div>';
}
function histUse(i){ var h=histLoad(); if(h[i]){ document.getElementById('sql').value=h[i].sql; toast('已回填'); } }
function histClear(){ localStorage.removeItem(HIST_KEY); renderHist(); toast('历史已清空'); }
function toggleHistory(){ showView('hist'); }

/* 🤖 AI 生成 SQL */
function aiGen(){
  var q=document.getElementById('aiQ').value.trim();
  if(!q){ toast('请先描述你想查什么'); return; }
  document.getElementById('aiBox').innerHTML='<div class="msg">🤖 正在生成 SQL…（把真实表结构喂给模型·防编造表名）</div>';
  api('ai_sql',{question:q, table:CURRENT}).then(function(j){
    if(!j.ok){ document.getElementById('aiBox').innerHTML='<div class="msg err">❌ '+esc(j.error.message)+'</div>'; return; }
    document.getElementById('sql').value=j.sql;
    var a=j.assess||{level:'safe',reasons:[]};
    var cls=a.level==='danger'?'err':(a.level==='write'?'warn':'ok');
    var warn=(j.warnings&&j.warnings.length)?('<br><span style="color:var(--red-2)">⚠️ 幻觉自检：'+esc(j.warnings.join('；'))+'</span>'):'';
    document.getElementById('aiBox').innerHTML='<div class="msg '+cls+'">🤖 已生成（模型 '+esc(j.model||'?')+(j.table_hint?(' · 参考表 '+esc(j.table_hint)):'')+
      '）· 评估 '+esc(a.level)+(a.reasons.length?(' —— '+esc(a.reasons.join('；'))):'')+warn+'<br><span style="font-size:11px">⚠️ 仅填入编辑器，请确认后再执行（AI 只出草案）</span></div>';
  });
}

/* 📊 另存报表 */
function openSaveReport(){
  var sql=document.getElementById('sql').value.trim();
  if(!sql){ toast('请先输入 SQL'); return; }
  api('assess',{sql:sql}).then(function(a){
    if(a.ok && a.assess.level!=='safe'){ toast('仅允许把只读查询另存为报表（当前 '+a.assess.level+'）'); return; }
    document.getElementById('rptSql').value=sql;
    document.getElementById('rptName').value='';
    document.getElementById('rptNote').value='';
    document.getElementById('rptMask').style.display='flex';
    document.getElementById('rptName').focus();
  });
}
function doSaveReport(){
  var n=document.getElementById('rptName').value.trim();
  if(!n){ toast('请填写报表名称'); return; }
  api('save_report',{name:n, sql:document.getElementById('rptSql').value, note:document.getElementById('rptNote').value}).then(function(j){
    document.getElementById('rptMask').style.display='none';
    if(j.ok){ toast(j.message); } else { toast(j.error.message); }
  });
}

/* 🔌 发布为 API */
function openPublishApi(){
  var sql=document.getElementById('sql').value.trim();
  if(!sql){ toast('请先输入 SQL'); return; }
  api('assess',{sql:sql}).then(function(a){
    if(a.ok && a.assess.level!=='safe'){
      toast('🔒 仅允许发布只读查询（SELECT/WITH）—— 写操作接口禁止发布'); return;
    }
    var tb=(sql.match(/(?:FROM|INTO|UPDATE)\s+([a-zA-Z_][a-zA-Z0-9_]*)/i)||[])[1]||'';
    document.getElementById('apiCode').value=tb?tb.toLowerCase()+'_list':'';
    document.getElementById('apiSql').value=sql;
    document.getElementById('apiName').value='';
    api('params',{sql:sql}).then(function(p){
      var ps=(p.ok&&p.params&&p.params.length)?p.params:[];
      document.getElementById('apiParams').innerHTML = ps.length
        ? '检测到 '+ps.length+' 个参数：'+ps.map(function(x){return '<code>:'+esc(x)+'</code>';}).join(' ')
        : '未检测到参数占位符（可在 SQL 中用 <code>:参数名</code> 语法）';
    });
    document.getElementById('apiMask').style.display='flex';
    document.getElementById('apiName').focus();
  });
}
function doPublishApi(){
  var n=document.getElementById('apiName').value.trim();
  var c=document.getElementById('apiCode').value.trim();
  if(!n||!c){ toast('请填写 API 名称与编码'); return; }
  api('publish_api',{name:n, code:c, sql:document.getElementById('apiSql').value, method:document.getElementById('apiMethod').value}).then(function(j){
    document.getElementById('apiMask').style.display='none';
    if(j.ok){ toast(j.message); } else { toast(j.error.message); }
  });
}

/* 启动 */
if(!CFG.configured){
  document.getElementById('result').innerHTML='<div class="msg warn">⚠️ 尚未配置二次密码。请运行 <code>D:\\wnmp\\config\\setup-dbadmin.bat</code> 生成 <code>dbadmin.ini</code>。</div>';
} else if(CFG.passed){ setGate(true,CFG.remain); loadTables(); renderHist(); }
else { needGate(); }
</script></body></html>
    <?php
    exit;
}
