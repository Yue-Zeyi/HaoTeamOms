# HaoTeam OMS——号卡极团订单管理系统

面向号卡 / 宽带 / 设备销售的一体化订单系统：后端纯 JSON API，管理端与 C 端 H5 各自独立 SPA，支持多上游渠道账户、在线支付、下单风控、订单跟进、推广海报与宝塔一键安装。

**当前版本：`1.2.4`**（版本号唯一事实源为根目录 `version.json`）

## 产品形态

| 类型 | 说明 |
|---|---|
| 号卡 | 流量卡 / 语音卡，支持在线选号、三照或自定义材料、上游推送 |
| 宽带 | 单宽 / 融合宽带，独立速率与附加说明，支持上门安装流程 |
| 设备 | 随身 WiFi / 路由器等，无身份证与选号，发货即完成 |

## 功能概览

- **C 端商城**：店铺首页、多维筛选、产品详情、在线选号、材料上传、下单、支付、订单查询、客户自助补照片
- **商品素材**：后台「图文预览」按产品数据生成主图 / 详情长图，一键落图替换；C 端只展示已生成图片
- **订单管理**：列表 / 详情、推送上游、重提、物流、退款、备注、状态流转、超时未支付自动关闭
- **订单跟进**：客服工作台、可配置跟进节点与流程、逾期与待分配提醒，防漏单
- **产品管理**：手工建品、上游商品导入（可选图片转存）、上下架、定时下架、批量操作、富文本详情
- **渠道管理**：一个适配器可配多个上游账户，凭证按 schema 动态渲染，独立回调地址与能力声明
- **支付**：支付宝 / 微信官方通道 + 易支付，多入口路由、签名、回调、退款
- **风控**：限购规则引擎、黑名单、人机验证（PoW / 极验 / 阿里云 / 腾讯云）、短信防刷
- **运营**：推广店铺 / 产品海报、销售渠道归因、AI 推广文案、访问统计、经营数据概览
- **消息**：站内通知、邮件、Webhook，按事件与收件人配置
- **系统**：权限点、操作审计、上游日志、数据清理中心、在线更新、安装向导

## 技术栈

| 层 | 技术 |
|---|---|
| 后端 | PHP 8.2+ / ThinkPHP 8 / MySQL 8.0（InnoDB / utf8mb4） |
| 管理端 | Vue 3 / Vite / Arco Design Pro Vue |
| C 端 H5 | Vue 3 / Vite / Vant 4 |
| HTTP | Guzzle 7（渠道、支付、云存储统一走 `HttpFactory`） |
| 部署 | Nginx + PHP-FPM（宝塔），安装向导自动建库 |

## 目录结构

```text
app/                    TP8 后端
  ├── admin/            管理端 API（/admin）
  ├── h5/               C 端 API（/h5）
  ├── callback/         支付 / 渠道 / 物流回调（/callback）
  ├── command/          命令行任务（schedule:run、data:clean 等）
  ├── service/          业务服务（订单、渠道适配器、支付、风控、存储…）
  └── middleware/       鉴权、权限、SPA 回落、店铺门禁
config/                 TP8 配置
database/               在线更新 SQL（update_*.sql，必须幂等）
install/HaoTeamOms.sql  建表 + 初始数据
public/                 站点根目录（Nginx 指向这里）
  ├── index.php         后端入口
  ├── index.html        C 端 H5 入口
  ├── site/             C 端构建产物
  ├── manage/           管理端构建产物
  ├── storage/          图片与静态资源
  └── install/          安装向导（安装完成后可禁访问）
web/admin/              管理端源码
web/h5/                 C 端源码
scripts/                构建与发布脚本
version/                部署包 / 更新包存放目录（压缩包不入 Git）
version.json            版本唯一事实源
```

## API 前缀

| 前缀 | 用途 |
|---|---|
| `/admin/*` | 管理端 API（JWT + Token 版本校验 + 权限点） |
| `/h5/*` | C 端 API（店铺会话 Cookie + 限频） |
| `/callback/*` | 支付、渠道、物流回调（按上游约定应答，幂等） |

