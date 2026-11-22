<template>
  <div class="query">
    <van-nav-bar title="订单查询" left-arrow :fixed="true" placeholder :border="false" @click-left="$router.back()" />

    <header class="q-head">
      <h1>查询我的订单</h1>
      <p>输入下单时填写的手机号，可查看办理进度与物流</p>
    </header>

    <section class="q-card">
      <div class="q-input-wrap">
        <van-icon name="phone-o" size="16" color="#969799" />
        <input
          v-model.trim="phone"
          class="q-input"
          type="tel"
          maxlength="11"
          placeholder="请输入下单手机号"
          @keyup.enter="query"
        />
        <button v-if="phone" class="q-clear" @click="phone = ''">
          <van-icon name="cross" size="12" />
        </button>
      </div>
      <van-button type="danger" round block :loading="loading" class="q-btn" @click="query">
        查询订单
      </van-button>
    </section>

    <!-- 结果 -->
    <div v-if="searched" class="q-result">
      <div class="q-count">
        共 <b>{{ list.length }}</b> 条订单
      </div>

      <article v-for="o in list" :key="o.order_no" class="o-card" @click="openProgress(o)">
        <div class="o-top">
          <span class="o-title">{{ o.product_title }}</span>
          <span class="o-tag" :class="statusClass(o.status)">{{ o.statusText }}</span>
        </div>

        <div class="o-no">
          <span>{{ o.order_no }}</span>
          <van-icon name="arrow" size="12" color="#c8c9cc" />
        </div>

        <div class="o-rows">
          <div class="o-row">
            <span>下单时间</span>
            <b>{{ o.created_at }}</b>
          </div>
          <div v-if="o.express_no" class="o-row">
            <span>物流信息</span>
            <b>{{ o.express_company }} {{ o.express_no }}</b>
          </div>
          <div v-if="o.numberText" class="o-row">
            <span>号码状态</span>
            <b>{{ o.numberText }}</b>
          </div>
          <div v-if="o.status === 5 && o.reject_reason" class="o-row warn">
            <span>异常原因</span>
            <b>{{ o.reject_reason }}</b>
          </div>
        </div>
      </article>

      <div v-if="!list.length" class="q-empty">
        <van-icon name="orders-o" size="36" />
        <p>未找到该手机号的订单</p>
        <span>请确认手机号与下单时填写的一致</span>
      </div>
    </div>

    <footer class="q-foot">
      <p>如查询不到订单，请联系店铺客服协助处理</p>
    </footer>

    <!-- 进度弹层 -->
    <van-popup v-model:show="showProgress" position="bottom" round :style="{ maxHeight: '82%' }">
      <div class="sheet-head">
        <span>办理进度</span>
        <van-icon name="cross" size="16" @click="showProgress = false" />
      </div>

      <div v-if="progress" class="p-body">
        <div class="p-summary">
          <div class="p-name">{{ progress.order.product_title }}</div>
          <div class="p-no">{{ progress.order.order_no }}</div>
          <div class="p-status" :class="statusClass(progress.order.status)">
            {{ progress.order.statusText }}
          </div>
        </div>

        <div class="p-steps">
          <div class="p-step done">
            <span class="dot"></span>
            <div>
              <b>提交申请</b>
              <span>{{ progress.order.created_at }}</span>
            </div>
          </div>
          <div class="p-step" :class="{ done: progress.order.submitted_at }">
            <span class="dot"></span>
            <div>
              <b>推送运营商</b>
              <span>{{ progress.order.submitted_at || '等待推送' }}</span>
            </div>
          </div>
          <div class="p-step" :class="{ done: progress.order.express_no }">
            <span class="dot"></span>
            <div>
              <b>发货</b>
              <span>
                {{ progress.order.express_no
                  ? `${progress.order.express_company || ''} ${progress.order.express_no}`
                  : '等待发货' }}
              </span>
            </div>
          </div>
          <div class="p-step" :class="{ done: progress.order.numberText }">
            <span class="dot"></span>
            <div>
              <b>号码状态</b>
              <span>{{ progress.order.numberText || '等待激活' }}</span>
            </div>
          </div>
          <div v-if="progress.order.status === 5" class="p-step bad">
            <span class="dot"></span>
            <div>
              <b>订单异常</b>
              <span>{{ progress.order.reject_reason || '请联系客服' }}</span>
            </div>
          </div>
        </div>

        <div v-if="progress.events?.length" class="p-events">
          <h3 class="p-events-title">进度明细</h3>
          <div v-for="ev in progress.events" :key="ev.created_at + ev.title" class="ev">
            <span class="ev-time">{{ ev.created_at }}</span>
            <span class="ev-title">{{ ev.title }}</span>
          </div>
        </div>
      </div>
    </van-popup>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref } from 'vue';
  import { useRoute } from 'vue-router';
  import { showToast } from 'vant';
  import { queryOrders, orderProgress } from '../api';

  const route = useRoute();
  const phone = ref('');
  const list = ref<any[]>([]);
  const loading = ref(false);
  const searched = ref(false);
  const showProgress = ref(false);
  const progress = ref<any>(null);

  const statusClass = (s: number) => {
    if (s === 1) return 'wait';
    if (s === 2 || s === 3) return 'ok';
    if (s === 5) return 'bad';
    return 'muted';
  };

  const query = async () => {
    if (!/^1[3-9]\d{9}$/.test(phone.value)) {
      showToast('请输入正确的手机号');
      return;
    }
    loading.value = true;
    try {
      const res = await queryOrders(phone.value);
      list.value = res.data.list;
      searched.value = true;
    } catch (e: any) {
      showToast(e.message || '查询失败');
    } finally {
      loading.value = false;
    }
  };

  const openProgress = async (o: any) => {
    try {
      const res = await orderProgress(o.order_no, phone.value);
      progress.value = res.data;
      showProgress.value = true;
    } catch (e: any) {
      showToast(e.message || '查询失败');
    }
  };

  onMounted(() => {
    document.title = '订单查询';
    // 从结果页跳来时自动带手机号并查询
    const saved = sessionStorage.getItem('lastOrderPhone');
    if (saved) {
      phone.value = saved;
      query();
    }
    if (route.query.phone) {
      phone.value = String(route.query.phone);
      query();
    }
  });
