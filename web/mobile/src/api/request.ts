import axios, { type AxiosRequestConfig } from 'axios';
import { showToast } from 'vant';
import { readToken, clearToken } from '@/utils/token';

/**
 * 移动端请求实例
 *
 * 与桌面端同一套后端契约：{code, msg, data}
 * - 401：清 token 并跳登录
 * - code=403：后端用 HTTP200 表示无权限，这里直接提示并 reject，避免页面误当成功
 */
const instance = axios.create({
  baseURL: '',
  timeout: 20000,
  headers: { 'Content-Type': 'application/json' },
});

// 登录、验证码等接口失败时由页面内联提示，不弹全局 toast
const SILENT = /\/(login\/login|login\/policy|captcha\/)/i;

instance.interceptors.request.use((config) => {
  const token = readToken();
  if (token) {
    config.headers = config.headers || {};
    (config.headers as any).Authorization = `Bearer ${token}`;
  }
  return config;
});

instance.interceptors.response.use(
  (res) => {
    const body = res.data;
    // 非信封响应（文件流等）原样返回
    if (!body || typeof body !== 'object' || !('code' in body)) {
      return body;
    }
    if (body.code === 401) {
      clearToken();
      // 已在登录页时不再跳转，否则多个并发 401 会造成反复刷新
      if (!location.pathname.startsWith('/m/login')) {
        const redirect = encodeURIComponent(location.pathname + location.search);
        location.replace(`/m/login?redirect=${redirect}`);
      }
      return Promise.reject(Object.assign(new Error(body.msg || '登录已过期'), { code: 401, data: body.data }));
    }
    if (body.code !== 0) {
      const err: any = new Error(body.msg || '请求失败');
      err.code = body.code;
      err.data = body.data;
      if (!SILENT.test(res.config?.url || '')) {
        showToast({ message: err.message, position: 'top' });
      }
      return Promise.reject(err);
    }
    return body.data;
  },
  (error) => {
    const status = error?.response?.status;
    const msg =
      status === 401
        ? '登录已过期，请重新登录'
        : status === 403
          ? '没有该操作权限'
          : status === 429
            ? '操作太频繁，请稍后再试'
            : error?.message?.includes('timeout')
              ? '网络超时，请重试'
              : '网络异常，请检查网络';
    if (status === 401) {
      clearToken();
      if (!location.pathname.startsWith('/m/login')) {
        location.replace('/m/login');
      }
    } else if (!SILENT.test(error?.config?.url || '')) {
      showToast({ message: msg, position: 'top' });
    }
    return Promise.reject(error);
  },
);

export function get<T = any>(url: string, params?: Record<string, any>, config?: AxiosRequestConfig): Promise<T> {
  return instance.get(url, { params, ...config }) as unknown as Promise<T>;
}

export function post<T = any>(url: string, data?: any, config?: AxiosRequestConfig): Promise<T> {
  return instance.post(url, data, config) as unknown as Promise<T>;
}

export default instance;
