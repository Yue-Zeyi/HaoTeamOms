<template>
  <div class="store h5-page">
    <!-- ==================== 搜索 ==================== -->
    <div class="search-head">
      <div class="search-box">
        <van-icon name="search" size="16" class="search-icon" />
        <input
          v-model="keyword"
          class="search-input"
          type="search"
          placeholder="搜产品名称、月租、流量…"
          @keyup.enter="applySearch"
        />
        <button v-if="keyword" class="search-clear" type="button" aria-label="清空搜索" @click="clearSearch">
          <van-icon name="cross" size="11" />
        </button>
        <button class="search-submit" type="button" @click="applySearch">搜索</button>
      </div>
    </div>

    <!-- ==================== 收货地卡片 ==================== -->
    <section class="loc-card">
      <span class="loc-glow w1"></span>
      <span class="loc-glow w2"></span>
      <div class="loc-main">
        <div class="loc-brand">
          <img v-if="cfg.site_logo" :src="cfg.site_logo" class="loc-logo" alt="" />
          <span>{{ cfg.site_name || 'HaoTeam OMS' }}</span>
        </div>
        <div class="loc-head">
          <span class="loc-label">收货地</span>
          <b>{{ regionDisplay }}</b>
        </div>
        <p class="loc-sub">{{ regionSubtitle }}</p>
        <button class="loc-switch" type="button" @click="openRegion">
          <LocationUserIcon class="loc-switch-icon" />
          <span>{{ region ? '切换收货地' : '选择收货地' }}</span>
          <van-icon name="arrow" size="10" />
        </button>
      </div>
      <div class="loc-side">
        <button class="loc-guide" type="button" @click="openNoticeFromCard">
          <span class="loc-guide-icon"><van-icon name="description" size="17" /></span>
          <span class="loc-guide-copy">
            <b>办理须知</b>
            <em>下单前必看</em>
          </span>
          <van-icon name="arrow" size="9" />
        </button>
        <div class="loc-count">
          <b>{{ cfg.product_count ?? totalCount }}</b>
          <span>款在售</span>
        </div>
      </div>
    </section>

    <!-- ==================== 筛选卡 ==================== -->
    <div class="filter-sticky">
      <section class="catalog-card">
        <div class="type-row">
          <div class="type-tabs" role="tablist" aria-label="产品类型">
            <button
              v-for="t in typeTabs"
              :key="t.code"
              type="button"
              class="type-tab"
              :class="{ active: productType === t.code }"
              role="tab"
              :aria-selected="productType === t.code"
              @click="switchType(t.code)"
            >
              {{ t.name }}
            </button>
          </div>
          <button
            type="button"
            class="filter-entry"
            :class="{ active: activeFilterCount > 0 }"
            @click="openFilter"
          >
            <van-icon name="filter-o" size="15" />
            <span>筛选</span>
            <b v-if="activeFilterCount">{{ activeFilterCount }}</b>
          </button>
        </div>

        <div class="op-row" role="tablist" aria-label="运营商">
          <button
            v-for="op in operatorTabs"
            :key="op.code"
            type="button"
            class="op-chip"
            :class="{ active: operator === op.code }"
            role="tab"
            :aria-selected="operator === op.code"
            @click="switchOperator(op.code)"
          >
            <OperatorIcon :code="op.code || 'all'" />
            <span>{{ op.name }}</span>
          </button>
        </div>
      </section>
    </div>

    <div class="catalog-meta">
      <span>共 {{ totalCount }} 款可办理产品</span>
      <van-popover
        v-model:show="sortMenuOpen"
        class="sort-popover"
        placement="bottom-end"
        theme="light"
        :show-arrow="false"
        :actions="sortActions"
        @select="onSortSelect"
      >
        <template #reference>
          <button type="button" class="sort-trigger">
            {{ currentSortLabel }}
            <van-icon name="arrow-down" size="11" />
          </button>
        </template>
        <template #action="{ action }">
          <div class="sort-menu-item" :class="{ active: sort === action.value }">
            <span class="sort-check">
              <van-icon v-if="sort === action.value" name="success" size="13" />
            </span>
            <span>{{ action.text }}</span>
          </div>
        </template>
      </van-popover>
    </div>

    <div v-if="activeFilters.length" class="active-filters">
      <button v-for="f in activeFilters" :key="f.key" type="button" class="active-chip" @click="removeFilter(f.key)">
        {{ f.label }}
        <van-icon name="cross" size="10" />
      </button>
      <button type="button" class="active-clear" @click="resetAll">清空</button>
    </div>

    <!-- ==================== 产品列表 ==================== -->
    <div class="list-wrap">
      <van-list
        v-model:loading="loading"
        :finished="finished"
        :finished-text="list.length ? '— 已经到底了 —' : ''"
        :immediate-check="false"
        @load="onLoad"
      >
        <article v-for="p in list" :key="p.id" class="p-card" @click="goDetail(p.id)">
          <div class="p-body">
            <div class="p-media" :class="{ 'has-img': !!p.cover_img }">
              <img v-if="p.cover_img" :src="p.cover_img" :alt="p.title" class="p-media-img" loading="lazy" decoding="async" />
              <template v-else>
                <b class="p-media-flow">{{ Number(p.spec_count) > 0 ? `${p.spec_count} 个规格` : isDevice(p) ? '设备' : isBroadband(p) ? bandwidthOf(p) : flowOf(p) }}</b>
                <span class="p-media-label">{{ Number(p.spec_count) > 0 ? '可选套餐' : isDevice(p) ? '实物商品' : isBroadband(p) ? '宽带速率' : '通用流量' }}</span>
              </template>
            </div>

            <div class="p-main">
              <div class="p-top">
                <h3 class="p-title">{{ p.title }}</h3>
                <span class="p-type">{{ typeLabel(p) }}</span>
              </div>
              <p v-if="!isDevice(p)" class="p-sub">{{ p.subtitle || '—' }}</p>
              <div v-if="cardTags(p).length" class="p-tags">
                <span
                  v-for="tag in cardTags(p)"
                  :key="tag"
                  class="h5-tag"
                  :class="tagTone(tag)"
                >{{ tag }}</span>
              </div>
            </div>
          </div>

          <div v-if="Number(p.spec_count) > 0" class="p-specs p-specs--multi">
            <div class="spec-summary">
              <span class="spec-summary-text">
                此产品包含 <b>{{ specCountOf(p) }}</b> 个套餐规格可选
              </span>
              <button type="button" class="spec-summary-btn" @click.stop="openSpecSheet(p)">
                查看可选套餐
                <van-icon name="arrow" size="11" />
              </button>
            </div>
          </div>
          <div v-else-if="hasSpecs(p)" class="p-specs">
            <template v-if="isDevice(p)">
              <div v-if="hasSpecValue(deliveryOf(p))" class="spec">
                <b>{{ deliveryOf(p) }}</b><span>发货方式</span>
              </div>
              <div v-if="hasSpecValue(supportedOf(p))" class="spec">
                <b>{{ supportedOf(p) }}</b><span>支持运营商</span>
              </div>
            </template>
            <template v-else-if="isBroadband(p)">
              <div v-if="monthlySpecOf(p)" class="spec spec--price">
                <b>{{ monthlySpecOf(p) }}</b><span>{{ priceLabelOf(p) }}</span>
              </div>
              <div v-if="hasSpecValue(bandwidthOf(p))" class="spec">
                <b>{{ bandwidthOf(p) }}</b><span>宽带速率</span>
              </div>
              <template v-if="Number(p.is_converged ?? 0) === 1">
                <div class="spec">
                  <b>{{ flowOf(p) }}</b><span>通用流量</span>
                </div>
                <div class="spec">
                  <b>{{ voiceOf(p) }}</b><span>通话</span>
                </div>
              </template>
              <template v-else>
                <div v-if="hasSpecValue(p.contract_period)" class="spec">
                  <b>{{ p.contract_period }}</b><span>合约期</span>
                </div>
                <div v-if="hasSpecValue(deliveryOf(p))" class="spec">
                  <b>{{ deliveryOf(p) }}</b><span>安装方式</span>
                </div>
              </template>
            </template>
            <template v-else>
              <div v-if="monthlySpecOf(p)" class="spec spec--price">
                <b>{{ monthlySpecOf(p) }}</b><span>月租</span>
              </div>
              <div v-if="hasSpecValue(flowOf(p))" class="spec">
                <b>{{ flowOf(p) }}</b><span>通用流量</span>
              </div>
              <div class="spec">
                <b>{{ directionalOf(p) }}</b><span>定向流量</span>
              </div>
              <div class="spec">
                <b>{{ voiceOf(p) }}</b><span>通话</span>
              </div>
            </template>
          </div>

          <div class="p-foot">
            <div class="p-price">
              <template v-if="isFreeProduct(p)">
                <span class="p-price-free">免费</span>
              </template>
              <template v-else>
                <span class="p-price-num">{{ paidPriceText(p) }}</span>
              </template>
              <span v-if="ageOf(p)" class="p-age-inline">{{ ageOf(p) }}</span>
            </div>
            <div class="p-actions">
              <button
                type="button"
                class="p-share"
                aria-label="分享产品"
                title="分享产品"
                @click.stop="openProductShare(p)"
              >
                <van-icon name="share-o" size="15" />
              </button>
              <button class="p-cta" @click.stop="onCardCta(p)">{{ ctaText(p) }}</button>
            </div>
          </div>
        </article>
      </van-list>

      <div v-if="loading && !list.length" class="list-loading">
        <van-loading size="24" vertical>加载产品…</van-loading>
      </div>

      <div v-if="loadMoreError && list.length" class="load-more-retry">
        <button type="button" @click="retryLoadMore">加载失败，点击重试</button>
      </div>

      <div v-if="loadError && !list.length" class="empty">
        <van-icon name="warning-o" size="32" />
        <p>{{ loadError }}</p>
        <button class="empty-btn" @click="reload">重新加载</button>
      </div>
      <div v-else-if="finished && !list.length" class="empty">
        <van-icon name="search" size="32" />
        <p>没有符合条件的产品</p>
        <button class="empty-btn" @click="resetAll">清空筛选</button>
      </div>
    </div>

    <footer class="site-foot">
      <p v-if="cfg.h5_footer">{{ cfg.h5_footer }}</p>
      <p class="foot-note">本平台仅销售正规号卡、宽带与设备，严禁转售 · 号卡/宽带需本人实名办理</p>
      <a
        v-if="cfg.site_icp"
        class="foot-icp"
        href="https://beian.miit.gov.cn/"
        target="_blank"
        rel="noopener noreferrer"
      >{{ cfg.site_icp }}</a>
    </footer>

    <!-- ==================== 可选套餐 ==================== -->
    <van-popup v-model:show="specSheetVisible" position="bottom" round :style="{ maxHeight: '82%' }">
      <div class="spec-sheet">
        <div class="h5-sheet-head">
          <span>可选套餐</span>
          <van-icon name="cross" size="16" @click="specSheetVisible = false" />
        </div>
        <div v-if="specSheetProduct" class="spec-sheet-product">{{ specSheetProduct.title }}</div>
        <div class="spec-sheet-body">
          <p class="spec-sheet-hint">
            该产品包含 <b>{{ specSheetList.length || specCountOf(specSheetProduct) }}</b> 个套餐规格，可在商品详情页选择具体套餐办理
          </p>
          <div v-if="specSheetList.length" class="spec-sheet-list">
            <div v-for="(sp, idx) in specSheetList" :key="sp.id ?? idx" class="spec-sheet-item">
              <div class="spec-sheet-item-top">
                <span class="spec-sheet-name">{{ sp.spec_name }}</span>
                <span class="spec-sheet-no">套餐 {{ idx + 1 }}</span>
              </div>
              <p v-if="sp.spec_desc" class="spec-sheet-desc">{{ sp.spec_desc }}</p>
            </div>
          </div>
          <div v-else class="spec-sheet-empty">套餐信息更新中，请进入商品详情查看</div>
        </div>
        <div class="spec-sheet-foot">
          <button type="button" class="spec-sheet-go" @click="goSpecDetail">
            去商品详情选择套餐
            <van-icon name="arrow" size="12" />
          </button>
        </div>
      </div>
    </van-popup>

    <!-- ==================== 选择收货地 ==================== -->
    <van-popup v-model:show="showRegion" position="bottom" round :style="{ height: '72%' }">
      <div class="region-sheet">
        <div class="h5-sheet-head">
          <span>选择收货地</span>
          <van-icon name="cross" size="16" @click="showRegion = false" />
        </div>
        <p class="region-hint">选择收货地，只展示该地区可办理或可安装的产品</p>
        <div class="region-search">
          <van-icon name="search" size="15" />
          <input v-model.trim="regionKeyword" type="search" placeholder="搜索省份 / 城市" />
          <button v-if="regionKeyword" type="button" aria-label="清空" @click="regionKeyword = ''">
            <van-icon name="cross" size="11" />
          </button>
        </div>
        <div class="region-body">
          <div class="region-col">
            <button class="region-row region-row--all" :class="{ active: !draftProvince }" @click="pickNationwide()">
              <span>全国（不限地区）</span>
              <van-icon v-if="!draftProvince" name="success" size="12" />
            </button>
            <button
              v-for="pv in filteredProvinces"
              :key="pv.name"
              class="region-row"
              :class="{ active: draftProvince === pv.name }"
              @click="pickProvince(pv.name)"
            >
              <span>{{ pv.name }}</span>
              <van-icon v-if="draftProvince === pv.name" name="success" size="12" />
            </button>
            <div v-if="!filteredProvinces.length" class="region-tip">未找到匹配的省份</div>
          </div>
          <div class="region-col cities">
            <button
              v-for="ct in draftCities"
              :key="ct.name"
              class="region-row"
              :class="{ active: draftCity === ct.name }"
              @click="pickCity(ct.name)"
            >
              <span>{{ ct.label }}</span>
              <van-icon v-if="draftCity === ct.name" name="success" size="12" />
            </button>
            <div v-if="!draftProvince" class="region-tip">请先选择省份</div>
            <div v-else-if="!draftCities.length" class="region-tip">未找到匹配的城市</div>
          </div>
        </div>
        <div class="region-actions">
          <button type="button" class="region-cancel" @click="resetRegion">重置为全国</button>
          <button type="button" class="region-confirm" @click="confirmRegion">查看该地区产品</button>
        </div>
      </div>
    </van-popup>

    <!-- ==================== 更多筛选 ==================== -->
    <van-popup v-model:show="showFilter" position="bottom" round>
      <div class="filter-sheet">
        <div class="h5-sheet-head">
          <span>筛选</span>
          <van-icon name="cross" size="16" @click="showFilter = false" />
        </div>

        <div class="filter-body">
          <section class="filter-group">
            <h3>产品类型</h3>
            <div class="filter-options">
              <button
                v-for="t in typeTabs"
                :key="t.code"
                type="button"
                class="h5-chip"
                :class="{ 'is-active': draftProductType === t.code }"
                @click="setDraftProductType(t.code)"
              >
                {{ t.name }}
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>运营商</h3>
            <div class="filter-op-grid">
              <button
                v-for="op in operatorTabs"
                :key="op.code"
                type="button"
                class="filter-op-chip"
                :class="{ active: draftOperator === op.code }"
                @click="draftOperator = op.code"
              >
                <OperatorIcon :code="op.code || 'all'" />
                <span>{{ op.name }}</span>
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>收货地</h3>
            <button type="button" class="filter-region-btn" @click="openFilterRegion">
              <span class="filter-region-icon"><van-icon name="location-o" size="15" /></span>
              <span class="filter-region-copy">
                <b>{{ draftRegionLabel }}</b>
                <em>选择收货地，只展示该地区可办理或可安装的产品</em>
              </span>
              <van-icon name="arrow" size="12" />
            </button>
          </section>

          <!-- 全部 / 号卡：通用筛选 -->
          <template v-if="draftProductType === '' || draftProductType === 'sim'">
            <section class="filter-group">
              <h3>资费与流量</h3>
              <div class="numeric-filters">
                <div class="numeric-row">
                  <span class="numeric-label">{{ draftProductType === '' ? '月租/年费' : '月租' }}</span>
                  <input
                    v-model="draftMonthlyMin"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最低"
                  />
                  <span class="range-sep">—</span>
                  <input
                    v-model="draftMonthlyMax"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最高"
                  />
                  <span class="range-unit">元</span>
                </div>
                <div class="numeric-row">
                  <span class="numeric-label">{{ draftProductType === '' ? '流量' : '通用流量' }}</span>
                  <input
                    v-model="draftDataMin"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最低"
                  />
                  <span class="range-sep">—</span>
                  <input
                    v-model="draftDataMax"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最高"
                  />
                  <span class="range-unit">G</span>
                </div>
                <div class="numeric-row numeric-row--single">
                  <span class="numeric-label">办理年龄</span>
                  <input
                    v-model="draftAge"
                    class="range-input is-single"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    max="120"
                    placeholder="输入年龄"
                  />
                  <span class="range-unit">岁</span>
                </div>
              </div>
            </section>

            <section class="filter-group">
              <h3>号码选择</h3>
              <div class="filter-options">
                <button
                  v-for="f in selectNumberOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftSelectNumber === f.code }"
                  @click="draftSelectNumber = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>

            <section class="filter-group">
              <h3>照片材料</h3>
              <div class="filter-options">
                <button
                  v-for="f in photoNeedOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftPhotoNeed === f.code }"
                  @click="draftPhotoNeed = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
              <p class="filter-hint">单照=1张材料照；三照=身份证正反面+手持；四照=三照+补充材料</p>
            </section>

            <section class="filter-group">
              <h3>付费方式</h3>
              <div class="filter-options">
                <button
                  v-for="f in payOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftPayType === f.code }"
                  @click="draftPayType = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>
            <p v-if="draftProductType === ''" class="filter-hint">
              选择上方号卡、宽带或设备后，可使用对应类型的专属筛选
            </p>
          </template>

          <!-- 宽带 -->
          <template v-else-if="draftProductType === 'broadband'">
            <section class="filter-group">
              <h3>月租 / 年费</h3>
              <div class="numeric-filters">
                <div class="numeric-row">
                  <span class="numeric-label">费用</span>
                  <input
                    v-model="draftMonthlyMin"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最低"
                  />
                  <span class="range-sep">—</span>
                  <input
                    v-model="draftMonthlyMax"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最高"
                  />
                  <span class="range-unit">元</span>
                </div>
              </div>
            </section>

            <section class="filter-group">
              <h3>付费周期</h3>
              <div class="filter-options">
                <button
                  v-for="f in broadbandPaymentOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftBroadbandPaymentModel === f.code }"
                  @click="draftBroadbandPaymentModel = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>

            <section class="filter-group">
              <h3>宽带类型</h3>
              <div class="filter-options">
                <button
                  v-for="f in broadbandTypeOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftIsConverged === f.code }"
                  @click="draftIsConverged = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>

            <section class="filter-group">
              <h3>宽带速率</h3>
              <div class="filter-options">
                <button
                  v-for="f in broadbandRateOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': String(draftBroadbandRateMin) === f.code }"
                  @click="draftBroadbandRateMin = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>

            <section class="filter-group">
              <h3>安装费</h3>
              <div class="filter-options">
                <button
                  v-for="f in installFeeOptions"
                  :key="f.code"
                  type="button"
                  class="h5-chip"
                  :class="{ 'is-active': draftInstallFee === f.code }"
                  @click="draftInstallFee = f.code"
                >
                  {{ f.name }}
                </button>
              </div>
            </section>
          </template>

          <!-- 设备 -->
          <template v-else-if="draftProductType === 'device'">
            <section class="filter-group">
              <h3>售价范围</h3>
              <div class="numeric-filters">
                <div class="numeric-row">
                  <span class="numeric-label">售价</span>
                  <input
                    v-model="draftPriceMin"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最低"
                  />
                  <span class="range-sep">—</span>
                  <input
                    v-model="draftPriceMax"
                    class="range-input"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    placeholder="最高"
                  />
                  <span class="range-unit">元</span>
                </div>
              </div>
              <p class="filter-hint">设备可按售价筛选；支持运营商可在上方「运营商」中选择</p>
            </section>
          </template>

          <section class="filter-group filter-group--sort">
            <h3>排序方式</h3>
            <div class="filter-options">
              <button
                v-for="s in draftSortTabs"
                :key="s.code"
                type="button"
                class="h5-chip"
                :class="{ 'is-active': draftSort === s.code }"
                @click="draftSort = s.code"
              >
                {{ s.name }}
              </button>
            </div>
          </section>
        </div>

        <div class="filter-actions">
          <button class="filter-reset" @click="resetFilter">重置筛选</button>
          <button class="filter-apply" @click="applyFilter">查看产品</button>
        </div>
      </div>
    </van-popup>

    <!-- ==================== 分享产品海报 ==================== -->
    <van-popup
      v-model:show="showProductShare"
      position="bottom"
      round
      :style="{ maxHeight: '92%' }"
    >
      <div class="share-sheet">
        <div class="h5-sheet-head">
          <span>分享产品海报</span>
          <van-icon name="cross" size="16" @click="showProductShare = false" />
        </div>
        <div class="share-poster-body">
          <div v-if="productShareLoading || !shareProduct" class="share-loading">
            <van-loading size="24" vertical>正在生成海报…</van-loading>
          </div>
          <SharePoster
            v-else-if="shareCfg"
            :bg-url="posterUrl(shareCfg.poster.product_bg)"
            :qr-box="shareCfg.poster.product_qr"
            :img-box="shareCfg.poster.product_img"
            :product-img="productPosterImage"
            :base-link="productPosterBase"
          />
        </div>
      </div>
    </van-popup>

    <StoreBottomNav active="home" />
    <NoticePopup v-model:show="showNotice" :notice="cfg.h5_notice" />
    <AiCardChat with-tabbar />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { isBroadbandProduct, isDeviceProduct, productAgeText, productBandwidthText, productFlowText, productDirectionalText, productVoiceText, productMonthlyText, productPriceLabel, productDeliveryText, productSupportedOperatorsText } from '../utils/productView';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import {
    fetchSiteConfig, fetchIpLocation, getProductList, getShareConfig, getShareProduct,
    ProductCard, ShareConfig, SiteConfig, OPERATOR_LIST,
  } from '../api';
  import AiCardChat from '../components/AiCardChat.vue';
  import StoreBottomNav from '../components/StoreBottomNav.vue';
  import OperatorIcon from '../components/OperatorIcon.vue';
  import LocationUserIcon from '../components/LocationUserIcon.vue';
  import SharePoster from './components/SharePoster.vue';
  import NoticePopup from './components/NoticePopup.vue';
  import { promoOf, shopRoute, shopUrl, normalizeOrigin } from '../utils/promo';
  import { initWechatShare } from '../utils/wechatShare';
  import { absoluteAsset, setPageSeo } from '../utils/seo';
  import { tagTone } from '../utils/tagTone';
  import { buildRedirectUrl, openRedirectUrl } from '../utils/redirect';

  interface ProductPosterData {
    id: number;
    title: string;
    cover_img: string;
    monthly_fee: string | null;
    product_type: string;
  }

  const router = useRouter();
  const route = useRoute();

  /** 当前店铺与渠道（路径 /s/{shop}/c/{channel}），实时归因，不做缓存 */
  const promo = computed(() => promoOf(route.params));

  /* ---------------- 站点配置 ---------------- */
  const cfg = ref<SiteConfig>({});

  /* ---------------- 筛选状态 ---------------- */
  const productType = ref('');
  const operator = ref('');
  const sort = ref('default');
  const payType = ref('');
  const photoNeed = ref('');
  const selectNumber = ref('');
  const monthlyMin = ref<string | number>('');
  const monthlyMax = ref<string | number>('');
  const dataMin = ref<string | number>('');
  const dataMax = ref<string | number>('');
  const age = ref<string | number>('');
  const broadbandPaymentModel = ref('');
  const isConverged = ref('');
  const broadbandRateMin = ref('');
  const installFee = ref('');
  const priceMin = ref<string | number>('');
  const priceMax = ref<string | number>('');
  const keyword = ref('');
  const region = ref<{ province: string; city: string } | null>(null);
  const regionAuto = ref(false);
  let regionTouched = false;

  const operatorTabs = [{ code: '', name: '全部', color: '' }, ...OPERATOR_LIST];
  const typeTabs = [
    { code: '', name: '全部' },
    { code: 'sim', name: '号卡' },
    { code: 'broadband', name: '宽带' },
    { code: 'device', name: '设备' },
  ];
  const sortMenuOpen = ref(false);
  const buildSortTabs = (type: string) => {
    if (type === 'broadband') {
      return [
        { code: 'default', name: '综合排序' },
        { code: 'new', name: '最新上架' },
        { code: 'price', name: '资费从低到高' },
        { code: 'rate', name: '速率从高到低' },
      ];
    }
    if (type === 'device') {
      return [
        { code: 'default', name: '综合排序' },
        { code: 'new', name: '最新上架' },
        { code: 'price', name: '售价从低到高' },
      ];
    }
    if (type === 'sim') {
      return [
        { code: 'default', name: '综合排序' },
        { code: 'new', name: '最新上架' },
        { code: 'price', name: '月租从低到高' },
        { code: 'data', name: '流量从多到少' },
      ];
    }
    return [
      { code: 'default', name: '综合排序' },
      { code: 'new', name: '最新上架' },
      { code: 'price', name: '最低资费' },
      { code: 'data', name: '最多流量' },
    ];
  };
  const sortTabs = computed(() => buildSortTabs(productType.value));
  const sortActions = computed(() => sortTabs.value.map((t) => ({ text: t.name, value: t.code })));
  const currentSortLabel = computed(
    () => sortTabs.value.find((t) => t.code === sort.value)?.name ?? '综合排序',
  );

  const cityLabel = (province: string, city: string): string => {
    if (!city) return province;
    if (city === '市辖区' || city === province) return province;
    if (city === '县') return `${province}（郊县）`;
    return city;
  };
  const regionLabel = computed(() => {
    if (!region.value) return '全国';
    return region.value.city ? cityLabel(region.value.province, region.value.city) : region.value.province;
  });
  const regionDisplay = computed(() => (region.value ? regionLabel.value : '全国（不限）'));
  const regionSubtitle = computed(() => {
    if (!region.value) return '选择收货地，只展示当地可办理的产品';
    return regionAuto.value ? '已按网络定位筛选，请确认收货地' : '已按收货地筛选，请确认收货地';
  });
  const photoNeedOptions = [
    { code: '', name: '全部' },
    { code: 'single', name: '单照' },
    { code: 'three', name: '三照' },
    { code: 'four', name: '四照' },
    { code: 'none', name: '无需照片' },
  ];
  const selectNumberOptions = [
    { code: '', name: '全部' },
    { code: '1', name: '可选号' },
    { code: '0', name: '随机分配' },
  ];
  const payOptions = [
    { code: '', name: '全部' },
    { code: 'free', name: '免费申领' },
    { code: 'paid', name: '需要付费' },
  ];
  const broadbandPaymentOptions = [
    { code: '', name: '全部' },
    { code: '0', name: '包月' },
    { code: '1', name: '包年' },
  ];
  const broadbandTypeOptions = [
    { code: '', name: '全部' },
    { code: '0', name: '单宽' },
    { code: '1', name: '融合宽带' },
  ];
  const broadbandRateOptions = [
    { code: '', name: '全部' },
    { code: '100', name: '100M及以上' },
    { code: '300', name: '300M及以上' },
    { code: '500', name: '500M及以上' },
    { code: '1000', name: '1000M及以上' },
  ];
  const installFeeOptions = [
    { code: '', name: '全部' },
    { code: 'free', name: '免安装费' },
    { code: 'paid', name: '有安装费' },
  ];

  /* ---------------- 筛选面板 ---------------- */
  const showFilter = ref(false);
  const draftProductType = ref(productType.value);
  const draftOperator = ref(operator.value);
  const draftSort = ref(sort.value);
  const draftRegion = ref<{ province: string; city: string } | null>(null);
  const regionPickerForFilter = ref(false);
  const draftSortTabs = computed(() => buildSortTabs(draftProductType.value));
  const draftRegionLabel = computed(() => {
    if (!draftRegion.value) return '全国（不限地区）';
    const { province, city } = draftRegion.value;
    return city ? cityLabel(province, city) : province;
  });
  const draftPayType = ref(payType.value);
  const draftPhotoNeed = ref(photoNeed.value);
  const draftSelectNumber = ref(selectNumber.value);
  const draftMonthlyMin = ref(monthlyMin.value);
  const draftMonthlyMax = ref(monthlyMax.value);
  const draftDataMin = ref(dataMin.value);
  const draftDataMax = ref(dataMax.value);
  const draftAge = ref(age.value);
  const draftBroadbandPaymentModel = ref(broadbandPaymentModel.value);
  const draftIsConverged = ref(isConverged.value);
  const draftBroadbandRateMin = ref(broadbandRateMin.value);
  const draftInstallFee = ref(installFee.value);
  const draftPriceMin = ref(priceMin.value);
  const draftPriceMax = ref(priceMax.value);

  type FilterKey =
    | 'region'
    | 'payType'
    | 'photoNeed'
    | 'selectNumber'
    | 'monthly'
    | 'data'
    | 'age'
    | 'broadbandPaymentModel'
    | 'isConverged'
    | 'broadbandRateMin'
    | 'installFee'
    | 'price';

  const labelOf = (list: Array<{ code: string; name: string }>, code: string) =>
    list.find((x) => x.code === code)?.name ?? '';

  /** input[type=number] 的 v-model 会给出 number，统一转成字符串再处理 */
  const textOf = (v: string | number): string => String(v ?? '').trim();

  const rangeLabel = (
    name: string,
    min: string | number,
    max: string | number,
    unit: string,
  ): string => {
    const a = textOf(min);
    const b = textOf(max);
    if (!a && !b) return '';
    if (a && b) return `${name} ${a}-${b}${unit}`;
    return a ? `${name} ≥${a}${unit}` : `${name} ≤${b}${unit}`;
  };

  const activeFilters = computed(() => {
    const out: Array<{ key: FilterKey; label: string }> = [];
    // 收货地已在上方收货地卡片展示，这里不再重复显示为筛选条件
    if (payType.value) out.push({ key: 'payType', label: labelOf(payOptions, payType.value) });
    if (photoNeed.value) out.push({ key: 'photoNeed', label: labelOf(photoNeedOptions, photoNeed.value) });
    if (selectNumber.value) out.push({ key: 'selectNumber', label: labelOf(selectNumberOptions, selectNumber.value) });

    const monthly = rangeLabel('月租/年费', monthlyMin.value, monthlyMax.value, '元');
    if (monthly) out.push({ key: 'monthly', label: monthly });
    const data = rangeLabel('流量', dataMin.value, dataMax.value, 'G');
    if (data) out.push({ key: 'data', label: data });
    const ageText = textOf(age.value);
    if (ageText) out.push({ key: 'age', label: `年龄 ${ageText}岁` });
    if (broadbandPaymentModel.value) {
      const text = labelOf(broadbandPaymentOptions, broadbandPaymentModel.value);
      if (text) out.push({ key: 'broadbandPaymentModel', label: `付费周期 ${text}` });
    }
    if (isConverged.value) {
      const text = labelOf(broadbandTypeOptions, isConverged.value);
      if (text) out.push({ key: 'isConverged', label: `宽带类型 ${text}` });
    }
    if (broadbandRateMin.value) {
      out.push({ key: 'broadbandRateMin', label: `宽带速率 ≥${broadbandRateMin.value}M` });
    }
    if (installFee.value) {
      const text = labelOf(installFeeOptions, installFee.value);
      if (text) out.push({ key: 'installFee', label: text });
    }
    const price = rangeLabel('售价', priceMin.value, priceMax.value, '元');
    if (price) out.push({ key: 'price', label: price });
    return out;
  });
  const activeFilterCount = computed(() => {
    let count = activeFilters.value.length;
    if (productType.value) count++;
    if (operator.value) count++;
    if (sort.value !== 'default') count++;
    return count;
  });

  const openFilter = () => {
    draftProductType.value = productType.value;
    draftOperator.value = operator.value;
    draftSort.value = sort.value;
    draftRegion.value = region.value ? { ...region.value } : null;
    draftPayType.value = payType.value;
    draftPhotoNeed.value = photoNeed.value;
    draftSelectNumber.value = selectNumber.value;
    draftMonthlyMin.value = monthlyMin.value;
    draftMonthlyMax.value = monthlyMax.value;
    draftDataMin.value = dataMin.value;
    draftDataMax.value = dataMax.value;
    draftAge.value = age.value;
    draftBroadbandPaymentModel.value = broadbandPaymentModel.value;
    draftIsConverged.value = isConverged.value;
    draftBroadbandRateMin.value = broadbandRateMin.value;
    draftInstallFee.value = installFee.value;
    draftPriceMin.value = priceMin.value;
    draftPriceMax.value = priceMax.value;
    regionPickerForFilter.value = false;
    showFilter.value = true;
  };

  const applyFilter = () => {
    const prevRegion = region.value;
    const nextRegion = draftRegion.value;
    const regionChanged = (prevRegion?.province || '') !== (nextRegion?.province || '')
      || (prevRegion?.city || '') !== (nextRegion?.city || '');

    productType.value = draftProductType.value;
    operator.value = draftOperator.value;
    sort.value = draftSort.value;
    region.value = nextRegion ? { ...nextRegion } : null;
    if (regionChanged) {
      regionAuto.value = false;
      regionTouched = true;
      persistRegion();
    }
    payType.value = draftPayType.value;
    photoNeed.value = draftPhotoNeed.value;
    selectNumber.value = draftSelectNumber.value;
    monthlyMin.value = draftMonthlyMin.value;
    monthlyMax.value = draftMonthlyMax.value;
    dataMin.value = draftDataMin.value;
    dataMax.value = draftDataMax.value;
    age.value = draftAge.value;
    broadbandPaymentModel.value = draftBroadbandPaymentModel.value;
    isConverged.value = draftIsConverged.value;
    broadbandRateMin.value = draftBroadbandRateMin.value;
    installFee.value = draftInstallFee.value;
    priceMin.value = draftPriceMin.value;
    priceMax.value = draftPriceMax.value;
    showFilter.value = false;
    reload();
  };

  const resetFilter = () => {
    productType.value = '';
    operator.value = '';
    sort.value = 'default';
    region.value = null;
    regionAuto.value = false;
    regionTouched = true;
    persistRegion();
    payType.value = '';
    photoNeed.value = '';
    selectNumber.value = '';
    monthlyMin.value = '';
    monthlyMax.value = '';
    dataMin.value = '';
    dataMax.value = '';
    age.value = '';
    broadbandPaymentModel.value = '';
    isConverged.value = '';
    broadbandRateMin.value = '';
    installFee.value = '';
    priceMin.value = '';
    priceMax.value = '';
    showFilter.value = false;
    reload();
  };

  /** 在筛选面板内切换类型：先清掉草稿里不适用的条件 */
  const clearIncompatibleDraftFilters = (type: string) => {
    if (type !== 'sim' && type !== '') {
      draftDataMin.value = '';
      draftDataMax.value = '';
      draftAge.value = '';
      draftSelectNumber.value = '';
      draftPhotoNeed.value = '';
    }
    if (type !== 'broadband') {
      draftBroadbandPaymentModel.value = '';
      draftIsConverged.value = '';
      draftBroadbandRateMin.value = '';
      draftInstallFee.value = '';
    }
    if (type !== 'device') {
      draftPriceMin.value = '';
      draftPriceMax.value = '';
    }
    if (type !== 'sim' && type !== 'broadband' && type !== '') {
      draftMonthlyMin.value = '';
      draftMonthlyMax.value = '';
    }
    if (type === 'broadband' || type === 'device') {
      draftPayType.value = '';
    }
  };

  const setDraftProductType = (type: string) => {
    if (draftProductType.value === type) return;
    draftProductType.value = type;
    clearIncompatibleDraftFilters(type);
    if (!draftSortTabs.value.some((t) => t.code === draftSort.value)) {
      draftSort.value = 'default';
    }
  };

  const removeFilter = (key: FilterKey) => {
    if (key === 'region') {
      region.value = null;
      regionAuto.value = false;
      regionTouched = true;
      persistRegion();
    }
    if (key === 'payType') payType.value = '';
    if (key === 'photoNeed') photoNeed.value = '';
    if (key === 'selectNumber') selectNumber.value = '';
    if (key === 'monthly') {
      monthlyMin.value = '';
      monthlyMax.value = '';
    }
    if (key === 'data') {
      dataMin.value = '';
      dataMax.value = '';
    }
    if (key === 'age') age.value = '';
    if (key === 'broadbandPaymentModel') broadbandPaymentModel.value = '';
    if (key === 'isConverged') isConverged.value = '';
    if (key === 'broadbandRateMin') broadbandRateMin.value = '';
    if (key === 'installFee') installFee.value = '';
    if (key === 'price') {
      priceMin.value = '';
      priceMax.value = '';
    }
    reload();
  };

  /** 切换产品类型时清掉不适用于新类型的筛选，避免隐藏条件把结果筛空 */
  const clearIncompatibleFilters = (type: string) => {
    if (type !== 'sim' && type !== '') {
      dataMin.value = '';
      dataMax.value = '';
      age.value = '';
      selectNumber.value = '';
      photoNeed.value = '';
    }
    if (type !== 'broadband') {
      broadbandPaymentModel.value = '';
      isConverged.value = '';
      broadbandRateMin.value = '';
      installFee.value = '';
    }
    if (type !== 'device') {
      priceMin.value = '';
      priceMax.value = '';
    }
    if (type !== 'sim' && type !== 'broadband' && type !== '') {
      monthlyMin.value = '';
      monthlyMax.value = '';
    }
    if (type === 'broadband' || type === 'device') {
      payType.value = '';
    }
  };

  /* ---------------- 列表 ---------------- */
  const list = ref<ProductCard[]>([]);
  const page = ref(0);
  const loading = ref(false);
  const finished = ref(false);
  const totalCount = ref(0);
  const loadError = ref('');
  const loadMoreError = ref(false);
  let reqId = 0;

  const onLoad = async () => {
    if (finished.value) {
      loading.value = false;
      return;
    }
    const token = ++reqId;
    const next = page.value + 1;
    loadMoreError.value = false;
    if (next === 1) loadError.value = '';
    try {
      const res = await getProductList({
        page: next,
        pageSize: 10,
        operator: operator.value || undefined,
        productType: productType.value || undefined,
        sort: sort.value,
        payType: payType.value || undefined,
        photoRequirement: photoNeed.value || undefined,
        selectNumber: selectNumber.value || undefined,
        monthlyMin: textOf(monthlyMin.value) || undefined,
        monthlyMax: textOf(monthlyMax.value) || undefined,
        dataMin: textOf(dataMin.value) || undefined,
        dataMax: textOf(dataMax.value) || undefined,
        age: textOf(age.value) || undefined,
        broadbandPaymentModel: broadbandPaymentModel.value || undefined,
        isConverged: isConverged.value || undefined,
        broadbandRateMin: textOf(broadbandRateMin.value) || undefined,
        installFee: installFee.value || undefined,
        priceMin: textOf(priceMin.value) || undefined,
        priceMax: textOf(priceMax.value) || undefined,
        keyword: keyword.value.trim() || undefined,
        province: region.value?.province || undefined,
        city: region.value?.city || undefined,
      });
      if (token !== reqId) return;
      if (next === 1) totalCount.value = Number(res.data.total ?? 0);
      page.value = next;
      list.value = next === 1 ? res.data.list : [...list.value, ...res.data.list];
      finished.value = list.value.length >= totalCount.value || res.data.list.length === 0;
    } catch (e: any) {
      if (token === reqId) {
        if (next === 1) {
          list.value = [];
          totalCount.value = 0;
          loadError.value = e.message || '加载失败，请检查网络后重试';
        } else {
          // 翻页失败不能标记 finished，保留已加载列表并展示重试入口
          loadMoreError.value = true;
        }
      }
    } finally {
      if (token === reqId) loading.value = false;
    }
  };

  const retryLoadMore = () => {
    if (loading.value) return;
    loadMoreError.value = false;
    loading.value = true;
    onLoad();
  };

  const reload = () => {
    // 不因 loading 提前 return：筛选/搜索/定位变更必须发出新请求，旧请求由 reqId 丢弃
    page.value = 0;
    list.value = [];
    finished.value = false;
    loadError.value = '';
    loadMoreError.value = false;
    loading.value = true;
    onLoad();
  };

  const switchType = (code: string) => {
    if (productType.value === code) return;
    productType.value = code;
    clearIncompatibleFilters(code);
    if (!sortTabs.value.some((t) => t.code === sort.value)) {
      sort.value = 'default';
    }
    reload();
  };

  const onSortSelect = (action: { value?: string }) => {
    const next = String(action?.value ?? 'default');
    sortMenuOpen.value = false;
    if (sort.value === next) return;
    sort.value = next;
    reload();
  };

  const switchOperator = (code: string) => {
    if (operator.value === code) return;
    operator.value = code;
    reload();
  };

  const applySearch = () => {
    reload();
  };

  const clearSearch = () => {
    keyword.value = '';
    reload();
  };

  const resetAll = () => {
    productType.value = '';
    operator.value = '';
    sort.value = 'default';
    payType.value = '';
    photoNeed.value = '';
    selectNumber.value = '';
    monthlyMin.value = '';
    monthlyMax.value = '';
    dataMin.value = '';
    dataMax.value = '';
    age.value = '';
    broadbandPaymentModel.value = '';
    isConverged.value = '';
    broadbandRateMin.value = '';
    installFee.value = '';
    priceMin.value = '';
    priceMax.value = '';
    keyword.value = '';
    region.value = null;
    regionAuto.value = false;
    regionTouched = true;
    persistRegion();
    reload();
  };

  /* ---------------- 地区 ---------------- */
  const showRegion = ref(false);

  type RCity = { code: string; name: string; short?: string; children?: any[] };
  type RProvince = { code: string; name: string; short?: string; children: RCity[] };
  const regions = ref<RProvince[]>([]);

  const draftProvince = ref('');
  const draftCity = ref('');
  const regionKeyword = ref('');

  const filteredProvinces = computed(() => {
    const kw = regionKeyword.value.trim().toLowerCase();
    if (!kw) return regions.value;
    return regions.value.filter((pv) => {
      if (`${pv.name} ${pv.short ?? ''}`.toLowerCase().includes(kw)) return true;
      return (pv.children ?? []).some((ct) =>
        `${ct.name} ${ct.short ?? ''} ${cityLabel(pv.name, ct.name)}`.toLowerCase().includes(kw)
      );
    });
  });

  /** 右侧市级列表：name 提交给后端（国标原始名），label 供用户阅读 */
  const draftCities = computed(() => {
    if (!draftProvince.value) return [];
    const pv = regions.value.find((x) => x.name === draftProvince.value);
    if (!pv) return [];
    const kw = regionKeyword.value.trim().toLowerCase();
    const rows = (pv.children ?? []).map((c) => ({
      name: c.name,
      label: cityLabel(pv.name, c.name),
    }));
    if (!kw) return rows;
    const matched = rows.filter((row) =>
      `${row.name} ${row.label}`.toLowerCase().includes(kw)
    );
    return matched.length ? matched : rows;
  });

  const openRegion = () => {
    regionPickerForFilter.value = false;
    regionKeyword.value = '';
    draftProvince.value = region.value?.province ?? '';
    draftCity.value = region.value?.city ?? '';
    showRegion.value = true;
  };

  const openFilterRegion = () => {
    regionPickerForFilter.value = true;
    regionKeyword.value = '';
    draftProvince.value = draftRegion.value?.province ?? '';
    draftCity.value = draftRegion.value?.city ?? '';
    showRegion.value = true;
  };

  /** 点省份只切换右侧城市列表，不关闭弹窗 */
  const pickNationwide = () => {
    draftProvince.value = '';
    draftCity.value = '';
  };

  const pickProvince = (province: string) => {
    draftProvince.value = province;
    draftCity.value = '';
  };

  const pickCity = (city: string) => {
    draftCity.value = city;
  };

  const confirmRegion = () => {
    if (regionPickerForFilter.value) {
      draftRegion.value = draftProvince.value
        ? { province: draftProvince.value, city: draftCity.value }
        : null;
      showRegion.value = false;
      return;
    }
    applyRegion(draftProvince.value, draftCity.value);
  };

  const resetRegion = () => {
    draftProvince.value = '';
    draftCity.value = '';
    if (regionPickerForFilter.value) {
      draftRegion.value = null;
      showRegion.value = false;
      return;
    }
    applyRegion('', '');
  };

  const applyRegion = (province: string, city: string) => {
    draftProvince.value = province;
    draftCity.value = city;
    region.value = province ? { province, city } : null;
    draftRegion.value = region.value ? { ...region.value } : null;
    regionAuto.value = false;
    regionTouched = true;
    persistRegion();
    showRegion.value = false;
    reload();
  };

  const persistRegion = () => {
    try {
      localStorage.setItem('h5-region', JSON.stringify(region.value));
    } catch {
      /* 隐私模式忽略 */
    }
  };

  /* ---------------- 展示辅助（统一产品展示模型） ---------------- */
  const isBroadband = (p: ProductCard) => isBroadbandProduct(p);
  const isDevice = (p: ProductCard) => isDeviceProduct(p);
  const typeLabel = (p: ProductCard) => (isDevice(p) ? '设备' : isBroadband(p) ? '宽带' : '号卡');
  const bandwidthOf = (p: ProductCard) => productBandwidthText(p);
  const supportedOf = (p: ProductCard) => productSupportedOperatorsText(p);
  const flowOf = (p: ProductCard) => productFlowText(p);
  const ageOf = (p: ProductCard) => productAgeText(p);
  const directionalOf = (p: ProductCard) => {
    const v = productDirectionalText(p);
    return hasSpecValue(v) ? v : '0G';
  };
  const voiceOf = (p: ProductCard) => {
    const v = productVoiceText(p);
    return hasSpecValue(v) ? v : '—';
  };
  const monthlySpecOf = (p: ProductCard) => {
    const v = productMonthlyText(p);
    return v === '—' ? '' : v;
  };
  const priceLabelOf = (p: ProductCard) => productPriceLabel(p);
  const isFreeProduct = (p: ProductCard) => Number(p.sale_price ?? 0) <= 0;
  const paidPriceText = (p: ProductCard) => {
    const price = Number(p.sale_price ?? 0);
    return `¥${price.toFixed(2).replace(/\.?0+$/, '')}`;
  };
  const deliveryOf = (p: ProductCard) => productDeliveryText(p);

  /** 空值 / 无意义占位值不渲染规格 */
  const hasSpecValue = (v: unknown): boolean => {
    const s = String(v ?? '').trim();
    return s !== '' && s !== '—' && s !== '无' && s !== '0' && s !== '0G';
  };

  /** 只显示有值的规格；空字段不再占一列显示「—」 */
  const hasSpecs = (p: ProductCard): boolean => {
    if (isDevice(p)) {
      return hasSpecValue(deliveryOf(p)) || hasSpecValue(supportedOf(p));
    }
    if (isBroadband(p)) {
      return hasSpecValue(bandwidthOf(p)) || hasSpecValue(p.contract_period) || hasSpecValue(deliveryOf(p));
    }
    // 定向流量固定展示（无值显示 0G），所以普通号卡始终有规格行
    return true;
  };

  /** 卡片展示全部产品卖点；多规格不再额外拼接「多规格可选」标签，改由套餐列表展示 */
  const cardTags = (p: ProductCard): string[] => {
    return (p.selling_points ?? []).filter(Boolean);
  };

  const specListOf = (p: ProductCard) =>
    Array.isArray(p.specs) ? p.specs.filter((s) => !!s && !!s.spec_name) : [];

  const specCountOf = (p: ProductCard | null): number =>
    p ? (specListOf(p).length || Number(p.spec_count) || 0) : 0;

  /** 卡片点击「查看可选套餐」弹出规格信息 */
  const specSheetVisible = ref(false);
  const specSheetProduct = ref<ProductCard | null>(null);
  const specSheetList = computed(() =>
    specSheetProduct.value ? specListOf(specSheetProduct.value) : []
  );
  const openSpecSheet = (p: ProductCard) => {
    specSheetProduct.value = p;
    specSheetVisible.value = true;
  };
  const goSpecDetail = () => {
    const id = specSheetProduct.value?.id;
    specSheetVisible.value = false;
    if (id) goDetail(id);
  };

  /** 跳转办理显示「立即办理」，其余按付费/免费展示购买/领取 */
  const ctaText = (p: ProductCard): string => {
    if (Number(p.service_mode) === 1 && p.redirect_url) return '立即办理';
    return isFreeProduct(p) ? '立即领取' : '立即购买';
  };

  /* ---------------- 交互 ---------------- */
  const shareCfg = ref<ShareConfig | null>(null);
  const shareCfgLoading = ref(false);
  const showProductShare = ref(false);
  const productShareLoading = ref(false);
  const shareProduct = ref<ProductPosterData | null>(null);
  const productShareTarget = ref<ProductCard | null>(null);

  /** 分享/海报统一用后台配置的站点域名，避免管理端/内网域名被复制出去 */
  const siteBase = computed(() => normalizeOrigin(cfg.value.site_url));

  /** 海报底图/产品图可能是 /storage 相对路径，统一转成绝对地址 */
  const posterUrl = (url: string): string => {
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    return url.startsWith('/') ? `${siteBase.value}${url}` : `${siteBase.value}/${url}`;
  };

  const productPosterBase = computed(() => {
    const p = productShareTarget.value;
    if (!p) return '';
    return shopUrl('detail', promo.value, p.id, cfg.value.site_url);
  });

  /** 产品图走后端同源代理：上游外链没有 CORS 时 Canvas 也能绘制 */
  const productPosterImage = computed(() => {
    const p = shareProduct.value;
    if (!p?.cover_img) return '';
    return `${siteBase.value}/h5/share/productImage?id=${p.id}`;
  });

  const ensureShareCfg = async (): Promise<ShareConfig | null> => {
    if (shareCfg.value) return shareCfg.value;
    if (shareCfgLoading.value) return null;
    shareCfgLoading.value = true;
    try {
      shareCfg.value = await getShareConfig(promo.value.user || undefined);
      return shareCfg.value;
    } catch (e: any) {
      showToast(e?.message || '海报配置加载失败');
      return null;
    } finally {
      shareCfgLoading.value = false;
    }
  };

  const loadProductPoster = async (p: ProductCard) => {
    productShareLoading.value = true;
    try {
      const config = await ensureShareCfg();
      if (!config) {
        showProductShare.value = false;
        return;
      }
      shareProduct.value = await getShareProduct(p.id);
    } catch (e: any) {
      showToast(e?.message || '产品海报加载失败');
      showProductShare.value = false;
    } finally {
      productShareLoading.value = false;
    }
  };

  const openProductShare = (p: ProductCard) => {
    productShareTarget.value = p;
    shareProduct.value = null;
    showProductShare.value = true;
    void loadProductPoster(p);
  };

  const goDetail = (id: number) => router.push(shopRoute('detail', { id }, promo.value));

  /** 卡片按钮：直接跳转外链模式不打开详情；下架产品仍进入详情查看 */
  const onCardCta = (p: ProductCard) => {
    if (Number(p.status ?? 1) !== 2 && Number(p.service_mode) === 1 && p.redirect_url) {
      if (openRedirectUrl(buildRedirectUrl(p.redirect_url))) return;
      showToast('跳转链接无效，请联系店铺客服');
      return;
    }
    goDetail(p.id);
  };

  const showNotice = ref(false);
  const openNoticeFromCard = () => {
    showNotice.value = true;
  };

  /** 首次进入且未保存过收货地时，按网络 IP 推荐省/市（不覆盖用户手动选择） */
  const detectRegionByIp = async () => {
    if (region.value || regionTouched) return;
    const loc = await fetchIpLocation();
    if (!loc?.province || regionTouched || region.value) return;
    const pv = regions.value.find(
      (x) => x.name === loc.province || (!!x.short && x.short === loc.province),
    );
    if (!pv) return;
    let city = '';
    if (loc.city) {
      const raw = (pv.children ?? []).find(
        (c) => c.name === loc.city || cityLabel(pv.name, c.name) === loc.city || (!!c.short && c.short === loc.city),
      );
      if (raw) city = raw.name;
    }
    if (regionTouched || region.value) return;
    region.value = { province: pv.name, city };
    regionAuto.value = true;
    reload();
  };

  onMounted(async () => {
    try {
      const r = await fetch('/storage/regions.json');
      regions.value = r.ok ? (await r.json()) : [];
    } catch {
      regions.value = [];
    }

    try {
      const saved = localStorage.getItem('h5-region');
      if (saved) {
        const r = JSON.parse(saved);
        if (r?.province) region.value = { province: r.province, city: r.city || '' };
      }
      // 兼容旧版缓存的「美化城市名」（如直辖市省名），回写成区划原始名
      const pv = regions.value.find((x) => x.name === region.value?.province);
      if (pv && region.value?.city) {
        const raw = pv.children.find((c) => c.name === region.value?.city || cityLabel(pv.name, c.name) === region.value?.city);
        if (raw) region.value = { province: pv.name, city: raw.name };
      }
    } catch {
      /* 忽略损坏缓存 */
    }
    const hadSavedRegion = !!region.value;

    // 站点配置与商品列表并行：配置接口慢时不再阻塞首屏商品
    const configPromise = fetchSiteConfig(promo.value.user || undefined);
    loading.value = true;
    onLoad();
    if (!hadSavedRegion) {
      void detectRegionByIp();
    }

    try {
      const c = (await configPromise) ?? {};
      cfg.value = c;
      if (c.site_name) {
        // 店铺首页 SEO：渠道链接与店铺链接内容相同，canonical 统一指向不带 /c/ 的店铺链接
        const siteName = String(c.site_name);
        const siteOrigin = normalizeOrigin(c.site_url);
        const shop = promo.value.user;
        const canonical = shop ? `${siteOrigin}/site/s/${shop}` : `${siteOrigin}/site/`;
        const description = String(c.h5_slogan || '').trim()
          || `${siteName} 号卡、宽带、设备在线办理，官方正品，售后无忧。`;
        const logo = absoluteAsset(c.site_logo, c.site_url);
        const graph: Record<string, any>[] = [
          { '@type': 'WebSite', name: siteName, url: canonical },
        ];
        if (logo) {
          graph.push({ '@type': 'Organization', name: siteName, url: canonical, logo });
        }
        setPageSeo({
          title: siteName,
          description,
          image: logo,
          url: canonical,
          type: 'website',
          siteName,
          jsonLd: { '@context': 'https://schema.org', '@graph': graph },
        });
      }

      void initWechatShare({
        title: c.wechat_share?.title || c.site_name || '',
        desc: c.wechat_share?.desc || c.h5_slogan || '',
        link: shopUrl('home', promo.value, undefined, c.site_url),
        imgUrl: c.wechat_share?.image || c.site_logo || '/storage/brand/logo.png',
      }, c.wechat_share?.enabled);
    } catch {
      // 配置失败不影响商品列表
    }
  });
