<?php
/**
 * deploy_from_gitea.php —— 从 Gitea 拉取指定 ref 部署到本引擎目录（2026-12-08）
 * ────────────────────────────────────────────────────────────────────────
 * 为什么有这个文件：五引擎代码同步规程里写了它，但磁盘上从未存在（文档承诺落空）。
 * 本实现补齐该缺口，并把「拉取即同步 PG + 冒烟」串成一条命令。
 *
 * 流程（严格顺序）：
 *   ① 下载归档（Gitea API，免装 git）
 *   ② 解压到临时目录
 *   ③ 生成计划：逐文件比 hash，只列出会变的（dry-run 默认只到这步）
 *   ④ 备份将被覆盖/新增的文件到 backup/deploy-<时间戳>/
 *   ⑤ 应用（覆盖 + 新增，**不删除**库里没有的文件）
 *   ⑥ php -l 校验所有变更的 .php
 *   ⑦ after_pull.php（SQLite 结构 → PG 同步 + 双库对账）
 *   ⑧ 冒烟：本机 /login 必须 200
 *   任何一步失败 ⇒ 自动回滚到备份态
 *
 * 用法：
 *   php shell/deploy_from_gitea.php --ref=main                       # 看计划（不写盘）
 *   php shell/deploy_from_gitea.php --ref=main --apply               # 执行
 *   php shell/deploy_from_gitea.php --ref=feature/x --apply \
 *        --pg-user=cyadmin --pg-pass=*** --pg-db=ceyuan              # 带 PG 同步
 *   凭据：--token=… 或环境变量 GITEA_TOKEN；也可 --user/--pass（或 GITEA_USER/GITEA_PASS）
 *
 * 退出码：0 成功；1 失败（已回滚）；2 参数/环境问题
 */
declare(strict_types=1);

$webroot = str_replace('\\', '/', dirname(__DIR__));
$engine  = basename($webroot);

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$ref    = (string) ($opts['ref'] ?? 'main');
$apply  = isset($opts['apply']);
$api    = rtrim((string) ($opts['api'] ?? 'http://10.2.64.60:3000'), '/');
$owner  = (string) ($opts['owner'] ?? 'xianfeng-dev');
$repo   = (string) ($opts['repo'] ?? $engine);
$token  = $opts['token'] ?? getenv('GITEA_TOKEN');
$user   = $opts['user'] ?? getenv('GITEA_USER');
$pass   = $opts['pass'] ?? getenv('GITEA_PASS');
$smokeUrl = (string) ($opts['smoke'] ?? default_smoke($engine));
$skipSchema = isset($opts['skip-schema']);

/* 仓库里存在、但**绝不能**覆盖到运行目录的路径 */
const EXCLUDE = [
    'data/', 'backup/', 'logs/', 'tmp/', '.git/', 'vendor/', 'node_modules/',
];
const EXCLUDE_FILE = [
    'config/cross-sso.ini', 'config/database.ini', 'cross-sso.ini',
];

function default_smoke(string $engine): string
{
    $ports = ['xianfeng' => 8080, 'zhiwei' => 8082, 'ceyuan' => 8083, 'zhushi' => 8084];
    return 'http://127.0.0.1:' . ($ports[$engine] ?? 8080) . '/login';
}

function auth_header(?string $token, ?string $user, ?string $pass): array
{
    if ($token) { return ['Authorization: Bearer ' . $token]; }
    if ($user !== null && $pass !== null) {
        return ['Authorization: Basic ' . base64_encode($user . ':' . $pass)];
    }
    return [];
}

function http_get(string $url, array $headers, string $dest): bool
{
    $ch = curl_init($url);
    $fp = fopen($dest, 'wb');
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    fclose($fp);
    return $ok !== false && $code === 200;
}

/** 归一化哈希：剥 BOM、行尾统一为 LF 后再算
 *  否则仓库(LF) 与本地(CRLF) 会被误判为“内容不同”，导致无意义重写（2026-12-08 实测 24 个）。 */
function norm_hash(string $file): string
{
    $s = (string) file_get_contents($file);
    if (strncmp($s, "\xEF\xBB\xBF", 3) === 0) { $s = substr($s, 3); }
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return sha1($s);
}

function excluded(string $rel): bool
{
    foreach (EXCLUDE as $p) { if (strpos($rel, $p) === 0) { return true; } }
    foreach (EXCLUDE_FILE as $p) { if ($rel === $p) { return true; } }
    $base = basename($rel);
    if (preg_match('/\.(db|db-wal|db-shm|log)$/i', $base)) { return true; }
    return false;
}

