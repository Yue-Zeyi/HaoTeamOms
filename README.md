# HaoTeam OMS——号卡极团订单管理系统

面向号卡 / 宽带分销业务的订单管理与 C 端下单系统。后端提供 JSON API，管理端与 C 端 H5 均为独立 SPA，支持多上游渠道账户、支付、风控、AI 推广文案和宝塔一键安装。

## 功能概览

- **C 端商城**：店铺首页、产品筛选、产品详情、在线选号、材料上传、下单、支付、订单查询、客户补照片
- **订单管理**：订单列表 / 详情、推送上游、重提、物流、退款、备注、状态流转
- **产品管理**：手工建品、上游商品导入（可选图片转存）、上下架、批量操作、资料与富文本
- **渠道管理**：一个适配器可配置多个上游账户，独立凭证与回调地址，能力声明式接入
- **支付**：支付宝 / 微信官方通道 + 易支付，多入口路由、签名、回调、退款
- **风控**：下单限购规则引擎、黑名单、人机验证、短信防刷
- **运营**：推广店铺 / 产品海报、销售渠道归因、AI 推广文案、访问统计、数据概览
- **系统**：权限点、操作审计、上游日志、数据清理、AI 对话接口、在线更新、安装向导

## 技术栈

| 层 | 技术 |
|---|---|
| 后端 | PHP 8.2+ / ThinkPHP 8 / MySQL 8.0 |
| 管理端 | Vue 3 / Vite / Arco Design Pro Vue |
| C 端 H5 | Vue 3 / Vite / Vant 4 |
| 部署 | Nginx + PHP-FPM（宝塔），安装向导自动建库 |

## 目录结构

```text
app/                 TP8 后端（admin / h5 / callback / command）
config/              TP8 配置
public/              站点根目录（Nginx 指向这里）
  ├── index.php      后端入口
  ├── index.html     C 端 H5 入口
  ├── site/          C 端构建产物
  ├── manage/        管理端构建产物
  └── storage/       图片资源
web/admin/           管理端源码
web/h5/              C 端源码
database/            在线更新 SQL（update_*.sql，必须幂等）
install/HaoTeamOms.sql  建表 + 初始数据
version.json         版本唯一事实源
version/             部署包 / 更新包存放目录
```

## 环境要求

- PHP **8.2+**，扩展：`pdo_mysql`、`mbstring`、`openssl`、`curl`、`fileinfo`、`json`、`gd`
- MySQL **8.0**（InnoDB / utf8mb4）
- Node.js 18+（仅源码构建需要）

## 本地开发

```bash
composer install

# 后端
php think run --host 127.0.0.1 --port 8300

# 管理端（Vite 代理 /admin 到 8300）
cd web/admin && npm install && npm run dev

# C 端（Vite 代理 /h5 到 8300）
cd web/h5 && npm install && npm run dev
```

首次使用将站点根指向 `public/`，访问 `http://127.0.0.1:8300/install/` 按向导建库并设置管理员密码。

## 生产部署（宝塔）

1. 上传完整部署包到站点目录并解压，运行目录设为 **`public/`**
2. 配置伪静态（宝塔「ThinkPHP」模板；**本项目已按此规则验证**）：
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

   > 不要使用 `try_files $uri $uri/ /index.html`，否则 `/manage`、`/admin`、`/h5` 都会被回落到 C 端页面，登录报「响应格式异常」。
   >
   > 也不建议直接套用 `try_files $uri $uri/ /index.php?$query_string`：宝塔默认 PHP 配置没有 `fastcgi_split_path_info`，ThinkPHP 拿不到 PATH_INFO，`AdminSpa` 会把 API/管理端请求误判成根路径并返回 C 端 `index.html`。上面的 `?s=$1` 形式在宝塔环境实测正常。
3. 赋予写权限：
   ```bash
   chmod -R 755 runtime public/storage
   chown -R www:www runtime public/storage
   ```
4. 访问 `https://你的域名/install/` 完成安装（自动生成 `.env`、随机密钥、安装锁）
5. 登录 `/manage/`，在「系统设置」配置 `site_url`、品牌、客服、支付、存储等
6. 在宝塔「计划任务 → Shell 脚本」添加后台「关于系统 → 定时任务」中复制的 5 条命令：

   | 任务 | 频率 |
   |---|---|
   | `product:offline` | 每分钟 |
   | `product:sync` | 每天 4:00 |
   | `data:clean` | 每天 3:00 |
   | `notify:dispatch` | 每分钟 |
   | `notify:report --type=daily` | 每天 9:00 |

   每张任务卡片都可直接复制包含站点路径与日志重定向的完整命令。

> 部署包位于 `version/`，包含 `vendor`、前后台构建产物、`install/` 与安装向导；不包含 `.env`、`install.lock`、`runtime` 日志和用户传图片。

## 在线更新

后台「系统设置 → 关于系统 → 更新源设置」填写一个公开更新源目录（COS / OSS / CDN / Nginx 均可），程序读取 `manifest.json` 并下载全量更新包：

1. 构建前后台
2. 生成更新包与清单：
   ```bash
   php scripts/make-update-package.php 1.1.0 --build=20261201 --changelog="本次更新内容"
   ```
3. 把 `version/HaoTeamOMS_update_v1.1.0_20261201.zip` 与 `version/manifest.json` 一起上传到更新源目录
4. 客户站「关于系统 → 立即更新」

更新会先备份代码和数据库，再全量覆盖程序，并执行 `database/update_*.sql`。SQL 必须幂等（重复执行不报错），规范见 `database/README.md`。升级保留 `.env`、`install/install.lock`、`runtime` 和用户上传图片。

## 已支持上游

卡业联盟（kaye）、敢探号（gantanhao）、172（haoka172）、极团（jituan）、广梦云（guangmeng）、天号城（tianhaocheng）、号氪云（haokeyun）、云号卡（yunhaoka）、号易（haoyi）。

新增上游只需实现 `app/service/channel/ChannelInterface` 并在 `ChannelManager::ADAPTERS` 注册，业务层无需改动；能力通过 `capabilities()` 声明。

## 安全说明

- `.env`、安装锁、运行时日志与用户上传图片不纳入版本控制
- 身份证敏感信息加密存储，照片通过不可猜测的随机 URL 提供给上游
- 后台按权限点控制，敏感操作写入审计日志
- 生产环境请使用 HTTPS，并及时修改初始管理员密码

## License

本项目为私有业务系统，未附带开源许可证。未经授权请勿用于商业分发。
