<?php
/**
 * routes/masterdata.php — 主数据管理（页面 + API）
 * P1 主数据建设 · 对标 GB/T 47854-2026：编码生成 + 生命周期状态机 + 版本/历史
 * 页面：GET /master-data · API：/api/masterdata*
 */
require_once __DIR__ . '/../core/MasterDataService.php';

/* ---------- 主数据管理页面 ---------- */
if ($method === 'GET' && ($path === '/master-data' || $path === '/master-data/')) {
    $me = currentUser();
    if (!$me) { header('Location: /login'); exit; }
    $isAdmin = isAdmin($me);
    $cats = MasterDataService::PREFIX;
    $catOptions = '';
    foreach ($cats as $k => $pfx) { $catOptions .= '<option value="' . $k . '">' . $k . ' (' . rtrim($pfx, '-') . ')</option>'; }
    $statusOptions = '';
    foreach (['draft', 'pending', 'active', 'retired'] as $s) { $statusOptions .= '<option value="' . $s . '">' . $s . '</option>'; }
    echo '<!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>主数据管理 · 鲜锋</title>';
    echo '<link rel="stylesheet" href="/assets/css/controls.css">';
    echo '<link rel="stylesheet" href="/assets/portal.css">';
    echo '<script src="/assets/toast.js"></script></head><body style="background:var(--bg);padding:20px">';
    echo '<div style="max-width:1100px;margin:0 auto">';
    echo '<div style="display:flex;align-items:center;gap:12px;margin-bottom:12px"><h2 style="margin:0">🗂️ 主数据管理</h2><span style="font-size:12px;color:var(--sub)">对标 GB/T 47854-2026 · 统一编码 + 生命周期</span></div>';
    // 🆕 状态统计条（2026-08-16）：草稿/待审/在用/停用一眼看
    $stCnt = ['draft' => 0, 'pending' => 0, 'active' => 0, 'retired' => 0];
    try {
        foreach (Database::pdo()->query("SELECT status, COUNT(*) c FROM master_data GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            if (isset($stCnt[$sr['status']])) { $stCnt[$sr['status']] = (int) $sr['c']; }
        }
    } catch (Throwable $e) {}
    $stTxt = ['draft' => '草稿', 'pending' => '待审', 'active' => '在用', 'retired' => '停用'];
    $stClr = ['draft' => 'var(--gray-3)', 'pending' => '#C9A227', 'active' => 'var(--brand)', 'retired' => 'var(--red-2)'];
    echo '<div style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap">';
    foreach ($stTxt as $sk => $tl) {
        echo '<span style="flex:1 1 120px;min-width:110px;display:flex;align-items:center;gap:8px;background:var(--white);border:1px solid var(--line);border-radius:10px;padding:8px 12px;font-size:12px;cursor:pointer" onclick="document.getElementById(\'f-status\').value=\'' . $sk . '\';load()" title="点击按此状态筛选">'
            . '<b style="font-size:18px;color:' . $stClr[$sk] . '">' . $stCnt[$sk] . '</b><span style="color:var(--sub)">' . $tl . '</span></span>';
    }
    echo '</div>';
    // 筛选栏
    echo '<div class="f-row" style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap">';
    echo '<select id="f-cat" class="sel" style="min-width:140px"><option value="">全部类别</option>' . $catOptions . '</select>';
    echo '<select id="f-status" class="sel" style="min-width:110px"><option value="">全部状态</option>' . $statusOptions . '</select>';
    echo '<input id="f-kw" class="inp" placeholder="🔍 搜索编码/名称…" style="min-width:220px">';
    echo '<button class="btn" onclick="load()">查询</button>';
    if ($isAdmin) {
        echo '<div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;align-items:center">';
        echo '<select id="n-cat" class="sel" style="min-width:130px"><option value="">类别…</option>' . $catOptions . '</select>';
        /* 🧬 本体分类（引用策元本体 · 外挂只读库 · 2026-09-17 掘其用 S3）
           口径：类别(category)是本地枚举(编码前缀用)；**本体分类(category_code)引用策元本体** —— 两者并存不冲突。
           数据来自 ExternalRef（跨引擎只读），策元不可达时本选择器自动降级为空 + 提示，不影响原有新建流程。 */
        $ontoOpts = '';
        $ontoErr = '';
        try {
            require_once __DIR__ . '/../core/ExternalRef.php';
            foreach (ExternalRef::options('mat') as $o) {
                if (($o['code'] ?? '') === '') { continue; }
                $ontoOpts .= '<option value="' . htmlspecialchars($o['code'], ENT_QUOTES) . '">' . htmlspecialchars($o['path'] ?: $o['name'], ENT_QUOTES) . '</option>';
            }
        } catch (Throwable $e) { $ontoErr = $e->getMessage(); }
        echo '<select id="n-onto" class="sel" style="min-width:190px" title="引用策元本体分类（只读外挂库）">'
            . '<option value="">本体分类（可选）…</option>' . $ontoOpts . '</select>';
        if ($ontoOpts === '') {
            echo '<span style="font-size:11px;color:var(--red-2,#b91c1c)" title="' . htmlspecialchars($ontoErr ?: '策元不可达', ENT_QUOTES) . '">⚠ 本体引用不可用</span>';
        }
        echo '<input id="n-name" class="inp" placeholder="主数据名称" style="min-width:160px">';
        echo '<input id="n-owner" class="inp" placeholder="责任人" style="min-width:110px">';
        echo '<button class="btn" id="ai-suggest-btn" onclick="aiSuggestCat()">🤖 AI 建议类别</button>';
        echo '<button class="btn-p" onclick="createMd()">＋ 新建</button>';
        echo '</div>';
    }
    echo '</div>';
    echo '<table class="subtable" id="md-table"><thead><tr><th>编码</th><th>名称</th><th>类别</th><th>状态</th><th>版本</th><th>责任人</th><th>更新时间</th><th>操作</th></tr></thead><tbody></tbody></table>';
    echo '<div id="hist-box" style="margin-top:14px;font-size:12px;color:var(--sub);white-space:pre-wrap"></div>';
    echo '<script>
    function esc(s){return String(s==null?"":s).replace(/&/g,"&amp;").replace(/</g,"&lt;").replace(/>/g,"&gt;");}
    function load(){
      var c=document.getElementById("f-cat").value,s=document.getElementById("f-status").value,k=document.getElementById("f-kw").value;
      fetch("/api/masterdata?category="+encodeURIComponent(c)+"&status="+encodeURIComponent(s)+"&kw="+encodeURIComponent(k)).then(r=>r.json()).then(j=>{
        var tb=document.querySelector("#md-table tbody");tb.innerHTML="";
        (j.data||[]).forEach(function(m){
          var tr=document.createElement("tr");
          var ops="";
          if('.json_encode($isAdmin ? 1 : 0, JSON_UNESCAPED_UNICODE).'){
            if(m.status==="draft")ops+=\'<button class="btn" onclick="trans(\'+m.id+\',&#39;pending&#39;)">申请</button> \';
            if(m.status==="pending")ops+=\'<button class="btn-p" onclick="trans(\'+m.id+\',&#39;active&#39;)">发布</button> \';
            if(m.status==="active")ops+=\'<button class="btn" onclick="trans(\'+m.id+\',&#39;pending&#39;)">变更</button> <button class="btn" onclick="trans(\'+m.id+\',&#39;retired&#39;)">停用</button> \';
            ops+=\'<button class="btn btn-g" onclick="hist(\'+m.id+\')">历史</button>\';
          }
          tr.innerHTML=\'<td>\'+esc(m.code)+\'</td><td>\'+esc(m.name)+\'</td><td>\'+esc(m.category)+\'</td><td>\'+esc(m.status)+\'</td><td>\'+m.version+\'</td><td>\'+esc(m.owner)+\'</td><td>\'+esc(m.updated_at||m.created_at)+\'</td><td>\'+ops+\'</td>\';
          tb.appendChild(tr);
        });
      });
    }
    /* P4 AI 智能归类（草案→人工确认范式 · 2026-08-18）：AI 建议填类别→高亮→手改/确认后清 */
    function aiSuggestCat(){
      var name=document.getElementById("n-name").value.trim();
      if(!name){toast("请先填写主数据名称",1);return;}
      var btn=document.getElementById("ai-suggest-btn"),old=btn.textContent;
      btn.textContent="⏳ AI 判断中...";btn.disabled=true;
      fetch("/api/masterdata/suggest-category?name="+encodeURIComponent(name)).then(r=>r.json()).then(j=>{
        if(j.ok){
          var sel=document.getElementById("n-cat");
          sel.value=j.category; sel.classList.add("ai-draft"); /* 草案高亮 */
          toast(j.label+"（置信度 "+(Math.round(j.confidence*100))+"%）",0);
        } else { toast(j.error||"AI 无法归类，请人工选择",1); }
      }).catch(function(){toast("AI 归类请求失败，请人工选择",1);}).finally(function(){
        btn.textContent=old;btn.disabled=false;
      });
    }
    /* 手改类别 = 人工接管，清草案高亮 */
    (function(){ var sel=document.getElementById("n-cat"); if(sel){ sel.addEventListener("change",function(){ sel.classList.remove("ai-draft"); }); } })();
    function createMd(){
      var cat=document.getElementById("n-cat").value,name=document.getElementById("n-name").value,owner=document.getElementById("n-owner").value;
      var onto=document.getElementById("n-onto")?document.getElementById("n-onto").value:"";   /* 🧬 本体分类（引用策元·可选） */
      if(!cat||!name){toast("类别与名称必填",1);return;}
      fetch("/api/masterdata",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({category:cat,name:name,owner:owner,category_code:onto})}).then(r=>r.json()).then(j=>{
        /* P4：成功=人工确认（清草案高亮落库）；失败保留草案 */
        if(j.ok){ document.getElementById("n-cat").classList.remove("ai-draft"); toast("✅ 已创建 "+j.code+(j.category_code?(" · 本体分类 "+j.category_code):""),0);document.getElementById("n-name").value="";load(); }
        else toast(j.error||"失败",1);
      }).catch(function(){toast("请求失败",1);});
    }
    function trans(id,to){
      if(!confirm("确认执行状态流转 → "+to+"？"))return;
      fetch("/api/masterdata/transition",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({id:id,to:to})}).then(r=>r.json()).then(j=>{toast(j.ok?"✅ "+j.code+" → "+to:(j.error||"失败"),j.ok?0:1);if(j.ok)load();});
    }
    function hist(id){
      fetch("/api/masterdata/"+id).then(r=>r.json()).then(j=>{
        var h=(j.data&&j.data.history)?JSON.parse(j.data.history):[];
        document.getElementById("hist-box").textContent="变更历史 #"+id+"：\n"+h.map(function(x){return "["+x.at+"] "+x.action+" v"+x.version+(x.note?" "+JSON.stringify(x.note):"")+(x.by?" 由"+x.by:"")}).join("\n");
      });
    }
    load();
    </script>';
    echo '</div></body></html>';
    return;
}

