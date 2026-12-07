import { regionName, regionsSync } from '@/utils/region';

export interface DisplayProduct {
  id?: number;
  product_type?: string;
  title?: string;
  subtitle?: string;
  operator?: string | null;
  supported_operators?: string[];
  cover_img?: string | null;
  monthly_fee?: number | string | null;
  data_general?: string | null;
  data_directional?: string | null;
  broadband_rate?: string | null;
  broadband_extra?: string | null;
  is_converged?: number | string | null;
  voice_minutes?: string | null;
  contract_period?: string | null;
  delivery_method?: string | null;
  age_min?: number | null;
  age_max?: number | null;
  location_desc?: string | null;
  service_regions?: Record<string, unknown> | null;
  sale_price?: number | string | null;
  selling_points?: string[];
  activation_desc?: string | null;
  first_charge_desc?: string | null;
  delivery_desc?: string | null;
  detail_content?: string | null;
  tariff_desc?: string | null;
  has_detail_content?: boolean;
}

export interface PosterTheme {
  key: string;
  name: string;
  bg1: string;
  bg2: string;
  accent: string;
  accentSoft: string;
  gold: string;
  goldText: string;
}

const THEMES: Record<string, PosterTheme> = {
  mobile: { key: 'mobile', name: '中国移动', bg1: '#1e7fe0', bg2: '#0a4f9e', accent: '#0b63d6', accentSoft: '#e9f3ff', gold: '#ffd166', goldText: '#5b3b00' },
  unicom: { key: 'unicom', name: '中国联通', bg1: '#e93535', bg2: '#b40000', accent: '#e60012', accentSoft: '#fff0f0', gold: '#ffd166', goldText: '#5b3b00' },
  telecom: { key: 'telecom', name: '中国电信', bg1: '#2478d4', bg2: '#0b4b9e', accent: '#1266c9', accentSoft: '#eaf3ff', gold: '#ffd166', goldText: '#5b3b00' },
  broadcast: { key: 'broadcast', name: '中国广电', bg1: '#1aa364', bg2: '#067a43', accent: '#0a8f52', accentSoft: '#e8f7ef', gold: '#ffd166', goldText: '#5b3b00' },
  device: { key: 'device', name: '设备', bg1: '#3b4a63', bg2: '#182235', accent: '#2f5f9e', accentSoft: '#edf3fb', gold: '#ffd166', goldText: '#5b3b00' },
  default: { key: 'default', name: '号卡', bg1: '#2f3d5c', bg2: '#182235', accent: '#2f5f9e', accentSoft: '#edf3fb', gold: '#ffd166', goldText: '#5b3b00' },
};

const OPERATOR_NAMES: Record<string, string> = {
  mobile: '中国移动',
  unicom: '中国联通',
  telecom: '中国电信',
  broadcast: '中国广电',
};

const clean = (value: unknown): string => String(value ?? '').replace(/\s+/g, ' ').trim();

const firstValue = (...values: unknown[]): string => {
  for (const value of values) {
    const text = clean(value);
    if (text !== '') return text;
  }
  return '';
};

export const isDevice = (p: DisplayProduct): boolean => String(p.product_type ?? '') === 'device';
export const isBroadband = (p: DisplayProduct): boolean => String(p.product_type ?? '') === 'broadband';
export const isConvergedBroadband = (p: DisplayProduct): boolean => isBroadband(p) && Number(p.is_converged) === 1;

export function operatorKey(p: DisplayProduct): string {
  const value = clean(p.operator).toLowerCase();
  if (value && THEMES[value]) return value;
  const supported = (p.supported_operators ?? []).map((v) => String(v).toLowerCase());
  return supported.find((v) => THEMES[v]) ?? 'default';
}

export function operatorName(p: DisplayProduct): string {
  const key = operatorKey(p);
  if (key !== 'default') return THEMES[key].name;
  return isDevice(p) ? '设备' : '号卡';
}

export function themeOf(p: DisplayProduct): PosterTheme {
  return THEMES[operatorKey(p)] ?? THEMES.default;
}

export function plainText(value: unknown): string {
  const raw = String(value ?? '');
  if (raw === '') return '';
  return raw
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/(p|div|li|tr)>/gi, '\n')
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&quot;/gi, '"')
    .replace(/&#39;/gi, "'")
    .replace(/\r\n?/g, '\n')
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')
    .join('\n')
    .trim();
}

export function lineItems(value: unknown, max = 6): string[] {
  const text = plainText(value);
  if (text === '') return [];
  return text.split('\n').map((v) => v.trim()).filter(Boolean).slice(0, max);
}

const numText = (value: unknown): string => {
  const n = Number(value);
  if (!Number.isFinite(n) || n <= 0) return '';
  return n.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
};

export function monthlyText(p: DisplayProduct): string {
  const n = numText(p.monthly_fee);
  return n === '' ? '—' : `${n}元/月`;
}

