import { defineStore } from 'pinia';
import { login as userLogin, getUserInfo, LoginData } from '@/api/user';
import { setToken, clearToken } from '@/utils/auth';
import { removeRouteListener } from '@/utils/route-listener';
import { UserState } from './types';
import useAppStore from '../app';

const useUserStore = defineStore('user', {
  state: (): UserState => ({
    name: undefined,
    avatar: undefined,
    job: undefined,
    organization: undefined,
    location: undefined,
    email: undefined,
    introduction: undefined,
    personalWebsite: undefined,
    jobName: undefined,
    organizationName: undefined,
    locationName: undefined,
    phone: undefined,
    registrationDate: undefined,
    accountId: undefined,
    certification: undefined,
    infoLoaded: false,
    // RBAC：权限点必须在 state 里声明，否则 $patch 写入后不响应
    isSuper: false,
    permissions: [],
    wecomCustomerEnabled: false,
  }),

  getters: {
    userInfo(state: UserState): UserState {
      return { ...state };
    },
  },

  actions: {
    // Set user's information
    setInfo(partial: Partial<UserState>) {
      this.$patch(partial);
    },

    // Reset user's information
    resetInfo() {
      this.$reset();
    },

    // Get user's information
    async info() {
      const res = await getUserInfo();
      const d = res.data as any;
      this.setInfo({
        name: d.name,
        accountId: d.id ? String(d.id) : undefined,
        isSuper: Boolean(d.is_super),
        permissions: Array.isArray(d.permissions) ? d.permissions : [],
        wecomCustomerEnabled: Boolean(d.wecom_customer_enabled),
        infoLoaded: true,
      });
    },

    // Login
    async login(loginForm: LoginData) {
      try {
        const res = await userLogin(loginForm);
        setToken(res.data.token, Boolean(res.data.remember ?? loginForm.remember));
      } catch (err) {
        clearToken();
        throw err;
      }
    },
    logoutCallBack() {
      const appStore = useAppStore();
      this.resetInfo();
      clearToken();
      removeRouteListener();
      appStore.clearServerMenu();
    },
    // Logout（本系统登出为客户端行为）
    async logout() {
      this.logoutCallBack();
    },
  },
});

export default useUserStore;
