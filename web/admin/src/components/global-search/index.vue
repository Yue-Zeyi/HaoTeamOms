<template>
  <a-modal
    v-model:visible="visible"
    title="全局搜索"
    :footer="false"
    :width="720"
    :mask-closable="true"
    unmount-on-close
    class="global-search-modal"
  >
    <div class="gs">
      <a-input
        ref="inputRef"
        v-model="keyword"
        size="large"
        allow-clear
        placeholder="搜索订单号、手机号、客户、产品、渠道"
        @input="onInput"
        @press-enter="openActive"
        @keydown="onKeydown"
      >
        <template #prefix><icon-search /></template>
      </a-input>

      <div class="gs-hint-row">
        <span>至少输入 2 个字符</span>
        <span class="gs-kbd">Ctrl/⌘ K 快速打开</span>
      </div>

      <template v-if="!keyword.trim()">
        <div class="gs-section-head">
          <span>快捷入口</span>
        </div>
        <div class="gs-quick-grid">
          <button
            v-for="e in quickEntries"
            :key="e.label"
            type="button"
            class="gs-quick"
            @click="go(e.path)"
          >
            <span class="gs-quick-icon" :style="{ background: e.bg, color: e.color }">
              <component :is="e.icon" />
            </span>
            <span class="gs-quick-main">
              <b>{{ e.label }}</b>
              <small>{{ e.desc }}</small>
            </span>
            <icon-right class="gs-quick-arrow" />
          </button>
        </div>

        <div v-if="recent.length" class="gs-recent">
          <div class="gs-section-head">
            <span>最近搜索</span>
            <a-link @click="clearRecent">清除</a-link>
          </div>
          <div class="gs-recent-tags">
            <a-tag
              v-for="r in recent"
              :key="r"
              class="gs-recent-tag"
              @click="useRecent(r)"
            >
              <template #icon><icon-clock-circle /></template>
              {{ r }}
            </a-tag>
          </div>
        </div>
      </template>

      <template v-else>
        <div class="gs-scope-row">
          <button
            v-for="s in scopes"
            :key="s.value"
            type="button"
            class="gs-scope"
            :class="{ 'is-active': scope === s.value }"
            @click="scope = s.value"
          >
            {{ s.label }}
          </button>
        </div>

        <a-spin :loading="loading" style="width: 100%">
          <div v-if="keyword.trim().length >= 2 && !loading && !visibleGroups.length" class="gs-empty">
            <icon-search class="gs-empty-icon" />
            <p>没有找到「{{ keyword.trim() }}」相关内容</p>
            <span>试试完整订单号、手机号、客户姓名或产品名称</span>
          </div>

          <div v-for="g in visibleGroups" :key="g.type" class="gs-group">
            <div class="gs-group-title">
              <span class="gs-group-icon" :style="groupStyle(g.type)">
                <component :is="groupIcon(g.type)" />
              </span>
              <span>{{ g.label }}</span>
              <span class="gs-group-count">{{ g.items.length }}</span>
            </div>
            <div
              v-for="item in g.items"
              :key="g.type + '-' + item.id"
              class="gs-item"
              :class="{ 'is-active': activeKey === g.type + '-' + item.id }"
              @click="open(item)"
              @mouseenter="activeIndex = flatItems.findIndex((x) => x.key === g.type + '-' + item.id)"
            >
              <div class="gs-item-main">
                <div class="gs-item-title">{{ item.title }}</div>
                <div class="gs-item-sub">{{ item.subtitle }}</div>
              </div>
              <icon-right class="gs-arrow" />
            </div>
          </div>
        </a-spin>
      </template>

      <div class="gs-footer">
        <span>↑↓ 选择 · Enter 打开 · Esc 关闭</span>
        <span v-if="keyword.trim()">搜索「{{ keyword.trim() }}」</span>
      </div>
    </div>
  </a-modal>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import { useRouter } from 'vue-router';
  import {
    IconApps,
    IconCheckSquare,
    IconDashboard,
    IconFile,
    IconSafe,
    IconSettings,
    IconShareAlt,
    IconUserGroup,
  } from '@arco-design/web-vue/es/icon';
  import usePermission from '@/hooks/permission';
  import { quickSearch, QuickSearchGroup, QuickSearchItem } from '@/api/search';

  const props = defineProps<{ visible: boolean }>();
  const emit = defineEmits<{ (e: 'update:visible', value: boolean): void }>();

  const router = useRouter();
  const perm = usePermission();

  const visible = computed({
    get: () => props.visible,
    set: (v: boolean) => emit('update:visible', v),
  });

  const keyword = ref('');
  const loading = ref(false);
  const groups = ref<QuickSearchGroup[]>([]);
  const scope = ref('');
  const activeIndex = ref(-1);
  const inputRef = ref<any>(null);
  const RECENT_KEY = 'admin_global_search_recent';
  const recent = ref<string[]>([]);
  let timer: ReturnType<typeof setTimeout> | null = null;

  const scopes = [
    { label: '全部', value: '' },
    { label: '订单', value: 'order' },
    { label: '客户', value: 'customer' },
    { label: '产品', value: 'product' },
    { label: '渠道', value: 'channel' },
  ];

  const quickEntries = computed(() => [
    {
      label: '订单管理',
      desc: '查订单、改状态',
      path: '/orders/list',
      icon: IconFile,
      color: 'rgb(var(--arcoblue-6))',
      bg: 'rgba(var(--arcoblue-6), .1)',
      show: perm.has('order.view'),
    },
    {
      label: '产品管理',
      desc: '商品、佣金、排序',
      path: '/products/list',
      icon: IconApps,
      color: 'rgb(var(--green-6))',
      bg: 'rgba(var(--green-6), .1)',
      show: perm.has('product.view'),
    },
    {
      label: '企微客户',
      desc: '客户档案与标签',
      path: '/customers/list',
      icon: IconUserGroup,
      color: 'rgb(var(--orange-6))',
      bg: 'rgba(var(--orange-6), .1)',
      show: perm.has('customer.view') && perm.hasWecomCustomer(),
    },
    {
      label: '订单跟进',
      desc: '待办与跟进任务',
      path: '/follow/index',
      icon: IconCheckSquare,
      color: 'rgb(var(--purple-6))',
      bg: 'rgba(var(--purple-6), .1)',
      show: perm.hasAny(['follow.view', 'follow.flow']),
    },
    {
      label: '销售渠道',
      desc: '渠道链接与业绩',
      path: '/sales/list',
      icon: IconShareAlt,
      color: 'rgb(var(--cyan-6))',
      bg: 'rgba(var(--cyan-6), .1)',
      show: perm.has('sales.view') || perm.has('sales.view.all'),
    },
    {
      label: '数据概览',
      desc: '经营与访问数据',
      path: '/dashboard/index',
      icon: IconDashboard,
      color: 'rgb(var(--arcoblue-6))',
      bg: 'rgba(var(--arcoblue-6), .1)',
      show: perm.has('dashboard.view'),
    },
    {
      label: '风控管理',
      desc: '黑名单与命中记录',
      path: '/risk/blacklist',
      icon: IconSafe,
      color: 'rgb(var(--red-6))',
      bg: 'rgba(var(--red-6), .1)',
      show: perm.has('risk.view') || perm.has('risk.hits'),
    },
    {
      label: '系统设置',
      desc: '站点、通知、存储',
      path: '/setting/index',
      icon: IconSettings,
      color: 'var(--color-text-2)',
      bg: 'var(--color-fill-2)',
      show: perm.hasAny([
        'setting.view', 'setting.write', 'setting.site', 'setting.api', 'setting.pay',
        'setting.risk', 'setting.security', 'setting.storage', 'setting.cleanup',
        'setting.wechat', 'setting.wecom', 'notify.admin', 'system.info', 'system.update',
      ]),
    },
  ].filter((e) => e.show));

  const visibleGroups = computed(() => {
    if (!scope.value) return groups.value;
    return groups.value.filter((g) => g.type === scope.value);
  });
  const flatItems = computed(() => {
    const out: Array<{ key: string; item: QuickSearchItem }> = [];
    visibleGroups.value.forEach((g) => {
      g.items.forEach((item) => out.push({ key: g.type + '-' + item.id, item }));
    });
    return out;
  });
  const activeKey = computed(() => flatItems.value[activeIndex.value]?.key || '');

  const groupIcon = (type: string) => ({
    order: IconFile,
    customer: IconUserGroup,
    product: IconApps,
    channel: IconShareAlt,
  } as Record<string, any>)[type] || IconFile;
  const groupStyle = (type: string) => ({
    order: 'rgba(var(--arcoblue-6), .1)|rgb(var(--arcoblue-6))',
    customer: 'rgba(var(--orange-6), .1)|rgb(var(--orange-6))',
    product: 'rgba(var(--green-6), .1)|rgb(var(--green-6))',
    channel: 'rgba(var(--cyan-6), .1)|rgb(var(--cyan-6))',
  } as Record<string, string>)[type]?.split('|')?.reduce((acc, v, i) => {
    if (i === 0) acc.background = v; else acc.color = v;
    return acc;
  }, {} as Record<string, string>) || {};

  const loadRecent = () => {
    try {
      const raw = localStorage.getItem(RECENT_KEY);
      recent.value = raw ? (JSON.parse(raw) as string[]).slice(0, 8) : [];
    } catch {
      recent.value = [];
    }
  };

  const saveRecent = (kw: string) => {
    const v = kw.trim();
    if (!v) return;
    recent.value = [v, ...recent.value.filter((x) => x !== v)].slice(0, 8);
    try {
      localStorage.setItem(RECENT_KEY, JSON.stringify(recent.value));
    } catch {
      /* ignore */
    }
  };

  const clearRecent = () => {
    recent.value = [];
    try {
      localStorage.removeItem(RECENT_KEY);
    } catch {
      /* ignore */
    }
  };

  const search = async () => {
    const kw = keyword.value.trim();
    if (kw.length < 2) {
      groups.value = [];
      activeIndex.value = -1;
      return;
    }
    loading.value = true;
    try {
      const res: any = await quickSearch(kw);
      groups.value = res?.data?.groups ?? [];
      activeIndex.value = flatItems.value.length ? 0 : -1;
    } catch {
      groups.value = [];
      activeIndex.value = -1;
    } finally {
      loading.value = false;
    }
  };

  const onInput = () => {
    scope.value = '';
    if (timer) clearTimeout(timer);
    timer = setTimeout(search, 250);
  };

  const useRecent = (kw: string) => {
    keyword.value = kw;
    search();
  };

  const go = (path: string) => {
    visible.value = false;
    router.push(path);
  };

  const open = (item: QuickSearchItem) => {
    saveRecent(keyword.value);
    visible.value = false;
    router.push(item.url);
  };

  const openActive = () => {
    const row = flatItems.value[activeIndex.value];
    if (row) open(row.item);
  };

  const onKeydown = (e: KeyboardEvent) => {
    if (!flatItems.value.length) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      activeIndex.value = (activeIndex.value + 1) % flatItems.value.length;
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      activeIndex.value = (activeIndex.value - 1 + flatItems.value.length) % flatItems.value.length;
    } else if (e.key === 'Enter') {
      e.preventDefault();
      openActive();
    }
  };

  const onGlobalKeydown = (e: KeyboardEvent) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      visible.value = true;
    }
  };

  watch(
    () => props.visible,
    async (v) => {
      if (v) {
        loadRecent();
        await nextTick();
        inputRef.value?.focus?.();
      } else {
        keyword.value = '';
        groups.value = [];
        scope.value = '';
        activeIndex.value = -1;
      }
    }
  );

  watch(scope, () => {
    activeIndex.value = flatItems.value.length ? 0 : -1;
  });

  watch(visibleGroups, () => {
    if (activeIndex.value >= flatItems.value.length) {
      activeIndex.value = flatItems.value.length ? 0 : -1;
    }
  });

  onMounted(() => {
    loadRecent();
    window.addEventListener('keydown', onGlobalKeydown);
  });

  onBeforeUnmount(() => {
    window.removeEventListener('keydown', onGlobalKeydown);
    if (timer) clearTimeout(timer);
  });
