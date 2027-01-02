# 安装部署

::: tip 适用场景
全新服务器首次安装。推荐直接下载 GitHub Releases 的**完整运行时包**（已包含 `vendor` 依赖与前端构建产物），在宝塔面板中按本文步骤部署，不需要在服务器安装 Composer / Node.js。
:::

## 环境要求

| 项 | 要求 |
|---|---|
| 服务器 | 2 核 2G 以上云服务器即可；系统推荐 Ubuntu 22.04 / Debian 12 / AlmaLinux 9 等主流 64 位 Linux |
| PHP | **≥ 8.2**（推荐 8.3 / 8.5） |
| PHP 扩展 | 必需：`pdo`、`pdo_mysql`、`mbstring`、`json`、`openssl`、`curl`、`fileinfo`、`session`；建议开启：`gd`、`zip` |
| 数据库 | **MySQL 8.0**，InnoDB，字符集 `utf8mb4` |
| Web | Nginx（宝塔面板一键环境即可），运行目录指向 `public/` |
| 端口 | 放行 `80` / `443`（安全组与宝塔防火墙都要放行） |
| 域名 | 已解析到服务器公网 IP；国内服务器需完成 ICP 备案 |
| 网络 | 服务器可访问外网：安装时需连接授权中心（`https://omslicense.haokajituan.com`）完成授权激活 |
| HTTPS | 不强制，但企业微信扫码登录、聊天侧边栏与微信支付强制要求 HTTPS，建议正式运营全站 HTTPS |

::: info 需要准备的两样东西
1. **授权编号**：默认安装包使用作者维护的授权中心，安装向导会要求填写。可在[授权模块与自建授权中心](/guide/license)查看获取方式或自建方案。
2. **授权域名**：只填纯主机名（如 `oms.example.com`），不要带 `https://`、端口或路径；子域名需要单独授权。
:::

---

## 一、宝塔面板准备

### 1. 安装运行环境

1. 安装宝塔 Linux 面板并登录后台。
2. 进入 **软件商店**，安装以下三个软件：

| 软件 | 版本要求 | 说明 |
|---|---|---|
| Nginx | 1.22 及以上 | 宝塔默认会装 |
| MySQL | **8.0** | 不要选 5.7；字符集统一 `utf8mb4` |
| PHP | **8.2 及以上**（推荐 8.3 / 8.5） | 建议同时安装，便于切换 |

3. 在宝塔 **终端** 确认各软件状态：

```bash
nginx -v
mysql -V
/www/server/php/83/bin/php -v      # 把 83 换成你安装的 PHP 版本目录
```

### 2. 检查 PHP 扩展

进入 **软件商店 → PHP 8.x → 安装扩展**，确认已安装：

- **必需**（安装向导环境检测会逐项检查）：`pdo`、`pdo_mysql`、`mbstring`、`json`、`openssl`、`curl`、`fileinfo`、`session`
- **建议**（商品图文生成、导出/压缩包等能力依赖）：`gd`、`zip`

可在终端一次性核对：

```bash
/www/server/php/83/bin/php -m | grep -Ei 'pdo|mysql|mbstring|openssl|curl|fileinfo|session|gd|zip'
```

`pdo`、`session`、`openssl` 等通常是 PHP 内置扩展，只需确认 `pdo_mysql`、`fileinfo`、`gd`、`zip` 已启用。

### 3. PHP 配置建议

进入 **软件商店 → PHP 8.x → 配置修改**（或 **配置** → `php.ini`），建议调整：

```ini
memory_limit = 256M
upload_max_filesize = 20M
post_max_size = 20M
max_execution_time = 300
```

- 材料照片、商品详情图会通过表单上传，上传限制过小会导致「照片上传失败」。
- 数据导出、上游全量导入、在线更新属于耗时任务，执行时间建议不低于 300 秒。
- 时区保持 `Asia/Shanghai`（系统代码内部会强制设置时区，无需额外配置）。

---

## 二、创建站点与数据库

### 1. 添加站点

1. 进入宝塔 **网站 → 添加站点**。
2. 填写：

| 字段 | 填写内容 |
|---|---|
| 域名 | 你的正式域名，如 `oms.example.com` |
| 根目录 | `/www/wwwroot/oms`（可自定义，后文统一以此为例） |
| FTP | 不创建 |
| 数据库 | 选择「MySQL」，字符集 `utf8mb4`，记录下**数据库名、用户名、密码** |
| PHP 版本 | **8.2 及以上** |

