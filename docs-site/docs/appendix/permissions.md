# 附录：权限点字典

共 **91** 项权限点，分为 **13** 个分组。

> 本文档由脚本从 `app/service/Rbac.php::PERMISSIONS` 自动生成（2027-01-02）。
>
> - 系统不设角色表：权限按用户逐个勾选，超管绕过所有校验
> - 「高危」权限在后台权限配置里标红，分配时需谨慎
> - 「敏感字段」为字段级权限：无权限时，列表 / 详情 / 导出 / 统计中的佣金、财务或上游信息自动隐藏（新账户默认不授予）

## 数据概览（4 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `dashboard.view` | 查看数据概览（仅自己推广的数据） |  |  |
| `dashboard.view.all` | 查看全站数据概览 | 🔴 |  |
| `visit.view` | 查看访问统计（仅自己店铺） |  |  |
| `visit.view.all` | 查看全站访问统计 | 🔴 |  |

## 账户管理（2 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `admin.view` | 查看账户列表 |  |  |
| `admin.write` | 新增/编辑账户、重置密码 | 🔴 |  |

## 产品管理（8 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `product.view` | 查看产品 |  |  |
| `product.write` | 新增/编辑产品、上下架 |  |  |
| `product.del` | 删除产品 | 🔴 |  |
| `product.import` | 从上游导入产品 |  |  |
| `product.sync` | 手动同步上游商品（同步下架/立即同步） | 🔴 |  |
| `product.commission_view` | 查看商品佣金与结算规则（列表/详情/规格/导入/排序/筛选/侧边栏） | 🔴 | 是 |
| `product.api_pricing_view` | 查看开放 API 价格与佣金 | 🔴 | 是 |
| `product.upstream_info_view` | 查看上游渠道/编码/备注/原始数据 |  | 是 |

## 开放 API（3 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `openapi.view` | 查看 API 配置、调用日志与回调记录 |  |  |
| `openapi.manage` | 管理 API 配置、密钥与回调重发 | 🔴 |  |
| `openapi.balance` | 调整销售渠道 API 余额 | 🔴 |  |

## 数据导出（4 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `export.view` | 查看数据导出中心与导出记录 |  |  |
| `export.create` | 创建/下载/删除自己的导出任务 |  |  |
| `export.pii_full` | 导出明文客户信息（姓名/手机号/详细地址） | 🔴 |  |
| `order.export` | 导出订单（旧版兼容，等同数据导出查看+创建） |  |  |

## 订单管理（18 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `order.view` | 查看订单（仅自己推广的） |  |  |
| `order.view.all` | 查看全系统订单（不限归属） | 🔴 |  |
| `order.edit` | 编辑订单信息 |  |  |
| `order.commission` | 修改订单佣金 | 🔴 |  |
| `order.note` | 填写内部备注 |  |  |
| `order.push` | 推送/重推上游 |  |  |
| `order.cancel` | 取消订单 | 🔴 |  |
| `order.express` | 填写物流单号 |  |  |
| `order.activate` | 标记已激活 |  |  |
| `order.settle` | 置为已结算并完成订单 | 🔴 |  |
| `order.resend_photo` | 修改/补传照片 |  |  |
| `order.idcard.reveal` | 查看身份证明文 | 🔴 |  |
| `order.refund` | 发起退款 | 🔴 |  |
| `order.blacklist` | 从订单拉黑客户 |  |  |
| `order.archive` | 归档/恢复订单 |  |  |
| `order.purge` | 彻底删除订单（不可恢复） | 🔴 |  |
| `order.commission_view` | 查看订单佣金与佣金统计（列表/详情/导出/看板） | 🔴 | 是 |
| `order.finance_view` | 查看订单财务信息（支付/首充/退款/财务状态） | 🔴 | 是 |

