import { defineConfig } from 'vitepress'

// 品牌色与系统后台同源的蓝
const brand = '#165DFF'

export default defineConfig({
  // 部署在官网站点 https://www.dianyuekeji.com/oms/ 下 → 文档实际路径 /oms/docs/
  // 若改到独立子域名，把 base 改成 '/'；若换目录，同步改这里
  base: '/oms/docs/',
  lang: 'zh-CN',
  title: 'HaoTeam OMS',
  description: '号卡极团订单管理系统完整使用教程：安装部署、管理端各模块、系统设置、客户端 H5 店铺与企业微信接入。',
  head: [['link', { rel: 'icon', type: 'image/png', href: '/logo.png' }]],
  cleanUrls: false,
  themeConfig: {
    logo: '/logo.png',
    siteTitle: 'HaoTeam OMS',
    nav: [
      { text: '入门', link: '/guide/intro', activeMatch: '/guide/' },
      { text: '管理端', link: '/admin/dashboard', activeMatch: '/admin/' },
      { text: '系统设置', link: '/settings/', activeMatch: '/settings/' },
      { text: '客户端 H5', link: '/h5/shop', activeMatch: '/h5/' },
      { text: '移动端', link: '/mobile/', activeMatch: '/mobile/' },
      { text: '企业微信', link: '/wecom/', activeMatch: '/wecom/' },
      { text: '常见问题', link: '/faq' },
      { text: '附录', link: '/appendix/permissions', activeMatch: '/appendix/' },
    ],
    sidebar: {
      '/guide/': [
        {
          text: '开始使用',
          items: [
            { text: '产品简介', link: '/guide/intro' },
            { text: '安装部署', link: '/guide/install' },
            { text: '授权激活', link: '/guide/license' },
            { text: '上线前配置清单', link: '/guide/setup-checklist' },
          ],
        },
      ],
      '/admin/': [
        {
          text: '管理端',
          items: [
            { text: '数据概览', link: '/admin/dashboard' },
            { text: '账户管理', link: '/admin/account' },
            { text: '产品管理', link: '/admin/product' },
            { text: '订单管理', link: '/admin/order' },
            { text: '订单跟进', link: '/admin/follow' },
            { text: '企微客户', link: '/admin/customer' },
            { text: '销售渠道', link: '/admin/sales' },
            { text: '渠道管理（上游对接）', link: '/admin/channel' },
            { text: '开放 API', link: '/admin/openapi' },
            { text: '数据导出中心', link: '/admin/export' },
            { text: '风控管理', link: '/admin/risk' },
            { text: '系统日志', link: '/admin/log' },
          ],
        },
      ],
      '/settings/': [
        {
          text: '系统设置',
          items: [
            { text: '设置总览', link: '/settings/' },
            { text: '基础信息', link: '/settings/site' },
            { text: '接口服务', link: '/settings/api' },
            { text: '支付配置', link: '/settings/pay' },
            { text: '微信配置', link: '/settings/wechat' },
            { text: '企业微信', link: '/settings/wecom' },
            { text: '风控规则', link: '/settings/risk' },
            { text: '安全防护', link: '/settings/security' },
            { text: '存储配置', link: '/settings/storage' },
            { text: '数据清理', link: '/settings/cleanup' },
            { text: '消息通知', link: '/settings/notify' },
            { text: '关于系统', link: '/settings/about' },
          ],
        },
      ],
      '/h5/': [
        {
          text: '客户端 H5 店铺',
          items: [
            { text: '店铺与商品', link: '/h5/shop' },
            { text: '下单与支付', link: '/h5/order' },
            { text: '订单查询', link: '/h5/query' },
            { text: '材料照片补传', link: '/h5/photo-link' },
            { text: '分享海报', link: '/h5/poster' },
          ],
        },
      ],
      '/mobile/': [
        {
          text: '移动端管理',
          items: [
            { text: '移动端总览', link: '/mobile/' },
          ],
        },
      ],
      '/wecom/': [
        {
          text: '企业微信',
          items: [
            { text: '接入总览与扫码登录', link: '/wecom/' },
            { text: '企微客户管理', link: '/wecom/customer' },
            { text: '应用消息通知', link: '/wecom/notify' },
            { text: '聊天侧边栏', link: '/wecom/sidebar' },
          ],
        },
      ],
      '/faq.md': [{ text: '常见问题', items: [{ text: '常见问题与排查', link: '/faq' }] }],
      '/appendix/': [
        {
          text: '附录',
          items: [
            { text: '权限点字典', link: '/appendix/permissions' },
            { text: '订单状态说明', link: '/appendix/status' },
            { text: '定时任务', link: '/appendix/cron' },
          ],
        },
      ],
    },
    search: {
      provider: 'local',
      options: {
        translations: {
          button: { buttonText: '搜索文档', buttonAriaLabel: '搜索文档' },
          modal: {
            noResultsText: '没有找到结果',
            resetButtonTitle: '清除查询条件',
            displayDetails: '显示详细列表',
            footer: { selectText: '选择', navigateText: '切换', closeText: '关闭' },
          },
        },
      },
    },
    outline: { level: [2, 3], label: '本页目录' },
    docFooter: { prev: '上一篇', next: '下一篇' },
    returnToTopLabel: '回到顶部',
    sidebarMenuLabel: '菜单',
    darkModeSwitchLabel: '主题',
    lightModeSwitchTitle: '切换到浅色模式',
    darkModeSwitchTitle: '切换到深色模式',
  },
  vue: {},
  markdown: { lineNumbers: false },
})
