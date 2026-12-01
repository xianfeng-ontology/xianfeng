<?php
/**
 * ShortcutResolver 指令码解析器（平台基础能力 · 2026-08-10）
 * 指令码协议：《平台编码规则说明书》+《指令码直达架构设计》
 *   APP 级  BS01  → 打开 APP
 *   页签级  BP11  → 打开 APP 并激活页签
 *   单据级  RC01000001 → 打开表单并定位单据（页签指令码 + 6 位流水）
 * 解析不绕过权限（调用方自行做授权校验）；业务对象码（FRM-/SO-）返回 null 转交引擎
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ShortcutResolver`（平台级治本）。 */
if (class_exists('ShortcutResolver', false)) { return; }

class ShortcutResolver
{
    private static ?PDO $pdo = null;

    private static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = Database::pdo();
        }
        return self::$pdo;
    }

    /**
     * 解析指令码 → 直达目标
     * @return array|null ['level'=>'app'|'tab'|'doc', 'app_code'=>, 'app_name'=>, 'tab_no'=>, 'tab_name'=>, 'shortcut'=>, 'doc_code'=>, 'ftype'=>, 'url'=>, 'entity'=>]
     */
    public static function resolve(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '' || !preg_match('/^[A-Z][A-Z0-9]{3,}$/', $code)) {
            return null;
        }
        $pdo = self::pdo();
        // 1) 页签级优先（页签与 APP 共用命名空间；先查页签——更具体）
        $st = $pdo->prepare("SELECT t.tab_no, t.name tab_name, t.ftype, t.shortcut, t.url, t.entity, t.report_id, a.code app_code, a.name app_name
            FROM app_tabs t JOIN app_defs a ON a.id = t.app_id
            WHERE t.shortcut = ? AND t.enabled = 1 AND a.enabled = 1");
        $st->execute([substr($code, 0, 4)]);
        $tab = $st->fetch(PDO::FETCH_ASSOC);
        if ($tab) {
            $docCode = strlen($code) > 4 ? $code : '';
            return [
                'level' => $docCode !== '' ? 'doc' : 'tab',
                'app_code' => $tab['app_code'], 'app_name' => $tab['app_name'],
                'tab_no' => $tab['tab_no'], 'tab_name' => $tab['tab_name'],
                'shortcut' => $tab['shortcut'], 'ftype' => $tab['ftype'],
                'url' => (string) $tab['url'], 'entity' => (string) $tab['entity'],
                'report_id' => (int) $tab['report_id'], 'doc_code' => $docCode,
            ];
        }
        // 2) APP 级
        $st = $pdo->prepare("SELECT code, name, shortcut, url, engine, domain FROM app_defs WHERE shortcut = ? AND enabled = 1");
        $st->execute([$code]);
        $app = $st->fetch(PDO::FETCH_ASSOC);
        if ($app) {
            return [
                'level' => 'app', 'app_code' => $app['code'], 'app_name' => $app['name'],
                'shortcut' => $app['shortcut'], 'url' => (string) $app['url'],
                'engine' => (string) $app['engine'], 'domain' => (string) $app['domain'],
                'tab_no' => '', 'tab_name' => '', 'ftype' => '', 'entity' => '', 'report_id' => 0, 'doc_code' => '',
            ];
        }
        return null;
    }

    /**
     * 联想候选（命令框用）：指令码前缀精确 + 名称模糊，APP/页签合并，指令码命中优先
     * @return array [{shortcut,type,name,app_code,tab_no,icon}]
     */
    public static function suggest(string $q, int $limit = 8): array
    {
        $q = trim($q);
        if ($q === '') { return []; }
        $uq = strtoupper($q);
        $pdo = self::pdo();
        $out = [];
        try {
            // APP 级
            $st = $pdo->prepare("SELECT a.code app_code, a.name app_name, a.shortcut, a.icon, a.type
                FROM app_defs a WHERE a.enabled = 1 AND (a.shortcut LIKE ? OR a.code LIKE ? OR a.name LIKE ?)
                ORDER BY (a.shortcut LIKE ?) DESC, a.use_count DESC LIMIT " . (int) $limit);
            $like = '%' . $uq . '%';
            $st->execute([$like, $like, '%' . $q . '%', $uq . '%']);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = ['shortcut' => $r['shortcut'], 'type' => 'app', 'name' => $r['app_name'], 'app_code' => $r['app_code'], 'tab_no' => '', 'icon' => $r['icon']];
            }
            // 页签级
            $st = $pdo->prepare("SELECT t.shortcut, t.name tab_name, t.tab_no, a.code app_code, a.name app_name, a.icon
                FROM app_tabs t JOIN app_defs a ON a.id = t.app_id
                WHERE t.enabled = 1 AND a.enabled = 1 AND (t.shortcut LIKE ? OR t.name LIKE ?)
                ORDER BY (t.shortcut LIKE ?) DESC LIMIT " . (int) $limit);
            $st->execute([$like, '%' . $q . '%', $uq . '%']);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = ['shortcut' => $r['shortcut'], 'type' => 'tab', 'name' => $r['app_name'] . ' · ' . $r['tab_name'], 'app_code' => $r['app_code'], 'tab_no' => $r['tab_no'], 'icon' => $r['icon']];
            }
        } catch (Throwable $e) {}
        // 去重（同 shortcut 保留首个）+ 排序：指令码精确 > 前缀 > 名称
        $seen = [];
        $ranked = [];
        foreach ($out as $o) {
            if (isset($seen[$o['shortcut'] . '|' . $o['type']])) { continue; }
            $seen[$o['shortcut'] . '|' . $o['type']] = true;
            $sc = $o['shortcut'] ?? '';
            $rank = ($sc === $uq) ? 0 : (strpos($sc, $uq) === 0 ? 1 : 2);
            $ranked[] = ['rank' => $rank, 'item' => $o];
        }
        usort($ranked, fn($a, $b) => $a['rank'] <=> $b['rank']);
        return array_map(fn($r) => $r['item'], array_slice($ranked, 0, $limit));
    }

    /** 生成 APP 指令码（域+名称首字母+2 位序号，冲突顺延） */
    public static function genAppShortcut(string $domain, string $name, ?string $nameLetter = null): string
    {
        $dl = self::domainLetter($domain);
        $nl = $nameLetter !== null && $nameLetter !== '' ? strtoupper($nameLetter[0]) : self::headLetter($name);
        if ($nl === null) { $nl = 'X'; }
        $seq = 1;
        do { $sc = $dl . $nl . str_pad((string) $seq, 2, '0', STR_PAD_LEFT); $seq++; } while (self::exists($sc));
        return $sc;
    }

    /** 生成页签指令码（域+页签名首字母+2 位序号，冲突顺延） */
    public static function genTabShortcut(string $domain, string $tabName, int $seq = 1): string
    {
        $dl = self::domainLetter($domain);
        $nl = self::headLetter($tabName);
        if ($nl === null) { $nl = 'X'; }
        do { $sc = $dl . $nl . str_pad((string) $seq, 2, '0', STR_PAD_LEFT); $seq++; } while (self::exists($sc));
        return $sc;
    }

    private static function exists(string $sc): bool
    {
        $pdo = self::pdo();
        $a = $pdo->prepare('SELECT 1 FROM app_defs WHERE shortcut=?'); $a->execute([$sc]);
        if ($a->fetchColumn()) { return true; }
        $t = $pdo->prepare('SELECT 1 FROM app_tabs WHERE shortcut=?'); $t->execute([$sc]);
        return (bool) $t->fetchColumn();
    }

    private static function domainLetter(string $domain): string
    {
        $map = ['研发'=>'Y','销售'=>'X','采购'=>'G','仓储'=>'K','生产'=>'C','质量'=>'Z','财务'=>'F','人力'=>'R','系统'=>'B','通用'=>'T','大脑'=>'D','支持'=>'Z'];
        if (isset($map[$domain])) { return $map[$domain]; }
        $l = Pinyin::head($domain);
        return $l !== null ? $l : 'X';
    }

    private static function headLetter(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') { return null; }
        return Pinyin::head($text);
    }
}
