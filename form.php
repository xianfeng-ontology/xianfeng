<?php
/**
 * 📝 业务表单页（form_meta 引擎呈现端）
 * 访问：/form.php?f=表单代号（如 rn-form）
 * 表单定义来自 form_defs（分区布局 + 子表 sub_tables + 编码规则 code_format）
 * 数据存入 generic_records；支持：子表增删行/行内计算/合计、大配小等高布局、
 *        🤖 AI 辅助录入（拍照识别/语音录入/文本批量导入/AI 填充）、单据编码 + 二维码
 */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';
require __DIR__ . '/core/Perm.php';
/* 🧬 SmartEntry 智能录入组件（平台共享：ceyuan 权威源，跨项目 require——平台基础能力一致性铁律 2026-08-14） */
if (!class_exists('SmartEntry', false)) {
    $seShared = __DIR__ . '/../ceyuan/core/smart-entry.php';
    if (is_file($seShared)) { require_once $seShared; }
}
require_once __DIR__ . '/core/OpLogService.php';

function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$user = cur();
if (!$user) {
    header('Location: /login');
    exit;
}

$code = (string) ($_GET['f'] ?? '');
if ($code === '') { die('缺少表单代号：?f=xxx'); }

/* 兜底：PHP 8.5 + GBK 环境下 urlencoded POST 自动解析偶发丢值/乱码（富文本 HTML 长内容含 %3C%2F 序列时）
   方案：parse_str 处理数组键（_subs）→ 对自动解析为空但 raw 实际有值的标量字段，用手动 urldecode 补齐 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && strpos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/x-www-form-urlencoded') !== false) {
    $__raw = (string) file_get_contents('php://input');
    if ($__raw !== '') {
        $__parsed = [];
        parse_str($__raw, $__parsed);
        foreach (explode('&', $__raw) as $__pair) {
            if ($__pair === '') { continue; }
            $__eq = strpos($__pair, '=');
            if ($__eq === false) { continue; }
            $__k = urldecode(substr($__pair, 0, $__eq));
            $__v = urldecode(substr($__pair, $__eq + 1));
            if (($__parsed[$__k] ?? '') === '' && $__v !== '') { $__parsed[$__k] = $__v; }
        }
        if ($__parsed !== []) { $_POST = $__parsed; }
    }
}

$pdo = Database::pdo();

/* ---------- 数据操作（POST） ---------- */
$act = (string) ($_POST['act'] ?? '');
if ($act === 'save') {
    $form = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $form->execute([$code]);
    $f = $form->fetch(PDO::FETCH_ASSOC);
    if ($f) {
        $data = [];
        $fields = $pdo->prepare('SELECT field, ftype FROM field_meta WHERE entity=? AND enabled=1'); $fields->execute([$f['entity']]);
        foreach ($fields->fetchAll(PDO::FETCH_ASSOC) as $fl) {
            $k = $fl['field'];
            if (!isset($_POST[$k])) { continue; }
            $v = (string) $_POST[$k];
            if ($fl['ftype'] === 'number') { $v = $v === '' ? '' : (string) (float) $v; }
            elseif ($fl['ftype'] === 'bool') { $v = $v === '1' ? '1' : '0'; }
            $data[$k] = $v;
        }
        /* v2 布局：独有控件字段（非 field_meta）也收集存储 + 必填校验（服务端兜底） */
        require_once __DIR__ . '/core/FormLayout.php';
        require_once __DIR__ . '/core/FormControls.php';
        require_once __DIR__ . '/core/FlowEngine.php';
        require_once __DIR__ . '/core/SubTableService.php';
        $layoutRaw = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
        if (is_array($layoutRaw) && FormLayout::isV2($layoutRaw)) {
            $v2C = FormLayout::normalize($layoutRaw)['controls'];
            foreach ($v2C as $ctl) {
                $k = (string) ($ctl['name'] ?? '');
                if ($k === '') { continue; }
                if (!empty($ctl['required']) && trim((string) ($_POST[$k] ?? '')) === '') {
                    header('Location: /form.php?f=' . urlencode($code) . '&err=' . urlencode('字段「' . ($ctl['label'] ?? $k) . '」为必填'));
                    exit;
                }
                if (isset($_POST[$k]) && !array_key_exists($k, $data)) {
                    $v = (string) $_POST[$k];
                    if ($ctl['type'] === 'number') { $v = $v === '' ? '' : (string) (float) $v; }
                    elseif ($ctl['type'] === 'bool') { $v = $v === '1' ? '1' : '0'; }
                    $data[$k] = $v;
                }
            }
        }
        /* 子表明细：只收定义内列，过滤全空行 */
        $subDefs = json_decode((string) ($f['sub_tables'] ?? '[]'), true) ?: [];
        if ($subDefs && isset($_POST['_subs']) && is_array($_POST['_subs'])) {
            $subsData = [];
            foreach ($subDefs as $sd) {
                $sk = (string) ($sd['key'] ?? '');
                if ($sk === '' || !isset($_POST['_subs'][$sk]) || !is_array($_POST['_subs'][$sk])) { continue; }
                $rowsArr = [];
                foreach ($_POST['_subs'][$sk] as $r) {
                    if (!is_array($r)) { continue; }
                    $clean = []; $nonEmpty = false;
                    foreach ((array) ($sd['cols'] ?? []) as $c) {
                        $fk = (string) ($c['field'] ?? '');
                        if ($fk === '') { continue; }
                        $v = (string) ($r[$fk] ?? '');
                        if ($v !== '') { $nonEmpty = true; }
                        $clean[$fk] = $v;
                    }
                    if ($nonEmpty) { $rowsArr[] = $clean; }
                }
                $subsData[$sk] = $rowsArr;
            }
            if ($subsData) { $data['_subs'] = $subsData; }
        }
        /* 单据编码：配置了 code_format 且无编码 → 自动生成（页签4位+6位流水 RC01000001 / 前缀-日期-流水 · MAX 防重 · 满号自动加位） */
        $codeFmt = json_decode((string) ($f['code_format'] ?? '{}'), true) ?: [];
        if (!empty($codeFmt['prefix']) && ($data['code'] ?? '') === '') {
            $prefix = (string) $codeFmt['prefix'];
            $df = (string) ($codeFmt['date_format'] ?? '');
            $day = $df !== '' ? date($df) : '';
            $base = $prefix . ($day !== '' ? '-' . $day : '');
            $seqLen = max(1, (int) ($codeFmt['seq_len'] ?? 6));
            $sep = $day !== '' ? '-' : ''; // 无日期（页签+流水）直接拼接无连字符：RC01000001
            // 流水取 MAX（防删除记录后 COUNT 重复）；满号自动加位（999999 → 1000000）
            $maxSt = $pdo->prepare("SELECT MAX(json_extract(data_json, '$.code')) FROM generic_records WHERE entity=? AND json_extract(data_json, '$.code') LIKE ?");
            $maxSt->execute([$f['entity'], $base . $sep . '%']);
            $maxCode = (string) $maxSt->fetchColumn();
            $seq = 1;
            if ($maxCode !== '' && strpos($maxCode, $base . $sep) === 0) {
                $numPart = substr($maxCode, strlen($base) + strlen($sep));
                if (ctype_digit($numPart)) { $seq = (int) $numPart + 1; }
            }
            $seqStr = (string) $seq;
            $padLen = max($seqLen, strlen($seqStr)); // 满号自动加位
            $data['code'] = $base . $sep . str_pad($seqStr, $padLen, '0', STR_PAD_LEFT);
        }
        $now = date('Y-m-d H:i:s');
        $editId = (int) ($_POST['edit_id'] ?? 0);
        /* 📦 实体治理接入：编码字段自动填充 + 唯一约束校验（EntityService · 实体中心规范） */
        require_once __DIR__ . '/core/EntityService.php';
        $stCodeF = $pdo->prepare('SELECT field FROM field_meta WHERE entity=? AND is_code=1 AND enabled=1 LIMIT 1');
        $stCodeF->execute([$f['entity']]);
        $codeField = $stCodeF->fetchColumn();
        if ($codeField && ($data[$codeField] ?? '') === '') {
            $data[$codeField] = EntityService::codeGen((string) $f['entity']);
        }
        $stU = $pdo->prepare('SELECT field, label FROM field_meta WHERE entity=? AND is_unique=1 AND enabled=1');
        $stU->execute([$f['entity']]);
        foreach ($stU->fetchAll(PDO::FETCH_ASSOC) as $uf) {
            $uv = (string) ($data[$uf['field']] ?? '');
            if ($uv !== '' && !EntityService::uniqueValidate((string) $f['entity'], (string) $uf['field'], $uv, $editId)) {
                json_out(['ok' => false, 'error' => '「' . (string) $uf['label'] . '」已存在重复值：' . $uv . '（唯一约束）']);
            }
        }
        if ($editId > 0) {
            $pdo->prepare('UPDATE generic_records SET data_json=?,updated_at=? WHERE id=? AND entity=?')
                ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $now, $editId, $f['entity']]);
            $retId = $editId;
        } else {
            $pdo->prepare('INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES (?,?,?,?,?)')
                ->execute([$f['entity'], json_encode($data, JSON_UNESCAPED_UNICODE), (string) ($user['username'] ?? ''), $now, $now]);
            $retId = (int) $pdo->lastInsertId();
        }
        /* 📜 操作日志（2026-08-20：业务增删改查监控，敏感实体强制） */
        try {
            OpLogService::log($editId > 0 ? 'update' : 'create', (string) ($f['entity'] ?? $code), (int) $retId,
                ($editId > 0 ? '更新' : '新增') . '「' . (string) ($f['name'] ?? $code) . '」#' . $retId . ' ' . (string) ($data['name'] ?? $data['title'] ?? $data['code'] ?? ''),
                ['module' => 'form:' . $code, 'app_code' => (string) ($f['app_code'] ?? ''), 'domain' => (string) ($f['domain'] ?? '')]);
        } catch (Throwable $e) {}
        /* M3 主子表独立建表：v2 layout 中配了 table 的 subtable → 建表 + 全量重写行（事务） */
        if ($retId > 0) {
            $v2Raw = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
            if (is_array($v2Raw) && FormLayout::isV2($v2Raw)) {
                $v2C = FormLayout::normalize($v2Raw)['controls'];
                foreach ($v2C as $cid => $ctl) {
                    if (($ctl['type'] ?? '') !== 'subtable') { continue; }
                    $tbl = (string) ($ctl['table'] ?? '');
                    if ($tbl === '' || !SubTableService::validateTable($tbl)) { continue; }
                    $sk = (string) ($ctl['name'] ?? $cid);
                    $cols = (array) ($ctl['columns'] ?? []);
                    SubTableService::ensureTable($tbl, $cols);
                    $rows = [];
                    if (isset($_POST['_subs'][$sk]) && is_array($_POST['_subs'][$sk])) {
                        foreach ($_POST['_subs'][$sk] as $r) {
                            if (!is_array($r)) { continue; }
                            $clean = []; $nonEmpty = false;
                            foreach ($cols as $c) {
                                $fk = (string) ($c['name'] ?? '');
                                if ($fk === '') { continue; }
                                $vv = (string) ($r[$fk] ?? '');
                                if ($vv !== '') { $nonEmpty = true; }
                                $clean[$fk] = $vv;
                            }
                            if ($nonEmpty) { $rows[] = $clean; }
                        }
                    }
                    SubTableService::replaceRows($tbl, $retId, $rows, $cols);
                }
            }
        }
        /* 🔀 F7 流程绑定：表单绑定了流程且无活跃实例 → 保存后自动启动流程（FlowEngine 边驱动） */
        $flowId = (int) ($f['flow_id'] ?? 0);
        if ($flowId > 0 && $retId > 0) {
            $exi = $pdo->prepare('SELECT COUNT(*) FROM flow_instances WHERE biz_type=? AND biz_id=?');
            $exi->execute(['form:' . $code, $retId]);
            if ((int) $exi->fetchColumn() === 0) {
                $bizCode = (string) ($data['code'] ?? ('#' . $retId));
                $r = FlowEngine::start($flowId, 'form:' . $code, $retId, $bizCode, $data, $user);
                if (!empty($r['ok']) && !empty($r['id'])) {
                    $iid2 = (int) $r['id'];
                    $pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')
                        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $iid2]);
                    $data['status'] = 'pending';
                    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')
                        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $retId]);
                }
            }
        }
        /* 🔗 引用血缘：扫描 reference 控件 → 写 data_lineage（A 引用 B → B 是 A 的上游） */
        try {
            require_once __DIR__ . '/app/Services/LineageService.php';
            $layoutRaw2 = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
            if (is_array($layoutRaw2) && FormLayout::isV2($layoutRaw2)) {
                $v2C2 = FormLayout::normalize($layoutRaw2)['controls'];
                $recTitle = (string) ($data['title'] ?? ($data['name'] ?? ('#' . $retId)));
                foreach ($v2C2 as $ctl2) {
                    if (($ctl2['type'] ?? '') !== 'reference') { continue; }
                    $k2 = (string) ($ctl2['name'] ?? '');
                    if ($k2 === '' || empty($_POST[$k2])) { continue; }
                    $refs2 = json_decode((string) $_POST[$k2], true) ?: [];
                    foreach ($refs2 as $ref2) {
                        if (!is_array($ref2) || empty($ref2['id'])) { continue; }
                        LineageService::add([
                            'engine' => 'xianfeng',
                            'from_type' => 'form:' . $code, 'from_id' => (string) $retId, 'from_name' => $recTitle,
                            'to_type' => (string) ($ref2['type'] ?? 'form'), 'to_id' => (string) $ref2['id'], 'to_name' => (string) ($ref2['title'] ?? ('#' . $ref2['id'])),
                            'relation' => 'refer', 'operator' => (string) ($user['username'] ?? ''), 'detail' => '表单引用',
                        ]);
                    }
                }
            }
        } catch (Throwable $e) { /* 血缘失败不阻断保存 */ }
        /* 📌 助录词条 + 🔖 枚举记频（同步智味 2026-08-20：千人千面 · 高频上浮；失败不阻断保存） */
        try {
            $uk2 = (string) ($user['username'] ?? '0');
            foreach ($data as $fk => $fv) {
                $fv = trim((string) $fv);
                if ($fv === '') { continue; }
                if (mb_strlen($fv) > 100) { continue; }
                $now2 = date('Y-m-d H:i:s');
                /* 助录词条：文本/多行字段值记频 */
                $pdo->prepare('INSERT INTO assist_entries (user_key,form_code,field_name,term,use_count,is_custom,last_used_at,created_at) VALUES (?,?,?,?,1,0,?,?) ON CONFLICT(user_key,form_code,field_name,term) DO UPDATE SET use_count=use_count+1, last_used_at=excluded.last_used_at')
                    ->execute([$uk2, $code, $fk, $fv, $now2, $now2]);
                /* 枚举记频：select 字段选中值记频（字段在 v2 controls 且为 select） */
                if ($layoutV2) {
                    foreach ($layoutV2['controls'] as $v2c) {
                        if ((string) ($v2c['name'] ?? '') !== $fk || ($v2c['type'] ?? '') !== 'select') { continue; }
                        $pdo->prepare('INSERT INTO enum_personal (user_key,master_code,field_name,value,label,use_count,created_at) VALUES (?,?,?,?,?,1,?) ON CONFLICT(user_key,master_code,field_name,value) DO UPDATE SET use_count=use_count+1')
                            ->execute([$uk2, $code, $fk, $fv, $fv, $now2]);
                        break;
                    }
                }
            }
        } catch (Throwable $e) { /* 记频失败不阻断保存 */ }
        header('Location: /form.php?f=' . urlencode($code) . '&saved=1&id=' . $retId);
        exit;
    }
}
if ($act === 'delete') {
    $did = (int) ($_POST['id'] ?? 0);
    /* 📜 删除前查实体 → 记录操作日志 */
    try {
        $delSt = $pdo->prepare('SELECT entity, data_json FROM generic_records WHERE id=?');
        $delSt->execute([$did]);
        $delRow = $delSt->fetch(PDO::FETCH_ASSOC);
        if ($delRow) {
            $delData = json_decode((string) ($delRow['data_json'] ?? '{}'), true) ?: [];
            OpLogService::log('delete', (string) ($delRow['entity'] ?? $code), $did,
                '删除「' . (string) ($delData['name'] ?? $delData['title'] ?? $delData['code'] ?? ('#' . $did)) . '」',
                ['module' => 'form:' . $code, 'old_value' => mb_substr((string) ($delRow['data_json'] ?? ''), 0, 500)]);
        }
    } catch (Throwable $e) {}
    $pdo->prepare('DELETE FROM generic_records WHERE id=?')->execute([$did]);
    header('Location: /form.php?f=' . urlencode($code));
    exit;
}

/* ---------- 加载表单定义 ---------- */
$formSt = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $formSt->execute([$code]);
$form = $formSt->fetch(PDO::FETCH_ASSOC);
if (!$form) { die('表单不存在或未启用：' . je($code)); }
$entity = (string) $form['entity'];
$layout = json_decode((string) $form['layout'], true) ?: [];
// v2 布局检测（表单设计器 v2：html + controls 注入模型）
require_once __DIR__ . '/core/FormLayout.php';
require_once __DIR__ . '/core/FormControls.php';
require_once __DIR__ . '/core/FormVars.php';
require_once __DIR__ . '/core/FlowEngine.php';
require_once __DIR__ . '/core/SubTableService.php';
$layoutV2 = is_array($layout) && FormLayout::isV2($layout) ? FormLayout::normalize($layout) : null;
/* 🧾 打印预览模式（?print=1）：控件值 span 化输出（原生只读展示） */
$printMode = (int) ($_GET['print'] ?? 0) === 1;
$listFields = json_decode((string) $form['list_fields'], true) ?: [];
$subDefs = json_decode((string) ($form['sub_tables'] ?? '[]'), true) ?: [];
$subMap = [];
foreach ($subDefs as $sd) { if (isset($sd['key'])) { $subMap[(string) $sd['key']] = $sd; } }
$codeFmt = json_decode((string) ($form['code_format'] ?? '{}'), true) ?: [];
$hasCode = !empty($codeFmt['prefix']);

/* ---------- 加载字段定义 + 字典 ---------- */
$fd = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort'); $fd->execute([$entity]);
$fields = $fd->fetchAll(PDO::FETCH_ASSOC);
$fmap = [];
foreach ($fields as $f) { $fmap[$f['field']] = $f; }
$dicts = [];
foreach ($fields as $f) {
    if ($f['dict_key'] !== '' && !isset($dicts[$f['dict_key']])) {
        $dl = $pdo->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY weight DESC,use_count DESC,sort'); $dl->execute([$f['dict_key']]);
        $dicts[$f['dict_key']] = $dl->fetchAll(PDO::FETCH_ASSOC);
    }
}

