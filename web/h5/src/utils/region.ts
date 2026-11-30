export type RegionNode = {
  code: string;
  name: string;
  short?: string;
  children?: RegionNode[];
};

export type ServiceRegionSummary = {
  /** 是否配置了可发地区白名单（false = 全国可发） */
  limited: boolean;
  /** 商品资料展示值 */
  text: string;
  /** 下单页提示文案 */
  short: string;
  /** 下单页小标题 */
  hint: string;
};

let cache: RegionNode[] | null = null;
let loading: Promise<RegionNode[]> | null = null;

/** 拉取并缓存区划数据（与后台、下单页共用同一份 regions.json） */
export async function loadRegions(): Promise<RegionNode[]> {
  if (cache) return cache;
  if (loading) return loading;
  loading = (async () => {
    try {
      const res = await fetch('/storage/regions.json');
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      cache = (await res.json()) as RegionNode[];
    } catch {
      cache = [];
    } finally {
      loading = null;
    }
    return cache ?? [];
  })();
  return loading;
}

export function regionName(regions: RegionNode[], code: string, parentCode = ''): string {
  const direct = regions.find((r) => r.code === code);
  if (direct) return direct.name;
  if (parentCode) {
    const parent = regions.find((r) => r.code === parentCode);
    return (parent?.children ?? []).find((r) => r.code === code)?.name ?? '';
  }
  for (const prov of regions) {
    const city = (prov.children ?? []).find((r) => r.code === code);
    if (city) return city.name;
    for (const c of prov.children ?? []) {
      const area = (c.children ?? []).find((r) => r.code === code);
      if (area) return area.name;
    }
  }
  return '';
}

/**
 * 可发地区摘要
 *
 * service_regions 是「可发省份白名单」：
 *   null / {}                        全国可发
 *   { "110000": [] }                 北京市全省
 *   { "110000": ["110100"] }         北京市仅东城区等指定市
 *
 * 29/31 省这种情况不能逐个列出来，否则下单页会被截断成「仅可配送至前 4 个省」，
 * 与商品资料「全国可发」互相矛盾；这里统一成「全国大部分地区可发（西藏、新疆除外）」。
 */
export function summarizeServiceRegions(
  value: Record<string, any[]> | null | undefined,
  regions: RegionNode[]
): ServiceRegionSummary {
  const entries = value && typeof value === 'object' ? Object.entries(value) : [];
  if (!entries.length) {
    return { limited: false, text: '全国可发', short: '全国可发', hint: '全国可发' };
  }

  const allCodes = regions.map((r) => r.code);
  const allowedCodes = entries.map(([code]) => String(code));
  const wholeProvince = entries.every(([, cities]) => !Array.isArray(cities) || cities.length === 0);
  const allCovered = allCodes.length > 0
    && wholeProvince
    && allCodes.every((code) => allowedCodes.includes(code));

  if (allCovered) {
    return { limited: false, text: '全国可发', short: '全国可发', hint: '全国可发' };
  }

  const excluded = allCodes.filter((code) => !allowedCodes.includes(code));
  // 只排除少量省份时，说「全国大部分地区可发（X、Y 除外）」比列 29 个省更易读
  if (wholeProvince && excluded.length > 0 && excluded.length <= 6) {
    const names = excluded.map((code) => regionName(regions, code) || code);
    const text = `全国大部分地区可发（${names.join('、')}除外）`;
    return { limited: true, text, short: text, hint: '大部分地区可发' };
  }

  const parts = entries.map(([pcode, cities]) => {
    const province = regionName(regions, String(pcode)) || String(pcode);
    const list = Array.isArray(cities) ? cities : [];
    if (!list.length) return province;
    const cityNames = list.map((c) => regionName(regions, String(c), String(pcode)) || String(c));
    return cityNames.length ? `${province}（${cityNames.join('、')}）` : province;
  });
  const text = `仅可配送至 ${parts.join('、')}`;
  return { limited: true, text, short: `${text}，其他地区无法下单`, hint: '仅部分省市可发' };
}
