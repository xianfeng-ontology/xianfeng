<?php
/* ============================================================
 * KbService · 知识库（F10 战役：语料采集 → 检索 RAG → 自进化）
 * ------------------------------------------------------------
 * - kb_docs 统一语料库：dtype approval(审批批复)/form(表单记录)/doc(文档)
 * - bigram 中文分词（零依赖）：英文单词保留 + 中文双字切分 → 空格串存 fts 列
 * - search(): 查询 bigram 逐词 LIKE 匹配 + 命中数×weight + used_count 加权
 * - 自进化：weight 反馈加权 / used_count 使用沉淀（骨架灵魂论）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class KbService`（平台级治本）。 */
if (class_exists('KbService', false)) { return; }

final class KbService
{
    /* ================= 分词 ================= */

    public static function bigram(string $text): string
    {
        $text = trim($text);
        $words = [];
        if (preg_match_all('/[a-zA-Z0-9]+/', $text, $m)) {
            foreach ($m[0] as $w) { $words[] = strtolower($w); }
        }
        $cn = preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $text);
        $len = mb_strlen($cn, 'UTF-8');
        for ($i = 0; $i < $len - 1; $i++) { $words[] = mb_substr($cn, $i, 2, 'UTF-8'); }
        return implode(' ', array_unique($words));
    }

    /* ================= 入库（upsert） ================= */

    public static function add(string $dtype, string $source, int $bizId, string $title, string $content, float $weight = 1.0): void
    {
        $pdo = Database::pdo();
        $fts = self::bigram($title . ' ' . $content);
        $pdo->prepare('INSERT INTO kb_docs (dtype, source, biz_id, title, content, fts, weight, created_at, updated_at) VALUES (?,?,?,?,?,?,?,datetime("now","localtime"),datetime("now","localtime"))
            ON CONFLICT(dtype, source, biz_id) DO UPDATE SET title=?, content=?, fts=?, updated_at=datetime("now","localtime")')
            ->execute([$dtype, $source, $bizId, $title, $content, $fts, $weight, $title, $content, $fts]);
    }

    /** 反馈加权（自进化：采用 +、拒绝 -） */
    public static function adjustWeight(int $docId, float $delta): void
    {
        Database::pdo()->prepare('UPDATE kb_docs SET weight = MAX(0.1, weight + ?) WHERE id=?')->execute([$delta, $docId]);
    }

    /** 使用沉淀（自进化：检索命中 +1） */
    public static function bumpUsed(int $docId): void
    {
        Database::pdo()->prepare('UPDATE kb_docs SET used_count = used_count + 1 WHERE id=?')->execute([$docId]);
    }

    /* ================= 检索（RAG 数据源） ================= */

    public static function search(string $query, int $top = 5): array
    {
        $terms = array_values(array_filter(explode(' ', self::bigram($query))));
        if (!$terms) { return []; }
        $pdo = Database::pdo();
        $scores = [];
        foreach ($terms as $t) {
            $st = $pdo->prepare('SELECT id, dtype, title, content, weight, used_count FROM kb_docs WHERE fts LIKE ? LIMIT 60');
            $st->execute(['%' . $t . '%']);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['id'];
                if (!isset($scores[$id])) { $scores[$id] = $row; $scores[$id]['hits'] = 0; }
                $scores[$id]['hits']++;
            }
        }
        $rank = static fn(array $a): float => (float) $a['hits'] * (float) $a['weight'] + (int) $a['used_count'] * 0.1;
        usort($scores, fn($a, $b) => $rank($b) <=> $rank($a));
        $topDocs = array_slice(array_values($scores), 0, $top);
        foreach ($topDocs as $d) { self::bumpUsed((int) $d['id']); }
        return $topDocs;
    }

    /* ================= 采集器（存量 → 语料） ================= */

    /** 审批批复语料（flow_logs 意见+理由——人脑决策样本） */
    public static function collectApprovals(): int
    {
        $pdo = Database::pdo();
        $logs = $pdo->query("SELECT l.*, i.biz_code, i.biz_id AS biz FROM flow_logs l JOIN flow_instances i ON i.id=l.instance_id WHERE l.comment != '' ORDER BY l.id")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($logs as $lg) {
            $bizCode = (string) ($lg['biz_code'] ?? ('#' . (int) $lg['biz']));
            $content = ($lg['action'] === 'approve' ? '通过：' : '驳回：') . (string) ($lg['comment'] ?? '')
                . '（审批人：' . (string) $lg['actor'] . '，节点：' . (string) ($lg['node_name'] ?? $lg['role_key']) . '）';
            self::add('approval', 'flow:' . (int) $lg['instance_id'] . ':' . (int) $lg['step'], (int) $lg['step'], '审批意见：' . $bizCode, $content, 1.2);
            $n++;
        }
        return $n;
    }

    /** 表单记录语料（每表单最近 50 条 → 摘要 + 引用链） */
    public static function collectForms(): int
    {
        $pdo = Database::pdo();
        $forms = $pdo->query('SELECT code, name, entity FROM form_defs WHERE enabled=1')->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($forms as $f) {
            try {
                $recs = $pdo->prepare('SELECT id, data_json FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 50');
                $recs->execute([(string) $f['entity']]);
                foreach ($recs->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $d = json_decode((string) $r['data_json'], true) ?: [];
                    $title = (string) ($d['title'] ?? ($d['name'] ?? ($f['name'] . '#' . $r['id'])));
                    $parts = [];
                    foreach ($d as $k => $v) {
                        if ($k === '_subs' || $k === 'status') { continue; }
                        if (is_string($v) && $v !== '' && str_starts_with($v, '[') && str_contains($v, '"type"')) {
                            // 引用字段：解析引用链（上下文血缘）
                            $refTitles = [];
                            foreach (json_decode($v, true) ?: [] as $rf) {
                                if (is_array($rf) && !empty($rf['title'])) { $refTitles[] = (string) $rf['title']; }
                            }
                            if ($refTitles) { $parts[] = '引用了：' . implode('、', $refTitles); }
                            continue;
                        }
                        if (is_string($v) && $v !== '') { $parts[] = $k . '=' . $v; }
                    }
                    self::add('form', 'form:' . $f['code'] . ':' . $r['id'], (int) $r['id'], $title, $f['name'] . '：' . implode('，', $parts));
                    $n++;
                }
            } catch (Throwable $e) { /* 该表单无记录/表不存在 */ }
        }
        return $n;
    }

    /** 解析表单数据中的引用链文本（AI 填充注入用） */
    public static function refsText(array $data): string
    {
        $titles = [];
        foreach ($data as $k => $v) {
            if (!is_string($v) || $v === '' || !str_starts_with($v, '[') || !str_contains($v, '"type"')) { continue; }
            foreach (json_decode($v, true) ?: [] as $rf) {
                if (is_array($rf)) {
                    $t = (string) ($rf['title'] ?? '');
                    if ($t !== '') { $titles[] = $t; }
                }
            }
        }
        return $titles ? '（本单引用了：' . implode('、', array_unique($titles)) . '）' : '';
    }

    /** 全量同步（knowledge 页「同步语料」） */
    public static function syncAll(): array
    {
        $a = self::collectApprovals();
        $f = self::collectForms();
        $d = self::collectDicts();
        $t = self::collectTerms();
        $k = self::collectKbEntries();
        return ['approvals' => $a, 'forms' => $f, 'dicts' => $d, 'terms' => $t, 'kb' => $k];
    }

    /** 通用枚举采集（dict_meta enabled=1 → dtype=enum，语义化：code=label(remark) 全量）
     *  老路指示：通用枚举类型定期形成知识库，增加 AI 对系统理解性
     *  source='dict:{dict_key}' 幂等 upsert */
    public static function collectDicts(): int
    {
        $pdo = Database::pdo();
        $dicts = $pdo->query("SELECT dict_key, dict_name FROM dict_meta WHERE enabled=1 GROUP BY dict_key ORDER BY dict_key")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($dicts as $d) {
            $rs = $pdo->prepare("SELECT code, label, remark FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY sort");
            $rs->execute([$d['dict_key']]);
            $items = $rs->fetchAll(PDO::FETCH_ASSOC);
            if (!$items) { continue; }
            $content = implode('；', array_map(fn($i) => ($i['code'] ? $i['code'] . '=' : '') . $i['label'] . ($i['remark'] ? '(' . $i['remark'] . ')' : ''), $items));
            self::add('enum', 'dict:' . $d['dict_key'], 0, '枚举：' . ($d['dict_name'] ?: $d['dict_key']), $content, 1.0);
            $n++;
        }
        return $n;
    }

    /** 助录词条采集（generic_records 高频字段值 ≥2 次 → dtype=term，千人千面习惯表达）
     *  老路指示：千人千面的助录词条定期形成知识库，系统吸收人员知识与习惯越来越聪明
     *  🔴 P0：source 唯一键必须含值 'term:{字段}:{值}'（防同字段多值互相覆盖）
     *  weight = 0.8 + min(cnt,10)*0.05（设上限防爆表） */
    public static function collectTerms(int $limit = 300): int
    {
        $pdo = Database::pdo();
        $rs = $pdo->query("SELECT entity, data_json FROM generic_records ORDER BY id DESC LIMIT " . max(1, $limit));
        $freq = [];
        foreach ($rs as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            foreach ($d as $k => $v) {
                if ($k === '_subs' || $k === 'code' || $k === 'name' || $k === 'cat_path' || !is_string($v) || $v === '' || strlen($v) > 60) { continue; }
                $key = $k . '|' . $v;
                if (!isset($freq[$key])) { $freq[$key] = ['field' => $k, 'val' => $v, 'cnt' => 0]; }
                $freq[$key]['cnt']++;
            }
        }
        $terms = array_values(array_filter($freq, fn($f) => $f['cnt'] >= 2));
        $n = 0;
        foreach ($terms as $t) {
            $src = 'term:' . $t['field'] . ':' . $t['val'];
            $w = 0.8 + min($t['cnt'], 10) * 0.05;
            self::add('term', $src, 0, '助录词条：' . $t['field'] . '=' . $t['val'],
                '字段「' . $t['field'] . '」高频录入值「' . $t['val'] . '」（' . $t['cnt'] . ' 次）——人员习惯表达', $w);
            $n++;
        }
        return $n;
    }

    /** 知识条目语料（kb_entry → dtype=kb，AI 可调用知识库；source='kb:{id}' 幂等）
     *  老路 2026-08-21：知识库可给 AI 调用——入库即检索（RAG） */
    public static function collectKbEntries(): int
    {
        $pdo = Database::pdo();
        $recs = $pdo->query("SELECT id, data_json FROM generic_records WHERE entity='kb_entry' ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($recs as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $title = (string) ($d['title'] ?? ('知识#' . $r['id']));
            $content = (string) ($d['content'] ?? '');
            // 富文本去 HTML
            $content = trim(preg_replace('/\s+/', ' ', (string) strip_tags($content)));
            $meta = [];
            if (!empty($d['type'])) { $meta[] = '类型=' . (string) $d['type']; }
            if (!empty($d['category_name'])) { $meta[] = '分类=' . (string) $d['category_name']; }
            if (!empty($d['tags'])) { $meta[] = '标签=' . (string) $d['tags']; }
            $full = ($title . '。' . $content . '。' . implode('，', $meta) . '（知识条目 ' . (string) ($d['code'] ?? '') . '）');
            self::add('kb', 'kb:' . (int) $r['id'], (int) $r['id'], $title, $full, 1.5);
            $n++;
        }
        return $n;
    }

    /** 统计 */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM kb_docs')->fetchColumn();
        $byType = [];
        foreach ($pdo->query('SELECT dtype, COUNT(*) c FROM kb_docs GROUP BY dtype') as $r) { $byType[$r['dtype']] = (int) $r['c']; }
        $used = (int) $pdo->query('SELECT SUM(used_count) FROM kb_docs')->fetchColumn();
        return ['total' => $total, 'by_type' => $byType, 'used' => (int) $used];
    }
}
