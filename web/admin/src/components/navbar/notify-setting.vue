<template>
  <a-drawer
    :visible="visible"
    title="通知设置"
    :width="820"
    :footer="false"
    unmount-on-close
    @cancel="emit('update:visible', false)"
  >
    <a-spin :loading="loading" style="width: 100%">
      <a-form-item label="使用推荐默认订阅">
        <a-switch v-model="form.use_default" />
        <span class="hint">开启后忽略个人事件配置，使用系统推荐默认值</span>
      </a-form-item>

      <a-alert v-if="form.use_default" type="warning" class="nt-alert">
        当前使用推荐默认订阅，下面的事件开关不会生效。
        <template #action>
          <a-button size="mini" type="outline" @click="form.use_default = false">改为个人配置</a-button>
        </template>
      </a-alert>

      <!-- 通知邮箱 -->
      <section class="nt-section">
        <header class="nt-head">
          <h4>我的通知邮箱</h4>
          <p>邮件通道的收件人，只在你自己订阅了「邮件」通道时使用</p>
        </header>
        <a-input
          v-model="form.notify_email"
          placeholder="you@example.com"
          allow-clear
          :error="!!mailError"
        />
        <div v-if="mailError" class="nt-err">{{ mailError }}</div>
      </section>

      <!-- 个人 Webhook -->
      <section v-if="webhookAvailable" class="nt-section">
        <header class="nt-head">
          <h4>我的 Webhook</h4>
          <p>只属于自己的机器人地址（如自己的企业微信群）。可在这里接收自己的订单通知。</p>
        </header>

        <div v-for="(w, i) in form.personal_webhooks" :key="w.id" class="nt-webhook">
          <a-row :gutter="8">
            <a-col :span="8">
              <a-input v-model="w.name" size="small" placeholder="名称" />
            </a-col>
            <a-col :span="6">
              <a-select v-model="w.format" size="small">
                <a-option v-for="f in meta.formats" :key="f.value" :value="f.value">{{ f.label }}</a-option>
              </a-select>
            </a-col>
            <a-col :span="10">
              <a-space :size="6">
                <a-switch v-model="w.enabled" size="small" />
                <a-button size="mini" class="op-btn op-danger-btn" @click="removeWebhook(i)">删除</a-button>
              </a-space>
            </a-col>
          </a-row>
          <a-input v-model="w.url" size="small" class="mt8" placeholder="https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=..." />
        </div>

        <a-button size="small" class="mt8" @click="addWebhook">
          <template #icon><icon-plus /></template>
          添加 Webhook
        </a-button>
      </section>

      <!-- 事件订阅 -->
      <section class="nt-section">
        <header class="nt-head">
          <h4>事件订阅</h4>
          <p v-if="form.use_default" class="is-muted">当前完全使用系统默认，关闭上面的开关可单独配置</p>
          <p v-else>只覆盖你改过的事件；没有改过的事件仍继承推荐默认，且不影响其他人</p>
          <p v-if="webhookAvailable && !allWebhooks.length" class="is-muted">
            还没有可用的 Webhook 群机器人；超管在「系统设置 → 消息通知 → Webhook 目标」添加共享群机器人后会出现在这里。
          </p>
          <p v-if="fixedChannels.some((c: any) => c.value === 'wecom_app') && !wecomAvailable" class="is-muted">
            当前账号未绑定企业微信，或「企业微信 → 应用消息通知」未开启；此时勾选「企业微信」不会投递。
          </p>
        </header>

        <div class="nt-sub">
          <template v-for="g in meta.events" :key="g.group">
            <div class="nt-group">{{ g.group }}</div>
            <div v-for="e in g.items" :key="e.value" class="nt-row">
              <span class="nt-row-name">
                <span class="nt-name">{{ e.label }}</span>
                <span class="nt-desc">{{ e.hint }}</span>
                <span
                  v-if="subOf(e.value).enabled && !subOf(e.value).channels.length"
                  class="nt-warn"
                >已开启但未选通道，不会发送</span>
              </span>
              <span class="nt-row-on">
                <a-switch
                  :model-value="subOf(e.value).enabled"
                  size="small"
                  :disabled="form.use_default"
                  @change="(v: any) => setEnabled(e.value, v)"
                />
              </span>
              <span class="nt-row-ch">
                <a-checkbox-group
                  :model-value="subOf(e.value).channels"
                  :disabled="form.use_default || !subOf(e.value).enabled"
                  @change="(v: any) => setChannels(e.value, v)"
                >
                  <a-checkbox
                    v-for="ch in fixedChannels"
                    :key="ch.value"
                    :value="ch.value"
                    :disabled="!ch.ready || (ch.value === 'wecom_app' && !wecomAvailable)"
                  >{{ ch.label }}</a-checkbox>
                  <a-checkbox v-for="w in allWebhooks" :key="w.id" :value="w.id">
                    群机器人 · {{ w.name || '未命名' }}{{ w._shared ? '（共享）' : '' }}
                  </a-checkbox>
                </a-checkbox-group>
              </span>
            </div>
          </template>
        </div>
      </section>

      <div class="nt-foot">
        <a-space>
          <a-button @click="emit('update:visible', false)">取消</a-button>
          <a-button type="primary" :loading="saving" :disabled="!loaded" @click="save">保存</a-button>
        </a-space>
      </div>
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';

  const props = defineProps<{ visible: boolean }>();
  const emit = defineEmits<{ 'update:visible': [boolean] }>();

  const loading = ref(false);
  const saving = ref(false);
  /** 只有成功加载个人配置后才允许保存，避免用空表单覆盖 */
  const loaded = ref(false);

  const meta = reactive<Record<string, any>>({ events: [], channels: [], formats: [] });

  const form = reactive<Record<string, any>>({
    use_default: false,
    notify_email: '',
    wecom_bound: false,
    wecom_ready: false,
    personal_webhooks: [] as Array<Record<string, any>>,
    shared_webhooks: [] as Array<Record<string, any>>,
    subscriptions: {} as Record<string, any>,
    effective: {} as Record<string, any>,
  });

  const mailError = ref('');

  /**
   * PHP 空数组会被编码成 JSON `[]`；如果直接赋给 subscriptions，
   * 后续用 order.shipped 这类字符串键写入时，JSON.stringify 会丢掉这些键。
   * 统一归一化成普通对象，保证第一次个人配置也能保存。
   */
  const normalizeMap = (v: any): Record<string, any> => {
    if (!v || typeof v !== 'object' || Array.isArray(v)) return {};
    return { ...v };
  };

  /** 企业微信通道是否真的可用（已绑定成员 + 应用消息已启用 + 管理员允许） */
  const wecomAvailable = computed(() => {
    const ch = (meta.channels as Array<Record<string, any>>).find((c) => c.value === 'wecom_app');
    return !!form.wecom_bound && !!ch?.ready;
  });

  /** 管理员允许使用的固定通道（Webhook 单独按目标渲染） */
  const fixedChannels = computed(() =>
    (meta.channels as Array<Record<string, any>>).filter(
      (ch) => ch.value !== 'webhook' && ch.available !== false
    )
  );

  /** Webhook 通道是否被管理员允许 */
  const webhookAvailable = computed(() =>
    (meta.channels as Array<Record<string, any>>).some(
      (ch) => ch.value === 'webhook' && ch.available !== false
    )
  );

  const enabledWebhooks = computed(() =>
    (form.personal_webhooks as Array<Record<string, any>>).filter((w) => w.enabled)
  );

  /** 个人 Webhook + 全局共享 Webhook；共享目标由超管统一维护 */
  const allWebhooks = computed<Array<Record<string, any>>>(() => {
    if (!webhookAvailable.value) return [];
    return [
      ...(form.shared_webhooks as Array<Record<string, any>>)
        .filter((w) => w.enabled !== false)
        .map((w) => ({ ...w, _shared: true })),
      ...enabledWebhooks.value.map((w) => ({ ...w, _shared: false })),
    ];
  });

  /** 取某事件当前展示的订阅（未单独配置时展示有效值 = 继承来的） */
  const subOf = (event: string) => {
    const own = form.subscriptions[event];
    if (own) return own;
    const eff = form.effective[event] ?? { enabled: false, channels: [] };
    return { enabled: !!eff.enabled, channels: [...(eff.channels || [])] };
  };

  const setEnabled = (event: string, v: any) => {
    const cur = subOf(event);
    form.subscriptions[event] = {
      enabled: !!v,
      channels: cur.channels?.length ? cur.channels : ['site'],
      level: form.effective[event]?.level ?? 1,
    };
  };

  const setChannels = (event: string, v: any) => {
    const cur = subOf(event);
    form.subscriptions[event] = {
      enabled: cur.enabled,
      channels: Array.isArray(v) ? [...v] : [],
      level: form.effective[event]?.level ?? 1,
    };
  };

  const addWebhook = () => {
    form.personal_webhooks.push({
      id: `pw_${Date.now().toString(36)}`,
      name: '',
      url: '',
      format: 'wecom',
      enabled: true,
    });
  };

  const removeWebhook = (i: number) => {
    form.personal_webhooks.splice(i, 1);
  };

  const load = async () => {
    loading.value = true;
    loaded.value = false;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/my');
      const d = r.data ?? {};
      Object.assign(meta, {
        events: d.events ?? [],
        channels: d.channels ?? [],
        formats: d.formats ?? [],
      });
      form.use_default = !!d.use_default;
      form.notify_email = d.notify_email ?? '';
      form.wecom_bound = !!d.wecom_bound;
      form.wecom_ready = !!d.wecom_ready;
      form.personal_webhooks = d.personal_webhooks ?? [];
      form.shared_webhooks = d.shared_webhooks ?? [];
      form.subscriptions = normalizeMap(d.subscriptions);
      form.effective = normalizeMap(d.effective);
      loaded.value = true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '通知设置加载失败，请稍后重试');
    } finally {
      loading.value = false;
    }
  };

  const save = async () => {
    if (!loaded.value) {
      Message.warning('通知设置尚未加载成功，请稍后重试');
      return;
    }
    // 前端先校验邮箱格式，避免提交后才报错
    mailError.value = '';
    const mail = String(form.notify_email || '').trim();
    if (mail !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) {
      mailError.value = '邮箱格式不正确';
      return;
    }

    saving.value = true;
    try {
      await axios.post('/admin/notify/saveMy', {
        use_default: !!form.use_default,
        notify_email: mail,
        personal_webhooks: form.personal_webhooks,
        subscriptions: normalizeMap(form.subscriptions),
      });
      Message.success('已保存');
      emit('update:visible', false);
    } catch (e: any) {
      const msg = e?.msg || '保存失败';
      if (msg.includes('邮箱')) mailError.value = msg;
      else Message.error(msg);
    } finally {
      saving.value = false;
    }
  };

  watch(
    () => props.visible,
    (v) => {
      if (v) load();
    }
  );
