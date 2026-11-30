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
            {{ t.name }}{{ t.is_system ? '（系统）' : '' }}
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
        <div ref="stageRef" class="stage">
          <canvas ref="canvasRef" class="canvas" />
          <div v-if="editable" class="qr-handle" :style="handleStyle" @pointerdown="onDragStart">
            <span class="handle-tip">拖动二维码</span>
            <span class="handle-resize" @pointerdown.stop="onResizeStart" />
          </div>
        </div>
        <div class="stage-foot">预览效果，下载后为 {{ stageSizeText }} 原图</div>

        <section class="op-section stage-actions">
          <h4 class="op-title">海报操作</h4>
          <div class="btn-row">
            <a-button type="primary" :loading="saving" @click="save">
              {{ editable ? '保存位置' : '下载海报' }}
            </a-button>
            <a-button v-if="allowAdjust" @click="editable = !editable">
              {{ editable ? '退出调整' : '调整二维码位置' }}
            </a-button>
          </div>
          <p class="tip">可拖动二维码调整位置，右下角小圆点等比缩放；位置保存在本机浏览器</p>
        </section>
      </div>

      <!-- 右：操作 -->
      <div class="ops">
        <section class="op-section">
          <h4 class="op-title">推广链接</h4>
          <div class="link-row">
            <input :value="link" class="link-input" readonly @click="copyLink" />
            <button class="copy-btn" @click="copyLink">复制</button>
          </div>
          <p class="tip">客户扫码或点开即进入对应页面，渠道参数自动带入</p>
        </section>

        <div v-if="editable" class="edit-hint">
          <icon-edit /> 调整模式：拖动虚线框移动二维码，拖右下角圆点缩放
        </div>

        <!-- 推广文案：产品/店铺推广时用 AI 生成；C 端海报仍显示使用建议 -->
        <section v-if="aiProduct || aiShopName" class="op-section ai-section">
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
  import { IconEdit, IconThunderbolt } from '@arco-design/web-vue/es/icon';
  import QRCode from 'qrcode';
  import type { PosterTemplate } from '@/api/share';
  import { generateAiCopy, AiPlatform } from '@/api/ai';

  type Box = { x: number; y: number; w: number; h: number };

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
    allowAdjust?: boolean;
    storageKey?: string;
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
    return list.find((t) => t.id === tplId.value) ?? list[0] ?? null;
  });

  const onTplChange = () => {
    const t = currentTpl.value;
    if (t) Object.assign(box, t.qr_box);
    redraw();
  };

  /** 统一取值：模板优先，否则用旧参数 */
  const bgUrl = computed(() => props.template?.bg_image || props.bgUrl || '');
  const qrBox = computed<Box>(() => props.template?.qr_box || props.qrBox || { x: 0.2, y: 0.3, w: 0.4, h: 0.3 });
  const imgBox = computed<Box | null>(() => (props.template ? props.template.img_box : (props.imgBox ?? null)));
  const fillMode = computed<'contain' | 'cover'>(() => props.template?.fill_mode || 'contain');

  const stageRef = ref<HTMLElement | null>(null);
  const canvasRef = ref<HTMLCanvasElement | null>(null);
  const channel = ref('');
  const editable = ref(false);
  const saving = ref(false);
  const formModel = reactive({});

  const box = reactive<Box>({ ...qrBox.value });
  const nat = reactive({ w: 800, h: 1100 });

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
    if (!props.aiProduct && !props.aiShopName) return;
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

  /* ---------------- 拖拽 ---------------- */
  /** 画布实际输出尺寸文案 */
  const stageSizeText = computed(() => `${nat.w} × ${nat.h}`);

  const handleStyle = computed(() => ({
    left: `${box.x * 100}%`,
    top: `${box.y * 100}%`,
    width: `${box.w * 100}%`,
    height: `${box.h * 100}%`,
  }));

  let dragMode: 'move' | 'resize' | null = null;
  let start = { x: 0, y: 0, bx: 0, by: 0, bw: 0, bh: 0 };

  const beginDrag = (e: PointerEvent, mode: 'move' | 'resize') => {
    if (!editable.value) return;
    dragMode = mode;
    start = { x: e.clientX, y: e.clientY, bx: box.x, by: box.y, bw: box.w, bh: box.h };
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onEnd);
  };

  const onDragStart = (e: PointerEvent) => beginDrag(e, 'move');
  const onResizeStart = (e: PointerEvent) => beginDrag(e, 'resize');

  const onMove = (e: PointerEvent) => {
    const stage = stageRef.value;
    if (!stage || !dragMode) return;
    const r = stage.getBoundingClientRect();
    const dx = (e.clientX - start.x) / r.width;
    const dy = (e.clientY - start.y) / r.height;
    if (dragMode === 'move') {
      box.x = clamp(start.bx + dx, 0, 1 - box.w);
      box.y = clamp(start.by + dy, 0, 1 - box.h);
    } else {
      const ratio = start.bh / start.bw;
      const w = clamp(start.bw + dx, 0.06, 1 - box.x);
      box.w = w;
      box.h = clamp(w * ratio, 0.06, 1 - box.y);
    }
  };

  const onEnd = () => {
    dragMode = null;
    window.removeEventListener('pointermove', onMove);
    window.removeEventListener('pointerup', onEnd);
    redraw();
  };

  const clamp = (v: number, min: number, max: number) => Math.min(max, Math.max(min, v));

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

  /* ---------------- 保存 ---------------- */
  const save = async () => {
    if (editable.value) {
      if (props.storageKey) {
        localStorage.setItem(props.storageKey, JSON.stringify({ ...box }));
      }
      editable.value = false;
      Message.success('二维码位置已保存');
      return;
    }
    const cv = canvasRef.value;
    if (!cv) return;
    saving.value = true;
    try {
      const a = document.createElement('a');
      a.download = `poster-${Date.now()}.png`;
      a.href = cv.toDataURL('image/png');
      a.click();
      Message.success('海报已下载');
    } finally {
      saving.value = false;
    }
  };

  const copyLink = async () => {
    if (await writeClipboard(link.value)) Message.success('链接已复制');
    else Message.warning('复制失败，请手动复制');
  };

  // 切模板 / 换底图 → 重置框位置并重绘
  watch(() => props.template, (t) => {
    if (t) {
      tplId.value = t.id;
      Object.assign(box, t.qr_box);
    }
    redraw();
  }, { deep: true });

  // 模板列表变化（如新建后刷新）时保持选中
  watch(() => props.templates, (list) => {
    if (!list?.length) return;
    if (!list.find((t) => t.id === tplId.value)) {
      tplId.value = list[0].id;
      Object.assign(box, list[0].qr_box);
      redraw();
    }
  }, { deep: true });
  watch(bgUrl, redraw);
  watch(() => props.productImg, () => redraw());
  watch(imgBox, () => redraw(), { deep: true });

  onBeforeUnmount(() => {
    // 卸载后作废所有进行中的绘制
    unmounted = true;
    drawToken++;
  });

  onMounted(async () => {
    // 有自定义模板时以模板为准；否则读本机保存的微调位置
    if (!props.template && props.storageKey) {
      try {
        const saved = localStorage.getItem(props.storageKey);
        if (saved) Object.assign(box, JSON.parse(saved));
      } catch {
        /* 忽略 */
      }
    }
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

  .qr-handle {
    position: absolute;
    display: flex;
    align-items: flex-start;
    justify-content: center;
    padding-top: 3px;
    background: rgba(var(--arcoblue-6), 0.1);
    border: 2px dashed rgb(var(--arcoblue-6));
    cursor: move;
  }

  .handle-tip {
    padding: 0 5px;
    color: #fff;
    font-size: 10px;
    line-height: 16px;
    background: rgb(var(--arcoblue-6));
    border-radius: 3px;
    white-space: nowrap;
  }

  .handle-resize {
    position: absolute;
    right: -6px;
    bottom: -6px;
    width: 12px;
    height: 12px;
    background: rgb(var(--arcoblue-6));
    border: 2px solid #fff;
    border-radius: 50%;
    cursor: nwse-resize;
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

  /* ---------- AI 推广文案 ---------- */
  .stage-actions {
    margin-top: 6px;
  }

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

  .edit-hint {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    color: rgb(var(--arcoblue-6));
    font-size: 12px;
    background: rgba(var(--arcoblue-6), 0.08);
    border-radius: 6px;
  }
</style>