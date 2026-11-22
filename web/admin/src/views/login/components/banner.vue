<template>
  <div class="banner">
    <div class="banner-inner">
      <div class="brand-block">
        <div class="brand-title">{{ brandStore.displayName }}</div>
        <div class="brand-sub">{{ brandSub }}</div>
        <div class="feature-list">
          <div class="feature-item">
            <icon-link class="feature-icon" />
            <div>
              <div class="feature-name">多上游对接</div>
              <div class="feature-desc">卡业联盟等渠道统一适配，提单回调自动流转</div>
            </div>
          </div>
          <div class="feature-item">
            <icon-list class="feature-icon" />
            <div>
              <div class="feature-name">订单全流程跟进</div>
              <div class="feature-desc">开卡 / 发货 / 激活 / 结算状态实时同步</div>
            </div>
          </div>
          <div class="feature-item">
            <icon-safe class="feature-icon" />
            <div>
              <div class="feature-name">资料安全合规</div>
              <div class="feature-desc">身份证明文不落库，AES-256 加密存储</div>
            </div>
          </div>
          <div class="feature-item">
            <icon-bar-chart class="feature-icon" />
            <div>
              <div class="feature-name">佣金结算清晰</div>
              <div class="feature-desc">月返秒返分账跟踪，财务状态一目了然</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted } from 'vue';
  import { useBrandStore } from '@/store/modules/brand';

  const brandStore = useBrandStore();
  // 副标题固定为产品价值说明（品牌名才是配置项）
  const brandSub = computed(() => '自营号卡推广 · 订单全流程跟进');

  onMounted(() => brandStore.load());

</script>

<style lang="less" scoped>
  .banner {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;

    &-inner {
      flex: 1;
      padding: 0 48px;
    }
  }

  .brand-title {
    color: var(--color-bg-1);
    font-weight: 600;
    font-size: 26px;
    letter-spacing: 1px;
  }

  .brand-sub {
    margin-top: 10px;
    color: rgba(255, 255, 255, 0.75);
    font-size: 14px;
  }

  .feature-list {
    margin-top: 40px;
  }

  .feature-item {
    display: flex;
    gap: 14px;
    padding: 14px 0;

    & + .feature-item {
      border-top: 1px solid rgba(255, 255, 255, 0.12);
    }
  }

  .feature-icon {
    flex-shrink: 0;
    margin-top: 2px;
    color: rgba(255, 255, 255, 0.9);
    font-size: 20px;
  }

  .feature-name {
    color: #fff;
    font-weight: 500;
    font-size: 15px;
  }

  .feature-desc {
    margin-top: 2px;
    color: rgba(255, 255, 255, 0.6);
    font-size: 12px;
  }
</style>
