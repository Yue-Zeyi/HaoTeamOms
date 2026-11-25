<template>
  <Teleport to="body">
    <div v-if="alerts.length" class="order-alert-stack">
      <div v-for="a in alerts" :key="a.id" class="order-alert-card">
        <div class="oa-head">
          <div class="oa-title">
            新订单提醒：<span class="oa-no">{{ a.order_no }}</span>
          </div>
          <button
            class="oa-sound"
            type="button"
            :title="soundOn ? '关闭新订单提示音' : '开启新订单提示音'"
            :aria-label="soundOn ? '关闭新订单提示音' : '开启新订单提示音'"
            @click="toggleSound"
          >
            <icon-sound v-if="soundOn" />
            <icon-mute v-else />
          </button>
          <button class="oa-close" type="button" aria-label="关闭" @click="dismiss(a.id)">
            <icon-close />
          </button>
        </div>

        <div class="oa-body">
          <div class="oa-cover">
            <img v-if="a.cover_img" :src="a.cover_img" alt="" />
            <span v-else class="oa-cover-ph">卡</span>
          </div>
          <div class="oa-info">
            <div class="oa-row">
              <span class="oa-label">产品名称</span>
              <span class="oa-value" :title="a.product_title">{{ a.product_title || '未知产品' }}</span>
            </div>
            <div class="oa-row">
              <span class="oa-label">客户姓名</span>
              <span class="oa-value">{{ a.receiver_name || '—' }}</span>
            </div>
            <div class="oa-row">
              <span class="oa-label">联系电话</span>
              <span class="oa-value">{{ a.receiver_phone || '—' }}</span>
            </div>
            <div class="oa-row">
              <span class="oa-label">推送状态</span>
              <span class="oa-value oa-push" :class="pushClass(a.push_status)">
                {{ a.pushText || '未推送' }}
              </span>
            </div>
          </div>
        </div>

        <div class="oa-actions">
          <a-button type="primary" @click="handleOrder(a)">查看订单</a-button>
          <a-button @click="clearAll">关闭全部</a-button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
  import { onBeforeUnmount, onMounted, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import { getNewOrderAlerts, NewOrderAlert } from '@/api/order';

  const router = useRouter();
  const alerts = ref<NewOrderAlert[]>([]);
  const soundOn = ref(localStorage.getItem('new-order-sound') !== '0');
  let lastId = 0;
  let timer: number | undefined;
  let polling = false;
  let audioCtx: AudioContext | null = null;

  const pushClass = (status: number) =>
    status === 1 ? 'is-ok' : status === 2 ? 'is-fail' : 'is-wait';

  /** 浏览器要求先有用户手势才能播放声音：任意点击/按键时解锁 */
  const ensureAudio = async (): Promise<AudioContext | null> => {
    const Ctx = window.AudioContext || (window as any).webkitAudioContext;
    if (!Ctx) return null;
    if (!audioCtx) audioCtx = new Ctx();
    if (audioCtx.state === 'suspended') {
      try {
        await audioCtx.resume();
      } catch {
        return null;
      }
    }
    return audioCtx;
  };

  const unlockAudio = () => {
    void ensureAudio();
  };

  /** 两声上行提示音（Web Audio 合成，不依赖音频文件） */
  const playChime = async () => {
    if (!soundOn.value) return;
    const ctx = await ensureAudio();
    if (!ctx || ctx.state !== 'running') return;

    const start = ctx.currentTime + 0.02;
    [880, 1174.66].forEach((freq, i) => {
      const at = start + i * 0.16;
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(freq, at);
      gain.gain.setValueAtTime(0.0001, at);
      gain.gain.exponentialRampToValueAtTime(0.12, at + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.34);
      osc.connect(gain).connect(ctx.destination);
      osc.start(at);
      osc.stop(at + 0.36);
    });
  };

  const toggleSound = () => {
    soundOn.value = !soundOn.value;
    localStorage.setItem('new-order-sound', soundOn.value ? '1' : '0');
    if (soundOn.value) void playChime();
  };

  const poll = async (afterId: number) => {
    if (polling) return;
    polling = true;
    try {
      const res = await getNewOrderAlerts(afterId);
      const next = Number(res.data.lastId) || 0;
      if (next > 0) {
        lastId = next;
      } else if (afterId === 0) {
        // 基线时库中还没有订单：用 -1 让后续轮询能拿到第一笔新订单
        lastId = -1;
      }
      const fresh = (res.data.items ?? []).filter(
        (item) => !alerts.value.some((a) => a.id === item.id)
      );
      if (fresh.length) {
        alerts.value = [...alerts.value, ...fresh].slice(-5);
        void playChime();
      }
    } catch {
      // 未登录 / 无权限 / 网络异常：静默，下一轮继续
    } finally {
      polling = false;
    }
  };

  const dismiss = (id: number) => {
    alerts.value = alerts.value.filter((a) => a.id !== id);
  };

  const clearAll = () => {
    alerts.value = [];
  };

  const handleOrder = (a: NewOrderAlert) => {
    dismiss(a.id);
    router.push({ path: '/orders/list', query: { orderNo: a.order_no } });
  };

  onMounted(async () => {
    // 首次只取基线，不补弹历史订单
    await poll(0);
    timer = window.setInterval(() => poll(lastId), 15000);
    // 页面已发生过交互时可直接解锁；否则等用户首次点击/按键
    void ensureAudio();
    document.addEventListener('pointerdown', unlockAudio, { once: true, capture: true });
    document.addEventListener('keydown', unlockAudio, { once: true, capture: true });
  });

  onBeforeUnmount(() => {
    if (timer) window.clearInterval(timer);
    document.removeEventListener('pointerdown', unlockAudio, true);
    document.removeEventListener('keydown', unlockAudio, true);
    if (audioCtx) {
      void audioCtx.close();
      audioCtx = null;
    }
  });
</script>

<style scoped lang="less">
  .order-alert-stack {
    position: fixed;
    right: 20px;
    bottom: 20px;
    z-index: 2100;
    display: flex;
    flex-direction: column;
    gap: 12px;
    width: 390px;
    max-width: calc(100vw - 40px);
    pointer-events: none;
  }

  .order-alert-card {
    pointer-events: auto;
    background: #fff;
    border: 1px solid var(--color-border-2);
    border-radius: 10px;
    box-shadow: 0 8px 28px rgba(0, 0, 0, 0.14);
    padding: 14px 16px 14px;
  }

  .oa-head {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
  }

  .oa-title {
    flex: 1;
    min-width: 0;
    color: var(--color-text-1);
    font-size: 15px;
    font-weight: 600;
    white-space: nowrap;
  }

  .oa-no {
    color: var(--color-text-1);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 14px;
  }

  .oa-sound,
  .oa-close {
    flex: 0 0 auto;
    border: none;
    background: transparent;
    padding: 2px;
    cursor: pointer;
    color: var(--color-text-3);
    font-size: 16px;
    line-height: 1;

    &:hover {
      color: var(--color-text-1);
    }
  }

  .oa-body {
    display: flex;
    gap: 12px;
    align-items: stretch;
  }

  .oa-cover {
    width: 84px;
    height: 84px;
    flex: 0 0 84px;
    border-radius: 8px;
    overflow: hidden;
    background: var(--color-fill-2);
    display: flex;
    align-items: center;
    justify-content: center;

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  .oa-cover-ph {
    color: var(--color-text-3);
    font-size: 22px;
  }

  .oa-info {
    display: flex;
    flex: 1;
    min-width: 0;
    height: 84px;
    flex-direction: column;
    justify-content: space-between;
  }

  .oa-row {
    display: flex;
    align-items: baseline;
    gap: 8px;
    min-width: 0;
    line-height: 18px;
  }

  .oa-label {
    flex: 0 0 56px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .oa-value {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-1);
    font-size: 12.5px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .oa-push {
    font-weight: 500;

    &.is-ok {
      color: rgb(var(--green-6));
    }

    &.is-fail {
      color: rgb(var(--red-6));
    }

    &.is-wait {
      color: var(--color-text-3);
    }
  }

  .oa-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 14px;
  }
</style>
