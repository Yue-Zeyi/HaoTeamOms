<template>
  <span
    class="ai-bot-avatar"
    :style="{ width: `${size}px`, height: `${size}px`, borderRadius: `${radius}px` }"
    aria-hidden="true"
  >
    <svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
      <rect x="11" y="14" width="26" height="22" rx="9" fill="#fff" fill-opacity=".96" />
      <circle cx="19" cy="24" r="2.3" fill="#5B8CFF" />
      <circle cx="29" cy="24" r="2.3" fill="#5B8CFF" />
      <path
        d="M20 29.5c2.2 1.7 5.8 1.7 8 0"
        stroke="#5B8CFF"
        stroke-width="2"
        stroke-linecap="round"
      />
      <path d="M24 9v5" stroke="#fff" stroke-width="2" stroke-linecap="round" />
      <circle cx="24" cy="7.5" r="2" fill="#fff" />
      <path
        d="M37 10l1.1 2.9L41 14l-2.9 1.1L37 18l-1.1-2.9L33 14l2.9-1.1L37 10z"
        fill="#fff"
        fill-opacity=".9"
      />
      <rect x="7" y="22" width="2.5" height="7" rx="1.25" fill="#fff" fill-opacity=".8" />
      <rect x="38.5" y="22" width="2.5" height="7" rx="1.25" fill="#fff" fill-opacity=".8" />
    </svg>
  </span>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';

  const props = withDefaults(defineProps<{ size?: number }>(), {
    size: 36,
  });

  const radius = computed(() => Math.max(7, Math.round(props.size / 3)));
</script>

<style scoped>
  .ai-bot-avatar {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: linear-gradient(135deg, #5b8cff, #8b5cf6);
    box-shadow: 0 4px 10px rgba(79, 124, 255, 0.22);
  }

  .ai-bot-avatar svg {
    display: block;
    width: 100%;
    height: 100%;
  }
</style>
