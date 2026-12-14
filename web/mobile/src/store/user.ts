import { defineStore } from 'pinia';
import { get } from '@/api/request';
import { myInfo } from '@/api';

/**
 * 当前登录用户与权限
 *
 * 权限判定与桌面端一致：超管绕过；其余按 permissions 数组判断。
 * 注意 permissions 初始必须是数组，别用真值判断「已加载」（空数组是 truthy）。
 */
export const useUserStore = defineStore('mobile-user', {
  state: () => ({
    name: '',
    username: '',
    isSuper: false,
    permissions: [] as string[],
    infoLoaded: false,
    /** 本人店铺码（推广链接用） */
    shopCode: '',
    /** 最近一次登录时间 / IP（「我的」页展示） */
    lastLoginAt: '',
    lastLoginIp: '',
  }),
  getters: {
    /** 权限已加载（用长度判断，不能用真值） */
    ready: (s) => s.infoLoaded,
  },
  actions: {
    has(perm: string): boolean {
      if (this.isSuper) return true;
      return this.permissions.includes(perm);
    },
    async fetchInfo() {
      const d = await myInfo();
      this.name = d.name || '';
      this.username = d.username || '';
      this.isSuper = Boolean(d.is_super);
      this.permissions = Array.isArray(d.permissions) ? d.permissions : [];
      this.lastLoginAt = String(d.last_login_at || '');
      this.lastLoginIp = String(d.last_login_ip || '');
      this.infoLoaded = true;
      return this.$state;
    },
    /** 拉取店铺码：产品推广、店铺链接都需要 */
    async fetchShop() {
      if (this.shopCode) return this.shopCode;
      try {
        const d: any = await get('/admin/admin/myShop');
        this.shopCode = String(d?.shop_code || '');
      } catch {
        this.shopCode = '';
      }
      return this.shopCode;
    },
    reset() {
      this.name = '';
      this.username = '';
      this.isSuper = false;
      this.permissions = [];
      this.infoLoaded = false;
      this.shopCode = '';
      this.lastLoginAt = '';
      this.lastLoginIp = '';
    },
  },
});
