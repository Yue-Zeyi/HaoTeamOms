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
        <template #prefix>
          <icon-search />
        </template>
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
      <div v-if="!treeData.length" class="rt-empty">没有匹配的省份或城市</div>
    </div>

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
 * 树节点 key 一律用**行政区划编码**：省 `p:11` / 市 `c:1101`。
 *
 * ⚠️ 历史 bug 2（已修）：默认的父子联动勾选下，搜索「成都」时树里只剩一个城市，
 * 勾它会顺带把父节点「四川省」勾上 → 存成**全省可发**，与用户意图完全相反。
 * 因此树必须 `check-strictly`（父子不联动）：勾省 = 全省，勾市 = 精确到市。
 *
 * 存储结构（products.service_regions）：
 *   { "四川省": [] }                    → 全省可发
 *   { "四川省": ["5101","5103"] }       → 精确到市（**只存 4 位区划编码**）
 *   null / {}                            → 全国可发
 *
 * 为什么城市只存编码不存名称：
 *   全省可发时 0 字节，逐市勾满 31 省约 3KB（纯编码）vs 约 12KB（带中文名）。
 *   名称随时可由编码查回（省名做 key 是为了后台列表/日志可读，31 个 key 开销可忽略）。
 *
 * 兼容三种历史格式（老数据不迁移，读取时自动识别）：
 *   { "四川省": ["5101"] }                     ← 当前格式（编码）
 *   { "四川省": [{code:"5101",name:"成都市"}] } ← 过渡格式（对象）
 *   { "四川省": ["成都市"] }                    ← 最老格式（纯名称）
 */
type CityNode = { code: string; name: string; provinceCode: string };
type ProvinceNode = { code: string; name: string };

/** 存储值：省名 → 城市编码数组（新）或历史格式 */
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
  /** 只保留编码，名称按需从 cityNameByCode 查 */
  cityCodes: string[];
};

/**
 * 归一化存储值（兼容三种历史格式）
 *
 *   { "四川省": ["5101"] }                      ← 当前（编码）
 *   { "四川省": [{code:"5101",name:"成都市"}] }  ← 过渡（对象）
 *   { "四川省": ["成都市"] }                     ← 最老（纯名称，按名称回查编码）
 */
const normalize = (val: ServiceRegions): NormalizedRow[] => {
  const out: NormalizedRow[] = [];
  Object.entries(val ?? {}).forEach(([province, list]) => {
    const pcode = provinceCodeByName.get(province) ?? '';
    if (!pcode) return; // 省名不认识（区划调整 / 脏数据），跳过
    const arr = (list ?? []) as Array<any>;
    const cityCodes = arr
      .map((item) => {
        if (item && typeof item === 'object' && item.code) {
          return String(item.code);
        }
        const raw = String(item).trim();
        // 4 位纯数字 → 已是编码
        if (/^\d{4}$/.test(raw)) return raw;
        // 否则当名称，在本省范围内回查
        const found = (citiesByProvinceCode.value[pcode] ?? []).find((c) => c.name === raw);
        return found ? found.code : null;
      })
      .filter((x): x is string => !!x && cityByCode.has(x));
    out.push({ province, pcode, cityCodes });
  });
  return out;
};

const rows = computed(() => normalize(props.modelValue));

/** 省数 / 市数 */
const selectedProvinceCount = computed(() => rows.value.length);
const selectedCityCount = computed(() =>
  rows.value.reduce((n, r) => n + r.cityCodes.length, 0)
);

/** 已选标签（每项可单独移除） */
type TagItem = { key: string; label: string; type: 'province' | 'city'; pcode: string; ccode?: string };

const selectedTags = computed<TagItem[]>(() => {
  const out: TagItem[] = [];
  rows.value.forEach((r) => {
    const pname = provinceNameByCode.get(r.pcode) ?? r.province;
    if (r.cityCodes.length === 0) {
      out.push({ key: `p:${r.pcode}`, label: `${pname}（全省）`, type: 'province', pcode: r.pcode });
      return;
    }
    r.cityCodes.forEach((code) => {
      const cname = cityNameByCode.get(code) ?? code;
      out.push({
        key: `c:${code}`,
        label: `${pname} · ${cname}`,
        type: 'city',
        pcode: r.pcode,
        ccode: code,
      });
    });
  });
  return out;
});

/**
 * 外部值 → 勾选态（用编码）
 *
 * ⚠️ 必须跳过「自己刚刚 emit 出去的值」。
 * 否则 watch 立刻把我们刚设好的 checkedKeys 重建一遍，
 * 极端情况下（全选 emit 的值被解析成等价态）表现为「点全选完全没反应」。
 */
let selfEmitting: ServiceRegions | undefined;

watch(
  () => props.modelValue,
  (val) => {
    if (val === selfEmitting) {
      selfEmitting = undefined;
      return; // 自己的 emit 回声，勾选态已经是对的，别覆盖
    }
    const keys: string[] = [];
    normalize(val).forEach(({ pcode, cityCodes }) => {
      if (cityCodes.length === 0) {
        keys.push(`p:${pcode}`); // 整省
      } else {
        cityCodes.forEach((code) => keys.push(`c:${code}`));
      }
    });
    checkedKeys.value = keys;
    renderKey.value++; // 强制刷新勾选渲染
  },
  { immediate: true }
);

/** 勾选态 → 存储值（省名做 key，城市存纯编码） */
const onCheck = (keys: Array<string | number>) => {
  const strKeys = keys.map(String);
  checkedKeys.value = strKeys;

  const result: Record<string, string[]> = {};

  // 整省：空数组表示「全省可发」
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
    if (!result[pname].includes(city.code)) {
      result[pname].push(city.code);
    }
  });

  const hasSelection = Object.keys(result).length > 0;
  const next = hasSelection ? result : null;
  selfEmitting = next; // 标记这是自己的 emit，避免 watch 回声覆盖
  emit('update:modelValue', next);
};

/** 移除单个已选标签（省 = 整省；市 = 只去这一个市，省变空则整条移除） */
const removeTag = (tag: TagItem) => {
  const keys = checkedKeys.value.filter((k) => k !== tag.key);
  onCheck(keys);
};

const clearAll = () => {
  checkedKeys.value = [];
  renderKey.value++;
  selfEmitting = null;
  emit('update:modelValue', null);
};

/** 展开/收起：受控的 expandedKeys，全展开就是所有省节点 */
const expandedKeys = ref<string[]>([]);
const allProvinceKeys = computed(() => rawProvinces.map((p) => `p:${p.code}`));

const expandAll = (open: boolean) => {
  expandedKeys.value = open ? [...allProvinceKeys.value] : [];
};

const onExpand = (keys: Array<string | number>) => {
  expandedKeys.value = keys.map(String);
};

/**
 * 全选 = 所有省都设为「全省可发」
 *
 * 为什么不直接存 null：null 在界面上表现为「一个都没勾」，
 * 与用户刚点了「全选」的预期相反；存显式映射后重新打开编辑页仍是全勾状态，
 * 所见即所存。（「清空」才存 null —— 那是用户明确表示「不限地区」）
 *
 * 省名做 key、值固定为空数组 {"北京市":[],"天津市":[],...}，
 * 31 个省约 400 字节，可忽略。
 */
const selectAll = () => {
  const result: Record<string, string[]> = {};
  rawProvinces.forEach((p) => {
    result[p.name] = [];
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
