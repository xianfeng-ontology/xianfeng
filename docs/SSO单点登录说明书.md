# 鲜锋 · SSO 单点登录说明书

> 版本：v2.0 · 签名模式  
> 范围：鲜锋(portal) / 智味(plm) / 策元(ontology) / 铸实(zhushi) / 灵萃(bi)  
> 特征：零数据库写入 · HMAC签名防伪造 · 跨引擎拒绝 · SQLite/PostgreSQL双兼容

---

## 一、架构原理

```
┌─ Portal(8443) ───────────────────────────────────────┐
│                                                        │
│  用户登录 portal → 获得 portal_user session              │
│                                                        │
│  点击引擎磁贴 → GET /api/sso-ticket?engine=plm&url=/xxx │
│    ↓                                                   │
│  SsoService::issueTicket()                              │
│    ① 构建 payload: {username, display, role, ts, ttl}   │
│    ② base64编码 payload                                 │
│    ③ HMAC-SHA256签名 (用该引擎的secret)                  │
│    ④ 返回: /引擎地址/api/v1/sso/login?ticket=xxx&redirect=/xxx │
│                                                        │
│  前端302跳转 ────────────────────────────────────┐      │
└──────────────────────────────────────────────────┤─────┘
                                                   ↓
┌─ 智味(8082) ─────────────────────────────────────┐
│  /api/v1/sso/login?ticket=xxx.signature&redirect=/recipes│
│                                                    │
│  SsoService::verifyTicket('plm', ticket)            │
│    ① 拆分 ticket → payload.signature                │
│    ② 用共享secret重新计算HMAC → 对比签名              │
│    ③ 解码payload → 验证TTL(60s)                     │
│    ④ 验证engine字段 = 当前引擎                       │
│                                                    │
│  验证引擎登录密码 (admin/admin123)                    │
│  创建引擎session → 302跳转 /recipes                  │
└────────────────────────────────────────────────────┘
```

**关键安全特性：**
- Portal 不写任何引擎数据库（纯签名，无需DB连接）
- 每引擎独立 `secret`，ticket 含 `engine` 字段，跨引擎自动拒绝
- HMAC-SHA256 防伪造，即使截获 ticket 也无法篡改
- TTL 60秒过期，防重放攻击

---

## 二、配置文件

**文件位置：** `portal/config/sso.php`

```php
return [
    'enabled' => true,                                    // SSO总开关
    'secret'  => getenv('XF_SSO_SECRET') ?: '默认密钥',    // 环境变量优先
    'ttl'     => 60,                                      // ticket有效期(秒)

    'engines' => [
        // 鲜锋自身
        'portal' => [
            'name'     => '鲜锋',
            'base_url' => 'http://127.0.0.1:8080',
            'db_type'  => 'sqlite',
            'db_path'  => __DIR__ . '/../data/portal.db',
            'secret'   => '共享密钥',
        ],
        // 智味引擎
        'plm' => [
            'name'     => '智味引擎',
            'base_url' => 'http://127.0.0.1:8082',
            'db_type'  => 'sqlite',
            'db_path'  => 'D:/wnmp/WWW/xianfeng/data/plm.db',
            'secret'   => '共享密钥',
        ],
        // 灵萃（PostgreSQL）
        'bi' => [
            'name'     => '灵萃',
            'base_url' => 'http://127.0.0.1:8085',
            'db_type'  => 'pgsql',
            'db_host'  => '127.0.0.1',
            'db_port'  => 5432,
            'db_name'  => 'bi_db',
            'db_user'  => 'bi_user',
            'db_pass'  => '',
            'secret'   => '共享密钥',
            'reserved' => true,     // 预留：未上线时跳过
        ],
    ],
];
```

### 引擎参数说明

| 参数 | 必填 | 说明 | 示例 |
|------|------|------|------|
| `name` | ✅ | 引擎中文名 | `智味引擎` |
| `base_url` | ✅ | 引擎HTTP地址（含端口）| `http://127.0.0.1:8082` |
| `db_type` | ✅ | `sqlite` 或 `pgsql` | |
| `secret` | ✅ | 该引擎的签名密钥 | 生产环境必须为强密钥 |
| `reserved` | | `true`=预留不激活 | |

**SQLite 额外参数：** `db_path` — .db文件绝对路径  
**PostgreSQL 额外参数：** `db_host` `db_port` `db_name` `db_user` `db_pass`

---

## 三、部署步骤

### 3.1 Portal 侧（已有，无需改动）

配置文件 `config/sso.php` 已就位，代码 `core/SsoService.php` 已集成。

API端点：
- `GET /api/sso-ticket?engine=plm&url=/recipes` — 签发签名ticket
- `GET /api/sso/engines` — 查看所有引擎及连接状态

### 3.2 引擎侧（需要添加）

每个引擎需要添加 SSO 登录端点。以智味引擎为例，在 `xianfeng/index.php` 中添加：