/* ---------- API：列表 ---------- */
if ($method === 'GET' && $path === '/api/masterdata') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $category = (string) ($_GET['category'] ?? '');
    $status = (string) ($_GET['status'] ?? '');
    $kw = trim((string) ($_GET['kw'] ?? ''));
    $pdo = Database::pdo();
    $sql = 'SELECT * FROM master_data WHERE 1=1';
    $params = [];
    if ($category !== '') { $sql .= ' AND category=?'; $params[] = $category; }
    if ($status !== '') { $sql .= ' AND status=?'; $params[] = $status; }
    if ($kw !== '') { $sql .= ' AND (code LIKE ? OR name LIKE ?)'; $params[] = '%' . $kw . '%'; $params[] = '%' . $kw . '%'; }
    $sql .= ' ORDER BY id DESC LIMIT 500';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    json_out(['ok' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    return;
}

/* ---------- API：详情（含历史） ---------- */
if ($method === 'GET' && preg_match('#^/api/masterdata/(\d+)$#', $path, $m)) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $row = MasterDataService::get(Database::pdo(), (int) $m[1]);
    json_out($row ? ['ok' => true, 'data' => $row] : ['ok' => false, 'error' => '不存在']);
    return;
}

/* ---------- API：AI 智能归类（P4 · GET 无副作用 · 草案→人工确认） ---------- */
if ($method === 'GET' && $path === '/api/masterdata/suggest-category') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $name = trim((string) ($_GET['name'] ?? ''));
    if ($name === '') { json_out(['ok' => false, 'error' => '名称不能为空']); }
    json_out(MasterDataService::suggestCategory(Database::pdo(), $name));
    return;
}

