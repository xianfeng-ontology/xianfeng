#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════
# 基座克隆协议 clone.sh v2（五系统同基座 · portal 为原型）
# 用法: bash shell/clone.sh <目标目录> <系统名> <端口>
# 示例: bash shell/clone.sh D:/wnmp/WWW/ceyuan 策元 8083
# v2 更新（2026-08-12 策元克隆血泪固化）：
#   ① 复制 app/ + config/（LlmClient/engines 密钥——缺则 index/EngineAuth 挂）
#   ② 复制 schema.sql + 全部 test_*.php + test_l3/l4.sh（verify 依赖）
#   ③ Database.php 库路径配置化（portal.db → <系统目录名>.db）
#   ④ verify.sh ROOT 配置化
#   ⑤ login.php 品牌替换（鲜锋 → 系统名）
# ═══════════════════════════════════════════════════════════════
set -e
SRC="D:/wnmp/WWW/xianfeng"
TARGET="${1:?用法: clone.sh <目标目录> <系统名> <端口>}"
SYSNAME="${2:?缺系统名}"
PORT="${3:?缺端口}"
STAMP=$(date +%Y%m%d)
DBNAME=$(basename "$TARGET")   # 库名 = 目录名（如 ontology.db）

echo "══════ 基座克隆协议 v2 · $SYSNAME → $TARGET ══════"
mkdir -p "$TARGET"

if [ -z "$(ls -A "$TARGET")" ]; then
  echo "[1/7] 复制基座核心（core/routes/assets/app/config + 页面）..."
  for d in core routes assets app config; do cp -r "$SRC/$d" "$TARGET/"; done
  for f in index.php login.php logout.php form.php form-designer.php todo.php flow-center.php \
           feature-center.php appframe.php emps.php logs.php contracts.php components.php \
           app-grants.php app-wizard.php flows-admin.php flow-designer.php; do
    [ -f "$SRC/$f" ] && cp "$SRC/$f" "$TARGET/"
  done
  mkdir -p "$TARGET/data" "$TARGET/docs" "$TARGET/shell" "$TARGET/uploads"
else
  echo "[1/7] 目标非空，跳过核心复制（增量请手动核对）"
fi

echo "[2/7] 配置化：数据库/系统名/端口..."
# Database.php 库路径（portal.db → <目录名>.db）
find "$TARGET" -name "*.php" -path "*/core/*" | while read -r f; do
  sed -i "s|data/portal.db|data/${DBNAME}.db|g" "$f" 2>/dev/null || true
done
# 全部 test/路由里的库路径
find "$TARGET/shell" "$TARGET/routes" -name "*.php" 2>/dev/null | while read -r f; do
  sed -i "s|data/portal.db|data/${DBNAME}.db|g" "$f" 2>/dev/null || true
done

echo "[3/7] 独立数据库（data/${DBNAME}.db 继承基座表结构）..."
[ -f "$SRC/data/schema.sql" ] && cp "$SRC/data/schema.sql" "$TARGET/data/"
if [ -f "$SRC/data/portal.db" ]; then
  cp "$SRC/data/portal.db" "$TARGET/data/${DBNAME}.db"
  echo "  ✅ 已复制基座库结构"
fi

echo "[4/7] verify 体系配置化（ROOT → 目标目录）..."
[ -f "$SRC/shell/verify.sh" ] && cp "$SRC/shell/verify.sh" "$TARGET/shell/"
cp "$SRC/shell/verify_all.php" "$SRC/shell/test_"*.php "$TARGET/shell/" 2>/dev/null || true
cp "$SRC/shell/test_l3.sh" "$SRC/shell/test_l4.sh" "$SRC/shell/detect_violations.sh" \
   "$SRC/shell/lib_login.sh" "$SRC/shell/unlock_login.php" "$TARGET/shell/" 2>/dev/null || true
sed -i "s|ROOT=D:/wnmp/WWW/xianfeng|ROOT=$(echo "$TARGET" | sed 's|/|\\\\|g')|g" "$TARGET/shell/verify.sh" 2>/dev/null || true
sed -i "s|ROOT=D:/wnmp/WWW/xianfeng|ROOT=${TARGET}|g" "$TARGET/shell/verify.sh" 2>/dev/null || true

echo "[5/7] 品牌配置化（登录页鲜锋 → $SYSNAME）..."
for f in login.php index.php appframe.php; do
  [ -f "$TARGET/$f" ] && sed -i "s|鲜锋 · 企业工作台|${SYSNAME}|g; s|鲜锋工作台|${SYSNAME}|g; s|鲜锋|${SYSNAME}|g" "$TARGET/$f" 2>/dev/null || true
done

echo "[6/7] 系统标识..."
cat > "$TARGET/SYSTEM.md" << EOF
# $SYSNAME（基座克隆 $STAMP · clone.sh v2）
- 端口: $PORT · 独立库: data/${DBNAME}.db
- 基座: portal（克隆协议）· 验证: bash shell/verify.sh
EOF

echo "[7/7] nginx 参考 + 验证清单："
cat << EOF
  server { listen $PORT; root $TARGET; ... }  # 参照 portal 站点
  ① 品牌：登录后 sysconfig 改 brand_site_name/brand_slogan
  ② 验证：bash shell/verify.sh 全绿
  ③ 业务引擎挂载：只读 API + 原生湖
EOF
echo "══════ 基座克隆完成 · $SYSNAME ══════"
