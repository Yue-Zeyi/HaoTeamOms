import axios from 'axios';

export interface OrderRow {
  id: number;
  order_no: string;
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
  number_status: number | null;
  numberText: string;
  financial_status: number | null;
  financialText: string;
  express_company: string | null;
  express_no: string | null;
  source: string | null;
  admin_note: string | null;
  created_at: string;
  // ---- 支付信息 ----
  pay_status?: number;
  payText?: string;
  pay_amount?: string | number | null;
  pay_method?: string | null;
  payMethodText?: string;
  pay_transaction_id?: string | null;
  pay_time?: string | null;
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

export interface OrderDetail extends Record<string, any> {
  id: number;
  order_no: string;
  statusText: string;
  receiver_idcard_masked: string;
  receiver_idcard_plain?: string;
  photos: Record<string, { file: string; token: string; size: number }>;
  product_snapshot: Record<string, any>;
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
  return axios.get<{ order: OrderDetail; events: OrderEvent[]; pushes: OrderPush[] }>(
    '/admin/order/detail',
    { params: { id, reveal: reveal ? 1 : 0 } }
  );
}

export function pushOrder(id: number, productId?: number) {
  return axios.post('/admin/order/push', productId ? { id, productId } : { id });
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

export function setOrderExpress(id: number, company: string, no: string) {
  return axios.post('/admin/order/setExpress', { id, company, no });
}

export function markOrderActivated(id: number) {
  return axios.post('/admin/order/markActivated', { id });
}

export function uploadOrderPhoto(file: File) {
  const form = new FormData();
  form.append('file', file);
  return axios.post<{ token: string }>('/admin/order/uploadPhoto', form, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
}

export function resendOrderPhotos(id: number, photos: Record<string, string>) {
  return axios.post('/admin/order/resendPhotos', { id, photos });
}

/** 实时在网查询（ApiZes） */
export function checkOrderOnline(id: number) {
  return axios.post<{
    mobile: string; status: string; carrier: string; area: string; inNet: boolean; raw: any;
  }>('/admin/order/checkOnline', { id });
}

/** 物流轨迹查询（ApiZes） */
export function checkOrderExpress(id: number, expressCode = 'auto') {
  return axios.post<{
    express_no: string;
    company: string;
    traces: Array<Record<string, any>>;
    raw: any;
  }>('/admin/order/checkExpress', { id, expressCode });
}

/** 发起退款（amount 留空 = 全额） */
export function refundOrder(id: number, amount?: number, reason?: string) {
  return axios.post<{ msg: string; amount: number }>('/admin/order/refund', {
    id,
    amount: amount ?? '',
    reason: reason ?? '',
  });
}
