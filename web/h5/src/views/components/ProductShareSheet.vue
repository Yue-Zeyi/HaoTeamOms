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
          :bg-url="posterUrl(cfg.poster.product_bg)"
          :qr-box="cfg.poster.product_qr"
          :img-box="cfg.poster.product_img"
          :product-img="productImage"
          :base-link="baseLink"
        />

        <div v-else class="pd-share-state">
          <p>海报生成失败，请稍后重试</p>
          <van-button size="small" round @click="load">重新加载</van-button>
        </div>
      </div>
    </div>
  </van-popup>

  <!-- 离屏渲染真实主图模板，截图为分享海报主图；不参与页面布局 -->
  <div v-if="captureProduct" ref="captureWrap" class="poster-capture" aria-hidden="true">
    <ProductCoverPoster :product="captureProduct" />
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, ref, watch } from 'vue';
  import { showToast } from 'vant';
  import SharePoster from './SharePoster.vue';
  import ProductCoverPoster from '../../components/product-display/ProductCoverPoster.vue';
  import { getShareConfig, getShareProduct, ShareConfig } from '../../api';
  import { promoFromLocation, shopUrl } from '../../utils/promo';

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
    /** 商品详情页传入的完整产品对象；用于无封面时渲染主图模板 */
    product?: Record<string, any> | null;
  }>();

  const emit = defineEmits<{ (e: 'update:show', value: boolean): void }>();

  const loading = ref(false);
  const cfg = ref<ShareConfig | null>(null);
  const product = ref<PosterProduct | null>(null);
  const captureProduct = ref<Record<string, any> | null>(null);
  const captureWrap = ref<HTMLElement | null>(null);
  const generatedImage = ref('');

  const posterUrl = (url: string): string => {
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    return url.startsWith('/') ? `${location.origin}${url}` : `${location.origin}/${url}`;
  };

  const baseLink = computed(() => shopUrl('detail', promoFromLocation(), props.productId));

  /** 主图：真实封面优先；无封面时用前端模板截图，失败再回退服务端 SVG */
  const productImage = computed(() => {
    if (!product.value) return '';
    if (generatedImage.value) return generatedImage.value;
    return `${location.origin}/h5/share/productImage?id=${product.value.id}&v=2`;
  });

  const captureMainImage = async (): Promise<string> => {
    await nextTick();
    const wrap = captureWrap.value;
    if (!wrap) return '';
    const { default: html2canvas } = await import('html2canvas');
    await new Promise<void>((resolve) => {
      requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
    });
    const canvas = await html2canvas(wrap, {
      width: 1000,
      height: 1000,
      scale: 1,
      useCORS: true,
      backgroundColor: null,
      logging: false,
    });
    return canvas.toDataURL('image/png');
  };

  const load = async () => {
    loading.value = true;
    product.value = null;
    generatedImage.value = '';
    try {
      const config = cfg.value ?? (await getShareConfig(promoFromLocation().user || undefined));
      cfg.value = config;
      const source = (props.product ?? await getShareProduct(props.productId)) as PosterProduct;
      if (!source.cover_img && String(source.product_type ?? '') !== 'device') {
        captureProduct.value = source as unknown as Record<string, any>;
        try {
          generatedImage.value = await captureMainImage();
        } catch {
          generatedImage.value = '';
        } finally {
          captureProduct.value = null;
        }
      }
      product.value = source;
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
  .poster-capture {
    position: fixed;
    top: 0;
    left: -12000px;
    width: 1000px;
    height: 1000px;
    pointer-events: none;
    z-index: -1;
  }

  .poster-capture :deep(.pc-poster) {
    border-radius: 0;
  }

  /* html2canvas 对大范围 box-shadow/text-shadow 渲染不稳定，截图时统一去掉，避免灰块 */
  .poster-capture :deep(*) {
    box-shadow: none !important;
    text-shadow: none !important;
  }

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
