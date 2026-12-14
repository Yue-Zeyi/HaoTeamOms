<template>
  <router-view v-slot="{ Component }">
    <component :is="Component" />
  </router-view>

  <!-- 底部导航：登录页不显示 -->
  <van-tabbar
    v-if="showTabbar"
    v-model="active"
    route
    fixed
    placeholder
    safe-area-inset-bottom
    active-color="#165DFF"
    inactive-color="#86909C"
  >
    <van-tabbar-item to="/" icon="wap-home-o">工作台</van-tabbar-item>
    <van-tabbar-item to="/orders" icon="orders-o" :badge="orderBadge || undefined">订单</van-tabbar-item>
    <van-tabbar-item to="/follow" icon="todo-list-o">跟进</van-tabbar-item>
    <van-tabbar-item to="/products" icon="shop-o">产品</van-tabbar-item>
    <van-tabbar-item to="/me" icon="user-o">我的</van-tabbar-item>
  </van-tabbar>
</template>

<script setup lang="ts">
import { computed, ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { readToken } from '@/utils/token';

const route = useRoute();
const active = ref(0);
const orderBadge = ref(0);

const showTabbar = computed(() => route.meta.tab !== undefined);

// 待处理数量角标：**未登录不发请求**，否则 401 会触发整页跳登录形成刷新循环
onMounted(async () => {
  if (!readToken()) return;
  try {
    const { get } = await import('@/api/request');
    const data: any = await get('/admin/order/list', { page: 1, pageSize: 1, status: 1 });
    orderBadge.value = Number(data?.badges?.['1'] ?? data?.badges?.[1] ?? 0);
  } catch {
    /* 无 order.view 等情况忽略 */
  }
});
</script>
