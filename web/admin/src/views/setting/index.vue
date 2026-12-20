<template>
  <div class="container">
    <Breadcrumb :items="['menu.settings']" />
    <a-card class="general-card" :bordered="false">
      <a-spin :loading="loading" style="width: 100%">
        <a-alert v-if="showReadonly" type="warning" class="readonly-alert">
          当前账号为只读权限，可以查看配置但不能保存修改。
        </a-alert>
        <a-tabs v-model:active-key="tab" type="line" size="large" class="setting-tabs">
          <!-- ================= Tab 1 基础信息 ================= -->
          <a-tab-pane v-if="canViewTab('site')" key="site" title="基础信息">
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
                        <a-input v-model="form.site_name" placeholder="如 HaoTeam OMS" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item label="站点域名" field="site_url" extra="照片外链给上游用，需含协议">
                        <a-input v-model="form.site_url" placeholder="https://your-domain.com" allow-clear />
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
                        <a-input v-model="form.h5_footer" placeholder="如：© 2026 HaoTeam OMS" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="12">
                      <a-form-item
                        label="ICP 备案号"
                        field="site_icp"
                        extra="显示在登录页与后台页脚，点击跳工信部备案系统。留空则不显示"
                      >
                        <a-input v-model="form.site_icp" placeholder="如 湘ICP备2025106344号-3" allow-clear />
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
              </section>

              <!--
                材料示例图：三照（人像面/国徽面/自拍半身照）是全站统一拍摄规范，
                与具体产品无关 —— 产品表里只有「自定义照片」示例图可单独覆盖。
              -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">材料示例图</h3>
                  <p class="section-desc">
                    C 端下单页展示的拍摄样板。三照全站统一，产品只能覆盖自定义照片的示例图。
                  </p>
                </header>
                <div class="upload-row">
                  <div v-for="f in PHOTO_DEMO_FIELDS" :key="f.key" class="upload-item">
                    <div class="upload-label">{{ f.label }}</div>
                    <a-upload
                      :custom-request="(o: any) => uploadPhotoDemo(f.key, o)"
                      :show-file-list="false"
                      accept="image/*"
                    >
                      <template #upload-button>
                        <div class="img-box is-photo-demo">
                          <img v-if="form.photo_demo?.[f.key]" :src="form.photo_demo[f.key]" :alt="f.label" />
                          <div v-else class="img-add"><icon-plus /><span>上传</span></div>
                        </div>
                      </template>
                    </a-upload>
                    <a-button
                      v-if="form.photo_demo?.[f.key]"
                      type="text"
                      size="mini"
                      status="danger"
                      @click="form.photo_demo[f.key] = ''"
                    >
                      移除
                    </a-button>
                  </div>
                </div>
                <p class="photo-demo-tip">
                  「自定义照片」这一项是<strong>系统默认</strong>：产品未配置自己的示例图时会用它；
                  留空则 C 端不显示示例（仅文字提示）。
                </p>
              </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 2 接口服务 ================= -->
          <a-tab-pane v-if="canViewTab('api')" key="api" title="接口服务">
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
                  <a-form-item label="密钥 secret_key" field="api.secret_key" extra="默认掩码显示；点「查看」载入明文，留空或保持掩码保存不会修改">
                    <div class="secret-row">
                      <a-input-password autocomplete="new-password"
                        v-model="api.secret_key"
                        :visibility="!apiSecretVisible"
                        :invisible-button="true"
                        placeholder="签名密钥"
                        allow-clear
                      />
                      <a-button
                        v-if="canEditCurrent"
                        :loading="apiSecretLoading"
                        @click="toggleApiSecret"
                      >
                        {{ apiSecretVisible ? '隐藏' : '查看' }}
                      </a-button>
                    </div>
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
                    <a-button type="outline" :disabled="!canEditCurrent" :loading="testing" @click="testApiZes">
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

            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">物流轨迹订阅（聚美智数）</h3>
                <p class="section-desc">
                  填写物流单号后自动向聚美订阅轨迹，物流状态变化会回调更新；手动查询仍使用上方 ApiZes。
                </p>
              </header>
              <a-form :model="expressSub" layout="vertical">
                <a-form-item label="启用物流轨迹订阅">
                  <a-switch v-model="expressSub.enabled" />
                  <span class="inline-hint">关闭只停止新订阅，已订阅回调仍会接收</span>
                </a-form-item>
                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="appId">
                      <a-input v-model="expressSub.app_id" autocomplete="off" placeholder="聚美智数分配的 appId" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="appSecret" extra="留空或保持掩码保存表示不修改">
                      <a-input-password autocomplete="new-password" v-model="expressSub.app_secret" placeholder="聚美智数分配的 appSecret" />
                    </a-form-item>
                  </a-col>
                </a-row>
                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="接口地址" extra="一般无需修改">
                      <a-input v-model="expressSub.base_url" placeholder="https://api.jumdata.com" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="手机号传参">
                      <a-select v-model="expressSub.mobile_mode" style="width: 100%">
                        <a-option value="last4">传后四位（推荐）</a-option>
                        <a-option value="full">传完整手机号</a-option>
                      </a-select>
                    </a-form-item>
                  </a-col>
                </a-row>
                <a-form-item label="回调地址" extra="必须是公网可访问地址；本地 127.0.0.1 无法接收回调，不会自动订阅">
                  <div class="secret-row">
                    <a-input :model-value="expressCallbackUrl" readonly />
                    <a-button type="outline" @click="copyText(expressCallbackUrl)">复制</a-button>
                  </div>
                </a-form-item>
                <div class="inline-hint">
                  开启前已有物流单号的历史订单不会自动补订阅（按运单计费）。可先执行
                  <code>php think logistics:subscribe --dry-run</code> 预估，再执行
                  <code>php think logistics:subscribe --limit=200</code> 分批补订阅。
                </div>
              </a-form>
            </section>

            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">AI 对话接口</h3>
                <p class="section-desc">OpenAI 兼容接口，用于产品管理 / 推广海报的「AI 推广文案生成」，以及 C 端店铺的 AI 选卡咨询</p>
              </header>
              <a-form :model="ai" layout="vertical">
                <a-form-item label="启用 AI 接口" extra="关闭时后台「生成推广文案」和 C 端 AI 选卡都不可用">
                  <a-switch v-model="ai.enabled" />
                </a-form-item>

                <a-row :gutter="16">
                  <a-col :xs="24" :sm="24" :md="12">
                    <a-form-item label="接口地址 base_url" field="ai.base_url">
                      <a-input v-model="ai.base_url" placeholder="https://api.openai.com/v1" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="12" :sm="12" :md="6">
                    <a-form-item label="模型 ID" field="ai.model">
                      <a-input v-model="ai.model" placeholder="如 gpt-4o-mini" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="12" :sm="12" :md="6">
                    <a-form-item label="接口格式">
                      <a-select v-model="ai.format">
                        <a-option value="chat">chat</a-option>
                        <a-option value="responses">responses</a-option>
                      </a-select>
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-row :gutter="16">
                  <a-col :xs="24" :sm="12" :md="12">
                    <a-form-item label="接口密钥 api_key" field="ai.api_key" extra="保存后留空表示不修改">
                      <a-input-password autocomplete="new-password" v-model="ai.api_key" placeholder="sk-..." allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="12" :sm="6" :md="4">
                    <a-form-item label="超时（秒）">
                      <a-input-number v-model="ai.timeout" :min="5" :max="120" style="width: 100%" />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="12" :sm="6" :md="8">
                    <a-form-item label="连通性测试" extra="发送一句极短测试，会消耗少量 token">
                      <a-button type="outline" :disabled="!canEditCurrent" :loading="aiTesting" @click="testAi">
                        <template #icon><icon-thunderbolt /></template>
                        测试连接
                      </a-button>
                    </a-form-item>
                  </a-col>
                </a-row>
                <a-alert type="info">
                  base_url 需包含版本前缀（如 <code>/v1</code>）；系统按「chat」或「responses」自动拼接
                  <code>/chat/completions</code> 或 <code>/responses</code>。
                </a-alert>

                <a-row :gutter="16" class="ai-model-row">
                  <a-col :xs="24" :sm="12" :md="12">
                    <a-form-item
                      label="模型类型"
                      extra="推理模型会先思考再回答，思考也占用输出 tokens；思考过程只在服务端读取，不会展示给客户"
                    >
                      <a-select v-model="ai.reasoning_mode">
                        <a-option value="auto">自动（推荐）</a-option>
                        <a-option value="standard">普通对话模型</a-option>
                        <a-option value="reasoning">推理模型</a-option>
                      </a-select>
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :sm="12" :md="12">
                    <a-form-item label="最大输出 tokens（0 = 自动）">
                      <a-input-number
                        v-model="ai.max_tokens"
                        :min="0"
                        :max="128000"
                        :step="1000"
                        placeholder="0 = 自动"
                        style="width: 100%"
                      />
                    </a-form-item>
                  </a-col>
                </a-row>

                <div class="ai-block">
                  <header class="ai-block-head">
                    <h4>C 端 AI 选卡</h4>
                    <p>店铺首页、商品列表和商品详情页的 AI 咨询入口</p>
                  </header>
                  <a-form-item label="启用 C 端 AI 选卡" extra="需同时开启上方「启用 AI 接口」；关闭后入口立即隐藏">
                    <a-switch v-model="ai.h5_enabled" />
                  </a-form-item>
                  <a-form-item label="欢迎语" extra="显示在对话窗口的第一条消息">
                    <a-input v-model="ai.h5_greeting" :max-length="200" show-word-limit placeholder="告诉客户可以咨询什么" />
                  </a-form-item>
                  <a-row :gutter="16">
                    <a-col :xs="24" :sm="12" :md="6">
                      <a-form-item label="单店铺每日上限">
                        <a-input-number v-model="ai.h5_daily_limit" :min="1" :max="5000" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :sm="12" :md="6">
                      <a-form-item label="单 IP 每日上限">
                        <a-input-number v-model="ai.h5_ip_daily_limit" :min="1" :max="500" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :sm="12" :md="6">
                      <a-form-item label="最大对话轮数">
                        <a-input-number v-model="ai.h5_max_turns" :min="2" :max="20" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :sm="12" :md="6">
                      <a-form-item label="单次推荐商品数">
                        <a-input-number v-model="ai.h5_max_products" :min="1" :max="5" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <p class="hint-line">
                    推荐内容只来自当前在售商品，AI 不会生成商品或修改价格；咨询超时/限流时引导客户转人工。
                  </p>
                </div>
              </a-form>
            </section>

            <section class="setting-section">
              <header class="section-head">
                <h3 class="section-title">地址智能识别</h3>
                <p class="section-desc">C 端下单页粘贴收货信息，自动拆分姓名、手机号、身份证、省市区和详细地址</p>
              </header>
              <a-form :model="addr" layout="vertical">
                <a-form-item label="启用地址智能识别">
                  <a-switch v-model="addr.enabled" />
                  <span class="inline-hint">关闭后 C 端整个「智能填写」入口隐藏，本地规则和百度都不再使用</span>
                </a-form-item>

                <a-row :gutter="16">
                  <a-col :span="10">
                    <a-form-item label="识别模式">
                      <a-select v-model="addr.mode">
                        <a-option value="rule_first">规则优先（推荐，省百度额度）</a-option>
                        <a-option value="baidu_first">百度优先</a-option>
                      </a-select>
                    </a-form-item>
                  </a-col>
                  <a-col :span="7">
                    <a-form-item label="超时（秒）">
                      <a-input-number v-model="addr.timeout" :min="2" :max="15" style="width: 100%" />
                    </a-form-item>
                  </a-col>
                  <a-col :span="7">
                    <a-form-item label="每日百度调用上限（0 = 不限制）">
                      <a-input-number v-model="addr.daily_limit" :min="0" :max="1000000" style="width: 100%" />
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="百度 API Key" field="addr.baidu_api_key">
                      <a-input v-model="addr.baidu_api_key" placeholder="百度控制台 API Key" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="百度 Secret Key" field="addr.baidu_secret_key" extra="保存后留空表示不修改">
                      <a-input-password autocomplete="new-password" v-model="addr.baidu_secret_key" placeholder="百度控制台 Secret Key" allow-clear />
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-form-item label="百度失败时回退本地规则">
                  <a-switch v-model="addr.fallback_rules" />
                  <span class="inline-hint">建议开启；百度超时/额度用尽时仍可手动填写</span>
                </a-form-item>

                <a-form-item label="测试文本">
                  <a-textarea v-model="addrTestText" :rows="2" placeholder="张三 13800138000 湖南省长沙市岳麓区xx小区1栋101" />
                </a-form-item>
                <a-row :gutter="16" align="center">
                  <a-col :span="6">
                    <a-button type="outline" :disabled="!canEditCurrent" :loading="addrTesting" @click="testAddressParse">
                      <template #icon><icon-thunderbolt /></template>
                      测试识别
                    </a-button>
                  </a-col>
                  <a-col :span="18">
                    <div v-if="addrTestMsg" class="inline-hint">
                      {{ addrTestMsg }}
                    </div>
                  </a-col>
                </a-row>

                <a-alert type="info" style="margin-top: 12px">
                  只需百度 API Key + Secret Key，不需要 AppID；地址文本上限 1000 字节。
                  身份证由本地校验，不发送百度。
                </a-alert>
              </a-form>
            </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 3 支付配置 ================= -->
          <a-tab-pane v-if="canViewTab('pay')" key="pay" title="支付配置">
            <div class="pane-wrap">
              <!-- ===== 支付方式 → 网关 ===== -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">C 端支付方式</h3>
                  <p class="section-desc">
                    支付宝、微信各自选择一个收款网关：关闭=下单页不显示该入口；官方=使用官方商户凭证；易支付=使用易支付聚合通道。
                    选「官方」后需要到下方通道配置填写凭证并勾选可用能力。
                  </p>
                </header>

                <div class="gateway-list">
                  <div v-for="pm in PAY_METHODS" :key="pm.code" class="gateway-row">
                    <div class="gateway-head">
                      <div class="gateway-info">
                        <van-icon-like class="gateway-icon" :style="{ color: pm.color }" />
                        <span class="gateway-name">{{ pm.name }}</span>
                      </div>
                      <span class="gateway-label">下单页入口</span>
                    </div>
                    <a-radio-group v-model="pay.gateways[pm.code]" class="gateway-radios">
                      <a-radio value="">
                        <div class="gw-opt">
                          <span class="gw-opt-title">关闭</span>
                          <span class="gw-opt-desc">下单页不显示该入口</span>
                        </div>
                      </a-radio>
                      <a-radio :value="pm.code">
                        <div class="gw-opt">
                          <span class="gw-opt-title">{{ pm.officialName }}</span>
                          <span class="gw-opt-desc">使用官方商户号 / 密钥收款</span>
                        </div>
                      </a-radio>
                      <a-radio value="epay">
                        <div class="gw-opt">
                          <span class="gw-opt-title">易支付</span>
                          <span class="gw-opt-desc">使用易支付聚合通道收款</span>
                        </div>
                      </a-radio>
                    </a-radio-group>
                    <div class="gateway-hint">{{ gatewayHint(pm.code) }}</div>
                  </div>
                </div>

                <a-alert v-if="!hasAnyGateway" type="warning">
                  两个入口都关闭时，C 端下单将无法支付（价格为 0 的免费产品除外）
                </a-alert>
              </section>

              <!-- ===== 支付窗口 ===== -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">支付窗口</h3>
                  <p class="section-desc">
                    未支付订单超过该时长后，C 端不能再发起支付；建议同时配置
                    <code>php think order:close</code> 定时任务自动关闭超时订单
                  </p>
                </header>
                <a-form :model="pay" layout="vertical">
                  <a-form-item label="未支付订单保留时长（分钟）">
                    <a-input-number v-model="pay.order_timeout_minutes" :min="1" :max="1440" style="max-width: 240px" />
                  </a-form-item>
                </a-form>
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
                        <a-input v-model="pay.alipay.app_id" autocomplete="off" allow-clear  />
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
                      <a-form-item label="APPID" extra="商户号绑定的 AppID；JSAPI 支付也使用该 AppID">
                        <a-input v-model="pay.wxpay.app_id" autocomplete="off" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item label="商户号 MchID">
                        <a-input v-model="pay.wxpay.mch_id" allow-clear  />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item v-if="pay.wxpay.version === 'v2'" label="API 密钥">
                        <a-input-password autocomplete="new-password" v-model="pay.wxpay.api_key" allow-clear  />
                      </a-form-item>
                      <a-form-item v-else label="APIv3 密钥">
                        <a-input-password autocomplete="new-password" v-model="pay.wxpay.api_v3_key" allow-clear  />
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
                  <a-row v-if="pay.wxpay.methodList.includes('jsapi')" :gutter="16">
                    <a-col :xs="24" :md="12">
                      <a-form-item label="公众号 AppSecret" extra="仅 JSAPI 支付获取 openid 时需要；H5 / 扫码支付不需要">
                        <a-input-password autocomplete="new-password" v-model="pay.wxpay.app_secret" placeholder="保存后留空表示不修改" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                  <div class="pay-callback">支付回调：<code>{{ callbackBase }}/callback/pay/wxpayNotify</code></div>
                  <div v-if="pay.wxpay.methodList.includes('jsapi')" class="pay-callback">授权回调：<code>{{ callbackBase }}/h5/wechat/oauthCallback</code></div>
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
                        <a-input-password autocomplete="new-password" v-model="pay.epay.key" allow-clear  />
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

          <!-- ================= 微信配置 ================= -->
          <a-tab-pane v-if="canViewTab('wechat')" key="wechat" title="微信配置">
            <div class="pane-wrap">
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">公众号基础</h3>
                  <p class="section-desc">
                    用于微信内分享卡片，可独立于支付公众号配置。
                  </p>
                </header>
                <a-alert type="info" class="mb16">
                  支付公众号请到「支付配置 → 微信支付官方」单独配置。两边 AppID 可以相同，也可以不同。
                </a-alert>
                <a-row :gutter="16">
                  <a-col :xs="24" :md="12">
                    <a-form-item label="公众号 AppID">
                      <a-input v-model="wechatCfg.app_id" autocomplete="off" placeholder="wx..." allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="12">
                    <a-form-item label="公众号 AppSecret" extra="保存后留空表示不修改">
                      <a-input-password autocomplete="new-password" v-model="wechatCfg.app_secret" placeholder="保存后留空表示不修改" allow-clear />
                    </a-form-item>
                  </a-col>
                </a-row>
              </section>

              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">分享卡片</h3>
                  <p class="section-desc">
                    微信内分享链接时自定义卡片标题、描述和缩略图；未配置或失败时自动使用微信默认卡片。
                  </p>
                </header>
                <a-alert type="warning" class="mb16">
                  还需要在公众号后台配置「JS 接口安全域名」，否则分享配置不会生效。生产环境建议 HTTPS。
                </a-alert>
                <a-form-item label="启用微信分享卡片">
                  <a-switch v-model="wechatCfg.share_enabled" />
                </a-form-item>
                <a-form-item label="默认分享标题" extra="留空时使用店铺名/产品标题">
                  <a-input v-model="wechatCfg.share_title" :max-length="100" allow-clear />
                </a-form-item>
                <a-form-item label="默认分享描述" extra="留空时使用店铺标语/产品副标题">
                  <a-input v-model="wechatCfg.share_desc" :max-length="200" allow-clear />
                </a-form-item>
                <a-form-item label="默认分享图片" extra="留空时使用产品封面/店铺 Logo；建议正方形、HTTPS 可访问">
                  <a-input v-model="wechatCfg.share_image" placeholder="/storage/brand/logo.png" allow-clear />
                </a-form-item>
              </section>
            </div>
          </a-tab-pane>

          <!-- ================= 企业微信 ================= -->
          <a-tab-pane v-if="canViewTab('wecom')" key="wecom" title="企业微信">
            <div class="pane-wrap">
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">自建应用</h3>
                  <p class="section-desc">
                    用于员工企微登录、订单/跟进/退款通知实时到人、客户档案、聊天侧边栏。
                  </p>
                </header>
                <a-alert type="info" class="mb16">
                  企业微信后台创建「自建应用」后获取 CorpID、AgentID、Secret。可信域名与回调地址必须使用 HTTPS。
                </a-alert>

                <a-form-item label="启用企业微信">
                  <a-switch v-model="wecomCfg.enabled" />
                  <span class="wecom-hint">关闭后不发送企微消息，登录按钮也会隐藏</span>
                </a-form-item>

                <a-row :gutter="16">
                  <a-col :xs="24" :md="12">
                    <a-form-item label="企业 ID（CorpID）">
                      <a-input v-model="wecomCfg.corp_id" placeholder="ww..." allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="12">
                    <a-form-item label="应用 AgentID">
                      <a-input v-model="wecomCfg.agent_id" placeholder="1000002" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="12">
                    <a-form-item label="应用 Secret" extra="保存后留空表示不修改">
                      <a-input-password autocomplete="new-password" v-model="wecomCfg.app_secret" placeholder="保存后留空表示不修改" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="12">
                    <a-form-item label="可信域名" extra="企微后台「网页授权及JS-SDK」配置的域名，可带端口">
                      <a-input v-model="wecomCfg.trusted_domain" placeholder="oms.example.com" allow-clear />
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-form-item label="启用企业微信扫码登录">
                  <a-switch v-model="wecomCfg.oauth_enabled" />
                  <span class="wecom-hint">员工需先在「账户管理」绑定企微成员</span>
                </a-form-item>
              </section>

              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">回调配置</h3>
                  <p class="section-desc">
                    企微后台「接收消息服务器配置」填写下面的地址、Token 和 EncodingAESKey。
                  </p>
                </header>
                <a-form-item label="回调地址">
                  <div class="wecom-copy-row">
                    <a-input :model-value="wecomCallbackUrl" readonly />
                    <a-button type="outline" @click="copyWecomCallback">复制</a-button>
                  </div>
                </a-form-item>
                <a-row :gutter="16">
                  <a-col :xs="24" :md="12">
                    <a-form-item label="Token">
                      <a-input v-model="wecomCfg.callback_token" placeholder="企微后台随机生成" allow-clear />
                    </a-form-item>
                  </a-col>
                  <a-col :xs="24" :md="12">
                    <a-form-item label="EncodingAESKey" extra="43 位，企微后台随机生成">
                      <a-input v-model="wecomCfg.encoding_aes_key" :max-length="43" allow-clear />
                    </a-form-item>
                  </a-col>
                </a-row>
                <a-space>
                  <a-button type="outline" :disabled="!canEditCurrent" :loading="wecomTesting" @click="testWecom">
                    测试连接
                  </a-button>
                  <a-button
                    v-if="perm.has('wecom.sync')"
                    type="outline"
                    :disabled="!canEditCurrent"
                    @click="openWecomMembers"
                  >
                    同步成员 / 绑定账户
                  </a-button>
                  <a-button type="outline" :disabled="!canEditCurrent" :loading="wecomRetrying" @click="retryWecomEvents">
                    重放失败事件
                  </a-button>
                </a-space>
              </section>

              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">能力开关</h3>
                  <p class="section-desc">未配置或关闭的能力不会出现在界面与通知通道中。</p>
                </header>
                <a-form-item label="应用消息通知">
                  <a-switch v-model="wecomCfg.app_message_enabled" />
                  <span class="wecom-hint">在「消息通知」中为事件勾选「企业微信」即可推送到员工企微</span>
                  <a-button type="outline" size="mini" class="ml12" @click="openWecomMessages">发送记录</a-button>
                </a-form-item>
                <a-form-item label="客户联系">
                  <a-switch v-model="wecomCfg.contact_enabled" />
                  <span class="wecom-hint">客户档案、活码、专属链接；需在「客户联系 → 权限配置 → 可调用接口的应用」选中本应用；关闭后「企微客户」菜单隐藏</span>
                </a-form-item>
                <a-form-item label="C 端强制使用企微活码">
                  <a-switch v-model="wecomCfg.force_service_qr" />
                  <span class="wecom-hint">
                    仅对已绑定企微的员工生效：其店铺 C 端「联系客服」只使用企微活码，并忽略自定义客服二维码/联系方式；
                    没有活码时使用主系统二维码。未绑定企微的员工仍按原规则使用自己的店铺二维码
                  </span>
                </a-form-item>
                <a-form-item label="客户标签双向同步">
                  <a-switch v-model="wecomCfg.tag_sync_enabled" />
                  <span class="wecom-hint">需先开启上方「客户联系」；后台/侧边栏保存客户标签时自动写入企微，打开客户助手或同步客户时回写企微标签</span>
                  <a-button type="outline" size="mini" class="ml12" :disabled="!canEditCurrent || !wecomCfg.contact_enabled" @click="openWecomTagLibrary">
                    企微标签库
                  </a-button>
                  <a-button
                    v-if="perm.has('wecom.sync')"
                    type="outline"
                    size="mini"
                    class="ml8"
                    :loading="wecomCustomerSyncing"
                    :disabled="!canEditCurrent || !wecomCfg.contact_enabled"
                    @click="syncWecomCustomers"
                  >同步客户</a-button>
                </a-form-item>
                <a-alert type="info" class="mb16">
                  「企微标签库」可以查看企微标签分组、本地映射名称和使用客户数，并支持从企微刷新；
                  「同步客户」会把客户档案和企微标签拉回本地；给客户打标签并保存时会自动写入企微。
                </a-alert>
                <a-form-item label="手机号自动关联">
                  <a-switch v-model="wecomCfg.auto_link_enabled" />
                  <span class="wecom-hint">下单手机号唯一匹配已有客户时自动关联；关闭后只认专属链接/手工绑定</span>
                </a-form-item>
                <a-form-item label="客户转交归属" extra="合并：转交后推广归属也跟新服务人；分开：保留原推广人">
                  <a-select v-model="wecomCfg.attribution_mode" style="width: 160px">
                    <a-option value="combined">合并归属</a-option>
                    <a-option value="split">分开归属</a-option>
                  </a-select>
                </a-form-item>
                <a-form-item label="聊天侧边栏">
                  <a-switch v-model="wecomCfg.sidebar_enabled" />
                  <span class="wecom-hint">开启后员工可从企微聊天工具栏打开客户助手；页面地址 <code>/wecom/</code></span>
                </a-form-item>
              </section>
            </div>
          </a-tab-pane>

          <!-- ================= Tab 4 风控规则 ================= -->
          <a-tab-pane v-if="canViewTab('risk')" key="risk" title="风控规则">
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
                <a-button type="outline" @click="ruleDrawer.visible = false">取消</a-button>
                <a-button type="primary" @click="saveRule">
                  {{ ruleDrawer.isNew ? '添加' : '保存' }}
                </a-button>
              </a-space>
              <span class="rk-foot-tip">添加后需点页面底部「保存当前页」才会生效</span>
            </div>
          </a-drawer>

          <a-tab-pane v-if="canViewTab('security')" key="security" title="安全防护">
            <div class="pane-wrap">
              <!-- 登录会话 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">登录会话</h3>
                  <p class="section-desc">
                    控制管理后台登录有效期；勾选「免登录」后 Token 会保存在浏览器中，关闭浏览器仍可继续使用。
                  </p>
                </header>
                <a-form :model="authCfg" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :xs="24" :md="6">
                      <a-form-item label="普通登录有效期（小时）">
                        <a-input-number v-model="authCfg.session_ttl_hours" :min="1" :max="720" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="6">
                      <a-form-item label="允许免登录">
                        <a-switch v-model="authCfg.remember_enabled" />
                        <span class="inline-hint">显示免登录选项</span>
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="6">
                      <a-form-item label="免登录天数">
                        <a-input-number
                          v-model="authCfg.remember_days"
                          :min="1"
                          :max="30"
                          :disabled="!authCfg.remember_enabled"
                          style="width: 100%"
                        />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="6">
                      <a-form-item label="默认勾选免登录">
                        <a-switch v-model="authCfg.remember_default" :disabled="!authCfg.remember_enabled" />
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
                <a-alert type="info">
                  修改密码、禁用账号、修改权限会立即让旧 Token 失效；缩短有效期只影响之后的新登录。
                </a-alert>
              </section>

              <!-- 查单验证 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">C 端查单验证</h3>
                  <p class="section-desc">
                    开启后，客户查询订单需先完成手机号短信验证；验证通过一次会获得长期凭证，
                    默认 30 天内再次查单无需重复获取验证码。短信复用「接口服务 → ApiZes」通道。
                  </p>
                </header>
                <a-form :model="queryCfg" layout="vertical">
                  <a-row :gutter="16">
                    <a-col :span="8">
                      <a-form-item label="启用短信验证查单">
                        <a-switch v-model="queryCfg.enabled" />
                        <span class="inline-hint">关闭后仍可按手机号直接查单</span>
                      </a-form-item>
                    </a-col>
                    <a-col :span="8">
                      <a-form-item label="查单凭证有效期（天）">
                        <a-input-number v-model="queryCfg.token_days" :min="1" :max="365" style="width: 100%" />
                      </a-form-item>
                    </a-col>
                    <a-col :span="8">
                      <a-form-item label="短信通道状态">
                        <a-tag :color="api.enabled ? 'green' : 'gray'">
                          {{ api.enabled ? 'ApiZes 已启用' : 'ApiZes 未启用' }}
                        </a-tag>
                        <span class="inline-hint">未启用时无法发送验证码</span>
                      </a-form-item>
                    </a-col>
                  </a-row>
                </a-form>
                <a-alert v-if="queryCfg.enabled && !api.enabled" type="warning">
                  ApiZes 未启用，客户获取查单验证码会失败；请先在「接口服务」配置并启用 ApiZes。
                </a-alert>
              </section>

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
                          <a-input-password autocomplete="new-password"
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
          <a-tab-pane v-if="canViewTab('storage')" key="storage" title="存储配置">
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
                          <a-input-password autocomplete="new-password"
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
                    <a-button type="outline" :disabled="!canEditCurrent" :loading="testingStorage" @click="testStorage">测试连接</a-button>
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
          <a-tab-pane v-if="canViewTab('notify')" key="notify" title="消息通知">
            <div class="pane-wrap">
              <!-- 总开关 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">消息通知</h3>
                  <p class="section-desc">
                    订单 / 产品 / 渠道事件发生时推送到站内信、Webhook、邮件或企业微信应用消息。
                    这里控制全局通道和员工可用范围；员工在自己的通知设置里选择订阅。
                  </p>
                </header>
                <a-form-item label="通知总开关">
                  <a-switch v-model="notifyCfg.enabled" />
                  <span class="inline-hint">关闭后所有规则不生效，但仍可在通知日志里看到历史记录</span>
                </a-form-item>
                <div class="nt-channel-legend">
                  <span><b>站内信</b> 后台通知铃铛</span>
                  <span><b>邮件</b> 员工个人通知邮箱</span>
                  <span><b>企业微信</b> 员工企微应用消息（在「企业微信」Tab 配置）</span>
                  <span><b>Webhook</b> 群机器人（在下方「Webhook 目标」配置）</span>
                </div>
                <div v-if="!wecomChannelReady" class="inline-hint mt8">
                  企业微信通道尚未就绪：请到「企业微信」Tab 启用应用、填写凭证并打开「应用消息通知」；
                  员工还需在「同步成员 / 绑定账户」里绑定企微成员，否则勾选后也不会投递。
                </div>
                <div class="mt16">
                  <a-button type="outline" :disabled="!canEditCurrent || !wecomChannelReady" @click="testNotify('wecom_app')">
                    发送测试企微消息
                  </a-button>
                  <span class="inline-hint">发送给当前登录账号，需已绑定企业微信成员</span>
                </div>
              </section>

              <!-- 通道可用性 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">通道可用性</h3>
                  <p class="section-desc">
                    这里控制员工能否使用某个通道，不控制员工默认订不订阅。
                    关闭后员工通知设置里不再显示该通道，也不会投递；底层配置保留，重新开启即可恢复。
                  </p>
                </header>
                <div class="nt-avail">
                  <div v-for="ch in notifyMeta.channels" :key="ch.value" class="nt-avail-row">
                    <div class="nt-avail-name">
                      <b>{{ ch.label }}</b>
                      <span class="cell-sub">{{ ch.ready ? '已配置 / 已就绪' : '未配置 / 未就绪' }}</span>
                    </div>
                    <a-switch v-model="notifyCfg.availability.channels[ch.value]" />
                  </div>
                </div>
                <div class="inline-hint mt8">
                  邮件需要先配置 SMTP；企业微信需要先启用应用消息；Webhook 需要至少一个启用目标。
                </div>
              </section>

              <!-- Webhook 目标 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">Webhook 目标</h3>
                  <p class="section-desc">
                    Webhook 是企业微信 / 钉钉 / 飞书「群机器人」，消息发到群里；面向员工本人的企业微信应用消息，请在下方「默认订阅 → 推送通道」勾选「企业微信」。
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
                      <a-button :disabled="!canEditCurrent" size="mini" class="cl-clean-btn" @click="testNotify('webhook', w.id)">测试</a-button>
                      <a-button size="mini" class="cl-clean-btn is-danger" @click="removeWebhook(i)">删除</a-button>
                    </span>
                  </div>
                </div>

                <a-button type="outline" class="mt16" @click="addWebhook">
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
                        <a-input-password autocomplete="new-password" v-model="notifyCfg.mail.password" placeholder="留空表示不修改" allow-clear />
                      </a-form-item>
                    </a-col>
                    <a-col :xs="24" :md="8">
                      <a-form-item label="发件人名称" extra="收件箱里显示的名字">
                        <a-input v-model="notifyCfg.mail.from_name" placeholder="HaoTeam OMS" allow-clear />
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
                    <a-button type="outline" :disabled="!canEditCurrent" @click="testNotify('mail')">发送测试邮件</a-button>
                    <span class="inline-hint">
                      测试会发到「你自己的通知邮箱」，使用「已保存」的配置，请先保存再测试
                    </span>
                  </a-space>
                </a-form>
              </section>

              <!-- 事件可用性 -->
              <section class="setting-section">
                <header class="section-head">
                  <h3 class="section-title">事件可用性</h3>
                  <p class="section-desc">
                    这里控制员工能否使用某个事件，不控制员工默认订不订阅。
                    关闭后员工通知设置里不再显示该事件，也不会投递；员工历史配置保留，重新开启后恢复。
                  </p>
                </header>
                <div class="mb12">
                  <a-button type="outline" size="mini" @click="enableAllNotifyEvents">全部开启</a-button>
                </div>
                <div class="nt-avail">
                  <template v-for="g in notifyMeta.events" :key="g.group">
                    <div class="nt-avail-group">{{ g.group }}</div>
                    <div v-for="e in g.items" :key="e.value" class="nt-avail-row">
                      <div class="nt-avail-name">
                        <b>{{ e.label }}</b>
                        <span class="cell-sub">{{ e.hint }}</span>
                      </div>
                      <a-switch v-model="notifyCfg.availability.events[e.value]" />
                    </div>
                  </template>
                </div>
              </section>
            </div>
          </a-tab-pane>

          <!-- ==================== 数据清理 ==================== -->
          <a-tab-pane v-if="canViewTab('cleanup')" key="cleanup" title="数据清理">
            <div class="pane-wrap">
              <!-- ============ 顶部操作条 ============ -->
              <div class="cl-toolbar">
                <div class="cl-toolbar-left">
                  <!-- 保存统一走页面底部「保存当前页」，这里只放查询/执行类动作 -->
                  <a-space :size="12">
                    <a-button type="outline" :loading="loadingCleanup" @click="loadCleanup">
                      <template #icon><icon-refresh /></template>
                      刷新统计
                    </a-button>
                  </a-space>
                </div>
                <div class="cl-toolbar-right">
                  <a-space :size="12">
                    <a-button type="outline" :disabled="!canEditCurrent" :loading="previewing" @click="doPreview">
                      <template #icon><icon-search /></template>
                      预览清理量
                    </a-button>
                    <a-button :disabled="!canEditCurrent" type="primary" status="danger" :loading="runningCleanup" @click="doRunAll">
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
                    材料照片只清理终态订单；孤儿文件只清理本地无引用图片（系统资源永久保留）。「预览/扫描」只统计不删除，可先确认数量再清理
                  </p>
                </header>

                <div class="cl-table img-grid">
                  <div class="cl-tr cl-th">
                    <span class="cl-c1">项目</span>
                    <span class="cl-c2">保留天数</span>
                    <span class="cl-c3">启用</span>
                    <span class="cl-c4">说明</span>
                    <span class="cl-c5">操作</span>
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
                    <span class="cl-c5">
                      <a-button
                        type="outline"
                        size="mini"
                        :loading="photoBusy === 'photo-preview'"
                        @click="runPhotoScope('photo', true)"
                      >预览</a-button>
                      <a-button
                        type="outline"
                        size="mini"
                        status="danger"
                        :loading="photoBusy === 'photo-run'"
                        @click="runPhotoScope('photo', false)"
                      >清理</a-button>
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
                    <span class="cl-c5">
                      <a-button
                        type="outline"
                        size="mini"
                        :loading="photoBusy === 'orphan-preview'"
                        @click="runPhotoScope('orphan', true)"
                      >扫描</a-button>
                      <a-button
                        type="outline"
                        size="mini"
                        status="danger"
                        :loading="photoBusy === 'orphan-run'"
                        @click="runPhotoScope('orphan', false)"
                      >清理</a-button>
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
                    推荐只配置一条统一调度任务（每分钟），data:clean 由它每天 3:00 执行；
                    下方「预览」命令用于手动试跑。未开启自动执行时只预览不删除。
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

          <!-- ==================== 关于系统（仪表盘） ==================== -->
          <a-tab-pane v-if="canViewTab('about')" key="about" title="关于系统">
            <a-spin :loading="sysLoading" style="width: 100%">
            <div class="pane-wrap dash-wrap">
              <a-alert v-if="sysInfo.updateLock?.active" type="warning" class="update-lock-alert">
                <template #title>系统处于维护模式</template>
                更新进程可能异常中断，C 端下单/支付接口当前返回维护提示。
                <a-button type="outline" size="mini" status="danger" class="ml12" :loading="unlocking" @click="unlockMaintenance">
                  解除维护模式
                </a-button>
              </a-alert>
              <!-- ===== 顶部：版本横幅 ===== -->
              <div class="sys-banner">
                <!--
                  四色锐角三角形：纯装饰背景层
                  透明度极低（6%~12%）+ 白色描边，追求「若隐若现」而不是抢眼
                -->
                <div class="sys-deco" aria-hidden="true">
                  <span class="tri tri-blue" />
                  <span class="tri tri-green" />
                  <span class="tri tri-purple" />
                  <span class="tri tri-pink" />
                </div>

                <div class="sys-banner-main">
                  <div class="sys-banner-title">
                    <!--
                      这里固定显示本系统（HaoTeam OMS）的名称，不读 settings.site_name。
                      site_name 是「站长自己的店铺品牌」，是用户可配的业务品牌；
                      本页展示的是软件本身的版本信息，两者不是一回事。
                    -->
                    {{ SYS_PRODUCT_NAME }}
                    <span class="sys-ver">v{{ sysInfo.version.version }}</span>
                    <span
                      v-if="!updateChecking && !updateInfo.error && !updateInfo.latest && updateInfo.message"
                      class="sys-version-hint"
                    >· {{ updateInfo.message }}</span>
                    <span v-if="updateChecking" class="sys-version-hint">· 检查更新中…</span>
                    <span v-else-if="updateInfo.error" class="sys-version-hint">
                      · 检查更新失败
                      <a class="sys-error-link" @click="openUpdateError">查看错误</a>
                    </span>
                    <span v-if="updateInfo.has_new" class="sys-update-tag">
                      发现新版本 v{{ updateInfo.latest?.version }}
                    </span>
                    <a-button
                      v-if="updateInfo.has_new && perm.has('system.update')"
                      size="mini"
                      class="sys-update-btn"
                      @click="openUpdate"
                    >
                      立即更新
                    </a-button>
                    <a-button
                      v-else-if="perm.has('system.update')"
                      size="mini"
                      class="sys-check-btn"
                      :loading="updateChecking"
                      @click="checkUpdate(true)"
                    >
                      检查更新
                    </a-button>
                  </div>
                  <div class="sys-banner-meta">
                    <template v-if="sysInfo.version.installedAt">
                      安装于 {{ String(sysInfo.version.installedAt).slice(0, 10) }}
                      <span v-if="installedDaysText"> · {{ installedDaysText }}</span>
                    </template>
                    <span v-else>安装时间未知</span>
                    <a-button
                      size="mini"
                      class="sys-changelog-btn"
                      @click="openChangelog"
                    >
                      更新日志
                    </a-button>
                  </div>
                </div>

                <div class="sys-banner-side">
                  <div class="sys-banner-item">
                    <span class="sys-bi-label" title="服务器开机时长，不代表系统安装时间">服务器运行时长</span>
                    <span class="sys-bi-value">{{ sysInfo.server.uptime || '-' }}</span>
                  </div>
                  <div class="sys-banner-item">
                    <span class="sys-bi-label">时区</span>
                    <span class="sys-bi-value">{{ sysInfo.version.timezone }}</span>
                  </div>
                  <div class="sys-banner-item">
                    <span class="sys-bi-label">存储驱动</span>
                    <span class="sys-bi-value">{{ sysInfo.version.storage.label }}</span>
                  </div>
                </div>
              </div>

              <!-- ===== 授权信息：当前域名 / 到期 / 授权编号 ===== -->
              <div class="panel license-panel mt16">
                <div class="license-head">
                  <span class="panel-title">授权信息</span>
                  <a-tag :color="licenseStatus.color" size="small">{{ licenseStatus.text }}</a-tag>
                </div>
                <div class="license-grid">
                  <div class="license-item">
                    <span class="license-k">授权域名</span>
                    <span class="license-v license-mono">{{ sysInfo.license.domain || '-' }}</span>
                  </div>
                  <div class="license-item">
                    <span class="license-k">授权编号</span>
                    <span class="license-v license-mono">
                      {{ sysInfo.license.license_no || '-' }}
                      <a-button
                        v-if="sysInfo.license.license_no"
                        type="text"
                        size="mini"
                        @click="copyLicenseNo"
                      >复制</a-button>
                    </span>
                  </div>
                  <div class="license-item">
                    <span class="license-k">到期时间</span>
                    <span class="license-v">{{ sysInfo.license.expires_at || '-' }}</span>
                  </div>
                  <div class="license-item">
                    <span class="license-k">剩余天数</span>
                    <span class="license-v">
                      <b :class="{ 'lic-warn': Number(sysInfo.license.days_left) <= 30 }">{{ sysInfo.license.days_left ?? 0 }}</b>&nbsp;天
                    </span>
                  </div>
                </div>
                <div v-if="sysInfo.license.ok === false" class="license-msg">
                  {{ sysInfo.license.message }}
                </div>
              </div>

              <!-- ===== 资源仪表：内存 / 磁盘 双环 + 负载卡 ===== -->
              <a-grid :cols="24" :col-gap="16" :row-gap="16" class="mt16">
                <a-grid-item :span="{ xs: 24, md: 12, xl: 8 }">
                  <div class="panel">
                    <div class="panel-head">
                      <span class="panel-title">内存</span>
                      <span class="panel-tag">
                        {{ sysInfo.server.memory ? sysInfo.server.memory.usedText + ' / ' + sysInfo.server.memory.totalText : '不可用' }}
                      </span>
                    </div>
                    <Chart
                      v-if="sysInfo.server.memory"
                      :options="gaugeOption(memGauge, '内存使用率')"
                      height="180px"
                    />
                    <div v-else class="gauge-empty">当前环境无法读取内存信息</div>
                  </div>
                </a-grid-item>

                <a-grid-item :span="{ xs: 24, md: 12, xl: 8 }">
                  <div class="panel">
                    <div class="panel-head">
                      <span class="panel-title">磁盘</span>
                      <span class="panel-tag">
                        {{ sysInfo.server.disk ? sysInfo.server.disk.usedText + ' / ' + sysInfo.server.disk.totalText : '不可用' }}
                      </span>
                    </div>
                    <Chart
                      v-if="sysInfo.server.disk"
                      :options="gaugeOption(diskGauge, '磁盘使用率')"
                      height="180px"
                    />
                    <div v-else class="gauge-empty">当前环境无法读取磁盘信息</div>
                  </div>
                </a-grid-item>

                <a-grid-item :span="{ xs: 24, md: 24, xl: 8 }">
                  <div class="panel panel-fill">
                    <div class="panel-head">
                      <span class="panel-title">负载与进程</span>
                      <span class="panel-tag">{{ sysInfo.server.cpuCores || '-' }} 核</span>
                    </div>

                    <div class="load-rows">
                      <div class="load-row">
                        <span class="load-label">1 分钟</span>
                        <span class="load-bar">
                          <span class="load-fill" :style="{ width: loadPercent(sysInfo.server.load?.['1']) + '%' }" />
                        </span>
                        <span class="load-num">{{ sysInfo.server.load?.['1'] ?? '-' }}</span>
                      </div>
                      <div class="load-row">
                        <span class="load-label">5 分钟</span>
                        <span class="load-bar">
                          <span class="load-fill" :style="{ width: loadPercent(sysInfo.server.load?.['5']) + '%' }" />
                        </span>
                        <span class="load-num">{{ sysInfo.server.load?.['5'] ?? '-' }}</span>
                      </div>
                      <div class="load-row">
                        <span class="load-label">15 分钟</span>
                        <span class="load-bar">
                          <span class="load-fill" :style="{ width: loadPercent(sysInfo.server.load?.['15']) + '%' }" />
                        </span>
                        <span class="load-num">{{ sysInfo.server.load?.['15'] ?? '-' }}</span>
                      </div>
                    </div>

                    <div class="mini-stats">
                      <div class="mini-stat">
                        <span class="mini-label">PHP 进程内存</span>
                        <span class="mini-value">{{ sysInfo.server.phpMemory.used }}</span>
                      </div>
                      <div class="mini-stat">
                        <span class="mini-label">峰值</span>
                        <span class="mini-value">{{ sysInfo.server.phpMemory.peak }}</span>
                      </div>
                      <div class="mini-stat">
                        <span class="mini-label">内存上限</span>
                        <span class="mini-value">{{ sysInfo.server.phpMemory.limit }}</span>
                      </div>
                    </div>
                  </div>
                </a-grid-item>
              </a-grid>

              <!-- ===== 数据表占用环形图 + 环境信息 ===== -->
              <a-grid :cols="24" :col-gap="16" :row-gap="16" class="mt16">
                <a-grid-item :span="{ xs: 24, lg: 10 }">
                  <div class="panel panel-fill">
                    <div class="panel-head">
                      <span class="panel-title">数据表占用</span>
                      <span class="panel-tag">{{ sysInfo.env.database.sizeText }} · {{ sysInfo.env.database.tables }} 表</span>
                    </div>
                    <Chart :options="tablePieOption" height="240px" />
                    <div class="pie-legend">
                      <span v-for="t in topTables" :key="t.name" class="pie-legend-item">
                        <i class="pie-dot" :style="{ background: t.color }" />
                        {{ t.label }}
                        <em>{{ t.sizeText }}</em>
                      </span>
                    </div>
                  </div>
                </a-grid-item>

                <a-grid-item :span="{ xs: 24, lg: 14 }">
                  <div class="panel panel-fill">
                    <div class="panel-head">
                      <span class="panel-title">环境版本</span>
                      <a-tag :color="sysInfo.env.extensions.healthy ? 'green' : 'red'" size="small">
                        {{ sysInfo.env.extensions.healthy ? '依赖完整' : '缺少必需扩展' }}
                      </a-tag>
                    </div>

                    <div class="env-cards">
                      <div class="env-card">
                        <span class="env-card-label">PHP</span>
                        <span class="env-card-value">{{ sysInfo.env.php.version }}</span>
                        <span class="env-card-sub">{{ sysInfo.env.php.sapi }}</span>
                      </div>
                      <div class="env-card">
                        <span class="env-card-label">MySQL</span>
                        <span class="env-card-value">{{ sysInfo.env.database.version || '-' }}</span>
                        <span class="env-card-sub">{{ sysInfo.env.database.charset }}</span>
                      </div>
                      <div class="env-card">
                        <span class="env-card-label">{{ sysInfo.env.framework.name }}</span>
                        <span class="env-card-value">{{ sysInfo.env.framework.version }}</span>
                        <span class="env-card-sub">框架</span>
                      </div>
                      <div class="env-card">
                        <span class="env-card-label">Web 服务器</span>
                        <span class="env-card-value is-small">{{ sysInfo.env.webServer }}</span>
                        <span class="env-card-sub">SAPI {{ sysInfo.env.php.sapi }}</span>
                      </div>
                    </div>

                    <div class="ext-block">
                      <div class="ext-line">
                        <span class="ext-title">必需</span>
                        <span class="ext-tags">
                          <a-tag v-for="e in sysInfo.env.extensions.required" :key="e.name" color="green" size="small">{{ e.name }}</a-tag>
                          <a-tag v-for="e in sysInfo.env.extensions.requiredMissing" :key="e.name" color="red" size="small">{{ e.name }} 缺失</a-tag>
                        </span>
                      </div>
                      <div class="ext-line">
                        <span class="ext-title">推荐</span>
                        <span class="ext-tags">
                          <a-tag v-for="e in sysInfo.env.extensions.recommended" :key="e.name" size="small">{{ e.name }}</a-tag>
                          <a-tag v-for="e in sysInfo.env.extensions.recommendedMissing" :key="e.name" color="orange" size="small">{{ e.name }} 未装</a-tag>
                        </span>
                      </div>
                    </div>

                    <div class="limit-row">
                      <span class="limit-item"><em>memory_limit</em>{{ sysInfo.env.php.limits.memory_limit }}</span>
                      <span class="limit-item"><em>max_execution</em>{{ sysInfo.env.php.limits.max_execution_time }}s</span>
                      <span class="limit-item"><em>upload_max</em>{{ sysInfo.env.php.limits.upload_max_filesize }}</span>
                      <span class="limit-item"><em>post_max</em>{{ sysInfo.env.php.limits.post_max_size }}</span>
                    </div>
                  </div>
                </a-grid-item>
              </a-grid>

              <!-- ===== 定时任务 ===== -->
              <div class="panel mt16">
                <div class="panel-head">
                  <span class="panel-title">定时任务</span>
                  <a-tag :color="sysInfo.cronHealthy ? 'green' : 'orange'" size="small">
                    {{ sysInfo.cronHealthy ? '全部运行正常' : '有任务超时未跑' }}
                  </a-tag>
                </div>

                <div class="cron-grid">
                  <div v-for="c in sysInfo.cron" :key="c.task" class="cron-card" :class="'is-' + c.status">
                    <div class="cron-card-head">
                      <span class="cron-card-label">{{ c.label }}</span>
                      <a-tag :color="cronColor(c.status)" size="small">{{ cronText(c.status) }}</a-tag>
                    </div>
                    <div class="cron-card-cmd-row">
                      <code class="cron-card-cmd">{{ c.command }}</code>
                      <a-button type="text" size="mini" @click="copyText(c.copyCommand)">复制命令</a-button>
                    </div>
                    <div class="cron-card-desc">{{ c.desc }}</div>
                    <div class="cron-card-foot">
                      <span class="cron-card-cron">周期 {{ c.cron }}</span>
                      <span class="cron-card-ago">{{ c.lastAgo ? c.lastAgo + '前' : '无记录' }}</span>
                    </div>
                  </div>
                </div>

                <p class="cron-help">
                  宝塔「计划任务 → Shell 脚本」：只需添加一条 <code>* * * * *</code> 任务，粘贴下方统一调度命令；
                  具体任务由 <code>schedule:run</code> 按时间自动执行
                  （已包含 cd 站点目录与日志重定向）。
                </p>

                <a-alert v-if="!sysInfo.cronHealthy" type="warning" class="mt16">
                  有定时任务超过预计间隔未执行。若刚部署，请到宝塔「计划任务」确认已添加对应脚本；
                  长期不跑会导致订单状态不同步、日志堆积、通知发不出去。
                </a-alert>
              </div>
            </div>
            </a-spin>
          </a-tab-pane>
        </a-tabs>

        <div class="setting-footer">
          <a-space>
            <a-button type="outline" @click="load">重置</a-button>
            <a-button
              v-if="canEditCurrent"
              type="primary"
              :loading="saving"
              :disabled="tab === 'notify' && !notifyLoaded"
              @click="saveCurrent"
            >保存当前页</a-button>
          </a-space>
        </div>
      </a-spin>
    </a-card>

    <!-- ==================== 更新错误 ==================== -->
    <a-modal
      v-model:visible="updateErrorVisible"
      title="检查更新失败"
      :width="640"
      :footer="false"
    >
      <pre class="update-error-text">{{ updateInfo.error }}</pre>
      <div class="update-actions">
        <a-button type="outline" @click="updateErrorVisible = false">关闭</a-button>
      </div>
    </a-modal>

    <!-- ==================== 在线更新 ==================== -->
    <a-modal
      v-model:visible="updateModalVisible"
      title="在线更新"
      :width="680"
      :footer="false"
      :mask-closable="!updating"
      :closable="!updating"
    >
      <div v-if="updateResult" class="update-result">
        <a-result
          status="success"
          :title="`已升级到 v${updateResult.version}`"
          :subtitle="`原版本 v${updateResult.previous}`"
        />
        <a-alert
          v-if="updateResult.sql_warnings?.length"
          type="warning"
          class="mb16"
          :title="`有 ${updateResult.sql_warnings.length} 个数据库脚本未执行成功，请检查`"
        >
          <div v-for="(w, i) in updateResult.sql_warnings" :key="i" class="update-warning">{{ w }}</div>
        </a-alert>
        <div class="update-actions">
          <a-button type="primary" @click="refreshPage">刷新页面</a-button>
          <a-button v-if="updateResult.backup" type="outline" @click="confirmRollback">回滚到 v{{ updateResult.backup.version }}</a-button>
        </div>
      </div>

      <div v-else-if="updateInfo.latest">
        <div class="update-compare">
          <span>v{{ updateInfo.current }}</span>
          <span class="update-arrow">→</span>
          <b>v{{ updateInfo.latest.version }}</b>
          <a-tag v-if="updateInfo.latest.channel" size="small" color="arcoblue">{{ updateInfo.latest.channel }}</a-tag>
        </div>
        <div class="update-meta">
          <span v-if="updateInfo.latest.released_at">发布：{{ updateInfo.latest.released_at }}</span>
          <span v-if="updateInfo.latest.size">包大小：{{ fmtBytes(updateInfo.latest.size) }}</span>
        </div>
        <a-alert type="warning" class="mb16">
          升级期间 C 端下单/支付接口会短暂维护。系统会先备份当前代码和数据库，
          并执行更新包内 <code>database/update_*.sql</code>；失败时可在升级记录/备份中回滚。
        </a-alert>
        <div class="update-notes">
          <div class="update-notes-title">更新内容</div>
          <ChangelogText :text="updateInfo.latest.changelog || '本次更新未提供说明'" />
        </div>
        <div class="update-actions">
          <a-button type="outline" :disabled="updating" @click="updateModalVisible = false">取消</a-button>
          <a-button type="primary" :loading="updating" @click="doUpgrade">
            {{ updating ? '正在升级，请勿关闭页面…' : '立即更新' }}
          </a-button>
        </div>
      </div>

      <a-empty v-else description="暂无可更新的版本" />
    </a-modal>

    <a-drawer
      v-model:visible="changelogVisible"
      title="更新日志"
      :width="680"
      :footer="false"
      unmount-on-close
    >
      <div v-if="changelogList.length" class="changelog-drawer">
        <div class="changelog-drawer-hint">
          共 {{ changelogList.length }} 个版本，当前版本 v{{ updateInfo.current || '—' }}
        </div>
        <div class="changelog-list">
          <div v-for="item in changelogList" :key="item.version" class="changelog-item">
            <div class="changelog-head">
              <b>v{{ item.version }}</b>
              <span v-if="item.released_at">{{ item.released_at }}</span>
              <a-tag v-if="item.version === updateInfo.current" size="small" color="arcoblue">当前版本</a-tag>
            </div>
            <ChangelogText :text="item.changelog || '暂无说明'" />
          </div>
        </div>
      </div>
      <a-empty v-else description="暂无更新日志" />
    </a-drawer>

    <!-- 企业微信应用消息记录 -->
    <a-modal v-model:visible="wecomMessagesVisible" title="企业微信应用消息" :footer="false" :width="760" unmount-on-close>
      <a-space class="mb12">
        <a-select v-model="wecomMsgStatus" style="width: 120px" placeholder="发送状态" allow-clear @change="loadWecomMessages">
          <a-option :value="0">待发送</a-option>
          <a-option :value="1">成功</a-option>
          <a-option :value="2">失败</a-option>
        </a-select>
        <a-button type="outline" @click="loadWecomMessages">刷新</a-button>
      </a-space>
      <a-table
        :data="wecomMessages"
        :loading="wecomMessagesLoading"
        :pagination="{ total: wecomMsgTotal, current: wecomMsgPage, pageSize: 20, showTotal: true }"
        row-key="id"
        size="small"
        :bordered="false"
        @page-change="onWecomMsgPage"
      >
        <template #columns>
          <a-table-column title="时间" data-index="created_at" :width="145" />
          <a-table-column title="员工" :width="100">
            <template #cell="{ record }">{{ record.admin_name || '—' }}</template>
          </a-table-column>
          <a-table-column title="事件/标题" :width="260">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.title }}</div>
              <div class="cell-sub">{{ record.event }}</div>
            </template>
          </a-table-column>
          <a-table-column title="状态" :width="80">
            <template #cell="{ record }">
              <a-tag :color="record.status === 1 ? 'green' : record.status === 2 ? 'red' : 'gray'" size="small">
                {{ record.status === 1 ? '成功' : record.status === 2 ? '失败' : '待发' }}
              </a-tag>
            </template>
          </a-table-column>
          <a-table-column title="错误" :width="160">
            <template #cell="{ record }">
              <a-tooltip v-if="record.error" :content="record.error">
                <span class="cell-sub">{{ record.error.slice(0, 24) }}</span>
              </a-tooltip>
              <span v-else>—</span>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-modal>

    <!-- 企微标签库 -->
    <a-modal
      v-model:visible="wecomTagLibraryVisible"
      title="企微标签库"
      :footer="false"
      :width="780"
      unmount-on-close
    >
      <div class="tag-lib-toolbar">
        <a-input
          v-model="wecomTagLibraryKeyword"
          placeholder="搜索分组 / 标签 / 本地名称"
          allow-clear
          style="width: 240px"
        />
        <a-space>
          <span class="cell-sub">
            共 {{ wecomTagLibraryMeta.tags || 0 }} 个，已映射 {{ wecomTagLibraryMeta.mapped || 0 }} 个
          </span>
          <a-button type="outline" :loading="wecomTagLibraryLoading" @click="refreshWecomTagLibrary">
            从企微刷新
          </a-button>
        </a-space>
      </div>
      <a-table
        :data="filteredWecomTagLibrary"
        :loading="wecomTagLibraryLoading"
        :pagination="{ pageSize: 10, showTotal: true }"
        row-key="wecom_tag_id"
        :bordered="false"
        size="small"
        :scroll="{ x: 700 }"
      >
        <template #columns>
          <a-table-column title="分组" data-index="group_name" :width="140" />
          <a-table-column title="企微标签" data-index="name" :width="180" />
          <a-table-column title="本地名称" data-index="local_tag" :width="180" />
          <a-table-column title="使用客户" data-index="customer_count" :width="90" align="center" />
          <a-table-column title="状态" :width="90" align="center">
            <template #cell="{ record }">
              <a-tag :color="record.status === 1 ? 'green' : 'gray'" size="small">
                {{ record.status === 1 ? '已映射' : '未映射' }}
              </a-tag>
            </template>
          </a-table-column>
        </template>
      </a-table>
      <div class="inline-hint" style="margin-top: 12px">
        这里只展示企微标签库和本地映射，不会修改客户标签；客户标签请在客户详情或侧边栏里修改。
      </div>
    </a-modal>

    <!-- 企业微信成员同步 / 绑定 -->
    <a-modal
      v-model:visible="wecomMembersVisible"
      title="企业微信成员"
      :width="780"
      :footer="false"
      unmount-on-close
    >
      <a-spin :loading="wecomMembersLoading" style="width: 100%">
        <div class="wecom-members-tip">
          成员来自企业微信通讯录（需在自建应用「可见范围」内）。绑定后该员工可扫码登录、接收企微通知。
        </div>
        <a-table
          :data="wecomMembers"
          :pagination="{ pageSize: 10 }"
          row-key="userid"
          :bordered="false"
          size="small"
        >
          <template #columns>
            <a-table-column title="成员" :width="220">
              <template #cell="{ record }">
                <div class="cell-title">{{ record.name || record.userid }}</div>
                <div class="cell-sub">{{ record.userid }}</div>
              </template>
            </a-table-column>
            <a-table-column title="状态" :width="90">
              <template #cell="{ record }">
                <a-tag :color="record.status === 1 ? 'green' : 'gray'" size="small">
                  {{ record.status === 1 ? '已激活' : '未激活' }}
                </a-tag>
              </template>
            </a-table-column>
            <a-table-column title="已绑定账户" :width="200">
              <template #cell="{ record }">
                <template v-if="record.bound_admin">
                  <div class="cell-title">{{ record.bound_admin.name || record.bound_admin.username }}</div>
                  <div class="cell-sub">{{ record.bound_admin.username }}</div>
                </template>
                <span v-else class="cell-sub">未绑定</span>
              </template>
            </a-table-column>
            <a-table-column title="操作" :width="240">
              <template #cell="{ record }">
                <template v-if="record.bound_admin">
                  <a-button
                    v-if="perm.has('admin.write')"
                    type="text"
                    size="mini"
                    status="danger"
                    @click="unbindWecomMember(record)"
                  >
                    解绑
                  </a-button>
                </template>
                <template v-else-if="perm.has('admin.write')">
                  <a-select
                    v-model="wecomBindChoice[record.userid]"
                    size="small"
                    placeholder="选择后台账户"
                    :style="{ width: '130px', marginRight: '6px' }"
                    allow-search
                  >
                    <a-option
                      v-for="a in wecomAdminOptions"
                      :key="a.id"
                      :value="a.id"
                      :label="a.name || a.username"
                    />
                  </a-select>
                  <a-button
                    type="text"
                    size="mini"
                    :disabled="!wecomBindChoice[record.userid]"
                    @click="bindWecomMember(record)"
                  >
                    绑定
                  </a-button>
                </template>
                <span v-else class="cell-sub">无绑定权限</span>
              </template>
            </a-table-column>
          </template>
        </a-table>
      </a-spin>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import axios from 'axios';
  import ChangelogText from '@/components/changelog-text/index.vue';
  import { writeClipboard } from '@/utils/clipboard';
  import { getSettings, saveSettings } from '@/api/channel';
  import usePermission from '@/hooks/permission';
  import { useBrandStore } from '@/store/modules/brand';
  import { useUserStore } from '@/store';
  import { getToken } from '@/utils/auth';

  const perm = usePermission();
  const brandStore = useBrandStore();
  const userStore = useUserStore();
  /** 设置页每个 Tab 对应的细分权限；setting.write 为旧版权限，仍然代表全部 */
  const tabPermission: Record<string, string> = {
    site: 'setting.site',
    api: 'setting.api',
    pay: 'setting.pay',
    wechat: 'setting.wechat',
    wecom: 'setting.wecom',
    risk: 'setting.risk',
    security: 'setting.security',
    storage: 'setting.storage',
    cleanup: 'setting.cleanup',
    notify: 'notify.admin',
  };
  const canViewTab = (key: string) => {
    // 关于/通知是独立权限，不能被 setting.view 或 setting.write 顺带打开
    if (key === 'about') return perm.has('system.info') || perm.has('system.update');
    if (key === 'notify') return perm.has('notify.admin');
    if (perm.has('setting.view') || perm.has('setting.write')) return true;
    const need = tabPermission[key];
    return !!need && perm.has(need);
  };
  const tab = ref(
    ['site', 'api', 'pay', 'wechat', 'wecom', 'risk', 'security', 'storage', 'cleanup', 'notify', 'about'].find(canViewTab) || 'about'
  );
  const canEditCurrent = computed(() => {
    if (tab.value === 'about') return false;
    const need = tabPermission[tab.value];
    return perm.has('setting.write') || (!!need && perm.has(need));
  });
  const showReadonly = computed(() => canViewTab(tab.value) && tab.value !== 'about' && !canEditCurrent.value);

  const loading = ref(true);
  const saving = ref(false);
  const testing = ref(false);
  const apiSecretVisible = ref(false);
  const apiSecretLoading = ref(false);

  const form = reactive<Record<string, any>>({
    site_url: '', site_name: '', site_logo: '', site_contact: '',
    site_service_qr: '', h5_notice: '', h5_footer: '', h5_slogan: '', site_icp: '',
    // 材料示例图（三照全站统一 + 自定义照片的系统默认）
    photo_demo: { front: '', back: '', hand: '', custom: '' } as Record<string, string>,
  });

  /** 材料示例图字段（顺序与 C 端下单页一致） */
  const PHOTO_DEMO_FIELDS = [
    { key: 'front', label: '身份证人像面' },
    { key: 'back', label: '身份证国徽面' },
    { key: 'hand', label: '自拍半身照' },
    { key: 'custom', label: '自定义照片（默认）' },
  ];
  const api = reactive<Record<string, any>>({
    enabled: false, base_url: '', uid: '', secret_key: '', sign_type: 'hmac-sha256', timeout: 20,
  });
  const sms = reactive<Record<string, any>>({
    provider: 'apizes', sign_name: '', template_code: '',
    code_length: 6, expire_seconds: 300, daily_limit: 5,
    ip_daily_limit: 20, daily_total_limit: 500,
  });
  /** 查单短信验证：开启后 C 端需先验证手机号，验证一次可长期免验证码 */
  const queryCfg = reactive<Record<string, any>>({
    enabled: false,
    token_days: 30,
  });
  /** 聚美智数物流轨迹订阅 */
  const expressSub = reactive<Record<string, any>>({
    enabled: false,
    app_id: '',
    app_secret: '',
    base_url: 'https://api.jumdata.com',
    mobile_mode: 'last4',
  });
  const ai = reactive<Record<string, any>>({
    enabled: false, base_url: '', api_key: '', model: '', format: 'chat', timeout: 30,
    reasoning_mode: 'auto',
    max_tokens: 0,
    h5_enabled: false,
    h5_greeting: '告诉我你的预算、主要用途和收货地，我帮你筛 1-3 张合适的卡。',
    h5_daily_limit: 200,
    h5_ip_daily_limit: 30,
    h5_max_turns: 10,
    h5_max_products: 3,
  });
  const addr = reactive<Record<string, any>>({
    enabled: false, mode: 'rule_first', baidu_api_key: '', baidu_secret_key: '',
    timeout: 5, daily_limit: 0, fallback_rules: true,
  });
  const addrTestText = ref('张三 13800138000 湖南省长沙市岳麓区xx小区1栋101');
  const addrTesting = ref(false);
  const addrTestMsg = ref('');
  const addrTestOk = ref(true);
  const expressCallbackUrl = computed(() => {
    const base = String(form.site_url || window.location.origin).replace(/\/+$/, '');
    return `${base}/callback/logistics/jumdata`;
  });
  const aiTesting = ref(false);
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

  const wechatCfg = reactive({
    app_id: '',
    app_secret: '',
    share_enabled: false,
    share_title: '',
    share_desc: '',
    share_image: '',
  });

  const wecomCfg = reactive({
    enabled: false,
    corp_id: '',
    agent_id: '',
    app_secret: '',
    callback_token: '',
    encoding_aes_key: '',
    trusted_domain: '',
    oauth_enabled: true,
    app_message_enabled: true,
    contact_enabled: false,
    force_service_qr: false,
    sidebar_enabled: true,
    auto_link_enabled: true,
    attribution_mode: 'combined',
    tag_sync_enabled: false,
    message_retention_days: 180,
  });
  const wecomTesting = ref(false);
  const wecomRetrying = ref(false);
  const wecomTagLibraryVisible = ref(false);
  const wecomTagLibraryLoading = ref(false);
  const wecomTagLibrary = ref<any[]>([]);
  const wecomTagLibraryMeta = ref<any>({});
  const wecomTagLibraryKeyword = ref('');
  const filteredWecomTagLibrary = computed(() => {
    const keyword = wecomTagLibraryKeyword.value.trim().toLowerCase();
    if (keyword === '') return wecomTagLibrary.value;
    return wecomTagLibrary.value.filter((row: any) =>
      [row.group_name, row.name, row.local_tag]
        .some((v) => String(v || '').toLowerCase().includes(keyword))
    );
  });
  const wecomCustomerSyncing = ref(false);
  const wecomMembersVisible = ref(false);
  const wecomMembersLoading = ref(false);
  const wecomMembers = ref<any[]>([]);
  const wecomBindChoice = reactive<Record<string, number | undefined>>({});
  const wecomAdminOptions = ref<Array<{ id: number; username: string; name: string }>>([]);
  const wecomMessagesVisible = ref(false);
  const wecomMessagesLoading = ref(false);
  const wecomMessages = ref<any[]>([]);
  const wecomMsgTotal = ref(0);
  const wecomMsgPage = ref(1);
  const wecomMsgStatus = ref<number | undefined>();

  const wecomCallbackUrl = computed(() => {
    const domain = String(wecomCfg.trusted_domain || '').trim().replace(/^https?:\/\//i, '').replace(/\/+$/, '');
    const base = domain ? `https://${domain}` : String(form.site_url || '').replace(/\/+$/, '');
    return `${base}/callback/wecom`;
  });

  const pay = reactive<Record<string, any>>({
    // 未支付订单的支付窗口（分钟）
    order_timeout_minutes: 15,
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
      app_secret: '',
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

  /* ---------------- 关于系统（仪表盘） ---------------- */
  /**
   * 软件产品名（固定值，不读配置）
   *
   * 「关于系统」展示的是**软件本身**的版本信息，
   * 与 settings.site_name（站长自己的店铺品牌）是两个不同概念：
   *   site_name       站长可改的业务品牌，显示在 C 端/侧栏/页脚
   *   SYS_PRODUCT_NAME 本软件的名字，永远显示自己的，不跟随业务配置变化
   */
  const SYS_PRODUCT_NAME = 'HaoTeam OMS';

  const sysInfo = reactive<Record<string, any>>({
    version: { name: '', version: '', release: '', channel: '', siteUrl: '', timezone: '', installedAt: '', installedDays: null, storage: { code: '', label: '' } },
    license: { ok: true, reason: '', message: '', license_no: '', domain: '', expires_at: '', days_left: 0 },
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
    app: { tables: [] },
    cron: [],
    cronHealthy: true,
  });

  const sysLoading = ref(false);

  /** 安装天数文案：0 天显示「今天安装」 */
  const installedDaysText = computed(() => {
    const d = sysInfo.version.installedDays;
    if (d === null || d === undefined || d === '') return '';
    return Number(d) === 0 ? '今天安装' : `已运行 ${Number(d)} 天`;
  });

  /** 授权状态标签 */
  const licenseStatus = computed(() => {
    const lic = sysInfo.license || {};
    if (lic.ok === false) {
      return { text: lic.reason === 'expired' ? '已到期' : '授权异常', color: 'red' };
    }
    if (Number(lic.days_left) <= 30) {
      return { text: '即将到期', color: 'orange' };
    }
    return { text: '正常', color: 'green' };
  });

  /** 复制授权编号 */
  const copyLicenseNo = async () => {
    const no = String(sysInfo.license?.license_no || '');
    if (no === '') return;
    if (await writeClipboard(no)) Message.success('已复制授权编号');
  };

  /** 在线更新（更新源固定为授权中心） */
  const unlocking = ref(false);
  const updateInfo = reactive<Record<string, any>>({
    current: '',
    has_new: false,
    latest: null,
    history: [],
    backup: null,
    message: '',
    error: '',
  });
  const updateChecking = ref(false);
  const updateModalVisible = ref(false);
  const updating = ref(false);
  const updateResult = ref<Record<string, any> | null>(null);
  const changelogVisible = ref(false);
  const updateErrorVisible = ref(false);

  const changelogList = computed(() => {
    const list: Array<Record<string, any>> = [];
    if (updateInfo.latest) list.push(updateInfo.latest);
    for (const item of updateInfo.history || []) {
      if (!list.some((x) => x.version === item.version)) list.push(item);
    }
    return list;
  });

  const refreshPage = () => window.location.reload();

  const loadSystem = async () => {
    sysLoading.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/system/info');
      Object.assign(sysInfo, r.data ?? {});
    } finally {
      sysLoading.value = false;
    }
  };

  /** 检查更新（失败只显示提示，不打断关于系统页） */
  const checkUpdate = async (_force = false) => {
    if (updateChecking.value) return;
    updateChecking.value = true;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/system/updateCheck');
      const d = r.data ?? {};
      Object.assign(updateInfo, {
        current: d.current ?? sysInfo.version.version ?? '',
        has_new: !!d.has_new,
        latest: d.latest ?? null,
        history: Array.isArray(d.history) ? d.history : [],
        backup: d.backup ?? null,
        message: d.message ?? '',
        error: d.error ?? '',
      });
    } catch (e: any) {
      updateInfo.message = '检查更新失败';
      updateInfo.error = e?.msg || e?.message || '未知错误';
      updateInfo.has_new = false;
    } finally {
      updateChecking.value = false;
    }
  };

  const openUpdate = async () => {
    updateResult.value = null;
    if (!updateInfo.latest) await checkUpdate(true);
    if (!updateInfo.latest) {
      Message.warning(updateInfo.message || '暂无可更新的版本');
      return;
    }
    updateModalVisible.value = true;
  };

  const openChangelog = async () => {
    if (!updateInfo.latest && !updateInfo.history.length) await checkUpdate(true);
    changelogVisible.value = true;
  };

  const unlockMaintenance = async () => {
    unlocking.value = true;
    try {
      const r = await axios.post<never, { code: number; msg: string; data: any }>('/admin/system/updateUnlock');
      if (sysInfo.updateLock) Object.assign(sysInfo.updateLock, r.data?.lock ?? { active: false });
      Message.success(r.msg || '维护模式已解除');
    } catch (e: any) {
      Message.error(e?.msg || '解除失败');
    } finally {
      unlocking.value = false;
    }
  };

  const openUpdateError = () => {
    if (!updateInfo.error) return;
    updateErrorVisible.value = true;
  };

  const doUpgrade = async () => {
    if (updating.value) return;
    updating.value = true;
    try {
      const r = await axios.post<never, { code: number; msg: string; data: any }>('/admin/system/updateUpgrade');
      updateResult.value = r.data ?? {};
      Message.success(r.msg || '升级成功');
      await loadSystem();
      await checkUpdate(true);
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '升级失败');
    } finally {
      updating.value = false;
    }
  };

  const confirmRollback = () => {
    const backup = updateInfo.backup || updateResult.value?.backup;
    if (!backup) {
      Message.warning('没有可用的升级前备份');
      return;
    }
    Modal.confirm({
      title: `回滚到 v${backup.version || '上一版本'}？`,
      content: '将恢复升级前的代码和数据库备份。回滚期间请不要产生新订单。',
      okText: '确认回滚',
      cancelText: '取消',
      onOk: async () => {
        try {
          const r = await axios.post<never, { code: number; msg: string; data: any }>('/admin/system/updateRollback');
          const errs = Array.isArray(r.data?.db_errors) ? r.data.db_errors : [];
          if (r.data?.db_restored === false || errs.length) {
            Message.warning(`代码已回滚，但数据库恢复有 ${errs.length || '若干'} 条语句失败，请查看系统日志`);
          } else {
            Message.success(r.msg || '回滚成功');
          }
          setTimeout(() => window.location.reload(), 1200);
        } catch (e: any) {
          Message.error(e?.msg || e?.message || '回滚失败');
        }
      },
    });
  };

  /**
   * 环形仪表配置
   *
   * 用 gauge 而不是 pie：使用率是「当前值 / 满量程」的单值语义，
   * 仪表环的视觉隐喻比饼图更贴切（Arco 官方仪表盘也是这套思路）。
   */
  const gaugeOption = (percent: number, name: string) => {
    const value = Math.max(0, Math.min(100, Number(percent || 0)));
    const color = value >= 90 ? '#F53F3F' : value >= 70 ? '#FF7D00' : '#00B42A';
    return {
      tooltip: {
        confine: true,
        appendToBody: false,
        formatter: () => `${name}：${value}%`,
        backgroundColor: 'rgba(29,33,41,.9)',
        borderWidth: 0,
        padding: [6, 10],
        textStyle: { color: '#fff', fontSize: 12 },
      },
      series: [
        {
          type: 'gauge',
          // 闭合圆环（不用 220/-40 的缺口式）：与右侧饼图视觉统一，
          // 缺口式在卡片里会显得「仪表没画完」
          startAngle: 90,
          endAngle: -270,
          radius: '88%',
          center: ['50%', '50%'],
          min: 0,
          max: 100,
          progress: { show: true, width: 10, roundCap: true, itemStyle: { color } },
          axisLine: { lineStyle: { width: 10, color: [[1, '#F2F3F5']] } },
          pointer: { show: false },
          axisTick: { show: false },
          splitLine: { show: false },
          axisLabel: { show: false },
          anchor: { show: false },
          title: { show: false },
          detail: {
            valueAnimation: true,
            offsetCenter: [0, '2%'],
            formatter: (v: number) => `{v|${v}}{u|%}`,
            rich: {
              v: { fontSize: 26, fontWeight: 600, color: '#1D2129', lineHeight: 32 },
              u: { fontSize: 13, color: '#86909C', padding: [6, 0, 0, 2] },
            },
          },
          data: [{ value }],
        },
      ],
    };
  };

  const memGauge = computed(() => Number(sysInfo.server.memory?.percent ?? 0));
  const diskGauge = computed(() => Number(sysInfo.server.disk?.percent ?? 0));

  /** 负载条宽度：以 CPU 核数为满量程（load=核数 视为 100%） */
  const loadPercent = (v: any) => {
    const cores = Number(sysInfo.server.cpuCores || 1);
    const n = Number(v ?? 0);
    return Math.max(0, Math.min(100, Math.round((n / cores) * 100)));
  };

  /** 数据表占用 TOP 6（其余合并为「其他」） */
  const PIE_COLORS = ['#165DFF', '#00B42A', '#FF7D00', '#722ED1', '#F53F3F', '#14C9C9', '#86909C'];

  interface TableSlice {
    name: string;
    label: string;
    size: number;
    sizeText: string;
    color: string;
  }

  const topTables = computed<TableSlice[]>(() => {
    const all = (sysInfo.app.tables as Array<Record<string, any>>) || [];
    if (!all.length) return [];
    const top: TableSlice[] = all.slice(0, 6).map((t, i) => ({
      name: String(t.name ?? ''),
      label: String(t.label ?? t.name ?? ''),
      size: Number(t.size ?? 0),
      sizeText: String(t.sizeText ?? ''),
      color: PIE_COLORS[i] ?? PIE_COLORS[PIE_COLORS.length - 1],
    }));
    const restSize = all.slice(6).reduce((s, t) => s + Number(t.size || 0), 0);
    if (restSize > 0) {
      top.push({
        name: '__other__',
        label: '其他表',
        size: restSize,
        sizeText: fmtSize(restSize),
        color: PIE_COLORS[6],
      });
    }
    return top;
  });

  const fmtSize = (b: number) => {
    const n = Number(b || 0);
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  };

  /** 数据表占用环形图 */
  const tablePieOption = computed(() => {
    const rows = topTables.value;
    return {
      tooltip: {
        trigger: 'item',
        formatter: '{b}：{d}%',
        confine: true,
        appendToBody: false,
        backgroundColor: 'rgba(29,33,41,.9)',
        borderWidth: 0,
        padding: [6, 10],
        textStyle: { color: '#fff', fontSize: 12 },
        extraCssText: 'border-radius:6px;white-space:nowrap;',
      },
      series: [
        {
          type: 'pie',
          radius: ['52%', '78%'],
          center: ['50%', '50%'],
          avoidLabelOverlap: false,
          itemStyle: { borderColor: '#fff', borderWidth: 2 },
          label: { show: false },
          labelLine: { show: false },
          emphasis: { scaleSize: 6, label: { show: false } },
          data: rows.map((r) => ({
            name: r.label,
            value: Number(r.size || 0),
            itemStyle: { color: r.color },
          })),
        },
      ],
    };
  });

  const cronColor = (status: string) => {
    if (status === 'ok') return 'green';
    if (status === 'stale') return 'red';
    return 'gray';
  };
  const cronText = (status: string) => {
    if (status === 'ok') return '正常';
    if (status === 'stale') return '超时';
    return '无记录';
  };

  /* ---------------- 消息通知 ---------------- */
  /** 元数据：事件目录 / 通道 / 格式 */
  const notifyMeta = reactive<Record<string, any>>({
    events: [], channels: [], formats: [],
  });

  /** 企业微信应用消息通道是否就绪（凭证完整 + 应用消息开关开启） */
  const wecomChannelReady = computed(() =>
    (notifyMeta.channels as Array<Record<string, any>>)
      .some((c) => c.value === 'wecom_app' && !!c.ready)
  );

  /** 全局配置 */
  const notifyCfg = reactive<Record<string, any>>({
    enabled: true,
    webhooks: [] as Array<Record<string, any>>,
    mail: {
      enabled: false, host: '', port: 465, secure: 'ssl',
      username: '', password: '', from_name: '', timeout: 15,
    },
    defaults: {} as Record<string, any>,
    availability: {
      events: {} as Record<string, boolean>,
      channels: {} as Record<string, boolean>,
    },
  });

  const notifySaving = reactive({ saving: false, loading: false });
  /** 只有成功拉到全局通知配置后才允许保存，避免加载失败时用空表单覆盖 */
  const notifyLoaded = ref(false);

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
    notifyLoaded.value = false;
    try {
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/config');
      const d = r.data ?? {};
      if (!notifyMeta.events.length) {
        throw new Error('通知事件目录未加载');
      }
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

      const savedAvail = d.availability ?? {};
      const eventAvail: Record<string, boolean> = {};
      notifyMeta.events.forEach((g: any) => {
        g.items.forEach((e: any) => {
          eventAvail[e.value] = savedAvail.events?.[e.value] !== false;
        });
      });
      const channelAvail: Record<string, boolean> = {};
      (notifyMeta.channels as Array<Record<string, any>>).forEach((ch) => {
        channelAvail[ch.value] = savedAvail.channels?.[ch.value] !== false;
      });
      notifyCfg.availability = { events: eventAvail, channels: channelAvail };
      notifyLoaded.value = true;
    } catch (e: any) {
      notifyLoaded.value = false;
      Message.error(e?.msg || e?.message || '通知配置加载失败，请刷新页面后重试');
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

  const enableAllNotifyEvents = () => {
    notifyMeta.events.forEach((g: any) => {
      g.items.forEach((e: any) => {
        notifyCfg.availability.events[e.value] = true;
      });
    });
  };

  const saveNotify = async () => {
    if (!notifyLoaded.value) {
      Message.warning('通知配置尚未加载成功，请刷新页面后重试');
      return;
    }
    notifySaving.saving = true;
    try {
      await axios.post('/admin/notify/saveConfig', {
        enabled: !!notifyCfg.enabled,
        webhooks: (notifyCfg.webhooks as Array<Record<string, any>>).map((w: Record<string, any>) => ({
          id: w.id, name: w.name, url: w.url, format: w.format,
          shared: !!w.shared, enabled: !!w.enabled,
        })),
        mail: { ...notifyCfg.mail },
        availability: {
          events: { ...notifyCfg.availability.events },
          channels: { ...notifyCfg.availability.channels },
        },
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

  /**
   * 保存清理策略
   *
   * @param silent true 时不弹提示、不重新拉配置（供预览/执行前静默落盘用）
   */
  const saveCleanup = async (silent = false) => {
    savingCleanup.value = true;
    try {
      await axios.post('/admin/cleanup/saveConfig', {
        auto_enabled: cleanupCfg.auto_enabled,
        batch_limit: cleanupCfg.batch_limit,
        policies: cleanupPolicy,
        photo: cleanupCfg.photo,
        orphan: cleanupCfg.orphan,
      });
      if (!silent) {
        Message.success('清理策略已保存');
        await loadCleanup();
      }
    } finally {
      savingCleanup.value = false;
    }
  };

  const doPreview = async () => {
    previewing.value = true;
    // 先把页面上的开关/天数落盘，否则预览用的是旧配置
    await saveCleanup(true);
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

  /**
   * 图片清理：单类预览 / 执行
   *
   * scope=photo 材料照片、scope=orphan 孤儿文件；dry_run=true 只统计不删。
   * 未启用时后端返回 skipped，这里提示先去打开开关，避免「点了没反应」。
   */
  const photoBusy = ref('');
  const runPhotoScope = async (scope: 'photo' | 'orphan', dryRun: boolean) => {
    const label = scope === 'photo' ? '材料照片' : '孤儿文件';

    const doIt = async () => {
      const key = `${scope}-${dryRun ? 'preview' : 'run'}`;
      photoBusy.value = key;
      try {
        // 同上：静默保存，避免「开关已开但没保存 → 提示未启用」
        await saveCleanup(true);
        const r = await axios.post<never, { code: number; data: any }>('/admin/cleanup/run', {
          scope,
          dry_run: dryRun,
        });
        const d = r.data ?? {};
        if (d.skipped?.[scope]) {
          Message.warning(`${label}清理未启用，请先打开「启用」开关并保存`);
          return;
        }
        const size = d.freed_bytes ? `，释放 ${fmtBytes(d.freed_bytes)}` : '';
        if (dryRun) {
          Message.info(`${label}可清理 ${d.deleted ?? 0} 项${size}（未删除）`);
        } else {
          Message.success(`${label}已清理 ${d.deleted ?? 0} 项${size}`);
          previewData.value = null;
          await loadCleanup();
          await loadCleanupLogs();
        }
      } finally {
        photoBusy.value = '';
      }
    };

    if (dryRun) {
      await doIt();
      return;
    }
    Modal.confirm({
      title: `确认清理${label}？`,
      content: '删除后不可恢复。建议先点「预览/扫描」确认数量。',
      okText: '确认清理',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: doIt,
    });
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
          await saveCleanup(true);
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
    if (await writeClipboard(t)) Message.success('已复制');
    else Message.warning('复制失败，请手动复制');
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

  const authCfg = reactive({
    session_ttl_hours: 24,
    remember_enabled: true,
    remember_days: 7,
    remember_default: false,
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
    apiSecretVisible.value = false;
    try {
      const res = await getSettings();
      const d = res.data ?? {};
      ['site_url', 'site_name', 'site_logo', 'site_contact', 'site_service_qr', 'h5_notice', 'h5_footer', 'h5_slogan', 'site_icp']
        .forEach((k) => { form[k] = d[k] ?? ''; });
      // 材料示例图（后端已与默认值合并，三照一定有值）
      if (d.photo_demo) {
        ['front', 'back', 'hand', 'custom'].forEach((k) => {
          form.photo_demo[k] = String(d.photo_demo[k] ?? '');
        });
      }
      if (d.apizes_config) Object.assign(api, d.apizes_config);
      if (d.ai_config) Object.assign(ai, d.ai_config);
      if (d.address_parse_config) Object.assign(addr, d.address_parse_config);
      if (d.sms_config) Object.assign(sms, d.sms_config);
      if (d.express_subscribe_config) Object.assign(expressSub, d.express_subscribe_config);
      if (d.order_query_config) Object.assign(queryCfg, d.order_query_config);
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
      if (d.auth_config) {
        ['session_ttl_hours', 'remember_enabled', 'remember_days', 'remember_default']
          .forEach((k) => {
            if (d.auth_config[k] !== undefined) {
              (authCfg as Record<string, any>)[k] = d.auth_config[k];
            }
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
        pay.order_timeout_minutes = Number(pc.order_timeout_minutes ?? 15);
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
      if (d.wechat_config) {
        ['app_id', 'app_secret', 'share_enabled', 'share_title', 'share_desc', 'share_image']
          .forEach((k) => {
            if (d.wechat_config[k] !== undefined) {
              (wechatCfg as Record<string, any>)[k] = d.wechat_config[k];
            }
          });
      }
      if (d.wecom_config) {
        Object.keys(wecomCfg).forEach((k) => {
          if (d.wecom_config[k] !== undefined) {
            (wecomCfg as Record<string, any>)[k] = d.wecom_config[k];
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

  /** 材料示例图上传（写进 form.photo_demo[字段]） */
  const uploadPhotoDemo = (field: string, opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    doUpload(file)
      .then((url) => {
        form.photo_demo[field] = url;
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };

  /**
   * 查看 ApiZes 密钥
   *
   * 列表接口只返回固定掩码，避免密钥随手出现在屏幕/截图里。
   * 点「查看」时单独向后端换取明文，后端校验设置写权限并记审计。
   */
  const toggleApiSecret = async () => {
    if (apiSecretVisible.value) {
      apiSecretVisible.value = false;
      return;
    }
    if (api.secret_key === '********') {
      apiSecretLoading.value = true;
      try {
        const res = await axios.post('/admin/setting/secret', {
          key: 'apizes_config',
          path: ['secret_key'],
        });
        api.secret_key = (res.data as any)?.value ?? '';
      } finally {
        apiSecretLoading.value = false;
      }
    }
    apiSecretVisible.value = true;
  };

  const testApiZes = async () => {
    testing.value = true;
    try {
      // 先保存再测，保证测试用的是最新配置
      await saveSettings({ apizes_config: { ...api } });
      const res = await axios.post('/admin/setting/testApizes');
      // 拦截器已把 {code,msg,data} 信封返回，不能再取一层 .data
      const d = res.data;
      if (d?.ok) Message.success(d.msg);
      else Message.error(d?.msg ?? '连接失败');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '连接失败');
    } finally {
      testing.value = false;
    }
  };

  /** 测试地址识别：先保存配置，再用示例文本调用 */
  const testAddressParse = async () => {
    addrTesting.value = true;
    addrTestMsg.value = '';
    try {
      await saveSettings({ address_parse_config: { ...addr } });
      const res = await axios.post('/admin/setting/testAddress', { text: addrTestText.value });
      const d = (res.data as any)?.data ?? res.data;
      const r = d?.result ?? {};
      addrTestOk.value = true;
      addrTestMsg.value = [
        r.source ? `来源 ${r.source}` : '',
        [r.province, r.city, r.district].filter(Boolean).join(' / '),
        r.name ? `姓名 ${r.name}` : '',
        r.phone ? `手机 ${r.phone}` : '',
        r.idcard ? '身份证已识别' : (r.idcard_invalid ? '身份证校验失败' : ''),
        d?.baidu_used_today != null ? `今日百度 ${d.baidu_used_today} 次` : '',
      ].filter(Boolean).join(' · ');
      if (r.missing?.length) addrTestMsg.value += ` · 缺失：${r.missing.join(', ')}`;
      Message.success('识别完成');
    } catch (e: any) {
      addrTestOk.value = false;
      addrTestMsg.value = e?.msg || e?.message || '识别失败';
      Message.error(addrTestMsg.value);
    } finally {
      addrTesting.value = false;
    }
  };

  /** 复制企业微信回调地址 */
  const copyWecomCallback = async () => {
    if (await writeClipboard(wecomCallbackUrl.value)) Message.success('已复制回调地址');
  };

  /** 企微客户联系开关变更后刷新「企微客户」菜单状态 */
  const refreshWecomCustomerState = async () => {
    try {
      await userStore.info();
    } catch {
      // 忽略：下次刷新页面会重新拉取
    }
  };

  /** 测试企业微信连接：先保存配置，避免测的是旧凭证 */
  const testWecom = async () => {
    wecomTesting.value = true;
    try {
      await saveSettings({ wecom_config: { ...wecomCfg } });
      await refreshWecomCustomerState();
      const res: any = await axios.post('/admin/wecom/test');
      const d = res?.data ?? {};
      const parts = [
        d.app ? '应用 token 正常' : '',
        d.agent ? `应用连接正常${d.agent_name ? `（${d.agent_name}）` : ''}` : '',
        d.contacts ? '客户联系接口正常' : '',
        d.jsapi ? 'JS-SDK 签名正常' : '',
      ].filter(Boolean);
      Message.success(parts.join('，') || d.message || '连接成功');
      if (d.message && String(d.message).includes('异常')) Message.warning(d.message);
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '连接失败');
    } finally {
      wecomTesting.value = false;
    }
  };

  /** 重放处理失败的回调事件 */
  const retryWecomEvents = async () => {
    wecomRetrying.value = true;
    try {
      const res: any = await axios.post('/admin/wecom/retryEvents', { limit: 50 });
      const d = res?.data ?? {};
      if (Number(d.total ?? 0) === 0) {
        Message.info('没有待重放的失败事件');
      } else {
        Message.success(`重放完成：成功 ${d.ok ?? 0}，失败 ${d.failed ?? 0}`);
      }
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '重放失败');
    } finally {
      wecomRetrying.value = false;
    }
  };

  const openWecomTagLibrary = async () => {
    wecomTagLibraryVisible.value = true;
    await refreshWecomTagLibrary();
  };

  const refreshWecomTagLibrary = async () => {
    wecomTagLibraryLoading.value = true;
    try {
      // 先保存当前表单，避免刚打开「客户联系」但还没保存就去拉标签库
      await saveSettings({ wecom_config: { ...wecomCfg } });
      await refreshWecomCustomerState();
      const res: any = await axios.post('/admin/wecom/syncTags');
      const d = res?.data ?? {};
      wecomTagLibrary.value = Array.isArray(d.list) ? d.list : [];
      wecomTagLibraryMeta.value = {
        groups: d.groups ?? 0,
        tags: d.tags ?? 0,
        mapped: d.mapped ?? 0,
      };
      Message.success(`已拉取 ${d.tags ?? 0} 个企微标签，已映射 ${d.mapped ?? 0} 个`);
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '企微标签库拉取失败');
    } finally {
      wecomTagLibraryLoading.value = false;
    }
  };

  const syncWecomCustomers = async () => {
    wecomCustomerSyncing.value = true;
    try {
      await saveSettings({ wecom_config: { ...wecomCfg } });
      await refreshWecomCustomerState();
      const res: any = await axios.post('/admin/wecom/syncCustomers', { limit: 30 });
      const d = res?.data ?? {};
      const tagFailed = Number(d.tag_failed ?? 0);
      const summary = `客户同步：新增 ${d.created ?? 0} / 更新 ${d.updated ?? 0} / 失败 ${d.failed ?? 0} / 跳过 ${d.skipped ?? 0}`
        + (tagFailed > 0 ? ` / 标签失败 ${tagFailed}` : '');
      if (Number(d.failed ?? 0) > 0 || tagFailed > 0) Message.warning(summary);
      else Message.success(summary);
      const msgs = Array.isArray(d.messages) ? d.messages.slice(0, 3) : [];
      if (msgs.length) {
        Message.info({ content: msgs.join('；'), duration: 8000 });
      }
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '客户同步失败');
    } finally {
      wecomCustomerSyncing.value = false;
    }
  };

  /** 打开成员同步弹窗 */
  const openWecomMessages = () => {
    wecomMessagesVisible.value = true;
    wecomMsgPage.value = 1;
    loadWecomMessages();
  };

  const loadWecomMessages = async () => {
    wecomMessagesLoading.value = true;
    try {
      const res: any = await axios.get('/admin/wecom/messages', {
        params: {
          page: wecomMsgPage.value,
          pageSize: 20,
          status: wecomMsgStatus.value ?? undefined,
        },
      });
      wecomMessages.value = res?.data?.list ?? [];
      wecomMsgTotal.value = Number(res?.data?.total ?? 0);
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '消息记录加载失败');
      wecomMessages.value = [];
    } finally {
      wecomMessagesLoading.value = false;
    }
  };

  const onWecomMsgPage = (p: number) => {
    wecomMsgPage.value = p;
    loadWecomMessages();
  };

  const openWecomMembers = async () => {
    wecomMembersVisible.value = true;
    await loadWecomMembers();
    if (perm.has('admin.view') && wecomAdminOptions.value.length === 0) {
      try {
        const all: any[] = [];
        for (let page = 1; page <= 100; page += 1) {
          const res: any = await axios.get('/admin/admin/list', { params: { page, pageSize: 100 } });
          const rows = res?.data?.list ?? [];
          all.push(...rows);
          if (all.length >= Number(res?.data?.total ?? 0) || rows.length < 100) break;
        }
        wecomAdminOptions.value = all.map((a: any) => ({
          id: a.id,
          username: a.username,
          name: a.name,
        }));
      } catch {
        // 无账户查看权限时只展示成员，不提供绑定下拉
      }
    }
  };

  const loadWecomMembers = async () => {
    wecomMembersLoading.value = true;
    try {
      const res: any = await axios.get('/admin/wecom/members');
      wecomMembers.value = res?.data?.list ?? [];
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '成员同步失败');
    } finally {
      wecomMembersLoading.value = false;
    }
  };

  const bindWecomMember = async (row: any) => {
    const adminId = wecomBindChoice[row.userid];
    if (!adminId) {
      Message.warning('请选择后台账户');
      return;
    }
    try {
      await axios.post('/admin/wecom/bind', { admin_id: adminId, wecom_userid: row.userid });
      Message.success('绑定成功');
      delete wecomBindChoice[row.userid];
      await loadWecomMembers();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '绑定失败');
    }
  };

  const unbindWecomMember = async (row: any) => {
    try {
      await axios.post('/admin/wecom/unbind', { admin_id: row.bound_admin.id });
      Message.success('已解绑');
      await loadWecomMembers();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '解绑失败');
    }
  };

  /** 测试 AI 接口：先保存当前表单，再发一条极短消息 */
  const testAi = async () => {
    aiTesting.value = true;
    try {
      await saveSettings({ ai_config: { ...ai } });
      const res = await axios.post('/admin/ai/test');
      const d = (res.data as any)?.data ?? res.data;
      if (d?.ok) {
        const meta = d.meta || {};
        const bits: string[] = [];
        if (meta.had_reasoning) bits.push('识别到推理过程');
        if (meta.reasoning_tokens) bits.push(`推理 ${meta.reasoning_tokens} tokens`);
        if (meta.max_tokens) bits.push(`上限 ${meta.max_tokens} tokens`);
        Message.success(d.msg + (bits.length ? `（${bits.join('，')}）` : ''));
      } else {
        Message.error(d?.msg ?? '连接失败');
      }
    } catch (e: any) {
      const maxTokens = e?.data?.meta?.max_tokens;
      Message.error((e?.message || '连接失败') + (maxTokens ? `（当前上限 ${maxTokens} tokens）` : ''));
    } finally {
      aiTesting.value = false;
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
      // 数据清理也有独立接口（/admin/cleanup/saveConfig）
      if (tab.value === 'cleanup') {
        await saveCleanup(true);
        Message.success('已保存');
        return;
      }

      const payload: Record<string, any> = {};
      if (tab.value === 'site') {
        Object.assign(payload, {
          site_url: form.site_url, site_name: form.site_name, site_logo: form.site_logo,
          site_contact: form.site_contact, site_service_qr: form.site_service_qr,
          h5_notice: form.h5_notice, h5_footer: form.h5_footer, h5_slogan: form.h5_slogan,
          site_icp: form.site_icp,
          photo_demo: { ...form.photo_demo },
        });
      } else if (tab.value === 'api') {
        payload.apizes_config = { ...api };
        payload.ai_config = { ...ai };
        payload.address_parse_config = { ...addr };
        payload.sms_config = { ...sms };
        payload.express_subscribe_config = { ...expressSub };
      } else if (tab.value === 'pay') {
        // methodList 数组 → methods 对象；gateways 直接提交
        const build = (ch: string) => {
          const { methodList, ...rest } = pay[ch];
          const methods: Record<string, boolean> = {};
          (methodList as string[]).forEach((m) => { methods[m] = true; });
          return { ...rest, methods };
        };        payload.pay_config = {
          order_timeout_minutes: Number(pay.order_timeout_minutes || 15),
          gateways: {
            alipay: gatewayOf('alipay'),
            wxpay: gatewayOf('wxpay'),
          },
          alipay: build('alipay'),
          wxpay: build('wxpay'),
          epay: { ...pay.epay },
        };
      } else if (tab.value === 'wechat') {
        payload.wechat_config = { ...wechatCfg };
      } else if (tab.value === 'wecom') {
        payload.wecom_config = { ...wecomCfg };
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
        payload.order_query_config = {
          enabled: !!queryCfg.enabled,
          token_days: Number(queryCfg.token_days || 30),
        };
        payload.auth_config = { ...authCfg };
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
      // 企微客户联系开关变更后立即刷新菜单入口
      if (tab.value === 'wecom') {
        await refreshWecomCustomerState();
      }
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

  /**
   * 阻止浏览器把后台登录账号/密码自动填进配置项。
   *
   * 设置页有大量 appId / appSecret / 密钥输入框，Chrome 会误判成登录表单；
   * 模板里已给密码框加 new-password，这里再兜底处理懒加载 Tab 和后续新增字段。
   */
  let autofillObserver: MutationObserver | null = null;
  const hardenAutofill = () => {
    document.querySelectorAll('.setting-section input').forEach((node) => {
      const input = node as HTMLInputElement;
      if (input.type === 'password') {
        input.setAttribute('autocomplete', 'new-password');
      } else if (['text', 'email', 'tel', 'url'].includes(input.type)) {
        input.setAttribute('autocomplete', 'off');
      }
      input.setAttribute('data-lpignore', 'true');
      input.setAttribute('data-1p-ignore', 'true');
    });
  };

  onMounted(async () => {
    hardenAutofill();
    const root = document.querySelector('.general-card');
    if (root) {
      autofillObserver = new MutationObserver(() => hardenAutofill());
      autofillObserver.observe(root, { childList: true, subtree: true });
    }
    // 只请求当前账号有权限看到的 Tab，避免无权限页面加载时弹 403
    const canNotify = perm.has('notify.admin');
    const canSecurity = canViewTab('security');
    const canStorage = canViewTab('storage');
    const canRisk = canViewTab('risk');
    const canCleanup = canViewTab('cleanup');
    if (canNotify) await loadNotifyMeta();
    await Promise.all([
      canSecurity ? loadCaptchaMeta() : Promise.resolve(),
      canStorage ? loadStorageMeta() : Promise.resolve(),
      canRisk ? loadRiskMeta() : Promise.resolve(),
      canNotify ? loadNotify() : Promise.resolve(),
      canCleanup ? loadCleanup() : Promise.resolve(),
      load(),
    ]);
    if (tab.value === 'about') {
      if (!sysInfo.env.php.version) await loadSystem();
      setTimeout(() => {
        if (tab.value === 'about') checkUpdate();
      }, 250);
    }
  });

  watch(tab, (v) => {
    // 离开接口服务页立即把密钥重新盖住，避免明文长期留在屏幕上
    if (v !== 'api') apiSecretVisible.value = false;
    if (v === 'about') {
      if (!sysInfo.env.php.version) loadSystem();
      // 先让关于系统的统计模块渲染，再后台检查更新；授权中心不可达时不能拖住页面
      setTimeout(() => {
        if (tab.value === 'about') checkUpdate();
      }, 250);
    }
  });

  onBeforeUnmount(() => {
    autofillObserver?.disconnect();
    autofillObserver = null;
  });
</script>

<script lang="ts">
  export default { name: 'SystemSetting' };
</script>

<style scoped lang="less">
  .readonly-alert { margin: 0 0 12px; }
  .ml8 { margin-left: 8px; }
  .ml12 { margin-left: 12px; }
  .wecom-hint {
    margin-left: 10px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .wecom-copy-row {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;

    :deep(.arco-input-wrapper) {
      flex: 1;
      min-width: 0;
    }
  }
  .wecom-members-tip {
    margin-bottom: 12px;
    padding: 8px 12px;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.6;
  }
  .tag-lib-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }
.update-lock-alert { margin-bottom: 12px; }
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

  // 材料示例图：示例图偏大（要看清拍摄要求），说明文字整行放下面
  .img-box.is-photo-demo {
    width: 132px;
    height: 100px;
  }

  .photo-demo-tip {
    margin: 16px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 20px;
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
   * AI 设置里的 C 端分组
   *
   * 外层 setting-section 是浅灰底，这里用白底卡片分组，
   * 避免再用 a-divider 时文字带白底、像浮在灰底上的标签。
   */
  .ai-model-row {
    margin-top: 4px;
  }

  .ai-block {
    padding: 16px 18px;
    margin-top: 18px;
    background: var(--color-bg-2);
    border-radius: 8px;
    :deep(.arco-input-wrapper),
    :deep(.arco-textarea-wrapper),
    :deep(.arco-select-view) {
      background-color: var(--color-fill-1);
    }

    :deep(.arco-form-item) {
      margin-bottom: 18px;
    }

    .hint-line {
      margin-top: 0;
    }
  }

  .ai-block-head {
    margin-bottom: 14px;

    h4 {
      margin: 0;
      color: var(--color-text-1);
      font-weight: 500;
      font-size: 14px;
      line-height: 22px;
    }

    p {
      margin: 4px 0 0;
      color: var(--color-text-3);
      font-size: 12px;
      line-height: 18px;
    }
  }

  /** 密钥输入 + 查看按钮：输入框占满剩余宽度，避免窄列里按钮把输入框挤没 */
  .secret-row {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;

    :deep(.arco-input-wrapper) {
      flex: 1;
      min-width: 0;
    }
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
  // 区块本身已有内边距，这里不再额外加（否则底部多出一截空白）
  .gateway-list {
    padding: 0;
  }

  .gateway-row {
    display: grid;
    grid-template-columns: 120px minmax(0, 1fr);
    gap: 10px 16px;
    padding: 14px 16px;
    margin-bottom: 12px;
    background: #fff;
    border: 1px solid var(--color-border-2);
    border-radius: 10px;

    &:last-child {
      margin-bottom: 0;
    }
  }

  .gateway-head {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding-top: 8px;
  }

  .gateway-info {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .gateway-icon {
    font-size: 20px;
  }

  .gateway-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
  }

  .gateway-label {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .gateway-radios {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    width: 100%;

    :deep(.arco-radio) {
      align-items: flex-start;
      min-height: 58px;
      margin: 0;
      padding: 10px 12px;
      background: #fff;
      border: 1px solid var(--color-border-2);
      border-radius: 8px;
      transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
    }

    :deep(.arco-radio:hover) {
      border-color: rgb(var(--arcoblue-4));
    }

    :deep(.arco-radio-checked) {
      background: rgba(var(--arcoblue-6), 0.05);
      border-color: rgb(var(--arcoblue-6));
      box-shadow: 0 0 0 1px rgba(var(--arcoblue-6), 0.25);
    }

    :deep(.arco-radio-icon) {
      margin-top: 2px;
      flex: 0 0 auto;
    }

    :deep(.arco-radio-text) {
      padding-left: 6px;
      line-height: 1.3;
    }
  }

  .gw-opt {
    display: flex;
    flex-direction: column;
    gap: 3px;
  }

  .gw-opt-title {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
  }

  .gw-opt-desc {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
  }

  .gateway-hint {
    grid-column: 1 / -1;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  @media (max-width: 900px) {
    .gateway-row {
      grid-template-columns: 1fr;
    }

    .gateway-head {
      flex-direction: row;
      align-items: center;
      justify-content: space-between;
      padding-top: 0;
    }

    .gateway-radios {
      grid-template-columns: 1fr;
    }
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
  .cl-table.img-grid .cl-tr { grid-template-columns: 200px 128px 64px minmax(0, 1fr) 132px; }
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
  .nt-channel-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 20px;
    padding: 10px 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    background: var(--color-fill-1);
    border-radius: 6px;

    b {
      color: var(--color-text-1);
      font-weight: 500;
    }
  }

  .nt-webhook-note {
    margin-bottom: 12px;
    padding: 8px 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .nt-avail {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-avail-group {
    padding: 7px 14px;
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 12px;
    background: var(--color-fill-1);
    border-top: 1px solid var(--color-border-2);
  }

  .nt-avail-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-height: 50px;
    padding: 8px 14px;
    border-top: 1px solid var(--color-border-2);
  }

  .nt-avail-name {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;

    b {
      color: var(--color-text-1);
      font-size: 12.5px;
      font-weight: 500;
    }
  }

  .nt-sub {
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 6px;
  }

  .nt-sub-head {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 60px minmax(320px, 1.5fr) 100px;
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
    grid-template-columns: minmax(0, 1fr) 60px minmax(320px, 1.5fr) 100px;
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

  .nt-warn {
    color: rgb(var(--orange-6));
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

  // ===== 关于系统（仪表盘） =====
  .dash-wrap {
    padding-bottom: 4px;
  }

  /**
   * 仪表盘面板
   *
   * 去掉阴影，只留 1px 边框：
   *   页面底色 var(--color-fill-2) #f2f3f5 (gray-2)
   *   border-2 --color-border-2   #e5e6eb (gray-3) 只深一档，在灰底上等于没有
   *   border-3 --color-border-3   #c9cdd4 (gray-4) 深两档，轮廓清晰 ✓
   *
   * 阴影在浅灰底 + 白面板的组合里收益很低（阴影色本身也接近灰底），
   * 反而让多个面板并排时显得脏。纯边框更干净。
   */
  .panel {
    padding: 16px 18px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-3);
    border-radius: 8px;
  }

  /**
   * 撑满所在 grid 单元格
   *
   * a-grid-item 本身是 stretch 的，但内部 .panel 需要显式 height:100%
   * 才会跟随最高那一格；再用 flex 纵向布局把剩余空间分给内容区，
   * 否则「负载与进程」卡片底部会留一片空白。
   */
  .panel-fill {
    display: flex;
    flex-direction: column;
    height: 100%;
  }

  .panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .panel-title {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
  }

  .panel-tag {
    color: var(--color-text-3);
    font-size: 12px;
    font-variant-numeric: tabular-nums;
  }

  /* ---------------- 授权信息 ---------------- */
  .license-panel {
    padding: 16px 18px;
  }

  .license-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 14px;
  }

  .license-grid {
    display: grid;
    grid-template-columns: 1fr 1.6fr 1.2fr 0.8fr;
  }

  .license-item {
    min-width: 0;
    padding: 0 18px;
    border-left: 1px solid var(--color-border-2);
  }

  .license-item:first-child {
    padding-left: 0;
    border-left: none;
  }

  .license-k {
    display: block;
    margin-bottom: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .license-v {
    display: flex;
    align-items: center;
    gap: 4px;
    color: var(--color-text-1);
    font-size: 14px;
    font-weight: 500;
    word-break: break-all;
  }

  .license-mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 13px;
  }

  @media (min-width: 901px) {
    .license-mono {
      white-space: nowrap;
    }
  }

  .lic-warn {
    color: rgb(var(--orange-6));
  }

  .license-msg {
    margin-top: 12px;
    padding: 8px 10px;
    border-radius: 4px;
    background: rgba(var(--red-6), 0.08);
    color: rgb(var(--red-6));
    font-size: 12px;
    line-height: 1.6;
  }

  @media (max-width: 900px) {
    .license-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      row-gap: 14px;
    }
    .license-item:nth-child(odd) {
      padding-left: 0;
      border-left: none;
    }
    .license-item:nth-child(even) {
      padding-left: 16px;
    }
    .license-item:nth-child(n + 3) {
      padding-top: 14px;
      border-top: 1px solid var(--color-border-2);
    }
  }

  /**
   * 版本横幅：浅色底 + 四色三角装饰
   *
   * 放弃整幅渐变（试过三版，紫色/粉色比例怎么调都不对，且铺满大面积色块显得花）。
   * 改为：白底 + 极淡品牌色光晕 + 右侧四个彩色三角形。
   *
   * 设计意图：
   *   - 色彩只作「点缀」，不再承担背景，信息可读性优先
   *   - 四个三角对应 Logo 四色（蓝/绿/紫/粉），呼应品牌但不喧宾夺主
   *   - 三角用 clip-path 画，不需要额外图片资源
   */
  /**
   * 版本横幅：亮蓝渐变
   *
   * 用 Logo 主色（亮蓝 #1D5BFF）的同一色相做深浅渐变，
   * 不用多色混排——之前试过蓝紫粉三段，紫色/粉色比例怎么调都显花。
   *
   * 单色相渐变的好处：色彩统一、不抢内容、白字对比度高。
   */
  .sys-banner {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    overflow: hidden;
    // 右侧留 60px：三角装饰可以伸到文字后面（半透明不影响可读），
    // 但边缘数据不要贴死
    padding: 22px 60px 22px 26px;
    color: #fff;
    // 由深到浅（左深右浅）：深色压在左侧标题区，白字对比更强；右侧渐浅更通透
    background: linear-gradient(100deg, #1d5bff 0%, #2f7bff 58%, #4f8dff 100%);
    border-radius: 8px;

    // 右上角淡光斑：让纯色渐变不显死板，不影响文字
    &::before {
      position: absolute;
      top: -70%;
      right: -6%;
      width: 340px;
      height: 340px;
      content: '';
      background: radial-gradient(circle, rgba(255, 255, 255, 0.18) 0%, transparent 62%);
      pointer-events: none;
    }
  }

  .sys-banner-main,
  .sys-banner-side {
    position: relative;
    z-index: 1;
  }

  .sys-banner-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    font-weight: 600;
    font-size: 20px;
    line-height: 28px;
    letter-spacing: -0.2px;
  }

  .sys-ver {
    display: inline-block;
    padding: 1px 8px;
    color: #fff;
    font-weight: 500;
    font-size: 12px;
    line-height: 20px;
    background: rgba(255, 255, 255, 0.18);
    border-radius: 4px;
  }

  .sys-version-hint {
    color: rgba(255, 255, 255, 0.75);
    font-weight: 400;
    font-size: 12px;
  }

  .sys-update-tag {
    padding: 1px 8px;
    color: #fff;
    font-size: 12px;
    font-weight: 500;
    line-height: 20px;
    background: rgba(255, 255, 255, 0.2);
    border: 1px solid rgba(255, 255, 255, 0.32);
    border-radius: 4px;
  }

  .sys-update-btn,
  .sys-check-btn {
    height: 24px;
    padding: 0 10px;
    font-size: 12px;
    border: 0;
    border-radius: 4px;
  }

  .sys-update-btn {
    color: #2b5cff;
    background: #fff;
  }

  .sys-check-btn {
    color: #fff;
    background: rgba(255, 255, 255, 0.16);
  }

  .sys-changelog-link {
    color: rgba(255, 255, 255, 0.82);
    font-size: 12px;
    font-weight: 400;
    text-decoration: underline;
    cursor: pointer;
  }

  .sys-changelog-btn {
    height: 24px;
    margin-left: 10px;
    padding: 0 9px;
    color: #fff;
    font-size: 12px;
    line-height: 22px;
    background: rgba(255, 255, 255, 0.14);
    border: 1px solid rgba(255, 255, 255, 0.28);
    border-radius: 4px;
  }

  .sys-error-link {
    margin-left: 4px;
    color: #fff;
    text-decoration: underline;
    cursor: pointer;
  }

  .sys-update-hint {
    color: rgba(255, 255, 255, 0.62);
    font-size: 12px;
  }

  .sys-banner-meta {
    margin-top: 6px;
    color: rgba(255, 255, 255, 0.76);
    font-size: 12.5px;
    line-height: 18px;
  }

  .sys-banner-side {
    display: flex;
    gap: 30px;
    flex: 0 0 auto;
  }

  .sys-banner-item {
    display: flex;
    flex-direction: column;
    gap: 3px;
    min-width: 78px;
  }

  .sys-bi-label {
    color: rgba(255, 255, 255, 0.62);
    font-size: 12px;
  }

  .sys-bi-value {
    color: #fff;
    font-weight: 500;
    font-size: 14px;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  /**
   * 四色锐角三角装饰（若隐若现）
   *
   * 关键是「低透明度 + 大尺寸 + 溢出裁切」三件套：
   *   1. 透明度 6%~12% —— 比背景略亮/略暗，只有凑近才看得出
   *   2. 尺寸比横幅大很多，只露出一部分尖角，避免看起来像贴图
   *   3. 横幅 overflow:hidden 自然裁掉超出部分
   *
   * 形状用 clip-path 画锐角（顶点偏一侧，不是对称等腰），更锋利。
   * 再叠 1px 白色内描边强化轮廓，让浅色三角在蓝底上仍可辨识。
   */
  .sys-deco {
    position: absolute;
    inset: 0;
    z-index: 0;
    overflow: hidden;
    pointer-events: none;
  }

  .tri {
    position: absolute;
    display: block;
    // 锐角三角：顶点在右上，底边在左下，形成尖锐的斜角
    clip-path: polygon(100% 0%, 100% 100%, 0% 100%);
  }

  /*
   * 四色选择要点：在亮蓝底上，绿色/紫色/粉色如果饱和度不够会全糊成白色。
   * 用 Logo 原色的高饱和版本，靠「低透明度」实现若隐若现，
   * 而不是靠「降低饱和度」——后者会让四色无差别。
   */
  /*
   * 四色三角装饰：模拟 Logo 的排列方式
   *
   * Logo 里的关系（看图归纳）：
   *   - 四个三角**纵向排列、底部对齐**，不是横向扇形散开
   *   - 蓝色最高最宽，绿色次之居中，紫色与粉色偏右下且更矮
   *   - 彼此有重叠，形成「层叠」而非「平铺」
   *   - 一条白色弧线横穿下半部
   *
   * 这里用等宽梯形感（clip-path 顶点略偏）还原层叠关系，
   * 底部统一对齐在横幅下沿（bottom 为负值让底部超出、被裁切），
   * 看起来像从底部「长出来」的一组三角。
   */
  .tri {
    position: absolute;
    display: block;
    // 顶点偏右上 → 略带倾斜的锐角三角，比对称等腰更接近 Logo 形状
    clip-path: polygon(62% 0%, 100% 100%, 0% 100%);
  }

  .tri-blue {
    bottom: -14px;
    right: 276px;
    width: 150px;
    height: 104px;
    background: rgba(29, 91, 255, 0.3);
    transform: rotate(-5deg);
  }

  .tri-green {
    bottom: -14px;
    right: 206px;
    width: 130px;
    height: 86px;
    background: rgba(62, 207, 142, 0.3);
    transform: rotate(3deg);
  }

  .tri-purple {
    bottom: -14px;
    right: 152px;
    width: 104px;
    height: 66px;
    background: rgba(123, 63, 228, 0.32);
    transform: rotate(-3deg);
  }

  .tri-pink {
    bottom: -14px;
    right: 104px;
    width: 86px;
    height: 52px;
    background: rgba(255, 91, 193, 0.32);
    transform: rotate(4deg);
  }

  // 白色弧线：模拟 Logo 里横穿的那道弧，弱化成装饰
  .sys-deco::after {
    position: absolute;
    right: 10px;
    bottom: 26px;
    width: 320px;
    height: 120px;
    content: '';
    border-bottom: 1.5px solid rgba(255, 255, 255, 0.28);
    border-radius: 0 0 50% 50%;
    transform: rotate(-6deg);
  }

  .gauge-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 180px;
    color: var(--color-text-3);
    font-size: 13px;
  }

  // 负载条
  /**
   * 负载三行
   *
   * 卡片高度由同排的仪表盘决定（约 240px），而三行文字只有 60px。
   * 用 space-around 把三行均匀铺开，避免上下各留一大片空白。
   * 每行自身加高（min-height），进度条也加粗，视觉上才「填得住」。
   */
  .load-rows {
    display: flex;
    flex: 1;
    flex-direction: column;
    justify-content: space-around;
    gap: 6px;
  }

  .load-row {
    display: grid;
    grid-template-columns: 62px minmax(0, 1fr) 52px;
    align-items: center;
    gap: 10px;
    min-height: 34px;
  }

  .load-label {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .load-bar {
    display: block;
    height: 8px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 4px;
  }

  .load-fill {
    display: block;
    height: 100%;
    background: linear-gradient(90deg, #165DFF, #4080FF);
    border-radius: 3px;
    transition: width 0.3s;
  }

  .load-num {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
    text-align: right;
  }

  .mini-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    flex: 0 0 auto;       // 底部统计不参与拉伸，固定在卡片底
    gap: 8px;
    padding-top: 14px;
    margin-top: 14px;
    border-top: 1px solid var(--color-border-2);
  }

  .mini-stat {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .mini-label {
    color: var(--color-text-3);
    font-size: 11.5px;
  }

  .mini-value {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  // 饼图图例
  .pie-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 14px;
    padding-top: 10px;
    margin-top: 6px;
    border-top: 1px solid var(--color-border-2);
  }

  .pie-legend-item {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-2);
    font-size: 12px;

    em {
      color: var(--color-text-3);
      font-style: normal;
      font-variant-numeric: tabular-nums;
    }
  }

  .pie-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 2px;
  }

  // 环境卡片
  .env-cards {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;

    @media (max-width: 1200px) {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  .env-card {
    display: flex;
    flex-direction: column;
    gap: 1px;
    padding: 10px 14px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .env-card-label {
    color: var(--color-text-3);
    font-size: 11.5px;
  }

  .env-card-value {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 16px;
    line-height: 24px;
    font-variant-numeric: tabular-nums;

    &.is-small {
      font-weight: 500;
      font-size: 12.5px;
      line-height: 24px;
      word-break: break-all;
    }
  }

  .env-card-sub {
    color: var(--color-text-3);
    font-size: 11px;
  }

  // 扩展标签
  .ext-block {
    padding-top: 12px;
    margin-top: 12px;
    border-top: 1px solid var(--color-border-2);
  }

  .ext-line {
    display: flex;
    align-items: flex-start;
    gap: 10px;

    & + .ext-line {
      margin-top: 8px;
    }
  }

  .ext-title {
    flex: 0 0 32px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 22px;
  }

  .ext-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    flex: 1;
  }

  // PHP 限制
  .limit-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 20px;
    padding-top: 12px;
    margin-top: 12px;
    border-top: 1px solid var(--color-border-2);
  }

  .limit-item {
    color: var(--color-text-1);
    font-size: 12px;
    font-variant-numeric: tabular-nums;

    em {
      margin-right: 5px;
      color: var(--color-text-3);
      font-style: normal;
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 11.5px;
    }
  }

  // 定时任务卡片：按数量自动铺满整行（当前 3 个任务 → 3 等分，不留下空列）
  .cron-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 12px;
  }

  .cron-card {
    padding: 12px 14px;
    background: var(--color-fill-1);
    border-radius: 6px;
    border-left: 3px solid var(--color-border-2);

    &.is-ok {
      border-left-color: rgb(var(--green-6));
    }

    &.is-stale {
      background: rgba(var(--red-6), 0.04);
      border-left-color: rgb(var(--red-6));
    }
  }

  .cron-card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
  }

  .cron-card-label {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
  }

  .cron-card-cmd-row {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  .cron-card-cmd {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    padding: 4px 8px;
    color: var(--color-text-2);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
    background: var(--color-bg-2);
    border-radius: 4px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .cron-card-desc {
    margin-top: 6px;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 17px;
  }

  .cron-help {
    margin: 10px 0 0;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 18px;

    code {
      padding: 1px 4px;
      border-radius: 3px;
      background: var(--color-fill-2);
    }
  }

  .cron-card-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 8px;
  }

  .cron-card-cron {
    color: var(--color-text-3);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
  }

  .cron-card-ago {
    color: var(--color-text-3);
    font-size: 11.5px;
  }

  /* ==================== 在线更新 ==================== */
  .update-compare {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 8px;
    color: var(--color-text-2);
    font-size: 15px;

    b {
      color: var(--color-text-1);
      font-size: 18px;
    }
  }

  .update-arrow {
    color: var(--color-text-3);
  }

  .update-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 14px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .update-notes-title {
    margin-bottom: 6px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
  }

  .update-changelog,
  .changelog-text,
  .update-error-text {
    max-height: 300px;
    padding: 12px 14px;
    margin: 0;
    overflow: auto;
    color: var(--color-text-2);
    font-family: inherit;
    font-size: 13px;
    line-height: 21px;
    white-space: pre-wrap;
    word-break: break-word;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .update-error-text {
    color: var(--color-text-1);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .update-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 18px;
  }

  .update-warning {
    margin-top: 6px;
    color: var(--color-text-2);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    line-height: 18px;
  }

  .changelog-drawer-hint {
    margin-bottom: 16px;
    padding: 9px 12px;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .changelog-list {
    display: flex;
    flex-direction: column;
    gap: 18px;
  }

  .changelog-item {
    padding-bottom: 14px;
    border-bottom: 1px solid var(--color-border-2);

    &:last-child {
      padding-bottom: 0;
      border-bottom: 0;
    }
  }

  .changelog-head {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 8px;
    color: var(--color-text-3);
    font-size: 12px;

    b {
      color: var(--color-text-1);
      font-size: 14px;
    }
  }

</style>