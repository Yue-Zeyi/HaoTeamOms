<template>
  <div class="poster">
    <!-- 渠道选择：选一次，链接与二维码同步 -->
    <div v-if="showChannel" class="ch-bar">
      <div class="ch-left">
        <span class="ch-label">销售渠道</span>
        <a-select
          v-model="channel"
          placeholder="默认（不带渠道）"
          allow-clear
          class="ch-select"
          @change="onChannelChange"
        >
          <a-option value="">默认（不带渠道）</a-option>
          <a-option v-for="c in channels" :key="c.code" :value="c.code">{{ c.name }}</a-option>
        </a-select>
      </div>
      <div class="ch-right">
        <a-select
          v-if="(templates ?? []).length"
          v-model="tplId"
          class="tpl-select"
          @change="onTplChange"
        >
          <a-option v-for="t in (templates ?? [])" :key="t.id" :value="t.id">
            {{ t.name }}{{ t.is_system ? '（系统）' : t.is_default ? '（默认）' : '' }}
          </a-option>
        </a-select>
        <a-button v-if="allowTplManage" size="small" @click="emit('editTemplate', currentTpl)">
          {{ currentTpl && !currentTpl.is_system ? '编辑模板' : '新建模板' }}
        </a-button>
        <!-- 系统默认模板是虚拟项（id=0），不可删除 -->
        <a-button
          v-if="allowTplManage && currentTpl && !currentTpl.is_system"
          size="small"
          status="danger"
          @click="emit('deleteTemplate', currentTpl)"
        >
          删除模板
        </a-button>
      </div>
    </div>

    <div class="main">
      <!-- 左：画布预览 -->
      <div class="stage-wrap">
        <div class="stage">
          <canvas ref="canvasRef" class="canvas" title="右键可直接复制海报图片" />
        </div>
        <div class="stage-foot">预览效果，下载后为 {{ stageSizeText }} 原图</div>

        <div class="poster-actions">
          <div class="btn-row">
            <a-button type="primary" :loading="saving" @click="download">下载海报</a-button>
            <a-button @click="copyPoster">复制图片</a-button>
          </div>
          <p class="tip">也可以直接右键海报选择「复制图片」</p>
        </div>
      </div>

      <!-- 右：操作 -->
      <div class="ops">
        <section class="op-section">
          <h4 class="op-title">推广链接</h4>
          <div class="link-row">
            <input :value="link" class="link-input" readonly @click="copyLink" />
            <button class="copy-btn" @click="copyLink">复制</button>
            <button class="copy-btn open-btn" @click="openLink">打开</button>
          </div>
          <p class="tip">客户扫码或点开即进入对应页面，渠道参数自动带入</p>
        </section>

        <!-- 推广文案：产品/店铺推广时用 AI 生成；C 端海报仍显示使用建议 -->
        <section v-if="(aiProduct || aiShopName) && canAi" class="op-section ai-section">
          <div class="ai-head">
            <h4 class="op-title">AI 推广文案</h4>
            <a-button type="primary" size="small" :loading="aiLoading" @click="generateAi">
              <template #icon><icon-thunderbolt /></template>
              生成文案
            </a-button>
          </div>
          <a-radio-group v-model="aiPlatform" type="button" size="small" class="ai-platforms">
            <a-radio value="wechat_chat">微信聊天</a-radio>
            <a-radio value="wechat_moments">朋友圈</a-radio>
            <a-radio value="douyin">抖音</a-radio>
            <a-radio value="xiaohongshu">小红书</a-radio>
          </a-radio-group>
          <div v-if="aiText" class="ai-output">
            <textarea class="ai-text" readonly :value="aiText" />
            <div class="ai-output-ops">
              <span class="ai-output-hint">文案默认带下单链接，请发布前自行核对</span>
              <a-button size="small" @click="copyAi">复制文案</a-button>
            </div>
          </div>
          <div v-else class="ai-empty">
            选择平台后点击右上角「生成文案」，生成结果会显示在这里
          </div>
          <p class="tip">首次使用请先在「系统设置 → 接口服务 → AI 对话接口」配置</p>
        </section>

        <section v-else class="op-section usage">
          <h4 class="op-title">使用建议</h4>
          <ul class="usage-list">
            <li>海报支持长按保存或点「下载海报」，建议发朋友圈、社群</li>
            <li>客户扫码后进入对应页面，系统自动记录来源与渠道</li>
            <li>同一产品可针对不同渠道分别生成，便于对比投放效果</li>
          </ul>
        </section>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
  import { writeClipboard } from '@/utils/clipboard';
  import { Message } from '@arco-design/web-vue';
  import { IconThunderbolt } from '@arco-design/web-vue/es/icon';
  import QRCode from 'qrcode';
  import type { PosterTemplate } from '@/api/share';
  import { generateAiCopy, AiPlatform } from '@/api/ai';
  import usePermission from '@/hooks/permission';

  type Box = { x: number; y: number; w: number; h: number };
  const perm = usePermission();
  /** 后端 AI 文案要求 product.view 或 sales.view，前端同步门控避免点开即 403 */
  const canAi = computed(() => perm.has('product.view') || perm.has('sales.view'));

  const props = defineProps<{
    /** 模板（优先）；为空时回落旧的 bgUrl/qrBox 参数 */
    template?: PosterTemplate | null;
    bgUrl?: string;
    qrBox?: Box;
    imgBox?: Box | null;
    productImg?: string;
    baseLink: string;
    channels?: Array<{ id: number; code: string; name: string }>;
    showChannel?: boolean;
    /** 可选模板列表（含系统默认）；为空则不显示模板选择 */
    templates?: PosterTemplate[];
    /** 是否允许管理模板（新建/编辑） */
    allowTplManage?: boolean;
    /** 产品推广：传入后展示 AI 文案生成 */
    aiProduct?: { id: number; title: string } | null;
    /** 店铺推广：传入店铺名后展示 AI 文案生成 */
    aiShopName?: string;
  }>();

  const emit = defineEmits<{
    (e: 'editTemplate', tpl?: PosterTemplate | null): void;
    (e: 'deleteTemplate', tpl: PosterTemplate): void;
  }>();

  const tplId = ref<number>(props.template?.id ?? 0);

  const currentTpl = computed<PosterTemplate | null>(() => {
    const list = props.templates ?? [];
    return list.find((t) => t.id === tplId.value) ?? list[0] ?? props.template ?? null;
  });

  const onTplChange = () => {
    applyTemplateBox(currentTpl.value);
    redraw();
  };

  /**
   * 统一取值：当前选中的模板优先，否则回落旧参数
   *
   * 必须用 currentTpl 而不是 props.template：推广弹窗里切换模板下拉时，
   * 父组件不会同步改 props.template；若只读 props，底图/主图区域/填充方式
   * 会停留在打开弹窗时的那一套，只有二维码位置变了。
   */
  const bgUrl = computed(() => currentTpl.value?.bg_image || props.bgUrl || '');
  const qrBox = computed<Box>(
    () => currentTpl.value?.qr_box || props.qrBox || { x: 0.2, y: 0.3, w: 0.4, h: 0.3 },
  );
  const imgBox = computed<Box | null>(() =>
    currentTpl.value ? currentTpl.value.img_box : (props.imgBox ?? null),
  );
  const fillMode = computed<'contain' | 'cover'>(
    () => currentTpl.value?.fill_mode || 'contain',
  );

  const canvasRef = ref<HTMLCanvasElement | null>(null);
  const channel = ref('');
  const saving = ref(false);

  const box = reactive<Box>({ ...qrBox.value });
  const nat = reactive({ w: 800, h: 1100 });

  /** 切模板：二维码位置直接取模板配置 */
  const applyTemplateBox = (t: PosterTemplate | null) => {
    if (!t) return;
    tplId.value = t.id;
    Object.assign(box, t.qr_box);
  };

  const link = computed(() => {
    if (!channel.value) return props.baseLink;
    // 新店铺路径：/site/s/{shop}[/...] → /site/s/{shop}/c/{channel}[/...]
    return props.baseLink.replace(
      /\/site\/s\/([^/?#]+)(?:\/c\/[^/?#]+)?/,
      `/site/s/$1/c/${encodeURIComponent(channel.value)}`,
    );
  });

  /* ---------------- AI 推广文案 ---------------- */
  const aiPlatform = ref<AiPlatform>('wechat_chat');
  const aiLoading = ref(false);
  const aiText = ref('');

  const generateAi = async () => {
    if (!canAi.value || (!props.aiProduct && !props.aiShopName)) return;
    aiLoading.value = true;
    try {
      const res = await generateAiCopy({
        context: props.aiProduct ? 'product' : 'shop',
        product_id: props.aiProduct?.id ?? 0,
        shop_name: props.aiShopName ?? '',
        platform: aiPlatform.value,
        // 文案默认带下单链接，复制即可直接发聊天/评论区
        include_link: true,
        link: link.value,
      });
      aiText.value = res.data.text || '';
    } catch (e: any) {
      Message.error(e?.message || '文案生成失败');
    } finally {
      aiLoading.value = false;
    }
  };

  const copyAi = async () => {
    if (!aiText.value) return;
    if (await writeClipboard(aiText.value)) Message.success('文案已复制');
    else Message.warning('复制失败，请手动复制');
  };

  /* ---------------- 画布尺寸 ---------------- */
  /** 画布实际输出尺寸文案 */
  const stageSizeText = computed(() => `${nat.w} × ${nat.h}`);

  /** 渠道变化：链接是 computed 自动变，只需重绘二维码 */
  const onChannelChange = () => redraw();

  /* ---------------- Canvas 合成 ---------------- */
  const loadImg = (src: string): Promise<HTMLImageElement> =>
    new Promise((resolve, reject) => {
      // 空地址直接失败：弹窗关闭 / 切模板时 bgUrl 会短暂为空，不应弹错误
      if (!src) {
        reject(new Error('empty-src'));
        return;
      }
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('图片加载失败: ' + src));
      img.src = src;
    });

  /** 绘制令牌：异步加载图片期间若有新请求，丢弃旧结果（防竞态） */
  let drawToken = 0;
  let unmounted = false;

  const redraw = async () => {
    const cv = canvasRef.value;
    // 组件已卸载 / 无底图时不重绘（避免弹窗关闭瞬间报「图片加载失败」）
    if (!cv || !bgUrl.value || unmounted) return;
    const token = ++drawToken;
    try {
      const bg = await loadImg(bgUrl.value);
      if (token !== drawToken) return;
      nat.w = bg.naturalWidth;
      nat.h = bg.naturalHeight;
      cv.width = nat.w;
      cv.height = nat.h;
      const ctx = cv.getContext('2d');
      if (!ctx) return;

      ctx.clearRect(0, 0, nat.w, nat.h);
      ctx.drawImage(bg, 0, 0, nat.w, nat.h);

      // 产品主图（等比 contain 居中）
      if (imgBox.value && props.productImg) {
        try {
          const pi = await loadImg(props.productImg);
          if (token !== drawToken) return;
          const ib = imgBox.value;
          const bw = ib.w * nat.w;
          const bh = ib.h * nat.h;
          const bx = ib.x * nat.w;
          const by = ib.y * nat.h;

          if (fillMode.value === 'cover') {
            // 填满裁切：按「较大比例」缩放，超出部分裁掉
            const s = Math.max(bw / pi.naturalWidth, bh / pi.naturalHeight);
            const dw = pi.naturalWidth * s;
            const dh = pi.naturalHeight * s;
            ctx.save();
            ctx.beginPath();
            ctx.rect(bx, by, bw, bh);
            ctx.clip();
            ctx.drawImage(pi, bx + (bw - dw) / 2, by + (bh - dh) / 2, dw, dh);
            ctx.restore();
          } else {
            // 完整显示：按「较小比例」缩放，居中留白
            const s = Math.min(bw / pi.naturalWidth, bh / pi.naturalHeight);
            const dw = pi.naturalWidth * s;
            const dh = pi.naturalHeight * s;
            ctx.drawImage(pi, bx + (bw - dw) / 2, by + (bh - dh) / 2, dw, dh);
          }
        } catch {
          /* 主图失败不影响二维码 */
        }
      }

      // 二维码：按框内短边填满（不留额外内边距，确保「框多大码多大」）
      const qSize = Math.round(Math.min(box.w * nat.w, box.h * nat.h));
      const qc = document.createElement('canvas');
      await QRCode.toCanvas(qc, link.value, { width: 720, margin: 1 });
      if (token !== drawToken) return;
      const qx = box.x * nat.w + (box.w * nat.w - qSize) / 2;
      const qy = box.y * nat.h + (box.h * nat.h - qSize) / 2;
      ctx.drawImage(qc, qx, qy, qSize, qSize);
    } catch (e: any) {
      // 空地址 / 组件已卸载 / 被新请求取代 → 静默
      if (unmounted || String(e?.message ?? '') === 'empty-src') return;
      if (token !== drawToken) return;
      Message.error(e.message || '海报生成失败');
    }
  };

  /* ---------------- 下载 ---------------- */
  const download = () => {
    const cv = canvasRef.value;
    if (!cv) return;
    saving.value = true;
    try {
      const a = document.createElement('a');
      a.download = `poster-${Date.now()}.png`;
      a.href = cv.toDataURL('image/png');
      a.click();
      Message.success('海报已下载');
    } catch {
      Message.error('海报导出失败：底图或主图存在跨域限制，请配置存储 CORS 或改用本地上传底图');
    } finally {
      saving.value = false;
    }
  };

  /** 复制海报图片到剪贴板；HTTP 非安全上下文会失败，提示改用右键复制 */
  const copyPoster = async () => {
    const cv = canvasRef.value;
    if (!cv) return;
    try {
      if (!window.isSecureContext || !navigator.clipboard || typeof ClipboardItem === 'undefined') {
        throw new Error('clipboard-unsupported');
      }
      const blob = await new Promise<Blob>((resolve, reject) => {
        cv.toBlob((b) => (b ? resolve(b) : reject(new Error('empty-canvas'))), 'image/png');
      });
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
      Message.success('海报已复制，可直接粘贴发送');
    } catch {
      Message.warning('当前浏览器不能直接复制图片，请右键海报选择「复制图片」，或点下载保存');
    }
  };

  const copyLink = async () => {
    if (await writeClipboard(link.value)) Message.success('链接已复制');
    else Message.warning('复制失败，请手动复制');
  };

  const openLink = () => {
    if (!link.value) return;
    window.open(link.value, '_blank', 'noopener,noreferrer');
  };

  // 切模板 / 换底图 → 重置框位置并重绘
  watch(() => props.template, (t) => {
    if (t) applyTemplateBox(t);
    redraw();
  }, { deep: true });

  // 模板列表变化（如新建后刷新）时保持选中
  watch(() => props.templates, (list) => {
    if (!list?.length) return;
    if (!list.find((t) => t.id === tplId.value)) {
      applyTemplateBox(list[0]);
      redraw();
    }
  }, { deep: true });
  watch(bgUrl, redraw);
  watch(fillMode, () => redraw());
  watch(() => props.productImg, () => redraw());
  watch(imgBox, () => redraw(), { deep: true });

  onBeforeUnmount(() => {
    // 卸载后作废所有进行中的绘制
    unmounted = true;
    drawToken++;
  });

  onMounted(async () => {
    if (currentTpl.value) applyTemplateBox(currentTpl.value);
    await nextTick();
    redraw();
  });
</script>

<style scoped lang="less">
  .poster {
    display: flex;
    flex-direction: column;
    gap: 14px;
  }

  // ===== 渠道选择条 =====
  .ch-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 12px;
    padding: 10px 14px;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .ch-left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  .ch-label {
    flex: 0 0 auto;
    color: var(--color-text-2);
    font-weight: 500;
    font-size: 13px;
    white-space: nowrap;
  }

  /**
   * 下拉框必须 min-width + flex-shrink:0
   *
   * 只写 width 不够：flex 子项默认 shrink:1，容器一紧就被压到几十像素，
   * 选中项文字直接被省略成「系...」。min-width 是硬约束，压不下去。
   *
   * ⚠️ 必须用 :deep() —— class 加在 <a-select> 上时，
   *    scoped 的 data-v 属性挂不到子组件根节点，普通选择器完全匹配不到。
   */
  :deep(.ch-select) {
    flex: 0 0 auto;
    width: 220px;
    min-width: 180px;
  }

  .ch-right {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    flex: 0 0 auto;
  }

  :deep(.tpl-select) {
    flex: 0 0 auto;
    width: 180px;
    min-width: 180px;
  }

  .ch-hint {
    flex: 0 0 auto;
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  // ===== 主体：左画布 + 右操作 =====
  .main {
    display: flex;
    gap: 20px;
    align-items: stretch;
  }

  .stage-wrap {
    display: flex;
    flex: 0 0 auto;
    flex-direction: column;
    gap: 6px;
    width: 330px;
  }

  .stage {
    position: relative;
    width: 100%;
    overflow: hidden;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    touch-action: none;
  }

  .canvas {
    display: block;
    width: 100%;
    height: auto;
  }

  .stage-foot {
    color: var(--color-text-3);
    font-size: 11.5px;
    text-align: center;
  }

  // ===== 右侧操作区 =====
  .ops {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
  }

  .op-section {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 12px 14px;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .op-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
  }

  .link-row {
    display: flex;
    gap: 8px;
    align-items: center;
  }

  .link-input {
    flex: 1;
    min-width: 0;
    height: 32px;
    padding: 0 10px;
    color: var(--color-text-1);
    font-size: 12px;
    font-family: Menlo, Consolas, monospace;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-2);
    border-radius: 4px;
    outline: none;
    cursor: pointer;
    transition: border-color 0.15s;

    &:hover,
    &:focus {
      border-color: rgb(var(--arcoblue-6));
    }
  }

  .copy-btn {
    flex: 0 0 auto;
    height: 32px;
    padding: 0 14px;
    color: rgb(var(--arcoblue-6));
    font-size: 12.5px;
    background: rgba(var(--arcoblue-6), 0.09);
    border: none;
    border-radius: 4px;
    cursor: pointer;
    white-space: nowrap;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16);
    }
  }

  .open-btn {
    color: rgb(var(--green-6));
    background: rgba(var(--green-6), 0.09);

    &:hover {
      background: rgba(var(--green-6), 0.16);
    }
  }

  .btn-row {
    display: flex;
    gap: 8px;

    .arco-btn {
      flex: 1;
    }
  }

  .tip {
    margin: 0;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 17px;
  }

  .usage {
    flex: 1;
  }

  /* ---------- 海报操作 ---------- */
  .poster-actions {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 2px;

    .tip {
      text-align: center;
    }
  }

  /* ---------- AI 推广文案 ---------- */
  .ai-section {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
    gap: 10px;
  }

  .ai-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }

  .ai-platforms {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  .ai-output {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
    gap: 8px;
  }

  .ai-text {
    flex: 1;
    width: 100%;
    min-height: 220px;
    padding: 10px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    background: var(--color-bg-2);
    color: var(--color-text-1);
    font-family: inherit;
    font-size: 12px;
    line-height: 19px;
    resize: none;
  }

  .ai-output-ops {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  .ai-output-hint {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .ai-empty {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: center;
    min-height: 220px;
    padding: 20px;
    border: 1px dashed var(--color-border-2);
    border-radius: 8px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    text-align: center;
  }

  .usage-list {
    margin: 0;
    padding-left: 16px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 20px;
  }

  .usage-list li {
    margin-bottom: 4px;
  }

  .usage-list li:last-child {
    margin-bottom: 0;
  }
</style>