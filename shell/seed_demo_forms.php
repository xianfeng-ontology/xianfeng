<?php
/* ══════════════════════════════════════════════════════════════
 * 演示表单 + 测试数据 创建脚本（老路：创建功能要有测试数据看效果）
 * 4 种单据类型，覆盖不同纸型/打印/子表能力组合：
 *   ① po-order    采购订单   三联纸 241×279 · 每页小计 · 12行分页 · 绑标准链
 *   ② ac-voucher  记账凭证   凭证纸 240×140 · 借贷两列 · 每页小计+总计
 *   ③ qc-report   质检报告   A4 单张打印 · 顶部汇总 · 行高
 *   ④ exp-form    费用报销单 A4 · 底部汇总 · 超高滚动
 * 幂等：重复运行先清理旧定义再重建（可放心重跑）
 * ══════════════════════════════════════════════════════════════ */
require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/FlowEngine.php';

$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');
$log = [];

function seed_form(array $def, array $fields, array $subTables, array $printCfg, array $codeFmt, array $records): void {
    global $pdo, $now, $log;
    $entity = $def['entity'];
    $code = $def['code'];
    // 清理旧定义（幂等）：流程实例 → 记录 → 字段 → 表单
    $pdo->prepare('DELETE FROM flow_instances WHERE biz_type=?')->execute(['form:' . $entity]);
    $pdo->prepare('DELETE FROM generic_records WHERE entity=?')->execute([$entity]);
    $pdo->prepare('DELETE FROM field_meta WHERE entity=?')->execute([$entity]);
    $pdo->prepare('DELETE FROM form_defs WHERE code=?')->execute([$code]);
    // 表单定义
    $layout = json_encode($def['layout'], JSON_UNESCAPED_UNICODE);
    $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,sub_tables,code_format,print_config,flow_id,enabled,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
        ->execute([$code, $def['name'], $entity, $layout, $def['submit_label'], json_encode($def['list_fields'], JSON_UNESCAPED_UNICODE), json_encode($subTables, JSON_UNESCAPED_UNICODE), json_encode($codeFmt, JSON_UNESCAPED_UNICODE), json_encode($printCfg, JSON_UNESCAPED_UNICODE), (int) $def['flow_id'], 'seed', $now, $now]);
    // 字段定义
    foreach ($fields as $i => $f) {
        $pdo->prepare('INSERT INTO field_meta (entity,field,label,ftype,dict_key,required,mask,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?)')
            ->execute([$entity, $f['field'], $f['label'], $f['ftype'], (string) ($f['dict_key'] ?? ''), (int) ($f['required'] ?? 0), 0, $i, $now, $now]);
    }
    // 测试数据
    foreach ($records as $r) {
        $pdo->prepare('INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES (?,?,?,?,?)')
            ->execute([$entity, json_encode($r['data'], JSON_UNESCAPED_UNICODE), (string) ($r['by'] ?? 'admin'), $now, $now]);
    }
    $log[] = "✅ 表单 [{$code}] {$def['name']} 已创建（{$def['layout'][0]['title']}… / 字段 " . count($fields) . " / 子表 " . count($subTables) . " / 记录 " . count($records) . '）';
}