## 企微客户（9 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `customer.view` | 查看客户（仅自己服务/推广的） |  |  |
| `customer.view.all` | 查看全部客户 | 🔴 |  |
| `customer.edit` | 编辑客户资料/备注 |  |  |
| `customer.tags` | 管理客户标签 |  |  |
| `customer.bind` | 绑定/解绑历史订单 |  |  |
| `customer.transfer` | 转交客户 | 🔴 |  |
| `customer.merge` | 合并重复客户 | 🔴 |  |
| `customer.link` | 生成客户专属下单链接 |  |  |
| `wecom.sidebar` | 使用企业微信聊天侧边栏 |  |  |

## 客服跟进（9 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `follow.view` | 查看客服工作台 |  |  |
| `follow.handle` | 处理跟进任务、认领/完成/延后 |  |  |
| `follow.assign` | 分配/转交跟进任务 |  |  |
| `follow.skip` | 跳过跟进节点 | 🔴 |  |
| `follow.force` | 强行完成/提前结束流程 | 🔴 |  |
| `follow.node` | 管理节点库 |  |  |
| `follow.flow` | 配置/发布跟进流程 | 🔴 |  |
| `follow.view.all` | 查看全部员工跟进任务 | 🔴 |  |
| `follow.report` | 查看跟进报表 |  |  |

## 销售渠道（4 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `sales.view` | 查看销售渠道（仅自己） |  |  |
| `sales.view.all` | 查看所有人的销售渠道 | 🔴 |  |
| `sales.write` | 新增/编辑渠道、启停 |  |  |
| `sales.del` | 删除销售渠道 | 🔴 |  |

## 渠道管理（6 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `channel.view` | 查看上游渠道 |  |  |
| `channel.write` | 新增/编辑渠道、启停 | 🔴 |  |
| `channel.del` | 删除上游渠道 | 🔴 |  |
| `channel.test` | 连通测试 |  |  |
| `channel.log` | 查看上游请求日志 |  |  |
| `channel.log_sensitive` | 查看上游日志原始报文（开启调试模式） | 🔴 |  |

## 系统日志（5 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `log.view` | 查看全部系统日志 |  |  |
| `log.audit` | 查看操作日志 |  |  |
| `log.apizes` | 查看 ApiZes 日志 |  |  |
| `log.channel` | 查看上游请求日志 |  |  |
| `log.verify` | 查看验证记录 |  |  |

## 风控管理（3 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `risk.view` | 查看黑名单 |  |  |
| `risk.write` | 新增/编辑/解除黑名单 |  |  |
| `risk.hits` | 查看风控命中记录 |  |  |

## 系统设置（16 项）

| 权限点 | 说明 | 高危 | 敏感字段 |
|---|---|:-:|:-:|
| `setting.view` | 查看系统设置 |  |  |
| `setting.site` | 修改基础信息/品牌展示 |  |  |
| `setting.api` | 修改接口服务（ApiZes/AI/物流订阅） |  |  |
| `setting.pay` | 修改支付配置与支付密钥 | 🔴 |  |
| `setting.wechat` | 修改微信配置（公众号/分享） | 🔴 |  |
| `setting.wecom` | 修改企业微信配置（应用/回调/客户联系） | 🔴 |  |
| `wecom.sync` | 同步企业微信成员与客户 | 🔴 |  |
| `setting.risk` | 修改风控规则 |  |  |
| `setting.security` | 修改安全防护/短信/查单策略 | 🔴 |  |
| `setting.storage` | 修改存储配置与存储凭证 | 🔴 |  |
| `setting.cleanup` | 数据清理配置与执行 | 🔴 |  |
| `setting.write` | 修改全部系统设置（兼容旧权限） | 🔴 |  |
| `notify.view` | 查看通知日志 |  |  |
| `notify.admin` | 配置全局通知通道与默认订阅 | 🔴 |  |
| `system.info` | 查看系统信息（版本/服务器/环境） | 🔴 |  |
| `system.update` | 在线更新（检查/升级/回滚） | 🔴 |  |

