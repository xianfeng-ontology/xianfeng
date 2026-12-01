<?php
/**
 * ============================================================
 * 智味 · core/DocxWriter.php
 * 零依赖 .docx 生成器（P4 移植自 plmsys）（基于 ZipArchive + OpenXML）
 * 支持：标题(Title) / 多级标题(Heading1~3) / 段落(含加粗等 run) /
 *       无序列表 / 简单表格 / 分页符
 * 不依赖 PHPWord，纯手写 XML，php-cgi 立即可用。
 * ============================================================
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class DocxWriter`（平台级治本）。 */
if (class_exists('DocxWriter', false)) { return; }

class DocxWriter
{
    private $blocks = [];          // body 内的 XML 片段
    private $curTable = null;      // 暂存表格

    /** XML 转义 */
    private static function esc($s)
    {
        $s = (string) $s;
        // 去除非法 XML 1.0 控制字符（0x00-0x08,0x0B,0x0C,0x0E-0x1F），保留 \n \t \r
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
        return str_replace(
            ['&', '<', '>', '"'],
            ['&amp;', '&lt;', '&gt;', '&quot;'],
            $s
        );
    }

    /** 生成一个 run（文本片段，可加粗/颜色/字号） */
    private static function run($text, $opts = [])
    {
        $rPr = '';
        if (!empty($opts['bold'])) $rPr .= '<w:b/>';
        if (!empty($opts['italic'])) $rPr .= '<w:i/>';
        if (isset($opts['color'])) $rPr .= '<w:color w:val="' . self::esc($opts['color']) . '"/>';
        if (isset($opts['size'])) $rPr .= '<w:sz w:val="' . (int) ($opts['size'] * 2) . '"/><w:szCs w:val="' . (int) ($opts['size'] * 2) . '"/>';
        $rPrXml = $rPr ? '<w:rPr>' . $rPr . '</w:rPr>' : '';
        return '<w:r>' . $rPrXml . '<w:t xml:space="preserve">' . self::esc($text) . '</w:t></w:r>';
    }

    /** 文档标题（Title 样式） */
    public function title($text)
    {
        $this->blocks[] = '<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr>' . self::run($text) . '</w:p>';
        return $this;
    }

    /** 多级标题 H1/H2/H3 */
    public function heading($level, $text)
    {
        $lv = max(1, min(3, (int) $level));
        $this->blocks[] = '<w:p><w:pPr><w:pStyle w:val="Heading' . $lv . '"/></w:pPr>' . self::run($text) . '</w:p>';
        return $this;
    }

    /** 普通段落（整段统一样式） */
    public function paragraph($text, $opts = [])
    {
        $this->blocks[] = '<w:p>' . self::run($text, $opts) . '</w:p>';
        return $this;
    }

    /** 富段落（多 run） */
    public function rich($runs)
    {
        $xml = '';
        foreach ($runs as $r) {
            $xml .= is_array($r) ? self::run($r['text'], $r) : self::run((string) $r);
        }
        $this->blocks[] = '<w:p>' . $xml . '</w:p>';
        return $this;
    }

