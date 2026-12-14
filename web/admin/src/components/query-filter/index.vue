<template>
  <!--
    筛选区（参考极团智联: CSS Grid 自适应列数 + 展开/收起）
    - 常用筛选项（primary）放在按钮行左侧，其余在网格区
    - 列数随屏幕自适应：宽屏 4-6 列 / 中屏 3 列 / 小屏 2 列 / 手机 1 列
    - 收起时网格区只显示第一行
  -->
  <div ref="barRef" class="filter-bar" :class="{ 'is-compact': hasInline }">
    <!-- 网格筛选区（非常用项） -->
    <div v-if="restItems.length" ref="gridRef" class="filter-grid" :style="gridStyle">
      <div
        v-for="(item, idx) in restItems"
        v-show="!collapsed || idx < visibleCount"
        :key="item.field"
        class="filter-cell"
      >
        <component
          :is="renderField(item)"
          v-model="model[item.field]"
          :item="item"
          @enter="emit('search')"
        />
      </div>
    </div>

    <!-- 操作行：左常用筛选 + 右按钮 -->
    <div class="filter-actions">
      <div v-if="primaryItems.length" class="filter-inline">
        <div v-for="item in primaryItems" :key="item.field" class="filter-cell inline-cell">
          <a-input
            v-if="item.type === 'input'"
            v-model="model[item.field]"
            :placeholder="item.placeholder || item.label"
            allow-clear
            @press-enter="emit('search')"
          />
          <a-select
            v-else-if="item.type === 'select'"
            v-model="model[item.field]"
            :options="item.options"
            :placeholder="item.placeholder || item.label"
            allow-clear
            allow-search
          />
        </div>
      </div>

      <div class="action-btns">
        <slot name="actions" />
        <a-button type="primary" @click="emit('search')">
          <template #icon><icon-search /></template>
          查询
        </a-button>
        <a-button class="btn-plain" @click="emit('reset')">
          <template #icon><icon-refresh /></template>
          重置
        </a-button>
        <a-button v-if="needCollapse" class="btn-plain" @click="collapsed = !collapsed">
          <template #icon>
            <icon-down v-if="collapsed" />
            <icon-up v-else />
          </template>
          {{ collapsed ? '展开' : '收起' }}
        </a-button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, h, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import { Input, RangePicker, Select } from '@arco-design/web-vue';

  export interface QueryItem {
    field: string;
    label: string;
    type: 'input' | 'select' | 'range';
    placeholder?: string;
    options?: Array<{ label: string; value: any }>;
    /** 常用项：显示在操作行左侧（不占网格位） */
    primary?: boolean;
  }

  const props = defineProps<{
    model: Record<string, any>;
    items: QueryItem[];
    /**
     * 单个筛选项的最小宽度（决定一行能放几列）
     *
     * 默认 210px；筛选项较多且都较窄的页面（如上游日志：渠道/方向/时间/路径）
     * 可以传更小的值，让它们挤进一行，避免只显示 3 个就换行。
     */
    cellMinWidth?: number;
  }>();

  const emit = defineEmits<{
    (e: 'search'): void;
    (e: 'reset'): void;
  }>();

  const collapsed = ref(true);
  const cols = ref(4);
  const barRef = ref<HTMLElement | null>(null);
  const gridRef = ref<HTMLElement | null>(null);

  const CELL_MIN_WIDTH = computed(() => props.cellMinWidth ?? 210);

  const primaryItems = computed(() => props.items.filter((i) => i.primary));
  const restItems = computed(() => props.items.filter((i) => !i.primary));

  /**
   * 是否只有操作行（无 primary 内联筛选）
   * 此时操作行紧跟网格区，视觉上是一整块；按钮右对齐
   */
  const hasInline = computed(() => primaryItems.value.length === 0);

  /**
   * 列数按**网格自身宽度**计算。
   * compact 模式下网格只占左侧（右侧是按钮组），若按 barRef 整宽算，
   * 小屏会算出过多列把控件压扁 —— 这是小屏布局错乱的根因。
   */
  const calcCols = () => {
    const target = gridRef.value ?? barRef.value;
    const w = target?.clientWidth
      ?? (typeof window !== 'undefined' ? window.innerWidth - 280 : 1200);
    cols.value = Math.max(1, Math.min(6, Math.floor(w / CELL_MIN_WIDTH.value)));
  };

  const gridStyle = computed(() => ({
    gridTemplateColumns: `repeat(${cols.value}, minmax(0, 1fr))`,
  }));

  const visibleCount = computed(() => cols.value);
  const needCollapse = computed(() => restItems.value.length > cols.value);

  /** 网格区字段渲染（用渲染函数避免模板里重复 if 分支） */
  const renderField = (item: QueryItem) => {
    if (item.type === 'select') {
      return h(Select, {
        modelValue: props.model[item.field],
        'onUpdate:modelValue': (v: any) => { props.model[item.field] = v; },
        options: item.options,
        placeholder: item.placeholder || item.label,
        allowClear: true,
        allowSearch: true,
      });
    }
    if (item.type === 'range') {
      return h(RangePicker, {
        modelValue: props.model[item.field],
        'onUpdate:modelValue': (v: any) => { props.model[item.field] = v; },
        style: { width: '100%' },
      });
    }
    return h(Input, {
      modelValue: props.model[item.field],
      'onUpdate:modelValue': (v: any) => { props.model[item.field] = v; },
      placeholder: item.placeholder || item.label,
      allowClear: true,
      onPressEnter: () => emit('search'),
    });
  };

  // 网格出现/消失（restItems 变化）后重新测量
  watch(
    () => gridRef.value,
    async (el) => {
      if (el) {
        await nextTick();
        calcCols();
      }
    }
  );

  let ro: ResizeObserver | null = null;

  onMounted(() => {
    calcCols();
    if (typeof ResizeObserver !== 'undefined') {
      ro = new ResizeObserver(() => calcCols());
      if (gridRef.value) ro.observe(gridRef.value);
      if (barRef.value) ro.observe(barRef.value);
    }
    window.addEventListener('resize', calcCols);
  });

  onBeforeUnmount(() => {
    ro?.disconnect();
    window.removeEventListener('resize', calcCols);
  });
