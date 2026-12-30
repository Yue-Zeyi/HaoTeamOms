import axios from 'axios';

/** 账户管理 */
export interface AdminUser {
  id: number;
  username: string;
  name: string;
  is_super: boolean;
  status: number;
  /** 店铺标识码（C 端路径 /site/s/{shop_code}） */
  shop_code: string;
  /** 企业微信绑定 */
  wecom_userid?: string | null;
  wecom_name?: string | null;
  wecom_status?: number;
  permissions: string[];
  perm_count: number;
  /** 运营数据：累计订单 / 累计佣金 / 客户数 / 本月订单 / 本月佣金 / 渠道数 */
  order_count: number;
  commission_total: number;
  customer_count: number;
  month_orders: number;
  month_commission: number;
  channel_count: number;
  /** 工作进度：跟进任务总数 / 已完成 / 待跟进 / 逾期 */
  follow_total: number;
  follow_done: number;
  follow_pending: number;
  follow_overdue: number;
  /** 登录失败锁定状态（按账号+IP，后台可手动解除） */
  locked?: boolean;
  lock_remain?: number;
  lock_minutes?: number;
  last_login_at: string | null;
  last_login_ip: string | null;
  created_at: string;
}

export interface PermGroupItem {
  code: string;
  label: string;
  high: boolean;
  field?: boolean;
}

export type PermGroups = Record<string, PermGroupItem[]>;

export function getAdminList(params: {
  keyword?: string;
  /** 店铺标识码（模糊） */
  shopCode?: string;
  /** 启用状态：1 启用 / 0 禁用 */
  status?: number;
  page?: number;
  pageSize?: number;
}) {
  return axios.get<never, {
    code: number;
    msg: string;
    data: {
      list: AdminUser[];
      total: number;
      page: number;
      groups: PermGroups;
      stats: { users: number; enabled: number; month_orders: number; month_commission: number };
    };
  }>('/admin/admin/list', { params });
}

export function getAdminDetail(id: number) {
  return axios.get<never, { code: number; msg: string; data: AdminUser }>('/admin/admin/detail', { params: { id } });
}

/** 账户业绩分析（推广业绩 + 跟进业绩） */
export interface AdminPerformanceSummary {
  orders: number;
  paid: number;
  paid_rate: number;
  pay_amount: number;
  avg_amount: number;
  commission: number;
  pushed: number;
  push_rate: number;
  shipped: number;
  ship_rate: number;
  active: number;
  active_rate: number;
  pending: number;
  submitted: number;
  completed: number;
  failed: number;
  critical: number;
  customers: number;
}

export interface AdminPerformance {
  account: {
    id: number;
    username: string;
    name: string;
    shop_code: string;
    status: number;
    is_super: boolean;
    created_at: string;
    last_login_at: string;
  };
  range: {
    start: string;
    end: string;
    prev_start: string;
    prev_end: string;
    days: number;
    dimension: 'day' | 'month';
  };
  summary: AdminPerformanceSummary;
  previous: AdminPerformanceSummary;
  lifetime: AdminPerformanceSummary;
  growth: {
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
    customers: number;
  };
  trend: Array<{
    period: string;
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
    shipped: number;
    active: number;
  }>;
  funnel: Array<{ key: string; label: string; value: number; rate: number }>;
  products: Array<{
    product_id: number;
    title: string;
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
  }>;
  channels: Array<{
    channel_id: number;
    name: string;
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
  }>;
  follow: {
    created: number;
    done: number;
    pending: number;
    overdue: number;
    completion_rate: number;
    overdue_rate: number;
    avg_minutes: number | null;
  };
  rank: {
    orders_rank: number | null;
    commission_rank: number | null;
    account_count: number;
    avg_orders: number;
    avg_commission: number;
    scope: string;
  };
  status_distribution: Array<{ key: string; label: string; value: number }>;
}

