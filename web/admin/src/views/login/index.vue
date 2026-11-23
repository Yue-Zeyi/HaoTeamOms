<template>
  <div class="login-page">
    <!--
      背景：跟随鼠标的粒子网络
      纯 Canvas 实现（约 90 行），不引第三方库 —— 登录页是首屏，
      多一个依赖就多几十 KB 和一次解析。
    -->
    <canvas ref="canvasRef" class="bg-canvas"></canvas>

    <div class="login-box">
      <!--
        左侧品牌区：只有插图
        系统名与图标统一放在右侧表单标题行 —— 两处都写品牌名会重复。
      -->
      <aside class="brand-pane">
        <img class="bp-illustration" :src="illustration" alt="" />
      </aside>

      <!-- 右侧表单区 -->
      <main class="form-pane">
        <LoginForm />
      </main>
    </div>

    <!-- 备案号：点击跳转工信部备案系统（未配置则不显示） -->
    <a
      v-if="brandStore.displayIcp"
      class="icp-line"
      href="https://beian.miit.gov.cn/"
      target="_blank"
      rel="noopener noreferrer"
    >
      {{ brandStore.displayIcp }}
    </a>
  </div>
</template>

<script lang="ts" setup>
  import { onBeforeUnmount, onMounted, ref } from 'vue';
  import { useBrandStore } from '@/store/modules/brand';
  import LoginForm from './components/login-form.vue';

  const brandStore = useBrandStore();

  /**
   * 登录页插图
   *
   * 系统资源目录 /storage/brand/ 内，随仓库提供。
   * 不跟随「系统设置 → 品牌素材」的 logo 变化 —— 这是后台登录页专用的
   * 场景插画，不是品牌标识，避免运营换 logo 时把这张图也换掉。
   */
  const illustration = '/storage/brand/login/illustration.jpg';

  /* ---------------- 粒子背景 ---------------- */
  const canvasRef = ref<HTMLCanvasElement | null>(null);

  let rafId = 0;
  let ctx: CanvasRenderingContext2D | null = null;
  let particles: Array<{ x: number; y: number; vx: number; vy: number; r: number }> = [];
  /** 鼠标位置（-9999 = 还没进来，不产生吸引） */
  const mouse = { x: -9999, y: -9999 };
  let width = 0;
  let height = 0;

  /** 粒子数量按面积自适应，小屏少、大屏多，保证密度观感一致 */
  const countFor = (w: number, h: number) => Math.min(90, Math.max(28, Math.round((w * h) / 22000)));

  const resize = () => {
    const cv = canvasRef.value;
    if (!cv) return;
    const dpr = Math.min(window.devicePixelRatio || 1, 2); // 限制 2 倍，避免 4K 屏白烧 GPU
    width = window.innerWidth;
    height = window.innerHeight;
    cv.width = width * dpr;
    cv.height = height * dpr;
    cv.style.width = `${width}px`;
    cv.style.height = `${height}px`;
    ctx = cv.getContext('2d');
    ctx?.setTransform(dpr, 0, 0, dpr, 0, 0);

    const n = countFor(width, height);
    particles = Array.from({ length: n }, () => ({
      x: Math.random() * width,
      y: Math.random() * height,
      vx: (Math.random() - 0.5) * 0.35,
      vy: (Math.random() - 0.5) * 0.35,
      r: 1 + Math.random() * 1.6,
    }));
  };

  const draw = () => {
    if (!ctx) return;
    ctx.clearRect(0, 0, width, height);

    const LINK_DIST = 130;   // 粒子间连线距离
    const MOUSE_DIST = 170;  // 鼠标影响半径

    for (const p of particles) {
      // 鼠标附近轻微吸引，形成「跟随」的交互感（力很弱，不抢视觉）
      const dxm = mouse.x - p.x;
      const dym = mouse.y - p.y;
      const dm = Math.hypot(dxm, dym);
      if (dm < MOUSE_DIST && dm > 0.1) {
        const f = (1 - dm / MOUSE_DIST) * 0.045;
        p.vx += (dxm / dm) * f;
        p.vy += (dym / dm) * f;
      }

      p.x += p.vx;
      p.y += p.vy;

      // 阻尼，防止越吸越快
      p.vx *= 0.992;
      p.vy *= 0.992;

      // 保底漂移，避免全部静止后像死图
      const speed = Math.hypot(p.vx, p.vy);
      if (speed < 0.06) {
        p.vx += (Math.random() - 0.5) * 0.05;
        p.vy += (Math.random() - 0.5) * 0.05;
      }

      // 越界回绕
      if (p.x < -20) p.x = width + 20;
      if (p.x > width + 20) p.x = -20;
      if (p.y < -20) p.y = height + 20;
      if (p.y > height + 20) p.y = -20;

      ctx.beginPath();
      ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
      ctx.fillStyle = 'rgba(70, 93, 251, 0.55)';
      ctx.fill();
    }

    // 粒子间连线
    for (let i = 0; i < particles.length; i += 1) {
      for (let j = i + 1; j < particles.length; j += 1) {
        const a = particles[i];
        const b = particles[j];
        const d = Math.hypot(a.x - b.x, a.y - b.y);
        if (d < LINK_DIST) {
          ctx.beginPath();
          ctx.moveTo(a.x, a.y);
          ctx.lineTo(b.x, b.y);
          // 越近越明显
          ctx.strokeStyle = `rgba(70, 93, 251, ${(1 - d / LINK_DIST) * 0.16})`;
          ctx.lineWidth = 1;
          ctx.stroke();
        }
      }
    }

    // 鼠标与附近粒子的连线（交互反馈）
    if (mouse.x > -999) {
      for (const p of particles) {
        const d = Math.hypot(p.x - mouse.x, p.y - mouse.y);
        if (d < MOUSE_DIST) {
          ctx.beginPath();
          ctx.moveTo(p.x, p.y);
          ctx.lineTo(mouse.x, mouse.y);
          ctx.strokeStyle = `rgba(70, 93, 251, ${(1 - d / MOUSE_DIST) * 0.3})`;
          ctx.lineWidth = 1;
          ctx.stroke();
        }
      }
    }

    rafId = requestAnimationFrame(draw);
  };

  const onMove = (e: MouseEvent) => {
    mouse.x = e.clientX;
    mouse.y = e.clientY;
  };
  const onLeave = () => {
    mouse.x = -9999;
    mouse.y = -9999;
  };

  onMounted(() => {
    brandStore.load();
    resize();
    draw();
    window.addEventListener('resize', resize);
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseout', onLeave);
  });

  onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    window.removeEventListener('resize', resize);
    window.removeEventListener('mousemove', onMove);
    window.removeEventListener('mouseout', onLeave);
  });
