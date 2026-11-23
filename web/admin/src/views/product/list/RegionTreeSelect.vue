<template>
  <div class="region-tree">
    <!-- 工具栏：搜索 + 已选统计 + 清空 -->
    <div class="rt-bar">
      <a-input
        v-model="keyword"
        class="rt-search"
        size="small"
        placeholder="搜索省份或城市"
        allow-clear
      >
        <template #prefix>
          <icon-search />
        </template>
      </a-input>
      <span class="rt-count">
        已选 <b>{{ selectedProvinceCount }}</b> 省
        <template v-if="selectedCityCount"> · <b>{{ selectedCityCount }}</b> 市</template>
      </span>
      <a-button v-if="checkedKeys.length" size="mini" type="text" @click="clearAll">清空</a-button>
    </div>

    <div class="rt-body">
      <a-tree
        :key="renderKey"
        :data="treeData"
        :checked-keys="checkedKeys"
        checkable
        check-strictly
        size="small"
        @check="onCheck"
      />
      <div v-if="!treeData.length" class="rt-empty">没有匹配的省份或城市</div>
    </div>

    <!-- 已选城市以标签展示，勾选后一眼能核对 -->
    <div v-if="selectedTags.length" class="rt-tags">
      <a-tag v-for="t in selectedTags" :key="t" size="small" color="arcoblue">{{ t }}</a-tag>
    </div>
  </div>
</template>

<script lang="ts" setup>
import { computed, ref, watch } from 'vue';
// 中国省市区数据（直接引 dist JSON：主入口为 Node CJS 带 __dirname，不能在浏览器端使用）
import provincesJson from 'china-division/dist/provinces.json';
import citiesJson from 'china-division/dist/cities.json';

/**
 * 可发地区选择器
 *
 * ⚠️ 历史 bug 1（已修）：早期用「城市名」作为树节点 key（`c:市辖区`），
 * 但「市辖区」「县」「省直辖县级行政区划」这类名字在多个省重复出现
 * （市辖区 4 次：北京/天津/上海/重庆），key 冲突导致勾一个把全部同名的都勾上。
 *
 * ⚠️ 历史 bug 2（已修）：默认的父子联动勾选下，搜索「成都」时树里只剩一个城市，
 * 勾它会顺带把父节点「四川省」勾上 → 存成**全省可发**，与用户意图完全相反。
 * 因此树必须 `check-strictly`（父子不联动）：勾省 = 全省，勾市 = 精确到市。
 *
 * 现在一律用**行政区划编码**做 key：
 *   省 `p:11` / 市 `c:1101`
 * 编码全局唯一，彻底消除冲突。
 *
 * 存储结构（products.service_regions）：
 *   { "四川省": [] }                                → 全省可发
 *   { "四川省": [{code:"5101",name:"成都市"}] }     → 精确到市（带区划编码）
 *   null / {}                                        → 全国可发
 *
 * 兼容：旧数据是 { "四川省": ["成都市"] }（纯名称数组），
 * 读取时按名称在本省范围内回查编码，保存时统一升级为新结构。
 */
type CityNode = { code: string; name: string; provinceCode: string };
type ProvinceNode = { code: string; name: string };

/** 存储值：省名 → 城市数组（新结构是对象，旧结构是字符串） */
export type ServiceRegions =
  | Record<string, Array<{ code: string; name: string }> | string[]>
  | null;

const rawProvinces = (provincesJson as ProvinceNode[]).filter(
  (p) => !['台湾省', '香港特别行政区', '澳门特别行政区'].includes(p.name)
);
const rawCities = citiesJson as CityNode[];

const props = defineProps<{ modelValue: ServiceRegions }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: ServiceRegions): void }>();

/** 省名 → 省编码 */
const provinceCodeByName = new Map(rawProvinces.map((p) => [p.name, p.code]));
/** 省编码 → 省名 */
const provinceNameByCode = new Map(rawProvinces.map((p) => [p.code, p.name]));
/** 市编码 → 市名 */
const cityNameByCode = new Map(rawCities.map((c) => [c.code, c.name]));
/** 市编码 → 城市节点 */
const cityByCode = new Map(rawCities.map((c) => [c.code, c]));
/** 省编码 → 该省城市列表 */
const citiesByProvinceCode = computed(() => {
  const map: Record<string, CityNode[]> = {};
  rawCities.forEach((c) => {
    (map[c.provinceCode] = map[c.provinceCode] ?? []).push(c);
  });
  return map;
});

const keyword = ref('');

/**
 * 树数据（按关键词过滤）
 * 命中省名 → 保留整省；只命中市名 → 保留该市，省作为父节点保留
 */
