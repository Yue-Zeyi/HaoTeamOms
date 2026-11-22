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
          <img :src="bgImage" class="bg-img" alt="底图" @load="onBgLoad" />
          <!-- 产品主图区 -->
          <div
            v-if="type === 2"
            class="region img-region"
            :class="{ active: activeRegion === 'img' }"
            :style="regionStyle(imgBox)"
            @pointerdown="startDrag($event, 'img', 'move')"
          >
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
          <span class="size-text">{{ bgWidth }} × {{ bgHeight }}</span>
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
          <a-radio-group v-model="fillMode" type="button">
            <a-radio value="contain">完整显示</a-radio>
            <a-radio value="cover">填满裁切</a-radio>
          </a-radio-group>
          <p class="hint">完整显示：等比缩放不裁切；填满裁切：铺满区域但可能裁掉边缘</p>
        </a-form-item>

        <a-form-item label="区域位置（可直接在左侧拖动）">
          <div class="box-grid">
            <div v-for="(label, key) in BOX_LABELS" :key="key" class="box-row">
              <span class="box-label">{{ label }}</span>
              <a-input-number v-model="qrEdit[key]" :min="0" :max="100" :precision="1" size="small">
                <template #suffix>%</template>
              </a-input-number>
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
  import { computed, onMounted, reactive, ref } from 'vue';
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
      bg_width: number | null;
      bg_height: number | null;
      qr_box: Box;
      img_box: Box | null;
      fill_mode: 'contain' | 'cover';
    } | null;
    /** 新模板时可指定初始底图（如系统默认图） */
    initialBg?: string;
  }>();

  const emit = defineEmits<{
    (e: 'saved', id: number): void;
    (e: 'cancel'): void;
  }>();

  const BOX_LABELS: Record<string, string> = { x: '左边距', y: '上边距', w: '宽度', h: '高度' };

  const stageRef = ref<HTMLElement | null>(null);
  const name = ref(props.template?.name ?? '');
  const bgImage = ref(props.template?.bg_image ?? props.initialBg ?? '');
  const bgWidth = ref(props.template?.bg_width ?? 0);
  const bgHeight = ref(props.template?.bg_height ?? 0);
  const fillMode = ref<'contain' | 'cover'>(props.template?.fill_mode ?? 'contain');
  const saving = ref(false);
  const formModel = reactive({});

  /**
   * 初始区域：
   *   编辑现有模板 → 用它的坐标
   *   新建模板 → 用「系统默认」的坐标（跟随底图预留位置，不用手调）
   */
  const SYS_QR: Box = props.type === 1
    ? { x: 0.241, y: 0.343, w: 0.515, h: 0.362 }
    : { x: 0.011, y: 0.742, w: 0.354, h: 0.250 };

  const qrBox = reactive<Box>({ ...(props.template?.qr_box ?? SYS_QR) });
  const imgBox = reactive<Box>({
    ...(props.template?.img_box ?? { x: 0.05, y: 0.03, w: 0.9, h: 0.66 }),
  });

  /** 百分比编辑（与右侧数字输入联动） */
  const qrEdit = reactive<Record<string, number>>({
    x: Math.round(qrBox.x * 1000) / 10,
    y: Math.round(qrBox.y * 1000) / 10,
    w: Math.round(qrBox.w * 1000) / 10,
    h: Math.round(qrBox.h * 1000) / 10,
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

  const onBgLoad = (e: Event) => {
    const img = e.target as HTMLImageElement;
    bgWidth.value = img.naturalWidth;
    bgHeight.value = img.naturalHeight;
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
    qrEdit.x = Math.round(qrBox.x * 1000) / 10;
    qrEdit.y = Math.round(qrBox.y * 1000) / 10;
    qrEdit.w = Math.round(qrBox.w * 1000) / 10;
    qrEdit.h = Math.round(qrBox.h * 1000) / 10;
  };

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
    saving.value = true;
    try {
      const body: Record<string, any> = {
        type: props.type,
        name: name.value.trim(),
        bg_image: bgImage.value,
        bg_width: bgWidth.value || undefined,
        bg_height: bgHeight.value || undefined,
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

  .region-label {
    padding: 0 5px;
    color: #fff;
    font-size: 10px;
    line-height: 16px;
    background: rgba(0, 0, 0, 0.55);
    border-radius: 3px;
    white-space: nowrap;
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

  .size-text {
    color: var(--color-text-3);
    font-family: Menlo, Consolas, monospace;
  }

  // ===== 表单区 =====
  .form-area {
    flex: 1;
    min-width: 260px;
  }

  .hint {
    margin: 6px 0 0;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 17px;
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
  }

  .box-label {
    flex: 0 0 48px;
    color: var(--color-text-3);
    font-size: 12px;
  }
</style>
