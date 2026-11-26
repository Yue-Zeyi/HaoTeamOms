export type TagTone = 'tone-blue' | 'tone-green' | 'tone-orange' | 'tone-red';

const TAG_TONES: TagTone[] = ['tone-blue', 'tone-green', 'tone-orange', 'tone-red'];

/**
 * 商品卖点标签配色：按语义优先，其它按文本哈希稳定取色。
 * 同一个文案在不同产品上保持同一种颜色。
 */
export function tagTone(tag: string): TagTone {
  if (/\d+\s*[-~至]\s*\d+/.test(tag) || /^\d+周岁/.test(tag)) return 'tone-green';
  if (/测试|失败|拦截/.test(tag)) return 'tone-red';
  if (/下架|禁|限制/.test(tag)) return 'tone-orange';
  if (/私域|公域|宣传/.test(tag)) return 'tone-blue';
  if (/发货|激活|首充|充值/.test(tag)) return 'tone-orange';
  if (/流量|通话|优惠|续|套餐|速率|上门/.test(tag)) return 'tone-green';

  let hash = 0;
  for (let i = 0; i < tag.length; i += 1) {
    hash = (hash * 31 + tag.charCodeAt(i)) % 997;
  }
  return TAG_TONES[hash % TAG_TONES.length];
}