> 也可以在 **数据库 → 添加数据库** 单独创建。数据库名只允许字母、数字、下划线；**不要使用已存在业务数据的库**，安装向导检测到库中已有 `orders` 表会直接中止，避免误覆盖。

### 2. 设置运行目录

ThinkPHP 的唯一入口在 `public/index.php`，**必须把运行目录指向 `public/`**：

1. 进入站点设置 → **网站目录**
2. 「网站目录」保持 `/www/wwwroot/oms`
3. **运行目录**选择 `/public`，保存
4. 关闭「防跨站攻击（open_basedir）」，或确认其允许范围包含整个项目目录 `/www/wwwroot/oms/`。若开启且只限制在 `public/`，PHP 会读不到上级的 `.env`、`app/`、`vendor/`，表现为 500 或安装环境检测异常

### 3. 配置 Nginx 伪静态与安全规则

#### 3.1 伪静态（必填）

进入站点设置 → **伪静态**，填入 ThinkPHP 规则并保存（对应站点配置文件 `server { }` 内的 `location /`）：

```nginx
location / {
    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php?s=$1 last;
        break;
    }
}
```

::: warning 不要用 `try_files ... /index.php?$query_string`
宝塔默认 PHP 配置通常没有 `fastcgi_split_path_info`，用 `try_files` 写法拿不到 PATH_INFO，ThinkPHP 会把未命中路由当成根路径，表现为后台登录「响应格式异常」或 API 404。请使用上面的 `?s=$1` 写法。
:::

#### 3.2 伪静态之外的 Nginx 要点

- 默认文档：确保 `index.php` 在 `index.html` 之前（宝塔默认通常已是 `index.php index.html`）。
- **不要**在 `public/` 下放 `robots.txt` / `sitemap.xml` 静态文件：它们由系统动态生成，Nginx 优先命中静态文件会导致店铺与商品信息长期不更新。
- SPA 的 history 路由回落由后端中间件自动处理（`/manage/*`、`/site/*`、`/m/*`、`/wecom/*`），无需在 Nginx 额外写 try_files。

#### 3.3 安全头与材料照片访问控制

站点设置 → **配置文件**，在 `server { }` 内加一行（把路径换成你的实际站点根目录）：

```nginx
include /www/wwwroot/oms/install/nginx-security.conf;
```

`install/nginx-security.conf` 已包含：

- 基础安全响应头：`X-Content-Type-Options`、`X-Frame-Options`、`Referrer-Policy`、`Permissions-Policy`
- 管理端 / C 端入口的 `Content-Security-Policy`（`frame-ancestors`）
- **禁止直接读取材料照片目录**：`/storage/photos/` 与 `/storage/photos_tmp/` 返回 403（照片只允许经 `/media/photo?p=&e=&sig=` 签名网关访问）
- 注释掉的「禁止公网访问 `/install/`」片段（安装完成后启用）

::: tip 首次安装时
该文件中的 `/install/` 禁用段默认是注释状态，首次安装不要打开；安装完成后再启用：

```nginx
location ^~ /install/ {
    deny all;
    return 404;
}
```
:::

#### 3.4 静态资源缓存（可选）

前后台资源文件名带 hash，可长缓存；HTML 由后端返回 `no-cache`，不要给 HTML 配长缓存：

```nginx
location ~* ^/(site|manage|m|wecom)/assets/ {
    expires 365d;
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
}
```

> Nginx 子 `location` 里一旦写了 `add_header`，会覆盖父级 `server` 的 `add_header`。如果用了安全头，请把安全头一并复制进该 location，或直接不单独为 assets 配缓存块。可同时开启 gzip：

```nginx
gzip on;
gzip_comp_level 5;
gzip_min_length 1k;
gzip_types text/plain text/css application/javascript application/json application/xml image/svg+xml;
```

### 4. 配置 HTTPS

正式运营建议配置 HTTPS：

1. 站点设置 → **SSL** → 选择 Let's Encrypt 免费证书或上传已有证书，保存并开启「强制 HTTPS」。
2. 安装完成并登录后台后，进入 **系统设置 → 基础信息**，把**站点地址 `site_url`** 改成带 `https://` 的完整域名（安装向导会按当前访问地址自动写入，若安装时用的是 HTTP，需要改为 HTTPS）。
3. 企业微信应用的可信域名、聊天侧边栏、微信支付回调都依赖 HTTPS，配置后才能正常使用。

