import axios from 'axios';

// ---------- 渠道 ----------
/** 适配器声明的一个凭证字段 */
export interface CredentialField {
  key: string;
  label: string;
  type: 'text' | 'password' | 'url' | 'textarea' | 'number' | 'select';
  required?: boolean;
  secret?: boolean;
  hint?: string;
  default?: any;
  options?: Array<{ label: string; value: any }>;
}

/** 适配器（上游类型）及其凭证 schema */
export interface ChannelAdapter {
  code: string;
  name: string;
  description: string;
  credentials: CredentialField[];
  /** 适配器能力清单 */
  capabilities?: Record<string, any>;
}

export interface ChannelRow {
  id: number;
  code: string;
  name: string;
  /** 回调路径标识，每账户唯一 */
  callback_token?: string | null;
  /** 后端生成的回调路径（不含域名），如 /callback/channel/xxx/order */
  callback_url?: string | null;
  /** 商品上下架回调地址（仅支持商品回调的适配器） */
  product_callback_url?: string | null;
  /** 无渠道编辑权限时，回调地址被隐藏 */
  callback_locked?: boolean;
  /** 该账户所属适配器的凭证 schema */
  schema?: CredentialField[];
  /** 脱敏后的凭证值（secret 字段为掩码，另有 {key}_set 标记是否已配置） */
  credentials_masked?: Record<string, any>;
  status: number;
  product_count: number;
  /** 渠道下上架 / 下架 / 草稿产品数 */
  on_sale_count?: number;
  off_sale_count?: number;
  draft_count?: number;
  /** 关联订单数 */
  order_count?: number;
  /** 适配器展示名 */
  adapter_name?: string;
  /** 适配器能力清单（catalog/numbers/submit/...） */
  capabilities?: Record<string, any>;
  /** 必填凭证是否齐全 */
  credentials_ready?: boolean;
  /** 最近一次调用时间 */
  last_call_at?: string | null;
  last_call_path?: string | null;
  /** 1 出站 / 2 入站 */
  last_call_direction?: number | null;
  /** 近 7 天调用次数 */
  calls_7d?: number;
  /** 是否有商品列表能力（可参与自动同步/同步下架） */
  has_catalog?: boolean;
  /** 渠道级自动上架开关 */
  auto_publish?: number;
  /** 渠道级恢复上架开关（需自动上架开启） */
  auto_restore?: number;
  /** 最近一次商品同步任务 */
  last_sync_task?: ProductSyncTask | null;
}

