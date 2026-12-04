/**
 * 省市区区划（前端统一入口）
 *
 * 数据源：public/storage/regions.json（scripts/gen-regions.mjs 生成）
 * 与后端 app/service/Region.php、C 端下单页用的是**同一份数据**，
 * 不存在「后台有、C 端没有」的错位。
 *
 * 统一 6 位码：省 110000 / 市 110100 / 区县 110101。
 */

export type RegionNode = {
  code: string;
  name: string;
  short?: string;
  children?: RegionNode[];
};

let cache: RegionNode[] | null = null;
let loading: Promise<RegionNode[]> | null = null;

/** 编码 → 名称（省市两级，区县不常用） */
let nameMap: Map<string, string> | null = null;

/** 拉取并缓存（并发调用只发一次请求） */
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

/** 同步取缓存（未加载则返回空数组） */
export function regionsSync(): RegionNode[] {
  return cache ?? [];
}

function ensureMap(): Map<string, string> {
  if (nameMap) return nameMap;
  nameMap = new Map();
  (cache ?? []).forEach((p) => {
    nameMap!.set(p.code, p.name);
    (p.children ?? []).forEach((c) => {
      nameMap!.set(c.code, c.name);
      (c.children ?? []).forEach((a) => nameMap!.set(a.code, a.name));
    });
  });
  return nameMap;
}

/** 编码 → 名称（未加载或未知返回空串） */
export function regionName(code: string): string {
  return ensureMap().get(String(code)) ?? '';
}

/**
 * 配送范围 → 可读文本
 *
 * allow / exclude 两种模式共用 service_regions（按可发存储）：
 *   mode=1 直接列可发地区；mode=2 反推被排除的省份，避免显示一长串允许省份。
 */
export function serviceRegionsText(value: unknown, mode = 1): string {
  if (!value || typeof value !== 'object') return mode === 2 ? '全国可发' : '';
  const entries = Object.entries(value as Record<string, unknown>);
  if (!entries.length) return mode === 2 ? '全国可发' : '';

  if (mode === 2) {
    const all = regionsSync();
    const allowedCodes = new Set(entries.map(([code]) => String(code)));
    if (!all.length) {
      return `已限制 ${entries.length} 个省份的可发范围（详见产品编辑页）`;
    }
    const excluded = all.filter((p) => !allowedCodes.has(String(p.code)));
    const partial = entries.filter(([, cities]) => Array.isArray(cities) && cities.length > 0);
    if (!excluded.length) {
      return partial.length
        ? `已限制 ${partial.length} 个省份的部分城市（详见产品编辑页）`
        : '全国可发';
    }
    if (excluded.length <= 6 && partial.length === 0) {
      const names = excluded.map((p) => p.name).filter(Boolean);
      return `全国大部分地区可发（${names.join('、')}除外）`;
    }
    return `已限制 ${excluded.length} 个省份${partial.length ? `、${partial.length} 个省份部分城市` : ''}（详见产品编辑页）`;
  }

  return entries
    .map(([pcode, cities]) => {
      const pname = regionName(pcode) || pcode;
      const list = Array.isArray(cities) ? cities : [];
      if (!list.length) return pname; // 全省
      const names = list.map((c) => regionName(String(c)) || String(c)).filter(Boolean);
      return names.length ? `${pname}(${names.join('、')})` : pname;
    })
    .join('，');
}
