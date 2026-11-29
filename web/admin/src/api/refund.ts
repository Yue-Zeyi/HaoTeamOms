import axios from 'axios';

export interface RefundRow {
  id: number;
  order_id: number;
  order_no: string;
  amount: string | number;
  reason_code: string;
  reason_label?: string;
  reasonLabel?: string;
  reason_text: string;
  status: number;
  statusText?: string;
  reject_reason?: string | null;
  admin_note?: string | null;
  review_admin_name?: string | null;
  reviewed_at?: string | null;
  refunded_at?: string | null;
  apply_ip?: string | null;
  refund_no?: string | null;
  gateway?: string | null;
  gateway_msg?: string | null;
  refund_transaction_id?: string | null;
  created_at: string;
  updated_at?: string;
  receiver_name?: string;
  receiver_phone?: string;
  product_title?: string;
  order_status?: number;
  orderStatusText?: string;
  pay_status?: number;
  pay_amount?: string | number;
  pay_method?: string;
  payMethodText?: string;
  pay_transaction_id?: string;
  pay_time?: string;
  order_created_at?: string;
}

export function getRefundList(params: Record<string, any>) {
  return axios.get<{
    list: RefundRow[];
    total: number;
    page: number;
    pageSize: number;
    stats: Record<number, number>;
    labels: Record<number, string>;
  }>('/admin/refund/list', { params });
}

export function getRefundDetail(id: number) {
  return axios.get<{ request: RefundRow; order: Record<string, any> }>('/admin/refund/detail', {
    params: { id },
  });
}

export function approveRefund(id: number) {
  return axios.post('/admin/refund/approve', { id }) as unknown as Promise<{ code: number; msg: string; data: unknown }>;
}

export function rejectRefund(id: number, rejectReason: string, adminNote = '') {
  return axios.post('/admin/refund/reject', {
    id,
    reject_reason: rejectReason,
    admin_note: adminNote,
  }) as unknown as Promise<{ code: number; msg: string; data: unknown }>;
}
