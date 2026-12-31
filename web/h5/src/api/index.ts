import axios from 'axios';

/** 后端统一响应信封 */
export interface HttpResponse<T = unknown> {
  code: number;
  msg: string;
  data: T;
}

// C 端接口不走 token；code != 0 统一抛错由页面 catch 提示
const http = axios.create({ baseURL: '', timeout: 20000 });
http.interceptors.response.use(
  (resp) => {
    const res = resp.data as HttpResponse;
    if (res.code !== 0) {
      const err = new Error(res.msg || '请求失败') as Error & { code?: number; data?: any };
      err.code = res.code;
      err.data = res.data;
      return Promise.reject(err);
    }
    return res;
  },
  (err) => {
    const res = err?.response?.data;
    if (res && typeof res.code === 'number') {
      const e = new Error(res.msg || '请求失败') as Error & { code?: number; data?: any };
      e.code = res.code;
      e.data = res.data;
      return Promise.reject(e);
    }
    const msg = err?.response?.data?.msg || err?.message || '网络请求失败';
    return Promise.reject(new Error(msg));
  },
);

export interface SiteConfig {
  site_name?: string;
  site_logo?: string;
  site_contact?: string;
  site_service_qr?: string;
  site_url?: string;
  h5_slogan?: string;
  h5_notice?: string;
  h5_footer?: string;
  /** ICP 备案号（点击跳工信部备案系统） */
  site_icp?: string;
  /** 在售产品数（后端真实统计） */
  product_count?: number;
  /** 查单验证配置（enabled=true 时查单需短信验证） */
  order_query?: {
    enabled: boolean;
    token_days: number;
    sms_available: boolean;
  };
  /** 未支付订单支付窗口（分钟） */
  pay_timeout_minutes?: number;
  /** 微信分享卡片（仅展示开关与文案，不含密钥） */
  wechat_share?: {
    enabled: boolean;
    title: string;
    desc: string;
    image: string;
  };
  /** 地址智能识别开关 */
  address_parse_enabled?: boolean;
  /** 店铺主人名字（后端按店铺标识码解析） */
  shop_owner_name?: string;
  /** 店铺标识码 */
  shop_owner_code?: string;
  /**
   * 办理材料示例图（系统级统一配置）
   * 三照全站一致；custom 是自定义照片的系统默认，产品未配时兜底
   */
  photo_demo?: {
    front: string;
    back: string;
    hand: string;
    custom: string;
  };
}

declare global {
  interface Window {
    __SITE_CONFIG__?: SiteConfig;
  }
}


/** 店铺入口验证：成功后后端设置 HttpOnly 店铺会话 Cookie；wct 为客户专属链接 token */
export function verifyEntry(shop: string, channel = '', wct = '') {
  return http.get<never, HttpResponse<{
    shop: string; channel: string; owner_name: string; owner_code: string; expires_at: string;
    customer?: { id: number; name: string } | null;
  }>>(
    '/h5/entry/verify',
    { params: { shop, channel: channel || undefined, wct: wct || undefined } },
  );
}

/**
 * 拉取站点配置
 * @param shopCode 店铺标识码（接口参数 u）；传了就返回该用户的店铺信息，
 *                 未配置的项由后端自动回落主系统
 */
export async function fetchSiteConfig(shopCode?: string): Promise<SiteConfig | null> {
  try {
    const res = await http.get<never, HttpResponse<SiteConfig>>('/h5/config', {
      params: shopCode ? { u: shopCode } : undefined,
    });
    return res.data;
  } catch {
    return null;
  }
}

export interface IpLocationResult {
  province: string;
  city: string;
}

/** 按网络 IP 推荐收货地（失败返回空省/市，前端保持全国） */
export async function fetchIpLocation(): Promise<IpLocationResult | null> {
  try {
    const res = await http.get<never, HttpResponse<IpLocationResult>>('/h5/config/ipLocation');
    const data = res.data;
    return data && data.province ? data : null;
  } catch {
    return null;
  }
}

export interface ProductSpec {
  id: number;
  spec_name: string;
  spec_desc: string | null;
  status: number;
  sort: number;
  /** 规格跳转链接（办理方式为跳转时优先使用，留空沿用商品链接） */
  redirect_url?: string | null;
}