/* ---------- 记录列表（含编辑回填 · 导航数据权限过滤） ---------- */
$editRec = null;
$rs = $pdo->prepare('SELECT * FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200'); $rs->execute([$entity]);
$records = $rs->fetchAll(PDO::FETCH_ASSOC);
/* 🔐 导航数据权限：配置了 nav 规则 → 只显示匹配记录（如 created_by:{user} 只见自己的） */
$navF = Perm::navFilter($entity, $user);
if ($navF) {
    [$nfField, $nfVal] = $navF;
    $records = array_values(array_filter($records, function ($r) use ($nfField, $nfVal) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        return (string) ($d[$nfField] ?? '') === $nfVal;
    }));
}
$editId = (int) ($_GET['edit'] ?? ($_GET['id'] ?? 0));
if ($editId > 0) {
    foreach ($records as $r) { if ((int) $r['id'] === $editId) { $editRec = ['id' => (int) $r['id'], 'data' => json_decode((string) $r['data_json'], true) ?: [], 'created_by' => (string) ($r['created_by'] ?? ''), 'created_at' => (string) ($r['created_at'] ?? '')]; break; } }
}
/* 编辑态回显：v2 渲染（$data）与老格式（editRec.data）统一用编辑数据 */
$data = $data ?? [];
if ($editRec) { $data = array_merge($data, $editRec['data'] ?? []); }
/* B5 意图路由预填：ai_bill=1 时按识别字段（fields JSON）注入 $data（仅新表单） */
if (!$editRec && (int) ($_GET['ai_bill'] ?? 0) === 1) {
    $billFields = json_decode((string) ($_GET['fields'] ?? '[]'), true);
    if (is_array($billFields) && $billFields) {
        // 取表单真实控件 name 集合（只填有控件的字段）
        $ctlNames = [];
        $layRaw = json_decode((string) ($form['layout'] ?? '[]'), true) ?: [];
        if (is_array($layRaw) && FormLayout::isV2($layRaw)) {
            foreach (FormLayout::normalize($layRaw)['controls'] as $ctl) {
                $nm = (string) ($ctl['name'] ?? '');
                if ($nm !== '') { $ctlNames[$nm] = 1; }
            }
        }
        // 识别字段名映射到表单控件 name（先精确，再别名）
        $billMap = [
            'bill_no' => ['title', 'bill_no', 'invoice_no', 'no', 'code'],
            'amount' => ['cost_note', 'amount', 'total', 'content'],
            'seller' => ['title', 'seller', 'supplier', 'vendor'],
            'bill_date' => ['note_date', 'date', 'bill_date'],
            'material' => ['title', 'material', 'item'],
            'result' => ['content', 'result', 'conclusion'],
            'batch' => ['batch', 'lot'],
        ];
        foreach ($billMap as $bk => $cands) {
            $bv = (string) ($billFields[$bk] ?? '');
            if ($bv === '') { continue; }
            foreach ($cands as $ck) {
                if (isset($ctlNames[$ck]) && (!isset($data[$ck]) || $data[$ck] === '')) { $data[$ck] = $bv; break; }
            }
        }
    }
}
/* 🔀 F7 流程信息：当前单据的流程实例/节点/日志（绑定 flow 时） */
$flowInfo = null; $flowNodes = []; $flowLogs = []; $flowCanApprove = false; $flowCurNode = ''; $flowNodeCtl = null; $flowNodeScript = '';
$flowNodeCtl = null; $flowNodeScript = ''; $flowAiKit = null; $flowNodeAssignees = []; // 流程节点上下文（未绑流程/无实例时保持空）
if ($editRec && (int) ($form['flow_id'] ?? 0) > 0) {
    $fi = $pdo->prepare('SELECT * FROM flow_instances WHERE biz_type=? AND biz_id=? ORDER BY id DESC LIMIT 1');
    $fi->execute(['form:' . $code, (int) $editRec['id']]);
    $flowInfo = $fi->fetch(PDO::FETCH_ASSOC);
    if ($flowInfo) {
        $fn2 = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step'); $fn2->execute([$flowInfo['flow_id']]);
        $flowNodes = $fn2->fetchAll(PDO::FETCH_ASSOC);
        $fl2 = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? ORDER BY id'); $fl2->execute([$flowInfo['id']]);
        $flowLogs = $fl2->fetchAll(PDO::FETCH_ASSOC);
        if ($flowInfo['status'] === 'pending') {
            foreach ($flowNodes as $n) {
                if ((int) $n['step'] === (int) $flowInfo['current_step']) {
                    $flowCurNode = (string) ($n['node_name'] ?? '');
                    $flowCanApprove = ($user['role'] === 'admin');
                    $flowHasAssignee = true;   /* 🔒 P4 · M1-b：告警只依赖此变量，与权限解耦（承策元母本） */
                if ($flowCanApprove) { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::adminOverride('表单审批权', 'admin 视图放行审批入口'); }
                    if (!$flowCanApprove) {
                        /* 与 G4 待办同一口径：按 nodeAssignees 解析（组织角色/域角色/转办），而非 portal_users.role 单角色 */
                        $biz2 = json_decode((string) ($flowInfo['orig_biz'] ?? '[]'), true) ?: [];
                        $aa2 = FlowEngine::nodeAssignees($flowInfo, $n, $biz2, ['username' => (string) ($flowInfo['created_by'] ?? '')]);
                        $flowCanApprove = in_array((string) ($user['username'] ?? ''), $aa2, true);
                    }
                    /* #16 当前节点审批人（空 = 无审批人，界面告警） */
                    $flowNodeAssignees = FlowEngine::nodeAssignees($flowInfo, $n, json_decode((string) ($flowInfo['orig_biz'] ?? '[]'), true) ?: [], ['username' => (string) ($flowInfo['created_by'] ?? '')]);
                    $flowHasAssignee = !empty($flowNodeAssignees);
                    /* G3 节点字段态：hidden 隐藏 / readonly 只读 / edit 可编辑（缺省=整表只读） */
                    $flowNodeCtl = $n;
                    break;
                }
            }
        }
        /* 节点脚本（进入该节点审批视图时执行，复用 FormBridge） */
        if (isset($flowNodeCtl) && !empty($flowNodeCtl['node_script'])) {
            $flowNodeScript = (string) $flowNodeCtl['node_script'];
        }
        /* G4 节点级 AI 录入套件：当前节点配置的 AI 录入内容（fields + prompt） */
        $flowAiKit = null;
        if (isset($flowNodeCtl) && !empty($flowNodeCtl['ai_kit'])) {
            $kit = json_decode((string) $flowNodeCtl['ai_kit'], true);
            if (is_array($kit) && trim((string) ($kit['fields'] ?? '')) !== '') { $flowAiKit = $kit; }
        }
    }
}
/* M4 多页签：收集流程节点表单页签（已提交 + 当前节点未提交占位）——一流程多表单 */
$flowTabs = [['key' => 'main', 'label' => '📄 ' . (string) ($form['name'] ?? '主表单'), 'type' => 'main', 'node_id' => 0]];
if ($flowInfo) {
    foreach ($flowNodes as $n) {
        $fc = (string) ($n['form_code'] ?? '');
        if ($fc === '') { continue; }
        $ffd = $pdo->prepare('SELECT * FROM flow_form_data WHERE instance_id=? AND node_id=? ORDER BY id DESC LIMIT 1');
        $ffd->execute([$flowInfo['id'], (int) $n['id']]);
        $fd = $ffd->fetch(PDO::FETCH_ASSOC);
        $label = '📋 ' . (string) ($n['node_name'] ?? $fc);
        if (!$fd) { $label .= '（待填写）'; }
        $flowTabs[] = ['key' => 'node_' . (int) $n['id'], 'label' => $label, 'type' => 'node', 'node_id' => (int) $n['id'], 'form_code' => $fc, 'submitted' => (bool) $fd, 'step' => (int) $n['step']];
    }
}
$showTabs = count($flowTabs) > 1;
/* 顶部二维码编码：编辑中或刚保存记录 */
$curCode = '';
$curRecId = $editId ?: (int) ($_GET['id'] ?? 0);
if ($editRec) { $curCode = (string) ($editRec['data']['code'] ?? ''); }
elseif ($curRecId > 0) {
    $cSt = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?'); $cSt->execute([$curRecId]);
    $cr = $cSt->fetch(PDO::FETCH_ASSOC);
    if ($cr) { $d = json_decode((string) $cr['data_json'], true) ?: []; $curCode = (string) ($d['code'] ?? ''); }
}
$qrUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080') . '/form.php?f=' . urlencode($code) . '&edit=' . $curRecId;

/* ---------- 🖨 打印版式（S1：纸张/边距/页眉页脚/单张） ---------- */
$printCfg = json_decode((string) ($form['print_config'] ?? '{}'), true) ?: [];
try { $siteName = (string) ($pdo->query("SELECT config_value FROM sys_config WHERE config_key='brand_site_name'")->fetchColumn() ?: ''); } catch (Throwable $e) { $siteName = ''; }
$curUser = (string) ($user['username'] ?? '');
$printVars = ['{{公司名}}' => $siteName, '{{表单名}}' => (string) ($form['name'] ?? ''), '{{单据号}}' => $curCode, '{{用户}}' => $curUser, '{{页码}}' => '<span class="pg"></span>', '{{日期}}' => date('Y-m-d'), '{{时间}}' => date('Y-m-d H:i:s')];
$printHd = trim(strtr((string) ($printCfg['header'] ?? ''), $printVars));
$printFt = trim(strtr((string) ($printCfg['footer'] ?? ''), $printVars));
$printCss = '';
if (($printCfg['paper'] ?? '') !== '' && ($printCfg['paper'] ?? 'a4') !== 'a4') {
    $papers = ['a5' => '148mm 210mm', 'voucher' => '240mm 140mm', 'triplex' => '241mm 279mm'];
    if (($printCfg['paper'] ?? '') === 'custom') {
        $pw = max(50, (int) ($printCfg['paper_w'] ?? 210)); $ph = max(50, (int) ($printCfg['paper_h'] ?? 297));
        $size = $pw . 'mm ' . $ph . 'mm';
    } else { $size = $papers[(string) $printCfg['paper']] ?? ''; }
    if ($size !== '') {
        if (($printCfg['orientation'] ?? 'portrait') === 'landscape') { $size = implode(' ', array_reverse(explode(' ', $size))); }
        $mt = max(0, (int) ($printCfg['margin_top'] ?? 12)); $mb = max(0, (int) ($printCfg['margin_bottom'] ?? 12));
        $ml = max(0, (int) ($printCfg['margin_left'] ?? 10)); $mr = max(0, (int) ($printCfg['margin_right'] ?? 10));
        $printCss = '@page{size:' . $size . ';margin:' . $mt . 'mm ' . $mr . 'mm ' . $mb . 'mm ' . $ml . 'mm}';
    }
}
/* 🎯 套打偏移（针式打印机 mm 级微调：打印内容整体平移） */
$offX = (float) ($printCfg['offset_x'] ?? 0);
$offY = (float) ($printCfg['offset_y'] ?? 0);
if ($offX != 0.0 || $offY != 0.0) {
    $printCss .= '@media print{.print-offset{position:relative;left:' . $offX . 'mm;top:' . $offY . 'mm}}';
}

/* 🎯 套打坐标模式（预印纸：只打数据不打线，容器 relative + 表格线隐藏，值按 mm 绝对定位） */
if (!empty($printCfg['overlay_coord'])) {
    $printCss .= '@media print{.biz-main,.f-oc-wrap{position:relative}.f-tgrid td,.f-tgrid th,.subcard td,.subcard th,.biz-main table td,.biz-main table th{border:none!important;background:transparent!important}.f-pv.f-oc{position:absolute!important;margin:0!important;padding:0!important}}';
}

/* 📄 文档模式（doc）：A4 画布 + {{字段}} 运行时回填 + 打印 */
if (($form['design_mode'] ?? 'entry') === 'doc') {
    $docHtml = (string) (($layoutV2['html'] ?? '') ?: ($layout['html'] ?? ''));
    $docHtml = preg_replace_callback('/\{\{([a-zA-Z0-9_]+)\}\}/', function ($mm) use ($data) {
        $vv = (string) ($data[$mm[1]] ?? '');
        if ($vv === '') { return '<span class="doc-fld">　　　　</span>'; }
        return '<span class="doc-fld">' . htmlspecialchars($vv, ENT_QUOTES) . '</span>';
    }, $docHtml);
    echo '<div class="doc-paper" style="margin:20px auto">' . $docHtml . '</div>';
    echo '<div style="text-align:center;padding:10px 0 30px"><a class="btn" style="padding:8px 22px;background:var(--success);color:var(--white);border-radius:8px;text-decoration:none;cursor:pointer" onclick="window.print()">🖨 打印文档</a></div>';
    echo '</div></div></div></div></div></div>';
    return;
}

/* ---------- 渲染 ---------- */
$dictOpt = function (string $dk, string $cur = '') use ($dicts): string {
    $h = '<option value="">— 请选择 —</option>';
    foreach ($dicts[$dk] ?? [] as $o) {
        $h .= '<option value="' . je($o['code']) . '"' . ($o['code'] === $cur ? ' selected' : '') . '>' . je($o['label']) . '</option>';
    }
    return $h;
};
$fieldInput = function (array $f, string $cur = '', string $pmode = 'write') use ($dictOpt, $dicts, $pdo): string {
    $k = $f['field'];
    if ($pmode === 'hidden') { return ''; }
    $req = (int) ($f['required'] ?? 0) === 1 && $pmode === 'write' ? ' required' : '';
    $maskNote = (int) ($f['mask'] ?? 0) === 1 ? '（🔐涉密）' : '';
    if ($pmode === 'mask') { $maskNote = '（🔐涉密·掩码）'; $cur = $cur === '' ? '' : '****'; }
    $ro = $pmode === 'read' || $pmode === 'mask' ? ' readonly' : '';
    $val = je($cur);
    $reqCls = (int) ($f['required'] ?? 0) === 1 ? 'req' : '';
    switch ($f['ftype'] ?? 'text') {
        case 'textarea':
            $taHtml = '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><textarea class="inp" name="' . je($k) . '" rows="3"' . $req . $ro . '>' . $val . '</textarea></div>';
            if ($pmode === 'write') { $taHtml = '<div class="ast-wrap">' . $taHtml . '<button type="button" class="ast-btn" title="助录词条" onclick="event.preventDefault();astOpen(this)">📌</button></div>'; }
            return $taHtml;
        case 'select': {
            /* 🔖 我的选项 optgroup（千人千面 · 个人私有立即生效；对齐策元 2026-08-18） */
            $myOptHtml = '';
            try {
                $cu = $_SESSION['portal_user'] ?? null;
                if ($cu && $pmode === 'write') {
                    $cuk = (string) ($cu['username'] ?? (string) ($cu['id'] ?? '0'));
                    $pst = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
                    $pst->execute([$cuk, $code, $k]);
                    $myRows = $pst->fetchAll(PDO::FETCH_ASSOC);
                    if ($myRows) {
                        $myOptHtml = '<optgroup label="⭐ 我的选项（个人）">';
                        foreach ($myRows as $mo) {
                            $mv = (string) ($mo['value'] ?? '');
                            $ml = (string) ($mo['label'] !== '' ? $mo['label'] : $mv);
                            $selA = ($cur === $mv) ? ' selected' : '';
                            $myOptHtml .= '<option value="' . je($mv) . '"' . $selA . '>' . je($ml) . '</option>';
                        }
                        $myOptHtml .= '</optgroup>';
                    }
                }
            } catch (Throwable $e) { $myOptHtml = ''; }
            $selHtml = '<select class="sel" name="' . je($k) . '"' . $req . ($pmode !== 'write' ? ' disabled' : '') . '>'
                . $myOptHtml . $dictOpt((string) ($f['dict_key'] ?? ''), (string) $cur) . '</select>';
            if ($pmode === 'write') {
                $selHtml = '<div class="ast-wrap">' . $selHtml
                    . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">➕</button>'
                    . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">🔖</button></div>';
            }
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>' . $selHtml . '</div>';
        }
        case 'bool':
            return '<div class="field"><label>' . je($f['label'] . $maskNote) . '</label><select class="sel" name="' . je($k) . '"' . ($pmode !== 'write' ? ' disabled' : '') . '><option value="0"' . ($cur !== '1' ? ' selected' : '') . '>否</option><option value="1"' . ($cur === '1' ? ' selected' : '') . '>是</option></select></div>';
        case 'date':
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" type="date" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
        case 'number':
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" type="number" step="any" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
        case 'person':
        case 'dept':
            $pt = $f['ftype'] === 'person' ? 'person' : 'dept';
            $isP = $pt === 'person';
            $icon = $isP ? '👤' : '🏛️';
            $ph = $isP ? '选人员' : '选部门';
            // 回显：ID → 名称（person=员工/账号名，dept=组织名）
            $disp = $cur !== '' ? $cur : '';
            if ($cur !== '') {
                $curId = (int) $cur;
                if ($isP) {
                    $nmSt = $pdo->prepare('SELECT COALESCE(e.name, u.display, u.username) FROM portal_users u LEFT JOIN employees e ON e.user_id=u.id WHERE u.id=?');
                    $nmSt->execute([$curId]);
                    $nm = $nmSt->fetchColumn();
                    if ($nm) { $disp = (string) $nm; }
                } else {
                    $nmSt = $pdo->prepare('SELECT name FROM orgs WHERE id=?');
                    $nmSt->execute([$curId]);
                    $nm = $nmSt->fetchColumn();
                    if ($nm) { $disp = (string) $nm; }
                }
            }
            $roBtn = $pmode !== 'write' ? 'disabled style="opacity:.7;cursor:not-allowed"' : 'style="cursor:pointer"';
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>' .
                '<div style="display:flex;gap:6px;align-items:center">' .
                '<button type="button" class="inp" ' . $roBtn . ' onclick="pkOpenField(\'' . $pt . '\',\'' . je($k) . '\')">' . $icon . ' ' . ($disp !== '' ? je($disp) : '🔍 ' . $ph . '…') . '</button>' .
                '<input type="hidden" name="' . je($k) . '" id="pkv_' . je($k) . '" value="' . $val . '">' .
                ($disp !== '' ? '<span style="font-size:11px;color:var(--warm-gray);cursor:pointer" onclick="pkClearField(\'' . je($k) . '\')">✕</span>' : '') .
                '</div></div>';
        case 'richtext':
            $rt = '<div class="field rt-field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>';
            $rt .= '<div class="rt-box" data-field="' . je($k) . '">';
            $rt .= '<div class="rt-bar">';
            $rt .= '<span class="rt-b" data-cmd="bold" title="加粗"><b>B</b></span><span class="rt-b" data-cmd="italic" title="斜体"><i>I</i></span><span class="rt-b" data-cmd="underline" title="下划线"><u>U</u></span><span class="rt-b" data-cmd="strikeThrough" title="删除线"><s>S</s></span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-block="h1">H1</span><span class="rt-b" data-block="h2">H2</span><span class="rt-b" data-block="h3">H3</span><span class="rt-b" data-block="p">正文</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-cmd="insertUnorderedList">• 列表</span><span class="rt-b" data-cmd="insertOrderedList">1. 列表</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-cmd="justifyLeft">左</span><span class="rt-b" data-cmd="justifyCenter">中</span><span class="rt-b" data-cmd="justifyRight">右</span><span class="rt-sep"></span>';
            $rt .= '<select class="rt-size" data-fn="fontsize" title="字号"><option value="">字号</option><option value="12">12</option><option value="14">14</option><option value="16">16</option><option value="18">18</option><option value="20">20</option><option value="24">24</option><option value="28">28</option></select><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-fn="table" title="插入表格">⊞ 表格</span><span class="rt-b" data-fn="link" title="链接">🔗 链接</span><span class="rt-b" data-fn="image" title="图片 URL">🖼 图片</span><span class="rt-b" data-fn="hr" title="分割线">─</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b rt-ph-btn" data-fn="field" title="把表单字段插入文档，打印时自动替换为字段值">📌 插入字段</span>';
            $rt .= '<span class="rt-b" data-fn="polish" title="AI 润色（段落级保结构）">✨ AI 润色</span>';
            $rt .= '<span class="rt-b rt-print" data-fn="print" title="像素级 A4 打印（字段自动替换为表单值）">🖨 打印</span>';
            $rt .= '<span class="rt-b" data-fn="tpl" title="保存/套用模板">📋 模板</span>';
            $rt .= '</div><div class="rt-editor" contenteditable="true"' . ($pmode !== 'write' ? ' contenteditable="false"' : '') . '>' . $cur . '</div>';
            $rt .= '<textarea name="' . je($k) . '" hidden>' . $val . '</textarea></div></div>';
            return $rt;
        default:
            $dHtml = '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
            if ($pmode === 'write') { $dHtml = '<div class="ast-wrap">' . $dHtml . '<button type="button" class="ast-btn" title="助录词条" onclick="event.preventDefault();astOpen(this)">📌</button></div>'; }
            return $dHtml;
    }
};
/* 子表行渲染（有数据的行必填列才校验；空行放行——保存端过滤全空行） */
$subRowHtml = function (array $sd, int $ri, array $rowData = []) use (&$subRowHtml): string {
    $sk = (string) ($sd['key'] ?? '');
    $hasData = false;
    foreach ((array) ($sd['cols'] ?? []) as $c) { if (($rowData[(string) ($c['field'] ?? '')] ?? '') !== '') { $hasData = true; break; } }
    // 📄 分页标记：page_size>0 时非首页行加 st-hide + data-pg
    $pg = (int) ($sd['page_size'] ?? 0);
    $cls = 'st-row';
    $pgAttr = '';
    if ($pg > 0) {
        $pn = intdiv($ri, max(1, $pg));
        $pgAttr = ' data-pg="' . ($pn + 1) . '"';
        if ($pn > 0) { $cls .= ' st-hide'; }
    }
    // 📐 行高（S3）：row_height>0 时单元格定高
    $wH = max(0, (int) ($sd['row_height'] ?? 0));
    $tdH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
    $h = '<tr class="' . $cls . '"' . $pgAttr . '><td class="st-no"' . $tdH . '>' . ($ri + 1) . '</td>';
    foreach ((array) ($sd['cols'] ?? []) as $c) {
        $fk = (string) ($c['field'] ?? '');
        $ct = (string) ($c['ftype'] ?? 'text');
        $req = !empty($c['required']) && $hasData ? ' required' : '';
        if ($ct === 'calc') {
            $expr = htmlspecialchars((string) ($c['expr'] ?? ''), ENT_QUOTES, 'UTF-8');
            $h .= '<td' . $tdH . '><span class="st-calc" data-calc="' . je($fk) . '" data-expr="' . $expr . '" style="display:block;min-height:' . ($wH > 0 ? $wH . 'px' : '26px') . ';line-height:' . ($wH > 0 ? $wH . 'px' : '26px') . '">' . je((string) ($rowData[$fk] ?? '')) . '</span></td>';
            continue;
        }
        $type = $ct === 'number' ? 'number' : ($ct === 'date' ? 'date' : 'text');
        $inpStyle = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
        $h .= '<td' . $tdH . '><input class="inp st-in" type="' . $type . '" step="any" data-f="' . je($fk) . '" name="_subs[' . je($sk) . '][' . $ri . '][' . je($fk) . ']" value="' . je((string) ($rowData[$fk] ?? '')) . '"' . $req . $inpStyle . '></td>';
    }
    $h .= '<td class="st-op"' . $tdH . '><button type="button" class="st-del" title="删除该行" onclick="delRow(this)">✕</button></td></tr>';
    return $h;
};

