<?php
/**
 * ============================================================
 * 智味 · LabelChecker —— 包装标签合规校验引擎（规则引擎，确定性 · P3 移植自 plmsys）
 * 依据：GB 7718-2011 预包装食品标签通则 + GB 28050-2011 营养标签通则
 * 校验维度：
 *   1. 配料表（含量降序 / 食品添加剂标识 / 名称规范）
 *   2. 营养成分表（核心 5 项齐全 / 单位 kJ / 每 100g 基准 / NRV% 合理性）
 *   3. 过敏原提示（八大类关键词扫描配料）
 *   4. SC 编号格式（SC + 14 位数字）
 *   5. 净含量 / 6. 保质期 / 7. 执行标准号 / 8. 储存条件 / 9. 警示语
 * 返回结构化校验报告 {score, result, issues[]}
 * ============================================================
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LabelChecker`（平台级治本）。 */
if (class_exists('LabelChecker', false)) { return; }

class LabelChecker
{
    /** 八大过敏原关键词（按 GB 7718 附录） */
    private const ALLERGENS = [
        ['麸质', ['小麦', '大麦', '黑麦', '燕麦', '麦麸', '麸质', '面粉']],
        ['蛋类', ['鸡蛋', '蛋清', '蛋黄', '蛋粉', '全蛋']],
        ['鱼类', ['鱼', '鱼粉', '鱼露', '鱼油']],
        ['奶类', ['牛奶', '乳清', '乳粉', '奶粉', '奶油', '黄油', '乳糖', '炼乳', '干酪']],
        ['花生', ['花生', '花生酱', '花生油']],
        ['大豆', ['大豆', '黄豆', '豆粕', '豆油', '大豆蛋白', '酱油', '豆酱', '豆瓣']],
        ['甲壳类', ['虾', '蟹', '龙虾', '磷虾', '甲壳']],
        ['坚果', ['杏仁', '腰果', '核桃', '榛子', '松子', '开心果', '夏威夷果', '碧根果']],
    ];

    /** GB 28050 核心营养素 NRV 参考值 */
    private const NRV = [
        '能量' => 8400, '蛋白质' => 60, '脂肪' => 60, '碳水化合物' => 300, '钠' => 2000,
    ];

    /** 主入口：标签数据 → 校验报告 */
    public static function check(array $d): array
    {
        $issues = [];
        self::checkIngredients($d, $issues);
        self::checkNutrition($d, $issues);
        self::checkAllergens($d, $issues);
        self::checkScNo($d, $issues);
        self::checkNetWeight($d, $issues);
        self::checkShelfLife($d, $issues);
        self::checkStandard($d, $issues);
        self::checkStorage($d, $issues);
        self::checkWarning($d, $issues);
        if ($d['product_name'] ?? '') self::checkProductName($d, $issues);

        // 评分
        $weights = ['high' => 15, 'medium' => 8, 'low' => 4];
        $deduct = 0;
        foreach ($issues as $it) $deduct += $weights[$it['level']] ?? 4;
        $score = max(0, min(100, 100 - $deduct));
        $result = $score >= 90 ? 'pass' : ($score >= 70 ? 'warn' : 'fail');

        return ['score' => $score, 'result' => $result, 'issues' => $issues,
            'summary' => self::summary($result, count($issues))];
    }

    private static function add(array &$issues, string $level, string $dim, string $title, string $detail, string $basis): void
    {
        $issues[] = ['level' => $level, 'dimension' => $dim, 'title' => $title, 'detail' => $detail, 'basis' => $basis];
    }

    private static function summary(string $result, int $n): string
    {
        return $result === 'pass' ? '标签合规，未发现违规项'
            : ($result === 'warn' ? "存在 {$n} 项提示/风险项，建议完善后上市" : "存在 {$n} 项违规项，必须整改后方可上市");
    }

    /* ==================== 1. 配料表 ==================== */
    private static function checkIngredients(array $d, array &$issues): void
    {
        $ings = $d['ingredients'] ?? [];
        if (!is_array($ings) || !$ings) {
            self::add($issues, 'high', '配料表', '未标注配料表', '预包装食品标签必须按含量递减顺序标注配料', 'GB 7718 4.1.3.1');
            return;
        }
        // 降序检查（用户按实际添加量顺序录入）
        $clean = array_values(array_filter(array_map('trim', $ings), fn($x) => $x !== ''));
        if (count($clean) < count($ings)) {
            self::add($issues, 'medium', '配料表', '配料存在空项', '配料表不应有空白项', 'GB 7718 4.1.3.1');
        }
        if (count($clean) < 1) return;
        // 添加剂标识：常见防腐剂/甜味剂需标注类别
        $additives = ['苯甲酸钠', '山梨酸钾', '脱氢乙酸钠', '亚硝酸钠', '安赛蜜', '阿斯巴甜', '甜蜜素', '糖精钠', '三氯蔗糖', '谷氨酸钠', '焦亚硫酸钠'];
        foreach ($clean as $ing) {
            foreach ($additives as $ad) {
                if (mb_strpos($ing, $ad) !== false) {
                    self::add($issues, 'medium', '配料表', "食品添加剂「{$ing}」标识建议规范", '食品添加剂应当在配料表中标注其在 GB 2760 中的通用名称；防腐剂/甜味剂/着色剂应同时标注功能类别', 'GB 7718 4.1.3.1.4');
                    break;
                }
            }
        }
        // 第一个配料为空（最常见违规：水/主料顺序）
        if (in_array($clean[0], ['水', '白砂糖', '食用盐'], true)) {
            self::add($issues, 'low', '配料表', '配料排序请复核', '配料按加入量递减顺序排列；若「水」排第一需确认含量确实最高', 'GB 7718 4.1.3.1.2');
        }
    }

