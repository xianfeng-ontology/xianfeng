<?php
/**
 * 平台基座 · 统一场（UnifiedField · 哲学级布局组件）
 * 所有 APP 共用一个场：头(简介+状态) + 主区(页签形态) + 侧翼(评论/流程/关联) + 底(操作条)
 * 用法：UnifiedField::render($app, $tabs, $layoutMode, ['entity'=>..., 'records'=>..., ...])
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class UnifiedField`（平台级治本）。 */
if (class_exists('UnifiedField', false)) { return; }

class UnifiedField
{
    /** 渲染统一场 HTML 骨架 */
    public static function render(array $app, array $tabs, string $layoutMode, array $ctx = []): string
    {
        $code = $app['code'] ?? '';
        $entity = $ctx['entity'] ?? ($app['entity'] ?? '');
        $hasEntity = $entity !== '';
        $canWrite = $ctx['canWrite'] ?? false;
        $records = $ctx['records'] ?? [];
        $curRec = $ctx['curRec'] ?? null;
        $comments = $ctx['comments'] ?? [];
        $statusLogs = $ctx['statusLogs'] ?? [];
        $fields = $ctx['fields'] ?? [];
        $statusField = $ctx['statusField'] ?? '';
        $statusCount = $ctx['statusCount'] ?? [];
        $listCols = $ctx['listCols'] ?? [];
        $labelMap = $ctx['labelMap'] ?? [];
        $maskFields = $ctx['maskFields'] ?? [];
        $canSeeSec = $ctx['canSeeSec'] ?? false;
        $curRecId = (int) ($curRec['_id'] ?? 0);

        $html = '';
        // 头：简介+状态+类型标签
        $html .= '<div class="uf-header">';
        $html .= '<div class="uf-intro">' . self::je($app['icon'] ?? '📦') . ' ' . self::je($app['name'] ?? '') . '</div>';
        $lifeLabels = ['new'=>'新建','normal'=>'常用','active'=>'活跃','hot'=>'高频','settled'=>'沉淀'];
        $ls = $app['life_sign'] ?? 'new';
        $html .= '<span class="uf-life" title="生命体征">' . ($lifeLabels[$ls] ?? $ls) . '</span>';
        if ($layoutMode === 'data' || $layoutMode === 'composite') {
            $html .= '<div class="uf-stats">';
            $html .= '<span class="uf-stat">全部 ' . count($records) . '</span>';
            foreach ($statusCount as $s => $n) {
                $html .= '<span class="uf-stat">' . self::je($labelMap[$statusField][$s] ?? $s) . ' ' . $n . '</span>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';

        // 主区：页签驱动
        $html .= '<div class="uf-main">';
        // ... 页签导航省略（由 appframe 具体渲染）
        $html .= '</div>';

        // 侧翼：评论/流程链
        if ($hasEntity && $curRecId > 0) {
            $html .= '<div class="uf-side">';
            // 简洁版侧翼由调用方填充
            $html .= '</div>';
        }

        // 底：操作条
        $html .= '<div class="uf-footer">';
        if ($canWrite) $html .= '<button class="btn btn-p">💾 保存</button>';
        $html .= '<button class="btn btn-g" onclick="window.print()">🖨 打印</button>';
        $html .= '</div>';

        return $html;
    }

    /** 安全输出 */
    private static function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}
