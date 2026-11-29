<template>
  <div class="changelog-text">
    <div v-for="(line, idx) in lines" :key="idx" class="cl-line">
      <a-tag v-if="line.tag" size="small" :color="tagColor(line.tag)" class="cl-tag">{{ line.tag }}</a-tag>
      <span class="cl-content">{{ line.text }}</span>
    </div>
    <a-empty v-if="!lines.length" description="暂无说明" />
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';

  const props = defineProps<{ text?: string }>();

  type Line = { tag?: string; text: string };

  const lines = computed<Line[]>(() =>
    String(props.text || '')
      .split(/\r?\n/)
      .map((raw) => raw.trim().replace(/^[-*]\s*/, ''))
      .filter(Boolean)
      .map((raw) => {
        const match = raw.match(/^【([^】]+)】\s*(.*)$/);
        if (match) return { tag: match[1], text: match[2] || '' };
        return { text: raw };
      })
  );

  const tagColor = (tag: string) => {
    if (tag.includes('新增')) return 'green';
    if (tag.includes('修复')) return 'red';
    if (tag.includes('优化')) return 'arcoblue';
    if (tag.includes('运维')) return 'purple';
    if (tag.includes('文档')) return 'gray';
    if (tag.includes('安全')) return 'orangered';
    return 'arcoblue';
  };
</script>

<style scoped lang="less">
  .changelog-text {
    display: flex;
    flex-direction: column;
    gap: 7px;
    padding: 2px 0;
  }

  .cl-line {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 21px;
  }

  .cl-tag {
    flex: 0 0 auto;
    margin-top: 1px;
  }

  .cl-content {
    min-width: 0;
    flex: 1;
    word-break: break-word;
  }

  :deep(.arco-empty) {
    padding: 16px 0;
  }
</style>
