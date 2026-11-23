<template>
  <div class="container">
    <Breadcrumb :items="['menu.risk', '照片清理']" />

    <!-- 概览 -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="6" v-for="s in statCards" :key="s.label">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-body">
            <div class="stat-icon" :style="{ background: s.bg, color: s.color }">
              <component :is="s.icon" />
            </div>
            <div class="stat-meta">
              <div class="stat-value" :style="{ color: s.color }">{{ s.value }}</div>
              <div class="stat-label">{{ s.label }}</div>
            </div>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <a-tabs v-model:active-key="tab" type="line" size="large">
        <!-- ==================== 清理 ==================== -->
        <a-tab-pane key="clean" title="清理">
          <a-alert type="warning" class="mb16">
            照片是客户敏感数据，清理前请确认上游已无需复核、售后举证期已过。
            建议先用「预览」看清将删除什么，再执行。
          </a-alert>

          <div class="setting-section">
            <header class="section-head">
              <h3 class="section-title">清理规则</h3>
              <p class="section-desc">
                只清理「已完成 / 订单失败」且完结超过保留期的订单照片；
                在途订单、推送失败订单的照片一律不动
              </p>
            </header>

            <a-form :model="policy" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="6">
                  <a-form-item label="启用自动清理">
                    <a-switch v-model="policy.enabled" />
                    <p class="hint-line">开启后由定时任务按规则执行（默认关闭）</p>
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="保留天数">
                    <a-input-number v-model="policy.retain_days" :min="1" :max="3650" style="width: 100%" />
                    <p class="hint-line">订单完结后保留多少天再允许清理</p>
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="单次处理上限">
                    <a-input-number v-model="policy.batch_limit" :min="1" :max="10000" style="width: 100%" />
                    <p class="hint-line">防止一次扫描太久拖慢系统</p>
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="保护推送失败订单">
                    <a-switch v-model="policy.keep_failed_push" />
                    <p class="hint-line">推送失败的订单照片保留，便于重推</p>
                  </a-form-item>
                </a-col>
              </a-row>
              <a-space>
                <a-button type="primary" :loading="savingPolicy" @click="savePolicy">保存规则</a-button>
              </a-space>
            </a-form>
          </div>

          <div class="setting-section mt16">
            <header class="section-head">
              <h3 class="section-title">执行清理</h3>
              <p class="section-desc">先预览确认，再执行删除。每次执行都会记入日志</p>
            </header>

            <a-space>
              <a-button :loading="scanning" @click="doScan">
                <template #icon><icon-search /></template>
                预览将清理的照片
              </a-button>
              <a-button
                type="primary"
                status="danger"
                :loading="running"
                :disabled="!scanResult || !scanResult.candidates.length"
                @click="doRun"
              >
                <template #icon><icon-delete /></template>
                执行清理{{ scanResult ? `（${scanResult.candidates.length} 个）` : '' }}
              </a-button>
            </a-space>

            <div v-if="scanResult" class="mt16">
              <a-descriptions :column="4" size="medium" bordered>
                <a-descriptions-item label="候选文件">{{ scanResult.candidates.length }} 个</a-descriptions-item>
                <a-descriptions-item label="可释放空间">{{ fmtSize(scanResult.total_size) }}</a-descriptions-item>
                <a-descriptions-item label="规则保留天数">{{ scanResult.policy.retain_days }} 天</a-descriptions-item>
                <a-descriptions-item label="跳过（非本地/已清理）">
                  {{ skipTotal }}
                </a-descriptions-item>
              </a-descriptions>

              <a-table
                v-if="scanResult.candidates.length"
                class="mt16"
                :data="scanResult.candidates"
                :bordered="false"
                :pagination="{ pageSize: 10, showTotal: true }"
                :scroll="{ x: 700 }"
                row-key="file"
              >
                <template #columns>
                  <a-table-column title="订单号" data-index="order_no" :width="160" />
                  <a-table-column title="照片类型" :width="120">
                    <template #cell="{ record }">{{ photoLabel(record.photo_key) }}</template>
                  </a-table-column>
                  <a-table-column title="文件" :width="300">
                    <template #cell="{ record }"><span class="mono">{{ record.file }}</span></template>
                  </a-table-column>
                  <a-table-column title="大小" :width="100" align="right">
                    <template #cell="{ record }">{{ fmtSize(record.size) }}</template>
                  </a-table-column>
                  <a-table-column title="完结时间" data-index="completed_at" :width="170" />
                </template>
              </a-table>
              <a-empty v-else :description="`没有符合条件的照片（保留期 ${policy.retain_days} 天内）`" class="mt16" />
            </div>
          </div>

          <!-- 孤儿文件清理（历史遗留兜底）-->
          <div class="setting-section mt16">
            <header class="section-head">
              <h3 class="section-title">孤儿文件清理</h3>
              <p class="section-desc">
                扫描本地存储中「没有任何记录引用」的图片（换图/删产品遗留的旧文件）。
                系统内置资源（logo、海报底图）永不删除
              </p>
            </header>

            <a-space>
              <a-button :loading="orphanScanning" @click="scanOrphans">
                <template #icon><icon-search /></template>
                扫描孤儿文件
              </a-button>
              <a-button
                type="primary"
                status="danger"
                :loading="orphanCleaning"
                :disabled="!orphanResult || !orphanResult.orphans.length"
                @click="cleanOrphans"
              >
                清理孤儿文件{{ orphanResult ? `（${orphanResult.orphans.length} 个）` : '' }}
              </a-button>
            </a-space>

            <div v-if="orphanResult" class="mt16">
              <a-descriptions :column="3" size="medium" bordered>
                <a-descriptions-item label="扫描文件">{{ orphanResult.scanned }} 个</a-descriptions-item>
                <a-descriptions-item label="孤儿文件">{{ orphanResult.orphans.length }} 个</a-descriptions-item>
                <a-descriptions-item label="可释放">
                  {{ fmtSize(orphanResult.orphans.reduce((a: number, o: any) => a + o.size, 0)) }}
                </a-descriptions-item>
              </a-descriptions>

              <a-table
                v-if="orphanResult.orphans.length"
                class="mt16"
                :data="orphanResult.orphans"
                :bordered="false"
                :pagination="{ pageSize: 10, showTotal: true }"
                :scroll="{ x: 640 }"
                row-key="url"
              >
                <template #columns>
                  <a-table-column title="文件路径" :width="420">
                    <template #cell="{ record }"><span class="mono">{{ record.url }}</span></template>
                  </a-table-column>
                  <a-table-column title="大小" :width="110" align="right">
                    <template #cell="{ record }">{{ fmtSize(record.size) }}</template>
                  </a-table-column>
                  <a-table-column title="修改时间" data-index="mtime" :width="150" />
                </template>
              </a-table>
              <a-empty v-else description="没有孤儿文件，存储很干净" class="mt16" />
            </div>
          </div>
        </a-tab-pane>

        <!-- ==================== 日志 ==================== -->
        <a-tab-pane key="logs" title="清理日志">
          <a-table
            :data="logs"
            :loading="logsLoading"
            :bordered="false"
            :pagination="{ current: logPage, pageSize: logPageSize, total: logTotal, showTotal: true }"
            :scroll="{ x: 900 }"
            row-key="id"
            @page-change="onLogPage"
          >
            <template #columns>
              <a-table-column title="时间" data-index="created_at" :width="170" />
              <a-table-column title="方式" :width="80" align="center">
                <template #cell="{ record }">
                  <a-tag :color="record.mode === 2 ? 'arcoblue' : 'gray'" size="small">
                    {{ record.mode === 2 ? '定时' : '手动' }}
                  </a-tag>
                </template>
              </a-table-column>
              <a-table-column title="操作人" data-index="operator" :width="110" />
              <a-table-column title="扫描" data-index="scanned" :width="80" align="right" />
              <a-table-column title="删除" :width="80" align="right">
                <template #cell="{ record }"><span class="c-strong">{{ record.deleted }}</span></template>
              </a-table-column>
              <a-table-column title="释放" :width="100" align="right">
                <template #cell="{ record }">{{ fmtSize(record.freed_bytes) }}</template>
              </a-table-column>
              <a-table-column title="失败" :width="80" align="right">
                <template #cell="{ record }">
                  <span :class="record.failed > 0 ? 'c-bad' : 'c-weak'">{{ record.failed }}</span>
                </template>
              </a-table-column>
              <a-table-column title="耗时" :width="90" align="right">
                <template #cell="{ record }">{{ record.cost_ms }} ms</template>
              </a-table-column>
              <a-table-column title="状态" :width="100" align="center">
                <template #cell="{ record }">
                  <a-tag :color="statusColor(record.status)" size="small">{{ statusText(record.status) }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="规则" :width="200">
                <template #cell="{ record }">
                  <a-tooltip :content="record.policy">
                    <span class="note-ellipsis">{{ policyBrief(record.policy) }}</span>
                  </a-tooltip>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>
      </a-tabs>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import { IconSearch, IconDelete, IconFile, IconStorage } from '@arco-design/web-vue/es/icon';
  import axios from 'axios';

  const tab = ref('clean');

  /* ---------------- 概览 ---------------- */
  const stats = reactive<Record<string, any>>({ files: 0, bytes: 0, last_run: '' });

  const statCards = computed(() => [
    {
      label: '照片文件数', value: stats.files,
      icon: IconFile, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))',
    },
    {
      label: '占用空间', value: fmtSize(stats.bytes),
      icon: IconStorage, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))',
    },
    {
      label: '上次清理', value: stats.last_run ? stats.last_run.slice(5, 16) : '从未',
      icon: IconDelete, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))',
    },
  ]);

  /* ---------------- 规则 ---------------- */
  const policy = reactive<Record<string, any>>({
    enabled: false, retain_days: 90, batch_limit: 500, keep_failed_push: true,
  });
  const savingPolicy = ref(false);

  const loadStats = async () => {
    const r = await axios.get<never, { code: number; data: any }>('/admin/photo_clean/stats');
    Object.assign(stats, r.data?.stats ?? {});
    Object.assign(policy, r.data?.policy ?? {});
  };

  const savePolicy = async () => {
    savingPolicy.value = true;
    try {
      await axios.post('/admin/photo_clean/savePolicy', {
        enabled: policy.enabled,
        retain_days: policy.retain_days,
        batch_limit: policy.batch_limit,
        keep_failed_push: policy.keep_failed_push,
      });
      Message.success('规则已保存');
      await loadStats();
    } finally {
      savingPolicy.value = false;
    }
  };

  /* ---------------- 扫描 / 执行 ---------------- */
  const scanning = ref(false);
  const running = ref(false);
  const scanResult = ref<any>(null);

  const skipTotal = computed(() => {
    const s = scanResult.value?.skipped ?? {};
    return Object.values(s).reduce((a: number, b: any) => a + Number(b || 0), 0);
  });

  const doScan = async () => {
    scanning.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/photo_clean/scan');
      scanResult.value = r.data;
      if (!r.data?.candidates?.length) Message.info('没有符合条件的照片');
    } finally {
      scanning.value = false;
    }
  };

  const doRun = async () => {
    const n = scanResult.value?.candidates?.length ?? 0;
    Modal.confirm({
      title: '确认执行清理？',
      content: `将永久删除 ${n} 个照片文件，释放约 ${fmtSize(scanResult.value?.total_size ?? 0)}。删除后不可恢复。`,
      okText: '确认删除',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        running.value = true;
        try {
          const r = await axios.post<never, { code: number; data: any }>('/admin/photo_clean/run', {
            dry_run: false,
          });
          const d = r.data ?? {};
          Message.success(`已清理 ${d.deleted} 个文件，释放 ${fmtSize(d.freed_bytes)}`);
          scanResult.value = null;
          await loadStats();
          await loadLogs();
        } finally {
          running.value = false;
        }
      },
    });
  };

  /* ---------------- 孤儿文件 ---------------- */
  const orphanScanning = ref(false);
  const orphanCleaning = ref(false);
  const orphanResult = ref<any>(null);

  const scanOrphans = async () => {
    orphanScanning.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/storage/orphans');
      orphanResult.value = r.data;
      if (!r.data?.orphans?.length) Message.info('没有孤儿文件');
    } finally {
      orphanScanning.value = false;
    }
  };

  const cleanOrphans = async () => {
    const n = orphanResult.value?.orphans?.length ?? 0;
    const size = orphanResult.value?.orphans?.reduce((a: number, o: any) => a + o.size, 0) ?? 0;
    Modal.confirm({
      title: '确认清理孤儿文件？',
      content: `将永久删除 ${n} 个无引用文件，释放约 ${fmtSize(size)}。系统资源与仍被引用的文件不会被删除。`,
      okText: '确认清理',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        orphanCleaning.value = true;
        try {
          const r = await axios.get<never, { code: number; data: any }>('/admin/storage/orphans', {
            params: { execute: 1 },
          });
          Message.success(`已清理 ${r.data?.deleted ?? 0} 个文件，释放 ${fmtSize(r.data?.freed_bytes ?? 0)}`);
          orphanResult.value = null;
          await loadStats();
          await loadLogs();
        } finally {
          orphanCleaning.value = false;
        }
      },
    });
  };

  /* ---------------- 日志 ---------------- */
  const logs = ref<any[]>([]);
  const logsLoading = ref(false);
  const logPage = ref(1);
  const logPageSize = ref(20);
  const logTotal = ref(0);

  const loadLogs = async () => {
    logsLoading.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/photo_clean/logs', {
        params: { page: logPage.value, pageSize: logPageSize.value },
      });
      logs.value = r.data?.list ?? [];
      logTotal.value = r.data?.total ?? 0;
    } finally {
      logsLoading.value = false;
    }
  };

  const onLogPage = (p: number) => {
    logPage.value = p;
    loadLogs();
  };

  watch(tab, (t) => {
    if (t === 'logs' && !logs.value.length) loadLogs();
  });

  /* ---------------- 工具 ---------------- */
  const fmtSize = (b: any) => {
    const n = Number(b || 0);
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / 1024 / 1024).toFixed(2)} MB`;
  };

  const PHOTO_LABELS: Record<string, string> = {
    idcard_front: '身份证人像面',
    idcard_back: '身份证国徽面',
    idcard_hand: '免冠人像照',
    photo4: '第四照',
  };
  const photoLabel = (k: string) => PHOTO_LABELS[k] ?? k;

  const statusText = (s: number) => ({ 1: '成功', 2: '部分失败', 3: '失败' } as Record<number, string>)[s] ?? '-';
  const statusColor = (s: number) => ({ 1: 'green', 2: 'orange', 3: 'red' } as Record<number, string>)[s] ?? 'gray';

  const policyBrief = (raw: string) => {
    try {
      const p = JSON.parse(raw || '{}');
      return `保留 ${p.retain_days} 天 · 上限 ${p.batch_limit}${p.dry_run ? ' · 预览' : ''}`;
    } catch {
      return raw?.slice(0, 40) ?? '-';
    }
  };

  onMounted(async () => {
    await loadStats();
  });
</script>

<style scoped lang="less">
  .stat-row { margin-bottom: 16px; }

  .stat-card {
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  }

  .stat-body {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 4px 0;
  }

  .stat-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    font-size: 19px;
    border-radius: 10px;
  }

  .stat-value {
    font-weight: 600;
    font-size: 21px;
    line-height: 27px;
    letter-spacing: -0.3px;
    font-variant-numeric: tabular-nums;
  }

  .stat-label {
    margin-top: 1px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .setting-section {
    padding: 16px 20px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .section-head { margin-bottom: 16px; }

  .section-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
    line-height: 20px;
  }

  .section-desc {
    margin: 3px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .hint-line {
    display: block;
    width: 100%;
    margin: 6px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  :deep(.arco-form-item-content) { display: block; }

  .mono {
    color: var(--color-text-2);
    font-family: Menlo, Consolas, monospace;
    font-size: 11.5px;
  }

  .note-ellipsis {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .c-strong { color: var(--color-text-1); font-weight: 600; }
  .c-bad { color: rgb(var(--red-6)); font-weight: 500; }
  .c-weak { color: var(--color-text-3); }

  .mb16 { margin-bottom: 16px; }
  .mt16 { margin-top: 16px; }
</style>
