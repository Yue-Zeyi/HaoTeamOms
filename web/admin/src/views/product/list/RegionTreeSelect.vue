<template>
  <div class="region-tree">
    <a-tree
      :key="renderKey"
      :data="treeData"
      :checked-keys="checkedKeys"
      checkable
      size="small"
      @check="onCheck"
    />
    <div class="tip">勾选整省 = 全省可发；仅勾部分市 = 精确到市。全部不选 = 全国可发。</div>
  </div>
</template>

<script lang="ts" setup>
import { computed, ref, watch } from 'vue';
// 中国省市区数据（直接引 dist JSON：主入口为 Node CJS 带 __dirname，不能在浏览器端使用）
import provincesJson from 'china-division/dist/provinces.json';
import citiesJson from 'china-division/dist/cities.json';

const rawProvinces = provincesJson as Array<{ code: string; name: string }>;
const rawCities = citiesJson as Array<{ code: string; name: string; provinceCode: string }>;

  const props = defineProps<{ modelValue: Record<string, string[]> | null }>();
  const emit = defineEmits<{ (e: 'update:modelValue', v: Record<string, string[]> | null): void }>();

  const provinces = (rawProvinces as Array<{ code: string; name: string }>).filter(
    (p) => !['台湾省', '香港特别行政区', '澳门特别行政区'].includes(p.name)
  );
  const cities = rawCities as Array<{ code: string; name: string; provinceCode: string }>;

  const cityNameByCode = new Map(cities.map((c) => [c.code, c.name]));
  const provinceByCode = new Map(provinces.map((p) => [p.code, p.name]));
  const citiesByProvince = computed(() => {
    const map: Record<string, Array<{ code: string; name: string }>> = {};
    cities.forEach((c) => {
      const pname = provinceByCode.get(c.provinceCode);
      if (pname) (map[pname] = map[pname] ?? []).push({ code: c.code, name: c.name });
    });
    return map;
  });

  const treeData = computed(() =>
    provinces.map((p) => ({
      key: `p:${p.name}`,
      title: p.name,
      children: (citiesByProvince.value[p.name] ?? []).map((c) => ({
        key: `c:${c.name}`,
        title: c.name,
      })),
    }))
  );

  const checkedKeys = ref<string[]>([]);
  const renderKey = ref(0);

  // 外部值 → 勾选态
  watch(
    () => props.modelValue,
    (val) => {
      const keys: string[] = [];
      Object.entries(val ?? {}).forEach(([province, list]) => {
        if ((list ?? []).length === 0) {
          keys.push(`p:${province}`);
        } else {
          (list as string[]).forEach((city) => {
            const found = (citiesByProvince.value[province] ?? []).find((c) => c.name === city);
            if (found) keys.push(`c:${city}`);
          });
        }
      });
      checkedKeys.value = keys;
      renderKey.value++; // 强制刷新勾选渲染
    },
    { immediate: true }
  );

  // 勾选态 → 外部值：勾了整省节点存 []，否则存所选市
  const onCheck = (keys: Array<string | number>) => {
    checkedKeys.value = keys as string[];
    const result: Record<string, string[]> = {};
    const cityKeys = keys.filter((k) => String(k).startsWith('c:'));
    keys.forEach((k) => {
      const key = String(k);
      if (key.startsWith('p:')) {
        result[key.slice(2)] = [];
      }
    });
    cityKeys.forEach((k) => {
      const city = String(k).slice(2);
      const province = provinces.find((p) => (citiesByProvince.value[p.name] ?? []).some((c) => c.name === city));
      if (!province) return;
      if (result[province.name] === undefined) {
        result[province.name] = [];
      }
      if (!result[province.name].includes(city)) {
        result[province.name].push(city);
      }
    });
    const hasSelection = Object.keys(result).length > 0;
    emit('update:modelValue', hasSelection ? result : null);
  };
</script>

<script lang="ts">
  export default { name: 'RegionTreeSelect' };
</script>

<style scoped lang="less">
  .region-tree {
    max-height: 300px;
    overflow: auto;
    border: 1px solid var(--color-border-2);
    border-radius: 4px;
    padding: 8px;
  }
  .tip {
    margin-top: 6px;
    font-size: 12px;
    color: var(--color-text-3);
  }
</style>
