<div align="center">
  <img src="public/storage/brand/logo.png" width="108" height="111" alt="HaoTeam OMS Logo" />
  <h1>HaoTeam OMS · 号卡极团订单管理系统</h1>
  <p><strong>面向号卡 / 宽带 / 设备销售团队的一体化开源订单管理与上游对接平台</strong></p>
  <p>从 C 端店铺下单、支付、风控、上游自动推送、履约回调、客服跟进到数据导出，一套系统完成全流程闭环。</p>
  <p>
    <img src="https://img.shields.io/badge/PHP-%E2%89%A5%208.2-777BB4?logo=php&logoColor=white" alt="PHP >= 8.2" />
    <img src="https://img.shields.io/badge/ThinkPHP-8.x-2F7D32" alt="ThinkPHP 8" />
    <img src="https://img.shields.io/badge/MySQL-8.0-4479A1?logo=mysql&logoColor=white" alt="MySQL 8.0" />
    <img src="https://img.shields.io/badge/Vue-3.x-42B883?logo=vue.js&logoColor=white" alt="Vue 3" />
    <img src="https://img.shields.io/badge/Vant-4.x-1989FA" alt="Vant 4" />
    <img src="https://img.shields.io/badge/Vite-5%20%2F%206-646CFF?logo=vite&logoColor=white" alt="Vite" />
    <img src="https://img.shields.io/badge/Version-v1.3.24-blue" alt="Version" />
    <img src="https://img.shields.io/badge/License-Apache_2.0-blue" alt="Apache-2.0 License" />
  </p>
</div>

## 项目简介

**HaoTeam OMS** 是一套面向公司自营私域团队的订单管理与上游供货对接系统，适用于号卡（流量卡 / 语音卡）、宽带（单宽 / 融合宽带）与设备（随身 WiFi / 路由器等）三类业务。

系统采用前后端分离架构，后端为纯 JSON API，前端拆分为四个独立 SPA：

| 端 | 入口 | 主要使用者 |
|---|---|---|
| 管理端 | `/manage/` | 管理员、运营、客服、财务 |
| C 端下单 H5 | `/site/s/{店铺码}` | 终端客户（微信内打开，无需下载 App） |
| 移动管理端 | `/m/` | 外出或手机办公的运营 / 客服 |
| 企业微信侧边栏 | `/wecom/` | 在企微聊天中处理客户与订单的员工 |

核心特点：

- **开箱即用**：安装向导、建表脚本、权限点、定时任务、支付 / 存储 / 通知 / 上游渠道配置全部内置。
- **全流程闭环**：商品展示 → 下单 → 支付 → 上游推送 → 回调查单 → 履约结算 → 客服跟进 → 数据统计 / 导出。
- **多上游适配器**：内置 10 家上游渠道，支持一个适配器配置多个上游账户；新增渠道只需实现适配器接口并注册。
- **可作上游**：内置开放 API（Open API），可向同行 / 下游系统提供商品、选号、下单、查单、补照片与回调能力，并支持与另一套 HaoTeam OMS 直接对接。
- **私有化部署**：数据与文件完全保存在自己的服务器，默认使用 MySQL + ThinkPHP 命令行任务，不强制依赖 Redis / 消息队列。
- **安全与审计**：权限点细粒度控制、行级数据范围、身份证加密存储、材料照片签名访问、登录防爆破、操作日志与审计日志。

## 界面预览

### 管理端

<p align="center">
  <img src="docs-site/docs/public/shots/admin/dashboard-top.jpg" width="49%" alt="数据概览" />
  <img src="docs-site/docs/public/shots/admin/product-list.jpg" width="49%" alt="产品管理" />
</p>
<p align="center">
  <img src="docs-site/docs/public/shots/admin/order-list.jpg" width="49%" alt="订单管理" />
  <img src="docs-site/docs/public/shots/admin/follow-workbench.jpg" width="49%" alt="订单跟进工作台" />
</p>
<p align="center"><sub>数据概览 · 产品管理 · 订单管理 · 订单跟进</sub></p>

<details>
<summary>展开查看更多管理端截图</summary>
<br />
<p align="center">
  <img src="docs-site/docs/public/shots/admin/sales-list.jpg" width="49%" alt="销售渠道" />
  <img src="docs-site/docs/public/shots/admin/risk-blacklist.jpg" width="49%" alt="风控管理" />
</p>
<p align="center">
  <img src="docs-site/docs/public/shots/admin/setting-site.jpg" width="49%" alt="系统设置 · 基础信息" />
  <img src="docs-site/docs/public/shots/admin/setting-about.jpg" width="49%" alt="系统设置 · 关于系统" />
</p>
<p align="center">
  <img src="docs-site/docs/public/shots/admin/setting-storage.jpg" width="49%" alt="系统设置 · 存储配置" />
  <img src="docs-site/docs/public/shots/admin/log-audit.jpg" width="49%" alt="系统日志" />
</p>
</details>

### C 端 H5 店铺

<p align="center">
  <img src="docs-site/docs/public/shots/h5/shop-home.jpg" width="19%" alt="店铺首页" />
  <img src="docs-site/docs/public/shots/h5/product-detail.jpg" width="19%" alt="商品详情" />
  <img src="docs-site/docs/public/shots/h5/order-create.jpg" width="19%" alt="填写订单" />
  <img src="docs-site/docs/public/shots/h5/share-poster.jpg" width="19%" alt="分享海报" />
  <img src="docs-site/docs/public/shots/h5/query-entry.jpg" width="19%" alt="订单查询" />
