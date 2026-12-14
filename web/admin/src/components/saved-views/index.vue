<template>
  <a-dropdown trigger="click" @select="onSelect">
    <a-button class="saved-view-btn">
      <template #icon><icon-bookmark /></template>
      视图
      <icon-down style="margin-left: 4px" />
    </a-button>
    <template #content>
      <a-doption v-if="!views.length" disabled>暂无保存的视图</a-doption>
      <a-doption v-for="v in views" :key="v.id" :value="'view:' + v.id">
        <span class="view-option">
          <span>{{ v.name }}</span>
          <a-tag v-if="v.is_default" size="small" color="arcoblue">默认</a-tag>
        </span>
      </a-doption>
      <a-divider style="margin: 4px 0" />
      <a-doption value="save">保存当前视图</a-doption>
      <a-doption value="manage" :disabled="!views.length">管理视图</a-doption>
    </template>
  </a-dropdown>

  <a-modal
    v-model:visible="saveVisible"
    title="保存筛选视图"
    :ok-loading="saving"
    :on-before-ok="doSave"
    ok-text="保存"
    cancel-text="取消"
    :width="440"
  >
    <a-form :model="{}" layout="vertical">
      <a-form-item label="视图名称" required>
        <a-input v-model="saveName" :max-length="30" show-word-limit placeholder="例如：待处理高佣金" />
      </a-form-item>
      <a-checkbox v-model="saveDefault">设为该模块的默认视图</a-checkbox>
    </a-form>
  </a-modal>

  <a-modal v-model:visible="manageVisible" title="管理筛选视图" :footer="false" :width="620">
    <a-table :data="views" :pagination="false" row-key="id" size="small" :bordered="false">
      <template #columns>
        <a-table-column title="名称" data-index="name" />
        <a-table-column title="默认" :width="80" align="center">
          <template #cell="{ record }">
            <a-tag v-if="record.is_default" size="small" color="arcoblue">默认</a-tag>
            <span v-else class="cell-sub">—</span>
          </template>
        </a-table-column>
        <a-table-column title="操作" :width="190" align="center">
          <template #cell="{ record }">
            <a-space :size="4">
              <a-button size="mini" type="text" @click="applyView(record)">应用</a-button>
              <a-button size="mini" type="text" :disabled="!!record.is_default" @click="makeDefault(record)">设为默认</a-button>
              <a-popconfirm content="确认删除这个视图？" @ok="removeView(record)">
                <a-button size="mini" type="text" status="danger">删除</a-button>
              </a-popconfirm>
            </a-space>
          </template>
        </a-table-column>
      </template>
    </a-table>
  </a-modal>
</template>

<script lang="ts" setup>
  import { onMounted, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import {
    deleteSavedView,
    getSavedViews,
    saveSavedView,
    setDefaultSavedView,
    SavedViewRow,
  } from '@/api/saved-view';

  const props = withDefaults(defineProps<{
    module: string;
    model: Record<string, any>;
    /** 页面带深链参数时传 false，避免默认视图覆盖 URL 条件 */
    autoApplyDefault?: boolean;
  }>(), { autoApplyDefault: true });

  const emit = defineEmits<{
    (e: 'apply', query: Record<string, any>): void;
  }>();

  const views = ref<SavedViewRow[]>([]);
  const saveVisible = ref(false);
  const manageVisible = ref(false);
  const saveName = ref('');
  const saveDefault = ref(false);
  const saving = ref(false);
  let appliedDefault = false;

  const load = async () => {
    try {
      const res: any = await getSavedViews(props.module);
      views.value = res?.data?.list ?? [];
      if (!appliedDefault) {
        appliedDefault = true;
        const def = views.value.find((v) => Number(v.is_default) === 1);
        if (props.autoApplyDefault && def) {
          emit('apply', JSON.parse(JSON.stringify(def.query || {})));
        }
      }
    } catch {
      views.value = [];
    }
  };

  const onSelect = (value: string | number | Record<string, any> | undefined) => {
    const v = String(value ?? '');
    if (v === 'save') {
      saveName.value = '';
      saveDefault.value = false;
      saveVisible.value = true;
      return;
    }
    if (v === 'manage') {
      manageVisible.value = true;
      return;
    }
    if (v.startsWith('view:')) {
      const view = views.value.find((x) => x.id === Number(v.slice(5)));
      if (view) applyView(view);
    }
  };

  const applyView = (view: SavedViewRow) => {
    emit('apply', JSON.parse(JSON.stringify(view.query || {})));
    manageVisible.value = false;
  };

  const doSave = async () => {
    const name = saveName.value.trim();
    if (!name) {
      Message.warning('请输入视图名称');
      return false;
    }
    saving.value = true;
    try {
      await saveSavedView({
        module: props.module,
        name,
        query: JSON.parse(JSON.stringify(props.model)),
        is_default: saveDefault.value ? 1 : 0,
      });
      Message.success('视图已保存');
      saveVisible.value = false;
      await load();
      return true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '保存失败');
      return false;
    } finally {
      saving.value = false;
    }
  };

  const makeDefault = async (view: SavedViewRow) => {
    try {
      await setDefaultSavedView(view.id);
      Message.success('已设为默认视图');
      await load();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '设置失败');
    }
  };

  const removeView = async (view: SavedViewRow) => {
    try {
      await deleteSavedView(view.id);
      Message.success('已删除');
      await load();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '删除失败');
    }
  };

  onMounted(load);
  watch(() => props.module, () => {
    appliedDefault = false;
    load();
  });
</script>

<style scoped lang="less">
  .saved-view-btn {
    color: var(--color-text-1);
  }
  .view-option {
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }
  .cell-sub {
    color: var(--color-text-3);
  }
</style>
