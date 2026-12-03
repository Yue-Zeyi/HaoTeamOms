<template>
  <div class="tpl-editor">
    <!-- 左：底图 + 区域框选 -->
    <div class="canvas-area">
      <div v-if="!bgImage" class="empty-upload">
        <a-upload :custom-request="uploadBg as any" :show-file-list="false" accept="image/*">
          <template #upload-button>
            <div class="upload-trigger">
              <icon-plus :size="26" />
              <p>上传海报底图</p>
              <span>建议竖版 800×1100 以上，PNG/JPG</span>
            </div>
          </template>
        </a-upload>
      </div>

      <template v-else>
        <div ref="stageRef" class="stage">
          <img :src="bgImage" class="bg-img" alt="底图" />
          <!-- 产品主图区 -->
          <div
            v-if="type === 2"
            class="region img-region"
            :class="{ active: activeRegion === 'img' }"
            :style="regionStyle(imgBox)"
            @pointerdown="startDrag($event, 'img', 'move')"
          >
            <img
              v-if="previewImage"
              class="region-preview"
              :src="previewImage"
              :style="{ objectFit: fillMode === 'cover' ? 'cover' : 'contain' }"
              alt="产品主图预览"
            />
            <span class="region-label">产品主图</span>
            <span class="resize-dot" @pointerdown.stop="startDrag($event, 'img', 'resize')" />
          </div>
          <!-- 二维码区 -->
          <div
            class="region qr-region"
            :class="{ active: activeRegion === 'qr' }"
            :style="regionStyle(qrBox)"
            @pointerdown="startDrag($event, 'qr', 'move')"
          >
            <span class="region-label">二维码</span>
            <span class="resize-dot" @pointerdown.stop="startDrag($event, 'qr', 'resize')" />
          </div>
        </div>
        <div class="canvas-actions">
          <a-link @click="replaceBg">更换底图</a-link>
        </div>
      </template>
    </div>

    <!-- 右：表单 -->
    <div class="form-area">
      <a-form :model="formModel" layout="vertical">
        <a-form-item label="模板名称" required>
          <a-input v-model="name" placeholder="如 我的蓝底模板" :max-length="50" />
        </a-form-item>

        <a-form-item v-if="type === 2" label="产品主图填充方式">
          <div class="fill-mode-field">
            <a-radio-group v-model="fillMode" type="button" class="fill-mode-group">
              <a-radio value="contain">完整显示</a-radio>
              <a-radio value="cover">填满裁切</a-radio>
            </a-radio-group>
            <p class="hint">完整显示：等比缩放不裁切；填满裁切：铺满区域但可能裁掉边缘</p>
          </div>
        </a-form-item>

        <a-form-item label="区域位置（可直接在左侧拖动）">
          <div class="box-list">
            <div v-if="type === 2" class="box-section">
              <div class="box-section-title">
                <span class="dot dot-img" />
                产品主图区域
              </div>
              <div class="box-grid">
                <div v-for="(label, key) in BOX_LABELS" :key="key" class="box-row">
                  <span class="box-label">{{ label }}</span>
                  <a-input-number
                    v-model="imgEdit[key]"
                    :min="0"
                    :max="100"
                    :precision="1"
                    size="small"
                    @focus="activeRegion = 'img'"
                    @change="applyEdit('img')"
                  >
                    <template #suffix>%</template>
                  </a-input-number>
                </div>
              </div>
            </div>

            <div class="box-section" :class="{ 'box-section--divided': type === 2 }">
              <div class="box-section-title">
                <span class="dot dot-qr" />
                二维码区域
              </div>
              <div class="box-grid">
                <div v-for="(label, key) in BOX_LABELS" :key="key" class="box-row">
                  <span class="box-label">{{ label }}</span>
                  <a-input-number
                    v-model="qrEdit[key]"
                    :min="0"
                    :max="100"
                    :precision="1"
                    size="small"
                    @focus="activeRegion = 'qr'"
                    @change="applyEdit('qr')"
                  >
                    <template #suffix>%</template>
                  </a-input-number>
                </div>
              </div>
            </div>
          </div>
        </a-form-item>

        <a-divider style="margin: 8px 0 16px" />

        <a-space>
          <a-button type="primary" :loading="saving" @click="submit">保存模板</a-button>
          <a-button @click="emit('cancel')">取消</a-button>
        </a-space>
        <p class="hint" style="margin-top: 8px">
          拖动虚线框移动区域，拖右下角圆点缩放；保存后可在推广面板选择该模板
        </p>
      </a-form>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, reactive, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { IconPlus } from '@arco-design/web-vue/es/icon';

  type Box = { x: number; y: number; w: number; h: number };

  const props = defineProps<{
    /** 1=店铺海报 2=产品海报 */
    type: number;
    /** 编辑现有模板时传入 */
    template?: {
      id: number;
      name: string;
      bg_image: string;
      qr_box: Box;
      img_box: Box | null;
      fill_mode: 'contain' | 'cover';
    } | null;
    /** 新模板时可指定初始底图（如系统默认图） */
    initialBg?: string;
    /** 产品主图预览（仅产品海报，便于判断裁切效果） */
    previewImage?: string;
  }>();

  const emit = defineEmits<{
    (e: 'saved', id: number): void;
    (e: 'cancel'): void;
  }>();

  const BOX_LABELS: Record<string, string> = { x: '左边距', y: '上边距', w: '宽度', h: '高度' };

  const stageRef = ref<HTMLElement | null>(null);
  const name = ref(props.template?.name ?? '');
  const bgImage = ref(props.template?.bg_image ?? props.initialBg ?? '');
  const fillMode = ref<'contain' | 'cover'>(props.template?.fill_mode ?? 'contain');
  const saving = ref(false);
  const formModel = reactive({});

  /**
   * 初始区域：
   *   编辑现有模板 → 用它的坐标
   *   新建模板 → 用「系统默认」的坐标（跟随底图预留位置，不用手调）
   */
  const SYS_QR: Box = props.type === 1
    ? { x: 0.2458, y: 0.1429, w: 0.4925, h: 0.3544 }
    : { x: 0.011, y: 0.742, w: 0.354, h: 0.250 };

  const qrBox = reactive<Box>({ ...(props.template?.qr_box ?? SYS_QR) });
  const imgBox = reactive<Box>({
    ...(props.template?.img_box ?? { x: 0, y: 0, w: 1, h: 0.7273 }),
  });

  /** 百分比编辑（与左侧拖动双向联动） */
  const qrEdit = reactive<Record<string, number>>({
    x: Math.round(qrBox.x * 1000) / 10,
    y: Math.round(qrBox.y * 1000) / 10,
    w: Math.round(qrBox.w * 1000) / 10,
    h: Math.round(qrBox.h * 1000) / 10,
  });
  const imgEdit = reactive<Record<string, number>>({
    x: Math.round(imgBox.x * 1000) / 10,
    y: Math.round(imgBox.y * 1000) / 10,
    w: Math.round(imgBox.w * 1000) / 10,
    h: Math.round(imgBox.h * 1000) / 10,
  });

  const activeRegion = ref<'qr' | 'img' | null>(null);

  const regionStyle = (b: Box) => ({
    left: `${b.x * 100}%`,
    top: `${b.y * 100}%`,
    width: `${b.w * 100}%`,
    height: `${b.h * 100}%`,
  });

  /** 上传底图 */
  const uploadBg = async (opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    try {
      const fd = new FormData();
      fd.append('file', file);
      fd.append('scene', 'poster');
      const token = localStorage.getItem('token') ?? '';
      const resp = await fetch('/admin/upload/image', {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}` },
        body: fd,
      });
      const json = await resp.json();
      if (json.code !== 0) throw new Error(json.msg || '上传失败');
      bgImage.value = json.data.url;
      opt.onSuccess?.({});
      Message.success('底图已上传');
    } catch (e: any) {
      Message.error(e.message || '上传失败');
      opt.onError?.(e);
    }
    return { abort: () => undefined };
  };

  const replaceBg = () => {
    // 用一个隐藏的 file input 触发
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = 'image/*';
    inp.onchange = async () => {
      const f = inp.files?.[0];
      if (f) await uploadBg({ fileItem: { file: f }, onSuccess: () => {}, onError: () => {} });
    };
    inp.click();
  };

  /* ---------------- 拖拽框选 ---------------- */
  let drag: { region: 'qr' | 'img'; mode: 'move' | 'resize'; sx: number; sy: number; box: Box } | null = null;

  const target = (region: 'qr' | 'img') => (region === 'qr' ? qrBox : imgBox);

  const startDrag = (e: PointerEvent, region: 'qr' | 'img', mode: 'move' | 'resize') => {
    activeRegion.value = region;
    const b = target(region);
    drag = { region, mode, sx: e.clientX, sy: e.clientY, box: { ...b } };
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
  };

  const onMove = (e: PointerEvent) => {
    const stage = stageRef.value;
    if (!stage || !drag) return;
    const r = stage.getBoundingClientRect();
    const dx = (e.clientX - drag.sx) / r.width;
    const dy = (e.clientY - drag.sy) / r.height;
    const b = target(drag.region);

    if (drag.mode === 'move') {
      b.x = clamp(drag.box.x + dx, 0, 1 - b.w);
      b.y = clamp(drag.box.y + dy, 0, 1 - b.h);
    } else {
      // 等比缩放（宽高比保持）
      const ratio = drag.box.h / drag.box.w;
      const w = clamp(drag.box.w + dx, 0.05, 1 - b.x);
      b.w = w;
      b.h = clamp(w * ratio, 0.05, 1 - b.y);
    }
    syncEdit();
  };

  const onUp = () => {
    drag = null;
    window.removeEventListener('pointermove', onMove);
    window.removeEventListener('pointerup', onUp);
  };

  const clamp = (v: number, min: number, max: number) => Math.min(max, Math.max(min, v));

  const syncEdit = () => {
    const fill = (edit: Record<string, number>, box: Box) => {
      edit.x = Math.round(box.x * 1000) / 10;
      edit.y = Math.round(box.y * 1000) / 10;
      edit.w = Math.round(box.w * 1000) / 10;
      edit.h = Math.round(box.h * 1000) / 10;
    };
    fill(qrEdit, qrBox);
    fill(imgEdit, imgBox);
  };

  /** 数字输入 → 区域坐标（限制在底图范围内，最小 2%） */
  const applyEdit = (region: 'qr' | 'img') => {
    const edit = region === 'qr' ? qrEdit : imgEdit;
    const box = region === 'qr' ? qrBox : imgBox;
    const MIN = 0.02;
    const toRatio = (v: unknown, fallback: number) => {
      if (v === null || v === undefined || v === '') return fallback;
      const n = Number(v);
      return Number.isFinite(n) ? n / 100 : fallback;
    };

    box.x = clamp(toRatio(edit.x, box.x), 0, 1 - MIN);
    box.y = clamp(toRatio(edit.y, box.y), 0, 1 - MIN);
    box.w = clamp(toRatio(edit.w, box.w), MIN, 1 - box.x);
    box.h = clamp(toRatio(edit.h, box.h), MIN, 1 - box.y);
    syncEdit();
  };

  /** 保存前兜底校验 */
  const boxInBounds = (b: Box) =>
    b.w >= 0.02 &&
    b.h >= 0.02 &&
    b.x >= 0 &&
    b.y >= 0 &&
    b.x + b.w <= 1.001 &&
    b.y + b.h <= 1.001;

  /* ---------------- 保存 ---------------- */
  const submit = async () => {
    if (!name.value.trim()) {
      Message.warning('请填写模板名称');
      return;
    }
    if (!bgImage.value) {
      Message.warning('请先上传底图');
      return;
    }
    if (!boxInBounds(qrBox) || (props.type === 2 && !boxInBounds(imgBox))) {
      Message.warning('区域超出底图范围或尺寸过小，请调整后再保存');
      return;
    }
    saving.value = true;
    try {
      const body: Record<string, any> = {
        type: props.type,
        name: name.value.trim(),
        bg_image: bgImage.value,
        qr_box: { ...qrBox },
        fill_mode: fillMode.value,
      };
      if (props.type === 2) {
        body.img_box = { ...imgBox };
      }
      if (props.template?.id) body.id = props.template.id;

      const token = localStorage.getItem('token') ?? '';
      const resp = await fetch('/admin/poster_template/save', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify(body),
      });
      const json = await resp.json();
      if (json.code !== 0) throw new Error(json.msg || '保存失败');
      Message.success('模板已保存');
      emit('saved', json.data.id);
    } catch (e: any) {
      Message.error(e.message || '保存失败');
    } finally {
      saving.value = false;
    }
  };

  onMounted(() => {
    syncEdit();
  });
</script>

<style scoped lang="less">
  .tpl-editor {
    display: flex;
    gap: 20px;
    align-items: flex-start;
  }

  // ===== 画布区 =====
  .canvas-area {
    flex: 0 0 380px;
    width: 380px;
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .empty-upload {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 420px;
    background: var(--color-fill-1);
    border: 1px dashed var(--color-border-2);
    border-radius: 8px;
  }

  .upload-trigger {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    color: var(--color-text-3);
    cursor: pointer;

    p { margin: 0; color: var(--color-text-2); font-size: 14px; font-weight: 500; }
    span { font-size: 11.5px; }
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

  .bg-img {
    display: block;
    width: 100%;
    height: auto;
  }

  .region {
    position: absolute;
    display: flex;
    align-items: flex-start;
    justify-content: center;
    padding-top: 3px;
    border: 2px dashed;
    cursor: move;
  }

  .qr-region {
    background: rgba(22, 93, 255, 0.12);
    border-color: rgb(var(--arcoblue-6));
  }

  .img-region {
    background: rgba(0, 180, 42, 0.12);
    border-color: rgb(var(--green-6));
  }

  .region.active {
    box-shadow: 0 0 0 2px rgba(22, 93, 255, 0.25);
  }

  .img-region.active {
    box-shadow: 0 0 0 2px rgba(0, 180, 42, 0.25);
  }

  .region-label {
    position: relative;
    z-index: 1;
    padding: 0 5px;
    color: #fff;
    font-size: 10px;
    line-height: 16px;
    background: rgba(0, 0, 0, 0.55);
    border-radius: 3px;
    white-space: nowrap;
  }

  .region-preview {
    position: absolute;
    inset: 0;
    z-index: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
  }

  .resize-dot {
    position: absolute;
    right: -6px;
    bottom: -6px;
    width: 12px;
    height: 12px;
    background: #fff;
    border: 2px solid rgb(var(--arcoblue-6));
    border-radius: 50%;
    cursor: nwse-resize;
  }

  .img-region .resize-dot {
    border-color: rgb(var(--green-6));
  }

  .canvas-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 12px;
  }


  // ===== 表单区 =====
  .form-area {
    flex: 1;
    min-width: 260px;
  }

  .fill-mode-field {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 6px;
    width: 100%;

    .hint {
      margin-top: 0;
    }
  }

  .fill-mode-group {
    display: inline-flex;
    flex-wrap: nowrap;
    width: auto;
    max-width: 100%;

    :deep(.arco-radio-button) {
      flex: 0 0 auto;
      white-space: nowrap;
    }

    :deep(.arco-radio-button-content) {
      white-space: nowrap;
    }
  }

  .hint {
    margin: 6px 0 0;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 17px;
  }

  .box-list {
    display: block;
    width: 100%;
    min-width: 0;
  }

  .box-section {
    flex: 0 0 100%;
    width: 100%;
  }

  .box-section + .box-section {
    margin-top: 12px;
  }

  .box-section--divided {
    padding-top: 12px;
    border-top: 1px dashed var(--color-border-1);
  }

  .box-section-title {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
    color: var(--color-text-2);
    font-size: 12.5px;
    font-weight: 500;
  }

  .dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
  }

  .dot-img {
    background: rgb(var(--green-6));
  }

  .dot-qr {
    background: rgb(var(--arcoblue-6));
  }

  .box-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }

  .box-row {
    display: flex;
    align-items: center;
    gap: 6px;

    :deep(.arco-input-number) {
      flex: 1;
      min-width: 0;
    }
  }

  .box-label {
    flex: 0 0 48px;
    color: var(--color-text-3);
    font-size: 12px;
  }
</style>