$statusMsg = isset($_GET['saved']) ? '<div style="background:#EAF3DE;color:#3B6D11;padding:8px 12px;border-radius:8px;font-size:12px;margin-bottom:12px">✅ 已保存</div>' : (isset($_GET['err']) ? '<div style="background:#FCEBEB;color:var(--red-2);padding:8px 12px;border-radius:8px;font-size:12px;margin-bottom:12px">⚠️ ' . htmlspecialchars((string) $_GET['err'], ENT_QUOTES, 'UTF-8') . '</div>' : '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/css/controls.css?v=<?= filemtime(__DIR__.'/assets/css/controls.css') ?>">
<script src="/assets/js/qrcode.min.js"></script>
<script src="/assets/js/jsqr.js"></script>
<script src="/assets/picker.js"></script>
<title>📝 <?= je($form['name']) ?> · 鲜锋业务表单</title>
<link rel="stylesheet" href="/assets/form.css?v=<?= filemtime(__DIR__.'/assets/form.css') ?>">
<link rel="stylesheet" href="/assets/smart-entry.css?v=<?= filemtime(__DIR__.'/assets/smart-entry.css') ?>">
<style>
/* 📌 助录词条 / ➕ 枚举申请 / 🔖 我的选项（同步智味 2026-08-20） */
.ast-wrap{position:relative;display:flex;align-items:center;gap:4px}
.ast-wrap .inp,.ast-wrap select.sel{flex:1}
.ast-btn{border:1px solid #D8E6F5;background:#E6F1FB;color:var(--brand2);border-radius:7px;width:26px;height:26px;line-height:1;font-size:13px;cursor:pointer;flex-shrink:0}
.ast-btn:hover{background:var(--brand2);color:var(--white)}
@media print{
  <?= $printCss !== '' ? $printCss . "\n" : '' ?>
  .print-hd{display:flex;position:fixed;top:3mm;left:12mm;right:12mm;height:7mm;align-items:center;justify-content:space-between;font-size:9pt;color:#2C2C2A;border-bottom:.3mm solid #BBB;z-index:99}
  .print-ft{display:flex;position:fixed;bottom:3mm;left:12mm;right:12mm;height:7mm;align-items:flex-end;justify-content:space-between;font-size:9pt;color:#444;z-index:99}
  .print-ft .pg::after{content:counter(page)}
  <?php if (!empty($printCfg['one_page'])): ?>.biz-main,.card{break-inside:avoid}<?php endif; ?>
  .biz-side,.ai-bar,.biz-tabs,.top .badge,.code-tip,.bf2-t,#flow-comment,#flow-seal,.op,.btn-p,.btn{display:none!important}
  .biz-foot{border:none!important;box-shadow:none!important;padding:0!important;break-inside:avoid}
  .card,.biz-main{border:none!important;box-shadow:none!important}
  body{background:var(--white)}
  .wrap{max-width:100%}
  /* 📋 子表打印：多页渲染——全量展开（去滚动/分页）、行不截断、表头每页重复 */
  .subcard,.sub-wrap,.sub-scroll{max-height:none!important;overflow:visible!important}
  .st-hide{display:table-row!important}
  .st-pagebar{display:none!important}
  .subtable tr{break-inside:avoid;page-break-inside:avoid}
  .subtable thead{display:table-header-group}
  .subtable th{background:var(--white)!important}
}
</style>
</head>
<body data-user="<?= je((string) ($user['username'] ?? '')) ?>">
<?php if ($printHd !== ''): ?><div class="print-hd"><span><?= $printHd ?></span></div><?php endif; ?>
<?php if ($printFt !== ''): ?><div class="print-ft"><?= $printFt ?></div><?php endif; ?>
<div class="wrap">
  <div class="top">
    <h1>📝 <?= je($form['name']) ?></h1>
    <span class="badge"><?= je($entity) ?></span>
    <span style="flex:1"></span>
  </div>
  <?= $statusMsg ?>
  <?php if ($hasCode && $curCode !== ''): ?>
  <div class="codebar">
    <span class="code-badge">🏷️ <?= je($curCode) ?></span>
    <span class="code-tip">单据编码 · 保存后自动生成 · 扫码直达</span>
    <span style="flex:1"></span>
    <div class="qr-wrap" id="qr-box"></div>
  </div>
  <script>try{ new QRCode(document.getElementById('qr-box'), {text:'<?= je($qrUrl) ?>', width:84, height:84, correctLevel:QRCode.CorrectLevel.M}); }catch(e){}</script>
  <?php endif; ?>
  <div class="biz">
    <?php if ($showTabs): ?>
    <!-- M4 多页签：📄 发起表单 + 📋 各节点表单（一流程多表单） -->
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;padding:8px 10px;background:#F7F6F2;border:1px solid var(--line);border-radius:10px">
      <?php foreach ($flowTabs as $i => $tab): ?>
      <button type="button" class="ftab<?= $i === 0 ? ' on' : '' ?>" data-tab="<?= je($tab['key']) ?>" data-node="<?= (int) ($tab['node_id'] ?? 0) ?>" onclick="flowTab(this)" style="padding:6px 14px;border-radius:8px;border:1px solid transparent;background:transparent;cursor:pointer;font-size:12px;color:var(--sub);<?= $i === 0 ? 'background:var(--brand2);color:var(--white)' : '' ?>"><?= je($tab['label']) ?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div id="tab-main">
    <!-- 🧱 左栏：记录列表导航 -->
    <div class="biz-side">
      <div class="bs-head">📋 记录导航 <span style="flex:1"></span><span style="font-size:10.5px;color:var(--warm-gray)"><?= count($records) ?> 条</span></div>
      <div class="bs-filters">
        <input id="bs-kw" placeholder="🔍 搜索…" oninput="bsFilter()">
        <?php if (!empty($dicts) && $listFields): $firstSel = null; foreach ($listFields as $lf) { $lfm = $fmap[$lf] ?? null; if ($lfm && ($lfm['dict_key'] ?? '') !== '' && !$firstSel) { $firstSel = $lfm; } } ?>
          <?php if ($firstSel): ?>
          <select id="bs-cat" onchange="bsFilter()">
            <option value="">全部</option>
            <?php foreach ($dicts[$firstSel['dict_key']] ?? [] as $o): ?><option value="<?= je($o['code']) ?>"><?= je($o['label']) ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="bs-list" id="bs-list">
        <?php foreach ($records as $r): $rData = json_decode((string) $r['data_json'], true) ?: []; ?>
          <div class="bs-item<?= $editRec && (int) $editRec['id'] === (int) $r['id'] ? ' on' : '' ?>" data-kw="<?= je(mb_strtolower(implode(' ', array_filter(array_values($rData), 'is_scalar')))) ?>" data-cat="<?= je((string) ($rData[$firstSel['field'] ?? ''] ?? '')) ?>" onclick="bsPick(<?= (int) $r['id'] ?>)">
            <div class="bi-t"><?= je((string) (($rData['code'] ?? '') ?: ($rData[$listFields[0] ?? ''] ?? ('#' . (int) $r['id'])))) ?></div>
            <div class="bi-s"><?= je((string) (($rData[$listFields[1] ?? ''] ?? '') ?: ('更新 ' . (string) $r['updated_at']))) ?><?= $r['created_by'] ? ' · ' . je((string) $r['created_by']) : '' ?></div>
          </div>
        <?php endforeach; ?>
        <?php if (!$records): ?><div style="padding:20px;text-align:center;color:var(--warm-gray);font-size:12px">暂无记录<br>右侧新建第一条</div><?php endif; ?>
      </div>
      <div class="bs-new">
        <?php if ($editRec): ?><a class="btn gray" style="width:100%;text-align:center" href="/form.php?f=<?= je($code) ?>">＋ 新建记录</a>
        <?php else: ?><div style="font-size:11px;color:var(--warm-gray);text-align:center">🖱 点列表项编辑 · 💬 评论</div><?php endif; ?>
      </div>
    </div>
    <!-- 🧱 右区：页签 + 主体 + 流转 -->
    <div class="biz-main<?= ($offX != 0.0 || $offY != 0.0) ? ' print-offset' : '' ?>">
    <!-- 📑 功能页签（分区级） -->
    <?php $secCount = 0; foreach ($layout as $sec) { $subSecs = (array) ($sec['subs'] ?? []); $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); })); if (!$subSecs && !$secFields) { continue; } if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; } $secCount++; } ?>
    <?php if ($secCount > 1): ?>
    <div class="biz-tabs" id="biz-tabs">
      <?php $si = 0; foreach ($layout as $sec): $subSecs = (array) ($sec['subs'] ?? []); $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); })); if (!$subSecs && !$secFields) { continue; } if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; } ?>
        <span class="biz-tab<?= $si === 0 ? ' active' : '' ?>" data-i="<?= $si ?>" onclick="bizTab(<?= $si ?>)"><?= je((string) ($sec['title'] ?? '分区')) ?><span class="bt-badge" data-badge="<?= $si ?>">0</span></span>
      <?php $si++; endforeach; ?>
    </div>
    <?php endif; ?>
    <!-- 📊 关注分析条 -->
    <div class="biz-focus" id="biz-focus"></div>
    <!-- 表单主体 -->
    <div class="card">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px"><h2 style="flex:1;margin-bottom:0;border:none;padding:0"><?= $editRec ? '✏️ 编辑记录' : '＋ 新增记录' ?></h2></div>
      <?php /* 🧬 SmartEntry 组件注入：字段清单（SE_CFG）+ 表单码（ai-bar 按钮走组件：拍照/文本提取 + 语音转写窗） */
      if (class_exists('SmartEntry', false)) {
          $smartFields = [];
          $smartDom = ['TY' => '通用', 'RD' => '研发', 'PO' => '采购', 'QM' => '质量', 'MM' => '库存', 'PP' => '生产', 'SD' => '销售', 'FC' => '财务', 'BS' => '系统'];
          foreach ($fields as $sf) {
              $sft = (string) ($sf['ftype'] ?? ($sf['data_type'] ?? 'text'));
              if (!in_array($sft, ['text', 'number', 'select', 'date', 'textarea', 'tel', 'email'], true)) { continue; }
              $smartFields[] = ['name' => (string) $sf['field'], 'label' => (string) ($sf['label'] ?? $sf['field']), 'type' => $sft, 'g' => (string) ($smartDom[$sf['domain'] ?? ''] ?? ($sf['domain'] ?? ''))];
          }
          echo SmartEntry::renderBar(['form_code' => $code, 'fields' => $smartFields, 'bare' => true]);
          echo '<script>window.SE_FORM_CODE=' . json_encode($code, JSON_UNESCAPED_UNICODE) . ';</script>';
      }
      ?>
      <div class="ai-bar">
        <span class="ai-t">🤖 AI 辅助录入</span>
        <button type="button" class="ai-btn b" onclick="SE.extract('image')">📷 拍照提取</button>
        <button type="button" class="ai-btn" onclick="SE.voiceDraft('')">🎤 语音转写</button>
        <button type="button" class="ai-btn c" onclick="SE.extract('text')">📄 文本提取</button>
        <button type="button" class="ai-btn" onclick="aiAssist()">🧠 AI 填充</button>
        <?php if ($flowAiKit): ?>
        <button type="button" class="ai-btn" style="background:#E5F2E9;border-color:#BBD8C4" onclick="aiNodeKit()">🤖 节点AI录入</button>
        <span style="font-size:11px;color:#3B6D11"><?= je('此节点需录入：' . str_replace(',', '、', trim((string) $flowAiKit['fields']))) ?></span>
        <?php endif; ?>
        <span class="ai-status" id="ai-status"></span>
        <input type="file" id="ai-file" accept="image/*" capture="environment" style="display:none">
      </div>
      <form method="post" action="/form.php?f=<?= je($code) ?>" id="form"<?= !empty($printCfg['paper_controls']) ? ' class="f-paper"' : '' ?> onsubmit="return window.fdSubmit ? fdSubmit() : syncRtAll()">
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="edit_id" value="<?= $editRec ? $editRec['id'] : 0 ?>">
      <?php if ($layoutV2):
          // v2 布局：html + 控件注入渲染（所见即所得设计器的产物）
          $v2Html = FormVars::resolve($layoutV2['html'], FormVars::makeCtx($me ?? null, $data ?? [], []));
          // 布局规范（老路 2026-08-16）：legacy 结构（每字段 f-row）自动转 grid（PC4/平板2/手机1）
          if (strpos($v2Html, 'f-row') !== false) {
              $v2Html = str_replace('<fieldset class="f-section"', '<fieldset class="f-section f-grid"', $v2Html);
          }
          // 净化设计器标记（容器展开结构里的放置槽/标签/删除按钮 → 表单页不出现）
          $v2Html = preg_replace('#<span class="fd-slot"[^>]*>.*?</span>#s', '', $v2Html);
          $v2Html = preg_replace('#<span class="fd-(tag|del|dup)"[^>]*>.*?</span>#s', '', $v2Html);
          echo FormLayout::injectControls($v2Html, $layoutV2['controls'], function ($cid, $ctl) use ($data, $code, $flowNodeCtl, $editRec, $printMode, $printCfg, $dicts, $pdo) {
              $v = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
              /* 录入控件规范（老路 2026-08-16）：主数据字段 select + dict_key → 选项从字典注入
                 （智味同步 2026-08-20：v2 select 控件用 dict 键引用字典，dict/dict_key 双兼容） */
              if (($ctl['type'] ?? '') === 'select' && empty($ctl['options'])) {
                  $dk = (string) ($ctl['dict'] ?? ($ctl['dict_key'] ?? ''));
                  if ($dk !== '' && isset($dicts[$dk])) {
                      $ctl['options'] = array_map(function ($d) { return ['value' => (string) ($d['code'] ?? ''), 'label' => (string) ($d['label'] ?? '')]; }, $dicts[$dk]);
                  }
              }
              /* 🔖 我的选项 optgroup（千人千面 · 个人私有立即生效；对齐策元 2026-08-18） */
              $myOptHtml = '';
              try {
                  $cu = $_SESSION['portal_user'] ?? null;
                  if ($cu && ($ctl['type'] ?? '') === 'select' && empty($ctl['readonly']) && !$editRec) {
                      $cuk = (string) ($cu['username'] ?? (string) ($cu['id'] ?? '0'));
                      $pst = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
                      $pst->execute([$cuk, $code, (string) ($ctl['name'] ?? '')]);
                      $myRows = $pst->fetchAll(PDO::FETCH_ASSOC);
                      if ($myRows) {
                          $myOptHtml = '<optgroup label="⭐ 我的选项（个人）">';
                          foreach ($myRows as $mo) {
                              $mv = (string) ($mo['value'] ?? '');
                              $ml = (string) ($mo['label'] !== '' ? $mo['label'] : $mv);
                              $selA = ($v === $mv) ? ' selected' : '';
                              $myOptHtml .= '<option value="' . je($mv) . '"' . $selA . '>' . je($ml) . '</option>';
                          }
                          $myOptHtml .= '</optgroup>';
                      }
                  }
              } catch (Throwable $e) { $myOptHtml = ''; }
              if ($myOptHtml !== '') { $ctl['options_html'] = $myOptHtml; }
              $ctl['id'] = (string) ($ctl['name'] ?? $cid);
              /* G3 节点字段态：审批视图中当前节点控制显隐/只读/可编辑 */
              if ($flowNodeCtl) {
                  $fieldName = (string) ($ctl['name'] ?? '');
                  $hiddenList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['hidden_fields'] ?? ''))));
                  $roList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['readonly_fields'] ?? ''))));
                  $editList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['edit_fields'] ?? ''))));
                  if (in_array($fieldName, $hiddenList, true)) { return ''; }           // 隐藏：不渲染
                  if (in_array($fieldName, $roList, true)) { $ctl['readonly'] = 1; }     // 只读
                  if ($editList && !in_array($fieldName, $editList, true)) { $ctl['readonly'] = 1; } // 定义了可编辑集 → 其余只读
              }
              // 栅格宽度：控件 width 属性 → 容器 flex（表格模板内锚点不受影响，td 定宽）
              $wFlex = ['1/1' => '100%', '1/2' => 'calc(50% - 6px)', '1/3' => 'calc(33.33% - 8px)', '2/3' => 'calc(66.66% - 8px)', '1/4' => 'calc(25% - 9px)', '3/4' => 'calc(75% - 9px)'];
              $w = $wFlex[(string) ($ctl['width'] ?? '1/1')] ?? '100%';
              /* M3 主子表：subtable 控件行数据（独立子表优先，否则内嵌 _subs） */
              if ($ctl['type'] === 'subtable') {
                  $sk = (string) ($ctl['name'] ?? $cid);
                  $tbl = (string) ($ctl['table'] ?? '');
                  $subRows = [];
                  if ($tbl !== '' && SubTableService::validateTable($tbl) && $editRec) {
                      $subRows = SubTableService::readRows($tbl, (int) $editRec['id']);
                      if ($subRows) { $ctl['readonly'] = 0; } // 独立表行回显可编辑（新行走 _subs）
                  } elseif ($editRec) {
                      $subRows = (array) (($editRec['data']['_subs'][$sk] ?? []) ?: []);
                  }
                  if (!$subRows) { $subRows = [[]]; }
                  $v = json_encode($subRows, JSON_UNESCAPED_UNICODE);
              }
              $html = FormControls::render($ctl['type'], $ctl, $v);
              /* 🧬 智能录入三件套（同步智味 2026-08-20 · 千人千面）：📌助录词条 / ➕枚举申请 / 🔖我的选项
                 —— 只读/打印/隐藏态不加按钮；text/textarea 助录 + select 枚举 */
              $isRo = !empty($ctl['readonly']) || !empty($printMode) || ($flowNodeCtl && !empty($flowNodeCtl['readonly_fields']));
              if (!$isRo && !$editRec) {
                  if (($ctl['type'] ?? '') === 'select') {
                      $html = '<div class="ast-wrap">' . $html
                          . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">➕</button>'
                          . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">🔖</button></div>';
                  } elseif (in_array($ctl['type'] ?? '', ['text', 'textarea'], true)) {
                      $html = '<div class="ast-wrap">' . $html
                          . SmartEntry::renderFieldBtn((string) ($ctl['name'] ?? ''), (string) ($ctl['label'] ?? ''))
                          . '<button type="button" class="ast-btn" title="助录词条" onclick="event.preventDefault();astOpen(this)">📌</button></div>';
                  }
              }
              /* 🧾 打印预览（?print=1）原生 span 化：控件值用纯文本 span 输出（老路原生规范）
                 —— select/radio/date 等显示文本而非控件；空值不输出；继承单元格样式 */
              if (($printMode ?? false) && $ctl['type'] !== 'subtable'
                  && !in_array($ctl['type'], ['qrcode', 'barcode', 'signature', 'image', 'richtext'], true)) {
                  $pv = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
                  if ($ctl['type'] === 'bool') { $pv = ($pv !== '' && $pv !== '0') ? '是' : '否'; }
                  if ($ctl['type'] === 'select' || $ctl['type'] === 'radio') {
                      foreach ((array) ($ctl['options'] ?? []) as $o) {
                          $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                          if ($ov === $pv) { $pv = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov; break; }
                      }
                  }
                  if ($pv === '') { return ''; }
                  /* 🎯 套打坐标模式：值按控件 X/Y mm 绝对定位打印（预印纸只打数据不打线） */
                  $oc = (int) (($printCfg['overlay_coord'] ?? 0) ?: 0);
                  if ($oc && !empty($ctl['x_mm']) && !empty($ctl['y_mm'])) {
                      $xmm = (float) $ctl['x_mm']; $ymm = (float) $ctl['y_mm'];
                      return '<span class="f-pv f-oc" data-field="' . je((string) ($ctl['name'] ?? $cid)) . '" style="position:absolute;left:' . $xmm . 'mm;top:' . $ymm . 'mm;margin:0;padding:0">' . htmlspecialchars($pv, ENT_QUOTES) . '</span>';
                  }
                  return '<span class="f-pv" data-field="' . je((string) ($ctl['name'] ?? $cid)) . '">' . htmlspecialchars($pv, ENT_QUOTES) . '</span>';
              }
              // F8 智能检索输入框（历史联想）+ 数据源下拉（表单字段/字典）
              if ($ctl['type'] === 'text' && !empty($ctl['smart'])) {
                  $html = '<span class="f-smart-wrap" data-field="' . je((string) $ctl['name']) . '">' . $html . '</span>';
              } elseif ($ctl['type'] === 'select' && !empty($ctl['data_source'])) {
                  $html = '<span class="f-ds-wrap" data-ds="' . je((string) $ctl['data_source']) . '" data-code="' . je($code) . '">' . $html . '</span>';
              }
              if (!empty($ctl['fetch_fill'])) {
                  $html = '<span data-fetch-fill="' . je((string) $ctl['fetch_fill']) . '">' . $html . '</span>';
              }
              if (!empty($ctl['fetch_fill'])) {
                  $html = '<span data-fetch-fill="' . je((string) $ctl['fetch_fill']) . '">' . $html . '</span>';
              }
              $span2 = (($ctl['type'] ?? '') === 'textarea') ? ' f-span2' : '';
              return '<div class="f-ctl-cell' . $span2 . '" style="flex:0 0 ' . $w . ';min-width:170px">' . $html . '</div>';
          });
          $v2Css = (string) ($layoutV2['css'] ?? '');
          echo $v2Css !== '' ? '<style>' . $v2Css . '</style>' : '';
          /* F5/F6：条件逻辑 rules + FormBridge JS 引擎（script 脚本 Function 包裹执行） */
          $v2Script = (string) ($layoutV2['script'] ?? '');
          echo '<script>
