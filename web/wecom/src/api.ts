import axios from 'axios';

const TOKEN_KEY = 'wecom_sidebar_token';

export function getToken(): string {
  try {
    return localStorage.getItem(TOKEN_KEY) || '';
  } catch {
    return '';
  }
}

export function setToken(token: string): void {
  try {
    localStorage.setItem(TOKEN_KEY, token);
  } catch {
    /* 隐私模式忽略 */
  }
}

export function clearToken(): void {
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch {
    /* 忽略 */
  }
}

export function oauthUrl(): string {
  const url = new URL(location.href);
  url.searchParams.delete('wecom_token');
  url.searchParams.delete('wecom_error');
  const redirect = url.pathname + (url.search || '');
  return `/admin/wecom/sidebarOauth?redirect=${encodeURIComponent(redirect)}`;
}

const http = axios.create({ baseURL: '', timeout: 20000 });

http.interceptors.request.use((config) => {
  const token = getToken();
  if (token) {
    config.headers = config.headers || {};
    (config.headers as any).Authorization = `Bearer ${token}`;
  }
  return config;
});

http.interceptors.response.use(
  (resp) => {
    const res = resp.data;
    if (typeof res?.code !== 'number') {
      return Promise.reject(new Error('响应格式异常'));
    }
    if (res.code !== 0) {
      const err = new Error(res.msg || '请求失败') as Error & { code?: number; data?: any };
      err.code = res.code;
      err.data = res.data;
      if (res.code === 401 && !String(resp.config?.url || '').includes('/wecom/exchange')) {
        clearToken();
        location.href = oauthUrl();
      }
      return Promise.reject(err);
    }
    return res;
  },
  (err) => {
    const res = err?.response?.data;
    if (res && typeof res.code === 'number') {
      const e = new Error(res.msg || '请求失败') as Error & { code?: number; data?: any };
      e.code = res.code;
      e.data = res.data;
      // HTTP 401 会走 error 分支；必须在这里也清 token 并重新走 OAuth，
      // 否则侧栏会一直拿着过期 token 显示“登录状态已变更”。
      if (res.code === 401 && !String(err?.config?.url || '').includes('/wecom/exchange')) {
        clearToken();
        location.href = oauthUrl();
      }
      return Promise.reject(e);
    }
    return Promise.reject(new Error(err?.message || '网络请求失败'));
  },
);

export async function exchange(oneTime: string): Promise<any> {
  const res: any = await http.post('/admin/wecom/exchange', { token: oneTime });
  return res.data;
}

export async function getContext(external: string): Promise<any> {
  const res: any = await http.get('/admin/wecomSidebar/context', { params: { external_userid: external } });
  return res.data;
}

export async function syncCustomer(external: string): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/syncCustomer', { external_userid: external });
  return res.data;
}

export async function getCustomers(keyword = '', page = 1): Promise<any> {
  const res: any = await http.get('/admin/wecomSidebar/customers', {
    params: { keyword: keyword || undefined, page, pageSize: 20 },
  });
  return res.data;
}

export async function prepareSend(external: string, type: string, extra: Record<string, any> = {}): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/sendPayload', {
    external_userid: external,
    type,
    ...extra,
  });
  return res.data;
}

export async function getOrders(external: string, status?: number, page = 1): Promise<any> {
  const res: any = await http.get('/admin/wecomSidebar/orders', {
    params: { external_userid: external, status: status ?? undefined, page, pageSize: 10 },
  });
  return res.data;
}

export async function getProducts(external: string, keyword = '', operator = '', sort = ''): Promise<any> {
  const res: any = await http.get('/admin/wecomSidebar/products', {
    params: { external_userid: external, keyword: keyword || undefined, operator: operator || undefined, sort: sort || undefined },
  });
  return res.data;
}

export async function saveTags(external: string, tags: string[]): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/tags', { external_userid: external, tags });
  return res.data;
}

export async function pushTags(external: string): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/pushTags', { external_userid: external });
  return res.data;
}

export async function addNote(external: string, content: string): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/note', { external_userid: external, content });
  return res.data;
}

export async function transferCustomer(external: string, adminId: number): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/transfer', {
    external_userid: external,
    service_admin_id: adminId,
  });
  return res.data;
}

export async function completeRun(external: string, runId: number): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/complete', { external_userid: external, run_id: runId });
  return res.data;
}

export async function deferRun(external: string, runId: number, nextAt: string, reason = ''): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/defer', {
    external_userid: external,
    run_id: runId,
    next_at: nextAt,
    reason,
  });
  return res.data;
}

export async function createLink(external: string, productId?: number): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/link', {
    external_userid: external,
    product_id: productId || undefined,
    days: 7,
  });
  return res.data;
}

export async function createProductCard(external: string, productId: number): Promise<any> {
  const res: any = await http.post('/admin/wecomSidebar/productCard', {
    external_userid: external,
    product_id: productId,
  });
  return res.data;
}

export async function getAdmins(): Promise<any[]> {
  const res: any = await http.get('/admin/wecomSidebar/admins');
  return res.data?.list ?? [];
}

export async function getJsConfig(url: string): Promise<any> {
  const res: any = await http.get('/admin/wecom/jsConfig', { params: { url } });
  return res.data;
}

export default http;
