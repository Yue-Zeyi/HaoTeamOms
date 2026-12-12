<template>
  <div class="rich-editor">
    <Toolbar
      class="editor-toolbar"
      :editor="editorRef"
      :default-config="toolbarConfig"
      mode="default"
    />
    <Editor
      v-model="valueHtml"
      class="editor-body"
      :default-config="editorConfig"
      mode="default"
      @on-created="handleCreated"
    />
  </div>
</template>

<script lang="ts" setup>
  import { onBeforeUnmount, ref, shallowRef, watch } from 'vue';
  import '@wangeditor/editor/dist/css/style.css';
  import { Editor, Toolbar } from '@wangeditor/editor-for-vue';
  import { getToken } from '@/utils/auth';

  type IEditor = import('@wangeditor/editor').IDomEditor;

  const props = defineProps<{
    modelValue: string;
    height?: number;
  }>();

  const emit = defineEmits<{ (e: 'update:modelValue', v: string): void }>();

  const editorRef = shallowRef<IEditor>();
  const valueHtml = ref(props.modelValue || '');

  // 工具栏：常用项 + 图片上传
  const toolbarConfig = {
    excludeKeys: ['group-video', 'fullScreen'],
  };

  const editorConfig = {
    placeholder: '请输入内容…',
    MENU_CONF: {
      uploadImage: {
        // 自定义上传到后端
        async customUpload(file: File, insertFn: (url: string, alt: string, href: string) => void) {
          const fd = new FormData();
          fd.append('file', file);
          fd.append('scene', 'editor');
          const token = getToken();
          const resp = await fetch('/admin/upload/image', {
            method: 'POST',
            headers: { Authorization: `Bearer ${token}` },
            body: fd,
          });
          const json = await resp.json();
          if (json.code === 0) {
            insertFn(json.data.url, file.name, '');
          } else {
            throw new Error(json.msg || '上传失败');
          }
        },
      },
    },
  };

  const handleCreated = (editor: IEditor) => {
    editorRef.value = editor;
  };

  watch(
    () => props.modelValue,
    (v) => {
      if (v !== valueHtml.value) valueHtml.value = v || '';
    }
  );

  watch(valueHtml, (v) => {
    emit('update:modelValue', v);
  });

  onBeforeUnmount(() => {
    editorRef.value?.destroy();
  });
</script>

<script lang="ts">
  export default { name: 'RichEditor' };
</script>

<style scoped lang="less">
  .rich-editor {
    border: 1px solid var(--color-border-2);
    border-radius: 4px;
    // 正文区高度（含 padding），由 height 参数控制
    --editor-body-h: v-bind('(height || 200) + "px"');

    :deep(.w-e-toolbar) {
      border-bottom: 1px solid var(--color-border-2);
    }

    // 正文容器固定高度，内部滚动（内容再多也不撑破抽屉）
    :deep(.w-e-text-container) {
      height: var(--editor-body-h) !important;
      overflow-y: auto !important;
    }

    :deep(.w-e-scroll) {
      height: 100%;
    }
  }

  // Editor 根节点不再设高度，交给正文容器
  .editor-body {
    overflow: hidden;
  }
</style>