    /* ==================== 2. 营养成分表 ==================== */
    private static function checkNutrition(array $d, array &$issues): void
    {
        $nut = $d['nutrition'] ?? [];
        if (!is_array($nut) || !$nut) {
            self::add($issues, 'high', '营养成分', '未标注营养成分表', '预包装食品营养标签应标示能量、蛋白质、脂肪、碳水化合物、钠共 5 项核心营养素', 'GB 28050 4.1');
            return;
        }
        $names = [];
        foreach ($nut as $n) {
            $names[] = trim((string)($n['item'] ?? ''));
            $unit = $n['unit'] ?? '';
            if ($unit && $unit !== 'kJ' && in_array(trim((string)($n['item'] ?? '')), ['能量'], true)) {
                self::add($issues, 'high', '营养成分', '能量单位不规范', '能量单位应为 kJ（千焦），标注为 kcal 不合规', 'GB 28050 6.1');
            }
            if ($unit && !preg_match('/^[a-zA-Z\/%]+$/', $unit)) {
                self::add($issues, 'medium', '营养成分', "「{$n['item']}」单位格式异常", '营养素单位应使用规范单位（g/mg/μg/kJ）', 'GB 28050 6.2');
            }
        }
        $need = ['能量', '蛋白质', '脂肪', '碳水化合物', '钠'];
        $missing = array_values(array_filter($need, fn($x) => !in_array($x, $names, true)));
        if ($missing) {
            self::add($issues, 'high', '营养成分', '核心营养素缺失：' . implode('、', $missing), 'GB 28050 要求标示全部 5 项核心营养素', 'GB 28050 4.1');
        }
        // NRV% 合理性抽查
        foreach ($nut as $n) {
            $item = trim((string)($n['item'] ?? ''));
            $v = (float) ($n['value'] ?? 0);
            $u = $n['unit'] ?? '';
            $nrv = self::NRV[$item] ?? null;
            if ($nrv === null) continue;
            $per100 = $v;
            $pct = round($per100 / $nrv * 100, 1);
            if (($n['nrv'] ?? '') !== '' && (float)$n['nrv'] > 0 && abs((float)$n['nrv'] - $pct) > 5 && $per100 > 0) {
                self::add($issues, 'medium', '营养成分', "「{$item}」NRV% 与数值不匹配", "按每 100g 计，「{$item}」数值 {$v}{$u} 对应 NRV% 约 {$pct}%，与标注值不符", 'GB 28050 附录 A');
            }
        }
    }

    /* ==================== 3. 过敏原 ==================== */
    private static function checkAllergens(array $d, array &$issues): void
    {
        $ings = is_array($d['ingredients'] ?? null) ? implode(' ', $d['ingredients']) : (string)($d['ingredients'] ?? '');
        $found = [];
        foreach (self::ALLERGENS as [$label, $kws]) {
            foreach ($kws as $kw) {
                if (mb_strpos($ings, $kw) !== false) { $found[] = $label; break; }
            }
        }
        if (!$found) return; // 无过敏原配料
        $hint = (string)($d['allergens'] ?? '');
        $missing = array_values(array_filter($found, fn($x) => mb_strpos($hint, $x) === false));
        if ($missing) {
            self::add($issues, 'medium', '过敏原', '配料含过敏原但未提示：' . implode('、', $missing), '含致敏物质的预包装食品应在配料表中或邻近位置提示过敏原信息', 'GB 7718 4.1.3.1.4（致敏物质）');
        }
    }

    /* ==================== 4. SC 编号 ==================== */
    private static function checkScNo(array $d, array &$issues): void
    {
        $no = preg_replace('/\s+/', '', (string)($d['sc_no'] ?? ''));
        if ($no === '') {
            self::add($issues, 'high', 'SC编号', '未标注食品生产许可证编号', '预包装食品标签应标注食品生产许可证编号', 'GB 7718 4.1.6');
            return;
        }
        if (!preg_match('/^SC\d{14}$/', $no)) {
            self::add($issues, 'high', 'SC编号', 'SC 编号格式不正确', "SC 编号应为「SC + 14 位数字」，当前：{$no}", 'GB 7718 4.1.6');
        }
    }