export interface ProductCard {
  id: number;
  /** 1=上架 2=下架（下架仅可查看详情，不能下单） */
  status?: number;
  /** 店铺隐藏：1 仅通过分享链接访问（不参与列表/搜索/SEO） */
  hide_in_shop?: number;
  product_type: string;
  title: string;
  subtitle: string;
  selling_points: string[];
  operator: string | null;
  supported_operators: string[];
  cover_img: string | null;
  monthly_fee: string | null;
  data_general: string | null;
  data_directional: string | null;
  voice_minutes: string | null;
  is_converged: number;
  broadband_rate: string | null;
  broadband_up_rate?: string | null;
  broadband_extra: string | null;
  broadband_install_cost?: number | null;
  broadband_payment_model: number;
  contract_period: string | null;
  delivery_method: string | null;
  age_min: number | null;
  age_max: number | null;
  sold_count: number;
  location_desc: string | null;
  /** 商品价格（0 = 免费） */
  sale_price: number;
  need_select_number: number;
  need_idcard_photos: number;
  need_photo4: number;
  verify_mode: number;
  /** 启用中的套餐规格数（>0 表示多规格商品） */
  spec_count?: number;
  /** 启用中的套餐规格列表（列表页展示套餐信息） */
  specs?: Array<{ id: number; spec_name: string; spec_desc?: string | null }>;
  /** 办理方式：0 系统内下单 / 1 直接跳转外链 / 2 下单后跳转外链 */
  service_mode?: number;
  /** 跳转链接（办理方式为 1/2 时使用） */
  redirect_url?: string | null;
}

export interface ProductDetail extends ProductCard {
  /** 可选套餐规格（商品配置了规格时下单必须携带 spec_id） */
  specs?: ProductSpec[];
  activation_desc: string | null;
  first_charge_desc: string | null;
  delivery_desc: string | null;
  photo4_title: string | null;
  photo4_prompt: string | null;
  /** 自定义照片示例图（产品级；留空用系统默认 photo_demo.custom） */
  photo4_demo?: string;
  /** 三照示例图（系统统一配置下发，产品无关） */
  demo_front?: string;
  demo_back?: string;
  demo_hand?: string;
  service_regions: Record<string, any[]> | null;
  /** 详情图文 HTML */
  detail_content: string;
  /** 详情图文是否有实际内容（文字/图片/表格） */
  has_detail_content?: boolean;
  /** 资费说明（详情模板专用纯文本） */
  tariff_desc?: string;
  /** 进入详情页弹窗提示 HTML（留空不显示） */
  popup_content?: string;
}

export interface ProductListQuery {
  page?: number;
  pageSize?: number;
  operator?: string;
  productType?: string;
  keyword?: string;
  /** 是否付费：free=免费申领 / paid=需要付费 */
  payType?: string;
  /** 照片需求：none / single / three / four */
  photoRequirement?: string;
  /** 是否选号：1=可选号 / 0=随机分配 */
  selectNumber?: string;
  /** 月租范围（元） */
  monthlyMin?: string;
  monthlyMax?: string;
  /** 通用流量范围（GB） */
  dataMin?: string;
  dataMax?: string;
  /** 适用年龄（岁） */
  age?: string;
  /** 宽带付费方式：0 包月 / 1 包年 */
  broadbandPaymentModel?: string;
  /** 宽带类型：0 单宽 / 1 融合 */
  isConverged?: string;
  /** 宽带速率下限（M） */
  broadbandRateMin?: string;
  /** 宽带安装费：free 免安装费 / paid 有安装费 */
  installFee?: string;
  /** 售价范围（设备等，元） */
  priceMin?: string;
  priceMax?: string;
  /** 综合 default / 最新 new / 资费 price / 流量 data / 速率 rate */
  sort?: string;
  province?: string;
  city?: string;
}

export function getProductList(params: ProductListQuery = {}) {
  return http.get<
    never,
    HttpResponse<{
      list: ProductCard[];
      total: number;
      page: number;
      typeCounts?: Record<string, number>;
    }>
  >(
    '/h5/product/list',
    { params: { pageSize: 10, ...params } },
  );
}

export function getProductDetail(id: number | string) {
  return http.get<never, HttpResponse<ProductDetail>>('/h5/product/detail', { params: { id } });
}

/* ---------------- AI 选卡 ---------------- */

export interface AiCardStatus {
  enabled: boolean;
  greeting: string;
  max_turns: number;
  max_products: number;
}

