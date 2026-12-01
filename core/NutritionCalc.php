<?php
/**
 * 智味 · 营养成分表自动计算引擎（GB28050 · P3 移植自 plmsys）
 *
 * 依据：GB 28050-2011《预包装食品营养标签通则》及问答（修订版）
 *  - 计算法：按配料用量（g）× 原料每 100g 营养素含量加权 → 每 100g 成品
 *  - 能量换算：蛋白质 ×17 + 脂肪 ×37 + 碳水化合物 ×17 + 膳食纤维 ×8（kJ）
 *  - NRV 参考值：能量 8400kJ / 蛋白质 60g / 脂肪 60g / 碳水化合物 300g / 钠 2000mg
 *  - 修约：能量整数 kJ；蛋白/脂肪/碳水/纤维 1 位小数；钠整数 mg；NRV% 整数（<1 记 0）
 *
 * 说明：计算法为允许的标示方式之一（GB 28050 问答第 35 条），结果供标签编制参考，
 *       正式标签建议以检测值或计算值+自检程序为准。
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class NutritionCalc`（平台级治本）。 */
if (class_exists('NutritionCalc', false)) { return; }

class NutritionCalc
{
    /** GB 28050 附录 A：核心营养素 NRV 参考值 */
    public const NRV = [
        'energy' => 8400,      // kJ
        'protein' => 60,       // g
        'fat' => 60,           // g
        'carb' => 300,         // g
        'sodium' => 2000,      // mg
    ];

    /** 能量换算系数（kJ/g） */
    public const COEF = ['protein' => 17, 'fat' => 37, 'carb' => 17, 'fiber' => 8];

    /** 五大项标准顺序（GB 28050 强制标示） */
    public const CORE = ['energy', 'protein', 'fat', 'carb', 'sodium'];

    /** 营养素中文名 */
    public const NAME = [
        'energy' => '能量', 'protein' => '蛋白质', 'fat' => '脂肪',
        'carb' => '碳水化合物', 'sodium' => '钠', 'fiber' => '膳食纤维',
    ];
    public const UNIT = [
        'energy' => 'kJ', 'protein' => 'g', 'fat' => 'g', 'carb' => 'g', 'sodium' => 'mg', 'fiber' => 'g',
    ];

