<template>
  <!-- 按完整路径挂载：商品 A → 商品 B 等同组件不同参数时强制重建，避免沿用上一个产品的数据 -->
  <router-view :key="$route.fullPath" />
</template>

<script lang="ts" setup>
</script>
