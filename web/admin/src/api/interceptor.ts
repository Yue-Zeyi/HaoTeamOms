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

axios.interceptors.response.use(
  (response: AxiosResponse<HttpResponse>) => {
    const res = response.data;
    // HTTP 层错误信封（404/500 等后端异常）
    if (typeof res.code !== 'number') {
      return Promise.reject(new Error('响应格式异常'));
    }
    if (res.code !== 0) {
      // 未登录 / 登录失效 → 跳登录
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

      /**
       * 业务错误：把 code / msg / data 挂到 Error 上再抛。
       *
       * 原来的实现只抛 new Error(msg)，调用方拿不到 code 和 data，
       * 导致「登录失败剩余次数」「需要人机验证」这类结构化信息全部丢失，
       * 页面只能显示一句通用的错误文案。
       */
      /**
       * 静默错误：登录 / 人机验证 / 发短信这类接口由页面自己内联展示，
       * 不再弹全局 toast（否则登录页会同时出现 toast + 内联红字，重复且吵）。
       */
      const silent =
        /\/(login\/login|captcha\/(verify|config)|verify\/sendSms)/i.test(response.config?.url ?? '') ||
        (response.config?.headers as any)?.['X-Silent-Error'] === '1';

      if (!silent) {
        Message.error({ content: res.msg || '请求失败', duration: 5 * 1000 });
      }
      return Promise.reject(withMeta(new Error(res.msg || 'Error'), res));
    }
    return res;
  },
  (error) => {
    // HTTP 非 2xx（网络错误/502 等）
    const msg = error?.response?.data?.msg || error?.message || '网络请求失败';
    Message.error({ content: msg, duration: 5 * 1000 });
    return Promise.reject(error);
  }
);
