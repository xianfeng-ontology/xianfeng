<?php
/* ============================================================
 * 知识库 AI 服务（智味 2026-08-21 · P1 AI 增强）
 * - evaluate：AI 知识评估（价值/完整度/分类建议）→ 草案人工确认
 * - reviewAssist：AI 评审助手（复核/审定要点+风险+建议）
 * - suggestTags：AI 自动标签建议
 * 铁律：AI 只出草案、人工确认才上线；提示词走 PromptService（可编辑）
 * ============================================================ */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PromptService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class KbAiService`（平台级治本）。 */
if (class_exists('KbAiService', false)) { return; }


final class KbAiService
{
    /** 取知识条目 */
    private static function entry(int $id): ?array
    {
        try {
            $st = Database::pdo()->prepare("SELECT * FROM generic_records WHERE id=? AND entity='kb_entry'");
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) { return null; }
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $d['id'] = (int) $r['id'];
            return $d;
        } catch (Throwable $e) { return null; }
    }

    /** 取 LLM 模型 */
    private static function llm(): ?array
    {
        try {
            $pdo = Database::pdo();
            return $pdo->query("SELECT * FROM model_pool WHERE mtype='llm' AND enabled=1 ORDER BY (last_ok IS NULL OR last_ok=1) DESC, id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** 调用 LLM */
    private static function ask(string $system, string $user): ?string
    {
        try {
            @set_time_limit(90);
            $m = self::llm();
            if (!$m) { return null; }
            $url = rtrim((string) $m['base_url'], '/') . '/chat/completions';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => $m['model'],
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                    'temperature' => 0.3, 'max_tokens' => 800,
                ], JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) $m['api_key']],
                CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $resp = curl_exec($ch);
            $j = json_decode((string) $resp, true);
            return (string) ($j['choices'][0]['message']['content'] ?? '');
        } catch (Throwable $e) { return null; }
    }

    /** AI 知识评估（草案）：价值分/完整度/分类建议/改进建议 */
    public static function evaluate(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_evaluate',
            '你是食品研发知识库管理员。根据知识条目输出 JSON：{"value_score":"价值分0-100","completeness":"完整度0-100","category":"建议分类","summary":"一句话价值概述60字","suggest":"改进建议60字"}。只输出 JSON。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
分类：" . ($e['category_name'] ?? '')
            . "
标签：" . ($e['tags'] ?? '') . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 800) . "
请评估该知识条目。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'value_score' => (int) ($j['value_score'] ?? 0),
            'completeness' => (int) ($j['completeness'] ?? 0),
            'category' => (string) ($j['category'] ?? ''),
            'summary' => (string) ($j['summary'] ?? ''),
            'suggest' => (string) ($j['suggest'] ?? ''),
            'draft' => true, 'raw' => $raw];
    }

    /** AI 评审助手（复核/审定草案） */
    public static function reviewAssist(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_review_assist',
            '你是食品研发知识库审核专家。根据知识条目输出 JSON：{"summary":"内容要点60字","risks":["风险1"],"suggest":"审核建议60字","action":"通过/需修改"}。只输出 JSON。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
当前审核状态：" . ($e['audit_status'] ?? '')
            . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 800) . "
请给出审核意见草案。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'summary' => (string) ($j['summary'] ?? ''),
            'risks' => (array) ($j['risks'] ?? []),
            'suggest' => (string) ($j['suggest'] ?? ''),
            'action' => (string) ($j['action'] ?? '需修改'),
            'draft' => true, 'raw' => $raw];
    }

    /** 🤖 AI 模板生成（模板设计器超越 2026-08-21：一句话需求 → 模板名称+章节结构+正文草案；AI 输出 JSON 或 Markdown 双解析） */
    public static function generateTemplate(string $demand, string $category = ''): array
    {
        $sys = (string) PromptService::get(Database::pdo(), 'tpl_generate',
            '你是研发文档模板设计专家。根据用户需求生成一个研发文档模板。用 Markdown 输出：第一行是模板名称（# 模板名称），然后按章节输出，每个章节用 ## 章节标题 开头（章节 5-9 个，如 ## 一、项目基本信息），章节内用 - 列表、表格（| 列 | 内容 |）、【填写说明】占位。正文要完整可直接填报。只输出 Markdown 内容，不要解释。');
        $user = '需求：' . $demand . ($category !== '' ? ' 文档分类：' . $category : '') . ' 请生成模板。';
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        // 解析：先剥代码块包裹 → json_decode → 提取 JSON → 最后 Markdown 兜底
        $clean = trim((string) $raw);
        $clean = preg_replace('/^\s*```(json)?\s*/mi', '', $clean);
        $clean = preg_replace('/\s*```\s*$/m', '', $clean);
        $j = json_decode($clean, true);
        if (!is_array($j)) {
            // 括号匹配提取最外层 JSON（忽略字符串内的 {}）
            $depth = 0; $inStr = false; $jsonSeg = '';
            $len2 = strlen($clean);
            for ($i2 = 0; $i2 < $len2; $i2++) {
                $c2 = $clean[$i2];
                if ($c2 === '"' && ($i2 === 0 || $clean[$i2-1] !== '\\')) { $inStr = !$inStr; $jsonSeg .= $c2; continue; }
                if (!$inStr && $c2 === '{') { $depth++; $jsonSeg .= $c2; continue; }
                if (!$inStr && $c2 === '}') { $depth--; $jsonSeg .= $c2; if ($depth === 0) { break; } continue; }
                if ($depth > 0) { $jsonSeg .= $c2; }
            }
            if ($jsonSeg !== '') {
                $j = json_decode($jsonSeg, true);
                if (!is_array($j)) { $j = self::decodeLooseJson($jsonSeg); }
            }
        }
        if (is_array($j) && !empty($j['name'])) {
            return ['ok' => true,
                'name' => (string) ($j['name'] ?? ''),
                'summary' => (string) ($j['summary'] ?? ''),
                'structure' => (array) ($j['structure'] ?? []),
                'content' => (string) ($j['content'] ?? ''),
                'draft' => true, 'raw' => $raw];
        }
        // Markdown 兜底
        $chaps = []; $n = 1;
        if (preg_match_all('/^#{2,3}\s+(.+)$/m', $clean, $mm)) {
            foreach ($mm[1] as $tt) { $chaps[] = ['num' => (string) $n, 'title' => mb_substr(trim($tt), 0, 24), 'tag' => '必填', 'desc' => '']; $n++; }
        }
        if (!$chaps) { $chaps[] = ['num' => '1', 'title' => mb_substr($demand, 0, 24), 'tag' => '必填', 'desc' => '']; }
        $html = $clean;
        $html = preg_replace('/^##\s+(.+)$/m', '<h2>$1</h2>', $html);
        $html = preg_replace('/^###\s+(.+)$/m', '<h3>$1</h3>', $html);
        $html = preg_replace('/^[-*]\s+(.+)$/m', '<li>$1</li>', $html);
        $html = nl2br(trim($html));
        $name = $demand;
        return ['ok' => true, 'name' => $name, 'summary' => '', 'structure' => $chaps, 'content' => $html, 'draft' => true, 'raw' => $raw];    }
    /** 🤖 AI 复杂表格生成（复杂表格超越 2026-08-25：一句话需求 → HTML 表格含合并单元格/列宽/嵌套） */
    public static function generateTable(string $demand): array
    {
        $sys = (string) PromptService::get(Database::pdo(), 'table_generate',
            '你是研发文档表格设计专家。根据用户需求生成一个复杂 HTML 表格。要求：
1. 只输出一个 <table> 的 HTML 代码，不要 Markdown 表格、不要解释、不要代码块包裹，直接以 <table 开头。
2. 按需求使用：合并单元格（colspan/rowspan）、列宽（<colgroup><col style="width:xx%">）、单元格内换行（<br>）、表头（<th>）、单元格内嵌套列表（<ul><li>）。
3. 表格样式：<table style="border-collapse:collapse;width:100%">，单元格 style="border:1px solid #ddd;padding:6px 8px"。
4. 内容填入合理的示例数据；需要填报的空白处用【填写说明】占位。');
        $user = '需求：' . $demand . ' 请生成 HTML 表格。';
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $html = '';
        if (preg_match('/<table[\s\S]*?<\/table>/i', (string) $raw, $m)) { $html = trim($m[0]); }
        else { $html = trim((string) $raw); }
        return ['ok' => true, 'html' => $html, 'draft' => true, 'raw' => $raw];
    }

    private static function decodeLooseJson(string $s): ?array
    {
        /* 压平所有换行与行首缩进 → 格式化 JSON 变单行（合法），值内换行也合并（content HTML 显示不受影响） */
        $flat = preg_replace('/\n\s*/', '', $s);
        $j = json_decode($flat, true);
        if (!is_array($j)) {
            /* 兜底：值内已是 \n 字面量的情况 */
            $j = json_decode($s, true);
        }
        return is_array($j) ? $j : null;
    }

    /** AI 综合总结源业务（老路 2026-08-21：结题后 AI 根据文案/评论/评审/附件文档总结后才转知识库）
     *  输入源记录 + 评论 + 评审意见 + 附件 → LLM 生成结构化知识内容草案（markdown）
     *  返回 ['ok'=>true,'summary'=>'AI 总结草案','key_points'=>[], 'suggest_tags'=>''] */
    public static function summarizeSource(string $biz, int $sid): array
    {
        $pdo = Database::pdo();
        $entity = $biz === 'clue' ? 'clue' : 'plm_project';
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity=?");
        $st->execute([$sid, $entity]);
        $src = json_decode((string) $st->fetchColumn(), true) ?: [];
        if (!$src) { return ['ok' => false, 'error' => '源记录不存在']; }
        // 1) 主体文案
        if ($biz === 'clue') {
            $body = "线索：「" . (string) ($src['title'] ?? '') . "」
来源：" . (string) ($src['source'] ?? '') . "
类型：" . (string) ($src['type'] ?? '')
                . "
优先级：" . (string) ($src['priority'] ?? '') . "
描述：" . (string) ($src['description'] ?? '')
                . "
预期目标：" . (string) ($src['expect_goal'] ?? '') . "
预算估算：" . (string) ($src['budget_est'] ?? '')
                . "
负责人：" . (string) ($src['owner_name'] ?? '') . "
部门：" . (string) ($src['dept_name'] ?? '')
                . "
标签：" . (string) ($src['tags'] ?? '') . "
备注：" . (string) ($src['remark'] ?? '');
        } else {
            $body = "项目：「" . (string) ($src['name'] ?? '') . "」
类型：" . (string) ($src['type'] ?? '') . "
阶段：" . (string) ($src['phase'] ?? '')
                . "
优先级：" . (string) ($src['priority'] ?? '') . "
预算：" . (string) ($src['budget'] ?? '') . "
目标：" . (string) ($src['goal'] ?? '')
                . "
负责人：" . (string) ($src['manager'] ?? '') . "
部门：" . (string) ($src['department'] ?? '') . "
备注：" . (string) ($src['remark'] ?? '');
        }
        // 2) 评论/变更（clue_comment 通用表）
        $comments = [];
        try {
            $cs = $pdo->prepare("SELECT content, created_name, created_at FROM clue_comment WHERE clue_id=? ORDER BY id");
            $cs->execute([$sid]);
            foreach ($cs->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $comments[] = (string) ($c['created_name'] ?? '') . '：' . (string) ($c['content'] ?? '');
            }
        } catch (Throwable $e) {}
        // 3) 项目变更
        $changes = [];
        if ($biz === 'plm_project') {
            try {
                $cc = $pdo->prepare("SELECT title, content, status FROM project_changes WHERE project_id=? AND deleted_at IS NULL");
                $cc->execute([$sid]);
                foreach ($cc->fetchAll(PDO::FETCH_ASSOC) as $c) {
                    $changes[] = (string) ($c['title'] ?? '') . '(' . (string) ($c['status'] ?? '') . ')：' . (string) ($c['content'] ?? '');
                }
            } catch (Throwable $e) {}
        }
        // 4) 评审意见（flow_logs → flow_instances.biz_id）
        $reviews = [];
        try {
            $fi = $pdo->prepare("SELECT id FROM flow_instances WHERE biz_type=? AND biz_id=? AND status IN ('approved','finished','rejected') ORDER BY id DESC LIMIT 1");
            $fi->execute([$biz === 'clue' ? 'form:clue-form' : 'form:proj-form', $sid]);
            $iid = (int) $fi->fetchColumn();
            if ($iid > 0) {
                $fl = $pdo->prepare("SELECT action, comment, actor FROM flow_logs WHERE instance_id=? AND comment != '' ORDER BY id");
                $fl->execute([$iid]);
                foreach ($fl->fetchAll(PDO::FETCH_ASSOC) as $l) {
                    $reviews[] = ($l['action'] === 'approve' ? '通过：' : '驳回/意见：') . (string) ($l['comment'] ?? '') . '（' . (string) ($l['actor'] ?? '') . '）';
                }
            }
        } catch (Throwable $e) {}
        // 5) 附件文档（kb_attachment，biz 扩展）
        $atts = [];
        try {
            $as = $pdo->prepare("SELECT file_name FROM kb_attachment WHERE biz=? AND ref_id=? AND deleted_at IS NULL");
            $as->execute([$biz, $sid]);
            foreach ($as->fetchAll(PDO::FETCH_ASSOC) as $a) { $atts[] = (string) ($a['file_name'] ?? ''); }
        } catch (Throwable $e) {}
        // 组装给 LLM
        $sys = (string) PromptService::get(Database::pdo(), 'kb_summarize_source',
            '你是食品研发知识库资深编辑。根据业务对象的【主体文案】【评论与变更】【评审意见】【附件文档】四类素材，综合提炼成结构化知识条目内容。'
            . '输出 Markdown 格式：## 概述（一段话总结该业务的核心价值/背景/结论）→ ## 要点（- 列表列出关键信息：技术要点/经验/问题/决策等，3-8 条）→ ## 评审与反馈（若有：归纳各方意见与结论）→ ## 附件（若有：列出文档名）。'
            . '语言精炼专业，保留具体数字/参数/结论，不编造素材中没有的信息。只输出 Markdown 内容。');
        $user = "【主体文案】
" . $body
            . "

【评论与变更】
" . ($comments ? implode("
", array_map(fn($c) => '- ' . $c, $comments)) : '（无）')
            . "

【评审意见】
" . ($reviews ? implode("
", array_map(fn($c) => '- ' . $c, $reviews)) : '（无）')
            . "

【附件文档】
" . ($atts ? implode("
", array_map(fn($a) => '- ' . $a, $atts)) : '（无）')
            . "

请综合以上素材，总结为结构化知识条目内容（Markdown）。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        return ['ok' => true, 'summary' => trim((string) $raw), 'raw' => $raw, 'source_body' => $body];
    }

    /** AI 自动标签建议（草案） */
    public static function suggestTags(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_suggest_tags',
            '你是食品研发知识库标签专家。根据知识标题与正文，输出 3-5 个中文标签（逗号分隔），覆盖主题/场景/类型。只输出标签，不要解释。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 600) . "
请给出标签建议。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用']; }
        return ['ok' => true, 'tags' => trim((string) $raw), 'draft' => true, 'raw' => $raw];
    }
}
