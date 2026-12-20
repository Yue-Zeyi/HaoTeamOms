import axios from 'axios';
import type { HttpResponse } from '@/api/interceptor';

export interface OpenApiClient {
  id: number;
  name: string;
  sales_channel_id: number | null;
  sales_channel_code: string;
  sales_channel_name: string;
  api_enabled: number;
  api_key: string;
  api_secret_set: boolean;
  scopes: string[];
  allowed_ips: string;
  order_callback_url: string;
  product_callback_url: string;
  rate_limit: number;
  photo_mode: 'transfer' | 'direct';
  api_balance: string;
  api_last_used_at: string;
  remark: string;
}

export interface OpenApiStats {
  clients: number;
  api_enabled: number;
  total_balance: number;
  pending_callbacks: number;
  failed_callbacks: number;
  calls_today: number;
  callbacks_today: number;
}

export interface OpenApiScopeOption {
  value: string;
  label: string;
}

export function getOpenApiClients() {
  return axios.get<never, HttpResponse<{ list: OpenApiClient[]; stats: OpenApiStats; scopes: OpenApiScopeOption[] }>>(
    '/admin/openapi/clients'
  );
}

export function saveOpenApiClient(data: Record<string, any>) {
  return axios.post<never, HttpResponse<{ client: OpenApiClient; new_secret: string }>>(
    '/admin/openapi/clientSave',
    data
  );
}

export function deleteOpenApiClient(id: number) {
  return axios.post<never, HttpResponse<{ id: number }>>('/admin/openapi/deleteClient', { id });
}

export function rotateOpenApiKey(clientId: number) {
  return axios.post<never, HttpResponse<{ api_key: string; api_secret: string; client: OpenApiClient }>>(
    '/admin/openapi/rotateKey',
    { client_id: clientId }
  );
}

export function adjustOpenApiBalance(data: { client_id: number; amount: number; type: string; remark?: string }) {
  return axios.post<never, HttpResponse<{ balance: number }>>('/admin/openapi/balanceAdjust', data);
}

export function getOpenApiBalanceLogs(params: { client_id?: number; page?: number; pageSize?: number }) {
  return axios.get<never, HttpResponse<{ list: any[]; total: number; page: number; pageSize: number }>>(
    '/admin/openapi/balanceLogs',
    { params }
  );
}

export function getOpenApiClientProducts(clientId: number) {
  return axios.get<never, HttpResponse<{ list: any[]; client: { id: number; name: string } }>>(
    '/admin/openapi/clientProducts',
    { params: { client_id: clientId } }
  );
}

export function saveOpenApiClientPricing(data: { client_id: number; items: any[] }) {
  return axios.post<never, HttpResponse<{ saved: number }>>('/admin/openapi/clientPricing', data);
}

export function getOpenApiAnalytics(id: number, params: { start?: string; end?: string; dimension?: string }) {
  return axios.get<never, HttpResponse<any>>('/admin/openapi/analytics', {
    params: { id, ...params },
  });
}

export function getOpenApiLogs(params: Record<string, any>) {
  return axios.get<never, HttpResponse<{ list: any[]; total: number; page: number; pageSize: number }>>(
    '/admin/openapi/logs',
    { params }
  );
}

export function getOpenApiCallbacks(params: Record<string, any>) {
  return axios.get<never, HttpResponse<{ list: any[]; total: number; page: number; pageSize: number }>>(
    '/admin/openapi/callbacks',
    { params }
  );
}

export function resendOpenApiCallback(id: number) {
  return axios.post<never, HttpResponse<{}>>('/admin/openapi/callbackResend', { id });
}

export function getOpenApiDocConfig() {
  return axios.get<never, HttpResponse<{ doc_url: string; password: string }>>('/admin/openapi/docConfig');
}

export function saveOpenApiDocPassword(password: string) {
  return axios.post<never, HttpResponse<{}>>('/admin/openapi/saveDocPassword', { password });
}