    /* ==================== 5. 净含量 ==================== */
    private static function checkNetWeight(array $d, array &$issues): void
    {
        $nw = trim((string)($d['net_weight'] ?? ''));
        if ($nw === '') {
            self::add($issues, 'high', '净含量', '未标注净含量', '定量预包装食品应标注净含量', 'GB 7718 4.1.5');
            return;
        }
        if (!preg_match('/^\d+(\.\d+)?\s*(g|kg|ml|mL|l|L)$/', $nw)) {
            self::add($issues, 'medium', '净含量', '净含量格式不规范', "应为「数字+法定计量单位」（g/kg/ml/L），当前：{$nw}", 'GB 7718 4.1.5.3');
        } else {
            $v = (float)$nw; $u = strtolower(preg_replace('/[\d\s.]/', '', $nw));
            if ($u === 'g' && $v >= 1000) self::add($issues, 'low', '净含量', '净含量 ≥1000g 应使用 kg', '净含量 ≥1000g 或 ≥1000ml 时，应使用 kg/L 为单位', 'GB 7718 4.1.5.3');
            if ($u === 'kg' && $v < 1) self::add($issues, 'low', '净含量', '净含量 <1000g 应使用 g', '净含量 <1000g 或 <1000ml 时，应以 g/ml 为单位', 'GB 7718 4.1.5.3');
        }
    }

    /* ==================== 6. 保质期 ==================== */
    private static function checkShelfLife(array $d, array &$issues): void
    {
        $sl = trim((string)($d['shelf_life'] ?? ''));
        if ($sl === '') {
            self::add($issues, 'high', '保质期', '未标注保质期', '预包装食品标签应标注保质期', 'GB 7718 4.1.7');
            return;
        }
        if (!preg_match('/^\d+\s*(个月|月|年|天|日)$/', $sl)) {
            self::add($issues, 'low', '保质期', '保质期格式建议规范', "建议标注为「X 个月 / X 年」，当前：{$sl}", 'GB 7718 4.1.7.2');
        }
    }

    /* ==================== 7. 执行标准号 ==================== */
    private static function checkStandard(array $d, array &$issues): void
    {
        $st = trim((string)($d['standard_no'] ?? ''));
        if ($st === '') {
            self::add($issues, 'medium', '执行标准', '未标注产品标准号', '预包装食品标签应标注产品执行标准号', 'GB 7718 4.1.10');
            return;
        }
        if (!preg_match('/^(GB|GB\/T|QB|SB|DB|Q\/[A-Z0-9]+)\s?\/?\s?[A-Z0-9\-\.]+$/', $st)) {
            self::add($issues, 'low', '执行标准', '标准号格式需核对', "标准号格式建议为 GB/GB/T/QB 等开头，当前：{$st}", 'GB 7718 4.1.10');
        }
    }

    /* ==================== 8. 储存条件 ==================== */
    private static function checkStorage(array $d, array &$issues): void
    {
        $st = trim((string)($d['storage'] ?? ''));
        if ($st === '') {
            self::add($issues, 'medium', '储存条件', '未标注贮存条件', '预包装食品标签应标注贮存条件（如常温/冷藏/避光等）', 'GB 7718 4.1.8');
        }
    }

    /* ==================== 9. 警示语 ==================== */
    private static function checkWarning(array $d, array &$issues): void
    {
        $name = (string)($d['product_name'] ?? '');
        $warning = (string)($d['warning_text'] ?? '');
        // 转基因
        if (mb_strpos($name, '转基因') !== false && mb_strpos($warning, '转基因') === false) {
            self::add($issues, 'high', '警示语', '转基因食品未标注', '转基因食品应在标签上显著标注「转基因」字样', '《农业转基因生物标识管理办法》');
        }
        // 含特定成分警示（如酒精、阿斯巴甜）
        $ingsStr = is_array($d['ingredients'] ?? null) ? implode(' ', $d['ingredients']) : (string)($d['ingredients'] ?? '');
        if (mb_stripos($ingsStr, '阿斯巴甜') !== false && mb_strpos($warning, '苯丙氨酸') === false) {
            self::add($issues, 'medium', '警示语', '含阿斯巴甜应标注「苯丙酮尿症患者慎用」', '含阿斯巴甜的食品应标明苯丙氨酸含量警示', 'GB 2760 表 A.2');
        }
    }

    /* ==================== 10. 产品名称 ==================== */
    private static function checkProductName(array $d, array &$issues): void
    {
        $name = trim((string)$d['product_name']);
        if (mb_strlen($name) < 2) {
            self::add($issues, 'medium', '食品名称', '食品名称过短', '食品名称应能反映食品真实属性', 'GB 7718 4.1.2');
        }
        // 属性词检查：常见模糊名称
        if (preg_match('/^(高级|特级|极品|纯天然|健康)$/', $name)) {
            self::add($issues, 'low', '食品名称', '名称含夸大/禁止用语', '标签不得使用明示或暗示疾病预防、治疗功能的用语', 'GB 7718 3.4');
        }
    }
}