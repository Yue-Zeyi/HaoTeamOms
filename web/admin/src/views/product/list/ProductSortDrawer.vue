<template>
  <a-drawer
    v-model:visible="visible"
    title="产品排序"
    :width="760"
    :footer="true"
    unmount-on-close
  >
    <div class="sort-page">
      <a-alert class="sort-tip">
        综合排序：置顶优先 → 排序值大的在前 → 同值按新品优先。上移/下移只在当前分组内调整。
      </a-alert>
      <a-alert v-if="dirty" type="warning" class="sort-tip">
        有未保存的排序调整，操作完成后点右下角「保存排序」。
      </a-alert>

      <div class="sort-tools">
        <a-input-search
          v-model="keyword"
          :placeholder="perm.has('product.upstream_info_view') ? '搜索产品名称 / 上游编码' : '搜索产品名称'"
          allow-clear
          style="width: 260px"
          @search="load"
          @press-enter="load"
        />
        <a-select v-model="status" style="width: 120px" @change="load">
          <a-option value="">全部状态</a-option>
          <a-option :value="1">上架</a-option>
          <a-option :value="2">下架</a-option>
          <a-option :value="0">草稿</a-option>
        </a-select>
        <a-dropdown trigger="click" :disabled="dirty" @select="applyRule">
          <a-button>
            按规则重排
            <icon-down style="margin-left: 4px" />
          </a-button>
          <template #content>
            <a-doption value="sales">按销量</a-doption>
            <a-doption v-if="perm.has('product.commission_view')" value="commission">按佣金</a-doption>
            <a-doption value="monthly_fee">按月租从低到高</a-doption>
            <a-doption value="newest">按上新时间</a-doption>
          </template>
        </a-dropdown>
        <a-button @click="load">刷新</a-button>
        <span v-if="!dragEnabled" class="sort-drag-hint">清空搜索和状态筛选后可拖拽</span>
      </div>

      <a-spin :loading="loading || saving" style="width: 100%">
        <div v-if="!list.length && !loading" class="sort-empty">暂无产品</div>

        <template v-for="section in sections" :key="section.key">
          <div v-if="section.rows.length" class="sort-section">
            <div class="sort-section-head">
              <b>{{ section.title }}</b>
              <span>{{ section.rows.length }} 个</span>
            </div>
            <div :ref="(el) => setListRef(section.key, el)" class="sort-list">
              <div v-for="(p, idx) in section.rows" :key="p.id" :data-id="p.id" class="sort-row">
                <span
                  class="drag-handle"
                  :class="{ 'is-disabled': !dragEnabled }"
                  :title="dragEnabled ? '拖动调整顺序' : '请先清空搜索和状态筛选'"
                >
                  <icon-drag-dot-vertical />
                </span>
                <span class="sort-index">{{ idx + 1 }}</span>
                <div class="sort-cover">
                  <img v-if="p.cover_img" :src="p.cover_img" alt="" />
                  <div v-else class="cover-empty"><icon-image /></div>
                </div>
                <div class="sort-main">
                  <div class="sort-title">{{ p.title }}</div>
                  <div class="sort-sub">
                    #{{ p.id }}<template v-if="perm.has('product.upstream_info_view')"> · {{ p.channelName || '本地' }}</template> · 排序值 {{ p.sort }}
                  </div>
                </div>
                <a-tag v-if="p.is_top" color="orange" size="small">置顶</a-tag>
                <a-tag :color="p.status === 1 ? 'green' : 'gray'" size="small">
                  {{ p.status === 1 ? '上架' : (p.status === 0 ? '草稿' : '下架') }}
                </a-tag>
                <a-space :size="4">
                  <a-button size="mini" :disabled="!dragEnabled || idx === 0" @click="move(p, 'up')">上移</a-button>
                  <a-button size="mini" :disabled="!dragEnabled || idx === section.rows.length - 1" @click="move(p, 'down')">下移</a-button>
                  <a-button size="mini" :disabled="!dragEnabled" @click="toggleTop(p)">{{ p.is_top ? '取消置顶' : '置顶' }}</a-button>
                </a-space>
              </div>
            </div>
          </div>
        </template>

        <div v-if="list.length" class="sort-foot">
          共 {{ total }} 个产品，当前显示 {{ list.length }} 个{{ total > list.length ? '（请用搜索缩小范围）' : '' }}
        </div>
      </a-spin>
    </div>
    <template #footer>
      <div class="sort-footer">
        <a-button @click="cancel">取消</a-button>
        <a-button type="primary" :loading="saving" :disabled="!dirty" @click="saveOrder">
          保存排序
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import Sortable from 'sortablejs';
  import usePermission from '@/hooks/permission';
  import {
    applyProductSortRule,
    getProductSortList,
    saveProductSort,
  } from '@/api/channel';

  const perm = usePermission();
  const props = defineProps<{ visible: boolean }>();
  const emit = defineEmits<{
    (e: 'update:visible', value: boolean): void;
    (e: 'updated'): void;
  }>();

  const visible = computed({
    get: () => props.visible,
    set: (v: boolean) => emit('update:visible', v),
  });

  const loading = ref(false);
  const saving = ref(false);
  const dirty = ref(false);
  const keyword = ref('');
  const status = ref<string | number>('');
  const list = ref<Array<Record<string, any>>>([]);
  const total = ref(0);
  const sectionRefs: Record<string, HTMLElement | null> = {};
  const sortables: any[] = [];

  const sections = computed(() => [
    { key: 'top', title: '置顶产品', rows: list.value.filter((p) => Number(p.is_top) === 1) },
    { key: 'normal', title: '普通产品', rows: list.value.filter((p) => Number(p.is_top) !== 1) },
  ]);

  // 筛选状态下只展示部分产品，拖拽会改变它们在完整分组中的位置，容易误操作
  const dragEnabled = computed(() => !keyword.value.trim() && status.value === '');

  const setListRef = (key: string, el: any) => {
    sectionRefs[key] = (el as HTMLElement) || null;
  };

  const destroySortables = () => {
    sortables.forEach((s) => s?.destroy?.());
    sortables.length = 0;
  };

  /** 重算两组排序值并写回本地列表（只改前端，保存时统一提交） */
  const rebuildList = (topRows: Array<Record<string, any>>, normalRows: Array<Record<string, any>>) => {
    topRows.forEach((p, i) => { p.is_top = 1; p.sort = (topRows.length - i) * 10; });
    normalRows.forEach((p, i) => { p.is_top = 0; p.sort = (normalRows.length - i) * 10; });
    list.value = [...topRows, ...normalRows];
    dirty.value = true;
  };

  const reorderSection = (key: string, ids: number[]) => {
    const isTop = key === 'top';
    const group = list.value.filter((p) => (Number(p.is_top) === 1) === isTop);
    const map = new Map(group.map((p) => [Number(p.id), p]));
    const ordered = ids.map((id) => map.get(Number(id))).filter(Boolean) as Array<Record<string, any>>;
    if (ordered.length !== group.length) return;
    const other = list.value.filter((p) => (Number(p.is_top) === 1) !== isTop);
    rebuildList(isTop ? ordered : other, isTop ? other : ordered);
  };

  const initSortables = async () => {
    destroySortables();
    if (!props.visible || !dragEnabled.value) return;
    await nextTick();
    for (const section of sections.value) {
      const el = sectionRefs[section.key];
      if (!el) continue;
      sortables.push(Sortable.create(el, {
        animation: 150,
        handle: '.drag-handle',
        ghostClass: 'is-ghost',
        chosenClass: 'is-chosen',
        onEnd: (evt: any) => {
          const ids = Array.from(evt.to.querySelectorAll('[data-id]'))
            .map((node: any) => Number(node.dataset?.id))
            .filter((id: number) => id > 0);
          if (ids.length < 2) return;
          reorderSection(section.key, ids);
        },
      }));
    }
  };

  const load = async () => {
    loading.value = true;
    try {
      const res: any = await getProductSortList({
        keyword: keyword.value || undefined,
        status: status.value === '' ? undefined : status.value,
        limit: 300,
      });
      list.value = res?.data?.list ?? [];
      total.value = Number(res?.data?.total ?? 0);
      dirty.value = false;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '排序列表加载失败');
      list.value = [];
      total.value = 0;
      dirty.value = false;
    } finally {
      loading.value = false;
      await nextTick();
      initSortables();
    }
  };

  const move = (p: Record<string, any>, action: 'up' | 'down') => {
    const isTop = Number(p.is_top) === 1;
    const group = list.value.filter((x) => (Number(x.is_top) === 1) === isTop);
    const idx = group.findIndex((x) => Number(x.id) === Number(p.id));
    const target = action === 'up' ? idx - 1 : idx + 1;
    if (idx < 0 || target < 0 || target >= group.length) return;
    [group[idx], group[target]] = [group[target], group[idx]];
    const other = list.value.filter((x) => (Number(x.is_top) === 1) !== isTop);
    rebuildList(isTop ? group : other, isTop ? other : group);
  };

  const toggleTop = (p: Record<string, any>) => {
    const wasTop = Number(p.is_top) === 1;
    const topRows = list.value.filter((x) => Number(x.is_top) === 1 && Number(x.id) !== Number(p.id));
    const normalRows = list.value.filter((x) => Number(x.is_top) !== 1 && Number(x.id) !== Number(p.id));
    if (wasTop) {
      normalRows.unshift(p);
    } else {
      topRows.unshift(p);
    }
    rebuildList(topRows, normalRows);
  };

  const cancel = () => {
    if (!dirty.value) {
      visible.value = false;
      return;
    }
    Modal.confirm({
      title: '放弃未保存的排序调整？',
      content: '关闭后当前调整会丢失。',
      okText: '放弃并关闭',
      cancelText: '继续编辑',
      okButtonProps: { status: 'danger' },
      onOk: () => { visible.value = false; },
    });
  };

  const saveOrder = async () => {
    if (!dirty.value || saving.value) return;
    saving.value = true;
    try {
      const top = list.value.filter((p) => Number(p.is_top) === 1).map((p) => Number(p.id));
      const normal = list.value.filter((p) => Number(p.is_top) !== 1).map((p) => Number(p.id));
      await saveProductSort({ top, normal });
      Message.success('排序已保存');
      await load();
      emit('updated');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '排序保存失败');
    } finally {
      saving.value = false;
    }
  };

  const applyRule = (value: string | number | Record<string, any> | undefined) => {
    if (dirty.value) {
      Message.warning('请先保存当前排序调整，再按规则重排');
      return;
    }
    const rule = String(value ?? '');
    const label: Record<string, string> = {
      sales: '销量',
      commission: '佣金',
      monthly_fee: '月租',
      newest: '上新时间',
    };
    Modal.confirm({
      title: '按规则重排全部产品',
      content: `将按「${label[rule] || rule}」重新分配全部产品的排序值。置顶产品仍保持置顶，但同组顺序会变化。`,
      okText: '开始重排',
      cancelText: '取消',
      onOk: async () => {
        try {
          const res: any = await applyProductSortRule(rule as any);
          Message.success(`已重排 ${res?.data?.count ?? 0} 个产品`);
          await load();
          emit('updated');
        } catch (e: any) {
          Message.error(e?.msg || e?.message || '重排失败');
        }
      },
    });
  };

  watch(
    () => props.visible,
    async (v) => {
      if (v) {
        await load();
      } else {
        destroySortables();
      }
    },
  );

  watch(dragEnabled, () => {
    initSortables();
  });

  onBeforeUnmount(destroySortables);
