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

/**
 * location_desc 是否真的在描述配送范围
 * 上游常见「随机 / 收货地」这类无效说明，不能直接当配送范围展示。
 */
function isRegionDescription(text: string, regions: RegionNode[]): boolean {
  const value = text.trim();
  if (value === '') return false;
  if (/全国|不限/.test(value)) return true;
  if (/(仅发|限发|禁发|不可发|不发货|除外)/.test(value)) return true;
  if (regions.length === 0) return false;

  const strip = (s: string) => s.replace(/(省|市|自治区|特别行政区|壮族|回族|维吾尔|自治州|地区|盟)/g, '');
  const target = strip(value);
  const names = regions.flatMap((p) => [p.name, ...(p.children ?? []).map((c) => c.name)]);
  return names.some((name) => {
    if (!name) return false;
    return name === value || name.startsWith(value) || strip(name) === target;
  });
}

/**
 * 商品资料「配送范围」展示（与后台详情图规则一致）
 *
 * - 全国 / 空                     → 配送范围：全国可发
 * - 1 个省                        → 配送范围：仅发四川省（部分城市时列前 5 个）
 * - 2~3 个省                      → 配送范围：仅发 A、B、C
 * - 4 个省及以上                  → 禁发地区：未开放省份，最多 5 个，超出补「其他地区以运营商审核为准」
 * - 没有结构化地区时回退 location_desc（如「成都」）
 */
export function detailRegionDisplay(
  value: Record<string, any[]> | null | undefined,
  regions: RegionNode[],
  fallbackText = ''
): { label: string; value: string } {
  const entries = value && typeof value === 'object'
    ? Object.entries(value).filter(([code]) => /^\d{6}$/.test(String(code)))
    : [];

  if (!entries.length) {
    const fallback = String(fallbackText || '').trim();
    const usable = fallback !== '' && isRegionDescription(fallback, regions);
    return { label: '配送范围', value: usable ? fallback : '全国可发' };
  }

  const nameOf = (code: string, parent = '') => regionName(regions, code, parent) || code;
  const provinces = regions.map((r) => String(r.code)).filter(Boolean);
  const allowed = new Set(entries.map(([code]) => String(code)));

  // 地区数据未加载时的稳定兜底（加载完成后组件重算）
  if (!provinces.length) {
    if (entries.length === 1) {
      return { label: '配送范围', value: `仅发${nameOf(String(entries[0][0]))}` };
    }
    if (entries.length <= 3) {
      return { label: '配送范围', value: `仅发${entries.map(([code]) => nameOf(String(code))).join('、')}` };
    }
    return { label: '配送范围', value: '部分省份限发' };
  }

  if (provinces.every((code) => allowed.has(code))) {
    return { label: '配送范围', value: '全国可发' };
  }

  if (entries.length === 1) {
    const [code, cities] = entries[0];
    const province = nameOf(String(code));
    const cityCodes = Array.isArray(cities) ? cities.map((c) => String(c)).filter(Boolean) : [];
    if (!cityCodes.length) {
      return { label: '配送范围', value: `仅发${province}` };
    }
    const shown = cityCodes.slice(0, 5).map((city) => nameOf(city, String(code)));
    const suffix = cityCodes.length > 5 ? '等' : '';
    return { label: '配送范围', value: `仅发${province}（${shown.join('、')}${suffix}）` };
  }

  if (entries.length <= 3) {
    const names = entries.map(([code]) => nameOf(String(code)));
    const partial = entries.some(([, cities]) => Array.isArray(cities) && cities.length > 0);
    return { label: '配送范围', value: `仅发${names.join('、')}${partial ? '（部分城市）' : ''}` };
  }

  const forbidden = provinces.filter((code) => !allowed.has(code)).map((code) => nameOf(code));
  if (!forbidden.length) {
    return { label: '配送范围', value: '全国大部分地区可发' };
  }
  const shown = forbidden.slice(0, 5).join('、');
  return {
    label: '禁发地区',
    value: forbidden.length > 5 ? `${shown}，其他地区以运营商审核为准` : shown,
  };
}
