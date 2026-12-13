import 'vue-router';

declare module 'vue-router' {
  interface RouteMeta {
    permission?: string; // RBAC 权限点（如 order.view），无权限点表示登录即可访问
    permissionAny?: string[]; // 任一权限点满足即可访问
    requiresWecomCustomer?: boolean; // 依赖企微「客户联系」能力（未开启时菜单隐藏、路由不可访问）
    requiresAuth: boolean; // Whether login is required to access the current page (every route must declare)
    icon?: string; // The icon show in the side menu
    locale?: string; // The locale name show in side menu and breadcrumb
    hideInMenu?: boolean; // If true, it is not displayed in the side menu
    hideChildrenInMenu?: boolean; // if set true, the children are not displayed in the side menu
    activeMenu?: string; // if set name, the menu will be highlighted according to the name you set
    order?: number; // Sort routing menu items. If set key, the higher the value, the more forward it is
    noAffix?: boolean; // if set true, the tag will not affix in the tab-bar
    ignoreCache?: boolean; // if set true, the page will not be cached
  }
}
