#!/bin/bash
# ════════════════════════════════════════════════════════════
# portal_login.sh · 开发登录工具库（S1 加固后的一行拿会话）
# ------------------------------------------------------------
# 用法（在 portal/ 目录下）:
#   source shell/lib_login.sh
#   SID=$(portal_login)              # admin/admin123（默认）
#   SID=$(portal_login zhang 123456) # 指定用户
#   curl -b "PHPSESSID=$SID" "http://localhost:8080/api/apps"
# 说明: 自动完成 GET 取一次性 nonce → POST 登录 → 提取 PHPSESSID
#       登录成功会在 login_attempts 留 success=1 记录（不计数不锁定）
# ════════════════════════════════════════════════════════════
BASE="${BASE:-http://localhost:8080}"
PORTAL_ROOT="${PORTAL_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"

portal_login() {
  local user="${1:-admin}" pass="${2:-admin123}"
  # curl 是 Windows 原生程序不认 /d/ 绝对路径 → cd 到 shell/ 用相对路径
  # device_fp：CLI 工具显式指纹（S4 风控：无指纹请求会触发验证码门槛）
  ( cd "$PORTAL_ROOT/shell" 2>/dev/null && \
    rm -f .login_jar.txt .login_hdr.txt && \
    BODY=$(curl -s -D .login_hdr.txt -c .login_jar.txt "$BASE/login" 2>/dev/null) && \
    NONCE=$(echo "$BODY" | grep -o 'name="nonce" value="[a-f0-9]*"' | sed 's/.*value="//;s/"//') && \
    curl -s -D .login_hdr.txt -b .login_jar.txt -c .login_jar.txt \
      -d "nonce=$NONCE&username=$user&password=$pass&device_fp=cli%7Cportal-dev-tool%7C1.0" "$BASE/login" > /dev/null && \
    LOC=$(grep -i "^Location:" .login_hdr.txt | tr -d '\r' | sed 's/^[Ll]ocation: //') && \
    [ "$LOC" = "/" ] && \
    grep PHPSESSID .login_jar.txt | awk '{print $7}' && \
    rm -f .login_jar.txt .login_hdr.txt )
}

# 直接执行时演示（source 时不执行）
if [ "${BASH_SOURCE[0]}" = "$0" ]; then
  SID=$(portal_login "$@")
  if [ -n "$SID" ]; then
    echo "✅ 登录成功 PHPSESSID=${SID:0:12}…"
  else
    echo "❌ 登录失败（用户名/密码错误，或账号被锁定）"
    exit 1
  fi
fi