</script>

<script lang="ts">
  export default { name: 'NotifySettingDrawer' };
</script>

<style scoped lang="less">
  .hint {
    margin-left: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .nt-err {
    margin-top: 4px;
    color: rgb(var(--red-6));
    font-size: 12px;
  }

  .nt-alert {
    margin-bottom: 14px;
  }

  .nt-section {
    padding: 16px;
    margin-bottom: 14px;
    background: var(--color-fill-2);
    border-radius: 8px;
  }

  .nt-head {
    margin-bottom: 12px;

    h4 {
      margin: 0;
      color: var(--color-text-1);
      font-weight: 600;
      font-size: 13px;
    }

    p {
      margin: 2px 0 0;
      color: var(--color-text-3);
      font-size: 12px;
      line-height: 17px;
    }

    .is-muted {
      color: rgb(var(--orange-6));
    }
  }

  .nt-webhook {
    padding: 10px 12px;
    margin-bottom: 8px;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-sub {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-group {
    padding: 6px 12px;
    color: var(--color-text-3);
    font-weight: 600;
    font-size: 12px;
    background: var(--color-fill-1);
  }

  .nt-row {
    display: grid;
    // 名称吃掉剩余 / 开关 48 / 通道 148
    grid-template-columns: minmax(0, 1fr) 48px minmax(260px, 1.2fr);
    align-items: center;
    gap: 6px;
    min-height: 52px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
  }

  .nt-row-name {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
    padding-right: 8px;
  }

  .nt-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 12.5px;
    line-height: 17px;
  }

  .nt-desc {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
  }

  .nt-warn {
    color: rgb(var(--orange-6));
    font-size: 11px;
    line-height: 15px;
  }

  .nt-row-on,
  .nt-row-ch {
    display: flex;
    align-items: center;
  }

  // 通道复选框允许换行（个人 webhook 多时不会溢出）
  .nt-row-ch {
    :deep(.arco-checkbox-group) {
      display: flex;
      flex-wrap: wrap;
      row-gap: 4px;
    }

    :deep(.arco-checkbox) {
      margin-right: 10px;
      font-size: 12px;
      white-space: nowrap;
    }
  }

  .nt-foot {
    display: flex;
    justify-content: flex-end;
    padding-top: 12px;
    border-top: 1px solid var(--color-border-2);
  }

  .mt8 {
    margin-top: 8px;
  }
</style>
