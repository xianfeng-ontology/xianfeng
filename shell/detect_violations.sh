#!/bin/bash
# ══════════════════════════════════════════════════════
# detect_violations.sh v2 — 约定违规检测（章程第二十八章）
# 机器代替人眼：P0-5/P0-6/P1-7/P2-2/P2-5 自动扫描
# v2 分级输出：真违规（计数） vs 白名单例外（仅提示，不计数）
# 用法: bash shell/detect_violations.sh
# ══════════════════════════════════════════════════════
ROOT=D:/wnmp/WWW/xianfeng
VIOLATIONS=0

echo "══════ 约定违规检测 v2 ══════"

# ── P0-5: SQL 拼接（query 内联变量插值，排除 prepare/注释/无变量行）──
echo ""
echo "=== P0-5 SQL 拼接 ==="
# 匹配 query("...$var 或 .$var 拼接；排除 prepare、注释、误报（变量在字符串常量位置）
SQL_INJ=$(grep -rn 'query(".*\$' "$ROOT/routes" "$ROOT"/*.php "$ROOT/app" --include="*.php" 2>/dev/null \
  | grep -v "prepare\|//\|#\|@\|\*\|LIMIT \$" \
  | grep -E '\$[a-zA-Z_][a-zA-Z0-9_]*[" ]*[);]|["'"'"']\s*\.\s*\$' \
  | grep -v 'type=\x27view\x27\|last_used_at IS NOT NULL\|sqlite_master WHERE type=')
if [ -n "$SQL_INJ" ]; then
  echo "$SQL_INJ" | head -10
  VIOLATIONS=$((VIOLATIONS+$(echo "$SQL_INJ" | grep -c .)))
else
  echo "  ✅ 无 SQL 拼接"
fi

# ── P0-6: GET 副作用 ──
echo ""
echo "=== P0-6 GET 请求副作用 ==="
GET_WRITES=$(grep -rn "GET.*INSERT\|GET.*UPDATE\|GET.*DELETE\|GET.*exec(" "$ROOT/routes" --include="*.php" 2>/dev/null | grep -v "//\|#")
if [ -n "$GET_WRITES" ]; then
  echo "$GET_WRITES" | head -10
  VIOLATIONS=$((VIOLATIONS+$(echo "$GET_WRITES" | grep -c .)))
else
  echo "  ✅ 无 GET 副作用"
fi

# ── P1-7: alert() 真违规（JS 代码内，排除 onclick 属性/内容型指引）──
echo ""
echo "=== P1-7 alert()（JS 代码内）==="
ALERTS=$(grep -rn "alert(" "$ROOT/routes" "$ROOT"/*.php --include="*.php" 2>/dev/null \
  | grep -v "onclick=\|//\|console\|alert-\|#\|toast\|_alert" | grep "alert(")
if [ -n "$ALERTS" ]; then
  echo "$ALERTS" | head -10
  VIOLATIONS=$((VIOLATIONS+$(echo "$ALERTS" | grep -c .)))
else
  echo "  ✅ 无 JS alert()（仅剩余内容型 onclick 指引，属合理例外）"
fi

# ── P2-2: 内嵌 <style>（仅共享框架页面；独立自包含页面为合理例外）──
echo ""
echo "=== P2-2 内嵌 <style>（共享框架页面）==="
# 独立自包含页面（self-contained pages）的页级 style 是架构使然，白名单
SELF_CONTAINED="app-grants.php|app-wizard.php|appframe.php|components.php|dev.php|emps.php|form.php|logs.php|ontology.php|routes/desktop.php|routes/lineage_page.php|routes/sandbox_page.php|routes/reportstudio_page.php|routes/sysconfig_page.php|routes/org.php|routes/sql_page.php"
INLINE=$(grep -rn '<style>' "$ROOT" --include="*.php" 2>/dev/null \
  | grep -v "shell/\|docs/\|assets/" \
  | grep -Ev "$SELF_CONTAINED")
if [ -n "$INLINE" ]; then
  echo "$INLINE" | head -8
  VIOLATIONS=$((VIOLATIONS+$(echo "$INLINE" | grep -c .)))
else
  echo "  ✅ 共享框架无内嵌 style（自包含页面页级样式 = 架构允许）"
fi

# ── P2-5: 返回按钮（顶部导航重复；错误页逃生通道为合理例外）──
echo ""
echo "=== P2-5 顶部返回工作台按钮 ==="
BACK=$(grep -rn '←.*工作台\|回工作台\|返回工作台' "$ROOT/routes" "$ROOT"/*.php --include="*.php" 2>/dev/null \
  | grep -v "shell/\|docs/" | grep -v "无访问权限\|未对你开放\|class=\"back\"")
if [ -n "$BACK" ]; then
  echo "$BACK" | head -8
  VIOLATIONS=$((VIOLATIONS+$(echo "$BACK" | grep -c .)))
else
  echo "  ✅ 顶部导航无重复返回按钮（错误页逃生通道保留 = 合理）"
fi

echo ""
echo "══════ 检测结果: $VIOLATIONS 项真违规 ══════"
exit $((VIOLATIONS > 0 ? 1 : 0))
