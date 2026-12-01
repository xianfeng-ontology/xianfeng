<?php
/* ============================================================
 * 知识库（/knowledge · F10 战役）
 * - 统一语料库：审批批复（人脑决策样本）/ 表单记录 / 文档
 * - 检索 RAG：bigram 匹配 + 权重 + 使用沉淀（自进化）
 * - 能力：浏览 / 检索 / 上传文档 / 同步语料 / 删除
 * ============================================================ */

if ($path === '/knowledge' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    require_once __DIR__ . '/../core/KbService.php';
    $stats = KbService::stats();
    $dtype = trim((string) ($_GET['dtype'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $pdo = Database::pdo();
    if ($q !== '') {
        $docs = KbService::search($q, 20);
    } else {
        $sql = 'SELECT id, dtype, source, title, content, weight, used_count, created_at FROM kb_docs';
        $args = [];
        if ($dtype !== '') { $sql .= ' WHERE dtype=?'; $args[] = $dtype; }
        $sql .= ' ORDER BY id DESC LIMIT 20';
        $st = $pdo->prepare($sql); $st->execute($args);
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $typeNames = ['approval' => '🫀 审批批复', 'form' => '📝 表单记录', 'doc' => '📄 文档'];
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📚 知识库 · 鲜锋工作台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/knowledge-page.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="wrap">
  <h1>📚 知识库</h1>
  <div class="sub">统一语料库：审批批复（人脑决策样本）· 表单记录 · 文档 —— 检索结果自动注入 AI 填充 / 数字员工（RAG），使用越多越聪明（自进化）</div>

  <div class="grid">
    <div class="stat"><b><?= $stats['total'] ?></b><span>总语料</span></div>
    <div class="stat"><b style="color:var(--red-2)"><?= $stats['by_type']['approval'] ?? 0 ?></b><span>审批批复</span></div>
    <div class="stat"><b style="color:var(--brand2)"><?= $stats['by_type']['form'] ?? 0 ?></b><span>表单记录</span></div>
    <div class="stat"><b style="color:var(--brand)"><?= $stats['by_type']['doc'] ?? 0 ?></b><span>文档</span></div>
    <div class="stat"><b><?= $stats['used'] ?></b><span>累计使用</span></div>
  </div>

  <div class="card"><h3>🔍 检索（RAG 数据源）</h3>
    <div class="search">
      <input id="kb-q" placeholder="输入关键词，如：配方 审批 驳回 成本…" value="<?= htmlspecialchars($q, ENT_QUOTES) ?>" onkeydown="if(event.key==='Enter')location.href='/knowledge?q='+encodeURIComponent(this.value)">
      <button class="btn" onclick="location.href='/knowledge?q='+encodeURIComponent(document.getElementById('kb-q').value)">检索</button>
      <button class="btn btn-g" onclick="location.href='/knowledge'">全部</button>
      <button class="btn btn-g" onclick="kbSync()">🔄 同步语料</button>
    </div>
    <div style="font-size:11px;color:var(--sub)"><?= $q !== '' ? '检索「' . htmlspecialchars($q, ENT_QUOTES) . '」命中 ' . count($docs) . ' 条：' : '最近 ' . count($docs) . ' 条：' ?></div>
  </div>

  <div class="card"><h3>📋 语料列表</h3>
    <table><tr><th>类型</th><th>标题</th><th>内容摘要</th><th>权重</th><th>使用</th><th></th></tr>
    <?php foreach ($docs as $d): ?>
    <tr>
      <td><span class="badge <?= 'b-' . $d['dtype'] ?>"><?= $typeNames[$d['dtype']] ?? $d['dtype'] ?></span></td>
      <td style="max-width:180px;font-weight:500"><?= htmlspecialchars(mb_substr((string) $d['title'], 0, 30), ENT_QUOTES) ?></td>
      <td style="max-width:340px;color:var(--sub,var(--gray-3))"><?= htmlspecialchars(mb_substr((string) $d['content'], 0, 60), ENT_QUOTES) ?>…</td>
      <td><?= (float) $d['weight'] ?></td>
      <td><?= (int) $d['used_count'] ?></td>
      <td><span class="del" onclick="kbDel(<?= (int) $d['id'] ?>)">🗑</span></td>
    </tr>
    <?php endforeach; if (!$docs): ?><tr><td colspan="6" style="color:var(--sub)">暂无语料——点「🔄 同步语料」从审批/表单采集，或下方上传文档</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card"><h3>📄 上传文档入知识库</h3>
    <div style="font-size:11px;color:var(--sub);margin-bottom:8px">把规章制度/经验手册/培训资料等文本贴进来——AI 填充/数字员工检索时自动参考</div>
    <div style="margin-bottom:8px"><input id="kb-title" placeholder="文档标题（如：物料验收标准）" style="width:60%;padding:8px 10px;border:1px solid var(--line,var(--cream-2));border-radius:8px;font-size:12px"></div>
    <textarea id="kb-content" rows="4" placeholder="文档内容…"></textarea>
    <div style="margin-top:8px"><button class="btn" onclick="kbAdd()">📥 入库</button></div>
  </div>

  <a class="back" href="/">← 返回工作台</a>
</div>
<script>
function kbPost(url, body, done){
  fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ done && done(j); } else { toast(j.error||'操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function kbSync(){ kbPost('/api/kb/sync', {}, function(j){ toast('✅ 已同步：审批 ' + j.approvals + ' 条 / 表单 ' + j.forms + ' 条'); location.reload(); }); }
function kbAdd(){
  var t = document.getElementById('kb-title').value.trim(), c = document.getElementById('kb-content').value.trim();
  if(!t || !c){ toast('标题与内容必填'); return; }
  kbPost('/api/kb/add', {title:t, content:c}, function(){ toast('✅ 已入库'); location.reload(); });
}
function kbDel(id){ if(!confirm('确定删除该语料？')) return; kbPost('/api/kb/delete', {id:id}, function(){ location.reload(); }); }
</script>
</body>
</html>
<?php exit; }

/* ---- 同步语料（审批/表单 → kb_docs） ---- */
if ($path === '/api/kb/sync' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/KbService.php';
    $r = KbService::syncAll();
    json_out(['ok' => true, 'approvals' => $r['approvals'], 'forms' => $r['forms']]);
}

/* ---- 上传文档 ---- */
if ($path === '/api/kb/add' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/KbService.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $title = trim((string) ($in['title'] ?? ''));
    $content = trim((string) ($in['content'] ?? ''));
    if ($title === '' || $content === '') { json_out(['ok' => false, 'error' => '标题与内容必填']); }
    KbService::add('doc', 'doc:' . md5($title), 0, $title, $content, 1.0);
    json_out(['ok' => true]);
}

/* ---- 删除语料 ---- */
if ($path === '/api/kb/delete' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    db()->prepare('DELETE FROM kb_docs WHERE id=?')->execute([(int) ($in['id'] ?? 0)]);
    json_out(['ok' => true]);
}