export interface AiChatProduct {
  id: number;
  title: string;
  cover_img: string;
  product_type: string;
  operator: string;
  operator_label?: string;
  monthly_fee: string | null;
  data_general: string;
  data_directional: string;
  voice_minutes: string;
  contract_period: string;
  sale_price: number;
  selling_points: string[];
  age_min: number | null;
  age_max: number | null;
  broadband_rate?: string | null;
  broadband_up_rate?: string | null;
  broadband_extra?: string | null;
  broadband_install_cost?: number | null;
  broadband_payment_model?: number;
  is_converged?: number;
  status: number;
}

export interface AiChatMessage {
  role: 'user' | 'assistant';
  content: string;
}

export interface AiChatContext {
  current_product_id?: number;
  focus_product_id?: number;
  last_recommended_ids?: number[];
}

export function getAiCardStatus() {
  return http.get<never, HttpResponse<AiCardStatus>>('/h5/ai/status');
}

export function aiCardChat(payload: {
  messages: AiChatMessage[];
  context?: AiChatContext;
  profile?: { province?: string; city?: string; age?: number };
}) {
  return http.post<never, HttpResponse<{
    reply: string;
    products: AiChatProduct[];
    need_human: boolean;
  }>>('/h5/ai/chat', payload);
}

export function getNumbers(productId: number | string, province: string, city: string, page = 1, search = '') {
  return http.get<never, HttpResponse<{ list: string[]; page: number }>>('/h5/number/list', {
    params: { productId, province, city, page, search },
  });
}

