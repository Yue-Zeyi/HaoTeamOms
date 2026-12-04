import axios from 'axios';

export interface DailyPoint {
  date: string;
  count: number;
}

export interface WorkbenchSummary {
  today: number;
  badges: Record<string, number>;
  total: number;
  product_total: number;
  product_on_sale: number;
  channel_total: number;
  commission_total: number;
  /** 今日收款（付费单已支付金额） */
  pay_amount_today?: number;
  /** 累计实收（付费单） */
  pay_amount_total?: number;
  /** 待支付订单数 */
  pay_pending?: number;
  /** 已支付订单数 */
  paid_count?: number;
}

export function getDailyTrend(days = 7) {
  return axios.get<DailyPoint[]>('/admin/stats/daily', { params: { days } });
}

export function getSummary() {
  return axios.get<WorkbenchSummary>('/admin/stats/summary');
}

// ---------- 数据概览（分层统计） ----------
export interface StatusCount { status: number; label: string; count: number }

/** 单个时间区间的统计 */
export interface PeriodStat {
  orders: number;
  paid: number;
  pushed: number;
  shipped: number;
  active: number;
  failed: number;
  critical: number;
  /** 上游漏斗基数（仅有渠道订单；设备/本地订单不计入） */
  upstream_orders: number;
  upstream_paid: number;
  upstream_shipped: number;
  upstream_active: number;
  /** 本地/设备订单履约 */
  local_orders: number;
  local_shipped: number;
  local_completed: number;
  pay_amount: number;
  commission: number;
  pay_rate: number;
  push_rate: number;
  ship_rate: number;
  active_rate: number;
  avg_amount: number;
}

export interface Growth {
  value: number;
  prev: number;
  rate: number;
  trend: 'up' | 'down' | 'flat';
}

export interface ChannelStat {
  id: number; name: string; code: string; status: number;
  orders: number; success: number; rate: number; commission: number; products: number;
}

export interface MonthPoint { month: string; label: string; orders: number; shipped: number; amount: number; commission: number }

export interface DayPoint { date: string; orders: number; shipped: number }

export interface ProductStats {
  total: number;
  on: number;
  off: number;
  /** 号卡：总数 / 上架 / 下架 */
  sim: number;
  sim_on: number;
  sim_off: number;
  /** 宽带：总数 / 上架 / 下架 */
  broadband: number;
  bb_on: number;
  bb_off: number;
  /** 设备：总数 / 上架 / 下架 */
  device: number;
  device_on: number;
  device_off: number;
}

export interface OverviewData {
  /** all=全站数据 / own=仅自己推广的数据 */
  scope?: 'all' | 'own';
  today: number;
  yesterday: number;
  todayRate: Growth;
  /** 今日已提交（status=2/3，已进运营商生产） */
  todaySubmitted: number;
  /** 昨日已提交 */
  yesterSubmitted: number;
  /** 已提交环比 */
  submittedRate: Growth;
  /** 今日 / 昨日 收款（按 pay_time 判定） */
  todayPay: number;
  yestPay: number;
  payRate: Growth;
  /** 今日 / 昨日 预估佣金（按 created_at 判定） */
  todayCommission: number;
  yestCommission: number;
  commissionRate: Growth;
  periods: {
    total: PeriodStat;
    year: PeriodStat;
    month: PeriodStat;
    lastMonth: PeriodStat;
  };
  compare: {
    month: { orders: Growth; pay_amount: Growth; commission: Growth };
    year: { orders: Growth; pay_amount: Growth; commission: Growth };
  };
  byStatus: StatusCount[];
  monthly: MonthPoint[];
  daily: DayPoint[];
  /** 产品数据（总数/号卡/宽带/上架/下架） */
  productStats: ProductStats;
  scale: Record<string, number>;
  upstream: { pushed: number; failed: number; pending: number; critical: number };
}

export function getOverview() {
  return axios.get<OverviewData>('/admin/stats/overview');
}

/** 分析抽屉的时间维度 */
export type RankPeriod = 'week' | 'month' | 'lastMonth' | 'year' | 'all';

export interface ProductRankRow {
  rank: number;
  product_id: number;
  title: string;
  cover: string;
  product_type: string;
  operator: number;
  monthly_fee: string;
  data_general: string;
  status: number;
  orders: number;
  submitted: number;
  shipped: number;
  active: number;
  amount: number;
  commission: number;
  share: number;
  push_rate: number;
  ship_rate: number;
  active_rate: number;
}

export interface ProductRankData {
  period: RankPeriod;
  periodLabel: string;
  list: ProductRankRow[];
  summary: {
    products: number; orders: number; submitted: number; shipped: number;
    active: number; amount: number; commission: number;
  };
}

/** 产品销量排行（抽屉） */
export function getProductRank(period: RankPeriod) {
  return axios.get<never, { code: number; msg: string; data: ProductRankData }>(
    '/admin/stats/productRank',
    { params: { period } },
  );
}

export interface ChannelAnalysisRow {
  id: number;
  code: string;
  name: string;
  status: number;
  products: number;
  orders: number;
  submitted: number;
  shipped: number;
  active: number;
  failed: number;
  amount: number;
  commission: number;
  calls: number;
  share: number;
  push_rate: number;
  ship_rate: number;
  active_rate: number;
  fail_rate: number;
  avg_amount: number;
}

export interface ChannelAnalysisData {
  period: RankPeriod;
  periodLabel: string;
  list: ChannelAnalysisRow[];
  summary: {
    channels: number; channelsOn: number; products: number; orders: number;
    submitted: number; shipped: number; active: number; failed: number;
    amount: number; commission: number; calls: number;
    push_rate: number; ship_rate: number; active_rate: number;
  };
}

/** 上游渠道数据分析（抽屉） */
export function getChannelAnalysis(period: RankPeriod) {
  return axios.get<never, { code: number; msg: string; data: ChannelAnalysisData }>(
    '/admin/stats/channelAnalysis',
    { params: { period } },
  );
}
