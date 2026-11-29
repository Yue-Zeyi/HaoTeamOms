<template>
  <!--
    页面渲染容器
    注意：这里不使用 <transition mode="out-in">。历史问题：transition + keep-alive +
    v-if/v-else 三者在同一处共存时，路由切换会卡在首次渲染的组件上（URL 变了但 DOM 不变），
    表现为「点菜单页面不切换」。管理端页面切换无需动画，直接渲染最稳。
  -->
  <router-view v-slot="{ Component, route }">
    <component
      :is="Component"
      v-if="route.meta.ignoreCache"
      :key="route.meta.keepQueryState ? route.path : route.fullPath"
    />
    <keep-alive v-else :include="cacheList">
      <component :is="Component" :key="route.meta.keepQueryState ? route.path : route.fullPath" />
    </keep-alive>
  </router-view>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useTabBarStore } from '@/store';

  const tabBarStore = useTabBarStore();

  const cacheList = computed(() => tabBarStore.getCacheList);
</script>

<style scoped lang="less"></style>