/* ─── ① 采购订单：三联纸 · 每页小计 · 分页 · 绑标准链 ─── */
seed_form(
    [
        'code' => 'po-order', 'name' => '采购订单', 'entity' => 'po_order',
        'submit_label' => '提交采购', 'flow_id' => 91,
        'list_fields' => ['date', 'supplier', 'buyer'],
        'layout' => [
            ['title' => '单据信息', 'cols' => '2', 'fields' => ['date', 'supplier', 'buyer', 'remark'], 'subs' => []],
            ['title' => '采购明细', 'cols' => '1', 'fields' => [], 'subs' => [['key' => 'items', 'name' => '采购明细']]],
        ],
    ],
    [
        ['field' => 'date', 'label' => '采购日期', 'ftype' => 'date', 'required' => 1],
        ['field' => 'supplier', 'label' => '供应商', 'ftype' => 'text', 'required' => 1],
        ['field' => 'buyer', 'label' => '采购员', 'ftype' => 'text'],
        ['field' => 'remark', 'label' => '备注', 'ftype' => 'textarea'],
    ],
    [[
        'key' => 'items', 'name' => '采购明细', 'min_rows' => 1,
        'max_height' => 360, 'page_size' => 5, 'sum_pos' => 'page', 'row_height' => 32, 'max_rows' => 500,
        'cols' => [
            ['field' => 'mat_name', 'label' => '物料名称', 'ftype' => 'text', 'width' => 200, 'required' => 1],
            ['field' => 'spec', 'label' => '规格', 'ftype' => 'text', 'width' => 130],
            ['field' => 'unit', 'label' => '单位', 'ftype' => 'text', 'width' => 70],
            ['field' => 'qty', 'label' => '数量', 'ftype' => 'number', 'width' => 90, 'required' => 1],
            ['field' => 'price', 'label' => '单价', 'ftype' => 'number', 'width' => 100],
            ['field' => 'amount', 'label' => '金额', 'ftype' => 'calc', 'expr' => 'qty*price', 'width' => 110, 'sum' => 1],
        ],
    ]],
    ['paper' => 'triplex', 'paper_w' => 241, 'paper_h' => 279, 'orientation' => 'portrait',
     'margin_top' => 14, 'margin_bottom' => 14, 'margin_left' => 8, 'margin_right' => 8,
     'header' => '{{公司名}} · {{表单名}} · {{单据号}}', 'footer' => '制单：{{用户}} · 第 {{页码}} 页', 'one_page' => 0],
    ['prefix' => 'PO', 'date_format' => 'Ymd', 'seq_len' => 4],
    [
        ['by' => 'admin', 'data' => [
            'code' => 'PO-20260811-0001', 'date' => '2026-08-11', 'supplier' => '重庆瑞隆调味品有限公司', 'buyer' => '王强', 'remark' => '8 月生产备料 · 分三页打印演示',
            '_subs' => ['items' => [
                ['mat_name' => '花椒油', 'spec' => '5L/桶', 'unit' => '桶', 'qty' => 500, 'price' => 28.5, 'amount' => 14250],
                ['mat_name' => '白砂糖', 'spec' => '50kg/袋', 'unit' => '袋', 'qty' => 300, 'price' => 6.8, 'amount' => 2040],
                ['mat_name' => '辣椒红油', 'spec' => '2.5L/桶', 'unit' => '桶', 'qty' => 200, 'price' => 42, 'amount' => 8400],
                ['mat_name' => '黄豆酱', 'spec' => '25kg/桶', 'unit' => '桶', 'qty' => 150, 'price' => 19, 'amount' => 2850],
                ['mat_name' => '谷氨酸钠', 'spec' => '25kg/袋', 'unit' => '袋', 'qty' => 80, 'price' => 11.5, 'amount' => 920],
                ['mat_name' => '菜籽油', 'spec' => '5L/桶', 'unit' => '桶', 'qty' => 400, 'price' => 13.2, 'amount' => 5280],
                ['mat_name' => '食用盐', 'spec' => '25kg/袋', 'unit' => '袋', 'qty' => 250, 'price' => 2, 'amount' => 500],
                ['mat_name' => '八角', 'spec' => '10kg/箱', 'unit' => '箱', 'qty' => 60, 'price' => 35, 'amount' => 2100],
                ['mat_name' => '桂皮', 'spec' => '10kg/箱', 'unit' => '箱', 'qty' => 40, 'price' => 28, 'amount' => 1120],
                ['mat_name' => '香叶', 'spec' => '5kg/袋', 'unit' => '袋', 'qty' => 30, 'price' => 45, 'amount' => 1350],
                ['mat_name' => '小茴香', 'spec' => '10kg/箱', 'unit' => '箱', 'qty' => 50, 'price' => 22, 'amount' => 1100],
                ['mat_name' => '生姜粉', 'spec' => '10kg/箱', 'unit' => '箱', 'qty' => 45, 'price' => 16, 'amount' => 720],
            ]],
        ]],
        ['by' => 'admin', 'data' => [
            'code' => 'PO-20260811-0002', 'date' => '2026-08-11', 'supplier' => '成都川味源食品有限公司', 'buyer' => '李芳', 'remark' => '小批量补货',
            '_subs' => ['items' => [
                ['mat_name' => '豆瓣酱', 'spec' => '20kg/桶', 'unit' => '桶', 'qty' => 100, 'price' => 15.5, 'amount' => 1550],
                ['mat_name' => '泡椒', 'spec' => '10kg/箱', 'unit' => '箱', 'qty' => 80, 'price' => 12, 'amount' => 960],
                ['mat_name' => '花椒', 'spec' => '5kg/袋', 'unit' => '袋', 'qty' => 120, 'price' => 68, 'amount' => 8160],
            ]],
        ]],
    ]
);

