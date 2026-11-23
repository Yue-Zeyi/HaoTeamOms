<template>
  <div class="login-page">
    <div class="login-box">
      <!--
        左侧品牌区：只有插图
        系统名与图标统一放在右侧表单标题行 —— 两处都写品牌名会重复，
        而且左侧要放文案就得压小插图，视觉重心变散。
      -->
      <aside class="brand-pane">
        <img class="bp-illustration" :src="illustration" alt="" />
      </aside>

      <!-- 右侧表单区 -->
      <main class="form-pane">
        <LoginForm />
      </main>
    </div>

    <div class="copyright">{{ copyright }}</div>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useBrandStore } from '@/store/modules/brand';
  import LoginForm from './components/login-form.vue';

  const brandStore = useBrandStore();

  /**
   * 登录页插图
   *
   * 系统资源目录 /storage/brand/ 内，随仓库提供。
   * 不跟随「系统设置 → 品牌素材」的 logo 变化 —— 这是后台登录页专用的
   * 场景插画，不是品牌标识，避免运营换 logo 时把这张图也换掉。
   */
  const illustration = '/storage/brand/login/illustration.jpg';

  const copyright = computed(() => {
    const y = new Date().getFullYear();
    return `© ${y} ${brandStore.displayName}`;
  });
</script>

<style lang="less" scoped>
  /**
   * 登录页：左品牌插图 + 右表单的双栏卡片
   *
   * 历史：先做过「550px 深色 banner + 卖点文案」，后来简化成单卡片。
   * 现在改回双栏，但左栏只放品牌和一张场景插图 —— 不写卖点文案，
   * 视觉上更像产品入口，也不占额外信息带宽。
   */
  .login-page {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: 100vh;
    padding: 24px 16px 40px;
    background: var(--color-fill-2);
    // 斜向浅色分割，避免纯灰底过于单调
    background-image:
      linear-gradient(115deg, rgba(var(--arcoblue-6), 0.045) 0%, transparent 42%),
      linear-gradient(295deg, rgba(var(--arcoblue-6), 0.035) 0%, transparent 38%);
  }

  .login-box {
    display: flex;
    width: 860px;
    max-width: 100%;
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 14px;
    box-shadow: 0 12px 48px rgba(0, 0, 0, 0.1);
  }

  /* ---------- 左：品牌插图 ---------- */
  .brand-pane {
    flex: 0 0 44%;
    /**
     * 与插图底色完全一致（取自 illustration.jpg 四角像素 #465dfb）
     *
     * 插图自带不透明蓝底，左栏若用渐变，图片会露出明显的矩形边界。
     * 用同一纯色后图片与背景融为一体；左上角再叠一层极淡高光避免死板。
     */
    background: #465dfb;
    background-image: linear-gradient(
      165deg,
      rgba(255, 255, 255, 0.1) 0%,
      rgba(255, 255, 255, 0) 55%
    );
  }

  .bp-illustration {
    display: block;
    width: 100%;
    height: 100%;
    // 插图自带蓝底，cover 铺满整栏（比例 1:1，栏位较高时上下会裁掉少量留白，不影响主体）
    object-fit: cover;
  }

  /* ---------- 右：表单 ---------- */
  .form-pane {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: center;
    min-width: 0;
    padding: 20px 0;
  }

  .copyright {
    margin-top: 20px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  /* 窄屏：隐藏品牌栏，只留表单（表单自身有宽度上限） */
  @media (max-width: 820px) {
    .login-box {
      width: 420px;
    }

    .brand-pane {
      display: none;
    }
  }
</style>
