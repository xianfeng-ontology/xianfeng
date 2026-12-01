<?php
/* ============================================================
 * FormControls · 表单控件注册表（F1：16+ 控件类型 + 渲染器）
 * ------------------------------------------------------------
 * - 四类 17 控件：基础（6）/ 输入（6）/ 展示（5）/ 数据（4）
 * - render(): 锚点注入用（输出真实控件 HTML，复用 controls.css 积木类）
 * - validateProps(): 属性归一化（设计器保存前校验）
 * 渲染规则：控件用积木（.inp/.sel），布局走自定义 css（layout.css）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormControls`（平台级治本）。 */
if (class_exists('FormControls', false)) { return; }

final class FormControls
{
    /** 全部控件定义（设计器组件库 + 校验用） */
    public static function all(): array
    {
        return [
            // ─── 基础（已有 6 种）───
            'text'     => ['label' => '文本',     'icon' => '✏️', 'cat' => '基础', 'default' => ['label' => '文本', 'placeholder' => '', 'required' => 0, 'smart' => 0]],
            'textarea' => ['label' => '多行文本', 'icon' => '📝', 'cat' => '基础', 'default' => ['label' => '多行文本', 'rows' => 3, 'required' => 0]],
            'number'   => ['label' => '数字',     'icon' => '🔢', 'cat' => '基础', 'default' => ['label' => '数字', 'min' => '', 'max' => '', 'step' => '', 'required' => 0]],
            'date'     => ['label' => '日期',     'icon' => '📅', 'cat' => '基础', 'default' => ['label' => '日期', 'required' => 0]],
            'select'   => ['label' => '下拉选择', 'icon' => '🔽', 'cat' => '基础', 'default' => ['label' => '下拉选择', 'options' => [], 'dict_key' => '', 'data_source' => '', 'required' => 0]],
            'bool'     => ['label' => '布尔开关', 'icon' => '🔘', 'cat' => '基础', 'default' => ['label' => '布尔开关', 'required' => 0]],
            // ─── 输入（新增 6 种）───
            'password' => ['label' => '密码',     'icon' => '🔑', 'cat' => '输入', 'default' => ['label' => '密码', 'placeholder' => '', 'required' => 0]],
            'email'    => ['label' => '邮箱',     'icon' => '✉️', 'cat' => '输入', 'default' => ['label' => '邮箱', 'placeholder' => '', 'required' => 0]],
            'tel'      => ['label' => '电话',     'icon' => '📞', 'cat' => '输入', 'default' => ['label' => '电话', 'placeholder' => '', 'required' => 0]],
            'url'      => ['label' => '链接',     'icon' => '🔗', 'cat' => '输入', 'default' => ['label' => '链接', 'placeholder' => '', 'required' => 0]],
            'datetime' => ['label' => '日期时间', 'icon' => '🕐', 'cat' => '输入', 'default' => ['label' => '日期时间', 'required' => 0]],
            'week'     => ['label' => '周选择',   'icon' => '📅', 'cat' => '输入', 'default' => ['label' => '周', 'required' => 0]],
            'month'    => ['label' => '月份选择', 'icon' => '🗓', 'cat' => '输入', 'default' => ['label' => '月份', 'required' => 0]],
            'search'   => ['label' => '搜索框',   'icon' => '🔍', 'cat' => '输入', 'default' => ['label' => '搜索', 'required' => 0]],
            'time'     => ['label' => '时间',     'icon' => '⏰', 'cat' => '输入', 'default' => ['label' => '时间', 'required' => 0]],
            'color'    => ['label' => '颜色',     'icon' => '🎨', 'cat' => '输入', 'default' => ['label' => '颜色', 'value' => 'var(--success)', 'required' => 0]],
            'autocomplete' => ['label' => '自动完成', 'icon' => '🔮', 'cat' => '输入', 'default' => ['label' => '自动完成', 'options' => [], 'required' => 0]],
            'icon_input' => ['label' => '图标输入框', 'icon' => '🔍', 'cat' => '输入', 'default' => ['label' => '图标输入', 'icon' => '🔍', 'required' => 0]],
            // ─── 选择（补充 3 种）───
            'multi_select' => ['label' => '多选', 'icon' => '☑️', 'cat' => '选择', 'default' => ['label' => '多选', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'segment'  => ['label' => '分段选择', 'icon' => '🧩', 'cat' => '选择', 'default' => ['label' => '分段', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'tree'     => ['label' => '树形选择', 'icon' => '🌳', 'cat' => '选择', 'default' => ['label' => '树形', 'options' => [], 'required' => 0]],
            'radio'    => ['label' => '单选框',   'icon' => '🔘', 'cat' => '选择', 'default' => ['label' => '单选', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'select_multi' => ['label' => '下拉多选', 'icon' => '☑️', 'cat' => '选择', 'default' => ['label' => '多选', 'options' => [], 'required' => 0]],
            // ─── 展示（新增 5 种）───
            'rating'   => ['label' => '评分',     'icon' => '⭐', 'cat' => '展示', 'default' => ['label' => '评分', 'max' => 5, 'required' => 0]],
            'slider'   => ['label' => '滑块',     'icon' => '🎚️', 'cat' => '展示', 'default' => ['label' => '滑块', 'min' => 0, 'max' => 100, 'step' => 1, 'required' => 0]],
            'label'    => ['label' => '只读标签', 'icon' => '🏷️', 'cat' => '展示', 'default' => ['label' => '标签', 'text' => '']],
            'divider'  => ['label' => '分割线',   'icon' => '➖', 'cat' => '展示', 'default' => ['label' => '']],
            'note'     => ['label' => '说明文字', 'icon' => '💡', 'cat' => '展示', 'default' => ['label' => '说明', 'text' => '']],
            'steps'    => ['label' => '步骤条',   'icon' => '🪜', 'cat' => '展示', 'default' => ['label' => '步骤', 'steps' => ['第一步', '第二步', '第三步']]],
            'progress' => ['label' => '进度条',   'icon' => '📊', 'cat' => '展示', 'default' => ['label' => '进度', 'percent' => 60]],
            'icon'     => ['label' => '图标',     'icon' => '🌟', 'cat' => '展示', 'default' => ['label' => '图标', 'icon_name' => '⭐']],
            'mark'     => ['label' => '标记',     'icon' => '🏷', 'cat' => '展示', 'default' => ['label' => '标记', 'mark_text' => '标记', 'mark_type' => 'info']],
            'link'     => ['label' => '链接',     'icon' => '🔗', 'cat' => '展示', 'default' => ['label' => '链接', 'link_text' => '链接', 'href' => '']],
            // ─── 容器（新增 4 种 · 组合子控件用）───
            'group'    => ['label' => '分组容器', 'icon' => '🗂', 'cat' => '容器', 'default' => ['label' => '分组']],
            'card'     => ['label' => '卡片容器', 'icon' => '🃏', 'cat' => '容器', 'default' => ['label' => '卡片', 'title' => '卡片标题']],
            'collapse' => ['label' => '折叠面板', 'icon' => '📂', 'cat' => '容器', 'default' => ['label' => '折叠', 'title' => '折叠标题']],
            'tabs'     => ['label' => '页签容器', 'icon' => '📑', 'cat' => '容器', 'default' => ['label' => '页签', 'tabs' => ['页签一', '页签二']]],
            'col'      => ['label' => '列容器',   'icon' => '📐', 'cat' => '容器', 'default' => ['label' => '列容器']],
            'table_grid' => ['label' => '表格容器', 'icon' => '🧱', 'cat' => '容器', 'default' => ['label' => '表格容器']],
            'split_lr' => ['label' => '左右分栏', 'icon' => '⇋', 'cat' => '容器', 'default' => ['label' => '左右分栏']],
            'split_tb' => ['label' => '上下分栏', 'icon' => '⇅', 'cat' => '容器', 'default' => ['label' => '上下分栏']],
            'print_area' => ['label' => '打印容器', 'icon' => '🖨', 'cat' => '容器', 'default' => ['label' => '打印容器']],
            'dialog'   => ['label' => '弹出对话框', 'icon' => '💬', 'cat' => '容器', 'default' => ['label' => '弹窗', 'btn_text' => '打开弹窗', 'title' => '弹窗标题']],
            'drawer'   => ['label' => '抽屉对话框', 'icon' => '🗄', 'cat' => '容器', 'default' => ['label' => '抽屉', 'btn_text' => '打开抽屉', 'title' => '抽屉标题']],
            'row_container' => ['label' => '行容器', 'icon' => '📏', 'cat' => '容器', 'default' => ['label' => '行容器']],
            // ─── 数据（新增 4 种）───
            'file'     => ['label' => '附件上传', 'icon' => '📎', 'cat' => '数据', 'default' => ['label' => '附件', 'accept' => '', 'required' => 0]],
            'image'    => ['label' => '图片上传', 'icon' => '🖼️', 'cat' => '数据', 'default' => ['label' => '图片', 'required' => 0]],
            'cascade'  => ['label' => '级联选择', 'icon' => '🌳', 'cat' => '数据', 'default' => ['label' => '级联', 'dict_key' => '', 'required' => 0]],
            'subtable' => ['label' => '明细子表', 'icon' => '🧮', 'cat' => '数据', 'modes' => ['overlay'], 'default' => ['label' => '明细', 'columns' => [], 'table' => '', 'required' => 0, 'max_height' => 360, 'page_size' => 0, 'sum_pos' => 'bottom', 'row_height' => 0, 'max_rows' => 500]],
            'qrcode'   => ['label' => '二维码',   'icon' => '📱', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '二维码', 'text' => '{{doc.code}}']],
            'reference'=> ['label' => '引用',     'icon' => '🔗', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '引用', 'ref_type' => 'form', 'ref_source' => '', 'multi' => 1, 'required' => 0]],
            'user_pick' => ['label' => '用户选择', 'icon' => '👤', 'cat' => '数据', 'default' => ['label' => '用户', 'required' => 0]],
            'hidden_data' => ['label' => '隐藏数据域', 'icon' => '🕶', 'cat' => '数据', 'default' => ['label' => '隐藏域', 'text' => '']],
            'barcode' => ['label' => '条形码',   'icon' => '▌▍', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '条形码', 'text' => '{{doc.code}}']],
            'signature' => ['label' => '手写签字', 'icon' => '✍️', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '签字', 'required' => 0]],
            'excel_import' => ['label' => 'Excel导入', 'icon' => '📥', 'cat' => '数据', 'modes' => ['overlay'], 'default' => ['label' => 'Excel导入']],
        ];
    }

    /** AI 自动控件类型（本地规则映射）：根据字段标签关键词推断最适控件类型 */
    public static function inferType(string $label): string
    {
        $l = mb_strtolower(trim($label), 'UTF-8');
        $rules = [
            ['/(日期时间|datetime)/', 'datetime'],
            ['/(日期|时间|date|time)/', 'date'],
            ['/(金额|单价|总价|价格|成本|数量|重量|体积|百分比|比例|得分|分数)/', 'number'],
            ['/(是否|有无|启用|停用|完成|通过|同意|激活|冻结|是\/否)/', 'bool'],
            ['/(说明|备注|描述|内容|意见|批复|正文|详情|原因|总结|简介|介绍)/', 'textarea'],
            ['/(附件|文件|文档|合同|图纸)/', 'file'],
            ['/(图片|照片|图|头像)/', 'image'],
            ['/(评分|星级|评价)/', 'rating'],
            ['/(类别|类型|状态|部门|性别|等级|阶段|方式|渠道|来源)/', 'select'],
            ['/(编号|编码|单号|代号)/', 'text'],
        ];
        foreach ($rules as [$re, $type]) {
            if (preg_match($re, $l)) { return $type; }
        }
        return 'text';
    }

    public static function get(string $type): ?array
    {
        $all = self::all();
        return $all[$type] ?? null;
    }

    /** 类型是否存在（锚点校验用） */
    public static function exists(string $type): bool
    {
        return self::get($type) !== null;
    }

    /** 属性归一化：合并默认 + type 必须保留（渲染核心）+ id 过滤（锚点决定） */
    public static function normalizeProps(string $type, array $props): array
    {
        $def = self::get($type);
        if (!$def) { return []; }
        $out = $def['default'];
        $out['type'] = $type; // type 是控件核心属性（渲染器必须），以参数为准
        foreach ($props as $k => $v) {
            if ($k === 'id' || $k === 'type') { continue; } // id 由锚点决定、type 以参数为准
            $out[$k] = $v;
        }
        return $out;
    }

    /* ================= 渲染器（锚点注入用） ================= */

    public static function render(string $type, array $p, string $value = ''): string
    {
        $label = (string) ($p['label'] ?? '');
        $req = !empty($p['required']) ? ' required' : '';
        $ro = !empty($p['readonly']) ? ' readonly disabled' : '';
        $name = (string) ($p['name'] ?? '');
        $nm = $name !== '' ? ' name="' . $name . '"' : '';
        $id = (string) ($p['id'] ?? '');
        $idAttr = $id !== '' ? ' id="' . $id . '"' : '';
        $val = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ph = htmlspecialchars((string) ($p['placeholder'] ?? ''), ENT_QUOTES, 'UTF-8');
        $lbl = $label !== '' ? '<label class="field-label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ($req ? ' <i style="color:var(--red-2)">*</i>' : '') . '</label>' : '';
        // 🎨 P0-1 可视化样式（属性面板配置 · 一源四渲全生效）+ 显示态 4 态
        $stl = '';
        $ff = (string) ($p['font_family'] ?? ''); if ($ff !== '') { $stl .= 'font-family:' . $ff . ';'; }
        $fs = (int) ($p['font_size'] ?? 0); if ($fs > 0) { $stl .= 'font-size:' . $fs . 'px;'; }
        $co = (string) ($p['color'] ?? ''); if ($co !== '' && $co !== '#2C2C2A' && $co !== '#000000') { $stl .= 'color:' . $co . ';'; }
        $al = (string) ($p['align'] ?? ''); if ($al !== '') { $stl .= 'text-align:' . $al . ';'; }
        $pd = (int) ($p['padding'] ?? 0); if ($pd > 0) { $stl .= 'padding:' . $pd . 'px;'; }
        $rd = (int) ($p['radius'] ?? 0); if ($rd > 0) { $stl .= 'border-radius:' . $rd . 'px;'; }
        $bg = (string) ($p['bg'] ?? ''); if ($bg !== '' && $bg !== 'var(--white)' && $bg !== 'var(--white)') { $stl .= 'background-color:' . $bg . ';'; }
        $bd = (string) ($p['border'] ?? ''); if ($bd !== '') { $stl .= 'border:' . $bd . ';'; }
        $rt = (int) ($p['rotate'] ?? 0); if ($rt !== 0) { $stl .= 'transform:rotate(' . $rt . 'deg);'; }
        $hm = (string) ($p['hidden_mode'] ?? '');
        $hmCls = $hm === 'runtime' ? ' st-rt-hide' : ($hm === 'placeholder' ? ' st-ph-hide' : '');
        $fld = '<div class="field' . $hmCls . '"' . ($stl !== '' ? ' style="' . $stl . '"' : '') . '>';

        switch ($type) {
            case 'textarea':
                return $fld . $lbl . '<textarea class="inp" rows="' . (int) ($p['rows'] ?? 3) . '"' . $idAttr . $nm . $req . $ro . '>' . $val . '</textarea></div>';
            case 'select':
                $opts = (string) ($p['options_html'] ?? '');
                if ($opts === '') {
                    $opts = '<option value="">— 请选择 —</option>';
                    foreach ((array) ($p['options'] ?? []) as $o) {
                        $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                        $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                        $opts .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' selected' : '') . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                    }
                }
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . '>' . $opts . '</select></div>';
            case 'bool':
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $ro . '><option value="0"' . ($value !== '1' ? ' selected' : '') . '>否</option><option value="1"' . ($value === '1' ? ' selected' : '') . '>是</option></select></div>';
            case 'password':
            case 'email':
            case 'tel':
            case 'url':
            case 'number':
            case 'date':
            case 'datetime':
            case 'time':
            case 'week':
            case 'month':
            case 'search':
                $types = ['password' => 'password', 'email' => 'email', 'tel' => 'tel', 'url' => 'url', 'number' => 'number', 'date' => 'date', 'datetime' => 'datetime-local', 'time' => 'time', 'week' => 'week', 'month' => 'month', 'search' => 'search'];
                $extra = '';
                if ($type === 'number') {
                    if (isset($p['min']) && $p['min'] !== '') { $extra .= ' min="' . htmlspecialchars((string) $p['min'], ENT_QUOTES) . '"'; }
                    if (isset($p['max']) && $p['max'] !== '') { $extra .= ' max="' . htmlspecialchars((string) $p['max'], ENT_QUOTES) . '"'; }
                    if (isset($p['step']) && $p['step'] !== '') { $extra .= ' step="' . htmlspecialchars((string) $p['step'], ENT_QUOTES) . '"'; }
                }
                return $fld . $lbl . '<input class="inp" type="' . $types[$type] . '"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . $extra . '></div>';
            case 'rating':
                $stars = '';
                for ($i = 1; $i <= (int) ($p['max'] ?? 5); $i++) {
                    $stars .= '<span class="rt-star' . ($i <= (int) $value ? ' on' : '') . '" data-v="' . $i . '" style="cursor:pointer;font-size:16px;color:' . ($i <= (int) $value ? '#EF9F27' : '#D3D1C7') . '">★</span>';
                }
                return $fld . $lbl . '<div class="rt-box"' . $idAttr . $nm . '>' . $stars . '</div></div>';
            case 'slider':
                return $fld . $lbl . '<input class="inp" type="range"' . $idAttr . $nm . ' min="' . (int) ($p['min'] ?? 0) . '" max="' . (int) ($p['max'] ?? 100) . '" step="' . (int) ($p['step'] ?? 1) . '" value="' . $val . '"></div>';
            case 'label':
                return $fld . '<div class="kv"' . $idAttr . '><span class="k">' . htmlspecialchars($label, ENT_QUOTES) . '</span><span class="v">' . htmlspecialchars((string) ($p['text'] ?? $value), ENT_QUOTES) . '</span></div></div>';
            case 'divider':
                return $fld . '<hr class="f-divider"' . $idAttr . ' style="border:none;border-top:1px solid var(--line,var(--cream-2));margin:8px 0"></div>';
            case 'note':
                return $fld . '<div class="f-note"' . $idAttr . ' style="font-size:12px;color:var(--sub,var(--gray-3));padding:6px 10px;background:#F5F3EE;border-radius:6px">' . htmlspecialchars((string) ($p['text'] ?? ''), ENT_QUOTES) . '</div></div>';
            case 'file':
                return $fld . $lbl . '<input class="inp" type="file"' . $idAttr . $nm . ($p['accept'] ? ' accept="' . htmlspecialchars((string) $p['accept'], ENT_QUOTES) . '"' : '') . $req . '></div>';
            case 'image':
                return $fld . $lbl . '<input class="inp" type="file" accept="image/*"' . $idAttr . $nm . $req . '></div>';
            case 'cascade':
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . '><option value="">— 级联选择 —</option></select></div>';
            case 'qrcode':
                $qrText = (string) ($p['text'] ?? '');
                return $fld . $lbl . '<div class="f-qrcode"' . $idAttr . ' data-qrtext="' . htmlspecialchars($qrText, ENT_QUOTES) . '" style="display:inline-block"></div></div>';
            case 'reference':
                $rt = (string) ($p['ref_type'] ?? 'form');
                $rs = (string) ($p['ref_source'] ?? '');
                $vals = htmlspecialchars((string) $value, ENT_QUOTES);
                $lbl2 = $label !== '' ? '<label class="field-label">' . htmlspecialchars($label, ENT_QUOTES) . '</label>' : '';
                return $fld . $lbl2
                    . '<div class="f-ref" data-rt="' . $rt . '" data-rs="' . htmlspecialchars($rs, ENT_QUOTES) . '" data-multi="' . (!empty($p['multi']) ? '1' : '0') . '"'
                    . ' data-name="' . htmlspecialchars((string) ($p['name'] ?? ''), ENT_QUOTES) . '"'
                    . (!empty($p['readonly']) ? ' data-ro="1"' : '') . '>'
                    . '<input type="hidden" name="' . htmlspecialchars((string) ($p['name'] ?? ''), ENT_QUOTES) . '" value="' . $vals . '">'
                    . '<div class="ref-cards"></div>'
                    . '<button type="button" class="btn btn-g ref-add" style="font-size:11px;padding:4px 10px">＋ 添加引用</button>'
                    . '</div></div>';
            case 'subtable':
                $cols = (array) ($p['columns'] ?? []);
                $wH = max(0, (int) ($p['row_height'] ?? 0)); // 行高 px（0=自动）
                $trH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
                $th = '<th class="st-no"' . $trH . '>#</th>';
                foreach ($cols as $c) {
                    $cw = max(0, (int) ($c['width'] ?? 0));
                    $th .= '<th' . ($cw > 0 ? ' style="min-width:' . $cw . 'px"' : '') . '>' . htmlspecialchars((string) ($c['label'] ?? ''), ENT_QUOTES) . (!empty($c['required']) ? ' <b style="color:var(--red-2)">*</b>' : '') . '</th>';
                }
                $th .= '<th class="st-op"' . $trH . '>操作</th>';
                $tbl = (string) ($p['table'] ?? '');
                $tblAttr = $tbl !== '' ? ' data-table="' . htmlspecialchars($tbl, ENT_QUOTES) . '"' : '';
                $sk = (string) ($p['name'] ?? '');
                // 行数据（value = JSON 行数组）
                $rows = $value !== '' ? (json_decode($value, true) ?: []) : [];
                if (!$rows) { $rows = [[]]; }
                $colCount = count($cols) + 2;
                $rowsHtml = '';
                foreach ($rows as $ri => $row) {
                    $rowsHtml .= self::subRow($sk, $ri, is_array($row) ? $row : [], $cols, $p);
                }
                // 🧮 汇总列（S2/S3）：sum 列清单 + 计算列 data-expr + 汇总位置
                $sumCols = [];
                foreach ($cols as $c) { if (!empty($c['sum'])) { $sumCols[] = (string) ($c['name'] ?? ''); } }
                $sumPos = (string) ($p['sum_pos'] ?? 'bottom');
                $sumSpans = '';
                foreach ($cols as $c) {
                    if (!empty($c['sum'])) {
                        $sumSpans .= '<span>' . htmlspecialchars((string) ($c['label'] ?? ''), ENT_QUOTES) . '：<b class="st-sum" data-sum="' . htmlspecialchars((string) ($c['name'] ?? ''), ENT_QUOTES) . '">0</b></span>';
                    }
                }
                // top 汇总行（表头下）
                $topSumRow = '';
                if ($sumPos === 'top' && $sumCols) {
                    $tds2 = '<td class="st-no"></td>';
                    foreach ($cols as $c) {
                        $fk = (string) ($c['name'] ?? '');
                        if ($fk !== '' && !empty($c['sum'])) { $tds2 .= '<td><b class="st-sum st-sum-top" data-sum="' . htmlspecialchars($fk, ENT_QUOTES) . '">0</b></td>'; }
                        else { $tds2 .= '<td></td>'; }
                    }
                $topSumRow = '<tr class="st-sumrow-top" style="background:#FAEEDA;font-size:12px;color:var(--amber);font-weight:500">' . $tds2 . '<td class="st-op"></td></tr>';
                }
                // 📐 显示模式：max_height>0 → 超高滚动；page_size>0 → 分页显示（行数多不拉长表格）
                $mh = (int) ($p['max_height'] ?? 360);
                $pgSize = (int) ($p['page_size'] ?? 0);
                $inner = '<table class="subtable"' . $tblAttr . ' style="width:100%;border-collapse:collapse;font-size:12px">'
                    . '<thead><tr>' . $th . '</tr></thead>'
                    . $topSumRow
                    . '<tbody class="st-body" data-sub="' . htmlspecialchars($sk, ENT_QUOTES) . '">' . $rowsHtml . '</tbody>'
                    . '<tfoot class="st-foot"><tr><td colspan="' . $colCount . '" style="padding:8px 10px">'
                    . '<button type="button" class="st-add" onclick="addRow(this)">＋ 添加行</button>'
                    . '<span class="st-sums">' . $sumSpans . '</span></td></tr></tfoot></table>';
                if ($mh > 0) { $inner = '<div class="sub-scroll" style="max-height:' . $mh . 'px">' . $inner . '</div>'; }
                $pgBar = '';
                if ($pgSize > 0) {
                    $tot = count($rows);
                    $pages = max(1, (int) ceil($tot / max(1, $pgSize)));
                    $pgBar = '<div class="st-pagebar">'
                        . '<button type="button" class="st-pg-btn st-pg-prev" onclick="stPage(this,-1)"' . ($pages <= 1 ? ' disabled' : '') . '>‹ 上一页</button>'
                        . '<span class="st-pg-info">第 <b class="st-pg-cur">1</b> / <b class="st-pg-tot">' . $pages . '</b> 页 · 共 <b class="st-pg-rows">' . $tot . '</b> 行</span>'
                        . '<button type="button" class="st-pg-btn st-pg-next" onclick="stPage(this,1)"' . ($pages <= 1 ? ' disabled' : '') . '>下一页 ›</button>'
                        . '</div>';
                }
                $maxRows = max(0, (int) ($p['max_rows'] ?? 500));
                return $fld . $lbl
                    . '<div class="subcard" data-sub="' . htmlspecialchars($sk, ENT_QUOTES) . '"'
                    . ($pgSize > 0 ? ' data-pg-size="' . $pgSize . '"' : '')
                    . ($sumCols ? ' data-sums="' . htmlspecialchars(implode(',', $sumCols), ENT_QUOTES) . '"' : '')
                    . ($sumPos !== 'bottom' ? ' data-sum-pos="' . htmlspecialchars($sumPos, ENT_QUOTES) . '"' : '')
                    . ($maxRows > 0 ? ' data-max-rows="' . $maxRows . '"' : '') . '>'
                    . $inner . $pgBar
                    . '</div></div>';
            case 'text':
            default:
                return $fld . $lbl . '<input class="inp" type="text"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '></div>';
            /* ─── P0-2 新增 12 控件 ─── */
            case 'password':
                return $fld . $lbl . '<input class="inp" type="password"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '></div>';
            case 'color':
                $cv = (string) ($p['value'] ?? 'var(--success)');
                $cur = $value !== '' ? $value : $cv;
                return $fld . $lbl . '<input type="color"' . $idAttr . $nm . ' value="' . htmlspecialchars($cur, ENT_QUOTES) . '" style="width:52px;height:32px;border:1px solid #E0E0DC;border-radius:7px;padding:2px;cursor:pointer"' . $req . $ro . '></div>';
            case 'time':
                return $fld . $lbl . '<input class="inp" type="time"' . $idAttr . $nm . ' value="' . $val . '"' . $req . $ro . '></div>';
            case 'autocomplete':
                $dlId = $id !== '' ? $id . '_dl' : 'dl_' . md5($name . mt_rand());
                $opts = '';
                foreach ((array) ($p['options'] ?? []) as $o) { $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o; if ($ov !== '') { $opts .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '">'; } }
                return $fld . $lbl . '<input class="inp" list="' . $dlId . '"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '><datalist id="' . $dlId . '">' . $opts . '</datalist></div>';
            case 'multi_select':
                $vals = $value !== '' ? array_map('trim', explode(',', (string) $value)) : [];
                $ms = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $ms .= '<label class="f-chk" style="display:inline-flex;align-items:center;gap:5px;margin:3px 10px 3px 0;cursor:pointer;font-size:13px"><input type="checkbox" name="_m[' . htmlspecialchars($name, ENT_QUOTES) . '][]" value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . (in_array($ov, $vals, true) ? ' checked' : '') . $ro . ' style="accent-color:var(--success)"> ' . htmlspecialchars($ol, ENT_QUOTES) . '</label>';
                }
                return $fld . '<div class="f-multi">' . $ms . '</div></div>';
            case 'segment':
                $sg = '';
                $si = 0;
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $sel = ($value !== '' && $value === $ov) || ($value === '' && $si === 0) ? ' on' : '';
                    $sg .= '<span class="f-seg-item' . $sel . '" data-v="' . htmlspecialchars($ov, ENT_QUOTES) . '" onclick="segPick(this)">' . htmlspecialchars($ol, ENT_QUOTES) . '</span>';
                    $si++;
                }
                return $fld . '<div class="f-seg"' . $idAttr . '>' . $sg . '<input type="hidden" name="_m[' . htmlspecialchars($name, ENT_QUOTES) . ']" value="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"></div></div>';
            case 'tree':
                $tr = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    if (is_array($o) && !empty($o['children'])) {
                        $tr .= '<optgroup label="' . htmlspecialchars((string) ($o['label'] ?? ''), ENT_QUOTES) . '">';
                        foreach ((array) $o['children'] as $c) {
                            $cv2 = is_array($c) ? (string) ($c['value'] ?? '') : (string) $c;
                            $cl2 = is_array($c) ? (string) ($c['label'] ?? $cv2) : $cv2;
                            $tr .= '<option value="' . htmlspecialchars($cv2, ENT_QUOTES) . '"' . ($cv2 === $value ? ' selected' : '') . '>' . htmlspecialchars($cl2, ENT_QUOTES) . '</option>';
                        }
                        $tr .= '</optgroup>';
                    } else {
                        $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                        $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                        $tr .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' selected' : '') . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                    }
                }
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . '><option value="">— 请选择 —</option>' . $tr . '</select></div>';
            case 'group':
                return $fld . '<fieldset class="f-group"><legend>' . htmlspecialchars((string) ($p['label'] ?? ''), ENT_QUOTES) . '</legend></fieldset></div>';
            case 'card':
                return $fld . '<div class="f-card"><div class="fc-head">' . htmlspecialchars((string) ($p['title'] ?? ''), ENT_QUOTES) . '</div><div class="fc-body"></div></div></div>';
            case 'collapse':
                return $fld . '<details class="f-collapse"' . $idAttr . '><summary>' . htmlspecialchars((string) ($p['title'] ?? ''), ENT_QUOTES) . '</summary><div class="fc-body"></div></details></div>';
            case 'tabs':
                $tabs = (array) ($p['tabs'] ?? ['页签一', '页签二']);
                $th2 = ''; $tb = '';
                foreach ($tabs as $ti => $tn) {
                    $th2 .= '<span class="ft-tab' . ($ti === 0 ? ' on' : '') . '" onclick="fTabPick(this)">' . htmlspecialchars((string) $tn, ENT_QUOTES) . '</span>';
                    $tb .= '<div class="ft-pane' . ($ti === 0 ? ' on' : '') . '"></div>';
                }
                return $fld . '<div class="f-tabs"' . $idAttr . '><div class="ft-head">' . $th2 . '</div><div class="ft-body">' . $tb . '</div></div></div>';
            case 'steps':
                $st = '';
                foreach ((array) ($p['steps'] ?? []) as $i2 => $s2) {
                    $st .= '<span class="f-step' . ($i2 === 0 ? ' done' : '') . '"><i>' . ($i2 + 1) . '</i>' . htmlspecialchars((string) $s2, ENT_QUOTES) . '</span>';
                }
                return $fld . '<div class="f-steps">' . $st . '</div></div>';
            case 'progress':
                $pct = max(0, min(100, (int) ($p['percent'] ?? 60)));
                return $fld . '<div class="f-progress"><div class="fp-bar"><div style="width:' . $pct . '%"></div></div><span class="fp-txt">' . $pct . '%</span></div></div>';
            case 'icon':
                return $fld . '<span class="f-icon">' . htmlspecialchars((string) ($p['icon_name'] ?? '⭐'), ENT_QUOTES) . '</span></div>';
            /* ─── 第二批 9 控件：布局容器 5 + 业务 2 + 扩展 2 ─── */
            case 'col':
                return $fld . '<div class="f-col"' . $idAttr . '><span class="f-col-hint">📐 列容器 · 拖入子控件组合</span></div></div>';
            case 'table_grid':
                return $fld . '<table class="f-tgrid"' . $idAttr . '><tr><td class="f-tcell">栏一</td><td class="f-tcell">栏二</td></tr><tr><td class="f-tcell">栏三</td><td class="f-tcell">栏四</td></tr></table></div>';
            case 'split_lr':
                return $fld . '<div class="f-split-lr"' . $idAttr . '><div class="f-split-pane">左栏</div><div class="f-split-pane">右栏</div></div></div>';
            case 'split_tb':
                return $fld . '<div class="f-split-tb"' . $idAttr . '><div class="f-split-pane">上栏</div><div class="f-split-pane">下栏</div></div></div>';
            case 'print_area':
                return $fld . '<div class="f-print-area"' . $idAttr . '>🖨 打印容器 · 区域内内容随单据打印</div></div>';
            case 'user_pick':
                $upId = $id !== '' ? $id : 'up_' . substr(md5($name . mt_rand()), 0, 8);
                return $fld . '<span class="f-upick"' . $idAttr . ' style="display:flex;gap:6px;align-items:center"><input class="inp" list="' . $upId . '_dl" placeholder="输入用户名 / 点选" value="' . $val . '"' . $req . $ro . '><button type="button" class="btn btn-sm" onclick="userPick(this)" style="white-space:nowrap;flex-shrink:0">👤 选人</button><datalist id="' . $upId . '_dl"></datalist></span></div>';
            case 'hidden_data':
                return '<div class="f-hidden"' . $idAttr . '>🕶 隐藏数据域' . ($label !== '' ? '（' . htmlspecialchars($label, ENT_QUOTES) . '）' : '') . '<input type="hidden"' . $nm . ' value="' . $val . '"></div>';
            case 'barcode':
                $bt = (string) ($p['text'] ?? $value);
                return $fld . '<div class="f-barcode"' . $idAttr . ' data-bctext="' . htmlspecialchars($bt, ENT_QUOTES) . '"><canvas width="260" height="52"></canvas><div class="f-bc-txt">' . htmlspecialchars($bt, ENT_QUOTES) . '</div></div></div>';
            case 'signature':
                $sgId = $id !== '' ? $id : 'sig_' . substr(md5($name . mt_rand()), 0, 8);
                return $fld . '<div class="f-sign"' . $idAttr . '><canvas width="460" height="150"></canvas><input type="hidden"' . $nm . ' value="' . $val . '"><div class="fs-tools"><button type="button" class="btn btn-sm" onclick="sigClear(this)">🧹 清空</button><span class="fs-tip">鼠标/手指书写签名</span></div></div></div>';
            /* ─── 第二批 8 控件：弹窗 2 + 业务 4 + 扩展 2 ─── */
            case 'dialog':
                $dlgId = $id !== '' ? $id : 'dlg_' . substr(md5($name . mt_rand()), 0, 6);
                return $fld . '<div class="f-dialog"' . $idAttr . '><button type="button" class="btn" onclick="fDialog(this)">💬 ' . htmlspecialchars((string) ($p['btn_text'] ?? '打开弹窗'), ENT_QUOTES) . '</button>'
                    . '<div class="fd-modal"><div class="fdm-box"><div class="fdm-head"><span>' . htmlspecialchars((string) ($p['title'] ?? '弹窗'), ENT_QUOTES) . '</span><b class="fdm-x" onclick="fDialogClose(this)">×</b></div><div class="fdm-body">弹窗内容区（放入子控件）</div></div></div></div></div>';
            case 'drawer':
                return $fld . '<div class="f-drawer"' . $idAttr . '><button type="button" class="btn" onclick="fDrawer(this)">🗄 ' . htmlspecialchars((string) ($p['btn_text'] ?? '打开抽屉'), ENT_QUOTES) . '</button>'
                    . '<div class="fdw-mask"></div><div class="fdw-panel"><div class="fdm-head"><span>' . htmlspecialchars((string) ($p['title'] ?? '抽屉'), ENT_QUOTES) . '</span><b class="fdm-x" onclick="fDrawerClose(this)">×</b></div><div class="fdm-body">抽屉内容区</div></div></div></div>';
            case 'radio':
                $rg = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $rg .= '<label class="f-chk" style="margin-right:12px"><input type="radio"' . $nm . ' value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' checked' : '') . $ro . '> ' . htmlspecialchars($ol, ENT_QUOTES) . '</label>';
                }
                return $fld . '<div class="f-multi">' . $rg . '</div></div>';
            case 'select_multi':
                $smp = (array) ($p['options'] ?? []);
                $vals2 = $value !== '' ? array_map('trim', explode(',', (string) $value)) : [];
                $sm = '';
                foreach ($smp as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $sm .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . (in_array($ov, $vals2, true) ? ' selected' : '') . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                }
                return $fld . '<span style="display:flex;gap:6px;align-items:flex-start"><select class="sel" multiple size="' . min(6, max(3, count($smp))) . '" onchange="smSync(this)" style="min-width:200px"' . $req . $ro . '>' . $sm . '</select><input type="hidden"' . $nm . ' value="' . $val . '"><span class="fs-tip" style="align-self:center">Ctrl/Shift 多选</span></span></div>';
            case 'mark':
                $mkType = (string) ($p['mark_type'] ?? 'info');
                $mkCls = ['info' => 'm-info', 'success' => 'm-ok', 'warn' => 'm-warn', 'danger' => 'm-danger'][$mkType] ?? 'm-info';
                return $fld . '<span class="f-mark ' . $mkCls . '">' . htmlspecialchars((string) ($p['mark_text'] ?? '标记'), ENT_QUOTES) . '</span></div>';
            case 'link':
                return $fld . '<a class="f-link"' . $idAttr . ' href="' . htmlspecialchars((string) ($p['href'] ?? ''), ENT_QUOTES) . '" target="_blank" rel="noopener">🔗 ' . htmlspecialchars((string) ($p['link_text'] ?? '链接'), ENT_QUOTES) . '</a></div>';
            case 'icon_input':
                return $fld . '<span class="f-ii"><i>' . htmlspecialchars((string) ($p['icon'] ?? '🔍'), ENT_QUOTES) . '</i><input class="inp" type="text"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '></span></div>';
            case 'excel_import':
                $eiId = $id !== '' ? $id : 'ei_' . substr(md5($name . mt_rand()), 0, 6);
                return $fld . '<div class="f-eximp"' . $idAttr . '><button type="button" class="btn" onclick="document.getElementById(\'' . $eiId . '_f\').click()">📥 Excel 导入</button>'
                    . '<input type="file" id="' . $eiId . '_f" accept=".csv,.txt" style="display:none" onchange="excelImport(this)"><span class="fs-tip">选择 CSV 文件 → 自动填入最近的明细子表</span></div></div>';
            case 'row_container':
                // 行容器：设计器以展开结构呈现；此处兜底渲染（锚点方式）
                return '<div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px" ' . $idAttr . '></div>';
        }
    }

    /** 子表行 HTML（name=_subs[sk][ri][fk]，data-f 供前端计算；分页时非首页行加 st-hide + data-pg；calc 列 span data-calc+data-expr） */
    private static function subRow(string $sk, int $ri, array $row, array $cols, array $p): string
    {
        $ro = !empty($p['readonly']) ? ' readonly disabled' : '';
        $pg = (int) ($p['page_size'] ?? 0);
        $cls = 'st-row';
        $pgAttr = '';
        if ($pg > 0) {
            $pn = intdiv($ri, max(1, $pg)); // 0 起页号
            $pgAttr = ' data-pg="' . ($pn + 1) . '"';
            if ($pn > 0) { $cls .= ' st-hide'; }
        }
        $wH = max(0, (int) ($p['row_height'] ?? 0));
        $tdH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
        $tds = '<td class="st-no"' . $tdH . '>' . ($ri + 1) . '</td>';
        foreach ($cols as $c) {
            $fk = (string) ($c['name'] ?? '');
            if ($fk === '') { continue; }
            $label = (string) ($c['label'] ?? $fk);
            $type = (string) ($c['type'] ?? 'text');
            $req = !empty($c['required']) ? ' required' : '';
            $v = htmlspecialchars((string) ($row[$fk] ?? ''), ENT_QUOTES);
            if ($type === 'calc') {
                $expr = htmlspecialchars((string) ($c['expr'] ?? ''), ENT_QUOTES);
                $tds .= '<td' . $tdH . '><span class="st-calc" data-calc="' . htmlspecialchars($fk, ENT_QUOTES) . '" data-expr="' . $expr . '" style="display:block;min-height:' . ($wH > 0 ? $wH . 'px' : '26px') . ';line-height:' . ($wH > 0 ? $wH . 'px' : '26px') . '">' . $v . '</span></td>';
                continue;
            }
            $inputType = $type === 'number' ? 'number' : ($type === 'date' ? 'date' : 'text');
            $inpStyle = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
            $tds .= '<td' . $tdH . '><input class="inp st-in" type="' . $inputType . '" step="any" data-f="' . htmlspecialchars($fk, ENT_QUOTES)
                . '" data-label="' . htmlspecialchars($label, ENT_QUOTES) . '" name="_subs[' . htmlspecialchars($sk, ENT_QUOTES) . '][' . $ri . '][' . htmlspecialchars($fk, ENT_QUOTES) . ']"'
                . ' value="' . $v . '"' . $req . $ro . $inpStyle . '></td>';
        }
        return '<tr class="' . $cls . '"' . $pgAttr . '>' . $tds . '<td class="st-op"' . $tdH . '><button type="button" class="st-del" title="删除该行" onclick="delRow(this)">✕</button></td></tr>';
    }
}
