<?php
/**
 * 兼容层薄壳（2026-12-08 统一 · 母本在策元 core/PgsqlCompat.php）
 * 原 PgCompat::sql/qi 已被并集实现取代
 * 实现 = 四层并集：策元改写规则 + 智味 translateLooseGroupBy + 铸实 isPg()。
 * 本文件只保留文件名与类名，Database.php 零改动。
 */
if (!class_exists('LooseGroupBy', false)) { require_once __DIR__ . '/LooseGroupBy.php'; }
if (!class_exists('PgsqlCompatPDO', false)) { require_once __DIR__ . '/PgsqlCompat.php'; }

if (!class_exists('PgCompatPDO', false)) {
    class_alias('PgsqlCompatPDO', 'PgCompatPDO');
}