</script>

<style scoped>
/* ==================== 顶部与搜索 ==================== */
.store {
  padding-bottom: calc(72px + env(safe-area-inset-bottom));
  background: linear-gradient(180deg, #eaf2ff 0, #f5f7fb 250px, var(--bg) 380px);
}

.search-head {
  position: sticky;
  top: 0;
  z-index: 30;
  padding: 9px 14px 5px;
  background: linear-gradient(180deg, #eaf2ff 0%, #eef4ff 100%);
}

.search-box {
  display: flex;
  align-items: center;
  gap: 7px;
  height: 44px;
  padding: 0 5px 0 14px;
  border: 1px solid rgba(43, 92, 255, 0.07);
  border-radius: 22px;
  background: #fff;
  box-shadow: 0 4px 14px rgba(43, 92, 255, 0.06);
}

.search-box:focus-within {
  border-color: rgba(43, 92, 255, 0.32);
  box-shadow: 0 0 0 3px rgba(43, 92, 255, 0.06);
}

.search-icon {
  flex: 0 0 auto;
  color: var(--muted);
}

.search-input {
  flex: 1;
  min-width: 0;
  padding: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--ink);
  font-size: 16px;
}

.search-input::placeholder {
  color: var(--faint);
  font-size: 12.5px;
}

.search-clear {
  display: flex;
  flex: 0 0 18px;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #e6e9ee;
  color: #fff;
}

.search-submit {
  flex: 0 0 auto;
  height: 34px;
  padding: 0 17px;
  border: 0;
  border-radius: 17px;
  background: linear-gradient(135deg, #2b5cff, #1f4de0);
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  box-shadow: 0 4px 10px rgba(43, 92, 255, 0.24);
}

/* ==================== 收货地卡片 ==================== */
.loc-card {
  position: relative;
  display: flex;
  gap: 8px;
  margin: 6px 14px 0;
  padding: 12px 13px 12px 16px;
  overflow: hidden;
  border-radius: 16px;
  color: #fff;
  background: linear-gradient(135deg, #2456c7 0%, #2f74f0 58%, #5b9bff 100%);
  box-shadow: 0 8px 20px rgba(36, 86, 199, 0.18);
}

.loc-glow {
  position: absolute;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.09);
  pointer-events: none;
}

.loc-glow.w1 {
  top: -64px;
  right: -42px;
  width: 156px;
  height: 156px;
}

.loc-glow.w2 {
  right: 62px;
  bottom: -66px;
  width: 106px;
  height: 106px;
  background: rgba(255, 214, 120, 0.16);
}

.loc-main {
  position: relative;
  z-index: 2;
  flex: 1;
  min-width: 0;
}

.loc-brand {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 5px;
  overflow: hidden;
  color: rgba(255, 255, 255, 0.78);
  font-size: 10.5px;
  line-height: 15px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.loc-logo {
  display: block;
  flex: 0 0 18px;
  width: 18px;
  height: 18px;
  border-radius: 5px;
  background: #fff;
  object-fit: contain;
}

.loc-head {
  display: flex;
  align-items: baseline;
  gap: 8px;
  min-width: 0;
}

.loc-label {
  flex: 0 0 auto;
  color: rgba(255, 255, 255, 0.78);
  font-size: 11px;
  line-height: 18px;
}

.loc-head b {
  min-width: 0;
  overflow: hidden;
  color: #fff;
  font-size: 20px;
  font-weight: 800;
  line-height: 27px;
  letter-spacing: 0.2px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.loc-sub {
  margin: 2px 0 10px;
  color: rgba(255, 255, 255, 0.82);
  font-size: 11px;
  line-height: 16px;
}

.loc-switch {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 32px;
  padding: 0 12px;
  border: 0;
  border-radius: 16px;
  background: #fff;
  color: #1d4ed8;
  font-size: 12px;
  font-weight: 600;
  box-shadow: 0 3px 10px rgba(12, 40, 100, 0.12);
}

.loc-switch-icon {
  flex: 0 0 18px;
  width: 18px;
  height: 18px;
}

.loc-side {
  position: relative;
  z-index: 2;
  display: flex;
  flex: 0 0 104px;
  flex-direction: column;
  justify-content: space-between;
  gap: 7px;
}

.loc-guide {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  width: 100%;
  padding: 8px 8px 7px;
  border: 1px solid rgba(255, 255, 255, 0.72);
  border-radius: 12px;
  background: linear-gradient(150deg, #fff6df 0%, #ffe3b5 100%);
  color: #5b3a12;
  text-align: left;
  box-shadow: 0 4px 12px rgba(48, 36, 12, 0.1);
}

.loc-guide-icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  border-radius: 8px;
  background: linear-gradient(135deg, #ff9f43, #ff7a1a);
  color: #fff;
  box-shadow: 0 3px 7px rgba(255, 122, 26, 0.28);
}

.loc-guide-copy {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.loc-guide-copy b {
  font-size: 11.5px;
  font-weight: 700;
  line-height: 16px;
  white-space: nowrap;
}

.loc-guide-copy em {
  color: #9a6b2c;
  font-size: 9px;
  font-style: normal;
  line-height: 13px;
  white-space: nowrap;
}

.loc-guide > .van-icon {
  position: absolute;
  top: 9px;
  right: 7px;
  color: #c47b20;
}

.loc-count {
  display: flex;
  align-items: baseline;
  justify-content: center;
  gap: 3px;
  padding: 4px 6px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.16);
  color: rgba(255, 255, 255, 0.82);
  font-size: 9.5px;
  line-height: 14px;
}

.loc-count b {
  color: #ffe08a;
  font-size: 15px;
  font-weight: 700;
  line-height: 18px;
  font-variant-numeric: tabular-nums;
}

/* ==================== 筛选卡 ==================== */
.filter-sticky {
  padding: 10px 14px 8px;
}

.catalog-card {
  padding: 9px 12px 10px;
  border-radius: 16px;
  background: var(--surface);
  box-shadow: 0 4px 14px rgba(21, 33, 56, 0.06);
}

.type-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.type-tabs {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 21px;
  min-width: 0;
  overflow-x: auto;
  scrollbar-width: none;
}

.type-tabs::-webkit-scrollbar {
  display: none;
}

.type-tab {
  position: relative;
  flex: 0 0 auto;
  padding: 3px 0 8px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 14px;
  font-weight: 500;
  line-height: 20px;
  white-space: nowrap;
}

.type-tab.active {
  color: var(--blue);
  font-weight: 700;
}

.type-tab.active::after {
  content: '';
  position: absolute;
  bottom: 0;
  left: 50%;
  width: 18px;
  height: 3px;
  border-radius: 2px;
  background: var(--blue);
  transform: translateX(-50%);
}

.filter-entry {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 4px;
  padding: 4px 0 4px 6px;
  border: 0;
  background: none;
  color: var(--text);
  font-size: 12.5px;
  font-weight: 500;
  white-space: nowrap;
}

.filter-entry.active {
  color: var(--blue);
  font-weight: 600;
}

.filter-entry b {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 15px;
  height: 15px;
  padding: 0 4px;
  border-radius: 8px;
  background: var(--blue);
  color: #fff;
  font-size: 9px;
  font-weight: 700;
}

.op-row {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 5px;
  margin-top: 1px;
  padding-top: 8px;
  border-top: 1px solid var(--line);
}

.op-chip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  width: 100%;
  min-width: 0;
  height: 36px;
  padding: 0 2px;
  border: 1px solid transparent;
  border-radius: 9px;
  background: #f5f7fa;
  color: var(--text);
  font-size: 11.5px;
  font-weight: 500;
  line-height: 1;
  white-space: nowrap;
}

.op-chip :deep(.op-icon) {
  width: 18px;
  height: 18px;
}

.op-chip.active {
  border-color: rgba(43, 92, 255, 0.24);
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 600;
}

@media (max-width: 350px) {
  .loc-card {
    gap: 6px;
    padding-right: 11px;
  }

  .loc-side {
    flex-basis: 92px;
  }

  .op-row {
    gap: 4px;
  }

  .op-chip {
    gap: 3px;
    padding: 0 1px;
    font-size: 10.5px;
  }

  .op-chip :deep(.op-icon) {
    width: 16px;
    height: 16px;
  }
}

/* ==================== 结果数量与排序 ==================== */
.catalog-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 0 var(--gutter) 7px;
  color: var(--muted);
  font-size: 11px;
}

.sort-trigger {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 3px 0;
  border: 0;
  background: none;
  color: var(--text);
  font-size: 11.5px;
  font-weight: 500;
  white-space: nowrap;
}

.sort-menu-item {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: 6px;
  width: 100%;
  height: 34px;
  padding: 0 10px 0 8px;
  border-radius: 7px;
  color: var(--text);
  font-size: 12.5px;
  white-space: nowrap;
}

.sort-check {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 14px;
  width: 14px;
  height: 14px;
}

.sort-menu-item.active {
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 600;
}

:global(.sort-popover) {
  border-radius: 10px;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
}

:global(.sort-popover .van-popover__content) {
  width: 132px;
  padding: 5px;
}

:global(.sort-popover .van-popover__action) {
  width: 100%;
  height: 34px;
  padding: 0;
}

.active-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 0 var(--gutter) 8px;
}

.active-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 24px;
  padding: 0 9px;
  border: 1px solid rgba(43, 92, 255, 0.18);
  border-radius: 12px;
  background: var(--blue-soft);
  color: var(--blue);
  font-size: 10.5px;
}

.active-clear {
  padding: 0 4px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 10.5px;
}

/* ==================== 产品卡片 ==================== */
.list-wrap {
  padding: 0 var(--gutter);
}

.p-card {
  margin-bottom: 10px;
  padding: 12px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.p-body {
  display: flex;
  gap: 11px;
  align-items: stretch;
}

.p-media {
  position: relative;
  display: flex;
  flex: 0 0 96px;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  width: 96px;
  height: 96px;
  overflow: hidden;
  border-radius: var(--radius-sm);
  background: linear-gradient(160deg, #eef2f9, #e2e8f2);
}

.p-media.has-img {
  background: #f2f3f5;
}

.p-media-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.p-media-flow {
  margin-top: 0;
  color: var(--navy);
  font-size: 19px;
  font-weight: 700;
  line-height: 22px;
  letter-spacing: -0.4px;
}

.p-media-label {
  margin-top: 1px;
  color: #8b94a5;
  font-size: 9px;
}

.p-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 96px;
}

.p-top {
  display: flex;
  align-items: flex-start;
  gap: 6px;
}

.p-title {
  display: -webkit-box;
  flex: 1;
  margin: 0;
  overflow: hidden;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.p-type {
  flex: 0 0 auto;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(123, 92, 255, 0.1);
  color: #6a4cf0;
  font-size: 9.5px;
  line-height: 15px;
}

.p-sub {
  margin: 2px 0 0;
  overflow: hidden;
  color: var(--muted);
  font-size: 11px;
  line-height: 16px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.p-specs {
  display: flex;
  margin-top: 10px;
  padding: 8px 0;
  border-radius: 9px;
  background: #f7f8fa;
}

.spec {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  min-width: 0;
  border-right: 1px solid #eceff4;
}

.spec:last-child {
  border-right: 0;
}

.spec b {
  max-width: 100%;
  overflow: hidden;
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
  line-height: 16px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.spec--price b,
.spec--multi b {
  color: var(--brand);
}

.spec--multi {
  min-height: 34px;
  justify-content: center;
}

.p-specs--multi {
  display: block;
  margin-top: 9px;
  padding: 0;
  border: 1px solid #eef0f4;
  border-radius: 10px;
  background: #fff;
}

.spec-summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  min-height: 44px;
  padding: 8px 9px 8px 12px;
}

.spec-summary-text {
  flex: 1;
  min-width: 0;
  color: #4e5969;
  font-size: 12px;
  line-height: 18px;
}

.spec-summary-text b {
  color: var(--brand);
  font-size: 14px;
  font-weight: 700;
}

.spec-summary-btn {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  gap: 1px;
  height: 28px;
  padding: 0 9px 0 11px;
  border: 0;
  border-radius: 14px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 11.5px;
  font-weight: 500;
  line-height: 28px;
  white-space: nowrap;
}

.spec-sheet {
  display: flex;
  flex-direction: column;
  max-height: 80vh;
}

.spec-sheet-product {
  flex: 0 0 auto;
  padding: 12px 18px 0;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
}

.spec-sheet-body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 10px 18px 12px;
  -webkit-overflow-scrolling: touch;
}

.spec-sheet-hint {
  margin: 0 0 10px;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 17px;
}

.spec-sheet-hint b {
  color: var(--brand);
  font-weight: 600;
}

.spec-sheet-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.spec-sheet-item {
  padding: 10px 12px;
  border: 1px solid #eef0f4;
  border-radius: 10px;
  background: #fafbfc;
}

.spec-sheet-item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.spec-sheet-name {
  min-width: 0;
  color: var(--ink);
  font-size: 13px;
  font-weight: 600;
  line-height: 19px;
}

.spec-sheet-no {
  flex: 0 0 auto;
  color: var(--faint);
  font-size: 10.5px;
  line-height: 16px;
}

.spec-sheet-desc {
  margin: 5px 0 0;
  color: #626a78;
  font-size: 11.5px;
  line-height: 17px;
  word-break: break-word;
}

.spec-sheet-empty {
  padding: 24px 0;
  color: var(--muted);
  font-size: 12px;
  text-align: center;
}

.spec-sheet-foot {
  flex: 0 0 auto;
  padding: 10px 16px calc(12px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
}

.spec-sheet-go {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  width: 100%;
  height: 40px;
  border: 0;
  border-radius: 20px;
  background: var(--brand);
  color: #fff;
  font-size: 14px;
  font-weight: 600;
}

.spec span {
  margin-top: 1px;
  color: var(--muted);
  font-size: 9px;
  line-height: 13px;
}

.p-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 6px;
}

.p-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  margin-top: 5px;
  color: var(--muted);
  font-size: 9.5px;
  line-height: 14px;
}

.p-foot {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 8px;
  margin-top: 8px;
}

.p-price {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px;
  min-width: 0;
}

.p-price-free {
  color: var(--brand);
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
}

.p-price-num {
  color: var(--brand);
  font-size: 18px;
  font-weight: 700;
  line-height: 22px;
  letter-spacing: -0.3px;
}

.p-price-unit {
  color: var(--muted);
  font-size: 9.5px;
}

.p-age-inline {
  margin-left: 6px;
  padding-left: 7px;
  border-left: 1px solid var(--line);
  color: var(--muted);
  font-size: 9.5px;
  line-height: 14px;
  white-space: nowrap;
}

.p-actions {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 6px;
}

.p-share {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  padding: 0;
  border: 1px solid var(--line);
  border-radius: 50%;
  background: #f7f9ff;
  color: var(--blue);
}

.p-cta {
  flex: 0 0 auto;
  height: 30px;
  padding: 0 13px;
  border: 0;
  border-radius: 15px;
  background: linear-gradient(135deg, var(--brand), #f07a3c);
  color: #fff;
  font-size: 12px;
  font-weight: 600;
}

.list-loading {
  padding: 56px 0 40px;
  color: var(--muted);
  text-align: center;
}

.load-more-retry {
  display: flex;
  justify-content: center;
  padding: 12px 0 4px;
}

.load-more-retry button {
  padding: 6px 14px;
  border: 0;
  border-radius: 16px;
  background: var(--blue-soft);
  color: var(--blue);
  font-size: 11.5px;
}

.empty {
  padding: 52px 0 40px;
  color: var(--muted);
  text-align: center;
}

.empty p {
  margin: 10px 0 16px;
  font-size: 13px;
}

.empty-btn {
  height: 34px;
  padding: 0 20px;
  border: 1px solid var(--line);
  border-radius: 17px;
  background: var(--surface);
  color: var(--text);
  font-size: 12px;
}

/* ==================== 页脚 ==================== */
.site-foot {
  padding: 18px 24px calc(12px + env(safe-area-inset-bottom));
  text-align: center;
}

.site-foot p {
  margin: 0;
  color: var(--faint);
  font-size: 10.5px;
  line-height: 17px;
}

.foot-note {
  margin-top: 4px !important;
  color: #c4c9d2 !important;
  font-size: 9.5px !important;
}

.foot-icp {
  display: inline-block;
  margin-top: 6px;
  color: #c4c9d2;
  font-size: 9.5px;
  text-decoration: none;
}

/* ==================== 弹层 ==================== */
.region-sheet {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.region-hint {
  flex: 0 0 auto;
  margin: 0;
  padding: 10px 16px 0;
  color: var(--muted);
  font-size: 11px;
  line-height: 16px;
}

.region-search {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 6px;
  height: 36px;
  margin: 10px 16px 0;
  padding: 0 10px;
  border-radius: 10px;
  background: #f5f7fa;
  color: var(--muted);
}

.region-search input {
  flex: 1;
  min-width: 0;
  padding: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--ink);
  font-size: 16px;
}

.region-search input::placeholder {
  color: var(--faint);
  font-size: 12px;
}

.region-search button {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #dfe3ea;
  color: #fff;
}

.region-body {
  display: flex;
  flex: 1;
  min-height: 0;
  margin-top: 8px;
  border-top: 1px solid var(--line);
}

.region-actions {
  display: flex;
  flex: 0 0 auto;
  gap: 10px;
  padding: 8px 16px calc(10px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
}

.region-cancel,
.region-confirm {
  height: 40px;
  border: 0;
  border-radius: 20px;
  font-size: 13.5px;
  font-weight: 600;
}

.region-cancel {
  flex: 0 0 118px;
  color: var(--text);
  background: #f2f3f5;
}

.region-confirm {
  flex: 1;
  color: #fff;
  background: var(--brand);
}

.region-col {
  flex: 1;
  min-width: 0;
  overflow-y: auto;
  padding: 6px 0;
  -webkit-overflow-scrolling: touch;
}

.region-col.cities {
  background: #fafbfc;
}

.region-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  width: 100%;
  padding: 12px 16px;
  border: 0;
  background: none;
  color: var(--text);
  font-size: 13px;
  text-align: left;
}

.region-row--all {
  border-bottom: 1px solid var(--line);
  color: var(--ink);
  font-weight: 500;
}

.region-row.active {
  background: var(--brand-soft);
  color: var(--brand);
  font-weight: 600;
}

.region-tip {
  padding: 24px 16px;
  color: var(--faint);
  font-size: 12px;
  text-align: center;
}

.filter-sheet {
  display: flex;
  flex-direction: column;
  max-height: 86vh;
}

.filter-body {
  flex: 1;
  overflow-y: auto;
  padding: 0 16px 8px;
}

.filter-group {
  padding: 10px 0;
  border-bottom: 1px solid var(--line);
}

.filter-group:last-child {
  border-bottom: 0;
}

.filter-group h3 {
  margin: 0 0 7px;
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
}

.filter-options {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.filter-op-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 6px;
}

.filter-op-chip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  height: 34px;
  padding: 0 2px;
  border: 1px solid transparent;
  border-radius: 9px;
  background: #f5f7fa;
  color: var(--text);
  font-size: 11px;
  font-weight: 500;
  white-space: nowrap;
}

.filter-op-chip :deep(.op-icon) {
  width: 16px;
  height: 16px;
}

.filter-op-chip.active {
  border-color: rgba(232, 84, 42, 0.32);
  background: var(--brand-soft);
  color: var(--brand);
  font-weight: 600;
}

.filter-region-btn {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  padding: 10px 12px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: #fafbfc;
  color: var(--text);
  text-align: left;
}

.filter-region-icon {
  display: flex;
  flex: 0 0 30px;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  border-radius: 9px;
  background: var(--blue-soft);
  color: var(--blue);
}

.filter-region-copy {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.filter-region-copy b {
  overflow: hidden;
  color: var(--ink);
  font-size: 12.5px;
  font-weight: 600;
  line-height: 18px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.filter-region-copy em {
  color: var(--muted);
  font-size: 10px;
  font-style: normal;
  line-height: 15px;
}

.filter-region-btn > .van-icon {
  flex: 0 0 auto;
  color: var(--faint);
}

.filter-sheet .h5-chip {
  height: 30px;
  padding: 0 11px;
  font-size: 12px;
}

.filter-hint {
  margin: 7px 0 0;
  color: var(--faint);
  font-size: 10.5px;
  line-height: 16px;
}

.filter-summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 10px 0 2px;
  padding: 8px 10px;
  border-radius: 8px;
  background: var(--blue-soft);
  color: var(--blue);
  font-size: 11px;
}

.filter-summary button {
  padding: 0;
  border: 0;
  background: none;
  color: var(--blue);
  font-size: 11px;
  text-decoration: underline;
}

.numeric-filters {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px;
  border: 1px solid #eef1f5;
  border-radius: 12px;
  background: #f8fafc;
}

.numeric-row {
  display: grid;
  grid-template-columns: 64px minmax(0, 1fr) 12px minmax(0, 1fr) 22px;
  align-items: center;
  gap: 6px;
}

.numeric-row--single {
  grid-template-columns: 64px minmax(0, 1fr) 22px;
}

.numeric-label {
  overflow: hidden;
  color: var(--ink);
  font-size: 12px;
  font-weight: 500;
  line-height: 18px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.range-input {
  width: 100%;
  min-width: 0;
  height: 36px;
  padding: 0 10px;
  border: 1px solid #e4e9f0;
  border-radius: 9px;
  outline: none;
  background: #fff;
  color: var(--ink);
  font-size: 16px;
  box-shadow: 0 1px 2px rgba(21, 33, 56, 0.03);
  -moz-appearance: textfield;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.range-input::-webkit-outer-spin-button,
.range-input::-webkit-inner-spin-button {
  margin: 0;
  -webkit-appearance: none;
}

.range-input:focus {
  border-color: rgba(232, 84, 42, 0.45);
  background: #fff;
  box-shadow: 0 0 0 3px rgba(232, 84, 42, 0.08);
}

.range-input.is-single {
  width: 100%;
}

.range-input::placeholder {
  color: var(--faint);
  font-size: 12px;
}

.range-sep {
  color: var(--faint);
  font-size: 12px;
  text-align: center;
}

.range-unit {
  color: var(--muted);
  font-size: 11.5px;
  line-height: 1;
  white-space: nowrap;
}

.op-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  border-radius: 50%;
}

.filter-actions {
  display: flex;
  gap: 10px;
  padding: 8px 16px calc(10px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
}

.filter-reset,
.filter-apply {
  height: 42px;
  border-radius: 21px;
  font-size: 13.5px;
  font-weight: 600;
}

.filter-reset {
  flex: 0 0 96px;
  border: 1px solid var(--line);
  background: var(--surface);
  color: var(--text);
}

.filter-apply {
  flex: 1;
  border: 0;
  background: linear-gradient(135deg, var(--brand), #f07a3c);
  color: #fff;
}

.share-sheet {
  display: flex;
  flex-direction: column;
  max-height: 92vh;
}

.share-poster-body {
  flex: 0 1 auto;
  max-height: calc(92vh - 53px);
  overflow-y: auto;
  padding: 14px 16px calc(14px + env(safe-area-inset-bottom));
  -webkit-overflow-scrolling: touch;
}

.share-loading {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 320px;
  color: var(--muted);
  font-size: 12px;
  text-align: center;
}

.share-loading p {
  margin: 0 0 12px;
}
</style>