</p>
<p align="center"><sub>店铺首页 · 商品详情 · 填写订单 · 分享海报 · 订单查询</sub></p>

> 截图均为系统实际运行画面（演示数据，敏感信息已打码）。

## 核心特性

### 1. 商品中心

- 三类产品统一管理：**号卡（sim）**、**宽带（broadband）**、**设备（device）**
- 支持产品标题、副标题、卖点、运营商、月租、通用 / 定向流量、宽带速率、通话、合约期、年龄限制、佣金 / 结算模式、销售价、归属地说明、配送方式、可发地区 / 禁发区域、材料要求、激活 / 首充 / 发货说明、富文本详情、资费说明、弹窗提示等完整字段
- 产品状态：草稿 / 上架 / 下架，支持定时下架
- **从上游导入**：先拉取上游商品列表，支持关键词与运营商筛选、单条 / 批量导入、导入后状态选择；自动转存图片与富文本图片；多规格商品自动跳过
- 商品克隆、拖拽 / 排序管理、置顶、批量上下架、批量删除
- 商品主图与详情长图按模板自动生成，支持手动替换
- 产品可标记「开放给同行 API」，配置产品级 API 价格 / 佣金，并在开放 API 应用中按渠道单独定价

### 2. 订单与履约

- 订单号格式：`YYMMDD` + 当日序号（如 `261121001`）；提交上游的 `apiOrderId` 固定为系统订单号，**重推不换号**
- 固定推送版本记录 `order_pushes.push_no`，唯一键 `(order_id, push_no)`，完整保留每次推送请求与响应
- 完整订单状态机：主状态（待处理 / 已提交 / 已完成 / 订单失败 / 异常）、推送状态、支付状态、退款状态、发货状态、激活状态、充值状态、号码状态、财务状态
- 订单列表支持**常规 / 详细双模式**、状态统计、大量独立筛选条件与筛选视图保存
- 批量操作：批量重推、批量转交、批量备注、批量改状态、批量归档 / 恢复、批量彻底删除
- 订单详情包含基本信息、产品与推送、回调记录、履约与结算、订单跟进、备注与时间线
- 支持编辑本地字段、切换上游产品重提（自动校验照片要求）、填写物流、标记激活、置为结算、取消、退款、拉黑、归档 / 恢复、彻底删除
- **手动查单**：从订单详情拉取上游最新状态，先预览差异，确认后再落库
- 退款并发保护：`refund_state` 原子抢占，防止重复退款；订单失败 / 退款自动退回开放 API 余额
- 订单来源归因：推广用户 + 销售渠道双色展示，全部由服务端会话写入，前端不可伪造

### 3. C 端 H5 店铺

- **路径化店铺入口**：`/site/s/{店铺码}` 与渠道入口 `/site/s/{店铺码}/c/{渠道码}`；支持每个推广员独立店铺装修，未配置项自动回落主系统
- 商品列表与详情：运营商 / 类型筛选、排序、可发地区判断、材料要求展示、分享海报生成
- **智能填写**：粘贴姓名、手机、身份证、省市区、详细地址自动拆分；本地规则优先，支持百度 NLP 兜底
- **AI 选卡助手**：按用户需求多轮对话推荐产品（后台可开启 / 关闭）
- **在线选号**、三照 / 自定义第四照上传、身份证格式与年龄校验
- 支付：支付宝官方 / 微信支付官方 / 易支付多通道路由，支持免费单
- 订单查询：按手机号查询订单进度、物流、号码、激活与首充信息，支持短信验证策略（可配置）
- **客户照片上传链接**：管理端生成 7 天有效专属链接，客户可自助补传 / 替换材料；不展示旧证件照片，接口按 token + IP 限频
- 入口三层门禁：页面层、签名 Cookie 会话层（`hz_shop`）、接口层 `H5ShopGate`；拒绝公网 IP 字面量直接访问

### 4. 客服跟进

- 统一入口「订单跟进」：**工作台 / 节点库 / 流程配置** 三个 Tab
- 可配置跟进流程与节点：人工节点、等待节点、动作、表单、等待条件、版本管理、流程发布 / 归档
- 工作台 KPI 分组（现在处理、即将到期、逾期、待分配、已完成等），双栏任务队列与订单详情
- 支持认领、完成、延后、跳过、转交、强行完成、提前结束流程
- 节点「强制覆盖旧版本」可将修改同步到已发布流程、在途实例和历史任务（节点类型变更禁止强制覆盖）
- 未配置流程的订单集中提示，支持搜索与分页
- 工作台支持通知深链定位订单，自动还原 KPI 桶与选中任务

### 5. 企业微信与客户管理

- **企业微信扫码登录**、通讯录成员绑定
- 客户联系能力：同步客户、客户标签、员工活码、应用消息通知
- 客户档案：手机号、微信信息、服务人、推广人、标签、备注、绑定历史订单
- 客户转交、重复客户合并、客户专属下单链接
- **企微聊天侧边栏**（独立 SPA `/wecom/`）：查看当前客户、标签、备注、订单、跟进任务，一键发送产品卡片与链接
- 企微回调事件与消息投递支持失败重试和补偿任务

### 6. 销售渠道与数据统计

