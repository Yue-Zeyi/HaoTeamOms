import axios from 'axios';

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
  shop_link: string;
  channels: Array<{ id: number; code: string; name: string }>;
  poster: {
    shop_bg: string;
    product_bg: string;
    shop_qr: PosterBox;
    product_qr: PosterBox;
    product_img: PosterBox;
  };
}

/** 海报配置（底图 + 坐标 + 该用户的渠道） */
export function getShareConfig(adminId?: number) {
  return axios
    .get<never, { code: number; msg: string; data: ShareConfig }>('/admin/share/config', {
      params: adminId ? { adminId } : undefined,
    })
    .then((r) => r.data);
}

/** 产品推广数据（主图 + 产品链接） */
export function getShareProduct(id: number, adminId?: number) {
  return axios
    .get<never, {
      code: number;
      msg: string;
      data: {
        id: number;
        title: string;
        cover_img: string;
        monthly_fee: string | null;
        product_type: string;
        product_link: string;
      };
    }>('/admin/share/product', { params: { id, ...(adminId ? { adminId } : {}) } })
    .then((r) => r.data);
}

/** 保存海报底图与坐标（超管） */
export function savePosterConfig(data: Record<string, any>) {
  return axios.post('/admin/share/savePosterConfig', data);
}


// ---------- 海报模板 ----------
export interface PosterTemplate {
  id: number;
  name: string;
  type: number;
  bg_image: string;
  bg_width: number | null;
  bg_height: number | null;
  qr_box: PosterBox;
  img_box: PosterBox | null;
  fill_mode: 'contain' | 'cover';
  is_default: boolean;
  is_system: boolean;
}

/** 模板列表（含系统默认） */
export function getPosterTemplates(type: number, adminId?: number) {
  return axios
    .get<never, { code: number; msg: string; data: { list: PosterTemplate[]; max: number; used: number } }>(
      '/admin/poster_template/list',
      { params: { type, ...(adminId ? { adminId } : {}) } },
    )
    .then((r) => r.data);
}

/** 保存模板（新建/编辑） */
export function savePosterTemplate(data: Record<string, any>) {
  return axios.post('/admin/poster_template/save', data);
}

/** 删除模板 */
export function deletePosterTemplate(id: number) {
  return axios.post('/admin/poster_template/del', { id });
}

/** 设为默认模板 */
export function setDefaultPosterTemplate(id: number) {
  return axios.post('/admin/poster_template/setDefault', { id });
}
