# -*- coding: utf-8 -*-
"""
拆分 index.php 巨石 → routes/ 目录（保持行为完全一致）
安全网：切分后把 头部+各段+尾部 按原顺序拼接，必须与原文逐字节一致，否则中止。
"""
import os, sys, io

SRC = r'D:\wnmp\WWW\xianfeng\index.php'
ROUTES = r'D:\wnmp\WWW\xianfeng\routes'
os.makedirs(ROUTES, exist_ok=True)

raw = io.open(SRC, encoding='utf-8', errors='replace').read()
lines = raw.split('\n')
total = len(lines)
print(f'原文总行数: {total}')

# 行号区间定义（1-based 含头含尾）。锚点行号来自 grep 实测。
# 区间按原文件顺序排列，切分后顺序 require = 行为不变。
segments = [
    ('auth',          114, 139),   # 登录/登出
    ('users',         140, 373),   # 用户清单/管理 + 桌面磁贴 + 今日之我 + 改密
    ('engine',        374, 458),   # 引擎代理 + SSO
    ('org',           459, 865),   # 组织权限体系 + 用户管理页 + 组织中心 API
    ('emps',          866, 1100),  # 员工中心 API + 引擎反向消费
    ('assistant',     1101, 1249), # 7 域 AI 助理 + 鲜锋信
    ('integration',   1250, 1369), # 对接大脑
    ('sandbox',       1370, 1403), # 变更包管道
    ('config',        1404, 1500), # 系统配置中心 API + /sql 本地查询
    ('sql_page',      1501, 1631), # 统一查询面板页 /sql
    ('health',        1632, 1667), # 健康巡检
    ('reportstudio',  1668, 1763), # 报表工坊 API
    ('lineage',       1764, 1804), # 数据血缘 + AI 督办
    ('publish',       1805, 1854), # 发布 API
    ('reportstudio_page', 1855, 2059), # 报表工坊页
    ('models',        2060, 2190), # 模型供应商 + 模型池 + 智能体执行引擎
    ('agents',        2191, 2333), # 智能体中心 + 经验库
    ('evolve',        2334, 2517), # 能力指纹 + 意图流 + 元层 + 关系引擎 + 宪法 + 影子沙盒
    ('ai_gateway',    2518, 2681), # AI 统一网关 + chat2api
    ('forms',         2682, 3033), # AI 表单设计 + 表单中心 + AI 录入 + 润色 + 评论
    ('ceyuan',      3034, 3197), # 本体中心
    ('flows',         3198, 3336), # 流程中心
    ('reports',       3337, 3808), # 报表中心
    ('appframe',      3809, 4179), # APP 引擎 API（wizard/publish/view/apps/lifecycle/grant/save/comment/status）
    ('devcenter',     4180, 4251), # 开发中心
    ('fields',        4252, 4393), # 字段中心 + gen-data + perms
    ('dicts',         4394, 4451), # 字典中心
    ('sysconfig',     4452, 4577), # 系统配置 API + 日志中心路由
    ('sysconfig_page',4578, 6706), # 系统配置中心页 v3（大 HTML 块）
    ('lineage_page',  6707, 6799), # 旧注释残留 + 数据血缘页
    ('sandbox_page',  6800, 6921), # 空行 + 沙箱与变更页
    ('desktop',       6922, 7437), # 空行 + 桌面页 + integration 页
]

HEAD_END = 113   # 头部保留到 113 行（含空行分隔），auth 从 114 起
TAIL_START = 7438  # 尾部（空行 + 404）起始行

# ---- 1) 校验区间合法性 ----
prev_end = HEAD_END
for name, a, b in segments:
    if a != prev_end + 1:
        print(f'❌ 区间不连续: {name} 起始 {a} ≠ 期望 {prev_end+1}')
        sys.exit(1)
    if b < a or b > total:
        print(f'❌ 区间越界: {name} {a}-{b} (总行 {total})')
        sys.exit(1)
    prev_end = b
if TAIL_START != prev_end + 1:
    print(f'❌ 尾部不连续: 期望起始 {prev_end+1} 实际 {TAIL_START}')
    sys.exit(1)
print('✅ 区间连续性校验通过')

# ---- 2) 切分并写文件 ----
written = []
for name, a, b in segments:
    content = '\n'.join(lines[a-1:b])
    fp = os.path.join(ROUTES, name + '.php')
    io.open(fp, 'w', encoding='utf-8', newline='\n').write(content)
    written.append((name, a, b))
    print(f'  ✍️  {name}.php  ({a}-{b}, {b-a+1} 行)')

# ---- 3) 拼接校验（数学级安全网） ----
head = '\n'.join(lines[0:HEAD_END])
tail = '\n'.join(lines[TAIL_START-1:])
rebuilt = head
for name, a, b in segments:
    rebuilt += '\n' + '\n'.join(lines[a-1:b])
rebuilt += '\n' + tail
if rebuilt == raw:
    print('✅ 拼接校验通过：切分零丢失，与原文完全一致')
else:
    # 定位首个差异
    for i, (x, y) in enumerate(zip(rebuilt, raw)):
        if x != y:
            print(f'❌ 拼接不一致，首个差异在字符 {i}')
            print('  rebuilt:', repr(rebuilt[max(0,i-40):i+40]))
            print('  raw:    ', repr(raw[max(0,i-40):i+40]))
            sys.exit(1)
    print(f'❌ 长度不一致: rebuilt={len(rebuilt)} raw={len(raw)}')
    sys.exit(1)

# ---- 4) 生成新 index.php 头部列表（供后续手工组装） ----
print('\n=== 新 index.php 应包含的 require 顺序 ===')
for name, a, b in segments:
    print(f"require __DIR__ . '/routes/{name}.php';")
print('\n✅ 切分完成。新 index.php 组装见下一步。')