var FORM_RULES = ' . json_encode($layoutV2['rules'], JSON_UNESCAPED_UNICODE) . ';
function fdEval(op,a,e){
  switch(op){
    case "eq": return String(a)===String(e);
    case "neq": return String(a)!==String(e);
    case "contains": return String(a).indexOf(String(e))>=0;
    case "empty": return String(a==null?"":a).trim()==="";
    case "not_empty": return String(a==null?"":a).trim()!=="";
    case "gt": return parseFloat(a)>parseFloat(e);
    case "lt": return parseFloat(a)<parseFloat(e);
  } return false;
}
function fdApplyRules(){
  FORM_RULES.forEach(function(r){
    var wf=document.getElementById(r.when.field), tf=document.getElementById(r.then.target);
    if(!wf||!tf) return;
    var hit=fdEval(r.when.op, wf.value, r.when.value);
    var cell=tf.closest(".f-ctl-cell")||tf;
    if(r.then.action==="show"){ cell.style.display=hit?"":"none"; }
    else if(r.then.action==="hide"){ cell.style.display=hit?"none":""; }
    else if(r.then.action==="required"){ tf.required=!!hit; }
    else if(r.then.action==="readonly"){ tf.readOnly=!!hit; }
    else if(r.then.action==="disabled"){ tf.disabled=!!hit; }
    else if(r.then.action==="set_value"){ if(hit){ tf.value=r.then.value||""; tf.dispatchEvent(new Event("change")); } }
    else if(r.then.action==="clear_value"){ if(hit){ tf.value=""; tf.dispatchEvent(new Event("change")); } }
  });
}
var Form = {
  get:function(id){var el=document.getElementById(id);return el?el.value:"";},
  set:function(id,v){var el=document.getElementById(id);if(el){el.value=v;el.dispatchEvent(new Event("change"));}},
  onChange:function(id,fn){var el=document.getElementById(id);if(el)el.addEventListener("change",fn);},
  show:function(id){var el=document.getElementById(id);var c=el&&el.closest(".f-ctl-cell");if(c)c.style.display="";},
  hide:function(id){var el=document.getElementById(id);var c=el&&el.closest(".f-ctl-cell");if(c)c.style.display="none";},
  required:function(id,b){var el=document.getElementById(id);if(el)el.required=!!b;},
  readonly:function(id,b){var el=document.getElementById(id);if(el)el.readOnly=!!b;},
  values:function(){var o={};document.querySelectorAll("input,select,textarea").forEach(function(el){if(el.name)o[el.name]=el.value;});return o;},
  onSubmit:null,
  submit:function(){return Form.onSubmit?Form.onSubmit():true;}
};
function fdSubmit(){ return Form.submit()===false ? false : true; }
document.querySelectorAll("#form input,#form select,#form textarea").forEach(function(el){el.addEventListener("change",fdApplyRules);});
fdApplyRules();
' . ($v2Script !== '' ? 'try{new Function("Form","fdApplyRules",' . json_encode($v2Script) . ')(Form,fdApplyRules);}catch(e){console.error("form script",e);}' : '') . '
/* 🪝 P1-8 生命周期钩子：挂载后 onMount / 尺寸变化 onResize（脚本里定义 Form.onMount/Form.onResize 即生效） */
if(typeof Form.onMount==="function"){ try{ Form.onMount(); }catch(e){ console.error("form onMount",e); } }
window.addEventListener("resize", function(){ if(typeof Form.onResize==="function"){ try{ Form.onResize(); }catch(e){} } });
</script>';
      else: ?>
      <?php $si2 = 0; foreach ($layout as $sec):
          $subSecs = (array) ($sec['subs'] ?? []);
          $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); }));
          if (!$subSecs && !$secFields) { continue; }
          if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; }
      ?>
      <div class="biz-sec<?= $si2 === 0 ? ' active' : '' ?>" data-i="<?= $si2 ?>" data-title="<?= je((string) ($sec['title'] ?? '')) ?>" data-nfields="<?= count($secFields) + count((array) $subSecs) ?>">
        <div style="font-size:12px;font-weight:500;color:var(--brand2);margin-bottom:8px">▍<?= je((string) ($sec['title'] ?? '未命名分区')) ?></div>
        <?php $si2++; ?>
        <?php foreach ($subSecs as $sb):
            $sd = $subMap[(string) ($sb['key'] ?? '')] ?? null;
            if (!$sd) { continue; }
            $stKey = (string) $sd['key'];
            $stRows = $editRec ? (array) (($editRec['data']['_subs'][$stKey] ?? []) ?: []) : [];
            if (!$stRows) { $stRows = [[]]; }
            $stPg = (int) ($sd['page_size'] ?? 0);
            $stSumPos = (string) ($sd['sum_pos'] ?? 'bottom');
            $stSumCols = [];
            foreach ((array) ($sd['cols'] ?? []) as $c) { if (!empty($c['sum'])) { $stSumCols[] = (string) ($c['field'] ?? ''); } }
            $stMaxRows = max(0, (int) ($sd['max_rows'] ?? 500));
            $stW = max(0, (int) ($sd['row_height'] ?? 0));
        ?>
        <div class="subcard" data-sub="<?= je($stKey) ?>"<?php if ($stPg > 0): ?> data-pg-size="<?= $stPg ?>"<?php endif; ?><?php if ($stSumCols): ?> data-sums="<?= je(implode(',', $stSumCols)) ?>"<?php endif; ?><?php if ($stSumPos !== 'bottom'): ?> data-sum-pos="<?= je($stSumPos) ?>"<?php endif; ?><?php if ($stMaxRows > 0): ?> data-max-rows="<?= $stMaxRows ?>"<?php endif; ?>>
          <div class="sub-head">📋 <?= je((string) ($sd['name'] ?? '明细')) ?><span class="sub-tip">可添加多行 · 行内自动计算<?php $stMh = (int) ($sd['max_height'] ?? 360); if ($stMh > 0): ?> · 超高滚动<?php endif; ?><?php if ($stPg > 0): ?> · 每页 <?= $stPg ?> 行<?php endif; ?><?php if ($stSumPos === 'top'): ?> · 汇总置顶<?php elseif ($stSumPos === 'page'): ?> · 每页小计<?php endif; ?></span></div>
          <div class="sub-wrap<?= $stMh > 0 ? ' sub-scroll' : '' ?>"<?php if ($stMh > 0): ?> style="max-height:<?= $stMh ?>px"<?php endif; ?>>
          <table class="subtable">
            <thead><tr>
              <th class="st-no">#</th>
              <?php foreach ((array) ($sd['cols'] ?? []) as $c): ?>
                <th style="min-width:<?= (int) ($c['width'] ?? 140) ?>px"><?= je((string) ($c['label'] ?? '')) ?><?= !empty($c['required']) ? ' <b style="color:var(--red-2)">*</b>' : '' ?></th>
              <?php endforeach; ?>
              <th class="st-op">操作</th>
            </tr></thead>
            <?php if ($stSumPos === 'top' && $stSumCols): ?>
            <tr class="st-sumrow-top" style="background:#FAEEDA;font-size:12px;color:var(--amber);font-weight:500">
              <td class="st-no"></td>
              <?php foreach ((array) ($sd['cols'] ?? []) as $c): $fk2 = (string) ($c['field'] ?? ''); ?>
                <?php if ($fk2 !== '' && !empty($c['sum'])): ?><td><b class="st-sum st-sum-top" data-sum="<?= je($fk2) ?>">0</b></td><?php else: ?><td></td><?php endif; ?>
              <?php endforeach; ?>
              <td class="st-op"></td>
            </tr>
            <?php endif; ?>
            <tbody class="st-body" data-sub="<?= je($stKey) ?>">
              <?php foreach ($stRows as $ri => $row): ?>
                <?= $subRowHtml($sd, $ri, is_array($row) ? $row : []) ?>
              <?php endforeach; ?>
            </tbody>
            <tfoot class="st-foot"><tr>
              <td colspan="<?= count((array) ($sd['cols'] ?? [])) + 1 ?>" style="padding:8px 10px">
                <button type="button" class="st-add" onclick="addRow(this)">＋ 添加行</button>
                <span class="st-sums">
                <?php foreach ((array) ($sd['cols'] ?? []) as $c): if (!empty($c['sum'])): ?>
                  <span><?= je((string) ($c['label'] ?? '')) ?>：<b class="st-sum" data-sum="<?= je((string) ($c['field'] ?? '')) ?>">0</b></span>
                <?php endif; endforeach; ?>
                </span>
              </td>
            </tr></tfoot>
          </table>
          </div>
          <?php if ($stPg > 0): $stTot = count($stRows); $stPages = max(1, (int) ceil($stTot / max(1, $stPg))); ?>
          <div class="st-pagebar">
            <button type="button" class="st-pg-btn st-pg-prev" onclick="stPage(this,-1)"<?= $stPages <= 1 ? ' disabled' : '' ?>>‹ 上一页</button>
            <span class="st-pg-info">第 <b class="st-pg-cur">1</b> / <b class="st-pg-tot"><?= $stPages ?></b> 页 · 共 <b class="st-pg-rows"><?= $stTot ?></b> 行</span>
            <button type="button" class="st-pg-btn st-pg-next" onclick="stPage(this,1)"<?= $stPages <= 1 ? ' disabled' : '' ?>>下一页 ›</button>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php
        $eqMode = (string) ($sec['cols'] ?? '') === 'eq';
        $fcur = function (array $f) use ($editRec, $entity, $user): array {
            $v = $editRec ? (string) ($editRec['data'][$f['field']] ?? '') : '';
            return [$v, Perm::fieldMode($entity, (string) $f['field'], $user)];
        };
        if ($eqMode) {
            $eqRows = []; $buf = [];
            foreach ($secFields as $f) {
                if (($f['ftype'] ?? '') === 'textarea') {
                    $take = array_splice($buf, 0, 2);
                    $eqRows[] = ['pair', $take, $f];
                } else { $buf[] = $f; }
            }
            while (count($buf) >= 2) { $eqRows[] = ['two', array_splice($buf, 0, 2)]; }
            if ($buf) { $eqRows[] = ['one', $buf]; }
            foreach ($eqRows as $er) {
                if ($er[0] === 'pair') {
                    echo '<div class="eq-row"><div class="eq-left">';
                    foreach ($er[1] as $f) { $fc = $fcur($f); echo $fieldInput($f, $fc[0], $fc[1]); }
                    $fc2 = $fcur($er[2]);
                    echo '</div><div class="eq-right">' . $fieldInput($er[2], $fc2[0], $fc2[1]) . '</div></div>';
                } elseif ($er[0] === 'two') {
                    echo '<div class="eq-two">';
                    foreach ($er[1] as $f) { $fc = $fcur($f); echo $fieldInput($f, $fc[0], $fc[1]); }
                    echo '</div>';
                } else {
                    $fc = $fcur($er[1][0]); echo '<div class="eq-one">' . $fieldInput($er[1][0], $fc[0], $fc[1]) . '</div>';
                }
            }
        } else {
            echo '<div class="grid">';
            foreach ($secFields as $f) {
                $fc = $fcur($f);
                echo '<div class="' . ((int) ($sec['cols'] ?? 2) === 1 ? 'full' : '') . '">' . $fieldInput($f, $fc[0], $fc[1]) . '</div>';
            }
            echo '</div>';
        }
        ?>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
      <div style="margin-top:14px">
        <?php if ($editRec): ?><a class="btn gray" href="/form.php?f=<?= je($code) ?>">取消编辑</a><?php endif; ?>
        <button class="btn btn-p" type="submit"><?= je((string) ($form['submit_label'] ?: '保存')) ?></button>
      </div>
    </form>
  </div>
  <!-- 🔄 底部：流转过程（审批轨迹 + 批复意见，电子签字替代人工签字）+ 评论入口 -->
  <div class="biz-foot">
    <?php if ($editRec): $relUp = []; $relDown = [];
      try {
        require_once __DIR__ . '/app/Services/LineageService.php';
        $relQ = LineageService::query('form:' . $code, (string) $editRec['id']);
        $relUp = $relQ['upstream'] ?? [];
        $relDown = $relQ['downstream'] ?? [];
      } catch (Throwable $e) {}
    ?>
    <?php if ($relUp || $relDown): ?>
    <!-- 📎 相关单据（上下游血缘闭环 · 2026-08-16） -->
    <div style="margin-bottom:12px;padding:10px 12px;background:#FAFBFA;border:1px solid var(--line);border-radius:10px;font-size:12px">
      <div style="font-weight:600;color:var(--brand);margin-bottom:6px">📎 相关单据</div>
      <?php if ($relUp): ?>
      <div style="margin-bottom:5px"><span style="color:var(--sub);font-size:11px">⬆ 上游来源：</span>
        <?php foreach ($relUp as $u): ?><a class="rel-item" style="margin-right:10px;color:var(--brand2)" href="/form.php?f=<?= je(preg_replace('/^form:/', '', (string) $u['from_type'])) ?>&id=<?= (int) $u['from_id'] ?>"><?= je($u['from_name']) ?></a><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($relDown): ?>
      <div><span style="color:var(--sub);font-size:11px">⬇ 下游影响：</span>
        <?php foreach ($relDown as $d): ?><a class="rel-item" style="margin-right:10px;color:var(--brand2)" href="/form.php?f=<?= je(preg_replace('/^form:/', '', (string) $d['to_type'])) ?>&id=<?= (int) $d['to_id'] ?>"><?= je($d['to_name']) ?></a><?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; endif; ?>
    <div class="bf2-t">🔄 流转过程
      <?php if ($editRec): ?>
      <button class="btn" style="margin-left:10px;padding:3px 12px;border:none;border-radius:8px;background:#E1F5EE;color:var(--brand);cursor:pointer;font-size:11px" onclick="aiReview()">🤖 AI 审批助手（风险识别）</button>
      <?php endif; ?>
    </div>
    <div style="font-size:12px;color:var(--sub);display:flex;align-items:center;gap:8px;flex-wrap:wrap">
      <span>📌 状态：<b id="flow-status" style="color:<?= $flowInfo ? ($flowInfo['status'] === 'approved' ? 'var(--brand)' : ($flowInfo['status'] === 'rejected' ? 'var(--red-2)' : 'var(--brand2)')) : 'var(--gray-3)' ?>"><?= $flowInfo ? ($flowInfo['status'] === 'pending' ? '审批中（' . je($flowCurNode) . '）' : ($flowInfo['status'] === 'approved' ? '✅ 已通过' : '❌ 已驳回')) : ($editRec ? '草稿' : '—') ?></b></span>
      <span style="color:#E0E0DC">|</span>
      <span>👤 创建：<?= $editRec ? je((string) $editRec['created_by']) : '—' ?> · <?= $editRec ? je((string) $editRec['created_at']) : '' ?></span>
      <span style="flex:1"></span>
      <?php if ($editRec): ?>
      <a class="op" style="cursor:pointer" onclick="openComments(<?= (int) $editRec['id'] ?>, '<?= je((string) (($editRec['data']['code'] ?? '') ?: ('#' . (int) $editRec['id']))) ?>')">💬 评论（小星星）</a>
      <a class="op" style="cursor:pointer" onclick="window.print()" title="打印（含审批轨迹/印章/二维码）">🖨 打印</a>
      <?php else: ?><span style="font-size:11px;color:var(--warm-gray)">保存后可评论/流转/打印</span><?php endif; ?>
    </div>
    <?php if ($flowNodes): ?>
    <!-- 节点链：当前步骤高亮 -->
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:10px">
      <?php foreach ($flowNodes as $ni => $n): $isCur = $flowInfo && (int) $n['step'] === (int) $flowInfo['current_step'] && $flowInfo['status'] === 'pending'; ?>
      <span style="padding:3px 12px;border-radius:12px;font-size:11px;background:<?= $isCur ? 'var(--brand2)' : 'var(--cream)' ?>;color:<?= $isCur ? 'var(--white)' : 'var(--gray-4)' ?>"><?= ($ni + 1) ?> <?= je((string) ($n['node_name'] ?? '')) ?></span>
      <?php if ($ni < count($flowNodes) - 1): ?><span style="color:#C9C7BF">→</span><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($flowInfo && $flowInfo['status'] === 'pending' && $flowNodeCtl && !$flowHasAssignee): ?>
    <!-- #16 当前节点无审批人告警（发起人未挂业务域角色等） -->
    <div style="margin-top:10px;background:#FDF3E3;border:1px solid #E8C37E;color:#8A6116;border-radius:10px;padding:10px;font-size:12px;line-height:1.7">
      ⚠️ 当前节点「<b><?= je($flowCurNode) ?></b>」<b>无审批人</b>（节点角色：<?= je((string) ($flowNodeCtl['role_key'] ?? '')) ?>）——流程无法继续流转。<br>
      请管理员在「组织架构」中为发起人 <b><?= je((string) ($flowInfo['created_by'] ?? '')) ?></b> 配置所在业务域部门的对应角色（<?= je((string) ($flowNodeCtl['role_key'] ?? '')) ?>），或使用「↪ 转签」指定审批人。
    </div>
    <?php endif; ?>
    <?php if ($flowCanApprove): ?>
    <!-- ✅ 审批操作（当前节点审批人） -->
    <div style="margin-top:12px;display:flex;gap:8px;align-items:center;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:10px;padding:10px">
      <span style="font-size:12px;color:#3B6D11;white-space:nowrap">✍️ 你负责「<?= je($flowCurNode) ?>」：</span>
      <input id="flow-comment" placeholder="审批意见（可选）" style="flex:1;min-width:120px;padding:8px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px">
      <button onclick="flowAct('approve')" style="padding:8px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px">✅ 通过</button>
      <button onclick="flowAct('reject')" style="padding:8px 18px;background:var(--red-2);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px">❌ 驳回</button>
    </div>
    <?php endif; ?>
    <?php if ($flowLogs): ?>
    <!-- 批复历史（时间线 · 电子签字+盖章轨迹） -->
    <div style="margin-top:10px;border-left:2px solid var(--cream-2);padding-left:12px">
      <?php foreach ($flowLogs as $lg):
          $lgSeal = (string) ($lg['seal'] ?? '');
          $lgDate = substr((string) $lg['created_at'], 5, 11);
      ?>
      <div style="font-size:11px;color:var(--sub);margin-bottom:6px;display:flex;align-items:center;gap:8px">
        <div style="flex:1">
          <b><?= je((string) $lg['actor']) ?></b> <span style="color:<?= $lg['action'] === 'approve' ? 'var(--brand)' : 'var(--red-2)' ?>"><?= $lg['action'] === 'approve' ? '✅ 通过' : '❌ 驳回' ?></span>
          <?= je((string) ($lg['node_name'] ?? $lg['role_key'])) ?> · <?= je((string) $lg['created_at']) ?>
          <?php if ((string) $lg['comment'] !== ''): ?><div style="margin-top:2px;background:#F5F3EE;border-radius:6px;padding:5px 9px;color:var(--gray-4)">💬 <?= je((string) $lg['comment']) ?></div><?php endif; ?>
        </div>
        <?php if ($lgSeal !== ''): $sealName = $lgSeal === 'org' ? '鲜锋集团' : (string) $lg['actor']; ?>
        <!-- 电子印章（公章/个人章） -->
        <svg width="64" height="64" viewBox="0 0 64 64" style="flex-shrink:0" xmlns="http://www.w3.org/2000/svg">
          <circle cx="32" cy="32" r="30" fill="rgba(204,34,34,.06)" stroke="#C22" stroke-width="2.2"/>
          <circle cx="32" cy="32" r="24" fill="none" stroke="#C22" stroke-width=".8"/>
          <path d="M32 14 A18 18 0 0 1 50 32" fill="none" stroke="#C22" stroke-width="1.4"/>
          <text x="32" y="36" text-anchor="middle" font-size="9.5" fill="#C22" font-weight="bold"><?= je($lgSeal === 'org' ? '公章' : '个人章') ?></text>
          <text x="32" y="48" text-anchor="middle" font-size="7.5" fill="#C22"><?= je($lgDate) ?></text>
          <text x="32" y="22" text-anchor="middle" font-size="8" fill="#C22"><?= je(mb_strlen($sealName) > 6 ? mb_substr($sealName, 0, 6) : $sealName) ?></text>
        </svg>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($flowCanApprove): ?>
    <!-- 批复栏（当前节点可批 · 电子签字+盖章替代人工签字） -->
    <div style="margin-top:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <?php if ($flowNodeCtl && (string) ($flowNodeCtl['form_code'] ?? '') !== ''): ?>
      <button class="btn" style="background:var(--brand2);color:var(--white);border:none;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:12px" onclick="openNodeForm(<?= (int) ($flowInfo['id'] ?? 0) ?>)">📝 填写节点表单</button>
      <?php endif; ?>
      <textarea id="flow-comment" rows="1" placeholder="批复意见（电子签字）…" style="flex:1;min-width:200px;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px"></textarea>
      <select id="flow-seal" title="电子盖章" style="padding:8px;border:1px solid var(--line);border-radius:8px;font-size:12px">
        <option value="">无盖章</option>
        <option value="org">🔴 公章</option>
        <option value="person">✍️ 个人章</option>
      </select>
      <button class="btn btn-p" style="background:var(--brand);color:var(--white);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'approve')">✅ 通过</button>
      <button class="btn" style="background:#FCEBEB;color:var(--red-2);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'reject')">❌ 驳回</button>
    </div>
    <div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:11px">
      <input id="flow-target" placeholder="加签/转签对象（用户名）" style="padding:6px 8px;border:1px solid var(--line);border-radius:8px;font-size:11px;width:160px">
      <button class="btn" style="background:#F0EFEC;border:none;padding:6px 12px;border-radius:7px;cursor:pointer;font-size:11px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'add_cc')">➕ 加签知会</button>
      <button class="btn" style="background:#F0EFEC;border:none;padding:6px 12px;border-radius:7px;cursor:pointer;font-size:11px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'transfer')">↪ 转签</button>
      <label style="display:inline-flex;align-items:center;gap:4px;background:#F5F3EE;padding:6px 10px;border-radius:7px;cursor:pointer">
        📎 补充证据<input type="file" id="flow-evidence" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" style="display:none" onchange="uploadEvidence(<?= (int) $flowInfo['id'] ?>)">
      </label>
    </div>
    <?php elseif ($flowInfo && $flowInfo['status'] === 'pending'): ?>
    <div style="font-size:11px;color:var(--sub);margin-top:8px">⏳ 等待 <?= je($flowCurNode) ?> 审批…
      <?php if ((string) ($user['username'] ?? '') === (string) ($flowInfo['created_by'] ?? '') && (int) $flowInfo['current_step'] <= 1): ?>
      <button class="btn" style="background:#FDF3E3;color:#B7791F;border:none;padding:4px 10px;border-radius:7px;cursor:pointer;font-size:11px;margin-left:6px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'withdraw')">↩ 撤回</button>
      <?php endif; ?>
    </div>
    <?php elseif ($flowInfo && $flowInfo['status'] === 'rejected'): ?>
    <div style="font-size:11px;color:var(--sub);margin-top:8px">✏️ 已驳回——修改后可重新保存提交</div>
    <?php endif; ?>
  </div>
    </div><!-- /biz-main -->
  </div><!-- /biz -->
    </div><!-- /tab-main -->
    <?php if ($showTabs): foreach ($flowTabs as $tab): if ($tab['type'] !== 'node') { continue; } ?>
    <!-- 节点表单页签容器（JS 拉取渲染，一源四渲） -->
    <div id="tab-<?= je($tab['key']) ?>" style="display:none" data-loaded="0" data-inst="<?= (int) ($flowInfo['id'] ?? 0) ?>" data-node="<?= (int) $tab['node_id'] ?>">
      <div class="card" style="padding:16px">
        <div style="font-size:12px;color:var(--sub);margin-bottom:10px">📋 <?= je($tab['label']) ?><?= $tab['submitted'] ? '（已提交）' : '（待填写）' ?></div>
        <div class="nf-body" style="min-height:120px"></div>
      </div>
    </div>
    <?php endforeach; endif; ?>