    /**
     * 内置原料营养库（每 100g 可食部，中国食物成分表近似值，工业/餐饮常用原料）
     * 字段：protein 蛋白质g / fat 脂肪g / carb 碳水g / fiber 膳食纤维g / sodium 钠mg
     * 说明：数据为参考值，实际以原料批次检测为准；水/香辛料按 0 处理（香料不计营养但计入总重稀释）
     */
    public static function builtin(): array
    {
        return [
            /* —— 谷物/淀粉 —— */
            '小麦粉' => ['protein' => 11.2, 'fat' => 1.5, 'carb' => 73.6, 'fiber' => 2.1, 'sodium' => 3],
            '低筋面粉' => ['protein' => 9.0, 'fat' => 1.3, 'carb' => 75.8, 'fiber' => 1.5, 'sodium' => 2],
            '大米' => ['protein' => 7.4, 'fat' => 0.8, 'carb' => 77.9, 'fiber' => 0.7, 'sodium' => 3],
            '糯米' => ['protein' => 7.3, 'fat' => 1.0, 'carb' => 78.3, 'fiber' => 0.8, 'sodium' => 1],
            '玉米淀粉' => ['protein' => 1.2, 'fat' => 0.1, 'carb' => 86.9, 'fiber' => 0.4, 'sodium' => 2],
            '马铃薯淀粉' => ['protein' => 1.1, 'fat' => 0.1, 'carb' => 85.2, 'fiber' => 0.3, 'sodium' => 1],
            '燕麦' => ['protein' => 15.0, 'fat' => 6.7, 'carb' => 66.9, 'fiber' => 5.3, 'sodium' => 3],
            '黄豆粉' => ['protein' => 33.1, 'fat' => 15.9, 'carb' => 31.2, 'fiber' => 10.0, 'sodium' => 2],
            /* —— 糖/甜味 —— */
            '白砂糖' => ['protein' => 0, 'fat' => 0, 'carb' => 99.9, 'fiber' => 0, 'sodium' => 0],
            '冰糖' => ['protein' => 0, 'fat' => 0, 'carb' => 99.7, 'fiber' => 0, 'sodium' => 1],
            '红糖' => ['protein' => 0.7, 'fat' => 0, 'carb' => 96.6, 'fiber' => 0, 'sodium' => 18],
            '蜂蜜' => ['protein' => 0.4, 'fat' => 1.9, 'carb' => 75.6, 'fiber' => 0, 'sodium' => 3],
            '麦芽糖浆' => ['protein' => 0.1, 'fat' => 0.1, 'carb' => 82.0, 'fiber' => 0, 'sodium' => 10],
            '果葡糖浆' => ['protein' => 0, 'fat' => 0, 'carb' => 76.0, 'fiber' => 0, 'sodium' => 5],
            '葡萄糖' => ['protein' => 0, 'fat' => 0, 'carb' => 99.9, 'fiber' => 0, 'sodium' => 0],
            /* —— 油脂 —— */
            '菜籽油' => ['protein' => 0, 'fat' => 99.9, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '大豆油' => ['protein' => 0, 'fat' => 99.9, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '棕榈油' => ['protein' => 0, 'fat' => 100.0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '牛油' => ['protein' => 0, 'fat' => 99.0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '鸡油' => ['protein' => 0, 'fat' => 99.0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '猪油' => ['protein' => 0, 'fat' => 99.0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '黄油' => ['protein' => 1.4, 'fat' => 81.7, 'carb' => 0.5, 'fiber' => 0, 'sodium' => 18],
            '人造奶油' => ['protein' => 0.3, 'fat' => 52.0, 'carb' => 0, 'fiber' => 0, 'sodium' => 240],
            /* —— 肉/蛋/水产 —— */
            '牛肉' => ['protein' => 20.2, 'fat' => 2.3, 'carb' => 1.2, 'fiber' => 0, 'sodium' => 84],
            '牛骨汤' => ['protein' => 2.0, 'fat' => 3.0, 'carb' => 1.0, 'fiber' => 0, 'sodium' => 30],
            '鸡肉' => ['protein' => 19.3, 'fat' => 9.4, 'carb' => 1.3, 'fiber' => 0, 'sodium' => 63],
            '鸡骨汤' => ['protein' => 2.5, 'fat' => 2.0, 'carb' => 0.5, 'fiber' => 0, 'sodium' => 25],
            '猪肉' => ['protein' => 13.2, 'fat' => 37.0, 'carb' => 2.4, 'fiber' => 0, 'sodium' => 59],
            '猪骨汤' => ['protein' => 2.2, 'fat' => 2.8, 'carb' => 0.8, 'fiber' => 0, 'sodium' => 28],
            '鸡蛋' => ['protein' => 13.3, 'fat' => 8.8, 'carb' => 2.8, 'fiber' => 0, 'sodium' => 131],
            '鸡蛋清' => ['protein' => 11.6, 'fat' => 0.1, 'carb' => 3.1, 'fiber' => 0, 'sodium' => 147],
            '虾仁' => ['protein' => 18.6, 'fat' => 0.8, 'carb' => 2.8, 'fiber' => 0, 'sodium' => 165],
            '鱼肉' => ['protein' => 17.6, 'fat' => 5.0, 'carb' => 0.8, 'fiber' => 0, 'sodium' => 75],
            /* —— 蔬菜/香辛料（干） —— */
            '干辣椒' => ['protein' => 14.8, 'fat' => 12.0, 'carb' => 52.0, 'fiber' => 41.7, 'sodium' => 12],
            '花椒' => ['protein' => 6.7, 'fat' => 8.9, 'carb' => 66.5, 'fiber' => 28.7, 'sodium' => 25],
            '八角' => ['protein' => 3.8, 'fat' => 5.6, 'carb' => 75.4, 'fiber' => 43.0, 'sodium' => 14],
            '桂皮' => ['protein' => 3.9, 'fat' => 2.7, 'carb' => 71.5, 'fiber' => 53.0, 'sodium' => 15],
            '香叶' => ['protein' => 7.6, 'fat' => 8.4, 'carb' => 48.7, 'fiber' => 26.3, 'sodium' => 14],
            '草果' => ['protein' => 6.0, 'fat' => 4.0, 'carb' => 60.0, 'fiber' => 30.0, 'sodium' => 12],
            '小茴香' => ['protein' => 14.5, 'fat' => 14.6, 'carb' => 42.3, 'fiber' => 33.9, 'sodium' => 79],
            '白胡椒' => ['protein' => 9.6, 'fat' => 2.2, 'carb' => 74.3, 'fiber' => 41.2, 'sodium' => 4],
            '黑胡椒' => ['protein' => 11.4, 'fat' => 3.3, 'carb' => 72.4, 'fiber' => 44.2, 'sodium' => 20],
            '生姜' => ['protein' => 1.3, 'fat' => 0.6, 'carb' => 11.1, 'fiber' => 2.7, 'sodium' => 14],
            '大蒜' => ['protein' => 4.5, 'fat' => 0.2, 'carb' => 27.6, 'fiber' => 1.1, 'sodium' => 20],
            '大葱' => ['protein' => 1.7, 'fat' => 0.3, 'carb' => 6.5, 'fiber' => 1.3, 'sodium' => 4],
            '洋葱' => ['protein' => 1.1, 'fat' => 0.2, 'carb' => 9.0, 'fiber' => 0.9, 'sodium' => 4],
            '番茄' => ['protein' => 0.9, 'fat' => 0.2, 'carb' => 4.0, 'fiber' => 0.5, 'sodium' => 5],
            '番茄酱' => ['protein' => 4.9, 'fat' => 0.2, 'carb' => 16.9, 'fiber' => 1.2, 'sodium' => 37],
            '土豆' => ['protein' => 2.0, 'fat' => 0.2, 'carb' => 17.2, 'fiber' => 0.7, 'sodium' => 6],
            '胡萝卜' => ['protein' => 1.0, 'fat' => 0.2, 'carb' => 8.8, 'fiber' => 1.1, 'sodium' => 71],
            '香菇干' => ['protein' => 20.0, 'fat' => 1.2, 'carb' => 61.7, 'fiber' => 31.6, 'sodium' => 12],
            '黑木耳干' => ['protein' => 12.1, 'fat' => 1.5, 'carb' => 65.6, 'fiber' => 29.9, 'sodium' => 48],
            '海带干' => ['protein' => 1.8, 'fat' => 0.1, 'carb' => 23.4, 'fiber' => 6.1, 'sodium' => 327],
            '紫菜' => ['protein' => 26.7, 'fat' => 1.1, 'carb' => 44.1, 'fiber' => 21.6, 'sodium' => 711],
            '白菜' => ['protein' => 1.5, 'fat' => 0.1, 'carb' => 3.2, 'fiber' => 0.8, 'sodium' => 58],
            '菠菜' => ['protein' => 2.6, 'fat' => 0.3, 'carb' => 4.5, 'fiber' => 1.7, 'sodium' => 85],
            '香菜' => ['protein' => 1.8, 'fat' => 0.4, 'carb' => 6.2, 'fiber' => 1.2, 'sodium' => 48],
            /* —— 调味品 —— */
            '食盐' => ['protein' => 0, 'fat' => 0, 'carb' => 0, 'fiber' => 0, 'sodium' => 39311],
            '酱油' => ['protein' => 5.6, 'fat' => 0.1, 'carb' => 10.1, 'fiber' => 0.2, 'sodium' => 5757],
            '老抽' => ['protein' => 4.4, 'fat' => 0.2, 'carb' => 15.0, 'fiber' => 0.1, 'sodium' => 8200],
            '陈醋' => ['protein' => 2.1, 'fat' => 0.3, 'carb' => 4.9, 'fiber' => 0, 'sodium' => 262],
            '香醋' => ['protein' => 1.7, 'fat' => 0.2, 'carb' => 6.2, 'fiber' => 0, 'sodium' => 180],
            '料酒' => ['protein' => 0, 'fat' => 0, 'carb' => 3.0, 'fiber' => 0, 'sodium' => 80],
            '白酒' => ['protein' => 0, 'fat' => 0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '味精' => ['protein' => 40.1, 'fat' => 0.2, 'carb' => 26.5, 'fiber' => 0, 'sodium' => 8160],
            '鸡精' => ['protein' => 10.9, 'fat' => 0.8, 'carb' => 31.9, 'fiber' => 0, 'sodium' => 21000],
            '豆瓣酱' => ['protein' => 13.6, 'fat' => 12.5, 'carb' => 17.1, 'fiber' => 1.5, 'sodium' => 6012],
            '辣椒酱' => ['protein' => 4.0, 'fat' => 3.0, 'carb' => 15.0, 'fiber' => 1.8, 'sodium' => 4000],
            '甜面酱' => ['protein' => 5.5, 'fat' => 0.6, 'carb' => 27.1, 'fiber' => 0.5, 'sodium' => 2097],
            '蚝油' => ['protein' => 4.9, 'fat' => 0.4, 'carb' => 15.0, 'fiber' => 0.1, 'sodium' => 5000],
            '豆豉' => ['protein' => 24.1, 'fat' => 8.9, 'carb' => 32.6, 'fiber' => 5.3, 'sodium' => 263],
            '十三香' => ['protein' => 8.0, 'fat' => 7.0, 'carb' => 55.0, 'fiber' => 25.0, 'sodium' => 800],
            /* —— 乳品/坚果 —— */
            '全脂奶粉' => ['protein' => 20.1, 'fat' => 21.2, 'carb' => 51.7, 'fiber' => 0, 'sodium' => 260],
            '脱脂奶粉' => ['protein' => 35.9, 'fat' => 1.0, 'carb' => 52.3, 'fiber' => 0, 'sodium' => 290],
            '奶油' => ['protein' => 2.5, 'fat' => 78.6, 'carb' => 0.7, 'fiber' => 0, 'sodium' => 20],
            '炼乳' => ['protein' => 8.0, 'fat' => 8.7, 'carb' => 55.4, 'fiber' => 0, 'sodium' => 130],
            '花生' => ['protein' => 24.8, 'fat' => 44.3, 'carb' => 21.7, 'fiber' => 5.5, 'sodium' => 38],
            '芝麻' => ['protein' => 19.1, 'fat' => 46.1, 'carb' => 24.0, 'fiber' => 14.0, 'sodium' => 8],
            '葵花籽' => ['protein' => 23.9, 'fat' => 49.9, 'carb' => 19.1, 'fiber' => 6.1, 'sodium' => 5],
            '核桃' => ['protein' => 14.9, 'fat' => 58.8, 'carb' => 19.1, 'fiber' => 9.5, 'sodium' => 6],
            /* —— 其他 —— */
            '水' => ['protein' => 0, 'fat' => 0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
            '香辛料' => ['protein' => 0, 'fat' => 0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0],
        ];
    }

    /**
     * 营养成分计算
     * @param array $items 配料列表 [['name'=>'牛油','g'=>500], ...]（name 可为原料名称或原料编码）
     * @param array $custom 自定义原料库（name => 营养数组，每 100g，优先级高于内置库）
     * @param array $perKg 原料营养明细映射（name => ['protein'=>,'fat'=>,'carb'=>,'fiber'=>,'sodium'=>]，每 KG，
     *                      来自 nut_material_detail 明细宽表；**优先级最高**，有明细的原料全部按明细计算）
     * @return array { ok, per100:{energy,protein,fat,carb,sodium,fiber}, nrv:{...}, kcal, total_g, rows, unknown, src_map }
     */
    public static function calc(array $items, array $custom = [], array $perKg = []): array
    {
        $builtin = self::builtin();
        $items = array_values(array_filter($items, fn($i) => isset($i['name']) && trim((string)$i['name']) !== ''));
        $unknown = [];
        $total = 0.0;
        $rows = [];
        $sum = ['protein' => 0.0, 'fat' => 0.0, 'carb' => 0.0, 'fiber' => 0.0, 'sodium' => 0.0];
        $srcMap = [];
        foreach ($items as $it) {
            $name = trim((string)$it['name']);
            $g = max(0, (float)($it['g'] ?? 0));
            $total += $g;
            /* 数据源优先级：原料营养明细(每KG) > 自定义库(每100g) > 内置库(每100g) */
            $src = 'builtin';
            if (isset($perKg[$name])) {
                $nut = $perKg[$name];                              // 已折算为每 KG
                $src = 'detail';
            } elseif (isset($custom[$name])) {
                $nut = array_map(fn($v) => (float)$v * 10, $custom[$name]);   // 每100g → 每KG
                $src = 'custom';
            } elseif (isset($builtin[$name])) {
                $nut = array_map(fn($v) => (float)$v * 10, $builtin[$name]);  // 每100g → 每KG
            } else {
                $unknown[] = $name;
                $nut = ['protein' => 0, 'fat' => 0, 'carb' => 0, 'fiber' => 0, 'sodium' => 0];
                $src = 'unknown';
            }
            $srcMap[$name] = $src;
            $row = ['name' => $name, 'g' => $g, 'src' => $src];
            foreach (['protein', 'fat', 'carb', 'fiber', 'sodium'] as $k) {
                $v = (float)($nut[$k] ?? 0) * $g / 1000;   // 每KG × 用量g / 1000
                $row[$k] = round($v, 4);
                $sum[$k] += $v;
            }
            $rows[] = $row;
        }
        if ($total <= 0) {
            return ['ok' => false, 'msg' => '配料总用量必须大于 0', 'unknown' => $unknown];
        }
        /* 每 100g 成品（水/香料也计入总重稀释） */
        $per100 = [];
        foreach ($sum as $k => $v) $per100[$k] = $v * 100 / $total;
        /* 能量：17P+37F+17(C-纤维)+8×纤维（GB 28050 问答修订版） */
        $energy = self::COEF['protein'] * $per100['protein']
            + self::COEF['fat'] * $per100['fat']
            + self::COEF['carb'] * ($per100['carb'] - $per100['fiber'])
            + self::COEF['fiber'] * $per100['fiber'];
        $per100['energy'] = max(0, $energy);

        /* 修约（GB 28050 附录 C 简化版） */
        $per100['energy'] = round($per100['energy']);
        $per100['protein'] = round($per100['protein'], 1);
        $per100['fat'] = round($per100['fat'], 1);
        $per100['carb'] = round($per100['carb'], 1);
        $per100['fiber'] = round($per100['fiber'], 1);
        $per100['sodium'] = round($per100['sodium']);

        /* NRV% */
        $nrv = [];
        foreach (self::NRV as $k => $ref) {
            $val = $per100[$k] ?? 0;
            $nrv[$k] = $ref > 0 ? (int) round($val / $ref * 100) : 0;
            if ($nrv[$k] < 1) $nrv[$k] = 0;
        }

        return [
            'ok' => true,
            'total_g' => round($total, 1),
            'per100' => $per100,
            'nrv' => $nrv,
            'kcal' => round($per100['energy'] / 4.184),
            'rows' => $rows,
            'unknown' => array_values(array_unique($unknown)),
            'src_map' => $srcMap,
        ];
    }

    /** 生成标准营养标签文本（label_center 兼容格式：项目|数值|单位|NRV%） */
    public static function labelText(array $per100, array $nrv): string
    {
        $lines = [];
        $lines[] = '能量|' . $per100['energy'] . '|kJ|' . $nrv['energy'] . '%';
        $lines[] = '蛋白质|' . $per100['protein'] . '|g|' . $nrv['protein'] . '%';
        $lines[] = '脂肪|' . $per100['fat'] . '|g|' . $nrv['fat'] . '%';
        $lines[] = '碳水化合物|' . $per100['carb'] . '|g|' . $nrv['carb'] . '%';
        $lines[] = '钠|' . $per100['sodium'] . '|mg|' . $nrv['sodium'] . '%';
        if (($per100['fiber'] ?? 0) > 0) {
            $lines[] = '膳食纤维|' . $per100['fiber'] . '|g|' . round($per100['fiber'] / 25 * 100) . '%';
        }
        return implode("\n", $lines);
    }

    /** 完整结果 → 展示表格数组（含中文名/单位） */
    public static function table(array $per100, array $nrv): array
    {
        $out = [];
        foreach (self::CORE as $k) {
            $out[] = ['key' => $k, 'name' => self::NAME[$k], 'value' => $per100[$k], 'unit' => self::UNIT[$k], 'nrv' => $nrv[$k] ?? 0];
        }
        if (($per100['fiber'] ?? 0) > 0) {
            $out[] = ['key' => 'fiber', 'name' => '膳食纤维', 'value' => $per100['fiber'], 'unit' => 'g', 'nrv' => (int) round($per100['fiber'] / 25 * 100)];
        }
        return $out;
    }
}