/* ─── ② 记账凭证：凭证纸 · 借贷两列 · 每页小计+总计 ─── */
seed_form(
    [
        'code' => 'ac-voucher', 'name' => '记账凭证', 'entity' => 'ac_voucher',
        'submit_label' => '保存凭证', 'flow_id' => 0,
        'list_fields' => ['vdate', 'vno'],
        'layout' => [
            ['title' => '凭证头', 'cols' => '2', 'fields' => ['vdate', 'vno', 'maker', 'auditor'], 'subs' => []],
            ['title' => '分录明细', 'cols' => '1', 'fields' => [], 'subs' => [['key' => 'entries', 'name' => '会计分录']]],
        ],
    ],
    [
        ['field' => 'vdate', 'label' => '凭证日期', 'ftype' => 'date', 'required' => 1],
        ['field' => 'vno', 'label' => '凭证字号', 'ftype' => 'text', 'required' => 1],
        ['field' => 'maker', 'label' => '制单人', 'ftype' => 'text'],
        ['field' => 'auditor', 'label' => '审核人', 'ftype' => 'text'],
    ],
    [[
        'key' => 'entries', 'name' => '会计分录', 'min_rows' => 1,
        'max_height' => 300, 'page_size' => 4, 'sum_pos' => 'page', 'row_height' => 30, 'max_rows' => 500,
        'cols' => [
            ['field' => 'summary', 'label' => '摘要', 'ftype' => 'text', 'width' => 220, 'required' => 1],
            ['field' => 'subject', 'label' => '会计科目', 'ftype' => 'text', 'width' => 180, 'required' => 1],
            ['field' => 'debit', 'label' => '借方金额', 'ftype' => 'number', 'width' => 120, 'sum' => 1],
            ['field' => 'credit', 'label' => '贷方金额', 'ftype' => 'number', 'width' => 120, 'sum' => 1],
        ],
    ]],
    ['paper' => 'voucher', 'paper_w' => 240, 'paper_h' => 140, 'orientation' => 'landscape',
     'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 8, 'margin_right' => 8,
     'header' => '{{公司名}} · 记账凭证 · {{单据号}}', 'footer' => '制单：{{用户}} · 第 {{页码}} 页', 'one_page' => 0],
    ['prefix' => 'VZ', 'date_format' => 'Ymd', 'seq_len' => 4],
    [
        ['by' => 'admin', 'data' => [
            'code' => 'VZ-20260811-0001', 'vdate' => '2026-08-11', 'vno' => '记-001', 'maker' => '王强', 'auditor' => '',
            '_subs' => ['entries' => [
                ['summary' => '采购花椒油', 'subject' => '原材料-花椒油', 'debit' => 15000, 'credit' => ''],
                ['summary' => '采购白砂糖', 'subject' => '原材料-白砂糖', 'debit' => 8000, 'credit' => ''],
                ['summary' => '采购包装物', 'subject' => '原材料-包装物', 'debit' => 12000, 'credit' => ''],
                ['summary' => '进项税', 'subject' => '应交税费-应交增值税(进)', 'debit' => 5000, 'credit' => ''],
                ['summary' => '预付货款', 'subject' => '预付账款', 'debit' => 10000, 'credit' => ''],
                ['summary' => '银行存款付款', 'subject' => '银行存款', 'debit' => '', 'credit' => 40000],
                ['summary' => '应付瑞隆', 'subject' => '应付账款-瑞隆调味品', 'debit' => '', 'credit' => 10000],
            ]],
        ]],
        ['by' => 'admin', 'data' => [
            'code' => 'VZ-20260811-0002', 'vdate' => '2026-08-11', 'vno' => '记-002', 'maker' => '李芳', 'auditor' => '',
            '_subs' => ['entries' => [
                ['summary' => '发放工资', 'subject' => '应付职工薪酬', 'debit' => 0, 'credit' => 32000],
                ['summary' => '计提工资', 'subject' => '生产成本-直接人工', 'debit' => 20000, 'credit' => ''],
                ['summary' => '管理工资', 'subject' => '管理费用-工资', 'debit' => 8000, 'credit' => ''],
                ['summary' => '销售工资', 'subject' => '销售费用-工资', 'debit' => 4000, 'credit' => ''],
            ]],
        ]],
    ]
);