export function getAdminPerformance(
  id: number,
  params: { start?: string; end?: string; dimension?: 'day' | 'month' },
) {
  return axios.get<never, { code: number; msg: string; data: AdminPerformance }>('/admin/admin/performance', {
    params: { id, ...params },
  });
}

export function saveAdmin(data: Record<string, any>) {
  return axios.post('/admin/admin/save', data);
}

export function toggleAdminStatus(id: number, status: number) {
  return axios.post('/admin/admin/status', { id, status });
}

export function resetAdminPassword(id: number, password: string) {
  return axios.post('/admin/admin/resetPassword', { id, password });
}

/** 解除登录失败锁定（只清失败计数和锁定，不改账号状态/密码） */
export function unlockAdmin(id: number) {
  return axios.post('/admin/admin/unlock', { id });
}

export function deleteAdmin(id: number) {
  return axios.post('/admin/admin/del', { id });
}

/** 销售渠道 */
export interface SalesChannel {
  id: number;
  code: string;
  name: string;
  platform: string | null;
  platform_text: string;
  owner_id: number | null;
  owner_name: string;
  /** 是否属于当前登录用户 */
  is_mine: boolean;
  remark: string | null;
  status: number;
  sort: number;
  full_url: string;
  total_orders: number;
  total_commission: number;
  month_orders: number;
  month_commission: number;
  created_at: string;
}

export interface SalesListData {
  list: SalesChannel[];
  total: number;
  page: number;
  stats: {
    total: number;
    enabled: number;
    month_orders: number;
    month_commission: number;
  };
  /** 常用平台预设（自由文本的快捷选项） */
  platforms: string[];
}

export function getSalesList(params: { keyword?: string; platform?: string; status?: string; page?: number; pageSize?: number }) {
  return axios.get<never, { code: number; msg: string; data: SalesListData }>('/admin/sales/list', { params });
}

export function getSalesAll() {
  return axios.get<never, { code: number; msg: string; data: { list: Array<{ id: number; code: string; name: string; label: string }> } }>(
    '/admin/sales/all',
  );
}

export function getSalesDetail(id: number) {
  return axios.get<never, { code: number; msg: string; data: SalesChannel }>('/admin/sales/detail', { params: { id } });
}

export interface SalesAnalytics {
  channel: {
    id: number;
    name: string;
    code: string;
    platform: string;
    owner_name: string;
    status: number;
  };
  range: { start: string; end: string };
  visit: {
    home_pv: number;
    product_pv: number;
    order_pv: number;
    pay_pv: number;
    result_pv: number;
    home_to_product: number;
    product_to_order: number;
    order_to_pay: number;
    order_to_result: number;
    pay_to_result: number;
    total_visits: number;
  };
  orders: {
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
    pushed: number;
    shipped: number;
    active: number;
    failed: number;
    critical: number;
    customers: number;
  };
  conversion: {
    browse_rate: number;
    product_to_order_page: number;
    order_page_result: number;
    order_pay_rate: number;
    order_ship_rate: number;
    order_active_rate: number;
  };
  trend: Array<{
    date: string;
    home_pv: number;
    product_pv: number;
    order_pv: number;
    pay_pv: number;
    result_pv: number;
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
  }>;
  products: Array<{
    product_id: number;
    title: string;
    orders: number;
    paid: number;
    pay_amount: number;
    commission: number;
  }>;
}

export function getSalesAnalytics(id: number, params: { start?: string; end?: string }) {
  return axios.get<never, { code: number; msg: string; data: SalesAnalytics }>('/admin/sales/analytics', {
    params: { id, ...params },
  });
}

export function saveSales(data: Record<string, any>) {
  return axios.post('/admin/sales/save', data);
}

export function toggleSalesStatus(id: number, status: number) {
  return axios.post('/admin/sales/status', { id, status });
}

export function deleteSales(id: number) {
  return axios.post('/admin/sales/del', { id });
}