export interface ProductSyncTask {
  id: number;
  channel_id: number;
  channel_name?: string;
  trigger_type: string;
  trigger_text: string;
  mode: string;
  status: number;
  status_text: string;
  auto_publish: boolean;
  auto_restore: boolean;
  page_cursor: number;
  total_pages: number;
  total_upstream: number;
  scanned: number;
  imported: number;
  restored: number;
  offlined: number;
  skipped: number;
  failed: number;
  progress: number;
  message: string;
  last_error: string;
  result?: {
    imported?: Array<{ id: number; title: string; code: string }>;
    restored?: Array<{ id: number; title: string; code: string }>;
    offlined?: Array<{ id: number; title: string; code: string }>;
  };
  started_at: string | null;
  finished_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface ChannelStats {
  total: number;
  enabled: number;
  disabled: number;
  products: number;
  orders: number;
  not_ready: number;
}

export function getChannels() {
  return axios.get<{ list: ChannelRow[]; adapters: ChannelAdapter[]; stats: ChannelStats }>(
    '/admin/channel/list'
  );
}

export function saveChannel(data: Record<string, any>) {
  return axios.post<{ id: number; callback_token: string; callback_url: string | null; product_callback_url?: string }>(
    '/admin/channel/save',
    data
  );
}

/** 列表内开关：启用/停用渠道账户 */
export function setChannelStatus(id: number, status: number) {
  return axios.post('/admin/channel/status', { id, status });
}

export function deleteChannel(id: number) {
  return axios.post('/admin/channel/del', { id });
}

/** 轮换回调 token：旧地址立即失效 */
export function rotateChannelToken(id: number) {
  return axios.post<{
    callback_token: string;
    callback_url: string | null;
    product_callback_url: string | null;
    msg: string;
  }>('/admin/channel/rotateToken', { id });
}

export function testChannel(id: number) {
  return axios.post<{ ok: boolean; cost_ms: number; msg: string }>('/admin/channel/test', { id });
}

/** 保存渠道级商品同步开关（自动上架 / 恢复上架） */
export function saveChannelSyncConfig(id: number, autoPublish: boolean, autoRestore: boolean) {
  return axios.post<{ id: number; auto_publish: number; auto_restore: number }>(
    '/admin/channel/syncConfig',
    { id, auto_publish: autoPublish ? 1 : 0, auto_restore: autoRestore ? 1 : 0 }
  );
}

/** 手动同步下架：拉取上游在售目录并下架本地多余商品（仅下架，不导入/不恢复） */
export function startChannelOfflineSync(id: number) {
  return axios.post<{ task: ProductSyncTask }>('/admin/channel/syncOffline', { id });
}

export function getChannelSyncTask(params: { id?: number; channelId?: number }) {
  return axios.get<{ task: ProductSyncTask | null }>('/admin/channel/syncTask', {
    params: {
      id: params.id || undefined,
      channel_id: params.channelId || undefined,
    },
  });
}

export function cancelChannelSyncTask(id: number) {
  return axios.post<{ task: ProductSyncTask }>('/admin/channel/syncTaskCancel', { id });
}

// ---------- 产品 ----------
export interface ProductSpecRow {
  id?: number;
  product_id?: number;
  spec_name: string;
  spec_desc?: string | null;
  upstream_code?: string | null;
  redirect_url?: string | null;
  commission?: number | string | null;
  status?: number;
  sort?: number;
  created_at?: string;
  updated_at?: string;
}

export interface ProductRow {
  id: number;
  product_type: string;
  title: string;
  subtitle: string;
  operator: string | null;
  supported_operators?: string[];
  cover_img: string;
  selling_points: string[];
  monthly_fee: string | null;
  rebate_type: number | null;
  upstream_commission: string | null;
  channel_note?: string | null;
  channelName?: string;
  source_type: number;
  channel_id: number | null;
  channel_product_code: string | null;
  service_mode?: number;
  redirect_url?: string | null;
  specs?: ProductSpecRow[];
  spec_count?: number;
  status: number;
  sort: number;
  /** 配送范围配置方式：1 按可发地区，2 按禁发地区 */
  region_mode?: number;
  /** C端置顶：1 是，0 否 */
  is_top?: number;
  /** 店铺隐藏：1 仅通过链接访问，0 店铺正常展示 */
  hide_in_shop?: number;
  sold_count: number;
  /** 商品级累计表现 */
  orders_total?: number;
  /** 已发货或已激活的订单数 */
  shipped_total?: number;
  /** 已激活订单数 */
  active_total?: number;
  visits_total?: number;
  conversion_rate?: number | null;
  refund_rate?: number | null;
  exception_rate?: number | null;
  created_at: string;
  imported?: boolean;
  [key: string]: any;
}

export function getProductList(params: Record<string, any>) {
  return axios.get<{ list: ProductRow[]; total: number; page: number; pageSize: number }>(
    '/admin/product/list',
    { params }
  );
}

export function getProductDetail(id: number) {
  return axios.get<ProductRow>('/admin/product/detail', { params: { id } });
}

export function saveProduct(data: Record<string, any>) {
  return axios.post<{ id: number }>('/admin/product/save', data);
}

export function deleteProduct(id: number) {
  return axios.post('/admin/product/del', { id });
}

/** 克隆产品为草稿 */
export function cloneProduct(id: number) {
  return axios.post<{ id: number; title: string }>('/admin/product/clone', { id });
}

/** 设置/取消 C 端置顶 */
export function setProductTop(id: number, isTop: number) {
  return axios.post<{ is_top: number }>('/admin/product/top', { id, is_top: isTop });
}

/** 单产品排序：上移/下移/置顶/移到底部 */
export function moveProductSort(id: number, action: 'up' | 'down' | 'top' | 'bottom') {
  return axios.post<{ id: number; sort: number; is_top: number }>('/admin/product/sortMove', { id, action });
}

/** 批量排序：置顶/取消置顶/移到最前/最后/统一排序值 */
export function batchProductSort(
  ids: number[],
  action: 'top' | 'untop' | 'first' | 'last' | 'set_sort',
  sort?: number
) {
  return axios.post<{ count: number }>('/admin/product/sortBatch', { ids, action, sort });
}

/** 一次性保存排序管理（置顶组 + 普通组） */
export function saveProductSort(groups: { top: number[]; normal: number[] }) {
  return axios.post<{ top: number; normal: number }>('/admin/product/sortSave', { groups });
}

/** 拖拽排序后按顺序保存 */
export function reorderProductSort(ids: number[]) {
  return axios.post<{ count: number }>('/admin/product/sortReorder', { ids });
}

/** 按规则重排全部产品 */
export function applyProductSortRule(rule: 'sales' | 'commission' | 'monthly_fee' | 'newest') {
  return axios.post<{ count: number }>('/admin/product/sortRule', { rule });
}

/** 排序管理列表（最多 500 个） */
export function getProductSortList(params: Record<string, any>) {
  return axios.get<{
    list: Array<Record<string, any>>;
    total: number;
    limit: number;
  }>('/admin/product/sortList', { params });
}

export function setProductStatus(id: number, status: number) {
  return axios.post('/admin/product/status', { id, status });
}

/** 批量上下架 */
export function batchProductStatus(ids: number[], status: number) {
  return axios.post('/admin/product/batchStatus', { ids, status });
}

/** 批量删除（有订单引用的会跳过并返回原因） */
export function batchDeleteProducts(ids: number[]) {
  return axios.post<{ deleted: number; skipped: Array<{ id: number; title: string; reason: string }> }>(
    '/admin/product/batchDel',
    { ids }
  );
}

/** 上游产品（标准化草稿） */
export interface ImportDraft {
  channel_product_code: string;
  title: string;
  subtitle: string;
  operator: string | null;
  rebate_type: number | null;
  upstream_commission: number | null;
  need_select_number: number;
  need_idcard_photos: number;
  need_photo4: number;
  cover_img: string | null;
  imported?: boolean;
  [key: string]: any;
}

export function getImportList(params: {
  channelId: number;
  page: number;
  pageSize?: number;
  keyword?: string;
  operator?: string;
}) {
  return axios.get<{ list: ImportDraft[]; total: number; page: number }>(
    '/admin/product/importList',
    {
      params: {
        channel_id: params.channelId,
        page: params.page,
        pageSize: params.pageSize,
        keyword: params.keyword || undefined,
        operator: params.operator || undefined,
      },
    }
  );
}

export interface ImportResult {
  imported: Array<{ id: number; code: string; title: string }>;
  skipped: Array<{ code: string; reason: string }>;
  count: number;
  status: number;
  /** 兼容单条导入 */
  id?: number | null;
  title?: string | null;
}

/**
 * 批量导入上游产品
 *
 * status：0 草稿 / 1 直接上架 / 2 直接下架
 */
export function importProducts(channelId: number, productCodes: string[], status = 1, transferImages = false) {
  return axios.post<ImportResult>('/admin/product/import', {
    channel_id: channelId,
    product_codes: productCodes,
    status,
    transfer_images: transferImages,
  });
}

export interface ImportTask {
  id: number;
  channel_id: number;
  channel_name?: string;
  status: number;
  status_text: string;
  import_status: number;
  transfer_images: boolean;
  page_cursor: number;
  total_pages: number;
  total_upstream: number;
  scanned: number;
  imported: number;
  skipped: number;
  failed: number;
  progress: number;
  message: string;
  last_error: string;
  started_at: string | null;
  finished_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/** 创建全量导入任务（后台分页/限频续跑） */
export function startImportAll(params: {
  channelId: number;
  status?: number;
  transferImages?: boolean;
}) {
  return axios.post<{ task: ImportTask }>('/admin/product/importAll', {
    channel_id: params.channelId,
    status: params.status ?? 1,
    transfer_images: params.transferImages ?? false,
  });
}

/** 查询导入任务进度；不传 id 时返回该渠道当前进行中的任务 */
export function getImportTask(params: { id?: number; channelId?: number }) {
  return axios.get<{ task: ImportTask | null }>('/admin/product/importTask', {
    params: {
      id: params.id || undefined,
      channel_id: params.channelId || undefined,
    },
  });
}

export function cancelImportTask(id: number) {
  return axios.post<{ task: ImportTask }>('/admin/product/importTaskCancel', { id });
}

export function retryImportTask(id: number) {
  return axios.post<{ task: ImportTask }>('/admin/product/importTaskRetry', { id });
}

// ---------- 系统设置 ----------
export function getSettings() {
  return axios.get<Record<string, any>>('/admin/setting/all');
}

export function saveSettings(data: Record<string, any>) {
  return axios.post('/admin/setting/save', data);
}
