<?php
/* ---------------- 系统配置中心页 v3（左侧导航 + 右侧表单 · AI/Agent 分页签） ---------------- */
if ($method === 'GET' && ($path === '/config' || $path === '/config/')) {
    redirect('/sysconfig');
}
if ($method === 'GET' && $path === '/sysconfig') {
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    $app = (string) ($_GET['app'] ?? 'config');
    // 权限分级：系统配置=admin；业务开发/报表开发=admin+developer（三类型员工分工）
    $appTitles = ['config' => '系统配置中心', 'data' => '数据建模 · 字典与字段', 'form' => '表单与流程设计', 'report' => '报表开发'];
    $appIcons = ['config' => '⚙️', 'data' => '🧱', 'form' => '📝', 'report' => '📊'];
    $allowedRoles = ['admin'];
    if (in_array($app, ['data', 'form'], true)) { $allowedRoles[] = 'developer'; }
    if ($app === 'report') { $allowedRoles = ['admin', 'developer', 'reporter']; }
    $hasOk = false;
    foreach ($allowedRoles as $ar) { if (hasRole($me, $ar)) { $hasOk = true; break; } }
    if (!$hasOk) { http_response_code(403); exit('无权限访问该应用（' . ($appTitles[$app] ?? '') . '）'); }
    $title = ($appIcons[$app] ?? '⚙️') . ' ' . ($appTitles[$app] ?? '系统配置中心') . ' · 鲜锋';
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= htmlspecialchars($title) ?></title>
    <link rel="stylesheet" href="/assets/app-frame.css?v=20260812">
    <!-- AG Grid CSS 本地化（离线可用 · 2026-09-16 掘其用修：原走 unpkg 外网，离线必挂） -->
    <link rel="stylesheet" href="/assets/ag-grid/ag-grid.min.css?v=<?= @filemtime(__DIR__ . '/../assets/ag-grid/ag-grid.min.css') ?: '20260812' ?>">
    <link rel="stylesheet" href="/assets/ag-grid/ag-theme-alpine.min.css?v=<?= @filemtime(__DIR__ . '/../assets/ag-grid/ag-theme-alpine.min.css') ?: '20260812' ?>">
    <script src="/assets/ag-grid-enterprise.min.js"></script>
<script>if(window.agGrid&&agGrid.LicenseManager){agGrid.LicenseManager.setLicenseKey('[30.2]QHhpYW5mZW5n_NDA4OTk3NDM5OTAwMA==86bf8b03d5fbd9f110354dcd6b238bc2');}</script>
<script>if(window.agGrid&&agGrid.ModuleRegistry){var ms=[];if(agGrid.AllModule){ms.push(agGrid.AllModule);}else{var MK=["AllCommunityModule","AllEnterpriseModule","MasterDetailModule","RowGroupingModule","RangeSelectionModule","ExcelExportModule","SetFilterModule","GridChartsModule","RichSelectModule","SideBarModule","MenuModule","ClipboardModule"];MK.forEach(function(m){if(agGrid[m])ms.push(agGrid[m]);});}if(ms.length)agGrid.ModuleRegistry.registerModules(ms);}</script>
<script src="/assets/ag-grid-zh.js"></script>
<script src="/assets/report-cap.js"></script>

    <link rel="stylesheet" href="/assets/sysconfig-page.css?v=20260818"><script src="/assets/icons.js?v=20260812"></script>
<script src="/assets/icon-picker.js?v=20260812"></script>
</head><body>
    <?php if ($app === 'report' || $app === 'form' || $app === 'entity' || $app === 'apps'): ?>
    <!-- 报表/表单/实体/应用已用标准 APP 模板（左清单+右页签），取缔冗余导航 -->
    <?php else: ?>
    <div class="nav">
      <div class="t"><?= htmlspecialchars(($appIcons[$app] ?? '⚙️') . ' ' . ($appTitles[$app] ?? '配置中心')) ?></div>
      <?php if ($app === 'config'): ?>
      <!-- 🆕 配置全局搜索（2026-08-16 · 纯前端过滤，零后端） -->
      <div style="padding:8px 10px"><input id="cfg-kw" type="search" placeholder="🔍 搜配置（名称/键）…" oninput="cfgFilter()" autocomplete="off" name="cfg-search-kw" readonly onfocus="this.removeAttribute('readonly')" style="width:100%;padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px;box-sizing:border-box"></div>
      <?php endif; ?>
      <div id="nav-list"></div>
      <div style="margin-top:auto;padding:12px 14px;font-size:11px;color:var(--sub);border-top:1px solid var(--line)"><?= $app === 'config' ? '原则：一切皆可配置<br>代码不写死 · AI 可调' : ($app === 'report' ? '报表开发：查询分析器<br>→ 视图 → 报表数据源' : '业务开发：配置即系统<br>字典 → 字段 → 表单 → 流程') ?></div>
    </div>
    <?php endif; ?>
    <div class="main" id="main">
    <?php if ($app === 'config'): ?>
    <!-- 🚀 指挥舱状态带：平台配置体征（内容区顶部） -->
    <div class="cf-strip" id="cf-strip">
      <div class="cf-cell" onclick="renderMain(0)" title="配置消费率（已消费/总数）"><span class="cf-n" id="cf-health">—</span><span class="cf-l">配置健康度</span></div>
      <div class="cf-cell" onclick="openDeadCfg()" title="从未被代码消费的配置项"><span class="cf-n" id="cf-dead">—</span><span class="cf-l">死配置</span></div>
      <div class="cf-cell" onclick="goAudit()" title="今日修改过的配置"><span class="cf-n" id="cf-changed">—</span><span class="cf-l">今日变更</span></div>
      <div class="cf-cell" title="配置总条目"><span class="cf-n" id="cf-total">—</span><span class="cf-l">配置总数</span></div>
      <div class="cf-cell cf-ai" id="cf-ai" title="AI 对配置健康度的洞察"><span class="cf-n">💡</span><span class="cf-l">AI 洞察</span></div>
    </div>
    
    <?php endif; ?>
      <?php if ($app === 'report'): ?>
      <!-- 🧭 左上：APP 简介 -->
      <div class="as-intro">
        <div class="ai-icon">📊</div>
        <div class="ai-name">报表开发</div>
        <div class="ai-desc">业务自己配报表：选实体→选字段→分组统计→图表；AG Grid 超级可配置（分页/状态栏/分组/聚合/透视/导出/图表/主从），查询分析器 SQL 只读白名单。</div>
        <div class="ai-tags"><span class="ai-tag">超级可配置</span><span class="ai-tag">AG Grid</span><span class="ai-tag">20万行</span><span class="ai-tag">AI 生成 SQL</span></div>
      </div>
      <!-- 右上：状态角标 -->
      <div class="as-stats" id="rb-stats"></div>
      <!-- 🧱 标准 APP 模板：报表开发 -->
      <div class="appf">
        <div class="appf-side">
          <div class="as-bar"><input class="as-s" id="rb-kw" placeholder="🔍 检索报表…" oninput="appfFilter('rb')"><button class="as-a" onclick="openReportModal(0)">＋ 新增</button></div>
          <div class="as-head">📊 报表清单 <span style="flex:1"></span><span id="rb-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
          <div class="as-list" id="rb-list"><div class="empty">加载中…</div></div>
        </div>
        <div class="appf-main">
          <div class="appf-tabs">
            <a class="appf-tab on" data-i="0" onclick="appfTab(0)">① 报表中心<span class="at-code">RB01</span></a>
            <a class="appf-tab" data-i="1" onclick="appfTab(1)">② 查询分析器<span class="at-code">RB02</span></a>
          </div>
          <div class="appf-sec on" data-i="0" id="report-list"></div>
          <div class="appf-sec" data-i="1" style="height:calc(100vh - 200px);border:1px solid var(--line);border-radius:12px;overflow:hidden;background:var(--white)"><iframe src="/reports" style="width:100%;height:100%;border:none"></iframe></div>
        </div>
      </div>
      <?php elseif ($app === 'entity'): ?>
      <!-- 🧭 左上：APP 简介 -->
      <div class="as-intro">
        <div class="ai-icon">🗃️</div>
        <div class="ai-name">实体中心</div>
        <div class="ai-desc">业务实体 = 数据底座（骨架）：实体名/用途 + 字段（描述/类型/长度/唯一/编码）+ 子表实体；唯一约束、编码生成已内置；字段绑定数据字典。</div>
        <div class="ai-tags"><span class="ai-tag">实体建模</span><span class="ai-tag">字段治理</span><span class="ai-tag">唯一约束</span><span class="ai-tag">编码生成</span></div>
      </div>
      <!-- 右上：状态角标 -->
      <div class="as-stats" id="bm-stats"></div>
      <!-- 🧱 标准 APP 模板：实体中心 -->
      <div class="appf">
        <div class="appf-side">
          <div class="as-bar"><input class="as-s" id="bm-kw" placeholder="🔍 检索实体…" oninput="appfFilter('bm')"><button class="as-a" onclick="openEntityModal(0)">＋ 新增实体</button></div>
          <div class="as-head">🗃️ 实体清单 <span style="flex:1"></span><span id="bm-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
          <div class="as-list" id="bm-list"><div class="empty">加载中…</div></div>
        </div>
        <div class="appf-main">
          <div class="appf-tabs">
            <a class="appf-tab on" data-i="0" onclick="appfTab(0)">① 实体列表<span class="at-code">ENT01</span></a>
            <a class="appf-tab" data-i="1" onclick="appfTab(1)">② 字段维护<span class="at-code">ENT02</span></a>
            <a class="appf-tab" data-i="2" onclick="appfTab(2)">③ 数据字典<span class="at-code">ENT03</span></a>
          </div>
          <div class="appf-pane on">
            <div id="entity-list"></div>
          </div>
          <div class="appf-pane">
            <div id="entity-fields" class="empty">← 左侧点实体，管理其字段</div>
          </div>
          <div class="appf-pane">
            <div id="entity-dicts" class="empty">加载字典…</div>
          </div>
        </div>
      </div>
      <?php elseif ($app === 'apps'): ?>
      <!-- 🧭 左上：APP 简介 -->
      <div class="as-intro">
        <div class="ai-icon">📦</div>
        <div class="ai-name">应用中心</div>
        <div class="ai-desc">平台所有 APP（业务应用）集中管理：代号/名称/图标/类型/业务域/状态/页签；新增编辑、启停发布、页签维护；授权走「授权中心」。</div>
        <div class="ai-tags"><span class="ai-tag">APP 引擎</span><span class="ai-tag">页签管理</span><span class="ai-tag">9 域归属</span><span class="ai-tag">指令码直达</span></div>
      </div>
      <!-- 右上：状态角标 -->
      <div class="as-stats" id="bm-stats"></div>
      <!-- 🧱 标准 APP 模板：应用中心 -->
      <div class="appf">
        <div class="appf-side">
          <div class="as-bar"><input class="as-s" id="bm-kw" placeholder="🔍 检索 APP…" oninput="appfFilter('bm')"><button class="as-a" onclick="openAppModal(0)">＋ 新增 APP</button></div>
          <div class="as-head">📦 APP 清单 <span style="flex:1"></span><span id="bm-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
          <div class="as-list" id="bm-list"><div class="empty">加载中…</div></div>
        </div>
        <div class="appf-main">
          <div class="appf-tabs">
            <a class="appf-tab on" data-i="0" onclick="appfTab(0)">① APP 列表<span class="at-code">APP01</span></a>
            <a class="appf-tab" data-i="1" onclick="appfTab(1)">② 页签管理<span class="at-code">APP02</span></a>
            <a class="appf-tab" data-i="2" onclick="appfTab(2)">③ 授权中心<span class="at-code">APP03</span></a>
          </div>
          <div class="appf-pane on">
            <div id="app-list"></div>
          </div>
          <div class="appf-pane">
            <div id="app-tabs" class="empty">← 左侧选 APP，管理其页签</div>
          </div>
          <div class="appf-pane">
            <div class="empty" style="padding:30px;text-align:center">🔐 授权中心请访问 <a href="/app-grants.php" style="color:var(--brand2)">app-grants.php</a>（资源/主体双维 + 页签级授权）</div>
          </div>
        </div>
      </div>
      <?php elseif ($app === 'form'): ?>
      <!-- 🧭 左上：APP 简介 -->
      <div class="as-intro">
        <div class="ai-icon">📝</div>
        <div class="ai-name">表单流程</div>
        <div class="ai-desc">业务表单 = 字段定义 + 分区布局 + 独立页面呈现；流程审批编排节点流转；AI 一键设计表单，零代码拖拽配置。</div>
        <div class="ai-tags"><span class="ai-tag">拖拽布局</span><span class="ai-tag">分区表单</span><span class="ai-tag">流程审批</span><span class="ai-tag">AI 设计</span></div>
      </div>
      <!-- 右上：状态角标 -->
      <div class="as-stats" id="bm-stats"></div>
      <!-- 🧱 标准 APP 模板：表单流程 -->
      <div class="appf">
        <div class="appf-side">
          <div class="as-bar"><input class="as-s" id="bm-kw" placeholder="🔍 检索表单…" oninput="appfFilter('bm')"><button class="as-a" onclick="openFormModal(0)">＋ 新增</button></div>
          <div class="as-head">📝 表单清单 <span style="flex:1"></span><span id="bm-count" style="font-size:11px;color:var(--warm-gray)">0</span></div>
          <div class="as-list" id="bm-list"><div class="empty">加载中…</div></div>
        </div>
        <div class="appf-main">
          <div class="appf-tabs">
            <a class="appf-tab on" data-i="0" onclick="appfTab(0)">① 表单中心<span class="at-code">BM01</span></a>
            <a class="appf-tab" data-i="1" onclick="appfTab(1)">② 流程中心<span class="at-code">BM02</span></a>
          </div>
          <div class="appf-sec on" data-i="0" id="form-list"></div>
          <div class="appf-sec" data-i="1" id="flow-list"></div>
        </div>
      </div>
      <?php endif; ?>
      <div id="app-main"></div>
    </div>
    <div id="model-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:99">
      <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:460px;max-height:86vh;overflow:auto;background:var(--white);border-radius:14px;padding:18px">
        <h3 style="font-size:15px;margin-bottom:12px"><span id="mm_title">＋ 添加模型</span> <span style="color:var(--sub);font-size:11px">（供应商→自动填地址→枚举模型）</span></h3>
        <div class="row"><label>模型供应商</label><select id="mm_sup" onchange="mmSupChanged()"></select></div>
        <div class="row"><label>API 地址</label><input id="mm_base" placeholder="选择供应商自动填充" style="flex:1"></div>
        <div class="row"><label>API Key</label><input id="mm_key" type="password" placeholder="本地 Ollama 可空" style="flex:1"></div>
        <div class="row"><label>模型名称</label><select id="mm_model" style="flex:1"><option>(点「枚举模型」从地址拉取)</option></select><button class="enum" onclick="mmEnum()">枚举模型</button></div>
        <div class="row"><label>显示名称</label><input id="mm_name" placeholder="如 本地Qwen" style="flex:1"></div>
        <div class="row"><label>能力等级</label><select id="mm_tier"><option value="lite">轻量(快)</option><option value="standard" selected>标准</option><option value="pro">优秀(强)</option></select></div>
        <div class="row"><label>角色用途</label><select id="mm_role"><option value="智能对话">智能对话</option><option value="向量">向量</option><option value="重排序">重排序</option><option value="图像分析">图像分析</option><option value="文档分析">文档分析</option></select>
          <span style="font-size:11px;color:var(--sub)"><input type="checkbox" id="mm_required" checked> 必选</span></div>
        <div style="border:1px solid var(--line);border-radius:10px;margin-top:10px">
          <div style="padding:8px 12px;background:#f6f5f1;border-radius:10px 10px 0 0;font-size:12px;cursor:pointer" onclick="var d=document.getElementById('mm_adv');d.style.display=d.style.display==='none'?'block':'none'">⚙️ 高级设置 ▾</div>
          <div id="mm_adv" style="display:none;padding:10px 12px">
            <div class="row"><label><input type="checkbox" id="mm_vision"> 启用图片</label><span style="font-size:11px;color:var(--sub)">(支持图片输入的模型)</span></div>
            <div class="row"><label><input type="checkbox" id="mm_r1"> R1 参数</label><span style="font-size:11px;color:var(--sub)">(QWQ/R1 系列必开，避免 400)</span></div>
            <div class="row"><label>上下文窗口</label><input id="mm_ctx" type="number" value="32768" style="width:90px"><span style="font-size:11px;color:var(--sub)">128k/256k/512k</span></div>
            <div class="row"><label>最大输出 Token</label><input id="mm_max" type="number" value="4096" style="width:90px"></div>
            <div class="row"><label>温度</label><input id="mm_temp" type="number" value="0.7" min="0" max="2" step="0.1" style="width:70px"></div>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">
          <button class="save" style="background:var(--cream-2);color:var(--ink-2)" onclick="closeModelModal()">取消</button>
          <button class="save" onclick="addModel()">保存</button>
        </div>
      </div>
    </div>
    <div id="agent-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:99">
      <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:540px;max-height:88vh;overflow:auto;background:var(--white);border-radius:14px;padding:18px">
        <h3 style="font-size:15px;margin-bottom:12px"><span id="am_title">+ 新建智能体</span></h3>
        <div class="row"><label>代号</label><input id="am_code" placeholder="如 recipe_opt（唯一）" style="flex:1;font-family:monospace"></div>
        <div class="row"><label>名称</label><input id="am_name" placeholder="如 配方优化师" style="flex:1"></div>
        <div class="row"><label>图标</label><input id="am_icon" style="width:60px" value="🤖"><span style="font-size:11px;color:var(--sub)">域</span><select id="am_domain"><option>研发</option><option>生产</option><option>采购</option><option>质量</option><option>仓储</option><option>销售</option><option>财务</option><option>人力</option><option>大脑</option><option>支持</option></select></div>
        <div class="row"><label>绑定模块</label><input id="am_module" placeholder="如 配方中心" style="flex:1"></div>
        <div class="row"><label>职责</label><input id="am_role" placeholder="一句话说明职责" style="flex:1"></div>
        <div class="row"><label>模型</label><select id="am_model"><option value="auto">auto 智能路由</option><option value="spec">指定模型…</option></select>
          <span style="font-size:11px;color:var(--sub)">等级</span><select id="am_tier"><option value="auto">auto</option><option value="lite">lite</option><option value="standard">standard</option><option value="pro">pro</option></select>
          <span style="font-size:11px;color:var(--sub)">温度</span><input id="am_temp" type="number" step="0.1" min="0" max="2" value="0.7" style="width:56px">
          <span style="font-size:11px;color:var(--sub)">Token</span><input id="am_max" type="number" value="4096" style="width:70px"></div>
        <div class="row" style="align-items:flex-start"><label>系统提示词</label><textarea id="am_prompt" placeholder="智能体的人设与行为准则" style="flex:1;height:70px"></textarea></div>
        <div class="row"><label>输出格式</label><select id="am_format"><option value="markdown">markdown</option><option value="json">json</option><option value="table">表格</option></select>
          <span style="font-size:11px;color:var(--sub)">知识域</span><input id="am_kd" placeholder="关联经验库分类" style="width:140px">
          <span style="font-size:11px;color:var(--sub)">快捷指令</span><input id="am_sc" placeholder="/recipe-opt" style="width:110px;font-family:monospace"></div>
        <div class="row" style="border:none"><label>学习</label><span style="font-size:11px;color:var(--sub)"><input type="checkbox" id="am_learn" checked> 记录经验</span>
          <span style="font-size:11px;color:var(--sub)"><input type="checkbox" id="am_ref" checked> 参考经验（RAG）</span></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px">
          <button class="save" style="background:var(--cream-2);color:var(--ink-2)" onclick="closeAgentModal()">取消</button>
          <button class="save" onclick="saveAgent()">保存</button>
        </div>
      </div>
    </div>
    <div id="agent-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:99">
      <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:540px;max-height:88vh;overflow:auto;background:var(--white);border-radius:14px;padding:18px">
        <h3 style="font-size:15px;margin-bottom:12px"><span id="am_title">＋ 新建智能体</span></h3>
        <div class="row"><label>代号</label><input id="am_code" placeholder="如 recipe_opt（唯一）" style="flex:1;font-family:monospace"></div>
        <div class="row"><label>名称</label><input id="am_name" placeholder="如 配方优化师" style="flex:1"></div>
        <div class="row"><label>图标</label><input id="am_icon" style="width:60px" value="🤖"><span style="font-size:11px;color:var(--sub)">域</span><select id="am_domain"><option>研发</option><option>生产</option><option>采购</option><option>质量</option><option>仓储</option><option>销售</option><option>财务</option><option>人力</option><option>大脑</option><option>支持</option></select></div>
        <div class="row"><label>绑定模块</label><input id="am_module" placeholder="如 配方中心" style="flex:1"></div>
        <div class="row"><label>职责</label><input id="am_role" placeholder="一句话说明职责" style="flex:1"></div>
        <div class="row"><label>模型</label><select id="am_model"><option value="auto">auto 智能路由</option></select>
          <span style="font-size:11px;color:var(--sub)">等级</span><select id="am_tier"><option value="auto">auto</option><option value="lite">lite</option><option value="standard">standard</option><option value="pro">pro</option></select>
          <span style="font-size:11px;color:var(--sub)">温度</span><input id="am_temp" type="number" step="0.1" min="0" max="2" value="0.7" style="width:56px">
          <span style="font-size:11px;color:var(--sub)">Token</span><input id="am_max" type="number" value="4096" style="width:70px"></div>
        <div class="row" style="align-items:flex-start"><label>系统提示词</label><textarea id="am_prompt" placeholder="智能体的人设与行为准则" style="flex:1;height:70px"></textarea></div>
        <div class="row"><label>输出格式</label><select id="am_format"><option value="markdown">markdown</option><option value="json">json</option><option value="table">表格</option></select>
          <span style="font-size:11px;color:var(--sub)">知识域</span><input id="am_kd" placeholder="关联经验库分类" style="width:140px">
          <span style="font-size:11px;color:var(--sub)">快捷指令</span><input id="am_sc" placeholder="/recipe-opt" style="width:110px;font-family:monospace"></div>
        <div class="row" style="border:none"><label>学习</label><span style="font-size:11px;color:var(--sub)"><input type="checkbox" id="am_learn" checked> 记录经验</span>
          <span style="font-size:11px;color:var(--sub)"><input type="checkbox" id="am_ref" checked> 参考经验（RAG）</span></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px">
          <button class="save" style="background:var(--cream-2);color:var(--ink-2)" onclick="closeAgentModal()">取消</button>
          <button class="save" onclick="saveAgent()">保存</button>
        </div>
      </div>
    </div>
    <div id="c2a-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:99">
      <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:480px;max-height:86vh;overflow:auto;background:var(--white);border-radius:14px;padding:18px">
        <h3 style="font-size:15px;margin-bottom:12px"><span id="mm_title2">＋ 添加账号会话</span></h3>
        <div class="row"><label>账号名称</label><input id="c2a_name" placeholder="如：主账号 / 小号A" style="flex:1"></div>
        <div class="row"><label>服务端口</label><input id="c2a_port" type="number" value="8791" style="width:100px"><span style="font-size:11px;color:var(--sub)">每账号一个端口（8791/8793/8795…）</span></div>
        <div class="row" style="align-items:flex-start"><label>Token</label><textarea id="c2a_token" placeholder="官网控制台提取的 token（必填）" style="flex:1;height:50px;font-family:monospace"></textarea></div>
        <div class="row" style="align-items:flex-start"><label>Cookies</label><textarea id="c2a_cookies" placeholder="document.cookie 输出（选填，可空）" style="flex:1;height:50px;font-family:monospace"></textarea></div>
        <div style="font-size:11px;color:var(--sub);background:var(--cream);border-radius:8px;padding:8px 10px;margin-top:4px">
          提取方法：登录 chat.deepseek.com → F12 控制台粘贴：<code style="font-size:10px">copy(JSON.stringify({token:JSON.parse(localStorage.getItem('userToken')).value,cookies:document.cookie}))</code> → 回车自动复制
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">
          <button class="save" style="background:var(--cream-2);color:var(--ink-2)" onclick="closeC2aModal()">取消</button>
          <button class="save" onclick="saveC2a()">保存</button>
        </div>
      </div>
    </div>
    <script>
    function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;"}[c];});}
    /* 报表开发 APP：报表设计 / 查询分析器 双 tab 切换 */
    function switchAppTab(t){
      var rb=document.getElementById('apptab-report'), sb=document.getElementById('apptab-studio'), sf=document.getElementById('studio-frame'), am=document.getElementById('app-main');
      if(!rb) return;
      var isStudio = t==='studio';
      rb.classList.toggle('active', !isStudio);
      sb.classList.toggle('active', isStudio);
      if(sf) sf.style.display = isStudio ? 'block' : 'none';
      if(am) am.style.display = isStudio ? 'none' : 'block';
    }
    var allGroups=[],activeIdx=0;
    function renderMain(idx){
      activeIdx=idx;
      var g=allGroups[idx],h='<h2>'+esc(g.title)+'</h2><div class="sub">'+esc(g.items.length)+' 项可配置</div>';
      // AI 模型和 Agent 内部分子标题
      var aiSecs=g.title.indexOf('AI')>=0?['通用 LLM','ai_llm_']:g.title.indexOf('Agent')>=0?['配方生成','agent_recipe_']:null;
      if(aiSecs&&g.title.indexOf('AI 模型')>=0){
        h+='<div class="card"><div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid var(--line)">'+
           '<span style="font-size:12px;font-weight:500">配置模式</span>'+
           '<span class="mode-sw" id="mode-sw"><button class="mode-btn'+(configMode==='manual'?' active':'')+'" data-m="manual" onclick="setMode(\'manual\')">手动配置</button><button class="mode-btn'+(configMode==='auto'?' active':'')+'" data-m="auto" onclick="setMode(\'auto\')">自动配置</button></span>'+
           '<span style="font-size:11px;color:var(--amber);background:var(--gold-2);padding:3px 10px;border-radius:10px">⚠️ 切换配置模式或修改向量模型将触发重新学习</span></div>'+
           '<div class="ptabs" id="ptabs">'+
           '<button class="ptab active" data-m="llm" onclick="showPool(\'llm\')">🧠 LLM 对话</button>'+
           '<button class="ptab" data-m="vision" onclick="showPool(\'vision\')">📸 图片识别</button>'+
           '<button class="ptab" data-m="embedding" onclick="showPool(\'embedding\')">🔍 向量</button>'+
           '<button class="ptab" data-m="rerank" onclick="showPool(\'rerank\')">🔀 重排序</button>'+
           '<button class="ptab" data-m="imagegen" onclick="showPool(\'imagegen\')">🎨 图片生成</button>'+
           '<button class="ptab" data-m="local_llm" onclick="showPool(\'local_llm\')">🖥 本地推理</button>'+
           '</div><div id="pool-wrap" style="min-height:80px"></div></div>';
        h+='<div class="card"><h4 style="font-size:13px;margin-bottom:10px">🧭 智能路由</h4><div class="row"><label>路由测试</label><input id="route-task" placeholder="输入任务描述，观察模型分配（如：生成香辣牛肉酱配方并分析成本）" style="flex:1"><button class="save" onclick="testRoute()">试路由</button><span class="saved" id="ok_route"></span></div>'+
           '<div class="row" style="border:none"><label></label><span style="font-size:11px;color:var(--sub)">简单问题 → 轻量模型（快）｜复杂问题 → 优秀模型（强）｜同等级按实测延迟择优</span></div></div>';
      }else if(aiSecs&&g.title.indexOf('Agent')>=0){
        h+='<div class="card"><div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">'+
          '<span style="font-size:12px;color:var(--sub)" id="agent-count">智能体中心</span><span style="flex:1"></span>'+
          '<button class="save" onclick="openAgentModal()">＋ 新建智能体</button></div>'+
          '<div id="agent-list" style="font-size:12px"></div></div>';
      }else if(g.title.indexOf('chat2api')>=0||g.title.indexOf('会话')>=0){
        h+='<div class="card"><h4>🔌 chat2api 会话（多账号 · 多端口 · 官网免费对话）</h4>'+
          '<div style="font-size:11px;color:var(--sub);margin-bottom:10px;background:var(--gold-2);border-radius:8px;padding:8px 10px">📱 获取会话：手机/电脑登录 <b>chat.deepseek.com</b> → 浏览器控制台执行下方代码 → 复制输出 → 粘贴到「Token」框保存</div>'+
          '<div style="margin-bottom:10px"><button class="save" onclick="openC2aModal()">＋ 添加账号会话</button> <button class="test-btn" style="margin-left:6px" onclick="toast(\'console 提取代码：\n\ncopy(JSON.stringify({token: JSON.parse(localStorage.getItem(\\\'userToken\\\')).value, cookies: document.cookie}))\n\n在 chat.deepseek.com 登录后 F12 → Console → 粘贴执行 → 自动复制\')">📋 获取会话指引</button></div>'+
          '<div id="c2a-list" style="font-size:12px"></div></div>';
      }else if(g.title.indexOf('字典中心')>=0){
        h+='<div id="dict-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('字段中心')>=0){
        h+='<div id="field-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('报表中心')>=0){
        h+='<div id="report-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('流程中心')>=0){
        h+='<div id="flow-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('表单中心')>=0){
        h+='<div id="form-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('本体中心')>=0){
        h+='<div id="ontology-list" style="font-size:12px"></div>';
      }else if(g.title.indexOf('日志')>=0){
        h+='<div class="card">'+g.items.map(function(it){return '<div style="padding:3px 0;font-size:11.5px;font-family:monospace;color:var(--sub);border-bottom:1px solid var(--line)">'+esc(it.value)+'</div>';}).join('')+'</div>';
      }else if(g.title.indexOf('品牌')>=0||g.title.indexOf('Logo')>=0){
        /* 🎨 品牌形象专属卡片 */
        var mk={};g.items.forEach(function(it){mk[it.key]=it;});
        var logo=(mk['brand_logo']||{}).value||'/assets/portal.svg';
        h+='<div class="card"><h4>🖼 平台品牌</h4>'+
          '<div style="display:flex;align-items:center;gap:16px;padding:6px 0">'+
          '<div style="width:64px;height:64px;border:1px solid var(--line);border-radius:14px;display:flex;align-items:center;justify-content:center;overflow:hidden;background:var(--white)"><img id="brand-logo-prev" src="'+esc(logo)+'" style="max-width:52px;max-height:52px;object-fit:contain" onerror="this.style.opacity=.2"></div>'+
          '<div style="flex:1"><div style="font-size:12px;color:var(--sub);margin-bottom:8px">上传 Logo（PNG/SVG，建议 512×512）</div>'+
          '<input type="file" id="brand-logo-file" accept="image/png,image/svg+xml,image/jpeg" style="font-size:12px">'+
          '<button class="save" style="margin-left:8px" onclick="uploadLogo()">上传</button>'+
          '<span class="saved" id="ok_brand_logo"></span></div></div>'+
          '<div class="row"><label>Logo URL</label><input id="v_brand_logo" value="'+esc(logo)+'" style="min-width:240px"><button class="save" onclick="saveCfg(\'brand_logo\')">保存</button><span class="saved" id="ok_brand_logo2"></span></div>'+
          '<div class="row"><label>品牌标语</label><input id="v_brand_slogan" value="'+esc((mk['brand_slogan']||{}).value||'')+'" placeholder="让工厂拥有生命" style="min-width:240px"><button class="save" onclick="saveCfg(\'brand_slogan\')">保存</button><span class="saved" id="ok_brand_slogan"></span></div>'+
          '<div class="row"><label>平台名称</label><input id="v_brand_site_name" value="'+esc((mk['brand_site_name']||{}).value||'')+'" placeholder="鲜锋平台" style="min-width:240px"><button class="save" onclick="saveCfg(\'brand_site_name\')">保存</button><span class="saved" id="ok_brand_site_name"></span></div>'+
          '</div>';
      }else if(g.title.indexOf('消息平台')>=0||g.title.indexOf('企微')>=0||g.title.indexOf('SMTP')>=0){
        /* 📡 消息平台专属卡片：企业微信机器人 + SMTP */
        var mk={};g.items.forEach(function(it){mk[it.key]=it;});
        var mkVal=function(k,d){var x=mk[k];return x?String(x.value||''):d;};
        h+='<div class="card"><h4>🤖 企业微信机器人</h4>'+
          '<div class="row"><label>启用推送</label><span class="toggle'+(mkVal('wecom_bot_enabled')==='true'||mkVal('wecom_bot_enabled')==='1'?' on':'')+'" id="tg_wecom_bot_enabled" onclick="toggleCfg(\'wecom_bot_enabled\')"><span></span></span></div>'+
          '<div class="row"><label>Webhook 地址</label><input id="v_wecom_bot_webhook" value="'+esc(mkVal('wecom_bot_webhook'))+'" placeholder="https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=..." style="min-width:320px"><button class="save" onclick="saveCfg(\'wecom_bot_webhook\')">保存</button><span class="saved" id="ok_wecom_bot_webhook"></span></div>'+
          '<div class="row"><label>加签密钥</label><input id="v_wecom_bot_secret" type="password" value="'+esc(mkVal('wecom_bot_secret'))+'" style="min-width:240px"><button class="save" onclick="saveCfg(\'wecom_bot_secret\')">保存</button><span class="saved" id="ok_wecom_bot_secret"></span></div>'+
          '<div class="row"><label></label><button class="test-btn" onclick="testWecom()">📤 测试推送</button><span class="saved" id="ok_wecom_test"></span></div></div>'+
          '<div class="card"><h4>📧 SMTP 邮件</h4>'+
          '<div class="row"><label>启用邮件</label><span class="toggle'+(mkVal('smtp_enabled')==='true'||mkVal('smtp_enabled')==='1'?' on':'')+'" id="tg_smtp_enabled" onclick="toggleCfg(\'smtp_enabled\')"><span></span></span></div>'+
          '<div class="row"><label>SMTP 主机</label><input id="v_smtp_host" value="'+esc(mkVal('smtp_host'))+'" placeholder="smtp.qq.com" style="min-width:240px"><button class="save" onclick="saveCfg(\'smtp_host\')">保存</button><span class="saved" id="ok_smtp_host"></span></div>'+
          '<div class="row"><label>端口 / 加密</label><input id="v_smtp_port" type="number" value="'+esc(mkVal('smtp_port','465'))+'" style="width:90px"><select id="v_smtp_secure"><option value="ssl"'+(mkVal('smtp_secure')==='ssl'?' selected':'')+'>SSL(465)</option><option value="tls"'+(mkVal('smtp_secure')==='tls'?' selected':'')+'>TLS(587)</option><option value="none"'+(mkVal('smtp_secure')==='none'?' selected':'')+'>无</option></select><button class="save" onclick="saveCfg(\'smtp_port\');saveCfg(\'smtp_secure\')">保存</button></div>'+
          '<div class="row"><label>邮箱账号</label><input id="v_smtp_user" value="'+esc(mkVal('smtp_user'))+'" placeholder="xianfeng@example.com" style="min-width:240px"><button class="save" onclick="saveCfg(\'smtp_user\')">保存</button><span class="saved" id="ok_smtp_user"></span></div>'+
          '<div class="row"><label>邮箱密码/授权码</label><input id="v_smtp_password" type="password" value="'+esc(mkVal('smtp_password'))+'" style="min-width:240px"><button class="save" onclick="saveCfg(\'smtp_password\')">保存</button><span class="saved" id="ok_smtp_password"></span></div>'+
          '<div class="row"><label>发件人</label><input id="v_smtp_from" value="'+esc(mkVal('smtp_from'))+'" placeholder="同账号" style="min-width:180px"><input id="v_smtp_from_name" value="'+esc(mkVal('smtp_from_name','鲜锋平台'))+'" placeholder="发件人名" style="min-width:140px"><button class="save" onclick="saveCfg(\'smtp_from\');saveCfg(\'smtp_from_name\')">保存</button></div>'+
          '<div class="row"><label></label><button class="test-btn" onclick="testSmtp()">📧 测试发送</button><span class="saved" id="ok_smtp_test"></span></div></div>';
      }else if(g.title.indexOf('敏感')>=0||g.title.indexOf('加密')>=0||g.items.some(function(x){return x.key==='sensitive_encrypt_key';})){
        /* 🔐 业务域敏感字段加密专属卡片 */
        var mk={};g.items.forEach(function(it){mk[it.key]=it;});
        var mkVal=function(k,d){var x=mk[k];return x?String(x.value||''):d;};
        var encKey=(mk['sensitive_encrypt_key']||{}).value||'';
        h+='<div class="card"><h4>🔐 业务域敏感字段加密</h4>'+
          '<div style="font-size:11.5px;color:var(--sub);background:var(--red-soft-2);border:1px solid #F7C1C1;border-radius:8px;padding:8px 10px;margin-bottom:10px">⚠️ 加密密钥一旦启用并写入数据，<b>请务必妥善保管</b>。丢失密钥将无法解密已加密字段（如身份证号、手机号等敏感字段）。</div>'+
          '<div class="row"><label>加密密钥</label><input id="v_sensitive_encrypt_key" type="password" value="'+esc(encKey)+'" placeholder="留空=不启用加密存储" style="min-width:280px"><button class="save" onclick="saveCfg(\'sensitive_encrypt_key\')">保存</button><span class="saved" id="ok_sensitive_encrypt_key"></span></div>'+
          '<div class="row"><label>加密算法</label><select id="v_sensitive_encrypt_algo"><option value="AES-256-GCM"'+(mkVal('sensitive_encrypt_algo')==='AES-256-GCM'?' selected':'')+'>AES-256-GCM（推荐）</option><option value="AES-256-CBC"'+(mkVal('sensitive_encrypt_algo')==='AES-256-CBC'?' selected':'')+'>AES-256-CBC</option></select><button class="save" onclick="saveCfg(\'sensitive_encrypt_algo\')">保存</button><span class="saved" id="ok_sensitive_encrypt_algo"></span></div>'+
          '<div class="row"><label></label><button class="test-btn" onclick="testEncrypt()">🧪 加密自测</button><span class="saved" id="ok_encrypt_test"></span></div></div>';
        /* 组内其余安全配置项照常渲染 */
        var rest=g.items.filter(function(it){return it.key!=='sensitive_encrypt_key'&&it.key!=='sensitive_encrypt_algo';});
        if(rest.length){h+='<div class="card">'+rest.map(function(it){
          var k=esc(it.key),v=esc(String(it.value||'')),t=it.type,isRo=k.indexOf('env_')===0||k.indexOf('sso_')===0||k.indexOf('engine_')===0||(k.indexOf('ai_')===0&&k.indexOf('ai_engine_')!==0)||k.indexOf('agent_')===0;
          var row='<div class="row"><label>'+esc(it.label)+'</label>';
          if(t==='bool'){row+='<span class="toggle'+(it.value?' on':'')+'" id="tg_'+k+'" onclick="toggleCfg(\''+k+'\')"><span></span></span>';}
          else if(t==='sync_placeholder'){row+='<span style="color:var(--amber);font-size:12px">📌 规划中（智味基座落地后经 API+目标端确认实现）</span>';}
          else if(t==='select'&&it.options){row+='<select id="v_'+k+'">'+it.options.split(',').map(function(o){var ov=o.trim();return '<option value="'+esc(ov)+'"'+(ov===v?' selected':'')+'>'+esc(ov)+'</option>';}).join('')+'</select>';}
          else{row+='<input id="v_'+k+'" value="'+esc(v)+'"'+(t==='int'?' type="number"':'')+(isRo?' readonly style="background:#f6f5f1"':'')+'>';}
          if(!isRo)row+='<button class="save" onclick="saveCfg(\''+k+'\')">保存</button><span class="saved" id="ok_'+k+'"></span>';
          else row+='<span style="color:var(--sub);font-size:11px">参考</span>';
          row+='</div>';return row;
        }).join('')+'</div>';}
      }else{
        h+='<div class="card">'+g.items.map(function(it){
          var k=esc(it.key),v=esc(String(it.value||'')),t=it.type,isRo=k.indexOf('env_')===0||k.indexOf('db_')===0||k.indexOf('sso_')===0||k.indexOf('engine_')===0||(k.indexOf('ai_')===0&&k.indexOf('ai_engine_')!==0)||k.indexOf('agent_')===0;
          var row='<div class="row"><label>'+esc(it.label)+'</label>';
          if(t==='bool'){row+='<span class="toggle'+(it.value?' on':'')+'" id="tg_'+k+'" onclick="toggleCfg(\''+k+'\')"><span></span></span>';}
          else if(t==='sync_placeholder'){row+='<span style="color:var(--amber);font-size:12px">📌 规划中（智味基座落地后经 API+目标端确认实现）</span>';}
          else if(t==='json'){row+='<textarea id="v_'+k+'" style="height:50px;font-family:monospace;min-width:260px">'+esc(v)+'</textarea>';}
          else if(t==='select'&&it.options){row+='<select id="v_'+k+'">'+it.options.split(',').map(function(o){var ov=o.trim();return '<option value="'+esc(ov)+'"'+(ov===v?' selected':'')+'>'+esc(ov)+'</option>';}).join('')+'</select>';}
          else{row+='<input id="v_'+k+'" value="'+esc(v)+'"'+(t==='int'?' type="number"':'')+(isRo?' readonly style="background:#f6f5f1"':'')+'>';}
          if(!isRo)row+='<button class="save" onclick="saveCfg(\''+k+'\')">保存</button><span class="saved" id="ok_'+k+'"></span>';
          else row+='<span style="color:var(--sub);font-size:11px">参考</span>';
          row+='</div>';return row;
        }).join('')+'</div>';
      }
      document.getElementById('app-main').innerHTML=h;
      if(aiSecs&&g.title.indexOf('AI 模型')>=0)showPool(activeM);
      if(g.title.indexOf('chat2api')>=0||g.title.indexOf('会话')>=0)renderC2a();
      if(g.title.indexOf('字典中心')>=0)loadDicts();
      if(g.title.indexOf('字段中心')>=0)loadFields();
      if(g.title.indexOf('报表中心')>=0)loadReports();
      if(g.title.indexOf('流程中心')>=0)loadFlows();
      if(g.title.indexOf('表单中心')>=0)loadForms();
      if(g.title.indexOf('本体中心')>=0)loadOntology();
      if(aiSecs&&g.title.indexOf('Agent')>=0)renderAgents();
      /* 🔗 URL 直达：dev.php 点报表/表单编辑 → 打开完整编辑器 */
      var qp=new URLSearchParams(location.search);
      if(qp.get('open_report')){ var rid=parseInt(qp.get('open_report')); if(g.title.indexOf('报表中心')>=0){ setTimeout(function(){ openReportModal(rid); },500); } }
      if(qp.get('open_form')){ var fid=parseInt(qp.get('open_form')); if(g.title.indexOf('表单中心')>=0){ setTimeout(function(){ openDesignModal(fid); },500); } }
      document.querySelectorAll('.nav .n').forEach(function(b,i){b.classList.toggle('active',i===idx);});
    }
    function renderGroup(g,title,prefix){
      var items=g.items.filter(function(it){return it.key.indexOf(prefix)===0;});
      if(!items.length)return'';
      var h='<div class="card"><h4>'+esc(title)+' ('+items.length+')</h4>';
      items.forEach(function(it){
        var k=esc(it.key),v=esc(String(it.value||'')),t=it.type;
        h+='<div class="row"><label>'+esc(it.label)+'</label>';
        if(t==='bool'){h+='<span class="toggle'+(it.value?' on':'')+'" id="tg_'+k+'" onclick="toggleCfg(\''+k+'\')"><span></span></span>';}
        else if(t==='select'&&it.options){h+='<select id="v_'+k+'">'+it.options.split(',').map(function(o){var ov=o.trim();return '<option value="'+esc(ov)+'"'+(ov===v?' selected':'')+'>'+esc(ov)+'</option>';}).join('')+'</select>';}
        else{h+='<input id="v_'+k+'" value="'+esc(v)+'"'+(t==='int'?' type="number"':'')+'>';if(k.indexOf('_model')>=0)h+=' <button class="enum" onclick="enumModels(\''+k+'\')">枚举</button>';}
        h+='<button class="save" onclick="saveCfg(\''+k+'\')">保存</button><span class="saved" id="ok_'+k+'"></span></div>';
      });
      h+='</div>';return h;
    }
    var poolData=[],activeM='llm',configMode='manual';
    function setMode(mode){
      if(mode===configMode)return;
      configMode=mode;
      fetch('/api/sysconfig',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'key=ai_config_mode&value='+mode});
      document.querySelectorAll('.mode-btn').forEach(function(b){b.classList.toggle('active',b.dataset.m===mode);});
      var t=(document.querySelector('.main h2')||{}).textContent||''; if(t.indexOf('AI 模型')>=0)showPool(activeM);
      setTimeout(function(){toast('⚠️ 配置模式已切换——将触发知识库重新学习（向量索引重建）');},300);
    }
    var tierName={lite:'轻量',standard:'标准',pro:'优秀'};
    function showPool(m){
      activeM=m;
      document.querySelectorAll('.ptab').forEach(function(b){b.classList.toggle('active',b.dataset.m===m);});
      var items=poolData.filter(function(x){return x.mtype===m;});
      var h='<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">'+
        '<span style="font-size:12px;color:var(--sub)">'+items.length+' 个模型</span>'+
        '<span style="flex:1"></span>'+
        (configMode==='auto'
          ? '<span style="font-size:11px;color:var(--sub)">自动模式：扫描网关发现新模型→自动添加→自动测试</span><button class="test-btn" onclick="aiDiscover()">🔍 立即发现新模型</button>'
          : '<button class="test-btn" onclick="aiAutoConfig()">🤖 AI 自主配置</button><button class="save" onclick="openModelModal()">＋ 添加模型</button>')+'</div>';
      if(items.length){
        h+='<table class="ptable"><thead><tr><th>名称</th><th>模型</th><th>等级</th><th>权重</th><th>角色</th><th>状态</th><th>延迟</th><th>启用</th><th>操作</th></tr></thead><tbody>';
        /* 🎯 权重列：显示本模型权重 + 同类型占比 */
        var wsum=0; items.forEach(function(x){ wsum+=(parseInt(x.weight)||0); });
        items.forEach(function(x){
          var tierTag='<span class="tag tag-'+x.tier+'">'+tierName[x.tier]||x.tier+'</span>';
          var bdg=x.status==='passed'?'<span class="bdg bdg-ok">✅ 通过</span>':x.status==='failed'?'<span class="bdg bdg-fail">❌ 失败</span>':'<span class="bdg bdg-unt">⏳ 未测</span>';
          var lat=x.latency_ms?x.latency_ms+'ms':'—';
          h+='<tr><td class="mname">'+esc(x.name)+'</td><td class="mmodel">'+esc(x.model)+'</td><td>'+tierTag+'</td><td>'+((parseInt(x.weight)||0)>0?('<b>'+parseInt(x.weight)+'</b><span style="color:var(--sub);font-size:11px"> · '+(wsum>0?Math.round(parseInt(x.weight)/wsum*100):0)+'%</span>'):'<span style="color:var(--sub);font-size:11px">—</span>')+'</td><td style="color:var(--sub)">'+esc(x.role||'—')+'</td><td>'+bdg+'</td><td style="color:var(--sub)">'+lat+'</td>'+
            '<td><span class="toggle'+(x.enabled?' on':'')+'" onclick="toggleModel('+x.id+')"><span></span></span></td>'+
            '<td>'+(configMode==='auto'
              ? '<span style="color:var(--sub);font-size:11px">系统托管</span>'
              : '<button class="act-btn" onclick="testPoolModel('+x.id+')">测试</button><button class="act-btn" onclick="editModel('+x.id+')">编辑</button><button class="act-btn act-del" onclick="delModel('+x.id+')">删除</button>')+'</td></tr>';
        });
        h+='</tbody></table>';
      }else{
        h+='<div class="empty">暂无 '+tierName[m]||m+' 模型 — 点击右上角「＋ 添加模型」配置，测试通过后启用</div>';
      }
      document.getElementById('pool-wrap').innerHTML=h;
    }
    function loadPool(){fetch('/api/models').then(function(r){return r.json();}).then(function(j){poolData=j.pool||[];if(document.getElementById('pool-wrap'))showPool(activeM);});}
    var suppliers=[],editingId=0;
    function openModelModal(id){
      editingId=id||0;
      document.getElementById('model-modal').style.display='block';
      document.getElementById('mm_title').textContent=id?'✏️ 编辑模型':'＋ 添加模型';
      if(id){ // 编辑模式：回填
        var m=poolData.filter(function(x){return x.id===id;})[0];
        if(m){
          document.getElementById('mm_sup').innerHTML='<option value="-1">'+esc(m.supplier||'自定义')+'</option>';
          document.getElementById('mm_base').value=m.base_url||'';
          document.getElementById('mm_key').value=m.api_key||'';
          document.getElementById('mm_model').innerHTML='<option>'+esc(m.model)+'</option>';
          document.getElementById('mm_name').value=m.name||'';
          document.getElementById('mm_tier').value=m.tier||'standard';
          document.getElementById('mm_role').value=m.role||'智能对话';
          document.getElementById('mm_required').checked=!!(m.required);
          document.getElementById('mm_vision').checked=!!(m.vision_support);
          document.getElementById('mm_r1').checked=!!(m.r1_mode);
          document.getElementById('mm_ctx').value=m.context_window||32768;
          document.getElementById('mm_max').value=m.max_tokens||4096;
          document.getElementById('mm_temp').value=m.temperature||'0.7';
          return;
        }
      }
      fetch('/api/suppliers').then(function(r){return r.json();}).then(function(j){
        suppliers=j.suppliers||[];
        document.getElementById('mm_sup').innerHTML=suppliers.map(function(s,i){return '<option value="'+i+'">'+esc(s.name)+'</option>';}).join('');
      });
    }
    function closeModelModal(){document.getElementById('model-modal').style.display='none';}
    function mmSupChanged(){
      var i=document.getElementById('mm_sup').value, s=suppliers[parseInt(i)];
      document.getElementById('mm_base').value=s?s.base:'';
    }
    function mmEnum(){
      var base=document.getElementById('mm_base').value.replace(/\/+$/,'');
      if(!base){toast('请先选择供应商/填写 API 地址');return;}
      var key=document.getElementById('mm_key').value;
      var sel=document.getElementById('mm_model');sel.innerHTML='<option>枚举中...</option>';
      fetch(base+'/models',{headers:{'Authorization':'Bearer '+key}}).then(function(r){return r.json();}).then(function(j){
        var models=(j.data||j.models||[]).map(function(x){return typeof x==='string'?x:x.id||x.name||'';}).filter(function(x){return !!x;});
        sel.innerHTML=models.length?models.map(function(x){return '<option>'+esc(String(x))+'</option>';}).join(''):'<option>(未找到)</option>';
      }).catch(function(){sel.innerHTML='<option>(枚举失败，可手动输入)</option>';});
    }
    function addModel(){
      var m={name:document.getElementById('mm_name').value.trim(),
        provider:(suppliers[parseInt(document.getElementById('mm_sup').value)]||{}).name||'openai_compat',
        base_url:document.getElementById('mm_base').value.trim(),api_key:document.getElementById('mm_key').value.trim(),
        model:document.getElementById('mm_model').value.trim(),tier:document.getElementById('mm_tier').value,
        role:document.getElementById('mm_role').value,required:document.getElementById('mm_required').checked?1:0,
        vision_support:document.getElementById('mm_vision').checked?1:0,r1_mode:document.getElementById('mm_r1').checked?1:0,
        context_window:parseInt(document.getElementById('mm_ctx').value||'32768'),max_tokens:parseInt(document.getElementById('mm_max').value||'4096'),
        temperature:document.getElementById('mm_temp').value};
      if(editingId){m.action='update';m.id=editingId;}
      else{m.action='add';m.mtype=activeM;}
      fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(m)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){closeModelModal();loadPool();}else{toast(j.error||'失败');}
      });
    }
    function editModel(id){openModelModal(id);}
    function testPoolModel(id){fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'test',id:id})}).then(function(r){return r.json();}).then(function(j){
        toast(j.ok?('测试通过 '+j.latency_ms+'ms'):('失败: '+(j.detail||'无法连接')));loadPool();});}
    function toggleModel(id){fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){
        if(!j.ok){toast(j.error||'失败');}loadPool();});}
    function delModel(id){if(confirm('删除该模型？')){fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(){loadPool();});}}
    function aiAutoConfig(){
      var ok=document.getElementById('ok_auto');ok.textContent='配置中（枚举+测试可能需 1-2 分钟）...';
      fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'autoconfig'})}).then(function(r){return r.json();}).then(function(j){
        ok.textContent=j.ok?'✅ '+(j.log.results||[]).join('；'):'✗ '+(j.error||'失败');
        setTimeout(function(){ok.textContent='';loadPool();},8000);
      });
    }
    function aiDiscover(){
      var ok=document.getElementById('ok_auto');if(ok)ok.textContent='发现中（扫描网关+测试，可能需 1-2 分钟）...';
      fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'discover'})}).then(function(r){return r.json();}).then(function(j){
        if(ok){ok.textContent=j.ok?('✅ 扫描'+(j.log.scanned||[]).length+'网关 · 新增'+(j.log.added||[]).length+'个'):('✗ '+(j.error||'失败'));setTimeout(function(){ok.textContent='';},8000);}
        loadPool();
      });
    }
    function testRoute(){
      var task=document.getElementById('route-task').value;
      fetch('/api/models',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'route',mtype:'llm',task:task,len:task.length})}).then(function(r){return r.json();}).then(function(j){
        document.getElementById('ok_route').textContent=j.ok?('→ '+j.model.name+' ('+(j.model.tier==='pro'?'优秀':j.model.tier==='lite'?'轻量':'标准')+')'):'✗ 无可路由模型（先启用通过测试的模型）';
        setTimeout(function(){document.getElementById('ok_route').textContent='';},6000);
      });
    }
    var agentList=[];
    function renderAgents(){
      var h='<table class="ptable"><thead><tr><th>智能体</th><th>域</th><th>模块</th><th>模型</th><th>经验</th><th>快捷指令</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      agentList.forEach(function(a){
        h+='<tr><td class="mname">'+(a.icon||'🤖')+' '+esc(a.name)+'</td><td>'+esc(a.domain)+'</td><td style="color:var(--sub)">'+esc(a.module||'—')+'</td>'+
          '<td style="color:var(--sub)">'+esc(a.model||'auto')+'</td><td style="color:var(--sub)">'+esc(a.exp_count||0)+'</td>'+
          '<td style="font-family:monospace;font-size:11px;color:var(--sub)">'+esc(a.shortcut||'')+'</td>'+
          '<td><span class="toggle'+(a.enabled?' on':'')+'" onclick="toggleAgent('+a.id+')"><span></span></span></td>'+
          '<td><button class="act-btn" onclick="editAgent('+a.id+')">编辑</button><button class="act-btn act-del" onclick="delAgent('+a.id+')">删除</button></td></tr>';
      });
      h+='</tbody></table>';
      document.getElementById('agent-count').textContent='智能体中心 · '+agentList.length+' 个数字员工';
      document.getElementById('agent-list').innerHTML=agentList.length?h:'<div class="empty">暂无智能体 — 点「＋ 新建智能体」创建（灵活增加，零代码）</div>';
    }
    function loadAgents(){fetch('/api/agents').then(function(r){return r.json();}).then(function(j){agentList=j.agents||[];if(document.getElementById('agent-list'))renderAgents();});}
    function openAgentModal(id){
      var a=id?agentList.filter(function(x){return x.id===id;})[0]:null;
      document.getElementById('agent-modal').style.display='block';
      document.getElementById('am_title').textContent=a?'✏️ 编辑智能体':'＋ 新建智能体';
      document.getElementById('am_code').value=a?a.code:'';document.getElementById('am_code').disabled=!!a;
      document.getElementById('am_name').value=a?a.name:'';
      document.getElementById('am_icon').value=a?a.icon||'🤖':'🤖';
      document.getElementById('am_domain').value=a?a.domain:'研发';
      document.getElementById('am_module').value=a?a.module||'':'';
      document.getElementById('am_role').value=a?a.role||'':'';
      document.getElementById('am_model').value=a?a.model||'auto':'auto';
      document.getElementById('am_tier').value=a?a.tier||'auto':'auto';
      document.getElementById('am_temp').value=a?a.temperature||'0.7':'0.7';
      document.getElementById('am_max').value=a?a.max_tokens||4096:4096;
      document.getElementById('am_prompt').value=a?a.prompt||'':'';
      document.getElementById('am_format').value=a?a.output_format||'markdown':'markdown';
      document.getElementById('am_kd').value=a?a.knowledge_domain||'':'';
      document.getElementById('am_learn').checked=!!(a?a.learn_enabled:1);
      document.getElementById('am_ref').checked=!!(a?a.learn_reference:1);
      document.getElementById('am_sc').value=a?a.shortcut||'':'';
      window._agentId=id||0;
    }
    function closeAgentModal(){document.getElementById('agent-modal').style.display='none';}
    function saveAgent(){
      var d={action:window._agentId?'update':'add',id:window._agentId,
        code:document.getElementById('am_code').value.trim(),name:document.getElementById('am_name').value.trim(),
        icon:document.getElementById('am_icon').value.trim()||'🤖',domain:document.getElementById('am_domain').value,
        module:document.getElementById('am_module').value.trim(),role:document.getElementById('am_role').value.trim(),
        model:document.getElementById('am_model').value,tier:document.getElementById('am_tier').value,
        temperature:document.getElementById('am_temp').value,max_tokens:parseInt(document.getElementById('am_max').value||'4096'),
        prompt:document.getElementById('am_prompt').value,output_format:document.getElementById('am_format').value,
        knowledge_domain:document.getElementById('am_kd').value.trim(),
        learn_enabled:document.getElementById('am_learn').checked?1:0,learn_reference:document.getElementById('am_ref').checked?1:0,
        shortcut:document.getElementById('am_sc').value.trim()};
      fetch('/api/agents',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){closeAgentModal();loadAgents();}else{toast(j.error||'失败');}
      });
    }
    function toggleAgent(id){fetch('/api/agents',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(){loadAgents();});}
    function delAgent(id){if(confirm('删除该智能体？')){fetch('/api/agents',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(){loadAgents();});}}
    function editAgent(id){openAgentModal(id);}
    var c2aSessions=[];
    function renderC2a(){
      var h='<table class="ptable"><thead><tr><th>账号</th><th>端口</th><th>状态</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      c2aSessions.forEach(function(s){
        var bdg=s.status==='passed'?'<span class="bdg bdg-ok">✅ 有效</span>':s.status==='failed'?'<span class="bdg bdg-fail">❌ 无效</span>':'<span class="bdg bdg-unt">⏳ 未测</span>';
        h+='<tr><td class="mname">'+esc(s.name)+'</td><td>'+esc(s.port||'—')+'</td><td>'+bdg+'</td>'+
          '<td><span class="toggle'+(s.enabled?' on':'')+'" onclick="toggleC2a('+s.id+')"><span></span></span></td>'+
          '<td><button class="act-btn" onclick="testC2a('+s.id+')">测试</button><button class="act-btn" onclick="editC2a('+s.id+')">编辑</button><button class="act-btn act-del" onclick="delC2a('+s.id+')">删除</button></td></tr>';
      });
      h+='</tbody></table>';
      document.getElementById('c2a-list').innerHTML=c2aSessions.length?h:'<div class="empty">暂无会话 — 点「＋ 添加账号会话」导入</div>';
    }
    function loadC2a(){fetch('/api/chat2api').then(function(r){return r.json();}).then(function(j){c2aSessions=j.sessions||[];if(document.getElementById('c2a-list'))renderC2a();});}






    /* ============ 🤖 AI 表单设计 + 🧲 拖拽设计器 ============ */
    function openAiDesign(){
      var mk='<div id="aid-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:520px">';
      mk+='<h3 style="margin:0 0 4px;font-size:15px">🤖 AI 设计表单</h3>';
      mk+='<div style="font-size:11px;color:var(--sub);margin-bottom:12px;background:var(--gold-2);border-radius:8px;padding:8px 10px">用自然语言描述需求 → AI 智能体自动生成字段/分区/布局 → 可继续拖拽微调</div>';
      mk+='<label style="font-size:12px;color:var(--sub)">描述表单需求 *</label>';
      mk+='<textarea id="aid-desc" rows="4" placeholder="例：设计一个采购申请单，包含申请人、部门、采购日期、物料名称、数量、预计金额、用途说明" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px;font-size:13px"></textarea>';
      mk+='<div style="margin-top:14px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'aid-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="runAiDesign()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">✨ 开始设计</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function runAiDesign(){
      var desc=document.getElementById('aid-desc').value.trim();
      if(!desc){toast('请描述表单需求');return;}
      var btn=document.querySelector('#aid-modal button:last-child');btn.textContent='⏳ AI 设计中…';btn.disabled=true;
      fetch('/api/forms/ai-design',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({desc:desc})}).then(function(r){return r.json();}).then(function(j){
        document.getElementById('aid-modal')&&document.getElementById('aid-modal').remove();
        if(j.ok){toast(j.message+'（'+j.form.fields+' 字段 / '+j.form.layout.length+' 分区）→ 可打开或继续拖拽微调');loadForms();}
        else toast(j.error||'AI 设计失败');
      });
    }
    /* 🧲 拖拽设计器 */
    var dFields=[], dLayout=[], dSubs={}, dCodeFormat={}, dEntity='';
    function openDesignModal(id){
      var f=null;formDefs.forEach(function(x){if(x.id==id)f=x;});
      if(!f){toast('表单不存在');return;}
      dEntity = f.entity || '';
      // 加载实体字段 + 子表定义 + 编码规则
      fetch('/api/gen-data?entity='+encodeURIComponent(f.entity)).then(function(r){return r.json();}).then(function(j){
        dFields=j.fields||[];dLayout=Array.isArray(f.layout)?JSON.parse(JSON.stringify(f.layout)):[];dSubs={};
        (f.sub_tables||[]).forEach(function(s){dSubs[s.key]=JSON.parse(JSON.stringify(s));});
        dCodeFormat=JSON.parse(JSON.stringify(f.code_format||{}));
        renderDesignModal(f);
      });
    }
    function renderDesignModal(f){
      var used={};
      dLayout.forEach(function(s){s.fields.forEach(function(x){used[x]=true;});});
      var pool=dFields.filter(function(x){return !used[x.field];});
      var mk='<div id="ds-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:900px;max-height:90vh;overflow:auto">';
      mk+='<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px"><h3 style="margin:0;font-size:15px">🧲 拖拽设计：'+esc(f.name)+'</h3><span style="font-size:11px;color:var(--sub)">字段/子表拖入分区 · 分区内拖动排序 · × 移除</span><span style="flex:1"></span>';
      mk+='<button onclick="openCodeModal()" style="padding:6px 14px;border:1px solid var(--gold-4);color:var(--gold-5);background:var(--gold-2);border-radius:8px;cursor:pointer;font-size:12px">🏷️ 编码规则'+(dCodeFormat&&dCodeFormat.prefix?'：'+esc(dCodeFormat.prefix)+'-…':'')+'</button> ';
      mk+='<button onclick="document.getElementById(\'ds-modal\').remove()" style="padding:6px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">取消</button>';
      mk+='<button onclick="saveDesign('+f.id+')" style="padding:6px 14px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px">💾 保存布局</button></div>';
      mk+='<div style="display:flex;gap:12px;align-items:flex-start">';
      // 左：字段池 + 子表控件
      mk+='<div style="width:190px;flex-shrink:0;background:#F5F6F8;border:1px solid var(--line-a);border-radius:10px;padding:10px"><div style="font-size:12px;font-weight:500;margin-bottom:8px">📦 字段池（'+pool.length+' 可用）</div><div style="display:flex;flex-direction:column;gap:6px" id="ds-pool">';
      pool.forEach(function(x){mk+='<div draggable="true" data-f="'+x.field+'" ondragstart="dsDrag(event)" style="background:var(--white);border:1px solid #d5d5d5;border-radius:8px;padding:6px 10px;font-size:12px;cursor:grab;display:flex;justify-content:space-between"><span>'+esc(x.label)+'</span><span style="color:var(--sub);font-size:10px">'+({text:'文',number:'数',date:'日',textarea:'多',select:'选',bool:'开'}[x.ftype]||'文')+'</span></div>';});
      if(!pool.length)mk+='<div style="font-size:11px;color:var(--sub);text-align:center;padding:10px">全部字段已在分区中</div>';
      mk+='</div><div style="font-size:12px;font-weight:500;margin:12px 0 8px">🧩 子表控件</div><div style="display:flex;flex-direction:column;gap:6px" id="ds-subpool">';
      mk+='<div draggable="true" data-type="subtable" ondragstart="dsDrag(event)" style="background:var(--gold-2);border:1px dashed var(--gold-4);border-radius:8px;padding:8px 10px;font-size:12px;cursor:grab;color:var(--gold-5)"><b>📋 明细子表</b><div style="font-size:10px;color:#B08628;margin-top:2px">多行表格 · 拖入分区后点它配列</div></div>';
      mk+='</div></div>';
      // 右：分区画布
      mk+='<div style="flex:1" id="ds-canvas">';
      dLayout.forEach(function(s,si){
        mk+='<div class="ds-sec" data-si="'+si+'" ondragover="dsOver(event)" ondragleave="dsLeave(event)" ondrop="dsDropSec(event)" style="background:#FAFBFA;border:1px solid var(--line-a);border-radius:10px;padding:10px;margin-bottom:10px">';
        mk+='<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><input value="'+esc(s.title)+'" onchange="dLayout['+si+'].title=this.value" style="flex:1;padding:5px 10px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;font-weight:500">';
        mk+='<select onchange="dLayout['+si+'].cols=this.value" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:11px"><option value="2"'+(String(s.cols)!=='1'&&String(s.cols)!=='eq'?' selected':'')+'>2列</option><option value="1"'+(String(s.cols)==='1'?' selected':'')+'>1列</option><option value="eq"'+(String(s.cols)==='eq'?' selected':'')+'>大配小</option></select>';
        mk+='<button onclick="openPermModal(\''+esc(dEntity)+'\',\''+esc(s.title)+'\',\'section\')" title="页签可见权限（按角色）" style="padding:3px 8px;border:1px solid var(--violet);color:var(--violet);border-radius:6px;background:none;cursor:pointer;font-size:11px">🔐</button>';
        mk+='<button onclick="rmSection('+si+')" style="padding:3px 8px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删区</button></div>';
        mk+='<div class="ds-fields" style="display:flex;flex-wrap:wrap;gap:6px;min-height:34px">';
        // 子表块（先渲染）
        (s.subs||[]).forEach(function(sb,sbi){
          mk+='<div data-sub="'+sb.key+'" onclick="openSubModal(\''+sb.key+'\')" title="点击配置子表列" style="background:var(--gold-2);border:1px solid var(--gold-4);border-radius:14px;padding:4px 10px;font-size:12px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;color:var(--gold-5)"><b>📋 '+esc(sb.name)+'</b><span style="color:#B08628;font-size:10px">('+((dSubs[sb.key]&&dSubs[sb.key].cols)||[]).length+'列)</span><b onclick="event.stopPropagation();rmSub('+si+','+sbi+')" style="cursor:pointer;color:var(--red-2);font-weight:400">×</b></div>';
        });
        s.fields.forEach(function(x,fi){mk+='<div draggable="true" data-f="'+x+'" data-si="'+si+'" data-fi="'+fi+'" ondragstart="dsDrag(event)" ondragover="dsOverF(event)" ondrop="dsDropF(event)" style="background:var(--brand2-soft);border:1px solid var(--blue-soft-2);border-radius:14px;padding:4px 10px;font-size:12px;cursor:grab;display:inline-flex;align-items:center;gap:6px"><span>'+esc(fLabel(x))+'</span><b onclick="rmField('+si+','+fi+')" style="cursor:pointer;color:var(--red-2);font-weight:400">×</b></div>';});
        if(!s.fields.length&&!(s.subs||[]).length)mk+='<div style="font-size:11px;color:var(--sub);padding:8px;width:100%;text-align:center;border:1px dashed #d5d5d5;border-radius:8px">拖字段或子表到这里</div>';
        mk+='</div></div>';
      });
      mk+='<button onclick="addSection()" style="width:100%;padding:8px;border:1px dashed var(--blue-soft-2);color:var(--brand2);border-radius:8px;background:none;cursor:pointer;font-size:12px">＋ 添加分区</button>';
      mk+='</div></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function fLabel(f){var x=dFields.filter(function(y){return y.field===f;})[0];return x?x.label:f;}
    function dsDrag(e){e.dataTransfer.setData('text/plain',e.target.getAttribute('data-f')||e.target.getAttribute('data-type'));e.target.style.opacity=.4;}
    function dsOver(e){e.preventDefault();e.currentTarget.style.borderColor='var(--success)';}
    function dsLeave(e){e.currentTarget.style.borderColor='var(--line-a)';}
    function dsDropSec(e){
      e.preventDefault();e.currentTarget.style.borderColor='var(--line-a)';
      var f=e.dataTransfer.getData('text/plain');if(!f)return;
      var si=parseInt(e.currentTarget.getAttribute('data-si'));
      if(f==='subtable'){
        // 拖入子表：自动建默认定义并打开配置窗
        var key='items',n=1;while(dSubs[key]){key='items'+(++n);}
        var def={key:key,name:'明细',min_rows:1,
          cols:[
            {field:'mat_name',label:'物料名称',ftype:'text',width:180,required:1},
            {field:'qty',label:'数量',ftype:'number',width:110,required:1},
            {field:'price',label:'单价',ftype:'number',width:110},
            {field:'amount',label:'金额',ftype:'calc',expr:'qty*price',width:120,sum:1}
          ]};
        dSubs[key]=def;
        dLayout[si].subs=dLayout[si].subs||[];
        dLayout[si].subs.push({key:key,name:def.name});
        refreshDesign();openSubModal(key);
        return;
      }
      var exists=false;dLayout.forEach(function(s){if(s.fields.indexOf(f)>=0)exists=true;});
      if(exists){toast('字段已在分区中');return;}
      dLayout[si].fields.push(f);refreshDesign();
    }
    function rmSub(si,sbi){dLayout[si].subs.splice(sbi,1);refreshDesign();}
    /* 🏷️ 编码规则配置 */
        function openCodeModal(){
      var c=dCodeFormat||{};
      var mode=(c.mode==='tabseq'||(!c.mode&&c.prefix&&!c.date_format&&parseInt(c.seq_len||6,10)===6))?'tabseq':(c.mode==='seq'?'seq':(c.mode==='dateseq'?'dateseq':'tabseq'));
      var mk='<div id="code-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:101"><div style="background:var(--white);border-radius:14px;padding:20px;width:480px">';
      mk+='<div style="display:flex;align-items:center;margin-bottom:14px"><h3 style="margin:0;font-size:15px">🏷️ 单据编码规则</h3><span style="flex:1"></span><button onclick="document.getElementById(\'code-modal\').remove()" style="padding:6px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">关闭</button></div>';
      mk+='<div style="margin-bottom:12px;font-size:12px"><label style="font-weight:500;display:block;margin-bottom:6px">编码模式（宪法：单据 = 页签编码 + 流水）</label>'
        + '<label style="margin-right:14px;cursor:pointer"><input type="radio" name="cf_mode" value="tabseq"'+(mode==='tabseq'?' checked':'')+' onchange="cfModePick(this.value)"> 📇 页签+流水（RC01000001）</label>'
        + '<label style="margin-right:14px;cursor:pointer"><input type="radio" name="cf_mode" value="dateseq"'+(mode==='dateseq'?' checked':'')+' onchange="cfModePick(this.value)"> 📆 前缀-日期-流水</label>'
        + '<label style="cursor:pointer"><input type="radio" name="cf_mode" value="seq"'+(mode==='seq'?' checked':'')+' onchange="cfModePick(this.value)"> 🏷️ 前缀+流水（PR000001）</label></div>';
      mk+='<div style="display:flex;gap:10px;margin-bottom:10px"><div><label style="font-size:11px;color:var(--sub)">页签/前缀编码</label><input id="cf_prefix" value="'+esc(c.prefix||'')+'" placeholder="如 RC01 / PR" style="width:110px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:13px;margin-top:3px;text-transform:uppercase"></div>';
      mk+='<div id="cf-date-wrap"><label style="font-size:11px;color:var(--sub)">日期格式</label><select id="cf_date" style="width:130px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:13px;margin-top:3px">'+['Ymd','Y-m-d','ymd','Ym',''].map(function(f){return '<option value="'+f+'"'+(c.date_format===f?' selected':'')+'>'+({Ymd:'20260809','Y-m-d':'2026-08-09',ymd:'260809',Ym:'202608','':'无日期'}[f])+'</option>';}).join('')+'</select></div>';
      mk+='<div><label style="font-size:11px;color:var(--sub)">流水位数</label><select id="cf_seq" style="width:90px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:13px;margin-top:3px">'+[4,5,6,7].map(function(n){return '<option value="'+n+'"'+(parseInt(c.seq_len||6,10)===n?' selected':'')+'>'+n+' 位</option>';}).join('')+'</select></div></div>';
      var demo = mode==='tabseq' ? (c.prefix||'RC01')+'000001' : ((c.prefix||'PR')+'-'+(c.date_format==='Y-m-d'?'2026-08-09':'20260809')+'-0001');
      mk+='<div style="padding:8px 10px;background:var(--gold-2);border-radius:8px;font-size:11px;color:var(--gold-5);margin-bottom:14px">保存时自动生成编码：<b>'+esc(demo)+'</b>（MAX 流水防重 · 号满自动加位）· 表单页顶部显示 + 二维码扫码直达。</div>';
      mk+='<div style="display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'code-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button onclick="saveCodeFormat()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存规则</button></div>';
      mk+='</div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      cfModePick(mode);
    }
    /* 编码模式联动：页签+流水=无日期 6 位；前缀+流水=无日期；日期型=可配 */
    function cfModePick(m){
      var dw=document.getElementById('cf-date-wrap');
      var dSel=document.getElementById('cf_date');
      var sSel=document.getElementById('cf_seq');
      if(!dw||!dSel||!sSel)return;
      if(m==='tabseq'){ dw.style.display='none'; dSel.value=''; sSel.value=6; }
      else if(m==='seq'){ dw.style.display='none'; dSel.value=''; }
      else { dw.style.display='block'; }
    }
    function saveCodeFormat(){
      var mode=document.querySelector('input[name="cf_mode"]:checked').value;
      dCodeFormat={mode:mode,prefix:document.getElementById('cf_prefix').value.trim().toUpperCase(),date_format:document.getElementById('cf_date').value,seq_len:parseInt(document.getElementById('cf_seq').value,10)||6};
      document.getElementById('code-modal').remove();
      refreshDesign();
    }
    /* 📋 子表列配置弹窗 */
    function openSubModal(key){
      var s=dSubs[key];if(!s){toast('子表未定义');return;}
      var mk='<div id="sub-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:100"><div style="background:var(--white);border-radius:14px;padding:20px;width:780px;max-height:88vh;overflow:auto">';
      mk+='<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px"><h3 style="margin:0;font-size:15px">📋 子表配置：'+esc(s.name)+'</h3><span style="font-size:11px;color:var(--sub)">定义明细行表格的列 —— 拖入即可用 · 保存布局生效</span><span style="flex:1"></span>';
      mk+='<button onclick="document.getElementById(\'sub-modal\').remove()" style="padding:6px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">完成</button></div>';
      mk+='<div style="display:flex;gap:10px;margin-bottom:10px"><div style="flex:1"><label style="font-size:11px;color:var(--sub)">子表名称</label><input id="sub_name" value="'+esc(s.name)+'" onchange="dSubs[\''+key+'\'].name=this.value" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div>';
      mk+='<div style="width:120px"><label style="font-size:11px;color:var(--sub)">最小行数</label><input type="number" min="0" id="sub_min" value="'+(s.min_rows||1)+'" onchange="dSubs[\''+key+'\'].min_rows=parseInt(this.value)||0" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div>';
      mk+='<div style="width:130px"><label style="font-size:11px;color:var(--sub)">最大高度px</label><input type="number" min="0" step="20" id="sub_mh" value="'+(s.max_height||360)+'" onchange="dSubs[\''+key+'\'].max_height=parseInt(this.value)||0" title="行数多时超高自动滚动，不拉长表单" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div>';
      mk+='<div style="width:130px"><label style="font-size:11px;color:var(--sub)">每页行数</label><input type="number" min="0" step="5" id="sub_pg" value="'+(s.page_size||0)+'" onchange="dSubs[\''+key+'\'].page_size=parseInt(this.value)||0" title="0=不分页；超过每页行数自动分页显示，打印始终全量多页" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div>';
      mk+='<div style="width:130px"><label style="font-size:11px;color:var(--sub)">汇总位置</label><select id="sub_sump" onchange="dSubs[\''+key+'\'].sum_pos=this.value" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px">'
        + '<option value="bottom"'+(s.sum_pos==='bottom'||!s.sum_pos?' selected':'')+'>底部</option><option value="top"'+(s.sum_pos==='top'?' selected':'')+'>表头顶部</option><option value="page"'+(s.sum_pos==='page'?' selected':'')+'>每页小计（打印分页）</option></select></div>';
      mk+='<div style="width:110px"><label style="font-size:11px;color:var(--sub)">行高px</label><input type="number" min="0" step="4" id="sub_rh" value="'+(s.row_height||0)+'" onchange="dSubs[\''+key+'\'].row_height=parseInt(this.value)||0" title="0=自动；单元格固定高度" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div>';
      mk+='<div style="width:110px"><label style="font-size:11px;color:var(--sub)">最大行数</label><input type="number" min="0" step="50" id="sub_mr" value="'+(s.max_rows||500)+'" onchange="dSubs[\''+key+'\'].max_rows=parseInt(this.value)||0" title="0=不限；超限拦截防卡顿" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:2px"></div></div>';
      mk+='<table class="ptable" style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">列名（表头）</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">字段键</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">类型</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">宽度</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">必填</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">计算式</th><th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">合计</th><th></th></tr></thead><tbody id="sub-cols-body">';
      s.cols.forEach(function(c,ci){mk+=subColRow(key,c,ci);});
      mk+='</tbody></table>';
      mk+='<button onclick="addSubCol(\''+key+'\')" style="margin-top:8px;padding:5px 14px;border:1px dashed var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 添加列</button>';
      mk+='<div style="margin-top:10px;padding:8px 10px;background:var(--gold-2);border-radius:8px;font-size:11px;color:var(--gold-5)">💡 计算式用字段键（如 qty*price），自动算列只读；勾选「合计」在底部汇总。保存布局后到表单页即可增删行。</div>';
      mk+='</div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function subColRow(key,c,ci){
      var t='<tr style="border-bottom:1px solid var(--line)" data-ci="'+ci+'">';
      t+='<td style="padding:4px"><input value="'+esc(c.label)+'" onchange="dSubs[\''+key+'\'].cols['+ci+'].label=this.value" style="width:100px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
      t+='<td style="padding:4px"><input value="'+esc(c.field)+'" onchange="dSubs[\''+key+'\'].cols['+ci+'].field=this.value" style="width:90px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
      t+='<td style="padding:4px"><select onchange="dSubs[\''+key+'\'].cols['+ci+'].ftype=this.value" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+['text','number','date','calc'].map(function(tp){return '<option value="'+tp+'"'+(c.ftype===tp?' selected':'')+'>'+({text:'文本',number:'数字',date:'日期',calc:'自动计算'}[tp])+'</option>';}).join('')+'</select></td>';
      t+='<td style="padding:4px"><input type="number" step="10" value="'+(c.width||140)+'" onchange="dSubs[\''+key+'\'].cols['+ci+'].width=parseInt(this.value)||140" style="width:64px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
      t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(c.required?'checked':'')+' onchange="dSubs[\''+key+'\'].cols['+ci+'].required=this.checked?1:0" style="cursor:pointer"></td>';
      t+='<td style="padding:4px"><input value="'+esc(c.expr||'')+'" onchange="dSubs[\''+key+'\'].cols['+ci+'].expr=this.value" placeholder="如 qty*price" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
      t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(c.sum?'checked':'')+' onchange="dSubs[\''+key+'\'].cols['+ci+'].sum=this.checked?1:0" style="cursor:pointer"></td>';
      t+='<td style="padding:4px;white-space:nowrap"><button onclick="moveSubCol(\''+key+'\','+ci+',-1)" style="padding:2px 7px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">↑</button> <button onclick="moveSubCol(\''+key+'\','+ci+',1)" style="padding:2px 7px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">↓</button> <button onclick="rmSubCol(\''+key+'\','+ci+')" style="padding:2px 8px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">删</button></td>';
      return t+'</tr>';
    }
    function addSubCol(key){dSubs[key].cols.push({field:'f'+dSubs[key].cols.length,label:'新列',ftype:'text',width:140});reSubModal(key);}
    function rmSubCol(key,ci){dSubs[key].cols.splice(ci,1);reSubModal(key);}
    function moveSubCol(key,ci,dir){
      var cols=dSubs[key].cols,ni=ci+dir;
      if(ni<0||ni>=cols.length)return;
      var t=cols[ci];cols[ci]=cols[ni];cols[ni]=t;reSubModal(key);
    }
    function reSubModal(key){
      var nm=document.getElementById('sub-modal');
      if(nm)nm.remove();openSubModal(key);
    }
    function dsOverF(e){e.preventDefault();}
    function dsDropF(e){
      e.preventDefault();
      var f=e.dataTransfer.getData('text/plain');if(!f)return;
      var fromSi=parseInt(e.currentTarget.getAttribute('data-si'));
      var fromFi=parseInt(e.currentTarget.getAttribute('data-fi'));
      var toSi=parseInt(e.currentTarget.getAttribute('data-si'));
      var toFi=parseInt(e.currentTarget.getAttribute('data-fi'));
      if(f===e.currentTarget.getAttribute('data-f'))return;
      // 同区排序或跨区移动
      var srcArr=fromSi===toSi?dLayout[toSi].fields:dLayout[fromSi].fields;
      var si2=fromSi,fi2=srcArr.indexOf(f);
      if(fi2>=0){dLayout[si2].fields.splice(fi2,1);}
      var dstArr=dLayout[toSi].fields;
      dstArr.splice(toFi,0,f);
      refreshDesign();
    }
    function rmField(si,fi){dLayout[si].fields.splice(fi,1);refreshDesign();}
    function rmSection(si){dLayout.splice(si,1);refreshDesign();}
    function addSection(){dLayout.push({title:'新分区',cols:'eq',fields:[],subs:[]});refreshDesign();}
    function refreshDesign(){
      var f=null;formDefs.forEach(function(x){if(x.id===curDesignId)f=x;});
      document.getElementById('ds-modal')&&document.getElementById('ds-modal').remove();
      if(f)renderDesignModal(f);
    }
    var curDesignId=0;
    function saveDesign(id){
      var f=null;formDefs.forEach(function(x){if(x.id==id)f=x;});
      var subs=[];Object.keys(dSubs).forEach(function(k){subs.push(dSubs[k]);});
      fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'update',id:id,name:f?f.name:'',code:f?f.code:'',entity:f?f.entity:'',submit_label:f?f.submit_label:'保存',layout:dLayout,list_fields:f?(f.list_fields||[]):[],sub_tables:subs,code_format:dCodeFormat||{}})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('ds-modal')&&document.getElementById('ds-modal').remove();document.getElementById('sub-modal')&&document.getElementById('sub-modal').remove();toast('布局已保存 ✓');loadForms();}
        else toast(j.error||'保存失败');
      });
    }

    /* ============ 📝 表单中心（业务表单引擎：布局可配置 · 独立表单页呈现） ============ */
    var formDefs=[], formEntities=[], formFields=[];
    function loadForms(){
      fetch('/api/forms').then(function(r){return r.json();}).then(function(j){
        formDefs=j.forms||[];formEntities=j.entities||[];
        if(document.getElementById('form-list'))renderForms();
        if(document.getElementById('bm-list'))renderBmSide();
        renderBmStats();
      });
    }
    /* 右上：表单状态角标（启用/停用） */
    function renderBmStats(){
      var box=document.getElementById('bm-stats'); if(!box) return;
      var on=formDefs.filter(function(x){return x.enabled==1;}).length, off=formDefs.length-on;
      box.innerHTML='<span class="as-stat on"><span class="st-dot" style="background:var(--brand)"></span><span class="st-name">🟢 全部</span><span class="st-num">'+formDefs.length+'</span></span>'+
        '<span class="as-stat"><span class="st-dot" style="background:var(--success)"></span><span class="st-name">✅ 启用</span><span class="st-num">'+on+'</span></span>'+
        '<span class="as-stat"><span class="st-dot" style="background:var(--warm-gray)"></span><span class="st-name">⏸ 停用</span><span class="st-num">'+off+'</span></span>';
    }
    /* 📋 复制表单完整链接（表单中心 URL 一目了然） */
    function copyFormUrl(code){
      var url = location.origin + '/form.php?f=' + encodeURIComponent(code);
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(function(){ toast('✅ 已复制：' + url); }).catch(function(){ prompt('复制表单链接：', url); });
      } else { prompt('复制表单链接：', url); }
    }
    function renderForms(){
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">📝 表单中心 <span style="font-size:11px;color:var(--sub)">业务表单 = 字段定义 + 分区布局 + 独立页面呈现</span></h3>';
      h+='<a href="/components.php" target="_blank" style="font-size:12px;color:var(--p-info,var(--brand2));text-decoration:none">🧩 查看控件画廊</a>';
      h+='<button style="background:var(--brand2);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openAiDesign()">🤖 AI 设计表单</button> <button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openFormModal(0)">＋ 新建表单</button> <button style="background:var(--gold-5);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openTplModal()">📋 从模板创建</button></div>';
      h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>表单</th><th>代号</th><th>实体</th><th>链接</th><th>分区布局</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      formDefs.forEach(function(f){
        // layout 兼容：旧格式=数组（分区）；v2=对象（html+controls）——对象直接 map 会崩掉整个列表
        var secs=(Array.isArray(f.layout)?f.layout:[]).map(function(s){return '<span style="display:inline-block;background:var(--cream);padding:2px 8px;border-radius:10px;font-size:11px;margin:1px">'+esc(s.title)+'('+((s.fields||[]).length)+'字段)</span>';}).join(' ');
        if(!secs)secs='<span style="display:inline-block;background:var(--brand2-soft);padding:2px 8px;border-radius:10px;font-size:11px;margin:1px;color:var(--brand2)">🎨 v2 画布布局</span>';
        h+='<tr style="border-bottom:1px solid var(--line)"><td><b>'+esc(f.name)+'</b></td><td><code style="background:#f4f4f4;padding:2px 6px;border-radius:5px;font-size:12px">'+esc(f.code)+'</code></td>';
        h+='<td>'+esc(f.entity)+'</td><td style="white-space:nowrap"><code style="font-size:11px;color:var(--brand2);background:var(--brand2-soft);padding:2px 6px;border-radius:5px">/form.php?f='+esc(f.code)+'</code> <button title="复制完整链接" onclick="copyFormUrl(\''+esc(f.code)+'\')" style="padding:2px 8px;border:1px solid var(--brand2);color:var(--brand2);border-radius:5px;background:none;cursor:pointer;font-size:11px">📋 复制</button></td><td style="max-width:220px">'+secs+'</td>';
        h+='<td><span class="toggle'+(f.enabled==1?' on':'')+'" onclick="toggleForm('+f.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(f.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(f.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
        h+='<td style="white-space:nowrap"><a href="/form.php?f='+encodeURIComponent(f.code)+'" target="_blank" style="padding:3px 10px;background:var(--success);color:var(--white);border-radius:6px;font-size:12px;text-decoration:none">📋 打开表单</a> ';
        h+='<a href="/form-designer.php?code='+encodeURIComponent(f.code)+'" target="_blank" style="padding:3px 10px;background:var(--brand);color:var(--white);border-radius:6px;font-size:12px;text-decoration:none">🛠 v2 设计器</a> ';h+='<button style="padding:3px 10px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="curDesignId='+f.id+';openDesignModal('+f.id+')">🧲 拖拽设计</button> <button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openFormModal('+f.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delForm('+f.id+')">删除</button>'
        + (f.flow_id>0 ? '<span style="font-size:10px;color:var(--brand);background:var(--brand-soft);padding:2px 8px;border-radius:10px;margin-left:4px">🔄 已绑流程</span>' : '<button style="padding:3px 10px;border:1px solid var(--gold-4);color:var(--gold-5);border-radius:6px;background:var(--gold-2);cursor:pointer;font-size:12px;margin-left:4px" onclick="stdFlow(\''+f.code+'\')">⚡ 标准流程</button>') + '</td></tr>';
      });
      if(!formDefs.length)h+='<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--sub)">暂无表单 — 点「＋ 新建表单」</td></tr>';
      h+='</tbody></table></div>';
      document.getElementById('form-list').innerHTML=h;
    }
    function toggleForm(id){
      fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadForms();});
    }
    function delForm(id){
      fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'refcheck',id:id})})
      .then(function(r){return r.json();})
      .then(function(c){
        if(!c.ok){ toast(c.error||'引用检查失败'); return; }
        if(c.referenced){
          var lines=c.refs.map(function(x){return '  · '+x.where+'：'+x.count+' 处';}).join('\n');
          alert('🚫 无法删除：该表单仍被引用\n\n表单：'+c.code+'\n引用清单：\n'+lines+'\n\n请先解除以上引用，再删除。');
          return;
        }
        if(!confirm('🗑 确认删除表单「'+c.code+'」？\n\n✅ 引用检查已通过（无任何引用）\n📜 删除将写入操作留痕（含完整快照，可还原）\n⚠️ 此操作不可撤销（除按留痕还原）')) return;
        fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})})
        .then(function(r){return r.json();})
        .then(function(j){
          if(j.ok){ toast('✅ 已删除「'+j.code+'」并留痕'); loadForms(); }
          else { alert('🚫 删除被拒绝：\n\n'+(j.error||'未知原因')); }
        })
        .catch(function(e){ toast('删除请求失败：'+e); });
      })
      .catch(function(e){ toast('引用检查请求失败：'+e); });
    }
    /* ⚡ 标准四步流程：业务域内表单 提交→复核→审核→核定（一键生成+绑定） */
    function stdFlow(code){
      if(!confirm('为该表单生成标准流程（提交 → 复核 → 审核 → 核定）并绑定？'))return;
      fetch('/api/flows',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'std_flow',form_code:code})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){ toast('✅ 标准流程已生成并绑定'); loadForms(); }
        else toast(j.error||'生成失败');
      });
    }
    /* 📋 P2-12 从模板创建表单（复制定义+字段，不含数据） */
    var FD_TPLS = [
      { code:'po-order', name:'采购订单', icon:'🛒', desc:'三联纸 241×279 · 每页小计 · 计算列 · 标准审批链' },
      { code:'ac-voucher', name:'记账凭证', icon:'🧾', desc:'凭证纸 240×140 横向 · 借贷双列合计' },
      { code:'qc-report', name:'质检报告', icon:'🔬', desc:'A4 单张打印 · 顶部汇总' },
      { code:'exp-form', name:'费用报销单', icon:'💸', desc:'A4 · 超高滚动 · 底部汇总 · 标准审批链' },
    ];
    function openTplModal(){
      var mk='<div id="tpl-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:102"><div style="background:var(--white);border-radius:14px;padding:20px;width:640px;max-height:88vh;overflow:auto">';
      mk+='<div style="display:flex;align-items:center;margin-bottom:14px"><h3 style="margin:0;font-size:15px">📋 从模板创建表单</h3><span style="font-size:11px;color:var(--sub)">复制表单定义+字段+子表+打印版式（不含业务数据），一键生成新表单</span><span style="flex:1"></span><button onclick="document.getElementById(\'tpl-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px">';
      FD_TPLS.forEach(function(t){
        var exist=formDefs.some(function(x){return x.code===t.code;});
        mk+='<div class="tpl-card" data-code="'+t.code+'" onclick="tplPick(this)" style="border:1px solid var(--line);border-radius:12px;padding:12px;cursor:pointer;transition:all .15s">'
          +'<div style="font-size:20px;margin-bottom:6px">'+t.icon+'</div>'
          +'<div style="font-weight:500;font-size:13px">'+esc(t.name)+(exist?' <span style="font-size:10px;color:var(--success)">已存在</span>':'')+'</div>'
          +'<div style="font-size:11px;color:var(--sub);margin-top:4px;line-height:1.6">'+esc(t.desc)+'</div></div>';
      });
      mk+='</div>';
      mk+='<div style="display:flex;gap:10px;margin-bottom:12px"><div style="flex:1"><label style="font-size:11px;color:var(--sub)">新表单名称 *</label><input id="tpl_name" placeholder="如 采购订单(成都)" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>'
        +'<div style="flex:1"><label style="font-size:11px;color:var(--sub)">新表单代号 *</label><input id="tpl_code" placeholder="如 po-cd" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div></div>';
      mk+='<div style="display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'tpl-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button onclick="saveTpl()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">🚀 创建</button></div>';
      mk+='</div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    var tplSel = null;
    function tplPick(el){
      document.querySelectorAll('.tpl-card').forEach(function(c){ c.style.borderColor='var(--line)'; c.style.background=''; });
      el.style.borderColor='var(--success)'; el.style.background='#F3F9F3';
      tplSel = el.getAttribute('data-code');
    }
    function saveTpl(){
      var name=document.getElementById('tpl_name').value.trim(), code=document.getElementById('tpl_code').value.trim();
      if(!tplSel){ toast('请先选择一个模板'); return; }
      if(!name||!code){ toast('名称与代号必填'); return; }
      fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'template',from:tplSel,name:name,code:code})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){ toast('✅ 已从模板创建「'+name+'」（'+j.fields+' 字段）'); document.getElementById('tpl-modal').remove(); loadForms(); }
        else toast(j.error||'创建失败',1);
      });
    }
    function openFormModal(id){
      var f=null;formDefs.forEach(function(x){if(x.id==id)f=x;});
      var mk='<div id="fm2-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:520px;max-height:88vh;overflow:auto">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(f?'✏️ 编辑表单':'＋ 新建表单')+'</h3>';
      /* 🎨 设计模式三型（2026-08-12 老路定）：设计时提前选择 */
      mk+='<div style="margin-bottom:12px"><label style="font-size:12px;color:var(--sub);display:block;margin-bottom:5px">🎨 设计模式（决定设计器形态与打印行为）</label><div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px">';
      mk+='<div class="dm-card" data-dm="entry" onclick="dmPick(this)" style="border:2px solid var(--success);border-radius:10px;padding:10px;cursor:pointer;background:#F3F9F3"><div style="font-size:16px">📝</div><div style="font-size:12px;font-weight:500;margin-top:3px">录单模式</div><div style="font-size:10px;color:var(--sub);margin-top:2px">日常录入，流式表单</div></div>';
      mk+='<div class="dm-card" data-dm="overlay" onclick="dmPick(this)" style="border:1px solid var(--line-2);border-radius:10px;padding:10px;cursor:pointer"><div style="font-size:16px">🖨</div><div style="font-size:12px;font-weight:500;margin-top:3px">套打模式</div><div style="font-size:10px;color:var(--sub);margin-top:2px">发票/凭证预印纸，坐标打数据</div></div>';
      mk+='<div class="dm-card" data-dm="doc" onclick="dmPick(this)" style="border:1px solid var(--line-2);border-radius:10px;padding:10px;cursor:pointer"><div style="font-size:16px">📄</div><div style="font-size:12px;font-weight:500;margin-top:3px">合同模式</div><div style="font-size:10px;color:var(--sub);margin-top:2px">Word 模板+{{参数}}，生成合同</div></div>';
      mk+='</div></div>';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">表单名称 *</label><input id="fo_name" value="'+esc(f?f.name:'')+'" placeholder="如 研发台账" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">表单代号 *（URL 用）</label><input id="fo_code" value="'+esc(f?f.code:'')+'" placeholder="如 rn-form" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">数据实体 *</label><select id="fo_entity" onchange="loadFormFields(this.value)" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">— 选择或新建 —</option>';
      formEntities.forEach(function(e){mk+='<option value="'+e.entity+'"'+(f&&f.entity===e.entity?' selected':'')+'>'+esc(e.entity)+'（'+e.fields+'字段）</option>';});
      mk+='<option value="__new__" style="color:var(--brand2)">＋ 新建实体…</option>';
      mk+='</select></div>';
      mk+='<div id="fo_entity_new" style="display:none"><label style="font-size:11px;color:var(--brand2)">新实体名（英文小写，如 wd_invoice；字段在设计器保存时自动注册）</label><input id="fo_entity_inp" placeholder="wd_invoice" style="width:100%;padding:7px;border:1px solid #BBD8C4;border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">保存按钮文案</label><input id="fo_submit" value="'+esc(f?f.submit_label:'保存')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='</div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">分区设计（每行一个分区：标题 | 字段逗号分隔）</label><textarea id="fo_layout" rows="5" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px;font-family:monospace;font-size:12px" placeholder="基本信息 | note_date,title,category&#10;详情 | content">'+(f?(Array.isArray(f.layout)?f.layout:[]).map(function(s){return s.title+' | '+(s.fields||[]).join(',');}).join('\n'):'')+'</textarea></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">列表显示列（逗号分隔）</label><input id="fo_list" value="'+esc(f?(f.list_fields||[]).join(','):'')+'" placeholder="note_date,title" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'fm2-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveForm('+(f?f.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      /* 编辑时回显已选模式 */
      if(f && f.design_mode){
        var card=document.querySelector('.dm-card[data-dm="'+f.design_mode+'"]');
        if(card) dmPick(card);
      }
    }
    function loadFormFields(entity){
      var nw=document.getElementById('fo_entity_new');
      if(entity==='__new__'){ if(nw)nw.style.display='block'; if(document.getElementById('fo_entity_inp'))document.getElementById('fo_entity_inp').focus(); return; }
      if(nw)nw.style.display='none';
      if(!entity)return;
      fetch('/api/gen-data?entity='+encodeURIComponent(entity)).then(function(r){return r.json();}).then(function(j){
        formFields=j.fields||[];
        var ta=document.getElementById('fo_layout');
        if(ta&&!ta.value.trim()){var names=formFields.map(function(x){return x.field;}).join(',');ta.value='基本信息 | '+names;}
      });
    }
    function saveForm(id){
      var layout=[];
      document.getElementById('fo_layout').value.split('\n').forEach(function(line){
        var parts=line.split('|');
        if(parts.length>=2&&parts[0].trim()){
          layout.push({title:parts[0].trim(),cols:'eq',fields:parts[parts.length-1].split(',').map(function(s){return s.trim();}).filter(Boolean)});
        }
      });
      var dmCard=document.querySelector('.dm-card.on')||document.querySelector('.dm-card');
      var entSel=document.getElementById('fo_entity').value;
      if(entSel==='__new__'){ entSel=document.getElementById('fo_entity_inp').value.trim().replace(/[^a-z0-9_]/gi,''); if(!entSel){toast('请输入新实体名（英文小写）');return;} }
      var d={action:id?'update':'add',id:id,name:document.getElementById('fo_name').value.trim(),code:document.getElementById('fo_code').value.trim(),entity:entSel,submit_label:document.getElementById('fo_submit').value.trim(),layout:layout,list_fields:document.getElementById('fo_list').value.split(',').map(function(s){return s.trim();}).filter(Boolean),design_mode:dmCard?dmCard.getAttribute('data-dm'):'entry'};
      if(!d.name||!d.code||!d.entity){toast('名称/代号/实体必填');return;}
      fetch('/api/forms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('fm2-modal')&&document.getElementById('fm2-modal').remove();loadForms();}
        else toast(j.error||'保存失败');
      });
    }
    /* 🎨 设计模式卡片选择 */
    function dmPick(el){
      document.querySelectorAll('.dm-card').forEach(function(c){ c.style.border='1px solid var(--line-2)'; c.style.background=''; c.classList.remove('on'); });
      el.style.border='2px solid var(--success)'; el.style.background='#F3F9F3'; el.classList.add('on');
    }

    /* ============ 🧬 本体中心（分类本体建模：树无限层级 + 节点多域属性 + AI 建模） ============ */
    var ontoDefs=[], curOnto=null, curNode=null;
    function loadOntology(){
      fetch('/api/ontology').then(function(r){return r.json();}).then(function(j){
        ontoDefs=j.ontologies||[];
        if(document.getElementById('ontology-list'))renderOntologyList();
      });
    }
    function renderOntologyList(){
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">🧬 本体中心 <span style="font-size:11px;color:var(--sub)">分类本体建模 · 树无限层级 · 节点多业务域属性 · AI 建模</span></h3>';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openOntoModal(0)">＋ 新建本体</button></div>';
      h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>本体</th><th>代号</th><th>业务域</th><th>节点</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      ontoDefs.forEach(function(o){
        var rootCount=o.nodes.filter(function(n){return n.parent_id===0;}).length;
        h+='<tr style="border-bottom:1px solid var(--line)"><td><b>'+o.icon+' '+esc(o.name)+'</b><div style="font-size:11px;color:var(--sub)">'+esc(o.description||'')+'</div></td>';
        h+='<td><code style="background:#f4f4f4;padding:2px 6px;border-radius:5px;font-size:12px">'+esc(o.code)+'</code></td>';
        h+='<td><span style="background:var(--brand2-soft);color:var(--brand2);padding:2px 8px;border-radius:10px;font-size:11px">'+esc(o.domain||'通用')+'</span></td>';
        h+='<td>'+o.nodes.length+'</td>';
        h+='<td><span class="toggle'+(o.enabled==1?' on':'')+'" onclick="toggleOnto('+o.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(o.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(o.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
        h+='<td style="white-space:nowrap"><button style="padding:3px 10px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="openOnto('+o.id+')">🧬 打开建模</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openOntoModal('+o.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delOnto('+o.id+')">删除</button></td></tr>';
      });
      if(!ontoDefs.length)h+='<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--sub)">暂无本体 — 点「＋ 新建本体」开始建模</td></tr>';
      h+='</tbody></table></div>';
      document.getElementById('ontology-list').innerHTML=h;
    }
    function openOntoModal(id){
      var o=null;ontoDefs.forEach(function(x){if(x.id==id)o=x;});
      var mk='<div id="onto-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:480px">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(o?'✏️ 编辑本体':'＋ 新建本体')+'</h3>';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">名称 *</label><input id="onto_name" value="'+esc(o?o.name:'')+'" placeholder="如 组织层级 / 物料分类" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">代号 *（唯一）</label><input id="onto_code" value="'+esc(o?o.code:'')+'" placeholder="如 org_tree" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">业务域</label><input id="onto_domain" value="'+esc(o?o.domain:'')+'" placeholder="如 组织 / 物料 / 研发" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">图标</label><input id="onto_icon" value="'+esc(o?o.icon:'🧬')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='</div><div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">描述</label><textarea id="onto_desc" rows="2" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">'+esc(o?o.description:'')+'</textarea></div>';
      mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'onto-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveOnto('+(o?o.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveOnto(id){
      var d={action:id?'update_onto':'add_onto',id:id,name:document.getElementById('onto_name').value.trim(),code:document.getElementById('onto_code').value.trim(),domain:document.getElementById('onto_domain').value.trim(),icon:document.getElementById('onto_icon').value.trim()||'🧬',description:document.getElementById('onto_desc').value.trim()};
      if(!d.name){toast('名称必填');return;}
      fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('onto-modal')&&document.getElementById('onto-modal').remove();loadOntology();}
        else toast(j.error||'保存失败');
      });
    }
    function toggleOnto(id){fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle_onto',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadOntology();});}
    function delOnto(id){if(!confirm('删除本体将级联删除全部节点，确认？'))return;fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_onto',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadOntology();});}
    /* —— 本体详情：树 + 节点详情 —— */
    function openOnto(id){ontoDefs.forEach(function(x){if(x.id==id)curOnto=x;});curNode=null;renderOntoView();}
    function ontoNodeById(id){var r=null;(curOnto.nodes||[]).forEach(function(n){if(n.id==id)r=n;});return r;}
    function ontoTreeHtml(parentId,depth){
      var kids=(curOnto.nodes||[]).filter(function(n){return n.parent_id===parentId;}).sort(function(a,b){return (a.sort||0)-(b.sort||0)||a.id-b.id;});
      if(!kids.length)return'';
      var h='<ul style="list-style:none;padding-left:'+(depth?18:0)+'px;margin:0">';
      kids.forEach(function(n){
        var hasKids=(curOnto.nodes||[]).some(function(x){return x.parent_id===n.id;});
        h+='<li style="padding:2px 0"><div style="display:flex;align-items:center;gap:6px;padding:4px 8px;border-radius:8px;cursor:pointer;background:'+(curNode&&curNode.id===n.id?'var(--brand2-soft)':'transparent')+'" onclick="selectNode('+n.id+')">';
        h+='<span style="color:'+(n.color||'#999')+'">'+(n.icon||(hasKids?'📁':'📄'))+'</span><span style="font-size:13px;flex:1">'+esc(n.name)+'</span>';
        h+='<span style="font-size:10px;color:var(--sub)">'+(n.code||'')+'</span>';
        h+='<button onclick="event.stopPropagation();addNode('+n.id+')" title="新增子节点" style="padding:1px 6px;border:1px solid var(--line-2);border-radius:5px;background:var(--white);cursor:pointer;font-size:11px">＋</button></div>';
        h+=ontoTreeHtml(n.id,depth+1)+'</li>';
      });
      return h+'</ul>';
    }
    function renderOntoView(){
      var h='<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px"><h3 style="margin:0;font-size:15px;flex:1">'+curOnto.icon+' '+esc(curOnto.name)+' <span style="font-size:11px;color:var(--sub)">'+esc(curOnto.description||'')+' · '+curOnto.nodes.length+' 节点</span></h3>';
      h+='<button style="padding:5px 12px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px" onclick="addNode(0)">＋ 新增根节点</button> ';
      h+='<button style="padding:5px 12px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px" onclick="ontoAiTree()">🤖 AI 生成树</button> ';
      h+='<button style="padding:5px 12px;border:1px solid var(--gold-4);color:var(--gold-5);background:var(--gold-2);border-radius:8px;cursor:pointer;font-size:12px" onclick="ontoTpl()">📐 属性模板</button> ';
      h+='<button style="padding:5px 12px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px" onclick="renderOntologyList()">← 返回列表</button></div>';
      h+='<div style="display:flex;gap:12px;align-items:flex-start">';
      h+='<div style="width:300px;flex-shrink:0;background:#FAFBFA;border:1px solid var(--line);border-radius:10px;padding:10px;max-height:70vh;overflow:auto">'+ontoTreeHtml(0,0)+(curOnto.nodes.length?'':'<div style="text-align:center;color:var(--sub);font-size:12px;padding:20px">空树 — 新增根节点或 🤖 AI 生成</div>')+'</div>';
      h+='<div style="flex:1">'+(curNode?renderNodePanel():'<div style="text-align:center;color:var(--sub);font-size:13px;padding:40px;border:1px dashed var(--line);border-radius:10px">← 点击左侧节点查看/编辑属性</div>')+'</div>';
      h+='</div>';
      document.getElementById('ontology-list').innerHTML=h;
    }
    function selectNode(id){curNode=ontoNodeById(id);renderOntoView();}
    function addNode(parentId){
      var mk='<div id="onn-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:460px">';
      mk+='<h3 style="margin:0 0 12px;font-size:15px">＋ 新增节点'+(parentId?'（父：'+esc((ontoNodeById(parentId)||{}).name||'')+'）':'（根节点）')+'</h3>';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px"><div><label style="font-size:12px;color:var(--sub)">名称 *</label><input id="onn_name" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">编码</label><input id="onn_code" placeholder="如 CORP-8100" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">分类解释（标注说明）</label><textarea id="onn_desc" rows="3" placeholder="该分类的含义、包含范围…" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></textarea>';
      mk+='<div style="margin-top:6px;text-align:right"><button onclick="ontoAiExplain(\'onn_desc\')" style="padding:4px 10px;border:1px solid var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:11px">✨ AI 生成解释</button></div></div>';
      mk+='<div style="margin-top:14px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'onn-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveNode('+parentId+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveNode(parentId){
      var name=document.getElementById('onn_name').value.trim();
      if(!name){toast('名称必填');return;}
      fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'add_node',ontology_id:curOnto.id,parent_id:parentId,name:name,code:document.getElementById('onn_code').value.trim(),description:document.getElementById('onn_desc').value.trim()})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('onn-modal').remove();loadOntology().then&&0;curOnto=null;setTimeout(function(){loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});renderOntoView();},400);},300);}
        else toast(j.error||'保存失败');
      });
    }
    function ontoAiExplain(targetId){
      var name=document.getElementById('onn_name').value.trim();
      var btn=document.querySelector('#onn-modal button:has-text("AI 生成解释")');
      if(btn){btn.textContent='⏳ 生成中…';btn.disabled=true;}
      fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'explain',name:name,ontology_name:curOnto.name})}).then(function(r){return r.json();}).then(function(j){
        if(btn){btn.textContent='✨ AI 生成解释';btn.disabled=false;}
        if(j.ok)document.getElementById(targetId).value=j.text.trim();
        else toast(j.error||'生成失败');
      });
    }
    /* —— 节点详情面板 —— */
    function renderNodePanel(){
      var n=curNode;
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:8px"><h4 style="margin:0;font-size:14px;flex:1">'+(n.icon||'📄')+' '+esc(n.name)+'</h4>';
      h+='<button onclick="delNode('+n.id+')" style="padding:4px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删除（含子孙）</button></div>';
      h+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px">';
      h+='<div><label style="font-size:11px;color:var(--sub)">名称</label><input id="np_name" value="'+esc(n.name)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px"></div>';
      h+='<div><label style="font-size:11px;color:var(--sub)">编码</label><input id="np_code" value="'+esc(n.code||'')+'" placeholder="如 CORP-8100" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px"></div>';
      h+='</div>';
      h+='<div style="margin-top:8px"><label style="font-size:11px;color:var(--sub)">分类解释</label><textarea id="np_desc" rows="2" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">'+esc(n.description||'')+'</textarea>';
      h+='<div style="margin-top:4px;text-align:right"><button onclick="aiExplainNode()" style="padding:3px 10px;border:1px solid var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:11px">✨ AI 解释</button></div></div>';
      /* 属性域（按模板分组） */
      h+='<div style="font-size:12px;font-weight:500;margin:12px 0 6px;color:var(--gold-5)">📋 业务域属性'+(curOnto.tpl&&curOnto.tpl.length?'（按模板）':'（自由填写，JSON 键:值）')+'</div>';
      var attrs=n.attrs||{};
      var tplGroups={};
      (curOnto.tpl||[]).forEach(function(t){ (tplGroups[t.domain||'通用']=tplGroups[t.domain||'通用']||[]).push(t); });
      var domains=Object.keys(tplGroups);
      if(!domains.length){ domains=['通用']; tplGroups['通用']=[]; }
      domains.forEach(function(dm){
        var items=tplGroups[dm];
        h+='<div style="border:1px solid var(--line);border-radius:8px;padding:8px;margin-bottom:8px"><div style="font-size:11px;font-weight:500;color:var(--brand2);margin-bottom:6px">▍'+esc(dm)+'</div><div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">';
        if(items.length){
          items.forEach(function(t){
            var v=(attrs[dm]||{})[t.attr_key]||'';
            h+='<div><label style="font-size:11px;color:var(--sub)">'+esc(t.attr_label)+(t.required?' <span style="color:var(--red-2)">*</span>':'')+'</label>';
            if(t.attr_type==='textarea'){h+='<textarea data-ad="'+esc(dm)+'" data-ak="'+esc(t.attr_key)+'" rows="2" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">'+esc(v)+'</textarea>';}
            else{h+='<input data-ad="'+esc(dm)+'" data-ak="'+esc(t.attr_key)+'" type="'+t.attr_type+'" value="'+esc(v)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px;margin-top:3px">';}
            h+='</div>';
          });
        } else {
          h+='<div style="grid-column:1/-1;font-size:11px;color:var(--sub)">（可在「📐 属性模板」中为 '+esc(dm)+' 域定义属性）</div>';
        }
        h+='</div></div>';
      });
      h+='<div style="margin-top:12px;display:flex;gap:8px"><button onclick="saveNodeInfo()" style="padding:7px 20px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:13px">💾 保存节点</button>';
      h+='<button onclick="addNode('+n.id+')" style="padding:7px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">＋ 子节点</button></div>';
      h+='</div>';
      return h;
    }
    function saveNodeInfo(){
      var n=curNode;
      var attrs={};
      document.querySelectorAll('#ontology-list [data-ad]').forEach(function(el){
        var dm=el.getAttribute('data-ad'),ak=el.getAttribute('data-ak');
        (attrs[dm]=attrs[dm]||{})[ak]=el.value;
      });
      fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'update_node',id:n.id,ontology_id:curOnto.id,name:document.getElementById('np_name').value.trim(),code:document.getElementById('np_code').value.trim(),description:document.getElementById('np_desc').value.trim()})})
        .then(function(r){return r.json();}).then(function(j1){
          return fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_attrs',id:n.id,attrs:attrs})}).then(function(r2){return r2.json();});
        }).then(function(j2){
          if(j2.ok){toast('✅ 节点已保存');loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});curNode=ontoNodeById(n.id);renderOntoView();},400);}
          else toast(j2.error||'保存失败');
        });
    }
    function delNode(id){if(!confirm('删除该节点及其全部子孙？'))return;fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_node',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok){curNode=null;loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});renderOntoView();},400);}});}
    function aiExplainNode(){
      var btn=document.querySelector('#ontology-list button:has-text("AI 解释")');
      if(btn){btn.textContent='⏳…';btn.disabled=true;}
      fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'explain',name:document.getElementById('np_name').value.trim(),ontology_name:curOnto.name})}).then(function(r){return r.json();}).then(function(j){
        if(btn){btn.textContent='✨ AI 解释';btn.disabled=false;}
        if(j.ok)document.getElementById('np_desc').value=j.text.trim();
        else toast(j.error||'生成失败');
      });
    }
    /* —— 🤖 AI 生成树 —— */
    function ontoAiTree(){
      var mk='<div id="ona-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:520px">';
      mk+='<h3 style="margin:0 0 6px;font-size:15px">🤖 AI 生成分类树</h3>';
      mk+='<div style="font-size:11px;color:var(--gold-5);background:var(--gold-2);border-radius:8px;padding:8px 10px;margin-bottom:10px">描述分类体系 → AI 自动生成 2~4 层树（含每节点分类解释）→ 确认后建入当前本体</div>';
      mk+='<textarea id="ona-desc" rows="4" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="例：复合调味料的香辛料分类体系：辣椒类、花椒类、香草类、香辛粉类、复合香辛料，每个下细分常用品种">'+(curOnto.name.indexOf('分类')>=0?'':'')+'</textarea>';
      mk+='<div style="margin-top:14px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'ona-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="runOntoAi()" style="padding:7px 18px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer">✨ 生成树</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function runOntoAi(){
      var desc=document.getElementById('ona-desc').value.trim();
      if(!desc){toast('请描述分类体系');return;}
      var btn=document.querySelector('#ona-modal button:last-child');btn.textContent='⏳ AI 生成中…';btn.disabled=true;
      fetch('/api/ontology/ai',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'gen_tree',desc:desc,ontology_id:curOnto.id,parent_id:0})}).then(function(r){return r.json();}).then(function(j){
        document.getElementById('ona-modal')&&document.getElementById('ona-modal').remove();
        if(j.ok){toast('✅ AI 已生成 '+j.nodes+' 个节点');loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});renderOntoView();},400);}
        else toast(j.error||'生成失败');
      });
    }
    /* —— 📐 属性模板 —— */
    function ontoTpl(){
      var rows=curOnto.tpl||[];
      var mk='<div id="ont-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:18px;width:640px;max-height:86vh;overflow:auto">';
      mk+='<div style="display:flex;align-items:center;margin-bottom:10px"><h3 style="margin:0;font-size:15px">📐 节点属性模板</h3><span style="font-size:11px;color:var(--sub);margin-left:8px">定义各业务域的属性，节点编辑时按模板填写</span><span style="flex:1"></span>';
      mk+='<button onclick="document.getElementById(\'ont-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
      mk+='<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">业务域</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">属性键</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">标签</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">类型</th><th style="text-align:left;padding:5px;font-size:11px;color:var(--sub)">必填</th><th></th></tr></thead><tbody id="ont-tbody">';
      rows.forEach(function(t,i){mk+=ontTplRow(t,i);});
      mk+='</tbody></table>';
      mk+='<button onclick="addOntTplRow()" style="margin-top:8px;padding:5px 14px;border:1px dashed var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 添加属性</button>';
      mk+='<div style="margin-top:12px;display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'ont-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveOntoTpl()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存模板</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function ontTplRow(t,i){
      return '<tr style="border-bottom:1px solid var(--line)"><td style="padding:4px"><input value="'+esc(t.domain||'通用')+'" data-t="domain" style="width:90px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
        +'<td style="padding:4px"><input value="'+esc(t.attr_key)+'" data-t="key" placeholder="如 法人" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
        +'<td style="padding:4px"><input value="'+esc(t.attr_label)+'" data-t="label" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
        +'<td style="padding:4px"><select data-t="type" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+['text','number','date','textarea'].map(function(x){return '<option value="'+x+'"'+(t.attr_type===x?' selected':'')+'>'+x+'</option>';}).join('')+'</select></td>'
        +'<td style="padding:4px;text-align:center"><input type="checkbox" data-t="req" '+(t.required?'checked':'')+' style="cursor:pointer"></td>'
        +'<td style="padding:4px"><button onclick="this.closest(\'tr\').remove()" style="padding:2px 8px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">删</button></td></tr>';
    }
    function addOntTplRow(){document.getElementById('ont-tbody').insertAdjacentHTML('beforeend',ontTplRow({domain:'',attr_key:'',attr_label:'',attr_type:'text',required:0},0));}
    function saveOntoTpl(){
      var tpl=[];
      document.querySelectorAll('#ont-tbody tr').forEach(function(tr){
        tpl.push({domain:tr.querySelector('[data-t="domain"]').value.trim()||'通用',attr_key:tr.querySelector('[data-t="key"]').value.trim(),attr_label:tr.querySelector('[data-t="label"]').value.trim(),attr_type:tr.querySelector('[data-t="type"]').value,required:tr.querySelector('[data-t="req"]').checked?1:0});
      });
      fetch('/api/ontology',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_tpl',ontology_id:curOnto.id,tpl:tpl})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('ont-modal').remove();toast('✅ 模板已保存');loadOntology();setTimeout(function(){ontoDefs.forEach(function(x){if(x.id===curOnto.id)curOnto=x;});renderOntoView();},400);}
        else toast(j.error||'保存失败');
      });
    }

    var flowDefs=[], flowInsts=[];
    var ROLE_MAP={creator:'发起人',reviewer:'主管复核',manager:'经理审核',director:'总监核定',admin:'管理员'};
    function loadFlows(){
      fetch('/api/flows').then(function(r){return r.json();}).then(function(j){
        flowDefs=j.flows||[];
        fetch('/api/flows/run').then(function(r2){return r2.json();}).then(function(j2){
          flowInsts=j2.instances||[];
          if(document.getElementById('flow-list'))renderFlows();
        });
      });
    }
    function renderFlows(){
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">🔀 流程中心 <span style="font-size:11px;color:var(--sub)">审批节点自定义串联 · 四级角色任意编排</span></h3>';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openFlowModal(0)">＋ 新建流程</button></div>';
      h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>流程</th><th>业务类型</th><th>节点编排</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      flowDefs.forEach(function(f){
        h+='<tr style="border-bottom:1px solid var(--line)"><td><b>'+esc(f.name)+'</b><div style="font-size:11px;color:var(--sub)">'+esc(f.description||'')+'</div></td>';
        h+='<td><span style="background:var(--brand2-soft);color:var(--brand2);padding:2px 8px;border-radius:10px;font-size:11px">'+esc(f.biz_type||'通用')+'</span></td>';
        h+='<td>'+f.nodes.map(function(n){return '<span style="display:inline-block;background:var(--cream);padding:2px 8px;border-radius:10px;font-size:11px;margin:1px">'+esc(n.node_name)+'('+(ROLE_MAP[n.role_key]||n.role_key)+')</span>';}).join('<span style="color:var(--warm-gray)"> → </span>')+'</td>';
        h+='<td><span class="toggle'+(f.enabled==1?' on':'')+'" onclick="toggleFlow('+f.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(f.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(f.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
        h+='<td style="white-space:nowrap"><button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openFlowModal('+f.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openNodeModal('+f.id+')">＋节点</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delFlow('+f.id+')">删除</button></td></tr>';
      });
      if(!flowDefs.length)h+='<tr><td colspan="5" style="text-align:center;padding:24px;color:var(--sub)">暂无流程 — 点「＋ 新建流程」</td></tr>';
      h+='</tbody></table></div>';
      // 发起新实例
      h+='<div class="card" style="margin-top:10px"><h4 style="margin:0 0 10px;font-size:13px">🚀 发起流程实例</h4><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">';
      h+='<select id="fz-flow" style="padding:7px;border:1px solid var(--line-2);border-radius:8px"><option value="">选择流程</option>';
      flowDefs.forEach(function(f){if(f.enabled==1)h+='<option value="'+f.id+'">'+esc(f.name)+'</option>';});
      h+='</select><input id="fz-code" placeholder="业务单据号（如 RC01000002）" style="padding:7px;border:1px solid var(--line-2);border-radius:8px;width:220px">';
      h+='<input id="fz-biz" placeholder="业务ID（数字）" type="number" style="padding:7px;border:1px solid var(--line-2);border-radius:8px;width:120px">';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 16px;border-radius:8px;cursor:pointer" onclick="startFlow()">发起</button></div></div>';
      // 实例列表
      h+='<div class="card" style="margin-top:10px"><h4 style="margin:0 0 10px;font-size:13px">📋 流程实例</h4><div style="overflow-x:auto"><table class="ptable" style="width:100%;border-collapse:collapse"><thead><tr><th>单据</th><th>流程</th><th>当前节点</th><th>状态</th><th>审批轨迹</th><th>操作</th></tr></thead><tbody>';
      flowInsts.forEach(function(it){
        var stmap={pending:'<span style="background:var(--gold-2);color:var(--amber);padding:2px 8px;border-radius:10px;font-size:11px">⏳ 流转中</span>',approved:'<span style="background:var(--green-soft);color:var(--green-deep);padding:2px 8px;border-radius:10px;font-size:11px">✅ 已通过</span>',rejected:'<span style="background:var(--red-soft-2);color:var(--red-2);padding:2px 8px;border-radius:10px;font-size:11px">✗ 已驳回</span>'};
        var trail=it.logs.map(function(l){return '<span style="font-size:10.5px;color:var(--sub)">'+esc(l.actor)+'·'+(l.action==='approve'?'✅':'✗')+'</span>';}).join(' ');
        h+='<tr style="border-bottom:1px solid var(--line)"><td><b>'+esc(it.biz_code||('#'+it.biz_id))+'</b><div style="font-size:11px;color:var(--sub)">'+esc(it.created_by)+'</div></td>';
        h+='<td>'+esc(it.biz_type)+'</td><td>'+(it.status==='pending'?'<b>'+esc(it.current_node)+'</b><div style="font-size:11px;color:var(--sub)">'+(ROLE_MAP[it.current_role]||it.current_role)+'</div>':'—')+'</td>';
        h+='<td>'+stmap[it.status]+'</td><td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+trail+'</td>';
        h+='<td>'+(it.status==='pending'?'<button style="padding:3px 10px;background:var(--success);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="actFlow('+it.id+',\'approve\')">✅ 同意</button> <button style="padding:3px 10px;background:var(--red-2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="actFlow('+it.id+',\'reject\')">✗ 驳回</button>':'<span style="color:var(--warm-gray);font-size:12px">已结束</span>')+'</td></tr>';
      });
      if(!flowInsts.length)h+='<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--sub)">暂无实例 — 上方发起一个</td></tr>';
      h+='</tbody></table></div></div>';
      document.getElementById('flow-list').innerHTML=h;
    }
    function toggleFlow(id){
      fetch('/api/flows',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadFlows();});
    }
    function delFlow(id){
      if(!confirm('删除流程及其节点？'))return;
      fetch('/api/flows',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadFlows();});
    }
    function openFlowModal(id){
      var f=null;flowDefs.forEach(function(x){if(x.id==id)f=x;});
      var mk='<div id="fl-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:480px">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(f?'✏️ 编辑流程':'＋ 新建流程')+'</h3>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">流程名称 *</label><input id="fw_name" value="'+esc(f?f.name:'')+'" placeholder="如 原料准入流程" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">业务类型</label><input id="fw_biz" value="'+esc(f?f.biz_type:'')+'" placeholder="如 recipe / material / purchase" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">说明</label><input id="fw_desc" value="'+esc(f?f.description:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'fl-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveFlow('+(f?f.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveFlow(id){
      var d={action:id?'update':'add',id:id,name:document.getElementById('fw_name').value.trim(),biz_type:document.getElementById('fw_biz').value.trim(),description:document.getElementById('fw_desc').value.trim()};
      if(!d.name){toast('流程名称必填');return;}
      fetch('/api/flows',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('fl-modal')&&document.getElementById('fl-modal').remove();loadFlows();}
        else toast(j.error||'保存失败');
      });
    }
    function openNodeModal(flowId){
      var mk='<div id="fn-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:440px">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">＋ 添加审批节点（流程 #'+flowId+'）</h3>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">节点名称 *</label><input id="fn_name" placeholder="如 财务复核" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">审批角色</label><select id="fn_role" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="reviewer">主管复核</option><option value="manager">经理审核</option><option value="director">总监核定</option><option value="creator">发起人</option><option value="admin">管理员</option></select></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">步骤序号</label><input id="fn_step" type="number" value="1" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'fn-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveNode('+flowId+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveNode(flowId){
      var d={action:'node_add',flow_id:flowId,node_name:document.getElementById('fn_name').value.trim(),role_key:document.getElementById('fn_role').value,step:parseInt(document.getElementById('fn_step').value||1)};
      if(!d.node_name){toast('节点名称必填');return;}
      fetch('/api/flows',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('fn-modal')&&document.getElementById('fn-modal').remove();loadFlows();}
        else toast(j.error||'保存失败');
      });
    }
    function startFlow(){
      var fid=document.getElementById('fz-flow').value;
      var code=document.getElementById('fz-code').value.trim();
      var biz=parseInt(document.getElementById('fz-biz').value||0);
      if(!fid){toast('请选择流程');return;}
      fetch('/api/flows/run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'start',flow_id:parseInt(fid),biz_code:code,biz_id:biz,biz_type:'generic'})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){toast('已发起 ✓（当前节点：发起提交）');loadFlows();}
        else toast(j.error||'发起失败');
      });
    }
    function actFlow(id,act){
      var cmt=prompt(act==='approve'?'审批意见（可空）：':'驳回意见（可空）：','同意');
      if(cmt===null)return;
      fetch('/api/flows/run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:act,id:id,comment:cmt})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){toast(j.status==='approved'?'流程已通过 ✅':j.status==='rejected'?'流程已驳回 ✗':'已同意，进入下一节点');loadFlows();}
        else toast(j.error||'操作失败');
      });
    }

    /* ============ 📊 报表中心（通用报表引擎：展现层可配置） ============ */
    var repList=[], repEntities=[], repFields=[];
    function loadReports(){
      fetch('/api/reports').then(function(r){return r.json();}).then(function(j){
        repList=j.reports||[];repEntities=j.entities||[];
        if(document.getElementById('report-list'))renderReports();
        if(document.getElementById('rb-list'))renderRbSide();
        renderRbStats();
      });
    }
    /* 右上：报表状态角标（启用/停用） */
    function renderRbStats(){
      var box=document.getElementById('rb-stats'); if(!box) return;
      var on=repList.filter(function(x){return x.enabled==1;}).length, off=repList.length-on;
      box.innerHTML='<span class="as-stat on"><span class="st-dot" style="background:var(--brand)"></span><span class="st-name">🟢 全部</span><span class="st-num">'+repList.length+'</span></span>'+
        '<span class="as-stat"><span class="st-dot" style="background:var(--success)"></span><span class="st-name">✅ 启用</span><span class="st-num">'+on+'</span></span>'+
        '<span class="as-stat"><span class="st-dot" style="background:var(--warm-gray)"></span><span class="st-name">⏸ 停用</span><span class="st-num">'+off+'</span></span>';
    }
    function rpDomFilter(el){
      document.querySelectorAll('.rp-domf').forEach(function(x){x.classList.remove('on');x.style.background='var(--white)';x.style.color='var(--sub)';});
      el.classList.add('on');el.style.background='var(--brand)';el.style.color='var(--white)';
      var d=el.dataset.d;
      document.querySelectorAll('#report-list tbody tr').forEach(function(tr){ tr.style.display=(!d||tr.dataset.dom===d)?'':'none'; });
    }
    window.RP_DOMAINS=['研发','生产','采购','质量','仓储','销售','财务','人力','通用','大脑','支持'];
    function renderReports(){
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">📊 报表中心 <span style="font-size:11px;color:var(--sub)">业务自己配报表 · 展现层可配置（选实体→选字段→分组统计→图表）</span></h3>';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openReportModal(0)">＋ 新建报表</button></div>';
      /* 8 大业务域过滤 */
      var DOMS=['研发','生产','采购','质量','仓储','销售','财务','人力'];
      var domCnt={};repList.forEach(function(rp){var dm=rp.domain||'未分类';domCnt[dm]=(domCnt[dm]||0)+1;});
      h+='<div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px">';
      h+='<span class="rp-domf on" data-d="" onclick="rpDomFilter(this)" style="cursor:pointer;padding:4px 12px;border-radius:14px;border:1px solid var(--line);font-size:11.5px;background:var(--brand);color:var(--white)">全部（'+repList.length+'）</span>';
      DOMS.forEach(function(dm){
        if(domCnt[dm])h+='<span class="rp-domf" data-d="'+esc(dm)+'" onclick="rpDomFilter(this)" style="cursor:pointer;padding:4px 12px;border-radius:14px;border:1px solid var(--line);font-size:11.5px;background:var(--white);color:var(--sub)">'+esc(dm)+'（'+domCnt[dm]+'）</span>';
      });
      if(domCnt['未分类'])h+='<span class="rp-domf" data-d="未分类" onclick="rpDomFilter(this)" style="cursor:pointer;padding:4px 12px;border-radius:14px;border:1px solid var(--line);font-size:11.5px;background:var(--white);color:var(--sub)">未分类（'+domCnt['未分类']+'）</span>';
      h+='</div>';
      h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>报表名称</th><th>实体</th><th>业务域</th><th>展示列</th><th>分组</th><th>统计</th><th>图表</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      repList.forEach(function(rp){
        var cols=Array.isArray(rp.cols)?rp.cols:(JSON.parse(rp.cols||'[]')||[]), chart={table:'表格',bar:'柱状',pie:'饼图'}[rp.chart]||rp.chart;
        h+='<tr style="border-bottom:1px solid var(--line)" data-dom="'+esc(rp.domain||'未分类')+'"><td><b>'+esc(rp.name)+'</b></td><td>'+esc(rp.entity)+'</td><td>'+esc(rp.domain||'未分类')+'</td>';
        h+='<td style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(cols.join(' / '))+'</td>';
        h+='<td>'+(rp.group_by?esc(rp.group_by):'<span style="color:var(--warm-gray)">—</span>')+'</td>';
        h+='<td>'+esc(rp.agg)+(rp.agg_field?'('+esc(rp.agg_field)+')':'')+'</td>';
        h+='<td><span style="background:var(--brand2-soft);color:var(--brand2);padding:2px 8px;border-radius:10px;font-size:11px">'+chart+'</span></td>';
        h+='<td><span class="toggle'+(rp.enabled==1?' on':'')+'" onclick="toggleReport('+rp.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(rp.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(rp.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
        h+='<td style="white-space:nowrap"><button style="padding:3px 10px;background:var(--success);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px" onclick="runReport('+rp.id+')">▶ 运行</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openReportModal('+rp.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delReport('+rp.id+')">删除</button></td></tr>';
      });
      if(!repList.length)h+='<tr><td colspan="8" style="text-align:center;padding:24px;color:var(--sub)">暂无报表 — 点「＋ 新建报表」配置第一份</td></tr>';
      h+='</tbody></table></div>';
      document.getElementById('report-list').innerHTML=h;
    }
    function toggleReport(id){
      fetch('/api/reports',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadReports();});
    }
    function delReport(id){
      if(!confirm('删除该报表？'))return;
      fetch('/api/reports',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadReports();});
    }
    function loadRepFields(entity, cb){
      fetch('/api/gen-data?entity='+encodeURIComponent(entity)).then(function(r){return r.json();}).then(function(j){
        repFields=j.fields||[];if(cb)cb();
        if(window.ReportCap&&ReportCap.setFields) ReportCap.setFields(repFields.map(function(f){return f.field;}));
        if(window.ReportCap&&ReportCap.setFieldCfgFields){
          var _fc=null;try{var _rp0=document.getElementById('rp-cap');if(_rp0&&_rp0._savedCfg)_fc=_rp0._savedCfg.fieldCfg;}catch(e){}
          ReportCap.setFieldCfgFields(repFields.map(function(f){return f.field;}), _fc||{});
        }
      });
    }
    function openReportModal(id){
      var rp=null;repList.forEach(function(x){if(x.id==id)rp=x;});
      var src=rp?(rp.source_type||'entity'):'entity';
      var engine=rp?rp.engine:'zhiwei';
      var rpParams=rp?(rp.params||[]):[];
      var mk='<div id="r-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:900px;max-width:96vw;max-height:92vh;overflow:auto">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">📊 报表设计器'+(rp?' · '+esc(rp.name):'')+'</h3>';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">报表名称 *</label><input id="rp_name" value="'+esc(rp?rp.name:'')+'" placeholder="如 研发台账-月度统计" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">业务域（8 大域）</label><select id="rp_domain" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">— 未分类 —</option>'+window.RP_DOMAINS.map(function(dm){return '<option'+(rp&&rp.domain===dm?' selected':'')+'>'+dm+'</option>';}).join('')+'</select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">数据源类型</label><select id="rp_srctype" onchange="rpSrcChange()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="entity"'+(src==='entity'?' selected':'')+'>实体（业务台账）</option><option value="view"'+(src==='view'?' selected':'')+'>SQL 视图（查询分析器创建）</option><option value="sql"'+(src==='sql'?' selected':'')+'>参数化 SQL</option></select></div>';
      /* 🔒 数据权限（强制过滤 · 用户只能看权限内数据） */
      var rpDp=(rp&&rp.data_perm)||{};
      try{if(typeof rpDp==='string')rpDp=JSON.parse(rpDp||'{}');}catch(e){rpDp={};}
      mk+='<div style="grid-column:1/-1;background:#F8F9FB;border:1px solid #E3E8EF;border-radius:10px;padding:10px 12px;margin-top:2px">';
      mk+='<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:12px">';
      mk+='<b style="font-size:12px">🔒 数据权限</b><label style="display:flex;align-items:center;gap:4px;cursor:pointer"><input type="checkbox" id="rp_perm_en"'+(rpDp.enabled?' checked':'')+'> 启用（强制按权限过滤，admin 豁免）</label>';
      mk+='<span style="color:var(--sub)">模式</span><select id="rp_perm_mode" style="padding:5px 8px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"><option value="owner"'+(rpDp.mode==='owner'?' selected':'')+'>本人</option><option value="org"'+(rpDp.mode==='org'?' selected':'')+'>本组织</option><option value="domain"'+(rpDp.mode==='domain'?' selected':'')+'>本业务域</option><option value="role"'+(rpDp.mode==='role'?' selected':'')+'>本角色</option></select>';
      mk+='<span style="color:var(--sub)">归属字段</span><input id="rp_perm_field" value="'+esc(rpDp.field||'created_by')+'" placeholder="如 created_by / org / domain" style="width:150px;padding:5px 8px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">';
      mk+='</div></div>';
      /* 实体数据源区 */
      mk+='<div id="rp-src-entity" style="grid-column:1/-1;display:'+(src==='entity'?'block':'none')+'">';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">数据实体 *</label><select id="rp_entity" onchange="loadRepFields(this.value,function(){renderRepFieldCk();repPreview();})" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">— 选择 —</option>';
      repEntities.forEach(function(e){mk+='<option value="'+e.entity+'"'+(rp&&rp.entity===e.entity?' selected':'')+'>'+esc(e.entity)+'（'+e.fields+' 字段）</option>';});
      mk+='</select></div><div></div>';
      mk+='<div style="grid-column:1/-1"><label style="font-size:12px;color:var(--sub)">展示列（勾选，改动即时预览）</label><div id="rp_cols" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:4px;padding:8px;border:1px solid var(--line-2);border-radius:8px;min-height:34px"></div></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">分组统计（可选，AG Grid 分组折叠）</label><select id="rp_group" onchange="repPreview()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">不分组（明细）</option></select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">统计方式</label><select id="rp_agg" onchange="repPreview()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="count">计数</option><option value="sum">求和</option><option value="avg">平均</option></select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">统计字段（求和/平均时）</label><select id="rp_aggfield" onchange="repPreview()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">—</option></select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">图表类型</label><select id="rp_chart" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="table">表格（AG Grid）</option><option value="bar">柱状图</option><option value="pie">饼图</option></select></div>';
      mk+='</div></div>';
      /* 视图数据源区 */
      mk+='<div id="rp-src-view" style="grid-column:1/-1;display:'+(src==='view'?'block':'none')+'">';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">引擎库</label><select id="rp_engine" onchange="rpLoadViews()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="zhiwei"'+(engine==='zhiwei'?' selected':'')+'>智味 PLM</option><option value="ceyuan"'+(engine==='ceyuan'?' selected':'')+'>策元 Ontology</option><option value="xianfeng"'+(engine==='xianfeng'?' selected':'')+'>Portal</option></select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">选择视图（查询分析器创建的视图）</label><select id="rp_view" onchange="rpViewChange()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">— 选择视图 —</option></select></div>';
      mk+='</div></div>';
      /* 参数化 SQL 数据源区 */
      mk+='<div id="rp-src-sql" style="grid-column:1/-1;display:'+(src==='sql'?'block':'none')+'">';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">引擎库</label><select id="rp_engine" onchange="rpLoadViews()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="zhiwei"'+(engine==='zhiwei'?' selected':'')+'>智味 PLM</option><option value="ceyuan"'+(engine==='ceyuan'?' selected':'')+'>策元 Ontology</option><option value="xianfeng"'+(engine==='xianfeng'?' selected':'')+'>Portal</option></select></div><div></div>';
      mk+='<div style="grid-column:1/-1"><label style="font-size:12px;color:var(--sub)">参数化 SQL（:param 为参数占位，如 SELECT * FROM recipes WHERE status=:status）</label><textarea id="rp_sql" rows="4" onchange="repPreview()" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px;font-family:Consolas,monospace;font-size:12px">'+esc(rp?rp.sql_text:'')+'</textarea></div>';
      mk+='</div></div>';
      /* 参数定义区（视图/SQL 共用） */
      mk+='<div id="rp-param-box" style="grid-column:1/-1;display:'+(src==='view'||src==='sql'?'block':'none')+'">';
      mk+='<label style="font-size:12px;color:var(--sub)">🔧 参数定义（运行时输入 · 视图模式参数匹配输出列名）</label>';
      mk+='<table style="width:100%;margin-top:4px"><tbody id="rp-params">';
      if(rpParams.length){rpParams.forEach(function(p){mk+=rpParamRow(p);});}
      mk+='</tbody></table>';
      mk+='<button onclick="addRpParam()" style="margin-top:4px;padding:4px 12px;border:1px dashed var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 参数</button></div>';
      mk+='</div>';
      mk+='<div style="margin-top:12px"><label style="font-size:12px;color:var(--sub)">👁 实时预览（AG Grid · 所见即所得）</label><div id="rp-preview" class="ag-theme-quartz" style="height:260px;margin-top:6px;border:1px solid var(--line-2);border-radius:8px;overflow:hidden"></div></div>';
      /* 🎛 报表能力（AG Grid 超级可配置 · 参数收敛） */
      mk+='<div style="margin-top:12px;border-top:1px solid var(--line);padding-top:10px"><div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">';
      mk+='<b style="font-size:13px">🎛 报表能力（AG Grid 超级可配置）</b><span style="font-size:11px;color:var(--sub)">分页/状态栏合计/分组/聚合/透视/图表/导出</span><span style="flex:1"></span>';
      mk+='<button onclick="var d=document.getElementById(\'rp-cap\');d.style.display=d.style.display===\'none\'?\'block\':\'none\'" style="padding:4px 12px;border:1px solid var(--line);border-radius:8px;background:none;cursor:pointer;font-size:11.5px">⚙ 展开/收起（默认展开）</button></div>';
      mk+='<div id="rp-cap"></div></div>';
      mk+='<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'r-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="openPublishModal('+(rp?rp.id:0)+')" style="padding:7px 14px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer;margin-right:8px" title="发布为 APP 或添加到 APP 页签">🚀 发布</button>';
      mk+='<button onclick="saveReport('+(rp?rp.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">💾 保存报表</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      /* 视图列表加载 */
      if(src==='view'){
        var vs=document.getElementById('rp_view');
        fetch('/api/reports/views?engine='+engine).then(function(r){return r.json();}).then(function(j){
          (j.views||[]).forEach(function(v){vs.innerHTML+='<option value="'+esc(v)+'"'+(rp&&rp.view_name===v?' selected':'')+'>'+esc(v)+'</option>';});
          if(rp&&rp.view_name){rpViewChange();}
        });
      }
      /* 回填实体模式 */
      if(rp&&src==='entity'){
        var cols=Array.isArray(rp.cols)?rp.cols:(JSON.parse(rp.cols||'[]')||[]);
        document.getElementById('rp_group').value=rp.group_by||'';
        document.getElementById('rp_agg').value=rp.agg||'count';
        document.getElementById('rp_chart').value=rp.chart||'table';
        document.getElementById('rp_aggfield').value=rp.agg_field||'';
        loadRepFields(rp.entity,function(){
          renderRepFieldCk(cols);
          var gs=document.getElementById('rp_group'),af=document.getElementById('rp_aggfield');
          repFields.forEach(function(f){gs.innerHTML+='<option value="'+f.field+'"'+(f.field===rp.group_by?' selected':'')+'>'+esc(f.label)+'</option>';});
          repFields.forEach(function(f){af.innerHTML+='<option value="'+f.field+'"'+(f.field===rp.agg_field?' selected':'')+'>'+esc(f.label)+'</option>';});
          repPreview();
        });
      }
      /* 🎛 报表能力面板初始化（回填已存配置 or 默认） */
      (function(){
        var capEl=document.getElementById('rp-cap');
        if(capEl&&window.ReportCap){
          var savedCfg=null;
          try{savedCfg=JSON.parse(rp&&rp.ag_opts||'null');}catch(e){}
          capEl._savedCfg=savedCfg||{};
          ReportCap.render(capEl, savedCfg||{});
          if(window.ReportCap.setFields) ReportCap.setFields(repFields.map(function(f){return f.field;}));
          capEl._cfg=ReportCap.collect(capEl);
          capEl.addEventListener('change',function(){capEl._cfg=ReportCap.collect(capEl);repPreview();});
          capEl.addEventListener('input',function(){capEl._cfg=ReportCap.collect(capEl);});
        }
      })();
    }
    /* 数据源类型切换 */
    function rpSrcChange(){
      var src=document.getElementById('rp_srctype').value;
      document.getElementById('rp-src-entity').style.display=src==='entity'?'block':'none';
      document.getElementById('rp-src-view').style.display=src==='view'?'block':'none';
      document.getElementById('rp-src-sql').style.display=src==='sql'?'block':'none';
      document.getElementById('rp-param-box').style.display=(src==='view'||src==='sql')?'block':'none';
      if(src==='view')rpLoadViews();
      repPreview();
    }
    function rpLoadViews(){
      var engine=document.getElementById('rp_engine').value;
      var vs=document.getElementById('rp_view');
      vs.innerHTML='<option value="">— 选择视图 —</option>';
      fetch('/api/reports/views?engine='+engine).then(function(r){return r.json();}).then(function(j){
        (j.views||[]).forEach(function(v){vs.innerHTML+='<option value="'+esc(v)+'">'+esc(v)+'</option>';});
        if(vs.options.length>1)vs.selectedIndex=1;
        rpViewChange();
      });
    }
    function rpViewChange(){repPreview();}
    function rpParamRow(p){
      p=p||{key:'',label:'',type:'text'};
      return '<tr style="border-bottom:1px solid var(--line)"><td style="padding:4px"><input value="'+esc(p.key)+'" data-p="key" placeholder="参数键（:key）" style="width:130px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
        +'<td style="padding:4px"><input value="'+esc(p.label)+'" data-p="label" placeholder="显示名" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>'
        +'<td style="padding:4px"><select data-p="type" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+['text','number','date'].map(function(x){return '<option value="'+x+'"'+(p.type===x?' selected':'')+'>'+x+'</option>';}).join('')+'</select></td>'
        +'<td style="padding:4px"><button onclick="this.closest(\'tr\').remove()" style="padding:2px 8px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">删</button></td></tr>';
    }
    function addRpParam(){document.getElementById('rp-params').insertAdjacentHTML('beforeend',rpParamRow());}
    function renderRepFieldCk(selected){
      var box=document.getElementById('rp_cols');if(!box)return;
      var sel=selected||[];
      box.innerHTML='';
      repFields.forEach(function(f){
        var on=sel.indexOf(f.field)>=0;
        var lb=document.createElement('label');
        lb.style.cssText='font-size:12px;display:flex;align-items:center;gap:4px;padding:4px 10px;border:1px solid '+(on?'var(--success)':'var(--line-2)')+';border-radius:14px;cursor:pointer;background:'+(on?'var(--green-soft)':'var(--white)');
        lb.innerHTML='<input type="checkbox" value="'+f.field+'" '+(on?'checked':'')+' onchange="repPreview()" style="accent-color:var(--success)">'+esc(f.label);
        box.appendChild(lb);
      });
      var gs=document.getElementById('rp_group'),af=document.getElementById('rp_aggfield');
      gs.innerHTML='<option value="">不分组（明细）</option>';
      af.innerHTML='<option value="">—</option>';
      repFields.forEach(function(f){gs.innerHTML+='<option value="'+f.field+'">'+esc(f.label)+'</option>';});
      repFields.forEach(function(f){af.innerHTML+='<option value="'+f.field+'">'+esc(f.label)+'</option>';});
    }
    /* 👁 报表设计器实时预览（AG Grid，三数据源） */
    var rpGrid=null;
    function repPreview(){
      var box=document.getElementById('rp-preview');
      if(!box)return;
      var srcType=document.getElementById('rp_srctype').value;
      var payload={source_type:srcType};
      if(srcType==='entity'){
        var entity=document.getElementById('rp_entity').value;
        var cols=[];document.querySelectorAll('#rp_cols input:checked').forEach(function(i){cols.push(i.value);});
        payload.entity=entity;payload.cols=cols;
        if(!entity||!cols.length){
          if(rpGrid){try{rpGrid.destroy();}catch(e){}rpGrid=null;}
          box.innerHTML='<div style="display:flex;align-items:center;justify-content:center;height:100%;color:var(--warm-gray);font-size:12px">选择实体并勾选展示列 → 实时预览</div>';
          return;
        }
      }else if(srcType==='view'){
        payload.engine=document.getElementById('rp_engine').value;
        payload.view_name=document.getElementById('rp_view').value;
        if(!payload.view_name){box.innerHTML='<div style="padding:20px;color:var(--warm-gray);font-size:12px">选择视图后预览</div>';return;}
      }else{
        payload.engine=document.getElementById('rp_engine').value;
        payload.sql_text=document.getElementById('rp_sql').value;
        if(!payload.sql_text.trim()){box.innerHTML='<div style="padding:20px;color:var(--warm-gray);font-size:12px">填写参数化 SQL 后预览</div>';return;}
      }
      var pdefs=[];
      document.querySelectorAll('#rp-params tr').forEach(function(tr){
        var k=tr.querySelector('[data-p="key"]');
        if(k&&k.value.trim())pdefs.push({key:k.value.trim(),label:tr.querySelector('[data-p="label"]').value.trim()||k.value.trim(),type:tr.querySelector('[data-p="type"]').value});
      });
      payload.params=pdefs;payload.param_values={};
      fetch('/api/reports/preview',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)}).then(function(r){return r.json();}).then(function(j){
        if(!j.ok){box.innerHTML='<div style="padding:20px;color:var(--red-2);font-size:12px">'+esc(j.error||'加载失败')+'</div>';return;}
        var groupBy=document.getElementById('rp_group').value;
        var agg=document.getElementById('rp_agg').value;
        var aggField=document.getElementById('rp_aggfield').value;
        var cols=j.cols||[];
        var colDefs=cols.map(function(cf){
          var f=null;j.fields.forEach(function(x){if(x.field===cf)f=x;});
          var def={field:cf,headerName:(f?f.label:cf),sortable:true,filter:true,resizable:true,minWidth:90};
          if(f&&f.ftype==='number')def.type='rightAligned';
          if(cf===groupBy){def.rowGroup=true;def.hide=true;}
          if(aggField===cf&&agg!=='count')def.aggFunc=agg==='sum'?'sum':'avg';
          return def;
        });
        if(groupBy&&aggField&&agg==='count'){
          var f2=null;j.fields.forEach(function(x){if(x.field===aggField)f2=x;});
          colDefs.push({field:aggField,headerName:(f2?f2.label:aggField)+'数',aggFunc:'count',hide:true});
        }
        box.innerHTML='';
        rpGrid=new agGrid.Grid(box,{columnDefs:colDefs,rowData:j.rows||[],autoGroupColumnDef:{headerName:'分组',minWidth:160,cellRenderer:'agGroupCellRenderer'},defaultColDef:{sortable:true,filter:true,resizable:true},animateRows:true,pagination:true,paginationPageSize:10});
      });
    }
    function saveReport(id){
      var cols=[];document.querySelectorAll('#rp_cols input:checked').forEach(function(i){cols.push(i.value);});
      var srcType=document.getElementById('rp_srctype').value;
      var params=[];
      document.querySelectorAll('#rp-params tr').forEach(function(tr){
        var k=tr.querySelector('[data-p="key"]');
        if(k&&k.value.trim())params.push({key:k.value.trim(),label:tr.querySelector('[data-p="label"]').value.trim()||k.value.trim(),type:tr.querySelector('[data-p="type"]').value});
      });
      var _pe=document.getElementById('rp_perm_en');
      var data_perm={enabled:_pe&&_pe.checked?1:0,mode:document.getElementById('rp_perm_mode')?document.getElementById('rp_perm_mode').value:'owner',field:document.getElementById('rp_perm_field')?document.getElementById('rp_perm_field').value.trim()||'created_by':'created_by'};
      var d={action:id?'update':'add',id:id,name:document.getElementById('rp_name').value.trim(),domain:document.getElementById('rp_domain').value,entity:document.getElementById('rp_entity').value,cols:cols,group_by:document.getElementById('rp_group').value,agg:document.getElementById('rp_agg').value,agg_field:document.getElementById('rp_aggfield').value,chart:document.getElementById('rp_chart').value,source_type:srcType,view_name:document.getElementById('rp_view').value,sql_text:document.getElementById('rp_sql').value,params:params,engine:document.getElementById('rp_engine').value,data_perm:data_perm,ag_opts:((document.getElementById('rp-cap')&&window.ReportCap)?ReportCap.collect(document.getElementById('rp-cap')):{})};
      if(!d.name){toast('报表名称必填');return;}
      if(srcType==='entity'&&!d.entity){toast('请选择数据实体');return;}
      if(srcType==='view'&&!d.view_name){toast('请选择视图');return;}
      if(srcType==='sql'&&!d.sql_text.trim()){toast('请填写参数化 SQL');return;}
      fetch('/api/reports',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('r-modal')&&document.getElementById('r-modal').remove();loadReports();}
        else toast(j.error||'保存失败');
      });
    }
    /* 🚀 发布弹窗：新建 APP 或添加到已有 APP 页签 */
    function openPublishModal(id){
      var rp=null;repList.forEach(function(x){if(x.id==id)rp=x;});
      if(!rp){toast('请先保存报表再发布');return;}
      var mk='<div id="pub-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:100"><div style="background:var(--white);border-radius:14px;padding:22px;width:520px;max-width:94vw">';
      mk+='<h3 style="margin:0 0 6px;font-size:15px">🚀 发布报表 · '+esc(rp.name)+'</h3>';
      mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">发布后可在工作台 APP 引擎访问（/appframe.php?code=XX），可作为独立 APP 或已有 APP 的一个页签</div>';
      mk+='<div style="display:flex;gap:8px;margin-bottom:14px"><button onclick="pubTab(0)" id="pub-tab-0" style="flex:1;padding:8px;border-radius:8px;cursor:pointer;border:none;background:var(--brand2);color:var(--white);font-size:12.5px">① 新建 APP</button><button onclick="pubTab(1)" id="pub-tab-1" style="flex:1;padding:8px;border-radius:8px;cursor:pointer;border:1px solid var(--line);background:var(--white);color:var(--sub);font-size:12.5px">② 报表页签</button><button onclick="pubTab(2)" id="pub-tab-2" style="flex:1;padding:8px;border-radius:8px;cursor:pointer;border:1px solid var(--line);background:var(--white);color:var(--sub);font-size:12.5px">③ 功能页签</button></div>';
      mk+='<div id="pub-pane-0">';
      mk+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">APP 代号 *（2 字母）</label><input id="pub_code" value="'+esc((rp.app_code||'').slice(0,2).toUpperCase())+'" maxlength="2" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px;text-transform:uppercase"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">APP 名称 *</label><input id="pub_name" value="'+esc(rp.name.replace(/-.*$/,''))+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">图标</label><input id="pub_icon" value="📊" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">页签名 *（此报表）</label><input id="pub_tabname" value="'+esc(rp.name)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='</div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">APP 简介</label><textarea id="pub_intro" rows="2" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px;font-size:12px">'+esc(rp.name+'：'+ (rp.entity||'') +' 数据报表')+'</textarea></div>';
      mk+='</div>';
      mk+='<div id="pub-pane-1" style="display:none">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">选择 APP</label><select id="pub_app" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">加载中…</option></select></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">页签名 *</label><input id="pub_tabname2" value="'+esc(rp.name)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='</div>';
      mk+='<div id="pub-pane-2" style="display:none">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">选择 APP</label><select id="pub_app2" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">加载中…</option></select></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">选择智能体（功能推理）</label><select id="pub_agent" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">加载中…</option></select></div>';
      mk+='<div style="margin-top:10px"><label style="font-size:12px;color:var(--sub)">页签名 *</label><input id="pub_tabname3" value="AI 推理" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='</div>';
      mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px">';
      mk+='<button onclick="document.getElementById(\'pub-modal\').remove()" style="padding:7px 16px;border:1px solid var(--line);border-radius:8px;background:var(--white);cursor:pointer">取消</button>';
      mk+='<button onclick="doPublish('+id+')" style="padding:7px 18px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer">🚀 发布</button></div>';
      mk+='</div></div>';
      var dv=document.createElement('div');dv.innerHTML=mk;
      document.body.appendChild(dv.firstElementChild);
      /* 加载已有 APP 列表 */
      fetch('/api/appframe/apps').then(function(r){return r.json();}).then(function(j){
        var sel=document.getElementById('pub_app');if(!sel)return;
        sel.innerHTML='<option value="">— 选择 APP —</option>'+(j.apps||[]).map(function(a){return '<option value="'+esc(a.code)+'">'+esc(a.code+' '+a.name)+'（'+(a.tabs||0)+' 页签）</option>';}).join('');
        var sel2=document.getElementById('pub_app2');if(sel2)sel2.innerHTML=sel.innerHTML;
      });
      fetch('/api/agents').then(function(r){return r.json();}).then(function(j){
        var sel=document.getElementById('pub_agent');if(!sel)return;
        sel.innerHTML='<option value="">— 选择智能体 —</option>'+(j.agents||[]).filter(function(a){return a.enabled!=0;}).map(function(a){return '<option value="'+esc(a.code)+'">'+esc((a.icon||'🤖')+' '+a.name+' · '+(a.domain||''))+'</option>';}).join('');
      });
    }
    function pubTab(i){
      document.getElementById('pub-tab-0').style.background=i===0?'var(--brand2)':'var(--white)';
      document.getElementById('pub-tab-0').style.color=i===0?'var(--white)':'var(--sub)';
      document.getElementById('pub-tab-1').style.background=i===1?'var(--brand2)':'var(--white)';
      document.getElementById('pub-tab-1').style.color=i===1?'var(--white)':'var(--sub)';
      document.getElementById('pub-tab-2').style.background=i===2?'var(--brand2)':'var(--white)';
      document.getElementById('pub-tab-2').style.color=i===2?'var(--white)':'var(--sub)';
      document.getElementById('pub-pane-0').style.display=i===0?'':'none';
      document.getElementById('pub-pane-1').style.display=i===1?'':'none';
      document.getElementById('pub-pane-2').style.display=i===2?'':'none';
    }
    function doPublish(id){
      var tab2=document.getElementById('pub-pane-2').style.display!=='none';
      var tab1=!tab2&&document.getElementById('pub-pane-1').style.display!=='none';
      var d;
      if(tab2){
        var ac=document.getElementById('pub_app2').value;
        var ag=document.getElementById('pub_agent').value;
        if(!ac){toast('请选择 APP');return;}
        if(!ag){toast('请选择智能体');return;}
        d={action:'add_func',app_code:ac,agent_code:ag,tab_name:document.getElementById('pub_tabname3').value.trim()||'AI 推理'};
      }else if(tab1){
        var ac=document.getElementById('pub_app').value;
        if(!ac){toast('请选择 APP');return;}
        d={action:'add_tab',report_id:id,app_code:ac,tab_name:document.getElementById('pub_tabname2').value.trim()||'报表'};
      }else{
        var code=(document.getElementById('pub_code').value||'').trim().toUpperCase();
        var name=document.getElementById('pub_name').value.trim();
        if(!/^[A-Z]{2}$/.test(code)){toast('APP 代号需 2 个大写字母');return;}
        if(!name){toast('APP 名称必填');return;}
        d={action:'new_app',report_id:id,app_code:code,app_name:name,icon:document.getElementById('pub_icon').value.trim()||'📊',intro:document.getElementById('pub_intro').value.trim(),tab_name:document.getElementById('pub_tabname').value.trim()||'报表'};
      }
      fetch('/api/appframe/publish',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){toast('✅ 已发布：'+j.app_code+'/'+j.tab_code);document.getElementById('pub-modal')&&document.getElementById('pub-modal').remove();loadReports();}
        else{toast(j.error||'发布失败');}
      }).catch(function(){toast('发布失败');});
    }
    function runReport(id){
      fetch('/api/reports/run?id='+id).then(function(r){return r.json();}).then(function(j){
        if(!j.ok){toast(j.error||'运行失败');return;}
        var params=j.report.params||[];
        if(params.length){
          /* 带参数报表：弹参数输入窗 */
          var mk='<div id="rp-param-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:100"><div style="background:var(--white);border-radius:14px;padding:20px;width:440px">';
          mk+='<h3 style="margin:0 0 6px;font-size:15px">🔧 运行参数 · '+esc(j.report.name)+'</h3>';
          mk+='<div style="font-size:11px;color:var(--sub);margin-bottom:12px">填写查询参数后生成报表</div>';
          params.forEach(function(p){
            mk+='<div style="margin-bottom:10px"><label style="font-size:12px;color:var(--sub)">'+esc(p.label||p.key)+'</label>';
            var type=p.type==='number'?'number':(p.type==='date'?'date':'text');
            mk+='<input id="rp-pv-'+esc(p.key)+'" type="'+type+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:3px" placeholder="'+esc(p.key)+'"></div>';
          });
          mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px"><button onclick="document.getElementById(\'rp-param-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
          mk+='<button onclick="runReportWithParams('+id+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">▶ 生成报表</button></div></div></div>';
          document.body.insertAdjacentHTML('beforeend',mk);
          return;
        }
        renderRunResult(j);
      });
    }
    function runReportWithParams(id){
      var qs='';
      document.querySelectorAll('#rp-param-modal input').forEach(function(inp){
        var key=inp.id.replace('rp-pv-','');
        if(inp.value!=='')qs+='&p_'+encodeURIComponent(key)+'='+encodeURIComponent(inp.value);
      });
      document.getElementById('rp-param-modal').remove();
      fetch('/api/reports/run?id='+id+qs).then(function(r){return r.json();}).then(function(j){
        if(!j.ok){toast(j.error||'运行失败');return;}
        renderRunResult(j);
      });
    }
    function renderRunResult(j){
        /* 柱状/饼图：保留自研 SVG（统计已后端聚合） */
        if(j.stats.length&&(j.report.chart==='bar'||j.report.chart==='pie')){
          var mk='<div id="rv-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:680px;max-height:86vh;overflow:auto">';
          mk+='<h3 style="margin:0 0 4px;font-size:15px">📊 '+esc(j.report.name)+'</h3>';
          mk+='<div style="font-size:11px;color:var(--sub);margin-bottom:12px">数据源 '+esc(j.report.source_type==='entity'?j.report.entity:(j.report.view_name||'SQL'))+' · 分组 '+j.stats.length+' 组</div>';
          var max=1;j.stats.forEach(function(s){if(s.count>max)max=s.count;});
          if(j.report.chart==='pie'){
            var segs=[],acc=0,total=j.stats.reduce(function(a,s){return a+s.count;},0)||1;
            var colors=['#378ADD','#1D9E75','#D85A30','#7F77DD','#D4537E','#639922','#BA7517','#888780'];
            j.stats.forEach(function(s,i){var p=s.count/total*360;segs.push(colors[i%8]+' '+acc+'deg '+(acc+p)+'deg');acc+=p;});
            mk+='<div style="display:flex;align-items:center;gap:20px;padding:10px 0"><div style="width:160px;height:160px;border-radius:50%;background:conic-gradient('+segs.join(',')+')"></div><div>';
            j.stats.forEach(function(s,i){mk+='<div style="font-size:12px;margin:3px 0"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:'+colors[i%8]+';margin-right:6px"></span>'+esc(s.label)+' <b>'+s.count+'</b>（'+Math.round(s.count/total*100)+'%）</div>';});
            mk+='</div></div>';
          }else{
            mk+='<div style="display:flex;align-items:flex-end;gap:14px;padding:16px 6px;min-height:170px">';
            j.stats.forEach(function(s){
              var hgt=Math.max(6,Math.round(s.count/max*120));
              mk+='<div style="display:flex;flex-direction:column;align-items:center;gap:4px"><div style="width:44px;height:'+hgt+'px;background:#378ADD;border-radius:6px 6px 0 0"></div><div style="font-size:11px;color:var(--sub);max-width:70px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center">'+esc(s.label)+'</div><b style="font-size:12px">'+s.count+'</b></div>';
            });
            mk+='</div>';
          }
          mk+='<div style="margin-top:16px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'rv-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div></div></div>';
          document.body.insertAdjacentHTML('beforeend',mk);
          return;
        }
        /* 表格（明细/分组聚合）→ AG Grid 36 */
        var mk='<div id="rv-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:900px;max-width:95vw;max-height:88vh;display:flex;flex-direction:column">';
        mk+='<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px"><h3 style="margin:0;font-size:15px">📊 '+esc(j.report.name)+'</h3><span style="font-size:11px;color:var(--sub)">AG Grid · 排序/筛选/分组/导出'+(j.report.source_type!=='entity'?' · 数据源 '+esc(j.report.view_name||'SQL'):'')+'</span><span style="flex:1"></span>';
        mk+='<button onclick="rvExportCsv()" style="padding:5px 12px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px">⬇ CSV</button> ';
        mk+='<button onclick="rvExportExcel()" style="padding:5px 12px;background:var(--brand);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:12px">⬇ Excel</button> ';
        mk+='<button id="rv-edit-toggle" onclick="rvToggleEdit()" style="padding:5px 12px;border:1px solid var(--line);border-radius:6px;background:var(--white);cursor:pointer;font-size:12px;color:var(--sub)">✏️ 编辑模式</button> <span id="rv-refresh-tip" style="font-size:11px;color:var(--brand)"></span>';
        mk+='<button onclick="document.getElementById(\'rv-modal\').remove()" style="padding:5px 12px;border:1px solid var(--line-2);border-radius:6px;background:none;cursor:pointer;font-size:12px">关闭</button></div>';
        mk+='<div id="rv-grid" class="ag-theme-quartz" style="height:60vh;min-height:420px"></div>';
        mk+='<div style="font-size:11px;color:var(--sub);margin-top:8px">💡 点击列头排序 · 列头菜单筛选 · 分组列自动折叠 · 底部分页</div>';
        mk+='</div></div>';
        document.body.insertAdjacentHTML('beforeend',mk);
        /* 列定义 */
        var colDefs=(j.cols||[]).map(function(cf){
          var f=null;j.fields.forEach(function(x){if(x.field===cf)f=x;});
          var def={field:cf,headerName:(f?f.label:cf),sortable:true,filter:true,resizable:true,minWidth:100};
          if(f&&f.ftype==='number'){def.type='rightAligned';}
          if(cf===j.report.group_by){def.rowGroup=true;def.hide=true;}
          if(j.report.agg_field===cf&&j.report.agg!=='count'){def.aggFunc=j.report.agg==='sum'?'sum':'avg';}
          return def;
        });
        if(j.report.group_by&&j.report.agg_field&&j.report.agg==='count'&&colDefs.length){
          var af=j.report.agg_field;var fd=null;j.fields.forEach(function(x){if(x.field===af)fd=x;});
          colDefs.push({field:af,headerName:(fd?fd.label:af)+'数',aggFunc:'count',hide:true,showRowGroup:false});
        }
        var gridOpts={
          columnDefs:colDefs,
          rowData:j.rows,
          localeText: (window.AG_ZH_LOCALE||{}),
          autoGroupColumnDef:{headerName:(j.report.group_by?'按分组折叠':'分组'),minWidth:200,cellRenderer:'agGroupCellRenderer'},
          defaultColDef:{sortable:true,filter:true,resizable:true},
          animateRows:true,
          pagination:true,paginationPageSize:25,
          enableCellTextSelection:true,ensureDomOrder:true,
          suppressRowClickSelection:true
        };
        /* 🎛 应用报表能力配置（超级可配置） */
        var capCfg=null;
        if(window.ReportCap && j.report.ag_opts){
          capCfg=j.report.ag_opts;
          window.__rvCapCfg=capCfg;
          window.__rvReport={ id: j.report.id, entity: (j.report.source_type==='entity') ? (j.report.entity||'') : '' };
          ReportCap.apply(gridOpts, capCfg, colDefs);
          // 大数据量：按渲染上限截断（20万行默认，AG Grid 前端流畅）
          var maxRows=(capCfg.maxRows||20)*10000;
          if(j.rows.length>maxRows){ j.rows=j.rows.slice(0,maxRows); }
        }
        /* 等 modal 布局完成再建 grid（flex 高度未就绪会量成 0 高） */
        setTimeout(function(){
          rvGrid=new agGrid.Grid(document.getElementById('rv-grid'),gridOpts);
          window.__rvGridApi=gridOpts.api||rvGrid;
          var _fu=window.__rvCapCfg&&window.__rvCapCfg.fieldUpdate;
          window.__editMode=false; window.__rowChanges={};
          var _tg=document.getElementById('rv-edit-toggle');
          if(_tg){ _tg.style.display=_fu?'':'none'; if(!_fu)_tg.disabled=true; }
          /* 🎛 集成图表（配置了图表类型 → 渲染后创建） */
          if(capCfg && window.ReportCap && capCfg.chartType!=='none'){
            setTimeout(function(){
              var ch=ReportCap.createChart(rvGrid, ReportCap.norm(capCfg));
              if(ch&&ch.chartElement){ch.chartElement.style.marginTop='8px';}
            },600);
          }
          /* ⏱ 自动刷新（实时可视化：轮询 run API → updateRowData 平滑更新） */
          var rsec=(capCfg && parseInt(capCfg.refreshSec,10))||0;
          if(rsec>0 && rvGrid && j.report && j.report.id){
            var _sec=rsec;
            var _prevRows=null;
            setInterval(function(){
              fetch('/api/reports/run?id='+j.report.id).then(function(r){return r.json();}).then(function(nj){
                if(!nj.ok||!rvGrid)return;
                var rows=nj.rows||[];
                var m=(parseInt(capCfg.maxRows,10)||20)*10000;
                if(rows.length>m)rows=rows.slice(0,m);
                var ga=(rvGrid&&rvGrid.api)||gridOpts.api||rvGrid;
                if(ga&&ga.forEachNode&&ga.applyTransaction){
                  var oldRows=[]; ga.forEachNode(function(n){ oldRows.push(n.data); });
                  ga.applyTransaction({ remove: oldRows, add: rows });
                  /* ✨ 刷新变更高亮：对比新旧行 → 变更行闪烁 */
                  if(capCfg&&capCfg.flashOnRefresh&&_prevRows&&document.getElementById('rv-grid')){
                    var changed=[];
                    rows.forEach(function(nr,i){
                      var or=_prevRows[i]; if(!or)return;
                      var keys=Object.keys(nr);
                      for(var k=0;k<keys.length;k++){
                        if(String(or[keys[k]]||'')!==String(nr[keys[k]]||'')){ changed.push(i); break; }
                      }
                    });
                    changed.forEach(function(ri){
                      var rowEl=document.querySelector('#rv-grid .ag-center-cols-container .ag-row[row-index=\"'+ri+'\"]');
                      if(rowEl){ rowEl.classList.add('cap-flash'); setTimeout(function(){ rowEl.classList.remove('cap-flash'); },900); }
                    });
                  }
                  _prevRows=rows;
                } else if(ga&&ga.setRowData){ ga.setRowData(rows); }
                var tip=document.getElementById('rv-refresh-tip');
                if(tip)tip.textContent='⏱ 已刷新 '+new Date().toLocaleTimeString();
              }).catch(function(){});
            },_sec*1000);
          }
        },120);
    }
    var rvGrid=null;
    function rvToggleEdit(){
      var cfg=window.__rvCapCfg||{};
      if(!cfg.fieldUpdate){ return; }
      window.__editMode=!window.__editMode;
      var tog=document.getElementById('rv-edit-toggle');
      if(tog){ tog.textContent=window.__editMode?'🔓 编辑中…点更新提交':'✏️ 编辑模式'; tog.style.background=window.__editMode?'var(--success)':'var(--white)'; tog.style.color=window.__editMode?'var(--white)':'var(--sub)'; }
      var ga=window.__rvGridApi;
      if(ga){ ga.refreshCells({force:true}); }
    }
    function rvExportCsv(){
      if(!rvGrid)return;
      try{ rvGrid.exportDataAsCsv({fileName:'report.csv'}); }catch(e){ toast('导出失败'); }
    }
    function rvExportExcel(){
      if(!rvGrid)return;
      try{
        var ga=window.__rvGridApi||rvGrid;
        var cfg=(window.__rvCapCfg)||{};
        var params={fileName:'report.xlsx'};
        if(cfg.excelStyle&&window.ReportCap&&ga.getColumnDefs){ params=Object.assign(params, ReportCap.excelStyleParams(cfg, ga.getColumnDefs())); }
        /* 📋 Excel 模板导出：30.2 UMD 不支持单元格保护 → 只导出可填列（模板只有待填列，锁定列由系统生成） */
        if(cfg.editableCols&&String(cfg.editableCols).trim()){
          var ec=String(cfg.editableCols).split(',').map(function(x){return x.trim();}).filter(Boolean);
          params.columnKeys=ec;
          params.fileName='report-template.xlsx';
          params.sheetName='填写模板';
        }
        ga.exportDataAsExcel(params);
      }catch(e){ toast('导出失败：'+e.message); }
    }

    /* ============ 🧩 字段中心（字段可定义 + 通用 CRUD 动态引擎） ============ */
    var fieldEntities=[], curEntity='', curFields=[], curRecords=[], fieldDicts={};
    function loadFields(){
      fetch('/api/fields').then(function(r){return r.json();}).then(function(j){
        fieldEntities=j.entities||[];
        if(!curEntity&&fieldEntities.length)curEntity=fieldEntities[0].entity;
        if(document.getElementById('field-list')){renderFields();loadGenData();}
      });
    }
    function renderFields(){
      var h='<div class="card" style="margin:0"><div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">🧩 字段中心 <span style="font-size:11px;color:var(--sub)">字段可定义可配置 · 通用 CRUD（加字段=自动增列）</span></h3>';
      h+='<span style="font-size:12px;color:var(--sub)">实体：</span><select id="f-entity" onchange="curEntity=this.value;renderFields();loadGenData();" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px">';
      fieldEntities.forEach(function(e){h+='<option value="'+e.entity+'"'+(e.entity===curEntity?' selected':'')+'>'+esc(e.entity)+'（'+e.fields+' 字段）</option>';});
      h+='</select>';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openFieldModal(0)">＋ 定义字段</button></div>';
      h+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr><th>字段</th><th>显示名</th><th>类型</th><th>选项源</th><th>必填</th><th>掩码</th><th>启用</th><th>操作</th></tr></thead><tbody>';
      curFields.forEach(function(f){
        var tmap={text:'文本',number:'数字',date:'日期',textarea:'多行',select:'下拉',bool:'开关',richtext:'富文本A4'};
        h+='<tr style="border-bottom:1px solid var(--line)"><td><code style="background:#f4f4f4;padding:2px 6px;border-radius:5px;font-size:12px">'+esc(f.field)+'</code></td>';
        h+='<td>'+esc(f.label)+'</td><td>'+(tmap[f.ftype]||f.ftype)+'</td>';
        h+='<td>'+(f.dict_key?esc(f.dict_key):'<span style="color:var(--warm-gray)">—</span>')+'</td>';
        h+='<td>'+(f.required==1?'<span style="color:var(--red-2)">必填</span>':'<span style="color:var(--warm-gray)">—</span>')+'</td>';
        h+='<td>'+(f.mask==1?'🔐 涉密':'<span style="color:var(--warm-gray)">—</span>')+'</td>';
        h+='<td><span class="toggle'+(f.enabled==1?' on':'')+'" onclick="toggleField('+f.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(f.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(f.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
        h+='<td><button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openFieldModal('+f.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--violet);color:var(--violet);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openPermModal(\''+esc(f.entity)+'\',\''+esc(f.field)+'\',\'field\')">🔐 权限</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delField('+f.id+')">删除</button></td></tr>';
      });
      if(!curFields.length)h+='<tr><td colspan="8" style="text-align:center;padding:24px;color:var(--sub)">该实体暂无字段 — 点「＋ 定义字段」开始</td></tr>';
      h+='</tbody></table></div>';
      // 数据区（通用 CRUD）
      h+='<div class="card" style="margin-top:10px"><div style="display:flex;align-items:center;gap:10px"><h4 style="margin:0;font-size:13px;flex:1">📋 数据台账（'+esc(curEntity)+'）<span style="font-size:11px;color:var(--sub)">'+(curFields.length)+' 列动态生成</span></h4>';
      h+='<button style="background:var(--success);color:var(--white);border:none;padding:7px 14px;border-radius:8px;cursor:pointer" onclick="openDataModal(0)">＋ 新增记录</button></div>';
      h+='<div style="overflow-x:auto"><table class="ptable" style="width:100%;border-collapse:collapse;margin-top:10px"><thead><tr>';
      curFields.forEach(function(f){h+='<th>'+esc(f.label)+'</th>';});
      h+='<th style="width:110px">操作</th></tr></thead><tbody>';
      curRecords.forEach(function(r){
        h+='<tr style="border-bottom:1px solid var(--line)">';
        curFields.forEach(function(f){
          var v=r.data[f.field];
          if(f.mask==1&&v)v='•••• '+String(v).slice(-4);
          if(v===undefined||v===null||v==='')v='<span style="color:#D3D1C7">—</span>';
          else if(f.ftype==='select'&&fieldDicts[f.dict_key]){var hit=fieldDicts[f.dict_key].filter(function(x){return x.code===v;})[0];v=hit?esc(hit.label):esc(v);}
          else v=esc(v);
          h+='<td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+v+'</td>';
        });
        h+='<td><button style="padding:3px 10px;border:1px solid var(--line);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="openDataModal('+r.id+')">编辑</button> ';
        h+='<button style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px" onclick="delData('+r.id+')">删除</button></td></tr>';
      });
      if(!curRecords.length)h+='<tr><td colspan="'+(curFields.length+1)+'" style="text-align:center;padding:24px;color:var(--sub)">暂无数据 — 点「＋ 新增记录」</td></tr>';
      h+='</tbody></table></div></div>';
      document.getElementById('field-list').innerHTML=h;
    }
    function loadGenData(){
      if(!curEntity){return;}
      fetch('/api/gen-data?entity='+encodeURIComponent(curEntity)).then(function(r){return r.json();}).then(function(j){
        curFields=j.fields||[];curRecords=j.records||[];fieldDicts=j.dicts||{};
        if(document.getElementById('field-list'))renderFields();
      });
    }
    function toggleField(id){
      fetch('/api/fields',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadGenData();});
    }
    function delField(id){
      if(!confirm('删除该字段定义？（历史数据保留）'))return;
      fetch('/api/fields',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadGenData();});
    }
    function openFieldModal(id){
      var f=null;curFields.forEach(function(x){if(x.id==id)f=x;});
      var mk='<div id="f-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:520px">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(f?'✏️ 编辑字段':'＋ 定义字段')+'</h3><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk+='<div><label style="font-size:12px;color:var(--sub)">实体 *</label><input id="fm_entity" value="'+esc(f?f.entity:curEntity)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">字段名 *（英文，如 cost_note）</label><input id="fm_field" value="'+esc(f?f.field:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">显示名 *</label><input id="fm_label" value="'+esc(f?f.label:'')+'" placeholder="如 成本备注" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">类型</label><select id="fm_type" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="text"'+(f&&f.ftype==="text"?" selected":"")+'>文本</option><option value="number"'+(f&&f.ftype==="number"?" selected":"")+'>数字</option><option value="date"'+(f&&f.ftype==="date"?" selected":"")+'>日期</option><option value="textarea"'+(f&&f.ftype==="textarea"?" selected":"")+'>多行</option><option value="select"'+(f&&f.ftype==="select"?" selected":"")+'>下拉（选字典）</option><option value="bool"'+(f&&f.ftype==="bool"?" selected":"")+'>开关</option><option value="person"'+(f&&f.ftype==="person"?" selected":"")+'>👤 人员（选人）</option><option value="dept"'+(f&&f.ftype==="dept"?" selected":"")+'>🏛️ 部门（选部门）</option><option value="richtext"'+(f&&f.ftype==="richtext"?" selected":"")+'>📄 富文本 A4（合同/文档）</option></select></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">选项源（下拉时填字典编码）</label><input id="fm_dict" value="'+esc(f?f.dict_key:'')+'" placeholder="如 research_cat" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)">排序</label><input id="fm_sort" type="number" value="'+(f?f.sort:0)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)"><input id="fm_req" type="checkbox" '+(f&&f.required==1?"checked":"")+' style="margin-right:4px">必填</label></div>';
      mk+='<div><label style="font-size:12px;color:var(--sub)"><input id="fm_mask" type="checkbox" '+(f&&f.mask==1?"checked":"")+' style="margin-right:4px">🔐 涉密掩码</label></div>';
      mk+='</div><div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'f-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveField('+(f?f.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveField(id){
      var d={action:id?"update":"add",id:id,entity:document.getElementById('fm_entity').value.trim(),field:document.getElementById('fm_field').value.trim(),label:document.getElementById('fm_label').value.trim(),ftype:document.getElementById('fm_type').value,dict_key:document.getElementById('fm_dict').value.trim(),sort:parseInt(document.getElementById('fm_sort').value||0),required:document.getElementById('fm_req').checked?1:0,mask:document.getElementById('fm_mask').checked?1:0};
      if(!d.entity||!d.field||!d.label){toast('实体/字段/显示名必填');return;}
      fetch('/api/fields',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('f-modal')&&document.getElementById('f-modal').remove();curEntity=d.entity;loadGenData();}
        else toast(j.error||'保存失败');
      });
    }
    /* 🔐 权限规则管理（字段/页签/导航数据 · perm_rules） */
    var permRules = [], permEntity = '', permObjKey = '', permObjType = 'field';
    function openPermModal(entity, key, type){
      permEntity = entity; permObjKey = key; permObjType = type || 'field';
      fetch('/api/perms?entity='+encodeURIComponent(entity)).then(function(r){return r.json();}).then(function(j){
        permRules = j.rules || [];
        renderPermModal();
      });
    }
    function renderPermModal(){
      var rules = permRules.filter(function(x){ return x.obj_type===permObjType && x.obj_key===permObjKey; });
      var mk='<div id="perm-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:560px;max-height:86vh;overflow:auto">';
      mk+='<h3 style="margin:0 0 4px;font-size:15px">🔐 权限规则：'+esc(permObjKey)+'</h3>';
      mk+='<div style="font-size:11.5px;color:var(--sub);margin-bottom:12px">对象类型：'+(permObjType==='field'?'字段':permObjType==='section'?'功能页签':'导航数据')+' · 实体 '+esc(permEntity)+'<br>命中角色即应用规则；无规则 = 所有人可写</div>';
      mk+='<table class="ptable" style="width:100%;border-collapse:collapse;margin-bottom:12px"><thead><tr><th>角色</th><th>模式</th><th></th></tr></thead><tbody>';
      if(rules.length){
        rules.forEach(function(x){
          mk+='<tr style="border-bottom:1px solid var(--line)"><td>'+esc(x.roles||'所有人')+'</td><td>'+permModeName(x.mode)+'</td>';
          mk+='<td><button style="padding:2px 8px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:5px;background:none;cursor:pointer;font-size:11px" onclick="delPerm('+x.id+')">删</button></td></tr>';
        });
      }else{
        mk+='<tr><td colspan="3" style="text-align:center;padding:14px;color:var(--sub)">暂无规则（默认全部可写/可见）</td></tr>';
      }
      mk+='</tbody></table>';
      mk+='<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
      mk+='<select id="perm-roles" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px">'+
        '<option value="">所有角色</option><option value="admin">admin</option><option value="developer">developer</option><option value="purchase">purchase</option><option value="quality">quality</option><option value="sales">sales</option><option value="reporter">reporter</option><option value="user">user</option><option value="viewer">viewer</option></select>';
      mk+='<select id="perm-mode" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px">';
      if(permObjType==='nav'){
        mk+='<option value="created_by:{user}">仅本人记录（created_by=当前用户）</option><option value="1">全部记录（不过滤）</option>';
      }else{
        mk+='<option value="hidden">隐藏</option><option value="read">只读</option><option value="mask">掩码（涉密）</option><option value="write">可写</option>';
      }
      mk+='</select>';
      mk+='<button style="background:var(--success);color:var(--white);border:none;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:12px" onclick="addPerm()">＋ 添加规则</button>';
      mk+='</div><div style="margin-top:16px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'perm-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div>';
      mk+='</div></div>';
      document.getElementById('perm-modal') && document.getElementById('perm-modal').remove();
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function permModeName(m){
      return m==='hidden'?'🚫 隐藏':m==='read'?'👁 只读':m==='mask'?'🔐 掩码':m==='write'?'✏️ 可写':esc(m);
    }
    function addPerm(){
      var roles=document.getElementById('perm-roles').value, mode=document.getElementById('perm-mode').value;
      fetch('/api/perms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'add',obj_type:permObjType,obj_key:permObjKey,entity:permEntity,roles:roles,mode:mode})})
        .then(function(r){return r.json();}).then(function(j){
          if(j.ok){ openPermModal(permEntity, permObjKey, permObjType); }
          else toast(j.error||'添加失败');
        });
    }
    function delPerm(id){
      fetch('/api/perms',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})})
        .then(function(r){return r.json();}).then(function(j){ if(j.ok){ openPermModal(permEntity, permObjKey, permObjType); } });
    }
    function openDataModal(id){
      var r=null;curRecords.forEach(function(x){if(x.id==id)r=x;});
      var mk='<div id="d-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:22px;width:560px;max-height:86vh;overflow:auto">';
      mk+='<h3 style="margin:0 0 14px;font-size:15px">'+(r?'✏️ 编辑记录':'＋ 新增记录')+'（'+esc(curEntity)+'）</h3><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      curFields.forEach(function(f){
        var v=(r&&r.data[f.field]!==undefined)?r.data[f.field]:'';
        mk+='<div style="grid-column:1/-1"><label style="font-size:12px;color:var(--sub)">'+esc(f.label)+(f.required==1?' <span style="color:var(--red-2)">*</span>':'')+(f.mask==1?' 🔐':'')+'</label>';
        if(f.ftype==='textarea'){
          mk+='<textarea id="dv_'+f.field+'" rows="3" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">'+esc(v)+'</textarea>';
        }else if(f.ftype==='select'){
          mk+='<select id="dv_'+f.field+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="">— 请选择 —</option>';
          (fieldDicts[f.dict_key]||[]).forEach(function(o){mk+='<option value="'+o.code+'"'+(o.code===v?' selected':'')+'>'+esc(o.label)+'</option>';});
          mk+='</select>';
        }else if(f.ftype==='bool'){
          mk+='<select id="dv_'+f.field+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px"><option value="0">否</option><option value="1"'+(v==1?' selected':'')+'>是</option></select>';
        }else if(f.ftype==='date'){
          mk+='<input id="dv_'+f.field+'" type="date" value="'+esc(v)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">';
        }else if(f.ftype==='number'){
          mk+='<input id="dv_'+f.field+'" type="number" value="'+esc(v)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">';
        }else{
          mk+='<input id="dv_'+f.field+'" value="'+esc(v)+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:8px;margin-top:4px">';
        }
        mk+='</div>';
      });
      mk+='</div><div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'d-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk+='<button onclick="saveData('+(r?r.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveData(id){
      var data={};var miss=[];
      curFields.forEach(function(f){
        var el=document.getElementById('dv_'+f.field);
        if(!el)return;
        var v=el.value;
        if(f.ftype==='number')v=v===''?'':Number(v);
        if(f.ftype==='bool')v=Number(v);
        if(f.required==1&&(v===''||v===null)){miss.push(f.label);}
        data[f.field]=v;
      });
      if(miss.length){toast('必填项未填：'+miss.join('、'));return;}
      var d={action:id?"update":"add",id:id,entity:curEntity,data:data};
      fetch('/api/gen-data',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('d-modal')&&document.getElementById('d-modal').remove();loadGenData();}
        else toast(j.error||'保存失败');
      });
    }
    function delData(id){
      if(!confirm('删除该记录？'))return;
      fetch('/api/gen-data',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id,entity:curEntity})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadGenData();});
    }

    /* ============ 📚 字典中心 ============ */
    var dictGroups = [], dictF='';
    function loadDicts(){fetch('/api/dicts').then(function(r){return r.json();}).then(function(j){dictGroups=j.groups||[];if(document.getElementById('dict-list'))renderDicts();});}
    function renderDicts(){
      var h='<div class="card" style="margin:0"><div class="card-h" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">';
      h+='<h3 style="margin:0;font-size:14px;flex:1">📚 字典中心 <span class="ts" style="color:var(--sub)">下拉选项自增长 · 一切皆可配置的地基</span></h3>';
      h+='<select id="dict-filter" onchange="dictF=this.value;renderDicts()" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;background:var(--bg)"><option value="">全部字典（'+dictGroups.length+' 组）</option>';
      dictGroups.forEach(function(g){h+='<option value="'+g.dict_key+'"'+(dictF==g.dict_key?' selected':'')+'>'+esc(g.dict_name)+'（'+g.items.length+'）</option>';});
      h+='</select>';
      h+='<button class="save" onclick="openDictModal()" style="background:var(--ok,var(--success));color:var(--white);border:none;padding:7px 16px;border-radius:8px;cursor:pointer">＋ 新建字典项</button></div>';
      h+='<div style="overflow-x:auto"><table class="ptable" style="width:100%;border-collapse:collapse"><thead><tr>';
      h+='<th>字典</th><th>选项值</th><th>显示名</th><th>权重</th><th>使用次数</th><th>来源</th><th>启用</th><th>操作</th>';
      h+='</tr></thead><tbody>';
      var total=0;
      dictGroups.forEach(function(g){
        if(dictF&&g.dict_key!==dictF)return;
        g.items.forEach(function(it){
          total++;
          var src = it.source==='seed' ? '<span class="bdg" style="background:var(--brand2-soft);color:var(--brand2);padding:2px 8px;border-radius:10px;font-size:11px">系统</span>'
                  : it.source==='user' ? '<span class="bdg" style="background:var(--green-soft);color:var(--green-deep);padding:2px 8px;border-radius:10px;font-size:11px">用户</span>'
                  : '<span class="bdg" style="background:var(--gold-2);color:var(--amber);padding:2px 8px;border-radius:10px;font-size:11px">沉淀</span>';
          var hot = it.use_count>=3 ? ' <span style="color:#D85A30;font-size:11px">🔥</span>' : '';
          h+='<tr style="border-bottom:1px solid var(--line,var(--line-2))"><td>'+esc(g.dict_name||g.dict_key)+'<div class="ts" style="color:var(--sub);font-size:11px">'+esc(g.dict_key)+'</div></td>';
          h+='<td><code style="background:#f4f4f4;padding:2px 6px;border-radius:5px;font-size:12px">'+esc(it.code)+'</code></td>';
          h+='<td>'+esc(it.label)+hot+'</td>';
          h+='<td><span style="display:inline-block;min-width:34px;text-align:center;background:'+(it.weight>=1.5?'var(--gold-2);color:var(--amber)':it.weight>1.0?'var(--brand2-soft);color:var(--brand2)':'var(--cream);color:var(--gray-4)')+';padding:2px 8px;border-radius:10px;font-size:11px">'+it.weight.toFixed(2)+'</span></td>';
          h+='<td>'+it.use_count+(it.use_count>0?' 次':'')+'</td>';
          h+='<td>'+src+'</td>';
          h+='<td><span class="toggle'+(it.enabled==1?' on':'')+'" onclick="toggleDict('+it.id+')" style="display:inline-block;width:36px;height:20px;border-radius:10px;background:'+(it.enabled==1?'var(--success)':'var(--gray-2)')+';position:relative;cursor:pointer"><i style="position:absolute;top:2px;'+(it.enabled==1?'right:2px;background:var(--white)':'left:2px;background:var(--white)')+';width:16px;height:16px;border-radius:50%"></i></span></td>';
          h+='<td style="white-space:nowrap"><button class="tbtn" onclick="openDictModal('+it.id+')" style="padding:3px 10px;border:1px solid var(--line,var(--line-2));border-radius:6px;background:none;cursor:pointer;font-size:12px">编辑</button> ';
          h+='<button class="tbtn" onclick="useDict('+it.id+')" style="padding:3px 10px;border:1px solid var(--blue-soft-2);color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">使用+1</button> ';
          if(it.source!=='seed')h+='<button class="tbtn" onclick="delDict('+it.id+')" style="padding:3px 10px;border:1px solid var(--red-soft-3);color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:12px">删除</button>';
          h+='</td></tr>';
        });
      });
      if(!total)h+='<tr><td colspan="8" style="text-align:center;padding:30px;color:var(--sub)">暂无字典项</td></tr>';
      h+='</tbody></table></div></div>';
      document.getElementById('dict-list').innerHTML=h;
    }
    function useDict(id){
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'use',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadDicts();});
    }
    function toggleDict(id){
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadDicts();});
    }
    function delDict(id){
      if(!confirm('删除该字典项？'))return;
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok&&j.protected){toast('系统种子字典不可删除（可编辑停用）');}
        loadDicts();
      });
    }
    function openDictModal(id){
      var it = null;
      if(id){dictGroups.forEach(function(g){g.items.forEach(function(x){if(x.id==id)it=x;});});}
      var mk = '<div id="dict-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--bg,var(--white));border-radius:14px;padding:22px;width:460px;max-height:86vh;overflow:auto">';
      mk += '<h3 style="margin:0 0 14px;font-size:15px">'+(it?'✏️ 编辑字典项':'＋ 新建字典项')+'</h3>';
      mk += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">';
      mk += '<div><label style="font-size:12px;color:var(--sub)">字典编码 *</label><input id="dm_key" placeholder="如 model_tier" value="'+esc(it?it.dict_key:'')+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '<div><label style="font-size:12px;color:var(--sub)">字典名称 *</label><input id="dm_name" placeholder="如 模型能力等级" value="'+esc(it?it.dict_name:'')+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '<div><label style="font-size:12px;color:var(--sub)">选项值 *</label><input id="dm_code" placeholder="如 pro" value="'+esc(it?it.code:'')+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '<div><label style="font-size:12px;color:var(--sub)">显示名 *</label><input id="dm_label" placeholder="如 优秀" value="'+esc(it?it.label:'')+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '<div><label style="font-size:12px;color:var(--sub)">排序（越小越前）</label><input id="dm_sort" type="number" value="'+(it?it.sort:0)+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '<div><label style="font-size:12px;color:var(--sub)">说明</label><input id="dm_remark" placeholder="用途说明" value="'+esc(it?it.remark:'')+'" style="width:100%;padding:7px;border:1px solid var(--line,var(--line-2));border-radius:8px;margin-top:4px"></div>';
      mk += '</div>';
      mk += '<div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end"><button onclick="document.getElementById(\'dict-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line,var(--line-2));border-radius:8px;background:none;cursor:pointer">取消</button>';
      mk += '<button onclick="saveDict('+(it?it.id:0)+')" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend', mk);
    }
    function saveDict(id){
      var d = {action:id?'update':'add', id:id, dict_key:document.getElementById('dm_key').value.trim(), dict_name:document.getElementById('dm_name').value.trim(), code:document.getElementById('dm_code').value.trim(), label:document.getElementById('dm_label').value.trim(), sort:parseInt(document.getElementById('dm_sort').value||0), remark:document.getElementById('dm_remark').value.trim()};
      if(!d.dict_key||!d.code||!d.label){toast('字典编码/选项值/显示名必填');return;}
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('dict-modal')&&document.getElementById('dict-modal').remove();loadDicts();}
        else toast(j.error||'保存失败');
      });
    }

    function openC2aModal(id){
      var s=id?c2aSessions.filter(function(x){return x.id===id;})[0]:null;
      document.getElementById('c2a-modal').style.display='block';
      document.getElementById('mm_title2').textContent=s?'✏️ 编辑会话':'＋ 添加账号会话';
      document.getElementById('c2a_name').value=s?s.name:'';
      document.getElementById('c2a_port').value=s?s.port||8791:'8791';
      document.getElementById('c2a_token').value=s?s.token:'';
      document.getElementById('c2a_cookies').value=s?s.cookies:'';
      window._c2aId=s?s.id:0;
    }
    function closeC2aModal(){document.getElementById('c2a-modal').style.display='none';}
    function saveC2a(){
      var d={action:window._c2aId?'update':'add',id:window._c2aId,name:document.getElementById('c2a_name').value.trim(),
        port:parseInt(document.getElementById('c2a_port').value||'8791'),token:document.getElementById('c2a_token').value.trim(),
        cookies:document.getElementById('c2a_cookies').value.trim()};
      fetch('/api/chat2api',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){closeC2aModal();loadC2a();}else{toast(j.error||'失败');}
      });
    }
    function testC2a(id){fetch('/api/chat2api',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'test',id:id})}).then(function(r){return r.json();}).then(function(j){toast(j.ok?'✅ 会话有效':'❌ '+(j.detail||'无效'));loadC2a();});}
    function toggleC2a(id){fetch('/api/chat2api',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle',id:id})}).then(function(r){return r.json();}).then(function(){loadC2a();});}
    function delC2a(id){if(confirm('删除该会话？')){fetch('/api/chat2api',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete',id:id})}).then(function(r){return r.json();}).then(function(){loadC2a();});}}
    function editC2a(id){openC2aModal(id);}
    function toggleCfg(key){var el=document.getElementById('tg_'+key),v=!el.classList.contains('on');el.classList.toggle('on',v);saveCfg(key,v);}
    function saveCfg(key,val){
      if(val===undefined){var el=document.getElementById('v_'+key);if(!el)return;val=el.value;}
      var ok=document.getElementById('ok_'+key);if(ok)ok.textContent='...';
      fetch('/api/sysconfig',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'key='+encodeURIComponent(key)+'&value='+encodeURIComponent(String(val))}).then(function(r){return r.json();}).then(function(j){
        if(ok)ok.textContent=j.ok?'✓':'✗';setTimeout(function(){if(ok)ok.textContent='';},2000);
      });
    }
    function enumModels(key){
      var baseKey=key.replace('_model','_base_url'),baseEl=document.getElementById('v_'+baseKey);
      var baseUrl=(baseEl?baseEl.value:'').replace(/\/+$/,'');
      if(!baseUrl){toast('请先填写 API 地址');return;}
      var sel=document.getElementById('v_'+key);sel.innerHTML='<option>枚举中...</option>';
      fetch(baseUrl+'/models',{headers:{'Authorization':'Bearer '+(document.getElementById('v_'+key.replace('_model','_api_key'))||{value:'ollama'}).value}}).then(function(r){return r.json();}).then(function(j){
        var models=(j.data||j.models||j||[]).map(function(m){return typeof m==='string'?m:m.id||m.name||'';}).filter(function(x){return !!x;});
        if(!models.length){models=['(未找到)'];}
        sel.innerHTML=models.map(function(m){return '<option>'+esc(String(m))+'</option>';}).join('');
      }).catch(function(){sel.innerHTML='<option>(枚举失败)</option>';});
    }
    function testConn(){
      /* 2026-08-18 清扫：测试连接改走现行 ai_engine_* 配置（旧 ai_llm_* 为历史遗留，测了是假绿灯） */
      var baseUrl=(document.getElementById('v_ai_engine_base_url')?document.getElementById('v_ai_engine_base_url').value:'').replace(/\/+$/,'');
      var apiKey=(document.getElementById('v_ai_engine_api_key')?document.getElementById('v_ai_engine_api_key').value:'');
      if(!baseUrl){toast('请先填写 API 地址');return;}
      var ok=document.getElementById('ok_test');ok.textContent='测试中...';
      fetch(baseUrl+'/chat/completions',{method:'POST',headers:{'Content-Type':'application/json','Authorization':'Bearer '+apiKey},body:JSON.stringify({model:'test',messages:[{role:'user',content:'hi'}],max_tokens:5})}).then(function(r){return r.ok?r.json():Promise.reject(r.status);}).then(function(j){ok.textContent='✅ 连通';}).catch(function(e){ok.textContent='✗ 失败 ('+e+')';});
      setTimeout(function(){ok.textContent='';},5000);
    }
    var APP_QUERY = <?= json_encode(isset($_GET['app']) ? '?app=' . preg_replace('/[^a-z]/', '', (string) $_GET['app']) : '', JSON_UNESCAPED_UNICODE) ?>;
    fetch('/api/sysconfig').then(function(r){return r.json();}).then(function(j){var aiG=(j.groups||[]).filter(function(g){return g.title.indexOf('AI')>=0;})[0];if(aiG){(aiG.items||[]).forEach(function(it){if(it.key==='ai_config_mode')configMode=it.value||'manual';});}});
    fetch('/api/sysconfig' + APP_QUERY).then(function(r){return r.json();}).then(function(j){
      allGroups=j.groups||[];
      /* 🧱 报表开发 / 表单流程 / 实体中心：标准 APP 模板（左清单 + 右页签） */
      if(APP_QUERY.indexOf('app=report')>=0){
        loadReports(); renderRbSide();
      } else if(APP_QUERY.indexOf('app=form')>=0){
        loadForms(); loadFlows(); renderBmSide();
      } else if(APP_QUERY.indexOf('app=entity')>=0){
        loadEntities(); loadEntityDicts();
      } else if(APP_QUERY.indexOf('app=apps')>=0){
        loadApps();
      } else {
        document.getElementById('nav-list').innerHTML=allGroups.map(function(g,i){
          var icon=(g.title||'').match(/^(\S)/); icon=icon?icon[1]:'⚙️';
          var name=(g.title||'').replace(/^\S+\s*/,'');
          return '<div class="n'+(i===0?' active':'')+'" data-cfg="'+esc((name+(g.items||[]).map(function(x){return x.key+' '+x.label;}).join(' ')).toLowerCase())+'" onclick="renderMain('+i+')"><span class="ni">'+icon+'</span><span style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(name)+'</span><span class="badge">'+esc(g.items.length)+'</span></div>';
        }).join('');
        /* 🆕 配置全局搜索：纯前端过滤左侧分组 + 自动定位（2026-08-16） */
        /* 🛡 防浏览器自动填充污染（2026-09-23 掘其用）：`#cfg-kw` 会被浏览器按启发式填入已保存账号（实测被填 "admin"）
   ⇒ 过滤命不中任何配置 ⇒ 整个配置中心塌成只剩品牌组、显示「未找到配置：admin」。三层防御：①autocomplete=off
   ②type=search+readonly 直到首次聚焦 ③本处渲染层防御：用户从未手动输入（无 data-dirty）时忽略该框的值。 */
window.cfgKwDirty=function(){ var k=document.getElementById('cfg-kw'); return !!(k && k.dataset && k.dataset.dirty); };
window.cfgFilter=function(){
  var k=document.getElementById('cfg-kw');
  if(k && !k.dataset.dirty && k.value){ k.value=''; }
  var kw=(k ? k.value : '').toLowerCase().trim();
var hit=0, firstHit=-1;
          document.querySelectorAll('#nav-list .n').forEach(function(n,i){
            var show=!kw||(n.getAttribute('data-cfg')||'').indexOf(kw)>=0;
            n.style.display=show?'':'none';
            if(show){ hit++; if(firstHit<0) firstHit=i; }
          });
          if(kw && hit===0){ toast('未找到配置：'+kw); return; }
          if(kw && firstHit>=0 && !document.querySelectorAll('#nav-list .n')[firstHit].classList.contains('active')){
            renderMain(firstHit);
          }
        };
        if(allGroups.length)renderMain(0);
      }
      loadCfStrip();
      loadC2a();
      loadAgents();
      loadPool();
    });
    /* 🧱 标准 APP 模板辅助：页签切换 + 左清单检索 */
    function appfTab(i){
      document.querySelectorAll('.appf-tab').forEach(function(t){t.classList.toggle('on',parseInt(t.dataset.i,10)===i);});
      document.querySelectorAll('.appf-sec').forEach(function(s){s.classList.toggle('on',parseInt(s.dataset.i,10)===i);});
    }
    function appfFilter(pfx){
      var kw=(document.getElementById(pfx+'-kw').value||'').toLowerCase();
      var dom=window['__'+pfx+'Dom']||'';
      document.querySelectorAll('#'+pfx+'-list .as-item').forEach(function(it){
        var okK=!kw||(it.dataset.kw||'').indexOf(kw)>=0;
        var d=it.dataset.dom||'';
        var okD=dom===''||(dom==='__none'?(d===''):(d===dom));
        it.style.display=(okK&&okD)?'':'none';
      });
    }
    /* 报表左清单 8 域过滤 */
    function rbDomPick(el){
      window.__rbDom=el.dataset.d;
      document.querySelectorAll('#rbd-bar .rbd').forEach(function(b){b.classList.toggle('on',b===el);});
      appfFilter('rb');
    }
    /* 报表左清单 */
    function renderRbSide(){
      var box=document.getElementById('rb-list'); if(!box) return;
      /* 域过滤条（插在清单前，只建一次） */
      var bar=document.getElementById('rbd-bar');
      if(!bar){
        bar=document.createElement('div');
        bar.id='rbd-bar';
        bar.style.cssText='display:flex;gap:4px;flex-wrap:wrap;padding:6px 8px;border-bottom:1px solid var(--line);background:var(--bg-warm);position:sticky;top:0;z-index:2';
        box.parentNode.insertBefore(bar,box);
      }
      var domCnt={};repList.forEach(function(rp){domCnt[rp.domain||'']=(domCnt[rp.domain||'']||0)+1;});
      var h='<span class="rbd on" data-d="" onclick="rbDomPick(this)" style="padding:2px 9px;border-radius:12px;font-size:11px;cursor:pointer;background:var(--success);color:var(--white);white-space:nowrap">全部 '+repList.length+'</span>';
      window.RP_DOMAINS.forEach(function(dm){
        var n=domCnt[dm]||0; if(!n)return;
        h+='<span class="rbd" data-d="'+esc(dm)+'" onclick="rbDomPick(this)" style="padding:2px 9px;border-radius:12px;font-size:11px;cursor:pointer;border:1px solid var(--line);background:var(--white);color:var(--sub);white-space:nowrap">'+esc(dm)+' '+n+'</span>';
      });
      if(domCnt['']){ h+='<span class="rbd" data-d="__none" onclick="rbDomPick(this)" style="padding:2px 9px;border-radius:12px;font-size:11px;cursor:pointer;border:1px solid var(--line);background:var(--white);color:var(--warm-gray);white-space:nowrap">未分类 '+domCnt['']+'</span>'; }
      bar.innerHTML=h;
      document.getElementById('rb-count').textContent=repList.length+' 个';
      box.innerHTML=repList.map(function(rp){
        var kw=(rp.name+' '+(rp.entity||'')).toLowerCase();
        return '<div class="as-item" data-kw="'+esc(kw)+'" data-dom="'+esc(rp.domain||'')+'" onclick="openReportModal('+rp.id+')">'+
          '<div class="ai-t">📊 '+esc(rp.name)+'</div>'+
          '<div class="ai-s">'+esc(rp.domain||'未分类')+' · '+esc(rp.entity||rp.source_type||'')+'</div></div>';
      }).join('')||'<div class="empty">暂无报表 — 点「＋ 新增」</div>';
      if(window.__rbDom)appfFilter('rb');
    }
    /* ═══════ 🗃️ 实体中心（实体/字段/子表/字典） ═══════ */
    var entityDefs=[], curEntity=null;
    function loadEntities(){
      fetch('/api/entities').then(function(r){return r.json();}).then(function(j){
        entityDefs=j.entities||[];
        renderEntitySide();
        if(entityDefs.length&&!curEntity){openEntity(0);}
      });
    }
    function loadEntityDicts(){
      fetch('/api/dicts').then(function(r){return r.json();}).then(function(j){
        var box=document.getElementById('entity-dicts'); if(!box) return;
        var groups={};
        (j.dicts||j.dict_meta||[]).forEach(function(d){ (groups[d.dict_key]=groups[d.dict_key]||[]).push(d); });
        var h='<div style="padding:14px;display:flex;flex-wrap:wrap;gap:10px">';
        Object.keys(groups).forEach(function(k){
          h+='<div style="border:1px solid var(--line);border-radius:10px;padding:10px;min-width:200px;background:var(--white)"><div style="font-size:12px;font-weight:500;color:var(--brand)">📖 '+esc(k)+'</div><div style="font-size:10.5px;color:var(--sub);margin:3px 0 6px">'+groups[k].length+' 项</div>'
            + groups[k].map(function(d){ return '<div style="font-size:11px;padding:2px 0;border-bottom:1px dashed #F0EFEC"><b>'+esc(d.code||'')+'</b> <span style="color:var(--sub)">'+esc(d.label||'')+'</span></div>'; }).join('')
            + '</div>';
        });
        h+='</div>';
        box.innerHTML=h;
      }).catch(function(){ var box=document.getElementById('entity-dicts'); if(box) box.innerHTML='<div class="empty">字典加载失败</div>'; });
    }
    function renderEntitySide(){
      var box=document.getElementById('bm-list'); if(!box) return;
      if(!entityDefs.length){ box.innerHTML='<div class="empty">暂无实体 · 点「＋ 新增实体」</div>'; document.getElementById('bm-count').textContent='0'; return; }
      box.innerHTML=entityDefs.map(function(e){
        return '<div class="as-item'+(curEntity&&curEntity.entity===e.entity?' on':'')+'" data-kw="'+esc((e.entity+' '+e.name+' '+e.desc).toLowerCase())+'" onclick="openEntity('+esc(JSON.stringify(e.entity))+')">'
          + '<div class="ai-t" style="font-size:12.5px;font-weight:500">'+esc(e.icon||'🗃️')+' '+esc(e.name)+' <span style="color:var(--warm-gray);font-weight:400">('+esc(e.entity)+')</span></div>'
          + '<div class="ai-s">'+esc(e.desc||'')+'</div>'
          + '<div class="ai-s" style="font-size:10.5px;color:var(--brand2)">'+e.fields+' 字段'+(e.subs.length?' · '+e.subs.length+' 子表':'')+'</div>'
          + '</div>';
      }).join('');
      document.getElementById('bm-count').textContent=entityDefs.length;
      if(window.__bmDom)appfFilter('bm');
    }
    function openEntity(eid){
      if(typeof eid==='string'){ try{ eid=JSON.parse(eid); }catch(x){} }
      curEntity=entityDefs.filter(function(e){return e.entity===eid;})[0]||{entity:eid,name:eid,desc:'',subs:[]};
      document.querySelectorAll('#bm-list .as-item').forEach(function(it){it.classList.toggle('on',it.dataset&&(it.getAttribute('onclick')||'').indexOf(eid)>=0);});
      fetch('/api/entities?entity='+encodeURIComponent(eid)).then(function(r){return r.json();}).then(function(j){
        var d=j.detail||{};
        renderEntityFields(d);
      });
    }
    function renderEntityFields(d){
      var box=document.getElementById('entity-fields'); if(!box) return;
      var h='<div style="padding:14px">'
        + '<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px"><b style="font-size:14px">'+esc(d.icon||'🗃️')+' '+esc(d.name||d.entity)+'</b><span style="color:var(--sub);font-size:12px">'+esc(d.entity)+'</span><span style="flex:1"></span>'
        + '<button class="as-a" onclick="openEntityField(0)">＋ 添加字段</button></div>'
        + (d.desc?'<div style="font-size:11px;color:var(--sub);margin-bottom:10px">用途：'+esc(d.desc)+'</div>':'')
        + '<table style="width:100%;border-collapse:collapse;font-size:12px"><tr style="background:#F8F8F6;color:var(--gray-4)">'
        + '<th style="padding:6px 8px;border:1px solid var(--line-2);text-align:left">字段</th><th style="padding:6px 8px;border:1px solid var(--line-2);text-align:left">中文名</th><th style="padding:6px 8px;border:1px solid var(--line-2)">类型</th><th style="padding:6px 8px;border:1px solid var(--line-2)">长度</th><th style="padding:6px 8px;border:1px solid var(--line-2)">唯一</th><th style="padding:6px 8px;border:1px solid var(--line-2)">编码</th><th style="padding:6px 8px;border:1px solid var(--line-2)">字典</th><th style="padding:6px 8px;border:1px solid var(--line-2)">操作</th></tr>';
        (d.fields||[]).forEach(function(f){
          h+='<tr><td style="padding:5px 8px;border:1px solid var(--line-2);font-family:monospace">'+esc(f.field)+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2)">'+esc(f.label||'')+'<div style="font-size:10px;color:var(--sub)">'+esc(f.fd_desc||'')+'</div></td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center">'+esc(f.ftype||'text')+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center">'+(f.f_len||'—')+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center">'+(f.is_unique?'🔒':'')+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center">'+(f.is_code?'📇':'')+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center">'+esc(f.dict_key||'')+'</td>'
            + '<td style="padding:5px 8px;border:1px solid var(--line-2);text-align:center"><a href="javascript:void(0)" onclick="openEntityField('+f.id+')" style="color:var(--brand2)">编辑</a> <a href="javascript:void(0)" onclick="delEntityField('+f.id+')" style="color:var(--red-2)">删</a></td></tr>';
        });
        h+='</table>';
        if((d.subs||[]).length){
          h+='<div style="margin-top:14px;font-size:12px;font-weight:500">🧩 子表实体</div>';
          (d.subs||[]).forEach(function(s){
            h+='<div style="margin-top:6px;border:1px solid #E0E0DC;border-radius:8px;padding:8px;background:#FBFBF9"><b style="font-size:12px">'+esc(s.entity)+'</b><span style="font-size:11px;color:var(--sub)"> · '+s.fields.length+' 字段</span>'
              + '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">'+s.fields.map(function(f){return esc(f.field);}).join('、')+'</div></div>';
          });
        }
        h+='</div>';
      box.innerHTML=h;
    }
    function openEntityField(id){
      var f=null;
      if(id&&curEntity){ fetch('/api/entities?entity='+encodeURIComponent(curEntity.entity)).then(function(r){return r.json();}).then(function(j){ var d=j.detail||{}; var ff=(d.fields||[]).filter(function(x){return x.id==id;})[0]; showEntityFieldModal(ff||{}); }); }
      else showEntityFieldModal({});
    }
    function showEntityFieldModal(f){
      var t=f.field||'';
      var mk='<div id="ef-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:460px">'
        + '<h3 style="margin:0 0 12px;font-size:14px">📦 '+(f.field?'编辑字段':'添加字段')+' · '+esc(curEntity?curEntity.entity:'')+'</h3>'
        + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">'
        + '<div><label style="font-size:11px;color:var(--sub)">字段名 *（英文）</label><input id="ef_field" value="'+esc(t)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">中文名</label><input id="ef_label" value="'+esc(f.label||'')+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">类型</label><select id="ef_type" onchange="efTypePick(this.value)" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px">'
        + ['text:文本','number:数字','date:日期','dict:字典(枚举)','file:文件','bool:布尔'].map(function(o){var p=o.split(':');return '<option value="'+p[0]+'"'+(f.ftype===p[0]?' selected':'')+'>'+p[1]+'</option>';}).join('')+'</select></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">长度（0=不限）</label><input id="ef_len" type="number" min="0" value="'+(f.f_len||0)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">字段描述（用途）</label><input id="ef_desc" value="'+esc(f.fd_desc||'')+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">数据字典（枚举选项集）</label><span style="display:flex;gap:6px;align-items:center">'
        + '<select id="ef_dict" style="flex:1;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"><option value="">（无 · 不绑定字典）</option></select>'
        + '<button type="button" onclick="newEntityDict()" style="margin-top:3px;padding:6px 10px;border:1px solid var(--brand2);border-radius:6px;background:var(--brand2-soft);color:var(--brand2);cursor:pointer;font-size:11px;white-space:nowrap">＋ 新建字典</button></span></div>'
        + '</div>'
        + '<div style="display:flex;gap:14px;margin-top:10px;font-size:12px"><label><input type="checkbox" id="ef_uniq"'+(f.is_unique?' checked':'')+'> 🔒 唯一</label><label><input type="checkbox" id="ef_code"'+(f.is_code?' checked':'')+'> 📇 编码字段</label><label><input type="checkbox" id="ef_req"'+(f.required?' checked':'')+'> 必填</label></div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px"><button onclick="document.getElementById(\'ef-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
        + '<button onclick="saveEntityField('+(f.id||0)+')" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 保存字段</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      /* 字典下拉：通用字典全量 + 本实体私用字典 */
      fetch('/api/dicts').then(function(r){return r.json();}).then(function(j){
        var keys={};
        (j.groups||[]).forEach(function(g){
          var owner=(g.items&&g.items[0]&&g.items[0].owner_entity)||'';
          var scope=(g.items&&g.items[0]&&g.items[0].scope)||'global';
          if(scope==='global'||owner===curEntity.entity){ keys[g.dict_key]={name:g.dict_name||g.dict_key,scope:scope}; }
        });
        var sel=document.getElementById('ef_dict'); if(!sel) return;
        sel.innerHTML='<option value="">（无 · 不绑定字典）</option>'
          + Object.keys(keys).map(function(k){ return '<option value="'+esc(k)+'"'+(f.dict_key===k?' selected':'')+'>'+esc(keys[k].name)+'（'+esc(k)+(''+(keys[k].scope==='private'?' · 私用':' · 通用'))+'）</option>'; }).join('');
        efTypePick(document.getElementById('ef_type').value);
      });
    }
    /* 字段类型切换：dict 显示字典选择区 */
    function efTypePick(t){
      var dictRow=document.querySelector('#ef-modal [style*="数据字典"]');
      if(dictRow) dictRow.style.display=(t==='dict')?'':'none';
    }
    /* 内联新建字典（通用/私用） */
    function newEntityDict(){
      var mk='<div id="nd-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:400px">'
        + '<h3 style="margin:0 0 12px;font-size:14px">🆕 新建字典（枚举选项集）</h3>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">字典键 *（英文小写，如 supplier_type）</label><input id="nd_key" placeholder="supplier_type" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">字典名 *</label><input id="nd_name" placeholder="供应商类型" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;margin-top:3px;font-size:12px"></div>'
        + '<div style="margin-bottom:8px;font-size:12px"><label style="font-weight:500;display:block;margin-bottom:4px">作用域</label>'
        + '<label style="margin-right:16px"><input type="radio" name="nd_scope" value="global" checked> 🌍 通用（全局共享，任何实体可用）</label>'
        + '<label><input type="radio" name="nd_scope" value="private"> 🔒 私用（仅 '+esc(curEntity.entity)+' 可用）</label></div>'
        + '<div style="font-size:10.5px;color:var(--sub)">条目（选项值）创建后到「数据字典」页签/字典中心补充</div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button onclick="document.getElementById(\'nd-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
        + '<button onclick="saveNewDict()" style="padding:6px 16px;background:var(--brand2);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 创建字典</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveNewDict(){
      var key=document.getElementById('nd_key').value.trim();
      var name=document.getElementById('nd_name').value.trim();
      if(!/^[a-z][a-z0-9_]*$/.test(key)||!name){toast('字典键(英文小写)/字典名必填');return;}
      var scope=document.querySelector('input[name="nd_scope"]:checked').value;
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'new_key',dict_key:key,dict_name:name,scope:scope,owner_entity:scope==='private'?curEntity.entity:''})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){
          /* 原地无缝切换：顺手添加第一条选项（极致体验一条龙） */
          document.getElementById('nd-modal')&&document.getElementById('nd-modal').remove();
          showDictItems(key, name, scope);
        } else toast(j.error||'创建失败');
      });
    }
    /* 🆕 新建字典 → 无缝添加选项（连加多条） */
    var ndScope='global', ndOwner='', ndScopeKey='', ndScopeName='';
    function showDictItems(key, name, scope){
      ndScope=scope; ndOwner=scope==='private'?curEntity.entity:''; ndScopeKey=key; ndScopeName=name;
      var scopeTxt=scope==='private'?'🔒 私用':'🌍 通用';
      var mk='<div id="nd-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:460px">'
        + '<h3 style="margin:0 0 4px;font-size:14px">🆕 '+esc(key)+' 已创建 <span style="font-size:11px;color:var(--sub)">'+scopeTxt+'</span></h3>'
        + '<div style="font-size:11px;color:var(--sub);margin-bottom:12px">顺手加选项（可连加多条 · Enter 快速添加 · 完成后自动绑定到字段）</div>'
        + '<div style="display:flex;gap:8px;margin-bottom:10px">'
        + '<input id="ndi_code" placeholder="选项值（如 fixed）" style="flex:1;padding:7px;border:1px solid var(--line-2);border-radius:7px;font-size:12px">'
        + '<input id="ndi_label" placeholder="显示名（如 固定供应商）" style="flex:1.4;padding:7px;border:1px solid var(--line-2);border-radius:7px;font-size:12px">'
        + '<button onclick="addDictItem()" style="padding:7px 14px;background:var(--brand2);color:var(--white);border:none;border-radius:7px;cursor:pointer;font-size:12px;white-space:nowrap">＋ 添加</button></div>'
        + '<div id="ndi-list" style="max-height:150px;overflow:auto;margin-bottom:10px"></div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'nd-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer;font-size:12px">跳过</button>'
        + '<button onclick="finishDictItems()" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer;font-size:12px">✅ 完成并绑定</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      document.getElementById('ndi_code').focus();
      document.getElementById('ndi_code').addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); addDictItem(); } });
      document.getElementById('ndi_label').addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); addDictItem(); } });
    }
    function addDictItem(){
      var code=document.getElementById('ndi_code').value.trim();
      var label=document.getElementById('ndi_label').value.trim();
      if(!code||!label){toast('选项值/显示名必填');return;}
      fetch('/api/dicts',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'add',dict_key:ndScopeKey,dict_name:ndScopeName,code:code,label:label,scope:ndScope,owner_entity:ndOwner})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){
          var list=document.getElementById('ndi-list');
          list.innerHTML+='<div style="font-size:12px;padding:4px 8px;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:6px;margin-bottom:4px"><b>'+esc(code)+'</b> · '+esc(label)+'</div>';
          document.getElementById('ndi_code').value=''; document.getElementById('ndi_label').value='';
          document.getElementById('ndi_code').focus();
        } else toast(j.error||'添加失败');
      });
    }
    function finishDictItems(){
      /* 回填字段弹窗字典下拉并选中 */
      var sel=document.getElementById('ef_dict');
      if(sel){
        var opt='<option value="'+esc(ndScopeKey)+'" selected>'+esc(ndScopeName)+'（'+esc(ndScopeKey)+(ndScope==='private'?' · 私用':' · 通用')+'）</option>';
        sel.insertAdjacentHTML('beforeend', opt);
        sel.value=ndScopeKey;
      }
      document.getElementById('nd-modal')&&document.getElementById('nd-modal').remove();
      toast('✅ 字典 '+ndScopeKey+' 已就绪并绑定');
    }
    function saveEntityField(id){
      var field=document.getElementById('ef_field').value.trim();
      if(!/^[a-zA-Z][a-zA-Z0-9_]*$/.test(field)){toast('字段名须为英文标识符');return;}
      var d={action:'save_field',entity:curEntity.entity,field:field,label:document.getElementById('ef_label').value.trim()||field,
        ftype:document.getElementById('ef_type').value,fd_desc:document.getElementById('ef_desc').value.trim(),f_len:parseInt(document.getElementById('ef_len').value)||0,
        dict_key:document.getElementById('ef_dict').value.trim(),is_unique:document.getElementById('ef_uniq').checked?1:0,is_code:document.getElementById('ef_code').checked?1:0,required:document.getElementById('ef_req').checked?1:0};
      fetch('/api/entities',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('ef-modal')&&document.getElementById('ef-modal').remove();openEntity(curEntity.entity);loadEntities();}
        else toast(j.error||'保存失败');
      });
    }
    function delEntityField(id){
      if(!confirm('确定删除该字段？'))return;
      fetch('/api/entities',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_field',entity:curEntity.entity,field:curEntity.fields&&curEntity.fields.filter(function(f){return f.id==id;})[0]&&curEntity.fields.filter(function(f){return f.id==id;})[0].field})}).then(function(r){return r.json();}).then(function(j){if(j.ok){openEntity(curEntity.entity);loadEntities();}});
    }
    function openEntityModal(id){
      var mk='<div id="em-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:440px">'
        + '<h3 style="margin:0 0 12px;font-size:14px">＋ 新增实体</h3>'
        + '<div style="display:flex;gap:10px;margin-bottom:8px"><div style="flex:1"><label style="font-size:11px;color:var(--sub)">实体名 *（英文小写，如 wd_invoice）</label><input id="em_entity" placeholder="wd_invoice" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div style="width:110px"><label style="font-size:11px;color:var(--sub)">图标</label><span style="display:flex;gap:5px;align-items:center"><input id="em_icon" value="🗃️" maxlength="8" style="flex:1;width:0;padding:7px 4px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:14px;text-align:center"><button type="button" onclick="openIconPicker(function(e){var i=document.getElementById(\'em_icon\'); if(i){i.value=e;}}, \'🗃️\')" style="margin-top:3px;padding:7px 8px;border:1px solid var(--brand2);border-radius:7px;background:var(--brand2-soft);color:var(--brand2);cursor:pointer;font-size:10px">🎨</button></span></div></div>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">中文名 *</label><input id="em_name" placeholder="采购发票" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">用途描述</label><textarea id="em_desc" rows="2" placeholder="这个实体是什么？用于什么业务？" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></textarea></div>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">子表实体（逗号分隔，如 wd_invoice_dt1）</label><input id="em_subs" placeholder="wd_invoice_dt1" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button onclick="document.getElementById(\'em-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
        + '<button onclick="saveEntity()" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 创建实体</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveEntity(){
      var entity=document.getElementById('em_entity').value.trim();
      var name=document.getElementById('em_name').value.trim();
      if(!/^[a-z][a-z0-9_]*$/.test(entity)||!name){toast('实体名(英文小写)/中文名必填');return;}
      var d={action:'save_entity',entity:entity,name:name,desc:document.getElementById('em_desc').value.trim(),
        icon:document.getElementById('em_icon')?document.getElementById('em_icon').value.trim()||'🗃️':'🗃️',
        subs:document.getElementById('em_subs').value.split(',').map(function(s){return s.trim();}).filter(Boolean)};
      fetch('/api/entities',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('em-modal')&&document.getElementById('em-modal').remove();loadEntities();}
        else toast(j.error||'创建失败');
      });
    }
    /* ═══════ 📦 应用中心（APP 管理） ═══════ */
    var appDefs2=[], curApp=null;
    function loadApps(){
      fetch('/api/apps-manage').then(function(r){return r.json();}).then(function(j){
        appDefs2=j.apps||[];
        renderAppSide();
      });
    }
    function renderAppSide(){
      var box=document.getElementById('bm-list'); if(!box) return;
      if(!appDefs2.length){ box.innerHTML='<div class="empty">暂无 APP · 点「＋ 新增 APP」</div>'; document.getElementById('bm-count').textContent='0'; return; }
      box.innerHTML=appDefs2.map(function(a){
        return '<div class="as-item'+(curApp&&curApp.code===a.code?' on':'')+'" data-kw="'+esc((a.code+' '+a.name+' '+a.intro+' '+a.domain).toLowerCase())+'" onclick="openApp(\''+a.code+'\')">'
          + '<div class="ai-t" style="font-size:12.5px;font-weight:500">'+esc(a.icon)+' '+esc(a.name)+' <span style="color:var(--warm-gray);font-weight:400">('+esc(a.code)+')</span></div>'
          + '<div class="ai-s">'+esc(a.intro||'')+'</div>'
          + '<div class="ai-s" style="font-size:10.5px;color:var(--brand2)">'+esc(a.domain)+' · '+esc(a.type)+' · '+a.tabs+' 页签'+(a.enabled?'':' · 已停用')+'</div>'
          + '</div>';
      }).join('');
      document.getElementById('bm-count').textContent=appDefs2.length;
      if(window.__bmDom)appfFilter('bm');
    }
    function openApp(code){
      curApp=appDefs2.filter(function(a){return a.code===code;})[0]||null;
      document.querySelectorAll('#bm-list .as-item').forEach(function(it){it.classList.toggle('on',(it.getAttribute('onclick')||'').indexOf(code)>=0);});
      renderAppList(); renderAppTabs();
    }
    function renderAppList(){
      var box=document.getElementById('app-list'); if(!box) return;
      var rows=appDefs2.map(function(a){
        var t=({business:'业务',person:'人事',report:'报表',func:'推理',ontology:'本体',data:'数据'}[a.type]||a.type);
        return '<tr style="'+(a.enabled?'':'opacity:.55')+'"><td style="padding:8px 10px;border:1px solid var(--line-2)"><b>'+esc(a.icon)+' '+esc(a.name)+'</b><div style="font-size:10px;color:var(--sub);font-family:monospace">'+esc(a.code)+'</div></td>'
          + '<td style="padding:8px 10px;border:1px solid var(--line-2);text-align:center">'+t+'</td>'
          + '<td style="padding:8px 10px;border:1px solid var(--line-2);text-align:center">'+esc(a.domain)+'</td>'
          + '<td style="padding:8px 10px;border:1px solid var(--line-2);text-align:center">'+a.tabs+'</td>'
          + '<td style="padding:8px 10px;border:1px solid var(--line-2);text-align:center"><span style="font-size:10px;padding:2px 8px;border-radius:10px;background:'+(a.status==='published'?'var(--brand-soft);color:var(--brand)':'var(--gold-2);color:var(--amber)')+'">'+(a.status==='published'?'已发布':'草稿')+'</span>'+(a.enabled?'':' <span style="font-size:10px;padding:2px 8px;border-radius:10px;background:var(--red-soft-2);color:var(--red-2)">停用</span>')+'</td>'
          + '<td style="padding:8px 10px;border:1px solid var(--line-2);text-align:center"><a href="javascript:void(0)" onclick="openAppModal(\''+a.code+'\')" style="color:var(--brand2)">编辑</a> <a href="javascript:void(0)" onclick="toggleApp(\''+a.code+'\')" style="color:var(--amber)">'+(a.enabled?'停用':'启用')+'</a> <a href="javascript:void(0)" onclick="delApp(\''+a.code+'\')" style="color:var(--red-2)">删</a></td></tr>';
      }).join('');
      box.innerHTML='<div style="padding:14px"><div style="display:flex;align-items:center;margin-bottom:10px"><b style="font-size:14px">📦 APP 列表</b><span style="flex:1"></span><a href="/app-wizard.php" style="font-size:12px;color:var(--brand2)">🧭 APP 发布向导 →</a></div>'
        + '<table style="width:100%;border-collapse:collapse;font-size:12px"><tr style="background:#F8F8F6;color:var(--gray-4)"><th style="padding:6px 8px;border:1px solid var(--line-2);text-align:left">APP</th><th style="padding:6px 8px;border:1px solid var(--line-2)">类型</th><th style="padding:6px 8px;border:1px solid var(--line-2)">域</th><th style="padding:6px 8px;border:1px solid var(--line-2)">页签</th><th style="padding:6px 8px;border:1px solid var(--line-2)">状态</th><th style="padding:6px 8px;border:1px solid var(--line-2)">操作</th></tr>'
        + rows + '</table></div>';
    }
    function renderAppTabs(){
      var box=document.getElementById('app-tabs'); if(!box) return;
      if(!curApp){ box.innerHTML='<div class="empty">← 左侧选 APP</div>'; return; }
      var h='<div style="padding:14px"><div style="display:flex;align-items:center;margin-bottom:10px"><b style="font-size:14px">'+esc(curApp.icon)+' '+esc(curApp.name)+' · 页签管理</b><span style="flex:1"></span><button class="as-a" onclick="openTabModal(0)">＋ 添加页签</button></div>'
        + '<div style="font-size:11px;color:var(--sub);margin-bottom:10px">页签 = APP 内功能分区（单据/报表/智能/文档/看板），编码规则：APP 代号 + 功能拼音首字母 + 序号</div>'
        + '<div id="app-tabs-list"></div></div>';
      box.innerHTML=h;
      fetch('/api/appframe/apps?code='+encodeURIComponent(curApp.code)).then(function(r){return r.json();}).then(function(j){
        var tabs=(j.apps||[])[0]&&(j.apps)[0].tabs||[];
        var box2=document.getElementById('app-tabs-list');
        box2.innerHTML=tabs.length?tabs.map(function(t){
          return '<div style="display:flex;align-items:center;gap:8px;border:1px solid #E0E0DC;border-radius:8px;padding:8px 10px;margin-bottom:6px;background:var(--white)"><b style="font-size:12px">'+esc(t.tab_name||t.tab_code)+'</b><span style="font-size:10.5px;color:var(--sub);font-family:monospace">'+esc(t.tab_code)+'</span><span style="flex:1"></span>'
            + '<a href="javascript:void(0)" onclick="openTabModal(\''+esc(t.tab_code)+'\')" style="font-size:11px;color:var(--brand2)">改</a> <a href="javascript:void(0)" onclick="delTab(\''+esc(t.tab_code)+'\')" style="font-size:11px;color:var(--red-2)">删</a></div>';
        }).join(''):'<div class="empty">暂无页签 · 添加一个</div>';
      }).catch(function(){ var b=document.getElementById('app-tabs-list'); if(b)b.innerHTML='<div class="empty">页签加载失败</div>'; });
    }
    function openAppModal(code){
      var a=null; appDefs2.forEach(function(x){if(x.code===code)a=x;});
      var mk='<div id="app-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:480px">'
        + '<h3 style="margin:0 0 12px;font-size:14px">📦 '+(a?'编辑 APP':'新增 APP')+'</h3>'
        + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">'
        + '<div><label style="font-size:11px;color:var(--sub)">代号 *（2-4 位大写，如 PO01）</label><input id="ap_code" value="'+esc(a?a.code:'')+'" maxlength="4" style="text-transform:uppercase;width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">名称 *</label><input id="ap_name" value="'+esc(a?a.name:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">图标</label><span style="display:flex;gap:6px;align-items:center"><input id="ap_icon" value="'+esc(a?a.icon:'📦')+'" maxlength="8" style="flex:1;width:0;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px;text-align:center"><button type="button" onclick="openIconPicker(function(e){var i=document.getElementById(\'ap_icon\'); if(i){i.value=e; i.focus();}}, document.getElementById(\'ap_icon\')?document.getElementById(\'ap_icon\').value:\'\')" style="margin-top:3px;padding:7px 10px;border:1px solid var(--brand2);border-radius:7px;background:var(--brand2-soft);color:var(--brand2);cursor:pointer;font-size:11px;white-space:nowrap">🎨 选图标</button></span></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">类型</label><select id="ap_type" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'
        + ['business:业务','person:人事','report:报表','func:智能推理','ontology:本体','data:数据'].map(function(o){var p=o.split(':');return '<option value="'+p[0]+'"'+(a&&a.type===p[0]?' selected':'')+'>'+p[1]+'</option>';}).join('')+'</select></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">业务域</label><select id="ap_domain" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px">'
        + ['研发','销售','采购','仓储','生产','质量','财务','人力','系统','通用','大脑'].map(function(d){return '<option'+(a&&a.domain===d?' selected':'')+'>'+d+'</option>';}).join('')+'</select></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">状态</label><select id="ap_status" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"><option value="published"'+(a&&a.status==='published'?' selected':'')+'>已发布</option><option value="draft"'+(a&&a.status==='draft'?' selected':'')+'>草稿</option></select></div>'
        + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">简介</label><input id="ap_intro" value="'+esc(a?a.intro:'')+'" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div style="grid-column:1/3"><label style="font-size:11px;color:var(--sub)">数据实体（可选）</label><input id="ap_entity" value="'+esc(a?a.entity:'')+'" placeholder="如 po_order" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '</div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px"><button onclick="document.getElementById(\'app-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
        + '<button onclick="saveApp()" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
    }
    function saveApp(){
      var code=document.getElementById('ap_code').value.trim().toUpperCase();
      var name=document.getElementById('ap_name').value.trim();
      if(!/^[A-Z][A-Z0-9]{1,3}$/.test(code)||!name){toast('代号(2-4位大写)/名称必填');return;}
      fetch('/api/apps-manage',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_app',code:code,name:name,icon:document.getElementById('ap_icon').value.trim()||'📦',type:document.getElementById('ap_type').value,domain:document.getElementById('ap_domain').value,status:document.getElementById('ap_status').value,intro:document.getElementById('ap_intro').value.trim(),entity:document.getElementById('ap_entity').value.trim()})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('app-modal')&&document.getElementById('app-modal').remove();loadApps();toast('✅ APP 已保存');}
        else toast(j.error||'保存失败');
      });
    }
    function toggleApp(code){ fetch('/api/apps-manage',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle_app',code:code})}).then(function(r){return r.json();}).then(function(j){if(j.ok)loadApps();}); }
    function delApp(code){ if(!confirm('删除 APP '+code+' 及其全部页签？'))return; fetch('/api/apps-manage',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_app',code:code})}).then(function(r){return r.json();}).then(function(j){if(j.ok){curApp=null;loadApps();}}); }
    function openTabModal(tabCode){
      if(!curApp)return;
      var mk='<div id="tab-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:20px;width:420px">'
        + '<h3 style="margin:0 0 12px;font-size:14px">🧩 '+(tabCode?'编辑页签':'添加页签')+' · '+esc(curApp.code)+'</h3>'
        + '<div style="margin-bottom:8px"><label style="font-size:11px;color:var(--sub)">页签代号 *（APP 代号+拼音首字母+序号，如 '+esc(curApp.code)+'01）</label><input id="tb_code" value="'+esc(tabCode||'')+'" maxlength="4" style="text-transform:uppercase;width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div><label style="font-size:11px;color:var(--sub)">页签名称 *</label><input id="tb_name" style="width:100%;padding:7px;border:1px solid var(--line-2);border-radius:7px;margin-top:3px;font-size:12px"></div>'
        + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px"><button onclick="document.getElementById(\'tab-modal\').remove()" style="padding:6px 16px;border:1px solid var(--line-2);border-radius:7px;background:none;cursor:pointer">取消</button>'
        + '<button onclick="saveTab()" style="padding:6px 16px;background:var(--success);color:var(--white);border:none;border-radius:7px;cursor:pointer">💾 保存</button></div></div></div>';
      document.body.insertAdjacentHTML('beforeend',mk);
      if(tabCode){
        fetch('/api/appframe/apps?code='+encodeURIComponent(curApp.code)).then(function(r){return r.json();}).then(function(j){
          var tabs=((j.apps||[])[0]&&(j.apps)[0].tabs)||[];
          var t=tabs.filter(function(x){return x.tab_code===tabCode;})[0];
          if(t&&document.getElementById('tb_name'))document.getElementById('tb_name').value=t.tab_name||'';
        });
      }
    }
    function saveTab(){
      var code=document.getElementById('tb_code').value.trim().toUpperCase();
      var name=document.getElementById('tb_name').value.trim();
      if(!/^[A-Z][A-Z0-9]{2,3}$/.test(code)||!name){toast('页签代号/名称必填');return;}
      fetch('/api/apps-manage',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_tab',code:curApp.code,tab_code:code,tab_name:name})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){document.getElementById('tab-modal')&&document.getElementById('tab-modal').remove();renderAppTabs();}
        else toast(j.error||'保存失败');
      });
    }
    function delTab(tabCode){ if(!confirm('删除页签 '+tabCode+'？'))return; fetch('/api/apps-manage',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'delete_tab',code:curApp.code,tab_code:tabCode})}).then(function(r){return r.json();}).then(function(j){if(j.ok)renderAppTabs();}); }
    /* 表单左清单 */
    function renderBmSide(){
      var box=document.getElementById('bm-list'); if(!box) return;
      document.getElementById('bm-count').textContent=formDefs.length+' 个';
      box.innerHTML=formDefs.map(function(fm){
        var kw=(fm.name+' '+(fm.code||'')+' '+(fm.entity||'')).toLowerCase();
        return '<div class="as-item" data-kw="'+esc(kw)+'" onclick="openFormModal('+fm.id+')">'+
          '<div class="ai-t">📝 '+esc(fm.name)+'</div>'+
          '<div class="ai-s">'+esc(fm.code||'')+' · '+esc(fm.entity||'')+'</div></div>';
      }).join('')||'<div class="empty">暂无表单 — 点「＋ 新增」</div>';
    }
    /* 品牌 Logo 上传 */
    function uploadLogo(){
      var f=document.getElementById('brand-logo-file');
      if(!f||!f.files||!f.files[0]){toast('请先选择 Logo 文件',1);return;}
      var fd=new FormData();fd.append('file',f.files[0]);
      fetch('/api/upload/logo',{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){
          document.getElementById('v_brand_logo').value=j.url;
          document.getElementById('brand-logo-prev').src=j.url;
          document.getElementById('ok_brand_logo').textContent='✓';
          toast('Logo 已上传');setTimeout(function(){document.getElementById('ok_brand_logo').textContent='';},2500);
        }else toast(j.error||'上传失败',1);
      }).catch(function(){toast('上传失败',1);});
    }
    /* 企业微信机器人测试 */
    function testWecom(){
      var wh=(document.getElementById('v_wecom_bot_webhook')||{}).value||'';
      var sec=(document.getElementById('v_wecom_bot_secret')||{}).value||'';
      if(!wh){toast('请先填写 Webhook 地址',1);return;}
      fetch('/api/messaging/test-wecom',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({webhook:wh,secret:sec})})
        .then(function(r){return r.json();}).then(function(j){
          document.getElementById('ok_wecom_test').textContent=j.ok?'✓':(j.error||'✗');
          if(j.ok)toast('✅ 企业微信推送成功');else toast('推送失败：'+(j.error||''),1);
          setTimeout(function(){document.getElementById('ok_wecom_test').textContent='';},3000);
        }).catch(function(){toast('测试请求失败',1);});
    }
    /* SMTP 测试 */
    function testSmtp(){
      var d={host:(document.getElementById('v_smtp_host')||{}).value||'',port:(document.getElementById('v_smtp_port')||{}).value||'465',
        secure:(document.getElementById('v_smtp_secure')||{}).value||'ssl',user:(document.getElementById('v_smtp_user')||{}).value||'',
        pass:(document.getElementById('v_smtp_password')||{}).value||'',from:(document.getElementById('v_smtp_from')||{}).value||'',name:(document.getElementById('v_smtp_from_name')||{}).value||''};
      if(!d.host||!d.user){toast('请先填写 SMTP 主机和账号',1);return;}
      fetch('/api/messaging/test-smtp',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)})
        .then(function(r){return r.json();}).then(function(j){
          document.getElementById('ok_smtp_test').textContent=j.ok?'✓':(j.error||'✗');
          if(j.ok)toast('✅ 测试邮件已发送');else toast('发送失败：'+(j.error||''),1);
          setTimeout(function(){document.getElementById('ok_smtp_test').textContent='';},3000);
        }).catch(function(){toast('测试请求失败',1);});
    }
    /* 加密自测 */
    function testEncrypt(){
      var k=(document.getElementById('v_sensitive_encrypt_key')||{}).value||'';
      if(!k){toast('请先填写加密密钥',1);return;}
      fetch('/api/messaging/test-encrypt',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({key:k})})
        .then(function(r){return r.json();}).then(function(j){
          document.getElementById('ok_encrypt_test').textContent=j.ok?'✓':(j.error||'✗');
          if(j.ok)toast('✅ 加解密正常');else toast('加密自测失败',1);
          setTimeout(function(){document.getElementById('ok_encrypt_test').textContent='';},3000);
        }).catch(function(){toast('测试请求失败',1);});
    }
    /* 状态带：加载配置体征 */
    function loadCfStrip(){
      if(!document.getElementById('cf-strip'))return;
      fetch('/api/config/health').then(function(r){return r.json();}).then(function(j){
        if(!j.ok)return;
        var s=document.getElementById('cf-health');if(s)s.textContent=j.health+'%';
        var d=document.getElementById('cf-dead');if(d)d.textContent=j.dead_count;
        var c=document.getElementById('cf-changed');if(c)c.textContent=j.changed_today;
        var t=document.getElementById('cf-total');if(t)t.textContent=j.total;
        var ai=document.getElementById('cf-ai');
        if(ai){ai.innerHTML=j.ai_tip?'<div class="cf-n">💡</div><div class="cf-l">'+esc(j.ai_tip)+'</div>':'<div class="cf-n">💡</div><div class="cf-l">AI 洞察</div>';}
      }).catch(function(){});
    }
    function openDeadCfg(){
      toast('死配置清单：进入「⚙️ 通用」查看对账结果');setTimeout(function(){renderMain(0);},100);
    }
    function goAudit(){
      toast('配置变更已记入审计日志');setTimeout(function(){renderMain(0);},100);
    }
    /* 🛡 防 autofill（2026-09-23 掘其用）：①用户真实输入才标 dirty ②启动时清掉污染值并重跑过滤 */
    (function(){
      var k=document.getElementById('cfg-kw');
      if(k){
        k.addEventListener('input',function(){ k.dataset.dirty='1'; },true);
        setTimeout(function(){ if(k.value && !k.dataset.dirty){ k.value=''; if(window.cfgFilter)cfgFilter(); } },300);
        setTimeout(function(){ if(k.value && !k.dataset.dirty){ k.value=''; if(window.cfgFilter)cfgFilter(); } },1200);
      }
    })();
    </script></body></html>
    <?php
    exit;
}