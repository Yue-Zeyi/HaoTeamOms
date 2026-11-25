<template>
  <div class="mat-row">
    <!-- 左：示例图（无示例图时显示占位） -->
    <div class="mat-demo">
      <span v-if="demo" class="demo-tag">示例</span>
      <img v-if="demo" :src="demo" :alt="label" />
      <div v-else class="demo-empty">
        <van-icon name="photo-o" size="26" />
      </div>
    </div>

    <!-- 右：说明 + 上传按钮 / 已上传预览 -->
    <div class="mat-body">
      <div class="mat-title">{{ label }}</div>
      <div v-if="hint" class="mat-hint">{{ hint }}</div>

      <!-- 已上传：显示预览 + 重传/删除 -->
      <div v-if="previewUrl" class="mat-uploaded">
        <img :src="previewUrl" alt="" class="uploaded-thumb" />
        <div class="uploaded-ops">
          <van-button size="mini" plain round type="primary" @click="pick">重新上传</van-button>
          <van-button v-if="clearable !== false" size="mini" plain round @click="clear">删除</van-button>
        </div>
      </div>

      <!-- 未上传：上传按钮 -->
      <van-button
        v-else
        class="mat-btn"
        size="small"
        round
        plain
        type="primary"
        :loading="uploading"
        @click="pick"
      >
        {{ btnText }}
      </van-button>
    </div>
  </div>

  <!-- 隐藏的原生选择器，点击按钮时触发 -->
  <van-uploader
    ref="uploaderRef"
    :after-read="afterRead"
    :max-count="1"
    class="hidden-uploader"
    :preview-image="false"
  />
</template>

<script lang="ts" setup>
  import { ref, watch } from 'vue';
  import { showToast } from 'vant';
  import { uploadImage } from '../../api';

  /**
   * 材料上传行（参考同业 C 端下单页做法）
   *
   * 布局：左示例图 / 右说明 + 上传按钮，垂直堆叠多项。
   * 比九宫格更能说明「该拍成什么样」，降低退单率。
   *
   * 示例图来源优先级：产品配置的 demo → 系统默认示例图（demo 为空则显示占位图标）
   */
  const props = defineProps<{
    label: string;
    modelValue: string;
    /** 示例图 URL（产品级配置） */
    demo?: string;
    /** 说明文字 */
    hint?: string;
    /** 按钮文案，默认「上传{label}」 */
    btnText?: string;
    /** 自定义上传函数（客户订单链接用它带 token 校验）；默认下单页的 /h5/upload/image */
    upload?: (file: File) => Promise<{ data: { token: string; preview: string } }>;
    /** 是否允许清空已选（订单链接页对已有照片不显示删除，避免误解为删除服务器照片） */
    clearable?: boolean;
  }>();
  const emit = defineEmits<{ (e: 'update:modelValue', v: string): void }>();

  const uploaderRef = ref<any>(null);
  const previewUrl = ref('');
  const uploading = ref(false);

  /** 触发原生选择器 */
  const pick = () => {
    const input = uploaderRef.value?.$el?.querySelector('input[type=file]') as HTMLInputElement | null;
    input?.click();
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
  .mat-row {
    display: flex;
    gap: 12px;
    padding: 14px 0;
    border-bottom: 1px solid #f2f3f5;
  }

  .mat-row:last-child {
    border-bottom: none;
  }

  /* 左：示例图 */
  .mat-demo {
    position: relative;
    flex: 0 0 104px;
    width: 104px;
    height: 88px;
    overflow: hidden;
    background: #f7f8fa;
    border-radius: 8px;
  }

  .mat-demo img {
    display: block;
    width: 100%;
    height: 100%;
    /* 示例图要看全（证件四角、半身照构图），contain 不裁切；
       图片自带白底，用白底容器避免出现灰边 */
    object-fit: contain;
    background: #fff;
  }

  .demo-tag {
    position: absolute;
    top: 0;
    left: 0;
    z-index: 1;
    padding: 1px 6px;
    color: #fff;
    font-size: 10px;
    line-height: 15px;
    background: rgba(29, 43, 74, 0.62);
    border-radius: 8px 0 8px 0;
  }

  .demo-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    color: #c8c9cc;
  }

  /* 右：说明 + 操作 */
  .mat-body {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: flex-start;
    min-width: 0;
    gap: 4px;
  }

  .mat-title {
    color: #1d2b4a;
    font-weight: 600;
    font-size: 13.5px;
    line-height: 19px;
  }

  .mat-hint {
    color: #969799;
    font-size: 11.5px;
    line-height: 17px;
  }

  .mat-btn {
    height: 30px;
    padding: 0 16px;
    margin-top: 4px;
    font-size: 12.5px;
  }

  .mat-uploaded {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-top: 4px;
  }

  .uploaded-thumb {
    width: 56px;
    height: 56px;
    object-fit: cover;
    border-radius: 6px;
  }

  .uploaded-ops {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .hidden-uploader {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    opacity: 0;
    pointer-events: none;
  }
</style>
