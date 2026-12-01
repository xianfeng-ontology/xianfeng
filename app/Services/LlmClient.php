<?php
/**
 * 鲜锋 · LlmClient（portal 对接大脑的 AI 能力）
 * 统一走智味 AI 网关 /api/v1/llm/chat（签名调用，可插拔：智味切真 LLM 后自动升级）
 * 2026-08-19 接入 Agnes AI：直接调 OpenAI 兼容接口
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LlmClient`（平台级治本）。 */
if (class_exists('LlmClient', false)) { return; }


class LlmClient
{
    private static function cfg(): array
    {
        $file = dirname(__DIR__, 2) . '/config/ai.php';
        return is_file($file) ? (require $file) : ['base_url' => 'https://apihub.agnes-ai.com/v1/chat/completions', 'api_key' => '', 'model' => 'agnes-2.5-flash', 'timeout' => 60];
    }

    /** 对话：返回文本；失败返回 null */
    public static function chat(array $messages, float $temperature = 0.3, int $maxTokens = 800): ?string
    {
        $c = self::cfg();
        $payload = [
            'model'     => $c['model'],
            'messages'  => array_slice($messages, 0, 12),
            'temperature' => $temperature,
            'max_tokens'  => $maxTokens,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $ch = curl_init($c['base_url']);
        $sigLines = [];
        foreach (EngineAuth::signHeaders('POST', '/api/v1/llm/chat', $body) as $hk => $hv) {
            $sigLines[] = $hk . ': ' . $hv;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => array_merge(
                ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $c['api_key']],
                $sigLines
            ),
            CURLOPT_TIMEOUT        => (int) $c['timeout'],
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $res = curl_exec($ch);
        if ($res === false || curl_errno($ch) !== 0) {
            return null;
        }
        $j = json_decode((string) $res, true);
        // 兼容两种响应格式：OpenAI 标准（choices）或智味包装（ok）
        $content = $j['choices'][0]['message']['content']
                  ?? ($j['data']['message']['content'] ?? null)
                  ?? null;
        return is_string($content) && trim($content) !== '' ? trim($content) : null;
    }

    /** AI 读接口文档 → 结构化契约（JSON 提取，失败降级 null） */
    public static function parseToJson(array $messages): ?array
    {
        $answer = self::chat($messages, 0.2, 1200);
        if ($answer === null) {
            return null;
        }
        // 提取 JSON（容忍 ```json 围栏与前后杂文本）
        if (preg_match('/```(?:json)?\s*(\{[\s\S]*?\})\s*```/i', $answer, $m)) {
            $answer = $m[1];
        } elseif (preg_match('/\{[\s\S]*\}/', $answer, $m)) {
            $answer = $m[0];
        }
        $j = json_decode($answer, true);
        return is_array($j) ? $j : null;
    }
}
