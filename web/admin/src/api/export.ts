import axios from 'axios';
import type { HttpResponse } from '@/api/interceptor';

export interface ExportColumn {
  key: string;
  label: string;
  group: string;
  default: boolean;
}

export interface ExportOption {
  value: string | number;
  label: string;
}

export interface ExportMeta {
  columns: ExportColumn[];
  time_fields: ExportOption[];
  presets: ExportOption[];
  formats: ExportOption[];
  summary_dims: ExportOption[];
  default_columns: string[];
  can_pii_full: boolean;
  can_reveal_idcard: boolean;
  can_order_all: boolean;
  can_view_admin: boolean;
  can_view_sales: boolean;
  can_view_channel: boolean;
  can_view_product: boolean;
  can_view_openapi: boolean;
  can_view_finance: boolean;
  can_view_commission: boolean;
  can_view_upstream: boolean;
  options: {
    statuses: ExportOption[];
    pushStatuses: ExportOption[];
    payStatuses: ExportOption[];
    payKinds: ExportOption[];
    payMethods: ExportOption[];
    shipStatuses: ExportOption[];
    activeStatuses: ExportOption[];
    chargeStatuses: ExportOption[];
    financialStatuses: ExportOption[];
    archived: ExportOption[];
    productTypes: ExportOption[];
    operators: ExportOption[];
    hasRejects: ExportOption[];
    customerMatchStatuses: ExportOption[];
    openApiClients: ExportOption[];
  };
}

export interface ExportTask {
  id: number;
  object: string;
  object_label: string;
  time_field: string;
  time_field_label: string;
  preset: string;
  preset_label: string;
  range_start: string | null;
  range_end: string | null;
  range_text: string;
  filters: Record<string, any>;
  columns: string[];
  columns_count: number;
  summary_dim: string;
  summary_dim_label: string;
  masked: number;
  format: string;
  status: number;
  status_text: string;
  total_rows: number;
  file_name: string;
  file_size: number;
  has_summary: boolean;
  summary_file_name: string;
  summary_file_size: number;
  error_msg: string;
  started_at: string;
  finished_at: string;
  created_at: string;
  updated_at: string;
}

export interface ExportStats {
  tasks: number;
  completed: number;
  running: number;
  failed: number;
  rows: number;
  bytes: number;
  month_tasks: number;
}

export interface ExportCreatePayload {
  filters: Record<string, any>;
  time_field: string;
  preset: string;
  start_at?: string;
  end_at?: string;
  columns: string[];
  summary_dim: string;
  masked: number;
  format: string;
}

export function getExportMeta() {
  return axios.get<never, HttpResponse<ExportMeta>>('/admin/export/meta');
}

export function createExportTask(data: ExportCreatePayload) {
  return axios.post<never, HttpResponse<ExportTask>>('/admin/export/create', data);
}

export function getExportTasks(params: { page?: number; pageSize?: number; status?: number }) {
  return axios.get<never, HttpResponse<{
    list: ExportTask[];
    total: number;
    page: number;
    pageSize: number;
    stats: ExportStats;
  }>>('/admin/export/list', { params });
}

export function getExportTaskDetail(id: number) {
  return axios.get<never, HttpResponse<ExportTask>>('/admin/export/detail', { params: { id } });
}

export function deleteExportTask(id: number) {
  return axios.post<never, HttpResponse<{ id: number }>>('/admin/export/delete', { id });
}

export function retryExportTask(id: number) {
  return axios.post<never, HttpResponse<ExportTask>>('/admin/export/retry', { id });
}