```php
// 引擎的 SSO 登录端点
if ($path === '/api/v1/sso/login' && $method === 'GET') {
    $ticket   = (string) ($_GET['ticket'] ?? '');
    $redirect = (string) ($_GET['redirect'] ?? '/');
    
    // 1. 复制 SsoService.php 到引擎的 core/ 目录
    require_once __DIR__ . '/core/SsoService.php';
    
    // 2. 验证 ticket（HMAC签名 + TTL + engine匹配）
    $user = SsoService::verifyTicket('plm', $ticket);
    if (!$user) {
        http_response_code(401);
        exit('SSO ticket无效或已过期');
    }
    
    // 3. 验证引擎登录密码（引擎自身的安全屏障）
    $password = (string) ($_GET['password'] ?? '');
    // 从引擎的 users 表验证密码
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$user['username']]);
    $engineUser = $stmt->fetch();
    if (!$engineUser || !password_verify($password, $engineUser['password'])) {
        // 密码错误 → 显示登录页让用户输入
        // 生产环境：跳转到登录页并预填用户名
        redirect('/login?username=' . urlencode($user['username']) . '&redirect=' . urlencode($redirect));
    }
    
    // 4. 创建引擎 session
    $_SESSION['user'] = [
        'username' => $user['username'],
        'display'  => $user['display'],
        'role'      => $user['role'],
    ];
    
    // 5. 跳转到目标页
    redirect($redirect);
}
```

### 3.3 令牌交换模式（不传密码）

如果不想让密码出现在URL中，使用令牌交换：

```
Portal → 签发 ticket（不含密码）
  → 前端跳转: /api/v1/sso/login?ticket=xxx&redirect=/recipes
  → 引擎验证 ticket 签名 → 如果 engine_user 已存在 → 直接登录
  → 如果用户不存在 → 显示首次授权页 → 用户输入引擎密码 → 创建 engine_user
  → 下次同一用户再来 → 直接登录（无需重复输入密码）
```

### 3.4 生产环境安全加固

```bash
# 1. 设置环境变量覆盖默认密钥
export XF_SSO_SECRET="$(openssl rand -hex 32)"

# 2. 每个引擎使用独立的 secret
# 在 config/sso.php 中为每个引擎设置不同的 secret

# 3. HTTPS only
# 所有 base_url 改为 https://
```

---

## 四、API 参考

### 4.1 签发 ticket

```
GET /api/sso-ticket?engine={引擎标识}&url={目标路径}
```

**响应：**
```json
{
  "ok": true,
  "sso_url": "http://127.0.0.1:8082/api/v1/sso/login?ticket=eyJ1c2Vy...&redirect=%2Frecipes"
}
```

**错误：**
```json
{"ok": false, "error": {"code": "ENGINE", "message": "未知引擎: xxx"}}
{"ok": false, "error": {"code": "SSO", "message": "引擎 xxx 尚未激活"}}
{"ok": false, "error": {"code": "AUTH", "message": "未登录"}}
```

### 4.2 引擎状态

```
GET /api/sso/engines
```

**响应：**
```json
{
  "ok": true,
  "engines": {
    "plm":    {"name": "智味引擎", "base_url": "http://127.0.0.1:8082", "db_type": "sqlite"},
    "bi":     {"name": "灵萃",     "base_url": "http://127.0.0.1:8085", "db_type": "pgsql", "reserved": true}
  },
  "health": {
    "plm":    {"name": "智味引擎", "ok": true,  "url": "http://127.0.0.1:8082"},
    "bi":     {"name": "灵萃",     "ok": true,  "url": "http://127.0.0.1:8085"}
  }
}
```

### 4.3 引擎端验证 ticket

```php
$user = SsoService::verifyTicket('plm', $ticket);
// 成功: ['username'=>'admin', 'display'=>'管理员', 'role'=>'admin', 'engine'=>'plm']
// 失败: null（签名无效/TTL过期/跨引擎）
```

---

## 五、安全边界

| 安全层 | 机制 | 防什么 |
|--------|------|--------|
| 第一层 | Portal session认证 | 未登录用户无法签发ticket |
| 第二层 | HMAC-SHA256签名 | ticket不可伪造、不可篡改 |
| 第三层 | engine字段绑定 | plm的ticket不能用于ontology |
| 第四层 | TTL 60秒 | 截获的ticket快速失效 |
| 第五层 | 引擎端密码验证 | 即使ticket有效，引擎仍有自己的密码屏障 |
| 第六层 | 生产环境HTTPS | 传输加密 |

---

## 六、故障排查

| 现象 | 检查 |
|------|------|
| ticket签发失败 | `config/sso.php` → `enabled: true` |
| 未知引擎 | `engines` 中是否有该引擎的配置 |
| 引擎尚未激活 | 去掉 `reserved: true` |
| 引擎端验证失败 | 确认引擎和Portal使用相同的`secret` |
| TTL过期 | 调大 `ttl` 值（默认60秒） |
| 跨引擎ticket被拒 | 正常行为，每个引擎独立ticket |
