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
                  <a-form-item label="店铺标语" field="h5_slogan" extra="显示在 C 端店铺头图下方，如「正规号卡 · 官方直发 · 全程售后」">
                    <a-input v-model="form.h5_slogan" placeholder="正规号卡 · 官方直发 · 全程售后" allow-clear />
                  </a-form-item>
                  <a-form-item label="客服联系方式" field="site_contact">
                    <a-input v-model="form.site_contact" placeholder="微信 / QQ / 电话" allow-clear />
                  </a-form-item>
                  <a-form-item label="C 端公告" field="h5_notice">
                    <a-textarea v-model="form.h5_notice" :auto-size="{ minRows: 2, maxRows: 4 }" placeholder="如：本平台仅办理正规运营商号卡，请勿转售" />
                  </a-form-item>
                  <a-form-item label="C 端页脚文案" field="h5_footer">
                    <a-input v-model="form.h5_footer" placeholder="如：© 2026 号卡极团Mini" allow-clear />
                  </a-form-item>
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
                    <a-checkbox-group v-model="pay.alipay.methodList" >
                      <a-checkbox value="wap">手机网站支付</a-checkbox>
                      <a-checkbox value="page">电脑网站支付</a-checkbox>
                      <a-checkbox value="native">当面付（扫码）</a-checkbox>
                      <a-checkbox value="jsapi">当面付（条码）</a-checkbox>
                      <a-checkbox value="app">APP 支付</a-checkbox>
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
                    <a-checkbox-group v-model="pay.wxpay.methodList" >
                      <a-checkbox value="native">Native 扫码</a-checkbox>
                      <a-checkbox value="h5">H5 支付</a-checkbox>
                      <a-checkbox value="jsapi">JSAPI 支付</a-checkbox>
                      <a-checkbox value="app">APP 支付</a-checkbox>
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
            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">下单频率限制</h3>
                <p class="section-desc">超出限制时 C 端下单直接拒绝，可按业务量调整</p>
              </header>
            <a-form :model="rules" layout="vertical">
              <a-form-item label="启用下单频率限制">
                <a-switch v-model="rules.enabled" />
                <span class="inline-hint">超出限制时 C 端下单直接拒绝</span>
              </a-form-item>
              <a-row :gutter="16">
                <a-col :span="6">
                  <a-form-item label="同一手机号 / 每日">
                    <a-input-number v-model="rules.phone_per_day" :min="1" :max="99" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="同一证件 / 每日">
                    <a-input-number v-model="rules.idcard_per_day" :min="1" :max="99" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="同一 IP / 每小时">
                    <a-input-number v-model="rules.ip_per_hour" :min="1" :max="999" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="6">
                  <a-form-item label="同一 IP / 每日">
                    <a-input-number v-model="rules.ip_per_day" :min="1" :max="999" style="width: 100%" />
                  </a-form-item>
                </a-col>
              </a-row>
              <a-alert class="mt16">黑名单（手机号 / 身份证 / IP）在「风控管理」菜单维护，命中即拒绝下单。</a-alert>
            </a-form>
            </section>
            </div>
          </a-tab-pane>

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
          <!-- ==================== 数据清理 ==================== -->
          <a-tab-pane key="cleanup" title="数据清理">
            <div class="pane-wrap">
              <!-- 保留策略 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">保留策略</h3>
                  <p class="section-desc">
                    所有时间都可自定义。每类数据可单独启用/停用，停用后不参与清理。
                    修改后点下方「保存策略」生效
                  </p>
                </header>

                <a-table
                  :data="cleanupRows"
                  :bordered="false"
                  :pagination="false"
                  row-key="code"
                  size="small"
                >
                  <template #columns>
                    <a-table-column title="数据类型" :width="220">
                      <template #cell="{ record }">
                        <div class="cl-label">{{ record.label }}</div>
                        <div class="cl-desc">{{ record.desc }}</div>
                      </template>
                    </a-table-column>
                    <a-table-column title="保留天数" :width="130" align="center">
                      <template #cell="{ record }">
                        <a-input-number
                          v-model="cleanupPolicy[record.code].days"
                          :min="1"
                          :max="3650"
                          size="small"
                          class="days-input"
                        />
                      </template>
                    </a-table-column>
                    <a-table-column title="启用" :width="80" align="center">
                      <template #cell="{ record }">
                        <a-switch v-model="cleanupPolicy[record.code].enabled" size="small" />
                      </template>
                    </a-table-column>
                    <a-table-column title="可清理 / 总量" :width="140" align="center">
                      <template #cell="{ record }">
                        <span :class="record.count > 0 ? 'c-bad' : 'c-weak'">{{ record.count }}</span>
                        <span class="c-weak"> / {{ record.total }}</span>
                      </template>
                    </a-table-column>
                    <a-table-column title="操作" :width="90" align="center">
                      <template #cell="{ record }">
                        <a-button
                          type="text"
                          size="mini"
                          :disabled="!record.count"
                          @click="runOne(record.code)"
                        >
                          清理
                        </a-button>
                      </template>
                    </a-table-column>
                  </template>
                </a-table>

                <a-space class="mt16">
                  <a-button type="primary" :loading="savingCleanup" @click="saveCleanup">
                    保存策略
                  </a-button>
                  <a-button :loading="loadingCleanup" @click="loadCleanup">
                    刷新统计
                  </a-button>
                </a-space>
              </section>

              <!-- 图片清理 -->
              <section class="setting-section mt16">
                <header class="section-head">
                  <h3 class="section-title">图片清理</h3>
                  <p class="section-desc">
                    材料照片只清理终态订单；孤儿文件只清理本地无引用图片（系统资源永不删）
                  </p>
                </header>

                <a-form :model="cleanupCfg" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :span="6">
                      <a-form-item label="材料照片清理">
                        <a-switch v-model="cleanupCfg.photo.enabled" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="照片保留天数">
                        <a-input-number v-model="cleanupCfg.photo.retain_days" :min="1" :max="3650" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="孤儿文件清理">
                        <a-switch v-model="cleanupCfg.orphan.enabled" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="6">
                      <a-form-item label="孤儿保护期（天）">
                        <a-input-number v-model="cleanupCfg.orphan.retain_days" :min="0" :max="365" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <a-form-item label="保护推送失败订单的照片">
                    <a-switch v-model="cleanupCfg.photo.keep_failed_push" />
                    <span class="inline-hint">推送失败的订单可能还要重推，照片保留</span>
                  </a-form-item>
                </a-form>
              </section>

              <!-- 一键执行 -->
              <section class="setting-section mt16">
                <header class="section-head">
                  <h3 class="section-title">手动清理</h3>
                  <p class="section-desc">先预览看清将删除多少，再执行。执行记录可在下方「清理记录」查看</p>
                </header>

                <a-space>
                  <a-button :loading="previewing" @click="doPreview">
                    <template #icon><icon-search /></template>
                    预览
                  </a-button>
                  <a-button type="primary" status="danger" :loading="runningCleanup" @click="doRunAll">
                    <template #icon><icon-delete /></template>
                    执行全部清理
                  </a-button>
                </a-space>

                <div v-if="previewData" class="mt16">
                  <a-descriptions :column="3" size="medium" bordered>
                    <a-descriptions-item label="可清理总数">{{ previewData.total }} 条</a-descriptions-item>
                    <a-descriptions-item label="可释放空间">{{ fmtBytes(previewData.freed_bytes) }}</a-descriptions-item>
                    <a-descriptions-item label="执行范围">按上方开关生效</a-descriptions-item>
                  </a-descriptions>
                  <div class="pv-list mt16">
                    <div v-for="(v, k) in previewData.scopes.logs || {}" :key="k" class="pv-row">
                      <span class="pv-name">{{ v.label }}</span>
                      <span class="pv-num" :class="v.count > 0 ? 'c-bad' : 'c-weak'">{{ v.count }}</span>
                      <span class="pv-days">{{ v.days }} 天{{ v.enabled ? '' : '（停用）' }}</span>
                    </div>
                  </div>
                </div>
              </section>

              <!-- 定时任务 -->
              <section class="setting-section mt16">
                <header class="section-head">
                  <h3 class="section-title">宝塔定时任务</h3>
                  <p class="section-desc">
                    在宝塔「计划任务」中新建 Shell 脚本，粘贴下方命令即可。
                    未开启「允许自动执行」时，定时任务只做预览不会真删
                  </p>
                </header>

                <a-form :model="cleanupCfg" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :span="8">
                      <a-form-item label="允许自动执行">
                        <a-switch v-model="cleanupCfg.auto_enabled" />
                        <p class="hint-line">关闭时定时任务仅预览，不会真删数据</p>
                      </a-form-item>
                    </a-col>
                    <a-col :span="8">
                      <a-form-item label="单次处理上限（条）">
                        <a-input-number v-model="cleanupCfg.batch_limit" :min="1" :max="10000" style="width: 100%" />
                        <p class="hint-line">防止一次删太多锁表</p>
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>

                <div class="cmd-box">
                  <div class="cmd-row">
                    <span class="cmd-label">执行命令</span>
                    <code class="cmd-text">{{ crontab.command }}</code>
                    <a-button size="mini" @click="copyText(crontab.command)">复制</a-button>
                  </div>
                  <div class="cmd-row">
                    <span class="cmd-label">预览命令</span>
                    <code class="cmd-text">{{ crontab.preview }}</code>
                    <a-button size="mini" @click="copyText(crontab.preview)">复制</a-button>
                  </div>
                  <div class="cmd-row">
                    <span class="cmd-label">建议周期</span>
                    <code class="cmd-text">{{ crontab.schedule }}（{{ crontab.frequency }}）</code>
                  </div>
                  <a-button type="primary" class="mt16" :loading="savingCleanup" @click="saveCleanup">
                    保存策略与开关
                  </a-button>
                </div>
              </section>

              <!-- 清理记录 -->
              <section class="setting-section mt16">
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
                  :scroll="{ x: 900 }"
                  @page-change="onLogPage"
                >
                  <template #columns>
                    <a-table-column title="时间" data-index="created_at" :width="165" />
                    <a-table-column title="方式" :width="70" align="center">
                      <template #cell="{ record }">
                        <a-tag :color="record.mode === 2 ? 'arcoblue' : 'gray'" size="small">
                          {{ record.mode === 2 ? '定时' : '手动' }}
                        </a-tag>
                      </template>
                    </a-table-column>
                    <a-table-column title="范围" data-index="scope" :width="80" />
                    <a-table-column title="操作人" data-index="operator" :width="100" />
                    <a-table-column title="删除" :width="80" align="right">
                      <template #cell="{ record }"><span class="c-strong">{{ record.deleted }}</span></template>
                    </a-table-column>
                    <a-table-column title="释放" :width="90" align="right">
                      <template #cell="{ record }">{{ fmtBytes(record.freed_bytes) }}</template>
                    </a-table-column>
                    <a-table-column title="明细" :width="300">
                      <template #cell="{ record }">
                        <span class="c-weak">{{ detailText(record.details) }}</span>
                      </template>
                    </a-table-column>
                    <a-table-column title="耗时" :width="80" align="right">
                      <template #cell="{ record }">{{ record.cost_ms }}ms</template>
                    </a-table-column>
                    <a-table-column title="状态" :width="90" align="center">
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
  import { computed, onMounted, reactive, ref } from 'vue';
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
  // 通道支持的能力（与后端 PayCapabilities::PROVIDER_SCENES 一致）
  const PROVIDER_SCENES: Record<string, Array<{ label: string; value: string }>> = {
    alipay: [
      { label: '手机网站支付', value: 'wap' },
      { label: '电脑网站支付', value: 'page' },
      { label: '当面付（扫码）', value: 'native' },
      { label: '当面付（条码）', value: 'jsapi' },
      { label: 'APP 支付', value: 'app' },
    ],
    wxpay: [
      { label: 'Native 扫码', value: 'native' },
      { label: 'H5 支付', value: 'h5' },
      { label: 'JSAPI 支付', value: 'jsapi' },
      { label: 'APP 支付', value: 'app' },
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

  const rules = reactive<Record<string, any>>({
    enabled: true, phone_per_day: 3, idcard_per_day: 2, ip_per_hour: 5, ip_per_day: 10,
  });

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
      if (d.order_limit_rules) Object.assign(rules, d.order_limit_rules);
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
            pay[k].methodList = methods && typeof methods === 'object'
              ? Object.keys(methods).filter((m) => methods[m])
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
        };
        payload.pay_config = {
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
        payload.order_limit_rules = { ...rules };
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
    await loadCleanup();
    await load();
  });
