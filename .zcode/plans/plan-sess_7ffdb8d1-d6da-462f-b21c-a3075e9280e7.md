# 自营号卡推广系统（ownka.com）设计方案 V4

## 一、业务模型与行业研读结论

商业闭环：**社交平台引流（小红书/抖音/微信私域）→ 自有 H5 落地页承接 → 订单推上游（91敢探号等）→ 审核/制卡/邮寄 → 签收激活+首充 → 有效订单结算佣金**。

市面平台借鉴（号卡极团 / 172号卡 / 号易）：多上游货源统一对接、订单全链路跟踪（开卡进度/激活情况/物流）、**驳回原因透出**、禁发地按运营商动态调整、**秒返与次月返两种结算模式**、推广海报素材、商品市场一键导入。

## 二、总体架构（前后端分离，已定）

- 后端：ThinkPHP 8 纯 API（PHP 8.2 + MySQL 8），`api/admin/*`（JWT+RBAC）、`api/h5/*`（签名+频控）、`callback/*`（上游/支付回调）
- 前端：`web/admin` 管理端 SPA（Vue3 + Arco Design Vue）、`web/h5` C端（Vue3 + Vant 4），Vite 构建到 `public/admin`、`public/h5`
- 服务层：渠道适配器 / 订单状态机 / 支付(yansongda/pay v3 微信JSAPI+支付宝H5) / 风控规则引擎；Redis 可选

## 三、订单多维状态（已定，本版补充）

7 维独立流转 + `order_flag` + 派生 `stage`：`pay_status`(free/unpaid/paid/refunded)、`push_status`(manual/unpushed/pushed/push_failed)、`review_status`(none/pending/approved/rejected)、`ship_status`(unshipped/shipped/signed)、`activate_status`、`recharge_status`、`settle_status`(unsettled/valid/invalid)。

**V4 补充**：
- **结算模式 settlement_mode**（产品级，下单快照到订单）：`instant` 秒返（激活+首充齐→自动建议有效）/ `monthly` 次月返（进入待月结池，按月出清单人工批量确认）→ 报表区分秒返/月结收益
- **驳回原因 rejected_reason** 独立字段：列表直接展示、可筛选「被驳回订单」复盘；上游驳回回调自动写入
- 身份证 AES-256 加密 + HMAC 索引搜索；`order_events` 全量事件流时间线

## 四、产品体系（V4 重点：类型扩展 + 多元筛选）

### 4.1 产品类型扩展（预留宽带等）
- `product_type`：`sim_card` 号卡（P1 实现）/ `broadband` 宽带（P2 按需启用，表结构就绪）/ 预留 IoT、权益商品
- **类型表单模板**：按类型决定下单字段与校验——号卡=实名+照片+选号+收货地址；宽带=联系人+**安装地址**（小区/门牌级）+预约时间+无选号无物流；履约维度字段复用（ship_status 语义按类型显示为「安装单状态」），上游状态经 status_maps 归一到本地维度
- 付费模式统一：提卡费/安装费均走 pay_status + 支付服务

### 4.2 办理材料（按产品，自动推导照片档位）
- `photos_required`（JSON）：身份证人像面/国徽面/手持身份证/人脸自拍，每项设必传/选传/关闭
- **自动推导 `photo_tier`**：必传项数量 → 0无照 / 1单照 / 2双照 / 3三照 / 4四照（索引字段，作筛选维度）
- 其他开关：是否必须选号、短信验证码、图形验证码

### 4.3 激活/首充/发货说明（按产品）
激活说明（富文本：激活时限、激活方式、超期回收提醒）、首充说明（金额/渠道/优惠生效条件）、发货说明（发货地/时效/是否包邮）；展示于详情页/下单须知/成功页/查单页

### 4.4 地址库（按产品绑定，可复用）
`address_libs`（whitelist 仅可发 / blacklist 禁发）+ `address_lib_entries`（省市区编码条目，整省勾选、搜索、Excel 导入导出）；库与运营商解耦可多产品复用（对应 172「禁发地按运营商动态调整」的实践：同库多版本，改库即全量生效）；下单前后端双重校验；内置 regions 行政区划表（编码对齐上游）

### 4.5 多元筛选体系（C端+后台共用一套维度）
**结构化维度**：产品类型（号卡/宽带）、付费模式（免费申领/付费）、照片档位（无照~四照）、运营商、月租档、流量档（通用+定向）、通话档、合约期、首月免费/优惠期、是否需选号、是否包邮、可发地（按用户收货地自动过滤）
**自由标签 tags**：长期套餐/大流量/低月租/广电专线…（人工+规则自动打标）
- **C端筛选器动态渲染**：`/api/h5/facets` 按在售产品聚合出各维度可选值与数量；排序（综合/月租↑/流量↓）；关键词搜索
- **筛选配置后台可调**：facet_configs 控制端上展示哪些维度、档位区间怎么分（不同时期运营重点不同，改配置即生效，不用发版）
- **后台产品列表**同维度筛选 + 状态/渠道/销量/驳回率，快速定位问题产品

## 五、订单中心（后台核心，登录默认页）

