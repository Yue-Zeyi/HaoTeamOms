<template>
  <div class="region-tree">
    <!-- 工具栏：搜索 + 批量操作 + 已选统计 -->
    <div class="rt-bar">
      <a-input
        v-model="keyword"
        class="rt-search"
        size="small"
        placeholder="搜索省份或城市"
        allow-clear
      >
        <template #prefix><icon-search /></template>
      </a-input>

      <a-space :size="4">
        <a-button size="mini" @click="expandAll(true)">
          <template #icon><icon-plus /></template>
          全部展开
        </a-button>
        <a-button size="mini" @click="expandAll(false)">
          <template #icon><icon-minus /></template>
          全部收起
        </a-button>
      </a-space>

      <span class="rt-count">
        已选 <b>{{ selectedProvinceCount }}</b> 省
        <template v-if="selectedCityCount"> · <b>{{ selectedCityCount }}</b> 市</template>
      </span>

      <a-space :size="4" class="rt-actions">
        <a-button size="mini" type="primary" @click="selectAll">全选</a-button>
        <a-button v-if="checkedKeys.length" size="mini" type="text" @click="clearAll">清空</a-button>
      </a-space>
    </div>

    <a-spin :loading="loading" style="width: 100%">
      <div class="rt-body">
        <a-tree
          :key="renderKey"
          :data="treeData"
          :checked-keys="checkedKeys"
          :expanded-keys="expandedKeys"
          checkable
          check-strictly
          size="small"
          @check="onCheck"
          @expand="onExpand"
        />
        <div v-if="!loading && !treeData.length" class="rt-empty">没有匹配的省份或城市</div>
      </div>
    </a-spin>

    <!--
      已选城市以标签展示，勾选后一眼能核对
      每个标签带关闭按钮，点 × 即可移除该省/该市
    -->
    <div v-if="selectedTags.length" class="rt-tags">
      <a-tag
        v-for="t in selectedTags"
        :key="t.key"
        size="small"
        color="arcoblue"
        closable
        @close="removeTag(t)"
      >
        {{ t.label }}
      </a-tag>
    </div>
  </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, ref, watch } from 'vue';
import { loadRegions } from '@/utils/region';

/**
 * 可发地区选择器（最小粒度到「市」）
 *
 * ── 数据源 ──
 * 读 `public/storage/regions.json`（由 scripts/gen-regions.mjs 从国标库生成），
 * 与 C 端下单页、后端校验**共用同一份数据**，不存在「前端有后端没有」的问题。
 * 这里通过 utils/region 的缓存读取，同一页面多次使用只请求一次。
 *
 * ── 存储格式（products.service_regions）──
 *   { "510000": [] }                     四川省全省可发
 *   { "510000": ["510100","510300"] }    只发成都、自贡
 *   null                                  全国可发
 *
 * ── 两个必须遵守的点 ──
 * 1. 树节点 key 用 6 位编码，不能用名称：
 *    「市辖区」在北京/天津/上海/重庆各有一个，按名称做 key 会一勾勾四个。
 *    同级重名也存在（青海海西州有重复县名），编码才唯一。
 * 2. 必须 check-strictly（父子不联动）：
 *    搜索「成都」时树里只剩一个城市，勾它会顺带勾上父节点「四川省」，
 *    结果存成全省可发 —— 与用户意图完全相反。
 */

type RegionCity = { code: string; name: string; short?: string; children?: any[] };
type RegionProvince = { code: string; name: string; short?: string; children: RegionCity[] };

/** 存储值：省 6 位码 → 市 6 位码数组（空数组 = 全省可发） */
export type ServiceRegions = Record<string, string[]> | null;

const props = defineProps<{ modelValue: ServiceRegions }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: ServiceRegions): void }>();

/* ---------------- 数据加载 ---------------- */

const provinces = ref<RegionProvince[]>([]);
const loading = ref(true);

onMounted(async () => {
  provinces.value = (await loadRegions()) as RegionProvince[];
  loading.value = false;
});

/** 编码 → 名称（走共享工具，保证与列表文本一致） */
const nameByCode = computed(() => {
  const map = new Map<string, string>();
  provinces.value.forEach((p) => {
    map.set(p.code, p.name);
    p.children.forEach((c) => map.set(c.code, c.name));
  });
  return map;
});

/* ---------------- 树 ---------------- */

const keyword = ref('');

/** 树数据（按关键词过滤：命中省名保留整省；只命中市名则保留该市） */
const treeData = computed(() => {
  const kw = keyword.value.trim();
  return provinces.value
    .map((p) => {
      const cities = p.children ?? [];
      if (!kw) {
        return {
          key: `p:${p.code}`,
          title: p.name,
          children: cities.map((c) => ({ key: `c:${c.code}`, title: c.name })),
        };
      }
      const provinceHit = p.name.includes(kw) || (p.short ?? '').includes(kw);
      const matched = cities.filter((c) => c.name.includes(kw) || (c.short ?? '').includes(kw));
      if (!provinceHit && !matched.length) return null;
      return {
        key: `p:${p.code}`,
        title: p.name,
        children: (provinceHit ? cities : matched).map((c) => ({ key: `c:${c.code}`, title: c.name })),
      };
    })
    .filter((x): x is NonNullable<typeof x> => x !== null);
});

/* ---------------- 勾选态 ---------------- */

const checkedKeys = ref<string[]>([]);
const renderKey = ref(0);

