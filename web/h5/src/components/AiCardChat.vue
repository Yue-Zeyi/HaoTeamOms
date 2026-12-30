<template>
  <div v-if="status.enabled" class="ai-entry">
    <button type="button" class="ai-fab" :class="{ 'is-detail': mode === 'detail', 'has-tabbar': withTabbar }" @click="openChat">
      <span class="ai-fab-icon"><AiAvatar :size="24" /></span>
      <span>{{ mode === 'detail' ? '问 AI' : 'AI 选卡' }}</span>
    </button>

    <van-popup
      v-model:show="visible"
      position="bottom"
      round
      :style="{ height: '82vh' }"
      class="ai-popup"
      @closed="onClosed"
    >
      <div class="ai-chat">
        <header class="ai-chat-head">
          <div class="ai-chat-title">
            <AiAvatar :size="36" />
            <div class="ai-title-text">
              <b>AI 选卡助手</b>
              <span class="ai-status" :class="{ 'is-busy': sending }">
                <i></i>{{ sending ? 'AI 分析中' : '在线 · 智能选卡' }}
              </span>
            </div>
          </div>
          <div class="ai-head-actions">
            <button
              v-if="currentProductId && focusProductId !== currentProductId"
              type="button"
              class="ai-text-btn"
              @click="backToCurrent"
            >
              当前商品
            </button>
            <button type="button" class="ai-transfer-btn" @click="openTransfer">
              <van-icon name="service-o" size="13" />
              转人工
            </button>
            <button type="button" class="ai-close-btn" aria-label="关闭" @click="visible = false">
              <van-icon name="cross" size="16" />
            </button>
          </div>
        </header>

        <div ref="bodyRef" class="ai-chat-body" aria-live="polite">
          <div v-if="items.length === 0" class="ai-welcome">
            <div class="ai-welcome-avatar"><AiAvatar :size="54" /></div>
            <h3>你好，我是 AI 选卡助手</h3>
            <p class="ai-welcome-text">{{ welcomeText }}</p>
            <p class="ai-welcome-note">对话记录保存在本浏览器，7 天内再次打开可继续</p>
            <div class="ai-suggest">
              <button
                v-for="chip in welcomeChips"
                :key="chip.label"
                type="button"
                class="ai-suggest-item"
                @click="onQuick(chip)"
              >
                <span class="ai-suggest-icon"><van-icon :name="chip.icon" size="17" /></span>
                <span class="ai-suggest-main">
                  <b>{{ chip.label }}</b>
                  <small>{{ chip.desc }}</small>
                </span>
                <van-icon name="arrow" size="12" class="ai-suggest-arrow" />
              </button>
            </div>
          </div>

          <template v-else>
            <div class="ai-day">今天</div>

            <div v-for="(item, index) in items" :key="index" class="ai-msg" :class="`is-${item.role}`">
              <AiAvatar v-if="item.role === 'assistant'" :size="28" class="ai-msg-bot" />
              <div class="ai-bubble" :class="{ 'has-products': !!item.products?.length }">
                <p>{{ item.content }}</p>
                <div v-if="item.products?.length" class="ai-products">
                  <article v-for="product in item.products" :key="product.id" class="ai-product">
                    <button
                      type="button"
                      class="ai-product-cover"
                      :class="{ 'is-empty': !product.cover_img }"
                      :aria-label="product.cover_img ? '查看大图' : '暂无图片'"
                      @click="previewImage(product)"
                    >
                      <img v-if="product.cover_img" :src="product.cover_img" :alt="product.title" />
                      <van-icon v-else name="photo-o" size="26" />
                      <span v-if="product.cover_img" class="ai-cover-zoom">
                        <van-icon name="enlarge" size="10" />
                      </span>
                    </button>
                    <div class="ai-product-main">
                      <h4>{{ product.title }}</h4>
                      <p class="ai-product-desc">
                        <span>{{ productDesc(product) }}</span>
                        <em v-if="productPriceShort(product)"> · {{ productPriceShort(product) }}</em>
                      </p>
                      <div class="ai-product-actions">
                        <button type="button" class="ai-card-btn is-primary" @click="goOrder(product.id)">
                          立即办理
                        </button>
                        <button type="button" class="ai-card-btn" @click="askProduct(product)">
                          详细分析
                        </button>
                      </div>
                    </div>
                  </article>
                </div>
              </div>
              <div v-if="item.role === 'user'" class="ai-msg-avatar is-user">我</div>
            </div>

            <div v-if="sending" class="ai-msg is-assistant">
              <AiAvatar :size="28" class="ai-msg-bot" />
              <div class="ai-bubble ai-typing">
                <span class="ai-typing-label">AI 分析中</span>
                <span class="ai-dots"><i></i><i></i><i></i></span>
              </div>
            </div>

            <div v-if="needHuman" class="ai-human-tip">
              需要更详细的帮助？<button type="button" @click="openTransfer">联系店铺客服</button>
            </div>
          </template>
        </div>

        <div v-if="items.length > 0" class="ai-actions">
          <button
            v-for="chip in actionChips"
            :key="chip.label"
            type="button"
            :disabled="sending"
            @click="onQuick(chip)"
          >
            <van-icon v-if="chip.icon" :name="chip.icon" size="12" />
            {{ chip.label }}
          </button>
        </div>

        <footer class="ai-chat-foot">
          <div class="ai-composer">
            <van-field
              ref="fieldRef"
              v-model="input"
              rows="1"
              autosize
              maxlength="300"
              enterkeyhint="send"
              :border="false"
              class="ai-input"
              placeholder="说说你的预算、用途或想问的卡…"
              :disabled="sending"
              @keydown.enter.prevent="onEnter"
            />
            <button
              type="button"
              class="ai-send"
              :class="{ 'is-active': input.trim() || sending }"
              :disabled="!input.trim() || sending"
              aria-label="发送"
              @click="send()"
            >
              <van-loading v-if="sending" size="16" color="#fff" />
              <van-icon v-else name="arrow-up" size="18" />
            </button>
          </div>
          <p class="ai-disclaimer">AI 推荐仅供参考，资费与办理条件以商品详情页为准</p>
        </footer>
      </div>
    </van-popup>

    <van-popup v-model:show="transferVisible" position="center" round class="ai-transfer-popup">
      <div class="ai-transfer">
        <div class="ai-transfer-icon"><van-icon name="service-o" size="22" /></div>
        <h3>联系店铺客服</h3>
        <p class="ai-transfer-sub">长按识别二维码，或复制联系方式</p>
        <img
          v-if="siteConfig?.site_service_qr"
          :src="siteConfig.site_service_qr"
          alt="客服二维码"
          class="ai-transfer-qr"
        />
        <p v-else-if="!siteConfig?.site_contact" class="ai-transfer-empty">
          店铺暂未配置客服二维码或联系方式
        </p>
        <p
          v-if="siteConfig?.site_contact"
          class="ai-transfer-contact"
          @click="copyServiceContact(siteConfig.site_contact)"
        >
          <van-icon name="records" size="13" />
          {{ siteConfig.site_contact }}
          <span>点击复制</span>
        </p>
        <button type="button" class="ai-transfer-close" @click="transferVisible = false">知道了</button>
      </div>
    </van-popup>
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showImagePreview, showToast } from 'vant';
  import {
    aiCardChat,
    getAiCardStatus,
    fetchSiteConfig,
    type AiChatMessage,
    type AiChatProduct,
    type AiCardStatus,
    type SiteConfig,
  } from '../api';
  import { copyServiceContact } from '../utils/service';
  import { promoOf, shopRoute } from '../utils/promo';
  import AiAvatar from './AiAvatar.vue';

  const props = defineProps<{
    mode?: 'list' | 'detail';
    currentProductId?: number;
    currentProductTitle?: string;
    /** 页面底部有固定导航时，把悬浮按钮抬高，避免遮挡 */
    withTabbar?: boolean;
  }>();

  const route = useRoute();
  const router = useRouter();
  const promo = computed(() => promoOf(route.params));

  const status = reactive<AiCardStatus>({
    enabled: false,
    greeting: '',
    max_turns: 10,
    max_products: 3,
  });
  // 模型上下文按“最大轮数 × 2”保留，默认 10 轮 = 20 条消息；
  // 可视对话记录本身不受这个限制，会完整保存在本地。
  const historyLimit = computed(() => Math.max(12, Math.min(40, status.max_turns * 2)));
  const visible = ref(false);
  const sending = ref(false);
  const input = ref('');
  const bodyRef = ref<HTMLElement | null>(null);
  const fieldRef = ref<any>(null);
  const focusProductId = ref<number | null>(null);
  const focusTitle = ref('');
  const lastRecommendedIds = ref<number[]>([]);
  const needHuman = ref(false);
  const initialized = ref(false);
  const transferVisible = ref(false);
  const siteConfig = ref<SiteConfig | null>(null);

  interface ChatItem {
    role: 'user' | 'assistant';
    content: string;
    products?: AiChatProduct[];
  }
  interface QuickChip {
    label: string;
    text?: string;
    human?: boolean;
    reset?: boolean;
    icon?: string;
    desc?: string;
  }

  const items = ref<ChatItem[]>([]);
  const messages = ref<AiChatMessage[]>([]);

  /** 对话记录只存在当前浏览器，按店铺隔离，最多保留 7 天 */
  const STORAGE_TTL = 7 * 24 * 60 * 60 * 1000;
  const storageKey = computed(() => `hz_ai_chat_v1:${promo.value.user || 'default'}`);
  let saveTimer: number | undefined;

  interface StoredChat {
    items: ChatItem[];
    messages: AiChatMessage[];
    focusProductId: number | null;
    focusTitle: string;
    lastRecommendedIds: number[];
    needHuman: boolean;
    savedAt: number;
  }

  const isValidItem = (value: any): value is ChatItem => {
    if (!value || (value.role !== 'user' && value.role !== 'assistant') || typeof value.content !== 'string') {
      return false;
    }
    return true;
  };

  const restoreChat = (): boolean => {
    try {
      const raw = localStorage.getItem(storageKey.value);
      if (!raw) return false;
      const data = JSON.parse(raw) as StoredChat;
      if (!data || typeof data !== 'object') return false;
      if (!data.savedAt || Date.now() - Number(data.savedAt) > STORAGE_TTL) {
        localStorage.removeItem(storageKey.value);
        return false;
      }
      const restoredItems = Array.isArray(data.items) ? data.items.filter(isValidItem) : [];
      const restoredMessages = Array.isArray(data.messages)
        ? data.messages.filter((m) => isValidItem(m)).slice(-historyLimit.value)
        : [];
      if (restoredItems.length === 0 || restoredMessages.length === 0) {
        return false;
      }
      items.value = restoredItems.map((item) => ({
        role: item.role,
        content: item.content,
        products: Array.isArray(item.products)
          ? item.products.filter((p) => p && typeof p.id === 'number' && typeof p.title === 'string')
          : undefined,
      }));
      messages.value = restoredMessages;
      focusProductId.value = Number.isFinite(Number(data.focusProductId)) && Number(data.focusProductId) > 0
        ? Number(data.focusProductId) : null;
      focusTitle.value = typeof data.focusTitle === 'string' ? data.focusTitle : '';
      lastRecommendedIds.value = Array.isArray(data.lastRecommendedIds)
        ? data.lastRecommendedIds.map(Number).filter((n) => Number.isFinite(n) && n > 0)
        : [];
      needHuman.value = !!data.needHuman;
      initialized.value = true;
      return true;
    } catch {
      return false;
    }
  };

  const persistChat = () => {
    try {
      if (!initialized.value || (items.value.length === 0 && messages.value.length === 0)) {
        localStorage.removeItem(storageKey.value);
        return;
      }
      const data: StoredChat = {
        items: items.value,
        messages: messages.value.slice(-historyLimit.value),
        focusProductId: focusProductId.value,
        focusTitle: focusTitle.value,
        lastRecommendedIds: lastRecommendedIds.value,
        needHuman: needHuman.value,
        savedAt: Date.now(),
      };
      localStorage.setItem(storageKey.value, JSON.stringify(data));
    } catch {
      /* 隐私模式 / 空间不足时忽略 */
    }
  };

  const schedulePersist = () => {
    if (saveTimer) window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(persistChat, 300);
  };

  const clearStoredChat = () => {
    try {
      localStorage.removeItem(storageKey.value);
    } catch {
      /* 忽略 */
    }
  };

  const welcomeChips: QuickChip[] = [
    { label: '月租低', desc: '30元以内', text: '我想要月租低一点的卡，预算 30 元以内', icon: 'gold-coin-o' },
    { label: '流量多', desc: '大流量', text: '我想要流量多一点的卡', icon: 'fire-o' },
    { label: '要通话', desc: '带通话', text: '我需要带通话分钟的卡', icon: 'phone-o' },
    { label: '办宽带', desc: '家庭宽带', text: '我想咨询宽带套餐', icon: 'wap-home-o' },
  ];

  const actionChips: QuickChip[] = [
    { label: '换一批', text: '换一批，别重复刚才推荐的', icon: 'replay' },
    { label: '更便宜', text: '有没有更便宜一点的', icon: 'gold-coin-o' },
    { label: '转人工', human: true, icon: 'service-o' },
    { label: '重新开始', reset: true, icon: 'replay' },
  ];

  const currentTitle = computed(() => props.currentProductTitle || '');
  const welcomeText = computed(() => {
    let text = status.greeting || '告诉我你的预算、主要用途和收货地，我帮你筛合适的卡。';
    if (currentTitle.value) {
      text += `\n\n你正在看「${currentTitle.value}」，也可以直接问我这款卡怎么样。`;
    }
    return text;
  });

  const scrollToBottom = async () => {
    await nextTick();
    if (bodyRef.value) bodyRef.value.scrollTop = bodyRef.value.scrollHeight;
  };

  const initChat = () => {
    if (initialized.value) return;
    initialized.value = true;
    if (currentTitle.value && !focusTitle.value) {
      focusProductId.value = props.currentProductId ?? null;
      focusTitle.value = currentTitle.value;
    }
  };

  const openChat = () => {
    if (!initialized.value) {
      if (!restoreChat()) initChat();
    }
    if (currentTitle.value && !focusTitle.value) {
      focusProductId.value = props.currentProductId ?? null;
      focusTitle.value = currentTitle.value;
    }
    visible.value = true;
    scrollToBottom();
  };

  const resetChat = () => {
    if (sending.value) return;
    clearStoredChat();
    initialized.value = false;
    items.value = [];
    messages.value = [];
    lastRecommendedIds.value = [];
    needHuman.value = false;
    focusProductId.value = props.currentProductId ?? null;
    focusTitle.value = currentTitle.value;
    initChat();
    showToast('已重新开始');
  };

  const onClosed = () => {
    needHuman.value = false;
  };

  const append = (item: ChatItem, toHistory = true) => {
    items.value.push(item);
    if (toHistory) {
      messages.value.push({ role: item.role, content: item.content });
    }
    scrollToBottom();
  };

  const request = async () => {
    if (sending.value) return;
    const userTurns = messages.value.filter((m) => m.role === 'user').length;
    if (userTurns > status.max_turns) {
      append({ role: 'assistant', content: '这次对话已经比较长了，建议直接转人工客服继续沟通。' }, false);
      needHuman.value = true;
      return;
    }
    sending.value = true;
    scrollToBottom();
    try {
      const res = await aiCardChat({
        messages: messages.value.slice(-historyLimit.value),
        context: {
          current_product_id: props.currentProductId,
          focus_product_id: focusProductId.value ?? undefined,
          last_recommended_ids: lastRecommendedIds.value,
        },
      });
      const data = res.data;
      lastRecommendedIds.value = data.products.map((p) => p.id);
      append({
        role: 'assistant',
        content: data.reply || '我暂时没有找到合适的商品，可以转人工客服。',
        products: data.products,
      });
      needHuman.value = !!data.need_human;
    } catch (e: any) {
      append({
        role: 'assistant',
        content: e?.message || 'AI 助手暂时不可用，可以转人工客服继续咨询。',
      }, false);
      needHuman.value = true;
    } finally {
      sending.value = false;
    }
  };

  const send = async (text?: string) => {
    const content = String(text ?? input.value).trim();
    if (content === '' || sending.value) return;
    input.value = '';
    append({ role: 'user', content });
    await request();
  };

  const onEnter = (event: KeyboardEvent) => {
    if (event.isComposing) return;
    send();
  };

  const askProduct = async (product: AiChatProduct) => {
    focusProductId.value = product.id;
    focusTitle.value = product.title;
    await send(`帮我分析一下「${product.title}」这款卡怎么样？`);
  };

  const backToCurrent = () => {
    if (!props.currentProductId) return;
    focusProductId.value = props.currentProductId;
    focusTitle.value = currentTitle.value;
    showToast('已切换回当前商品');
  };

  const previewImage = (product: AiChatProduct) => {
    if (!product.cover_img) return;
    showImagePreview({
      images: [product.cover_img],
      startPosition: 0,
      closeable: true,
    });
  };

  const goOrder = (id: number) => {
    visible.value = false;
    router.push(shopRoute('order', { id }, promo.value));
  };

  const openTransfer = async () => {
    transferVisible.value = true;
    if (!siteConfig.value) {
      try {
        siteConfig.value = await fetchSiteConfig(promo.value.user || undefined);
      } catch {
        siteConfig.value = null;
      }
    }
  };

  const onQuick = (chip: QuickChip) => {
    if (chip.human) {
      openTransfer();
      return;
    }
    if (chip.reset) {
      resetChat();
      return;
    }
    send(chip.text || chip.label);
  };

  const productDesc = (product: AiChatProduct) => {
    const bits = [
      product.operator_label || '',
      product.data_general || product.broadband_rate || '',
      product.voice_minutes,
    ]
      .map((v) => String(v || '').trim())
      .filter(Boolean);
    return bits.length ? bits.join(' · ') : '资费以商品详情为准';
  };

  const productPriceShort = (product: AiChatProduct) => {
    if (product.sale_price > 0) return `售价 ¥${product.sale_price}`;
    const fee = product.monthly_fee ? Number(product.monthly_fee) : 0;
    if (!Number.isFinite(fee) || fee <= 0) return '';
    const amount = Number.isInteger(fee) ? fee.toFixed(0) : fee.toFixed(2);
    const label = Number(product.broadband_payment_model ?? 0) === 1 ? '年费' : '月租';
    return `${label} ¥${amount}`;
  };

  onMounted(async () => {
    try {
      const res = await getAiCardStatus();
      Object.assign(status, res.data);
    } catch {
      status.enabled = false;
    }
  });

  watch(
    () => props.currentProductTitle,
    (title) => {
      if (title && !focusTitle.value) {
        focusTitle.value = title;
        focusProductId.value = props.currentProductId ?? null;
      }
    },
  );

  watch(
    [items, messages, focusProductId, focusTitle, lastRecommendedIds, needHuman],
    schedulePersist,
    { deep: true },
  );

  watch(storageKey, () => {
    // 切换店铺时清空内存态，但不要删另一个店铺的历史
    initialized.value = false;
    items.value = [];
    messages.value = [];
    lastRecommendedIds.value = [];
    needHuman.value = false;
    focusProductId.value = props.currentProductId ?? null;
    focusTitle.value = '';
    if (visible.value) {
      if (!restoreChat()) initChat();
      if (currentTitle.value && !focusTitle.value) {
        focusProductId.value = props.currentProductId ?? null;
        focusTitle.value = currentTitle.value;
      }
      scrollToBottom();
    }
  });

  onBeforeUnmount(() => {
    if (saveTimer) window.clearTimeout(saveTimer);
    persistChat();
  });
