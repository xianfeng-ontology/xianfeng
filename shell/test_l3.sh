#!/bin/bash
# ══════════════════════════════════════════════════════
# L3 · API 功能测试（章程第二十章：JSON 格式 + 关键字段存在）
# 用法: bash shell/test_l3.sh   （需 nginx+php 运行中）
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
if [ -z "$SID" ]; then echo "❌ 登录失败，无法获取 SID"; exit 1; fi

# 格式: "路径|必须存在的顶层键(逗号分隔)"
APIS=(
  "/api/apps|ok"
  "/api/desktop/brief|ok,todo,recent_apps"
  "/api/health|ok,fail,checks"
  "/api/users?all=1|ok,users"
  "/api/sso/engines|ok,engines"
  "/api/models|ok"
  "/api/agents|ok"
  "/api/dicts|ok"
  "/api/fields|ok"
  "/api/reports|ok"
  "/api/ontology|ok"
  "/api/flows|ok"
  "/api/constitution|ok,laws"
  "/api/capability/fingerprint|ok,list"
  "/api/evolve/status|ok,status"
)

for entry in "${APIS[@]}"; do
  url="${entry%%|*}"; keys="${entry##*|}"
  RESP=$(curl -s -b "PHPSESSID=$SID" "$BASE$url" 2>/dev/null)
  OK=$(echo "$RESP" | python -c "
import sys, json
try:
    d = json.load(sys.stdin)
except Exception:
    print('FAIL:not-json'); sys.exit()
if not d.get('ok'):
    print('FAIL:ok=false'); sys.exit()
missing = [k for k in '$keys'.split(',') if k not in d]
print('FAIL:missing=' + ','.join(missing) if missing else 'OK')
" 2>/dev/null)
  if [ "$OK" = "OK" ]; then
    PASS=$((PASS+1)); echo "✅ $url"
  else
    FAIL=$((FAIL+1)); echo "❌ $url → $OK"
  fi
done

echo ""
echo "══════ L3 API 结果: $PASS 通过 / $FAIL 失败 ══════"
exit $((FAIL > 0 ? 1 : 0))
