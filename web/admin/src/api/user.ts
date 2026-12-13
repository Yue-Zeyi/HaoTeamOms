import axios from 'axios';

export interface LoginData {
  username: string;
  password: string;
  /** 人机验证票据（失败达阈值后必传，见 utils/captcha.ts） */
  captcha_token?: string;
  /** 是否 N 天免登录 */
  remember?: boolean;
}

export interface LoginRes {
  token: string;
  name: string;
  username: string;
  remember?: boolean;
  expires_in?: number;
  expires_at?: string;
}

export interface LoginPolicy {
  session_ttl_hours: number;
  remember_enabled: boolean;
  remember_days: number;
  remember_default: boolean;
}

/** 管理员登录 */
export function login(data: LoginData) {
  return axios.post<LoginRes>('/admin/login/login', data);
}

/** 登录页公开策略 */
export function getLoginPolicy() {
  return axios.get<LoginPolicy>('/admin/login/policy');
}

/** 当前管理员信息 */
export function getUserInfo() {
  return axios.get<{
    id: number;
    username: string;
    name: string;
    is_super: boolean;
    permissions: string[];
    wecom_customer_enabled: boolean;
    last_login_at: string;
  }>('/admin/login/me');
}