统一响应信封 `{code, msg, data}`；失败同时返回真实 HTTP 状态。列表接口统一 `list`、`page`、`pageSize`。

## 环境要求

- PHP **8.2+**，扩展：`pdo_mysql`、`mbstring`、`openssl`、`curl`、`fileinfo`、`json`、`gd`
- MySQL **8.0**
- Node.js 18+ 与 pnpm（仅源码构建需要）
- Composer 2

## 本地开发

```bash
composer install

# 后端（默认 8300）
php think run --host 127.0.0.1 --port 8300

# 管理端（Vite 代理 /admin 到 8300）
cd web/admin && pnpm install && pnpm run dev

# C 端（Vite 代理 /h5 到 8300）
cd web/h5 && pnpm install && pnpm run dev
```

首次使用把站点根指向 `public/`，访问 `http://127.0.0.1:8300/install/`：
许可协议 → 环境检测 → 数据库配置 → 设置管理员密码（默认账号 `admin`，密码至少 8 位且含字母和数字）→ 完成。

## 生产部署（宝塔）

1. 上传完整部署包到站点目录并解压，**运行目录设为 `public/`**
2. 配置伪静态（宝塔「ThinkPHP」模板；本项目按此规则验证）：

   ```nginx
   location ~* (runtime|application)/ {
       return 403;
   }
   location / {
       if (!-e $request_filename) {
           rewrite ^(.*)$ /index.php?s=$1 last;
       }
   }
   ```

   > 不要用 `try_files $uri $uri/ /index.html`：`/manage`、`/admin`、`/h5` 会被回落到 C 端页面，登录报「响应格式异常」。
   >
   > 也不建议直接套 `try_files $uri $uri/ /index.php?$query_string`：宝塔默认 PHP 配置没有 `fastcgi_split_path_info`，ThinkPHP 拿不到 PATH_INFO，API 会被误判成根路径并返回 C 端 `index.html`。

3. 写权限：

   ```bash
   chmod -R 755 runtime public/storage
   chown -R www:www runtime public/storage
   ```

4. 访问 `https://你的域名/install/` 完成安装（自动生成 `.env`、随机密钥、安装锁）
5. 登录 `/manage/`，在「系统设置」配置 `site_url`、品牌、客服、支付、存储、微信等
6. 宝塔「计划任务 → Shell 脚本」只需一条统一调度（每分钟）：

   ```cron
   * * * * * cd /站点目录 && php think schedule:run >> runtime/schedule.log 2>&1
   ```

   `schedule:run` 自动处理：定时下架、通知分发、超时关单、数据清理、商品同步、经营日报。物流轨迹订阅按运单计费，不放入自动调度，需要时执行 `php think logistics:subscribe --limit=200`；单任务命令保留用于手动排障。

> 部署包包含 `vendor`、前后台构建产物、`install/` 与建表脚本；不包含 `.env`、`install.lock`、`runtime` 日志和用户上传图片。

## 构建

```bash
# C 端：输出 public/site/ + public/index.html
cd web/h5 && pnpm run build

# 管理端：含 vue-tsc 类型检查，输出 public/manage/
cd web/admin && pnpm run build
```

- 管理端 `index.php` 由 postbuild 生成（no-cache 壳），避免升级后浏览器缓存旧 `index.html` 导致 chunk 404
- 构建产物目录**不要**配置 `emptyOutDir: true`；发版前手动清空 `public/manage/assets`、`public/site/assets` 可避免历史 chunk 进入更新包

## 发布与在线更新

更新包是**完整运行时包**（不是增量包），包含 `app/config/public/vendor/install/route/extend/think/version.json/database`。

```bash
# 推荐：清空旧产物 → 构建前后台 → 校验入口资源 → 生成更新包
php scripts/release-build.php 1.2.4 --build=20261207 --changelog-file=/tmp/changelog.txt

# 仅重新打包（不重新构建）
php scripts/make-update-package.php 1.2.4 --build=20261207 --changelog="本次更新内容"
```

