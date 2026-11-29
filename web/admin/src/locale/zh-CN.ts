import localeMessageBox from '@/components/message-box/locale/zh-CN';
import localeLogin from '@/views/login/locale/zh-CN';
import localeSettings from './zh-CN/settings';

export default {
  'menu.dashboard': '数据概览',
  'menu.admin': '账户管理',
  'menu.admin.list': '账户列表',
  'menu.users': '账户管理',
  'menu.users.list': '账户列表',
  'menu.sales': '销售渠道',
  'menu.sales.list': '渠道列表',
  'menu.orders': '订单管理',
  'menu.orders.list': '订单列表',
  'menu.products': '产品管理',
  'menu.products.list': '产品列表',
  'menu.channels': '对接渠道',
  'menu.channels.list': '渠道列表',
  'menu.risk': '风控管理',
  'menu.log': '系统日志',
  'menu.risk.blacklist': '黑名单',
  'menu.risk.hits': '风控命中',
  'menu.log.channel': '渠道日志',
  'menu.follow.service': '订单跟进',
  'menu.follow.workbench': '工作台',
  'menu.follow.nodes': '节点库',
  'menu.follow.flows': '流程配置',
  'menu.settings': '系统设置',
  'menu.settings.base': '基础配置',
  'navbar.docs': '文档中心',
  'navbar.action.locale': '切换为中文',
  ...localeSettings,
  ...localeMessageBox,
  ...localeLogin,
  // 系统品牌文案（覆盖脚手架默认值）
  'login.form.title': 'HaoTeam OMS',
  'login.form.subTitle': 'HaoTeam OMS · 号卡极团订单管理',
};
