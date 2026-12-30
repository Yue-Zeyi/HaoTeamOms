<template>
  <div class="container">
    <Breadcrumb :items="['menu.dashboard']" />

    <div class="dash">
      <!-- ==================== 左主区 ==================== -->
      <div class="left-side">
        <!-- 欢迎 + 今日速览 + 趋势 -->
        <div class="panel">
          <div class="banner">
            <div class="banner-left">
              <h2 class="banner-title">{{ greeting }}，{{ userName }}，开始您的工作吧！</h2>
              <p class="banner-sub">{{ todayText }} · 今天也要加油呀</p>
            </div>
            <div class="banner-actions">
              <a-button type="primary" class="act-main" @click="openShop">
                <template #icon><icon-launch /></template>
                打开店铺
              </a-button>
              <a-button class="act-ghost" @click="openShopPromo">
                <template #icon><icon-share-alt /></template>
                推广店铺
              </a-button>
            </div>
          </div>

          <!-- 四格核心数据 -->
          <div class="data-panel">
            <div v-for="d in heroStats" :key="d.label" class="dp-col">
              <span class="dp-icon" :style="{ background: d.bg, color: d.color }">
                <component :is="d.icon" />
              </span>
              <div class="dp-body">
                <div class="dp-label">{{ d.label }}</div>
                <a-tooltip v-if="d.full" :content="d.full" position="top">
                  <div class="dp-value is-short">
                    {{ d.value }}<span v-if="d.suffix" class="dp-suffix">{{ d.suffix }}</span>
                  </div>
                </a-tooltip>
                <div v-else class="dp-value">
                  {{ d.value }}<span v-if="d.suffix" class="dp-suffix">{{ d.suffix }}</span>
                </div>
                <div class="dp-foot" :class="d.trend">
                  <template v-if="d.trend && d.trend !== 'flat'">
                    <icon-arrow-rise v-if="d.trend === 'up'" />
                    <icon-arrow-fall v-else />
                    {{ d.rate }}%
                  </template>
                  <span class="dp-cmp">{{ d.foot }}</span>
                </div>
                <div v-if="d.prev !== undefined" class="dp-prev">
                  昨日 <b>{{ d.prev }}</b>{{ d.suffix || '' }}
                </div>
              </div>
            </div>
          </div>

          <a-divider class="panel-border" />

          <!-- 趋势图 -->
          <div class="chart-head">
            <h3 class="block-title">{{ canOrderFinance ? '订单与收款趋势' : '订单趋势' }}</h3>
            <a-radio-group v-model="trendRange" type="button" size="small">
              <a-radio value="daily">近 30 天</a-radio>
              <a-radio value="monthly">近 12 个月</a-radio>
            </a-radio-group>
          </div>
          <Chart :options="trendOptions" style="height: 272px" />
        </div>

        <!-- 经营数据（维度切换） -->
        <a-card class="general-card mt16" :bordered="false">
          <template #title>
            <div class="period-head">
              <span>数据分析</span>
              <a-radio-group v-model="period" type="button" size="small">
                <a-radio value="total">总数据</a-radio>
                <a-radio value="year">本年度</a-radio>
                <a-radio value="month">本月</a-radio>
                <a-radio value="lastMonth">上月</a-radio>
              </a-radio-group>
            </div>
          </template>
          <template #extra>
            <a-space :size="10" align="center">
              <span class="period-range">{{ periodRange }}</span>
              <a-tag v-if="data.scope === 'own'" size="small" color="orange">我的数据</a-tag>
            </a-space>
          </template>

          <div class="analysis-subhead">
            <b>订单数据</b>
            <span>订单指标与转化链路</span>
          </div>

          <div class="metric-grid">
            <div v-for="m in metricCards" :key="m.label" class="metric-cell">
              <div class="metric-label">{{ m.label }}</div>
              <a-tooltip v-if="m.full" :content="m.full" position="top">
                <div class="metric-value" :class="m.cls">{{ m.value }}</div>
              </a-tooltip>
              <div v-else class="metric-value" :class="m.cls">{{ m.value }}</div>
              <div v-if="m.growth" class="metric-growth" :class="m.growth.trend">
                <icon-arrow-rise v-if="m.growth.trend === 'up'" />
                <icon-arrow-fall v-else-if="m.growth.trend === 'down'" />
                <icon-minus v-else />
                {{ Math.abs(m.growth.rate) }}%
                <span class="mg-cmp">{{ m.growthLabel }}</span>
              </div>
              <div v-else class="metric-sub">{{ m.sub }}</div>
            </div>
          </div>

          <div class="analysis-gap" />

          <div class="funnel-title">
            <span>订单转化链路（上游渠道）</span>
            <span class="funnel-hint">
              支付率=上游已支付/上游下单 · 推送成功率=已推上游/上游已支付 · 发货率=上游发货/已推上游 · 激活率=上游激活/上游发货
            </span>
          </div>
          <div class="funnel-scroll">
          <div class="funnel-row">
            <div v-for="(f, i) in funnelSteps" :key="f.label" class="funnel-col">
              <div class="funnel-box">
                <div class="fb-value">{{ f.count }}</div>
                <div class="fb-label">{{ f.label }}</div>
              </div>
              <div v-if="i < funnelSteps.length - 1" class="funnel-arrow">
                <div class="fa-name">{{ funnelSteps[i + 1].rateLabel }}</div>
                <div class="fa-rate" :class="rateClass(funnelSteps[i + 1].rate)">
                  {{ funnelSteps[i + 1].rate }}%
                </div>
                <icon-arrow-right class="fa-icon" />
              </div>
            </div>
          </div>
          </div>
          <div v-if="cur.local_orders" class="funnel-local">
            本地/设备订单：{{ cur.local_orders }} 单，已发货 {{ cur.local_shipped }} 单，已完成 {{ cur.local_completed }} 单（无上游环节，不计入上方转化率）
          </div>
          <a-divider style="margin: 18px 0 14px" />

          <div v-if="canVisitStats" class="visit-section">
            <div class="visit-section-head">
              <div class="visit-section-title">
                <span>访问数据</span>
                <small>{{ visitHint }}</small>
              </div>
              <a-link @click="visitVisible = true">查看完整统计</a-link>
            </div>
            <div class="visit-kpi-row" :class="{ 'is-loading': visitLoading }">
              <div v-for="v in visitCards" :key="v.label" class="visit-kpi-card">
                <span class="visit-kpi-icon" :style="{ background: v.bg, color: v.color }">
                  <component :is="v.icon" />
                </span>
                <div class="visit-kpi-body">
                  <div class="visit-kpi-label">{{ v.label }}</div>
                  <div class="visit-kpi-value">{{ v.value }}</div>
                  <div class="visit-kpi-sub">{{ v.sub }}</div>
                </div>
              </div>
            </div>

            <div v-if="visitSummary" class="visit-funnel">
              <div class="funnel-title">
                <span>访问转化</span>
                <span class="funnel-hint">浏览率=首页→产品详情 · 意向率=产品→下单 · 成功率=结果页访问/下单页访问</span>
              </div>
              <div class="funnel-scroll">
                <div class="funnel-row">
                  <div v-for="(f, i) in visitFunnel" :key="f.label" class="funnel-col">
                    <div class="funnel-box">
                      <div class="fb-value">{{ f.count }}</div>
                      <div class="fb-label">
                        {{ f.label }}<small v-if="f.payCount !== undefined">（含支付{{ f.payCount }}）</small>
                      </div>
                    </div>
                    <div v-if="i < visitFunnel.length - 1" class="funnel-arrow">
                      <div class="fa-name">{{ visitFunnel[i + 1].rateLabel }}</div>
                      <div class="fa-rate" :class="rateClass(visitFunnel[i + 1].rate)">
                        {{ visitFunnel[i + 1].rateText }}
                      </div>
                      <icon-arrow-right class="fa-icon" />
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>



        </a-card>
      </div>

      <!-- ==================== 右侧栏 ==================== -->
      <div class="right-side">
        <!-- 产品数据 -->
        <div class="panel side-panel">
          <div class="side-head">
            <h3 class="side-title">产品数据</h3>
            <a-link @click="$router.push({ name: 'ProductList' })">产品管理</a-link>
          </div>
          <div class="pd-table">
            <div class="pd-tr is-head">
              <span class="pd-th">类型</span>
              <span class="pd-th">总数</span>
              <span class="pd-th">上架</span>
              <span class="pd-th">下架</span>
            </div>
            <div class="pd-tr">
              <span class="pd-td"><i class="pd-dot sim"></i>号卡</span>
              <span class="pd-td">{{ productStats.sim }}</span>
              <span class="pd-td is-on">{{ productStats.sim_on }}</span>
              <span class="pd-td">{{ productStats.sim_off }}</span>
            </div>
            <div class="pd-tr">
              <span class="pd-td"><i class="pd-dot bb"></i>宽带</span>
              <span class="pd-td">{{ productStats.broadband }}</span>
              <span class="pd-td is-on">{{ productStats.bb_on }}</span>
              <span class="pd-td">{{ productStats.bb_off }}</span>
            </div>
            <div class="pd-tr">
              <span class="pd-td"><i class="pd-dot device"></i>设备</span>
              <span class="pd-td">{{ productStats.device }}</span>
              <span class="pd-td is-on">{{ productStats.device_on }}</span>
              <span class="pd-td">{{ productStats.device_off }}</span>
            </div>
            <div class="pd-tr is-total">
              <span class="pd-td">合计</span>
              <span class="pd-td">{{ productStats.total }}</span>
              <span class="pd-td is-on">{{ productStats.on }}</span>
              <span class="pd-td">{{ productStats.off }}</span>
            </div>
          </div>
          <a-button long class="side-btn" @click="openProductRank">
            <template #icon><icon-bar-chart /></template>
            产品销量数据分析
          </a-button>
        </div>

        <!-- 推送上游 -->
        <div class="panel side-panel mt16">
          <div class="side-head">
            <h3 class="side-title">推送上游</h3>
            <a-link @click="$router.push({ name: 'OrderList' })">去处理</a-link>
          </div>
          <div class="up-bar">
            <i
              v-for="u in upstreamBars"
              :key="u.key"
              :style="{ width: u.pct + '%', background: u.color }"
              :title="`${u.label} ${u.count}`"
            ></i>
          </div>
          <div class="up-list">
            <div
              v-for="u in upstreamRows"
              :key="u.key"
              class="up-row"
              @click="$router.push({ name: 'OrderList' })"
            >
              <span class="up-dot" :style="{ background: u.color }"></span>
              <span class="up-label">{{ u.label }}</span>
              <span class="up-pct">{{ u.pct }}%</span>
              <span class="up-count" :class="{ 'is-bad': u.bad }">{{ u.count }}</span>
            </div>
          </div>
          <a-button long class="side-btn" @click="openChannelAnalysis">
            <template #icon><icon-bar-chart /></template>
            上游渠道数据分析
          </a-button>
        </div>

        <!-- 流程状态分布 -->
        <div v-if="canFollowStats" class="panel side-panel mt16">
          <div class="side-head">
            <h3 class="side-title">跟进分布</h3>
            <a-link @click="$router.push('/follow/index?tab=workbench')">去处理</a-link>
          </div>
          <a-spin :loading="followLoading" style="width: 100%">
            <div class="flow-stat-list">
              <div v-for="row in flowStatusRows" :key="row.key" class="flow-stat-row">
                <div class="flow-stat-top">
                  <span class="flow-stat-name">
                    <i :style="{ background: row.color }"></i>{{ row.label }}
                  </span>
                  <b class="flow-stat-count">{{ row.count }}</b>
                  <em class="flow-stat-pct">{{ row.pct === null ? '—' : `${row.pct}%` }}</em>
                </div>
                <div v-if="row.pct !== null" class="flow-stat-bar">
                  <i :style="{ width: row.pct + '%', background: row.color }"></i>
                </div>
              </div>
            </div>
          </a-spin>
        </div>

        <!-- 订单状态（饼图）：右侧最后一块，flex:1 撑满使底部与左栏对齐 -->
        <div class="panel side-panel mt16 grow">
          <div class="side-head">
            <h3 class="side-title">订单状态</h3>
            <a-link @click="$router.push({ name: 'OrderList' })">去处理</a-link>
          </div>
          <div class="pie-wrap">
            <Chart :options="statusPieOption" />
          </div>
          <div class="pie-legend">
            <div
              v-for="st in statusRows"
              :key="st.status"
              class="pl-row"
              @click="$router.push({ name: 'OrderList' })"
            >
              <span class="pl-dot" :style="{ background: st.color }"></span>
              <span class="pl-label">{{ st.label }}</span>
              <span class="pl-pct">{{ st.pct }}%</span>
              <span class="pl-count">{{ st.count }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- ==================== 产品销量数据分析 ==================== -->
    <a-drawer
      v-model:visible="rankVisible"
      :width="1140"
      title="产品销量数据分析"
      unmount-on-close
      :footer="false"
    >
      <div class="ana-bar">
        <a-radio-group v-model="rankPeriod" type="button" size="small" @change="loadRank">
          <a-radio v-for="p in PERIOD_OPTS" :key="p.value" :value="p.value">{{ p.label }}</a-radio>
        </a-radio-group>
        <span class="ana-range">{{ rankData.periodLabel }}统计</span>
      </div>

      <a-spin :loading="rankLoading" style="width: 100%">
        <!-- 汇总 -->
        <div class="ana-kpi">
          <div v-for="k in rankKpi" :key="k.label" class="ak-cell">
            <div class="ak-label">{{ k.label }}</div>
            <div class="ak-value" :class="k.cls">{{ k.value }}</div>
            <div class="ak-sub">{{ k.sub }}</div>
          </div>
        </div>

        <!-- 排行表 -->
        <a-table
          v-if="rankData.list.length"
          :data="rankData.list"
          :loading="rankLoading"
          :bordered="false"
          :pagination="false"
          row-key="product_id"
          :scroll="{ x: 1030 }"
          class="ana-table"
        >
          <template #columns>
            <a-table-column title="排名" :width="62" align="center">
              <template #cell="{ record }">
                <span class="rk-no" :class="`rk-${record.rank}`">{{ record.rank }}</span>
              </template>
            </a-table-column>
            <a-table-column title="产品" :width="256">
              <template #cell="{ record }">
                <div class="rk-prod">
                  <div v-if="record.cover" class="rk-cover">
                    <img :src="record.cover" alt="" />
                  </div>
                  <div v-else class="rk-cover is-ph">
                    <icon-image :size="16" />
                  </div>
                  <div class="rk-meta">
                    <div class="rk-title" :title="record.title">{{ record.title }}</div>
                    <div class="rk-sub">
                      {{ operatorLabel(record.operator) }}/{{
                        record.product_type === 'broadband' ? '宽带' : record.product_type === 'device' ? '设备' : '号卡'
                      }}
                      <span v-if="record.monthly_fee"> · {{ record.monthly_fee }}</span>
                      <span v-if="record.data_general"> · {{ record.data_general }}</span>
                    </div>
                  </div>
                </div>
              </template>
            </a-table-column>
            <a-table-column title="销量" :width="78" align="right">
              <template #cell="{ record }"><span class="c-strong">{{ record.orders }}</span></template>
            </a-table-column>
            <a-table-column title="占比" :width="112">
              <template #cell="{ record }">
                <div class="rk-share">
                  <span class="rk-share-bar"><i :style="{ width: Math.min(100, record.share * 3) + '%' }"></i></span>
                  <span class="rk-share-txt">{{ record.share }}%</span>
                </div>
              </template>
            </a-table-column>
            <a-table-column title="推送成功率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.push_rate)">{{ record.push_rate }}%</div>
                <div class="rt-sub">{{ record.submitted }}/{{ record.orders }}</div>
              </template>
            </a-table-column>
            <a-table-column title="发货率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.ship_rate)">{{ record.ship_rate }}%</div>
                <div class="rt-sub">{{ record.shipped }}/{{ record.submitted }}</div>
              </template>
            </a-table-column>
            <a-table-column title="激活率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.active_rate)">{{ record.active_rate }}%</div>
                <div class="rt-sub">{{ record.active }}/{{ record.shipped }}</div>
              </template>
            </a-table-column>
            <a-table-column v-if="canOrderFinance" title="收款" :width="96" align="right">
              <template #cell="{ record }"><span class="c-money">¥{{ money(record.amount) }}</span></template>
            </a-table-column>
            <a-table-column v-if="canOrderCommission" title="佣金" :width="102" align="right">
              <template #cell="{ record }"><span class="c-comm">¥{{ money(record.commission) }}</span></template>
            </a-table-column>
          </template>
        </a-table>

        <a-empty v-else-if="!rankLoading" description="该时间范围内暂无订单" />
      </a-spin>
    </a-drawer>

    <!-- ==================== 上游渠道数据分析 ==================== -->
    <a-drawer
      v-model:visible="channelVisible"
      :width="1160"
      title="上游渠道数据分析"
      unmount-on-close
      :footer="false"
    >
      <div class="ana-bar">
        <a-radio-group v-model="channelPeriod" type="button" size="small" @change="loadChannel">
          <a-radio v-for="p in PERIOD_OPTS" :key="p.value" :value="p.value">{{ p.label }}</a-radio>
        </a-radio-group>
        <span class="ana-range">{{ channelData.periodLabel }}统计</span>
      </div>

      <a-spin :loading="channelLoading" style="width: 100%">
        <div class="ana-kpi">
          <div v-for="k in channelKpi" :key="k.label" class="ak-cell">
            <div class="ak-label">{{ k.label }}</div>
            <div class="ak-value" :class="k.cls">{{ k.value }}</div>
            <div class="ak-sub">{{ k.sub }}</div>
          </div>
        </div>

        <a-table
          v-if="channelData.list.length"
          :data="channelData.list"
          :loading="channelLoading"
          :bordered="false"
          :pagination="false"
          row-key="id"
          :scroll="{ x: 1100 }"
          class="ana-table"
        >
          <template #columns>
            <a-table-column title="渠道账户" :width="184">
              <template #cell="{ record }">
                <div class="ch-cell">
                  <span class="ch-name">{{ record.name }}</span>
                  <span class="ch-sub">{{ record.code }} · 产品 {{ record.products }}</span>
                </div>
              </template>
            </a-table-column>
            <a-table-column title="状态" :width="72" align="center">
              <template #cell="{ record }">
                <a-tag :color="record.status === 1 ? 'green' : 'gray'" size="small">
                  {{ record.status === 1 ? '启用' : '停用' }}
                </a-tag>
              </template>
            </a-table-column>
            <a-table-column title="订单量" :width="96" align="center">
              <template #cell="{ record }">
                <div class="c-strong">{{ record.orders }}</div>
                <div class="c-share">占 {{ record.share }}%<span v-if="record.failed"> · 失败 {{ record.failed }}</span></div>
              </template>
            </a-table-column>
            <a-table-column title="推送成功率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.push_rate)">{{ record.push_rate }}%</div>
                <div class="rt-sub">{{ record.submitted }}/{{ record.orders }}</div>
              </template>
            </a-table-column>
            <a-table-column title="发货率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.ship_rate)">{{ record.ship_rate }}%</div>
                <div class="rt-sub">{{ record.shipped }}/{{ record.submitted }}</div>
              </template>
            </a-table-column>
            <a-table-column title="激活率" :width="100" align="center">
              <template #cell="{ record }">
                <div class="rt-main" :class="rateCls(record.active_rate)">{{ record.active_rate }}%</div>
                <div class="rt-sub">{{ record.active }}/{{ record.shipped }}</div>
              </template>
            </a-table-column>
            <a-table-column title="提交 / 发货" :width="96" align="center">
              <template #cell="{ record }">
                <div class="c-strong">{{ record.submitted }}</div>
                <div class="c-share">发货 {{ record.shipped }}</div>
              </template>
            </a-table-column>
            <a-table-column v-if="canOrderFinance" title="收款" :width="96" align="right">
              <template #cell="{ record }"><span class="c-money">¥{{ money(record.amount) }}</span></template>
            </a-table-column>
            <a-table-column v-if="canOrderCommission" title="佣金" :width="98" align="right">
              <template #cell="{ record }"><span class="c-comm">¥{{ money(record.commission) }}</span></template>
            </a-table-column>
            <a-table-column title="接口调用" :width="84" align="right">
              <template #cell="{ record }"><span class="c-weak">{{ record.calls }}</span></template>
            </a-table-column>
          </template>
        </a-table>

        <a-empty v-else-if="!channelLoading" description="暂无渠道账户" />
      </a-spin>
    </a-drawer>

    <!-- ==================== 访问统计 ==================== -->
    <VisitStatsDrawer v-model:visible="visitVisible" />

    <!-- 店铺海报 -->
    <a-modal
      v-model:visible="posterVisible"
      :title="`推广店铺${posterOwner ? '：' + posterOwner : ''}`"
      :width="880"
      :footer="false"
      unmount-on-close
    >
      <SharePoster
        v-if="posterCfg"
        :template="currentTpl"
        :base-link="shopLink"
        :channels="posterCfg.channels"
        :show-channel="true"
        :templates="shopTemplates"
        :allow-tpl-manage="true"
        :ai-shop-name="`${posterOwner || '店铺'}的号卡小店`"
        @edit-template="(t: any) => openTplEditor(t)"
        @delete-template="(t: any) => confirmDeleteTpl(t)"
      />
      <a-spin v-else style="width: 100%; padding: 40px 0" />
    </a-modal>

    <!-- 海报模板编辑器 -->
    <a-modal
      v-model:visible="tplEditorVisible"
      :title="editingTpl ? '编辑海报模板' : '新建海报模板'"
      :width="920"
      :footer="false"
      unmount-on-close
    >
      <TemplateEditor
        v-if="tplEditorVisible"
        :type="1"
        :template="editingTpl"
        :initial-bg="posterCfg?.poster.shop_bg"
        @saved="onTplSaved"
        @cancel="tplEditorVisible = false"
      />
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import SharePoster from '@/components/share-poster/index.vue';
  import TemplateEditor from '@/components/share-poster/template-editor.vue';
  import VisitStatsDrawer from './components/visit-stats-drawer.vue';
  import usePermission from '@/hooks/permission';
  import { getShareConfig, getPosterTemplates, deletePosterTemplate, ShareConfig, PosterTemplate } from '@/api/share';
  import {
    IconArrowRise, IconArrowFall, IconMinus, IconArrowRight,
    IconFile, IconThunderbolt, IconList,
    IconStorage, IconLaunch, IconShareAlt, IconBarChart, IconImage,
    IconHome, IconEdit, IconCheckCircle,
  } from '@arco-design/web-vue/es/icon';
  import {
    getOverview, OverviewData, PeriodStat,
    getProductRank, getChannelAnalysis, ProductRankData, ChannelAnalysisData, RankPeriod,
  } from '@/api/stats';
  import { getVisitOverview, VisitSummary } from '@/api/visit';
  import { getFollowStats, FollowStats } from '@/api/follow';
  import { useUserStore } from '@/store';
  import { moneyShort, numShort } from '@/utils';

  const userStore = useUserStore();
  const perm = usePermission();
  const canOrderCommission = computed(() => perm.has('order.commission_view'));
  const canOrderFinance = computed(() => perm.has('order.finance_view'));
  const loading = ref(true);
  const visitVisible = ref(false);
  const canVisitStats = computed(() => perm.hasAny(['visit.view', 'visit.view.all']));
  const period = ref<'total' | 'year' | 'month' | 'lastMonth'>('month');
  const trendRange = ref<'daily' | 'monthly'>('daily');
  const visitSummary = ref<VisitSummary | null>(null);
  const visitLoading = ref(false);
  const followStats = ref<FollowStats | null>(null);
  const followLoading = ref(false);

  const emptyPeriod = (): PeriodStat => ({
    orders: 0, paid: 0, pushed: 0, shipped: 0, active: 0, failed: 0, critical: 0,
    upstream_orders: 0, upstream_paid: 0, upstream_shipped: 0, upstream_active: 0,
    local_orders: 0, local_shipped: 0, local_completed: 0,
    pay_amount: 0, commission: 0, pay_rate: 0, push_rate: 0, ship_rate: 0, active_rate: 0, avg_amount: 0,
  });

  const empty = (): OverviewData => ({
    today: 0, yesterday: 0,
    todayRate: { value: 0, prev: 0, rate: 0, trend: 'flat' },
    todaySubmitted: 0, yesterSubmitted: 0,
    submittedRate: { value: 0, prev: 0, rate: 0, trend: 'flat' },
    todayPay: 0, yestPay: 0,
    payRate: { value: 0, prev: 0, rate: 0, trend: 'flat' },
    todayCommission: 0, yestCommission: 0,
    commissionRate: { value: 0, prev: 0, rate: 0, trend: 'flat' },
    periods: { total: emptyPeriod(), year: emptyPeriod(), month: emptyPeriod(), lastMonth: emptyPeriod() },
    compare: {
      month: {
        orders: { value: 0, prev: 0, rate: 0, trend: 'flat' },
        pay_amount: { value: 0, prev: 0, rate: 0, trend: 'flat' },
        commission: { value: 0, prev: 0, rate: 0, trend: 'flat' },
      },
      year: {
        orders: { value: 0, prev: 0, rate: 0, trend: 'flat' },
        pay_amount: { value: 0, prev: 0, rate: 0, trend: 'flat' },
        commission: { value: 0, prev: 0, rate: 0, trend: 'flat' },
      },
    },
    byStatus: [], monthly: [], daily: [],
    productStats: {
      total: 0, on: 0, off: 0,
      sim: 0, sim_on: 0, sim_off: 0,
      broadband: 0, bb_on: 0, bb_off: 0,
      device: 0, device_on: 0, device_off: 0,
    },
    scale: {},
    upstream: { pushed: 0, failed: 0, pending: 0, critical: 0 },
  });

  const data = ref<OverviewData>(empty());

  const userName = computed(() => userStore.name || '管理员');
  const greeting = computed(() => {
    const h = new Date().getHours();
    if (h < 6) return '凌晨好';
    if (h < 12) return '早上好';
    if (h < 14) return '中午好';
    if (h < 18) return '下午好';
    return '晚上好';
  });
  const todayText = computed(() => {
    const d = new Date();
    const w = ['日', '一', '二', '三', '四', '五', '六'][d.getDay()];
    return `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日星期${w}`;
  });

  // 金额统一缩写：<1w 保留两位，≥1w 显示 11.01w，≥1亿显示 1.23亿
  const money = (v: any) => moneyShort(v, { prefix: '' });
  /** 完整金额（hover 提示用，不缩写） */
  const moneyFull = (v: any) => moneyShort(v, { prefix: '', full: true });

  const cur = computed<PeriodStat>(() => data.value.periods[period.value]);


  const periodRange = computed(() => {
    const now = new Date();
    const y = now.getFullYear();
    const m = now.getMonth() + 1;
    switch (period.value) {
      case 'total': return '全部历史数据';
      case 'year': return `${y} 年 1 月 1 日 至今`;
      case 'month': return `${y} 年 ${m} 月`;
      case 'lastMonth': {
        const d = new Date(now.getFullYear(), now.getMonth() - 1, 1);
        return `${d.getFullYear()} 年 ${d.getMonth() + 1} 月`;
      }
      default: return '';
    }
  });

  /** 顶部四格：今日速览（订单/已提交/收款/佣金） */
  const heroStats = computed(() => {
    const t = data.value.todayRate;
    const items = [
      {
        label: '今日订单',
        value: data.value.today,
        prev: data.value.yesterday,
        suffix: '单',
        foot: '较昨日',
        trend: t.trend,
        rate: Math.abs(t.rate),
        icon: IconThunderbolt,
        bg: 'rgba(var(--arcoblue-6), .1)',
        color: 'rgb(var(--arcoblue-6))',
      },
      {
        label: '今日已提交',
        value: data.value.todaySubmitted,
        prev: data.value.yesterSubmitted,
        suffix: '单',
        foot: '较昨日',
        trend: data.value.submittedRate.trend,
        rate: Math.abs(data.value.submittedRate.rate),
        icon: IconList,
        bg: 'rgba(var(--orange-6), .1)',
        color: 'rgb(var(--orange-6))',
      },
      {
        label: '今日收款',
        value: `¥${money(data.value.todayPay)}`,
        full: `¥${moneyFull(data.value.todayPay)}`,
        prev: `¥${money(data.value.yestPay)}`,
        suffix: '',
        foot: '较昨日',
        trend: data.value.payRate.trend,
        rate: Math.abs(data.value.payRate.rate),
        icon: IconFile,
        bg: 'rgba(var(--green-6), .1)',
        color: 'rgb(var(--green-6))',
      },
      {
        label: '今日预估佣金',
        value: `¥${money(data.value.todayCommission)}`,
        full: `¥${moneyFull(data.value.todayCommission)}`,
        prev: `¥${money(data.value.yestCommission)}`,
        suffix: '',
        foot: '较昨日',
        trend: data.value.commissionRate.trend,
        rate: Math.abs(data.value.commissionRate.rate),
        icon: IconStorage,
        bg: 'rgba(var(--red-6), .1)',
        color: 'rgb(var(--red-6))',
      },
    ];
    return items.filter((it) => {
      if (it.label === '今日收款' && !canOrderFinance.value) return false;
      if (it.label === '今日预估佣金' && !canOrderCommission.value) return false;
      return true;
    });
  });

  /** 经营数据指标（随维度变化） */
  const metricCards = computed(() => {
    const p = cur.value;
    const cmp = period.value === 'month' ? data.value.compare.month
      : period.value === 'year' ? data.value.compare.year : null;
    const cmpLabel = period.value === 'month' ? '较上月' : '较去年';

    const items = [
      { label: '订单量', value: p.orders, cls: '', growth: cmp?.orders, growthLabel: cmpLabel, sub: '累计下单数' },
      { label: '已支付', value: p.paid, cls: '', sub: `支付率 ${p.pay_rate}%` },
      {
        label: '收款金额', value: `¥${money(p.pay_amount)}`, cls: 'is-money',
        full: `¥${moneyFull(p.pay_amount)}`,
        growth: cmp?.pay_amount, growthLabel: cmpLabel, sub: '付费单实收',
      },
      {
        label: '预估佣金', value: `¥${money(p.commission)}`, cls: 'is-commission',
        full: `¥${moneyFull(p.commission)}`,
        growth: cmp?.commission, growthLabel: cmpLabel, sub: '已支付，排除失败/异常',
      },
      { label: '已激活', value: p.active, cls: '', sub: `仅号卡/宽带 · 激活率 ${p.active_rate}%` },
      {
        label: '异常 / 失败',
        value: `${p.critical} / ${p.failed}`,
        cls: p.critical + p.failed > 0 ? 'is-bad' : '',
        sub: `待跟进 ${p.critical} 单 · 失败 ${p.failed} 单`,
      },
    ];
    return items.filter((it) => {
      if (it.label === '收款金额' && !canOrderFinance.value) return false;
      if (it.label === '预估佣金' && !canOrderCommission.value) return false;
      return true;
    });
  });

  /**
   * 转化链路（仅上游渠道订单）：
   *   上游已支付 / 上游下单  = 支付率
   *   已推送 / 上游已支付    = 推送成功率
   *   上游发货 / 已推送      = 发货率
   *   上游激活 / 上游发货    = 激活率
   * 设备/纯本地订单没有上游环节，单独在链路下方展示，不参与任何上游转化率。
   */
  const funnelSteps = computed(() => {
    const p = cur.value;
    const upstreamPayRate = p.upstream_orders > 0
      ? Math.round((p.upstream_paid / p.upstream_orders) * 1000) / 10
      : 0;
    return [
      { label: '下单', count: p.upstream_orders, rate: 100, rateLabel: '' },
      { label: '已支付', count: p.upstream_paid, rate: upstreamPayRate, rateLabel: '支付率' },
      { label: '已推上游', count: p.pushed, rate: p.push_rate, rateLabel: '推送成功率' },
      { label: '已发货', count: p.upstream_shipped, rate: p.ship_rate, rateLabel: '发货率' },
      { label: '已激活', count: p.upstream_active, rate: p.active_rate, rateLabel: '激活率' },
    ];
  });

  const rateClass = (r: number) => (r >= 80 ? 'good' : r >= 50 ? 'mid' : 'bad');

  const STATUS_COLOR: Record<number, string> = {
    1: '#FF7D00',   // 待处理
    2: '#249EFF',   // 已提交
    3: '#00B42A',   // 已完成
    4: '#F53F3F',   // 订单失败
    5: '#F77234',   // 异常
  };

  /** 订单状态分布（全量） */
  const statusRows = computed(() => {
    const rows = data.value.byStatus ?? [];
    const total = rows.reduce((s, r) => s + r.count, 0);
    return rows.map((r) => ({
      status: r.status,
      label: r.label,
      count: r.count,
      pct: total > 0 ? Math.round((r.count / total) * 1000) / 10 : 0,
      color: STATUS_COLOR[r.status] ?? '#86909C',
    }));
  });

  /** 订单状态饼图（右侧栏） */
  const statusPieOption = computed(() => {
    const rows = statusRows.value.filter((r) => r.count > 0);
    const total = rows.reduce((s, r) => s + r.count, 0);
    return {
      tooltip: {
        trigger: 'item',
        formatter: '{b}：{c} 单（{d}%）',
        confine: true,
        appendToBody: false,
        backgroundColor: 'rgba(29,33,41,.9)',
        borderWidth: 0,
        padding: [6, 10],
        textStyle: { color: '#fff', fontSize: 12 },
        extraCssText: 'border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,.15);white-space:nowrap;',
      },
      series: [
        {
          type: 'pie',
          radius: ['58%', '86%'],
          center: ['50%', '50%'],
          avoidLabelOverlap: false,
          itemStyle: { borderColor: '#fff', borderWidth: 2 },
          label: {
            show: true,
            position: 'center',
            formatter: () => `{v|${total}}\n{t|订单总量}`,
            rich: {
              v: { fontSize: 20, fontWeight: 600, color: '#1D2129', lineHeight: 26 },
              t: { fontSize: 11, color: '#86909C', lineHeight: 16 },
            },
          },
          emphasis: { label: { show: true }, scaleSize: 4 },
          labelLine: { show: false },
          data: rows.map((r) => ({
            name: r.label,
            value: r.count,
            itemStyle: { color: r.color },
          })),
        },
      ],
    };
  });

  /** 订单状态颜色（饼图与图例共用） */
  /** 产品数据 */
  const productStats = computed(() => data.value.productStats ?? {
    total: 0, on: 0, off: 0,
    sim: 0, sim_on: 0, sim_off: 0,
    broadband: 0, bb_on: 0, bb_off: 0,
  });

  /** 推送上游：待推送 / 已推送 / 推送失败（全量） */
  const upstreamRows = computed(() => {
    const u = data.value.upstream ?? { pushed: 0, failed: 0, pending: 0, critical: 0 };
    const pending = (u.pending ?? 0);
    const failed = (u.failed ?? 0);
    const pushed = (u.pushed ?? 0);
    const total = pending + failed + pushed;
    const pct = (n: number) => (total > 0 ? Math.round((n / total) * 1000) / 10 : 0);
    return [
      { key: 'pushed', label: '已推送', count: pushed, pct: pct(pushed), color: '#00B42A', bad: false },
      { key: 'pending', label: '待推送', count: pending, pct: pct(pending), color: '#FF7D00', bad: false },
      { key: 'failed', label: '推送失败', count: failed, pct: pct(failed), color: '#F53F3F', bad: failed > 0 },
    ];
  });

  /** 推送占比条（三段归一化） */
  const upstreamBars = computed(() =>
    upstreamRows.value.filter((r) => r.count > 0).map((r) => ({ ...r })),
  );

  const trendOptions = computed(() => {
    const isDaily = trendRange.value === 'daily';
    const labels = isDaily ? data.value.daily.map((d) => d.date) : data.value.monthly.map((m) => m.label);
    const orders = isDaily ? data.value.daily.map((d) => d.orders) : data.value.monthly.map((m) => m.orders);
    const shipped = isDaily ? data.value.daily.map((d) => d.shipped) : data.value.monthly.map((m) => m.shipped);
    const showAmount = !isDaily && canOrderFinance.value;
    const amount = showAmount ? data.value.monthly.map((m) => m.amount) : [];

    const series: any[] = [{
      name: '订单量', type: 'line', smooth: true,
      showSymbol: !isDaily || data.value.daily.length <= 15,
      symbolSize: 6,
      data: orders,
      itemStyle: { color: '#249EFF' },
      lineStyle: { width: 3, color: '#249EFF' },
      areaStyle: {
        color: {
          type: 'linear', x: 0, y: 0, x2: 0, y2: 1,
          colorStops: [
            { offset: 0, color: 'rgba(36,158,255,.18)' },
            { offset: 1, color: 'rgba(36,158,255,0)' },
          ],
        },
      },
    }, {
      name: '发货订单', type: 'line', smooth: true,
      showSymbol: !isDaily || data.value.daily.length <= 15,
      symbolSize: 5,
      data: shipped,
      itemStyle: { color: '#00B42A' },
      lineStyle: { width: 2.5, color: '#00B42A' },
    }];
    if (showAmount) {
      series.push({
        name: '收款额', type: 'bar', yAxisIndex: 1, barMaxWidth: 20, data: amount,
        itemStyle: { color: 'rgba(255,159,64,.45)', borderRadius: [3, 3, 0, 0] },
      });
    }

    return {
      tooltip: { trigger: 'axis' },
      // 图例靠左，避免与右侧 Y 轴单位「元」重叠
      legend: {
        data: showAmount ? ['订单量', '发货订单', '收款额'] : ['订单量', '发货订单'],
        top: 4, left: 46, icon: 'circle', itemWidth: 8, itemHeight: 8,
        itemGap: 18,
        textStyle: { color: '#4E5969', fontSize: 12 },
      },
      grid: { left: 46, right: showAmount ? 62 : 40, top: 48, bottom: 28 },
      xAxis: {
        type: 'category', data: labels, boundaryGap: false,
        axisLine: { show: false },
        axisTick: { show: false },
        axisLabel: { color: '#86909C', fontSize: 11 },
      },
      // 左轴单位「单」由图例说明，不重复标注；右轴「元」贴右边缘，避免与图例打架
      yAxis: !showAmount
        ? [{
            type: 'value', minInterval: 1,
            axisLine: { show: false }, axisTick: { show: false },
            axisLabel: { color: '#86909C', fontSize: 11 },
            splitLine: { lineStyle: { color: '#F2F3F5' } },
          }]
        : [
            {
              type: 'value', minInterval: 1,
              axisLine: { show: false }, axisTick: { show: false },
              axisLabel: { color: '#86909C', fontSize: 11 },
              splitLine: { lineStyle: { color: '#F2F3F5' } },
            },
            {
              type: 'value', name: '元',
              nameTextStyle: { color: '#86909C', fontSize: 11, align: 'right' },
              nameGap: 10,
              axisLine: { show: false }, axisTick: { show: false },
              // 金额刻度可能上万，缩写避免刻度文字过长挤占绘图区
              axisLabel: {
                color: '#86909C', fontSize: 11,
                formatter: (v: number) => (v >= 10000 ? numShort(v) : String(v)),
              },
              splitLine: { show: false },
            },
          ],
      series,
    };
  });

  /* ---------------- 访问统计（经营数据内嵌一行） ---------------- */
  const fmtDate = (d: Date) => {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  };

  const visitRange = computed(() => {
    const now = new Date();
    if (period.value === 'month') {
      return { start: fmtDate(new Date(now.getFullYear(), now.getMonth(), 1)), end: fmtDate(now) };
    }
    if (period.value === 'lastMonth') {
      return {
        start: fmtDate(new Date(now.getFullYear(), now.getMonth() - 1, 1)),
        end: fmtDate(new Date(now.getFullYear(), now.getMonth(), 0)),
      };
    }
    if (period.value === 'year') {
      return { start: `${now.getFullYear()}-01-01`, end: fmtDate(now) };
    }
    const start = new Date(now);
    start.setDate(start.getDate() - 364);
    return { start: fmtDate(start), end: fmtDate(now) };
  });

  const visitHint = computed(() => (period.value === 'total' ? '近 365 天 · 按访问次数' : '同统计周期 · 按访问次数'));
  const visitCards = computed(() => {
    const s = visitSummary.value;
    const n = (v?: number) => (s ? Number(v || 0).toLocaleString('zh-CN') : '—');
    return [
      { label: '总访问', value: n(s?.total_pv), sub: '5 类页面合计', icon: IconBarChart, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))' },
      { label: '首页', value: n(s?.home_pv), sub: '店铺首页访问', icon: IconHome, bg: 'rgba(var(--cyan-6), .1)', color: 'rgb(var(--cyan-6))' },
      { label: '产品详情', value: n(s?.product_pv), sub: '产品页访问', icon: IconFile, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))' },
      { label: '下单页', value: n(s?.order_pv), sub: '进入下单', icon: IconEdit, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))' },
      { label: '支付页', value: n(s?.pay_pv), sub: '进入收银台', icon: IconThunderbolt, bg: 'rgba(var(--gold-6), .1)', color: 'rgb(var(--gold-6))' },
      { label: '结果页', value: n(s?.result_pv), sub: '提交结果', icon: IconCheckCircle, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))' },
    ];
  });

  const visitFunnel = computed(() => {
    const s = visitSummary.value;
    const pct = (n: number, d: number) => (d > 0 ? Math.min(100, (n / d) * 100) : 0);
    const text = (n: number, d: number) => (d > 0 ? `${pct(n, d).toFixed(1)}%` : '—');
    const x = s || {
      home_pv: 0, product_pv: 0, order_pv: 0, pay_pv: 0, result_pv: 0,
      home_to_product: 0, product_to_order: 0, order_to_pay: 0, order_to_result: 0,
      pay_to_result: 0,
    };
    // 成功率按页面访问量：结果页访问 / 下单页访问（PV 口径）
    return [
      { label: '首页', count: x.home_pv, rate: 0, rateText: '', rateLabel: '' },
      {
        label: '产品详情', count: x.product_pv,
        rate: pct(x.home_to_product, x.home_pv), rateText: text(x.home_to_product, x.home_pv),
        rateLabel: '浏览率',
      },
      {
        label: '下单页', count: x.order_pv,
        rate: pct(x.product_to_order, x.product_pv), rateText: text(x.product_to_order, x.product_pv),
        rateLabel: '意向率',
        payCount: x.pay_pv,
      },
      {
        label: '结果页', count: x.result_pv,
        rate: pct(x.result_pv, x.order_pv), rateText: text(x.result_pv, x.order_pv),
        rateLabel: '成功率',
      },
    ];
  });

  const loadVisit = async () => {
    if (!canVisitStats.value) return;
    visitLoading.value = true;
    try {
      const res = await getVisitOverview(visitRange.value);
      visitSummary.value = res.data.summary;
    } catch {
      visitSummary.value = null;
    } finally {
      visitLoading.value = false;
    }
  };

  /* ---------------- 流程状态分布 ---------------- */
  const canFollowStats = computed(() => perm.has('follow.view'));
  const loadFollowStats = async () => {
    if (!canFollowStats.value) return;
    followLoading.value = true;
    try {
      const res = await getFollowStats({});
      followStats.value = res.data;
    } catch {
      followStats.value = null;
    } finally {
      followLoading.value = false;
    }
  };

  const flowStatusRows = computed(() => {
    const s = followStats.value;
    const defs = [
      { key: 'current', label: '现在处理', color: '#165dff' },
      { key: 'deferred', label: '延后处理', color: '#ff7d00' },
      { key: 'overdue', label: '逾期', color: '#f53f3f' },
      { key: 'unassigned', label: '待分配', color: '#86909c' },
      { key: 'completed', label: '已完成', color: '#00b42a' },
    ] as const;
    const total = defs.reduce((sum, d) => sum + Number((s as any)?.[d.key] || 0), 0);
    const rows: { key: string; label: string; color: string; count: number; pct: number | null }[] =
      defs.map((d) => {
        const count = Number((s as any)?.[d.key] || 0);
        return { ...d, count, pct: total > 0 ? Math.round((count / total) * 1000) / 10 : 0 };
      });
    // 未配置流程不计入占比（避免 421 把其它状态压成 0），只作为普通行展示
    const unconfigured = Number((s as any)?.unconfigured || 0);
    if (unconfigured > 0) {
      rows.push({ key: 'unconfigured', label: '未配置流程', color: '#722ed1', count: unconfigured, pct: null });
    }
    return rows;
  });

  const load = async () => {
    loading.value = true;
    try {
      const res = await getOverview();
      data.value = { ...empty(), ...(res.data ?? {}) };
    } finally {
      loading.value = false;
    }
  };

  /* ---------------- 复制链接 / 店铺海报 ---------------- */
  const posterVisible = ref(false);
  const posterCfg = ref<ShareConfig | null>(null);
  const posterOwner = computed(() => posterCfg.value?.owner_name || userName.value);
  const shopLink = computed(() => posterCfg.value?.shop_link || '');

  /** 确保拿到推广配置（链接/渠道/海报底图） */
  const ensureCfg = async (): Promise<ShareConfig | null> => {
    if (posterCfg.value) return posterCfg.value;
    try {
      posterCfg.value = await getShareConfig();
      return posterCfg.value;
    } catch (e: any) {
      Message.error(e?.message || '推广配置加载失败');
      return null;
    }
  };

  /* ---------------- 海报模板 ---------------- */
  const shopTemplates = ref<PosterTemplate[]>([]);
  const currentTpl = ref<PosterTemplate | null>(null);
  const tplEditorVisible = ref(false);
  const editingTpl = ref<PosterTemplate | null>(null);

  const loadTemplates = async () => {
    try {
      const r = await getPosterTemplates(1);
      shopTemplates.value = r.list;
      currentTpl.value = r.list.find((t) => t.is_default) ?? r.list[0] ?? null;
    } catch {
      /* 无权限或无模板时忽略 */
    }
  };

  const openTplEditor = (tpl?: PosterTemplate | null) => {
    editingTpl.value = tpl && !tpl.is_system ? tpl : null;
    tplEditorVisible.value = true;
  };

  const onTplSaved = async (id: number) => {
    tplEditorVisible.value = false;
    await loadTemplates();
    // 新建或编辑后精准选中刚保存的那一套（列表顺序不保证它在第 2 位）
    currentTpl.value = shopTemplates.value.find((t) => t.id === id) ?? currentTpl.value;
  };

  /** 删除海报模板（系统默认模板 id=0，不可删） */
  const confirmDeleteTpl = (tpl: PosterTemplate) => {
    if (!tpl || tpl.is_system) return;
    Modal.confirm({
      title: '删除海报模板',
      content: `确认删除「${tpl.name}」？删除后不可恢复；若这是默认模板，会自动把剩余第一套设为默认。`,
      okText: '删除',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        await deletePosterTemplate(tpl.id);
        Message.success('已删除');
        await loadTemplates();
        // 删的是当前选中项 → 回落到系统默认（列表第一项）
        if (currentTpl.value?.id === tpl.id) {
          currentTpl.value = shopTemplates.value[0] ?? null;
        }
      },
    });
  };

  /** 打开店铺：新窗口直达自己的店铺首页 */
  const openShop = async () => {
    const cfg = await ensureCfg();
    if (!cfg) return;
    window.open(cfg.shop_link, '_blank', 'noopener');
  };

  /** 推广店铺：链接 + 二维码海报（渠道选一次全部同步） */
  const openShopPromo = async () => {
    posterVisible.value = true;
    await ensureCfg();
    if (!shopTemplates.value.length) await loadTemplates();
  };

  /* ---------------- 产品销量数据分析 ---------------- */
  const PERIOD_OPTS: Array<{ value: RankPeriod; label: string }> = [
    { value: 'week', label: '本周' },
    { value: 'month', label: '本月' },
    { value: 'lastMonth', label: '上月' },
    { value: 'year', label: '本年度' },
    { value: 'all', label: '全站' },
  ];

  /** products.operator 存的是字符串：mobile / unicom / telecom / broadcast */
  const operatorLabel = (op: number | string) =>
    ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[
      String(op ?? '')
    ] ?? '—';

  const rateCls = (r: number) => (r >= 80 ? 'c-good' : r >= 50 ? 'c-mid' : 'c-bad');

  const rankVisible = ref(false);
  const rankLoading = ref(false);
  const rankPeriod = ref<RankPeriod>('month');
  const rankData = ref<ProductRankData>({
    period: 'month', periodLabel: '本月', list: [],
    summary: { products: 0, orders: 0, submitted: 0, shipped: 0, active: 0, amount: 0, commission: 0 },
  });

  const rankKpi = computed(() => {
    const s = rankData.value.summary;
    return [
      { label: '销量', value: s.orders, cls: '', sub: `${s.products} 个产品有成交` },
      { label: '已提交', value: s.submitted, cls: '', sub: '进入运营商生产' },
      { label: '已发货', value: s.shipped, cls: '', sub: '含已激活' },
      { label: '收款金额', value: `¥${money(s.amount)}`, cls: 'is-money', sub: '付费单实收' },
      { label: '预估佣金', value: `¥${money(s.commission)}`, cls: 'is-comm', sub: '已支付，排除失败/异常' },
    ].filter((it) => {
      if (it.label === '收款金额' && !canOrderFinance.value) return false;
      if (it.label === '预估佣金' && !canOrderCommission.value) return false;
      return true;
    });
  });

  const loadRank = async () => {
    rankLoading.value = true;
    try {
      const r = await getProductRank(rankPeriod.value);
      rankData.value = r.data;
    } catch (e: any) {
      Message.error(e?.message || '加载失败');
    } finally {
      rankLoading.value = false;
    }
  };

  const openProductRank = () => {
    rankVisible.value = true;
    loadRank();
  };

  /* ---------------- 上游渠道数据分析 ---------------- */
  const channelVisible = ref(false);
  const channelLoading = ref(false);
  const channelPeriod = ref<RankPeriod>('month');
  const channelData = ref<ChannelAnalysisData>({
    period: 'month', periodLabel: '本月', list: [],
    summary: {
      channels: 0, channelsOn: 0, products: 0, orders: 0,
      submitted: 0, shipped: 0, active: 0, failed: 0,
      amount: 0, commission: 0, calls: 0,
      push_rate: 0, ship_rate: 0, active_rate: 0,
    },
  });

  const channelKpi = computed(() => {
    const s = channelData.value.summary;
    return [
      { label: '渠道账户', value: s.channels, cls: '', sub: `启用 ${s.channelsOn} 个` },
      { label: '订单量', value: s.orders, cls: '', sub: `关联产品 ${s.products} 个` },
      { label: '已提交', value: s.submitted, cls: '', sub: `失败 ${s.failed} 单` },
      { label: '收款金额', value: `¥${money(s.amount)}`, cls: 'is-money', sub: '付费单实收' },
      { label: '接口调用', value: s.calls, cls: '', sub: '出站 + 回调次数' },
    ].filter((it) => it.label !== '收款金额' || canOrderFinance.value);
  });

  const loadChannel = async () => {
    channelLoading.value = true;
    try {
      const r = await getChannelAnalysis(channelPeriod.value);
      channelData.value = r.data;
    } catch (e: any) {
      Message.error(e?.message || '加载失败');
    } finally {
      channelLoading.value = false;
    }
  };

  const openChannelAnalysis = () => {
    channelVisible.value = true;
    loadChannel();
  };

  onMounted(() => {
    load();
    loadVisit();
    loadFollowStats();
  });

  watch(period, () => loadVisit());
