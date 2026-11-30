import axios from 'axios';
import type { AxiosRequestConfig, AxiosResponse } from 'axios';
import { Message, Modal } from '@arco-design/web-vue';
import { useUserStore } from '@/store';
import { getToken } from '@/utils/auth';

// 后端统一响应信封 {code, msg, data}，code=0 成功
export interface HttpResponse<T = unknown> {
  code: number;
  msg: string;
  data: T;
}

if (import.meta.env.VITE_API_BASE_URL) {
  axios.defaults.baseURL = import.meta.env.VITE_API_BASE_URL;
}

axios.interceptors.request.use(
  (config: AxiosRequestConfig) => {
    const token = getToken();
    if (token) {
      if (!config.headers) {
        config.headers = {};
      }
      config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
  },
  (error) => Promise.reject(error)
);

/**
 * 把后端信封的 code / msg / data 挂到 Error 实例上
 * 让调用方能 `if (e.code === 428)` 做结构化处理，而不是只能读 message。
 */
function withMeta(err: Error, res: any): Error {
  (err as any).code = res?.code;
  (err as any).msg = res?.msg;
  (err as any).data = res?.data;
  return err;
}

/**
 * 业务错误统一处理
 *
 * 后端现在会返回真实 HTTP 状态（401/403/404/422/428/429/5xx），
 * 同时保留 {code,msg,data} 信封；这里无论从成功分支还是 error 分支进来，
 * 都要把 code/data 挂到 Error 上，避免登录页等结构化处理失效。
 */
function handleEnvelopeError(res: HttpResponse, config?: AxiosRequestConfig): Promise<never> {
  if (res.code === 401) {
    Modal.error({
      title: '登录失效',
      content: res.msg || '请重新登录',
      okText: '重新登录',
      async onOk() {
        const userStore = useUserStore();
        await userStore.logout();
        window.location.href = '/manage/login';
      },
    });
    return Promise.reject(withMeta(new Error(res.msg || '未登录'), res));
  }

  const silent =
    /\/(login\/login|captcha\/(verify|config)|verify\/sendSms)/i.test(config?.url ?? '') ||
    (config?.headers as any)?.['X-Silent-Error'] === '1';

  if (!silent) {
    Message.error({ content: res.msg || '请求失败', duration: 5 * 1000 });
  }
  return Promise.reject(withMeta(new Error(res.msg || 'Error'), res));
}

axios.interceptors.response.use(
  (response: AxiosResponse<HttpResponse>) => {
    const res = response.data;
    if (typeof res.code !== 'number') {
      return Promise.reject(new Error('响应格式异常'));
    }
    if (res.code !== 0) {
      // 兼容仍有部分接口返回 HTTP 200 + 非 0 code 的情况
      return handleEnvelopeError(res, response.config);
    }
    return res;
  },
  (error) => {
    const res = error?.response?.data;
    if (res && typeof res.code === 'number') {
      return handleEnvelopeError(res, error.config);
    }
    const msg = error?.response?.data?.msg || error?.message || '网络请求失败';
    Message.error({ content: msg, duration: 5 * 1000 });
    return Promise.reject(error);
  }
);