function rm_tree(string $dir): void
{
    if (!is_dir($dir)) { return; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($dir);
}

echo "══ deploy_from_gitea ══\n";
echo "引擎     : {$engine}\n目录     : {$webroot}\n";
echo "来源     : {$api}/{$owner}/{$repo} @ {$ref}\n";
echo "模式     : " . ($apply ? 'APPLY' : 'dry-run（不写盘）') . "\n";
echo "冒烟     : {$smokeUrl}\n\n";

/* ① 下载 */
$tmpRoot = sys_get_temp_dir() . '/deploy-' . $engine . '-' . getmypid();
@mkdir($tmpRoot, 0777, true);
$zip = $tmpRoot . '/src.zip';
$url = "{$api}/api/v1/repos/{$owner}/{$repo}/archive/{$ref}.zip";
echo "[1/8] 下载归档 …\n";
if (!http_get($url, auth_header($token ?: null, $user ?: null, $pass ?: null), $zip)) {
    echo "  ❌ 下载失败（凭据或 ref 不对）: {$url}\n";
    rm_tree($tmpRoot); exit(2);
}
echo "  ✔ " . number_format(filesize($zip) / 1024, 1) . " KB\n";

/* ② 解压 */
echo "[2/8] 解压 …\n";
@mkdir($tmpRoot . '/x', 0777, true);
$extracted = false;
if (class_exists('ZipArchive')) {
    $zipObj = new ZipArchive();
    if ($zipObj->open($zip) === true) { $zipObj->extractTo($tmpRoot . '/x'); $zipObj->close(); $extracted = true; }
    else { echo "  ⚠ ZipArchive 无法打开归档，回退 tar\n"; }
} else {
    /* 实测：鲜锋服务器 PHP 无 zip 扩展 ⇒ 必须回退，否则整条部署链跑不动 */
    echo "  ⚠ 本机 PHP 无 zip 扩展，回退 tar\n";
}
if (!$extracted) {
    $tout = []; $tcode = 0;
    exec('tar -xf ' . escapeshellarg($zip) . ' -C ' . escapeshellarg($tmpRoot . '/x') . ' 2>&1', $tout, $tcode);
    if ($tcode !== 0) {
        echo "  ❌ tar 解压失败: " . implode(' ', array_slice($tout, 0, 3)) . "\n";
        rm_tree($tmpRoot); exit(2);
    }
    echo "  ✔ 已用 tar 解压\n";
}
$roots = glob($tmpRoot . '/x/*', GLOB_ONLYDIR);
if (!$roots) { echo "  ❌ 解压后无目录\n"; rm_tree($tmpRoot); exit(2); }
$srcRoot = str_replace('\\', '/', $roots[0]);
echo "  ✔ 源根目录: " . basename($srcRoot) . "\n";

/* ③ 计划 */
echo "[3/8] 生成计划 …\n";
$plan = [];   // rel => ['op'=>'add|update', 'src'=>abs, 'hash'=>sha1]
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot, FilesystemIterator::SKIP_DOTS));
$total = 0; $changed = 0;
foreach ($it as $f) {
    if (!$f->isFile()) { continue; }
    $total++;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($srcRoot) + 1));
    if (excluded($rel)) { continue; }
    $dst = $webroot . '/' . $rel;
    $srcHash = norm_hash($f->getPathname());
    if (!is_file($dst)) {
        $plan[$rel] = ['op' => 'add', 'src' => $f->getPathname(), 'hash' => $srcHash];
    } elseif (norm_hash($dst) !== $srcHash) {
        $plan[$rel] = ['op' => 'update', 'src' => $f->getPathname(), 'hash' => $srcHash];
    }
}
$changed = count($plan);
$adds = count(array_filter($plan, fn($p) => $p['op'] === 'add'));
echo "  源文件 {$total} 个；需变更 {$changed} 个（新增 {$adds} / 覆盖 " . ($changed - $adds) . "）\n";
foreach (array_slice($plan, 0, 25, true) as $rel => $p) {
    echo "    {$p['op']}\t{$rel}\n";
}
if ($changed > 25) { echo "    … 其余 " . ($changed - 25) . " 个\n"; }
if ($changed === 0) { echo "\n✅ 与源一致，无需部署。\n"; rm_tree($tmpRoot); exit(0); }

if (!$apply) {
    echo "\n未写盘（dry-run）。确认后加 --apply 执行。\n";
    rm_tree($tmpRoot);
    exit(0);
}

/* 🔒 覆盖护栏（2026-12-09 事故后新增）：
   本工具把仓库当权威源，会用仓库版本替换本地。若目标目录是【开发目录】，
   本地未入仓的改动会被静默覆盖（实测回退过 7 个含当日新工作的文件）。
   故有 update 时必须显式 --allow-overwrite。 */
$updates = array_filter($plan, fn($p) => $p['op'] === 'update');
if ($updates && !isset($opts['allow-overwrite'])) {
    echo "\n⛔ 计划含 " . count($updates) . " 个【覆盖】操作，未加 --allow-overwrite，已中止（未写盘）。\n";
    echo "   覆盖 = 用仓库版本替换本地内容；本地若有未入仓改动会丢失。\n";
    echo "   处理：① 先把本地改动入仓；或 ② 确认可丢后再加 --allow-overwrite。\n";
    foreach (array_slice(array_keys($updates), 0, 10) as $r) { echo "     - {$r}\n"; }
    if (count($updates) > 10) { echo "     … 其余 " . (count($updates) - 10) . " 个\n"; }
    rm_tree($tmpRoot);
    exit(2);
}