/** 已选结构：省码 → 市码数组 */
const rows = computed<Array<{ pcode: string; pcodes: string[] }>>(() =>
  Object.entries(props.modelValue ?? {})
    .filter(([pcode]) => nameByCode.value.has(pcode))
    .map(([pcode, list]) => ({
      pcode,
      // 兼容历史脏数据：值里可能混入非字符串
      pcodes: (Array.isArray(list) ? list : []).map(String),
    }))
);

const selectedProvinceCount = computed(() => rows.value.length);
const selectedCityCount = computed(() => rows.value.reduce((n, r) => n + r.pcodes.length, 0));

type TagItem = {
  key: string;
  label: string;
  pcode: string;
  ccode?: string;
};

const selectedTags = computed<TagItem[]>(() => {
  const out: TagItem[] = [];
  rows.value.forEach((r) => {
    const pname = nameByCode.value.get(r.pcode) ?? r.pcode;
    if (r.pcodes.length === 0) {
      out.push({ key: `p:${r.pcode}`, label: `${pname}（全省）`, pcode: r.pcode });
      return;
    }
    r.pcodes.forEach((code) => {
      const cname = nameByCode.value.get(code) ?? code;
      out.push({ key: `c:${code}`, label: `${pname} · ${cname}`, pcode: r.pcode, ccode: code });
    });
  });
  return out;
});

/**
 * 外部值 → 勾选态
 *
 * 跳过「自己刚 emit 出去的值」：否则 watch 会立刻把我们设好的 checkedKeys
 * 重建一遍，极端情况下表现为「点全选完全没反应」。
 */
let selfEmitting: ServiceRegions | undefined;

watch(
  () => props.modelValue,
  (val) => {
    if (val === selfEmitting) {
      selfEmitting = undefined;
      return;
    }
    const keys: string[] = [];
    Object.entries(val ?? {}).forEach(([pcode, list]) => {
      const codes = (Array.isArray(list) ? list : []).map(String);
      if (codes.length === 0) {
        keys.push(`p:${pcode}`); // 整省
      } else {
        codes.forEach((c) => keys.push(`c:${c}`));
      }
    });
    checkedKeys.value = keys;
    renderKey.value++;
  },
  { immediate: true }
);

/** 勾选态 → 存储值 */
const onCheck = (keys: Array<string | number>) => {
  const strKeys = keys.map(String);
  checkedKeys.value = strKeys;

  const provinceChecked = new Set(
    strKeys.filter((k) => k.startsWith('p:')).map((k) => k.slice(2))
  );

  const result: Record<string, string[]> = {};

  // 整省：空数组表示全省可发
  provinceChecked.forEach((pcode) => {
    result[pcode] = [];
  });

  // 具体市：按编码归到所属省；该省已整省勾选则忽略（全省已包含）
  strKeys.forEach((k) => {
    if (!k.startsWith('c:')) return;
    const ccode = k.slice(2);
    const pcode = ccode.slice(0, 2) + '0000';
    if (provinceChecked.has(pcode)) return;
    (result[pcode] = result[pcode] ?? []).push(ccode);
  });

  const next = Object.keys(result).length > 0 ? result : null;
  selfEmitting = next;
  emit('update:modelValue', next);
};

/** 移除单个标签 */
const removeTag = (tag: TagItem) => {
  onCheck(checkedKeys.value.filter((k) => k !== tag.key));
};

const clearAll = () => {
  checkedKeys.value = [];
  renderKey.value++;
  selfEmitting = null;
  emit('update:modelValue', null);
};

/* ---------------- 展开 / 全选 ---------------- */

const expandedKeys = ref<string[]>([]);
const allProvinceKeys = computed(() => provinces.value.map((p) => `p:${p.code}`));

const expandAll = (open: boolean) => {
  expandedKeys.value = open ? [...allProvinceKeys.value] : [];
};

const onExpand = (keys: Array<string | number>) => {
  expandedKeys.value = keys.map(String);
};

/**
 * 全选 = 所有省设为「全省可发」
 *
 * 不存 null：null 在界面上表现为「一个都没勾」，与刚点全选的预期相反。
 * 存显式映射后重新打开仍是全勾状态，所见即所存。
 */
const selectAll = () => {
  const result: Record<string, string[]> = {};
  provinces.value.forEach((p) => {
    result[p.code] = [];
  });
  checkedKeys.value = [...allProvinceKeys.value];
  renderKey.value++;
  selfEmitting = result;
  emit('update:modelValue', result);
};
</script>

<script lang="ts">
export default { name: 'RegionTreeSelect' };
</script>

<style scoped lang="less">
  .region-tree {
    width: 100%;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-2);
    border-radius: 6px;
  }

  /* 工具栏 */
  .rt-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .rt-search {
    width: 180px;
  }

  /* 计数与右侧批量操作分开，视觉上不挤在一起 */
  .rt-count {
    margin-left: auto;
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;

    b {
      color: rgb(var(--arcoblue-6));
      font-weight: 600;
    }
  }

  .rt-actions {
    flex: 0 0 auto;
  }

  /* 树体：占满宽度，固定高度内部滚动 */
  .rt-body {
    max-height: 420px;
    padding: 6px 10px;
    overflow: auto;
  }

  .rt-empty {
    padding: 24px 0;
    color: var(--color-text-3);
    font-size: 13px;
    text-align: center;
  }

  /* 已选标签 */
  .rt-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    padding: 8px 12px;
    border-top: 1px solid var(--color-border-1);
  }

  /* 树节点铺满宽度，长名字省略 */
  :deep(.arco-tree-node-title) {
    flex: 1;
    min-width: 0;
  }

  :deep(.arco-tree-node-title-text) {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
</style>