</script>

<script lang="ts">
  export default { name: 'SystemSetting' };
</script>

<style scoped lang="less">
  .setting-tabs {
    :deep(.arco-tabs-content) {
      padding-top: 4px;
    }

    // 内容区去掉默认内边距，交给 pane-wrap 控制
    :deep(.arco-tabs-content-item) {
      padding: 0;
    }
  }

  // 每个 Tab 的内容容器
  .pane-wrap {
    max-width: 1240px;
  }

  // ===== 设置区块（每个功能分组一张浅灰卡片）=====
  .setting-section {
    padding: 20px 24px 4px;
    margin-bottom: 16px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;

    &:last-child {
      margin-bottom: 0;
    }

    :deep(.arco-form-item:last-child) {
      margin-bottom: 20px;
    }
  }

  .section-head {
    padding-bottom: 12px;
    margin-bottom: 16px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .section-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
    line-height: 22px;
  }

  .section-desc {
    margin: 2px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  // 图片上传区横排
  .upload-row {
    display: flex;
    align-items: flex-start;
    gap: 32px;
    padding: 16px 0 8px;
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
    max-width: 1240px;
  }

  .pane-tip {
    padding: 10px 14px;
    margin-bottom: 16px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 1.7;
    background: var(--color-fill-1);
    border-radius: 6px;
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
    background: var(--color-fill-1);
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
  .gateway-list {
    padding: 4px 0 16px;
  }

  .gateway-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 16px;
    padding: 14px 0;
    border-bottom: 1px dashed var(--color-border-1);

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

  .pay-tip {
    padding: 8px 12px;
    margin-bottom: 12px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.6;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  .pay-block {
    padding: 16px;
    margin-bottom: 12px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 6px;

    &:last-of-type {
      margin-bottom: 16px;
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
      background: var(--color-bg-2);
      border-radius: 3px;
    }
  }

  .setting-footer {
    display: flex;
    justify-content: flex-end;
    padding-top: 16px;
    margin-top: 8px;
    border-top: 1px solid var(--color-border-1);
  }
</style>
