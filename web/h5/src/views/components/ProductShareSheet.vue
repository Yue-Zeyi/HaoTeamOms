<template>
  <van-popup
    :show="show"
    position="bottom"
    round
    :style="{ maxHeight: '92%' }"
    @update:show="onUpdateShow"
  >
    <div class="pd-share-sheet">
      <div class="h5-sheet-head">
        <span>分享产品海报</span>
        <van-icon name="cross" size="16" @click="close" />
      </div>

      <div class="pd-share-body">
        <div v-if="loading" class="pd-share-state">
          <van-loading size="24" vertical>正在生成海报…</van-loading>
        </div>

        <SharePoster
          v-else-if="cfg && product"
          :bg-url="posterUrl(product.cover_img ? cfg.poster.product_bg : cfg.poster.shop_bg)"
          :qr-box="product.cover_img ? cfg.poster.product_qr : cfg.poster.shop_qr"
          :img-box="product.cover_img ? cfg.poster.product_img : null"
          :product-img="productImage"
          :base-link="baseLink"
          storage-key="h5-poster-product"
        />

        <div v-else class="pd-share-state">
          <p>海报生成失败，请稍后重试</p>
          <van-button size="small" round @click="load">重新加载</van-button>
        </div>
      </div>
    </div>
  </van-popup>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { showToast } from 'vant';
  import SharePoster from './SharePoster.vue';
  import { getShareConfig, getShareProduct, ShareConfig } from '../../api';
  import { linkWithPromo, promoFromLocation } from '../../utils/promo';

  interface PosterProduct {
    id: number;
    title: string;
    cover_img: string;
    monthly_fee: string | null;
    product_type: string;
  }

  const props = defineProps<{
    show: boolean;
    productId: number | string;
  }>();

  const emit = defineEmits<{ (e: 'update:show', value: boolean): void }>();

  const loading = ref(false);
  const cfg = ref<ShareConfig | null>(null);
  const product = ref<PosterProduct | null>(null);

  const posterUrl = (url: string): string => {
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    return url.startsWith('/') ? `${location.origin}${url}` : `${location.origin}/${url}`;
  };

  const baseLink = computed(() =>
    linkWithPromo(
      `${location.origin}/site/product/${props.productId}`,
      promoFromLocation(),
    ),
  );

  const productImage = computed(() =>
    product.value?.cover_img
      ? `${location.origin}/h5/share/productImage?id=${product.value.id}`
      : '',
  );

  const load = async () => {
    loading.value = true;
    product.value = null;
    try {
      const config = cfg.value ?? (await getShareConfig(promoFromLocation().user || undefined));
      cfg.value = config;
      product.value = await getShareProduct(props.productId);
    } catch (e: any) {
      showToast(e?.message || '产品海报加载失败');
    } finally {
      loading.value = false;
    }
  };

  const close = () => emit('update:show', false);

  const onUpdateShow = (value: boolean) => emit('update:show', value);

  watch(
    () => [props.show, props.productId],
    ([show]) => {
      if (show) load();
    },
    { immediate: true },
  );
</script>

<style scoped>
  .pd-share-sheet {
    display: flex;
    flex-direction: column;
    max-height: 92vh;
  }

  .pd-share-body {
    flex: 0 1 auto;
    max-height: calc(92vh - 53px);
    overflow-y: auto;
    padding: 14px 16px calc(14px + env(safe-area-inset-bottom));
    -webkit-overflow-scrolling: touch;
  }

  .pd-share-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: 300px;
    color: var(--muted);
    font-size: 12px;
    text-align: center;
  }

  .pd-share-state p {
    margin: 0 0 12px;
  }
</style>
