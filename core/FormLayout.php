<?php
/* ============================================================
 * FormLayout · 表单布局模型 v2（F1：html + css + controls + script + flow + variables）
 * ------------------------------------------------------------
 * - isV2(): 判定 layout 是否 v2（有 html 键 或 _v===2）
 * - fromLegacy(): 旧分区格式 → v2（字段默认整行，锚点 data-ctl）
 * - normalize(): 校验 + 补默认（锚点与 controls 一致性）
 * - anchors(): 提取 html 中的控件锚点清单
 * 核心理念：表单 = HTML 结构 + 控件注入（拖拽/模板/源码三路同模型）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormLayout`（平台级治本）。 */
if (class_exists('FormLayout', false)) { return; }

final class FormLayout
{
    public const VERSION = 2;

    /** 判定 v2 */
    public static function isV2($layout): bool
    {
        return is_array($layout) && (isset($layout['html']) || (int) ($layout['_v'] ?? 0) === self::VERSION);
    }

    /** 旧分区（sections 数组）→ v2 定义（html + controls） */
    public static function fromLegacy(array $sections, array $fields): array
    {
        $controls = [];
        $html = '<div class="form-sections">' . "\n";
        foreach ($sections as $si => $sec) {
            if (!is_array($sec)) { continue; } // 防御：v2 或脏数据混入
            $title = (string) ($sec['title'] ?? ('分区' . ((int) $si + 1)));
            $html .= '  <fieldset class="f-section" data-si="' . $si . '"><legend>' . htmlspecialchars($title, ENT_QUOTES) . '</legend>' . "\n";
            foreach ((array) ($sec['fields'] ?? []) as $fname) {
                $f = null;
                foreach ($fields as $ff) { if (($ff['field'] ?? '') === $fname) { $f = $ff; break; } }
                $type = self::mapType((string) ($f['ftype'] ?? 'text'));
                $cid = 'f_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $fname);
                $controls[$cid] = [
                    'type' => $type,
                    'label' => (string) ($f['label'] ?? $fname),
                    'name' => $fname,
                    'width' => '1',
                ];
                $html .= '    <div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:10px">'
                    . '<span data-ctl="' . $cid . '" style="flex:1;min-width:200px"></span></div>' . "\n";
            }
            $html .= '  </fieldset>' . "\n";
        }
        $html .= '</div>';
        return self::normalize(['html' => $html, 'controls' => $controls]);
    }

    /** field_meta 类型 → v2 控件类型 */
    public static function mapType(string $ftype): string
    {
        return match ($ftype) {
            'textarea' => 'textarea',
            'number' => 'number',
            'date' => 'date',
            'select' => 'select',
            'bool' => 'bool',
            'richtext' => 'textarea',
            default => 'text',
        };
    }

    /** 提取 html 中的锚点清单 */
    public static function anchors(string $html): array
    {
        preg_match_all('/data-ctl="([^"]+)"/', $html, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * 锚点注入（渲染引擎统一入口，F3 复用）：
     * 把 <span data-ctl="c1"> 替换为 $render($cid, $ctl) 的输出
     * 正则宽松匹配 span 上的任意其他属性（style/class 等）
     */
    public static function injectControls(string $html, array $controls, callable $render): string
    {
        return preg_replace_callback('/<span\b[^>]*data-ctl="([^"]+)"[^>]*><\/span>/', function ($m) use ($controls, $render) {
            $cid = $m[1];
            $ctl = $controls[$cid] ?? null;
            return $ctl !== null ? (string) $render($cid, $ctl) : '';
        }, $html);
    }

    /** 校验 + 补默认：锚点与 controls 一致、控件类型合法、变量白名单 */
    public static function normalize(array $def): array
    {
        $def['_v'] = self::VERSION;
        $def['html'] = (string) ($def['html'] ?? '');
        $def['css'] = (string) ($def['css'] ?? '');
        $def['script'] = (string) ($def['script'] ?? '');
        $def['flow_id'] = (int) ($def['flow_id'] ?? 0);
        $def['controls'] = (array) ($def['controls'] ?? []);
        $def['rules'] = (array) ($def['rules'] ?? []);
        $def['subs'] = (array) ($def['subs'] ?? []);

        // 规则归一化：只保留合法 op/action + 字段/目标存在于控件
        $ctlNames = [];
        foreach ($def['controls'] as $ctl) { $n = (string) ($ctl['name'] ?? ''); if ($n !== '') { $ctlNames[$n] = true; } }
        $ops = ['eq', 'neq', 'gt', 'lt', 'contains', 'empty', 'not_empty'];
        $acts = ['show', 'hide', 'required', 'readonly'];
        $cleanRules = [];
        foreach ($def['rules'] as $rule) {
            if (!is_array($rule) || !isset($rule['when'], $rule['then'])) { continue; }
            $w = $rule['when']; $t = $rule['then'];
            $wf = (string) ($w['field'] ?? ''); $op = (string) ($w['op'] ?? 'eq');
            $ta = (string) ($t['action'] ?? 'show'); $tg = (string) ($t['target'] ?? '');
            if ($wf === '' || $tg === '' || !isset($ctlNames[$wf]) || !isset($ctlNames[$tg])) { continue; }
            if (!in_array($op, $ops, true)) { $op = 'eq'; }
            if (!in_array($ta, $acts, true)) { continue; }
            $cleanRules[] = ['when' => ['field' => $wf, 'op' => $op, 'value' => (string) ($w['value'] ?? '')], 'then' => ['action' => $ta, 'target' => $tg]];
        }
        $def['rules'] = $cleanRules;

        // 控件归一化：只保留锚点存在的控件 + 合法类型
        $anchors = self::anchors($def['html']);
        $clean = [];
        foreach ($def['controls'] as $cid => $ctl) {
            $cid = (string) $cid;
            $type = (string) ($ctl['type'] ?? 'text');
            if (!in_array($cid, $anchors, true)) { continue; } // 锚点不存在 → 丢弃
            if (!FormControls::exists($type)) { $type = 'text'; }
            $ctl['type'] = $type;
            $clean[$cid] = FormControls::normalizeProps($type, $ctl);
        }
        $def['controls'] = $clean;
        return $def;
    }

    /** 校验：返回 [ok, errors[]] */
    public static function validate(array $def): array
    {
        $errors = [];
        $def = self::normalize($def);
        if ($def['html'] === '') { $errors[] = 'html 不能为空'; }
        $anchors = self::anchors($def['html']);
        foreach ($anchors as $a) {
            if (!isset($def['controls'][$a])) { $errors[] = "锚点 {$a} 缺控件定义"; }
        }
        foreach (array_keys($def['controls']) as $cid) {
            if (!in_array($cid, $anchors, true)) { $errors[] = "控件 {$cid} 无对应锚点"; }
        }
        // 变量白名单检查（html/控件 label 中的 {{xxx}}）
        foreach (['html', 'css', 'script'] as $field) {
            if (preg_match_all('/\{\{\s*([a-z0-9_.]+)\s*\}\}/i', (string) $def[$field], $m)) {
                foreach ($m[1] as $var) {
                    if (!FormVars::allowed(strtolower($var))) { $errors[] = "非法变量 {{{$var}}}"; }
                }
            }
        }
        return [empty($errors), $errors];
    }
}
