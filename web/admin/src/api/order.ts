import axios from 'axios';

export interface OrderRow {
  // ---- 物流订阅（按运单号回填）----
  logisticsStatus?: string;
  logisticsSubStatus?: string;
  logisticsStatusText?: string;
  logisticsStatusColor?: string;
  logisticsUpdatedAt?: string;
  logisticsSubscribed?: boolean;
  id: number;
  order_no: string;
  orderSource?: string;
  apiOrderId?: string;
  product_id: number;
  product_title: string;
  receiver_name: string;
  receiver_phone: string;
  receiver_city: string;
  receiver_province?: string;
  receiver_district?: string;
  receiver_address?: string;
  channel_order_no?: string | null;
  commission?: string | null;
  rebate_type?: number | null;
  pushText?: string;
  rebateText?: string;
  receiverIdcard?: string;
  iccid?: string | null;
  device_no?: string | null;
  productType?: string;
  activation_time?: string | null;
  recharge_amount?: string | null;
  financial_reason?: string | null;
  submitted_at?: string | null;
  completed_at?: string | null;
  create_ip?: string | null;
  select_number: string | null;
  status: number;
  statusText: string;
  push_status: number;
  push_count: number;
  reject_reason: string | null;
  financial_status: number | null;
  financialText: string;
  shipText?: string;
  activeText?: string;
  express_company: string | null;
  express_no: string | null;
  source: string | null;
  customer_id?: number | null;
  customerName?: string;
  customer_match_status?: string | null;
  customer_link_source?: string | null;
  customer_phone_mismatch?: number;
  service_admin_id?: number | null;
  service_admin_name?: string | null;
  admin_note: string | null;
  created_at: string;
  // ---- 归档 ----
  archived_at?: string | null;
  archived_by?: number | null;
  archive_reason?: string | null;
  archivedByName?: string;
  // ---- 支付信息 ----
  pay_status?: number;
  payText?: string;
  pay_amount?: string | number | null;
  pay_method?: string | null;
  payMethodText?: string;
  pay_transaction_id?: string | null;
  pay_time?: string | null;
  // ---- 关联单数（同手机号 / 同身份证，受数据范围限制）----
  phoneOrderCount?: number;
  idcardOrderCount?: number;
  // ---- 关联订单弹窗专用 ----
  productTitle?: string;
  isCurrent?: boolean;
  promo_user_name?: string | null;
  promo_channel_name?: string | null;
}

export interface OrderEvent {
  id: number;
  type: string;
  title: string;
  content: string | null;
  operator: string;
  created_at: string;
}

export interface OrderPush {
  id: number;
  push_no: number;
  api_order_id: string;
  payload: string | null;
  response: string | null;
  status: number;
  error_msg: string | null;
  pushed_at: string | null;
}

/** 上游回调日志（channel_logs.direction=2） */
export interface CallbackLog {
  id: number;
  channel_id: number | null;
  api_path: string;
  request: Record<string, any> | string | null;
  response: Record<string, any> | string | null;
  source_ip: string | null;
  created_at: string;
}

export interface QueryField {
  key: string;
  label: string;
  local: string;
  upstream: string;
  changed: boolean;
}

export interface QueryPreview {
  token: string;
  queried_at: string;
  query_key: string;
  query_target: string;
  push_no: number;
  api_order_id: string;
  upstream_status_name: string;
  fields: QueryField[];
  changed_count: number;
  /** 本次查单的上游原始请求（已脱敏）与响应（不超过 16KB） */
  raw_request?: string;
  raw_response?: string;
}

export interface NewOrderAlert {
  id: number;
  order_no: string;
  orderSource?: string;
  apiOrderId?: string;
  product_id: number;
  product_title: string;
  cover_img: string;
  receiver_name: string;
  receiver_phone: string;
  push_status: number;
  push_count: number;
  pushText: string;
  created_at: string;
}

export interface PhotoRequirement {
  key: 'idcard_front' | 'idcard_back' | 'idcard_hand' | 'photo4';
  label: string;
  required: boolean;
  hint: string;
  demo: string;
  uploaded: boolean;
}

export interface OrderDetail extends Record<string, any> {
  id: number;
  order_no: string;
  statusText: string;
  receiver_idcard_masked: string;
  receiver_idcard_plain?: string;
  photos: Record<string, { file: string; token: string; size: number }>;
  product_snapshot: Record<string, any>;
  photoRequirements?: PhotoRequirement[];
  photoLinkExpiresAt?: string;
  photoLinkActive?: boolean;
  events?: OrderEvent[];
  pushes?: OrderPush[];
}

