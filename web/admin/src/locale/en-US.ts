import localeMessageBox from '@/components/message-box/locale/en-US';
import localeLogin from '@/views/login/locale/en-US';
import localeSettings from './en-US/settings';

export default {
  'menu.dashboard': 'Overview',
  'menu.orders': 'Orders',
  'menu.orders.list': 'Order List',
  'menu.openapi': 'Open API',
  'menu.export': 'Data Export',
  'menu.export.index': 'Data Export',
  'menu.products': 'Products',
  'menu.products.list': 'Product List',
  'menu.channels': 'Channels',
  'menu.channels.list': 'Channel List',
  'menu.risk': 'Risk Control',
  'menu.log': 'System Logs',
  'menu.risk.blacklist': 'Blacklist',
  'menu.log.channel': 'Channel Logs',
  'menu.settings': 'Settings',
  'menu.settings.base': 'General',
  'navbar.docs': 'Docs',
  'navbar.action.locale': 'Switch to English',
  ...localeSettings,
  ...localeMessageBox,
  ...localeLogin,
};