/* ④ 备份 */
$stamp = date('Ymd-His');
$bk = $webroot . '/../backup/deploy-' . $stamp . '-' . substr(sha1((string) microtime(true)), 0, 7);
$bk = str_replace('\\', '/', $bk);
@mkdir($bk . '/files', 0777, true);
echo "\n[4/8] 备份到 {$bk}\n";
foreach ($plan as $rel => $p) {
    if ($p['op'] === 'update') {
        $dst = $webroot . '/' . $rel;
        $to = $bk . '/files/' . $rel;
        @mkdir(dirname($to), 0777, true);
        copy($dst, $to);
    }
}
file_put_contents($bk . '/manifest.json', json_encode([
    'engine' => $engine, 'ref' => $ref, 'at' => date('c'),
    'plan' => array_map(fn($p) => ['op' => $p['op'], 'hash' => $p['hash']], $plan),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

/* ⑤ 应用 */
echo "[5/8] 应用 …\n";
$written = [];
try {
    foreach ($plan as $rel => $p) {
        $dst = $webroot . '/' . $rel;
        @mkdir(dirname($dst), 0777, true);
        if (!copy($p['src'], $dst)) { throw new RuntimeException('写入失败: ' . $rel); }
        $written[] = $rel;
    }
    echo "  ✔ 已写入 " . count($written) . " 个文件\n";
} catch (Throwable $e) {
    echo "  ❌ " . $e->getMessage() . "，开始回滚\n";
    rollback($bk, $webroot, $plan);
    rm_tree($tmpRoot);
    exit(1);
}

/* ⑥ 语法检查 */
echo "[6/8] php -l 语法检查 …\n";
$bad = [];
foreach ($written as $rel) {
    if (!preg_match('/\.php$/i', $rel)) { continue; }
    $out = []; $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($webroot . '/' . $rel) . ' 2>&1', $out, $code);
    if ($code !== 0) { $bad[$rel] = implode(' ', $out); }
}
if ($bad) {
    echo "  ❌ 语法错误 " . count($bad) . " 个\n";
    foreach ($bad as $rel => $msg) { echo "    {$rel}: " . substr($msg, 0, 100) . "\n"; }
    rollback($bk, $webroot, $plan);
    rm_tree($tmpRoot);
    exit(1);
}
echo "  ✔ 全部通过\n";

/* ⑦ 结构同步 + 对账 */
if (!$skipSchema && is_file($webroot . '/shell/after_pull.php')) {
    echo "[7/8] after_pull（结构同步 + 双库对账）…\n";
    $args = '';
    foreach (['pg-host', 'pg-port', 'pg-db', 'pg-user', 'pg-pass', 'sqlite'] as $k) {
        if (isset($opts[$k]) && $opts[$k] !== true) { $args .= ' --' . $k . '=' . escapeshellarg((string) $opts[$k]); }
    }
    $out = []; $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($webroot . '/shell/after_pull.php') . $args . ' --apply 2>&1', $out, $code);
    echo "  " . str_replace("\n", "\n  ", implode("\n", array_slice($out, -8))) . "\n";
    if ($code !== 0) {
        echo "  ❌ after_pull 未通过（退出码 {$code}），回滚代码\n";
        rollback($bk, $webroot, $plan);
        rm_tree($tmpRoot);
        exit(1);
    }
} else {
    echo "[7/8] 跳过结构同步（--skip-schema 或 after_pull.php 不存在）\n";
}

/* ⑧ 冒烟 */
echo "[8/8] 冒烟 {$smokeUrl} …\n";
$ok = false;
for ($i = 1; $i <= 3; $i++) {
    $ch = curl_init($smokeUrl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => false]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code >= 200 && $code < 400) { $ok = true; break; }
    sleep(2);
}
if (!$ok) {
    echo "  ❌ 冒烟未通过（HTTP {$code}），回滚\n";
    rollback($bk, $webroot, $plan);
    rm_tree($tmpRoot);
    exit(1);
}
echo "  ✔ HTTP {$code}\n";

rm_tree($tmpRoot);
echo "\n✅ 部署完成：{$changed} 个文件，备份 {$bk}\n";
exit(0);

/* ─────────────── 回滚 ─────────────── */
function rollback(string $bk, string $webroot, array $plan): void
{
    foreach ($plan as $rel => $p) {
        $dst = $webroot . '/' . $rel;
        if ($p['op'] === 'add') {
            @unlink($dst);
        } else {
            $from = $bk . '/files/' . $rel;
            if (is_file($from)) { @copy($from, $dst); }
        }
    }
    echo "  ↩ 已回滚到部署前状态（备份仍在 {$bk}）\n";
}