export function getOrderList(params: Record<string, any>) {
  return axios.get<{
    list: OrderRow[];
    total: number;
    badges: Record<string, number>;
  }>('/admin/order/list', { params });
}

export function getOrderDetail(id: number, reveal?: boolean) {
  return axios.get<{
    order: OrderDetail;
    events: OrderEvent[];
    pushes: OrderPush[];
    callbackLogs: CallbackLog[];
    logistics?: {
      logistics_status?: string;
      sub_status?: string;
      statusText?: string;
      statusColor?: string;
      updatedAt?: string;
      details?: Array<Record<string, any>>;
    };
  }>(
    '/admin/order/detail',
    { params: { id, reveal: reveal ? 1 : 0 } }
  );
}

/**
 * 同手机号 / 同身份证的关联订单
 *
 * 条件由后端从订单 id 反查，前端不传手机号/身份证原文，
 * 避免这个接口变成「按任意手机号查单」的入口。
 */
export function getRelatedOrders(
  id: number,
  type: 'phone' | 'idcard',
  params?: { page?: number; pageSize?: number }
) {
  return axios.get<{ list: OrderRow[]; total: number; page: number; pageSize: number; type: string }>(
    '/admin/order/related',
    { params: { id, type, ...(params ?? {}) } }
  );
}

export function pushOrder(id: number, productId?: number, receiver?: Record<string, any>, specId?: number) {
  return axios.post('/admin/order/push', {
    id,
    ...(productId ? { productId } : {}),
    ...(specId ? { specId } : {}),
    ...(receiver ?? {}),
  });
}

/** 手动查单：只返回上游数据与本系统字段对比，不落库 */
export function queryOrderUpstream(id: number, pushId?: number) {
  return axios.post<QueryPreview>('/admin/order/queryUpstream', pushId ? { id, pushId } : { id });
}

/** 确认查单结果写入本系统 */
export function confirmOrderUpstream(id: number, token: string) {
  return axios.post<{ changed: string[] }>('/admin/order/confirmUpstream', { id, token });
}

/** 新订单右下角提醒（afterId=0 只取基线，不返回历史单） */
export function getNewOrderAlerts(afterId: number) {
  return axios.get<{ items: NewOrderAlert[]; lastId: number }>('/admin/order/newAlerts', {
    params: { afterId },
  });
}

export function updateOrder(data: Record<string, any>) {
  return axios.post<{ changed: number; fields: string[] }>('/admin/order/update', data);
}

export function noteOrder(id: number, note: string) {
  return axios.post('/admin/order/note', { id, note });
}

export function cancelOrder(id: number, reason?: string) {
  return axios.post('/admin/order/cancel', { id, reason });
}

export function setOrderExpress(
  id: number,
  company: string,
  no: string,
  deviceNo?: string,
  deliveryMode: 'express' | 'none' = 'express',
) {
  return axios.post('/admin/order/setExpress', {
    id,
    company,
    no,
    delivery_mode: deliveryMode,
    ...(deviceNo !== undefined ? { device_no: deviceNo } : {}),
  });
}

export function markOrderActivated(id: number) {
  return axios.post('/admin/order/markActivated', { id });
}

/** 置为结算：财务状态=已结算，订单状态=已完成 */
export function settleOrder(id: number) {
  return axios.post('/admin/order/settle', { id });
}

export interface PhotoSaveResult {
  local_saved: boolean;
  upstream_synced: boolean | null;
  upstream_msg: string;
  changed: string[];
}

export function uploadOrderPhoto(file: File) {
  const form = new FormData();
  form.append('file', file);
  return axios.post<{ token: string; preview: string; path: string; size: number }>(
    '/admin/order/uploadPhoto',
    form,
    { headers: { 'Content-Type': 'multipart/form-data' } }
  );
}

export function resendOrderPhotos(
  id: number,
  photos: Record<string, string>,
  syncOnly = false
) {
  return axios.post<PhotoSaveResult>('/admin/order/resendPhotos', {
    id,
    photos,
    sync_only: syncOnly ? 1 : 0,
  });
}

/** 获取/重新生成客户专属照片上传链接 */
export function getOrderPhotoLink(id: number, regenerate = false) {
  return axios.post<{ url: string; expires_at: string; regenerated: boolean }>(
    '/admin/order/photoLink',
    { id, regenerate: regenerate ? 1 : 0 }
  );
}