/* ─── ③ 质检报告：A4 单张 · 顶部汇总 · 行高 ─── */
seed_form(
    [
        'code' => 'qc-report', 'name' => '质检报告', 'entity' => 'qc_report',
        'submit_label' => '提交检验', 'flow_id' => 0,
        'list_fields' => ['pname', 'batch', 'qdate'],
        'layout' => [
            ['title' => '检验信息', 'cols' => '2', 'fields' => ['pname', 'batch', 'qdate', 'inspector', 'conclusion'], 'subs' => []],
            ['title' => '检验项目', 'cols' => '1', 'fields' => [], 'subs' => [['key' => 'items', 'name' => '检验项目明细']]],
        ],
    ],
    [
        ['field' => 'pname', 'label' => '产品名称', 'ftype' => 'text', 'required' => 1],
        ['field' => 'batch', 'label' => '生产批号', 'ftype' => 'text', 'required' => 1],
        ['field' => 'qdate', 'label' => '检验日期', 'ftype' => 'date'],
        ['field' => 'inspector', 'label' => '检验员', 'ftype' => 'text'],
        ['field' => 'conclusion', 'label' => '检验结论', 'ftype' => 'text'],
    ],
    [[
        'key' => 'items', 'name' => '检验项目明细', 'min_rows' => 1,
        'max_height' => 260, 'page_size' => 0, 'sum_pos' => 'top', 'row_height' => 28, 'max_rows' => 200,
        'cols' => [
            ['field' => 'item', 'label' => '检验项目', 'ftype' => 'text', 'width' => 180, 'required' => 1],
            ['field' => 'std', 'label' => '标准值', 'ftype' => 'text', 'width' => 140],
            ['field' => 'actual', 'label' => '实测值', 'ftype' => 'number', 'width' => 100],
            ['field' => 'unit', 'label' => '单位', 'ftype' => 'text', 'width' => 60],
            ['field' => 'result', 'label' => '判定', 'ftype' => 'text', 'width' => 90],
            ['field' => 'num', 'label' => '数值', 'ftype' => 'number', 'width' => 100, 'sum' => 1],
        ],
    ]],
    ['paper' => 'a4', 'paper_w' => 210, 'paper_h' => 297, 'orientation' => 'portrait',
     'margin_top' => 15, 'margin_bottom' => 15, 'margin_left' => 12, 'margin_right' => 12,
     'header' => '{{公司名}} · 质检报告 · {{单据号}}', 'footer' => '检验员：{{用户}} · 第 {{页码}} 页', 'one_page' => 1],
    ['prefix' => 'QC', 'date_format' => 'Ymd', 'seq_len' => 4],
    [
        ['by' => 'admin', 'data' => [
            'code' => 'QC-20260811-0001', 'pname' => '鲜锋麻辣油', 'batch' => '20260810-A', 'qdate' => '2026-08-11', 'inspector' => '陈志', 'conclusion' => '合格',
            '_subs' => ['items' => [
                ['item' => '酸价(KOH)', 'std' => '≤3.0 mg/g', 'actual' => 1.2, 'unit' => 'mg/g', 'result' => '合格', 'num' => 1.2],
                ['item' => '过氧化值', 'std' => '≤0.25 g/100g', 'actual' => 0.08, 'unit' => 'g/100g', 'result' => '合格', 'num' => 0.08],
                ['item' => '菌落总数', 'std' => '≤1000 CFU/g', 'actual' => 320, 'unit' => 'CFU/g', 'result' => '合格', 'num' => 320],
                ['item' => '大肠菌群', 'std' => '≤10 MPN/g', 'actual' => 3, 'unit' => 'MPN/g', 'result' => '合格', 'num' => 3],
                ['item' => '水分', 'std' => '≤8%', 'actual' => 5.2, 'unit' => '%', 'result' => '合格', 'num' => 5.2],
                ['item' => '色泽', 'std' => '红亮', 'actual' => 1, 'unit' => '级', 'result' => '合格', 'num' => 1],
            ]],
        ]],
        ['by' => 'admin', 'data' => [
            'code' => 'QC-20260811-0002', 'pname' => '鲜锋豆瓣酱', 'batch' => '20260809-B', 'qdate' => '2026-08-11', 'inspector' => '陈志', 'conclusion' => '不合格（过氧化值超标）',
            '_subs' => ['items' => [
                ['item' => '氨基酸态氮', 'std' => '≥0.60 g/100g', 'actual' => 0.82, 'unit' => 'g/100g', 'result' => '合格', 'num' => 0.82],
                ['item' => '盐分', 'std' => '≤16%', 'actual' => 12.5, 'unit' => '%', 'result' => '合格', 'num' => 12.5],
                ['item' => '过氧化值', 'std' => '≤0.25 g/100g', 'actual' => 0.41, 'unit' => 'g/100g', 'result' => '不合格', 'num' => 0.41],
                ['item' => '菌落总数', 'std' => '≤1000 CFU/g', 'actual' => 210, 'unit' => 'CFU/g', 'result' => '合格', 'num' => 210],
                ['item' => '水分', 'std' => '≤15%', 'actual' => 9.8, 'unit' => '%', 'result' => '合格', 'num' => 9.8],
            ]],
        ]],
    ]
);