---

## 三、上传并解压部署包

1. 打开 GitHub Releases 页面，下载最新完整运行时包，文件名形如 `HaoTeamOMS_update_v1.3.38_20261231.zip`。
2. 进入宝塔 **文件**，打开站点根目录 `/www/wwwroot/oms`（**不是 `public/` 目录**），上传压缩包并解压。
3. 解压后根目录应直接包含：

```text
app/  config/  database/  install/  public/  vendor/  think  version.json  composer.json ...
```

> 如果解压后多出一层同名文件夹（如 `/www/wwwroot/oms/HaoTeamOMS/...`），请把里面的文件移到 `/www/wwwroot/oms/` 下，保证 `think` 与 `public/` 直接在站点根目录。

4. 设置目录权限与所有者：

```bash
cd /www/wwwroot/oms
chown -R www:www .
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;
chmod -R 775 runtime public/storage install
```

说明：

- 运行目录 `runtime/`、上传目录 `public/storage/`、安装目录 `install/`（写 `install.lock`）和站点根目录（写 `.env`）必须对 `www` 用户可写。
- 不要使用 `chmod -R 777`，`install/` 目录安装完成后需要禁止公网访问。
- 如安装环境检测提示「目录不可写」，优先检查目录所有者是否为 `www`，以及 `open_basedir` 是否限制了上级目录。

---

## 四、运行安装向导

浏览器访问 `http://您的域名/install/`（安装完成后会锁定入口），按四步走完：

### 第 1 步：许可协议

阅读并勾选同意，进入下一步。

### 第 2 步：环境检测

安装向导会自动检查以下项目，全部显示「通过」才能继续：

| 检测项 | 要求 |
|---|---|
| PHP 版本 | ≥ 8.2 |
| 必需扩展 | `pdo`、`pdo_mysql`、`mbstring`、`json`、`openssl`、`curl`、`fileinfo`、`session` |
| 目录可写 | `runtime/`、`public/storage/`、`install/`、站点根目录（写 `.env`） |
| 必要文件 | `install/HaoTeamOms.sql`、`vendor/autoload.php` |

如果某项不通过：扩展未装到 PHP 设置里安装并重载 PHP；目录权限按上一节重新设置；文件缺失检查是否上传了完整包。

### 第 3 步：数据库与管理员配置

填写以下信息：

| 字段 | 说明 |
|---|---|
| 数据库地址 | 宝塔本机数据库一般填 `127.0.0.1` |
| 端口 | 默认 `3306` |
| 数据库名 | 宝塔创建的数据库名（或新名字，安装程序会在有权限时自动创建；只允许字母、数字、下划线） |
| 用户名 / 密码 | 宝塔数据库页面对应的用户名与密码 |
| 授权编号 | 如 `HT-XXXX-XXXX-XXXX-XXXX`，由授权方提供 |
| 授权域名 | **只填主机名**，如 `oms.example.com`；必须与授权时登记的域名完全一致 |
| 管理员密码 | 用于 `admin` 账号；至少 8 位，且同时包含字母和数字 |

点击「开始安装」后，安装程序会依次执行：

1. 向授权中心校验授权并写入 `runtime/license/license.txt`（授权失败不会建库、不写 `.env`）
2. 创建数据库并导入 `install/HaoTeamOms.sql`
3. 写入 `.env`（数据库连接 + 安装时随机生成的 `JWT.KEY`、`IDCARD_AES_KEY`、`IDCARD_HMAC_KEY` + 授权配置）
4. 设置 `admin` 账号密码
5. 写入 `install/install.lock` 并完成安装

::: warning 安装保护机制
- **防覆盖**：目标库已存在 `orders` 表时中止安装，不执行任何建表与写入操作。
- **安装锁**：成功后写入 `install/install.lock`，此后访问 `/install/` 只显示「已安装」。重新安装需手动删除该文件（会清库，务必先备份）。
- **密钥自动生成**：每次安装随机生成 JWT / 身份证加密 / HMAC 密钥，不要复用旧 `.env`。
- **授权网络**：服务器必须能访问授权中心 `https://omslicense.haokajituan.com`；如果自建授权中心，按[授权激活](/guide/license)调整配置。
- **安装失败重试**：如果建表过程中断且库中已有 `orders` 表，安装向导会因防覆盖中止；请先确认并清理该库（或换新库）后再重试。
:::

### 第 4 步：安装完成