export function broadbandRateText(p: DisplayProduct): string {
  const direct = clean(p.broadband_rate);
  if (direct !== '') return direct;
  // 历史宽带把速率放在 data_general；融合宽带的 data_general 是手机流量，不能再用
  if (!isConvergedBroadband(p)) {
    const legacy = clean(p.data_general);
    if (legacy !== '') return legacy;
  }
  const text = `${clean(p.title)} ${clean(p.subtitle)}`;
  const match = text.match(/(\d+(?:\.\d+)?)\s*M(?![a-zA-Z]*B)/i);
  if (match) return `${match[1]}M`;
  if (/千兆/.test(text)) return '1000M';
  if (/百兆/.test(text)) return '100M';
  return '—';
}

export function generalText(p: DisplayProduct): string {
  const value = clean(p.data_general);
  if (value !== '') return value;
  return isBroadband(p) ? broadbandRateText(p) : '0G';
}

export function directionalText(p: DisplayProduct): string {
  const value = clean(p.data_directional);
  return value === '' ? '0G' : value;
}

export function voiceText(p: DisplayProduct): string {
  const value = clean(p.voice_minutes);
  return value === '' ? '—' : value;
}

export function ageText(p: DisplayProduct): string {
  const min = Number(p.age_min);
  const max = Number(p.age_max);
  const hasMin = Number.isFinite(min) && min > 0;
  const hasMax = Number.isFinite(max) && max > 0;
  if (hasMin && hasMax) return `${min}-${max}周岁`;
  if (hasMin) return `${min}周岁起`;
  if (hasMax) return `${max}周岁以下`;
  return '';
}

interface DataPart { num: number; unit: string }

function parseData(value: unknown): DataPart | null {
  const text = clean(value).toUpperCase().replace(/\s+/g, '');
  const match = text.match(/([\d.]+)\s*(TB|GB|G|MB|M)/);
  if (!match) return null;
  const num = Number(match[1]);
  if (!Number.isFinite(num)) return null;
  let unit = match[2];
  if (unit === 'GB') unit = 'G';
  if (unit === 'MB') unit = 'M';
  return { num, unit };
}

export function totalData(p: DisplayProduct): { value: string; unit: string; label: string } {
  if (isDevice(p)) return { value: '实物商品', unit: '', label: '正规渠道发货' };
  if (isBroadband(p)) {
    const rate = broadbandRateText(p);
    const match = rate.match(/([\d.]+)\s*([A-Za-z]+)?/);
    if (!match) return { value: '—', unit: '', label: '宽带速率' };
    return { value: match[1], unit: (match[2] || 'M').toUpperCase(), label: '宽带速率' };
  }
  const general = parseData(p.data_general);
  const directional = parseData(p.data_directional);
  let value = general?.num ?? 0;
  let unit = general?.unit ?? 'G';
  if (directional && directional.num > 0 && directional.unit === unit) {
    value += directional.num;
  }
  if (value <= 0) {
    const fallback = firstValue(p.data_general, p.data_directional);
    if (fallback === '') return { value: '—', unit: '', label: '总流量' };
    const parsed = parseData(fallback);
    return { value: parsed ? numText(parsed.num) : fallback, unit: parsed?.unit ?? '', label: '总流量' };
  }
  return { value: numText(value), unit, label: '总流量' };
}

export function firstChargeBadge(p: DisplayProduct): string {
  const desc = plainText(p.first_charge_desc);
  if (desc === '') return '';
  const match = desc.match(/(?:首充|预存|充值)\s*(\d{2,5})\s*元?/);
  if (match) return `首充${match[1]}享优惠`;
  return '首充享优惠';
}

export function regionText(p: DisplayProduct): string {
  const desc = clean(p.location_desc);
  if (desc !== '') return desc;
  const regions = p.service_regions;
  if (regions && typeof regions === 'object' && Object.keys(regions).length > 0) {
    return '部分省份限发';
  }
  return '全国';
}

export function tariffSummary(p: DisplayProduct): string {
  const subtitle = clean(p.subtitle);
  if (subtitle !== '') return subtitle;
  const monthly = numText(p.monthly_fee);
  const parts: string[] = [];
  if (monthly !== '') parts.push(`${monthly}元`);
  if (isBroadband(p)) {
    const rate = broadbandRateText(p);
    if (rate !== '—') parts.push(rate);
    if (isConvergedBroadband(p)) {
      const flow = generalText(p);
      if (flow !== '0G' && flow !== '—') parts.push(`${flow}通用`);
      const voice = voiceText(p);
      if (voice !== '—') parts.push(voice);
    }
  } else {
    const general = generalText(p);
    const voice = voiceText(p);
    if (general !== '') parts.push(`${general}通用`);
    if (voice !== '' && voice !== '—') parts.push(voice);
  }
  return parts.join(' ') || '以实际受理说明为准';
}

function regionCityNames(value: unknown): string[] {
  if (!Array.isArray(value)) return [];
  return value.map((code) => String(code)).filter((code) => code !== '');
}

