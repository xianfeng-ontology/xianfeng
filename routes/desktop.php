<?php

/* ---------------- 桌面页 ---------------- */
/* 🔒 密码最小长度（2026-09-22 掘其用）：前端提示与原值硬编码"至少 6 位" ⇒ 改为读 sys_config，
   与后端 users.php 的 userPwMinLen() 同源，避免"前端提示 6 位、后端校验 4 位"的不一致。 */
(function () {
    if (!function_exists('deskPwMinLen')) {
        function deskPwMinLen(): int
        {
            $d = 6;
            try {
                require_once __DIR__ . '/../core/Config.php';
                if (!class_exists('Config')) { return $d; }
                $v = (int) (Config::get('password_min_length', $d) ?? $d);
                return $v > 0 ? $v : $d;
            } catch (Throwable $e) {
                return $d;
            }
        }
    }
})();
/* 🗣️ 鲜锋语音助手组件（平台底座复用：ceyuan 同款组件——五系统同底座） */
if (!class_exists('VoiceAssistant', false)) {
    $vaPath = dirname(__DIR__) . '/../ceyuan/core/voice-assistant.php';
    if (is_file($vaPath)) { require_once $vaPath; }
}
/* 🔧 2026-11-14 迁机降级：ceyuan 引擎目录未随迁，voice-assistant.php 缺失 ⇒ 登录态首页 Fatal 500。
   下方 3 处调用统一加 class_exists 守卫：组件缺失时输出空，不编造实现、不阻断工作台。
   真源（ceyuan/core/voice-assistant.php）恢复后守卫自动失效，语音助手功能自动回来。 */
