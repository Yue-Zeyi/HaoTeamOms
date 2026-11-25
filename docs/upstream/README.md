# 上游渠道接口整理：卡业联盟（gantanhao.com）

> 来源：ShowDoc《卡业联盟API文档》（item 2545351471298742），抓取于 docs/upstream/*.html
> 基础地址：`https://server.gantanhao.com/api/api/`，全部 **POST**，`Content-Type: application/json`，鉴权为明文 `api_key` 参数（无签名）。

## 接入前提（重要）

1. **api_key 按回调地址签发**：接入方需提供一个回调地址 `backURL`（要求允许跨域），上游据此开通提单权限并签发 `api_key`；之后所有请求携带 `api_key`。
2. **apiOrderId 固定为系统订单号**：本系统提交给所有上游的 apiOrderId 都是 `orders.order_no`，重推不换号；推送版本只记录在 `order_pushes.push_no`。上游若严格要求 apiOrderId 唯一（卡业文档如此），重推前应先查单确认首推是否已受理，避免重复下单。
3. **照片以 URL 传递**：三照/自定义照片均为公网可访问的 URL → 我方系统必须提供图片外链服务（不可鉴权拦截，需用不可猜测的随机路径 + 可选有效期控制）。

## 一、产品域

### 查询产品 selectProduct（分页，pageSize 单次最大 20）
- 入参：api_key、page、pageSize；可选 isOnSale(1在售/2下架)、productNumber(单个)、rebateType(1月返/2秒返)、isProvince、isSelectNumber、measurementAddress/measurementAge(实测可发性)、nowDayChecked、hideLikeProducts(去重名取高佣)、isRecommend
- 出参核心字段：
  - 基础：codeNumber 产品编码、name/subName、type 运营商、tags、img/descImg、entryTime、isOnSale、takeDownTime 定时下架
  - 套餐：packageContract 合约期、location 归属地、ageLimit、forbiddenArea **禁发区域（自由文本）**、otherRemarks、settlementRules 结算规则、firstChargeChannel 首充渠道
  - 履约：deliveryMethod 配送、openCardMethod 激活方式、againType 复机方式、deliveryRate 发货率%、deliveryTime 发货耗时
  - 办理材料开关：isSelectNumber、needVerificationCode、needUploadThreeCertificates 三照、isPublicSecurityCode 第四照（fourthPhotoTitle/Prompt/Url）、jumpLink 二次下单链接
  - 商务：commission 佣金、rebateType 1月返/2秒返、isSku 多规格标记

### 获取产品规格 getProductSkuList（限频 10次/分钟）
- 入参：codeNumber、api_key → 出参：sku id、name、package_desc、commission、is_default（多规格产品提单须传 productSkuId）

### 选号 selectNumber（分页）
- 入参：api_key、page、productNumber、address_province、address_city、search_name 幸运数字 → 出参 mobile 列表

### 朋友圈文案 getProductCopywriting
- 入参：api_key、productNumber → 出参文案文本（运营素材）

### 商品状态变更回调（上游 → backURL）
- POST form 内容：apiKey、productCode、isOnSale(1上架/2下架)；我方返回 `OK`

## 二、订单域

### 提交订单 submitOrder
- 入参：api_key、productNumber、**apiOrderId（唯一）**、receiverName/receiverPhone/receiverIdCard、receiverProvince/City/District/receiverAddress、selectNumber(可选)、idCardFront/idCardBack/idCardHand(可选,URL)、fourPhotos(URL)、productSkuId(多规格时必传)
- 出参：orderNumber（上游单号）、apiOrderId

### 订单查询 selectOrder（对账/补偿用）
- 入参：apiOrderId 批量（英文逗号分隔，**一次最多 50**）或 phone；apiOrderId 优先
- 出参：orderNumber、entryTime/lastTime/fahuohsTime、orderStatus、numberStatus、activationTime、financialStatus/financialReason、收件人脱敏信息、rechargeAmount、productionNumber 开卡号码、deliveryMethod、expressNumber、remark（含驳回原因，如"同一证件15天内存在未激活订单"）、downOrderNumber、picFace/picBack/picHand

### 订单回调（上游 → backURL，主动推送）
- 字段：apiKey、apiOrderId、orderNumber、orderStatus、express、expressNumber、selectNumber、numberStatus、remark、financialStatus、financialReason、activationTime、rechargeAmount、iccid
- **应答约定：返回字符串 `OK` 才停止推送；否则约每 5 秒重发，最多 3 次** → 回调端必须幂等且可靠（先落库再处理，最终返回 OK）

### 工具箱余额支付 payOrder
- 需预充值工具箱余额；入参 api_key、orderNumber → 出参 newBalance

## 三、上游状态字典（需在各渠道做映射）

| 维度 | 枚举 |
|---|---|
| orderStatus | 1待开卡 2开卡中 3已发货 4开卡失败 5三照异常 |
| numberStatus | 1未激活 2已激活 3激活且充值 |
| financialStatus | 1待结算 2已结算 3数据修正 4拒绝结算 |
| rebateType | 1月返 2秒返 |
| isOnSale | 1上架 2下架 |

## 四、对本系统的设计约束（结论）

1. **渠道适配器模式**：多上游统一 ChannelInterface（queryProducts/getSkuList/selectNumbers/submitOrder/queryOrder/resendPhotos/handleOrderCallback/handleProductCallback），卡业联盟为第一个实现。
2. **回调接收端**：公开 POST 端点，按 apiKey 识别渠道；幂等入库 → 队列/同步处理 → 返回 `OK`；回调失败靠 selectOrder 定时对账兜底。
3. **图片外链**：C 端上传的照片经我方转存后以不可猜测 URL 提供给上游；上传即转存（不透传用户原始链接）。
4. **对账任务**：定时批量 selectOrder（≤50/批）同步推送失败/回调丢失的订单。
5. **限频**：getProductSkuList、resendThreePhotos 10次/分钟，客户端需节流。
6. **佣金结算**：financialStatus/rechargeAmount/iccid 支撑秒返确认与月结对账；rebateType 决定结算模式。
