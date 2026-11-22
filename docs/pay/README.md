# 支付配置说明

## 心智模型（只有两处配置，互不重复）

### ① 支付方式 → 网关（后台「C 端支付方式」）

C 端只展示两个入口，每个入口三选一：

| 入口 | 可选项 |
|---|---|
| 支付宝 | 关闭 / 官方支付宝 / 易支付 |
| 微信支付 | 关闭 / 官方微信 / 易支付 |

```json
"gateways": { "alipay": "alipay", "wxpay": "epay" }
```

### ② 通道凭证 + 能力勾选（后台「通道配置」）

只有被 ① 选中的通道才需要填凭证，**未使用的自动置灰**。
官方通道需要勾选「可用能力」；**易支付不需要勾选**（上游按设备自动适配）。

```json
"alipay": { "app_id": "", "private_key": "", "public_key": "", "gateway": "",
            "methods": { "wap": true, "page": true, "native": false } },
"wxpay":  { "version": "v3", "app_id": "", ..., "methods": { "native": true, "h5": true } },
"epay":   { "version": "v2", "api_base": "", "pid": "", ... }
```

> `enabled` 字段由 gateways 反推，不再接受前端传值，避免两处开关打架。

---

## 运行时判定规则

```
官方通道：取「已勾选能力 ∩ 环境优先级」的第一个
易支付  ：固定 method=web + device，由上游返回 pay_type
```

### 环境 → 能力优先级

| 环境 | 判定 | 优先级 |
|---|---|---|
| `pc` | 桌面浏览器 | **page（电脑网站）** → native（当面付）→ wap |
| `mobile` | 手机浏览器 | **wap（手机网站）** → h5 → native |
| `wechat` | UA 含 micromessenger | jsapi → h5 → wap |
| `app` | 显式传入 | app → wap |

**所以电脑下单优先电脑网站支付，手机优先手机网站；没勾选就回退到剩下的。**

### 实际效果示例

| 支付宝勾选 | PC 下单 | 手机下单 |
|---|---|---|
| wap + page + native | 电脑网站支付 | 手机网站支付 |
| 只勾 native | 当面付（扫码） | 当面付（扫码） |
| 一个都没勾 | 报错「请至少勾选一个支付能力」 | 同左 |

### 易支付的自动适配

请求固定 `method=web` + `device=pc|mobile|wechat`，上游返回 `pay_type`：

| pay_type | 前端动作 |
|---|---|
| `jump` | 跳转 `pay_info` |
| `qrcode` | 画二维码 |
| `jsapi` | 微信内 `WeixinJSBridge` 调起 |
| `html` | 渲染返回的 HTML |

运营一个勾都不用打。

---

## 退款

`POST /admin/order/refund {id, amount?, reason?}`（`amount` 留空 = 全额）
订单列表「支付信息 → 支付金额」后出现「退款」按钮，仅 `pay_status=1` 且金额 > 0 时显示。

| 通道 | 退款接口 | 说明 |
|---|---|---|
| 易支付 V2 | `POST /api/pay/refund` | RSA 签名，`code=0` 成功 |
| 易支付 V1 | `GET /api.php?act=refund` | `code=1` 成功 |
| 支付宝 | `alipay.trade.refund` | `fund_change=Y` 成功 |
| 微信 V3 | `POST /v3/refund/domestic/refunds` | `status=SUCCESS/PROCESSING` |
| 微信 V2 | `POST /secapi/pay/refund` | **需 apiclient_cert.pem / key** |

全额退款 → `pay_status=2`；部分退款保持 `1`，都记 `refund` 事件。

---

## 易支付（彩虹易支付 v8jisu）

### V2（RSA，推荐）
- 页面跳转：`POST {api_base}/api/pay/submit`
- 统一下单：`POST {api_base}/api/pay/create` → 返回 `pay_type` + `pay_info`
- 签名：**SHA256withRSA（商户私钥）**
  待签串 = 剔除 `sign`/`sign_type` 后的非空参数按 key **ASCII 升序**拼 `k=v&...`
