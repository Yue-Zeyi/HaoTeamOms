<template>
  <div class="container">
    <Breadcrumb :items="['menu.settings']" />
    <a-card class="general-card" :bordered="false">
      <a-spin :loading="loading" style="width: 100%">
        <a-tabs v-model:active-key="tab" type="line" size="large" class="setting-tabs">
          <!-- ================= Tab 1 基础信息 ================= -->
          <a-tab-pane key="site" title="基础信息">
            <div class="pane-wrap">
              <!-- 站点信息 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">站点信息</h3>
                  <p class="section-desc">显示在 C 端页面标题、管理端侧栏与页脚</p>
                </header>
                <a-form :model="form" layout="vertical">
                  <a-row :gutter="20">
                    <a-col :xs="24" :md="12">
                      <a-form-item label="系统名称" field="site_name">
                        <a-input v-model="form.site_name" placeholder="如 号卡极团Mini" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="站点域名" field="site_url" extra="照片外链给上游用，需含协议">
                        <a-input v-model="form.site_url" placeholder="https://ownka.com" allow-clear />
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
              </section>

              <!-- 品牌素材 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">品牌素材</h3>
                  <p class="section-desc">建议 PNG 透明底，尺寸不超过 512×512</p>
                </header>
                <div class="upload-row">
                  <div class="upload-item">
                    <div class="upload-label">系统 Logo</div>
                    <a-upload :custom-request="uploadLogo" :show-file-list="false" accept="image/*">
                      <template #upload-button>
                        <div class="img-box">
                          <img v-if="form.site_logo" :src="form.site_logo" alt="logo" />
                          <div v-else class="img-add"><icon-plus /><span>上传</span></div>
                        </div>
                      </template>
                    </a-upload>
                    <a-button v-if="form.site_logo" type="text" size="mini" status="danger" @click="form.site_logo = ''">
                      移除
                    </a-button>
                  </div>
                  <div class="upload-item">
                    <div class="upload-label">客服二维码</div>
                    <a-upload :custom-request="uploadQr" :show-file-list="false" accept="image/*">
                      <template #upload-button>
                        <div class="img-box">
                          <img v-if="form.site_service_qr" :src="form.site_service_qr" alt="qr" />
                          <div v-else class="img-add"><icon-plus /><span>上传</span></div>
                        </div>
                      </template>
                    </a-upload>
                    <a-button v-if="form.site_service_qr" type="text" size="mini" status="danger" @click="form.site_service_qr = ''">
                      移除
                    </a-button>
                  </div>
                  <div class="upload-tip">二维码显示在 C 端「联系客服」弹窗</div>
                </div>
              </section>

              <!-- C 端文案 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">C 端文案</h3>
                  <p class="section-desc">公告显示在 H5 首页顶部，页脚显示在每页底部</p>
                </header>
                <a-form :model="form" layout="vertical">
                  <a-row :gutter="20">
                    <a-col :xs="24" :md="12">
                      <a-form-item label="店铺标语" field="h5_slogan" extra="显示在 C 端店铺头图下方，如「正规号卡 · 官方直发 · 全程售后」">
                        <a-input v-model="form.h5_slogan" placeholder="正规号卡 · 官方直发 · 全程售后" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="客服联系方式" field="site_contact">
                        <a-input v-model="form.site_contact" placeholder="微信 / QQ / 电话" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="C 端公告" field="h5_notice">
                        <a-textarea v-model="form.h5_notice" :auto-size="{ minRows: 2, maxRows: 4 }" placeholder="如：本平台仅办理正规运营商号卡，请勿转售" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="C 端页脚文案" field="h5_footer">
                        <a-input v-model="form.h5_footer" placeholder="如：© 2026 号卡极团Mini" allow-clear />
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
              </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 2 接口服务 ================= -->
          <a-tab-pane key="api" title="接口服务">
            <div class="pane-wrap">
            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">ApiZes 接口</h3>
                <p class="section-desc">实时在网 / 三要素核验 / 短信验证码 / 物流轨迹，启用后可在订单页一键查询</p>
              </header>
            <a-form :model="api" layout="vertical">
              <a-form-item label="启用 ApiZes">
                <a-switch v-model="api.enabled" />
                <span class="inline-hint">关闭时订单页查询按钮与 C 端验证会提示未配置</span>
              </a-form-item>

              <a-row :gutter="16">
                <a-col :span="12">
                  <a-form-item label="接口地址 base_url" field="api.base_url">
                    <a-input v-model="api.base_url" placeholder="https://api.apizes.com" allow-clear />
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="UID" field="api.uid">
                    <a-input v-model="api.uid" placeholder="用户 ID" allow-clear />
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="密钥 secret_key" field="api.secret_key">
                    <a-input-password v-model="api.secret_key" placeholder="签名密钥" allow-clear />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
                <a-col :span="12">
                  <a-form-item label="超时时间（秒）">
                    <a-input-number v-model="api.timeout" :min="3" :max="60" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="12">
                  <a-form-item label="连通性测试" extra="调用余额接口，免费不扣积分">
                    <a-button :loading="testing" @click="testApiZes">
                      <template #icon><icon-thunderbolt /></template>
                      测试连接
                    </a-button>
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>

            </section>
            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">短信验证码</h3>
                <p class="section-desc">复用上方 ApiZes 通道发送，按产品 verify_mode 决定是否启用</p>
              </header>
            <a-form :model="sms" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="验证码位数">
                    <a-input-number v-model="sms.code_length" :min="4" :max="8" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="有效期（秒）">
                    <a-input-number v-model="sms.expire_seconds" :min="60" :max="1800" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="同一手机号每日上限">
                    <a-input-number v-model="sms.daily_limit" :min="1" :max="50" style="width: 100%" />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
            </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 3 支付配置 ================= -->
          <a-tab-pane key="pay" title="支付配置">
            <div class="pane-wrap">
              <!-- ===== 支付方式 → 网关 ===== -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">C 端支付方式</h3>
                  <p class="section-desc">
                    下单页只展示支付宝、微信两个入口。为每个入口选择一个网关；
                    选「官方」后再到下方通道配置里填写凭证并勾选可用能力
                  </p>
                </header>

                <div class="gateway-list">
                  <div v-for="pm in PAY_METHODS" :key="pm.code" class="gateway-row">
                    <div class="gateway-info">
                      <van-icon-like class="gateway-icon" :style="{ color: pm.color }" />
                      <span class="gateway-name">{{ pm.name }}</span>
                    </div>
                    <a-radio-group v-model="pay.gateways[pm.code]" type="button" class="gateway-radios">
                      <a-radio value="">关闭</a-radio>
                      <a-radio :value="pm.code">{{ pm.officialName }}</a-radio>
                      <a-radio value="epay">易支付</a-radio>
                    </a-radio-group>
                    <div class="gateway-hint">{{ gatewayHint(pm.code) }}</div>
                  </div>
                </div>

                <a-alert v-if="!hasAnyGateway" type="warning">
                  两个入口都关闭时，C 端下单将无法支付（价格为 0 的免费产品除外）
                </a-alert>
              </section>

              <!-- ===== 通道凭证 ===== -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">通道配置</h3>
                  <p class="section-desc">凭证可以随时填写并保存，是否生效由上方「C 端支付方式」的选择决定</p>
                </header>

                <!-- 支付宝官方 -->
                <div class="pay-block" >
                  <div class="pay-head">
                    <span class="pay-title">支付宝官方</span>
                    <a-tag v-if="providerUsed('alipay')" color="green" size="small">使用中</a-tag>
                    <a-tag v-else size="small">未使用</a-tag>
                  </div>
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="APPID">
                        <a-input v-model="pay.alipay.app_id" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="16">
                      <a-form-item label="网关" extra="沙箱：https://openapi.alipaydev.com/gateway.do">
                        <a-input v-model="pay.alipay.gateway" allow-clear  />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="12">
                      <a-form-item label="应用私钥（RSA2）">
                        <a-textarea v-model="pay.alipay.private_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                          placeholder="-----BEGIN RSA PRIVATE KEY-----"  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="支付宝公钥（验签用）">
                        <a-textarea v-model="pay.alipay.public_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                          placeholder="-----BEGIN PUBLIC KEY-----"  />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <a-form-item label="可用能力" extra="电脑访问优先电脑网站、手机优先手机网站；都没勾会回退到当面付">
                    <a-checkbox-group v-model="pay.alipay.methodList">
                      <a-checkbox
                        v-for="s in PROVIDER_SCENES.alipay"
                        :key="s.value"
                        :value="s.value"
                      >
                        {{ s.label }}
                      </a-checkbox>
                    </a-checkbox-group>
                  </a-form-item>
                  <div class="pay-callback">回调地址：<code>{{ callbackBase }}/callback/pay/alipayNotify</code></div>
                </div>

                <!-- 微信支付官方 -->
                <div class="pay-block" >
                  <div class="pay-head">
                    <span class="pay-title">微信支付官方</span>
                    <a-tag v-if="providerUsed('wxpay')" color="green" size="small">使用中</a-tag>
                    <a-tag v-else size="small">未使用</a-tag>
                    <div style="flex:1"></div>
                    <a-radio-group v-model="pay.wxpay.version" type="button" size="small" >
                      <a-radio value="v3">V3</a-radio>
                      <a-radio value="v2">V2</a-radio>
                    </a-radio-group>
                  </div>
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="APPID">
                        <a-input v-model="pay.wxpay.app_id" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item label="商户号 MchID">
                        <a-input v-model="pay.wxpay.mch_id" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item v-if="pay.wxpay.version === 'v2'" label="API 密钥">
                        <a-input-password v-model="pay.wxpay.api_key" allow-clear  />
                      </a-form-item>
                      <a-form-item v-else label="APIv3 密钥">
                        <a-input-password v-model="pay.wxpay.api_v3_key" allow-clear  />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <template v-if="pay.wxpay.version === 'v3'">
                    <a-row :gutter="16">
                      <a-col :xs="24" :md="8">
                        <a-form-item label="证书序列号">
                          <a-input v-model="pay.wxpay.serial_no" allow-clear  />
                        </a-form-item>
                      </a-col>
                      <a-col :xs="24" :md="8">
                        <a-form-item label="商户私钥">
                          <a-textarea v-model="pay.wxpay.private_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                            placeholder="-----BEGIN PRIVATE KEY-----"  />
                        </a-form-item>
                      </a-col>
                      <a-col :xs="24" :md="8">
                        <a-form-item label="微信支付公钥">
                          <a-textarea v-model="pay.wxpay.platform_public_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                            placeholder="-----BEGIN PUBLIC KEY-----"  />
                        </a-form-item>
                      </a-col>
                    </a-row>
                  </template>
                  <a-form-item label="可用能力" extra="微信内优先 JSAPI、手机优先 H5、电脑优先扫码">
                    <a-checkbox-group v-model="pay.wxpay.methodList">
                      <a-checkbox
                        v-for="s in PROVIDER_SCENES.wxpay"
                        :key="s.value"
                        :value="s.value"
                      >
                        {{ s.label }}
                      </a-checkbox>
                    </a-checkbox-group>
                  </a-form-item>
                  <div class="pay-callback">回调地址：<code>{{ callbackBase }}/callback/pay/wxpayNotify</code></div>
                </div>

                <!-- 易支付 -->
                <div class="pay-block" >
                  <div class="pay-head">
                    <span class="pay-title">易支付（聚合）</span>
                    <a-tag v-if="providerUsed('epay')" color="green" size="small">使用中</a-tag>
                    <a-tag v-else size="small">未使用</a-tag>
                    <div style="flex:1"></div>
                    <a-radio-group v-model="pay.epay.version" type="button" size="small" >
                      <a-radio value="v2">V2（RSA）</a-radio>
                      <a-radio value="v1">V1（MD5）</a-radio>
                    </a-radio-group>
                  </div>
                  <div class="pay-tip">
                    易支付会按客户设备自动适配（电脑出二维码/收银台，手机跳转，微信内拉起），<b>无需配置能力</b>
                  </div>
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="12">
                      <a-form-item :label="pay.epay.version === 'v2' ? '接口地址（V2）' : '网关地址（V1）'">
                        <a-input v-if="pay.epay.version === 'v2'" v-model="pay.epay.api_base"
                          placeholder="https://pay.v8jisu.cn" allow-clear  />
                        <a-input v-else v-model="pay.epay.gateway"
                          placeholder="https://pay.example.com/" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="6">
                      <a-form-item label="商户 PID">
                        <a-input v-model="pay.epay.pid" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="6">
                      <a-form-item v-if="pay.epay.version === 'v1'" label="商户密钥 Key">
                        <a-input-password v-model="pay.epay.key" allow-clear  />
                      </a-form-item>
                      <a-form-item v-else label="公众号 APPID（选填）">
                        <a-input v-model="pay.epay.sub_appid" allow-clear  />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <template v-if="pay.epay.version === 'v2'">
                    <a-row :gutter="16">
                      <a-col :xs="24" :md="12">
                        <a-form-item label="商户私钥（签名用）">
                          <a-textarea v-model="pay.epay.private_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                            placeholder="-----BEGIN RSA PRIVATE KEY-----"  />
                        </a-form-item>
                      </a-col>
                      <a-col :xs="24" :md="12">
                        <a-form-item label="平台公钥（验签用）">
                          <a-textarea v-model="pay.epay.platform_public_key" :auto-size="{ minRows: 2, maxRows: 3 }"
                            placeholder="-----BEGIN PUBLIC KEY-----"  />
                        </a-form-item>
                      </a-col>
                    </a-row>
                  </template>
                  <div class="pay-callback">回调地址：<code>{{ callbackBase }}/callback/pay/epayNotify</code></div>
                </div>
              </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 4 风控规则 ================= -->
          <a-tab-pane key="risk" title="风控规则">
            <div class="pane-wrap">
              <!-- 总开关 + 规则组合方式 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">下单风控</h3>
                  <p class="section-desc">
                    按「维度 + 时间窗 + 阈值」统计历史订单，命中后按规则配置的动作处理。
                    计数默认只算有效单（待处理/已提交/已完成），失败与异常订单不计入。
                  </p>
                </header>

                <a-row :gutter="20">
                  <a-col :xs="24" :md="8">
                    <a-form-item label="启用下单风控">
                      <a-switch v-model="rules.enabled" />
                      <span class="inline-hint">关闭后所有规则都不生效</span>
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="8">
                    <a-form-item label="多条规则的组合方式">
                      <a-select v-model="rules.match" :disabled="!rules.enabled">
                        <a-option v-for="m in riskMeta.matches" :key="m.value" :value="m.value">
                          {{ m.label }}
                        </a-option>
                      </a-select>
                    </a-form-item>
                  </a-col>
                </a-row>
              </section>

              <!-- 规则列表 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">风控规则（{{ rules.rules.length }} 条）</h3>
                  <p class="section-desc">
                    每条规则独立判定；多条同时命中时按「拒绝 &gt; 短信 &gt; 人机验证 &gt; 仅记录」取最严格的动作
                  </p>
                </header>

                <div class="rk-table">
                  <div class="rk-tr rk-th">
                    <span class="rk-c-name">规则名称</span>
                    <span class="rk-c-dim">监测维度</span>
                    <span class="rk-c-win">时间窗</span>
                    <span class="rk-c-thr">阈值</span>
                    <span class="rk-c-count">计数口径</span>
                    <span class="rk-c-act">动作</span>
                    <span class="rk-c-en">启用</span>
                    <span class="rk-c-op">操作</span>
                  </div>

                  <div v-if="rules.rules.length === 0" class="rk-empty">
                    还没有规则。点击下方「新建规则」开始配置，例如「同一手机号 30 分钟内最多 3 单」。
                  </div>

                  <div v-for="(r, i) in rules.rules" :key="r.id || i" class="rk-tr">
                    <span class="rk-c-name">
                      <span class="rk-name">{{ r.name }}</span>
                      <span v-if="r.dimension2" class="rk-sub">组合限制</span>
                    </span>
                    <span class="rk-c-dim">{{ dimensionText(r) }}</span>
                    <span class="rk-c-win">{{ windowText(r.window) }}</span>
                    <span class="rk-c-thr">{{ r.threshold }} 单</span>
                    <span class="rk-c-count">{{ statusText(r.count_status) }}</span>
                    <span class="rk-c-act">
                      <a-tag :color="actionColor(r.action)" size="small">{{ actionText(r.action) }}</a-tag>
                    </span>
                    <span class="rk-c-en">
                      <a-switch :model-value="r.enabled !== false" size="small" @change="toggleRule(i)" />
                    </span>
                    <span class="rk-c-op">
                      <a-button size="mini" class="cl-clean-btn" @click="openRuleDrawer(r, i)">编辑</a-button>
                      <a-button size="mini" class="cl-clean-btn is-danger" @click="removeRule(i)">删除</a-button>
                    </span>                  </div>
                </div>

                <a-button class="mt16" type="primary" @click="openRuleDrawer()">
                  <template #icon><icon-plus /></template>
                  新建规则
                </a-button>
              </section>

              <!-- 黑名单提示 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">黑名单</h3>
                  <p class="section-desc">手机号 / 身份证 / IP 黑名单在「风控管理」菜单维护，命中即拒绝下单（不受本页开关影响）</p>
                </header>
                <a-alert>
                  黑名单是硬拦截，优先于上方所有规则判断。
                </a-alert>
              </section>
            </div>
          </a-tab-pane>

          <!-- 规则编辑抽屉 -->
          <a-drawer
            v-model:visible="ruleDrawer.visible"
            :title="ruleDrawer.isNew ? '新建风控规则' : '编辑风控规则'"
            :width="560"
            :footer="false"
            unmount-on-close
          >
            <a-form :model="ruleDrawer.form" layout="vertical">
              <a-form-item label="规则名称" :error="ruleDrawer.errors.name">
                <a-input v-model="ruleDrawer.form.name" placeholder="如：同一手机号 30 分钟内最多 3 单" allow-clear />
              </a-form-item>

              <a-row :gutter="16">
                <a-col :xs="24" :sm="12">
                  <a-form-item label="监测维度" :error="ruleDrawer.errors.dimension">
                    <a-select v-model="ruleDrawer.form.dimension">
                      <a-option v-for="d in riskMeta.dimensions" :key="d.value" :value="d.value">
                        {{ d.label }}
                      </a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :sm="12">
                  <a-form-item label="组合第二维度" :error="ruleDrawer.errors.dimension2">
                    <a-select v-model="ruleDrawer.form.dimension2" allow-clear placeholder="不组合">
                      <a-option v-for="d in riskMeta.secondary" :key="d.value" :value="d.value">
                        {{ d.label }}
                      </a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
                <a-col :xs="24" :sm="14">
                  <a-form-item label="时间窗">
                    <a-space :size="8">
                      <a-input-number
                        v-model="ruleDrawer.form.window.value"
                        :min="1"
                        :max="3650"
                        style="width: 100px"
                      />
                      <a-select v-model="ruleDrawer.form.window.unit" style="width: 90px">
                        <a-option v-for="w in riskMeta.windows" :key="w.value" :value="w.value">
                          {{ w.label }}
                        </a-option>
                      </a-select>
                    </a-space>
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :sm="10">
                  <a-form-item label="阈值（最多几单）" :error="ruleDrawer.errors.threshold">
                    <a-input-number
                      v-model="ruleDrawer.form.threshold"
                      :min="1"
                      :max="99999"
                      style="width: 100%"
                    />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-form-item label="计数口径：哪些订单算进去" :error="ruleDrawer.errors.count_status">
                <a-checkbox-group v-model="ruleDrawer.form.count_status">
                  <a-checkbox v-for="s in riskMeta.statuses" :key="s.value" :value="s.value">
                    {{ s.label }}
                  </a-checkbox>
                </a-checkbox-group>
                <div class="rk-hint">
                  默认只勾「待处理 / 已提交 / 已完成」，这样用户下单失败重试不会被误伤。
                  若要连失败、异常、取消都算，把它们一起勾上。
                </div>
              </a-form-item>

              <a-form-item label="支付口径">
                <a-select v-model="ruleDrawer.form.count_pay" style="width: 200px">
                  <a-option v-for="p in riskMeta.payModes" :key="p.value" :value="p.value">
                    {{ p.label }}
                  </a-option>
                </a-select>
              </a-form-item>

              <a-form-item label="触发动作" :error="ruleDrawer.errors.action">
                <a-select v-model="ruleDrawer.form.action">
                  <a-option v-for="a in riskMeta.actions" :key="a.value" :value="a.value">
                    {{ a.label }}
                  </a-option>
                </a-select>
                <div class="rk-hint">
                  {{ riskMeta.actions.find((a: any) => a.value === ruleDrawer.form.action)?.hint || '' }}
                </div>
              </a-form-item>

              <a-form-item label="启用此规则">
                <a-switch v-model="ruleDrawer.form.enabled" />
              </a-form-item>
            </a-form>

            <div class="rk-drawer-foot">
              <a-space>
                <a-button @click="ruleDrawer.visible = false">取消</a-button>
                <a-button type="primary" @click="saveRule">
                  {{ ruleDrawer.isNew ? '添加' : '保存' }}
                </a-button>
              </a-space>
              <span class="rk-foot-tip">添加后需点页面底部「保存当前页」才会生效</span>
            </div>
          </a-drawer>

          <a-tab-pane key="security" title="安全防护">
            <div class="pane-wrap">
              <!-- 登录防爆破 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">登录防护（防爆破）</h3>
                  <p class="section-desc">
                    连续输错密码会逐步收紧：先要求人机验证，达到上限后锁定账号；
                    同 IP 另有一条独立熔断线，防止换账号撞库
                  </p>
                </header>

                <a-form :model="protect" layout="vertical">
                  <a-form-item label="启用登录防护">
                    <a-switch v-model="protect.enabled" />
                    <span class="inline-hint">关闭后登录不再有任何失败限制（不建议）</span>
                  </a-form-item>

                  <a-row :gutter="16">
                    <a-col :span="6">
                      <a-form-item label="连续失败锁定次数">
                        <a-input-number v-model="protect.max_fail" :min="1" :max="100" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="锁定时长（分钟）">
                        <a-input-number v-model="protect.lock_minutes" :min="1" :max="1440" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="第几次失败后要求验证">
                        <a-input-number v-model="protect.captcha_after" :min="1" :max="100" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="同 IP 失败上限">
                        <a-input-number v-model="protect.ip_max_fail" :min="1" :max="9999" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
              </section>

              <!-- 人机验证 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">人机验证方式</h3>
                  <p class="section-desc">
                    用于登录防护与短信发送前置校验。推荐行为验证/无感方案，
                    自建图形码可被 OCR 识别，仅作应急
                  </p>
                </header>

                <a-form :model="protect" layout="vertical">
                  <a-form-item label="验证方式" class="provider-select">
                    <a-select v-model="protect.captcha_provider" style="max-width: 360px">
                      <a-option
                        v-for="o in captchaOptions"
                        :key="o.value"
                        :value="o.value"
                        :label="o.label"
                      />
                    </a-select>
                    <p class="hint-line">
                      选择后需填写下方对应厂商的密钥；密钥不全时系统自动回退到 PoW 无感验证，登录不会中断
                    </p>
                  </a-form-item>

                  <!-- 按所选厂商动态渲染字段（字段声明来自后端适配器 schema） -->
                  <div v-if="currentSchema.length" class="provider-fields">
                    <!--
                      布局规则：
                        number  → 独占一行，控件固定 160px，hint 在下方整行展示
                                  （数值项只有一个短输入框，占半宽会让旁边的长提示被挤成多行）
                        text/secret → 半宽，两列并排
                    -->
                    <a-row :gutter="16">
                      <a-col
                        v-for="f in currentSchema"
                        :key="f.key"
                        :span="f.type === 'number' ? 24 : 12"
                      >
                        <a-form-item :label="f.label">
                          <a-input-number
                            v-if="f.type === 'number'"
                            v-model="providerCfg[flatKey(f)]"
                            :min="1"
                            class="num-field"
                          />
                          <a-input-password
                            v-else-if="f.secret"
                            v-model="providerCfg[flatKey(f)]"
                            :placeholder="f.required ? '必填' : '可选'"
                            allow-clear
                          />
                          <a-input
                            v-else
                            v-model="providerCfg[flatKey(f)]"
                            :placeholder="f.required ? '必填' : '可选'"
                            allow-clear
                          />
                          <p v-if="f.hint" class="hint-line">{{ f.hint }}</p>
                        </a-form-item>
                      </a-col>
                    </a-row>
                  </div>

                  <a-alert v-if="protect.captcha_provider === 'gd'" type="warning" class="mt16">
                    图形验证码只能提高一点破解成本：主流 OCR 与打码平台对字符码识别率很高。
                    建议仅在没有任何第三方验证服务可用时使用。
                  </a-alert>
                </a-form>
              </section>

              <!-- 短信防刷 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">短信防刷</h3>
                  <p class="section-desc">
                    多维度限频，防止验证码接口被刷爆短信费。发送前会先过一次无感人机验证
                  </p>
                </header>

                <a-form :model="sms" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :span="6">
                      <a-form-item label="同手机号 / 每日">
                        <a-input-number v-model="sms.daily_limit" :min="1" :max="99" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="同 IP / 每日">
                        <a-input-number v-model="sms.ip_daily_limit" :min="1" :max="9999" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="全局 / 每日（熔断）">
                        <a-input-number v-model="sms.daily_total_limit" :min="1" :max="999999" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="验证码有效期（秒）">
                        <a-input-number v-model="sms.expire_seconds" :min="60" :max="1800" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <a-alert class="mt16">
                    发送冷却依次递增：第 1 次 60 秒、第 2 次 120 秒、第 3 次起 300 秒，用于压慢慢速刷。
                    全局日限额达到后系统停止发送并记录错误日志。
                  </a-alert>
                </a-form>
              </section>
            </div>
          </a-tab-pane>

          <!-- ==================== 存储配置 ==================== -->
          <a-tab-pane key="storage" title="存储配置">
            <div class="pane-wrap">
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">图片存储方式</h3>
                  <p class="section-desc">
                    产品图、材料照片可存本地磁盘或对象存储。
                    切换后新图片写入新位置，历史图片仍从原位置读取，无需迁移。
                  </p>
                </header>

                <a-form :model="storage" layout="vertical">
                  <a-form-item label="存储驱动" class="provider-select">
                    <a-select v-model="storage.driver" style="max-width: 320px">
                      <a-option
                        v-for="o in storageOptions"
                        :key="o.value"
                        :value="o.value"
                        :label="o.label"
                      />
                    </a-select>
                    <p class="hint-line">
                      选本地磁盘时无需任何配置；选对象存储需填写下方凭证，配置不全会自动回退本地
                    </p>
                  </a-form-item>

                  <!-- 按所选驱动动态渲染字段 -->
                  <div v-if="storageSchema.length" class="provider-fields">
                    <a-row :gutter="16">
                      <a-col
                        v-for="f in storageSchema"
                        :key="f.key"
                        :span="12"
                      >
                        <a-form-item :label="f.label">
                          <a-input-password
                            v-if="f.secret"
                            v-model="storageCfg[storageFlatKey(f)]"
                            :placeholder="f.required ? '必填' : '可选'"
                            allow-clear
                          />
                          <a-input
                            v-else
                            v-model="storageCfg[storageFlatKey(f)]"
                            :placeholder="f.required ? '必填' : '可选'"
                            allow-clear
                          />
                          <p v-if="f.hint" class="hint-line">{{ f.hint }}</p>
                        </a-form-item>
                      </a-col>
                    </a-row>
                  </div>

                  <a-space class="mt16">
                    <a-button :loading="testingStorage" @click="testStorage">测试连接</a-button>
                    <span class="hint-line" style="margin: 0">
                      测试使用「已保存」的配置，请先保存再测试
                    </span>
                  </a-space>

                  <a-alert v-if="storage.driver !== 'local'" type="info" class="mt16">
                    使用 CDN 域名时，请在该云存储控制台配置 CORS（允许本系统域名），
                    否则管理端海报合成会因画布跨域被污染而失败。
                  </a-alert>
                </a-form>
              </section>
            </div>
          </a-tab-pane>
          <!-- ==================== 消息通知 ==================== -->
          <a-tab-pane key="notify" title="消息通知">
            <div class="pane-wrap">
              <!-- 总开关 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">消息通知</h3>
                  <p class="section-desc">
                    订单 / 产品 / 渠道事件发生时推送到站内信、Webhook 或邮件。
                    这里配的是「全局通道」与「默认订阅」，用户可在自己的通知设置里覆盖。
                  </p>
                </header>
                <a-form-item label="启用消息通知">
                  <a-switch v-model="notifyCfg.enabled" />
                  <span class="inline-hint">关闭后所有规则不生效，但仍可在通知日志里看到历史记录</span>
                </a-form-item>
              </section>

              <!-- Webhook 目标 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">Webhook 目标</h3>
                  <p class="section-desc">
                    企业微信 / 钉钉 / 飞书群机器人，或自建服务。勾「共享」后普通用户也能订阅这个目标。
                  </p>
                </header>

                <div class="nt-table">
                  <div class="nt-tr nt-th">
                    <span class="nt-c-name">名称</span>
                    <span class="nt-c-fmt">格式</span>
                    <span class="nt-c-url">地址</span>
                    <span class="nt-c-shared">共享</span>
                    <span class="nt-c-en">启用</span>
                    <span class="nt-c-op">操作</span>
                  </div>
                  <div v-if="notifyCfg.webhooks.length === 0" class="nt-empty">
                    还没有配置 Webhook。点击下方「添加 Webhook」开始。
                  </div>
                  <div v-for="(w, i) in notifyCfg.webhooks" :key="w.id" class="nt-tr">
                    <span class="nt-c-name">
                      <a-input v-model="w.name" size="small" placeholder="运营群" />
                    </span>
                    <span class="nt-c-fmt">
                      <a-select v-model="w.format" size="small">
                        <a-option v-for="f in notifyMeta.formats" :key="f.value" :value="f.value">
                          {{ f.label }}
                        </a-option>
                      </a-select>
                    </span>
                    <span class="nt-c-url">
                      <a-input v-model="w.url" size="small" placeholder="https://..." />
                    </span>
                    <span class="nt-c-shared">
                      <a-switch v-model="w.shared" size="small" />
                    </span>
                    <span class="nt-c-en">
                      <a-switch v-model="w.enabled" size="small" />
                    </span>
                    <span class="nt-c-op">
                      <a-button size="mini" class="cl-clean-btn" @click="testNotify('webhook', w.id)">测试</a-button>
                      <a-button size="mini" class="cl-clean-btn is-danger" @click="removeWebhook(i)">删除</a-button>
                    </span>
                  </div>
                </div>

                <a-button class="mt16" @click="addWebhook">
                  <template #icon><icon-plus /></template>
                  添加 Webhook
                </a-button>
              </section>

              <!-- 邮件 SMTP -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">邮件 SMTP</h3>
                  <p class="section-desc">
                    只配置发件服务器。收件邮箱由每个用户在「通知设置」里填自己的，不在这里设。
                  </p>
                </header>

                <a-form :model="notifyCfg.mail" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="启用邮件通道" extra="关闭后该通道不参与投递">
                        <a-switch v-model="notifyCfg.mail.enabled" />
                      </a-form-item>
                    </a-col>
                  </a-row>

                  <!--
                    两行都是三等分（8/8/8），列边界严格对齐。
                    之前第一行 12/6/6、第二行 10/8/6，列宽不一致导致视觉错位。
                  -->
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="SMTP 服务器" extra="如 smtp.qq.com / smtp.exmail.qq.com">
                        <a-input v-model="notifyCfg.mail.host" placeholder="smtp.qq.com" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="12" :md="8">
                      <a-form-item label="端口" extra="SSL 常用 465，TLS 常用 587">
                        <a-input-number v-model="notifyCfg.mail.port" :min="1" :max="65535" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="12" :md="8">
                      <a-form-item label="加密方式" extra="需与端口匹配">
                        <a-select v-model="notifyCfg.mail.secure">
                          <a-option value="ssl">SSL</a-option>
                          <a-option value="tls">TLS</a-option>
                          <a-option value="none">不加密</a-option>
                        </a-select>
                      </a-form-item>
                    </a-col>
                  </a-row>

                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="发件邮箱" extra="同时也是 SMTP 登录名">
                        <a-input v-model="notifyCfg.mail.username" placeholder="noreply@example.com" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item label="密码 / 授权码" extra="QQ / 腾讯企业邮用授权码，不是登录密码">
                        <a-input-password v-model="notifyCfg.mail.password" placeholder="留空表示不修改" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item label="发件人名称" extra="收件箱里显示的名字">
                        <a-input v-model="notifyCfg.mail.from_name" placeholder="号卡极团Mini" allow-clear />
                      </a-form-item>
                    </a-col>
                  </a-row>

                  <a-row :gutter="16">
                    <a-col :xs="24" :md="8">
                      <a-form-item label="连接超时（秒）" extra="网络慢时可调大">
                        <a-input-number v-model="notifyCfg.mail.timeout" :min="5" :max="60" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                  </a-row>

                  <a-space>
                    <a-button @click="testNotify('mail')">发送测试邮件</a-button>
                    <span class="inline-hint">
                      测试会发到「你自己的通知邮箱」，使用「已保存」的配置，请先保存再测试
                    </span>
                  </a-space>
                </a-form>
              </section>

              <!-- 默认订阅 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">默认订阅</h3>
                  <p class="section-desc">
                    新用户默认继承这套设置。用户在「通知设置」里可单独覆盖自己的。
                    级别决定消息标记：1普通 2重要 3紧急。
                  </p>
                </header>

                <div class="nt-sub">
                  <div class="nt-sub-head">
                    <span class="nt-sub-name">事件</span>
                    <span class="nt-sub-on">启用</span>
                    <span class="nt-sub-ch">推送通道</span>
                    <span class="nt-sub-lv">级别</span>
                  </div>
                  <template v-for="g in notifyMeta.events" :key="g.group">
                    <div class="nt-sub-group">{{ g.group }}</div>
                    <div v-for="e in g.items" :key="e.value" class="nt-sub-row">
                      <span class="nt-sub-name">
                        <span class="nt-name">{{ e.label }}</span>
                        <span class="nt-desc">{{ e.hint }}</span>
                      </span>
                      <span class="nt-sub-on">
                        <a-switch v-model="notifyCfg.defaults[e.value].enabled" size="small" />
                      </span>
                      <span class="nt-sub-ch">
                        <a-checkbox-group v-model="notifyCfg.defaults[e.value].channels" :disabled="!notifyCfg.defaults[e.value].enabled">
                          <a-checkbox value="site">站内信</a-checkbox>
                          <a-checkbox value="mail">邮件</a-checkbox>
                          <a-checkbox v-for="w in notifyCfg.webhooks" :key="w.id" :value="w.id">
                            {{ w.name || 'Webhook' }}
                          </a-checkbox>
                        </a-checkbox-group>
                      </span>
                      <span class="nt-sub-lv">
                        <a-select v-model="notifyCfg.defaults[e.value].level" size="small" style="width: 90px" :disabled="!notifyCfg.defaults[e.value].enabled">
                          <a-option :value="1">普通</a-option>
                          <a-option :value="2">重要</a-option>
                          <a-option :value="3">紧急</a-option>
                        </a-select>
                      </span>
                    </div>
                  </template>
                </div>
              </section>
            </div>
          </a-tab-pane>

          <!-- ==================== 数据清理 ==================== -->
          <a-tab-pane key="cleanup" title="数据清理">
            <div class="pane-wrap">
              <!-- ============ 顶部操作条 ============ -->
              <div class="cl-toolbar">
                <div class="cl-toolbar-left">
                  <a-space :size="12">
                    <a-button type="primary" :loading="savingCleanup" @click="saveCleanup">
                      <template #icon><icon-save /></template>
                      保存策略
                    </a-button>
                    <a-button :loading="loadingCleanup" @click="loadCleanup">
                      <template #icon><icon-refresh /></template>
                      刷新统计
                    </a-button>
                  </a-space>
                </div>
                <div class="cl-toolbar-right">
                  <a-space :size="12">
                    <a-button :loading="previewing" @click="doPreview">
                      <template #icon><icon-search /></template>
                      预览清理量
                    </a-button>
                    <a-button type="primary" status="danger" :loading="runningCleanup" @click="doRunAll">
                      <template #icon><icon-delete /></template>
                      执行清理
                    </a-button>
                  </a-space>
                </div>
              </div>

              <!-- ============ 日志保留策略 ============ -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">日志保留策略</h3>
                  <p class="section-desc">
                    每类数据的保留天数与启用状态都可自定义；停用后该类不参与任何清理
                  </p>
                </header>

                <div class="cl-table">
                  <div class="cl-tr cl-th">
                    <span class="cl-c1">数据类型</span>
                    <span class="cl-c2">保留天数</span>
                    <span class="cl-c3">启用</span>
                    <span class="cl-c4">可清理 / 总量</span>
                    <span class="cl-c5">操作</span>
                  </div>
                  <div v-for="r in cleanupRows" :key="r.code" class="cl-tr">
                    <span class="cl-c1">
                      <span class="cl-name">{{ r.label }}</span>
                      <span class="cl-desc">{{ r.desc }}</span>
                    </span>
                    <span class="cl-c2">
                      <a-input-number
                        v-model="cleanupPolicy[r.code].days"
                        :min="1"
                        :max="3650"
                        size="small"
                        class="days-input"
                      />
                      <em class="cl-unit">天</em>
                    </span>
                    <span class="cl-c3">
                      <a-switch v-model="cleanupPolicy[r.code].enabled" size="small" />
                    </span>
                    <span class="cl-c4">
                      <b :class="r.count > 0 ? 'cl-num-bad' : 'cl-num-zero'">{{ r.count }}</b>
                      <em class="cl-total">/ {{ r.total }}</em>
                    </span>
                    <span class="cl-c5">
                      <!-- 有可清理数据时用红色胶囊提示可操作，无数据时置灰 -->
                      <a-button
                        size="mini"
                        class="cl-clean-btn"
                        :class="{ 'is-danger': r.count > 0 }"
                        :disabled="!r.count"
                        @click="runOne(r.code)"
                      >
                        清理
                      </a-button>
                    </span>
                  </div>
                </div>
              </section>

              <!-- ============ 图片清理 ============ -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">图片清理</h3>
                  <p class="section-desc">
                    材料照片只清理终态订单；孤儿文件只清理本地无引用图片（系统资源永久保留）
                  </p>
                </header>

                <div class="cl-table img-grid">
                  <div class="cl-tr cl-th">
                    <span class="cl-c1">项目</span>
                    <span class="cl-c2">保留天数</span>
                    <span class="cl-c3">启用</span>
                    <span class="cl-c4">说明</span>
                  </div>
                  <div class="cl-tr">
                    <span class="cl-c1"><span class="cl-name">材料照片</span></span>
                    <span class="cl-c2">
                      <a-input-number
                        v-model="cleanupCfg.photo.retain_days"
                        :min="1"
                        :max="3650"
                        size="small"
                        class="days-input"
                      />
                      <em class="cl-unit">天</em>
                    </span>
                    <span class="cl-c3">
                      <a-switch v-model="cleanupCfg.photo.enabled" size="small" />
                    </span>
                    <span class="cl-c4">
                      <span class="cl-desc-line">订单完结超过保留期后删除</span>
                    </span>
                  </div>
                  <div class="cl-tr">
                    <span class="cl-c1"><span class="cl-name">孤儿文件</span></span>
                    <span class="cl-c2">
                      <a-input-number
                        v-model="cleanupCfg.orphan.retain_days"
                        :min="0"
                        :max="365"
                        size="small"
                        class="days-input"
                      />
                      <em class="cl-unit">天</em>
                    </span>
                    <span class="cl-c3">
                      <a-switch v-model="cleanupCfg.orphan.enabled" size="small" />
                    </span>
                    <span class="cl-c4">
                      <span class="cl-desc-line">保护期内的新文件不清理，避免误删</span>
                    </span>
                  </div>
                </div>

                <label class="cl-check">
                  <a-switch v-model="cleanupCfg.photo.keep_failed_push" size="small" />
                  <span>保护推送失败订单的照片</span>
                  <em>推送失败的订单可能还要重推，照片保留不清</em>
                </label>
              </section>

              <!-- ============ 定时任务 ============ -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">定时任务</h3>
                  <p class="section-desc">
                    在宝塔「计划任务 → Shell 脚本」中粘贴下方命令。未开启自动执行时，定时任务只预览不删除
                  </p>
                </header>

                <div class="cl-table cmd-grid">
                  <div class="cl-tr cl-th">
                    <span class="cl-c1">配置项</span>
                    <span class="cl-c4b">值</span>
                  </div>
                  <div class="cl-tr">
                    <span class="cl-c1"><span class="cl-name">允许自动执行</span></span>
                    <span class="cl-c4b">
                      <a-switch v-model="cleanupCfg.auto_enabled" size="small" />
                      <em class="cl-total">关闭时 data:clean 仅预览，不会真删</em>
                    </span>
                  </div>
                  <div class="cl-tr">
                    <span class="cl-c1"><span class="cl-name">单次处理上限</span></span>
                    <span class="cl-c4b">
                      <a-input-number v-model="cleanupCfg.batch_limit" :min="1" :max="10000" size="small" class="days-input" />
                      <em class="cl-total">条 · 防止一次删太多锁表</em>
                    </span>
                  </div>
                </div>

                <div class="cmd-list">
                  <div class="cmd-item">
                    <span class="cmd-tag">执行</span>
                    <code class="cmd-code">{{ crontab.command }}</code>
                    <a-button size="mini" type="text" @click="copyText(crontab.command)">复制</a-button>
                  </div>
                  <div class="cmd-item">
                    <span class="cmd-tag">预览</span>
                    <code class="cmd-code">{{ crontab.preview }}</code>
                    <a-button size="mini" type="text" @click="copyText(crontab.preview)">复制</a-button>
                  </div>
                  <div class="cmd-item">
                    <span class="cmd-tag">周期</span>
                    <code class="cmd-code">{{ crontab.schedule }}　{{ crontab.frequency }}</code>
                  </div>
                </div>
              </section>

              <!-- ============ 预览结果 ============ -->
              <section v-if="previewData" class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">预览结果</h3>
                  <p class="section-desc">按当前启用的策略预估，实际删除量以执行时为准</p>
                </header>

                <div class="pv-summary">
                  <div class="pv-sum-cell">
                    <span class="pv-sum-label">可清理</span>
                    <span class="pv-sum-value">{{ previewData.total }}<em>条</em></span>
                  </div>
                  <div class="pv-sum-cell">
                    <span class="pv-sum-label">可释放</span>
                    <span class="pv-sum-value is-green">{{ fmtBytes(previewData.freed_bytes) }}</span>
                  </div>
                </div>

                <div class="cl-table mt16">
                  <div class="cl-tr cl-th">
                    <span class="cl-c1">数据类型</span>
                    <span class="cl-c2">保留天数</span>
                    <span class="cl-c3">状态</span>
                    <span class="cl-c4">可清理</span>
                    <span class="cl-c5"></span>
                  </div>
                  <div v-for="(v, k) in previewData.scopes.logs || {}" :key="k" class="cl-tr">
                    <span class="cl-c1"><span class="cl-name">{{ v.label }}</span></span>
                    <span class="cl-c2"><em class="cl-unit">{{ v.days }} 天</em></span>
                    <span class="cl-c3">
                      <a-tag :color="v.enabled ? 'green' : 'gray'" size="small">
                        {{ v.enabled ? '启用' : '停用' }}
                      </a-tag>
                    </span>
                    <span class="cl-c4">
                      <b :class="v.count > 0 ? 'cl-num-bad' : 'cl-num-zero'">{{ v.count }}</b>
                    </span>
                    <span class="cl-c5"></span>
                  </div>
                </div>
              </section>

              <!-- ============ 清理记录 ============ -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">清理记录</h3>
                  <p class="section-desc">每次执行（手动或定时）都记录，含策略快照与各类型明细</p>
                </header>

                <a-table
                  :data="cleanupLogs"
                  :loading="logsLoading"
                  :bordered="false"
                  :pagination="{ current: logPage, pageSize: 20, total: logTotal, showTotal: true }"
                  row-key="id"
                  size="small"
                  :scroll="{ x: 880 }"
                  @page-change="onLogPage"
                >
                  <template #columns>
                    <a-table-column title="时间" data-index="created_at" :width="160" />
                    <a-table-column title="方式" :width="72" align="center">
                      <template #cell="{ record }">
                        <a-tag :color="record.mode === 2 ? 'arcoblue' : 'gray'" size="small">
                          {{ record.mode === 2 ? '定时' : '手动' }}
                        </a-tag>
                      </template>
                    </a-table-column>
                    <a-table-column title="范围" data-index="scope" :width="76" />
                    <a-table-column title="操作人" data-index="operator" :width="96" />
                    <a-table-column title="删除" :width="72" align="right">
                      <template #cell="{ record }"><b class="cl-num-bad">{{ record.deleted }}</b></template>
                    </a-table-column>
                    <a-table-column title="释放" :width="88" align="right">
                      <template #cell="{ record }">{{ fmtBytes(record.freed_bytes) }}</template>
                    </a-table-column>
                    <a-table-column title="明细" :width="260">
                      <template #cell="{ record }">
                        <span class="cl-total">{{ detailText(record.details) }}</span>
                      </template>
                    </a-table-column>
                    <a-table-column title="耗时" :width="76" align="right">
                      <template #cell="{ record }">{{ record.cost_ms }}ms</template>
                    </a-table-column>
                    <a-table-column title="状态" :width="86" align="center">
                      <template #cell="{ record }">
                        <a-tag :color="record.status === 1 ? 'green' : (record.status === 2 ? 'orange' : 'red')" size="small">
                          {{ record.status === 1 ? '成功' : (record.status === 2 ? '部分失败' : '失败') }}
                        </a-tag>
                      </template>
                    </a-table-column>
                  </template>
                </a-table>
              </section>
            </div>
          </a-tab-pane>

          <!-- ==================== 关于系统 ==================== -->
          <a-tab-pane key="about" title="关于系统">
            <div class="pane-wrap">
              <!-- 顶部：版本 + 关键指标 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">
                    {{ sysInfo.version.name }}
                    <a-tag color="arcoblue" size="small" class="ver-tag">v{{ sysInfo.version.version }}</a-tag>
                  </h3>
                  <p class="section-desc">
                    发布 {{ sysInfo.version.release }}
                    <span v-if="sysInfo.version.installedAt"> · 安装于 {{ sysInfo.version.installedAt }}</span>
                  </p>
                </header>

                <a-row :gutter="16">
                  <a-col :xs="12" :md="6">
                    <div class="kpi">
                      <div class="kpi-label">站点域名</div>
                      <div class="kpi-value is-text">{{ sysInfo.version.siteUrl || '-' }}</div>
                    </div>
                  </a-col>
                  <a-col :xs="12" :md="6">
                    <div class="kpi">
                      <div class="kpi-label">时区</div>
                      <div class="kpi-value is-text">{{ sysInfo.version.timezone }}</div>
                    </div>
                  </a-col>
                  <a-col :xs="12" :md="6">
                    <div class="kpi">
                      <div class="kpi-label">存储驱动</div>
                      <div class="kpi-value is-text">{{ sysInfo.version.storage.label }}</div>
                    </div>
                  </a-col>
                  <a-col :xs="12" :md="6">
                    <div class="kpi">
                      <div class="kpi-label">已运行</div>
                      <div class="kpi-value is-text">{{ sysInfo.server.uptime || '-' }}</div>
                    </div>
                  </a-col>
                </a-row>
              </section>

              <!-- 服务器资源 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">服务器资源</h3>
                  <p class="section-desc">
                    {{ sysInfo.server.osName }} {{ sysInfo.server.osMachine }}
                    <template v-if="sysInfo.server.cpuCores"> · {{ sysInfo.server.cpuCores }} 核</template>
                  </p>
                </header>

                <div class="res-list">
                  <!-- 内存 -->
                  <div class="res-row">
                    <span class="res-name">内存</span>
                    <span class="res-bar">
                      <span
                        class="res-fill"
                        :class="resClass(sysInfo.server.memory?.percent)"
                        :style="{ width: (sysInfo.server.memory?.percent || 0) + '%' }"
                      />
                    </span>
                    <span class="res-text">
                      <template v-if="sysInfo.server.memory">
                        {{ sysInfo.server.memory.usedText }} / {{ sysInfo.server.memory.totalText }}
                        <em>{{ sysInfo.server.memory.percent }}%</em>
                      </template>
                      <span v-else class="is-muted">不可用</span>
                    </span>
                  </div>

                  <!-- 磁盘 -->
                  <div class="res-row">
                    <span class="res-name">磁盘</span>
                    <span class="res-bar">
                      <span
                        class="res-fill"
                        :class="resClass(sysInfo.server.disk?.percent)"
                        :style="{ width: (sysInfo.server.disk?.percent || 0) + '%' }"
                      />
                    </span>
                    <span class="res-text">
                      <template v-if="sysInfo.server.disk">
                        {{ sysInfo.server.disk.usedText }} / {{ sysInfo.server.disk.totalText }}
                        <em>剩余 {{ sysInfo.server.disk.freeText }}</em>
                      </template>
                      <span v-else class="is-muted">不可用</span>
                    </span>
                  </div>

                  <!-- 负载 -->
                  <div class="res-row">
                    <span class="res-name">系统负载</span>
                    <span class="res-bar is-empty"></span>
                    <span class="res-text">
                      <template v-if="sysInfo.server.load">
                        {{ sysInfo.server.load['1'] }} / {{ sysInfo.server.load['5'] }} / {{ sysInfo.server.load['15'] }}
                        <em>1 / 5 / 15 分钟</em>
                      </template>
                      <span v-else class="is-muted">不可用</span>
                    </span>
                  </div>

                  <!-- PHP 进程内存 -->
                  <div class="res-row">
                    <span class="res-name">PHP 进程</span>
                    <span class="res-bar is-empty"></span>
                    <span class="res-text">
                      {{ sysInfo.server.phpMemory.used }} / 上限 {{ sysInfo.server.phpMemory.limit }}
                      <em>峰值 {{ sysInfo.server.phpMemory.peak }}</em>
                    </span>
                  </div>
                </div>
              </section>

              <!-- 环境版本 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">环境版本</h3>
                  <p class="section-desc">运行环境与依赖扩展检测</p>
                </header>

                <div class="env-grid">
                  <div class="env-item">
                    <span class="env-label">PHP</span>
                    <span class="env-value">{{ sysInfo.env.php.version }} <em>({{ sysInfo.env.php.sapi }})</em></span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">MySQL</span>
                    <span class="env-value">{{ sysInfo.env.database.version || '-' }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">{{ sysInfo.env.framework.name }}</span>
                    <span class="env-value">{{ sysInfo.env.framework.version }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">Web 服务器</span>
                    <span class="env-value">{{ sysInfo.env.webServer }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">数据库</span>
                    <span class="env-value">
                      {{ sysInfo.env.database.name }} · {{ sysInfo.env.database.tables }} 表 · {{ sysInfo.env.database.sizeText }}
                    </span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">字符集</span>
                    <span class="env-value">{{ sysInfo.env.database.charset || '-' }}</span>
                  </div>
                </div>

                <!-- 扩展检测 -->
                <div class="ext-block">
                  <div class="ext-line">
                    <span class="ext-title">
                      必需扩展
                      <a-tag
                        :color="sysInfo.env.extensions.healthy ? 'green' : 'red'"
                        size="small"
                      >
                        {{ sysInfo.env.extensions.healthy ? '全部就绪' : '有缺失' }}
                      </a-tag>
                    </span>
                    <span class="ext-tags">
                      <a-tag
                        v-for="e in sysInfo.env.extensions.required"
                        :key="e.name"
                        color="green"
                        size="small"
                      >{{ e.name }}</a-tag>
                      <a-tag
                        v-for="e in sysInfo.env.extensions.requiredMissing"
                        :key="e.name"
                        color="red"
                        size="small"
                      >{{ e.name }} 缺失</a-tag>
                    </span>
                  </div>

                  <div class="ext-line">
                    <span class="ext-title">推荐扩展</span>
                    <span class="ext-tags">
                      <a-tag
                        v-for="e in sysInfo.env.extensions.recommended"
                        :key="e.name"
                        size="small"
                      >{{ e.name }}</a-tag>
                      <a-tag
                        v-for="e in sysInfo.env.extensions.recommendedMissing"
                        :key="e.name"
                        color="orange"
                        size="small"
                      >{{ e.name }} 未装</a-tag>
                    </span>
                  </div>
                </div>

                <!-- PHP 限制 -->
                <div class="env-grid mt16">
                  <div class="env-item">
                    <span class="env-label">memory_limit</span>
                    <span class="env-value">{{ sysInfo.env.php.limits.memory_limit }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">max_execution_time</span>
                    <span class="env-value">{{ sysInfo.env.php.limits.max_execution_time }} 秒</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">upload_max_filesize</span>
                    <span class="env-value">{{ sysInfo.env.php.limits.upload_max_filesize }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">post_max_size</span>
                    <span class="env-value">{{ sysInfo.env.php.limits.post_max_size }}</span>
                  </div>
                </div>
              </section>

              <!-- 定时任务 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">
                    定时任务
                    <a-tag :color="sysInfo.cronHealthy ? 'green' : 'orange'" size="small" class="ver-tag">
                      {{ sysInfo.cronHealthy ? '运行正常' : '有任务超时' }}
                    </a-tag>
                  </h3>
                  <p class="section-desc">
                    从各命令的副作用反推最后执行时间。宝塔「计划任务 → Shell 脚本」中配置。
                  </p>
                </header>

                <div class="cron-list">
                  <div v-for="c in sysInfo.cron" :key="c.task" class="cron-row">
                    <span class="cron-name">
                      <span class="cron-label">{{ c.label }}</span>
                      <span class="cron-desc">{{ c.desc }}</span>
                    </span>
                    <span class="cron-code">
                      <code>{{ c.command }}</code>
                      <em>{{ c.cron }}</em>
                    </span>
                    <span class="cron-status">
                      <a-tag :color="cronColor(c.status)" size="small">{{ cronText(c.status) }}</a-tag>
                      <span v-if="c.lastAgo" class="cron-ago">{{ c.lastAgo }}前</span>
                    </span>
                  </div>
                </div>

                <a-alert v-if="!sysInfo.cronHealthy" type="warning" class="mt16">
                  有定时任务超过预计间隔未执行。若刚部署，请到宝塔「计划任务」确认已添加对应脚本；
                  长期不跑会导致订单状态不同步、日志堆积、通知发不出去。
                </a-alert>
              </section>

              <!-- 数据表 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">数据表（{{ sysInfo.app.tables.length }} 张）</h3>
                  <p class="section-desc">按占用空间排序。核心表为精确计数，其余为统计信息估算值。</p>
                </header>

                <div class="tbl-list">
                  <div class="tbl-row tbl-head">
                    <span>表</span>
                    <span>行数</span>
                    <span>占用</span>
                  </div>
                  <div v-for="t in sysInfo.app.tables" :key="t.name" class="tbl-row">
                    <span class="tbl-name">
                      {{ t.label }}
                      <em>{{ t.name }}</em>
                    </span>
                    <span class="tbl-rows">
                      {{ t.rows.toLocaleString() }}
                      <em v-if="!t.exact">估算</em>
                    </span>
                    <span class="tbl-size">{{ t.sizeText }}</span>
                  </div>
                </div>
              </section>

              <!-- 渠道 -->
              <section v-if="sysInfo.app.channels.length" class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">渠道适配器</h3>
                  <p class="section-desc">已接入的上游与账户数</p>
                </header>
                <a-space wrap :size="10">
                  <a-tag v-for="c in sysInfo.app.channels" :key="c.code" size="medium">
                    {{ c.label }}（{{ c.active }}/{{ c.total }} 启用）
                  </a-tag>
                </a-space>
              </section>

              <!-- 敏感信息 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">服务器详情</h3>
                  <p class="section-desc">
                    数据库名、绝对路径、内核版本、主机名属于内部信息，默认打码。
                    展开会记录操作日志。
                  </p>
                </header>

                <a-space>
                  <a-button v-if="!sysRevealed" @click="toggleReveal">
                    <template #icon><icon-eye /></template>
                    显示详情
                  </a-button>
                  <a-button v-else @click="toggleReveal">
                    <template #icon><icon-eye-invisible /></template>
                    隐藏详情
                  </a-button>
                </a-space>

                <div class="env-grid mt16">
                  <div class="env-item">
                    <span class="env-label">操作系统</span>
                    <span class="env-value">{{ sysInfo.server.osName }} {{ sysInfo.server.osRelease }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">主机名</span>
                    <span class="env-value">{{ sysInfo.server.hostname }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">站点路径</span>
                    <span class="env-value is-mono">{{ sysInfo.server.rootPath }}</span>
                  </div>
                  <div class="env-item">
                    <span class="env-label">数据库名</span>
                    <span class="env-value">{{ sysInfo.env.database.name }}</span>
                  </div>
                </div>
              </section>
            </div>
          </a-tab-pane>
        </a-tabs>

        <div class="setting-footer">
          <a-space>
            <a-button @click="load">重置</a-button>
            <a-button type="primary" :loading="saving" @click="saveCurrent">保存当前页</a-button>
          </a-space>
        </div>
      </a-spin>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import axios from 'axios';
  import { getSettings, saveSettings } from '@/api/channel';
  import { useBrandStore } from '@/store/modules/brand';

  const brandStore = useBrandStore();
  const tab = ref('site');
  const loading = ref(true);
  const saving = ref(false);
  const testing = ref(false);

  const form = reactive<Record<string, any>>({
    site_url: '', site_name: '', site_logo: '', site_contact: '',
    site_service_qr: '', h5_notice: '', h5_footer: '', h5_slogan: '',
  });
  const api = reactive<Record<string, any>>({
    enabled: false, base_url: '', uid: '', secret_key: '', sign_type: 'hmac-sha256', timeout: 20,
  });
  const sms = reactive<Record<string, any>>({
    provider: 'apizes', sign_name: '', template_code: '',
    code_length: 6, expire_seconds: 300, daily_limit: 5,
  });
  // 支付配置：methodList 是 checkbox 绑定数组，提交时转成 {scene: bool} 对象
  const PAY_METHODS = [
    { code: 'alipay', name: '支付宝', officialName: '官方支付宝', color: '#1677ff' },
    { code: 'wxpay', name: '微信支付', officialName: '官方微信', color: '#07c160' },
  ];
  /**
   * 通道支持的能力（与后端 PayCapabilities::PROVIDER_SCENES 一致）
   *
   * 刻意不提供「APP 支付」（支付宝 / 微信都是）：本系统只有浏览器端，
   * 没有原生 App，勾了也用不上。支付宝的「当面付（条码）」同理——
   * 那需要扫码枪扫用户付款码，属于线下收银场景。
   */
  const PROVIDER_SCENES: Record<string, Array<{ label: string; value: string }>> = {
    alipay: [
      { label: '手机网站支付', value: 'wap' },
      { label: '电脑网站支付', value: 'page' },
      { label: '当面付（扫码）', value: 'native' },
    ],
    wxpay: [
      { label: 'Native 扫码', value: 'native' },
      { label: 'H5 支付', value: 'h5' },
      { label: 'JSAPI 支付', value: 'jsapi' },
    ],
  };

  const pay = reactive<Record<string, any>>({
    // 支付方式 → 网关：'' 关闭 / 'alipay'|'wxpay' 官方 / 'epay' 易支付
    gateways: { alipay: '', wxpay: '' },
    alipay: {
      app_id: '', private_key: '', public_key: '',
      gateway: 'https://openapi.alipay.com/gateway.do',
      methodList: ['wap', 'page'],
    },
    wxpay: {
      version: 'v3',
      app_id: '', mch_id: '', api_key: '',
      api_v3_key: '', serial_no: '', private_key: '', platform_public_key: '',
      methodList: ['native', 'h5'],
    },
    epay: {
      version: 'v2',
      api_base: 'https://pay.v8jisu.cn', gateway: '',
      pid: '', key: '', private_key: '', platform_public_key: '', sub_appid: '',
    },
  });

  /**
   * 风控规则
   *
   * 结构：{ enabled, match, rules: RuleItem[] }
   * 下拉选项（维度/时间窗/状态/动作）全部来自后端 /admin/setting/riskMeta，
   * 前端不再硬编码 —— 后端加维度或动作时前端零改动。
   */
  const rules = reactive<Record<string, any>>({
    enabled: true,
    match: 'any',
    rules: [] as Array<Record<string, any>>,
  });

  /** 元数据（后端常量驱动） */
  const riskMeta = reactive<Record<string, any>>({
    dimensions: [], secondary: [], windows: [],
    statuses: [], payModes: [], actions: [], matches: [],
    defaultCountStatus: [1, 2, 3],
  });

  /** 规则编辑抽屉 */
  const ruleDrawer = reactive({
    visible: false,
    isNew: true,
    index: -1,
    form: {} as Record<string, any>,
    errors: {} as Record<string, string>,
  });

  /** 空规则模板（新建时用，继承后端默认口径） */
  const blankRule = () => ({
    id: '',
    name: '',
    dimension: 'phone',
    dimension2: '',
    window: { value: 1, unit: 'day' },
    threshold: 3,
    count_status: [...(riskMeta.defaultCountStatus || [1, 2, 3])],
    count_pay: 'all',
    action: 'reject',
    enabled: true,
  });

  const openRuleDrawer = (row?: Record<string, any>, index = -1) => {
    ruleDrawer.isNew = !row;
    ruleDrawer.index = index;
    ruleDrawer.errors = {};
    ruleDrawer.form = row
      ? JSON.parse(JSON.stringify(row))
      : blankRule();
    if (!ruleDrawer.form.window) {
      ruleDrawer.form.window = { value: 1, unit: 'day' };
    }
    if (!Array.isArray(ruleDrawer.form.count_status)) {
      ruleDrawer.form.count_status = [...(riskMeta.defaultCountStatus || [1, 2, 3])];
    }
    ruleDrawer.visible = true;
  };

  /** 抽屉内保存：本地校验后写回列表 */
  const saveRule = () => {
    const f = ruleDrawer.form;
    const err: Record<string, string> = {};
    if (!String(f.name || '').trim()) err.name = '请填写规则名称';
    if (String(f.name || '').trim().length > 50) err.name = '规则名称不能超过 50 字';
    if (!(Number(f.threshold) >= 1)) err.threshold = '阈值至少为 1';
    if (!Array.isArray(f.count_status) || f.count_status.length === 0) {
      err.count_status = '至少勾选一种参与计数的订单状态';
    }
    if (f.dimension2 && f.dimension2 === f.dimension) {
      err.dimension2 = '组合维度不能与主维度相同';
    }
    ruleDrawer.errors = err;
    if (Object.keys(err).length > 0) return;

    const payload = {
      ...JSON.parse(JSON.stringify(f)),
      id: f.id || `r_${Date.now().toString(36)}`,
      name: String(f.name).trim(),
      threshold: Number(f.threshold),
    };
    if (ruleDrawer.isNew) {
      rules.rules.push(payload);
    } else {
      rules.rules.splice(ruleDrawer.index, 1, payload);
    }
    ruleDrawer.visible = false;
  };

  const removeRule = (index: number) => {
    const r = rules.rules[index];
    Modal.confirm({
      title: '删除规则',
      content: `确认删除「${r?.name}」？删除后需点「保存」才会生效。`,
      okText: '删除',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: () => {
        rules.rules.splice(index, 1);
      },
    });
  };

  const toggleRule = (index: number) => {
    const r = rules.rules[index];
    if (r) r.enabled = !r.enabled;
  };

  /** 时间窗/维度等展示文案（与后端拼接规则保持一致） */
  const windowText = (w: any) => {
    const unit = riskMeta.windows.find((x: any) => x.value === w?.unit);
    return `${w?.value ?? 1} ${unit?.label ?? '天'}`;
  };
  const dimensionText = (r: any) => {
    const a = riskMeta.dimensions.find((x: any) => x.value === r.dimension);
    const b = r.dimension2 ? riskMeta.secondary.find((x: any) => x.value === r.dimension2) : null;
    return a ? (b ? `${a.label} + ${b.label}` : a.label) : r.dimension;
  };
  const statusText = (codes: number[]) => {
    return (codes || [])
      .map((c) => riskMeta.statuses.find((s: any) => s.value === c)?.label ?? c)
      .join('/');
  };
  const actionText = (code: string) => {
    return riskMeta.actions.find((a: any) => a.value === code)?.label ?? code;
  };
  const actionColor = (code: string) => {
    if (code === 'reject') return 'red';
    if (code === 'sms') return 'orange';
    if (code === 'captcha') return 'arcoblue';
    return 'gray';
  };

  /* ---------------- 关于系统 ---------------- */
  /** 系统信息（默认脱敏态） */
  const sysInfo = reactive<Record<string, any>>({
    version: { name: '', version: '', release: '', siteUrl: '', timezone: '', installedAt: '', storage: { code: '', label: '' } },
    server: {
      osName: '', osRelease: '', osMachine: '', hostname: '', cpuCores: null,
      memory: null, disk: null, load: null, uptime: '',
      phpMemory: { used: '', peak: '', limit: '' }, rootPath: '',
    },
    env: {
      php: { version: '', sapi: '', timezone: '', limits: {} },
      framework: { name: 'ThinkPHP', version: '' },
      webServer: '',
      extensions: { required: [], requiredMissing: [], recommended: [], recommendedMissing: [], healthy: true },
      database: { version: '', name: '', tables: 0, sizeText: '', charset: '' },
    },
    app: { tables: [], channels: [] },
    cron: [],
    cronHealthy: true,
  });

  const sysRevealed = ref(false);
  const sysLoading = ref(false);

  const loadSystem = async (reveal = false) => {
    sysLoading.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>(
        '/admin/system/info',
        { params: reveal ? { reveal: 1 } : {} }
      );
      Object.assign(sysInfo, r.data ?? {});
      sysRevealed.value = reveal;
    } finally {
      sysLoading.value = false;
    }
  };

  /** 切换敏感信息展开状态 */
  const toggleReveal = () => loadSystem(!sysRevealed.value);

  /** 资源占用颜色：<70 绿，70-89 橙，>=90 红 */
  const resClass = (percent?: number) => {
    const p = Number(percent || 0);
    if (p >= 90) return 'is-danger';
    if (p >= 70) return 'is-warn';
    return 'is-ok';
  };

  const cronColor = (status: string) => {
    if (status === 'ok') return 'green';
    if (status === 'stale') return 'red';
    return 'gray';
  };
  const cronText = (status: string) => {
    if (status === 'ok') return '正常';
    if (status === 'stale') return '超时未跑';
    return '无记录';
  };

  /* ---------------- 消息通知 ---------------- */
  /** 元数据：事件目录 / 通道 / 格式 */
  const notifyMeta = reactive<Record<string, any>>({
    events: [], channels: [], formats: [],
  });

  /** 全局配置 */
  const notifyCfg = reactive<Record<string, any>>({
    enabled: true,
    webhooks: [] as Array<Record<string, any>>,
    mail: {
      enabled: false, host: '', port: 465, secure: 'ssl',
      username: '', password: '', from_name: '', timeout: 15,
    },
    defaults: {} as Record<string, any>,
  });

  const notifySaving = reactive({ saving: false, loading: false });

  const loadNotifyMeta = async () => {
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/meta');
      Object.assign(notifyMeta, r.data ?? {});
    } catch {
      notifyMeta.events = [];
    }
  };

  /** 读取全局配置；defaults 缺失的事件用元数据里的默认值补齐 */
  const loadNotify = async () => {
    notifySaving.loading = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/config');
      const d = r.data ?? {};
      notifyCfg.enabled = !!d.enabled;
      notifyCfg.webhooks = Array.isArray(d.webhooks) ? d.webhooks : [];
      Object.assign(notifyCfg.mail, d.mail ?? {});

      // 用元数据的 defaultOn 补齐，避免某个事件没配就渲染出 undefined
      const defs: Record<string, any> = {};
      notifyMeta.events.forEach((g: any) => {
        g.items.forEach((e: any) => {
          const saved = d.defaults?.[e.value];
          defs[e.value] = {
            enabled: saved ? !!saved.enabled : !!e.defaultOn,
            channels: Array.isArray(saved?.channels) ? [...saved.channels]
              : (e.defaultOn ? ['site'] : []),
            level: saved?.level ?? e.level ?? 1,
          };
        });
      });
      notifyCfg.defaults = defs;
    } finally {
      notifySaving.loading = false;
    }
  };

  const addWebhook = () => {
    notifyCfg.webhooks.push({
      id: `w_${Date.now().toString(36)}`,
      name: '',
      url: '',
      format: 'wecom',
      shared: true,
      enabled: true,
    });
  };

  const removeWebhook = (i: number) => {
    const w = notifyCfg.webhooks[i];
    Modal.confirm({
      title: '删除 Webhook',
      content: `确认删除「${w?.name || '未命名'}」？删除后订阅该目标的规则将失效。`,
      okText: '删除',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: () => {
        notifyCfg.webhooks.splice(i, 1);
        // 从默认订阅里一并剔除，避免保存时提交不存在的目标
        Object.values(notifyCfg.defaults).forEach((row: any) => {
          row.channels = (row.channels || []).filter((c: string) => c !== w.id);
        });
      },
    });
  };

  /** 测试推送（用已保存的配置） */
  const testNotify = async (channel: string, targetId = '') => {
    try {
      const r = await axios.post<never, { code: number; msg: string }>('/admin/notify/test', {
        channel, target_id: targetId,
      });
      Message.success(r.msg || '发送成功');
    } catch (e: any) {
      Message.error(e?.msg || '发送失败');
    }
  };

  const saveNotify = async () => {
    notifySaving.saving = true;
    try {
      await axios.post('/admin/notify/saveConfig', {
        enabled: !!notifyCfg.enabled,
        webhooks: (notifyCfg.webhooks as Array<Record<string, any>>).map((w: Record<string, any>) => ({
          id: w.id, name: w.name, url: w.url, format: w.format,
          shared: !!w.shared, enabled: !!w.enabled,
        })),
        mail: { ...notifyCfg.mail },
        defaults: notifyCfg.defaults,
      });
      Message.success('已保存');
      await loadNotify();
    } finally {
      notifySaving.saving = false;
    }
  };

  /* ---------------- 数据清理 ---------------- */
  const cleanupCfg = reactive<Record<string, any>>({
    auto_enabled: false,
    batch_limit: 500,
    policies: {},
    photo: { enabled: false, retain_days: 90, keep_failed_push: true },
    orphan: { enabled: false, retain_days: 7 },
  });
  const cleanupPolicy = reactive<Record<string, { days: number; enabled: boolean }>>({});
  const cleanupStats = ref<Record<string, any>>({});
  const cleanupTypes = ref<Record<string, any>>({});
  const crontab = reactive<Record<string, string>>({ command: '', preview: '', schedule: '', frequency: '' });
  const savingCleanup = ref(false);
  const loadingCleanup = ref(false);
  const previewing = ref(false);
  const runningCleanup = ref(false);
  const previewData = ref<any>(null);

  /** 表格行：合并 stats + types */
  const cleanupRows = computed(() =>
    Object.entries(cleanupStats.value).map(([code, v]: [string, any]) => ({
      code,
      label: v.label,
      desc: v.desc,
      count: v.count,
      total: v.total,
    })),
  );

  const loadCleanup = async () => {
    loadingCleanup.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/cleanup/config');
      const d = r.data ?? {};
      Object.assign(cleanupCfg, d.config ?? {});
      cleanupStats.value = d.stats ?? {};
      cleanupTypes.value = d.types ?? {};
      Object.assign(crontab, d.crontab ?? {});
      // policies 提到独立 reactive，方便 v-model
      Object.entries(cleanupCfg.policies ?? {}).forEach(([code, v]: [string, any]) => {
        cleanupPolicy[code] = { days: Number(v.days), enabled: !!v.enabled };
      });
    } finally {
      loadingCleanup.value = false;
    }
  };

  const saveCleanup = async () => {
    savingCleanup.value = true;
    try {
      await axios.post('/admin/cleanup/saveConfig', {
        auto_enabled: cleanupCfg.auto_enabled,
        batch_limit: cleanupCfg.batch_limit,
        policies: cleanupPolicy,
        photo: cleanupCfg.photo,
        orphan: cleanupCfg.orphan,
      });
      Message.success('清理策略已保存');
      await loadCleanup();
    } finally {
      savingCleanup.value = false;
    }
  };

  const doPreview = async () => {
    previewing.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/cleanup/preview', {
        params: { scope: 'all' },
      });
      previewData.value = r.data;
      if (!r.data?.total) Message.info('没有需要清理的数据');
    } finally {
      previewing.value = false;
    }
  };

  const doRunAll = async () => {
    const total = previewData.value?.total ?? 0;
    Modal.confirm({
      title: '确认执行清理？',
      content: total > 0
        ? `将清理约 ${total} 条数据${previewData.value?.freed_bytes ? '，释放 ' + fmtBytes(previewData.value.freed_bytes) : ''}。删除后不可恢复。`
        : '将按当前已启用的策略执行清理，删除后不可恢复。',
      okText: '确认清理',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        runningCleanup.value = true;
        try {
          const r = await axios.post<never, { code: number; data: any }>('/admin/cleanup/run', {
            scope: 'all',
            dry_run: false,
          });
          const d = r.data ?? {};
          Message.success(`已清理 ${d.deleted} 条数据${d.freed_bytes ? '，释放 ' + fmtBytes(d.freed_bytes) : ''}`);
          previewData.value = null;
          await loadCleanup();
          await loadCleanupLogs();
        } finally {
          runningCleanup.value = false;
        }
      },
    });
  };

  /** 单类型清理 */
  const runOne = async (code: string) => {
    const row = cleanupRows.value.find((r) => r.code === code);
    Modal.confirm({
      title: `确认清理「${row?.label}」？`,
      content: `将删除 ${row?.count} 条记录，删除后不可恢复。`,
      okText: '确认',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        // 后端支持 type 参数：只清这一类，不用临时改配置
        const r = await axios.post<never, { code: number; data: any }>('/admin/cleanup/run', {
          scope: 'logs',
          type: code,
          dry_run: false,
        });
        Message.success(`已清理 ${r.data?.deleted ?? 0} 条`);
        await loadCleanup();
        await loadCleanupLogs();
      },
    });
  };

  /* 清理记录 */
  const cleanupLogs = ref<any[]>([]);
  const logTotal = ref(0);
  const logPage = ref(1);
  const logsLoading = ref(false);

  const loadCleanupLogs = async () => {
    logsLoading.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/cleanup/logs', {
        params: { page: logPage.value, pageSize: 20 },
      });
      cleanupLogs.value = r.data?.list ?? [];
      logTotal.value = r.data?.total ?? 0;
    } finally {
      logsLoading.value = false;
    }
  };

  const onLogPage = (p: number) => {
    logPage.value = p;
    loadCleanupLogs();
  };

  const fmtBytes = (b: any) => {
    const n = Number(b || 0);
    if (n < 1024) return `${n} B`;
    if (n < 1048576) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / 1024 / 1024).toFixed(2)} MB`;
  };

  const detailText = (d: any) => {
    if (!d || typeof d !== 'object') return '-';
    return Object.entries(d)
      .filter(([, v]) => Number(v) > 0)
      .map(([k, v]) => `${k}:${v}`)
      .join(' · ') || '-';
  };

  const copyText = async (t: string) => {
    try {
      await navigator.clipboard.writeText(t);
      Message.success('已复制');
    } catch {
      Message.warning('复制失败，请手动选择');
    }
  };

  /* ---------------- 安全防护 ---------------- */
  const protect = reactive<Record<string, any>>({
    enabled: true,
    captcha_provider: 'pow',
    max_fail: 5,
    lock_minutes: 15,
    captcha_after: 3,
    ip_max_fail: 20,
  });

  /* ---------------- 存储配置 ---------------- */
  const storage = reactive<Record<string, any>>({ driver: 'local' });
  const storageOptions = ref<Array<{ value: string; label: string }>>([]);
  const storageSchemas = ref<Record<string, any[]>>({});
  const storageCfg = reactive<Record<string, any>>({});
  const testingStorage = ref(false);

  const storageFlatKey = (f: { key: string }) => `${String(storage.driver ?? '')}.${f.key}`;

  const storageSchema = computed(() => {
    const code = String(storage.driver ?? '');
    return storageSchemas.value[code] ?? [];
  });

  const loadStorageMeta = async () => {
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/setting/storageSchema');
      const d = r.data ?? {};
      storageOptions.value = d.options ?? [];
      storageSchemas.value = d.schemas ?? {};
    } catch {
      storageOptions.value = [{ value: 'local', label: '本地磁盘' }];
    }
  };

  /* ---------------- 安全防护 ---------------- */
  /** 各厂商字段声明与下拉选项（来自后端适配器 schema，前端不写死） */
  const captchaOptions = ref<Array<{ value: string; label: string }>>([]);
  const captchaSchemas = ref<Record<string, any[]>>({});
  /** 当前所选厂商的配置值（保留所有厂商的值，切换不丢） */
  const providerCfg = reactive<Record<string, any>>({});

  /** 扁平键：厂商.字段（providers 里同名 key 很多，如 captcha_id） */
  const flatKey = (f: { key: string }) =>
    `${String(protect.captcha_provider ?? '')}.${f.key}`;

  /** 当前厂商需要渲染的字段 */
  const currentSchema = computed(() => {
    const code = String(protect.captcha_provider ?? '');
    if (!code || code === 'none') return [];
    return captchaSchemas.value[code] ?? [];
  });

  /** 加载厂商元数据 + 用默认值填充表单 */
  const loadCaptchaMeta = async () => {
    try {
      // 拦截器已解包：拿到的就是 { code, msg, data }，业务数据在 .data
      const r = await axios.get<never, { code: number; data: any }>('/admin/setting/captchaSchema');
      const d = r.data ?? {};
      captchaOptions.value = d.options ?? [];
      captchaSchemas.value = d.schemas ?? {};
    } catch {
      captchaOptions.value = [
        { value: 'none', label: '关闭人机验证' },
        { value: 'pow', label: 'PoW 无感验证（本地，零依赖）' },
      ];
    }
  };

  /**
   * 风控元数据（维度 / 时间窗 / 状态 / 动作）
   *
   * 全部由后端常量驱动，前端不硬编码；拉取失败时给一份最小可用兜底，
   * 保证页面不会因为一个元数据接口挂了就完全不能编辑。
   */
  const loadRiskMeta = async () => {
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/setting/riskMeta');
      Object.assign(riskMeta, r.data ?? {});
    } catch {
      riskMeta.dimensions = [
        { value: 'phone', label: '手机号' },
        { value: 'idcard', label: '身份证' },
        { value: 'ip', label: 'IP 地址' },
      ];
      riskMeta.windows = [
        { value: 'minute', label: '分钟' }, { value: 'hour', label: '小时' }, { value: 'day', label: '天' },
      ];
      riskMeta.actions = [
        { value: 'reject', label: '直接拒绝' },
        { value: 'log', label: '仅记录不拦截' },
      ];
      riskMeta.statuses = [
        { value: 1, label: '待处理' }, { value: 2, label: '已提交' }, { value: 3, label: '已完成' },
      ];
      riskMeta.payModes = [{ value: 'all', label: '全部' }];
      riskMeta.defaultCountStatus = [1, 2, 3];
    }
  };

  const callbackBase = computed(() => (form.site_url || location.origin).replace(/\/+$/, ''));

  /** 该支付方式当前用哪个网关（'' = 关闭） */
  const gatewayOf = (pm: string) => String(pay.gateways?.[pm] ?? '');

  /** 某通道是否被使用（由网关选择反推） */
  const providerUsed = (provider: string) =>
    Object.keys(pay.gateways || {}).some((pm) => gatewayOf(pm) === provider);

  const hasAnyGateway = computed(() =>
    Object.keys(pay.gateways || {}).some((pm) => gatewayOf(pm) !== '')
  );

  /** 网关选择下方的一行说明 */
  const gatewayHint = (pm: string) => {
    const g = gatewayOf(pm);
    if (g === '') return '该入口不显示在下单页';
    if (g === 'epay') return '由易支付按客户设备自动适配，无需配置能力';
    return `使用「${PAY_METHODS.find((x) => x.code === pm)?.officialName}」凭证，能力在下方通道配置中勾选`;
  };

  const load = async () => {
    loading.value = true;
    try {
      const res = await getSettings();
      const d = res.data ?? {};
      ['site_url', 'site_name', 'site_logo', 'site_contact', 'site_service_qr', 'h5_notice', 'h5_footer', 'h5_slogan']
        .forEach((k) => { form[k] = d[k] ?? ''; });
      if (d.apizes_config) Object.assign(api, d.apizes_config);
      if (d.sms_config) Object.assign(sms, d.sms_config);
      if (d.order_limit_rules) {
        // 后端已把旧扁平格式归一化成 {enabled, match, rules[]}，直接用
        const rl = d.order_limit_rules;
        rules.enabled = rl.enabled !== false;
        rules.match = rl.match === 'all' ? 'all' : 'any';
        rules.rules = Array.isArray(rl.rules) ? rl.rules : [];
      }
      if (d.storage_config) {
        const sc = d.storage_config;
        storage.driver = String(sc.driver ?? 'local');
        Object.entries(sc.providers ?? {}).forEach(([code, cfg]) => {
          Object.entries(cfg as Record<string, any>).forEach(([k, v]) => {
            storageCfg[`${code}.${k}`] = v;
          });
        });
      }
      if (d.login_protect) {
        const lp = d.login_protect;
        ['enabled', 'captcha_provider', 'max_fail', 'lock_minutes', 'captcha_after', 'ip_max_fail']
          .forEach((k) => { if (lp[k] !== undefined) protect[k] = lp[k]; });
        // 各厂商配置值摊平到 providerCfg（键上加厂商前缀避免同名冲突）
        Object.entries(lp.providers ?? {}).forEach(([code, cfg]) => {
          Object.entries(cfg as Record<string, any>).forEach(([k, v]) => {
            providerCfg[`${code}.${k}`] = v;
          });
        });
      }
      if (d.pay_config) {
        const pc = d.pay_config;
        // 网关：'' 关闭 / 官方 / epay
        pay.gateways = {
          alipay: String(pc.gateways?.alipay ?? ''),
          wxpay: String(pc.gateways?.wxpay ?? ''),
        };
        ['alipay', 'wxpay', 'epay'].forEach((k) => {
          const c = pc[k];
          if (!c) return;
          const { methods, enabled, ...rest } = c; // enabled 由网关推导，忽略
          Object.assign(pay[k], rest);
          if (k !== 'epay') {
            // 只保留当前仍提供的场景：历史配置里可能勾选过已下线的能力
            // （如支付宝 jsapi / 两者的 app），不能让它们回流到界面
            const allowed = (PROVIDER_SCENES[k] ?? []).map((s) => s.value);
            pay[k].methodList = methods && typeof methods === 'object'
              ? Object.keys(methods).filter((m) => methods[m] && allowed.includes(m))
              : [];
          }
        });
      }
    } finally {
      loading.value = false;
    }
  };

  /** 上传（复用 /admin/upload/image） */
  const doUpload = async (file: File) => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('scene', 'products');
    const token = localStorage.getItem('token') ?? '';
    const resp = await fetch('/admin/upload/image', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
      body: fd,
    });
    const json = await resp.json();
    if (json.code !== 0) throw new Error(json.msg || '上传失败');
    return json.data.url as string;
  };

  const makeUploader = (target: Record<string, any>, field: string) => (opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    doUpload(file)
      .then((url) => {
        target[field] = url;
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };

  const uploadLogo = makeUploader(form, 'site_logo');
  const uploadQr = makeUploader(form, 'site_service_qr');

  const testApiZes = async () => {
    testing.value = true;
    try {
      // 先保存再测，保证测试用的是最新配置
      await saveSettings({ apizes_config: { ...api } });
      const res = await axios.post('/admin/setting/testApizes');
      const d = res.data.data;
      if (d?.ok) Message.success(d.msg);
      else Message.error(d?.msg ?? '连接失败');
    } finally {
      testing.value = false;
    }
  };

  /** 测试存储连接（用已保存的配置） */
  const testStorage = async () => {
    testingStorage.value = true;
    try {
      const r = await axios.post<never, { code: number; msg: string; data: any }>('/admin/storage/test');
      Message.success(r.data?.msg || '连接正常');
    } catch (e: any) {
      Message.error(e?.message || '连接失败');
    } finally {
      testingStorage.value = false;
    }
  };

  /** 只保存当前 Tab，避免未填完的其它配置被一起提交 */
  const saveCurrent = async () => {
    saving.value = true;
    try {
      // 消息通知有独立接口（含密钥脱敏合并），不走 setting/save
      if (tab.value === 'notify') {
        await saveNotify();
        return;
      }

      const payload: Record<string, any> = {};
      if (tab.value === 'site') {
        Object.assign(payload, {
          site_url: form.site_url, site_name: form.site_name, site_logo: form.site_logo,
          site_contact: form.site_contact, site_service_qr: form.site_service_qr,
          h5_notice: form.h5_notice, h5_footer: form.h5_footer, h5_slogan: form.h5_slogan,
        });
      } else if (tab.value === 'api') {
        payload.apizes_config = { ...api };
        payload.sms_config = { ...sms };
      } else if (tab.value === 'pay') {
        // methodList 数组 → methods 对象；gateways 直接提交
        const build = (ch: string) => {
          const { methodList, ...rest } = pay[ch];
          const methods: Record<string, boolean> = {};
          (methodList as string[]).forEach((m) => { methods[m] = true; });
          return { ...rest, methods };
        };        payload.pay_config = {
          gateways: {
            alipay: gatewayOf('alipay'),
            wxpay: gatewayOf('wxpay'),
          },
          alipay: build('alipay'),
          wxpay: build('wxpay'),
          epay: { ...pay.epay },
        };
      } else if (tab.value === 'security') {
        // 各厂商配置按 code 归组回 providers
        const providers: Record<string, Record<string, any>> = {};
        Object.entries(providerCfg).forEach(([flatKey, v]) => {
          const [code, key] = flatKey.split('.');
          if (!code || !key) return;
          providers[code] = providers[code] ?? {};
          providers[code][key] = v;
        });
        payload.login_protect = {
          enabled: protect.enabled,
          captcha_provider: protect.captcha_provider,
          max_fail: protect.max_fail,
          lock_minutes: protect.lock_minutes,
          captcha_after: protect.captcha_after,
          ip_max_fail: protect.ip_max_fail,
          providers,
        };
        payload.sms_config = { ...sms };
      } else if (tab.value === 'storage') {
        const providers: Record<string, Record<string, any>> = {};
        Object.entries(storageCfg).forEach(([flatKey, v]) => {
          const [code, key] = flatKey.split('.');
          if (!code || !key) return;
          providers[code] = providers[code] ?? {};
          providers[code][key] = v;
        });
        payload.storage_config = { driver: storage.driver, providers };
      } else if (tab.value === 'risk') {
        // 深拷贝，避免把 reactive 代理对象直接提交（后端需要纯数组）
        payload.order_limit_rules = {
          enabled: !!rules.enabled,
          match: rules.match === 'all' ? 'all' : 'any',
          rules: (rules.rules as Array<Record<string, any>>).map((r: Record<string, any>) => ({
            id: r.id,
            name: r.name,
            dimension: r.dimension,
            dimension2: r.dimension2 || '',
            window: { value: Number(r.window?.value) || 1, unit: r.window?.unit || 'day' },
            threshold: Number(r.threshold) || 1,
            count_status: (r.count_status || []).map(Number),
            count_pay: r.count_pay || 'all',
            action: r.action || 'reject',
            enabled: r.enabled !== false,
          })),
        };
      }
      await saveSettings(payload);
      // 基础信息变更后同步 navbar / footer 的品牌展示
      if (tab.value === 'site') {
        brandStore.setBrand(
          String(form.site_name ?? ''),
          String(form.site_logo ?? ''),
          String(form.site_url ?? ''),
          String(form.h5_footer ?? '')
        );
      }
      Message.success('已保存');
    } finally {
      saving.value = false;
    }
  };

  onMounted(async () => {
    await loadCaptchaMeta();
    await loadStorageMeta();
    await loadRiskMeta();
    await loadNotifyMeta();
    await loadNotify();
    await loadCleanup();
    await load();
    // 「关于系统」耗时较长（查 information_schema + 多表 count），
    // 且不常看，改为切到该 Tab 时才加载
  });

  watch(tab, (v) => {
    if (v === 'about' && !sysInfo.env.php.version) {
      loadSystem(false);
    }
  });
</script>

<script lang="ts">
  export default { name: 'SystemSetting' };
</script>

<style scoped lang="less">
  .setting-tabs {
    /**
     * Tab 顶部微调
     *
     * .arco-tabs-tab 自带 padding: 10px 0（大尺寸，总高 44px），
     * 叠加卡片内边距 20px 后，Tab 文字距卡片顶端实际是 30px，
     * 比普通卡片标题（16px 内边距 + 22px 行高 ≈ 视觉 24px）明显更空。
     *
     * 用负 margin 抵掉 8px，让 Tab 文字距顶端 ≈ 22px，与其它页一致。
     */
    margin-top: -8px;

    // Tab 栏与内容之间留出呼吸空间，4px 会让首个区块贴着标签栏
    :deep(.arco-tabs-content) {
      padding-top: 20px;
    }

    // 内容区去掉默认内边距，交给 pane-wrap 控制
    :deep(.arco-tabs-content-item) {
      padding: 0;
    }

    // 标签 → 控件：Arco 纵向表单默认贴得很近
    :deep(.arco-form-item-label-col) {
      padding-bottom: 6px;
    }
  }

  // 每个 Tab 的内容容器：占满卡片宽度（不做 max-width），大屏不留白
  .pane-wrap {
    width: 100%;
  }

  /**
   * 设置区块：浅灰底分组（无边框）
   *
   * 历史教训：
   *   1. 边框卡片 + 外层 a-card → 同色白底叠两层线，显得脏
   *   2. 完全去边框去底色 → 1600px 宽区域白茫茫一片，分组感全无
   *
   * 最终方案：浅灰底（fill-2）+ 圆角，不用任何 border。
   * 底色自带边界，圆角柔化，视觉分组明确且不与外层卡片边框打架。
   * fill-1 太浅（#f7f8fa）在白底上几乎看不出，必须用 fill-2（#f2f3f5）。
   *
   * 间距基准：
   *   区块之间   20px
   *   区块内边距  20px 24px
   *   区块标题   下 18px
   *   字段之间   24px
   */
  .setting-section {
    padding: 20px 24px;
    margin-bottom: 20px;
    background: var(--color-fill-2);
    border-radius: 8px;

    &:last-child {
      margin-bottom: 0;
    }

    // 字段间距：Arco 默认 0（被全局规则清掉了），必须显式声明。
    // 24px 是因为 a-form-item 高度不一（有的带 extra 提示、有的是 textarea），
    // 20px 时上下两行看起来会「粘」在一起。
    :deep(.arco-form-item) {
      margin-bottom: 24px;
    }

    // 只清「区块里最后一个」的底边距，避免末尾多出一截空白。
    // 注意不能用裸 .arco-form-item:last-child：栅格里的 a-col 会让每个
    // form-item 都成为父容器的 last-child，从而把全部间距都清成 0。
    :deep(> .arco-form > .arco-form-item:last-child),
    :deep(> .arco-form > .arco-row:last-child .arco-col:last-child .arco-form-item) {
      margin-bottom: 0;
    }

    // 浅灰底区块内的输入框改白底（与区块底色区分）
    :deep(.arco-input-wrapper),
    :deep(.arco-textarea-wrapper),
    :deep(.arco-select-view) {
      background-color: var(--color-bg-2);
    }
  }

  .section-head {
    margin-bottom: 18px;
  }

  .section-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
    line-height: 22px;
  }

  .section-desc {
    margin: 4px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  // 字段下方的提示文字（a-form-item extra）：贴近控件、不额外撑高行
  .setting-section :deep(.arco-form-item-extra) {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 16px;
  }

  // 图片上传区横排（区块本身已有 20px 内边距，这里不再额外加）
  .upload-row {
    display: flex;
    align-items: flex-start;
    gap: 32px;
  }

  .upload-item {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 6px;
  }

  .upload-label {
    color: var(--color-text-2);
    font-size: 13px;
  }

  .upload-tip {
    align-self: center;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .pane-form {
    width: 100%;
  }

  .inline-hint {
    margin-left: 10px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  /**
   * 动态 schema 表单的字段样式
   *
   * 踩坑：number 类字段若用 span=6（25% 宽），长提示文字只能挤在窄格右侧反复折行，
   * 视觉上像「文字挂在输入框外面」。改为独占整行 + 控件固定宽度 + 提示另起一行。
   */
  .num-field {
    width: 160px;
  }

  /**
   * 提示文字。Arco 的 .arco-form-item-content 是 flex 容器，
   * 只给 p 设 display:block 没用（会被 flex 拉成同一行），必须把容器改成纵向。
   */
  .hint-line {
    display: block;
    width: 100%;
    margin: 6px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .provider-fields,
  .provider-select {
    :deep(.arco-form-item-content) {
      display: block;
    }
  }

  // 表单纵向更紧凑：每个字段之间留 16px 就够，Arco 默认偏松
  .provider-fields {
    :deep(.arco-form-item) {
      margin-bottom: 16px;
    }
  }

  .img-field {
    display: flex;
    align-items: flex-end;
    gap: 8px;
  }

  .img-box {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 96px;
    height: 96px;
    overflow: hidden;
    background: var(--color-bg-2);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;

    img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }
  }

  .img-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  // ===== 支付方式 → 网关 =====

  // ===== 支付方式 → 网关 =====
  // 区块本身已有内边距，这里不再额外加（否则底部多出一截空白）
  .gateway-list {
    padding: 0;
  }

  .gateway-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 16px;
    padding: 14px 0;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child {
      border-bottom: none;
    }
  }

  .gateway-info {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 110px;
  }

  .gateway-icon {
    font-size: 20px;
  }

  .gateway-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
  }

  .gateway-radios {
    flex-shrink: 0;
  }

  .gateway-hint {
    flex: 1 1 100%;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  // 未使用的通道整块置灰
  .pay-block.is-idle {
    opacity: 0.55;
  }

  // pay-block 是白底卡片，提示用浅灰底区分
  .pay-tip {
    padding: 8px 12px;
    margin-bottom: 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.6;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  /**
   * 支付通道分组
   *
   * setting-section 已是浅灰底，这里改白底形成层次（灰底里的白色卡片），
   * 不再使用 border —— 用底色差异表达层级，避免层层画线。
   *
   * 注意：白底卡片里的输入框不能也是白底，否则边界完全消失（只剩光标），
   * 这里反过来填浅灰。
   */
  .pay-block {
    padding: 16px 18px;
    margin-bottom: 12px;
    background: var(--color-bg-2);
    border-radius: 8px;

    &:last-of-type {
      margin-bottom: 0;
    }

    :deep(.arco-input-wrapper),
    :deep(.arco-textarea-wrapper),
    :deep(.arco-select-view) {
      background-color: var(--color-fill-1);
    }
  }

  .pay-head {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
  }

  .pay-title {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
  }

  .pay-state {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .pay-callback {
    color: var(--color-text-3);
    font-size: 12px;

    code {
      padding: 2px 6px;
      color: rgb(var(--arcoblue-6));
      background: var(--color-fill-1);
      border-radius: 3px;
    }
  }

  // 底部提交行：与内容之间只留一条 hairline
  .setting-footer {
    display: flex;
    justify-content: flex-end;
    padding-top: 18px;
    margin-top: 24px;
    border-top: 1px solid var(--color-border-2);
  }

  // ===== 数据清理 Tab =====
  // 顶部操作条：无边框，靠留白与下方区块分开
  .cl-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-bottom: 20px;
    margin-bottom: 4px;
  }

  /**
   * 统一的对齐表格（不用 a-table）
   *
   * 为什么不用 a-table：这里的每一行是"配置项"而不是数据记录，
   * 需要在单元格里放输入框/开关，a-table 的单元格 padding 与内容宽度
   * 会让输入框参差不齐。用 CSS Grid 固定列宽，左对齐更整齐。
   *
   * 区块底色是浅灰，表格用白底 + 圆角立起来，不再画外框线。
   */
  .cl-table {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  /**
   * 列宽策略：名称列 1fr（吃掉多余宽度）+ 控件列固定宽
   *
   * 名称列表头与内容都是「左对齐的说明型文本」，让它吃掉多余宽度不会产生断裂感
   * （1919 屏：名称列约 1100px，控件列贴着右侧整齐排布）。
   * 唯一注意：控件本身不拉伸（days-input 固定 88px），所以宽列里内容仍在左边。
   *
   * 行内边距 10px：单元格是「名称 + 说明」双行，8px 会让两行贴住上下分隔线。
   */
  .cl-tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 132px 72px 132px 84px;
    align-items: center;
    min-height: 56px;
    padding: 10px 16px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
    &:not(.cl-th):hover { background: var(--color-fill-1); }
  }

  .cl-th {
    min-height: 40px;
    padding: 0 16px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-1);
  }

  // 命令行的表格只要两列
  .cl-table.cmd-grid .cl-tr { grid-template-columns: 200px 1fr; }

  // 图片清理：说明列吃掉剩余宽度（默认 5 列里那格只有 132px，长说明必然折行）
  .cl-table.img-grid .cl-tr { grid-template-columns: 220px 132px 72px minmax(0, 1fr) 72px; }
  .cl-table.img-grid .cl-c4 {
    justify-content: flex-start;
    padding-right: 12px;
  }

  .cl-c1 {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    padding-right: 12px;
  }

  .cl-c2, .cl-c3, .cl-c4, .cl-c5 {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 4px;
  }

  .cl-c3, .cl-c5 { justify-content: center; }
  .cl-c4 { justify-content: center; }

  .cl-c4b {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .cl-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
  }

  .cl-desc {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
  }

  .cl-desc-line {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
  }

  .cl-unit {
    color: var(--color-text-3);
    font-style: normal;
    font-size: 12px;
  }

  .cl-total {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .days-input {
    width: 88px;
  }

  .cl-num-bad {
    color: rgb(var(--red-6));
    font-weight: 600;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  .cl-num-zero {
    color: var(--color-text-3);
    font-weight: 500;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  .cl-clean-btn {
    height: 24px;
    padding: 0 10px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-2);
    border: none;
    border-radius: 4px;

    &.is-danger {
      color: rgb(var(--red-6));
      background: rgba(var(--red-6), 0.09);

      &:hover { background: rgba(var(--red-6), 0.16); }
    }
  }

  .cl-check {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 14px;
    color: var(--color-text-1);
    font-size: 13px;
    cursor: pointer;

    em {
      color: var(--color-text-3);
      font-style: normal;
      font-size: 12px;
    }
  }

  // 命令块：区块是灰底，每行用白底卡片
  .cmd-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 14px;
  }

  .cmd-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 12px;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .cmd-tag {
    flex: 0 0 40px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .cmd-code {
    flex: 1;
    min-width: 0;
    overflow-x: auto;
    padding: 6px 10px;
    color: var(--color-text-1);
    font-family: Menlo, Consolas, monospace;
    font-size: 11.5px;
    line-height: 18px;
    white-space: nowrap;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  // 预览汇总
  .pv-summary {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
  }

  .pv-sum-cell {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 14px 16px;
    background: var(--color-bg-2);
    border-radius: 8px;
  }

  .pv-sum-label {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .pv-sum-value {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    letter-spacing: -0.3px;
    font-variant-numeric: tabular-nums;

    em {
      margin-left: 3px;
      color: var(--color-text-3);
      font-style: normal;
      font-weight: normal;
      font-size: 12px;
    }

    &.is-green { color: rgb(var(--green-6)); }
  }

  // ===== 风控规则列表 =====
  // 与数据清理页 .cl-table 同一套视觉：白底卡片 + 行分隔 + 表头灰底
  .rk-table {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  /**
   * 风控规则表列宽
   *
   * 总宽必须 ≤ 卡片内容宽度（1280 屏约 900px），否则操作列会被裁掉：
   * 1280 屏实测内容区约 900px，这里合计 240+110+80+64+150+88+52+112 = 896px。
   * 名称列用 minmax(0,1fr) 吃掉剩余空间，其余固定宽。
   */
  .rk-tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 110px 80px 64px 150px 88px 52px 112px;
    align-items: center;
    min-height: 56px;
    padding: 10px 16px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
    &:not(.rk-th):hover { background: var(--color-fill-1); }
  }

  .rk-th {
    min-height: 40px;
    padding: 0 16px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-1);
  }

  .rk-empty {
    padding: 40px 16px;
    color: var(--color-text-3);
    font-size: 13px;
    line-height: 20px;
    text-align: center;
  }

  .rk-c-name {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    padding-right: 12px;
  }

  .rk-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .rk-sub {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
  }

  .rk-c-dim,
  .rk-c-win,
  .rk-c-thr,
  .rk-c-count {
    color: var(--color-text-2);
    font-size: 12.5px;
    line-height: 18px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .rk-c-en {
    display: flex;
    justify-content: center;
  }

  // 操作列：两个胶囊按钮紧凑排列
  .rk-c-op {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 6px;
  }

  /**
   * 抽屉里的说明文字
   *
   * 坑：Arco 的 .arco-form-item-content 是 flex 容器，直接写 div 会被拉成同一行，
   * 表现为提示文字挤到控件右侧变成窄列折行。必须把容器改成纵向。
   */
  .rk-hint {
    display: block;
    width: 100%;
    margin-top: 4px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  // 含 rk-hint 的表单项让内容纵向排列
  :deep(.arco-form-item-content:has(> .rk-hint)) {
    display: block;
    width: 100%;
  }

  .rk-drawer-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-top: 16px;
    margin-top: 8px;
    border-top: 1px solid var(--color-border-2);
  }

  .rk-foot-tip {
    color: var(--color-text-3);
    font-size: 12px;
  }

  // ===== 消息通知 =====
  // Webhook 目标表：与风控规则表同一套视觉
  .nt-table {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-tr {
    display: grid;
    // 名称 140 / 格式 110 / 地址吃掉剩余 / 共享 64 / 启用 64 / 操作 128
    grid-template-columns: 140px 110px minmax(0, 1fr) 64px 64px 128px;
    align-items: center;
    gap: 8px;
    min-height: 52px;
    padding: 8px 14px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }

    // 格子里的输入控件撑满该列，否则会按内容收缩、看起来和相邻列粘在一起
    :deep(.arco-input-wrapper),
    :deep(.arco-select-view) {
      width: 100%;
    }
  }

  .nt-th {
    min-height: 36px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-1);
  }

  .nt-empty {
    padding: 32px 14px;
    color: var(--color-text-3);
    font-size: 13px;
    text-align: center;
  }

  .nt-c-shared,
  .nt-c-en {
    display: flex;
    justify-content: center;
  }

  .nt-c-op {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 6px;
  }

  // 默认订阅表
  .nt-sub {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-sub-head {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 60px minmax(240px, 1.2fr) 100px;
    align-items: center;
    gap: 10px;
    min-height: 36px;
    padding: 0 14px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-1);
  }

  .nt-sub-group {
    padding: 8px 14px;
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 12px;
    background: var(--color-fill-1);
    border-top: 1px solid var(--color-border-2);
  }

  .nt-sub-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 60px minmax(240px, 1.2fr) 100px;
    align-items: center;
    gap: 10px;
    min-height: 56px;
    padding: 8px 14px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
    &:hover { background: var(--color-fill-1); }
  }

  .nt-sub-name {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    padding-right: 12px;
  }

  .nt-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
  }

  .nt-desc {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
  }

  .nt-sub-on,
  .nt-sub-lv {
    display: flex;
    align-items: center;
  }

  .nt-sub-ch {
    display: flex;
    align-items: center;

    :deep(.arco-checkbox) {
      margin-right: 12px;
      font-size: 12px;
    }
  }

  // ===== 关于系统 =====
  .ver-tag {
    margin-left: 8px;
    vertical-align: 1px;
  }

  // 顶部 KPI
  .kpi {
    padding: 12px 14px;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .kpi-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .kpi-value {
    margin-top: 2px;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 15px;
    line-height: 22px;
    word-break: break-all;

    &.is-text {
      font-weight: 500;
      font-size: 13px;
    }
  }

  // 资源占用条
  .res-list {
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 4px 0;
  }

  .res-row {
    display: grid;
    grid-template-columns: 88px minmax(120px, 1fr) 260px;
    align-items: center;
    gap: 14px;
  }

  .res-name {
    color: var(--color-text-2);
    font-size: 13px;
  }

  .res-bar {
    display: block;
    height: 8px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 4px;

    &.is-empty {
      background: transparent;
    }
  }

  .res-fill {
    display: block;
    height: 100%;
    border-radius: 4px;
    transition: width 0.3s;

    &.is-ok { background: rgb(var(--green-6)); }
    &.is-warn { background: rgb(var(--orange-6)); }
    &.is-danger { background: rgb(var(--red-6)); }
  }

  .res-text {
    color: var(--color-text-1);
    font-size: 12.5px;
    font-variant-numeric: tabular-nums;

    em {
      margin-left: 6px;
      color: var(--color-text-3);
      font-style: normal;
      font-size: 12px;
    }
  }

  .is-muted {
    color: var(--color-text-3);
  }

  // 环境信息网格
  .env-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px 24px;

    @media (max-width: 900px) {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  .env-item {
    display: flex;
    align-items: baseline;
    gap: 12px;
    min-width: 0;
    padding: 8px 2px;
    border-bottom: 1px dashed var(--color-border-2);
  }

  .env-label {
    flex: 0 0 150px;
    color: var(--color-text-3);
    font-size: 12.5px;
  }

  .env-value {
    flex: 1;
    min-width: 0;
    color: var(--color-text-1);
    font-size: 13px;
    word-break: break-all;

    em {
      color: var(--color-text-3);
      font-style: normal;
      font-size: 12px;
    }

    &.is-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 12px;
    }
  }

  // 扩展检测
  .ext-block {
    padding: 12px 14px;
    margin-top: 12px;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .ext-line {
    display: flex;
    align-items: flex-start;
    gap: 14px;

    & + .ext-line {
      margin-top: 10px;
    }
  }

  .ext-title {
    flex: 0 0 90px;
    color: var(--color-text-3);
    font-size: 12.5px;
    line-height: 22px;
  }

  .ext-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    flex: 1;
  }

  // 定时任务
  .cron-list {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .cron-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 320px 180px;
    align-items: center;
    gap: 14px;
    min-height: 58px;
    padding: 10px 14px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
  }

  .cron-name {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }

  .cron-label {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
  }

  .cron-desc {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
  }

  .cron-code {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;

    code {
      overflow: hidden;
      padding: 3px 8px;
      color: var(--color-text-1);
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 11.5px;
      background: var(--color-fill-1);
      border-radius: 4px;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    em {
      color: var(--color-text-3);
      font-style: normal;
      font-size: 11.5px;
    }
  }

  .cron-status {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .cron-ago {
    color: var(--color-text-3);
    font-size: 12px;
  }

  // 数据表列表
  .tbl-list {
    max-height: 360px;
    overflow-y: auto;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .tbl-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 160px 110px;
    align-items: center;
    gap: 12px;
    min-height: 40px;
    padding: 6px 14px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child { border-bottom: none; }
  }

  .tbl-head {
    position: sticky;
    top: 0;
    z-index: 1;
    min-height: 34px;
    color: var(--color-text-3);
    font-size: 12px;
    background: var(--color-fill-1);
  }

  .tbl-name {
    color: var(--color-text-1);
    font-size: 13px;

    em {
      margin-left: 8px;
      color: var(--color-text-3);
      font-style: normal;
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 11.5px;
    }
  }

  .tbl-rows {
    color: var(--color-text-1);
    font-size: 13px;
    font-variant-numeric: tabular-nums;

    em {
      margin-left: 5px;
      color: var(--color-text-3);
      font-style: normal;
      font-size: 11px;
    }
  }

  .tbl-size {
    color: var(--color-text-2);
    font-size: 12.5px;
    font-variant-numeric: tabular-nums;
    text-align: right;
  }
</style>
