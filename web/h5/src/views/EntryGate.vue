<template>
  <div class="gate-page">
    <van-nav-bar title="访问提示" :border="false" />
    <div class="gate-card">
      <div class="gate-icon">!</div>
      <h1>页面访问错误</h1>
      <p class="gate-desc">请确认访问链接是否完整，或使用有效的专属链接重新访问。</p>
      <van-button class="gate-retry" size="small" round type="danger" @click="$router.go(0)">重新加载</van-button>
    </div>
  </div>
</template>

<style scoped>
.gate-page {
  min-height: 100vh;
  background: #f4f5f7;
}
.gate-card {
  margin: 56px 24px 0;
  padding: 32px 22px;
  border-radius: 16px;
  background: #fff;
  text-align: center;
}
.gate-icon {
  display: flex;
  width: 52px;
  height: 52px;
  margin: 0 auto 16px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: #fff2e8;
  color: #e8542a;
  font-size: 26px;
  font-weight: 700;
}
.gate-card h1 {
  margin: 0;
  color: #1b2436;
  font-size: 18px;
  font-weight: 600;
}
.gate-retry {
  margin-top: 18px;
  min-width: 140px;
}
.gate-desc {
  margin: 14px 0 0;
  color: #7a8392;
  font-size: 13px;
  line-height: 21px;
}
</style>
