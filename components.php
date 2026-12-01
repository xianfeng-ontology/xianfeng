<?php
/**
 * 🧩 鲜锋 · 统一控件画廊（像搭积木：每个控件一块积木）
 * 访问：/components.php
 * 配套：assets/css/controls.css（设计令牌 + 控件样式）
 */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function sec(string $id, string $icon, string $title, string $desc, array $blocks): string {
    $h = '<section id="' . $id . '" class="sec"><div class="sec-head"><span class="sec-ic">' . $icon . '</span><div><h2>' . $title . '</h2><p>' . $desc . '</p></div></div><div class="grid">';
    foreach ($blocks as $b) {
        $h .= '<div class="cell"><div class="cell-t"><b>' . $b[0] . '</b><code>' . je($b[1]) . '</code></div><div class="cell-demo">' . $b[2] . '</div><div class="cell-note">' . $b[3] . '</div></div>';
    }
    return $h . '</div></section>';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🧩 统一控件画廊 · 鲜锋</title>
<script src="/assets/toast.js"></script>
<link rel="stylesheet" href="/assets/css/controls.css">
<link rel="stylesheet" href="/assets/components.css?v=20260818">
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1>🧩 统一控件画廊</h1>
    <span class="tag">controls.css v1 · 搭积木</span>
  </div>
  <div class="nav">
    <a href="#all">全部控件</a><a href="#input">输入</a><a href="#select">选择</a><a href="#button">按钮</a><a href="#state">状态</a><a href="#display">展示</a><a href="#rich">富文本/附件/码</a><a href="#power">🔥 彰显力</a>
  </div>

  <?php
  /* 🧩 P2-10 物料机制：从 FormControls 注册表动态渲染全部控件（新增物料自动出现） */
  require_once __DIR__ . '/core/FormControls.php';
  $allCtl = FormControls::all();
  $catNames = ['基础' => '✏️ 基础', '输入' => '⌨️ 输入', '选择' => '🔽 选择', '展示' => '🎨 展示', '数据' => '📦 数据', '容器' => '🗂 容器'];
  $cats = [];
  foreach ($allCtl as $t => $d) { $cats[$d['cat']][] = $t; }
  echo '<section id="all" class="sec"><div class="sec-head"><span class="sec-ic">🧩</span><div><h2>全部控件（' . count($allCtl) . ' 种 · 注册表动态渲染）</h2><p>物料机制：FormControls::all() 注册表 + render() 渲染器，新增控件只需注册一行 + 渲染 case，画廊/设计器自动出现</p></div></div>';
  foreach ($cats as $cat => $ts) {
      echo '<h3 style="margin:14px 0 8px;font-size:13px;color:var(--gray-4)">' . ($catNames[$cat] ?? $cat) . '（' . count($ts) . '）</h3><div class="grid">';
      foreach ($ts as $t) {
          $d = $allCtl[$t];
          $html = '';
          try { $html = FormControls::render($t, FormControls::normalizeProps($t, ['label' => $d['label']])); } catch (Throwable $e) { $html = '<span style="color:var(--red-2)">渲染异常</span>'; }
          echo '<div class="cell"><div class="cell-t"><b>' . $d['icon'] . ' ' . je($d['label']) . '</b><code>' . je($t) . '</code></div><div class="cell-demo">' . $html . '</div><div class="cell-note">类型键 ' . je($t) . ' · 默认 ' . je(json_encode($d['default'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</div></div>';
      }
      echo '</div>';
  }
  echo '</section>';
  ?>

  <?php
  echo sec('input', '⌨️', '输入类控件', '文本/数字/日期/多行/搜索 —— 基础积木 .inp', [
      ['文本输入', '.inp', '<input class="inp demo-form" placeholder="请输入原料名称…">', '默认 8px 圆角、聚焦主绿光圈，全站统一'],
      ['数字输入', '.inp[type=number]', '<input class="inp demo-form" type="number" placeholder="0.00" value="7.20">', '支持步进，number 类型自带校验'],
      ['日期', '.inp[type=date]', '<input class="inp demo-form" type="date" value="2026-08-08">', '原生日期选择器，样式统一'],
      ['多行文本', 'textarea.inp', '<textarea class="inp demo-form" rows="2" placeholder="配方工艺说明…"></textarea>', 'min-height 76px，垂直可调'],
      ['搜索框', '.search', '<div class="search"><input class="inp" placeholder="搜索配方 / 原料…"></div>', '内置放大镜图形（纯 CSS）'],
      ['小/大尺寸', '.inp-sm/.inp-lg', '<input class="inp inp-sm demo-form" placeholder="小尺寸（筛选用）">', '三种尺寸：sm 筛选 / 默认 / lg 大表单'],
  ]);

  echo sec('select', '🎛️', '选择类控件', '下拉/单选/多选/启停开关 —— .sel/.opt/.sw', [
      ['下拉选择', '.sel', '<select class="sel demo-form"><option>请选择类别</option><option>风味研究</option><option>工艺研究</option><option>原料研究</option></select>', '自定义箭头（无原生下拉箭头），接入字典自动填充'],
      ['单选组', '.opt-group', '<div class="opt-group"><label class="opt checked"><input type="radio" name="r1" checked>轻量</label><label class="opt"><input type="radio" name="r1">标准</label><label class="opt"><input type="radio" name="r1">优秀</label></div>', '胶囊单选，选中主绿描边+浅底'],
      ['多选组', '.opt', '<div class="opt-group"><label class="opt checked"><input type="checkbox" checked>香辣</label><label class="opt checked"><input type="checkbox" checked>麻</label><label class="opt"><input type="checkbox">甜</label></div>', '胶囊多选，勾选即高亮'],
      ['启停开关', '.sw', '<span class="sw on"><i></i></span> <span class="sw"><i></i></span>', '主绿=启用/灰=停用，兼容旧 .toggle'],
      ['分段切换', '.seg', '<div class="seg"><button class="on">手动配置</button><button>自动配置</button></div>', '模式/页签切换，选中白底浮起'],
  ]);

  echo sec('button', '🔘', '按钮类控件', '主/次/危/文本/禁用 —— .btn', [
      ['主按钮', '.btn.btn-p', '<button class="btn btn-p">保存</button>', '主操作（提交/保存/确认）'],
      ['次按钮', '.btn.btn-s', '<button class="btn btn-s">取消</button> <button class="btn btn-s">编辑</button>', '次级操作（取消/编辑/查看）'],
      ['危险按钮', '.btn.btn-d', '<button class="btn btn-d">删除</button>', '删除/驳回等破坏性操作'],
      ['文本按钮', '.btn.btn-t', '<button class="btn btn-t">查看详情</button> <button class="btn btn-t">重试</button>', '弱操作/行内链接'],
      ['尺寸体系', '.btn-sm/.btn-lg', '<button class="btn btn-p btn-sm">小按钮</button> <button class="btn btn-p">默认</button> <button class="btn btn-p btn-lg">大按钮</button>', '小（表格行内）/ 默认 / 大（主导航）'],
      ['禁用态', ':disabled', '<button class="btn btn-p" disabled>已锁定</button> <button class="btn btn-s" disabled>不可用</button>', '半透明 + 禁止光标，锁定态提示'],
  ]);

  echo sec('state', '🚦', '状态类控件', '徽标/进度条/空态 —— .badge/.bar/.empty', [
      ['状态徽标', '.badge-ok', '<span class="badge badge-ok">✅ 已通过</span> <span class="badge badge-warn">⏳ 流转中</span> <span class="badge badge-danger">✗ 已驳回</span>', '四色语义：通过/警告/危险/信息'],
      ['信息徽标', '.badge-info', '<span class="badge badge-info">待办 12</span> <span class="badge badge-gray">草稿</span>', '信息蓝 / 中性灰'],
      ['进度条', '.bar', '<div class="bar" style="width:200px"><i style="width:68%"></i></div> <span style="font-size:12px">68%</span>', '主绿进度；.warn/.danger 变体'],
      ['空态', '.empty', '<div class="empty" style="border:1px dashed var(--p-line);border-radius:8px">暂无数据 — 点「＋ 新建」开始</div>', '空列表/空搜索结果统一提示'],
  ]);

  echo sec('display', '🖼️', '展示类控件', '字段容器/键值/图片/二维码 —— .field/.kv/.qr-box', [
      ['字段容器', '.field', '<div class="field" style="width:200px"><label class="req">原料名称</label><input class="inp" value="牛后腿肉"><div class="hint">必填项以红色 * 标记</div></div>', 'label + 控件 + 提示三层结构'],
      ['键值展示', '.kv', '<div style="width:220px"><div class="kv"><span class="k">料号</span><span class="v">RAW-0001</span></div><div class="kv"><span class="k">规格</span><span class="v">500g/袋</span></div><div class="kv"><span class="k">状态</span><span class="v"><span class="badge badge-ok">启用</span></span></div></div>', '详情页字段对，虚线分隔'],
      ['图片缩略', '.thumb', '<img class="thumb" src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'72\' height=\'54\'%3E%3Crect width=\'72\' height=\'54\' fill=\'%23EAF3DE\' rx=\'8\'/%3E%3Ctext x=\'36\' y=\'30\' fill=\'%232e7d32\' font-size=\'10\' text-anchor=\'middle\' font-family=\'sans-serif\'%3E示例图%3C/text%3E%3C/svg%3E">', '附件/拍照预览缩略（preview.php 全格式支持）'],
      ['二维码', '.qr-box', '<span class="qr-box"><svg width="72" height="72"><g fill="#2C2C2A"><rect x="4" y="4" width="20" height="20" fill="none" stroke="#2C2C2A" stroke-width="4"/><rect x="48" y="4" width="20" height="20" fill="none" stroke="#2C2C2A" stroke-width="4"/><rect x="4" y="48" width="20" height="20" fill="none" stroke="#2C2C2A" stroke-width="4"/><rect x="8" y="8" width="8" height="8"/><rect x="52" y="8" width="8" height="8"/><rect x="8" y="52" width="8" height="8"/><rect x="32" y="8" width="4" height="4"/><rect x="40" y="8" width="4" height="4"/><rect x="32" y="16" width="4" height="4"/><rect x="32" y="24" width="8" height="4"/><rect x="28" y="32" width="4" height="4"/><rect x="36" y="32" width="4" height="4"/><rect x="40" y="40" width="8" height="4"/><rect x="28" y="48" width="4" height="4"/><rect x="36" y="48" width="4" height="4"/><rect x="44" y="48" width="4" height="4"/><rect x="24" y="24" width="4" height="4"/><rect x="48" y="24" width="4" height="4"/><rect x="56" y="32" width="4" height="4"/><rect x="56" y="44" width="4" height="4"/><rect x="16" y="32" width="4" height="4"/><rect x="16" y="44" width="4" height="4"/><rect x="24" y="40" width="4" height="4"/></g></svg></span>', '打印/扫码体系（打印必带二维码 deeplink）'],
  ]);

  
  ?>
<div class="sec" id="power" style="border:2px solid #E8A33D55">
    <div class="sec-head"><span class="sec-ic">🔥</span><div><h2>彰显力控件 v2</h2><p>数据大屏 / 可视化 / 交互反馈 —— 纯 CSS/SVG 自研，四极致协定的锋芒</p></div></div>
    <div class="grid">
      <div class="cell"><div class="cell-t"><b>大数字统计卡</b><code>.stat</code></div><div class="cell-demo">
        <div class="stat-row">
          <div class="stat"><span class="lab">⏳ 待办事项</span><span class="num warn">12</span><span class="foot">较昨日 +3</span></div>
          <div class="stat"><span class="lab">✅ 本月通过配方</span><span class="num up">28</span><span class="foot">达标率 93%</span></div>
          <div class="stat"><span class="lab">⚠️ 超期预警</span><span class="num danger">3</span><span class="foot">需立即处理</span></div>
        </div></div><div class="cell-note">数据大屏感：30px 大数字 + 语义色（绿涨/橙警/红危）+ 底部趋势注脚</div></div>
      <div class="cell"><div class="cell-t"><b>星级评分</b><code>.stars</code></div><div class="cell-demo">
        <span class="stars" id="demo-stars"><i>★</i><i>★</i><i class="on">★</i><i class="on">★</i><i class="on">★</i><span class="sc">4.5 · 18 人评分</span></span>
        </div><div class="cell-note">点评互动：可点选评分（hover 放大 + 金色高亮），只读态加 .ro</div></div>
      <div class="cell"><div class="cell-t"><b>审批步骤条</b><code>.steps</code></div><div class="cell-demo" style="width:100%">
        <div class="steps">
          <div class="st done"><span class="dot">✓</span><div class="st-name">发起</div></div>
          <div class="st done"><span class="dot">✓</span><div class="st-name">主管</div></div>
          <div class="st cur"><span class="dot">3</span><div class="st-name">经理</div></div>
          <div class="st"><span class="dot">4</span><div class="st-name">总监</div></div>
        </div></div><div class="cell-note">流程引擎呈现端：已完成✓绿 / 当前光圈 / 待办灰 —— 审批进度一眼到底</div></div>
      <div class="cell"><div class="cell-t"><b>迷你趋势线</b><code>.spark</code></div><div class="cell-demo">
        <div class="spark"><svg viewBox="0 0 96 30"><polyline points="4,24 18,20 32,22 46,14 60,16 74,8 92,10" fill="none" stroke="var(--success)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><polyline points="4,24 18,20 32,22 46,14 60,16 74,8 92,10" fill="none" stroke="var(--success)" stroke-width="4" opacity=".08"/></svg><span class="v up">↑ 12.4%</span><span class="l">近 7 日成本</span></div>
        </div><div class="cell-note">列表行内趋势：96px 迷你折线 + 涨跌色，零库 SVG</div></div>
      <div class="cell"><div class="cell-t"><b>占比环</b><code>.ring</code></div><div class="cell-demo">
        <span class="ring" style="background:conic-gradient(var(--success) 0 62%, #EF9F27 62% 78%, var(--line-2) 78% 100%)"><span class="in"><b>62%</b><span>完成率</span></span></span>
        <span class="legend"><span class="li"><i class="sw" style="background:var(--success)"></i>达标 62%</span><span class="li"><i class="sw" style="background:#EF9F27"></i>进行 16%</span><span class="li"><i class="sw" style="background:var(--line-2)"></i>待办 22%</span></span>
        </div><div class="cell-note">conic-gradient 环形占比 + 图例，报表中心同款引擎</div></div>
      <div class="cell"><div class="cell-t"><b>热力排行条</b><code>.heat</code></div><div class="cell-demo" style="width:100%">
        <div class="heat"><span class="rk top">1</span><span style="width:70px">香辣牛肉酱</span><span class="bar-bg"><span class="bar-fill hot" style="width:92%">92</span></span></div>
        <div class="heat"><span class="rk">2</span><span style="width:70px">番茄酱</span><span class="bar-bg"><span class="bar-fill" style="width:64%">64</span></span></div>
        <div class="heat"><span class="rk">3</span><span style="width:70px">红烧汁</span><span class="bar-bg"><span class="bar-fill" style="width:41%">41</span></span></div>
        </div><div class="cell-note">TOP N 排行：第一热力橙、渐变色条带数值 —— 销量/复用率/采纳率排行</div></div>
      <div class="cell"><div class="cell-t"><b>标签输入</b><code>.tags</code></div><div class="cell-demo" style="width:100%">
        <div class="tags"><span class="tag">香辣<b onclick="this.parentNode.remove()">×</b></span><span class="tag">麻辣<b onclick="this.parentNode.remove()">×</b></span><input placeholder="回车添加标签…"></div>
        </div><div class="cell-note">多标签录入：胶囊 + 可删 × + 回车新增 —— 风味标签/关键词</div></div>
      <div class="cell"><div class="cell-t"><b>Toast 消息</b><code>.toast</code></div><div class="cell-demo">
        <button class="btn btn-p btn-sm" onclick="showToast('保存成功','ok')">成功提示</button>
        <button class="btn btn-d btn-sm" onclick="showToast('操作失败，请重试','err')">失败提示</button>
        <div class="toast" id="demo-toast">✓ 保存成功</div>
        </div><div class="cell-note">操作反馈浮层：底部滑入 2.5s 自动消失，成功绿/失败红</div></div>
      <div class="cell"><div class="cell-t"><b>骨架屏加载</b><code>.skel</code></div><div class="cell-demo" style="width:100%">
        <div style="display:flex;flex-direction:column;gap:6px;width:100%"><span class="skel" style="height:14px;width:60%"></span><span class="skel" style="height:14px;width:85%"></span><span class="skel" style="height:38px"></span></div>
        </div><div class="cell-note">列表/详情加载占位：流光扫过动画，替代转圈等待</div></div>
      <div class="cell"><div class="cell-t"><b>头像身份徽章</b><code>.ava</code></div><div class="cell-demo">
        <span class="ava"><span class="role">总监</span><span class="face">王</span><span class="dot on"></span></span>
        <span class="ava"><span class="face">张</span><span class="dot on"></span></span>
        <span class="ava"><span class="face">李</span><span class="dot off"></span></span>
        </div><div class="cell-note">人员身份：渐变头像 + 在线绿/离线灰点 + 角色徽章 —— 审批人/经办人</div></div>
      <div class="cell"><div class="cell-t"><b>时间线</b><code>.tline</code></div><div class="cell-demo" style="width:100%">
        <div class="tline">
          <div class="tl done"><span class="who">张工</span><span class="when">08-08 09:12</span><div class="what">提交配方 RC01000002 审定</div></div>
          <div class="tl done"><span class="who">李主管</span><span class="when">08-08 10:30</span><div class="what">复核通过 ✓</div></div>
          <div class="tl"><span class="who">王经理</span><span class="when">待处理</span><div class="what">审核中…</div></div>
        </div></div><div class="cell-note">审批轨迹/操作流水：节点圆点 + 人名 + 时间 + 内容</div></div>
    </div>
    <script>
    var ds=document.getElementById('demo-stars');
    ds.querySelectorAll('i').forEach(function(s,i){s.onclick=function(){ds.querySelectorAll('i').forEach(function(x,j){x.classList.toggle('on',j<=i);});};});
    function showToast(msg,type){var t=document.getElementById('demo-toast');t.textContent=msg;t.className='toast '+type+' show';setTimeout(function(){t.className='toast '+type;},2500);}
    /* 📋 控件复制按钮：给每个类名 code 后置复制按钮，点击复制类名（积木即抄即用） */
    function copyText2(v){var done=function(){toast('已复制：'+v);};var fb=function(){var ta=document.createElement('textarea');ta.value=v;document.body.appendChild(ta);ta.select();document.execCommand('copy');ta.remove();};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(v).then(done).catch(function(){fb();done();});}else{fb();done();}}
    function bindCopyBtns(){
      document.querySelectorAll('.cell .cell-t code').forEach(function(c){
        if(c.parentNode.querySelector('.cp-btn'))return;
        var b=document.createElement('button');
        b.className='cp-btn';b.textContent='📋';b.title='复制：'+c.textContent.trim();
        b.onclick=function(e){e.stopPropagation();copyText2(c.textContent.trim());};
        c.parentNode.insertBefore(b,c.nextSibling);
      });
    }
    document.addEventListener('DOMContentLoaded',bindCopyBtns);
    </script>
  </div>

<?php
  echo sec('rich', '📄', '富文本 / 附件 / 码', '已有能力封装为积木（引用既有实现）', [
      ['富文本编辑器', 'PLMDocEditor', '<div style="font-size:12px;color:var(--p-sub);line-height:1.7">自研轻量文档编辑器：查看态 A4 纸 + ✏️编辑 + 🖨打印（只打内容）<br><b>积木用法：</b><code>data-doc-editor="true"</code> 属性接入任意字段</div>', '智味 15 字段已接入，三栏布局（左排版/中A4/右插入）'],
      ['附件预览', 'preview.php', '<div style="font-size:12px;color:var(--p-sub);line-height:1.7">全格式在线预览：图片魔数校验 / PDF inline / 文本转义 / Office 解析为 HTML<br><b>下载受权限控制</b>（默认仅 admin）</div>', '上传/拍照/扫码三来源，统一 PLMPreviewViewer'],
      ['扫码与二维码', 'deeplink', '<div style="font-size:12px;color:var(--p-sub);line-height:1.7">打印必带二维码 → 扫描直达记录；导航条扫一扫 → URL 跳转 / 条码回填输入框<br><b>积木用法：</b>打印模板嵌 <code>qr-code</code> 容器</div>', '扫码智能分流：URL→跳转，条码→回填'],
      ['流程图', 'flow 引擎', '<div style="font-size:12px;color:var(--p-sub);line-height:1.7">流程中心节点编排：<span class="badge badge-gray">发起提交</span> → <span class="badge badge-info">主管复核</span> → <span class="badge badge-info">经理审核</span> → <span class="badge badge-ok">总监核定</span><br><b>积木用法：</b>流程定义 + 节点胶囊串联展示</div>', '审批节点自定义串联，状态徽标随流转变色'],
  ]);
  ?>

  <div style="text-align:center;color:var(--p-hint);font-size:var(--fs-xs);padding:10px 0 30px">鲜锋 · 统一控件库 v1 — 设计令牌 + 6 类 26 控件 · 2026-08-08 老路「像搭积木」</div>
</div>
</body>
</html>