- 销售渠道：渠道名称、唯一标识码、平台、负责人、状态；推广链接使用 `/site/s/{shop}/c/{channel}`
- 渠道与员工业绩统计：累计订单、本月订单、本月佣金、转化 / 转化率等
- 账户业绩分析抽屉：**推广业绩**与**跟进业绩**分开统计，支持按日 / 月维度查看，最长 366 天
- 数据概览：订单量、支付金额、佣金、客户数、访问统计、产品 / 渠道排行
- 访问统计按日聚合，支持店铺 / 商品访问与转化分析

### 7. 数据导出中心

- 统一一级菜单「数据导出」，所有导出任务集中管理
- 支持 CSV / XLSX（内置流式 XLSX 生成，兼容大数据量）
- 多维筛选：时间字段与快捷范围、推广账户 / 员工、销售渠道、上游渠道、服务人、产品类型、运营商、产品、状态类与业务类字段
- 字段白名单按分组勾选，支持全选 / 清空 / 恢复默认
- 汇总维度：不汇总、推广账户、销售渠道、上游渠道、服务人、产品、主状态、日期
- **后台异步任务**：创建后排队执行，不阻塞页面；支持任务记录、下载、失败重试、删除
- **默认脱敏**：姓名、手机号、身份证、详细地址脱敏；明文导出需 `export.pii_full`，身份证明文另需 `order.idcard.reveal`
- CSV 防公式注入；导出文件存放在 `runtime/export/`，仅创建者本人可下载

### 8. 开放 API（作为上游）

系统内置面向同行 / 下游系统的开放 API，可独立管理 API 应用、密钥、权限范围、预充值余额、产品定价与调用日志。

- **接口前缀**：`/openapi/v1/*`
- **鉴权**：请求头 `X-App-Key` / `X-Timestamp` / `X-Nonce` / `X-Signature`
  - 签名串：`POST + "\n" + REQUEST_PATH + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + sha256(rawBody)`
  - `X-Signature = HMAC-SHA256(AppSecret, canonical)`（十六进制小写）
  - 支持时间窗口校验、nonce 防重放、IP 白名单、应用级每分钟限频
- **独立 API 应用**：`open_api_clients`，每个应用自动关联一条专属销售渠道用于订单归因

| 能力 | 接口 |
|---|---|
| 连通性测试 | `POST /openapi/v1/ping` |
| 产品列表 / 详情 | `POST /openapi/v1/products` |
| 在线选号 | `POST /openapi/v1/products/numbers` |
| 提交订单 | `POST /openapi/v1/orders/create` |
| 订单查询（单次 ≤50 单） | `POST /openapi/v1/orders/query` |
| 补传 / 替换材料照片 | `POST /openapi/v1/orders/photos` |

- **事件回调**：`order.updated` 订单状态 / 履约变化，`product.status_changed` 商品上下架变化
  - 请求头：`X-OpenApi-Event` / `X-OpenApi-Timestamp` / `X-OpenApi-Nonce` / `X-OpenApi-Signature` / `X-OpenApi-Delivery`
  - 签名：`HMAC-SHA256(AppSecret, timestamp + "\n" + rawBody)`
  - 应答：纯文本 `OK` 或 JSON `{"code":0}`；失败按 1m / 5m / 15m / 30m / 1h… 指数退避重试，最多 8 次
- **在线接入文档**：`/openapi/doc`（访问密码在后台「开放 API」中配置）
- **单应用数据分析**：请求量、成功率、订单量、支付金额、佣金、产品贡献、接口质量、回调统计、趋势图

### 9. 支付、通知与 AI

- **支付通道**：易支付、支付宝官方、微信支付官方；后台按入口（支付宝 / 微信）配置启用通道、商户凭证、多通道路由；回调验签与幂等；失败 / 退款自动处理
- **消息通知**：站内通知、邮件、Webhook（企业微信 / 钉钉群机器人等）、企业微信应用消息；全局默认订阅 + 个人覆盖；失败指数退避重试
- **AI**：AI 选卡助手、AI 推广文案 / 商品文案生成；接口可配置、可测试；未配置或调用失败不阻塞下单
- **物流**：支持快递物流轨迹订阅与回调，订单详情可查看物流信息

### 10. 权限、安全与风控

- **无角色表权限模型**：`admins.is_super` + `admin_permissions` 直接绑定权限点；权限点字典集中在 `app/service/Rbac.php`
- **行级数据范围**：订单、客户、销售渠道可按推广人 / 负责人隔离；`*.view.all` 查看全站数据
- **JWT + token_version**：改密、禁用、改权限、改超管标记时旧 Token 立即失效；支持免登录配置
- **登录防护**：账号锁定、IP 熔断、失败后要求人机验证；账号不存在也执行伪校验，防枚举时序攻击
- **人机验证适配器**：PoW（默认无感）/ 极验 / 阿里云 / 腾讯云
- **敏感数据保护**：身份证 AES-256-GCM 加密存储 + HMAC 检索；渠道 / 支付 / 存储 / 通知凭证加密或脱敏；日志敏感字段脱敏
- **材料照片安全**：本地照片只经 `/media/photo?p=&e=&sig=` 签名网关访问，Nginx 禁止直读 `storage/photos*`；上游取图使用 30 天签名 URL
- **风控**：黑名单（手机 / 身份证 / IP）、限购规则引擎（手机号 / 身份证 / IP / 设备 / 时间段等维度）、命中记录、拦截 / 人机验证动作
- **审计日志**：登录、订单操作、权限变更、设置修改、导出、图片清理、渠道操作等关键动作留痕
- **内容安全**：富文本白名单清洗、CSV 公式注入防护、全站 PDO 参数绑定
- **图片清理**：孤儿图片回收，删前查全库引用；仅自动删除本地无引用文件，云端对象不自动删除