</script>

<style scoped>
  .ai-entry {
    position: relative;
    z-index: 90;
  }

  .ai-fab {
    position: fixed;
    right: 16px;
    bottom: calc(24px + env(safe-area-inset-bottom));
    z-index: 90;
    display: flex;
    gap: 7px;
    align-items: center;
    height: 40px;
    padding: 0 13px 0 8px;
    color: #1989fa;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    background: rgba(255, 255, 255, 0.96);
    border: 1px solid rgba(25, 137, 250, 0.18);
    border-radius: 20px;
    box-shadow: 0 6px 18px rgba(29, 33, 41, 0.13), 0 2px 6px rgba(25, 137, 250, 0.08);
    backdrop-filter: blur(10px);
    transition: transform 0.15s ease, box-shadow 0.2s ease;
  }

  .ai-fab:active {
    transform: scale(0.96);
  }

  .ai-fab-icon {
    display: flex;
    flex: 0 0 24px;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    overflow: hidden;
    background: transparent;
    border-radius: 8px;
  }

  .ai-fab.is-detail {
    bottom: calc(86px + env(safe-area-inset-bottom));
  }

  .ai-fab.has-tabbar {
    bottom: calc(72px + env(safe-area-inset-bottom));
  }

  @media (min-width: 561px) {
    .ai-fab {
      right: calc(50% - var(--app-max-width, 420px) / 2 + 16px);
    }
  }

  .ai-popup {
    overflow: hidden;
  }

  .ai-chat {
    display: flex;
    flex-direction: column;
    height: 100%;
    background: #f4f6fa;
  }

  .ai-chat-head {
    display: flex;
    flex: 0 0 auto;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
    padding: 11px 14px;
    background: rgba(255, 255, 255, 0.97);
    border-bottom: 1px solid #edf0f5;
    backdrop-filter: blur(10px);
  }

  .ai-chat-title {
    display: flex;
    flex: 1;
    gap: 9px;
    align-items: center;
    min-width: 0;
  }

  .ai-title-text {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }

  .ai-title-text b {
    overflow: hidden;
    color: #1d2129;
    font-size: 15px;
    line-height: 20px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .ai-status {
    display: flex;
    gap: 4px;
    align-items: center;
    overflow: hidden;
    color: #86909c;
    font-size: 10px;
    line-height: 14px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .ai-status i {
    flex: 0 0 5px;
    width: 5px;
    height: 5px;
    background: #00b42a;
    border-radius: 50%;
    box-shadow: 0 0 0 2px rgba(0, 180, 42, 0.12);
  }

  .ai-status.is-busy i {
    background: #1989fa;
    box-shadow: 0 0 0 2px rgba(25, 137, 250, 0.14);
    animation: ai-pulse 1.2s infinite;
  }

  .ai-head-actions {
    display: flex;
    flex: 0 0 auto;
    gap: 6px;
    align-items: center;
  }

  .ai-text-btn {
    padding: 0;
    color: #1989fa;
    font-size: 11px;
    cursor: pointer;
    background: none;
    border: none;
  }

  .ai-transfer-btn {
    display: flex;
    gap: 3px;
    align-items: center;
    padding: 5px 9px;
    color: #1989fa;
    font-size: 11px;
    cursor: pointer;
    background: #edf5ff;
    border: none;
    border-radius: 14px;
  }

  .ai-close-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    padding: 0;
    color: #86909c;
    cursor: pointer;
    background: #f2f4f8;
    border: none;
    border-radius: 50%;
  }

  .ai-chat-body {
    flex: 1;
    padding: 14px 14px 8px;
    overflow-y: auto;
    scroll-behavior: smooth;
  }

  .ai-welcome {
    padding: 16px 2px 8px;
    text-align: center;
  }

  .ai-welcome-avatar {
    display: flex;
    justify-content: center;
    margin-bottom: 12px;
  }

  .ai-welcome h3 {
    margin: 0;
    color: #1d2129;
    font-size: 17px;
    font-weight: 600;
    line-height: 24px;
  }

  .ai-welcome-text {
    max-width: 310px;
    margin: 8px auto 0;
    color: #4e5969;
    font-size: 13px;
    line-height: 21px;
    white-space: pre-wrap;
  }

  .ai-welcome-note {
    margin: 8px 0 0;
    color: #a9aeb8;
    font-size: 10px;
    line-height: 14px;
    text-align: center;
  }

  .ai-suggest {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-top: 20px;
    text-align: left;
  }

  .ai-suggest-item {
    display: flex;
    gap: 8px;
    align-items: center;
    min-width: 0;
    padding: 10px;
    cursor: pointer;
    background: #fff;
    border: 1px solid #edf0f5;
    border-radius: 12px;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.03);
  }

  .ai-suggest-icon {
    display: flex;
    flex: 0 0 30px;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    color: #1989fa;
    background: #edf5ff;
    border-radius: 9px;
  }

  .ai-suggest-main {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
  }

  .ai-suggest-main b {
    overflow: hidden;
    color: #1d2129;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .ai-suggest-main small {
    overflow: hidden;
    color: #86909c;
    font-size: 10px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .ai-suggest-arrow {
    flex: 0 0 auto;
    color: #c9cdd4;
  }

  .ai-day {
    margin: 2px 0 12px;
    color: #a9aeb8;
    font-size: 10px;
    text-align: center;
  }

  .ai-msg {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    margin-bottom: 14px;
    animation: ai-fade-in 0.18s ease-out;
  }

  .ai-msg.is-user {
    justify-content: flex-end;
  }

  .ai-msg-bot {
    margin-top: 2px;
  }

  .ai-msg-avatar {
    display: flex;
    flex: 0 0 28px;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    margin-top: 2px;
    color: #fff;
    background: linear-gradient(135deg, #1989fa, #4f7cff);
    border-radius: 9px;
    box-shadow: 0 2px 6px rgba(25, 137, 250, 0.18);
  }

  .ai-msg-avatar.is-user {
    color: #4e5969;
    font-size: 11px;
    font-weight: 600;
    background: #e8edf5;
    box-shadow: none;
  }

  .ai-bubble {
    max-width: calc(100% - 38px);
    padding: 10px 12px;
    color: #1d2129;
    font-size: 13px;
    line-height: 1.65;
    background: #fff;
    border-radius: 14px;
    border-top-left-radius: 4px;
    box-shadow: 0 1px 3px rgba(16, 24, 40, 0.05);
  }

  .is-user .ai-bubble {
    color: #fff;
    background: linear-gradient(135deg, #1989fa, #3d7bff);
    border-radius: 14px;
    border-top-right-radius: 4px;
    box-shadow: 0 3px 10px rgba(25, 137, 250, 0.18);
  }

  .ai-bubble.has-products {
    width: calc(100% - 38px);
    max-width: calc(100% - 38px);
  }

  .ai-bubble p {
    margin: 0;
    word-break: break-word;
    white-space: pre-wrap;
  }

  .ai-typing {
    display: flex;
    gap: 8px;
    align-items: center;
    color: #86909c;
  }

  .ai-typing-label {
    font-size: 12px;
  }

  .ai-dots {
    display: flex;
    gap: 3px;
    align-items: center;
  }

  .ai-dots i {
    width: 5px;
    height: 5px;
    background: #1989fa;
    border-radius: 50%;
    animation: ai-bounce 1.2s infinite ease-in-out;
  }

  .ai-dots i:nth-child(2) {
    animation-delay: 0.15s;
  }

  .ai-dots i:nth-child(3) {
    animation-delay: 0.3s;
  }

  .ai-products {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 10px;
  }

  .ai-product {
    display: flex;
    gap: 11px;
    padding: 10px;
    background: #f7f9fc;
    border: 1px solid #edf1f7;
    border-radius: 12px;
  }

  .ai-product-cover {
    position: relative;
    display: flex;
    flex: 0 0 76px;
    align-items: center;
    justify-content: center;
    width: 76px;
    height: 76px;
    padding: 0;
    overflow: hidden;
    color: #c9cdd4;
    cursor: zoom-in;
    background: #fff;
    border: none;
    border-radius: 10px;
  }

  .ai-product-cover.is-empty {
    cursor: default;
  }

  .ai-product-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  .ai-cover-zoom {
    position: absolute;
    right: 4px;
    bottom: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 18px;
    color: #fff;
    background: rgba(29, 33, 41, 0.45);
    border-radius: 50%;
  }

  .ai-product-main {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
  }

  .ai-product-main h4 {
    display: -webkit-box;
    margin: 0;
    overflow: hidden;
    color: #1d2129;
    font-size: 13px;
    font-weight: 600;
    line-height: 18px;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
  }

  .ai-product-desc {
    display: -webkit-box;
    margin: 4px 0 0;
    overflow: hidden;
    color: #86909c;
    font-size: 11px;
    line-height: 16px;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
  }

  .ai-product-desc em {
    color: #f53f3f;
    font-style: normal;
    font-weight: 600;
  }

  .ai-product-actions {
    display: flex;
    gap: 6px;
    justify-content: flex-start;
    margin-top: auto;
    padding-top: 7px;
  }

  .ai-card-btn {
    flex: 0 0 auto;
    height: 26px;
    padding: 0 12px;
    color: #4e5969;
    font-size: 11px;
    cursor: pointer;
    background: #f2f4f8;
    border: 1px solid #e5e6eb;
    border-radius: 13px;
  }

  .ai-card-btn.is-primary {
    color: #1989fa;
    font-weight: 600;
    background: #eaf3ff;
    border-color: #cfe4ff;
    box-shadow: none;
  }

  .ai-human-tip {
    display: flex;
    gap: 4px;
    align-items: center;
    justify-content: center;
    padding: 9px;
    margin: 2px 0 10px;
    color: #4e5969;
    font-size: 11px;
    background: #fff;
    border-radius: 10px;
    box-shadow: 0 1px 3px rgba(16, 24, 40, 0.04);
  }

  .ai-human-tip button {
    padding: 0;
    color: #1989fa;
    cursor: pointer;
    background: none;
    border: none;
  }

  .ai-actions {
    display: flex;
    flex: 0 0 auto;
    gap: 6px;
    padding: 2px 14px 6px;
    overflow-x: auto;
    scrollbar-width: none;
  }

  .ai-actions::-webkit-scrollbar {
    display: none;
  }

  .ai-actions button {
    display: flex;
    flex: 0 0 auto;
    gap: 3px;
    align-items: center;
    padding: 5px 10px;
    color: #4e5969;
    font-size: 11px;
    cursor: pointer;
    background: #fff;
    border: 1px solid #e5e6eb;
    border-radius: 14px;
  }

  .ai-actions button:disabled {
    cursor: not-allowed;
    opacity: 0.5;
  }

  .ai-chat-foot {
    flex: 0 0 auto;
    padding: 8px 14px calc(8px + env(safe-area-inset-bottom));
    background: #fff;
    border-top: 1px solid #edf0f5;
  }

  .ai-composer {
    display: flex;
    gap: 8px;
    align-items: flex-end;
  }

  .ai-input {
    flex: 1;
    min-width: 0;
    padding: 8px 12px;
    background: #f4f6fa;
    border-radius: 20px;
  }

  .ai-input :deep(.van-field__control) {
    max-height: 80px;
    font-size: 13px;
    line-height: 20px;
  }

  .ai-send {
    display: flex;
    flex: 0 0 38px;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    padding: 0;
    color: #fff;
    cursor: pointer;
    background: #c9cdd4;
    border: none;
    border-radius: 50%;
    transition: background 0.2s, box-shadow 0.2s, transform 0.15s;
  }

  .ai-send.is-active {
    background: linear-gradient(135deg, #1989fa, #4f7cff);
    box-shadow: 0 4px 12px rgba(25, 137, 250, 0.28);
  }

  .ai-send.is-active:active {
    transform: scale(0.94);
  }

  .ai-send:disabled {
    cursor: not-allowed;
  }

  .ai-disclaimer {
    margin: 6px 0 0;
    color: #a9aeb8;
    font-size: 10px;
    line-height: 14px;
    text-align: center;
  }

  .ai-transfer-popup {
    width: 80%;
    max-width: 340px;
    overflow: hidden;
  }

  .ai-transfer {
    padding: 22px 20px 18px;
    text-align: center;
  }

  .ai-transfer-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 46px;
    height: 46px;
    margin: 0 auto 10px;
    color: #1989fa;
    background: #edf5ff;
    border-radius: 14px;
  }

  .ai-transfer h3 {
    margin: 0;
    color: #1d2129;
    font-size: 16px;
  }

  .ai-transfer-sub {
    margin: 4px 0 14px;
    color: #86909c;
    font-size: 11px;
  }

  .ai-transfer-qr {
    width: 200px;
    height: 200px;
    object-fit: contain;
    border-radius: 8px;
  }

  .ai-transfer-empty {
    padding: 20px 0;
    color: #86909c;
    font-size: 12px;
  }

  .ai-transfer-contact {
    display: inline-flex;
    gap: 4px;
    align-items: center;
    padding: 7px 12px;
    margin: 10px 0 16px;
    color: #1989fa;
    font-size: 12px;
    word-break: break-all;
    background: #f4f8ff;
    border-radius: 16px;
  }

  .ai-transfer-contact span {
    color: #86909c;
    font-size: 10px;
  }

  .ai-transfer-close {
    width: 100%;
    height: 40px;
    color: #fff;
    font-size: 13px;
    cursor: pointer;
    background: linear-gradient(135deg, #1989fa, #4f7cff);
    border: none;
    border-radius: 20px;
    box-shadow: 0 4px 12px rgba(25, 137, 250, 0.24);
  }

  @keyframes ai-bounce {
    0%,
    60%,
    100% {
      opacity: 0.35;
      transform: translateY(0);
    }
    30% {
      opacity: 1;
      transform: translateY(-4px);
    }
  }

  @keyframes ai-pulse {
    0%,
    100% {
      opacity: 1;
    }
    50% {
      opacity: 0.35;
    }
  }

  @keyframes ai-fade-in {
    from {
      opacity: 0;
      transform: translateY(4px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .ai-msg,
    .ai-dots i,
    .ai-status.is-busy i {
      animation: none;
    }
  }
</style>
