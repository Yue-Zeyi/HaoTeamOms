<template>
  <div class="navbar" :class="{ 'is-collapsed': collapsedMenu }">
    <div class="left-side">
      <a-space :size="10">
        <div v-if="appStore.device !== 'mobile'" class="brand-logo">
          <img v-if="brandStore.displayLogo" :src="brandStore.displayLogo" alt="" class="brand-img" />
          <icon-sim-card v-else />
        </div>
        <span v-if="!collapsedMenu && appStore.device !== 'mobile'" class="brand-name">{{ brandStore.displayName }}</span>
        <icon-menu-fold
          v-if="!topMenu && appStore.device === 'mobile'"
          style="font-size: 22px; cursor: pointer"
          @click="toggleDrawerMenu"
        />
      </a-space>
    </div>
    <div class="center-side">
      <Menu v-if="topMenu" />
    </div>
    <ul class="right-side">
      <li>
        <a-tooltip content="全局搜索（Ctrl/⌘ K）">
          <a-button class="nav-btn" type="outline" shape="circle" @click="searchVisible = true">
            <template #icon><icon-search /></template>
          </a-button>
        </a-tooltip>
      </li>
      <li>
        <a-tooltip
          :content="
            theme === 'light' ? '切换深色模式' : '切换浅色模式'
          "
        >
          <a-button class="nav-btn" type="outline" shape="circle" @click="handleToggleTheme">
            <template #icon>
              <icon-moon-fill v-if="theme === 'dark'" />
              <icon-sun-fill v-else />
            </template>
          </a-button>
        </a-tooltip>
      </li>
      <li>
        <!-- 站内信铃铛：未读数角标 + 最近消息下拉 -->
        <a-popover
          v-model:popup-visible="notifyOpen"
          trigger="click"
          position="br"
          :content-style="{ padding: 0, width: '380px' }"
        >
          <a-badge :count="notifyCount" :max-count="99" :dot="false" :offset="[2, 2]">
            <a-button class="nav-btn" type="outline" shape="circle">
              <template #icon><icon-notification /></template>
            </a-button>
          </a-badge>
          <template #content>
            <div class="nt-pop">
              <div class="nt-pop-head">
                <span class="nt-pop-title">通知</span>
                <a-link v-if="notifyCount > 0" @click="markAllRead">全部已读</a-link>
              </div>
              <div v-if="notifyList.length === 0" class="nt-pop-empty">暂无通知</div>
              <div v-else class="nt-pop-list">
                <div
                  v-for="n in notifyList"
                  :key="n.id"
                  class="nt-pop-item"
                  :class="{ 'is-unread': !n.is_read }"
                  @click="openNotifyItem(n)"
                >
                  <div class="nt-pop-item-title">
                    <a-tag :color="ntLevelColor(n.level)" size="small">{{ n.eventText }}</a-tag>
                    <span class="nt-pop-item-text">{{ n.title }}</span>
                  </div>
                  <div class="nt-pop-item-time">{{ n.created_at }}</div>
                </div>
              </div>
              <div class="nt-pop-foot">
                <a-link @click="goNotifyLog">查看全部</a-link>
                <a-link @click="openNotifySetting">通知设置</a-link>
              </div>
            </div>
          </template>
        </a-popover>
      </li>
      <li>
        <a-tooltip :content="isFullscreen ? '退出全屏' : '进入全屏'">
          <a-button class="nav-btn" type="outline" shape="circle" @click="toggleFullScreen">
            <template #icon>
              <icon-fullscreen-exit v-if="isFullscreen" />
              <icon-fullscreen v-else />
            </template>
          </a-button>
        </a-tooltip>
      </li>
      <li>
        <a-dropdown trigger="click">
          <a-space class="user-chip" :size="8">
            <a-avatar :size="30" shape="circle" class="user-avatar">
              {{ avatarText }}
            </a-avatar>
            <span class="user-name">{{ userStore.name || '管理员' }}</span>
            <icon-down />
          </a-space>
          <template #content>
            <a-doption @click="openNotifySetting">
              <a-space>
                <icon-notification />
                <span>通知设置</span>
              </a-space>
            </a-doption>
            <a-doption @click="openShopSetting">
              <a-space>
                <icon-share-alt />
                <span>店铺设置</span>
              </a-space>
            </a-doption>
            <a-doption @click="openPwd">
              <a-space>
                <icon-lock />
                <span>修改密码</span>
              </a-space>
            </a-doption>
            <a-doption @click="handleLogout">
              <a-space>
                <icon-export />
                <span>退出登录</span>
              </a-space>
            </a-doption>
          </template>
        </a-dropdown>
      </li>
    </ul>

    <GlobalSearch v-model:visible="searchVisible" />

    <!-- 个人通知设置 -->
    <NotifySettingDrawer v-model:visible="notifySettingVisible" />
    <!-- 我的店铺设置 -->
    <ShopSettingDrawer v-model:visible="shopSettingVisible" />

    <!-- 修改密码 -->
    <a-modal
      v-model:visible="pwdVisible"
      title="修改密码"
      :mask-closable="false"
      @before-ok="submitPwd"
    >
      <a-form :model="pwdForm" layout="vertical">
        <a-form-item label="原密码" required field="old">
          <a-input-password v-model="pwdForm.old" placeholder="请输入当前密码" allow-clear />
        </a-form-item>
        <a-form-item label="新密码" required field="new" extra="至少 8 位，需同时包含字母和数字">
          <a-input-password v-model="pwdForm.new" placeholder="请输入新密码" allow-clear />
        </a-form-item>
        <a-form-item label="确认新密码" required field="confirm">
          <a-input-password v-model="pwdForm.confirm" placeholder="再次输入新密码" allow-clear />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, inject, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';
  import { useRouter } from 'vue-router';
  import { useDark, useToggle, useFullscreen } from '@vueuse/core';
  import { useAppStore, useUserStore } from '@/store';
  import { useBrandStore } from '@/store/modules/brand';
  import useUser from '@/hooks/user';
  import Menu from '@/components/menu/index.vue';
  import GlobalSearch from '@/components/global-search/index.vue';
  import NotifySettingDrawer from './notify-setting.vue';
  import ShopSettingDrawer from './shop-setting.vue';

  const appStore = useAppStore();
  const userStore = useUserStore();
  const brandStore = useBrandStore();
  onMounted(() => brandStore.load());
  const { logout } = useUser();
  const { isFullscreen, toggle: toggleFullScreen } = useFullscreen();

  const avatarText = computed(() => (userStore.name || '管').slice(0, 1));

  // ---------------- 站内信铃铛 ----------------
  const router = useRouter();

  const notifyOpen = ref(false);
  const notifyCount = ref(0);
  const notifyList = ref<Array<Record<string, any>>>([]);
  const notifySettingVisible = ref(false);
  const shopSettingVisible = ref(false);
  const searchVisible = ref(false);
  let notifyTimer: ReturnType<typeof setInterval> | null = null;

  const ntLevelColor = (lv: number) => (lv === 3 ? 'red' : lv === 2 ? 'orange' : 'gray');

  /**
   * 拉未读
   *
   * 30 秒轮询：无 Redis / 无长连接，这是成本最低的方案。
   * 只返回未读数 + 最近 10 条，响应很小。
   * 接口失败静默（铃铛不是关键功能，不该弹错误）。
   */
  const loadUnread = async () => {
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/unread');
      notifyCount.value = Number(r.data?.count ?? 0);
      notifyList.value = r.data?.list ?? [];
    } catch {
      // 静默失败
    }
  };

  const markAllRead = async () => {
    try {
      await axios.post('/admin/notify/read', { all: true });
      notifyCount.value = 0;
      notifyList.value = notifyList.value.map((n) => ({ ...n, is_read: 1 }));
    } catch {
      Message.error('操作失败');
    }
  };

  /** 点击某条：标记已读并跳到通知日志 */
  const openNotifyItem = async (n: Record<string, any>) => {
    if (!n.is_read) {
      try {
        await axios.post('/admin/notify/read', { ids: [n.id] });
        n.is_read = 1;
        notifyCount.value = Math.max(0, notifyCount.value - 1);
      } catch {
        // 忽略
      }
    }
    notifyOpen.value = false;
    // 后端按事件生成跳转地址（跟进任务进工作台、订单事件进订单列表等）
    const link = typeof n.link === 'string' && n.link.startsWith('/')
      ? n.link
      : '/logs/index?tab=notify';
    router.push(link);
  };

  const goNotifyLog = () => {
    notifyOpen.value = false;
    router.push({ path: '/logs/index', query: { tab: 'notify' } });
  };

  const openNotifySetting = () => {
    notifySettingVisible.value = true;
  };

  const openShopSetting = () => {
    shopSettingVisible.value = true;
  };

  onMounted(() => {
    loadUnread();
    notifyTimer = setInterval(loadUnread, 30000);
  });

  onBeforeUnmount(() => {
    if (notifyTimer) clearInterval(notifyTimer);
  });
  const theme = computed(() => appStore.theme);
  const topMenu = computed(() => appStore.topMenu && appStore.menu);
  /** 侧栏收起时导航栏只保留 logo 图标，不再显示系统名称 */
  const collapsedMenu = computed(() => appStore.menuCollapse);

  const isDark = useDark({
    selector: 'body',
    attribute: 'arco-theme',
    valueDark: 'dark',
    valueLight: 'light',
    storageKey: 'arco-theme',
    onChanged(dark: boolean) {
      appStore.toggleTheme(dark);
    },
  });
  const toggleTheme = useToggle(isDark);
  const handleToggleTheme = () => {
    toggleTheme();
  };
  const handleLogout = () => {
    logout();
  };

  // ---- 修改密码 ----
  const pwdVisible = ref(false);
  const pwdForm = reactive({ old: '', new: '', confirm: '' });

  const openPwd = () => {
    pwdForm.old = '';
    pwdForm.new = '';
    pwdForm.confirm = '';
    pwdVisible.value = true;
  };

  const submitPwd = async () => {
    if (!pwdForm.old || !pwdForm.new) {
      Message.warning('请填写原密码和新密码');
      return false;
    }
    if (pwdForm.new.length < 8) {
      Message.warning('新密码至少 8 位');
      return false;
    }
    if (!/[A-Za-z]/.test(pwdForm.new) || !/\d/.test(pwdForm.new)) {
      Message.warning('新密码需同时包含字母和数字');
      return false;
    }
    if (pwdForm.new !== pwdForm.confirm) {
      Message.warning('两次输入的新密码不一致');
      return false;
    }
    try {
      await axios.post('/admin/login/changePassword', {
        old_password: pwdForm.old,
        new_password: pwdForm.new,
        confirm_password: pwdForm.confirm,
      });
      Message.success('密码已修改，请重新登录');
      pwdVisible.value = false;
      setTimeout(() => logout(), 1200);
      return true;
    } catch {
      return false; // 拦截器已提示
    }
  };
  const toggleDrawerMenu = inject('toggleDrawerMenu') as () => void;
