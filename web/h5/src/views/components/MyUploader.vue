<template>
  <div class="my-uploader">
    <van-uploader
      :after-read="afterRead"
      :max-count="1"
      v-model="fileList"
      :deletable="true"
      :preview-image="false"
    >
      <div class="upload-box" :class="{ filled: !!previewUrl }">
        <img v-if="previewUrl" :src="previewUrl" class="upload-preview" :alt="label" />
        <template v-else>
          <van-icon name="photograph" size="22" />
          <span class="upload-hint">点击上传</span>
        </template>
        <div v-if="uploading" class="upload-mask">
          <van-loading size="18" color="#fff" />
        </div>
      </div>
    </van-uploader>
    <div class="upload-caption" :class="{ done: !!previewUrl }">
      <van-icon v-if="previewUrl" name="passed" size="11" />
      {{ label }}
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { ref, watch } from 'vue';
  import { showToast } from 'vant';
  import { uploadImage } from '../../api';

  const props = defineProps<{ label: string; modelValue: string }>();
  const emit = defineEmits<{ (e: 'update:modelValue', v: string): void }>();

  const fileList = ref<any[]>([]);
  const previewUrl = ref('');
  const uploading = ref(false);

  const afterRead = async (item: any) => {
    uploading.value = true;
    try {
      const res = await uploadImage(item.file);
      previewUrl.value = res.data.preview;
      emit('update:modelValue', res.data.token);
    } catch (e: any) {
      showToast(e.message || '上传失败');
      fileList.value = [];
      previewUrl.value = '';
      emit('update:modelValue', '');
    } finally {
      uploading.value = false;
    }
  };

  watch(
    () => fileList.value.length,
    (n) => {
      if (n === 0) {
        previewUrl.value = '';
        emit('update:modelValue', '');
      }
    },
  );

  watch(
    () => props.modelValue,
    (v) => {
      if (!v && fileList.value.length) fileList.value = [];
    },
  );
</script>

<style scoped>
.my-uploader { display: inline-flex; flex-direction: column; align-items: center; }
.upload-box {
  position: relative;
  width: 92px;
  height: 92px;
  border: 1px dashed #dcdee0;
  border-radius: 10px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  color: #969799;
  background: #fafbfc;
}
.upload-box.filled { border-style: solid; border-color: #e8542a; }
.upload-preview { width: 100%; height: 100%; object-fit: cover; display: block; }
.upload-hint { font-size: 10.5px; }
.upload-mask {
  position: absolute; inset: 0;
  display: flex; align-items: center; justify-content: center;
  background: rgba(0, 0, 0, 0.4);
}
.upload-caption {
  display: inline-flex; align-items: center; gap: 3px;
  margin-top: 5px;
  font-size: 11px; color: #646566;
}
.upload-caption.done { color: #12b76a; }

/* van-uploader 默认 inline-block 且带 4px 负边距，这里收敛为块级，保证自定义触发区尺寸稳定 */
:deep(.van-uploader__wrapper),
:deep(.van-uploader__input-wrapper) {
  display: block;
  width: 100%;
  height: 100%;
  margin: 0;
  padding: 0;
}
</style>
