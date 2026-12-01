<?php
/* ---------------- 健康巡检（web 红绿灯） ---------------- */
if ($path === '/api/health' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    require_once __DIR__ . '/../core/EnginePeer.php';
    $checks = [];
    $probe = function (string $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_NOBODY => true]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code > 0 && $code < 500;
    };
    /* 本进程端口 */
    foreach ([['PHP-FPM (:9000)', 9000], ['鲜锋 HTTP (:8080)', 8080], ['鲜锋 HTTPS (:8443)', 8443]] as [$name, $port]) {
        $sock = @fsockopen('127.0.0.1', (int) $port, $errno, $errstr, 1.5);
        $checks[] = ['name' => $name, 'ok' => (bool) $sock, 'type' => 'port'];
        if ($sock) { fclose($sock); }
    }
    /* 互访端口：10.2.16.0/24 + HTTP:8080（EnginePeer 统一解析） */
    foreach (['zhiwei' => '智味', 'ceyuan' => '策元', 'zhushi' => '铸实'] as $key => $label) {
        $base = EnginePeer::base($key);
        $checks[] = [
            'name' => $label . ' HTTP (' . ($base !== '' ? $base : '未配置') . ')',
            'ok'   => $base !== '' && $probe($base . '/login'),
            'type' => 'peer',
        ];
    }
    $checks[] = ['name' => '智味 API /status', 'ok' => $probe(EnginePeer::url('zhiwei', '/api/v1/status')), 'type' => 'api'];
    $checks[] = ['name' => '鲜锋 HTTPS 登录页', 'ok' => $probe('https://127.0.0.1:8443/login'), 'type' => 'api'];
    $fail = count(array_filter($checks, fn ($c) => !$c['ok']));
    json_out(['ok' => $fail === 0, 'fail' => $fail, 'checks' => $checks]);
}