### 11. 存储与系统运维

- **图片存储**：本地磁盘 / 阿里云 OSS / 腾讯云 COS / 七牛云 Kodo；URL 自寻址，切换驱动不删除历史本地文件、无需迁移
- **数据清理中心**：渠道日志、审计日志、ApiZes 日志、订单事件、推送记录、验证记录、材料照片、孤儿文件等保留策略后台可配；支持预览、单类型清理、定时调度；错误级审计日志与每单最新推送记录永不自动删除
- **安装向导** `/install/`：原生 PDO 独立运行，四步完成环境检测、数据库配置、初始化与安装锁
- **统一调度**：`php think schedule:run` 统一管理订单关闭、商品同步 / 定时下架、通知投递、跟进巡检、导出执行、开放 API 推送与回调、数据清理等任务
- **在线更新 / 版本管理**：版本号唯一事实源 `version.json`，更新包为完整运行时包，支持数据库升级、备份与回滚

## 技术架构

### 技术栈

| 层次 | 技术 |
|---|---|
| 后端框架 | PHP ≥ 8.2、ThinkPHP 8、Think ORM、Composer |
| 数据库 | MySQL 8.0（InnoDB、utf8mb4） |
| 管理端 | Vue 3、TypeScript、Vite、Arco Design Pro Vue、Pinia、ECharts |
| C 端 H5 | Vue 3、Vant 4、Vite、Axios |
| 移动端管理端 | Vue 3、Vant 4、Pinia、Vite |
| 企微侧边栏 | Vue 3、Vant 4、Vite |
| 文档站 | VitePress（源码位于 `docs-site/`） |
| HTTP 客户端 | Guzzle 7（连接复用、统一 CA 配置） |
| 文件存储 | 本地 / 阿里云 OSS SDK / 腾讯云 COS / 七牛云 SDK |
| 定时任务 | ThinkPHP Console 命令 + 系统 crontab（统一调度 `schedule:run`） |

### 系统架构

```mermaid
flowchart LR
    subgraph Client["前端应用"]
        A["管理端 SPA<br/>/manage/"]
        H["C 端 H5<br/>/site/s/{shop}"]
        M["移动端管理<br/>/m/"]
        W["企微侧边栏<br/>/wecom/"]
    end

    NGINX["Nginx + PHP-FPM"]
    API["ThinkPHP 8 JSON API<br/>/admin /h5 /callback /openapi /media"]
    DB[("MySQL 8.0")]
    STORE["文件存储<br/>本地 / OSS / COS / 七牛"]
    UP["上游渠道适配器<br/>10 家平台 + 同系统"]
    PAY["支付通道<br/>支付宝 / 微信 / 易支付"]
    WX["企业微信 / 通知 / AI / 物流"]
    OA["开放 API<br/>面向同行 / 下游系统"]

    A --> NGINX
    H --> NGINX
    M --> NGINX
    W --> NGINX
    NGINX --> API
    API --> DB
    API --> STORE
    API --> UP
    API --> PAY
    API --> WX
    API --> OA
```

### 典型订单流程

```mermaid
sequenceDiagram
    participant U as 客户 H5
    participant OMS as HaoTeam OMS
    participant P as 支付通道
    participant C as 上游渠道

    U->>OMS: 选择商品 / 选号 / 上传材料 / 提交订单
    OMS->>OMS: 风控、限购、地区、年龄、身份证校验
    alt 需要支付
        U->>P: 发起支付
        P-->>OMS: 支付回调（验签 + 幂等）
    end
    OMS->>C: 异步推送订单（apiOrderId = 系统订单号）
    C-->>OMS: 受理结果 / 状态回调
    OMS->>OMS: 状态机流转 + 订单事件 + 客服跟进
    OMS-->>U: 订单查询 / 物流 / 激活进度
    OMS->>OMS: 业绩统计 / 数据导出 / 下游开放 API 回调
```

## 支持的上游渠道

一个适配器可配置多个上游账户，每个账户拥有独立凭证与回调 Token。各适配器凭证 schema 与能力清单由 `credentialsSchema()` / `capabilities()` 声明，可在后台「渠道管理」中查看。

| 适配器 code | 上游平台 | 商品列表 | 选号 | 提单 | 查单 | 补照片 | 订单回调 | 商品回调 / 同步 |
|---|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| `kaye` | 卡业联盟 | ✅ | ✅ | ✅ | ✅ 批量 50 | ✅ | ✅ | 商品回调 |
| `guangmeng` | 广梦云 V2.0 | ✅ | ✅ | ✅ | ✅ 批量 10 | ✅ | ✅ | 主动同步 |
| `haoyi` | 号易 | ✅ | ✅ | ✅ | — | ✅ | ✅ | 主动同步 |
| `gantanhao` | 敢探号 | — | — | ✅ | — | — | ✅ | 商品回调 |
| `haoka172` | 172 号卡 | ✅ | ✅ | ✅ | ✅ 单次 | ✅ | ✅ | 主动同步 |
| `jituan` | 号卡极团 | ✅ | ✅ | ✅ | ✅ 单次 | ✅ | ✅ | 主动同步 |
| `yunhaoka` | 云号卡 | — | — | ✅ | ✅ 单次 | ✅ | ✅ | — |
| `tianhaocheng` | 天号城 | — | ✅ | ✅ | — | — | ✅ | — |
| `haokeyun` | 号氪云 | ✅ | ✅ | ✅ | — | ✅ | ✅ | 主动同步 |
| `haoteam` | 同系统（HaoTeam OMS） | ✅ | ✅ | ✅ | ✅ 批量 50 | ✅ | ✅ | 商品回调 + 主动同步 |

