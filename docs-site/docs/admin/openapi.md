# 开放 API

「开放 API」把本系统作为**上游**，向同行 / 下游系统提供商品、选号、下单、查单、补照片与回调能力。也可以用它对接另一套 HaoTeam OMS（即「同系统」上游渠道）。

## 页面结构

- **顶部统计**：开放 API 应用数、API 余额合计、回调队列、今日回调次数
- **开放 API 应用**：应用列表；操作包括编辑、图片模式/限频等配置、应用专属 API 价格、余额充值/调整、余额流水、调用日志、回调记录、接口文档
- **调用日志**：按应用查询请求方向、接口 / 事件、HTTP 状态、耗时、来源 IP、结果
- **回调记录**：查看入队时间、应用、事件（订单回调 / 商品回调）、业务对象、状态、尝试次数、HTTP 状态、最近错误；支持重发
- **接口文档**：查看对外 API 文档地址、设置 / 复制文档访问密码

权限点：

| 权限点 | 说明 |
|---|---|
| `openapi.view` | 查看 API 配置、调用日志与回调记录 |
| `openapi.manage` | 管理 API 配置、密钥与回调重发（高危） |
| `openapi.balance` | 调整销售渠道 API 余额（高危） |

## 核心概念

### 独立 API 应用

每个应用在 `open_api_clients` 中独立管理，创建时会自动生成一条**专属销售渠道**用于订单归因与统计。每个应用拥有：

- 独立 `api_key` / `app_secret`
- 独立权限范围（`product` / `number` / `order` / `query` / `photo`）
- 独立预充值余额（下单扣减，订单失败 / 退款自动退回）
- 独立回调地址、照片处理模式与每分钟调用限频
- 独立专属 API 价格 / 佣金（不填则使用产品级统一 API 价格与佣金）

### 鉴权与签名

接口前缀：`POST /openapi/v1/*`

请求头：

```text
X-App-Key: <应用的 api_key>
X-Timestamp: <秒级时间戳>
X-Nonce: <随机串，防重放>
X-Signature: <HMAC-SHA256 十六进制小写>
```

签名串（按行拼接）：

```text
POST

{REQUEST_PATH}

{TIMESTAMP}

{NONCE}

{sha256(rawBody)}
```

`X-Signature = HMAC-SHA256(app_secret, canonical)`，`REQUEST_PATH` 只含路径（如 `/openapi/v1/orders/create`），不含协议、域名和查询串。另有时间窗口校验、nonce 防重放、IP 白名单、应用级每分钟限频（超出返回 HTTP 429，下一分钟恢复）。

## 接口一览

| 能力 | 接口 | 权限范围 / 说明 |
|---|---|---|
| 连通性测试 / 应用信息 | `POST /openapi/v1/ping` | 已鉴权即可；返回应用信息、权限范围、余额与照片模式 |
| 产品列表 / 详情 | `POST /openapi/v1/products` | `product`；带 `specs` 时下单需传 `spec_id` |
| 在线选号 | `POST /openapi/v1/products/numbers` | `number`；按产品与归属地获取可选号码 |
| 提交订单 | `POST /openapi/v1/orders/create` | `order`；创建订单并扣减余额，`api_order_id` 是接入方唯一单号与幂等键 |
| 订单查询 | `POST /openapi/v1/orders/query` | `query`；按单号批量（单次 ≤ 50 单）或条件筛选分页 |
| 补传 / 替换材料照片 | `POST /openapi/v1/orders/photos` | `photo`；对已有订单补传或替换材料照片 |

### 事件回调

| 事件 | 说明 |
|---|---|
| `order.updated` | 订单状态 / 履约变化 |
| `product.status_changed` | 商品上下架变化（`is_on_sale=0` 时请停止销售） |

回调请求头：`X-OpenApi-Event`、`X-OpenApi-Timestamp`、`X-OpenApi-Nonce`、`X-OpenApi-Signature`、`X-OpenApi-Delivery`。

签名：`HMAC-SHA256(AppSecret, timestamp + "\n" + rawBody)`。

应答：纯文本 `OK` 或 JSON `{"code":0}` 视为成功；失败按 1m / 5m / 15m / 30m / 1h… 指数退避重试，最多 8 次。

### 照片处理模式

材料照片由接入方传入公网 URL：

- `direct`：直接保存该 URL，需保证链接长期有效
- `transfer`：平台下载校验并转存到平台存储，适合临时链接

当前模式可在 `/openapi/v1/ping` 返回的 `photo_mode` 查看。

## 在线接口文档

访问 `https://您的域名/openapi/doc`，输入后台设置的文档访问密码即可查看完整接口说明、签名示例、请求响应结构与回调格式。文档密码为 6–64 位，可在后台「开放 API → 接口文档」修改和复制；仅 `openapi.manage` 权限可查看当前密码。

> 文档内容随系统当前版本生成，包含多规格套餐、敏感字段可见权限等最新约束；接入方联调前请先确认 `ping` 返回的权限范围与余额。