/* ─── ④ 费用报销单：A4 · 底部汇总 · 超高滚动 ─── */
seed_form(
    [
        'code' => 'exp-form', 'name' => '费用报销单', 'entity' => 'exp_form',
        'submit_label' => '提交报销', 'flow_id' => 91,
        'list_fields' => ['euser', 'edept', 'edate'],
        'layout' => [
            ['title' => '报销信息', 'cols' => '2', 'fields' => ['euser', 'edept', 'edate', 'reason'], 'subs' => []],
            ['title' => '费用明细', 'cols' => '1', 'fields' => [], 'subs' => [['key' => 'items', 'name' => '费用明细']]],
        ],
    ],
    [
        ['field' => 'euser', 'label' => '报销人', 'ftype' => 'text', 'required' => 1],
        ['field' => 'edept', 'label' => '部门', 'ftype' => 'text'],
        ['field' => 'edate', 'label' => '报销日期', 'ftype' => 'date'],
        ['field' => 'reason', 'label' => '事由', 'ftype' => 'text'],
    ],
    [[
        'key' => 'items', 'name' => '费用明细', 'min_rows' => 1,
        'max_height' => 240, 'page_size' => 0, 'sum_pos' => 'bottom', 'row_height' => 0, 'max_rows' => 300,
        'cols' => [
            ['field' => 'cat', 'label' => '费用类别', 'ftype' => 'text', 'width' => 140, 'required' => 1],
            ['field' => 'desc', 'label' => '说明', 'ftype' => 'text', 'width' => 200],
            ['field' => 'amount', 'label' => '金额', 'ftype' => 'number', 'width' => 130, 'sum' => 1],
            ['field' => 'tickets', 'label' => '票据张数', 'ftype' => 'number', 'width' => 90],
        ],
    ]],
    ['paper' => 'a4', 'paper_w' => 210, 'paper_h' => 297, 'orientation' => 'portrait',
     'margin_top' => 15, 'margin_bottom' => 15, 'margin_left' => 12, 'margin_right' => 12,
     'header' => '', 'footer' => '', 'one_page' => 0],
    ['prefix' => 'BX', 'date_format' => 'Ymd', 'seq_len' => 4],
    [
        ['by' => 'admin', 'data' => [
            'code' => 'BX-20260811-0001', 'euser' => '赵敏', 'edept' => '市场部', 'edate' => '2026-08-11', 'reason' => '8 月市场推广出差',
            '_subs' => ['items' => [
                ['cat' => '交通费', 'desc' => '高铁往返成都', 'amount' => 620, 'tickets' => 2],
                ['cat' => '住宿费', 'desc' => '酒店 2 晚', 'amount' => 560, 'tickets' => 2],
                ['cat' => '餐饮费', 'desc' => '客户接待', 'amount' => 380, 'tickets' => 3],
                ['cat' => '市内交通', 'desc' => '出租车', 'amount' => 120, 'tickets' => 4],
                ['cat' => '通讯费', 'desc' => '话费充值', 'amount' => 100, 'tickets' => 1],
                ['cat' => '办公用品', 'desc' => '展会物料', 'amount' => 450, 'tickets' => 2],
                ['cat' => '招待费', 'desc' => '客户晚宴', 'amount' => 680, 'tickets' => 1],
                ['cat' => '其他', 'desc' => '快递费', 'amount' => 58, 'tickets' => 2],
            ]],
        ]],
        ['by' => 'admin', 'data' => [
            'code' => 'BX-20260811-0002', 'euser' => '孙磊', 'edept' => '技术部', 'edate' => '2026-08-11', 'reason' => '设备调试出差',
            '_subs' => ['items' => [
                ['cat' => '交通费', 'desc' => '高铁往返', 'amount' => 340, 'tickets' => 1],
                ['cat' => '住宿费', 'desc' => '酒店 1 晚', 'amount' => 280, 'tickets' => 1],
                ['cat' => '餐饮费', 'desc' => '工作餐', 'amount' => 150, 'tickets' => 3],
            ]],
        ]],
    ]
);

/* ─── 流程实例：采购订单 0001 走标准审批链（经办提交 → 停在复核待办） ─── */
$po1 = $pdo->query("SELECT id,data_json FROM generic_records WHERE entity='po_order' AND data_json LIKE '%PO-20260811-0001%'")->fetch(PDO::FETCH_ASSOC);
if ($po1) {
    $data = json_decode($po1['data_json'], true);
    $start = FlowEngine::start(91, 'form:po_order', (int) $po1['id'], (string) ($data['code'] ?? ''), $data, ['username' => 'admin', 'role' => 'clerk']);
    if (!empty($start['ok'])) {
        $run = FlowEngine::run((int) $start['id'], 'approve', ['username' => 'admin', 'role' => 'clerk'], '经办提交（演示数据自动发起）');
        $log[] = "✅ 流程实例已启动：采购订单 PO-20260811-0001 → " . (($run['next_node'] ?? '复核') . ' 待办中');
    } else {
        $log[] = "⚠️ 流程实例启动失败：" . ($start['error'] ?? '未知');
    }
}

echo implode("\n", $log) . "\n";
echo "🎉 演示表单与测试数据创建完成" . ($log ? '' : '') . "\n";