</script>

<style lang="less" scoped>
  /**
   * 登录页：左品牌插图 + 右表单的双栏卡片，背景带粒子特效
   */
  .login-page {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: 100vh;
    padding: 24px 16px 56px;
    overflow: hidden;
    background: #f7f9fc;
  }

  /* 粒子画布铺满整屏，位于卡片之下 */
  .bg-canvas {
    position: absolute;
    inset: 0;
    z-index: 0;
    // 极淡的蓝紫渐变，让粒子有层次（纯白底上粒子线条会发灰）
    background:
      radial-gradient(80% 60% at 15% 10%, rgba(70, 93, 251, 0.06) 0%, transparent 60%),
      radial-gradient(70% 60% at 88% 88%, rgba(70, 93, 251, 0.05) 0%, transparent 62%),
      #f7f9fc;
  }

  .login-box {
    position: relative;
    z-index: 1;
    display: flex;
    width: 860px;
    max-width: 100%;
    overflow: hidden;
    background: var(--color-bg-2);
    border-radius: 14px;
    box-shadow: 0 12px 48px rgba(0, 0, 0, 0.1);
  }

  /* ---------- 左：品牌插图 ---------- */
  .brand-pane {
    flex: 0 0 44%;
    /**
     * 与插图底色完全一致（取自 illustration.jpg 四角像素 #465dfb）
     *
     * 插图自带不透明蓝底，左栏若用渐变，图片会露出明显的矩形边界。
     * 用同一纯色后图片与背景融为一体；左上角再叠一层极淡高光避免死板。
     */
    background: #465dfb;
    background-image: linear-gradient(
      165deg,
      rgba(255, 255, 255, 0.1) 0%,
      rgba(255, 255, 255, 0) 55%
    );
  }

  .bp-illustration {
    display: block;
    width: 100%;
    height: 100%;
    // 插图自带蓝底，cover 铺满整栏
    object-fit: cover;
  }

  /* ---------- 右：表单 ---------- */
  .form-pane {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: center;
    min-width: 0;
    padding: 20px 0;
  }

  /* 备案号（点击跳工信部） */
  .icp-line {
    position: relative;
    z-index: 1;
    margin-top: 20px;
    color: var(--color-text-3);
    font-size: 12px;
    text-decoration: none;
    transition: color 0.2s;

    &:hover {
      color: rgb(var(--arcoblue-6));
      text-decoration: underline;
    }
  }

  /* 窄屏：隐藏品牌栏，只留表单 */
  @media (max-width: 820px) {
    .login-box {
      width: 420px;
    }

    .brand-pane {
      display: none;
    }
  }
</style>