</div>
<script>
/* ============ 🔀 F7 流程：批复动作 + 审批视图字段锁定 + Flow API ============ */
/* M4 多页签：切换 主表单 / 节点表单 */
var FLOW_INST_ID = <?= $flowInfo ? (int) $flowInfo['id'] : 0 ?>;
function flowTab(btn){
  document.querySelectorAll('.ftab').forEach(function(t){ t.style.background='transparent'; t.style.color=''; });
  btn.style.background='var(--brand2)'; btn.style.color='var(--white)';
  var key = btn.getAttribute('data-tab');
  var el = document.getElementById('tab-main');
  el.style.display = key === 'main' ? '' : 'none';
  document.querySelectorAll('[id^="tab-node_"]').forEach(function(c){ c.style.display = key === c.id ? '' : 'none'; });
  if (key !== 'main') { loadNodeTab(key); }
}
function loadNodeTab(key){
  var box = document.getElementById(key);
  if (!box) { return; }
  var body = box.querySelector('.nf-body');
  if (box.getAttribute('data-loaded') === '1') { return; }
  var iid = box.getAttribute('data-inst');
  var nodeId = box.getAttribute('data-node');
  body.innerHTML = '<div style="color:var(--sub);padding:20px;text-align:center">⏳ 加载节点表单…</div>';
  fetch('/api/flows/node-form-view?id=' + iid).then(function(r){ return r.json(); }).then(function(j){
    if (!j.ok) { body.innerHTML = '<div style="color:var(--red-2);padding:16px">加载失败：' + esc(j.error || '') + '</div>'; return; }
    // 当前步骤节点才可编辑
    var editable = j.can_edit;
    body.innerHTML = '<div id="nf-' + key + '">' + j.html + '</div>'
      + (editable ? '<div style="margin-top:12px;display:flex;gap:8px;align-items:center"><button class="btn btn-p" style="background:var(--brand);color:var(--white);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="submitNodeTab(\'' + key + '\')">💾 提交节点表单</button><span style="font-size:11px;color:var(--sub)">' + esc(j.form_name) + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) : '') + '</span></div>'
      : '<div style="margin-top:8px;font-size:11px;color:var(--sub)">👁 只读视图' + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) + ' ' + esc((j.submitted_at||'').substr(0,16)) : '') + '</div>');
    box.setAttribute('data-loaded', '1');
  }).catch(function(){ body.innerHTML = '<div style="color:var(--red-2);padding:16px">网络错误</div>'; });
}
function submitNodeTab(key){
  var box = document.getElementById(key);
  var iid = box.getAttribute('data-inst');
  var nodeId = box.getAttribute('data-node');
  var fields = {};
  document.querySelectorAll('#nf-' + key + ' .field input, #nf-' + key + ' .field select, #nf-' + key + ' .field textarea').forEach(function(el){
    if (!el.name || el.type === 'hidden' || el.type === 'file') { return; }
    fields[el.name] = el.value;
  });
  fetch('/api/flows/node-form', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({instance_id: parseInt(iid), node_id: parseInt(nodeId), fields: fields})})
    .then(function(r){ return r.json(); }).then(function(j){
      if (j.ok) { toast('✅ 节点表单已提交'); box.setAttribute('data-loaded', '0'); loadNodeTab(key); }
      else { toast(j.error || '提交失败'); }
    }).catch(function(){ toast('网络错误'); });
}
function flowAct(iid, action){
  var comment = document.getElementById('flow-comment') ? document.getElementById('flow-comment').value.trim() : '';
  var seal = document.getElementById('flow-seal') ? document.getElementById('flow-seal').value : '';
  var target = document.getElementById('flow-target') ? document.getElementById('flow-target').value.trim() : '';
  if ((action === 'add_cc' || action === 'transfer') && !target) { toast('请填写对象用户名'); return; }
  if ((action === 'add_cc' || action === 'transfer')) { comment = target; }
  fetch('/api/flows/run', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({id:iid, action:action, comment:comment, seal:seal})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.reload(); } else { toast(j.error||'操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
/* G3 补充证据：上传材料 → 审批日志留痕 */
function uploadEvidence(iid){
  var f = document.getElementById('flow-evidence').files[0];
  if(!f){ return; }
  var fd = new FormData();
  fd.append('instance_id', iid);
  fd.append('file', f);
  fetch('/api/flows/evidence', {method:'POST', body:fd})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ toast('✅ 证据已补充'); location.reload(); } else { toast(j.error||'上传失败'); }
    }).catch(function(){ toast('请求失败'); });
}
/* 审批视图（一源四渲）：pending 时字段只读化——电子签字替代人工签字，模板样式不变 */
var FORM_FLOW_LOCK = <?= $flowInfo && $flowInfo['status'] === 'pending' ? 'true' : 'false' ?>;
if (FORM_FLOW_LOCK) {
  document.querySelectorAll('#form input, #form select, #form textarea, #form button[type=submit]').forEach(function(el){ el.disabled = true; });
}
/* Flow API（JS 流程上下文，供表单脚本/条件逻辑使用） */
var Flow = {
  node: <?= json_encode($flowCurNode, JSON_UNESCAPED_UNICODE) ?>,
  status: <?= json_encode($flowInfo ? $flowInfo['status'] : 'draft') ?>,
  canApprove: <?= $flowCanApprove ? 'true' : 'false' ?>
};
/* G3 节点 JS 脚本：当前节点审批视图执行（复用 FormBridge + Flow API） */
<?php if ($flowNodeScript !== ''): ?>
try { new Function('Form','fdApplyRules','Flow',<?= json_encode($flowNodeScript, JSON_UNESCAPED_UNICODE) ?>)(Form, fdApplyRules, Flow); }
catch(e){ console.error('node script', e); }
<?php endif; ?>
/* ============ F8 标配：智能检索输入框 + 数据源下拉 + 二维码控件 ============ */
function fdEsc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function fdSmartInit(){
  document.querySelectorAll('.f-smart-wrap input').forEach(function(inp){
    var field = inp.closest('.f-smart-wrap').getAttribute('data-field');
    inp.setAttribute('autocomplete','off');
    var box = document.createElement('div');
    box.className='f-smart-box';
    box.style.cssText='position:absolute;z-index:99;top:100%;left:0;right:0;background:var(--white);border:1px solid var(--cream-2);border-radius:8px;max-height:180px;overflow-y:auto;display:none;box-shadow:0 4px 12px rgba(0,0,0,.08)';
    inp.parentNode.style.position='relative';
    inp.parentNode.appendChild(box);
    function suggest(kw){
      fetch('/api/form/history?code=<?= je($code) ?>&field=' + encodeURIComponent(field))
        .then(function(r){return r.json();}).then(function(j){
          var vals = (j.values||[]).filter(function(v){ return !kw || v.indexOf(kw)>=0; });
          if(!vals.length){ box.style.display='none'; return; }
          box.innerHTML = vals.map(function(v){ return '<div class="f-smart-it" style="padding:6px 10px;font-size:12px;cursor:pointer;border-bottom:1px solid #F5F3EE" data-v="'+fdEsc(v)+'">'+fdEsc(v)+'</div>'; }).join('');
          box.style.display='block';
          box.querySelectorAll('.f-smart-it').forEach(function(it){
            it.addEventListener('mousedown', function(){ inp.value = it.getAttribute('data-v'); box.style.display='none'; });
          });
        }).catch(function(){});
    }
    inp.addEventListener('focus', function(){ suggest(inp.value); });
    inp.addEventListener('input', function(){ suggest(inp.value); });
    inp.addEventListener('blur', function(){ setTimeout(function(){ box.style.display='none'; }, 200); });
  });
  
  /* 二维码控件（data-qrtext 支持 {{doc.code}} 系统变量） */
  document.querySelectorAll('.f-qrcode[data-qrtext]').forEach(function(q){
    var t = q.getAttribute('data-qrtext')
      .replace(/\{\{doc\.code\}\}/g, '<?= je($curCode) ?>')
      .replace(/\{\{doc\.id\}\}/g, '<?= (int) $curRecId ?>')
      .replace(/\{\{date\}\}/g, '<?= date('Y-m-d') ?>');
    try{ new QRCode(q, {text:t, width:96, height:96, correctLevel:QRCode.CorrectLevel.M}); }catch(e){ q.textContent = t; }
  });
  drawBarcodes();
  initSigns();
}
fdSmartInit();
/* ============ 📥 F 线 2026-10-09 · 带参取数回填（老路拍板·一切皆配置） ============
   控件带 fetch_fill JSON（设计器「⑧ API」面板配置）：
     { trigger:'blur'|'button', api:'api:<cid>.<epi>@<engine>',
       params:{<契约参数名>:'{{<表单字段名>}}'}, field_map:{<返回JSON路径>:'<表单字段名>'},
       subtable:{ rows_path:'items', '<列名>':'<返回路径>', ... } }
   流：取本表单字段值当参数 → /api/forms/fetch（服务端五层闸+参数白名单）→ 按 field_map 回填字段 + 子表行。
   红线：回填值人可见可改；标注来源（契约+时间·来源不可猜）；本链路不自动保存（人确认后才落库）。 */
function fdFetchPickPath(obj, path){
  var cur = obj;
  String(path||'').split('.').forEach(function(seg){
    if(cur == null) return;
    if(cur[seg] !== undefined){ cur = cur[seg]; }
    else {
      /* 数组下标支持 items.0.material */
      var arr = null, idx = -1;
      if(Array.isArray(cur)){ arr = cur; idx = parseInt(seg, 10); }
      if(arr && !isNaN(idx) && arr[idx] !== undefined){ cur = arr[idx]; } else { cur = undefined; }
    }
  });
  return cur;
}
function fdFetchFillRun(cfg, srcCtl){
  var ff = cfg || {};
  if(!ff.api || !/^api:\d+\.\d+@\w+$/.test(ff.api)){ toast('取数配置缺契约引用', 1); return; }
  var params = {};
  var missing = [];
  Object.keys(ff.params || {}).forEach(function(pk){
    var tpl = String(ff.params[pk] || '');
    var fm = tpl.match(/^\{\{(.+)\}\}$/);
    var fieldKey = fm ? fm[1].trim() : '';
    var el = fieldKey ? document.querySelector('[name="' + fieldKey + '"], [data-f="' + fieldKey + '"]') : null;
    var v = el ? el.value : '';
    if(el && !v){ missing.push(fieldKey); }
    params[pk] = v;
  });
  if(missing.length){ toast('先填 ' + missing.join('、') + ' 再取数', 1); return; }
  var btn = ff.trigger === 'button' ? srcCtl : null;
  if(btn){ btn.disabled = true; btn.textContent = '⏳ 取数中…'; }
  fetch('/api/forms/fetch', { method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ ds: ff.api, params: params }) })
  .then(function(r){ return r.json(); })
  .then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = '🔍 取单'; }
    if(!j.ok){ toast('取数失败：' + (j.error || '未知'), 1); console.warn('[fetch-fill] 失败：', j); return; }
    var data = j.data || {};
    var filled = 0;
    /* ① 字段回填（field_map：返回JSON路径=字段名） */
    Object.keys(ff.field_map || {}).forEach(function(jsonPath){
      var fieldName = ff.field_map[jsonPath];
      var el = document.querySelector('[name="' + fieldName + '"], [id="' + fieldName + '"]');
      if(!el) return;
      var v = fdFetchPickPath(data, jsonPath);
      if(v === undefined || v === null) return;
      el.value = String(v);
      el.dispatchEvent(new Event('input', {bubbles:true}));
      el.dispatchEvent(new Event('change', {bubbles:true}));
      filled++;
    });
    /* ② 子表回填（subtable：rows_path + 列映射） */
    var stCfg = ff.subtable || {};
    if(stCfg.rows_path){
      var rows = fdFetchPickPath(data, stCfg.rows_path);
      if(Array.isArray(rows) && rows.length){
        var tbody = document.querySelector('.st-body[data-sub]');  /* 首版：单子表（多子表另批） */
        if(tbody){
          var addBtn = tbody.closest('table').querySelector('.st-add');
          var tplRow = tbody.querySelector('.st-row');
          if(tplRow && addBtn){
            /* 清空既有行（保留 1 行作模板）→ 重填 */
            tbody.querySelectorAll('.st-row').forEach(function(tr, i){ if(i > 0) tr.remove(); });
            var cap = Math.min(rows.length, 200);
            for(var ri = 0; ri < cap; ri++){
              if(ri > 0) addRow(addBtn);
              var tr = tbody.querySelectorAll('.st-row')[ri];
              Object.keys(stCfg).forEach(function(colName){
                if(colName === 'rows_path') return;
                var cell = tr.querySelector('[data-f="' + colName + '"]');
                if(!cell) return;
                var cv = fdFetchPickPath(rows[ri], stCfg[colName]);
                if(cv === undefined || cv === null) return;
                cell.value = String(cv);
                cell.dispatchEvent(new Event('change', {bubbles:true}));
              });
            }
            stReindex(tbody);
            filled += cap;
            toast('子表已回填 ' + cap + ' 行');
          }
        }
      }
    }
    /* ③ 来源标注（来源不可猜·味之本红线）：回填区挂提示 */
    var note = '取自 ' + ff.api + ' · ' + (j.source && j.source.fetched_at ? j.source.fetched_at.slice(0, 16).replace('T',' ') : '');
    var tip = document.getElementById('ff-source-note');
    if(!tip){ tip = document.createElement('div'); tip.id = 'ff-source-note';
      tip.style.cssText = 'font-size:11px;color:#8A6116;background:#FAEEDA;padding:4px 8px;border-radius:6px;margin:6px 0';
      var anchor = document.querySelector('.f-btn-save, button[type=submit]');
      if(anchor && anchor.parentElement){ anchor.parentElement.insertBefore(tip, anchor); } else { document.body.appendChild(tip); } }
    tip.textContent = '📥 已回填 ' + filled + ' 项 · ' + note + '（回填值可改·保存前请核对）';
    toast('回填完成：' + filled + ' 项');
  })
  .catch(function(e){ if(btn){ btn.disabled = false; btn.textContent = '🔍 取单'; } toast('取数异常：' + e.message, 1); console.warn('[fetch-fill] 异常：', e); });
}
(function(){
  document.querySelectorAll('[data-fetch-fill]').forEach(function(wrap){
    var cfg = {};
    try { cfg = JSON.parse(wrap.getAttribute('data-fetch-fill') || '{}') || {}; } catch(e) { return; }
    if(!cfg.trigger) return;
    var inp = wrap.querySelector('input, select');
    if(cfg.trigger === 'blur' && inp){
      inp.addEventListener('change', function(){ if(inp.value) fdFetchFillRun(cfg, null); });
    } else if(cfg.trigger === 'button'){
      var btn = document.createElement('button');
      btn.type = 'button'; btn.className = 'btn gray'; btn.textContent = '🔍 取单';
      btn.style.cssText = 'margin-left:6px;font-size:12px;padding:3px 10px';
      btn.addEventListener('click', function(){ fdFetchFillRun(cfg, btn); });
      (wrap.querySelector('.f-ctl-cell') || wrap).appendChild(btn);
    }
  });
})();
/* 数据源下拉（P1-7：form:表单代号:字段 历史值 / api:<cid>.<epi>@<engine> 契约引用 / dict:字典键 / ont:本体枚举） */
  document.querySelectorAll('.f-ds-wrap select').forEach(function(sel){
    var ds = sel.closest('.f-ds-wrap').getAttribute('data-ds');
    var sc = sel.closest('.f-ds-wrap').getAttribute('data-code');
    var url = '';
    if(ds.indexOf('form:')===0){
      var m = ds.match(/^form:(.+?):(.+)$/);
      if(m) url = '/api/form/history?code=' + encodeURIComponent(m[1]) + '&field=' + encodeURIComponent(m[2]);
    } else if(ds.indexOf('api:')===0){
      /* S1 收口 2026-10-08：api:<contract_id>.<ep_index>@<engine> 走契约白名单代理（禁裸 URL）；
         兼容：仍带 http 的旧值走 url= 兼容通道（服务端已加 SSRF 闸） */
      if(/^api:\d+\.\d+@\w+$/.test(ds)){
        url = '/api/forms/ds?ds=' + encodeURIComponent(ds);
      } else {
        url = '/api/forms/ds?url=' + encodeURIComponent(ds.slice(4));
      }
    } else if(ds.indexOf('dict:')===0){
      url = '/api/forms/dict?key=' + encodeURIComponent(ds.slice(5));
    } else if(ds.indexOf('ont:')===0){
      /* 🧬 本体枚举数据源：ont:模板:字段 → 发布的本体枚举 API */
      url = '/api/category?enum=' + encodeURIComponent(ds.slice(4));
    }
    if(url){
      fetch(url).then(function(r){return r.json();}).then(function(j){
        if(j && j.ok === false){ console.warn('[forms/ds] 数据源拉取失败：', j.error || j); return; }
        var list = j.values || j.items || [];
        list.forEach(function(it){
          var o = document.createElement('option');
          if(typeof it === 'object'){ o.value = it.value!==undefined?it.value:''; o.textContent = it.label!==undefined?it.label:it.value; }
          else { o.value = it; o.textContent = it; }
          sel.appendChild(o);
        });
        if(!list.length){ console.warn('[forms/ds] 数据源为空：' + ds); }
      }).catch(function(e){ console.warn('[forms/ds] 数据源请求异常（' + ds + '）：', e); });
    }
  });