</script>

<style scoped lang="less">
  .gs { display: flex; flex-direction: column; gap: 12px; }
  .gs-hint-row {
    display: flex; align-items: center; justify-content: space-between;
    margin-top: -4px; color: var(--color-text-3); font-size: 12px;
  }
  .gs-kbd {
    padding: 1px 7px; border: 1px solid var(--color-border-2);
    border-radius: 4px; background: var(--color-fill-1);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }
  .gs-section-head {
    display: flex; align-items: center; justify-content: space-between;
    color: var(--color-text-2); font-size: 13px; font-weight: 500;
  }

  .gs-quick-grid {
    display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px;
  }
  .gs-quick {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px; text-align: left; cursor: pointer;
    border: 1px solid var(--color-border-2); border-radius: 8px;
    background: var(--color-bg-2); transition: border-color .15s, box-shadow .15s;
    &:hover {
      border-color: rgb(var(--arcoblue-5));
      box-shadow: 0 4px 12px rgba(22, 93, 255, .08);
    }
  }
  .gs-quick-icon {
    width: 34px; height: 34px; flex: 0 0 34px;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; font-size: 17px;
  }
  .gs-quick-main { min-width: 0; flex: 1; display: flex; flex-direction: column; gap: 2px; }
  .gs-quick-main b { color: var(--color-text-1); font-size: 13px; font-weight: 500; }
  .gs-quick-main small { color: var(--color-text-3); font-size: 11.5px; }
  .gs-quick-arrow { color: var(--color-text-4); flex: 0 0 auto; }

  .gs-recent { margin-top: 2px; }
  .gs-recent-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
  .gs-recent-tag { cursor: pointer; }

  .gs-scope-row { display: flex; align-items: center; gap: 6px; }
  .gs-scope {
    height: 28px; padding: 0 12px; border: 0; border-radius: 14px;
    background: var(--color-fill-2); color: var(--color-text-2);
    font-size: 12px; cursor: pointer;
    &:hover { color: rgb(var(--arcoblue-6)); }
    &.is-active { background: rgba(var(--arcoblue-6), .1); color: rgb(var(--arcoblue-6)); }
  }

  .gs-empty { padding: 34px 0 28px; text-align: center; color: var(--color-text-3); }
  .gs-empty-icon { font-size: 28px; color: var(--color-text-4); }
  .gs-empty p { margin: 8px 0 4px; color: var(--color-text-1); font-size: 14px; }
  .gs-empty span { font-size: 12px; }

  .gs-group { margin-top: 8px; }
  .gs-group-title {
    display: flex; align-items: center; gap: 7px;
    padding: 4px 2px 6px; color: var(--color-text-3);
    font-size: 12px; font-weight: 500;
  }
  .gs-group-icon {
    width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center;
    border-radius: 6px; font-size: 13px;
  }
  .gs-group-count { color: var(--color-text-4); font-weight: 400; }

  .gs-item {
    display: flex; align-items: center; gap: 10px;
    padding: 9px 10px; border-radius: 6px; cursor: pointer;
    &:hover, &.is-active { background: var(--color-fill-2); }
  }
  .gs-item-main { min-width: 0; flex: 1; }
  .gs-item-title {
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    color: var(--color-text-1); font-size: 13px; line-height: 20px;
  }
  .gs-item-sub {
    margin-top: 1px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    color: var(--color-text-3); font-size: 12px; line-height: 18px;
  }
  .gs-arrow { color: var(--color-text-4); flex: 0 0 auto; }

  .gs-footer {
    display: flex; align-items: center; justify-content: space-between;
    padding-top: 10px; border-top: 1px solid var(--color-border-2);
    color: var(--color-text-3); font-size: 11.5px;
  }

  @media (max-width: 640px) {
    .gs-quick-grid { grid-template-columns: 1fr 1fr; }
  }
</style>
