<template>
  <div class="container">
    <Breadcrumb :items="['menu.follow.service']" />

    <a-tabs v-model:active-key="tab" class="service-tabs" @change="onTabChange">
      <a-tab-pane v-if="canWorkbench" key="workbench" title="工作台">
        <FollowWorkbench v-show="tab === 'workbench'" ref="workbenchRef" embedded />
      </a-tab-pane>
      <a-tab-pane v-if="canNode" key="nodes" title="节点库">
        <FollowNodes v-if="visited.nodes" v-show="tab === 'nodes'" ref="nodesRef" embedded />
      </a-tab-pane>
      <a-tab-pane v-if="canFlow" key="flows" title="流程配置">
        <FollowFlows v-if="visited.flows" v-show="tab === 'flows'" ref="flowsRef" embedded />
      </a-tab-pane>
      <template #extra>
        <a-button size="small" :loading="refreshing" @click="refreshCurrent">
          <template #icon><icon-refresh /></template>
          刷新
        </a-button>
      </template>
    </a-tabs>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import usePermission from '@/hooks/permission';
  import FollowWorkbench from '@/views/follow/workbench/index.vue';
  import FollowNodes from '@/views/follow/nodes/index.vue';
  import FollowFlows from '@/views/follow/flows/index.vue';

  type TabKey = 'workbench' | 'nodes' | 'flows';

  const perm = usePermission();
  const route = useRoute();
  const router = useRouter();

  const canWorkbench = computed(() => perm.has('follow.view'));
  const canNode = computed(() => perm.has('follow.node'));
  const canFlow = computed(() => perm.has('follow.flow'));
  const canTab = (key: TabKey) => key === 'workbench' ? canWorkbench.value : key === 'nodes' ? canNode.value : canFlow.value;
  const fallbackTab = (): TabKey => canWorkbench.value ? 'workbench' : canNode.value ? 'nodes' : canFlow.value ? 'flows' : 'workbench';
  const tab = ref<TabKey>(fallbackTab());
  const workbenchRef = ref<any>(null);
  const nodesRef = ref<any>(null);
  const flowsRef = ref<any>(null);
  const refreshing = ref(false);
  const visited = reactive<Record<TabKey, boolean>>({
    workbench: canWorkbench.value,
    nodes: false,
    flows: false,
  });

  const applyTab = (key: string) => {
    const requested: TabKey = key === 'nodes' || key === 'flows' ? key : 'workbench';
    const next = canTab(requested) ? requested : fallbackTab();
    tab.value = next;
    visited[next] = true;
    if (String(route.query.tab || '') !== next) {
      router.replace({ query: { ...route.query, tab: next } });
    }
  };

  const onTabChange = (key: string | number) => applyTab(String(key));

  // 通知/外链切到指定 Tab（如通知里的 ?tab=workbench&order_id=123）
  watch(
    () => route.query.tab,
    (v) => {
      const key = String(v || '');
      if ((key === 'workbench' || key === 'nodes' || key === 'flows') && key !== tab.value) {
        applyTab(key);
      }
    }
  );

  /** 刷新当前 Tab（子页面各自暴露 refresh 方法） */
  const refreshCurrent = async () => {
    const target = tab.value === 'workbench'
      ? workbenchRef.value
      : tab.value === 'nodes' ? nodesRef.value : flowsRef.value;
    if (!target?.refresh) return;
    refreshing.value = true;
    try {
      await target.refresh();
    } finally {
      refreshing.value = false;
    }
  };

  onMounted(() => {
    const requested = String(route.query.tab || '');
    if (requested === 'workbench' || requested === 'nodes' || requested === 'flows') {
      applyTab(requested);
      return;
    }
    // 无 tab 参数时直接落默认页，不写 query：
    // 否则会和子页面的 order_id 写入发生竞态，互相覆盖
    const fallback = fallbackTab();
    tab.value = fallback;
    visited[fallback] = true;
  });
</script>

<style scoped lang="less">
  .container {
    padding: 0 20px 20px;
  }

  // 面包屑与页内 Tab 都属于导航，收紧层级间距，避免顶部空白过大
  .container :deep(.container-breadcrumb) {
    margin-bottom: 8px;
  }

  .service-tabs :deep(.arco-tabs-nav) {
    margin-bottom: 8px;
  }

  .service-tabs :deep(.arco-tabs-content) {
    padding-top: 8px;
  }
</style>