/* ============ 🔗 引用控件（form/kb/report · 上下文血脉 · 权限过滤） ============ */
function fdRefInit(){
  document.querySelectorAll('.f-ref').forEach(function(w){
    var rt = w.getAttribute('data-rt'), rs = w.getAttribute('data-rs');
    var multi = w.getAttribute('data-multi') === '1';
    var name = w.getAttribute('data-name'), ro = w.getAttribute('data-ro') === '1';
    var inp = w.querySelector('input[type=hidden]');
    function parse(){ try{ return JSON.parse(inp.value||'[]'); }catch(e){ return []; } }
    function render(){
      var box = w.querySelector('.ref-cards'); if(!box) return; box.innerHTML = '';
      parse().forEach(function(ref, i){
        var card = document.createElement('div');
        card.style.cssText='display:inline-flex;align-items:center;gap:6px;background:#E7EFF8;border-radius:8px;padding:4px 10px;font-size:11px;margin:2px 4px 2px 0;cursor:pointer';
        card.innerHTML = '<span>'+fdEsc(ref.title||ref.code||('#'+ref.id))+'</span><span style="color:var(--brand2);text-decoration:underline">查看</span>'
          + (ro ? '' : '<b onclick="event.stopPropagation();fdRefDel(\''+name+'\','+i+')" style="color:var(--red-2);cursor:pointer">✕</b>');
        card.onclick = function(){ fdRefView(ref); };
        box.appendChild(card);
      });
    }
    window.fdRefDel = function(nm, idx){
      var arr = parse(); arr.splice(idx,1);
      inp.value = JSON.stringify(arr); render();
    };
    render();
    var addBtn = w.querySelector('.ref-add');
    if(ro || !addBtn){ if(addBtn) addBtn.style.display='none'; return; }
    addBtn.onclick = function(){ fdRefPick(w, inp, render, rt, rs, multi); };
  });
}
function fdRefPick(w, inp, render, rt, rs, multi){
  var modal = document.createElement('div');
  modal.id = 'fd-ref-pick';
  modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
  modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:560px;max-width:92vw;max-height:80vh;display:flex;flex-direction:column">'
    + '<div style="padding:12px 16px;border-bottom:1px solid var(--cream-2);font-weight:600;font-size:13px">🔗 添加引用（仅显示你有权限的数据）</div>'
    + '<div style="padding:10px 16px"><input id="ref-kw" placeholder="搜索…" style="width:100%;padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;font-size:12px"></div>'
    + '<div id="ref-list" style="flex:1;overflow-y:auto;padding:0 16px 12px"></div>'
    + '<div style="padding:10px 16px;border-top:1px solid var(--cream-2);text-align:right"><button onclick="document.getElementById(\'fd-ref-pick\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--cream);cursor:pointer;font-size:12px">关闭</button></div></div>';
  document.body.appendChild(modal);
  function load(kw){
    fetch('/api/ref/options?type='+encodeURIComponent(rt)+'&src='+encodeURIComponent(rs)+'&kw='+encodeURIComponent(kw||''))
      .then(function(r){return r.json();}).then(function(j){
        var box = document.getElementById('ref-list'); if(!box) return; box.innerHTML = '';
        (j.items||[]).forEach(function(it){
          var row = document.createElement('div');
          row.style.cssText='padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;margin-bottom:6px;cursor:pointer;font-size:12px';
          row.innerHTML = '<b>'+fdEsc(it.title)+'</b>' + (it.code?' <span style="color:var(--gray-3)">'+fdEsc(it.code)+'</span>':'')
            + '<div style="color:var(--gray-3);font-size:11px">'+fdEsc(it.summary||'')+'</div>';
          row.onclick = function(){
            var arr = JSON.parse(inp.value||'[]');
            if(!multi) arr = [];
            if(!arr.some(function(x){return x.type===it.type && x.id===it.id;})){
              arr.push({type:it.type, src:it.src, id:it.id, code:it.code||'', title:it.title});
            }
            inp.value = JSON.stringify(arr); render();
            modal.remove();
          };
          box.appendChild(row);
        });
        if(!(j.items||[]).length) box.innerHTML = '<div style="padding:20px;text-align:center;color:var(--warm-gray);font-size:12px">权限范围内暂无数据</div>';
      }).catch(function(){});
  }
  var kw = document.getElementById('ref-kw');
  if(kw) kw.addEventListener('input', function(){ load(this.value); });
  load('');
}
function fdRefView(ref){
  fetch('/api/ref/detail?type='+encodeURIComponent(ref.type)+'&id='+ref.id+'&src='+encodeURIComponent(ref.src||''))
    .then(function(r){return r.json();}).then(function(j){
      if(!j.ok){ toast(j.error||'无法查看'); return; }
      var rows = (j.fields||[]).map(function(f){ return '<tr><td style="padding:6px 10px;color:var(--gray-3);width:110px">'+fdEsc(f.label)+'</td><td style="padding:6px 10px">'+fdEsc(f.value)+'</td></tr>'; }).join('');
      var modal = document.createElement('div');
  modal.id = 'fd-ref-view';
      modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
      modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:520px;max-width:92vw;max-height:80vh;overflow-y:auto;padding:16px">'
        + '<div style="font-weight:600;font-size:14px;margin-bottom:4px">'+fdEsc(j.title)+'</div>'
        + '<div style="font-size:11px;color:var(--gray-3);margin-bottom:10px">'+fdEsc(j.form_name||'')+(j.code?' · '+fdEsc(j.code):'')+'</div>'
        + (rows ? '<table style="width:100%;border-collapse:collapse;font-size:12px;border:1px solid var(--cream-2);border-radius:8px">'+rows+'</table>' : '<div style="color:var(--gray-3);font-size:12px">（无字段数据）</div>')
        + '<div style="margin-top:12px;text-align:right"><button onclick="document.getElementById(\'fd-ref-view\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--brand);color:var(--white);cursor:pointer;font-size:12px">关闭</button></div></div>';
      document.body.appendChild(modal);
    }).catch(function(){ toast('请求失败'); });
}
fdRefInit();
/* ============ 🤖 AI 审批助手（风险识别 + 审批建议） ============ */
/* ✅ 流程审批操作（当前节点审批人：通过/驳回 + 意见） */
function flowAct(action){
  var c = (document.getElementById('flow-comment') || {}).value || '';
  fetch('/api/flows/run', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action: action, id: <?= (int) ($flowInfo['id'] ?? 0) ?>, comment: c})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.reload(); }
      else { toast(j.error || '操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function aiReview(){
  var editId = <?= $editRec ? (int) $editRec['id'] : 0 ?>;
  var modal = document.createElement('div');
  modal.id = 'ai-review-modal';
  modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
  modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:560px;max-width:92vw;max-height:82vh;display:flex;flex-direction:column">'
    + '<div style="padding:12px 16px;border-bottom:1px solid var(--cream-2);font-weight:600;font-size:13px">🤖 AI 审批助手 · 风险识别中…</div>'
    + '<div id="ai-rv-body" style="flex:1;overflow-y:auto;padding:16px;font-size:12px;color:var(--gray-3)">正在分析单据数据、引用上下文与知识库历史…</div>'
    + '<div style="padding:10px 16px;border-top:1px solid var(--cream-2);text-align:right"><button onclick="document.getElementById(\'ai-review-modal\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--cream);cursor:pointer;font-size:12px">关闭</button></div></div>';
  document.body.appendChild(modal);
  fetch('/api/forms/ai-review', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({form:<?= json_encode($code) ?>, edit_id:editId})})
    .then(function(r){return r.json();}).then(function(j){
      var box = document.getElementById('ai-rv-body'); if(!box) return;
      if(!j.ok){ box.innerHTML = '<div style="color:var(--red-2)">❌ ' + fdEsc(j.error||'分析失败') + '</div>'; return; }
      var adv = j.advice, advTxt = {approve:'✅ 建议通过', reject:'❌ 建议驳回', conditional:'⚠️ 建议有条件通过'}[adv] || '⚠️ 建议有条件通过';
      var advColor = adv==='approve' ? 'var(--brand)' : (adv==='reject' ? 'var(--red-2)' : 'var(--amber)');
      var h = '<div style="display:flex;align-items:center;gap:8px;margin-bottom:12px">'
        + '<span style="padding:4px 14px;border-radius:12px;background:'+advColor+';color:var(--white);font-size:12px;font-weight:600">'+advTxt+'</span>'
        + (j.referenced ? '<span style="font-size:11px;color:var(--gray-3)">📚 '+fdEsc(j.referenced)+'</span>' : '') + '</div>';
      h += '<div style="font-size:12px;color:var(--gray-4);margin-bottom:12px;line-height:1.7">'+fdEsc(j.summary||'')+'</div>';
      h += '<div style="font-weight:600;font-size:12px;margin-bottom:8px">🚨 风险清单</div>';
      (j.risks||[]).forEach(function(rk){
        var lv = rk.level==='high' ? 'var(--red-2)' : (rk.level==='medium' ? 'var(--amber)' : '#8A6116');
        var lvTxt = rk.level==='high' ? '高' : (rk.level==='medium' ? '中' : '低');
        h += '<div style="display:flex;gap:8px;padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;margin-bottom:6px;font-size:12px">'
          + '<span style="flex-shrink:0;padding:1px 8px;border-radius:8px;background:'+lv+'33;color:'+lv+';font-size:10px;height:fit-content">'+lvTxt+'风险</span>'
          + '<span style="color:#2C2C2A">'+fdEsc(rk.item||'')+'</span></div>';
      });
      if(!(j.risks||[]).length) h += '<div style="color:var(--brand);font-size:12px">✅ 未识别到明显风险（建议结合人工判断）</div>';
      h += '<div style="margin-top:10px;font-size:11px;color:var(--warm-gray)">⚠️ AI 只出草案——风险提示仅供参考，审批决策以人工为准</div>';
      box.innerHTML = h;
    }).catch(function(){ toast('请求失败'); });
}
/* ============ 🧱 业务 APP 框架：页签切换 + 关注分析 + 左栏导航 ============ */
function bizTab(i){
  document.querySelectorAll('.biz-tab').forEach(function(t){ t.classList.toggle('active', parseInt(t.dataset.i,10)===i); });
  document.querySelectorAll('.biz-sec').forEach(function(s){ s.classList.toggle('active', parseInt(s.dataset.i,10)===i); });
  renderBizFocus(i);
}
function bizFillStats(){
  /* 关注分析：每个分区已填字段数/总数 */
  document.querySelectorAll('.biz-sec').forEach(function(sec){
    var i = parseInt(sec.dataset.i,10), total = parseInt(sec.dataset.nfields||'0',10), filled = 0;
    sec.querySelectorAll('input[type=text],input[type=number],input[type=date],select,textarea').forEach(function(el){
      var v = el.value.trim(); if((el.tagName==='SELECT'&&v!=='')||(el.tagName!=='SELECT'&&v!=='')) filled++;
      if(el.tagName==='SELECT'&&el.selectedIndex>0) filled++;
    });
    var b = document.querySelector('.biz-tab[data-i="'+i+'"] .bt-badge'); if(b) b.textContent = filled+'/'+total;
  });
  renderBizFocus(parseInt((document.querySelector('.biz-sec.active')||{}).dataset&&document.querySelector('.biz-sec.active').dataset.i||'0',10));
}
function renderBizFocus(i){
  var box = document.getElementById('biz-focus'); if(!box) return;
  var sec = document.querySelector('.biz-sec[data-i="'+i+'"]'); if(!sec) { box.innerHTML=''; return; }
  var total = parseInt(sec.dataset.nfields||'0',10), filled = 0;
  sec.querySelectorAll('input[type=text],input[type=number],input[type=date],select,textarea').forEach(function(el){
    var v = el.value.trim();
    if(el.tagName==='SELECT'){ if(el.selectedIndex>0) filled++; }
    else if(v!=='') filled++;
  });
  var pct = total ? Math.round(filled/total*100) : 0;
  box.innerHTML = '<span class="bf-item">📊 <b>'+filled+'</b> / '+total+' 项已填</span>'+
    '<span class="bf-item" style="flex:1;max-width:220px"><span style="flex:1;height:6px;background:#F0EFEC;border-radius:3px;display:inline-block;overflow:hidden;min-width:80px"><span style="display:block;height:100%;width:'+pct+'%;background:'+(pct===100?'var(--success)':'#C9A227')+';border-radius:3px;transition:width .3s"></span></span></span>'+
    '<span class="bf-item">完成度 <b>'+pct+'%</b></span>'+
    '<span class="bf-tip">'+sec.dataset.title+' · 填完即流转</span>';
}
function bsFilter(){
  var kw = (document.getElementById('bs-kw').value||'').toLowerCase();
  var cat = (document.getElementById('bs-cat')?document.getElementById('bs-cat').value:'');
  document.querySelectorAll('#bs-list .bs-item').forEach(function(it){
    var okK = !kw || (it.dataset.kw||'').indexOf(kw)>=0;
    var okC = !cat || it.dataset.cat===cat;
    it.style.display = (okK&&okC) ? '' : 'none';
  });
}
function bsPick(id){
  var m = document.getElementById('cm-modal');
  if(m) { document.querySelector('.biz-side .bs-item.on')&&document.querySelector('.biz-side .bs-item.on').classList.remove('on'); }
  window.location.href = '/form.php?f='+FORM_CODE+'&edit='+id;
}
/* 🧩 人员/部门 字段选择器（picker.js） */
function pkOpenField(ptype, k){
  var hid = document.getElementById('pkv_' + k); if(!hid) return;
  Picker.open({ type: ptype, multi: false, selected: hid.value ? [parseInt(hid.value)] : [], onPick: function(ids, names){
    var v = ids[0] || '';
    hid.value = String(v);
    var btn = hid.closest('.field').querySelector('button');
    btn.innerHTML = (ptype==='person'?'👤':'🏛️') + ' ' + (names[0] || '');
    if(v){ var tip=hid.closest('.field').querySelector('span[onclick]'); if(!tip){ var s=document.createElement('span'); s.style.cssText='font-size:11px;color:var(--warm-gray);cursor:pointer'; s.textContent='✕'; s.onclick=function(){ pkClearField(k); }; hid.closest('.field').querySelector('div').appendChild(s); } }
  }});
}
function pkClearField(k){
  var hid = document.getElementById('pkv_' + k); if(!hid) return;
  hid.value = '';
  var btn = hid.closest('.field').querySelector('button');
  btn.innerHTML = hid.closest('.field').querySelector('button').innerHTML.includes('👤') ? '👤 🔍 选人员…' : '🏛️ 🔍 选部门…';
}
/* ============ 📋 子表：增删行 · 行内计算 · 合计 ============ */
var stDefs = <?= json_encode($subMap, JSON_UNESCAPED_UNICODE) ?>;
var FORM_CODE = '<?= je($code) ?>';
var RT_FIELDS = <?= json_encode(array_values(array_filter(array_map(function ($f) { return ['field' => $f['field'], 'label' => $f['label']]; }, $fields), function ($f) { return $f['field'] !== ''; })), JSON_UNESCAPED_UNICODE) ?>;
var RT_TPL_KEY = 'rt_tpl_' + FORM_CODE;
/* 🧩 P0-2 新控件交互：分段选择 / 页签切换 */
function segPick(el){
  var box = el.closest('.f-seg');
  box.querySelectorAll('.f-seg-item').forEach(function(x){ x.classList.toggle('on', x===el); });
  var hid = box.querySelector('input[type=hidden]'); if(hid) hid.value = el.getAttribute('data-v')||'';
}
function fTabPick(el){
  var tabs = el.closest('.f-tabs');
  var i = Array.prototype.indexOf.call(tabs.querySelectorAll('.ft-tab'), el);
  tabs.querySelectorAll('.ft-tab').forEach(function(x){ x.classList.toggle('on', x===el); });
  tabs.querySelectorAll('.ft-pane').forEach(function(p, pi){ p.classList.toggle('on', pi===i); });
}
/* ─── 第二批控件交互：用户选择 / 条形码(Code39) / 手写签名 ─── */
function userPick(btn){
  var box = btn.closest('.f-upick');
  var inp = box.querySelector('input.inp');
  var dl = box.querySelector('datalist');
  fetch('/api/users').then(function(r){ return r.json(); }).then(function(j){
    if(!dl.options.length && (j.users||[]).length){
      (j.users||[]).forEach(function(u){ var o=document.createElement('option'); o.value=u.username; o.textContent=u.display_name||u.username; dl.appendChild(o); });
    }
    inp.focus();
  }).catch(function(){});
}
/* Code39 条形码（零依赖 canvas 绘制） */
var BC39 = {
  map: {'0':'101001101101','1':'110100101011','2':'101100101011','3':'110110010101','4':'101001101011','5':'110100110101','6':'101100110101','7':'101001011011','8':'110100101101','9':'101100101101','A':'110101001011','B':'101101001011','C':'110110100101','D':'101011001011','E':'110101100101','F':'101101100101','G':'101010011011','H':'110101001101','I':'101101001101','J':'101011001101','K':'110101010011','L':'101101010011','M':'110110101001','N':'101011010011','O':'110101101001','P':'101101101001','Q':'101010110011','R':'110101011001','S':'101101011001','T':'101011011001','U':'110010101011','V':'100110101011','W':'110011010101','X':'100101101011','Y':'110010110101','Z':'100110110101','-':'100101011011','.':'110010101101',' ':'100110101101','$':'100100100101','/':'100100101001','+':'100101001001','%':'101001001001','*':'100101101101'},
  draw: function(canvas, text){
    var t = String(text==null?'':text).toUpperCase().replace(/[^A-Z0-9\-.\$\/+% ]/g,'');
    if(!t){ return; }
    var code = '*'+t+'*';
    var bits = '';
    for(var i=0;i<code.length;i++){ bits += (BC39.map[code[i]]||'') + '0'; }
    var ctx = canvas.getContext('2d');
    var w = canvas.width, h = canvas.height;
    ctx.fillStyle='var(--white)'; ctx.fillRect(0,0,w,h);
    ctx.fillStyle='#2C2C2A';
    var x = 2, unit = 1.2;
    for(var j=0;j<bits.length;j++){
      if(bits[j]==='1'){ ctx.fillRect(x, 4, unit, h-8); }
      x += unit;
    }
  }
};
function drawBarcodes(){
  document.querySelectorAll('.f-barcode canvas').forEach(function(cv){
    var box = cv.closest('.f-barcode');
    var txt = box.getAttribute('data-bctext') || '';
    txt = txt.replace(/\{\{doc\.code\}\}/g, '<?= je($curCode) ?>').replace(/\{\{doc\.id\}\}/g, '<?= (int) $curRecId ?>').replace(/\{\{date\}\}/g, '<?= date('Y-m-d') ?>');
    BC39.draw(cv, txt);
    var lb = box.querySelector('.f-bc-txt'); if(lb) lb.textContent = txt;
  });
}
/* 手写签名：pointer 手势 → canvas + 隐藏域 base64 */
function initSigns(){
  document.querySelectorAll('.f-sign').forEach(function(box){
    var cv = box.querySelector('canvas');
    var hid = box.querySelector('input[type=hidden]');
    var drawing = false, last = null;
    var ctx = cv.getContext('2d');
    ctx.lineWidth = 2.2; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1B1B1A';
    function pos(ev){
      var r = cv.getBoundingClientRect();
      return { x: (ev.clientX-r.left) * cv.width/r.width, y: (ev.clientY-r.top) * cv.height/r.height };
    }
    cv.addEventListener('pointerdown', function(ev){ drawing = true; last = pos(ev); try{ cv.setPointerCapture(ev.pointerId); }catch(e){} });
    cv.addEventListener('pointermove', function(ev){
      if(!drawing) return;
      var p = pos(ev);
      ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke();
      last = p;
    });
    cv.addEventListener('pointerup', function(){ drawing = false; saveSig(); });
    cv.addEventListener('pointerleave', function(){ if(drawing){ drawing = false; saveSig(); } });
    function saveSig(){ if(hid) hid.value = cv.toDataURL('image/png'); }
    if(hid && hid.value){ var img = new Image(); img.onload = function(){ ctx.drawImage(img,0,0,cv.width,cv.height); }; img.src = hid.value; }
  });
}
function sigClear(btn){
  var box = btn.closest('.f-sign');
  var cv = box.querySelector('canvas');
  var hid = box.querySelector('input[type=hidden]');
  cv.getContext('2d').clearRect(0,0,cv.width,cv.height);
  if(hid) hid.value = '';
}
/* ─── 第二批 8 控件交互：弹窗/抽屉/下拉多选/Excel 导入 ─── */
function fDialog(btn){ var m = btn.closest('.f-dialog').querySelector('.fd-modal'); if(m) m.classList.add('on'); }
function fDialogClose(x){ var m = x.closest('.fd-modal'); if(m) m.classList.remove('on'); }
function fDrawer(btn){
  var d = btn.closest('.f-drawer');
  var m = d.querySelector('.fdw-mask'), p = d.querySelector('.fdw-panel');
  if(m) m.classList.add('on'); if(p) p.classList.add('on');
}
function fDrawerClose(x){
  var d = x.closest('.f-drawer');
  var m = d.querySelector('.fdw-mask'), p = d.querySelector('.fdw-panel');
  if(m) m.classList.remove('on'); if(p) p.classList.remove('on');
}
function smSync(sel){
  var hid = sel.parentElement.querySelector('input[type=hidden]');
  var v = Array.prototype.map.call(sel.selectedOptions, function(o){ return o.value; }).join(',');
  if(hid) hid.value = v;
}
function excelImport(inp){
  var file = inp.files && inp.files[0];
  if(!file){ return; }
  var box = inp.closest('.f-eximp');
  var sub = box.closest('.field') ? box.closest('.field').querySelector('.subcard') : null;
  if(!sub){ toast('请在明细子表旁边放置导入控件'); inp.value=''; return; }
  var addBtn = sub.querySelector('.st-add');
  if(!addBtn){ toast('未找到子表添加行按钮'); inp.value=''; return; }
  var reader = new FileReader();
  reader.onload = function(){
    var text = String(reader.result||'');
    var lines = text.split(/\r?\n/).map(function(l){ return l.trim(); }).filter(Boolean);
    var rows = lines.map(function(l){
      var arr = [], cur = '', inq = false;
      for(var i=0;i<l.length;i++){
        var ch = l[i];
        if(ch === '"'){ inq = !inq; }
        else if(ch === ',' && !inq){ arr.push(cur); cur = ''; }
        else { cur += ch; }
      }
      arr.push(cur); return arr;
    });
    if(!rows.length){ toast('CSV 为空'); inp.value=''; return; }
    var tbody = sub.querySelector('.st-body');
    var n = 0;
    rows.forEach(function(cells){
      if(n >= 200){ toast('超过 200 行已截断'); return; }
      addRow(addBtn);
      var row = tbody.lastElementChild;
      if(!row) return;
      row.querySelectorAll('input[data-f]').forEach(function(i, idx){
        if(cells[idx] !== undefined){ i.value = cells[idx]; i.dispatchEvent(new Event('change')); }
      });
      n++;
    });
    if(tbody){ stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody); }
    toast('✅ 已导入 ' + n + ' 行');
    inp.value = '';
  };
  reader.readAsText(file, 'UTF-8');
}
function stGetDef(k){ return stDefs[k]||null; }
/* 🖨 打印预览：URL 带 print=1 时页面渲染完自动调起浏览器打印对话框（全局生效 · 含 M3 旧格式表单） */
if(location.search.indexOf("print=1") >= 0){
  setTimeout(function(){ window.print(); }, 700);
}
/* 🧮 P1-6 公式函数库（白名单 · 子表计算列/表达式用 F.xxx()） */
var F = {
  round:function(x,n){ var p=Math.pow(10,n==null?2:n); return Math.round((parseFloat(x)||0)*p)/p; },
  floor:Math.floor, ceil:Math.ceil, abs:Math.abs,
  min:function(){ return Math.min.apply(null,[].slice.call(arguments).map(function(v){return parseFloat(v)||0;})); },
  max:function(){ return Math.max.apply(null,[].slice.call(arguments).map(function(v){return parseFloat(v)||0;})); },
  sum:function(a){ return (a||[]).reduce(function(s,v){ return s+(parseFloat(v)||0); },0); },
  avg:function(a){ var arr=a||[]; return arr.length?F.sum(arr)/arr.length:0; },
  if:function(c,a,b){ return c?a:b; },
  tax:function(amt,rate){ return F.round(amt*(rate==null?0.13:rate)); },
  price:function(amt){ return F.round(amt,2); },
  num:function(v){ var n=parseFloat(String(v==null?'':v).replace(/[^\d.-]/g,'')); return isNaN(n)?0:n; },
  len:function(s){ return String(s==null?'':s).length; },
  upper:function(s){ return String(s==null?'':s).toUpperCase(); },
  lower:function(s){ return String(s==null?'':s).toLowerCase(); }
};
function stEval(expr, get){
  var keys = expr.match(/[a-zA-Z_][a-zA-Z0-9_]*/g)||[];
  var fn = Function.apply(null, keys.concat(['F'], ['return ('+expr+');']));
  var args = keys.map(function(k){ return get(k); });
  args.push(F);
  var v = fn.apply(null, args);
  return Math.round(v*100)/100;
}
function stCalcRow(tr, subKey){
  var get = function(f){ var el = tr.querySelector('input[data-f="'+f+'"]'); var v = el ? parseFloat(el.value) : NaN; return isNaN(v)?0:v; };
  // S3 v2 控件通用：calc span 自带 data-expr（不依赖 stDefs）
  tr.querySelectorAll('.st-calc[data-expr]').forEach(function(el){
    try { el.textContent = stEval(el.getAttribute('data-expr'), get); } catch(e){ el.textContent=''; }
  });
  var s = stGetDef(subKey); if(!s) return;
  (s.cols||[]).forEach(function(c){
    if((c.ftype||'')==='calc' && c.expr){
      var el = tr.querySelector('.st-calc[data-calc="'+c.field+'"]');
      if(!el) return;
      try { el.textContent = stEval(c.expr, get); } catch(e){ el.textContent=''; }
    }
  });
}
function stSumAll(tbody){
  var sub = tbody.closest('.subcard');
  if(!sub) return;
  // S2/S3 通用：sum 列清单从 data-sums 读（M3 + v2 统一）
  var sumFields = (sub.getAttribute('data-sums')||'').split(',').filter(Boolean);
  sumFields.forEach(function(f){
    var total = 0;
    tbody.querySelectorAll('.st-row').forEach(function(tr){
      var el = tr.querySelector('.st-calc[data-calc="'+f+'"]');
      if(el && el.textContent!==''){ total += parseFloat(el.textContent)||0; }
      else { var inp = tr.querySelector('input[data-f="'+f+'"]'); if(inp){ total += parseFloat(inp.value)||0; } }
    });
    sub.querySelectorAll('.st-sum[data-sum="'+f+'"]').forEach(function(sumEl){ sumEl.textContent = Math.round(total*100)/100; });
  });
}
function stReindex(tbody){
  var subKey = tbody.getAttribute('data-sub');
  tbody.querySelectorAll('.st-row').forEach(function(tr, i){
    tr.querySelector('.st-no').textContent = i+1;
    tr.querySelectorAll('input[data-f]').forEach(function(inp){
      inp.name = '_subs['+subKey+']['+i+']['+inp.getAttribute('data-f')+']';
    });
  });
}
function addRow(btn){
  var tbody = btn.closest('table').querySelector('.st-body');
  // S4 行数上限保护（max_rows，默认 500）
  var sub = tbody.closest('.subcard');
  var maxRows = parseInt(sub ? sub.getAttribute('data-max-rows')||'0' : '0',10);
  if(maxRows > 0 && tbody.querySelectorAll('.st-row').length >= maxRows){
    toast('已达行数上限 '+maxRows+' 行，请分批/合并（防卡顿）'); return;
  }
  var tpl = tbody.querySelector('.st-row');
  var row = tpl.cloneNode(true);
  row.querySelectorAll('input[data-f]').forEach(function(i){ i.value=''; i.removeAttribute('required'); });
  row.querySelectorAll('.st-calc').forEach(function(s){ s.textContent=''; });
  tbody.appendChild(row);
  stReindex(tbody);
  stSumAll(tbody);
  stPageRefresh(tbody);
  var first = row.querySelector('input[data-f]'); if(first) first.focus();
}
function delRow(btn){
  var tbody = btn.closest('.st-body');
  if(tbody.querySelectorAll('.st-row').length<=1){ toast('至少保留一行'); return; }
  btn.closest('.st-row').remove();
  stReindex(tbody); stSumAll(tbody);
  stPageRefresh(tbody);
}
/* 📄 子表分页（page_size>0）：行多分页显示 · 打印时全量多页渲染（CSS @media print 展开） */
function stPage(btn, dir){
  var bar = btn.closest('.st-pagebar');
  var sub = bar.closest('.subcard');
  var cur = parseInt(sub.getAttribute('data-pg-cur')||'1',10);
  stPageGo(sub, cur + dir);
}
function stPageGo(sub, pg){
  var size = parseInt(sub.getAttribute('data-pg-size')||'0',10);
  if(size<=0) return;
  var tbody = sub.querySelector('.st-body');
  var rows = tbody.querySelectorAll('.st-row');
  var total = rows.length;
  var pages = Math.max(1, Math.ceil(total/size));
  pg = Math.min(Math.max(1, pg), pages);
  sub.setAttribute('data-pg-cur', pg);
  rows.forEach(function(tr, i){
    var rp = Math.floor(i/size)+1;
    tr.classList.toggle('st-hide', rp !== pg);
  });
  var bar = sub.querySelector('.st-pagebar');
  if(!bar) return;
  var prev=bar.querySelector('.st-pg-prev'), next=bar.querySelector('.st-pg-next');
  if(prev) prev.disabled = pg<=1;
  if(next) next.disabled = pg>=pages;
  var curEl=bar.querySelector('.st-pg-cur');  if(curEl) curEl.textContent = pg;
  var totEl=bar.querySelector('.st-pg-tot');  if(totEl) totEl.textContent = pages;
  var rowsEl=bar.querySelector('.st-pg-rows'); if(rowsEl) rowsEl.textContent = total;
}
function stPageRefresh(tbody){
  var sub = tbody.closest('.subcard');
  if(!sub || !sub.getAttribute('data-pg-size')) return;
  stPageGo(sub, parseInt(sub.getAttribute('data-pg-cur')||'1',10));
}
/* 🧱 S2 块化打印：sum_pos=page 的子表按每页行数切块（表头+本页行+页尾小计），块间强制分页，末页总计 */
var _stBlocks = null;
window.addEventListener('beforeprint', stBeforePrint);
window.addEventListener('afterprint', stAfterPrint);
function stBeforePrint(){
  _stBlocks = [];
  document.querySelectorAll('.subcard[data-sum-pos="page"]').forEach(function(sub){
    var size = parseInt(sub.getAttribute('data-pg-size')||'0',10);
    if(size<=0) size = 15;
    var tbody = sub.querySelector('.st-body');
    if(!tbody) return;
    var rows = Array.prototype.slice.call(tbody.querySelectorAll('.st-row'));
    if(!rows.length) return;
    var sumFields = (sub.getAttribute('data-sums')||'').split(',').filter(Boolean);
    var colCount = (sub.querySelector('.subtable thead th') ? sub.querySelectorAll('.subtable thead th').length : 2);
    var block = { sub: sub, holder: document.createElement('div'), tables: [] };
    sub.insertBefore(block.holder, sub.querySelector('.subtable'));
    for(var i=0;i<rows.length;i+=size){
      var table = document.createElement('table');
      table.className = 'subtable';
      table.style.cssText = 'width:100%;border-collapse:collapse;font-size:12px';
      var th0 = sub.querySelector('.subtable thead');
      if(th0) table.appendChild(th0.cloneNode(true));
      var b = document.createElement('tbody');
      rows.slice(i, i+size).forEach(function(tr){ b.appendChild(tr); });
      table.appendChild(b);
      if(sumFields.length){
        var tf = document.createElement('tfoot');
        var tr2 = document.createElement('tr');
        var td2 = document.createElement('td');
        td2.colSpan = colCount;
        td2.style.cssText = 'padding:6px 10px;text-align:right;font-weight:600;background:#FAEEDA;border-top:1px solid #EF9F27';
        var sums = sumFields.map(function(f){
          var t=0;
          b.querySelectorAll('.st-row').forEach(function(r){
            var el=r.querySelector('.st-calc[data-calc="'+f+'"]');
            if(el && el.textContent!==''){ t+=parseFloat(el.textContent)||0; }
            else { var inp=r.querySelector('input[data-f="'+f+'"]'); if(inp){ t+=parseFloat(inp.value)||0; } }
          });
          var lbl = sub.querySelector('.st-sum[data-sum="'+f+'"]');
          var lname = lbl ? (lbl.parentNode.textContent||'').replace(/\d|：/g,'').trim() : f;
          return lname+'='+(Math.round(t*100)/100);
        });
        var last = i+size >= rows.length;
        td2.textContent = (last ? '总计' : '本页小计') + '：' + sums.join('   ');
        tr2.appendChild(td2);
        tf.appendChild(tr2);
        table.appendChild(tf);
      }
      block.holder.appendChild(table);
      if(i+size < rows.length){
        var pb = document.createElement('div');
        pb.style.cssText = 'break-after:page;page-break-after:always;height:0';
        block.holder.appendChild(pb);
      }
    }
    block.tables = block.holder.children;
    var tbl0 = sub.querySelector('.subtable'); if(tbl0) tbl0.style.display = 'none';
    var bar = sub.querySelector('.st-pagebar'); if(bar) bar.style.display = 'none';
    _stBlocks.push(block);
  });
}
function stAfterPrint(){
  if(!_stBlocks) return;
  _stBlocks.forEach(function(b){
    var sub = b.sub;
    var tbl0 = sub.querySelector('.subtable'); if(tbl0) tbl0.style.display = '';
    var bar = sub.querySelector('.st-pagebar'); if(bar) bar.style.display = '';
    var tbody = sub.querySelector('.st-body');
    if(tbody){
      var all = [];
      Array.prototype.forEach.call(b.holder.querySelectorAll('.st-row'), function(tr){ all.push(tr); });
      all.forEach(function(tr){ tbody.appendChild(tr); });
      stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody);
    }
    b.holder.remove();
  });
  _stBlocks = null;
}
document.querySelectorAll('.st-body').forEach(function(tb){
  var subKey = tb.getAttribute('data-sub');
  tb.addEventListener('input', function(ev){
    var tr = ev.target.closest('.st-row'); if(!tr) return;
    stCalcRow(tr, subKey); stSumAll(tb);
  });
  tb.querySelectorAll('.st-row').forEach(function(tr){ stCalcRow(tr, subKey); });
  stSumAll(tb);
  if(tb.closest('.subcard') && tb.closest('.subcard').getAttribute('data-pg-size')) stPageGo(tb.closest('.subcard'), 1);
});