产物：

- `version/HaoTeamOMS_update_v1.2.4_20261207.zip`
- `version/manifest.json`（更新源读取的清单，建议 `Cache-Control: no-cache`）

把 **zip + manifest.json** 上传到「系统设置 → 关于系统 → 更新源设置」填写的公开目录（COS / OSS / CDN / Nginx 均可），客户站即可检查并在线更新。

更新流程：下载 → SHA256 校验 → 解压 → 读包内 `version.json` → 备份代码与数据库 → 全量覆盖 → 执行全部 `database/update_*.sql` → 清缓存。**永不覆盖** `.env`、`runtime/`、`install/install.lock`、`public/storage/{products,photos,photos_tmp}`。

版本规则：`version.json` 是唯一事实源；一个版本只发一次，已发布版本不复用版本号，后续修复进入下一个版本。

## 数据库变更

- 新环境：`install/HaoTeamOms.sql` 必须能完整重建
- 升级：在 `database/` 新增 `update_<版本>_<序号>_<说明>.sql`，**必须幂等**（`information_schema` 判存在 + `PREPARE/EXECUTE`）
- 每次升级会执行包内**全部** update SQL，禁止假设「只执行一次」

## 已支持上游

卡业联盟（kaye）、敢探号（gantanhao）、172（haoka172）、极团（jituan）、广梦云（guangmeng）、天号城（tianhaocheng）、号氪云（haokeyun）、云号卡（yunhaoka）、号易（haoyi）。

新增上游只需实现 `app/service/channel/ChannelInterface` 并在 `ChannelManager` 注册，业务层无需改动；能力通过 `capabilities()` 声明，凭证按 `credentialsSchema()` 动态渲染。

## 安全说明

- `.env`、安装锁、运行时日志与用户上传图片不纳入版本控制
- 身份证 AES 加密 + HMAC 校验；渠道凭证 AES-GCM 加密存储并脱敏展示
- 管理端 JWT 带 `token_version`：改密 / 禁用 / 改权限后旧 Token 立即失效
- 权限点唯一事实源 `app/service/Rbac.php::PERMISSIONS`；写接口在 `AdminRbac::MAP` 登记
- 数据范围：订单与销售渠道支持「只看自己的 / 看全部」两级
- 登录防爆破、IP 熔断、人机验证、短信四道限流
- C 端店铺门禁：店铺码 + HttpOnly 签名 Cookie，接口层统一校验；推广归因只看服务端会话
- 图片回收：删除数据库记录后再清理本地 / 云端文件，云端删除校验域名，系统资源永不删
- 生产环境请使用 HTTPS，并及时修改初始管理员密码

## 常见问题

**后台白屏 / 报 chunk 404**
构建产物与 `index.html` 不匹配。重新构建并确认 `public/manage/index.html` 引用的 assets 存在；浏览器强刷。

**登录报「响应格式异常」**
伪静态误把 `/admin` 回落到 C 端页面，按上文 Nginx 规则使用 `?s=$1`。

**安装页一直提示已安装**
`install/install.lock` 存在。重新安装需手动删除该文件（会清库，谨慎）。

**切换云存储后老图片 404**
不要删除 `public/storage/`。库内存的是 URL，本地相对路径与云端完整 URL 共存，切换驱动无需迁移。

**定时任务不执行**
确认 crontab 中的 PHP 路径可执行，并检查 `runtime/schedule.log`；「关于系统 → 定时任务」有健康检测。

**支付 / 渠道回调收不到**
回调地址由渠道账户的 `callback_token` 生成，需公网可访问（HTTPS 更佳）；可在渠道详情复制回调地址并用上游「测试回调」验证。

## 文档

- `docs/design/` 架构、数据表、部署、客服跟进
- `docs/upstream/` 各上游接口整理
- `docs/pay/` 支付通道接入
- `AGENTS.md` 开发硬规则与踩坑（本地维护，不入 Git）

## License

本项目为私有业务系统，未附带开源许可证。未经授权请勿用于商业分发。
