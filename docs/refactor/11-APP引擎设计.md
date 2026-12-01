# 11 · APP 引擎设计

> **核心命题**：`appframe.php` 是平台最核心的页面——通过 `app_defs` + `app_tabs` 配置自动生成完整的管理页面。能力指纹自动识别、DNA 标签、生命体征、五步元开发法、统一场布局——APP 引擎是"配置驱动零代码"的具象化。

---

## 一、反面案例

### 1.1 SC 改造成 APP 引擎失败

我们试图把系统配置中心注册为 SC APP（app_defs + 6 个页签），用 appframe 渲染。结果：
- sysconfig 的 AI 模型管理 + Agent + chat2api 三个复杂子页签无法简单地映射为 form/report/func 三种 ftype
- appframe 的详情区（右边大块）无法承载 sysconfig 的 1,200 行逻辑
- 强改后老路说"太乱了"，最终用备份恢复

**教训**：APP 引擎适合"表单+列表+报表"三件套的业务场景，不适合已高度定制化的系统管理页面。

### 1.2 页签 ftype 与渲染脱节

当前 appframe 的三种页签类型：

| ftype | 设计意图 | 实际渲染 |
|-------|---------|---------|
| `form` | 数据表单（增删改查） | 有实体时有列表+表单，无实体时显示空状态 |
| `report` | 报表展示 | 如果有 report_id 加载报表，否则显示提示 |
| `func` | AI 智能体推理 | 如果有 agent_code 渲染对话界面，否则提示 |

问题：
- `doc`（文档）和 `dash`（看板）类型虽然在文档中定义了，但 appframe 没有实际渲染逻辑
- `report` 类型在 `report_id=0` 且 `entity` 为空时只显示一行提示，用户不知道这个页签能做什么

### 1.3 能力指纹自动识别不稳定

```php
// appframe 中的自动识别逻辑（简化版）
$autoType = 'data';
if (in_array('report', $ftypes) && !in_array('form', $ftypes)) $autoType = 'report';
elseif (in_array('func', $ftypes)) $autoType = 'smart';
elseif (in_array('doc', $ftypes)) $autoType = 'doc';
elseif (in_array('dash', $ftypes)) $autoType = 'dash';
elseif (count($ftypes) >= 3) $autoType = 'composite';
elseif (in_array('report', $ftypes) && in_array('form', $ftypes)) $autoType = 'composite';
```

问题：
- `composite` 的判断条件互相重叠（`count>=3` 和 `report+form`）
- 新加页签类型时要在 appframe 中维护判断逻辑
- 识别结果没有写入 `app_defs.auto_type` 持久化

---

## 二、正确设计

### 2.1 APP 引擎适用范围

```
✅ 适合 APP 引擎的场景：
  - 标准 CRUD 业务（物料管理、配方台账、客户档案）
  - 报表型业务（库存报表、质量统计、采购汇总）
  - 简单的 AI 推理页签（配方建议、合规检查）

❌ 不适合 APP 引擎的场景：
  - 高度定制化的系统管理页（系统配置、AI 模型池）
  - 需要复杂交互的页面（拖拽设计器、流程审批编辑器）
  - 与外部系统深度集成的页面（SSO 配置、引擎对接）
```

### 2.2 页签类型终版

| ftype | 名称 | 渲染内容 | 数据源 |
|-------|------|---------|--------|
| `form` | 单据数据型 | 左侧列表 + 右侧表单 + 流程状态链 | `entity` → generic_records |
| `report` | 业务报表型 | iframe 加载报表页面 | `report_id` → report_meta |
| `func` | 智能推理型 | AI 对话界面 | `agent_code` → agent_defs |
| `doc` | 文档型 | 富文本编辑器 A4 打印 | `entity` → generic_records (ftype=richtext) |
| `dash` | 看板型 | 图表/指标卡片 | `report_id` → 聚合报表 |

### 2.3 统一场布局规范

```
布局函数：L = F(页签集)

┌────────────────────────────────────────────┐
│ 顶栏：APP 标题 + DNA 标签 + 生命体征徽章     │
├────────┬───────────────────────────────────┤
│ 左栏   │ 右主区                             │
│ 简介   │ ┌───────────────────────────────┐ │
│ + 状态 │ │ 页签栏：form/report/func/...   │ │
│ + 检索 │ ├───────────────────────────────┤ │
│ + 列表 │ │ 内容区（随页签切换）            │ │
│        │ │                               │ │
│        │ ├───────────────────────────────┤ │
│        │ │ 底部：评论 + 流程状态链         │ │
│        │ └───────────────────────────────┘ │
└────────┴───────────────────────────────────┘
```

### 2.4 能力指纹持久化

```php
// appframe 每次渲染时计算 auto_type
// → 同时写入 app_defs.auto_type 持久化
// → 写入 meta_capability.fingerprint

$pdo->prepare("UPDATE app_defs SET auto_type=?, auto_at=? WHERE code=?")
    ->execute([$autoType, date('Y-m-d H:i:s'), $code]);

$pdo->prepare("UPDATE meta_capability SET fingerprint=?, cap_type=?, auto_type=? WHERE app_code=?")
    ->execute([$fingerprint, $capType, $autoType, $code]);
```

### 2.5 五步元开发法落地

在 `app-wizard.php` 中：

1. **实体元** — 选实体 + 数据源引擎（本地/智味/策元）
2. **能力元** — 预览能力指纹 + 选页签 ftype
3. **权限元** — 默认授权（admin 全权）+ 可选附加授权
4. **河流** — 订阅事件（record.save / flow.change）
5. **智能** — 绑定智能体（可选）

创建后自动：
- 写入 `app_defs` → `app_tabs` → `app_grants`
- 自动同步 `portal_apps` 磁贴
- 自动更新 `meta_capability` 指纹
- 状态 = `draft`（需发布才生效）

---

## 三、重构检查清单

- [ ] 五种页签 ftype 全部有渲染逻辑（form/report/func/doc/dash）
- [ ] 能力指纹自动识别结果持久化到 app_defs.auto_type
- [ ] 统一场布局在所有 APP 中一致
- [ ] 五步元开发法每一步有预览和校验
- [ ] APP 创建默认为 draft，需发布才上线
- [ ] 删除 APP 清理所有关联表（app_tabs/app_grants/meta_capability/portal_apps）
- [ ] APP 不适合承载的页面用独立路由（/sysconfig，/ai/models）
- [ ] 引擎标记（engine 列）支持跨引擎 APP
