<template>
  <div class="poster">
    <!-- 画布预览区 -->
    <div ref="stageRef" class="stage" :class="{ 'is-editing': editable }">
      <canvas ref="canvasRef" class="canvas" :class="{ 'is-hidden': !!previewUrl }" />
      <!-- 合成后输出成图片，手机端才能长按保存到相册 -->
      <img v-if="previewUrl" :src="previewUrl" class="poster-img" alt="分享海报" />
      <!-- 可拖拽的二维码占位（仅编辑模式显示） -->
      <div
        v-if="editable"
        class="qr-handle"
        :style="handleStyle"
        @pointerdown="onDragStart"
      >
        <span class="handle-tip">拖动调整二维码</span>
        <span class="handle-resize" @pointerdown.stop="onResizeStart" />
      </div>
    </div>
    <p class="save-tip">长按海报图片保存到相册；电脑端可点下方「保存海报」下载</p>

    <!-- 操作区 -->
    <div class="ops">
      <div v-if="showChannel" class="op-row">
        <label class="op-label">销售渠道</label>
        <select v-model="channel" class="op-select" @change="redraw">
          <option value="">默认（不带渠道）</option>
          <option v-for="c in channels" :key="c.code" :value="c.code">{{ c.name }}</option>
        </select>
      </div>

      <div class="op-row">
        <label class="op-label">推广链接</label>
        <input :value="link" class="op-input" readonly @click="copyLink" />
      </div>

      <div class="op-actions">
        <button class="btn-primary" :disabled="saving" @click="save">
          {{ editable ? '保存位置' : '保存海报' }}
        </button>
        <button v-if="allowAdjust" class="btn-ghost" @click="toggleEdit">
          {{ editable ? '退出调整' : '调整位置' }}
        </button>
        <button class="btn-ghost" @click="copyLink">复制链接</button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
  import { showToast } from 'vant';
  import QRCode from 'qrcode';
  import { writeClipboard } from '../../utils/clipboard';

  type Box = { x: number; y: number; w: number; h: number };

  const props = defineProps<{
    /** 底图 URL */
    bgUrl: string;
    /** 二维码位置（0-1 比例） */
    qrBox: Box;
    /** 产品主图位置（仅产品海报） */
    imgBox?: Box | null;
    /** 产品主图 URL（仅产品海报） */
    productImg?: string;
    /** 落地链接（不含渠道参数，渠道由组件自己拼） */
    baseLink: string;
    /** 可选销售渠道 */
    channels?: Array<{ id: number; code: string; name: string }>;
    /** 是否显示渠道选择（C 端传 false：直接沿用当前店铺路径，渠道已在 /c/ 段） */
    showChannel?: boolean;
    /** 是否允许拖拽调整位置 */
    allowAdjust?: boolean;
    /** 存储键（保存调整后的位置用；不传则不保存） */
    storageKey?: string;
  }>();

  const stageRef = ref<HTMLElement | null>(null);
  const canvasRef = ref<HTMLCanvasElement | null>(null);
  const previewUrl = ref('');
  const channel = ref('');
  const editable = ref(false);
  const saving = ref(false);

  /** 当前二维码位置（可拖拽修改） */
  const box = reactive<Box>({ ...props.qrBox });

  /** 图片自然尺寸 */
  const nat = reactive({ w: 800, h: 1100 });

  const link = computed(() => {
    const sep = props.baseLink.includes('?') ? '&' : '?';
    return channel.value ? `${props.baseLink}${sep}c=${encodeURIComponent(channel.value)}` : props.baseLink;
  });

  /* ---------------- 拖拽调整 ---------------- */
  const handleStyle = computed(() => ({
    left: `${box.x * 100}%`,
    top: `${box.y * 100}%`,
    width: `${box.w * 100}%`,
    height: `${box.h * 100}%`,
  }));

  let dragMode: 'move' | 'resize' | null = null;
  let dragStart = { x: 0, y: 0, bx: 0, by: 0, bw: 0, bh: 0 };

  const onDragStart = (e: PointerEvent) => {
    if (!editable.value) return;
    dragMode = 'move';
    dragStart = { x: e.clientX, y: e.clientY, bx: box.x, by: box.y, bw: box.w, bh: box.h };
    (e.target as HTMLElement).setPointerCapture(e.pointerId);
    window.addEventListener('pointermove', onDragMove);
    window.addEventListener('pointerup', onDragEnd);
  };

  const onResizeStart = (e: PointerEvent) => {
    if (!editable.value) return;
    dragMode = 'resize';
    dragStart = { x: e.clientX, y: e.clientY, bx: box.x, by: box.y, bw: box.w, bh: box.h };
    (e.target as HTMLElement).setPointerCapture(e.pointerId);
    window.addEventListener('pointermove', onDragMove);
    window.addEventListener('pointerup', onDragEnd);
  };

  const onDragMove = (e: PointerEvent) => {
    const stage = stageRef.value;
    if (!stage || !dragMode) return;
    const rect = stage.getBoundingClientRect();
    const dx = (e.clientX - dragStart.x) / rect.width;
    const dy = (e.clientY - dragStart.y) / rect.height;

    if (dragMode === 'move') {
      box.x = clamp(dragStart.bx + dx, 0, 1 - box.w);
      box.y = clamp(dragStart.by + dy, 0, 1 - box.h);
    } else {
      // 等比缩放：宽高保持原始比例（避免二维码被拉成椭圆）
      const keepRatio = dragStart.bh / dragStart.bw;
      const nextW = clamp(dragStart.bw + dx, 0.06, 1 - box.x);
      box.w = nextW;
      box.h = clamp(nextW * keepRatio, 0.06, 1 - box.y);
    }
  };

  const onDragEnd = () => {
    dragMode = null;
    window.removeEventListener('pointermove', onDragMove);
    window.removeEventListener('pointerup', onDragEnd);
    redraw();
  };

  const clamp = (v: number, min: number, max: number) => Math.min(max, Math.max(min, v));

  const toggleEdit = () => {
    if (!props.allowAdjust) {
      showToast('当前海报不支持调整位置');
      return;
    }
    editable.value = !editable.value;
  };

  /* ---------------- Canvas 合成 ---------------- */
  const loadImage = (src: string): Promise<HTMLImageElement> =>
    new Promise((resolve, reject) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('图片加载失败'));
      img.src = src;
    });

  const redraw = async () => {
    const cv = canvasRef.value;
    if (!cv) return;
    previewUrl.value = '';
    try {
      const bg = await loadImage(props.bgUrl);
      nat.w = bg.naturalWidth;
      nat.h = bg.naturalHeight;

      cv.width = nat.w;
      cv.height = nat.h;
      const ctx = cv.getContext('2d');
      if (!ctx) return;

      ctx.clearRect(0, 0, nat.w, nat.h);
      ctx.drawImage(bg, 0, 0, nat.w, nat.h);

      // 产品主图（产品海报）
      if (props.imgBox && props.productImg) {
        try {
          const pi = await loadImage(props.productImg);
          const ib = props.imgBox;
          const bw = ib.w * nat.w;
          const bh = ib.h * nat.h;
          const bx = ib.x * nat.w;
          const by = ib.y * nat.h;
          // 等比 contain 居中
          const scale = Math.min(bw / pi.naturalWidth, bh / pi.naturalHeight);
          const dw = pi.naturalWidth * scale;
          const dh = pi.naturalHeight * scale;
          ctx.drawImage(pi, bx + (bw - dw) / 2, by + (bh - dh) / 2, dw, dh);
        } catch {
          /* 主图失败不影响二维码 */
        }
      }

      // 二维码：严格按配置区域填满（与后台模板预览一致，不再额外缩放）
      const qrSize = Math.round(Math.min(box.w * nat.w, box.h * nat.h));
      const qrCanvas = document.createElement('canvas');
      await QRCode.toCanvas(qrCanvas, link.value, {
        width: 640, margin: 1,
        color: { dark: '#000000', light: '#ffffff' },
      });
      const qx = box.x * nat.w + (box.w * nat.w - qrSize) / 2;
      const qy = box.y * nat.h + (box.h * nat.h - qrSize) / 2;
      ctx.drawImage(qrCanvas, qx, qy, qrSize, qrSize);
      // 输出图片用于长按保存；canvas 本身在手机上无法长按保存
      try {
        previewUrl.value = cv.toDataURL('image/png');
      } catch {
        // 图片跨域且 CDN 未配置 CORS 时无法导出，保留 canvas 预览
        previewUrl.value = '';
      }
    } catch (e: any) {
      showToast(e.message || '海报生成失败');
    }
  };

  /* ---------------- 保存 / 复制 ---------------- */
  const save = async () => {
    if (editable.value) {
      // 保存位置到本地（运营自己电脑记住，便于下次微调）
      if (props.storageKey) {
        localStorage.setItem(props.storageKey, JSON.stringify({ ...box }));
      }
      editable.value = false;
      showToast('位置已保存');
      return;
    }
    const cv = canvasRef.value;
    if (!cv) return;
    // 手机端 download 属性支持不完整，直接引导长按保存
    if (/Android|iPhone|iPad|iPod|Mobile|MicroMessenger/i.test(navigator.userAgent)) {
      showToast('请长按图片保存');
      return;
    }
    saving.value = true;
    try {
      const a = document.createElement('a');
      a.download = `poster-${Date.now()}.png`;
      a.href = previewUrl.value || cv.toDataURL('image/png');
      a.click();
      showToast('海报已生成；如未自动保存，请长按图片保存');
    } finally {
      saving.value = false;
    }
  };

  const copyLink = async () => {
    const ok = await writeClipboard(link.value);
    showToast(ok ? '链接已复制' : '复制失败，请长按选择');
  };

  watch(() => props.bgUrl, redraw);
  watch(() => props.productImg, redraw);

  onMounted(async () => {
    // 读本地保存的位置
    if (props.storageKey) {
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

<style scoped>
.poster { display: flex; flex-direction: column; gap: 12px; }

.stage {
  position: relative;
  width: 100%;
  border-radius: 10px;
  overflow: hidden;
  background: #f2f3f5;
  touch-action: auto;
}

/* 只有进入拖拽调整时才拦截手势，平时保留长按图片的保存菜单 */
.stage.is-editing {
  touch-action: none;
}

.canvas { display: block; width: 100%; height: auto; }
.canvas.is-hidden { display: none; }

.poster-img {
  display: block;
  width: 100%;
  height: auto;
  -webkit-touch-callout: default;
  user-select: auto;
}

.save-tip {
  margin: -2px 0 0;
  color: #969799;
  font-size: 11px;
  line-height: 16px;
  text-align: center;
}

.qr-handle {
  position: absolute;
  border: 2px dashed #e8542a;
  background: rgba(232, 84, 42, 0.08);
  cursor: move;
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding-top: 4px;
}

.handle-tip {
  padding: 1px 6px;
  font-size: 10px;
  color: #fff;
  background: #e8542a;
  border-radius: 3px;
  white-space: nowrap;
}

.handle-resize {
  position: absolute;
  right: -6px;
  bottom: -6px;
  width: 14px;
  height: 14px;
  background: #e8542a;
  border: 2px solid #fff;
  border-radius: 50%;
  cursor: nwse-resize;
}

.ops { display: flex; flex-direction: column; gap: 10px; }

.op-row { display: flex; align-items: center; gap: 8px; }
.op-label { flex: 0 0 64px; font-size: 12px; color: #646566; }

.op-select,
.op-input {
  flex: 1;
  min-width: 0;
  height: 34px;
  padding: 0 10px;
  font-size: 12px;
  color: #1a1a1a;
  background: #f7f8fa;
  border: 0;
  border-radius: 8px;
  font-family: inherit;
}

.op-input { cursor: pointer; }

.op-actions { display: flex; gap: 8px; }

.btn-primary,
.btn-ghost {
  flex: 1;
  height: 38px;
  border: 0;
  border-radius: 19px;
  font-size: 13px;
  font-weight: 500;
}

.btn-primary {
  color: #fff;
  background: linear-gradient(135deg, #e8542a, #f07a3c);
}
.btn-primary:disabled { opacity: 0.6; }

.btn-ghost {
  color: #646566;
  background: #f2f3f5;
}
</style>