</script>

<style scoped>
.query { min-height: 100vh; background: #f4f5f7; padding-bottom: 24px; }

.q-head {
  padding: 20px 20px 18px;
  background: linear-gradient(135deg, #1d2b4a, #35507f);
  color: #fff;
}
.q-head h1 { margin: 0; font-size: 19px; font-weight: 700; }
.q-head p { margin: 6px 0 0; font-size: 11.5px; color: rgba(255, 255, 255, 0.74); }

.q-card {
  margin: -10px 12px 0;
  padding: 14px;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 2px 10px rgba(20, 32, 56, 0.06);
}
.q-input-wrap {
  display: flex; align-items: center; gap: 8px;
  height: 42px; padding: 0 12px;
  border-radius: 8px; background: #f7f8fa;
}
.q-input {
  flex: 1; min-width: 0;
  border: 0; outline: none; background: transparent;
  font-size: 15px; letter-spacing: 1px; color: #1a1a1a;
  font-family: inherit;
}
.q-input::placeholder { font-size: 13px; letter-spacing: 0; color: #c0c4cc; }
.q-clear {
  flex: 0 0 18px; width: 18px; height: 18px;
  border: 0; border-radius: 50%;
  background: #dcdee0; color: #fff;
  display: flex; align-items: center; justify-content: center;
}
.q-btn { margin-top: 12px; height: 42px; font-size: 14px; font-weight: 600; border: 0; }

.q-result { padding: 16px 12px 0; }
.q-count { padding: 0 2px 9px; font-size: 11.5px; color: #969799; }
.q-count b { color: #1a1a1a; font-weight: 600; }

.o-card {
  margin-bottom: 10px; padding: 13px 14px;
  border-radius: 12px; background: #fff;
}
.o-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.o-title {
  flex: 1; min-width: 0;
  font-size: 13.5px; font-weight: 600; line-height: 19px; color: #1a1a1a;
  display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.o-tag {
  flex: 0 0 auto;
  padding: 2px 8px; border-radius: 4px;
  font-size: 10.5px; font-weight: 500;
}
.o-tag.wait { color: #a86500; background: #fff5e6; }
.o-tag.ok { color: #0f9462; background: rgba(18, 183, 106, 0.1); }
.o-tag.bad { color: #d33; background: rgba(221, 51, 51, 0.09); }
.o-tag.muted { color: #969799; background: #f2f3f5; }

.o-no {
  display: flex; align-items: center; gap: 4px;
  margin-top: 6px;
  font-size: 11px; color: #8b94a5;
  font-variant-numeric: tabular-nums;
}
.o-rows {
  margin-top: 8px; padding-top: 8px;
  border-top: 1px solid #f4f5f7;
}
.o-row {
  display: flex; justify-content: space-between; gap: 12px;
  padding: 3px 0;
  font-size: 11.5px; color: #969799;
}
.o-row b { font-weight: 400; color: #4b4f57; text-align: right; }
.o-row.warn b { color: #d33; }

.q-empty { padding: 48px 0 32px; text-align: center; color: #b0b4bd; }
.q-empty p { margin: 10px 0 4px; font-size: 13px; color: #646566; }
.q-empty span { font-size: 11px; }

.q-foot { padding: 14px 24px 0; text-align: center; }
.q-foot p { margin: 0; font-size: 10.5px; color: #b6bac2; }

/* ---------- 弹层 ---------- */
.sheet-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; border-bottom: 1px solid #f2f3f5;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
}
.p-body { max-height: 70vh; overflow-y: auto; padding: 14px 16px 26px; }
.p-summary {
  position: relative;
  padding: 12px 14px;
  border-radius: 10px;
  background: linear-gradient(135deg, #f7f9fc, #eef2f9);
}
.p-name { font-size: 13px; font-weight: 600; color: #1a1a1a; padding-right: 72px; }
.p-no { margin-top: 3px; font-size: 11px; color: #8b94a5; }
.p-status {
  position: absolute; top: 12px; right: 14px;
  padding: 2px 8px; border-radius: 4px;
  font-size: 10.5px; font-weight: 500;
}
.p-status.wait { color: #a86500; background: #fff5e6; }
.p-status.ok { color: #0f9462; background: rgba(18, 183, 106, 0.12); }
.p-status.bad { color: #d33; background: rgba(221, 51, 51, 0.1); }
.p-status.muted { color: #969799; background: #f2f3f5; }

.p-steps { margin-top: 16px; }
.p-step {
  position: relative;
  display: flex; gap: 10px;
  padding-bottom: 16px;
}
.p-step:last-child { padding-bottom: 0; }
.p-step::before {
  content: '';
  position: absolute; left: 4px; top: 12px; bottom: 0;
  width: 1px; background: #eef0f3;
}
.p-step:last-child::before { display: none; }
.p-step .dot {
  flex: 0 0 9px; width: 9px; height: 9px; margin-top: 4px;
  border-radius: 50%; border: 2px solid #dcdee0; background: #fff;
}
.p-step.done .dot { border-color: #12b76a; background: #12b76a; }
.p-step.bad .dot { border-color: #d33; background: #d33; }
.p-step div { display: flex; flex-direction: column; }
.p-step b { font-size: 12.5px; font-weight: 500; color: #969799; }
.p-step.done b { color: #1a1a1a; font-weight: 600; }
.p-step.bad b { color: #d33; font-weight: 600; }
.p-step span { margin-top: 2px; font-size: 11px; color: #a8adb8; line-height: 16px; }

.p-events { margin-top: 18px; padding-top: 14px; border-top: 1px solid #f4f5f7; }
.p-events-title { margin: 0 0 10px; font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.ev { display: flex; gap: 10px; padding: 3px 0; font-size: 11px; color: #7b828f; }
.ev-time { flex: 0 0 128px; color: #b0b4bd; font-variant-numeric: tabular-nums; }
</style>
