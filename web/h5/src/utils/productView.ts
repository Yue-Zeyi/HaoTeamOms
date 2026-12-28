import { summarizeServiceRegions, type RegionNode, type ServiceRegionSummary } from './region';

/** C 端产品展示模型：列表 / 详情 / 下单页共用，禁止各页面重复实现字段文案 */
export type ProductLike = Record<string, any>;

export function stripHtmlText(html: unknown, max = 0): string {
  const text = String(html ?? '')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  if (max > 0 && text.length > max) return `${text.slice(0, max)}…`;
  return text;
}

export function isBroadbandProduct(p: ProductLike | null | undefined): boolean {
  return p?.product_type === 'broadband';
}

export function isDeviceProduct(p: ProductLike | null | undefined): boolean {
  return p?.product_type === 'device';
}

export const OPERATOR_NAMES: Record<string, string> = {
  mobile: '移动',
  unicom: '联通',
  telecom: '电信',
  broadcast: '广电',
};

/** 设备支持运营商：移动 / 联通 / 电信；不适用返回空串 */
export function productSupportedOperatorsText(p: ProductLike | null | undefined): string {
  const list = Array.isArray(p?.supported_operators) ? p?.supported_operators : [];
  return list
    .map((v: string) => OPERATOR_NAMES[v] || '')
    .filter(Boolean)
    .join(' / ');
}

export function productAgeText(p: ProductLike | null | undefined): string {
  const min = Number(p?.age_min ?? 0);
  const max = Number(p?.age_max ?? 0);
  if (min > 0 && max > 0) return `${min}-${max}周岁`;
  if (min > 0) return `${min}周岁起`;
  if (max > 0) return `${max}周岁内`;
  return '';
}

export function productDeliveryText(p: ProductLike | null | undefined): string {
  const v = String(p?.delivery_method ?? '').trim();
  return v || '—';
}

export function productLocationText(p: ProductLike | null | undefined): string {
  const v = String(p?.location_desc ?? '').trim();
  return v || '—';
}

export function productFirstChargeHtml(p: ProductLike | null | undefined): string {
  return String(p?.first_charge_desc ?? '').trim();
}

export function productFirstChargeText(p: ProductLike | null | undefined, max = 0): string {
  return stripHtmlText(p?.first_charge_desc, max) || '无强制要求';
}

/** 宽带付费方式：0包月 1包年（非宽带恒为 0） */
export function productBroadbandPaymentModel(p: ProductLike | null | undefined): number {
  return isBroadbandProduct(p) && Number(p?.broadband_payment_model ?? 0) === 1 ? 1 : 0;
}

/** 资费标签：宽带包年为「年费」，其余为「月租」 */
export function productPriceLabel(p: ProductLike | null | undefined): string {
  return productBroadbandPaymentModel(p) === 1 ? '年费' : '月租';
}

/** 资费周期单位：年 / 月 */
export function productPricePeriod(p: ProductLike | null | undefined): string {
  return productBroadbandPaymentModel(p) === 1 ? '年' : '月';
}

export function productMonthlyText(p: ProductLike | null | undefined): string {
  const fee = String(p?.monthly_fee ?? '').trim();
  if (fee) {
    const n = Number(fee);
    if (!Number.isNaN(n)) return `¥${Number.isInteger(n) ? n : n.toFixed(2)}`;
    return fee;
  }
  const m = /(\d+(?:\.\d+)?)\s*元/.exec(`${p?.subtitle ?? ''} ${p?.title ?? ''}`);
  return m ? `¥${m[1]}` : '—';
}

export function productFlowText(p: ProductLike | null | undefined): string {
  const v = String(p?.data_general ?? '').trim();
  if (v) return v;
  const m = /(\d+(?:\.\d+)?)\s*G/i.exec(`${p?.subtitle ?? ''} ${p?.title ?? ''}`);
  return m ? `${m[1]}G` : '—';
}

export function productDirectionalText(p: ProductLike | null | undefined): string {
  const v = String(p?.data_directional ?? '').trim();
  if (v) return v;
  const m = `${p?.subtitle ?? ''} ${p?.title ?? ''}`.match(/定向\s*(\d+(?:\.\d+)?\s*[GT]B?)/i);
  return m ? m[1].replace(/\s+/g, '') : '—';
}

export function productVoiceText(p: ProductLike | null | undefined): string {
  const v = String(p?.voice_minutes ?? '').trim();
  if (v) return /^\d+(?:\.\d+)?$/.test(v) ? `${v}分钟` : v;
  const m = /(\d+)\s*分钟/.exec(`${p?.subtitle ?? ''} ${p?.title ?? ''}`);
  return m ? `${m[1]}分钟` : '—';
}

/** 宽带上行速率（如 20M），未配置返回空串 */
export function productBroadbandUpRateText(p: ProductLike | null | undefined): string {
  return String(p?.broadband_up_rate ?? '').trim();
}

/** 宽带安装/调测费，未配置或为 0 返回空串 */
export function productInstallCostText(p: ProductLike | null | undefined): string {
  const n = Number(p?.broadband_install_cost ?? 0);
  if (!Number.isFinite(n) || n <= 0) return '';
  return `${Number.isInteger(n) ? n : n.toFixed(2)}元`;
}

export function productBandwidthText(p: ProductLike | null | undefined): string {
  const v = String(p?.broadband_rate ?? '').trim();
  if (v) return v;
  // 历史宽带把速率放在 data_general；融合宽带的 data_general 是手机流量
  if (Number(p?.is_converged ?? 0) !== 1) {
    const legacy = String(p?.data_general ?? '').trim();
    if (legacy) return legacy;
  }
  const text = `${p?.title ?? ''} ${p?.subtitle ?? ''}`;
  const m = text.match(/(\d+)\s*M(?![a-zA-Z]*B)/i);
  if (m) return `${m[1]}M`;
  if (/千兆/.test(text)) return '1000M';
  if (/百兆/.test(text)) return '100M';
  return '—';
}

export function productRegionSummary(
  p: ProductLike | null | undefined,
  regions: RegionNode[]
): ServiceRegionSummary {
  return summarizeServiceRegions(
    (p?.service_regions ?? null) as Record<string, any[]> | null,
    regions
  );
}

export function buildProductView(p: ProductLike | null | undefined, regions: RegionNode[]) {
  return {
    isBroadband: isBroadbandProduct(p),
    isDevice: isDeviceProduct(p),
    supportedOperatorsText: productSupportedOperatorsText(p),
    ageText: productAgeText(p),
    deliveryText: productDeliveryText(p),
    locationText: productLocationText(p),
    firstChargeHtml: productFirstChargeHtml(p),
    firstChargeText: productFirstChargeText(p),
    monthlyText: productMonthlyText(p),
    priceLabel: productPriceLabel(p),
    pricePeriod: productPricePeriod(p),
    isAnnualBroadband: productBroadbandPaymentModel(p) === 1,
    flowText: productFlowText(p),
    directionalText: productDirectionalText(p),
    voiceText: productVoiceText(p),
    bandwidthText: productBandwidthText(p),
    upRateText: productBroadbandUpRateText(p),
    installCostText: productInstallCostText(p),
    regionSummary: productRegionSummary(p, regions),
  };
}