**扩展新上游**：实现 `app/service/channel/ChannelInterface.php` 中的统一契约（商品目录 / 选号 / 提单 / 查单 / 补照片 / 回调解析、能力声明 `capabilities()`、凭证 schema `credentialsSchema()`），在 `app/service/channel/ChannelManager.php` 注册即可，业务层无需改动；适配器内部注释包含各渠道请求签名、字段映射与回调应答约定。

## 快速开始

> **不想自己构建？** 前往 [GitHub Releases](https://github.com/Yue-Zeyi/HaoTeamOms/releases/latest) 下载最新完整运行时包（已包含 `vendor` 依赖与前端构建产物），可直接按下方「[宝塔面板快速部署](#宝塔面板快速部署releases-包)」安装；该包同时可作为版本更新基线，后续跟随系统版本更新。

### 环境要求

| 项 | 要求 |
|---|---|
| PHP | ≥ 8.2（推荐 8.3 / 8.5），需开启 `pdo`、`pdo_mysql`、`mbstring`、`json`、`openssl`、`curl`、`fileinfo`、`session`、`gd`、`zip` |
| 数据库 | MySQL 8.0，InnoDB，`utf8mb4` |
| Web 服务 | Nginx + PHP-FPM（或 Apache + 伪静态） |
| Node.js | ≥ 18（推荐 20 LTS，用于构建前端；管理端 / H5 / 企微使用 pnpm，移动端使用 npm） |
| Composer | 2.x |
| 定时任务 | 系统 crontab，每分钟调用 `schedule:run` |

### 1. 获取代码与安装依赖

```bash
git clone <你的仓库地址> haoteam-oms
cd haoteam-oms
composer install
```

> `composer.lock` 已随仓库提交，建议使用 `composer install` 保持依赖版本一致。

### 2. 构建前端

前端构建产物会输出到后端 `public/` 目录（`public/manage`、`public/site`、`public/wecom`、`public/m` 与 `public/index.html`）。

```bash
# 管理端（Vue 3 + Arco Design Pro Vue）
cd web/admin && pnpm install && pnpm run build && cd ../..

# C 端 H5（Vue 3 + Vant 4）
cd web/h5 && pnpm install && pnpm run build && cd ../..

# 企业微信侧边栏
cd web/wecom && pnpm install && pnpm run build && cd ../..

# 移动端管理端
cd web/mobile && npm install && npm run build && cd ../..
```

### 3. 配置 Web 站点

将站点运行目录（document root）指向 `public/`。Nginx 关键配置示例：

```nginx
server {
    listen 80;
    server_name oms.example.com;
    root /www/wwwroot/haoteam-oms/public;
    index index.php index.html;

    location / {
        try_files $uri $uri/ /index.php?s=$uri&$args;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }

    # 安装完成后建议 include 项目内置安全配置：
    # include /www/wwwroot/haoteam-oms/install/nginx-security.conf;
}
```

- `install/nginx-security.conf` 提供安全响应头、禁止直读材料照片目录等示例配置；首次安装完成后请禁止公网访问 `/install/`（配置内已给出注释片段）。
- 建议为站点配置 HTTPS：企业微信扫码登录、聊天侧边栏、支付回调等场景要求 HTTPS。

### 4. 初始化系统

方式一（推荐）：浏览器访问 `https://你的域名/install/`，按安装向导完成：

1. 许可协议
2. 环境检测（PHP 版本、扩展、目录权限）
3. 数据库配置（填写数据库名 / 用户 / 密码）
4. 完成安装（自动执行 `install/HaoTeamOms.sql` 建表、生成 `.env` 密钥、写入安装锁）

方式二（手动）：复制 `.example.env` 为 `.env`，按说明填写数据库、`JWT.KEY`、`IDCARD_AES_KEY`、`IDCARD_HMAC_KEY`，创建空数据库后导入 `install/HaoTeamOms.sql`。

默认管理员账号：`admin` / `admin123` —— **首次登录后请立即修改密码**。

> **关于授权模块**：系统内置授权中心机制，默认安装包连接作者维护的授权中心，所以安装向导会要求填写授权编号。这套机制既支持你**自建属于自己的授权中心**（用于维护二次开发版本和自己的客户），也可以直接**使用作者持续维护的版本线**获取授权。详见下方「[关于授权模块与自建授权中心](#关于授权模块与自建授权中心)」。

### 5. 配置定时任务

在服务器 crontab / 宝塔计划任务中添加一条（每分钟执行）：

```bash
* * * * * cd /www/wwwroot/haoteam-oms && php think schedule:run >> runtime/schedule.log 2>&1
```

`schedule:run` 会统一调度：订单超时关闭、商品定时下架与状态同步、通知投递、客服跟进巡检、导出任务执行、开放 API 异步推送与回调、数据清理等任务。也可通过 `php think list` 查看全部命令并手动执行单个任务排障。

### 6. 访问入口

| 入口 | 地址 |
|---|---|
| 管理端 | `https://你的域名/manage/` |
| C 端店铺 | `https://你的域名/site/s/{店铺码}` |
| C 端订单查询 | `https://你的域名/site/query` |
| 移动端管理 | `https://你的域名/m/` |
| 企业微信侧边栏 | `https://你的域名/wecom/` |
| 开放 API 文档 | `https://你的域名/openapi/doc`（密码在后台「开放 API」中配置） |

## 关于授权模块与自建授权中心

很多朋友下载后第一次安装，看到安装向导要求填写「授权编号」会疑惑：不是开源吗，为什么还要授权？

这里统一说明一下：**授权模块是给二次开发者 / 服务商维护自己和客户用的，不是限制你使用开源代码。**

### 授权模块到底是什么

本系统内置一套「客户端校验 + 授权中心」的授权体系：

- 安装向导或 `php think license:activate` 向授权中心请求授权文件
- 授权中心返回 **RSA-SHA256 签名**的授权文本，绑定 `授权编号 + 域名 + 到期时间`
- 程序本地使用 `config/license.php` 中的公钥验签，运行期间由 `license:heartbeat` 定时心跳校验
- 支持域名不符、到期、吊销等拦截；授权文件缺失时也会拦截管理端登录和 C 端新下单

它的设计初衷是：**方便每个使用 HaoTeam OMS 做二次开发的人，搭建自己的授权中心，给自己的二开程序、自己的客户发授权、绑域名、控到期、做续费和版本维护。** 授权中心与业务模块解耦，不需要为了授权去改订单、商品、支付等业务代码。

### 三种使用方式

#### 方式一：自建授权中心（适合二次开发者 / 服务商）

你可以使用自己的密钥体系和授权中心，给基于 HaoTeam OMS 二次开发的版本签发授权，维护自己的客户：

- 按客户域名签发授权、设置到期时间、续期、吊销
- 给自己的二开版本维护独立版本线，客户激活后跟随你的版本更新
- 只需要替换公钥和授权中心地址，按协议提供 `activate` / `heartbeat` 接口即可

需要修改/准备的配置：

1. **`config/license.php`**：替换成你自己的 RSA 公钥（用对应私钥签发授权文件）
2. **`public/install/index.php` 的 `LICENSE_CENTER`** 或 `.env` 的 `[LICENSE] CENTER`：指向你的授权中心地址
3. 授权中心需要实现两个接口（JSON POST）：
   - `POST /api/activate`
   - `POST /api/heartbeat`
   - 请求体：`{ "license_no": "...", "domain": "...", "version": "..." }`
   - 成功响应：`{ "code": 0, "msg": "ok", "data": { "license": "签名授权文本" } }`
   - 业务错误码：`40301` 域名不符 / `40302` 已到期 / `40303` 已吊销 / `40401` 不存在
   - 授权文本格式：`{ "data": "base64(payload JSON)", "signature": "base64(RSA-SHA256 签名)" }`，payload 包含 `license_no`、`domain`、`expires_at`、`issued_at`
4. 客户端验签、域名绑定、心跳状态与拦截逻辑见 `app/service/License.php`

> 仓库只包含客户端授权校验、激活命令与校验逻辑；授权中心服务端源码不在本仓库内。需要自建请按上述协议实现，或部署你自己的授权中心服务。

#### 方式二：使用作者维护的版本线（适合不想折腾部署 / 授权的朋友）

如果不想自己处理服务器部署、环境配置、授权中心或后续升级，可以加微信 `JT-ZeYi`（备注「OMS 部署」）获取作者这边持续维护的版本线授权：

- 跟着版本更新基线走，后续新版本可直接后台在线更新
- 帮忙处理部署、授权激活等使用前的问题
- 费用：一包烟钱

#### 方式三：完全不需要授权校验

如果你只是内部使用或做完全免授权版本，也可以自行调整或移除授权校验逻辑：

- `config/license.php`（公钥配置）
- `app/service/License.php`（校验与拦截）
- `public/install/index.php`（安装向导激活步骤与 `LICENSE_CENTER`）
- `app/middleware/AdminAuth.php`、`app/admin/controller/Login.php`、`app/h5/controller/Order.php` 等调用 `License::blocked()` 的位置

修改后请自行确认管理端登录、C 端下单、在线更新等流程正常。

## 宝塔面板快速部署（Releases 包）

适合没有本地开发环境、只想在 Linux 服务器上快速上线的情况。Releases 中的压缩包是**完整运行时包**（已包含后端代码、`vendor` 依赖、安装向导与已构建的前端页面），不需要在服务器上安装 Composer / Node.js。

### 1. 准备宝塔环境

1. 安装宝塔 Linux 面板，进入「软件商店」安装 **Nginx**、**MySQL 8.0**、**PHP 8.2+**（推荐 PHP 8.3 / 8.5）
2. 在 PHP 设置 → 安装扩展中确认已启用：`pdo_mysql`、`mbstring`、`json`、`openssl`、`curl`、`fileinfo`、`session`、`gd`、`zip`
3. 如使用企业微信扫码登录、聊天侧边栏、微信支付等能力，请为站点申请并配置 HTTPS 证书

### 2. 新建站点与数据库

1. 宝塔「网站 → 添加站点」：填写已解析到服务器的域名，PHP 版本选择 8.2+，同时创建 MySQL 数据库（字符集 `utf8mb4`），记录数据库名、用户名、密码
2. 进入站点设置 → **网站目录**：将「运行目录」设置为 `/public`（重要，ThinkPHP 入口为 `public/index.php`）
3. 进入站点设置 → **伪静态**，填入 ThinkPHP 规则并保存：

```nginx
location / {
    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php?s=$1 last;
        break;
    }
}
```

### 3. 上传并解压 Releases 包

1. 打开本仓库的 [Releases](https://github.com/Yue-Zeyi/HaoTeamOms/releases/latest) 页面，下载最新版本的 `HaoTeamOMS_update_v*.zip`（例如 `HaoTeamOMS_update_v1.3.24_20261219.zip`）
2. 进入宝塔「文件」→ 站点根目录（不是 `public` 目录），上传压缩包并解压
3. 解压后站点根目录应能看到 `app/`、`config/`、`database/`、`install/`、`public/`、`vendor/`、`think`、`version.json`、`composer.json` 等文件；不要多套一层文件夹
4. 目录权限：将站点根目录所有者设为 `www`，确保 `runtime/`、`public/storage/`、`install/` 与站点根目录可写（安装向导需要写 `.env` 与 `install/install.lock`）

### 4. 运行安装向导

1. 浏览器访问 `http://您的域名/install/`
2. 按四步完成：
   - **许可协议** → 阅读并同意
   - **环境检测** → PHP 版本、扩展、目录权限全部通过
   - **数据库配置** → 填写宝塔创建的数据库信息
   - **安装完成** → 自动建表、写入 `.env`、生成密钥、写入安装锁
3. 如当前发行版包含授权激活步骤，按向导填写授权编号完成激活（详见上方「关于授权模块」说明）
4. 安装完成后建议在站点 Nginx 配置中加入 `install/nginx-security.conf` 中的安全规则，并禁止公网访问 `/install/`：

```nginx
location ^~ /install/ {
    deny all;
    return 404;
}
```

### 5. 首次登录与基础配置

1. 访问 `https://您的域名/manage/`，初始管理员账号 `admin` / `admin123`，**登录后立即修改密码**
2. 进入「系统设置」依次配置：基础信息（站点名称、Logo、`site_url` 必须为带协议的完整域名）、支付配置、存储配置、消息通知、风控规则、安全防护
3. 进入「对接渠道」新增上游渠道账户并填写凭证；到上游平台配置回调地址
4. 进入「产品管理」新建产品或从上游导入产品，然后可访问 C 端店铺 `/site/s/{店铺码}` 验证下单流程

### 6. 配置宝塔计划任务

在宝塔「计划任务」添加一条 Shell 脚本，执行周期选择「每分钟」：

```bash
* * * * * cd /www/wwwroot/您的站点目录 && php think schedule:run >> runtime/schedule.log 2>&1
```

所有定时任务（订单超时关闭、商品同步、定时下架、通知投递、客服跟进、导出执行、开放 API 推送 / 回调、数据清理等）由 `schedule:run` 统一调度。可在宝塔计划任务日志或 `runtime/schedule.log` 查看执行情况。

### 7. 版本更新基线说明

- Releases 页面的压缩包与系统在线更新包同构，都是**完整运行时包**；全新部署、后续升级都可以直接使用 Releases 包。
- **如果走版本更新基线**：直接下载 Releases 包一键部署即可作为当前版本基线，后续跟随系统版本更新（后台在线更新或下载新 Releases 包覆盖升级均可），无需重新安装。
- 升级前建议备份数据库与 `public/storage`；覆盖升级不会删除 `.env`、`runtime`、`install/install.lock` 与用户上传目录。

## 目录结构

```text
.
├── app/
│   ├── admin/                  # 管理端 API（账户、产品、订单、跟进、渠道、风控、日志、设置、开放 API）
│   ├── h5/                     # C 端 H5 API（店铺入口、商品、选号、订单、支付、查询、补照片）
│   ├── callback/               # 支付 / 上游渠道 / 物流 / 企业微信回调
│   ├── openapi/                # 对外开放 API（v1 接口 + 带密码访问的接口文档）
│   ├── media/                  # 材料照片签名访问网关
│   ├── middleware/             # 鉴权、RBAC、SPA 托管、店铺门禁、主机防护等
│   ├── service/
│   │   ├── channel/            # 上游渠道适配器（ChannelInterface / AbstractChannel / 各渠道实现）
│   │   ├── openapi/            # 开放 API 业务服务
│   │   ├── pay/                # 支付客户端与退款服务
│   │   ├── risk/ follow/ export/ notify/ storage/ wecom/ ...
│   └── command/                # ThinkPHP 定时任务命令
├── config/                     # ThinkPHP 框架与业务配置
├── database/                   # 幂等数据库升级脚本 update_*.sql
├── install/                    # 建表脚本 HaoTeamOms.sql、Nginx 安全配置
├── public/                     # Web 根目录（入口、安装向导、品牌 / 默认海报素材、区域数据）
│   ├── index.php               # 后端入口
│   ├── install/                # 独立安装向导
│   ├── storage/                # 系统品牌资源与默认底图（用户上传目录不提交）
│   ├── manage/ site/ wecom/ m/ # 前端构建产物（默认不提交，构建生成）
├── scripts/                    # 构建、发布、地区数据生成等脚本
├── web/
│   ├── admin/                  # 管理端 SPA（Vue 3 + Arco Design Pro Vue）
│   ├── h5/                     # C 端 H5（Vue 3 + Vant 4）
│   ├── mobile/                 # 移动端管理端（Vue 3 + Vant 4）
│   └── wecom/                  # 企业微信聊天侧边栏
├── docs-site/                  # VitePress 使用教程源码与界面截图
├── .example.env                # 环境变量示例
├── composer.json / composer.lock
└── version.json                # 当前版本信息
```

## 配置说明

后台「系统设置」按标签页集中管理：

| 标签页 | 说明 |
|---|---|
| 基础信息 | 站点名称、Logo、站点域名 `site_url`、客服联系方式、C 端公告 / 标语 / 页脚、ICP 备案号 |
| 接口服务 | ApiZes（在网 / 三要素 / 物流）、AI 对话接口、百度地址识别、短信通道配置与连通测试 |
| 支付配置 | 支付宝 / 微信支付 / 易支付通道启用、商户凭证、多通道路由、支付窗口 |
| 微信配置 | 公众号 AppID / AppSecret、微信分享卡片配置 |
| 企业微信 | 自建应用、扫码登录、客户联系、回调配置、成员 / 客户同步 |
| 风控规则 | 限购规则引擎、黑名单相关参数 |
| 安全防护 | 登录有效期、登录防爆破、人机验证服务商、C 端查单验证 |
| 存储配置 | 本地 / 阿里云 OSS / 腾讯云 COS / 七牛云 Kodo，凭证脱敏与测试连接 |
| 消息通知 | 通知总开关、通道可用性、Webhook 目标、全局与个人订阅 |
| 数据清理 | 保留天数、图片清理、手动清理、宝塔计划任务命令、清理记录 |
| 关于系统 | 版本信息、环境信息、数据库占用、定时任务健康检测、更新日志 |

`.env` 主要配置项见 `.example.env`：数据库连接、`JWT.KEY` / `TTL`、身份证加密密钥 `IDCARD_AES_KEY` / `IDCARD_HMAC_KEY`、可选 CA 证书路径等。**请勿将真实 `.env`、`runtime/` 与用户上传文件提交到 Git。**

## 开发与贡献

1. Fork 本仓库并创建功能分支：`git checkout -b feature/your-feature`
2. 遵循项目约定：
   - PHP 文件声明 `declare(strict_types=1);`，后端统一使用 ThinkPHP 8 与 PDO 参数绑定，不拼接 SQL；
   - API 统一 JSON 信封 `{code, msg, data}`，失败同时返回真实 HTTP 状态；
   - 管理端沿用 Arco Design Pro Vue 页面范式与 `QueryFilter` 筛选组件，不引入第二套 UI 库；
   - 新增权限点同步更新 `app/service/Rbac.php`、`app/middleware/AdminRbac.php`、前端路由 `meta.permission` 与控制器校验；
   - 数据库结构变更同时更新 `install/HaoTeamOms.sql` 与幂等脚本 `database/update_*.sql`，并验证临时库可完整重建；
   - 新增上游渠道：实现 `ChannelInterface` 并在 `ChannelManager` 注册，声明 `credentialsSchema()` 与 `capabilities()`。
3. 提交前自检：
   ```bash
   # PHP 语法检查
   find app config scripts -name '*.php' -exec php -l {} \;
   # 管理端类型检查与构建
   cd web/admin && pnpm run build
   ```
4. 提交 Pull Request，说明改动内容与验证方式。

使用教程文档站源码位于 `docs-site/`，本地预览：

```bash
cd docs-site
npm install
npm run dev
```

## 使用文档

- **教程文档站**：`docs-site/`（入门、管理端、系统设置、客户端 H5、企业微信、附录）
- **开放 API 接入文档**：运行站点访问 `/openapi/doc`（后台「开放 API」可修改访问密码）
- **界面与字段说明**：见 `docs-site/docs/` 各章节与源码注释
- **版本与更新日志**：`version.json` / 后台「关于系统 → 更新日志」

## 安全说明

- 请勿提交或公开 `.env`、`runtime/`、`install/install.lock`、`public/storage/{products,photos,photos_tmp}` 与任何真实客户数据。
- 生产环境请使用 HTTPS，并在安装完成后禁止公网访问 `/install/`。
- 材料照片建议启用 `install/nginx-security.conf` 中的直读禁止规则，确保仅通过 `/media/photo` 签名网关访问。
- 对接上游平台与支付通道前，请确认已取得合法授权并遵守相关平台规则与当地法律法规。
- 如发现安全问题，请通过 GitHub Issue / 私信维护者反馈，请勿直接公开敏感利用细节与真实数据。

## 联系作者

- 微信号：`JT-ZeYi`（添加请备注来意）
- 扫码添加微信：

<p align="center">
  <img src="docs-site/docs/public/wechat-qr.jpg" width="260" alt="微信二维码" />
</p>

### 部署与维护版本线

如果不想自己折腾服务器部署、环境配置或授权激活，可以联系我获取**持续维护的版本线**：

- 跟着版本基线走，后续新版本可直接后台在线更新
- 帮忙处理部署、授权激活等使用前的问题
- 费用：一包烟钱

需要的话加微信 `JT-ZeYi`，备注「OMS 部署」即可。

## License

本项目基于 [Apache License 2.0](LICENSE) 开源，版权与第三方声明见 [NOTICE](NOTICE)。
