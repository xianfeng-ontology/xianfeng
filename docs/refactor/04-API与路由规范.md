# 04 · API 与路由规范

> **核心命题**：系统配置 `/sysconfig?app=config&app=data&...` 和 `/sc.php?app=config` 两套 URL 并存，`/api/apps` 每次调用自动创建磁贴，`/api/appframe/lifecycle` 和 `/api/appframe/delete` 功能重叠——路由混乱是 bug 的温床。

---

## 一、反面案例

### 1.1 自动创建磁贴的副作用

```php
// index.php 中 /api/apps 的"自动创建"逻辑
$cnt = (int) db()->query("SELECT count(*) FROM portal_apps WHERE code = 'reports' OR code = 'RP'")->fetchColumn();
if ($cnt === 0) {
    db()->exec("INSERT INTO portal_apps ... VALUES ('RP', '报表工坊', ...)");
}
```

**问题**：每次调用 `/api/apps` 都检查并自动创建磁贴——删了又长出来、改了代号（`sysconfig`→`SC`）后旧代号不再匹配、查询接口不该有写操作。

**教训**：GET 请求**永远不该有副作用**。磁贴管理是独立的操作。

### 1.2 重复路由

```
/sysconfig?app=config     ← portal_apps 磁贴 url
/sc.php?app=config        ← 失败的替代方案
```

两套 URL 指向同一功能，改成 `SC` 代号后 `/sysconfig` 重定向到 `/sc.php`，然后 `sc.php` 因 `form_meta` 表不存在崩溃，最后用备份恢复。

### 1.3 路由冲突

```php
// /api/evolve 同时匹配两个路由
if ($path === '/api/evolve' && $method === 'POST') { ... }
if ($path === '/api/evolve/status' && $method === 'GET') { ... }
```

当 `/api/evolve/status` 的 `AutoEvolve` 类因缺少 `RelationEngine` 而崩溃时，错误信息模糊（"Class not found"），难以定位——因为路由分发是按 `$path` 严格相等的字符串匹配，没有统一错误处理。

---

## 二、正确规范

### 2.1 URL 设计

| 类型 | 模式 | 示例 |
|------|------|------|
| 页面 | `/名词` 或 `/动词-名词` | `/logs` `/app-wizard` `/sysconfig` |
| 页面子页签 | `?tab=名称` | `/logs?tab=event` |
| REST API | `/api/资源` | `/api/apps` `/api/models` |
| 资源操作 | `/api/资源/操作` | `/api/appframe/save` `/api/appframe/lifecycle` |
| 引擎代理 | `/api/engine/引擎名/资源` | `/api/engine/plm/recipes` |

```php
// ✅ 正确：页面用 ?tab 区分内容
/logs?tab=event
/logs?tab=query
/sysconfig?app=config
/sysconfig?app=data

// ❌ 错误：不同页面用不同路径
/logs-event.php
/logs-query.php
/sc-config.php
/sc-data.php
```

### 2.2 请求方法语义

| 方法 | 用途 | 约束 |
|------|------|------|
| GET | 读取数据 | **绝不修改数据**（不 INSERT/UPDATE/DELETE） |
| POST | 创建/修改/删除 | 需要 CSRF 或 session 验证 |
| PUT | 全量更新 | 可选 |
| DELETE | 删除 | 可选 |

### 2.3 统一响应格式

```json
// ✅ 成功
{ "ok": true, "data": {...}, "list": [...], "count": 42 }

// ✅ 失败
{ "ok": false, "error": {"code": "NOT_FOUND", "message": "APP 不存在"} }

// ❌ 不一致（我们的旧代码）
{ "ok": true, "apps": [...] }     // 有时用 apps
{ "ok": true, "list": [...] }     // 有时用 list
{ "ok": false, "error": "xxx" }   // 有时是字符串
{ "ok": false, "error": {"code":"x","message":"x"} }  // 有时是对象
```

**新规范**：失败时 `error` 统一为对象 `{"code": "CODE", "message": "人类可读信息"}`。

### 2.4 权限中间件

```php
// ✅ 每个路由入口统一权限校验
function requireAuth(): array {
    $me = $_SESSION['portal_user'] ?? null;
    if (!$me) { json_out(['ok'=>false, 'error'=>['code'=>'AUTH','message'=>'未登录']]); exit; }
    return $me;
}

function requireAdmin(): array {
    $me = requireAuth();
    if (($me['role'] ?? '') !== 'admin') {
        json_out(['ok'=>false, 'error'=>['code'=>'FORBIDDEN','message'=>'仅管理员']]); exit;
    }
    return $me;
}
```

### 2.5 路由注册表（避免字符串散落）

```php
// routes.php — 集中管理所有路由
return [
    // 页面路由
    'GET /'              => 'pages/desktop.php',
    'GET /logs'          => 'pages/logs.php',
    'GET /app-wizard'    => 'pages/wizard.php',
    'GET /sysconfig'     => 'routes/sysconfig.php',
    
    // API 路由
    'GET  /api/apps'              => 'routes/apps_list.php',
    'POST /api/appframe/save'     => 'routes/appframe_save.php',
    'POST /api/appframe/lifecycle'=> 'routes/appframe_lifecycle.php',
    'GET  /api/sso-ticket'        => 'routes/sso_ticket.php',
    'GET  /api/evolve/status'     => 'routes/evolve_status.php',
    'POST /api/evolve'            => 'routes/evolve_run.php',
];
```

### 2.6 SQL 注入防护（血的教训）

我们在 `RelationEngine.php` 和 `AutoEvolve.php` 中有 4 处 SQL 拼接：

```php
// ❌ 旧代码
$domain = $pdo->query("SELECT domain FROM meta_entity WHERE code='$entity'")->fetchColumn();
$acts = (int) $pdo->query("SELECT COUNT(*) FROM query_log WHERE user_name='$u'")->fetchColumn();

// ✅ 修正后
$st = $pdo->prepare("SELECT domain FROM meta_entity WHERE code=?");
$st->execute([$entity]);
$domain = $st->fetchColumn();
```

**铁律**：100% 使用 prepared statement。零容忍拼接。

---

## 三、重构检查清单

- [ ] GET 请求无副作用（不 INSERT/UPDATE/DELETE）
- [ ] 所有 API 返回 `{"ok":true/false, ...}` 格式
- [ ] 错误信息统一为 `{"code":"CODE","message":"..."}` 对象
- [ ] 路由集中注册（一个数组或文件管理全部路径）
- [ ] 权限校验统一为 `requireAuth()` / `requireAdmin()`
- [ ] 页面子内容用 `?tab=` 区分，不用独立路径
- [ ] 100% prepared statement，零 SQL 拼接
- [ ] 无自动创建的副作用逻辑