</script>

<style scoped lang="less">
  .filter-bar {
    margin-bottom: 16px;
  }

  .filter-grid {
    display: grid;
    gap: 12px 16px;
    overflow: hidden;

    @media (max-width: 767px) {
      gap: 10px 12px;
    }
  }

  .filter-cell {
    min-width: 0;
  }

  // 操作行：左常用筛选 + 右按钮（窄屏自动换行）
  .filter-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }

  // 只有前面存在网格区时才需要顶部分隔间距；
  // 否则（只有 primary 项或只有按钮）会与卡片 body 的 padding-top 叠加成 32px
  .filter-grid + .filter-actions {
    margin-top: 16px;
  }

  // ===== compact 模式：没有 primary 内联筛选时，网格与按钮合成一整行 =====
  // 结构：.filter-bar 变成 flex；网格可换行占满左侧，按钮固定在右侧
  .filter-bar.is-compact {
    display: flex;
    flex-wrap: nowrap;          // 宽屏：网格与按钮同一行
    align-items: flex-start;
    gap: 12px;

    .filter-grid {
      flex: 1 1 0;              // 关键：基准 0 才不会被内容顶到整行
      min-width: 0;
    }

    .filter-actions {
      flex: 0 0 auto;
      margin-top: 0;
    }
  }

  // 窄屏：compact 模式改为上下堆叠（网格一整行 + 按钮组下方右对齐）
  // 否则网格被按钮挤压到只剩 1 列宽度，筛选项逐行竖排
  @media (max-width: 1100px) {
    .filter-bar.is-compact {
      flex-wrap: wrap;

      .filter-grid {
        flex: 1 1 100%;
        width: 100%;
      }

      .filter-actions {
        width: 100%;
        margin-top: 12px;
        justify-content: flex-end;
      }

      .action-btns {
        margin-left: auto;
      }
    }
  }

  .filter-inline {
    display: flex;
    flex: 1 1 auto;
    flex-wrap: wrap;
    gap: 12px;
    min-width: 260px;   // 低于此宽度整块换行到下一行
  }

  .inline-cell {
    flex: 1 1 150px;    // 每个控件最小 150px，可伸缩
    min-width: 150px;
    max-width: 220px;
  }

  .action-btns {
    display: flex;
    flex-shrink: 0;
    gap: 8px;
    margin-left: auto;  // 始终靠右
  }

  // 窄屏（<1200px）：内联筛选换行到按钮上方，按钮右对齐
  @media (max-width: 1200px) {
    .filter-actions {
      flex-direction: column;
      align-items: stretch;
    }

    .filter-inline {
      width: 100%;
      min-width: 0;
    }

    .inline-cell {
      flex: 1 1 calc(50% - 12px);
      max-width: none;
    }

    .action-btns {
      justify-content: flex-end;
      margin-left: 0;
    }
  }

  // 手机（<768px）：每行一个筛选项，按钮占满
  @media (max-width: 767px) {
    .inline-cell {
      flex: 1 1 100%;
      max-width: none;
    }

    .action-btns {
      justify-content: stretch;

      .arco-btn {
        flex: 1;
      }
    }
  }

  .btn-plain {
    color: var(--color-text-1);
    background: var(--color-fill-2);
    border: none;

    &:hover {
      background: var(--color-fill-3);
    }
  }
</style>
