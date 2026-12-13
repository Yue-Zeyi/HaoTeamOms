<script setup>
/**
 * 截图标注组件：图片上叠加编号气泡，图下方按编号给出说明。
 * 用法：
 *   <AnnotatedImage src="/shots/admin/order.png" alt="订单管理"
 *     :points="[{ x: 12, y: 8, text: '筛选条件：31 个字段自由组合' }]"
 *     caption="图 1 · 订单管理列表" />
 * x / y 为相对图片左上角的百分比坐标（0–100）。
 */
import { computed } from 'vue'
import { withBase } from 'vitepress'

const props = defineProps({
  src: { type: String, required: true },
  alt: { type: String, default: '' },
  points: { type: Array, default: () => [] },
  caption: { type: String, default: '' },
  maxWidth: { type: String, default: '100%' },
})

// 组件内路径不经过 Markdown 改写，必须手动套 base（部署到 /docs/ 子路径时必需）
const imgSrc = computed(() => withBase(props.src))
</script>

<template>
  <figure class="anno-fig">
    <div class="anno-wrap" :style="{ maxWidth }">
      <img :src="imgSrc" :alt="alt" />
      <span
        v-for="(p, i) in points"
        :key="i"
        class="anno-dot"
        :style="{ left: p.x + '%', top: p.y + '%' }"
      >{{ i + 1 }}</span>
    </div>
    <ol v-if="points.length" class="anno-list">
      <li v-for="(p, i) in points" :key="i">
        <b class="anno-no">{{ i + 1 }}</b>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <span v-html="p.text" />
      </li>
    </ol>
    <figcaption v-if="caption">{{ caption }}</figcaption>
  </figure>
</template>

<style scoped>
.anno-fig { margin: 16px 0 24px; }
.anno-wrap { position: relative; border: 1px solid var(--vp-c-divider); border-radius: 8px; overflow: hidden; background: var(--vp-c-bg); }
.anno-wrap img { display: block; width: 100%; height: auto; }
.anno-dot {
  position: absolute; transform: translate(-50%, -50%);
  min-width: 22px; height: 22px; padding: 0 6px; border-radius: 11px;
  background: var(--vp-c-brand-1); color: #fff;
  font-size: 12px; font-weight: 600; line-height: 22px; text-align: center;
  box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.9), 0 2px 6px rgba(0, 0, 0, 0.25);
  cursor: help; z-index: 2;
}
.anno-list { margin: 10px 0 0; padding: 0; list-style: none; }
.anno-list li { display: flex; gap: 8px; padding: 4px 0; margin: 0; font-size: 13px; line-height: 1.7; color: var(--vp-c-text-2); }
.anno-no {
  flex: none; min-width: 20px; height: 20px; border-radius: 10px;
  background: var(--vp-c-brand-soft); color: var(--vp-c-brand-1);
  font-size: 12px; line-height: 20px; text-align: center;
}
.anno-list li span { min-width: 0; }
figcaption { margin-top: 8px; font-size: 12px; color: var(--vp-c-text-3); text-align: center; }
</style>
