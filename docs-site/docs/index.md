---
layout: home
hero:
  name: HaoTeam OMS
  text: 号卡极团订单管理系统 · 使用教程
  tagline: 私域运营团队的号卡 / 宽带 / 设备订单管理平台 —— 从宝塔部署到日常运营的完整操作手册
  actions:
    - theme: brand
      text: 快速开始
      link: /guide/intro
    - theme: alt
      text: 宝塔部署教程
      link: /guide/install
    - theme: alt
      text: 常见问题
      link: /faq
features:
  - icon: 📊
    title: 管理端核心模块
    details: 数据概览、产品、订单、跟进、客户、渠道、开放 API、数据导出、风控与日志，每个模块都有分步图文教程。
    link: /admin/dashboard
    linkText: 查看管理端教程
  - icon: 🏪
    title: 客户端 H5 店铺
    details: 新版首页与多维筛选、多规格套餐、AI 选卡、智能填写、在线支付、自助查单、补传材料与客服常见问题。
    link: /h5/shop
    linkText: 查看客户端教程
  - icon: 📱
    title: 移动端管理
    details: 手机浏览器打开 /m/ 即可用原账号登录：工作台、订单搜索与处理、跟进任务、产品资料与店铺设置。
    link: /mobile/
    linkText: 查看移动端教程
  - icon: 💼
    title: 企业微信集成
    details: 扫码登录、客户档案与标签同步、员工活码、应用消息通知、聊天侧边栏一键发送。
    link: /wecom/
    linkText: 查看企微教程
  - icon: 🔗
    title: 11 家上游直连
    details: 卡业联盟、广梦云、号易、敢探号、172、号卡极团、云号卡、天号城、号氪云、号码之家（宽带）与同系统 HaoTeam OMS，按适配器扩展。
    link: /admin/channel
    linkText: 渠道管理
  - icon: 🔌
    title: 开放 API
    details: 独立应用、签名鉴权、权限范围、预充值余额、商品 / 选号 / 下单 / 查单 / 补照片与回调，可对接另一套 HaoTeam OMS。
    link: /admin/openapi
    linkText: 开放 API 教程
  - icon: 🔐
    title: 权限与安全
    details: 90 项权限点（含敏感字段可见权限）按岗位分配，数据隔离到人；身份证加密、照片签名访问、操作留痕、登录防护。
    link: /appendix/permissions
    linkText: 权限点字典
  - icon: 🖥
    title: 私有化部署
    details: 宝塔面板详细部署步骤、Nginx 配置、定时任务与排障；数据在自己的服务器，在线更新经授权中心验签分发。
    link: /guide/install
    linkText: 宝塔部署教程
---

## 教程怎么读

| 您的角色 | 推荐阅读路径 |
|---|---|
| 系统管理员 | [安装部署](/guide/install) → [授权激活](/guide/license) → [上线前配置清单](/guide/setup-checklist) → [系统设置](/settings/) |
| 运营 / 店主 | [产品管理](/admin/product) → [订单管理](/admin/order) → [数据导出](/admin/export) → [销售渠道](/admin/sales) → [客户端 H5](/h5/shop) |
| 客服 | [订单跟进](/admin/follow) → [企微客户](/admin/customer) → [订单查询](/h5/query) → [移动端管理](/mobile/) |
| 财务 | [订单管理 · 履约与结算](/admin/order) → [数据导出](/admin/export) → [数据概览](/admin/dashboard) → [风控管理](/admin/risk) |
| 技术 / 对接方 | [渠道管理](/admin/channel) → [开放 API](/admin/openapi) |

::: tip 当前教程基于
HaoTeam OMS **v1.3.38**（2026-12-31）。功能说明已按当前版本更新；部分后台与 H5 配图沿用早期版本截图，界面细节以实际系统为准。
:::
