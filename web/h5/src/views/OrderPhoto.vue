<template>
  <div class="photo-page">
    <van-nav-bar title="补充办理材料" :border="false" fixed placeholder />

    <div v-if="loading" class="state">
      <van-loading size="24" vertical>加载中…</van-loading>
    </div>

    <div v-else-if="error" class="state">
      <van-empty image="error" :description="error" />
      <p v-if="contact" class="state-contact">客服联系方式：{{ contact }}</p>
    </div>

    <template v-else-if="info">
      <section class="hero">
        <div class="hero-icon">
          <van-icon name="photograph" size="30" />
        </div>
        <h1 class="hero-title">{{ submitted ? '照片已提交' : '补充材料照片' }}</h1>
        <p class="hero-sub">
          {{ submitted ? '客服会尽快核验处理，请留意订单状态' : '请按示例拍摄清晰完整的照片' }}
        </p>
      </section>

      <section class="card order-card">
        <div class="order-row">
          <span>办理产品</span>
          <b>{{ info.product_title || '—' }}</b>
        </div>
        <div class="order-row">
          <span>订单号</span>
          <b class="mono">{{ info.order_no }}</b>
        </div>
        <div class="order-row">
          <span>收件人</span>
          <b>{{ info.receiver_name }} {{ info.receiver_phone }}</b>
        </div>
        <div class="order-row">
          <span>当前状态</span>
          <b>{{ info.status_text }}</b>
        </div>
        <div v-if="info.expires_at" class="expire-tip">
          本链接有效期至 {{ info.expires_at }}，过期请联系客服重新获取
        </div>
      </section>

      <section v-if="!submitted" class="card">
        <div class="card-head">
          <h2>材料照片</h2>
          <span class="required-tip">
            {{ allUploaded && !hasNewPhotos ? '照片已齐全，可点替换修改' : '带 * 为必传' }}
          </span>
        </div>

        <my-uploader
          v-for="req in info.requirements"
          :key="req.key"
          :model-value="photoTokens[req.key] || ''"
          :label="req.label + (req.required ? ' *' : '')"
          :hint="req.uploaded && !photoTokens[req.key] ? '已上传，可重新上传替换' : req.hint"
          :demo="req.demo"
          :btn-text="req.uploaded ? `替换${req.label}` : `上传${req.label}`"
          :clearable="false"
          :upload="(file) => uploadOrderPhotoForLink(token, file)"
          @update:model-value="(v) => (photoTokens[req.key] = v)"
        />

        <div v-if="info.last_at" class="last-tip">
          上次提交时间：{{ info.last_at }}<span v-if="info.submit_count">（已提交 {{ info.submit_count }} 次）</span>
        </div>
      </section>

      <section v-if="!submitted" class="notice-card">
        <h3>拍摄要求</h3>
        <p>1. 证件四角完整、文字清晰，不要反光或遮挡；</p>
        <p>2. 手持身份证照片需露出本人面部和身份证正面；</p>
        <p>3. 单张不超过 8MB，仅支持 JPG / PNG / WebP。</p>
      </section>

      <div v-if="!submitted" class="bottom-bar">
        <van-button
          type="primary"
          block
          round
          :loading="submitting"
          :disabled="!hasNewPhotos"
          @click="submit"
        >
          {{ hasNewPhotos ? '提交照片' : '请先上传或替换照片' }}
        </van-button>
      </div>

      <div v-else class="bottom-bar">
        <van-button plain block round type="primary" @click="submitted = false">
          继续修改照片
        </van-button>
      </div>
    </template>
  </div>
</template>

<script lang="ts" setup>
  import { setPageSeo } from '../utils/seo';
  import { computed, onMounted, reactive, ref } from 'vue';
  import { useRoute } from 'vue-router';
  import { showToast } from 'vant';
  import MyUploader from './components/MyUploader.vue';
  import {
    getOrderPhotoInfo,
    submitOrderPhotos,
    uploadOrderPhotoForLink,
    OrderPhotoInfo,
  } from '../api';

  const route = useRoute();
  const token = String(route.params.token ?? '');
  const loading = ref(true);
  const error = ref('');
  const info = ref<OrderPhotoInfo | null>(null);
  const contact = ref('');
  const photoTokens = reactive<Record<string, string>>({});
  const submitting = ref(false);
  const submitted = ref(false);

  const hasNewPhotos = computed(() => Object.values(photoTokens).some(Boolean));
  const allUploaded = computed(() =>
    (info.value?.requirements ?? []).every((r) => !r.required || r.uploaded),
  );

  const load = async () => {
    loading.value = true;
    error.value = '';
    try {
      const res = await getOrderPhotoInfo(token);
      info.value = res.data;
      contact.value = res.data.contact || '';
      setPageSeo({ title: res.data.site_name ? `补充材料 · ${res.data.site_name}` : '补充材料', noindex: true });
    } catch (e: any) {
      error.value = e?.message || '链接无效或已过期';
    } finally {
      loading.value = false;
    }
  };

  /** 提交成功后静默刷新：更新「已上传」状态和上次提交时间 */
  const refreshInfo = async () => {
    try {
      const res = await getOrderPhotoInfo(token);
      info.value = res.data;
    } catch {
      /* 静默失败，不影响已成功提示 */
    }
  };

  const submit = async () => {
    if (!info.value) return;

    const missing = info.value.requirements.filter(
      (r) => r.required && !r.uploaded && !photoTokens[r.key],
    );
    if (missing.length) {
      showToast(`请上传${missing.map((r) => r.label).join('、')}`);
      return;
    }

    const photos: Record<string, string> = {};
    Object.keys(photoTokens).forEach((key) => {
      if (photoTokens[key]) photos[key] = photoTokens[key];
    });
    if (Object.keys(photos).length === 0) {
      showToast('请先上传所需照片');
      return;
    }

    submitting.value = true;
    try {
      await submitOrderPhotos(token, photos);
      // 临时 token 已转正，必须清空；否则再次提交会因临时文件已删除而报“照片已过期”
      Object.keys(photoTokens).forEach((key) => delete photoTokens[key]);
      submitted.value = true;
      showToast('照片已提交');
      window.scrollTo({ top: 0, behavior: 'smooth' });
      void refreshInfo();
    } catch (e: any) {
      showToast(e?.message || '提交失败，请稍后重试');
    } finally {
      submitting.value = false;
    }
  };

  onMounted(() => {
    // 链接 token 不应被搜索引擎收录
    if (!document.querySelector('meta[name="robots"][data-order-photo]')) {
      const meta = document.createElement('meta');
      meta.name = 'robots';
      meta.content = 'noindex,nofollow';
      meta.dataset.orderPhoto = '1';
      document.head.appendChild(meta);
    }
    load();
  });
