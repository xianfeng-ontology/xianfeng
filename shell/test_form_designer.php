<?php
/* F1 单测：控件注册表 / 系统变量 / layout v2 模型（含真实表单旧格式转换） */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FormControls.php';
require __DIR__ . '/../core/FormVars.php';
require __DIR__ . '/../core/FormLayout.php';

$pass = 0; $fail = 0;
function ck(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    echo ($ok ? "✅" : "❌") . " $n" . ($d !== '' ? " — $d" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

// ═══ 1. 控件注册表 ═══
$all = FormControls::all();
ck('控件数量 ≥16（实际 ' . count($all) . '）', count($all) >= 16);
ck('类目 ≥4（基础/输入/展示/数据/容器，实际 ' . count(array_unique(array_column($all, 'cat'))) . '）', count(array_unique(array_column($all, 'cat'))) >= 4);
$types = array_keys($all);
foreach ($types as $t) {
    $d = $all[$t];
    ck("控件 $t 定义完整", isset($d['label'], $d['icon'], $d['cat'], $d['default']), $d['label'] ?? '');
}
ck('新控件存在', in_array('password', $types) && in_array('rating', $types) && in_array('subtable', $types) && in_array('cascade', $types));

// 渲染器
$h = FormControls::render('text', ['label' => '名称', 'name' => 'n1', 'required' => 1]);
ck('text 渲染', str_contains($h, 'class="inp"') && str_contains($h, 'name="n1"') && str_contains($h, 'required'));
$h = FormControls::render('select', ['label' => '类型', 'options' => [['value' => 'a', 'label' => 'A类'], ['value' => 'b', 'label' => 'B类']]], 'b');
ck('select 渲染+选中', str_contains($h, 'class="sel"') && str_contains($h, 'value="b" selected'));
$h = FormControls::render('number', ['label' => '数量', 'min' => 1, 'max' => 99]);
ck('number 渲染', str_contains($h, 'type="number"') && str_contains($h, 'min="1"') && str_contains($h, 'max="99"'));
$h = FormControls::render('rating', ['label' => '评分', 'max' => 5], '4');
ck('rating 渲染', substr_count($h, '★') === 5 && str_contains($h, 'rt-star on') === false || str_contains($h, 'color:#EF9F27'));
$h = FormControls::render('subtable', ['label' => '明细', 'columns' => [['label' => '物料'], ['label' => '数量']]]);
ck('subtable 渲染', str_contains($h, 'class="subtable"') && str_contains($h, '>物料<') && str_contains($h, '>数量<') && str_contains($h, 'st-body'));
$h = FormControls::render('unknown-type', ['label' => 'x']);
ck('未知类型兜底 text', str_contains($h, 'class="inp"'));

// 属性归一化：id 必过滤；type 保留（渲染核心）；已知键合并；自定义键允许（渲染器只读已知键，为 JS 扩展留空间）
$np = FormControls::normalizeProps('number', ['label' => 'Q', 'type' => 'text', 'id' => 'x', 'hack' => 'x']);
ck('属性归一化保留 type 过滤 id', $np['type'] === 'number' && !isset($np['id']) && $np['label'] === 'Q' && isset($np['min']));
ck('属性归一化允许扩展键', $np['hack'] === 'x');

// ═══ 2. 系统变量 ═══
$ctx = FormVars::makeCtx(['display' => '管理员', 'role' => 'admin'], ['code' => 'RC01000001', 'status' => 'draft'], ['node' => '经理审批']);
ck('变量替换', FormVars::resolve('单号 {{doc.code}} 状态 {{doc.status}} 用户 {{user.name}}', $ctx) === '单号 RC01000001 状态 draft 用户 管理员');
ck('日期变量', FormVars::resolve('今天 {{date}}', $ctx) === '今天 ' . date('Y-m-d'));
ck('非白名单原样保留', FormVars::resolve('x {{evil.code}}', $ctx) === 'x {{evil.code}}');
ck('变量白名单长度', count(FormVars::WHITELIST) >= 10);
ck('makeCtx 字段齐备', isset($ctx['user.name'], $ctx['datetime'], $ctx['flow.node']));

// ═══ 3. layout v2 模型 ═══
// 自构造旧格式数据（幂等，不依赖表单库状态；v2 化的表单不应破坏单测）
$sections = [
    ['title' => '基本信息', 'cols' => 'eq', 'fields' => ['note_date', 'title', 'category']],
    ['title' => '详情', 'cols' => 'eq', 'fields' => ['content']],
];
$fields = [
    ['field' => 'note_date', 'ftype' => 'date', 'label' => '日期'],
    ['field' => 'title', 'ftype' => 'text', 'label' => '标题'],
    ['field' => 'category', 'ftype' => 'select', 'label' => '类别'],
    ['field' => 'content', 'ftype' => 'textarea', 'label' => '内容'],
];
$v2 = FormLayout::fromLegacy($sections, $fields);
ck('fromLegacy 产出 v2', FormLayout::isV2($v2) && str_contains($v2['html'], 'data-ctl='));
ck('v2 锚点数 = 控件数', count(FormLayout::anchors($v2['html'])) === count($v2['controls']));
[$okV, $errsV] = FormLayout::validate($v2);
ck('v2 校验通过', $okV, implode('; ', $errsV));
ck('旧格式 isV2=false', !FormLayout::isV2($sections));
// 幽灵控件：normalize 自动清理（validate 内部先 normalize，语义=设计器垃圾自动清）
$bad = $v2;
$bad['controls']['ghost'] = ['type' => 'text'];
[$okB, ] = FormLayout::validate($bad);
$badN = FormLayout::normalize($bad);
ck('幽灵控件被自动清理', $okB && !isset($badN['controls']['ghost']));
// 非法变量
$bad2 = $v2;
$bad2['html'] .= '{{evil.code}}';
[$okB2, $errsB2] = FormLayout::validate($bad2);
ck('非法变量被校验拦截', !$okB2, implode('; ', $errsB2));
// normalize 丢弃无锚点控件
$withGhost = $v2;
$withGhost['controls']['extra_no_anchor'] = ['type' => 'text'];
$nn = FormLayout::normalize($withGhost);
ck('normalize 丢弃无锚点控件', !isset($nn['controls']['extra_no_anchor']));

// rules 归一化：合法保留/非法 op 兜底 eq/不存在的字段丢弃/动作白名单
$v2r = $v2;
$v2r['rules'] = [
    ['when' => ['field' => 'note_date', 'op' => 'eq', 'value' => 'x'], 'then' => ['action' => 'show', 'target' => 'title']],
    ['when' => ['field' => 'note_date', 'op' => 'HACK', 'value' => '1'], 'then' => ['action' => 'required', 'target' => 'title']],
    ['when' => ['field' => 'ghost_field', 'op' => 'eq', 'value' => ''], 'then' => ['action' => 'show', 'target' => 'title']],
    ['when' => ['field' => 'note_date', 'op' => 'eq', 'value' => ''], 'then' => ['action' => 'HACK', 'target' => 'title']],
];
$nr = FormLayout::normalize($v2r);
ck('rules 合法保留', count($nr['rules']) === 2, json_encode($nr['rules']));
ck('rules 非法 op 兜底 eq', $nr['rules'][1]['when']['op'] === 'eq');
ck('rules 字段不存在丢弃', !in_array('ghost_field', array_column(array_column($nr['rules'], 'when'), 'field'), true));
ck('rules 非法 action 丢弃', !in_array('HACK', array_column(array_column($nr['rules'], 'then'), 'action'), true));

// 锚点注入（渲染引擎统一入口，锚点带 style 属性也能替换）
$inj = FormLayout::injectControls($v2['html'], $v2['controls'], function ($cid, $ctl) {
    return FormControls::render($ctl['type'], $ctl + ['name' => $cid]);
});
ck('锚点注入渲染控件', substr_count($inj, 'class="field"') === count(FormLayout::anchors($v2['html'])), 'fields=' . substr_count($inj, 'class="field"') . '/' . count(FormLayout::anchors($v2['html'])));

echo "\n结果: $pass 过 / $fail 败\n";
exit($fail > 0 ? 1 : 0);