页面会列出建库表数、写入 `.env`、设置管理员密码、生成安装锁等结果，点击「进入管理后台」即可。

**安装完成后务必立刻做**：按上一节在 Nginx 配置中启用 `/install/` 禁用规则（或直接重命名目录），避免安装入口被公网访问。

---

## 五、配置定时任务 {#cron}

系统的订单关闭、商品同步、定时下架、通知投递、客服跟进巡检、数据导出、上游全量导入、开放 API 推送/回调、数据清理、授权心跳等全部由一条 `schedule:run` 统一调度，**宝塔里只需要添加一条计划任务**。

1. 进入宝塔 **计划任务 → 添加任务**
2. 任务类型选择 **Shell 脚本**
3. 任务名称填 `HaoTeam OMS 调度`
4. 执行周期选择 **每分钟**
5. 脚本内容填写（**不要带 `* * * * *`**，宝塔界面已经选择了每分钟）：

```bash
su -s /bin/sh www -c 'cd /www/wwwroot/oms && /www/server/php/83/bin/php think schedule:run >> /www/wwwlogs/oms-schedule.log 2>&1'
```

注意：

- 把 `/www/server/php/83/bin/php` 换成你实际使用的 PHP 版本 CLI 路径（如 `/www/server/php/82/bin/php`、`/www/server/php/85/bin/php`）；直接写 `php` 可能指向系统自带旧版本。
- 把 `/www/wwwroot/oms` 换成你的站点根目录。
- **计划任务必须与 Web 使用同一个用户 `www`**。宝塔默认以 `root` 执行计划任务，而 Web 请求以 `www` 执行；两边同时写 `runtime/cache` 会出现 `file_put_contents(...runtime/cache/...): Permission denied`，导致商品同步/导入任务中断。修复：`chown -R www:www runtime && find runtime -type d -exec chmod 775 {} \; && find runtime -type f -exec chmod 664 {} \;`，并确认计划任务用 `www` 执行。
- 日志建议写到 `/www/wwwlogs/oms-schedule.log`，避免 root 创建的 `runtime/schedule.log` 与 Web 用户争抢权限。
- 保存后点击「执行」手动跑一次，再查看日志确认任务正常：

```bash
tail -n 50 /www/wwwroot/oms/runtime/schedule.log
# 或直接手动执行一次调度
cd /www/wwwroot/oms && /www/server/php/83/bin/php think schedule:run
```

- 完整任务清单与单独排障命令见[定时任务附录](/appendix/cron)。
- `schedule:run` 自带文件锁，上一轮尚未结束时下一轮自动跳过，不会并发堆积；每日固定时间任务支持当日补跑。

---

## 六、首次登录与上线前检查

1. 访问 `https://您的域名/manage/`（HTTP 安装的请改好 HTTPS 后访问）
2. 登录账号 `admin`，密码为**安装向导第 3 步设置的管理员密码**
3. 进入「系统设置 → 基础信息」，确认**站点地址 `site_url`** 是带协议的完整域名（如 `https://oms.example.com`，不能是 `/site` 这类相对路径）
4. 按[上线前配置清单](/guide/setup-checklist)依次配置：修改默认密码 → 创建员工账户并分配权限 → 支付通道 → 上游渠道账户 → 通知与风控 → 存储与数据清理

可访问的入口：

| 入口 | 地址 |
|---|---|
| 管理端 | `https://您的域名/manage/` |
| C 端店铺 | `https://您的域名/site/s/{店铺码}` |
| C 端订单查询 | `https://您的域名/site/query` |
| 移动端管理 | `https://您的域名/m/` |
| 企业微信侧边栏 | `https://您的域名/wecom/` |
| 开放 API 文档 | `https://您的域名/openapi/doc`（密码在后台「开放 API」配置） |
| 安装向导 | `https://您的域名/install/`（安装完成后应禁止公网访问） |

---

## 七、版本更新与备份

### 在线更新（推荐）

1. 升级前先在宝塔 **数据库** 页面备份一次数据库，并备份 `public/storage/`（用户材料照片）
2. 登录后台 → **系统设置 → 关于系统** → 检查更新 → 按提示升级
3. 在线更新包由授权中心验签/校验 SHA256 后安装，自动备份代码与数据库到 `runtime/backup_update/last/`，并执行全部 `database/update_*.sql`
4. 升级不会覆盖 `.env`、`install/install.lock`、`runtime/` 与用户上传目录

### 手动替换部署包（Releases）

