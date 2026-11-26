<template>
  <!-- 已上传：预览图直接替换整个材料模块，点击可放大 -->
  <div v-if="previewUrl" class="mat-uploaded-card">
    <button
      type="button"
      class="mat-preview"
      :aria-label="`查看已上传的${label}`"
      @click="openPreview"
    >
      <img :src="previewUrl" :alt="label" />
      <span class="mat-preview-tag">已上传</span>
      <span class="mat-preview-zoom">
        <van-icon name="search" size="12" />
      </span>
    </button>
    <div class="mat-preview-bar">
      <span class="mat-preview-label">{{ label }}</span>
      <div class="mat-preview-ops">
        <button type="button" class="mat-link" @click="pick">重新上传</button>
        <button v-if="clearable" type="button" class="mat-link muted" @click="clear">删除</button>
      </div>
    </div>
  </div>

  <!-- 未上传：示例图 + 说明 + 上传按钮 -->
  <div v-else class="mat-row">
    <button
      type="button"
      class="mat-demo"
      :disabled="!demo"
      :aria-label="`查看${label}示例图`"
      @click="openPreview"
    >
      <img v-if="demo" :src="demo" :alt="label" />
      <div v-else class="demo-empty">
        <van-icon name="photo-o" size="24" />
      </div>
      <span v-if="demo" class="demo-tag">示例</span>
      <span v-if="demo" class="demo-zoom">
        <van-icon name="search" size="10" />
      </span>
    </button>

    <div class="mat-body">
      <div class="mat-head">
        <span class="mat-title">{{ label }}</span>
      </div>
      <p v-if="hint" class="mat-hint">{{ hint }}</p>

      <button type="button" class="mat-btn" :disabled="uploading" @click="pick">
        <van-icon :name="uploading ? 'replay' : 'photograph'" size="14" />
        {{ uploading ? '上传中…' : buttonLabel }}
      </button>
    </div>
  </div>

  <van-uploader
    ref="uploaderRef"
    :after-read="afterRead"
    :max-count="1"
    class="hidden-uploader"
    :preview-image="false"
  />
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { showImagePreview, showToast } from 'vant';
  import { uploadImage } from '../../api';

  const props = withDefaults(
    defineProps<{
      label: string;
      modelValue: string;
      demo?: string;
      hint?: string;
      btnText?: string;
      upload?: (file: File) => Promise<{ data: { token: string; preview: string } }>;
      clearable?: boolean;
    }>(),
    {
      demo: '',
      hint: '',
      btnText: '',
      clearable: true,
    },
  );

  const emit = defineEmits<{ (e: 'update:modelValue', v: string): void }>();

  const uploaderRef = ref<any>(null);
  const previewUrl = ref('');
  const uploading = ref(false);

  /** 按钮文案：材料名已在右侧标题展示，按钮只写动作，窄屏也不会挤爆 */
  const buttonLabel = computed(() => props.btnText || '上传');

  const pick = () => {
    if (uploading.value) return;
    const input = uploaderRef.value?.$el?.querySelector('input[type=file]') as HTMLInputElement | null;
    input?.click();
  };

  /** 示例图 / 已上传图都可点击放大，避免用户看不清拍摄要求 */
  const openPreview = () => {
    const src = previewUrl.value || props.demo;
    if (!src) return;
    showImagePreview({ images: [src], closeable: true });
  };

  const afterRead = async (item: any) => {
    uploading.value = true;
    try {
      const res = await (props.upload ? props.upload(item.file) : uploadImage(item.file));
      previewUrl.value = res.data.preview;
      emit('update:modelValue', res.data.token);
    } catch (e: any) {
      showToast(e.message || '上传失败');
      previewUrl.value = '';
      emit('update:modelValue', '');
    } finally {
      uploading.value = false;
    }
  };

  const clear = () => {
    previewUrl.value = '';
    emit('update:modelValue', '');
  };

  watch(
    () => props.modelValue,
    (v) => {
      if (!v) previewUrl.value = '';
    },
  );
</script>