</script>

<script lang="ts">
  export default { name: 'Workplace' };
</script>

<style scoped lang="less">
  // ===== 页面骨架（对齐 arco pro workplace：左主区 + 280 侧栏）=====
  .container {
    // 与全局 .container 一致（0 20px 20px），顶部间距由面包屑 margin 提供
    background: var(--color-fill-2);
  }

  // align-items 不能是 flex-start：那会让右栏高度由内容决定，底部永远对不齐左栏。
  // 用默认的 stretch，右栏才能拉到与左栏等高，再由最后一块 .grow 吸收余量。
  .dash {
    display: flex;
    align-items: stretch;
    gap: 16px;
  }

  .left-side {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;

    > .general-card:last-child {
      flex: 1;
    }
  }

  /**
   * 右栏：与左栏等高、底部对齐
   *   align-self: stretch（默认）让右栏高度 = 左栏高度
   *   最后一块 .grow 用 flex:1 吸收剩余空间，保证两栏底边齐平
   * 注意：这里不能用 position:sticky + max-height 内部滚动——那样右栏高度
   *      由内容决定，底部永远对不齐左栏。
   */
  .right-side {
    display: flex;
    flex: 0 0 280px;
    flex-direction: column;
    width: 280px;
    min-width: 0;
  }

  .grow {
    display: flex;
    flex: 1;
    flex-direction: column;
  }

  /**
   * 不要用 overflow: hidden 裁圆角 —— 它会把 ECharts 的 tooltip 一起裁掉
   * （饼图 hover 时浮层超出面板边界就被切断）。改用 border-radius + 子元素自身圆角。
   */
  .panel {
    background: var(--color-bg-2);
    border-radius: 8px;
  }

  .side-panel {
    padding: 12px 14px 12px;
  }

  // ===== 欢迎区（白底，不使用深色横幅）=====
  .banner {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    padding: 18px 20px 14px;
  }

  .banner-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 18px;
    line-height: 26px;
  }

  .banner-sub {
    margin: 4px 0 0;
    color: var(--color-text-3);
    font-size: 12.5px;
    line-height: 18px;
  }

  .banner-actions {
    display: flex;
    flex: 0 0 auto;
    gap: 10px;
  }

  // 主操作：实心主色，强调「进店看效果」
  .act-main {
    :deep(.arco-btn) {
      font-weight: 500;
    }
  }

  // 次操作：白底 + 描边，与白卡片背景区分开
  .act-ghost {
    color: var(--color-text-1) !important;
    background: transparent !important;
    border-color: var(--color-border-2) !important;

    &:hover {
      color: rgb(var(--arcoblue-6)) !important;
      background: rgba(var(--arcoblue-6), 0.06) !important;
      border-color: rgb(var(--arcoblue-6)) !important;
    }
  }

  // ===== 四格核心数据 =====
  .data-panel {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    padding: 4px 20px 0;
  }

  .dp-col {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 18px;
    border-left: 1px solid var(--color-border-1);

    &:first-child {
      padding-left: 0;
      border-left: 0;
    }
  }

  .dp-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    font-size: 20px;
    border-radius: 10px;
  }

  .dp-body {
    min-width: 0;
  }

  .dp-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
    white-space: nowrap;
  }

  .dp-value {
    margin-top: 1px;
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 21px;
    line-height: 27px;
    letter-spacing: -0.3px;
    white-space: nowrap;
    text-overflow: ellipsis;
    font-variant-numeric: tabular-nums;
  }

  .dp-suffix {
    margin-left: 3px;
    color: var(--color-text-3);
    font-weight: normal;
    font-size: 12px;
  }

  .dp-foot {
    display: flex;
    align-items: center;
    gap: 2px;
    margin-top: 1px;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;

    &.up { color: rgb(var(--green-6)); }
    &.down { color: rgb(var(--red-6)); }
  }

  .dp-cmp { color: var(--color-text-3); }

  // 昨日对照：弱化展示，避免与主数值抢视觉
  .dp-prev {
    margin-top: 1px;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;

    b {
      color: var(--color-text-2);
      font-weight: 600;
    }
  }

  :deep(.panel-border) {
    margin: 12px 20px 0;
  }

  // ===== 趋势图 =====
  .chart-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 20px 0;
  }

  .block-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
  }

  // ===== 经营数据 =====
  .period-head {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .period-range {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .analysis-subhead {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 10px;

    b {
      color: var(--color-text-1);
      font-weight: 600;
      font-size: 13px;
    }

    span {
      color: var(--color-text-3);
      font-size: 11px;
    }
  }

  .analysis-gap {
    height: 16px;
  }

  .metric-grid {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 12px;
  }

  .metric-cell {
    padding: 12px 14px;
    background: var(--color-fill-1);
    border-radius: 8px;
  }

  .metric-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
    white-space: nowrap;
  }

  .metric-value {
    margin-top: 3px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    letter-spacing: -0.4px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;

    &.is-money { color: rgb(var(--green-6)); }
    &.is-commission { color: rgb(var(--red-6)); }
    &.is-bad { color: rgb(var(--orange-6)); }
  }

  .metric-growth {
    display: flex;
    align-items: center;
    gap: 2px;
    margin-top: 2px;
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;

    &.up { color: rgb(var(--green-6)); }
    &.down { color: rgb(var(--red-6)); }
    &.flat { color: var(--color-text-3); }
  }

  .mg-cmp {
    margin-left: 2px;
    color: var(--color-text-3);
  }

  .metric-sub {
    margin-top: 2px;
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }


  // ===== 经营数据内嵌访问统计（对齐访问统计抽屉 KPI 卡） =====
  .visit-section {
    margin-top: 16px;
  }

  .visit-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 10px;
  }

  .visit-section-title {
    display: flex;
    align-items: baseline;
    gap: 8px;

    span {
      color: var(--color-text-1);
      font-weight: 600;
      font-size: 13px;
    }

    small {
      color: var(--color-text-3);
      font-size: 11px;
    }
  }

  .visit-funnel {
    margin-top: 16px;
  }

  .visit-kpi-row {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;

    &.is-loading { opacity: 0.55; }
  }

  .visit-kpi-card {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
    padding: 10px 11px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    background: var(--color-bg-2);
  }

  .visit-kpi-icon {
    display: flex;
    flex: 0 0 32px;
    width: 32px;
    height: 32px;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    font-size: 16px;
  }

  .visit-kpi-body { min-width: 0; }

  .visit-kpi-label {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
    white-space: nowrap;
  }

  .visit-kpi-value {
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 19px;
    line-height: 24px;
    white-space: nowrap;
    text-overflow: ellipsis;
    font-variant-numeric: tabular-nums;
  }

  .visit-kpi-sub {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 10px;
    line-height: 14px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  // ===== 流程状态分布 =====
  .flow-stat-list {
    display: flex;
    flex-direction: column;
    gap: 13px;
    margin-top: 14px;
  }

  .flow-stat-top {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 30px 42px;
    align-items: baseline;
    gap: 8px;
  }

  .flow-stat-name {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-2);
    font-size: 12px;

    i {
      display: inline-block;
      width: 7px;
      height: 7px;
      border-radius: 50%;
    }
  }

  .flow-stat-count {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  .flow-stat-pct {
    color: var(--color-text-3);
    font-size: 10px;
    font-style: normal;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  .flow-stat-bar {
    height: 5px;
    margin-top: 6px;
    overflow: hidden;
    border-radius: 3px;
    background: var(--color-fill-2);

    i {
      display: block;
      height: 100%;
      border-radius: 3px;
      transition: width 0.25s;
    }
  }

  // ===== 转化链路 =====
  .funnel-title {
    display: flex;
    align-items: baseline;
    gap: 10px;
    margin-bottom: 12px;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
  }

  .funnel-hint {
    color: var(--color-text-3);
    font-weight: normal;
    font-size: 12px;
  }

  .funnel-local {
    margin-top: 10px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  /**
   * 漏斗：5 个框 + 4 个箭头，每个箭头固定 78px。
   * 容器不够宽时允许横向滚动，绝不让箭头区被压缩导致「推送成功率」折行。
   */
  .funnel-row {
    display: flex;
    align-items: stretch;
    min-width: 620px;
  }

  .funnel-scroll {
    overflow-x: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar { display: none; }
  }

  .funnel-col {
    display: flex;
    flex: 1 1 0;
    align-items: center;
    min-width: 0;
  }

  // 框体可压缩，箭头区不可压缩 —— 保证率名永远单行
  .funnel-box {
    flex: 1 1 auto;
    min-width: 0;
    padding: 14px 6px;
    overflow: hidden;
    text-align: center;
    background: var(--color-fill-1);
    border-radius: 8px;
  }

  .fb-value {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 20px;
    line-height: 26px;
    font-variant-numeric: tabular-nums;
  }

  .fb-label {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  // 箭头区要容纳「推送成功率」这类 5 字标签，且不能被 flex 压缩
  .funnel-arrow {
    display: flex;
    flex: 0 0 78px;
    flex-direction: column;
    align-items: center;
    justify-content: center;
  }

  // 率名（支付率 / 推送成功率 / 发货率 / 激活率）
  .fa-name {
    color: var(--color-text-3);
    font-size: 10px;
    line-height: 14px;
    white-space: nowrap;
  }

  .fa-rate {
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    line-height: 16px;

    &.good { color: rgb(var(--green-6)); }
    &.mid { color: rgb(var(--orange-6)); }
    &.bad { color: rgb(var(--red-6)); }
  }

  .fa-icon {
    color: var(--color-text-3);
    font-size: 12px;
  }


  // ===== 右侧栏 =====
  .side-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
    line-height: 20px;
  }

  .side-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
  }

  // ----- 产品数据（表格化：类型 × 总数/上架/下架）-----
  .pd-table {
    margin-top: 10px;
  }

  .pd-tr {
    display: grid;
    grid-template-columns: 1fr 52px 52px 52px;
    align-items: center;
    padding: 8px 4px;
    border-bottom: 1px solid var(--color-border-1);

    &:last-child { border-bottom: none; }
  }

  .pd-tr.is-head {
    padding: 0 4px 6px;
    border-bottom: 1px solid var(--color-border-2);
  }

  .pd-th {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    text-align: right;

    &:first-child { text-align: left; }
  }

  .pd-td {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
    text-align: right;
    font-variant-numeric: tabular-nums;

    &:first-child {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      color: var(--color-text-2);
      font-weight: 400;
      text-align: left;
    }

    &.is-on { color: rgb(var(--green-6)); }
  }

  // 合计行：上方一条分隔线 + 略重的字形
  .pd-tr.is-total {
    margin-top: 2px;
    border-top: 1px solid var(--color-border-2);

    .pd-td { font-weight: 600; }
  }

  .pd-dot {
    width: 6px;
    height: 6px;
    border-radius: 2px;

    &.sim { background: rgb(var(--arcoblue-6)); }
    &.bb { background: rgb(var(--purple-6)); }
    &.device { background: rgb(var(--orange-6)); }
  }

  // ----- 推送上游 -----
  .up-bar {
    display: flex;
    gap: 2px;
    height: 6px;
    margin-top: 12px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 3px;

    i {
      display: block;
      height: 100%;
      min-width: 2px;
      transition: width 0.3s;
    }
  }

  .up-list {
    display: flex;
    flex-direction: column;
    gap: 1px;
    margin-top: 8px;
  }

  .up-row {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 5px 6px;
    border-radius: 4px;
    cursor: pointer;
    transition: background 0.15s;

    &:hover { background: var(--color-fill-1); }
  }

  .up-dot {
    flex: 0 0 auto;
    width: 7px;
    height: 7px;
    border-radius: 50%;
  }

  .up-label {
    flex: 1;
    min-width: 0;
    color: var(--color-text-2);
    font-size: 12.5px;
    white-space: nowrap;
  }

  .up-pct {
    flex: 0 0 42px;
    color: var(--color-text-3);
    font-size: 11.5px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  .up-count {
    flex: 0 0 38px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 12.5px;
    text-align: right;
    font-variant-numeric: tabular-nums;

    &.is-bad { color: rgb(var(--red-6)); }
  }

  // ----- 订单状态饼图 -----
  /**
   * 饼图容器吸收剩余高度（右栏最后一块），图例贴底部
   * 注意：只让「空白」吸收余量，饼图本身给上限，否则会被拉到 500px+ 变形。
   */
  .pie-wrap {
    display: flex;
    flex: 1;
    min-height: 150px;
    max-height: 210px;
    flex-direction: column;
  }

  .pie-legend {
    display: flex;
    flex-direction: column;
    gap: 1px;
    margin-top: auto;
    padding-top: 8px;
  }

  .pl-row {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 5px 6px;
    border-radius: 4px;
    cursor: pointer;
    transition: background 0.15s;

    &:hover { background: var(--color-fill-1); }
  }

  .pl-dot {
    flex: 0 0 auto;
    width: 7px;
    height: 7px;
    border-radius: 50%;
  }

  .pl-label {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    font-size: 12.5px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .pl-pct {
    flex: 0 0 42px;
    color: var(--color-text-3);
    font-size: 11.5px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  .pl-count {
    flex: 0 0 38px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 12.5px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  // 卡片底部的分析入口按钮
  .side-btn {
    margin-top: 12px;
    color: var(--color-text-2);
    background: var(--color-fill-1);
    border: 1px solid transparent;
    border-radius: 6px;

    &:hover {
      color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.08);
    }
  }

  // ===== 分析抽屉 =====
  .ana-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 16px;
  }

  .ana-range {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .ana-kpi {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;

    .ak-cell {
      padding: 12px 14px;
      background: var(--color-fill-1);
      border-radius: 8px;
    }

    .ak-label {
      color: var(--color-text-3);
      font-size: 12px;
      line-height: 17px;
    }

    .ak-value {
      margin-top: 4px;
      color: var(--color-text-1);
      font-weight: 600;
      font-size: 21px;
      line-height: 27px;
      letter-spacing: -0.3px;
      font-variant-numeric: tabular-nums;

      &.is-money { color: rgb(var(--green-6)); }
      &.is-comm { color: rgb(var(--red-6)); }
    }

    .ak-sub {
      margin-top: 2px;
      color: var(--color-text-3);
      font-size: 11.5px;
      line-height: 16px;
    }
  }

  /**
   * 抽屉表格对齐（踩坑）：
   *   1. 全局 design-tokens 给 .arco-table-th 设了 padding: 11px 0，而 td 是 9px 16px，
   *      左右内边距不一致 → 表头文字比单元格偏左/偏右，看起来"没对齐"
   *   2. Arco 的 .arco-table-cell 默认 display:flex，text-align 对它无效
   * 解决：表头与单元格内边距强制一致 + 单元格内部改 block 让 text-align 生效
   */
  .ana-table {
    :deep(.arco-table-th) {
      padding: 0 !important;
      background: var(--color-fill-1);

      .arco-table-cell {
        display: block !important;
        padding: 11px 14px !important;
      }
      .arco-table-th-item-title {
        display: inline !important;
        width: auto !important;
      }
    }

    :deep(.arco-table-td) {
      padding: 0 !important;

      .arco-table-cell {
        display: block !important;
        padding: 10px 14px !important;
      }
    }
  }

  // 转化率三连（主值 + 分子/分母）
  .rt-main {
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .rt-sub {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  // 排名徽章
  .rk-no {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    color: var(--color-text-3);
    font-weight: 600;
    font-size: 11.5px;
    background: var(--color-fill-2);
    border-radius: 5px;

    &.rk-1 { color: #fff; background: #f76560; }
    &.rk-2 { color: #fff; background: #ff9a2e; }
    &.rk-3 { color: #fff; background: #ffc72e; }
  }

  // 产品格
  .rk-prod {
    display: flex;
    align-items: center;
    gap: 9px;
  }

  .rk-cover {
    flex: 0 0 auto;
    width: 34px;
    height: 34px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 6px;

    img { display: block; width: 100%; height: 100%; object-fit: cover; }

    &.is-ph {
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--color-text-3);
    }
  }

  .rk-meta {
    min-width: 0;
  }

  .rk-title {
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .rk-sub {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  // 占比条
  .rk-share {
    display: flex;
    align-items: center;
    gap: 7px;
  }

  .rk-share-bar {
    flex: 1;
    min-width: 0;
    height: 5px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 3px;

    i {
      display: block;
      height: 100%;
      background: linear-gradient(90deg, rgb(var(--arcoblue-5)), rgb(var(--arcoblue-6)));
      border-radius: 3px;
    }
  }

  .rk-share-txt {
    flex: 0 0 36px;
    color: var(--color-text-2);
    font-size: 11.5px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  // 渠道格
  .ch-cell {
    display: flex;
    flex-direction: column;
    gap: 1px;
  }

  .ch-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 18px;
    white-space: nowrap;
  }

  .ch-sub {
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;
  }

  // 通用文字
  .c-strong {
    color: var(--color-text-1);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  .c-share {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
    white-space: nowrap;
  }

  .c-money {
    color: rgb(var(--green-6));
    font-weight: 500;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .c-comm {
    color: rgb(var(--red-6));
    font-weight: 500;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .c-weak {
    color: var(--color-text-3);
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
  .c-good { color: rgb(var(--green-6)); font-weight: 500; font-variant-numeric: tabular-nums; }
  .c-mid { color: rgb(var(--orange-6)); font-weight: 500; font-variant-numeric: tabular-nums; }
  .c-bad { color: rgb(var(--red-6)); font-weight: 500; font-variant-numeric: tabular-nums; }

  .mt16 { margin-top: 16px; }

  // ===== 响应式：窄屏侧栏下移 =====
  @media (max-width: 1200px) {
    .dash {
      display: block;
    }

    .right-side {
      width: 100%;
      margin-top: 16px;
    }

    // 单栏布局下不再需要撑满，恢复自然高度
    .grow { flex: 0 0 auto; }
    .pie-wrap { flex: 0 0 auto; height: 176px; }

    .data-panel { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .metric-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .visit-kpi-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  }
</style>
