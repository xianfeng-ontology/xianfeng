<?php
/**
 * 鲜锋 · 工作台 LLM 配置（对接大脑 AI 能力：读接口文档/语义映射）
 * env 可覆盖：XF_LLM_API_KEY / XF_LLM_BASE_URL / XF_LLM_MODEL
 */

$env = function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

return [
    'base_url' => $env('XF_LLM_BASE_URL', 'https://apihub.agnes-ai.com/v1/chat/completions'),
    'api_key'  => $env('XF_LLM_API_KEY', 'sk-F6vo9RMaEbpJkAcQJRSY0oMD6CX7fRdUHt4DVUkqDLzGz3no'),
    'model'    => $env('XF_LLM_MODEL', 'agnes-2.5-flash'),
    'timeout'  => (int) $env('XF_LLM_TIMEOUT', '60'),
];