const treeData = computed(() => {
  const kw = keyword.value.trim();
  return rawProvinces
    .map((p) => {
      const cities = citiesByProvinceCode.value[p.code] ?? [];
      if (!kw) {
        return { key: `p:${p.code}`, title: p.name, children: cities.map(toCityNode) };
      }
      const provinceHit = p.name.includes(kw);
      const matched = cities.filter((c) => c.name.includes(kw));
      if (!provinceHit && !matched.length) return null;
      return {
        key: `p:${p.code}`,
        title: p.name,
        children: (provinceHit ? cities : matched).map(toCityNode),
      };
    })
    .filter((x): x is NonNullable<typeof x> => x !== null);
});

const toCityNode = (c: CityNode) => ({ key: `c:${c.code}`, title: c.name });

const checkedKeys = ref<string[]>([]);
const renderKey = ref(0);

type NormalizedRow = {
  province: string;
  pcode: string;
  cities: Array<{ code: string; name: string }>;
};

/**
 * 归一化存储值
 *
 * 兼容两种历史格式：
 *   新：{ "四川省": [{code,name}] }
 *   旧：{ "四川省": ["成都市"] }   ← 按名称回查编码
 */
const normalize = (val: ServiceRegions): NormalizedRow[] => {
  const out: NormalizedRow[] = [];
  Object.entries(val ?? {}).forEach(([province, list]) => {
    const pcode = provinceCodeByName.get(province) ?? '';
    if (!pcode) return; // 省名不认识（区划调整 / 脏数据），跳过
    const arr = (list ?? []) as Array<any>;
    const cities = arr
      .map((item) => {
        if (item && typeof item === 'object' && item.code) {
          const code = String(item.code);
          return { code, name: String(item.name ?? cityNameByCode.get(code) ?? '') };
        }
        // 旧格式只有名称：在本省范围内按名称回查编码
        const name = String(item);
        const found = (citiesByProvinceCode.value[pcode] ?? []).find((c) => c.name === name);
        return found ? { code: found.code, name: found.name } : null;
      })
      .filter((x): x is { code: string; name: string } => x !== null);
    out.push({ province, pcode, cities });
  });
  return out;
};

const rows = computed(() => normalize(props.modelValue));

/** 省数 / 市数 / 标签（用于工具栏统计与核对） */
const selectedProvinceCount = computed(() => rows.value.length);
const selectedCityCount = computed(() =>
  rows.value.reduce((n, r) => n + r.cities.length, 0)
);
const selectedTags = computed(() =>
  rows.value.map((r) =>
    r.cities.length === 0
      ? `${r.province}（全省）`
      : `${r.province} · ${r.cities.map((c) => c.name).join('、')}`
  )
);

// 外部值 → 勾选态（用编码）
watch(
  () => props.modelValue,
  (val) => {
    const keys: string[] = [];
    normalize(val).forEach(({ pcode, cities }) => {
      if (cities.length === 0) {
        keys.push(`p:${pcode}`); // 整省
      } else {
        cities.forEach((c) => keys.push(`c:${c.code}`));
      }
    });
    checkedKeys.value = keys;
    renderKey.value++; // 强制刷新勾选渲染
  },
  { immediate: true }
);

/** 勾选态 → 存储值（统一输出带编码的新结构） */
const onCheck = (keys: Array<string | number>) => {
  const strKeys = keys.map(String);
  checkedKeys.value = strKeys;

  const result: Record<string, Array<{ code: string; name: string }>> = {};

  // 整省：存空数组表示「全省可发」
  strKeys.forEach((k) => {
    if (!k.startsWith('p:')) return;
    const pcode = k.slice(2);
    const pname = provinceNameByCode.get(pcode);
    if (pname) result[pname] = [];
  });

  // 具体市：按编码归到所属省
  strKeys.forEach((k) => {
    if (!k.startsWith('c:')) return;
    const city = cityByCode.get(k.slice(2));
    if (!city) return;
    const pname = provinceNameByCode.get(city.provinceCode);
    if (!pname) return;
    // 该省已按「整省」勾选 → 不再追加具体市（全省已包含）
    if (pname in result && result[pname].length === 0) return;
    result[pname] = result[pname] ?? [];
    if (!result[pname].some((c) => c.code === city.code)) {
      result[pname].push({ code: city.code, name: city.name });
    }
  });

  const hasSelection = Object.keys(result).length > 0;
  emit('update:modelValue', hasSelection ? result : null);
};

const clearAll = () => {
  checkedKeys.value = [];
  renderKey.value++;
  emit('update:modelValue', null);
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
    align-items: center;
    gap: 12px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .rt-search {
    width: 220px;
  }

  .rt-count {
    color: var(--color-text-3);
    font-size: 12px;

    b {
      color: rgb(var(--arcoblue-6));
      font-weight: 600;
    }
  }

  /* 树体：占满宽度，高度固定内部滚动
     340px 只够看到 3 个省，勾省要滚很久 —— 放宽到 420px（约 10 个省） */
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

  /* 树节点铺满宽度，长名字不换行 */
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
