<?php
/**
 * 鲜锋 · DocFetcher（文档源抓取器：给 URL → 自动抓接口文档 → 转契约输入）
 * 支持：
 *   · OpenAPI 3.x JSON 直链（api.sap.com /file 下载端点等）
 *   · Swagger 2.0 JSON
 *   · 带 Basic 登录 / Cookie 会话的站点（JS 壳站点需此能力）
 *   · HTML 页面 → 尝试定位内嵌 spec 或提示（JS 壳）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class DocFetcher`（平台级治本）。 */
if (class_exists('DocFetcher', false)) { return; }


class DocFetcher
{
    /** 抓取文档 → 文档文本（喂给对接大脑 parse） */
    public static function fetch(string $url, array $auth = []): array
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['ok' => false, 'error' => 'URL 必须以 http(s):// 开头'];
        }
        $body = self::httpGet($url, $auth);
        if ($body === null) {
            return ['ok' => false, 'error' => '抓取失败（网络不可达或鉴权失败）'];
        }
        $body = mb_substr($body, 0, 4000000); // 上限 4MB
        // 1) JSON：OpenAPI 3 / Swagger 2
        $j = json_decode($body, true);
        if (is_array($j)) {
            if (!empty($j['paths']) || !empty($j['swagger'])) {
                $text = self::openapiToText($j);
                return ['ok' => true, 'doc_type' => !empty($j['swagger']) ? 'swagger2' : 'openapi3',
                    'title' => $j['info']['title'] ?? '', 'doc_text' => $text, 'raw' => $body];
            }
            return ['ok' => false, 'error' => 'JSON 已获取但不是 OpenAPI/Swagger 结构（无 paths/swagger 键）'];
        }
        // 2) HTML：尝试找 OpenAPI 引用或 JS 壳提示
        if (stripos($body, '<html') !== false || stripos($body, '<!DOCTYPE') !== false) {
            // 找 spec json 引用
            if (preg_match('#["\']([^"\']+\.(?:openapi|swagger|json)[^"\']*)["\']#i', $body, $m)) {
                $specUrl = self::resolve($url, trim($m[1], '"\''));
                $body2 = self::httpGet($specUrl, $auth);
                if ($body2 !== null) {
                    $j2 = json_decode($body2, true);
                    if (is_array($j2) && !empty($j2['paths'])) {
                        return ['ok' => true, 'doc_type' => 'openapi3', 'title' => $j2['info']['title'] ?? '',
                            'doc_text' => self::openapiToText($j2), 'raw' => $body2];
                    }
                }
            }
            // JS 壳（SAP API Hub / help.sap.com 常见）：提取正文里的接口线索
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags($body)));
            if (mb_strlen($text) < 200) {
                return ['ok' => false, 'error' => '页面是 JS 渲染壳（无正文）。请提供 OpenAPI JSON 直链（如 api.sap.com 的 /file 下载端点），或粘贴文档文本。'];
            }
            return ['ok' => true, 'doc_type' => 'html', 'title' => '', 'doc_text' => mb_substr($text, 0, 12000), 'raw' => $body];
        }
        // 3) 其他文本
        $text = trim(preg_replace('/\s+/u', ' ', $body));
        return ['ok' => true, 'doc_type' => 'text', 'title' => '', 'doc_text' => mb_substr($text, 0, 12000), 'raw' => $body];
    }

    /** HTTP GET（支持 Basic / 自定义 header / cookie 会话） */
    private static function httpGet(string $url, array $auth = []): ?string
    {
        $ch = curl_init($url);
        $headers = ['Accept: application/json, text/plain, */*', 'User-Agent: XianFeng-IntegrationBrain/1.0'];
        if (!empty($auth['basic_user']) && !empty($auth['basic_pass'])) {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $auth['basic_user'] . ':' . $auth['basic_pass']);
        }
        if (!empty($auth['cookie'])) {
            $headers[] = 'Cookie: ' . $auth['cookie'];
        }
        if (!empty($auth['bearer'])) {
            $headers[] = 'Authorization: Bearer ' . $auth['bearer'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 35,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $errno !== 0 || $code >= 400) {
            return null;
        }
        return (string) $body;
    }

    /** OpenAPI 3 / Swagger 2 → 文档文本（契约引擎输入） */
    public static function openapiToText(array $spec): string
    {
        $out = [];
        $info = $spec['info'] ?? [];
        if (!empty($info['title'])) {
            $out[] = 'API 名称：' . $info['title'] . '（' . ($info['version'] ?? '') . '）';
        }
        if (!empty($info['description'])) {
            $out[] = '说明：' . trim(preg_replace('/\s+/u', ' ', $info['description']));
        }
        // 鉴权
        $sec = $spec['components']['securitySchemes'] ?? ($spec['securityDefinitions'] ?? []);
        foreach ($sec as $k => $s) {
            $out[] = '鉴权方式：' . $k . '（' . ($s['type'] ?? '') . '）' . ($s['flows']['clientCredentials']['tokenUrl'] ?? '');
        }
        // 实体（schemas）
        $schemas = $spec['components']['schemas'] ?? [];
        if (!$schemas) {
            // swagger 2：definitions
            $schemas = $spec['definitions'] ?? [];
        }
        $out[] = '';
        $out[] = '数据实体与字段：';
        foreach (array_slice($schemas, 0, 12, true) as $name => $sch) {
            $props = $sch['properties'] ?? [];
            if (!$props) {
                continue;
            }
            $out[] = $name . '：';
            $i = 0;
            foreach ($props as $fname => $fp) {
                if ($i >= 10) {
                    $out[] = '  …（更多字段）';
                    break;
                }
                $type = $fp['type'] ?? ($fp['$ref'] ? 'ref' : '');
                $desc = trim(preg_replace('/\s+/u', ' ', (string) ($fp['description'] ?? '')));
                $out[] = '  - ' . $fname . '（' . $type . '）' . ($desc !== '' ? ' ' . $desc : '');
                $i++;
            }
        }
        // 接口（paths）
        $out[] = '';
        $out[] = '接口清单：';
        foreach (array_slice($spec['paths'] ?? [], 0, 15, true) as $path => $ops) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $m) {
                if (empty($ops[$m])) {
                    continue;
                }
                $op = $ops[$m];
                $sum = trim(preg_replace('/\s+/u', ' ', (string) ($op['summary'] ?? $op['description'] ?? '')));
                $out[] = strtoupper($m) . ' ' . $path . '  ' . $sum;
                foreach (array_slice($op['parameters'] ?? [], 0, 6) as $p) {
                    $out[] = '    参数 ' . ($p['name'] ?? '') . '（' . ($p['in'] ?? '') . '）' . (isset($p['required']) && $p['required'] ? '必填' : '可选');
                }
                // 响应 schema 引用 → 实体名
                $resp = $op['responses']['200']['content']['application/json']['schema'] ?? [];
                $ref = $resp['$ref'] ?? ($resp['items']['$ref'] ?? '');
                if ($ref !== '') {
                    $out[] = '    返回实体：' . basename((string) $ref);
                }
            }
        }
        return implode("\n", $out);
    }

    private static function resolve(string $base, string $rel): string
    {
        if (preg_match('#^https?://#i', $rel)) {
            return $rel;
        }
        $p = parse_url($base);
        return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') . (str_starts_with($rel, '/') ? '' : rtrim(dirname($p['path'] ?? '/'), '/') . '/') . $rel;
    }
}
