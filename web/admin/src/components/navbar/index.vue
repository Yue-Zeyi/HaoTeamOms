<template>
  <div class="navbar" :class="{ 'is-collapsed': collapsedMenu }">
    <div class="left-side">
      <a-space :size="10">
        <div class="brand-logo">
          <img v-if="brandStore.displayLogo" :src="brandStore.displayLogo" alt="" class="brand-img" />
          <icon-sim-card v-else />
        </div>
        <span v-if="!collapsedMenu" class="brand-name">{{ brandStore.displayName }}</span>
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
  import { computed, inject, onMounted, reactive, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';
  import { useDark, useToggle, useFullscreen } from '@vueuse/core';
  import { useAppStore, useUserStore } from '@/store';
  import { useBrandStore } from '@/store/modules/brand';
  import useUser from '@/hooks/user';
  import Menu from '@/components/menu/index.vue';

  const appStore = useAppStore();
  const userStore = useUserStore();
  const brandStore = useBrandStore();
  onMounted(() => brandStore.load());
  const { logout } = useUser();
  const { isFullscreen, toggle: toggleFullScreen } = useFullscreen();

  const avatarText = computed(() => (userStore.name || '管').slice(0, 1));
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