/** 实时在网查询（ApiZes） */
export function checkOrderOnline(id: number) {
  return axios.post<{
    mobile: string; status: string; carrier: string; area: string; inNet: boolean; raw: any;
  }>('/admin/order/checkOnline', { id });
}

/** 物流轨迹查询：默认优先取订阅缓存，refresh=true 强制实时查询（ApiZes） */
export function checkOrderExpress(id: number, expressCode = 'auto', refresh = false) {
  return axios.post<{
    express_no: string;
    company: string;
    logo?: string;
    traces: Array<Record<string, any>>;
    source?: 'subscription' | 'apizes';
    updated_at?: string;
    statusText?: string;
    statusColor?: string;
    raw?: any;
  }>('/admin/order/checkExpress', { id, expressCode, refresh });
}

export interface PayQueryResult {
  supported: boolean;
  paid: boolean;
  status: string;
  statusText: string;
  amount: number;
  transaction_id: string;
  msg: string;
  raw: Record<string, any>;
  updated: boolean;
  provider: string;
  provider_code: string;
  local_pay_status: number;
  local_pay_status_text: string;
}

/** 主动向支付平台查询支付状态（回调丢失时使用） */
export function queryOrderPay(id: number) {
  return axios.post<PayQueryResult>('/admin/order/queryPay', { id });
}

/** 批量重推上游 */
export function batchPushOrders(ids: number[]) {
  return axios.post<{
    success: Array<{ id: number; order_no: string }>;
    failed: Array<{ id: number; order_no?: string; msg: string }>;
    skipped: Array<{ id: number; order_no?: string; msg: string }>;
  }>('/admin/order/batchPush', { ids });
}

/** 批量追加内部备注（不覆盖已有备注） */
export function batchNoteOrders(ids: number[], note: string) {
  return axios.post<{ done: number; skipped: Array<{ id: number; msg: string }> }>('/admin/order/batchNote', { ids, note });
}

/** 批量转交当前未完成的人工跟进任务；adminId=0 表示公共池 */
export function batchReassignOrders(ids: number[], adminId: number) {
  return axios.post<{
    orders: number;
    runs: number;
    skipped: Array<{ id: number; msg: string }>;
  }>('/admin/order/batchReassign', { ids, admin_id: adminId });
}

/** 批量修改主状态 / 激活状态 */
export function batchUpdateOrderStatus(
  ids: number[],
  data: { status?: number; active_status?: number; reason?: string }
) {
  return axios.post<{ updated: number; skipped: Array<{ id: number; order_no?: string; msg: string }> }>(
    '/admin/order/batchUpdateStatus',
    { ids, ...data }
  );
}

/** 批量归档终态订单（已完成 / 订单失败） */
export function batchArchiveOrders(ids: number[], reason = '') {  return axios.post<{
    archived: number;
    skipped: Array<{ id: number; order_no?: string; msg: string }>;
  }>('/admin/order/batchArchive', { ids, reason });
}

/** 批量恢复已归档订单 */
export function batchUnarchiveOrders(ids: number[]) {
  return axios.post<{
    restored: number;
    skipped: Array<{ id: number; order_no?: string; msg: string }>;
  }>('/admin/order/batchUnarchive', { ids });
}

export interface PurgePreviewItem {
  id: number;
  order_no: string;
  statusText: string;
  eligible: boolean;
  reasons: string[];
}

export interface PurgePreview {
  total: number;
  eligible: number;
  blocked: number;
  items: PurgePreviewItem[];
  /** 彻底删除预览的关联数据量 */
  summary?: {
    orders: number;
    refunds: number;
    pushes: number;
    events: number;
    follow: number;
    notifications: number;
    channel_logs: number;
    apizes: number;
    risk_hits: number;
    photos: number;
    photos_local: number;
    photos_cloud: number;
    logistics: number;
  };
}

/** 彻底删除前置校验 */
export function previewPurgeOrders(ids: number[]) {
  return axios.post<PurgePreview>('/admin/order/purgePreview', { ids });
}

/** 彻底删除已归档订单（不可恢复） */
export function batchPurgeOrders(ids: number[]) {
  return axios.post<{
    deleted: number;
    order_nos: string[];
    relations: Record<string, number>;
    photos_deleted: number;
  }>('/admin/order/batchPurge', { ids });
}

/** 发起退款（服务端强制全额，且同一订单只能退一次） */
export function refundOrder(id: number, reason?: string) {
  return axios.post<{ msg: string; amount: number }>('/admin/order/refund', {
    id,
    reason: reason ?? '',
  });
}