/* ---------- API：新建 ---------- */
if ($method === 'POST' && $path === '/api/masterdata') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $category = (string) ($in['category'] ?? '');
    $name = (string) ($in['name'] ?? '');
    $owner = (string) ($in['owner'] ?? '');
    $categoryCode = (string) ($in['category_code'] ?? '');   /* 🧬 本体分类（引用策元·可选） */
    json_out(MasterDataService::create(Database::pdo(), $category, $name, $owner, (string) ($me['username'] ?? ''), $categoryCode));
    return;
}

/* ---------- API：状态流转 ---------- */
if ($method === 'POST' && $path === '/api/masterdata/transition') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($in['id'] ?? 0);
    $to = (string) ($in['to'] ?? '');
    $note = (string) ($in['note'] ?? '');
    json_out(MasterDataService::transition(Database::pdo(), $id, $to, (string) ($me['username'] ?? ''), $note));
    return;
}

/* ---------- API：质量报告 ---------- */
if ($method === 'GET' && $path === '/api/masterdata/quality') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'data' => MasterDataService::qualityReport(Database::pdo())]);
    return;
}
/* ---------- API：修改（active 拒绝，提示先转 pending 变更申请） ---------- */
if ($method === 'POST' && $path === '/api/masterdata/update') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(MasterDataService::update(Database::pdo(), (int) ($in['id'] ?? 0), (string) ($in['name'] ?? ''), (string) ($in['owner'] ?? '')));
    return;
}
/* ---------- API：一致性检查 ---------- */
if ($method === 'GET' && $path === '/api/masterdata/consistency') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'data' => MasterDataService::consistencyCheck(Database::pdo())]);
    return;
}