- **全局搜索**（顶栏常驻）：订单号/上游单号/运单号/手机号/身份证(HMAC 精确)/所选号码 → 直达详情抽屉
- **多维筛选器 + 我的视图**（筛选条件可保存）：七维状态、stage、产品、类型、运营商、来源/投放位、日期、处理人、佣金区间
- **快捷 Tab（数量角标）**：今日新增/待支付/待提交/提交失败/审核中/**被驳回**/已发货未签收/已签收未激活/待结算/今日待跟进/星标
- **详情抽屉**：申请人信息（脱敏+权限明文）、证件照大图、收货地址、来源归因、支付信息、上游单号、产品快照 ｜ 时间线 ｜ 备注 ｜ 操作
- **客服备注**：行内快捷备注 + 类型（客服沟通/内部/风控标记），最新备注冗余到列表列；星标
- **订单跟进**：跟进状态（待跟进/跟进中/已完结）+ 下次跟进时间（到期进「今日待跟进」+ 工作台待办）；处理人单个/批量分配
- **操作与批量**：填物流/改维度/标记激活·首充/结算确认·置无效/重推上游/取消·作废/导出 CSV（含七维列，独立权限）/批量分配·标记·取消（高危二次确认+操作日志）
- 性能：stage 冗余 + 组合索引（各状态维度/placement_id/created_at/idcard_hash）

## 六、渠道、推广与素材

**渠道适配器**：ChannelInterface（getNumbers/pushOrder/queryOrder/handleCallback）；status_maps 上游状态→本地五维元组（新渠道只填映射）；api_logs+callback_logs 全量落库；91 敢探号提单 V2（sign=MD5(share_id&sku&source_id+api_token)、敏感字段 AES-256-ECB key=strtoupper(md5(api_token.share_id))、错误码映射）；无上游走人工模式。**P2：商品市场一键导入**（上游商品列表 API→勾选导入生成产品草稿，参考极团/91 plan-market）

**推广位两级归因**：sources（小红书/微信/抖音…）+ placements（唯一短码/绑默认产品）；`/s/{code}?pid=` + 二维码；cookie 30 天归因；来源×投放位×日 PV/UV/订单/有效订单报表

**P2 推广素材**：产品海报生成（主图+卖点+价格标签+投放位专属二维码，参考 172 海报推广）

## 七、风控（规则引擎，已定）

risk_rules 表驱动：IP 频控（分钟/时/日）、证件重复（同身份证/手机号 N 天内）、年龄区间、地址库硬校验、黑名单（IP/手机/身份证/地址关键词+自动拉黑）、地址敏感词；动作：拦截/需验证码/转人工；risk_hits 记录

## 八、API 与页面

**管理端 API**：auth；products（材料/说明/地址库绑定/标签）；**facets 配置**；address-libs（CRUD+导入导出）；channels+status_maps+logs；sources/placements+qrcode；orders（list/detail/set-express/mark-*/re-push/cancel/void/note/star/assign/followup/export/badges）；pay-records；risk；operators/roles；stats/dashboard（漏斗+秒返/月结收益）；settings；logs

**C端 API**：products（列表/详情，含材料与说明）、**facets**、numbers、orders（提交，按类型模板动态校验）、orders/query、pay/create、config

**管理端页面（Arco）**：订单中心（首页）/工作台看板/产品/**筛选配置**/地址库/渠道/推广位/支付流水/风控/账号角色/系统设置/日志

**C端页面（Vant）**：首页卡片流+**动态筛选器**/套餐详情（资费+激活说明+办理须知）/分步下单（按产品类型与材料配置动态渲染）/支付收银台/成功页/查单（进度条+物流）

## 九、数据表

operators、roles | **products（product_type/photos_required/photo_tier/activation_guide/first_recharge_desc/address_lib_id/tags/settlement_mode）** | **facet_configs** | address_libs、address_lib_entries、regions | channels、status_maps、api_logs、callback_logs | sources、placements、visit_stats | orders（七维+stage+rejected_reason+跟进字段+assignee+佣金与结算模式快照+idcard_hash+加密身份证）、order_events | pay_records | risk_rules、blacklists、risk_hits | op_logs、login_logs | install/ownka.sql

## 十、实施步骤

1. 后端骨架：TP8 + ownka.sql（含 regions 导入）+ 超管
2. 管理 API 基座：JWT/RBAC/操作日志
3. web/admin 骨架：Vite+Arco、登录、动态菜单
4. 产品管理 + 地址库 + 照片/说明配置 + 标签
5. **订单中心**：列表/筛选/快捷Tab/详情抽屉/备注/跟进/批量/导出（人工模式先跑通）
6. 渠道管理+状态映射+91 敢探号适配器
7. 支付：微信 JSAPI+支付宝 H5+回调+超时取消
8. 推广位归因 + facets 动态筛选 + 看板
9. 风控中心
10. web/h5 五页+归因联调
11. P2 预留项（宽带类型模板/商品市场导入/海报/月结批量）按需启动
12. 全链路验证

## 十一、验证方式

- EServer 指向 ownka.com/public，建库导入 SQL；构建两端前端
- 建产品：免费+0照、付费+双照、付费+四照各一，配激活说明与黑名单地址库；建来源「小红书」+投放位「笔记A」
- C端：筛选器 facet 按产品自动聚合；禁发省下单被拦；四照产品动态出现 4 项上传；携 /s/xxx 下单归因正确
- 后台：快捷 Tab 角标准；全局搜索直达抽屉；行内备注/星标/跟进到期提醒；填物流→激活→首充→秒返自动建议有效→收益报表；驳回订单原因可见可筛
- 支付：微信/支付宝小额支付→paid→自动推上游→事件进时间线

Sources：[号卡极团](https://www.jituan.com)、[172号卡](https://www.hk172.com/)、[号易](https://haoyiapp.com.cn)、[引流私域技巧（亿邦动力）](https://www.ebrun.com/20230803/524787.shtml)