<style scoped>
  /* ==================== 未上传：示例 + 说明 ==================== */
  .mat-row {
    display: grid;
    grid-template-columns: 116px minmax(0, 1fr);
    gap: 12px;
    margin-bottom: 10px;
    padding: 10px;
    border: 1px solid #eef0f4;
    border-radius: 12px;
    background: #fafbfc;
  }

  .mat-demo {
    position: relative;
    width: 116px;
    height: 88px;
    padding: 0;
    overflow: hidden;
    border: 1px solid #eef0f4;
    border-radius: 9px;
    background: #fff;
    cursor: zoom-in;
  }

  .mat-demo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  .demo-tag {
    position: absolute;
    top: 0;
    left: 0;
    z-index: 1;
    padding: 1px 6px;
    border-radius: 9px 0 9px 0;
    background: rgba(27, 36, 54, 0.58);
    color: #fff;
    font-size: 9px;
    line-height: 15px;
  }

  .demo-zoom,
  .mat-preview-zoom {
    position: absolute;
    right: 4px;
    bottom: 4px;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 18px;
    border-radius: 50%;
    background: rgba(17, 24, 39, 0.55);
    color: #fff;
  }

  .demo-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    color: var(--faint);
  }

  .mat-body {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    min-width: 0;
    height: 100%;
    padding: 1px 0;
  }

  .mat-head {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  .mat-title {
    overflow: hidden;
    color: var(--ink);
    font-size: 13px;
    font-weight: 600;
    line-height: 19px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .mat-hint {
    display: -webkit-box;
    margin: 3px 0 0;
    overflow: hidden;
    color: var(--muted);
    font-size: 10.5px;
    line-height: 15px;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 3;
  }

  .mat-btn {
    display: inline-flex;
    align-self: flex-end;
    align-items: center;
    gap: 4px;
    height: 26px;
    margin-top: auto;
    padding: 0 10px;
    border: 1px solid rgba(232, 84, 42, 0.32);
    border-radius: 13px;
    background: #fff;
    color: var(--brand);
    font-size: 11px;
    font-weight: 500;
    white-space: nowrap;
  }

  .mat-btn:disabled {
    opacity: 0.6;
  }

  /* 窄屏给文字多留一点宽度（示例图仍比旧版 92px 大） */
  @media (max-width: 340px) {
    .mat-row {
      grid-template-columns: 104px minmax(0, 1fr);
      gap: 10px;
    }

    .mat-demo {
      width: 104px;
      height: 80px;
    }
  }

  /* ==================== 已上传：整块替换为预览 ==================== */
  .mat-uploaded-card {
    margin-bottom: 10px;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: var(--surface);
  }

  .mat-preview {
    position: relative;
    display: block;
    width: 100%;
    height: 190px;
    padding: 0;
    border: 0;
    background: #f3f5f9;
    cursor: zoom-in;
  }

  .mat-preview img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  .mat-preview-tag {
    position: absolute;
    top: 8px;
    left: 8px;
    padding: 2px 8px;
    border-radius: 4px;
    background: rgba(16, 168, 106, 0.94);
    color: #fff;
    font-size: 10px;
    font-weight: 500;
    line-height: 16px;
  }

  .mat-preview-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 10px;
    border-top: 1px solid var(--line);
  }

  .mat-preview-label {
    overflow: hidden;
    color: var(--ink);
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .mat-preview-ops {
    display: flex;
    flex: 0 0 auto;
    gap: 12px;
  }

  .mat-link {
    padding: 0;
    border: 0;
    background: none;
    color: var(--blue);
    font-size: 11.5px;
    line-height: 18px;
  }

  .mat-link.muted {
    color: var(--muted);
  }

  .hidden-uploader {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    opacity: 0;
    pointer-events: none;
  }

  /* 宽屏：改成两列卡片（图在上、说明与上传在下），行布局不再拉出大片空白 */
  @media (min-width: 520px) {
    .mat-row {
      display: flex;
      flex-direction: column;
      margin-bottom: 0;
    }

    .mat-demo {
      width: 100%;
      height: 150px;
    }

    .mat-body {
      width: 100%;
      height: auto;
      padding: 8px 0 0;
    }

    .mat-btn {
      margin-top: 8px;
      align-self: flex-start;
    }

    .mat-uploaded-card {
      grid-column: 1 / -1;
      margin-bottom: 0;
    }
  }
</style>