</script>

<style scoped lang="less">
  .navbar {
    display: flex;
    justify-content: space-between;
    height: 100%;
    background-color: var(--color-bg-2);
    border-bottom: 1px solid var(--color-border);
  }

  /**
   * 侧栏收起后宽度是 48px，菜单图标水平居中在 24px 处。
   * 导航栏 logo 若固定 padding-left:20px（图标中心在 35px）就会明显偏右，
   * 因此收起时把左边距收到 9px，让 30px 的 logo 中心也落在 24px。
   */
  .left-side {
    display: flex;
    align-items: center;
    padding-left: 20px;
    transition: padding-left 0.2s;
  }

  // 收起态：菜单图标中心实测在 25px，logo 宽 30px → padding-left 10px 才能中心重合
  &.is-collapsed .left-side {
    padding-left: 10px;
  }

  .brand-img {
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  /**
   * logo 容器保持透明：品牌图通常自带底色/形状，
   * 再叠一层蓝色渐变会出现"强行加蓝底"的观感。
   * 仅在没有 logo（回退到 icon-sim-card）时才给底色。
   */
  .brand-logo {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    font-size: 16px;
    border-radius: 8px;
    background: transparent;

    // 回退图标（无上传 logo 时）才需要底色衬托
    &:not(:has(.brand-img)) {
      color: #fff;
      background: linear-gradient(135deg, rgb(var(--arcoblue-5)), rgb(var(--arcoblue-7)));
    }
  }

  .brand-name {
    font-weight: 600;
    font-size: 15px;
    color: var(--color-text-1);
    white-space: nowrap;
  }

  .center-side {
    flex: 1;
  }

  // ===== 站内信铃铛弹层 =====
  .nt-pop {
    display: flex;
    flex-direction: column;
    max-height: 420px;
  }

  .nt-pop-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 14px;
    border-bottom: 1px solid var(--color-border-2);
  }

  .nt-pop-title {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
  }

  .nt-pop-empty {
    padding: 32px 14px;
    color: var(--color-text-3);
    font-size: 13px;
    text-align: center;
  }

  .nt-pop-list {
    flex: 1;
    overflow-y: auto;
  }

  .nt-pop-item {
    padding: 10px 14px;
    border-bottom: 1px solid var(--color-border-2);
    cursor: pointer;

    &:last-child { border-bottom: none; }
    &:hover { background: var(--color-fill-1); }

    // 未读左侧加一条竖线，一眼区分
    &.is-unread {
      border-left: 3px solid rgb(var(--arcoblue-6));
      padding-left: 11px;
    }
  }

  .nt-pop-item-title {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  .nt-pop-item-text {
    overflow: hidden;
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .nt-pop-item-time {
    margin-top: 3px;
    color: var(--color-text-3);
    font-size: 11.5px;
  }

  .nt-pop-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 8px 14px;
    border-top: 1px solid var(--color-border-2);
  }

  .right-side {
    display: flex;
    align-items: center;
    padding-right: 20px;
    list-style: none;
    li {
      display: flex;
      align-items: center;
      padding: 0 8px;
    }
    .nav-btn {
      border-color: rgb(var(--gray-2));
      color: rgb(var(--gray-8));
      font-size: 16px;
    }
    .user-chip {
      cursor: pointer;
      padding: 4px 8px;
      border-radius: 20px;
      &:hover {
        background: var(--color-fill-2);
      }
    }
    .user-avatar {
      color: #fff;
      font-size: 13px;
      background: linear-gradient(135deg, rgb(var(--arcoblue-5)), rgb(var(--arcoblue-7)));
    }
    .user-name {
      font-size: 13px;
      color: var(--color-text-1);
    }
  }
</style>