export function uploadImage(file: File) {
  const form = new FormData();
  form.append('file', file);
  return http.post<never, HttpResponse<{
    token: string;
    /** 可直接展示的预览地址（本地相对路径或云端完整 URL） */
    preview: string;
    /** 原始存储地址，调试用 */
    path?: string;
    size?: number;
  }>>('/h5/upload/image', form, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
}

/* ---------------- 订单材料照片（客户专属链接） ---------------- */

export interface OrderPhotoRequirement {
  key: string;
  label: string;
  required: boolean;
  hint: string;
  demo: string;
  uploaded: boolean;
}

export interface OrderPhotoInfo {
  order_no: string;
  product_title: string;
  receiver_name: string;
  receiver_phone: string;
  status_text: string;
  expires_at: string;
  last_at: string;
  submit_count: number;
  requirements: OrderPhotoRequirement[];
  contact: string;
  site_name: string;
}

export function getOrderPhotoInfo(token: string) {
  return http.get<never, HttpResponse<OrderPhotoInfo>>('/h5/photo/info', {
    params: { token },
  });
}

/** 通过订单链接上传一张临时照片（token 用于校验链接，避免裸上传接口被刷） */
export function uploadOrderPhotoForLink(token: string, file: File) {
  const form = new FormData();
  form.append('token', token);
  form.append('file', file);
  return http.post<never, HttpResponse<{
    token: string;
    preview: string;
    path?: string;
    size?: number;
  }>>('/h5/photo/upload', form, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
}

export function submitOrderPhotos(token: string, photos: Record<string, string>) {
  return http.post<never, HttpResponse<{ ok: boolean }>>('/h5/photo/submit', {
    token,
    photos,
  });
}

export interface OrderSubmitInput {
  product_id: number;
  /** 所选套餐规格（多规格商品必填） */
  spec_id?: number;
  receiver_name: string;
  receiver_phone: string;
  receiver_idcard: string;
  receiver_province: string;
  receiver_city: string;
  receiver_district: string;
  receiver_address: string;
  select_number?: string;
  photos?: Record<string, string>;
  source?: string;
  sms_code?: string;
  verify_token?: string;
  captcha_token?: string;
}

export interface SubmitResult {
  order_no: string;
  order_id?: number;
  spec_id?: number | null;
  status: number;
  statusText: string;
  need_pay: boolean;
  pay_amount: number;
  /** 单订单访问令牌：支付接口凭它访问 */
  order_token?: string;
  order_token_expires_at?: string;
  /** 办理方式与快照跳转链接（下单后跳转模式使用） */
  service_mode?: number;
  redirect_url?: string | null;
  /** 查单凭证：开启查单验证时返回，前端存 localStorage */
  query_token?: string;
  query_token_expires_at?: string;
  msg: string;
}

export function submitOrder(data: OrderSubmitInput) {
  return http.post<never, HttpResponse<SubmitResult>>('/h5/order/submit', data);
}

export interface ParsedAddress {
  name: string;
  phone: string;
  idcard: string;
  idcard_invalid: boolean;
  province: string;
  city: string;
  district: string;
  address: string;
  province_code: string;
  city_code: string;
  district_code: string;
  confidence: 'high' | 'medium' | 'low';
  source: string;
  baidu_used: boolean;
  baidu_error: string;
  missing: string[];
  conflict: boolean;
  candidates: Array<{
    province: string; city: string; district: string;
    province_code: string; city_code: string; district_code: string;
  }>;
}

/** 粘贴收货信息，智能解析姓名/手机号/身份证/省市区/详址 */
export function parseAddress(text: string) {
  return http.post<never, HttpResponse<ParsedAddress>>('/h5/order/parseAddress', { text });
}

/**
 * 发送短信验证码
 * captchaToken：人机验证票据（见 utils/captcha.ts，PoW 无感获取）
 */
export function sendSmsCode(productId: number, mobile: string, captchaToken = '') {
  return http.post<never, HttpResponse<{ ok: boolean; ttl: number; msg: string }>>('/h5/verify/sendSms', {
    product_id: productId,
    mobile,
    captcha_token: captchaToken,
  });
}

/** 三要素核验 */
export function checkThree(productId: number, realName: string, idCard: string, mobile: string) {
  return http.post<never, HttpResponse<{ passed: boolean; token: string; msg: string }>>('/h5/verify/three', {
    product_id: productId,
    real_name: realName,
    id_card: idCard,
    mobile,
  });
}

// ---------- 支付 ----------
/** 对外支付方式：只有 alipay / wxpay 两个 */
export interface PayMethod {
  /** alipay | wxpay */
  code: string;
  name: string;
  icon: string;
  color: string;
  /** 实际通道：alipay / wxpay / epay */
  provider: string;
  scene: string;
  /** 通道展示名，如「易支付 · 跳转支付」 */
  providerText: string;
}

export interface PayOrderBrief {
  order_no: string;
  product_type?: string;
  pay_status: number;
  pay_amount: number;
  pay_method: string | null;
  pay_time: string | null;
}

/** 发起支付的返回（pay_type 决定前端如何渲染） */
export interface PayCreateResult {
  ok: boolean;
  method: string;
  channel: string;
  scene: string;
  provider: string;
  /** redirect=跳转 | qrcode=展示二维码 | jsapi=调起微信 | app=原生App | paid_sync=已同步支付 | html */
  pay_type: 'redirect' | 'qrcode' | 'jsapi' | 'app' | 'paid_sync' | 'html';
  pay_url?: string;
  qr_content?: string;
  jsapi_params?: Record<string, any>;
  app_params?: Record<string, any>;
  html?: string;
  transaction_id?: string;
}

export interface PayOrderState extends PayOrderBrief {
  status: number;
  can_pay: boolean;
  pay_expired: boolean;
  pay_expire_at: string;
  pay_timeout_minutes: number;
}

export function payMethods(orderNo: string, token: string, env?: string) {
  return http.get<
    never,
    HttpResponse<{ env: string; methods: PayMethod[]; order: PayOrderState | null }>
  >('/h5/pay/methods', { params: { orderNo, token, env } });
}

export function payCreate(
  orderNo: string,
  method: string,
  token: string,
  env?: string,
  extra?: Record<string, any>,
) {
  return http.post<never, HttpResponse<PayCreateResult>>('/h5/pay/create', {
    orderNo,
    method,
    token,
    env,
    ...(extra ?? {}),
  });
}

export function payStatus(orderNo: string, token: string) {
  return http.get<
    never,
    HttpResponse<{
      order_no: string; pay_status: number; pay_text: string; pay_amount: number;
      pay_method: string; pay_time: string | null; status: number; paid: boolean;
      pay_expired: boolean;
    }>
  >('/h5/pay/status', { params: { orderNo, token } });
}

/** 微信网页授权状态（仅 JSAPI 支付用） */
export function wechatOauthStatus() {
  return http.get<
    never,
    HttpResponse<{ in_wechat: boolean; oauth_ready: boolean; authorized: boolean }>
  >('/h5/wechat/status');
}

/** 获取公众号静默授权地址 */
export function wechatOauthStart(returnPath: string) {
  return http.get<never, HttpResponse<{ url: string }>>('/h5/wechat/oauthStart', {
    params: { return: returnPath },
  });
}

/** 微信 JS-SDK 分享签名 */
export function wechatJssdkConfig(url: string) {
  return http.get<
    never,
    HttpResponse<{
      enabled: boolean;
      appId?: string;
      timestamp?: number;
      nonceStr?: string;
      signature?: string;
      jsApiList?: string[];
    }>
  >('/h5/wechat/jssdkConfig', { params: { url } });
}

/** 发送查单验证码（需人机验证票据） */
export function sendQueryCode(phone: string, captchaToken = '') {
  return http.post<never, HttpResponse<{ ok: boolean; ttl: number; msg: string }>>(
    '/h5/order/sendQueryCode',
    { phone, captcha_token: captchaToken },
  );
}

/** 校验查单验证码，返回长期查单凭证 */
export function verifyQueryCode(phone: string, code: string) {
  return http.post<
    never,
    HttpResponse<{ phone: string; token: string; expires_at: string; expires_in: number }>
  >('/h5/order/verifyQueryCode', { phone, code });
}

/** 用查单凭证换取单订单访问令牌 */
export function getOrderAccess(orderNo: string, phone: string, queryToken: string) {
  return http.post<
    never,
    HttpResponse<{ order_token: string; expires_at: string; expires_in: number }>
  >('/h5/order/access', { order_no: orderNo, phone, query_token: queryToken });
}

export function queryOrders(phone: string, token = '') {
  return http.get<
    never,
    HttpResponse<{ list: any[]; total: number; shown: number; query_enabled: boolean }>
  >('/h5/order/query', { params: { phone, token: token || undefined } });
}

export function orderProgress(orderNo: string, phone: string, token = '') {
  return http.get<never, HttpResponse<{ order: any }>>('/h5/order/progress', {
    params: { orderNo, phone, token: token || undefined },
  });
}

/** 物流轨迹：订阅缓存优先，无缓存后端回退 ApiZes */
export function orderLogistics(orderNo: string, phone: string, token = '') {
  return http.get<never, HttpResponse<{
    express_no: string;
    company: string;
    logo?: string;
    traces: Array<Record<string, any>>;
    source: 'subscription' | 'apizes';
    updated_at?: string;
    statusText?: string;
    statusColor?: string;
  }>>('/h5/order/logistics', {
    params: { orderNo, phone, token: token || undefined },
  });
}

/** 申请退款（全额，一单一申请） */
export function applyRefund(orderToken: string, reasonCode: string, reasonText: string) {
  return http.post<never, HttpResponse<{
    status: string;
    statusText: string;
    amount: number;
    reasonText: string;
    rejectReason: string;
    canApply: boolean;
    applyHint: string;
  }>>('/h5/refund/apply', {
    order_token: orderToken,
    reason_code: reasonCode,
    reason_text: reasonText,
  });
}

export const OPERATOR_LIST = [
  { code: 'mobile', name: '移动', color: '#2f7ce0' },
  { code: 'unicom', name: '联通', color: '#e04a3f' },
  { code: 'telecom', name: '电信', color: '#0f8f7d' },
  { code: 'broadcast', name: '广电', color: '#e08a2f' },
];

export const OPERATOR_LABEL: Record<string, string> = {
  mobile: '移动',
  unicom: '联通',
  telecom: '电信',
  broadcast: '广电',
};

export const OPERATOR_COLOR: Record<string, string> = {
  mobile: '#2f7ce0',
  unicom: '#e04a3f',
  telecom: '#0f8f7d',
  broadcast: '#e08a2f',
};


// ---------- 分享海报 ----------
export interface PosterBox {
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface ShareConfig {
  base: string;
  shop_name: string;
  owner_name: string;
  owner_code: string;
  channels: Array<{ id: number; code: string; name: string }>;
  poster: {
    shop_bg: string;
    product_bg: string;
    shop_qr: PosterBox;
    product_qr: PosterBox;
    product_img: PosterBox;
  };
}

/** 海报配置（底图 + 二维码位置 + 可选渠道） */
export function getShareConfig(shopCode?: string) {
  return http
    .get<never, HttpResponse<ShareConfig>>('/h5/share/config', {
      params: shopCode ? { u: shopCode } : undefined,
    })
    .then((r) => r.data);
}

/** 产品海报数据 */
export function getShareProduct(id: number | string) {
  return http.get<never, HttpResponse<{
    id: number;
    title: string;
    cover_img: string;
    monthly_fee: string | null;
    product_type: string;
  }>>('/h5/share/product', { params: { id } }).then((r) => r.data);
}
