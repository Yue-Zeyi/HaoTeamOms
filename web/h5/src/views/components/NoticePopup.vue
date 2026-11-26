<template>
  <van-popup
    :show="show"
    position="bottom"
    round
    :style="{ maxHeight: '76%' }"
    unmount-on-close
    @update:show="onUpdateShow"
  >
    <div class="notice-sheet">
      <div class="h5-sheet-head">
        <span>办理须知</span>
        <van-icon name="cross" size="16" @click="close" />
      </div>

      <div class="notice-body">
        <div class="notice-mark">
          <van-icon name="description" size="23" />
        </div>
        <div v-if="noticeText" class="notice-text">{{ noticeText }}</div>
        <div v-else class="notice-empty">店铺暂未配置公告，如有疑问请联系店铺客服。</div>
      </div>

      <div class="notice-foot">
        <van-button type="primary" block round @click="close">我知道了</van-button>
      </div>
    </div>
  </van-popup>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';

  const props = defineProps<{
    show: boolean;
    notice?: string;
  }>();

  const emit = defineEmits<{ (e: 'update:show', value: boolean): void }>();

  const noticeText = computed(() => String(props.notice ?? '').trim());

  const close = () => emit('update:show', false);

  const onUpdateShow = (value: boolean) => emit('update:show', value);
</script>

<style scoped>
  .notice-sheet {
    display: flex;
    flex-direction: column;
    max-height: 76vh;
  }

  .notice-body {
    flex: 1;
    overflow-y: auto;
    padding: 22px 20px 18px;
    -webkit-overflow-scrolling: touch;
  }

  .notice-mark {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    margin: 0 auto 14px;
    border-radius: 16px;
    background: var(--brand-soft);
    color: var(--brand);
  }

  .notice-text {
    color: var(--text);
    font-size: 13px;
    line-height: 1.9;
    white-space: pre-wrap;
    word-break: break-word;
  }

  .notice-empty {
    padding: 18px 6px;
    color: var(--muted);
    font-size: 12.5px;
    line-height: 1.9;
    text-align: center;
  }

  .notice-foot {
    padding: 8px 20px calc(16px + env(safe-area-inset-bottom));
    border-top: 1px solid var(--line);
  }

  .notice-foot .van-button {
    height: 44px;
    border: 0;
    font-size: 14px;
    font-weight: 600;
  }
</style>
