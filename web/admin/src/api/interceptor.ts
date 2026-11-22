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
        return Promise.reject(new Error(res.msg || '未登录'));
      }
      Message.error({ content: res.msg || '请求失败', duration: 5 * 1000 });
      return Promise.reject(new Error(res.msg || 'Error'));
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
