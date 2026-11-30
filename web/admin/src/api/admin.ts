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
  last_login_at: string | null;
  last_login_ip: string | null;
  created_at: string;
}

export interface PermGroupItem {
  code: string;
  label: string;
  high: boolean;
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

export function saveAdmin(data: Record<string, any>) {
  return axios.post('/admin/admin/save', data);
}

export function toggleAdminStatus(id: number, status: number) {
  return axios.post('/admin/admin/status', { id, status });
}

export function resetAdminPassword(id: number, password: string) {
  return axios.post('/admin/admin/resetPassword', { id, password });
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

export function saveSales(data: Record<string, any>) {
  return axios.post('/admin/sales/save', data);
}

export function toggleSalesStatus(id: number, status: number) {
  return axios.post('/admin/sales/status', { id, status });
}

export function deleteSales(id: number) {
  return axios.post('/admin/sales/del', { id });
}
