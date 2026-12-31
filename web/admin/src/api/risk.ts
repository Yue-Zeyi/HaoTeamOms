import axios from 'axios';

export interface BlacklistRow {
  id: number;
  type: number;
  typeText: string;
  value_masked: string;
  reason: string | null;
  operator: string;
  status: number;
  created_at: string;
}

export function getBlacklist(params: Record<string, any>) {
  return axios.get<{ list: BlacklistRow[]; total: number }>('/admin/blacklist/list', { params });
}

export function addBlacklist(data: { type: number; value: string; reason?: string }) {
  return axios.post<{ id: number; masked: string }>('/admin/blacklist/add', data);
}

/** 编辑黑名单（类型 / 内容 / 原因；启用状态由 toggle 单独控制） */
export function editBlacklist(data: { id: number; type: number; value: string; reason?: string }) {
  return axios.post<{ id: number; masked: string }>('/admin/blacklist/edit', data);
}

export function toggleBlacklist(id: number, status: number) {
  return axios.post('/admin/blacklist/toggle', { id, status });
}

export function deleteBlacklist(id: number) {
  return axios.post('/admin/blacklist/del', { id });
}

export function blacklistFromOrder(orderId: number, target: 'phone' | 'idcard', reason?: string) {
  return axios.post<{ masked: string }>('/admin/blacklist/fromOrder', { orderId, target, reason });
}

// ---------- 渠道日志 ----------
export interface LogRow {
  id: number;
  channel_id: number | null;
  channelName: string;
  direction: number;
  directionText: string;
  api_path: string;
  cost_ms: number | null;
  source_ip: string | null;
  created_at: string;
  request_preview: string;
  response_preview: string;
  hasDebug?: boolean;
}

export function getLogList(params: Record<string, any>) {
  return axios.get<{ list: LogRow[]; total: number }>('/admin/log/list', { params });
}

export function getLogDetail(id: number) {
  return axios.get<Record<string, any>>('/admin/log/detail', { params: { id } });
}

export function getChannelLogDebugStatus() {
  return axios.get<Record<string, any>>('/admin/log/debugStatus');
}

export function startChannelLogDebug(data: {
  channel_id: number;
  minutes: number;
  reason: string;
}) {
  return axios.post<Record<string, any>>('/admin/log/debugStart', data);
}

export function stopChannelLogDebug() {
  return axios.post<Record<string, any>>('/admin/log/debugStop');
}

export function getChannelLogDebugPayload(id: number) {
  return axios.get<Record<string, any>>('/admin/log/debugPayload', { params: { id } });
}
