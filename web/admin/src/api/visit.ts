import axios from 'axios';

/** 页面访问计数（日聚合后的汇总） */
export interface VisitSummary {
  home_pv: number;
  product_pv: number;
  order_pv: number;
  pay_pv: number;
  result_pv: number;
  home_to_product: number;
  product_to_order: number;
  order_to_pay: number;
  order_to_result: number;
  pay_to_result: number;
  /** 五个页面访问之和（后端计算） */
  total_pv: number;
}

export interface VisitTrendPoint extends VisitSummary {
  date: string;
}

export interface VisitOverview {
  scope: 'all' | 'own';
  start: string;
  end: string;
  summary: VisitSummary;
  trend: VisitTrendPoint[];
}

export interface VisitDimensionRow extends VisitSummary {
  dimension_id: number;
  /** product */
  title?: string;
  product_type?: string;
  operator?: string;
  /** shop_user / channel */
  name?: string;
  username?: string;
  shop_code?: string;
  code?: string;
  status?: number | null;
}

export interface VisitDimensionResult {
  list: VisitDimensionRow[];
  total: number;
  page: number;
  pageSize: number;
}

/** 访问统计概览（KPI + 日趋势） */
export function getVisitOverview(params: { start: string; end: string }) {
  return axios.get<VisitOverview>('/admin/visit/overview', { params });
}

/** 访问统计维度明细（产品 / 店铺用户 / 销售渠道） */
export function getVisitDimensions(params: {
  type: 'product' | 'shop_user' | 'channel';
  start: string;
  end: string;
  keyword?: string;
  sort?: string;
  order?: 'asc' | 'desc';
  page?: number;
  pageSize?: number;
}) {
  return axios.get<VisitDimensionResult>('/admin/visit/dimensions', { params });
}