</script>

<style scoped lang="less">
  .sort-page { display: flex; flex-direction: column; gap: 12px; }
  .sort-footer { display: flex; justify-content: flex-end; gap: 8px; }
  .sort-tip { margin: 0; }
  .sort-tools { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .sort-empty { padding: 40px 0; text-align: center; color: var(--color-text-3); }
  .sort-drag-hint { color: var(--color-text-3); font-size: 12px; }

  .sort-section { border: 1px solid var(--color-border-2); border-radius: 8px; overflow: hidden; }
  .sort-section + .sort-section { margin-top: 12px; }
  .sort-section-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 10px 14px; background: var(--color-fill-1);
    color: var(--color-text-2); font-size: 13px;
    b { color: var(--color-text-1); }
  }

  .sort-row {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 14px; border-top: 1px solid var(--color-border-2);
    background: var(--color-bg-2);
    &:first-of-type { border-top: none; }
    &.is-ghost { opacity: 0.45; background: var(--color-fill-2); }
    &.is-chosen { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08); }
  }
  .drag-handle {
    flex: 0 0 auto;
    color: var(--color-text-3);
    cursor: grab;
    display: inline-flex;
    align-items: center;
    &:active { cursor: grabbing; }
    &.is-disabled { color: var(--color-text-4); cursor: not-allowed; }
  }
  .sort-index {
    width: 24px; flex: 0 0 24px; text-align: center;
    color: var(--color-text-3); font-size: 12px; font-variant-numeric: tabular-nums;
  }
  .sort-cover {
    width: 38px; height: 38px; flex: 0 0 38px; overflow: hidden;
    border-radius: 6px; background: var(--color-fill-2);
    img { width: 100%; height: 100%; object-fit: cover; display: block; }
  }
  .cover-empty { width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; color: var(--color-text-4); }
  .sort-main { min-width: 0; flex: 1; }
  .sort-title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; color: var(--color-text-1); }
  .sort-sub { margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 12px; color: var(--color-text-3); }
  .sort-foot { padding: 4px 0; text-align: center; color: var(--color-text-3); font-size: 12px; }
</style>