- 必填：`pid`、`out_trade_no`、`notify_url`、`name`、`money`、`timestamp`、`sign`、`sign_type=RSA`
- 验签：**平台公钥**
- 回调：`trade_status=TRADE_SUCCESS`，应答字符串 `success`
- `method` 取值：`jump` 跳转 / `qrcode` 二维码 / `jsapi` / `web` 自适应
- `pay_type` 返回：`jump` / `html` / `qrcode` / `jsapi` / `app` / `scan` / `wxapp` / `wxplugin`

### V1（MD5，兼容旧商户）
- 跳转：`{gateway}submit.php`
- 签名：`md5(ASCII升序 k=v&... + 商户密钥)`，`sign_type=MD5`
- 回调同 V2 参数，签名改 MD5

## 支付宝（官方）

| 能力 | 接口 | product_code | 返回 |
|---|---|---|---|
| `wap` | `alipay.trade.wap.pay` | `QUICK_WAP_WAY` | 跳转 URL |
| `page` | `alipay.trade.page.pay` | `FAST_INSTANT_TRADE_PAY` | 跳转 URL |
| `native` | `alipay.trade.precreate` | （不传） | `qr_code` |
| `jsapi` | `alipay.trade.pay` | `FACE_TO_FACE_PAYMENT` | 同步扣款（需 `auth_code`） |
| `app` | `alipay.trade.app.pay` | `QUICK_MSECURITY_PAY` | `orderStr` 给 SDK |

- 签名：RSA2（SHA256withRSA），待签串剔除 `sign`，验签再剔除 `sign_type`，值**不 URL 编码**
- 回调：`trade_status ∈ {TRADE_SUCCESS, TRADE_FINISHED}`，校验 `app_id`，应答 `success`
- 必填凭证：`app_id` + 应用私钥 + 支付宝公钥

## 微信支付

### V3（推荐）
- 接口：`/v3/pay/transactions/{native|h5|jsapi|app}`
- 签名：`method\nurl\ntimestamp\nnonce\nbody\n` → SHA256-RSA2048（商户私钥）
- 头：`Authorization: WECHATPAY2-SHA256-RSA2048 mchid="",nonce_str="",timestamp="",serial_no="",signature=""`
- 回包：JSON；无 `prepay_id` 也算失败（`code`/`message`）
- 回调：JSON + `Wechatpay-Signature/Timestamp/Nonce` 验签，`resource` 用 **APIv3 密钥 AES-256-GCM** 解密（密文尾部 16 字节为 tag）
- 应答：HTTP 200 + `{"code":"SUCCESS"}`
- 必填凭证：`app_id`、`mch_id`、`api_v3_key`、`serial_no`、商户私钥、微信支付公钥

### V2（兼容）
- 统一下单：`POST https://api.mch.weixin.qq.com/pay/unifiedorder`（XML）
- 签名：剔除 `sign` 与空值，key 升序拼 `k=v&...` + `&key=API密钥`，**MD5 大写**
- `trade_type`：`NATIVE` / `MWEB` / `JSAPI` / `APP`
- 回调：XML，应答 `<xml><return_code><![CDATA[SUCCESS]]></return_code></xml>`
- 必填凭证：`app_id`、`mch_id`、`api_key`

## 前端渲染（pay_type）

| pay_type | 前端动作 |
|---|---|
| `redirect` | `location.href = pay_url` |
| `qrcode` | canvas 渲染 `qr_content`，同时轮询支付状态 |
| `jsapi` | 微信内 `WeixinJSBridge.invoke('getBrandWCPayRequest', jsapi_params)` |
| `app` | 调原生 SDK（`app_params`） |
| `paid_sync` | 条码支付已同步成功，直接显示已支付 |
| `html` | 渲染返回的 HTML（部分易支付部署） |

## 回调统一入口

| 通道 | 路径 |
|---|---|
| 易支付 | `/callback/pay/epayNotify` |
| 支付宝 | `/callback/pay/alipayNotify` |
| 微信 | `/callback/pay/wxpayNotify`（V2 XML / V3 JSON 自动识别） |

处理顺序：**验签 → 幂等标记已支付 → 推上游**。金额必须与 `orders.pay_amount` 严格相等（±0.01）。