/**
 * location_desc 是否真的在描述配送范围
 *
 * 上游归属地说明可能是「随机」「收货地」这类无效值，不能直接当配送范围展示；
 * 只有命中区划名、或带「仅发 / 限发 / 禁发」等限制词时才采用。
 */
function isRegionDescription(text: string, regions: Array<{ name: string; children?: Array<{ name: string }> }>): boolean {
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
 * 详情图「发货 / 禁发地区」文案
 *
 * service_regions 是**可发省份白名单**（空 = 全国）：
 *   1 个省          → 仅发某省（部分城市时列出前 5 个城市）
 *   2~3 个省        → 仅发 A、B、C
 *   4 个省及以上    → 反推禁发省份：最多列 5 个，超出补「其他地区以运营商审核为准」
 */
export function detailRegionRow(p: DisplayProduct): { label: string; value: string } {
  const entries = p.service_regions && typeof p.service_regions === 'object'
    ? Object.entries(p.service_regions as Record<string, unknown>).filter(([code]) => /^\d{6}$/.test(code))
    : [];

  if (entries.length === 0) {
    // 结构化可发地区为空时，退回上游归属地说明（如「成都」）；「随机」这类无效值忽略
    const desc = clean(p.location_desc);
    return {
      label: '发货地区',
      value: desc !== '' && isRegionDescription(desc, regionsSync()) ? desc : '全国可发',
    };
  }

  const provinces = regionsSync().map((r) => String(r.code)).filter(Boolean);
  const nameOf = (code: string) => regionName(code) || code;
  const allowed = new Set(entries.map(([code]) => String(code)));

  // 地区数据还没加载：先给稳定兜底，加载完成后组件会重算
  if (provinces.length === 0) {
    if (entries.length === 1) {
      return { label: '发货地区', value: `仅发${nameOf(String(entries[0][0]))}` };
    }
    if (entries.length <= 3) {
      return { label: '发货地区', value: `仅发${entries.map(([code]) => nameOf(String(code))).join('、')}` };
    }
    return { label: '发货地区', value: '部分省份限发' };
  }

  // 白名单覆盖全部省份 = 全国可发
  if (provinces.every((code) => allowed.has(code))) {
    return { label: '发货地区', value: '全国可发' };
  }

  if (entries.length === 1) {
    const [code, cities] = entries[0];
    const province = nameOf(String(code));
    const cityCodes = regionCityNames(cities);
    if (cityCodes.length === 0) {
      return { label: '发货地区', value: `仅发${province}` };
    }
    const shown = cityCodes.slice(0, 5).map((city) => nameOf(city));
    const suffix = cityCodes.length > 5 ? '等' : '';
    return { label: '发货地区', value: `仅发${province}（${shown.join('、')}${suffix}）` };
  }

  if (entries.length <= 3) {
    const names = entries.map(([code]) => nameOf(String(code)));
    const partial = entries.some(([, cities]) => regionCityNames(cities).length > 0);
    return { label: '发货地区', value: `仅发${names.join('、')}${partial ? '（部分城市）' : ''}` };
  }

  const forbidden = provinces.filter((code) => !allowed.has(code)).map(nameOf);
  if (forbidden.length === 0) {
    return { label: '发货地区', value: '全国大部分地区可发' };
  }
  const shown = forbidden.slice(0, 5).join('、');
  return {
    label: '禁发地区',
    value: forbidden.length > 5 ? `${shown}，其他地区以运营商审核为准` : shown,
  };
}

export function detailInfoRows(p: DisplayProduct): Array<{ label: string; value: string }> {
  const rows = [
    { label: isBroadband(p) ? '安装方式' : '配送方式', value: (isBroadband(p) && !isConvergedBroadband(p)) ? '' : clean(p.delivery_method) },
    { label: '办理年龄', value: ageText(p) },
    detailRegionRow(p),
    { label: '套餐合约', value: clean(p.contract_period) },
    { label: '附加说明', value: isBroadband(p) ? clean(p.broadband_extra) : '' },
  ];
  return rows.filter((row) => row.value !== '');
}

export interface TariffContent {
  originalPlan: string;
  lines: string[];
  summary: string;
  extraTips: string[];
}

function toLines(value: unknown, max: number): string[] {
  if (Array.isArray(value)) {
    return value.map((v) => clean(v)).filter(Boolean).slice(0, max);
  }
  return lineItems(value, max);
}

export function tariffContent(p: DisplayProduct): TariffContent {
  const raw = String(p.tariff_desc ?? '').trim();
  if (raw.startsWith('{')) {
    try {
      const data = JSON.parse(raw) as Record<string, unknown>;
      if (data && typeof data === 'object') {
        return {
          originalPlan: clean(data.original_plan),
          lines: toLines(data.lines, 20),
          summary: clean(data.summary),
          extraTips: toLines(data.extra_tips, 10),
        };
      }
    } catch {
      /* 兼容历史纯文本 */
    }
  }
  return { originalPlan: '', lines: lineItems(raw, 20), summary: '', extraTips: [] };
}

export function tariffLines(p: DisplayProduct): string[] {
  return tariffContent(p).lines;
}
