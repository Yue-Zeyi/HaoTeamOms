import axios from 'axios';

export type AiPlatform =
  | 'wechat_chat'
  | 'wechat_moments'
  | 'douyin'
  | 'xiaohongshu'
  | 'universal';

export interface AiCopyParams {
  product_id?: number;
  platform: AiPlatform;
  /** 链接文案：生成后由后端在末尾追加推广链接 */
  include_link?: boolean;
  link?: string;
  /** product 产品推广 / shop 店铺推广 */
  context?: 'product' | 'shop';
  shop_name?: string;
}

export function generateAiCopy(data: AiCopyParams) {
  return axios.post<{ text: string; platform: AiPlatform }>('/admin/ai/generate', data);
}

export function testAiConnection() {
  return axios.post<{ ok: boolean; msg: string }>('/admin/ai/test');
}
