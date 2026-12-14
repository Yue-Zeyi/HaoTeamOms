import { get, post } from './request';

/* ---------------- 登录与账户 ---------------- */

export interface LoginData {
  username: string;
  password: string;
  captcha_token?: string;
  remember?: boolean;
}

export function login(data: LoginData) {
  return post<{ token: string; name: string; username: string; expires_in?: number }>('/admin/login/login', data);
}

export function loginPolicy() {
  return get<{ session_ttl_hours: number; remember_enabled: boolean; remember_days: number; remember_default: boolean }>(
    '/admin/login/policy',
  );
}

export function myInfo() {
  return get<{ id: number; username: string; name: string; is_super: boolean; permissions: string[]; wecom_customer_enabled?: boolean }>(
    '/admin/login/me',
  );
}

/* ---------------- 数据概览 ---------------- */

export function overview() {
  return get<Record<string, any>>('/admin/stats/overview');
}

/* ---------------- 订单 ---------------- */

export interface OrderQuery {
  page?: number;
  pageSize?: number;
  status?: number | string;
  orderNo?: string;
  receiverPhone?: string;
  receiverName?: string;
  archived?: string;
  [key: string]: any;
}

export interface OrderRow {
  id: number;
  order_no: string;
  channel_order_no?: string;
  status: number;
  statusText?: string;
  product_title?: string;
  product_id?: number;
  receiver_name?: string;
  receiver_phone?: string;
  receiver_province?: string;
  receiver_city?: string;
  receiver_district?: string;
  receiver_address?: string;
  select_number?: string;
  iccid?: string;
  express_company?: string;
  express_no?: string;
  commission?: number | string;
  rebateText?: string;
  pay_status?: number;
  pay_amount?: number | string;
  payText?: string;
  shipText?: string;
  activeText?: string;
  pushText?: string;
  push_status?: number;
  created_at?: string;
  completed_at?: string;
  reject_reason?: string;
  admin_note?: string;
  promo_user_name?: string;
  promoUserName?: string;
  promoChannelName?: string;
  [key: string]: any;
}

export function orderList(query: OrderQuery) {
  return get<{ list: OrderRow[]; total: number; badges?: Record<string, number> }>('/admin/order/list', query);
}

export function orderDetail(id: number) {
  return get<Record<string, any>>('/admin/order/detail', { id });
}

export function orderPush(id: number) {
  return post('/admin/order/push', { id });
}

export function orderNote(id: number, note: string) {
  return post('/admin/order/note', { id, note });
}

export function orderExpress(id: number, company: string, expressNo: string) {
  return post('/admin/order/setExpress', { id, company, no: expressNo });
}

/* ---------------- 订单跟进 ---------------- */

export interface FollowTask {
  id: number;
  order_id: number;
  order_no?: string;
  node_title?: string;
  due_at?: string;
  status?: number;
  receiver_name?: string;
  receiver_phone?: string;
  product_title?: string;
  [key: string]: any;
}

export function followStats() {
  return get<Record<string, any>>('/admin/follow/stats');
}

export function followTasks(params: Record<string, any>) {
  return get<{ list: FollowTask[]; total: number }>('/admin/follow/tasks', params);
}

export function followComplete(id: number, payload: Record<string, any> = {}) {
  return post('/admin/follow/complete', { id, ...payload });
}

export function followSkip(id: number, reason = '') {
  return post('/admin/follow/skip', { id, reason });
}

export function followDefer(id: number, minutes = 60) {
  return post('/admin/follow/defer', { id, minutes });
}
