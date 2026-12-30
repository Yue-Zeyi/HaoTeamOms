<template>
  <nav class="store-tabbar" aria-label="底部导航">
    <button
      type="button"
      class="tab-item"
      :class="{ active: active === 'home' }"
      @click="goHome"
    >
      <span class="nav-icon-wrap">
        <svg class="nav-svg" viewBox="0 0 24 24" aria-hidden="true">
          <path
            d="M4.2 10.4v8.4A1.7 1.7 0 0 0 5.9 20.5h12.2a1.7 1.7 0 0 0 1.7-1.7v-8.4"
            fill="currentColor"
            fill-opacity=".1"
            stroke="currentColor"
            stroke-width="1.7"
            stroke-linecap="round"
            stroke-linejoin="round"
          />
          <path
            d="M3.2 9.5 4.9 4.8a1.5 1.5 0 0 1 1.4-1h11.4a1.5 1.5 0 0 1 1.4 1l1.7 4.7v.8a2.3 2.3 0 0 1-4.1 1.5 2.3 2.3 0 0 1-3.7 0 2.3 2.3 0 0 1-3.7 0 2.3 2.3 0 0 1-4.1-1.5v-.8Z"
            fill="currentColor"
            fill-opacity=".16"
            stroke="currentColor"
            stroke-width="1.6"
            stroke-linejoin="round"
          />
          <path
            d="M9.2 20.3v-4.9h5.6v4.9"
            fill="#fff"
            fill-opacity=".7"
            stroke="currentColor"
            stroke-width="1.55"
            stroke-linejoin="round"
          />
          <circle cx="12" cy="17.7" r=".75" fill="currentColor" />
        </svg>
      </span>
      <span>店铺</span>
    </button>

    <button
      type="button"
      class="tab-item"
      :class="{ active: active === 'orders' }"
      @click="goOrders"
    >
      <span class="nav-icon-wrap">
        <svg class="nav-svg" viewBox="0 0 24 24" aria-hidden="true">
          <path
            d="M6.8 3.8h7.5l3.5 3.5v8.2a1.8 1.8 0 0 1-1.8 1.8H6.8A1.8 1.8 0 0 1 5 15.5V5.6a1.8 1.8 0 0 1 1.8-1.8Z"
            fill="currentColor"
            fill-opacity=".1"
            stroke="currentColor"
            stroke-width="1.7"
            stroke-linejoin="round"
          />
          <path
            d="M14.3 3.8v3.6h3.5"
            fill="none"
            stroke="currentColor"
            stroke-width="1.65"
            stroke-linejoin="round"
          />
          <path
            d="M8.2 9.3h4.2M8.2 12.3h3.1"
            fill="none"
            stroke="currentColor"
            stroke-width="1.55"
            stroke-linecap="round"
          />
          <circle cx="15.7" cy="15.7" r="2.7" fill="#fff" stroke="currentColor" stroke-width="1.75" />
          <path
            d="m17.7 17.7 2.2 2.2"
            fill="none"
            stroke="currentColor"
            stroke-width="1.8"
            stroke-linecap="round"
          />
        </svg>
      </span>
      <span>查单</span>
    </button>

    <button
      type="button"
      class="tab-item"
      :class="{ active: active === 'service' }"
      @click="goService"
    >
      <span class="nav-icon-wrap">
        <svg class="nav-svg" viewBox="0 0 24 24" aria-hidden="true">
          <path
            d="M4.6 13.1v-1.7a7.4 7.4 0 0 1 14.8 0v1.7"
            fill="none"
            stroke="currentColor"
            stroke-width="1.75"
            stroke-linecap="round"
          />
          <rect
            x="3"
            y="11.5"
            width="3.6"
            height="6.1"
            rx="1.8"
            fill="currentColor"
            fill-opacity=".16"
            stroke="currentColor"
            stroke-width="1.6"
          />
          <rect
            x="17.4"
            y="11.5"
            width="3.6"
            height="6.1"
            rx="1.8"
            fill="currentColor"
            fill-opacity=".16"
            stroke="currentColor"
            stroke-width="1.6"
          />
          <path
            d="M19.2 17.5v.6a2.3 2.3 0 0 1-2.3 2.3h-3.3"
            fill="none"
            stroke="currentColor"
            stroke-width="1.6"
            stroke-linecap="round"
          />
          <circle cx="12.4" cy="20.4" r="1.05" fill="currentColor" />
        </svg>
      </span>
      <span>客服</span>
    </button>
  </nav>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { promoOf, savedShopNav, shopRoute } from '../utils/promo';

  const props = defineProps<{
    active: 'home' | 'orders' | 'service';
  }>();

  const route = useRoute();
  const router = useRouter();

  const promo = computed(() => {
    const fromRoute = promoOf(route.params);
    return fromRoute.user ? fromRoute : savedShopNav();
  });

  const goHome = () => {
    if (props.active === 'home') {
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    if (!promo.value.user) {
      router.push({ name: 'gate' });
      return;
    }
    router.push(shopRoute('home', {}, promo.value));
  };

  const goOrders = () => {
    if (props.active === 'orders') {
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    router.push({ name: 'query' });
  };

  const goService = () => {
    if (props.active === 'service') {
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    router.push({ name: 'service' });
  };
</script>

<style scoped>
  .store-tabbar {
    position: fixed;
    right: 0;
    bottom: 0;
    left: 0;
    z-index: 80;
    display: flex;
    height: calc(58px + env(safe-area-inset-bottom));
    padding-bottom: env(safe-area-inset-bottom);
    border-top: 1px solid var(--line);
    background: rgba(255, 255, 255, 0.98);
    box-shadow: 0 -4px 16px rgba(21, 33, 56, 0.06);
    backdrop-filter: blur(12px);
  }

  .tab-item {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1px;
    padding: 0;
    border: 0;
    background: none;
    color: #8f98a8;
    font-size: 10.5px;
    line-height: 14px;
  }

  .nav-icon-wrap {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 26px;
    border-radius: 10px;
    transition: background 0.18s ease, color 0.18s ease;
  }

  .nav-svg {
    display: block;
    width: 22px;
    height: 22px;
  }

  .tab-item.active {
    color: var(--blue);
    font-weight: 600;
  }

  .tab-item.active .nav-icon-wrap {
    background: var(--blue-soft);
  }

  @media (min-width: 561px) {
    .store-tabbar {
      max-width: var(--app-max-width);
      margin-right: auto;
      margin-left: auto;
    }
  }
</style>