if ($method === 'GET' && $path === '/integration') {
    $me = currentUser();
    if (!$me) {
        redirect('/login');
    }
    $me['username'] = $me['username'] ?? '';
    $contracts = IntegrationBrainService::list();
    $runs = IntegrationBrainService::runs();
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>系统对接 · 对接大脑 · 鲜锋</title>
    <link rel="stylesheet" href="/assets/desktop-page.css?v=20260818">
    </head>
    <body>
    <!-- 集成中心：引擎集成 · 外部对接 · 密钥认证 · 运行日志 -->
    <div class="head">
      <h1>🔌 集成中心</h1>
      <span>引擎集成 · 外部对接 · 密钥认证 · 运行日志 —— 数据大一统的桥头堡（双向只读 · 数据只进原生湖）</span>
    </div>
    <div class="cf-strip" id="ic-strip">
      <div class="cf-cell" onclick="icTab(0)" title="五引擎连接状态"><span class="cf-n" id="ic-engines">—</span><span class="cf-l">引擎连接</span></div>
      <div class="cf-cell" onclick="icTab(1)" title="外部系统对接契约"><span class="cf-n" id="ic-contracts">—</span><span class="cf-l">对接契约</span></div>
      <div class="cf-cell" onclick="icTab(3)" title="集成运行记录"><span class="cf-n" id="ic-runs">—</span><span class="cf-l">运行记录</span></div>
      <div class="cf-cell" onclick="icTab(3)" title="成功集成的运行"><span class="cf-n" id="ic-ok">—</span><span class="cf-l">成功集成</span></div>
  <div class="cf-cell" title="原生湖待人工确认的条数" onclick="icTab(1)"><span class="cf-n" id="ic-lake">—</span><span class="cf-l">湖待确认</span></div>
  <div class="cf-cell" title="我发布的 API 被调用的次数" onclick="icTab(4)"><span class="cf-n" id="ic-calls">—</span><span class="cf-l">对外调用</span></div>
    </div>
    <div class="ic-body">
      <div class="ic-nav">
        <div class="ic-nav-t">🔌 集成中心</div>
        <div class="ic-nav-i on" data-i="0" onclick="icTab(0)">🧩 引擎集成</div>
        <div class="ic-nav-i" data-i="1" onclick="icTab(1)">🔗 外部对接<span class="badge" id="nb-contracts">0</span></div>
        <div class="ic-nav-i" data-i="2" onclick="icTab(2)">🔑 密钥认证</div>
        <div class="ic-nav-i" data-i="3" onclick="icTab(3)">📜 运行日志</div>
        <div class="ic-nav-i" data-i="4" onclick="icTab(4)">🔌 接口集成<span class="badge" id="nb-apis">0</span></div>
  <a class="ic-nav-x" href="/http-builder.php" target="_blank" rel="noopener" style="display:block;padding:8px 12px;border-radius:8px;font-size:12.5px;color:#0f6e56;text-decoration:none;font-weight:600">🛠 请求构建器 ↗</a>
        <div class="ic-nav-foot">集成铁律：双向只读 · 数据只进原生湖 · 转换+人工确认才进业务库</div>
      </div>
      <div class="ic-content">
        <div class="ic-sec on" data-i="0" id="sec-engines"></div>
        <div class="ic-sec" data-i="4" id="sec-api"></div>
        <div class="ic-sec" data-i="1" id="sec-external">
          <div class="stages">
            <span class="s on">① 探知 · 粘贴接口文档</span><span class="s on">② 理解 · AI 读文档出契约</span>
            <span class="s on">③ 生成 · 确认后出适配器</span><span class="s on">④ 流动 · 运行落原生湖</span>
            <span class="s">⑤ 供给 · 双向（P3）</span>
          </div>

    <div class="card">
      <h3>① 探知 · 从 URL 自动抓接口文档</h3>
      <div class="row" style="margin-bottom:8px">
        <input type="text" id="doc-url" style="flex:1;min-width:320px" placeholder="OpenAPI/Swagger JSON 直链（如 https://api.sap.com/api/API_PRODUCT_SRV/file 或任意接口文档 URL）">
        <input type="text" id="doc-user" placeholder="Basic 账号(可选)" style="width:150px">
        <input type="password" id="doc-pass" placeholder="Basic 密码(可选)" style="width:150px">
        <button class="btn-p" id="btn-fetch">抓取 → 读文档</button>
      </div>
      <div class="hint">支持 OpenAPI 3.x / Swagger 2 JSON 直链；JS 渲染壳站点（SAP API Hub 等）需提供 spec 下载直链，或走下方粘贴文本。</div>
      <div id="fetch-result" style="margin-top:10px"></div>
    </div>

    <div class="card">
      <h3>新建对接（P1 感知闭环 · 粘贴文档）</h3>
      <div class="row" style="margin-bottom:8px">
        <input type="text" id="src-name" placeholder="源系统名（如 ERP / MES / 智味引擎）">
        <button class="btn-p" id="btn-parse">② AI 读文档 → 出契约</button>
      </div>
      <textarea id="doc-input" placeholder="粘贴接口文档（OpenAPI / Swagger / 任意 API 说明文本）…&#10;&#10;示例：&#10;GET /api/v1/todo-summary  待办统计&#10;GET /api/v1/status        引擎状态&#10;GET /api/v1/me            当前用户"></textarea>
      <div class="hint">AI 只读文档提炼真实接口，产出结构化契约；AI 不可用时自动降级规则提取。</div>
      <div id="parse-result" style="margin-top:10px"></div>
    </div>

    <div class="card">
      <h3>对接契约台账 <span class="hint">确认后生成适配器；可让 AI 提"契合指导"（字段映射到我们主数据）</span></h3>
      <div id="contract-list"><table><tr><th>ID</th><th>源系统</th><th>状态</th><th>原生湖</th><th>运行</th><th>创建</th><th>操作</th></tr></table></div>
      <div id="mapping-result" style="margin-top:10px"></div>
    </div>

    <div class="card">
      <h3>📤 双向供给（他们调我们 · 只读铁律）<span class="hint">对外只提供 GET 只读接口，无写入入口；外部数据→湖→加工+二次验证→业务库</span></h3>
      <div class="row" style="margin-bottom:8px">
        <button class="btn-p" id="btn-supply">生成供给契约（智味×策元只读白名单）</button>
        <button class="btn-g" id="btn-supply-doc">生成对接文档（Markdown）</button>
      </div>
      <div id="supply-list" style="font-size:12px;color:var(--sub);margin-top:6px"></div>
      <div id="supply-doc" style="margin-top:10px"></div>
    </div>

    <div class="card">
      <h3>📥 外部联动 · 草稿池（发布 API）<span class="hint">外部系统写草稿 → 人工确认 → 转业务（铁律：不直接进业务库）</span></h3>
      <div id="inbox-list" style="font-size:12.5px"></div>
    </div>

    <div class="card">
      <h3>映射字典（已确认的契合指导——越接越快）</h3>
      <div id="dict-list" style="font-size:12px;color:var(--sub)"></div>
    </div>
    </div><!-- /sec-external -->
    <div class="ic-sec" data-i="2" id="sec-keys"></div>
    <div class="ic-sec" data-i="3" id="sec-runs"></div>
      </div><!-- /ic-content -->
    </div><!-- /ic-body -->

    <script>
    function $(id){ return document.getElementById(id); }
    async function jpost(url, data) {
      var r = await fetch(url, { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data||{}) });
      return r.json();
    }
    $('btn-fetch').addEventListener('click', async function () {
      var url = $('doc-url').value.trim();
      if (!url) { toast('请填写接口文档 URL'); return; }
      this.textContent = '⏳ 抓取中…'; this.disabled = true;
      var j = await jpost('/api/integration/fetch-doc', {
        url: url, basic_user: $('doc-user').value.trim(), basic_pass: $('doc-pass').value
      });
      this.textContent = '抓取 → 读文档'; this.disabled = false;
      var box = $('fetch-result');
      if (!j.ok) { box.innerHTML = '<pre style="color:var(--red)">❌ ' + (j.error || '抓取失败') + '</pre>'; return; }
      box.innerHTML = '<h3 style="font-size:13px">✅ 已抓取：' + (j.title || url) + '（' + j.doc_type + ' · ' + j.doc_text.length + ' 字符）</h3>' +
        '<pre>' + j.doc_text.slice(0, 900) + (j.doc_text.length > 900 ? '…' : '') + '</pre>' +
        '<div class="row" style="margin-top:8px">' +
        '<button class="btn-p" id="btn-fetch-parse">② 喂给 AI → 生成契约</button>' +
        '<button class="btn-g" id="btn-fetch-fill">填入下方粘贴框继续编辑</button></div>';
      $('btn-fetch-parse').addEventListener('click', async function () {
        var src = $('src-name').value.trim() || url.replace(/^https?:\/\//, '').split('/')[0] || '未命名源';
        $('doc-input').value = j.doc_text;
        $('btn-parse').click();
      });
      $('btn-fetch-fill').addEventListener('click', function () { $('doc-input').value = j.doc_text; });
    });
    $('btn-parse').addEventListener('click', async function () {
      var src = $('src-name').value.trim() || '未命名源';
      var doc = $('doc-input').value.trim();
      if (!doc) { toast('请先粘贴接口文档'); return; }
      this.textContent = '⏳ AI 理解中…'; this.disabled = true;
      var j = await jpost('/api/integration/parse', { source_name: src, doc: doc });
      this.textContent = '② AI 读文档 → 出契约'; this.disabled = false;
      var box = $('parse-result');
      if (!j.ok) { box.innerHTML = '<pre style="color:var(--red)">❌ ' + (j.error || '解析失败') + '</pre>'; return; }
      var c = j.contract;
      box.innerHTML = '<h3 style="font-size:13px">契约草案 #' + j.contract_id + '（' + (c.source||'') + ' · 鉴权:' + ((c.auth||{}).type||'none') + '）· ' + (c.endpoints||[]).length + ' 个接口</h3>' +
        '<pre>' + JSON.stringify(c, null, 2) + '</pre>' +
        '<div class="row" style="margin-top:8px"><button class="btn-w" data-id="' + j.contract_id + '" id="btn-confirm">③ 确认契约 → 生成适配器</button>' +
        '<span class="hint">确认后适配器代码可预览、可回滚；未确认不能运行。</span></div>';
      $('btn-confirm').addEventListener('click', async function () {
        this.textContent = '⏳ 生成中…';
        var r = await jpost('/api/integration/confirm', { id: +this.getAttribute('data-id') });
        this.textContent = '③ 确认契约 → 生成适配器';
        if (!r.ok) { toast(r.error || '确认失败'); return; }
        box.innerHTML += '<h3 style="font-size:13px;margin-top:10px">✅ 已确认，适配器已生成（人工确认制完成）</h3>' +
          '<pre>' + r.adaptor_code + '</pre>' +
          '<div class="row" style="margin-top:8px"><button class="btn-p" data-id="' + this.getAttribute('data-id') + '" id="btn-run">④ 运行 → 落原生湖</button></div>';
        $('btn-run').addEventListener('click', async function () {
          this.textContent = '⏳ 拉取中…';
          var rr = await jpost('/api/integration/run', { id: +this.getAttribute('data-id') });
          this.textContent = '④ 运行 → 落原生湖';
          if (rr.ok && rr.run) { toast('拉取完成：' + rr.run.rows + ' 个接口数据已落原生湖\n' + (rr.run.raw_db||'')); }
          else { toast('运行失败：' + ((rr.run||{}).output || rr.error || '')); }
          loadList();
        });
      });
    });
    async function loadList() {
      var j = await (await fetch('/api/integration/list')).json();
      var rows = (j.contracts||[]).map(function(c){
        return '<tr><td>#'+c.id+'</td><td>'+(c.source_name||'')+'</td>' +
          '<td><span class="tag '+c.status+'">'+(c.status==='draft'?'待确认':'已确认')+'</span></td>' +
          '<td style="font-size:11.5px">'+(c.raw_db||'—')+'</td><td>'+(c.run_count||0)+' 次</td>' +
          '<td style="font-size:11.5px">'+(c.created_by||'')+'</td>' +
          '<td>'+(c.status==='draft'
            ? '<button class="btn-w btn-cf" data-id="'+c.id+'">确认</button>'
            : '<button class="btn-p btn-rd" data-id="'+c.id+'">运行</button>')+
          ' <button class="btn-g btn-mp" data-id="'+c.id+'" title="AI 提案：外部字段→我们主数据">🎯 契合指导</button>' +
          (c.status==='confirmed' ? ' <button class="btn-p btn-tf" data-id="'+c.id+'" title="原生湖数据→按字典转换→预览入库">🔄 数据转换</button>' : '') +
          '</td></tr>';
      }).join('');
      $('contract-list').innerHTML = '<table><tr><th>ID</th><th>源系统</th><th>状态</th><th>原生湖</th><th>运行</th><th>创建</th><th>操作</th></tr>' + rows + '</table>';
      document.querySelectorAll('.btn-cf').forEach(function(b){ b.addEventListener('click', async function(){
        var r = await jpost('/api/integration/confirm', { id:+b.getAttribute('data-id') });
        if (r.ok) { toast('已确认，适配器已生成'); loadList(); } else toast(r.error||'失败');
      });});
      document.querySelectorAll('.btn-rd').forEach(function(b){ b.addEventListener('click', async function(){
        var r = await jpost('/api/integration/run', { id:+b.getAttribute('data-id') });
        if (r.ok && r.run) toast('运行完成：'+r.run.rows+' 个接口落原生湖\n'+(r.run.raw_db||''));
        else toast('失败：'+((r.run||{}).output||r.error||''));
        loadList();
      });});
      document.querySelectorAll('.btn-mp').forEach(function(b){ b.addEventListener('click', async function(){
        var cid = +b.getAttribute('data-id');
        b.textContent = '⏳ AI 提映射…';
        var r = await jpost('/api/integration/mapping-propose', { contract_id: cid });
        b.textContent = '🎯 契合指导';
        var box = $('mapping-result');
        if (!r.ok || !r.proposals || !r.proposals.length) { box.innerHTML = '<pre style="color:var(--sub)">' + (r.error||'无映射提案') + '</pre>'; return; }
        box.innerHTML = '<h3 style="font-size:13px">🎯 契合指导（契约 #' + cid + ' 字段映射提案，勾选确认沉淀字典）</h3><table><tr><th>源字段</th><th>→ 我方字段</th><th>置信度</th><th>理由</th><th>确认</th></tr>' +
          r.proposals.map(function(m){
            return '<tr><td>'+(m.source||'')+'</td><td><b>'+(m.target||'')+'</b></td><td>'+(m.confidence||0)+'%</td><td style="font-size:11.5px">'+(m.note||'')+'</td>' +
              '<td><input type="checkbox" class="mp-cb" value="'+m.id+'" checked></td></tr>';
          }).join('') + '</table>' +
          '<div class="row" style="margin-top:8px"><button class="btn-p" id="btn-mp-confirm">✅ 确认所选 → 沉淀字典</button></div>';
          $('btn-mp-confirm').addEventListener('click', async function(){
            var ids = Array.from(document.querySelectorAll('.mp-cb:checked')).map(function(c){ return +c.value; });
            if (!ids.length) { toast('请至少勾选一条'); return; }
            var rr = await jpost('/api/integration/mapping-confirm', { ids: ids });
            toast('已沉淀 ' + (rr.confirmed||0) + ' 条映射到字典');
            loadDict();
          });
      });});
      document.querySelectorAll('.btn-tf').forEach(function(b){ b.addEventListener('click', async function(){
        var cid = +b.getAttribute('data-id');
        b.textContent = '⏳ 转换中…';
        var r = await jpost('/api/integration/transform', { contract_id: cid });
        b.textContent = '🔄 数据转换';
        var box = $('mapping-result');
        if (!r.ok) { box.innerHTML = '<pre style="color:var(--sub)">' + (r.error||'转换失败') + '</pre>'; return; }
        var head = '<h3 style="font-size:13px">🔄 数据转换（契约 #' + cid + ' · ' + (r.endpoint||'') + ' · 源 ' + r.source_rows + ' 行 → 转换 ' + r.transformed.length + ' 行）</h3>' +
          '<div class="hint">映射字典：' + Object.keys(r.mapping_used||{}).map(function(k){ return k+'←'+(r.mapping_used[k]||''); }).join(' · ') + '</div>' +
          '<table><tr><th>code</th><th>name</th><th>category</th><th>unit</th><th>spec</th><th>price</th><th>stock</th></tr>';
        (r.transformed||[]).forEach(function(t){
          head += '<tr><td>'+(t.code||'')+'</td><td>'+(t.name||'')+'</td><td>'+(t.category||'')+'</td><td>'+(t.unit||'')+'</td><td>'+(t.spec||'')+'</td><td>'+(t.price||'')+'</td><td>'+(t.stock||'')+'</td></tr>';
        });
        head += '</table>' + (r.transformed||[]).length + ' 行转换完成，' +
          '<div class="row" style="margin-top:8px"><button class="btn-w" id="btn-tf-apply" data-id="'+cid+'">✅ 确认入库（智味批量建档）</button>' +
          '<span class="hint">人工确认制：预览无误再入库；code 重复自动跳过。</span></div>';
        box.innerHTML = head;
        $('btn-tf-apply').addEventListener('click', async function(){
          var items = (r.transformed||[]).map(function(t){ return { code:t.code, name:t.name, category:t.category, unit:t.unit, spec:t.spec, price:t.price, stock:t.stock }; });
          this.textContent = '⏳ 入库中…';
          var rr = await jpost('/api/integration/transform-apply', { contract_id: cid, items: items });
          this.textContent = '✅ 确认入库（智味批量建档）';
          if (rr.ok) toast('入库完成：新增 ' + (rr.inserted||0) + ' 条，跳过重复 ' + (rr.skipped||0) + ' 条');
          else toast('入库失败：' + (rr.error||''));
        });
      });});
    }
    async function loadDict() {
      var j = await (await fetch('/api/integration/mappings')).json();
      var dict = j.dict || [];
      $('dict-list').textContent = dict.length ? dict.map(function(m){ return m.source + ' → ' + m.target_table + '.' + m.target_field; }).join('  ·  ') : '（暂无已确认映射——对接过的系统越多，这里越厚，新对接越快）';
    }
    /* P3 双向供给 */
    $('btn-supply').addEventListener('click', async function () {
      this.textContent = '⏳ 生成中…';
      var j = await jpost('/api/integration/supply-generate', {});
      this.textContent = '生成供给契约（智味×策元只读白名单）';
      if (!j.ok) { toast(j.error || '生成失败'); return; }
      toast('供给契约已生成：' + (j.endpoint_count||0) + ' 个只读接口（智味×策元）');
      loadSupply();
    });
    $('btn-supply-doc').addEventListener('click', async function () {
      var j = await (await fetch('/api/integration/supply-list')).json();
      var list = j.supply || [];
      if (!list.length) { toast('请先生成供给契约'); return; }
      var id = list[0].id;
      this.textContent = '⏳ 生成文档…';
      var r = await jpost('/api/integration/supply-doc', { contract_id: id });
      this.textContent = '生成对接文档（Markdown）';
      if (!r.ok) { toast(r.error || '失败'); return; }
      $('supply-doc').innerHTML = '<h3 style="font-size:13px">📄 对接文档（复制给外部系统）</h3><pre style="max-height:340px">' + r.markdown + '</pre>' +
        '<div class="row" style="margin-top:8px"><button class="btn-g" id="btn-copy-doc">📋 复制全文</button></div>';
      $('btn-copy-doc').addEventListener('click', function(){
        var ta = document.createElement('textarea'); ta.value = r.markdown; document.body.appendChild(ta);
        ta.select(); document.execCommand('copy'); document.body.removeChild(ta); toast('已复制');
      });
    });
    async function loadSupply() {
      var j = await (await fetch('/api/integration/supply-list')).json();
      var list = j.supply || [];
      $('supply-list').textContent = list.length ? '供给契约：' + list.map(function(s){ return '#'+s.id+' '+s.source_name+'（'+s.status+'）'; }).join(' · ') : '（暂无供给契约）';
    }
    loadList();
    loadDict();
    loadSupply();
    loadInbox();
    async function loadInbox() {
      var j = await (await fetch('/api/publish/inbox')).json();
      var list = j.inbox || [];
      var box = $('inbox-list');
      if (!list.length) { box.innerHTML = '<span class="hint">（暂无待确认草稿——外部系统经发布 API 写入后出现在这里）</span>'; return; }
      box.innerHTML = '<table><tr><th>ID</th><th>来源系统</th><th>目标模块</th><th>摘要</th><th>接收时间</th><th>操作</th></tr>' +
        list.map(function (d) {
          return '<tr><td>#'+d.id+'</td><td>'+(d.source_system||'')+'</td><td>'+(d.target_module||'')+'</td>' +
            '<td style="font-size:11.5px">'+(d.summary||'')+'</td><td style="font-size:11px">'+(d.created_at||'')+'</td>' +
            '<td><button class="btn-g inb-view" data-id="'+d.id+'">查看</button> ' +
            '<button class="btn-p inb-cf" data-id="'+d.id+'">确认</button> ' +
            '<button class="btn-w inb-rj" data-id="'+d.id+'">驳回</button></td></tr>';
        }).join('') + '</table>';
      box.querySelectorAll('.inb-view').forEach(function (b) { b.addEventListener('click', async function () {
        var r = await (await fetch('/api/publish/detail?id='+b.getAttribute('data-id'))).json();
        toast(JSON.stringify(r.draft ? r.draft.payload : null, null, 2));
      });});
      box.querySelectorAll('.inb-cf').forEach(function (b) { b.addEventListener('click', async function () {
        if (!confirm('确认后草稿转入业务队列（仍可走语义转换入库），确认？')) return;
        var r = await jpost('/api/publish/confirm', { id: +b.getAttribute('data-id') });
        toast(r.ok ? r.message : (r.error||'失败')); loadInbox();
      });});
      box.querySelectorAll('.inb-rj').forEach(function (b) { b.addEventListener('click', async function () {
        var note = prompt('驳回原因（可选）');
        if (note === null) return;
        var r = await jpost('/api/publish/reject', { id: +b.getAttribute('data-id'), note: note || '' });
        toast(r.ok ? r.message : (r.error||'失败')); loadInbox();
      });});
    }
    function loadConsumeStats(){
  fetch('/api/erp/lake-count').then(function(r){return r.json();}).then(function(j){ var el=document.getElementById('ic-lake'); if(el&&j.ok){ el.textContent=j.count; } }).catch(function(){});
  fetch('/api/httpbuilder/call-count').then(function(r){return r.json();}).then(function(j){ var el=document.getElementById('ic-calls'); if(el&&j.ok){ el.textContent=j.count; } }).catch(function(){});
}

/* ===== 集成中心：子页切换 + 引擎集成 + 密钥认证 + 运行日志 ===== */
    function icTab(i){
      document.querySelectorAll('.ic-nav-i').forEach(function(x,j){x.classList.toggle('on',j===i);});
      document.querySelectorAll('.ic-sec').forEach(function(x,j){x.classList.toggle('on',j===i);});
      if(i===0)loadEngines(); if(i===2)loadKeys(); if(i===3)loadRuns(); if(i===4)loadApis(); if(window.loadConsumeStats)loadConsumeStats();
    }
    /* 🧩 引擎集成：五引擎注册表 + 连接检查 */
    function escHtml(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
async function loadEngines(){
      var box=$('sec-engines');
      box.innerHTML='<div class="hint">⏳ 检查五引擎连接…</div>';
      try {
        var j=await (await fetch('/api/integration/engine-check')).json();
        var list=j.engines||[];
        $('ic-engines').textContent=list.filter(function(e){return e.status==='up';}).length+'/'+list.length;
        var icons={'xianfeng':'🛶','zhiwei':'🧪','ceyuan':'🧬','zhushi':'🏭','lingcui':'📊'};
        box.innerHTML='<div class="card"><h3>🧩 引擎注册表 <span class="hint">config/sso.php · 五引擎架构（Portal 统一入口 · 智味研发 · 策元经营 · 铸实生产 · 灵萃分析）</span></h3>'+
          list.map(function(e){
            var tag=e.status==='up'?'<span class="eng-tag up">● 在线</span>':(e.status==='down'?'<span class="eng-tag down">○ 离线</span>':'<span class="eng-tag wait">◌ 待检</span>');
            return '<div class="eng-card"><div class="eng-ic">'+(icons[e.code]||'🔌')+'</div>'+
              '<div class="eng-info"><b>'+escHtml(e.name)+'</b> <span class="eng-tag" style="margin-left:6px">'+escHtml(e.code)+'</span><br>'+
              '<span class="eng-url">'+escHtml(e.base_url||'未配置')+'</span> '+(e.status==='up'?'· '+e.latency+'ms':'')+' '+(e.err?'<span style="color:var(--red)">'+escHtml(e.err)+'</span>':'')+'</div>'+tag+'</div>';
          }).join('')+
          '<div class="hint">连接检查走服务端代理（/api/integration/engine-check）· 密钥与地址修改见「🔑 密钥认证」或 config/sso.php</div></div>';
      } catch(err){ box.innerHTML='<div class="hint" style="color:var(--red)">引擎检查失败：'+escHtml(String(err))+'</div>'; }
    }
    /* 🔑 密钥认证：SSO / EngineAuth 配置总览 */
    async function loadKeys(){
      var box=$('sec-keys');
      try {
        var j=await (await fetch('/api/sso/engines')).json();
        var list=j.engines||[];
        box.innerHTML='<div class="card"><h3>🔑 密钥认证 <span class="hint">SSO 单点登录 + EngineAuth 签名（hmac_sha256(ts|nonce|method|path|sha256(body)) · 300s 防重放）</span></h3>'+
          list.map(function(e){
            return '<div class="eng-card"><div class="eng-ic">🔑</div>'+
              '<div class="eng-info"><b>'+escHtml(e.name)+'</b> <span class="eng-tag" style="margin-left:6px">'+escHtml(e.code)+'</span><br>'+
              '<span class="eng-url">'+escHtml(e.base_url||'')+'</span></div>'+
              '<span class="eng-tag up" style="font-family:monospace">secret 已配置</span></div>';
          }).join('')+
          '<div class="hint">密钥本体存于 config/sso.php / config/engines.php（环境变量 XF_SSO_SECRET / XF_ENGINE_SECRET 可覆盖）——不落库、不入版本库、不在此展示明文。修改后重启 PHP 生效。</div></div>';
      } catch(err){ box.innerHTML='<div class="hint" style="color:var(--red)">加载失败：'+escHtml(String(err))+'</div>'; }
    }
    /* 📜 运行日志：集成运行记录 */
    async function loadRuns(){
      var box=$('sec-runs');
      box.innerHTML='<div class="hint">⏳ 加载运行记录…</div>';
      try {
        var j=await (await fetch('/api/integration/list')).json();
        var runs=(j.runs||[]);
        $('ic-runs').textContent=runs.length;
        $('ic-ok').textContent=runs.filter(function(r){return (r.status||r.result)==='ok'||(r.status||r.result)==='success';}).length;
        $('ic-contracts').textContent=(j.contracts||[]).length;
        $('nb-contracts').textContent=(j.contracts||[]).length;
        if(!runs.length){box.innerHTML='<div class="card"><h3>📜 运行日志</h3><div class="hint">暂无集成运行记录 —— 到「🔗 外部对接」创建并运行第一个对接契约</div></div>';return;}
        box.innerHTML='<div class="card"><h3>📜 集成运行日志 <span class="hint">'+runs.length+' 条记录</span></h3><table><tr><th>ID</th><th>契约</th><th>状态</th><th>结果</th><th>时间</th></tr>'+
          runs.slice(0,50).map(function(r){
            var st=String(r.status||r.result||'');
            var tag=st==='ok'||st==='success'?'<span class="tag ok">成功</span>':(st==='error'||st==='fail'?'<span class="tag error">失败</span>':'<span class="tag draft">'+escHtml(st)+'</span>');
            return '<tr><td>#'+r.id+'</td><td>'+escHtml(r.source_name||r.contract_id||'')+'</td><td>'+tag+'</td><td style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+escHtml(String(r.result||r.message||''))+'</td><td>'+escHtml(r.created_at||'')+'</td></tr>';
          }).join('')+'</table></div>';
      } catch(err){ box.innerHTML='<div class="hint" style="color:var(--red)">加载失败：'+escHtml(String(err))+'</div>'; }
    }
    /* 🔌 接口集成：策元集成中枢统一界面（系统/接口/映射/测试执行） */
    /* ===== 引擎代理（同源 + 服务端签名：secret 不出浏览器）===== */
function engineProxy(engine, path, payload) {
var ctl = new AbortController();
var tm = setTimeout(function () { ctl.abort(); }, 8000); /* 引擎代理 8s 超时，防 8082 未部署无限等 */
return fetch('/api/engine-proxy', {
method: 'POST',
headers: { 'Content-Type': 'application/json' },
body: JSON.stringify({ engine: engine, path: path, payload: payload || {} }),
signal: ctl.signal
}).then(function (r) { clearTimeout(tm); return r.json(); }).catch(function () { clearTimeout(tm); return { ok: false, error: 'engine proxy failed' }; });
}
async function loadApis(){
      var box=$('sec-api');
      box.innerHTML='<div class="hint">⏳ 从策元集成中枢加载…</div>';
      try {
        var j1=await engineProxy('ceyuan','/api/v1/integration/systems',{});
        var j2=await engineProxy('ceyuan','/api/v1/integration/apis',{});
        var systems=j1.systems||[], apis=j2.apis||[];
        $('nb-apis').textContent=apis.length;
        var sysMap={}; systems.forEach(function(s){sysMap[s.id]=s;});
        var sysHtml=systems.map(function(s){
          return '<div class="eng-card"><div class="eng-ic">🖥️</div><div class="eng-info"><b>'+escHtml(s.name)+'</b> <span class="eng-tag" style="margin-left:6px">'+escHtml(s.type||'')+'</span><br>'+
            '<span class="eng-url">'+escHtml(s.base_url||'')+'</span> · 认证: <b>'+escHtml(s.auth_type||'无')+'</b></div><span class="eng-tag up">● '+(sysMap[s.id]&&s.api_cnt? s.api_cnt+' 接口':'待配')+'</span></div>';
        }).join('');
        var apiRows=apis.map(function(a){
          var sys=sysMap[a.system_id]||{};
          return '<tr><td>#'+a.id+'</td><td><b>'+escHtml(a.name)+'</b></td><td><span class="tag ok">'+escHtml(a.method||'')+'</span></td>'+
            '<td style="font-family:monospace;font-size:11px">'+escHtml(a.path||'')+'</td><td>'+escHtml(sys.name||'')+'</td>'+
            '<td>'+(a.is_test_passed?'<span class="tag ok">已测</span>':'<span class="tag draft">未测</span>')+'</td>'+
            '<td><a href="/http-builder.php?load='+a.contract_id+':'+a.ep_index+'" target="_blank" rel="noopener" style="font-size:11px;color:#0f6e56;text-decoration:none;font-weight:600;margin-right:8px">🛠 编辑</a>'+'<button class="btn-g" style="padding:4px 10px;font-size:11.5px" onclick="apiTest('+a.id+',this)">▶ 测试</button> '+
            '<button class="btn-g" style="padding:4px 10px;font-size:11.5px" onclick="apiMappings('+a.id+',this)">🧭 映射</button></td></tr>';
        }).join('');
        box.innerHTML='<div class="card"><h3>🖥️ 集成系统 <span class="hint">策元集成中枢（IntegrationService）· 系统/接口/映射三层配置</span></h3>'+
          (sysHtml||'<div class="hint">暂无系统 —— 到策元 /integration 配置</div>')+'</div>'+
          '<div class="card"><h3>🔌 接口台账 <span class="hint">'+apis.length+' 个接口 · 点击测试实时执行（全链路日志 integration_logs）</span></h3>'+
          '<table><tr><th>ID</th><th>名称</th><th>方法</th><th>路径</th><th>所属系统</th><th>测试</th><th>操作</th></tr>'+apiRows+'</table></div>';
      } catch(err){
        box.innerHTML='<div class="card"><h3>🔌 接口集成</h3><div class="hint" style="color:var(--red)">策元集成中枢不可达：'+escHtml(String(err))+'（请确认策元引擎在线，或先到策元 /integration 配置系统/接口）</div></div>';
      }
    }
    /* 接口测试执行 */
    async function apiTest(id,btn){
      var row=btn.closest('tr');
      if(row.nextElementSibling&&row.nextElementSibling.className==='api-test-row'){row.nextElementSibling.remove();return;}
      var tr=document.createElement('tr'); tr.className='api-test-row';
      tr.innerHTML='<td colspan="7"><div class="card" style="margin:6px 0"><div class="row" style="margin-bottom:8px">'+
        '<span style="font-size:12px;color:var(--sub)">参数 (JSON)</span><input type="text" id="api-params-'+id+'" placeholder="{}" style="flex:1;min-width:220px">'+
        '<button class="btn-p" onclick="apiRun('+id+',this)">🚀 执行</button></div><div id="api-res-'+id+'" class="hint">填写参数后执行（POST 提交 JSON / GET 拼查询串）</div></div></td>';
      row.after(tr);
    }
    async function apiRun(id,btn){
      var params=document.getElementById('api-params-'+id).value.trim();
      var box=document.getElementById('api-res-'+id);
      if(!params)params='{}';
      var parsed={};
      try{parsed=JSON.parse(params);}catch(e){box.innerHTML='<pre style="color:var(--red)">❌ 参数非合法 JSON</pre>';return;}
      btn.disabled=true; btn.textContent='⏳ 执行中…';
      try{
        var j=await engineProxy('ceyuan','/api/v1/integration/apis/'+id+'/test',{params:parsed});
        btn.disabled=false; btn.textContent='🚀 执行';
        if(!j.ok){box.innerHTML='<pre style="color:var(--red)">❌ '+(j.error||'执行失败')+'</pre>';return;}
        var r=j.result||{};
        var resp=r.response||'';
        var pretty=resp;
        try{pretty=JSON.stringify(JSON.parse(resp),null,2);}catch(e){}
        var mappedHtml='';
        if(r.mapped&&Object.keys(r.mapped).length){
          mappedHtml='<div style="margin-top:8px"><b style="font-size:12px">🧭 映射结果（'+Object.keys(r.mapped).length+' 字段）</b><table style="margin-top:4px"><tr><th>目标字段</th><th>值</th></tr>'+
            Object.keys(r.mapped).map(function(k){return '<tr><td>'+escHtml(k)+'</td><td style="font-family:monospace;font-size:11px">'+escHtml(JSON.stringify(r.mapped[k]))+'</td></tr>';}).join('')+'</table></div>';
        }
        box.innerHTML='<div style="font-size:12px;margin-bottom:6px">URL: <span style="font-family:monospace">'+escHtml(r.url||'')+'</span> · 状态码 <b>'+escHtml(String(r.status_code))+'</b> · '+escHtml(String(r.duration_ms))+'ms · 日志 #'+escHtml(String(r.log_id||''))+'</div>'+
          '<pre style="max-height:260px">'+escHtml(pretty)+'</pre>'+mappedHtml;
      }catch(err){btn.disabled=false;btn.textContent='🚀 执行';box.innerHTML='<pre style="color:var(--red)">'+escHtml(String(err))+'</pre>';}
    }
    /* 接口字段映射查看 */
    async function apiMappings(id,btn){
      var row=btn.closest('tr');
      if(row.nextElementSibling&&row.nextElementSibling.className==='api-map-row'){row.nextElementSibling.remove();return;}
      var tr=document.createElement('tr'); tr.className='api-map-row';
      tr.innerHTML='<td colspan="7"><div class="hint">⏳ 加载映射…</div></td>';
      row.after(tr);
      try{
        var j=await engineProxy('ceyuan','/api/v1/integration/apis/'+id,{});
        var map=(j.mappings||[]);
        if(!map.length){tr.innerHTML='<td colspan="7"><div class="hint">暂无字段映射 —— 到策元 /integration/apis/'+id+'/mappings 配置（源字段 → 目标字段 → 转换）</div></td>';return;}
        tr.innerHTML='<td colspan="7"><table><tr><th>源字段</th><th>目标字段</th><th>转换</th><th>说明</th></tr>'+
          map.map(function(m){return '<tr><td style="font-family:monospace">'+escHtml(m.source_field||'')+'</td><td>'+escHtml(m.target_field||'')+'</td><td>'+escHtml(m.transform||'直接')+'</td><td>'+escHtml(m.note||'')+'</td></tr>';}).join('')+'</table></td>';
      }catch(err){tr.innerHTML='<td colspan="7"><div class="hint" style="color:var(--red)">'+escHtml(String(err))+'</div></td>';}
    }
    /* 初始化：状态带 + 引擎徽标 */
    (function(){
      loadEngines();
  if (window.loadConsumeStats) { loadConsumeStats(); } loadRuns(); loadApis();
      var cl=$('contract-list');
      if(cl){ var obs=new MutationObserver(function(){ var n=(document.querySelectorAll('#contract-list tbody tr')||[]).length; $('ic-contracts').textContent=n; $('nb-contracts').textContent=n; }); obs.observe(cl,{childList:true,subtree:true}); }
    })();
    </script>
    </body></html>
    <?php
    exit;
}

if ($method === 'GET' && ($path === '/' || $path === '/login')) {
    $me = currentUser();
    if (!$me && $path === '/') {        redirect('/login');
    }
    $err = $_SESSION['portal_error'] ?? '';
    unset($_SESSION['portal_error']);
    header('X-Frame-Options: SAMEORIGIN');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $me ? '鲜锋 · 企业工作台' : '登录 · 鲜锋工作台'; ?></title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/design-v2.css">
<?php if ($me && class_exists('VoiceAssistant', false)): ?><?php echo VoiceAssistant::css(); ?><?php endif; ?>
<?php if (!$me): ?><script src="/assets/fingerprint.js"></script><?php endif; ?>
</head>
<body>
<?php if ($me && class_exists('VoiceAssistant', false)): ?><?php echo VoiceAssistant::renderFloater(); ?><?php endif; ?>
<?php if (!$me): ?>
  <!-- 登录页 -->
  <div class="login-wrap">
    <div class="login-logo">鲜</div>
    <h1>鲜锋 · 企业工作台</h1>
    <p class="login-brand-en">xiangfeng-ontology</p>
    <p class="login-sub">双引擎 · 鲜锋·智味 PLM × 策元·智效 Ontology · 一个主屏管全部</p>
    <?php if ($err): ?><div class="login-err">❌ <?php echo e($err); ?></div><?php endif; ?>
    <?php $pendingTotp = $_SESSION['pending_totp'] ?? null;
    // S2b：失败 ≥2 次后显示图形验证码（自动化爆破第二道）
    require_once __DIR__ . '/../core/LoginGuard.php';
    require_once __DIR__ . '/../core/RiskGuard.php';
    $needCap = false;
    try { $needCap = LoginGuard::needCaptcha((string) ($pendingTotp['username'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? '')); } catch (Throwable $e) {}
    $capHtml = $needCap ? '<div class="login-cap" style="display:flex;align-items:center;gap:8px;justify-content:center"><img src="/api/captcha" id="cap-img" alt="验证码" title="点击刷新" style="height:38px;width:auto;cursor:pointer;border:1px solid var(--line,var(--cream-2));border-radius:6px" onclick="this.src=\'/api/captcha?t=\'+Date.now()"><input name="captcha" maxlength="4" placeholder="验证码" style="width:88px;text-align:center;text-transform:uppercase" autocomplete="off" required></div>' : '';
    // S4：蜜罐字段 + 设备指纹
    $honey = RiskGuard::honeypotField();
    $riskFields = '<input type="hidden" name="' . $honey . '" value="" style="display:none!important;position:absolute;left:-9999px" tabindex="-1" autocomplete="off">'
        . '<input type="hidden" name="device_fp" id="device-fp" value="">';
    if ($pendingTotp): ?>
    <!-- 第二步：双因素动态码 -->
    <p class="login-sub" style="margin:6px 0 14px">🔐 <?php echo e($pendingTotp['display'] ?? $pendingTotp['username']); ?> 已启用双因素认证，请输入验证器中的 6 位动态码</p>
    <form method="post" action="/login" class="login-form">
      <?php require_once __DIR__ . '/../core/LoginGuard.php'; ?>
      <input type="hidden" name="nonce" value="<?php echo LoginGuard::issueNonce(); ?>">
      <?php echo $riskFields; ?>
      <input name="totp_code" inputmode="numeric" maxlength="6" placeholder="6 位动态码" style="text-align:center;letter-spacing:6px;font-size:20px" autofocus required>
      <?php echo $capHtml; ?>
      <button type="submit" class="btn-primary">🔓 验证并进入</button>
    </form>
    <?php else: ?>
    <form method="post" action="/login" class="login-form">
      <?php require_once __DIR__ . '/../core/LoginGuard.php'; ?>
      <input type="hidden" name="nonce" value="<?php echo LoginGuard::issueNonce(); ?>">
      <?php echo $riskFields; ?>
      <input name="username" placeholder="用户名" autocomplete="username" autofocus required>
      <input name="password" type="password" placeholder="密码" autocomplete="current-password" required>
      <?php echo $capHtml; ?>
      <button type="submit" class="btn-primary">🚀 进入工作台</button>
    </form>
    <?php endif; ?>
    <p class="login-hint">演示：admin/admin123 · zhang/123456（研发）· li/123456（采购）· wang/123456（质检）· chen/123456（销售）</p>
  </div>
<?php else: ?>
  <!-- 工作台桌面 -->
  <div id="desktop">
    <!-- 顶部工具条 -->
    <header id="topbar">
      <button class="tb-btn" id="btn-home" title="回到桌面（点 logo）">🏠<span class="tb-label">工作台</span></button>
      <div class="tb-sep"></div>
      <div id="tabs" class="tabs"></div>
      <div class="tb-spacer"></div>
      <!-- 全局搜索：向量模糊搜功能+数据（交互能力门面） -->
      <div class="gsearch-wrap">
        <span class="gsearch-icon">🔍</span>
        <input id="gsearch-input" placeholder="全局搜索：功能 / 配方 / 物料 / 单据…" autocomplete="off">
        <div id="gsearch-panel" class="gsearch-panel hidden"></div>
      </div>
      <button class="tb-btn" id="btn-expiry" title="到期提醒（合同/证书/票据）">⏰<span class="tb-badge expiry-badge" id="expiry-badge" hidden>0</span></button>
      <button class="tb-btn" id="btn-scan" title="拍照扫码">📱<span class="tb-label">扫码</span></button>
      <button class="tb-btn" id="btn-assist" title="智能助手">🤖<span class="tb-label">助手</span></button>
      <button class="tb-btn" id="btn-bell" title="鲜锋信（消息/提醒/分派）">🔔<span class="tb-badge bell-badge" id="bell-badge" hidden>0</span></button>
      <div class="cmd-wrap">
        <input id="cmd-input" placeholder="4位代号直达（如 RCPN 新建配方 / MAT1 原料库）" autocomplete="off" maxlength="4">
        <div id="cmd-suggest" class="cmd-suggest hidden"></div>
      </div>
      <div class="avatar-wrap">
        <button class="avatar" id="btn-avatar" title="个人菜单"><?php echo e(mb_substr($me['display'], 0, 1)); ?></button>
        <div class="avatar-menu hidden" id="avatar-menu">
          <div class="am-head"><?php echo e($me['display']); ?> <span class="am-role"><?php echo e($me['role']); ?></span></div>
          <button class="am-item" data-act="pwd">🔑 修改密码</button>
          <a class="am-item" href="/security">🔐 安全设置</a>
          <a class="am-item" href="/knowledge">📚 知识库</a>
          <a class="am-item" href="/sysconfig?app=form">📋 表单中心</a>
          <a class="am-item" href="/flows-admin">🔀 流程中心</a>
          <a class="am-item" href="/security-center">🛡 安全中心</a>
          <button class="am-item" data-act="admin">🛠 系统设置</button>
          <a class="am-item" href="/logout">🚪 退出登录</a>
        </div>
      </div>
    </header>

    <!-- 内容区：桌面网格 / 页签 iframe -->
    <main id="content">
      <div id="desktop-view" class="desktop-view">
        <!-- 🫀 今日之我：数据驱动（非 AI 编造）· AI 只出草案 -->
        <?php
        $pdo = Database::pdo();
        $pend = (int) $pdo->query("SELECT COUNT(*) FROM ai_reminders WHERE is_read=0 OR is_read IS NULL")->fetchColumn();
        $recentApps = [];
        try { $recentApps = $pdo->query("SELECT name,icon,code,life_sign FROM app_defs WHERE enabled=1 AND last_used_at IS NOT NULL ORDER BY last_used_at DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
        $cellCount = 0; try { $cellCount = (int) $pdo->query("SELECT COUNT(*) FROM meta_capability WHERE auto_type IS NOT NULL")->fetchColumn(); } catch (Throwable $e) {}
        ?>
        <div id="brief-card" class="brief-card">
          <div class="bc-row">
            <span class="bc-label">👋</span>
            <span class="bc-title">你好 <span class="bc-pill bc-pill-green"><?php echo e($me['display']); ?></span>，你有 <b id="bc-todo-n" class="bc-pill bc-pill-num<?= $pend > 0 ? ' has' : ' zero' ?>"><?= $pend > 0 ? $pend : '暂无待办' ?></b> 个事项要处理</span>
            <span style="flex:1"></span>
            <a class="bc-link" id="bc-todo-link" href="javascript:openTabByCode('BD01')"<?= $pend > 0 ? '' : ' style="display:none"' ?>>去处理 →</a>
          </div>
          <div class="bc-row">
            <span class="bc-label">📌</span>
            <span class="bc-title">你可能要打开</span>
            <span class="bc-val"><?php if ($recentApps): ?><?php foreach ($recentApps as $ri => $ra): ?><a class="bc-mini" href="javascript:openTabByCode('<?php echo e($ra['code']); ?>')" title="打开 <?php echo e($ra['name']); ?>"><?php echo e($ra['icon'] . ' ' . $ra['name']); ?></a><?php if ($ri < count($recentApps) - 1): ?> · <?php endif; ?><?php endforeach; ?><?php else: ?><a class="bc-mini" href="javascript:openTabByCode('BD01')">⏳ 待办中心</a> · <a class="bc-mini" href="javascript:openTabByCode('BL01')">🔄 流程中心</a> · <a class="bc-mini" href="javascript:openTabByCode('TZ01')">🗂️ 主数据管理</a><?php endif; ?></span>
          </div>
          <div class="bc-row">
            <span class="bc-label">🧬</span>
            <span class="bc-title">系统在学什么</span>
            <span class="bc-val"><?= $cellCount > 0 ? "已收录 {$cellCount} 条能力指纹 · 细胞分裂引擎就绪" : '正在学习你的使用习惯...' ?></span>
          </div>
        </div>
        <!-- 九大域呼吸灯：业务域过滤器（默认全亮=不过滤；点某域→该域亮+桌面只显示该域 APP；点「全部」恢复） -->
        <div class="domain-health" id="domain-health">
          <?php
          $domains = ['研发','销售','采购','仓储','生产','质量','财务','人力','系统','通用'];
          $domainCodes = ['研发'=>'RD','生产'=>'PP','采购'=>'PO','质量'=>'QM','仓储'=>'MM','销售'=>'SD','财务'=>'FC','人力'=>'HR','系统'=>'BS','通用'=>'GE'];
          // 域内容统计（title 信息：应用数 = 桌面磁贴 + 业务 APP）
          $dhData = [];
          try {
            $dhSt = $pdo->query("SELECT domain, COUNT(*) app_cnt, SUM(use_sum) use_sum FROM (
                SELECT domain, use_count AS use_sum FROM app_defs WHERE enabled=1 AND domain!=''
                UNION ALL SELECT domain, 1 FROM portal_apps WHERE domain!=''
              ) t GROUP BY domain");
            foreach ($dhSt->fetchAll(PDO::FETCH_ASSOC) as $dh) { $dhData[$dh['domain']] = $dh; }
          } catch (Throwable $e) {}
          foreach ($domains as $dm):
            $dh = $dhData[$dm] ?? ['app_cnt' => 0, 'use_sum' => 0];
            $empty = ((int) ($dh['app_cnt'] ?? 0)) === 0 ? ' dh-empty' : '';
            $tip = ((int) ($dh['app_cnt'] ?? 0)) === 0 ? $dm . '（' . ($domainCodes[$dm] ?? '') . '）：待部署（当前无应用，业务 APP 在策元）' : $dm . '（' . ($domainCodes[$dm] ?? '') . '）：' . $dh['app_cnt'] . ' 个应用';
          ?><span class="dh-item on<?= $empty ?>" data-domain="<?= $dm ?>" onclick="filterDomain('<?= $dm ?>')" title="<?= $tip ?>">
            <span class="dh-dot"></span><?= mb_substr($dm, 0, 2) ?><span class="dh-code"><?= $domainCodes[$dm] ?? '' ?></span>
          </span><?php endforeach; ?>
          <span class="dh-item on" data-domain="" onclick="filterDomain('')" style="cursor:pointer" title="全部（ALL）：显示所有业务域应用">全部<span class="dh-code">ALL</span></span>
        </div>
        <div class="desktop-grid" id="desktop-grid"></div>
      </div>
      <div id="tab-view" class="tab-view hidden">
        <div id="frame-stack" class="frame-stack"></div>
      </div>
    </main>

    <!-- 底部通知/预警栏 -->
    <footer id="notifybar">
      <span class="nb-title">🔔 消息通知</span>
      <div id="nb-items" class="nb-items"><span class="nb-empty">正在聚合双引擎通知…</span></div>
      <span class="nb-ip" title="本机访问 IP（单机登录策略基于此设备识别）">🖥 本机 IP：<?= e((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')) ?></span>
    </footer>

    <!-- 鲜锋信：消息中心（AI 提醒/分派/通知，工作流触达） -->
    <div id="bell-mask" class="assist-mask hidden"></div>
    <aside id="bell-panel" class="bell-panel hidden">
      <div class="ap-head">🔔 鲜锋信<span class="ap-scene">消息 · 提醒 · 分派</span><button class="ap-close" id="bell-close">×</button></div>
      <div class="bell-body" id="bell-body">
        <div class="ap-hint">每一条消息都通向一件要办的事。AI 助理的提醒、分派、通知都汇集在这里。</div>
        <div class="bell-list" id="bell-list"></div>
      </div>
    </aside>

    <!-- 智能助手：右侧工作台抽屉（7 域 agent + Markdown 渲染） -->
    <div id="assist-mask" class="assist-mask hidden"></div>
    <aside id="assist-panel" class="assist-panel hidden">
      <div class="ap-head">🤖 AI 助理<span id="ap-scene" class="ap-scene">工作台</span><button class="ap-close" id="ap-close">×</button></div>
      <div class="ap-domains" id="ap-domains"></div>
      <div class="ap-habits" id="ap-habits"></div>
      <div class="ap-stats" id="ap-stats"></div>
      <div class="ap-body" id="ap-body">
        <div class="ap-hint" id="ap-hint">选择上方业务域，AI 助理将聚焦该域统计、分析、汇报、提醒。试试下面的快捷问题：</div>
        <div class="ap-quick" id="ap-quick"></div>
      </div>
      <div class="ap-input">
        <input id="ap-input" placeholder="问我当前板块的业务…（🎤 按住说话或输入）" autocomplete="off">
        <button id="ap-mic" class="ap-mic" title="语音输入（动动嘴就问）">🎤</button>
        <button id="ap-voice" class="ap-voice" title="语音播报回答（开/关）">🔊</button>
        <button id="ap-send" class="btn-primary">发送</button>
      </div>
      <div class="ap-voice-tip hidden" id="ap-voice-tip">🔊 正在播报…</div>
    </aside>
  </div>

  <!-- ⏰ 到期提醒弹窗（B4：合同/证书/票据到期日历） -->
  <div id="expiry-modal" class="modal hidden">
    <div class="modal-box">
      <h3>⏰ 到期提醒 <span style="font-size:11px;color:var(--sub);font-weight:normal" id="expiry-date"></span></h3>
      <div style="display:flex;gap:8px;margin-bottom:10px" id="expiry-stats"></div>
      <div id="expiry-list" style="max-height:300px;overflow-y:auto;font-size:12px"></div>
      <div style="display:flex;gap:8px;margin-top:10px;align-items:center">
        <select id="expiry-etype" style="padding:6px;border:1px solid var(--line);border-radius:8px;font-size:12px">
          <option value="contract">📄 合同</option><option value="cert">📜 证书</option>
          <option value="invoice">🧾 票据</option><option value="other">📌 其他</option>
        </select>
        <input id="expiry-subject" placeholder="事项名称（如 XX 合同/营业执照）" style="flex:1;padding:6px;border:1px solid var(--line);border-radius:8px;font-size:12px">
        <input type="date" id="expiry-date-input" style="padding:5px;border:1px solid var(--line);border-radius:8px;font-size:12px">
        <button class="btn-ghost" id="expiry-add-btn" style="color:var(--brand);border-color:#BFDCCD">＋ 登记</button>
      </div>
      <div class="modal-actions">
        <button class="btn-ghost" id="expiry-push-btn" style="color:var(--brand2)">📤 立即推送提醒</button>
        <button class="btn-ghost" id="expiry-close">关闭</button>
      </div>
      <div id="expiry-msg" style="font-size:11px;color:var(--brand);margin-top:6px"></div>
    </div>
  </div>

  <!-- 扫码弹窗 -->
  <div id="scan-modal" class="modal hidden">
    <div class="modal-box">
      <h3>📱 扫码 / 输入编码</h3>
      <p class="modal-hint">扫到 URL → 跳转 · 扫到条码/编码 → 回填当前输入框 · 也可手动输入编码直达</p>
      <div class="scan-cam" id="scan-cam" style="display:none">
        <video id="scan-video" autoplay playsinline muted style="width:100%;border-radius:10px;background:#111;max-height:220px"></video>
        <canvas id="scan-canvas" hidden></canvas>
      </div>
      <div class="modal-actions" style="justify-content:flex-start">
        <button class="btn-ghost" id="scan-cam-btn">📷 摄像头扫码</button>
        <button class="btn-ghost" id="scan-cam-stop" style="display:none">⏹ 停止</button>
      </div>
      <div style="display:flex;gap:8px;align-items:center;margin-top:8px">
        <button class="btn-ghost" id="bill-file-btn" style="color:var(--brand);border-color:#BFDCCD">📎 上传票据（发票/合同/到货单…）</button>
        <input type="file" id="bill-file-input" accept="image/*,.pdf" style="display:none">
        <span id="bill-file-name" style="font-size:11px;color:var(--sub)"></span>
      </div>
      <input id="scan-input" placeholder="输入单据码 / std 编码（如 RC01000001、FRM-HOTPOT-0001-V1、PR-202608-0001）">
      <div class="modal-actions">
        <button class="btn-primary" id="scan-go">🔍 识别</button>
        <button class="btn-ghost" id="scan-close">关闭</button>
      </div>
      <div id="scan-result" class="scan-result"></div>
    </div>
  </div>

  <!-- 改密弹窗 -->
  <div id="pwd-modal" class="modal hidden">
    <div class="modal-box">
      <h3>🔑 修改密码</h3>
      <input type="password" id="pwd-old" placeholder="原密码">
      <input type="password" id="pwd-new" placeholder="新密码（至少 <?php echo deskPwMinLen(); ?> 位）">
      <div class="modal-actions">
        <button class="btn-primary" id="pwd-save">保存</button>
        <button class="btn-ghost" data-close="pwd-modal">取消</button>
      </div>
      <div id="pwd-result" class="scan-result"></div>
    </div>
  </div>

  <script>window.PORTAL_USER = <?php echo json_encode(['display' => $me['display'], 'role' => $me['role'], 'username' => $me['username']], JSON_UNESCAPED_UNICODE); ?>;
window.PORTAL_ENGINES = <?php echo json_encode($ENGINES); ?>;</script>
  <script src="/assets/jsqr.js"></script>
  <!-- 🔒 P3-B5（填无漏 2026-09-16）· 令牌硬化：原为【硬编码 v=20260817】⇒ portal.js 改动永不到客户端（交付≠生效）；改为 filemtime 令牌，与策元母本同款。判据：改后页面引用 ?v=<mtime> 且 window.openTabByCode.length===2。 -->
<script src="/assets/portal.js?v=<?= @filemtime(__DIR__ . '/../assets/portal.js') ?: '20260817' ?>"></script>
  <script><?php echo class_exists('VoiceAssistant', false) ? VoiceAssistant::js() : ''; ?></script>
<?php endif; ?>
</body>
</html>
<?php
    exit;
}