/* ============ 🤖 AI 辅助录入 ============ */
function aiStatus(s){ var el=document.getElementById('ai-status'); if(el) el.textContent=s; }
var aiOkFn=null;
function aiModal(title, bodyHtml, okText, okFn){
  aiOkFn=okFn;
  var mk='<div id="ai-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:120"><div style="background:var(--white);border-radius:14px;padding:18px;width:520px;max-height:86vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;margin-bottom:12px"><h3 style="margin:0;font-size:15px">'+title+'</h3><span style="flex:1"></span><button onclick="document.getElementById(\'ai-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk+=bodyHtml;
  mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button onclick="document.getElementById(\'ai-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button id="ai-ok" onclick="if(aiOkFn){try{aiOkFn();}catch(e){aiStatus(\'❌ 操作失败\');document.getElementById(\'ai-modal\').remove();}}" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">'+okText+'</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  return document.getElementById('ai-modal');
}
function aiPost(payload, done){
  aiStatus('⏳ AI 分析中…');
  fetch('/api/forms/ai-extract',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({form:FORM_CODE},payload))})
    .then(function(r){return r.json();}).then(function(j){
      if(!j.ok){ aiStatus('❌ '+(j.error||'失败')); if(done) done(j); return; }
      var n=fillResult(j);
      if(n>0){ showAiDraftBar(n); aiStatus('✅ 已填充 '+n+' 处——AI 只出草案，请确认或撤销（保存=确认）'); }
      else { aiStatus('⚠️ 未识别到可填充字段，可手动调整'); }
      if(done) done(j);
    }).catch(function(e){ aiStatus('❌ 网络错误'); });
}
/* 🤖 AI 草案态：AI 填充 = 草案（高亮+可撤销），保存/确认后才算正式（核心范式界面化） */
var __aiDraft=[]; /* [{el, old}] */
function aiDraftMark(el, oldVal){
  if(!el) return;
  __aiDraft.push({el:el, old:oldVal});
  el.classList.add('ai-draft');
}
function showAiDraftBar(n){
  var old=document.getElementById('ai-draft-bar');
  if(old) old.remove();
  var bar=document.createElement('div');
  bar.id='ai-draft-bar';
  bar.innerHTML='🤖 <b>AI 草案（'+n+' 处）</b><span style="flex:1">黄色高亮 = AI 填入，待人工确认</span>'
    +'<button class="draft-ok" onclick="confirmAiDraft()">✅ 全部确认</button>'
    +'<button class="draft-undo" onclick="undoAiDraft()">↩ 撤销</button>';
  var st=document.getElementById('ai-status');
  (st ? st.parentNode : document.querySelector('.ai-bar')).appendChild(bar);
}
function confirmAiDraft(){
  __aiDraft.forEach(function(d){ d.el.classList.remove('ai-draft'); });
  __aiDraft=[];
  var b=document.getElementById('ai-draft-bar'); if(b) b.remove();
  aiStatus('✅ AI 草案已确认（保存后生效）');
}
function undoAiDraft(){
  __aiDraft.forEach(function(d){ d.el.value=d.old; d.el.classList.remove('ai-draft'); d.el.dispatchEvent(new Event('input',{bubbles:true})); });
  __aiDraft=[];
  var b=document.getElementById('ai-draft-bar'); if(b) b.remove();
  aiStatus('↩ 已撤销 AI 草案');
}
/* 保存 = 人工确认：提交时清除草案视觉（值随表单正常提交） */
(function(){
  var f=document.getElementById('form');
  if(!f) return;
  f.addEventListener('submit', function(){ __aiDraft.forEach(function(d){ d.el.classList.remove('ai-draft'); }); __aiDraft=[]; });
})();
/* 📝 草稿自动保存（2026-08-16 · 小八简化方案：localStorage + 5s 节流，零后端零新表）——仅新表单 */
(function(){
  var editId=0, ei=document.querySelector('#form [name=edit_id]');
  if(ei) editId=parseInt(ei.value||'0',10)||0;
  if(editId>0) return; /* 编辑已有记录不存草稿（库里有兜底） */
  var KEY='draft_'+FORM_CODE+'_new';
  var serialize=function(){
    var o={};
    document.querySelectorAll('#form input:not([type=hidden]):not([type=file]):not([type=checkbox]):not([type=radio]), #form select, #form textarea').forEach(function(el){
      if(el.name && el.name!=='act') o[el.name]=el.value;
    });
    return JSON.stringify(o);
  };
  var restore=function(str){
    var o={}; try{ o=JSON.parse(str||'{}'); }catch(e){ return 0; }
    var n=0;
    Object.keys(o).forEach(function(k){
      if(k.indexOf('_subs')===0) return;
      var el=document.querySelector('#form [name="'+k+'"]');
      if(el){ el.value=o[k]; el.dispatchEvent(new Event('input',{bubbles:true})); n++; }
    });
    return n;
  };
  /* 恢复 */
  try{
    var saved=localStorage.getItem(KEY);
    if(saved){
      var n=restore(saved);
      if(n>0) toast('📝 已恢复未保存草稿（'+n+' 字段），请核对后保存');
    }
  }catch(e){}
  /* 5s 节流保存 */
  setInterval(function(){
    try{ localStorage.setItem(KEY, serialize()); }catch(e){}
  }, 5000);
  /* 提交即清草稿 */
  var f=document.getElementById('form');
  if(f) f.addEventListener('submit', function(){ try{ localStorage.removeItem(KEY); }catch(e){} });
})();
/* 🎯 必填字段级红标（2026-08-16）：原生校验捕获 invalid → 逐字段红标 + 滚动定位 + 顶部汇总，替代浏览器气泡 */
(function(){
  var f=document.getElementById('form');
  if(!f) return;
  var clearErr=function(el){
    el.classList.remove('f-err');
    var fld=el.closest('.field'); if(fld) fld.classList.remove('f-err');
  };
  f.addEventListener('invalid', function(e){
    var el=e.target;
    if(!el || !el.matches('input,select,textarea')) return;
    e.preventDefault(); /* 禁浏览器气泡 */
    el.classList.add('f-err');
    var fld=el.closest('.field'); if(fld) fld.classList.add('f-err');
  }, true);
  f.addEventListener('input', function(e){ if(e.target && e.target.matches('.f-err')) clearErr(e.target); }, true);
  f.addEventListener('change', function(e){ if(e.target && e.target.matches('.f-err')) clearErr(e.target); }, true);
  f.addEventListener('submit', function(e){
    var errs=f.querySelectorAll('.f-err');
    if(errs.length){
      e.preventDefault();
      var first=errs[0];
      first.scrollIntoView({behavior:'smooth', block:'center'});
      first.focus({preventScroll:true});
      toast('请填写 ' + errs.length + ' 个必填字段（已红标定位）');
      return false;
    }
  });
})();
function fmtDate(s){
  if(!s) return '';
  s=String(s).trim();
  if(/^\d{4}-\d{2}-\d{2}/.test(s)) return s.slice(0,10);
  var m=s.match(/(\d{4})[年\/.\-](\d{1,2})[月\/.\-](\d{1,2})/);
  if(m) return m[1]+'-'+('0'+m[2]).slice(-2)+'-'+('0'+m[3]).slice(-2);
  m=s.match(/(\d{1,2})[月\/.](\d{1,2})日?/);
  if(m){ var y=new Date().getFullYear(); return y+'-'+('0'+m[1]).slice(-2)+'-'+('0'+m[2]).slice(-2); }
  return '';
}
function fillResult(j){
  var n=0;
  var fields=j.fields||{};
  Object.keys(fields).forEach(function(k){
    var el=document.querySelector('[name="'+k+'"]');
    if(!el) return;
    var v=(fields[k]===null||fields[k]===undefined)?'':String(fields[k]);
    var oldVal=el.value;
    if(el.tagName==='SELECT'){ var hit=false; for(var i=0;i<el.options.length;i++){ if(el.options[i].value===v){ el.selectedIndex=i; hit=true; break; } } if(!hit) el.selectedIndex=0; }
    else if(el.tagName==='INPUT' && el.type==='date'){ el.value=fmtDate(v); }
    else { el.value=v; }
    aiDraftMark(el, oldVal); /* 🤖 草案态 */
    el.dispatchEvent(new Event('input',{bubbles:true}));
    n++;
  });
  var subs=j.sub||{};
  Object.keys(subs).forEach(function(sk){ n+=fillSub(sk, subs[sk]); });
  return n;
}
function fillSub(subKey, rows){
  var tbody=document.querySelector('.subcard[data-sub="'+subKey+'"] .st-body');
  if(!tbody||!rows||!rows.length) return 0;
  while(tbody.querySelectorAll('.st-row').length>1){ var lr=tbody.querySelector('.st-row:last-child'); lr.parentNode.removeChild(lr); }
  var first=tbody.querySelector('.st-row');
  fillSubRow(first, rows[0]);
  for(var i=1;i<rows.length;i++){
    addRow(tbody.closest('table').querySelector('.st-add'));
    var trs=tbody.querySelectorAll('.st-row');
    fillSubRow(trs[trs.length-1], rows[i]);
  }
  stSumAll(tbody);
  stPageRefresh(tbody);
  return rows.length;
}
function fillSubRow(tr, row){
  Object.keys(row).forEach(function(fk){
    var inp=tr.querySelector('input[data-f="'+fk+'"]');
    if(inp){ var old=inp.value; inp.value=(row[fk]===null||row[fk]===undefined)?'':String(row[fk]); aiDraftMark(inp, old); }
  });
  var sk=tr.closest('.st-body').getAttribute('data-sub');
  stCalcRow(tr, sk);
}

/* ============ 📄 富文本 A4：字段套打 · AI 润色 · 像素级打印 · 模板 ============ */
function rtBar(box){ return box.querySelector('.rt-bar'); }
function rtEditor(box){ return box.querySelector('.rt-editor'); }
function rtTextarea(box){ return box.querySelector('textarea'); }
function syncRtAll(){ document.querySelectorAll('.rt-box').forEach(function(b){ rtTextarea(b).value = rtEditor(b).innerHTML; }); }
/* 🧱 biz 初始化：关注分析统计 */
document.addEventListener('DOMContentLoaded', function(){ setTimeout(bizFillStats, 300); });
document.addEventListener('input', function(ev){ if(ev.target.closest('.biz-sec')) bizFillStats(); });
document.addEventListener('change', function(ev){ if(ev.target.closest('.biz-sec')) bizFillStats(); });
function rtFocus(bar){
  var ed = bar.closest('.rt-box').querySelector('.rt-editor');
  ed.focus();
  var sel = window.getSelection();
  if(sel.rangeCount===0){ var r=document.createRange(); r.selectNodeContents(ed); r.collapse(false); sel.addRange(r); }
}
document.addEventListener('click', function(ev){
  var b = ev.target.closest ? ev.target.closest('.rt-b') : null;
  if(!b) return;
  var box = b.closest('.rt-box'), ed = rtEditor(box);
  var cmd = b.getAttribute('data-cmd'), block = b.getAttribute('data-block'), fn = b.getAttribute('data-fn');
  if(cmd){ rtFocus(rtBar(box)); document.execCommand(cmd); syncRtAll(); }
  else if(block){ rtFocus(rtBar(box)); document.execCommand('formatBlock', false, block === 'p' ? 'p' : block); syncRtAll(); }
  else if(fn === 'fontsize'){ return; }
  else if(fn === 'table'){ rtFocus(rtBar(box)); var html='<table><tr><td>内容</td><td>内容</td></tr><tr><td>内容</td><td>内容</td></tr></table><p><br></p>'; document.execCommand('insertHTML', false, html); syncRtAll(); }
  else if(fn === 'link'){ rtFocus(rtBar(box)); var u=prompt('链接地址：','https://'); if(u) document.execCommand('createLink', false, u); syncRtAll(); }
  else if(fn === 'image'){ rtFocus(rtBar(box)); var iu=prompt('图片 URL：',''); if(iu) document.execCommand('insertImage', false, iu); syncRtAll(); }
  else if(fn === 'hr'){ rtFocus(rtBar(box)); document.execCommand('insertHorizontalRule'); syncRtAll(); }
  else if(fn === 'field'){ rtInsertField(box); }
  else if(fn === 'polish'){ rtPolish(box); }
  else if(fn === 'print'){ rtPrint(box); }
  else if(fn === 'tpl'){ rtTpl(box); }
});
document.addEventListener('change', function(ev){
  if(ev.target.classList && ev.target.classList.contains('rt-size')){
    var box = ev.target.closest('.rt-box'), ed = rtEditor(box);
    var v = ev.target.value; if(!v) return;
    rtFocus(rtBar(box)); document.execCommand('fontSize', false, '7'); // 占位，实际用字号 span
    // 用 fontName 兼容方式设置字号
    try{ document.execCommand('fontSize', false, v === '12' ? '1' : v === '14' ? '2' : v === '16' ? '3' : v === '18' ? '4' : v === '20' ? '5' : v === '24' ? '6' : '7'); }catch(e){}
    syncRtAll();
  }
});
/* 📌 插入表单字段占位符 */
function rtInsertField(box){
  var mk='<div id="rtf-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:130"><div style="background:var(--white);border-radius:14px;padding:18px;width:420px">';
  mk+='<h3 style="margin:0 0 10px;font-size:15px">📌 插入表单字段</h3>';
  mk+='<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">点击字段插入占位符 <code>{{字段}}</code>，打印时自动替换为表单中填写的值（合同模板套打）</div>';
  mk+='<div style="max-height:300px;overflow:auto;display:flex;flex-direction:column;gap:4px">';
  RT_FIELDS.forEach(function(f){
    mk+='<button onclick="rtIns(\''+f.field+'\',\''+f.label.replace(/'/g,"\\'")+'\')" style="text-align:left;padding:7px 12px;border:1px solid var(--line-2);border-radius:8px;background:var(--white);cursor:pointer;font-size:13px">'+f.label+' <code style="color:#B08628;font-size:11px">&#123;&#123;'+f.field+'&#125;&#125;</code></button>';
  });
  mk+='</div><div style="margin-top:12px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'rtf-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  document.getElementById('rtf-modal').__box = box;
}
function rtIns(field, label){
  var box = document.querySelector('#rtf-modal').__box;
  document.getElementById('rtf-modal').remove();
  var ed = rtEditor(box); ed.focus();
  var html='<span class="rt-ph" data-field="'+field+'" contenteditable="false">&#123;&#123;'+label+'&#125;&#125;</span>&nbsp;';
  document.execCommand('insertHTML', false, html);
  syncRtAll();
}
/* ✨ AI 润色（段落级保结构） */
function rtPolish(box){
  var ed = rtEditor(box);
  var paras = [];
  ed.querySelectorAll('p,h1,h2,h3,li,div').forEach(function(el){
    var t = (el.innerText||'').trim();
    if(t) paras.push({el:el, text:t});
  });
  if(!paras.length){ toast('没有可润色的内容'); return; }
  var raw = paras.map(function(p){ return p.text; }).join('\n\n');
  var btn = box.querySelector('.rt-b[data-fn="polish"]'); btn.textContent='⏳ 润色中…'; btn.style.opacity=.5;
  fetch('/api/forms/ai-polish',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:raw, tone:'正式'})})
    .then(function(r){return r.json();}).then(function(j){
      btn.textContent='✨ AI 润色'; btn.style.opacity=1;
      if(!j.ok){ toast(j.error||'润色失败'); return; }
      var out = (j.text||'').split(/\n{2,}/).map(function(s){return s.trim();}).filter(Boolean);
      if(out.length === paras.length){
        paras.forEach(function(p, i){ p.el.textContent = out[i]; });
      } else {
        // 段落数不匹配 → 整文替换
        ed.innerHTML = out.map(function(s){ return '<p>' + s.replace(/&/g,'&amp;').replace(/</g,'&lt;') + '</p>'; }).join('');
      }
      syncRtAll();
      toast('✅ 润色完成（已按段落回填）');
    }).catch(function(){ btn.textContent='✨ AI 润色'; btn.style.opacity=1; toast('网络错误'); });
}
/* 🖨 像素级 A4 打印（占位符替换为表单值） */
function rtPrint(box){
  var ed = rtEditor(box);
  // 克隆内容并替换占位符
  var clone = ed.cloneNode(true);
  var filled = 0;
  clone.querySelectorAll('.rt-ph[data-field]').forEach(function(ph){
    var f = ph.getAttribute('data-field');
    var src = document.querySelector('[name="'+f+'"]');
    var v = src ? (src.value || '') : '';
    if(v !== ''){ var tn = document.createTextNode(v); ph.parentNode.replaceChild(tn, ph); filled++; }
  });
  var bodyHtml = clone.innerHTML;
  // 页面设置（localStorage 按字段）
  var paper = JSON.parse(localStorage.getItem('rt_paper_'+box.getAttribute('data-field')) || '{}');
  var size = paper.size || 'A4';
  var orient = paper.orient || 'port';
  var margin = paper.margin || '15mm 13mm';
  var cssSize = orient === 'land' ? 'A4 landscape' : size;
  var iframe = document.createElement('iframe');
  iframe.style.cssText = 'position:fixed;right:-9999px;bottom:0;width:0;height:0;border:0';
  document.body.appendChild(iframe);
  var doc = iframe.contentDocument || iframe.contentWindow.document;
  doc.open();
  doc.write('<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
    + '@page{size:' + cssSize + ';margin:' + margin + '}'
    + 'html,body{margin:0;padding:0;color:#000;font-family:"宋体",SimSun,"微软雅黑",serif;font-size:14px;line-height:1.8}'
    + 'h1{font-size:22px}h2{font-size:18px}h3{font-size:16px}'
    + 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #999;padding:5px 9px}'
    + '.rt-ph{display:inline-block;color:#333;background:none;border:1px solid #999;padding:0 6px;font-weight:normal}'
    + '</style></head><body>' + bodyHtml + '</body></html>');
  doc.close();
  iframe.onload = function(){
    setTimeout(function(){
      iframe.contentWindow.focus();
      iframe.contentWindow.print();
      setTimeout(function(){ iframe.remove(); }, 1000);
    }, 200);
  };
  if(filled) toast('已将 ' + filled + ' 个字段值套打到文档');
  /* 页面设置弹窗（打印前可调）——首次打印提示即可，后续在工具栏外设置 */
}
/* 📋 模板：保存 / 套用（localStorage） */
function rtTpl(box){
  var ed = rtEditor(box);
  var key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {};
  try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  var names = Object.keys(tpls);
  var mk='<div id="rtt-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:130"><div style="background:var(--white);border-radius:14px;padding:18px;width:440px">';
  mk+='<h3 style="margin:0 0 10px;font-size:15px">📋 文档模板</h3>';
  mk+='<div style="display:flex;gap:8px;margin-bottom:12px"><input id="rtt-name" placeholder="模板名称（如 采购合同模板）" style="flex:1;padding:7px;border:1px solid var(--line-2);border-radius:8px;font-size:13px">';
  mk+='<button onclick="rtTplSave()" style="padding:7px 14px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">💾 存为模板</button></div>';
  mk+='<div style="max-height:260px;overflow:auto;display:flex;flex-direction:column;gap:4px">';
  if(!names.length) mk+='<div style="color:var(--sub);font-size:12px;text-align:center;padding:16px">暂无模板 — 编辑好内容后存为模板，套用即可快速生成合同/文档</div>';
  names.forEach(function(nm){
    mk+='<div style="display:flex;align-items:center;gap:6px;border:1px solid var(--line-2);border-radius:8px;padding:6px 10px"><span style="flex:1;font-size:13px">📄 '+nm+'</span>';
    mk+='<button onclick="rtTplUse(\''+nm.replace(/'/g,"\\'")+'\')" style="padding:4px 10px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:11px">套用</button>';
    mk+='<button onclick="rtTplDel(\''+nm.replace(/'/g,"\\'")+'\')" style="padding:4px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button></div>';
  });
  mk+='</div><div style="margin-top:12px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'rtt-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  document.getElementById('rtt-modal').__box = box;
}
function rtTplBox(){ return document.getElementById('rtt-modal').__box; }
function rtTplSave(){
  var nm = document.getElementById('rtt-name').value.trim();
  if(!nm){ toast('请输入模板名称'); return; }
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  tpls[nm] = rtEditor(box).innerHTML;
  localStorage.setItem(key, JSON.stringify(tpls));
  toast('✅ 已保存模板「' + nm + '」'); rtTpl(box);
}
function rtTplUse(nm){
  if(!confirm('套用模板将覆盖当前内容，确认？')) return;
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  if(!tpls[nm]){ toast('模板不存在'); return; }
  rtEditor(box).innerHTML = tpls[nm];
  syncRtAll();
  document.getElementById('rtt-modal').remove();
  toast('✅ 已套用模板');
}
function rtTplDel(nm){
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  delete tpls[nm];
  localStorage.setItem(key, JSON.stringify(tpls));
  rtTpl(box);
}

/* ============ 💬 评论区（小星星评价） ============ */
function esc(s){ var d=document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
var cmRecordId = 0, cmRating = 0, cmMe = '';
function starsHtml(rating, ro){
  var h = '<span class="stars' + (ro ? ' ro' : '') + '" style="font-size:' + (ro ? '14px' : '20px') + '">';
  for (var i = 1; i <= 5; i++) { h += '<i class="' + (i <= rating ? 'on' : '') + '">★</i>'; }
  h += '</span>';
  return h;
}
function openComments(recordId, title){
  cmRecordId = recordId; cmRating = 0;
  var mk = '<div id="cm-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:140"><div style="background:var(--white);border-radius:14px;padding:18px;width:560px;max-height:86vh;display:flex;flex-direction:column">';
  mk += '<div style="display:flex;align-items:center;gap:8px;margin-bottom:4px"><h3 style="margin:0;font-size:15px">💬 评论区</h3><code style="background:#f4f4f4;padding:2px 8px;border-radius:5px;font-size:12px">' + esc(title) + '</code><span id="cm-avg" style="font-size:12px;color:#B08628"></span><span style="flex:1"></span>';
  mk += '<button onclick="document.getElementById(\'cm-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk += '<div id="cm-list" style="flex:1;overflow-y:auto;min-height:120px;max-height:44vh;margin:8px 0;display:flex;flex-direction:column;gap:8px"></div>';
  mk += '<div style="border-top:1px solid #F0EFEC;padding-top:10px">';
  mk += '<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px"><span style="font-size:12px;color:#8A6116">我的评价</span><span id="cm-stars" style="cursor:pointer;font-size:22px">' + starsHtml(0, false) + '</span><span id="cm-rating-txt" style="font-size:12px;color:var(--warm-gray)">点星打分（选填）</span></div>';
  mk += '<div style="display:flex;gap:8px;align-items:flex-end"><textarea id="cm-text" rows="2" placeholder="写下评审意见…" style="flex:1;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px;resize:vertical"></textarea>';
  mk += '<button onclick="postComment()" style="padding:8px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:13px;white-space:nowrap">发表</button></div></div>';
  mk += '</div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
  // 星级点选（事件委托：重建 innerHTML 后监听不丢失）
  var starBox = document.getElementById('cm-stars');
  starBox.addEventListener('click', function(ev){
    var ic = ev.target.closest ? ev.target.closest('i') : null;
    if (!ic) return;
    var idx = Array.prototype.indexOf.call(starBox.querySelectorAll('i'), ic);
    if (idx < 0) return;
    cmRating = idx + 1;
    starBox.querySelectorAll('i').forEach(function(x, j){ x.classList.toggle('on', j <= idx); });
    document.getElementById('cm-rating-txt').textContent = cmRating + ' 星';
  });
  loadComments();
}
function loadComments(){
  fetch('/api/forms/comments?form=' + encodeURIComponent(FORM_CODE) + '&record_id=' + cmRecordId)
    .then(function(r){ return r.json(); }).then(function(j){
      if (!j.ok) return;
      var avgEl = document.getElementById('cm-avg');
      avgEl.innerHTML = j.count ? '&nbsp;·&nbsp;' + starsHtml(Math.round(j.avg), true) + ' ' + j.avg + '（' + j.count + ' 条）' : '';
      var list = document.getElementById('cm-list');
      if (!j.comments.length) { list.innerHTML = '<div style="text-align:center;color:var(--warm-gray);font-size:12px;padding:20px">暂无评论 — 来打颗星说两句吧 ⭐</div>'; return; }
      list.innerHTML = j.comments.map(function(c){
        var h = '<div style="border:1px solid #F0EFEC;border-radius:10px;padding:8px 10px;background:#FAFBFA">';
        h += '<div style="display:flex;align-items:center;gap:8px;font-size:12px"><b>👤 ' + esc(c.created_by) + '</b>' + starsHtml((c.rating || 0), true) + '<span style="flex:1"></span><span style="color:var(--warm-gray);font-size:11px">' + esc(c.created_at || '') + '</span>';
        if (c.created_by === cmMe) { h += '<button onclick="delComment(' + c.id + ')" style="padding:2px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button>'; }
        h += '</div><div style="font-size:13px;margin-top:4px;color:#2C2C2A;white-space:pre-wrap">' + esc(c.content || '') + '</div></div>';
        return h;
      }).join('');
    });
}
function postComment(){
  var content = document.getElementById('cm-text').value.trim();
  if (!content && !cmRating) { toast('写点内容或打个星吧'); return; }
  fetch('/api/forms/comments', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ form: FORM_CODE, record_id: cmRecordId, rating: cmRating, content: content }) })
    .then(function(r){ return r.json(); }).then(function(j){
      if (j.ok) { document.getElementById('cm-text').value = ''; cmRating = 0; document.getElementById('cm-stars').innerHTML = starsHtml(0, false); document.getElementById('cm-rating-txt').textContent = '点星打分（选填）'; loadComments(); }
      else toast(j.error || '发表失败');
    });
}
function delComment(id){
  if (!confirm('删除这条评论？')) return;
  fetch('/api/forms/comments', { method: 'DELETE', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: id }) })
    .then(function(r){ return r.json(); }).then(function(j){ if (j.ok) loadComments(); else toast(j.error || '删除失败'); });
}
(function(){ cmMe = document.body.getAttribute('data-user') || ''; })();
/* 📷 拍照识别（jsQR 解码二维码 + 视觉模型识物识内容） */
function aiPickImage(){ document.getElementById('ai-file').click(); }
document.addEventListener('change', function(ev){
  if(ev.target && ev.target.id==='ai-file'){
    var file=ev.target.files[0]; if(!file) return;
    var img=new Image();
    var url=URL.createObjectURL(file);
    img.onload=function(){
      var canvas=document.createElement('canvas');
      var scale=Math.min(1,1280/img.width);
      canvas.width=Math.round(img.width*scale); canvas.height=Math.round(img.height*scale);
      var ctx=canvas.getContext('2d');
      ctx.drawImage(img,0,0,canvas.width,canvas.height);
      var dataUrl=canvas.toDataURL('image/jpeg',0.85);
      try{
        var iData=ctx.getImageData(0,0,canvas.width,canvas.height);
        var qr=jsQR(iData.data,canvas.width,canvas.height);
        if(qr&&qr.data){
          var codeInp=document.querySelector('input[name="code"]');
          if(codeInp&&!codeInp.value){ codeInp.value=qr.data; aiStatus('🔎 已识别二维码：'+qr.data.slice(0,40)); }
        }
      }catch(e){}
      URL.revokeObjectURL(url);
      aiPost({mode:'image', image:dataUrl});
    };
    img.src=url;
    ev.target.value='';
  }
});
/* 🎤 语音录入（Web Speech API 原生识别 → AI 提取） */
function aiVoice(){
  var SR=window.SpeechRecognition||window.webkitSpeechRecognition;
  if(!SR){ toast('当前浏览器不支持语音识别，请用 Chrome/Edge'); return; }
  var finalText='';
  var modal=aiModal('🎤 语音录入','<div style="text-align:center;padding:8px 0"><div style="font-size:34px;animation:pulse 1.2s infinite" id="voice-icon">🔴</div><div style="font-size:12px;color:#8A6116;margin:6px 0">正在聆听…请清晰说出内容</div><div id="voice-text" style="background:#FAFBFA;border:1px solid #F0EFEC;border-radius:8px;padding:10px;min-height:60px;font-size:13px;text-align:left;white-space:pre-wrap"></div></div>','✅ 提取填入',function(){ aiPost({mode:'voice',text:finalText}); document.getElementById('ai-modal').remove(); });
  var rec=new SR();
  rec.lang='zh-CN'; rec.continuous=true; rec.interimResults=true;
  rec.onresult=function(e){
    var interim='';
    for(var i=e.resultIndex;i<e.results.length;i++){
      var t=e.results[i][0].transcript;
      if(e.results[i].isFinal) finalText+=t; else interim+=t;
    }
    var box=document.getElementById('voice-text');
    if(box) box.textContent=finalText+(interim?'（'+interim+'）':'');
  };
  rec.onend=function(){ var ic=document.getElementById('voice-icon'); if(ic) ic.textContent='⏸️'; var box=document.getElementById('voice-text'); if(box&&!finalText) box.textContent='（未识别到内容，请重试）'; };
  rec.onerror=function(e){ if(e.error==='not-allowed'){ aiStatus('❌ 麦克风权限被拒绝'); } };
  rec.start();
}
/* 📋 文本批量导入（AI 转 JSON → 字段 + 子表多行） */
function aiTextImport(){
  var modal=aiModal('📋 文本批量导入','<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">粘贴文字/表格/单据内容 → AI 自动提取主字段 + 明细多行填入子表。示例：<br><code style="font-size:11px">藤椒油实验，8月9日，用量：藤椒3kg/100元、大豆油5kg/60元、盐1kg/2元</code></div><textarea id="ai-import-text" rows="6" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="粘贴要导入的文字…"></textarea>','📥 导入填充',function(){
    var t=document.getElementById('ai-import-text').value.trim();
    if(!t){ toast('请先粘贴内容'); return; }
    aiPost({mode:'text',text:t}); document.getElementById('ai-modal').remove();
  });
}
/* 🧠 AI 填充助手（智能体 + 经验库参考） */
function aiAssist(){
  var modal=aiModal('🧠 AI 填充助手','<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">描述想要的内容，AI 结合知识库历史经验生成并填入表单（仍可修改后保存）</div><textarea id="ai-assist-text" rows="4" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="例：填一份香辣牛肉酱小试记录，辣椒3kg、牛肉2kg、豆瓣酱1kg，成本约120元，口感偏辣需优化…"></textarea>','✨ 生成填入',function(){
    var t=document.getElementById('ai-assist-text').value.trim();
    if(!t){ toast('请描述内容'); return; }
    aiPost({mode:'assist',prompt:t}); document.getElementById('ai-modal').remove();
  });
}
/* G4 节点级 AI 录入套件：按节点定义的录入内容（fields + prompt）生成草案 */
var FLOW_AI_KIT = <?= $flowAiKit ? json_encode($flowAiKit, JSON_UNESCAPED_UNICODE) : 'null' ?>;
function aiNodeKit(){
  if (!FLOW_AI_KIT) { toast('当前节点未配置 AI 录入'); return; }
  var fields = (FLOW_AI_KIT.fields || '').split(',').map(function(s){ return s.trim(); }).filter(Boolean);
  var hint = '<div style="font-size:11px;color:#3B6D11;background:#E5F2E9;border-radius:8px;padding:8px 10px;margin-bottom:10px">🎯 本节点 AI 录入内容：<b>' + esc(fields.join('、')) + '</b>' + (FLOW_AI_KIT.prompt ? '<div style="margin-top:4px;color:var(--gray-4)">指引：' + esc(FLOW_AI_KIT.prompt) + '</div>' : '') + '</div>';
  var modal = aiModal('🤖 节点 AI 录入（审批补充）', hint + '<textarea id="ai-node-text" rows="4" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="补充上下文（可选）：如 本批到货验收已核对数量与质检报告一致…">' + (FLOW_AI_KIT.prompt || '') + '</textarea>', '✨ 按节点定义录入', function(){
    var ctx = document.getElementById('ai-node-text').value.trim();
    aiPost({mode:'assist', prompt:'（节点AI录入）请录入：' + fields.join('、') + '。' + (FLOW_AI_KIT.prompt ? '要求：' + FLOW_AI_KIT.prompt + '。' : '') + (ctx ? '补充上下文：' + ctx : '') + ' 只填这些字段，其余不填。'});
    document.getElementById('ai-modal').remove();
  });
}
/* M2 节点表单：填写弹窗（服务端渲染一源四渲 → 收集字段提交） */
function openNodeForm(iid){
  if (!iid) { toast('无流程实例'); return; }
  fetch('/api/flows/node-form-view?id=' + iid).then(function(r){ return r.json(); }).then(function(j){
    if (!j.ok) { toast(j.error || '加载失败'); return; }
    var meta = '<div style="font-size:11px;color:var(--sub);margin-bottom:8px">📋 ' + esc(j.form_name)
      + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) + ' ' + esc((j.submitted_at||'').substr(0,16)) : ' · 待填写')
      + '</div>';
    var body = '<div style="max-height:52vh;overflow:auto;border:1px solid var(--line);border-radius:10px;padding:12px;background:var(--white)">' + j.html + '</div>';
    aiModal('📝 填写节点表单：' + esc(j.form_name), meta + body, j.can_edit ? '💾 提交节点表单' : '关闭', function(){
      if (!j.can_edit) { document.getElementById('ai-modal').remove(); return; }
      // 收集字段
      var fields = {};
      document.querySelectorAll('#ai-modal .field input, #ai-modal .field select, #ai-modal .field textarea').forEach(function(el){
        if (!el.name || el.type === 'hidden' || el.type === 'file') { return; }
        fields[el.name] = el.value;
      });
      fetch('/api/flows/node-form', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({instance_id:iid, node_id:j.node_id, fields:fields})})
        .then(function(r){ return r.json(); }).then(function(r2){
          if (r2.ok) { toast('✅ 节点表单已提交'); document.getElementById('ai-modal').remove(); location.reload(); }
          else { toast(r2.error || '提交失败'); }
        }).catch(function(){ toast('网络错误'); });
    });
  }).catch(function(){ toast('网络错误'); });
}
<?php if (class_exists('SmartEntry', false)): ?><?= SmartEntry::js() ?><?php endif; ?>
</script>
<script src="/assets/js/enum-assist.js?v=<?= filemtime(__DIR__.'/assets/js/enum-assist.js') ?>"></script>
</body>
</html>
