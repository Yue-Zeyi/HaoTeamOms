import axios from 'axios';

export interface LoginData {
  username: string;
  password: string;
  /** 人机验证票据（失败达阈值后必传，见 utils/captcha.ts） */
  captcha_token?: string;
}

export interface LoginRes {
  token: string;
  name: string;
  username: string;
}

/** 管理员登录 */
export function login(data: LoginData) {
  return axios.post<LoginRes>('/admin/login/login', data);
}

/** 当前管理员信息 */
export function getUserInfo() {
  return axios.get<{
    id: number;
    username: string;
    name: string;
    role: string;
    is_super: boolean;
    permissions: string[];
    last_login_at: string;
  }>('/admin/login/me');
}