    /** 多行文本（按 \n 拆成多个段落） */
    public function lines($text, $opts = [])
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
        foreach (explode("\n", $text) as $ln) {
            $this->blocks[] = '<w:p>' . self::run($ln === '' ? ' ' : $ln, $opts) . '</w:p>';
        }
        return $this;
    }

    /** 无序列表项 */
    public function bullet($text, $level = 0)
    {
        $ilvl = max(0, min(8, (int) $level));
        $this->blocks[] = '<w:p><w:pPr><w:pStyle w:val="ListBullet"/><w:numPr><w:ilvl w:val="' . $ilvl . '"/><w:numId w:val="1"/></w:numPr></w:pPr>' . self::run($text) . '</w:p>';
        return $this;
    }

    /** 分页符 */
    public function pageBreak()
    {
        $this->blocks[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        return $this;
    }

    /** 表格；headers: [列标题]；rows: [[cell,...],...] */
    public function table($headers, $rows)
    {
        $n = max(count($headers), 1);
        $grid = '';
        $cellW = (int) floor(9000 / $n);
        for ($i = 0; $i < $n; $i++) $grid .= '<w:gridCol w:w="' . $cellW . '"/>';
        $tbl = '<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/><w:tblW w:w="0" w:type="auto"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '</w:tblBorders></w:tblPr><w:tblGrid>' . $grid . '</w:tblGrid>';

        // 表头行
        $tbl .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>';
        foreach ($headers as $h) {
            $tbl .= '<w:tc><w:tcPr><w:tcW w:w="' . $cellW . '" w:type="dxa"/></w:tcPr>'
                . '<w:p><w:pPr><w:pStyle w:val="TableHeader"/></w:pPr>' . self::run($h, ['bold' => true]) . '</w:p></w:tc>';
        }
        $tbl .= '</w:tr>';

        foreach ($rows as $row) {
            $tbl .= '<w:tr>';
            for ($i = 0; $i < $n; $i++) {
                $cell = isset($row[$i]) ? (string) $row[$i] : '';
                $tbl .= '<w:tc><w:tcPr><w:tcW w:w="' . $cellW . '" w:type="dxa"/></w:tcPr>'
                    . '<w:p>' . self::run($cell) . '</w:p></w:tc>';
            }
            $tbl .= '</w:tr>';
        }
        $tbl .= '</w:tbl>';
        $this->blocks[] = $tbl;
        return $this;
    }

    /** 组装 document.xml body */
    private function bodyXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . implode('', $this->blocks)
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';
    }

    private static function stylesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Microsoft YaHei" w:hAnsi="Microsoft YaHei" w:eastAsia="Microsoft YaHei"/><w:sz w:val="21"/><w:szCs w:val="21"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="288" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:pPr><w:spacing w:before="240" w:after="240"/></w:pPr><w:rPr><w:b/><w:color w:val="1F4E79"/><w:sz w:val="48"/><w:szCs w:val="48"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="280" w:after="140"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:color w:val="1F4E79"/><w:sz w:val="36"/><w:szCs w:val="36"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="220" w:after="100"/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:color w:val="2E74B5"/><w:sz w:val="28"/><w:szCs w:val="28"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading3"><w:name w:val="heading 3"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="180" w:after="80"/><w:outlineLvl w:val="2"/></w:pPr><w:rPr><w:b/><w:color w:val="2E74B5"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="TableHeader"><w:name w:val="Table Header"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="0"/></w:pPr><w:rPr><w:b/><w:color w:val="FFFFFF"/></w:rPr></w:w:rPr></w:style>'
            . '<w:style w:type="table" w:styleId="TableGrid"><w:name w:val="Table Grid"/><w:tblPr><w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="999999"/><w:left w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="999999"/><w:right w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="999999"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            . '</w:tblBorders></w:tblPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="ListBullet"><w:name w:val="List Bullet"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="60"/></w:pPr></w:style>'
            . '</w:styles>';
    }

    private static function numberingXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="bullet"/><w:lvlText w:val="●"/><w:lvlJc w:val="left"/>'
            . '<w:pPr><w:ind w:left="420" w:hanging="280"/></w:pPr><w:rPr><w:rFonts w:ascii="Symbol" w:hAnsi="Symbol" w:hint="default"/></w:rPr></w:lvl>'
            . '<w:lvl w:ilvl="1"><w:numFmt w:val="bullet"/><w:lvlText w:val="o"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="840" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="2"><w:numFmt w:val="bullet"/><w:lvlText w:val="■"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="1260" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="3"><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="1680" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="4"><w:numFmt w:val="bullet"/><w:lvlText w:val="◦"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="2100" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="5"><w:numFmt w:val="bullet"/><w:lvlText w:val="▪"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="2520" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="6"><w:numFmt w:val="bullet"/><w:lvlText w:val="›"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="2940" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="7"><w:numFmt w:val="bullet"/><w:lvlText w:val="–"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="3360" w:hanging="280"/></w:pPr></w:lvl>'
            . '<w:lvl w:ilvl="8"><w:numFmt w:val="bullet"/><w:lvlText w:val="·"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="3780" w:hanging="280"/></w:pPr></w:lvl>'
            . '</w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
    }

    private static function coreXml($title)
    {
        $now = date('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
            . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::esc($title) . '</dc:title>'
            . '<dc:creator>智能PLM</dc:creator>'
            . '<cp:lastModifiedBy>智能PLM</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private static function appXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>智能PLM</Application><Company>智能PLM</Company></Properties>';
    }

    private static function contentTypesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';
    }

    private static function rootRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private static function docRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>'
            . '</Relationships>';
    }

    /** 生成 zip（返回临时文件路径）；可选 $dest 直接写到指定路径 */
    public function build($title = '智能PLM 文档', $dest = null)
    {
        $clean = function ($s) { return preg_replace('/[^A-Za-z0-9._-]/', '', $s) ?: 'doc'; };
        $tmp = $dest ?: (sys_get_temp_dir() . '/plm_docx_' . uniqid() . '.docx');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE) !== true) {
            throw new Exception('无法创建 docx 文件');
        }
        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('word/document.xml', $this->bodyXml());
        $zip->addFromString('word/_rels/document.xml.rels', self::docRelsXml());
        $zip->addFromString('word/styles.xml', self::stylesXml());
        $zip->addFromString('word/numbering.xml', self::numberingXml());
        $zip->addFromString('docProps/core.xml', self::coreXml($title));
        $zip->addFromString('docProps/app.xml', self::appXml());
        $zip->close();
        return $tmp;
    }

    /** 直接输出下载（HTTP） */
    public function output($filename = 'document.docx', $title = '智能PLM 文档')
    {
        $path = $this->build($title);
        $name = preg_replace('/[^A-Za-z0-9_\-.\x{4e00}-\x{9fa5}]/u', '', $filename) ?: 'document';
        if (stripos($name, '.docx') === false) $name .= '.docx';
        $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '', $name) ?: 'document.docx';
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        // RFC 5987：ASCII 回退 + UTF-8 编码文件名，解决中文名乱码
        header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($path);
        @unlink($path);
        exit;
    }
}