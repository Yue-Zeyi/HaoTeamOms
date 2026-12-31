<template>
  <router-view v-slot="{ Component }">
    <component :is="Component" />
  </router-view>

  <!-- 底部导航：登录页不显示 -->
  <van-tabbar
    v-if="showTabbar && user.ready"
    v-model="active"
    route
    fixed
    placeholder
    safe-area-inset-bottom
    active-color="#165DFF"
    inactive-color="#86909C"
  >
    <van-tabbar-item v-if="user.has('dashboard.view') || user.has('order.view') || user.has('follow.view')" to="/" icon="wap-home-o">工作台</van-tabbar-item>
    <van-tabbar-item v-if="user.has('order.view')" to="/orders" icon="orders-o" :badge="orderBadge || undefined">订单</van-tabbar-item>
    <van-tabbar-item v-if="user.has('follow.view')" to="/follow" icon="todo-list-o">跟进</van-tabbar-item>
    <van-tabbar-item v-if="user.has('product.view')" to="/products" icon="shop-o">产品</van-tabbar-item>
    <van-tabbar-item to="/me" icon="user-o">我的</van-tabbar-item>
  </van-tabbar>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { readToken } from '@/utils/token';
import { useUserStore } from '@/store/user';

const route = useRoute();
const user = useUserStore();
const active = ref(0);
const orderBadge = ref(0);

const showTabbar = computed(() => route.meta.tab !== undefined);

async function loadOrderBadge() {
  // 未登录或没有订单查看权限时都不发请求，避免 401/403 提示
  if (!readToken() || !user.has('order.view')) return;
  try {
    const { get } = await import('@/api/request');
    const data: any = await get('/admin/order/list', { page: 1, pageSize: 1, status: 1 });
    orderBadge.value = Number(data?.badges?.['1'] ?? data?.badges?.[1] ?? 0);
  } catch {
    /* 忽略角标加载失败 */
  }
}

// 等路由守卫拉完权限信息后再请求角标（无 order.view 不请求）
watch(
  () => user.ready,
  (ready) => {
    if (ready) loadOrderBadge();
  },
  { immediate: true },
);
</script>