</script>

<style scoped>
  .photo-page {
    min-height: 100vh;
    padding-bottom: 96px;
    background: #f4f5f7;
  }

  .state {
    padding: 72px 20px;
    text-align: center;
  }

  .state-contact {
    margin: 8px 0 0;
    color: #969799;
    font-size: 12px;
    word-break: break-all;
  }

  .hero {
    padding: 24px 20px 26px;
    text-align: center;
    color: #fff;
    background: linear-gradient(135deg, #2f3d5c, #3d5177);
  }

  .hero-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 58px;
    height: 58px;
    margin: 0 auto;
    background: rgba(255, 255, 255, 0.16);
    border-radius: 50%;
  }

  .hero-title {
    margin: 12px 0 0;
    font-size: 19px;
    font-weight: 700;
  }

  .hero-sub {
    margin: 6px 0 0;
    color: rgba(255, 255, 255, 0.78);
    font-size: 12px;
  }

  .card {
    margin: 12px 12px 0;
    padding: 14px;
    background: #fff;
    border-radius: 12px;
  }

  .order-card {
    padding: 6px 14px;
  }

  .order-row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 8px 0;
    font-size: 12.5px;
    border-bottom: 1px solid #f5f6f7;
  }

  .order-row:last-of-type {
    border-bottom: none;
  }

  .order-row span {
    flex: 0 0 auto;
    color: #969799;
  }

  .order-row b {
    color: #1a1a1a;
    font-weight: 600;
    text-align: right;
    word-break: break-all;
  }

  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  .expire-tip {
    padding: 8px 0 10px;
    color: #ed6a0c;
    font-size: 11px;
    line-height: 17px;
  }

  .card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 4px;
  }

  .card-head h2 {
    margin: 0;
    color: #1a1a1a;
    font-size: 14px;
    font-weight: 600;
  }

  .required-tip {
    color: #969799;
    font-size: 11px;
  }

  .last-tip {
    padding-top: 10px;
    color: #969799;
    font-size: 11px;
    text-align: right;
  }

  .notice-card {
    margin: 12px 12px 0;
    padding: 14px;
    color: #646566;
    font-size: 12px;
    line-height: 1.9;
    background: #fff;
    border-radius: 12px;
  }

  .notice-card h3 {
    margin: 0 0 4px;
    color: #1a1a1a;
    font-size: 13px;
    font-weight: 600;
  }

  .notice-card p {
    margin: 0;
  }

  .bottom-bar {
    position: fixed;
    right: 0;
    bottom: 0;
    left: 0;
    z-index: 20;
    padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
    background: rgba(255, 255, 255, 0.96);
    border-top: 1px solid #f2f3f5;
  }
</style>

<style scoped>
/* ==================== 统一视觉覆盖 ==================== */
.photo-page {
  min-height: 100vh;
  padding-bottom: calc(94px + env(safe-area-inset-bottom));
  background: var(--bg);
}

.state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 70vh;
  padding: 40px 20px;
}

.state-contact {
  color: var(--muted);
  font-size: 11px;
}

.hero {
  padding: 24px 20px 26px;
  background: linear-gradient(135deg, #1a2946 0%, #2a4068 58%, #355786 100%);
}

.hero-icon {
  width: 56px;
  height: 56px;
}

.hero-title {
  margin-top: 11px;
  font-size: 20px;
  font-weight: 700;
}

.hero-sub {
  margin-top: 5px;
  font-size: 11.5px;
}

.card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.order-card {
  padding: 4px 16px;
}

.order-row {
  padding: 9px 0;
  border-bottom-color: var(--line);
  color: var(--muted);
  font-size: 12px;
}

.order-row b {
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
}

.expire-tip {
  margin: 2px 0 8px;
  padding: 8px 10px;
  border-radius: 8px;
  background: rgba(255, 143, 31, 0.08);
  color: #a86500;
  font-size: 10.5px;
  line-height: 16px;
}

.card-head {
  padding-bottom: 2px;
}

.card-head h2 {
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.required-tip {
  color: var(--faint);
  font-size: 10.5px;
}

.last-tip {
  color: var(--muted);
  font-size: 10.5px;
}

.notice-card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
  color: var(--muted);
  font-size: 11.5px;
  line-height: 1.85;
}

.notice-card h3 {
  margin-bottom: 5px;
  color: var(--ink);
  font-size: 13.5px;
  font-weight: 600;
}

.bottom-bar {
  padding: 9px 16px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  border-top: 0;
  box-shadow: 0 -4px 18px rgba(21, 33, 56, 0.06);
  backdrop-filter: blur(12px);
}

.bottom-bar .van-button {
  height: 44px;
  border-radius: 22px;
  font-size: 14px;
  font-weight: 600;
}
</style>
