<template>
  <div class="guide">
    <van-nav-bar title="办理须知" left-arrow :fixed="true" placeholder :border="false" @click-left="$router.back()" />

    <header class="g-head">
      <h1>号卡办理须知</h1>
      <p>下单前请花 2 分钟阅读，避免开卡失败与售后纠纷</p>
    </header>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">01</span>实名要求</h2>
      <p>下单人、收件人、开卡人必须为同一人，需使用本人有效二代身份证。姓名、身份证号、手机号需完全一致，否则运营商审核会直接退回。</p>
    </section>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">02</span>一证五号限制</h2>
      <p>同一身份证在同一运营商名下最多办理 5 张号卡。下单前请确认名下号码未超限，超限会导致开卡失败。</p>
      <div class="g-tip">
        <van-icon name="info-o" size="13" />
        可在「一证通查」小程序查询名下号码，或在运营商 App 内查询。
      </div>
    </section>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">03</span>首充与在网要求</h2>
      <p>多数大流量产品要求在激活后按指定档位首充（如一次性充值 100 元），并在合约期内保持正常在网。未按要求首充可能导致资费不生效或无法结算。</p>
      <p>合约期内销户、欠费停机、重复过户都会影响套餐权益，具体以运营商规则为准。</p>
    </section>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">04</span>禁发与风控</h2>
      <ul class="g-list">
        <li>新疆、西藏、云南等部分边境地区及涉诈高发地区可能无法发货；</li>
        <li>同一地址、同一手机号短期内重复下单会被风控拦截至人工审核；</li>
        <li>军人、公职人员等特殊身份可能受运营商限制，无法办理部分产品。</li>
      </ul>
    </section>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">05</span>办理流程</h2>
      <ol class="g-list ordered">
        <li><b>提交资料</b>：在线填写实名信息、收货地址，按需上传照片与完成验证；</li>
        <li><b>运营商审核</b>：通常 1 个工作日内完成，请保持电话畅通；</li>
        <li><b>发货签收</b>：审核通过后安排配送，快递员可能核验身份证；</li>
        <li><b>激活使用</b>：按随卡说明激活，注意首充档位与激活时限。</li>
      </ol>
    </section>

    <section class="g-card">
      <h2 class="g-title"><span class="idx">06</span>售后说明</h2>
      <p>号卡激活后的资费、网络、销户等由运营商负责；本平台协助处理下单、物流与配送异常问题。如需帮助，请通过店铺客服联系。</p>
    </section>

    <div class="g-foot">
      <van-button type="danger" round block @click="$router.push({ name: 'home' })">返回店铺挑选号卡</van-button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted } from 'vue';

  onMounted(() => {
    document.title = '办理须知';
  });
</script>

<style scoped>
.guide { min-height: 100vh; background: #f4f5f7; padding-bottom: 32px; }

.g-head {
  padding: 20px 20px 18px;
  background: linear-gradient(135deg, #1d2b4a, #35507f);
  color: #fff;
}
.g-head h1 { margin: 0; font-size: 19px; font-weight: 700; }
.g-head p { margin: 6px 0 0; font-size: 11.5px; color: rgba(255, 255, 255, 0.74); }

.g-card {
  margin: 10px 12px 0; padding: 14px;
  border-radius: 12px; background: #fff;
}
.g-title {
  display: flex; align-items: center; gap: 8px;
  margin: 0 0 8px;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
}
.idx {
  font-size: 11px; font-weight: 700; letter-spacing: 0.5px;
  color: #e8542a;
}
.g-card p { margin: 0 0 8px; font-size: 12.5px; line-height: 1.78; color: #4b4f57; }
.g-card p:last-child { margin-bottom: 0; }

.g-tip {
  display: flex; align-items: flex-start; gap: 5px;
  padding: 8px 10px; border-radius: 6px;
  background: rgba(43, 92, 255, 0.06);
  font-size: 11px; line-height: 16px; color: #2b5cff;
}

.g-list { margin: 0; padding-left: 18px; }
.g-list li { font-size: 12.5px; line-height: 1.85; color: #4b4f57; }
.g-list.ordered { padding-left: 20px; }
.g-list b { color: #1a1a1a; font-weight: 600; }

.g-foot { padding: 20px 16px 0; }
</style>
