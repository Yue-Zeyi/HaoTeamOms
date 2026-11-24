type TargetContext = '_self' | '_parent' | '_blank' | '_top';

export const openWindow = (
  url: string,
  opts?: { target?: TargetContext; [key: string]: any }
) => {
  const { target = '_blank', ...others } = opts || {};
  window.open(
    url,
    target,
    Object.entries(others)
      .reduce((preValue: string[], curValue) => {
        const [key, value] = curValue;
        return [...preValue, `${key}=${value}`];
      }, [])
      .join(',')
  );
};

export const regexUrl = new RegExp(
  '^(?!mailto:)(?:(?:http|https|ftp)://)(?:\\S+(?::\\S*)?@)?(?:(?:(?:[1-9]\\d?|1\\d\\d|2[01]\\d|22[0-3])(?:\\.(?:1?\\d{1,2}|2[0-4]\\d|25[0-5])){2}(?:\\.(?:[0-9]\\d?|1\\d\\d|2[0-4]\\d|25[0-4]))|(?:(?:[a-z\\u00a1-\\uffff0-9]+-?)*[a-z\\u00a1-\\uffff0-9]+)(?:\\.(?:[a-z\\u00a1-\\uffff0-9]+-?)*[a-z\\u00a1-\\uffff0-9]+)*(?:\\.(?:[a-z\\u00a1-\\uffff]{2,})))|localhost)(?::\\d{2,5})?(?:(/|\\?|#)[^\\s]*)?$',
  'i'
);


/**
 * 金额格式化（按量级自动缩写）
 *
 * 后台列表与看板里金额位数会一直增长（¥110111.00 已占 10 个字符），
 * 窄列里容易挤爆布局，所以超过 1w 就开始缩写：
 *
 *   0 ~ 9999.99         → 原样保留两位小数      1234.5   → "1234.50"
 *   1w  ~ 9999w         → 万，最多两位小数      12345.67 → "1.23w"
 *   1亿 及以上          → 亿，最多两位小数      123456789 → "1.23亿"
 *
 * 说明：故意不用「万」字而用 w —— 中文列表里 w 更省宽度，且与运营习惯一致。
 *
 * @param v      金额（字符串/数字/空值）
 * @param opts.prefix  货币符号，默认 '¥'；传 '' 只返回数字部分
 * @param opts.digits  小数位上限，默认 2
 * @param opts.full    为 true 时强制返回完整数字（详情页、tooltip 用）
 */
export function moneyShort(
  v: number | string | null | undefined,
  opts: { prefix?: string; digits?: number; full?: boolean } = {},
): string {
  const { prefix = '¥', digits = 2, full = false } = opts;
  const n = Number(v ?? 0);
  if (!Number.isFinite(n)) return `${prefix}0.00`;

  const sign = n < 0 ? '-' : '';
  const abs = Math.abs(n);

  // 去掉末尾多余的 0：1.20 → 1.2，2.00 → 2
  const trim = (num: number) => {
    const s = num.toFixed(digits);
    return s.includes('.') ? s.replace(/\.?0+$/, '') : s;
  };

  if (full || abs < 10000) {
    // 去掉无意义的尾零：125.00 → 125，19.90 → 19.9（金融场景可用 full 强制两位）
    return `${sign}${prefix}${full ? abs.toFixed(2) : trim(abs)}`;
  }
  // 用 w 表示时会四舍五入到两位，若结果达到 10000w 说明该进位成「亿」，
  // 否则会出现 99999999 → "10000w" 这种既不准确也不好看的结果
  if (abs < 99995000) {
    return `${sign}${prefix}${trim(abs / 10000)}w`;
  }
  return `${sign}${prefix}${trim(abs / 100000000)}亿`;
}

/** 计数缩写（订单量、销量等）：12345 → 1.23w */
export function numShort(v: number | string | null | undefined, digits = 2): string {
  const n = Number(v ?? 0);
  if (!Number.isFinite(n)) return '0';
  const abs = Math.abs(n);
  const sign = n < 0 ? '-' : '';
  const trim = (num: number) => {
    const s = num.toFixed(digits);
    return s.includes('.') ? s.replace(/\.?0+$/, '') : s;
  };
  if (abs < 10000) return `${sign}${Math.round(abs) === abs ? abs : trim(abs)}`;
  if (abs < 99995000) return `${sign}${trim(abs / 10000)}w`;
  return `${sign}${trim(abs / 100000000)}亿`;
}

export default null;
