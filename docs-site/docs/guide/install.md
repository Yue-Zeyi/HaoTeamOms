# 安装部署

::: tip 适用场景
全新服务器首次安装。直接下载 GitHub Releases 完整运行时包，通过宝塔面板与安装向导快速部署，最快当天上线。
:::

## 环境要求

| 项 | 要求 |
|---|---|
| PHP | **≥ 8.2**（推荐 8.3+），需启用 fileinfo、redis 不强制 |
| MySQL | **8.0**，InnoDB，字符集 `utf8mb4` |
| Web | Nginx（宝塔面板一键环境即可） |
| 网络 | 建议配置 HTTPS：企业微信扫码登录、聊天侧边栏强制要求 HTTPS |
| 服务器 | 一台普通云服务器即可，无需额外中间件 |

## 安装步骤

### 1. 下载 Releases 并解压

1. 打开 GitHub Releases 页面，下载最新版本的完整运行时包 `HaoTeamOMS_update_v*.zip`（已包含 `vendor` 依赖与前端构建产物，无需在服务器安装 Composer / Node.js）
2. 在宝塔面板新建站点（PHP 版本选 8.2+，运行目录设置为 `/public`，数据库 MySQL 8.0 utf8mb4）
3. 将压缩包上传到**站点根目录**（不是 `public` 目录）并解压；解压后根目录应直接包含 `app/`、`config/`、`database/`、`install/`、`public/`、`vendor/`、`think`、`version.json` 等
4. 伪静态填入 ThinkPHP 规则并保存：

```nginx
location / {
    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php?s=$1 last;
        break;
    }
}
```

5. 确保站点根目录所有者可写（`www`），`runtime/`、`public/storage/`、`install/` 可写

### 2. 访问安装向导

浏览器打开 `http://您的域名/install/`，按四步走完：

1. **许可协议** — 阅读并同意
2. **环境检测** — 检查 PHP 版本、扩展、目录权限，全部通过才能继续
3. **数据库配置** — 填写宝塔创建的数据库名、用户名、密码
4. **安装完成** — 自动建表、写入配置

::: warning 安全机制
- **密钥自动生成**：安装时随机生成 JWT 与身份证加密密钥并写入 `.env`，不要复用旧值
- **安装锁**：安装成功后写入 `install/install.lock`，此后访问 `/install/` 只显示「已安装」
- **防覆盖**：目标库已存在 `orders` 表时中止安装，不会误伤已有数据
:::

### 3. 首次登录

访问 `https://您的域名/manage/`，使用初始管理员登录：

- 账号 `admin`，密码 `admin123`

::: danger 务必立即修改默认密码
登录后进入右上角账户菜单修改密码。默认密码任何人都能猜到，这是上线的第一道安全底线。
:::

### 4. 配置定时任务

在宝塔「计划任务」添加一条 Shell 脚本（每分钟执行）：

```bash
* * * * * cd /www/wwwroot/站点目录 && php think schedule:run >> runtime/schedule.log 2>&1
```

所有定时任务（订单关单、商品同步、数据清理、通知投递等）由 `schedule:run` 统一调度，详见[定时任务附录](/appendix/cron)。

## 常见安装问题

| 现象 | 处理 |
|---|---|
| 提示「已安装」但想重装 | 手动删除站点根目录 `install/install.lock`（会清空数据库，先备份！） |
| 环境检测不通过 | 按提示安装缺失的 PHP 扩展或调整目录权限 |
| 页面 404 / 白屏 | 检查 Nginx 伪静态是否使用部署包内置的 `install/nginx-security.conf` 示例配置 |

## 版本更新基线说明

- Releases 页面的压缩包与系统在线更新包同构，都是**完整运行时包**；全新部署与后续升级都可以直接使用 Releases 包。
- **如果走版本更新基线**：直接下载 Releases 包一键部署即可作为当前版本基线，后续跟随系统版本更新（后台在线更新或下载新 Releases 包覆盖升级均可），无需重新安装。
- 覆盖升级不会删除 `.env`、`runtime/`、`install/install.lock` 与用户上传目录；升级前建议先备份数据库与 `public/storage`。

::: info 授权激活
安装完成后需完成授权激活才能正常使用，见下一章[授权激活](/guide/license)。
:::
