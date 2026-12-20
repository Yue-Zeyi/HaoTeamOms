<template>
  <a-drawer
    :visible="visible"
    title="店铺设置"
    :width="640"
    :footer="false"
    unmount-on-close
    @cancel="emit('update:visible', false)"
  >
    <a-spin :loading="loading" style="width: 100%">
      <a-alert v-if="shopLink" type="info" class="mb16">
        <template #title>
          我的店铺链接
          <a-link class="ml8" @click="copyLink">复制链接</a-link>
        </template>
        {{ shopLink }}
      </a-alert>

      <a-form :model="form" layout="vertical">
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="店铺名称">
              <a-input
                v-model="form.shop_config.site_name"
                :placeholder="`主系统：${baseline.site_name || '未配置'}`"
                :max-length="50"
                allow-clear
              />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="店铺标语">
              <a-input
                v-model="form.shop_config.h5_slogan"
                :placeholder="`主系统：${baseline.h5_slogan || '未配置'}`"
                :max-length="80"
                allow-clear
              />
            </a-form-item>
          </a-col>
        </a-row>

        <a-form-item label="客服联系方式">
          <a-input
            v-model="form.shop_config.site_contact"
            :placeholder="`主系统：${baseline.site_contact || '未配置'}`"
            :max-length="100"
            allow-clear
          />
        </a-form-item>

        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="客服二维码">
              <div class="asset-box">
                <a-upload :custom-request="uploadQr" :show-file-list="false" accept="image/*">
                  <template #upload-button>
                    <div class="asset-thumb">
                      <img v-if="form.shop_config.site_service_qr" :src="form.shop_config.site_service_qr" alt="qr" />
                      <div v-else class="asset-add"><icon-plus /><span>上传</span></div>
                    </div>
                  </template>
                </a-upload>
                <div class="asset-hint">
                  <a-link v-if="form.shop_config.site_service_qr" status="danger" @click="form.shop_config.site_service_qr = ''">移除</a-link>
                  <span v-else-if="baseline.site_service_qr">当前使用主系统二维码</span>
                  <span v-else>主系统也未配置</span>
                </div>
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="店铺 Logo">
              <div class="asset-box">
                <a-upload :custom-request="uploadLogo" :show-file-list="false" accept="image/*">
                  <template #upload-button>
                    <div class="asset-thumb">
                      <img v-if="form.shop_config.site_logo" :src="form.shop_config.site_logo" alt="logo" />
                      <div v-else class="asset-add"><icon-plus /><span>上传</span></div>
                    </div>
                  </template>
                </a-upload>
                <div class="asset-hint">
                  <a-link v-if="form.shop_config.site_logo" status="danger" @click="form.shop_config.site_logo = ''">移除</a-link>
                  <span v-else-if="baseline.site_logo">当前使用主系统 Logo</span>
                  <span v-else>主系统也未配置</span>
                </div>
              </div>
            </a-form-item>
          </a-col>
        </a-row>

        <a-form-item label="店铺公告" extra="显示在 C 端首页顶部，留空使用主系统公告">
          <a-textarea
            v-model="form.shop_config.h5_notice"
            :auto-size="{ minRows: 2, maxRows: 4 }"
            :placeholder="baseline.h5_notice ? `主系统：${baseline.h5_notice}` : '留空则使用主系统公告'"
            :max-length="200"
          />
        </a-form-item>

        <a-form-item label="页脚文案">
          <a-input
            v-model="form.shop_config.h5_footer"
            :placeholder="`主系统：${baseline.h5_footer || '未配置'}`"
            :max-length="100"
            allow-clear
          />
        </a-form-item>
      </a-form>

      <div class="drawer-actions">
        <a-button @click="emit('update:visible', false)">取消</a-button>
        <a-button type="primary" :loading="saving" @click="save">保存</a-button>
      </div>
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';
  import { getToken } from '@/utils/auth';

  const props = defineProps<{ visible: boolean }>();
  const emit = defineEmits<{ 'update:visible': [boolean] }>();

  const EMPTY = {
    site_name: '',
    h5_slogan: '',
    site_contact: '',
    site_service_qr: '',
    site_logo: '',
    h5_notice: '',
    h5_footer: '',
  };

  const loading = ref(false);
  const saving = ref(false);
  const shopCode = ref('');
  const siteUrl = ref('');
  const baseline = ref<Record<string, string>>({});
  const form = reactive<{ shop_config: Record<string, string> }>({ shop_config: { ...EMPTY } });

  const shopLink = computed(() => {
    if (!shopCode.value) return '';
    const base = String(siteUrl.value || '').trim().replace(/\/+$/, '') || window.location.origin;
    return `${base}/site/s/${shopCode.value}`;
  });

  const load = async () => {
    loading.value = true;
    try {
      const res = await axios.get<never, { code: number; data: any }>('/admin/admin/myShop');
      const d = res.data ?? {};
      shopCode.value = String(d.shop_code || '');
      siteUrl.value = String(d.site_url || '');
      baseline.value = d.shop_baseline ?? {};
      form.shop_config = { ...EMPTY, ...(d.shop_config ?? {}) };
    } catch {
      /* 错误由拦截器提示 */
    } finally {
      loading.value = false;
    }
  };

  watch(
    () => props.visible,
    (v) => {
      if (v) load();
    }
  );

  const copyLink = async () => {
    if (!shopLink.value) return;
    let ok = false;
    try {
      await navigator.clipboard.writeText(shopLink.value);
      ok = true;
    } catch {
      try {
        const ta = document.createElement('textarea');
        ta.value = shopLink.value;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        ok = document.execCommand('copy');
        document.body.removeChild(ta);
      } catch {
        ok = false;
      }
    }
    if (ok) Message.success('店铺链接已复制');
    else Message.warning('复制失败，请手动复制');
  };

  const uploadImage = async (file: File): Promise<string> => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('scene', 'shop');
    const token = getToken();
    const resp = await fetch('/admin/upload/image', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
      body: fd,
    });
    const json = await resp.json();
    if (json.code !== 0) throw new Error(json.msg || '上传失败');
    return json.data.url as string;
  };

  const makeUploader = (field: string) => (opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    uploadImage(file)
      .then((url) => {
        form.shop_config[field] = url;
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };

  const uploadQr = makeUploader('site_service_qr');
  const uploadLogo = makeUploader('site_logo');

  const save = async () => {
    saving.value = true;
    try {
      const res = await axios.post<never, { code: number; data: any }>('/admin/admin/saveMyShop', {
        shop_config: form.shop_config,
      });
      form.shop_config = { ...EMPTY, ...(res.data?.shop_config ?? {}) };
      Message.success('店铺设置已保存');
    } catch {
      /* 错误由拦截器提示 */
    } finally {
      saving.value = false;
    }
  };
</script>

<style scoped lang="less">
  .mb16 {
    margin-bottom: 16px;
  }

  .ml8 {
    margin-left: 8px;
  }

  .asset-box {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  .asset-thumb {
    display: flex;
    width: 96px;
    height: 96px;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border: 1px dashed var(--color-border-2);
    border-radius: 8px;
    background: var(--color-fill-1);
    cursor: pointer;

    img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }
  }

  .asset-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .asset-hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .drawer-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 8px;
    padding-top: 16px;
    border-top: 1px solid var(--color-border-1);
  }
</style>
