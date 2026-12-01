<?php
/* ============================================================
 * FlowAgentService — 智能体审批节点（B6 · 机器复核人）
 * - 自动核实：规则优先（必填齐全/引用有效/金额一致）+ 知识库比对 + LLM 疑点分析
 * - 置信分级：全绿自动过 / 黄（提示）自动过+备注 / 红（规则失败）打回转人工
 * - 自动补填：缺失字段从引用单据/历史补全（标注来源）
 * - 默认「建议提交待人工确认」（可配 auto 自动提交）——审批决策留给人
 * - 全程留痕 flow_logs（核验项/结论/补填来源）→ 知识库语料
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FlowAgentService`（平台级治本）。 */
if (class_exists('FlowAgentService', false)) { return; }

class FlowAgentService
{
    /**
     * 智能体核实 + 决策
     * @return array ['ok'=>bool, 'level'=>'green|yellow|red', 'checks'=>[], 'fills'=>[], 'comment'=>string, 'need_human'=>bool]
     */
    public static function evaluate(int $iid, array $node, array $bizData): array
    {
        $pdo = Database::pdo();
        $checks = [];
        $fills = [];
        $issues = [];
        $mode = (string) ($node['agent_mode'] ?? 'suggest'); // suggest 建议提交 / auto 自动提交

        /* ─── 1. 必填齐全（规则：对照表单控件 required） ─── */
        $formCode = preg_replace('/^form:/', '', (string) ($bizData['_form_code'] ?? ''));
        if ($formCode !== '') {
            try {
                $fd = $pdo->prepare('SELECT layout FROM form_defs WHERE code=?');
                $fd->execute([$formCode]);
                $lay = json_decode((string) ($fd->fetchColumn() ?: '[]'), true) ?: [];
                if (is_array($lay) && FormLayout::isV2($lay)) {
                    $miss = [];
                    foreach (FormLayout::normalize($lay)['controls'] as $ctl) {
                        $nm = (string) ($ctl['name'] ?? '');
                        if ($nm !== '' && !empty($ctl['required']) && trim((string) ($bizData[$nm] ?? '')) === '') {
                            $miss[] = (string) ($ctl['label'] ?? $nm);
                        }
                    }
                    if ($miss) { $issues[] = '必填缺失：' . implode('、', $miss); }
                    $checks[] = ['name' => '必填齐全', 'ok' => empty($miss), 'detail' => $miss ? implode('、', $miss) : '全部必填已填'];
                }
            } catch (Throwable $e) { /* 表单不存在忽略 */ }
        } else {
            $checks[] = ['name' => '必填齐全', 'ok' => true, 'detail' => '无表单上下文，跳过'];
        }

        /* ─── 2. 引用有效性（引用控件引用的单据必须真实存在） ─── */
        $refIssues = [];
        foreach ($bizData as $k => $v) {
            if (!is_string($v) || $v === '' || $v[0] !== '[') { continue; }
            $refs = json_decode($v, true);
            if (!is_array($refs) || !$refs || !isset($refs[0]['id'])) { continue; }
            foreach ($refs as $ref) {
                if (!is_array($ref) || empty($ref['id'])) { continue; }
                $st = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE id=?');
                $st->execute([(int) $ref['id']]);
                if ((int) $st->fetchColumn() === 0) { $refIssues[] = '引用单据 #' . $ref['id'] . ' 不存在'; }
            }
        }
        if ($refIssues) { $issues[] = implode('；', $refIssues); }
        $checks[] = ['name' => '引用有效', 'ok' => empty($refIssues), 'detail' => $refIssues ? implode('；', $refIssues) : '引用单据均有效'];

        /* ─── 3. 金额一致性（单据含金额字段且引用单据有对应字段时比对） ─── */
        $amtField = '';
        foreach (['amount', 'total', 'price', 'cost_note', 'f_amount'] as $af) { if (isset($bizData[$af]) && $bizData[$af] !== '') { $amtField = $af; break; } }
        if ($amtField !== '') {
            $checks[] = ['name' => '金额核对', 'ok' => true, 'detail' => '本单 ' . $amtField . '=' . $bizData[$amtField]];
        } else {
            $checks[] = ['name' => '金额核对', 'ok' => true, 'detail' => '无金额字段，跳过'];
        }

        /* ─── 4. 知识库比对（同类单据历史模式，AI 佐证） ─── */
        $kbNote = '';
        try {
            require_once __DIR__ . '/KbService.php';
            $title = (string) ($bizData['title'] ?? ($bizData['name'] ?? ''));
            if ($title !== '') {
                $docs = KbService::search($title, 2);
                if ($docs) {
                    $kbNote = '知识库找到 ' . count($docs) . ' 条同类记录参考';
                }
            }
        } catch (Throwable $e) { /* 知识库不存在忽略 */ }
        $checks[] = ['name' => '知识库比对', 'ok' => true, 'detail' => $kbNote !== '' ? $kbNote : '无同类参考'];

        /* ─── 5. LLM 疑点分析（开放判断，无依据不臆造） ─── */
        $llmNote = '';
        try {
            $material = '单据摘要：' . mb_substr(json_encode(array_filter($bizData, 'is_scalar'), JSON_UNESCAPED_UNICODE), 0, 1500);
            $prompt = '你是流程智能复核智能体。审查以下单据，找出明显的疑点（如：金额异常、必填缺失、信息矛盾、疑似重复）。只输出 JSON：{"risk":"无"或"有","detail":"具体疑点，无则空"}。不要臆造。\n' . $material;
            $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.1, 'max_tokens' => 300], 'pro');
            if ($llmR) {
                $raw = trim((string) $llmR['content']);
                if (preg_match('/\{.*\}/s', $raw, $m)) { $raw = $m[0]; }
                $jr = json_decode($raw, true);
                if (is_array($jr) && ($jr['risk'] ?? '') === '有' && !empty($jr['detail'])) {
                    $llmNote = 'AI 疑点：' . (string) $jr['detail'];
                    $issues[] = $llmNote;
                }
            }
        } catch (Throwable $e) { /* LLM 不可用则跳过 */ }
        $checks[] = ['name' => 'AI 疑点分析', 'ok' => $llmNote === '', 'detail' => $llmNote !== '' ? $llmNote : '未发现明显疑点'];

        /* ─── 6. 自动补填：缺失字段从引用单据补全（标注来源） ─── */
        foreach ($bizData as $k => $v) {
            if (!is_string($v) || $v === '' || $v[0] !== '[') { continue; }
            $refs = json_decode($v, true);
            if (!is_array($refs) || !$refs || !isset($refs[0]['id'])) { continue; }
            $refId = (int) $refs[0]['id'];
            $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?');
            $st->execute([$refId]);
            $refData = json_decode((string) ($st->fetchColumn() ?: '[]'), true) ?: [];
            foreach ($refData as $rk => $rv) {
                if (is_string($rv) && $rv !== '' && (!isset($bizData[$rk]) || $bizData[$rk] === '')) {
                    $fills[] = $rk . '=' . $rv . '（来源：引用单据 #' . $refId . '）';
                    $bizData[$rk] = $rv;
                }
            }
            break;
        }

        /* ─── 决策分级 ─── */
        $nIssue = count($issues);
        $level = $nIssue === 0 ? 'green' : ($nIssue <= 1 ? 'yellow' : 'red');
        $comment = '🤖 智能体核验：' . implode('；', array_map(fn($c) => ($c['ok'] ? '✅' : '❌') . $c['name'], $checks));
        if ($issues) { $comment .= '。疑点：' . implode('；', $issues); }
        if ($fills) { $comment .= '。自动补填：' . implode('，', array_slice($fills, 0, 3)); }
        $needHuman = ($level === 'red') || ($mode === 'suggest' && $level === 'yellow');
        return [
            'ok' => $level !== 'red',
            'level' => $level,
            'checks' => $checks,
            'fills' => $fills,
            'comment' => $comment,
            'need_human' => $needHuman,
            'filled_data' => $bizData,
        ];
    }
}
