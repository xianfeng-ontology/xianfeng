#!/bin/bash
# ══════════════════════════════════════════════════════
# L4 · 页面回归测试（章程第二十章：关键页面 HTTP 200）
# 用法: bash shell/test_l4.sh   （需 nginx+php 运行中）
# ══════════════════════════════════════════════════════
# 🔧 T05（2026-10-27）：旧版写死 8080（=鲜锋门户）⇒ 策元/智味跑绿也不证明自己。
#    现按"所在引擎目录"推导默认端口，并允许 BASE 覆盖。新验收线请用 shell/verify2.sh。
_ENG=$(basename "$(cd "$(dirname "$0")/.." && pwd)")
case "$_ENG" in xianfeng) _DEF_PORT=8080;; zhiwei) _DEF_PORT=8082;; ceyuan) _DEF_PORT=8083;; *) _DEF_PORT=8080;; esac
BASE="${BASE:-http://localhost:$_DEF_PORT}"
ROOT="${ROOT:-$(cd "$(dirname "$0")/.." && pwd)}"
PASS=0; FAIL=0

# 登录拿 SID（S1 加固：source 公共登录工具，自动 nonce 流程 + 会话提取）
source "$ROOT/shell/lib_login.sh"
SID=$(portal_login)
if [ -z "$SID" ]; then echo "❌ 登录失败，无法获取 SID"; exit 1; fi

PAGES=(
  "/"
  "/appframe.php?code=EM"
  "/appframe.php?code=GC"
  "/app-wizard.php"
  "/app-grants.php"
  "/emps.php"
  "/ontology.php"
  "/logs?tab=event"
  "/sysconfig"
  "/sysconfig?app=data"
  "/sysconfig?app=form"
  "/sysconfig?app=report"
  "/sql"
  "/lineage"
  "/sandbox"
  "/integration"
  "/users"
  "/org"
)

for p in "${PAGES[@]}"; do
  CODE=$(curl -s -b "PHPSESSID=$SID" -o /dev/null -w "%{http_code}" "$BASE$p" 2>/dev/null)
  if [ "$CODE" = "200" ]; then
    PASS=$((PASS+1))
  else
    FAIL=$((FAIL+1)); echo "❌ $p → $CODE"
  fi
done

echo ""
echo "══════ L4 页面结果: $PASS 通过 / $FAIL 失败（${#PAGES[@]} 页）══════"
exit $((FAIL > 0 ? 1 : 0))
