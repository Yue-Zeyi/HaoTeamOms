<template>
  <div class="not-found">
    <van-empty image="search" description="页面不存在或链接已失效">
      <van-button type="danger" round class="nf-btn" @click="$router.replace(homeRoute())">
        回首页看看
      </van-button>
      <van-button plain round class="nf-btn" @click="$router.replace({ name: 'query' })">
        查询我的订单
      </van-button>
    </van-empty>
  </div>
</template>

<script lang="ts" setup>
  import { homeRoute } from '../utils/promo';
</script>

<style scoped>
.not-found {
  display: flex;
  min-height: 100vh;
  align-items: center;
  justify-content: center;
  background: var(--bg);
}
.nf-btn {
  width: 180px;
  height: 40px;
  margin: 6px auto;
  font-size: 13px;
}
</style>
