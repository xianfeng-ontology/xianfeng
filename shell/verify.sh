#!/bin/bash
# ═══════════════════════════════════════════════════════════════
# verify.sh — 全量一键验证（章程第二十章五层金字塔：L1→L2→L3→L4）
# 底层不通过则上层不测；任一层失败 → 非零退出码（CI 可用）
# 用法: bash shell/verify.sh
# ═══════════════════════════════════════════════════════════════
PHP=D:/wnmp/PHP/php.exe
ROOT=D:/wnmp/WWW/xianfeng
FAIL_TOTAL=0

echo "══════════ 鲜锋 Portal · 全量验证 ══════════"
echo "时间: $(date '+%Y-%m-%d %H:%M:%S')"
echo ""

# ─────────── L1 语法检查（全部 PHP 文件） ───────────
echo "══════ L1 语法检查 ══════"
L1_FAIL=0
for f in $(find "$ROOT" -name "*.php" -not -path "*/backup/*" -not -path "*/data/*"); do
  out=$("$PHP" -l "$f" 2>&1)
  if ! echo "$out" | grep -q "No syntax errors"; then
    echo "  ❌ $f"
    echo "     $out"
    L1_FAIL=$((L1_FAIL+1))
  fi
done
if [ "$L1_FAIL" -eq 0 ]; then echo "  ✅ 全部 PHP 文件语法通过（$(find "$ROOT" -name '*.php' -not -path '*/backup/*' -not -path '*/data/*' | wc -l) 个）"; fi
FAIL_TOTAL=$((FAIL_TOTAL + L1_FAIL))
echo ""

# ─────────── L2 核心单元测试（独立于路由） ───────────
echo "══════ L2 核心单元测试 ══════"
"$PHP" "$ROOT/shell/verify_all.php"
L2_EXIT=$?
# 单据编码生成器（MAX 防重 / 满号进位 / 兼容旧配置）
"$PHP" "$ROOT/shell/test_bill_code.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 指令码解析器（ShortcutResolver：APP/页签/单据三级 + 联想 + 生成）
"$PHP" "$ROOT/shell/test_shortcut.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 登录守卫（LoginGuard：Argon2id/渐进锁定/限速/一次性 nonce/审计）
"$PHP" "$ROOT/shell/test_login_guard.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# TOTP 双因素（RFC 6238 官方向量 + base32 + 容差）
"$PHP" "$ROOT/shell/test_totp.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 图形验证码（SVG 生成/一次性/忽略大小写 + needCaptcha 阈值）
"$PHP" "$ROOT/shell/test_captcha.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# EngineAuth 签名（往返/重放拒绝/篡改拒绝/超窗/body 绑定/TTL 清理）
"$PHP" "$ROOT/shell/test_engine_auth.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 风控引擎（蜜罐/设备指纹/IP 信誉/综合判定）
"$PHP" "$ROOT/shell/test_risk_guard.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 安全告警推送（三渠道格式/节流/无渠道容错）
"$PHP" "$ROOT/shell/test_alert_pusher.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 表单设计器 F1（控件注册表 21 种/系统变量/layout v2 模型与旧格式转换）
"$PHP" "$ROOT/shell/test_form_designer.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 知识库（bigram 分词/upsert/检索相关度/自进化/采集器）
"$PHP" "$ROOT/shell/test_kb.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 流程引擎（FlowEngine 边驱动/条件/审批人解析/旧线性兼容）
"$PHP" "$ROOT/shell/test_flow_engine.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 票据识别（BillService 类型判定/提取/验真/验重/意图）
"$PHP" "$ROOT/shell/test_bill.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 票据验真深化（BillVerify 信用代码/勾稽/日期/多级验重）
"$PHP" "$ROOT/shell/test_bill_verify.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 合同模板（ContractService 金额大写/渲染/到期登记）
"$PHP" "$ROOT/shell/test_contract.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 到期提醒（ExpiryService 扫描分级/去重/推送/日历）
"$PHP" "$ROOT/shell/test_expiry.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 智能体审批节点（FlowAgentService 核实分级/留痕/人机边界）
"$PHP" "$ROOT/shell/test_flow_agent.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 复杂审批（G3 会签/加签/转签/撤回）
"$PHP" "$ROOT/shell/test_flow_g3.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 流程管理台（G4 待办/监控/统计/节点移交 override）
"$PHP" "$ROOT/shell/test_flow_g4.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 多表单模型（M1 form_code/flow_form_data/subtable.table）
"$PHP" "$ROOT/shell/test_m1_models.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 节点表单提交（M2 视图渲染/权限/必填/upsert/留痕）
"$PHP" "$ROOT/shell/test_m2_node_form.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 主子表独立建表（M3 白名单/建表/读写/重写/注入防护）
"$PHP" "$ROOT/shell/test_m3_subtable.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
# 默认流程策略（标准审批链 四级业务域审批人）
"$PHP" "$ROOT/shell/test_std_chain.php" >/dev/null 2>&1
L2_EXIT=$((L2_EXIT + $?))
FAIL_TOTAL=$((FAIL_TOTAL + L2_EXIT))
echo ""

# L1/L2 失败则停止（底层不通过，上层不用测）
if [ "$FAIL_TOTAL" -gt 0 ]; then
  echo "❌ L1/L2 存在失败，停止后续验证（金字塔原则）"
  echo "══════ 总结果: FAIL（L1=$L1_FAIL, L2=$L2_EXIT）══════"
  exit 1
fi

# ─────────── L3 API 功能测试 ───────────
echo "══════ L3 API 功能测试 ══════"
if bash "$ROOT/shell/test_l3.sh"; then L3_EXIT=0; else L3_EXIT=1; fi
FAIL_TOTAL=$((FAIL_TOTAL + L3_EXIT))
echo ""

# ─────────── L4 页面回归测试 ───────────
echo "══════ L4 页面回归测试 ══════"
if bash "$ROOT/shell/test_l4.sh"; then L4_EXIT=0; else L4_EXIT=1; fi
FAIL_TOTAL=$((FAIL_TOTAL + L4_EXIT))
echo ""

# ─────────── 汇总 ───────────
echo "══════════════════════════════════════════"
if [ "$FAIL_TOTAL" -eq 0 ]; then
  echo "  ✅ ALL PASS（L1 语法 + L2 核心 + L3 API + L4 页面）"
  exit 0
else
  echo "  ❌ FAILURES: L1=$L1_FAIL L2=$L2_EXIT L3=$L3_EXIT L4=$L4_EXIT"
  exit 1
fi
