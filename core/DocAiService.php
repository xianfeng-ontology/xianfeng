<?php
/* ============================================================
 * 文档库 AI 服务（智味 2026-08-21 · P1 AI 增强）
 * - summarize：AI 文档摘要（正文 → 摘要草案）
 * - reviewAssist：AI 评审助手（复核/审定要点+风险+建议）
 * 铁律：AI 只出草案、人工确认；提示词走 PromptService
 * ============================================================ */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PromptService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class DocAiService`（平台级治本）。 */
if (class_exists('DocAiService', false)) { return; }


final class DocAiService
{
    private static function doc(int $id): ?array
    {
        try {
            $st = Database::pdo()->prepare("SELECT * FROM generic_records WHERE id=? AND entity='doc_entry'");
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) { return null; }
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $d['id'] = (int) $r['id'];
            return $d;
        } catch (Throwable $e) { return null; }
    }

    private static function llm(): ?array
    {
        try {
            return Database::pdo()->query("SELECT * FROM model_pool WHERE mtype='llm' AND enabled=1 ORDER BY (last_ok IS NULL OR last_ok=1) DESC, id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { return null; }
    }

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

    /** AI 文档摘要（草案） */
    public static function summarize(int $id): array
    {
        $d = self::doc($id);
        if (!$d) { return ['ok' => false, 'error' => '文档不存在']; }
        $plain = trim(preg_replace('/\s+/', ' ', (string) strip_tags((string) ($d['content'] ?? ''))));
        $sys = (string) PromptService::get(Database::pdo(), 'doc_summarize',
            '你是研发文档资深编辑。根据文档内容输出 JSON：{"summary":"60字以内摘要","keywords":["关键词1","关键词2","关键词3"],"points":["要点1","要点2"]}。只输出 JSON。');
        $user = "标题：" . ($d['title'] ?? '') . "\n分类：" . ($d['category_name'] ?? '') . "\n正文：" . mb_substr($plain, 0, 1200) . "\n请生成摘要草案。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'summary' => (string) ($j['summary'] ?? ''),
            'keywords' => (array) ($j['keywords'] ?? []),
            'points' => (array) ($j['points'] ?? []),
            'draft' => true, 'raw' => $raw];
    }

    /** AI 评审助手（复核/审定草案） */
    public static function reviewAssist(int $id): array
    {
        $d = self::doc($id);
        if (!$d) { return ['ok' => false, 'error' => '文档不存在']; }
        $plain = trim(preg_replace('/\s+/', ' ', (string) strip_tags((string) ($d['content'] ?? ''))));
        $sys = (string) PromptService::get(Database::pdo(), 'doc_review_assist',
            '你是研发文档审核专家。根据文档输出 JSON：{"summary":"内容要点60字","risks":["风险1"],"suggest":"审核建议60字","action":"通过/需修改"}。只输出 JSON。');
        $user = "标题：" . ($d['title'] ?? '') . "\n分类：" . ($d['category_name'] ?? '') . "\n正文：" . mb_substr($plain, 0, 1200) . "\n请给出审核意见草案。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'summary' => (string) ($j['summary'] ?? ''),
            'risks' => (array) ($j['risks'] ?? []),
            'suggest' => (string) ($j['suggest'] ?? ''),
            'action' => (string) ($j['action'] ?? '需修改'),
            'draft' => true, 'raw' => $raw];
    }
}