- Releases 包与在线更新包同构，都是**完整运行时包**；全新部署直接下载 Releases 包即可，后续可继续跟版本更新建立基线
- 手动覆盖升级前**必须备份数据库与 `public/storage/`**；覆盖时不要删除 `.env`、`install/install.lock`、`runtime/` 与用户上传文件
- 跨版本升级涉及数据库结构变更时，优先使用后台在线更新（会自动执行 `database/update_*.sql`）；若只能手动覆盖，请按 `database/update_*.sql`（幂等脚本）在数据库中执行相应更新，再访问后台确认版本与功能正常
- 手动覆盖后如页面异常，清理 `runtime/cache/` 与 `runtime/temp/` 再刷新

---

## 八、常见问题排查

| 现象 | 可能原因与处理 |
|---|---|
| 访问 `/install/` 提示「系统已安装完成」 | 已存在 `install/install.lock`；如需重装，先备份并删除该文件（会清库） |
| 安装向导环境检测失败 | 对照「第 2 步环境检测」表：补装 PHP 扩展；把 `runtime`、`public/storage`、`install` 与站点根目录属主设为 `www` 且可写 |
| 访问站点 404 / 白屏 | 检查站点运行目录是否为 `/public`；伪静态是否使用 `rewrite ^(.*)$ /index.php?s=$1 last` 写法；`index.php` 是否在默认文档首位 |
| 后台登录提示「响应格式异常」/ API 404 | 伪静态用了 `try_files` 导致 PATH_INFO 丢失，改用本文的 `?s=$1` 规则 |
| 打开安装提示 500 或提示读不到文件 | 检查「防跨站攻击（open_basedir）」是否限制了上级目录；关闭或允许整个站点根目录 `/www/wwwroot/oms/` |
| 安装时授权激活失败 | 服务器无法访问授权中心、或授权域名不一致；核对纯主机名（不含端口/路径/协议），检查服务器 DNS 与出站 443 |
| 上传照片提示失败 / 超过限制 | 调大 PHP `upload_max_filesize`、`post_max_size`（建议 ≥ 20M）；确认 `public/storage/` 对 `www` 可写 |
| 升级后照片打不开 / 403 | 确认 Nginx 已 `include install/nginx-security.conf`（含 `/storage/photos/` 禁止直读与 `/media/photo` 签名访问），并确认升级包含新版 PHP 文件；清 `runtime/cache` |
| 定时任务不执行 | 宝塔计划任务脚本里改用 PHP 绝对路径（如 `/www/server/php/83/bin/php`）、路径与站点一致；手动执行看 `runtime/schedule.log`；检查文件所有者 |
| 企业微信回调 / 扫码登录失败 | 站点域名必须是 HTTPS；`site_url` 配置须与域名一致；确认回调地址、Token、EncodingAESKey 已填到企微后台 |
| 支付回调失败 | 检查 `site_url` 是否带 https 完整域名；支付通道凭证与回调地址配置是否正确；查看系统日志 |
| 卸载重装后仍连旧库 | 删除站点根目录 `.env` 与 `install/install.lock` 后重新访问 `/install/`（先确认旧数据已备份） |

### 部署包目录结构

```text
/www/wwwroot/oms/
├── app/                  # ThinkPHP 8 后端（admin / h5 / callback / openapi / media）
├── config/               # 框架与业务配置
├── database/             # database/update_*.sql 幂等升级脚本
├── install/              # 建表脚本 HaoTeamOms.sql、nginx-security.conf
├── public/               # Web 根目录（运行目录必须指向这里）
│   ├── index.php         # 后端入口
│   ├── index.html        # C 端 H5 首页
│   ├── install/          # 安装向导（安装完成后禁止公网访问）
│   ├── manage/           # 管理端 SPA
│   ├── site/             # C 端 H5 资源
│   ├── m/                # 移动端管理端 SPA
│   ├── wecom/            # 企业微信侧边栏 SPA
│   └── storage/          # 品牌/默认素材与用户上传目录（必须可写）
├── runtime/              # 运行缓存、日志、备份（必须可写）
├── vendor/               # Composer 依赖（运行时包已包含）
├── .env                  # 安装后生成：数据库、密钥、授权配置（严禁泄露）
└── version.json          # 当前版本
```

::: info 授权激活
安装完成后需完成授权激活才能正常使用；默认安装包会在向导第 3 步自动激活，若未激活或需要自建授权中心，见下一章[授权激活](/guide/license)。
:::
