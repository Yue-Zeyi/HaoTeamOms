# HaoTeam OMS——号卡极团订单管理系统 项目硬规则

> **项目状态：设计进行中（从 0 开始）。** 本文件记录已确定的环境与技术栈约束。未列入「已确定」的内容一律视为待定，不得擅自假定。

## 一、环境（不得偏离）

| 项 | 规定 |
|---|---|
| PHP | **8.5**，所有 PHP 文件 `declare(strict_types=1);` |
| MySQL | **8.0**，InnoDB，`utf8mb4` |
| 架构 | **前后端分离**：后端只输出 JSON API，不渲染页面；管理端与 C 端均为 SPA |
| 本地服务 | EServer（macOS），项目路径 `/Applications/EServer/www/ownka.com` |
| 编码/时区 | 全链路 UTF-8；PHP 时区 `Asia/Shanghai` |

## 二、后端（已定：ThinkPHP 8）

1. 框架 **ThinkPHP 8**（纯 API 模式），全项目唯一，禁止混用其他框架。
2. 数据库操作只用 PDO 预处理/ORM 参数绑定，禁止 SQL 字符串拼接。
3. 依赖用 Composer 管理；鼓励 PHP 8.x/8.5 现代特性，禁止 7.x 以下废弃写法。
4. 统一 JSON 响应信封 `{code, msg, data}`；回调类端点按上游约定应答（如卡业联盟须返回字符串 `OK`）。
5. API URL 约定：应用前缀 `/admin` `/h5` `/callback`，控制器+操作全小写 URL 中操作名用**驼峰**（如 `/admin/product/importList`、`/admin/channel/test`）；列表类一律 `list`/分页参数 `page`/`pageSize`。

## 三、前端（已定）

1. **管理端**：基于字节官方 **arco-design-pro-vue** 脚手架改造，不从零重搭：
   - 保留其目录约定与布局/菜单体系；可裁剪 mock、i18n、示例页面；
   - 禁止引入第二套 UI 组件库；
   - 技术栈跟随脚手架原栈（Vue 3 + Vite）。
2. **C 端下单 H5**：**Vue 3 + Vant 4**，移动端优先。
3. HTTP 请求统一走封装的请求实例（拦截器统一处理 token 与错误）。
4. 构建产物输出到后端 `public/` 下（如 `public/admin/`、`public/h5/`），由同一站点托管；开发期用 Vite proxy 转发 API。

## 四、上游渠道接入硬规则

第一个上游为**卡业联盟**（gantanhao.com），接口整理见 `docs/upstream/README.md`。因需支持多上游：

1. **渠道适配器模式**：统一渠道接口（查产品/规格/选号/提单/查单/重传照片/回调处理），新上游只写新适配器，不改动业务层。
2. **回调端点幂等**：先落库再处理，处理完按渠道约定应答；回调丢失时在「订单详情 → 推送记录 → 查单」手动拉取上游状态，比对确认后再更新本系统。
3. **提交上游的 apiOrderId 固定为系统订单号**（`orders.order_no`）：重推不换号，所有渠道一致；推送版本只记在 `order_pushes.push_no`，唯一键 `(order_id, push_no)`。
4. **照片外链**：用户上传照片转存到我方服务器，以不可猜测的随机 URL 提供给上游；不得透传用户原始链接。
5. **渠道凭证隔离**：api_key 等凭证按渠道配置存储，适配器不得硬编码；回调地址由 `callback_token` 生成，不在库内另存。
   - **一个适配器可配多个账户**：`channels` 表一行 = 一个上游账户，`code` 仅为适配器标识（非唯一），回调用 `callback_token`（每账户唯一，24 位十六进制）区分
   - **凭证按适配器 schema 存 `channels.credentials` JSON**：适配器实现 `credentialsSchema()` 声明自己需要哪些字段（key/label/type/required/secret/default/hint），后台表单按 schema **动态渲染**，需要几个参数就填几个。新增上游只声明 schema，不改前端
   - 必填校验用 `ChannelManager::validateCredentials()`，键过滤用 `normalizeCredentials()`；`secret:true` 的字段脱敏展示、编辑留空表示不修改
   - `backURL` 是**接入时提交给上游、由上游据此开通提单权限并签发 api_key** 的地址，不是推送参数；地址由 `callback_token` 实时拼出，格式 `/callback/channel/{callback_token}/order`（每账户唯一，不单独存 `back_url` 列）
   - 回调处理：`makeByToken()` 定位账户 → 适配器用自己的 api_key 校验 → `applyUpstreamState` 再做**账户隔离校验**（回调账户必须等于订单所属账户，否则记 `callback_reject` 事件并忽略）
   - 产品导入去重按「渠道账户 + 产品编码」隔离；商品上下架回调也只更新本账户下的产品
6. **限频遵守上游限制**（卡业联盟：规格与重传照片接口 10 次/分钟）。

## 五、设计文档（已定稿，开发以此为准）

- `docs/design/架构方案-v1.md` — 总体架构、订单/产品/渠道模型
- `docs/design/数据表设计.md` — 9 张表定稿与关键决策（身份证加密、状态机、推送版本、照片 JSON、可发地区、风控）
- `docs/design/部署说明.md` — URL 规划、构建部署、crontab、上游接入清单
- `docs/upstream/README.md` — 卡业联盟接口整理（渠道适配器 `kaye`）
- `docs/upstream/广梦云V2.md` — 广梦云 V2.0 号卡接口整理（渠道适配器 `guangmeng`）
- `docs/upstream/云号卡.md` — 云号卡接口整理（渠道适配器 `yunhaoka`）
- `docs/upstream/天号城.md` — 天号城接口整理（渠道适配器 `tianhaocheng`）
- `docs/upstream/号氪云.md` — 号氪云接口整理（渠道适配器 `haokeyun`）
- `docs/pay/README.md` — 支付通道接入说明（两入口×多通道路由、三通道签名、退款、回调约定）
- `docs/upstream/新渠道待接入.md` — 号易/敢探号/172/云号卡/天号城/号氪云等平台的接入状态与差异笔记
- 建表脚本：`install/HaoTeamOms.sql`（含初始管理员 admin/admin123）
- 安装向导：`public/install/index.php`（访问 `/install/` 走完四步）

**品牌与展示可配置原则**：系统名称、logo、客服方式等一切对用户可见的文案与素材，一律存 `settings` 表后台配置，前后端代码不硬编码；新增展示项先进 settings 再进代码。

品牌默认值：`site_name` = `HaoTeam OMS`，`site_logo` = `/storage/brand/logo.png`（文件已随仓库提供；`brandStore.displayLogo` 在未配置时也回退到该路径）。

### 安装向导（Linux/宝塔快速部署）

上传部署包解压到站点根目录，访问 `域名/install/` 即进入引导：

`许可协议 → 环境检测 → 数据库配置 → 安装完成`

实现要点（改这块前务必先读）：

1. **完全独立于框架**：此阶段 `.env` 还没有数据库信息，走 TP 引导会直接抛异常，所以 `public/install/index.php` 只用原生 PDO。
2. **建表脚本必须逐行剥注释再执行**：`install/HaoTeamOms.sql` 里每条 `CREATE TABLE` 前都有 `-- ---` 注释块。若按「段首是否 `--`」判断跳过，会把所有建表语句一起丢掉（实测表现为「执行 2 条语句 / 共创建 0 张表」）。
3. **防覆盖**：目标库已存在 `orders` 表则中止安装，不执行任何 DDL 之后的操作。
4. **安装锁**：成功后写 `install/install.lock`，任何步骤再访问都只显示「已安装」提示。重新安装须手动删除该文件（会清库）。
5. **密钥自动生成**：`.env` 里的 `JWT.KEY` / `IDCARD_AES_KEY` / `IDCARD_HMAC_KEY` 每次安装随机生成，不要复用旧值。
6. `AdminSpa` 中间件已把 `install` 加入 `reserved`，`/install`（无斜杠）会 302 到 `/install/`。

**7. 改完 `HaoTeamOms.sql` 必须验证能完整重建**（临时库跑一遍，按安装向导的解析逻辑）：
   `preg_split('/;\s*[\r\n]+/')` → 逐行剥 `--` → exec，确认语句数与表数对得上。
   - 踩过的坑：加 `orders.upstream_status_text` 时**漏了行尾逗号**，`CREATE TABLE orders` 语法错误，
     安装向导建到 orders 就 fatal。因为本机库早已存在、没人重装过，这个 bug 潜伏了好几个月。
   - 另注：`CREATE TABLE` **语句中间不要写 `--` 注释行**，安装向导只剥每段首部注释，中间行会残留成非法 SQL。

### 仓库约定

- `.gitignore` 已忽略：`/vendor`、`node_modules`、`.env`、`/runtime`、`/install/install.lock`、前端构建产物（`/public/manage`、`/public/site`、`/public/index.html`）
- **`composer.lock` 必须提交**（原 TP 模板错误地忽略了它），保证各环境依赖版本一致
- `public/storage/brand` 与 `public/storage/poster` 是系统资源，正常入库；`products` / `photos` / `photos_tmp` 是用户上传的运行时数据，只保留 `.gitkeep`
- 部署流程：`composer install` → 前端构建（或在本地构建后上传产物）→ 访问 `/install/`
- **`version/` 专门存放部署包与更新包**：`HaoTeamOMS_bt_vX.Y_YYYYMMDD.zip` / `HaoTeamOMS_update_vX.Y.YYYYMMDD.zip`；压缩包不入 Git（`version/.gitignore`），目录保留 `README.md` 说明命名与内容约定


## 六、URL 与构建约定（已落地）

- C 端 H5 挂站点根路径 `/`（产物 `public/site/` + `public/index.html`）；管理端挂 `/manage/`（产物 `public/manage/`）；后端 API 前缀 `/admin/` `/h5/` `/callback/`；图片资源 `/storage/`
- SPA history 路由 fallback 由后端全局中间件 `AdminSpa` 处理：页面路由返回对应 index.html，**带扩展名的缺失资源返回 404**（防止 404 JS 被伪装成 HTML）
- 管理端 vue-router history base 必须与 vite base 一致（`/manage/`）

## 七点五、管理端页面规范（必须遵守，对齐 arco-design-pro-vue）

新写/改动管理端页面一律使用脚手架原生模式，禁止自创布局：

```vue
<template>
  <div class="container">
    <Breadcrumb :items="['menu.xxx', 'menu.xxx.yyy']" />
    <a-card class="general-card" title="页面名">
      <a-row class="toolbar" align="center">
        <a-col :span="16"><!-- 筛选/搜索，左 --></a-col>
        <a-col :span="8" class="toolbar-right"><!-- 主操作按钮，右 --></a-col>
      </a-row>
      <a-table ... />
    </a-card>
  </div>
</template>
<style scoped lang="less">
.container { padding: 0 20px 20px 20px; }
.toolbar { margin-bottom: 16px; }
.toolbar-right { display: flex; align-items: center; justify-content: end; }
</style>
```

- `Breadcrumb` 是全局注册组件（items 传菜单 locale key），**每个页面顶部必须有**
- 卡片标题用 `title` 属性；工具栏放卡片体内（`margin-bottom: 16px`），**不塞 title/#extra 槽**
- 区块间距统一 16px（`a-row :gutter="16"`）；界面文案中文直写，不引 i18n key（面包屑除外）

## 六点五、全系统走查记录（v58）

### 修复的真实 bug

| # | 问题 | 根因 | 修复 |
|---|---|---|---|
| 1 | 订单详情「资费/流量/通话」显示 `-` | `product_snapshot` 只存 10 个字段，缺价格/佣金类 | 补 `sale_price`/`commission`/`rebate_type`，共 13 字段 |
| 2 | 渠道停用后仍可下单，产生异常单 | 下单不校验渠道状态 | `createFromH5` 校验渠道存在且 `status=1`，否则 422 拦截 |
| 3 | 产品标了上游但没绑渠道也能下单 | 只判 `source_type==2` 没判 `channel_id` | 缺渠道直接拒绝，避免静默变异常单 |
| 4 | `channel_id` 可能写入 `0` 而非 `NULL` | `source_type == 2 ? (int)$channel_id : null` 未判空 | 改为显式判 `!empty($channel_id)` |

### 走查覆盖范围（每次大改后应重跑）

**接口层**：管理端 15 个 GET（stats/order/product/channel/blacklist/log×3/setting×2/login）+ C 端 7 个 + 3 类回调
**写操作**：产品上下架、渠道启停、订单备注/编辑、黑名单开关、产品保存、设置保存
**边界**：不存在的 id（404）、无 token（401）、错误 token（401）、删有引用的渠道/产品（422）、分页越界、超大 pageSize
**前端**：7 个页面渲染（contentLen > 200、无 not found、无横向滚动）、订单详情 5 Tab、产品编辑 6 Tab、渠道编辑弹窗

## 七、踩坑记录（必须遵守）

1. TP8 `.env` 扁平键**必须大写且写在所有 `[section]` 之前**，否则键名被加 section 前缀。
2. `china-division` 浏览器端只能 `import from 'china-division/dist/*.json'`；主入口是 Node CJS（`__dirname`），直接 import 运行时崩溃。
3. 自定义异常处理器必须先放行 `HttpResponseException`（TP8 中间件短路机制）。
4. `php -r` 在 zsh 中的 `??` 语法易触发解析错误，复杂 PHP 单行用临时脚本文件执行。
5. Vite 构建输出目录用 `resolve(__dirname, ...)` 绝对路径，`__dirname` 基于 config 文件所在目录。
6. **路由必须父 redirect + 子独立 path（一级菜单空白 bug 根因）**：若父路由带 `component: DEFAULT_LAYOUT` 且子路由用 `path: ''`，菜单点击时 `router.push({name: 父级name})` 会**只匹配父路由**（layout），子页面组件永不挂载 → 内容区只剩 `<!---->` 空白。正确写法：
   ```ts
   { path: '/orders', name: 'orders', component: DEFAULT_LAYOUT, redirect: '/orders/list',
     meta: { hideChildrenInMenu: true, ... },
     children: [{ path: 'list', name: 'OrderList', component: () => import(...),
                  meta: { hideInMenu: true, activeMenu: 'orders' } }] }
   ```
   即：父级必须有 `redirect` 指向子级真实 path，子级必须 `hideInMenu: true`（不进菜单）且用 `activeMenu` 指回父级保证高亮。
7. 排查 SPA 白屏先看 `document.querySelector('.arco-layout-content').innerHTML.length`：若只有约 7 字符（`<!---->`）说明组件未挂载（路由问题），若报 chunk 404 才是构建产物问题——两者根因完全不同。
8. 构建产物目录**不要用 `emptyOutDir: true` 清空**（旧版本 SPA 内导航会 404）；配置为 `false` 并定期清理过期 chunk。
9. **`page-layout.vue` 禁止使用 `<transition mode="out-in">`**：它与 keep-alive + v-if/v-else 共存时，路由切换会卡在第一个渲染的组件上（URL 与路由名都变了但 DOM 不变，表现为「点菜单页面不切换」）。管理端页面切换不需要动画，直接渲染。
10. 页面路由若不需要缓存，在子路由 `meta` 加 `ignoreCache: true`（否则 keep-alive 的 `include` 未包含该组件名时，组件既不渲染也不缓存）。
11. **TP8 的 Query 对象有状态**：`$q = Db::name('x')` 后连续调 `where()` 会累积条件。多次独立查询必须每次重新 `Db::name()`，否则后续查询永不命中（黑名单多类型校验踩过此坑）。

## 八、待定（明确前不得假定）

- 是否使用 Redis / 队列（当前默认：MySQL + ThinkPHP 命令行定时任务）
- 管理端 RBAC、C 端账号体系（表结构已留扩展点）
- 短信验证码通道（产品 `verify_mode` 开关已就绪，V1 未接通道，C 端暂不渲染验证码输入）
- 站点实际运行 PHP 版本（本机 CLI 为 8.2.28，EServer 有 php-8.5 可切；代码按 PHP 8.x 兼容写法）

## 九、管理端视觉规范补充（设计令牌层）

全局样式 `src/assets/style/design-tokens.less`（由 `global.less` 顶部 `@import`）统一管理：

- **卡片**：圆角 8px、边框 `--color-border-1`、阴影 `0 1px 3px rgba(0,0,0,.04)`、header 16px 20px
- **表格**：表头 `--color-fill-1` 背景 + 13px、行 hover 高亮、单元格 13px
- **查询区**：统一类名 `page-query`（表单）+ `page-query-actions`（按钮组，`align-items:flex-end` 与输入框底边对齐）
- **单元格文本**：`cell-main` / `cell-sub` / `cell-mono` / `cell-price`
- **工具类**：`.container`（20px 内边距）、`.mt8/.mt16/.mb8/.mb12/.mb16`
- **圆角变量**：`body { --border-radius-small: 4px; --border-radius-medium: 8px; }`（CSS 变量能穿透 scoped，改 Arco 组件圆角必须用这种方式）
- **表格列宽铁律**：所有列 `:width` 之和必须 ≤ 容器宽度（1440 屏约 1100px），否则表格会横向溢出并把内容压扁；次要列（来源/销量/创建时间）能砍就砍，操作列不超过 200px

## 十、视觉精修规则（v13-v17 实证经验）

### 允许改的（安全区）
- **组件内 scoped 样式**：`<style scoped>` 只影响当前页面，改坏了不波及全局
- **CSS 变量**：`body { --border-radius-medium: 8px }` 可穿透 scoped 影响 Arco 组件，是最稳的全局微调方式
- **自定义 div 的类**：欢迎条、KPI 卡、单元格文本等自建元素
- **表格列宽 / 单元格内容结构**

### 禁止改的（危险区，已验证会破坏布局）
- **`.arco-*` 内部结构元素的 `background` / `display` / `position`**
  实测教训：覆盖 `.arco-menu-item` 背景会导致菜单文字渲染异常、覆盖 `.layout-sider` 相关链路会让侧栏整体消失。
- 全局修改 `.arco-card` 的 `padding`/`border-radius` 之外的结构性属性

### 表格单元格规范
- 双行单元格：主文本 `cell-title`（19px 行高） + 次文本 `cell-sub`（17px 行高，`--color-text-3`）
- 金额统一 `price` 类：`rgb(var(--red-6))` + `font-weight:500` + `white-space:nowrap`
- 订单号等长串：`cell-mono` + `nowrap`（否则会断行成两截）
- 无图片时用 `.cover-placeholder`（42×42 灰底 + 图标）占位，保证行高一致

### 视觉基调（当前生效）
- 欢迎条：深蓝灰渐变 `linear-gradient(105deg, #2f3d5c, #3d5177)`
- 卡片：圆角 8px、阴影 `0 1px 3px rgba(0,0,0,.04)`
- 表格：表头 `--color-fill-1`、行 padding 10px、hover 高亮
- KPI：图标 42px/圆角 10px、数值 27px/字距 -0.3px

## 十一、列表页范式（严格对齐 arco-design-pro 官方 search-table）

**权威参照：** `https://github.com/arco-design/arco-design-pro-vue` → `arco-design-pro-vite/src/views/list/search-table/index.vue`
本地参照副本：`/tmp/arcopro/arco-design-pro-vite/src/views/list/search-table/index.vue`

### 查询区结构（必须照抄此结构，禁止自创）
```vue
<a-row>
  <a-col :flex="1">
    <a-form :model="formModel"
            :label-col-props="{ span: 6 }"
            :wrapper-col-props="{ span: 18 }"
            label-align="left">
      <a-row :gutter="16">
        <a-col :span="8">
          <a-form-item field="xxx" label="XXX"><a-input /></a-form-item>
        </a-col>
        <!-- 每行 3 个筛选项，span=8 -->
      </a-row>
    </a-form>
  </a-col>
  <a-divider style="height: 84px" direction="vertical" />
  <a-col :flex="'86px'" style="text-align: right">
    <a-space direction="vertical" :size="18">
      <a-button type="primary">查询</a-button>
      <a-button>重置</a-button>
    </a-space>
  </a-col>
</a-row>
<a-divider style="margin-top: 0" />
```

要点：
- `<a-row>` **不能加 `:wrap="false"`**（会挤出屏幕），靠 `a-col :flex="1"` 自动分配
- 按钮列固定 `:flex="'86px'"`，竖排 `a-space direction="vertical" :size="18"`
- 分隔线 `height: 84px` 是要点，视觉对齐两行表单

### 工具栏行（divider 下方）
```vue
<a-row style="margin-bottom: 16px">
  <a-col :span="12">
    <a-space><a-button type="primary">新建</a-button>...</a-space>
  </a-col>
  <a-col :span="12" style="display: flex; align-items: center; justify-content: end">
    <a-button>导出</a-button>
    <a-tooltip content="刷新"><div class="action-icon"><icon-refresh :size="18"/></div></a-tooltip>
  </a-col>
</a-row>
```
- 图标工具栏 `.action-icon`（`display:flex; margin-left:12px; cursor:pointer; hover 变蓝`）
- **不要在工具栏放密度/列设置下拉**——本项目实测会被右边界裁剪

### 表格
- `:bordered="false"` + `:size="tableSize"`（官方默认 medium）
- 列宽总和 ≤ 容器宽度（1600 屏约 1300px），保证一屏完整展示、无横向滚动
- 操作列 `fixed="right"`，宽度 150-180px，模式为「1-2 个 `type="text"` 按钮 + 更多下拉」
- 高危操作（删除/取消/推送）用 `Modal.confirm` 二次确认，下拉项用 `divided` 分组、红色文字标识危险项

### 复用组件
`<QueryFilter :model="queryForm" :items="queryItems" @search @reset />`（全局注册，内部已实现上述官方结构）

```ts
const queryItems = computed(() => [
  { field: 'keyword', label: '关键词', type: 'input', placeholder: '...' },
  { field: 'status',  label: '状态',   type: 'select', options: [...] },
  { field: 'dateRange', label: '时间', type: 'range' },
]);
```

### 筛选项完整度要求（v21-v22）
1. **禁止用 Tabs 做状态切换筛选**——状态一律用下拉筛选器（Tabs 占空间且无法与其他条件组合）。
2. 每个列表页筛选项按下表配齐，**不要只放关键词+一两个下拉**：

**订单列表（11 项）**：关键词、下单时间（区间）、主状态、推送状态、号码状态、财务状态、产品、运营商、客户姓名、推广来源、异常原因（有/无）

**产品列表（13 项）**：关键词、上架状态、产品类型、运营商、结算模式、三照要求、选号要求、来源（本地/上游）、上游状态、月租下限、月租上限、佣金下限、佣金上限

其他列表页：
- 黑名单：类型、关键词、状态
- 渠道日志：渠道、方向、接口路径、时间范围

3. 新增筛选项必须**同步扩展后端接口**（`app/admin/controller/{Order,Product}.php` 的 `list` 方法），并在验收时逐个用 curl 验证筛选结果数量正确。

### 筛选区布局（v23 最终版，参考极团智联 jtiot.com）
**禁止用 label + 表单栅格**（之前的 label span=6 方案），改为 **CSS Grid 自适应 + 展开收起**：

```vue
<QueryFilter :model="queryForm" :items="queryItems" @search="load" @reset="resetQuery" />
```

组件内部实现（`src/components/query-filter/index.vue`）：
- `display: grid` + `gridTemplateColumns: repeat(N, minmax(0,1fr))`
- **列数由容器宽度动态计算**：`Math.floor(width / 210)`，限制 1~6 列
  - 1600px → 6 列 / 1280px → 5 列 / 1024px → 4 列 / 768px → 3 列 / 手机 → 1 列
- `ResizeObserver` 监听容器宽度实时重算 + `window.resize` 兜底
- **收起态（默认）只显示第一行**（`v-show="idx < cols"`），点「展开」显示全部
- 按钮区：查询（primary）/ 重置（灰底）/ 展开|收起（仅当筛选项 > 列数时出现），**整组靠右对齐**（`justify-content: flex-end`）
- **展开/收起图标语义**：收起态显示 `icon-down`（下箭头=点击后向下展开），展开态显示 `icon-up`（上箭头=点击后收起）
- 控件 placeholder 用**字段名**（如「主状态」「推送状态」），不用「全部」「请选择」

### 数据列表单元格与操作列（v24 最终版）

**操作列铁律：**
1. `fixed="right"` + `align="center"`，宽度 **150-200px**
2. **最多显示 3 个直接按钮**（详情/编辑等高频操作 + 1 个状态主操作如推送/上架），**第 4 个起全部收进「更多」下拉**
3. **按钮样式（参考极团智联）：彩色胶囊**
```css
.op-btn {
  height: 26px; padding: 0 10px; font-size: 13px; line-height: 26px;
  color: rgb(var(--arcoblue-6)) !important;
  background: rgba(var(--arcoblue-6), 0.09) !important;
  border: none !important; border-radius: 4px;
  &:hover { background: rgba(var(--arcoblue-6), 0.16) !important; }
}
/* 语义变体 */
.op-green   { color: green-6 !important; background: rgba(green-6, .09) !important; }  /* 详情/查看 */
.op-gray    { color: gray-9  !important; background: fill-2 !important; }               /* 更多/次要 */
.op-danger-btn { color: red-6 !important; background: rgba(red-6, .09) !important; }    /* 危险 */
```
- 按钮组 `a-space :size="6"`，操作列宽 ≥240px（订单）/200px（产品），否则按钮被截断
4. 危险操作（删除/取消）在下拉里用 `.op-danger` 红色，并用 `divided` 与前文分组
5. `a-space :size="0"` + 按钮自带 padding，实现紧凑无间隙排列

**单元格铁律：**
1. `:deep(.arco-table-td) { vertical-align: middle; word-break: keep-all; padding: 12px; }`
2. **金额、手机号、运单号、订单号必须 `white-space: nowrap`**，否则会出现 `¥125.` + `00` 这种断行
3. 双行单元格：主文本 `.cell-title`（13px / 行高 20px / text-1）+ 次文本 `.cell-sub`（12px / 行高 17px / text-3 / margin-top 2px）
4. **表格必须设 `:scroll="{ x: '100%' }"`** —— 否则 a-table 会按内容撑开超宽，把空白挤到右侧
5. 列宽总和控制在容器宽度内（1600 屏约 1300px）；状态列若含多个标签（如「上架」+「上游已下架」）需 ≥130px 防截断

**后端配套：** 列表接口 `field()` 必须包含前端要展示的所有字段（曾漏掉 `commission`/`rebate_type` 导致佣金列空白）。


### 数据列完整度（v25 铁律）
**数据列表必须尽可能展示后端所有业务字段**，不要为了"一屏放得下"砍字段。

- 订单列表 **23 列**：ID / 订单号 / 上游单号 / 产品 / 客户 / 身份证 / 收货地址 / 选号 / 主状态 / 推送状态 / 号码状态 / 财务状态 / 物流 / ICCID / 激活时间 / 首充金额 / 佣金 / 推广来源 / 内部备注 / 下单 IP / 提交上游 / 完结时间 / 操作
- 产品列表 **22 列**：ID / 产品 / 类型 / 运营商 / 月租 / 通用流量 / 定向流量 / 通话 / 合约期 / 年龄限制 / 佣金 / 来源 / 上游状态 / 办理材料 / 可发地区 / 配送方式 / 销量 / 排序 / 上架状态 / 定时下架 / 创建时间 / 操作
- 固定列：首列关键标识 `fixed="left"`、操作列 `fixed="right"`
- 表格 `:scroll="{ x: 2900~3200 }"` 开启横向滚动
- 长文本列（备注/地区）用 `ellipsis + tooltip` 展示
- **后端 `field()` 必须与前端列一一对应**，缺字段会导致整列空白（踩过 commission 的坑）

### 筛选字段铁律（v26）：禁止合并关键词
**绝对不能**把多个业务字段合并成一个「关键词」输入框（如「订单号/手机号/上游单号」）。

原因：合并后无法实现多条件同时查询（找「客户A + 状态待处理 + 产品X」的订单）。

**订单管理 16 个独立筛选项：**
| 类型 | 字段 |
|---|---|
| 单号类（模糊） | 订单号、上游单号、客户姓名 |
| 精确匹配 | 完整手机号、选号号码 |
| 编号类（模糊） | ICCID、物流单号 |
| 状态类 | 主状态、推送状态、号码状态、财务状态、异常原因 |
| 关联类 | 产品、运营商 |
| 来源类 | 推广来源 |
| 时间类 | 下单时间区间 |

**产品管理 15 个独立筛选项：** 产品标题、上游编码、上架状态、产品类型、运营商、结算模式、三照要求、选号要求、来源、上游状态、月租下限/上限、佣金下限/上限

**后端实现要求：**
- 每个筛选项对应独立 query 参数（`orderNo` / `channelOrderNo` / `receiverPhone` / `receiverName` / `selectNumber` / `iccid` / `expressNo` …）
- 手机号、选号、运单号用等值匹配（`=`）；单号、姓名、ICCID 用模糊匹配（`LIKE`）
- **所有条件用 AND 组合**，互不干扰
- 必须实测多条件组合：`?receiverName=测试&status=2` 返回正确交集结果
- 保留 `keyword` 参数作向后兼容（导出等场景）

### 筛选区 compact 模式（v56）
当页面**没有 `primary` 筛选项**时（如风控管理只有 3 个筛选），`QueryFilter` 自动进入 compact 模式：
`.filter-bar` 变 `display:flex; flex-wrap:nowrap`，网格 `flex:1 1 0` 占左侧、按钮 `flex:0 0 auto` 挤右侧，
**筛选项与查询按钮同一行**（总高 32px，省掉一整行）。

关键：`flex-basis` 必须是 `0`（不是 `auto`），否则网格内容会把按钮顶到下一行；容器必须 `nowrap`。
有 `primary` 项的页面（订单/产品）不受影响，仍是「网格区 + 常用项+按钮行」两行结构。

### 筛选区布局：常用项内联（v29）
筛选项分两级，避免按钮行左侧大片空白：

```ts
const queryItems = [
  // 常用项 → 显示在「查询/重置」按钮行左侧
  { field: 'orderNo', label: '订单号', type: 'input', primary: true },
  { field: 'receiverPhone', label: '手机号', type: 'input', primary: true },
  { field: 'status', label: '主状态', type: 'select', primary: true, options: [...] },
  // 其余 → 上方网格区（可折叠）
  { field: 'channelOrderNo', label: '上游单号', type: 'input' },
  ...
];
```

布局结构：
```
[网格区：非常用筛选项，自适应 1-6 列，可展开/收起]
[操作行左：常用筛选项(primary)]        [操作行右：查询 重置 展开]
```

配置建议（每页 2-3 个 primary）：
- 订单：订单号、手机号、主状态
- 产品：产品标题、上架状态
- 黑名单：关键词
- 渠道日志：接口路径

### 订单操作列（v31 最终定型）
**固定 4 个按钮，所有订单行完全一致，不做任何状态条件隐藏：**

| 按钮 | 功能 | 颜色 |
|---|---|---|
| 详情 | 打开详情抽屉 | 绿 |
| 编辑 | 弹窗编辑**所有本地字段** | 蓝 |
| 重提 | 弹窗**可选产品**重新提交上游 | 蓝(primary) |
| 备注 | 弹窗填写内部备注 | 灰 |

**禁止**：按状态 v-if 隐藏按钮（会导致每行按钮数量不一、出现空白位）；用「更多」下拉塞次级操作。

**编辑弹窗支持字段（全部本地可改）：**
收件信息（姓名/手机/身份证/省市区/详址/选号）+ 订单字段（主状态/号码状态/财务状态/物流公司/物流单号/ICCID/佣金/首充金额/推广来源/异常原因/内部备注）
- 身份证留空表示不修改，变更时重新 AES 加密 + 重算 HMAC
- **任意状态均可编辑**（已激活/已取消也可改本地记录）
- 省市区统一用 `a-cascader` 三级联动（数据源 `/storage/regions.json`），选择后自动写入名称 + 国标 6 位编码，不再手填编码

**重提逻辑：**
- 可切换产品（下拉只列 `source_type=2` 的上游产品）
- 切换时同步更新 `product_id` / `channel_id` / 佣金 / 结算模式 / 产品快照
- 弹窗会**带出当前收件信息**（姓名/手机/省市区/详址），可修改后一起重提；身份证留空表示不修改
- **按选中产品带出材料照片要求**：已有照片直接预览/可替换，缺失项必须在弹窗内上传；切换产品会重新计算要求并清空未提交的临时 token
- 收件信息/照片先落本地再推上游；**推送失败只回滚产品切换，不回滚收件信息或照片修改**（方便修正后重试）
- 后端按省市区名称反查国标编码，不信任前端编码；照片按目标产品要求校验（`OrderPhotoService::saveForProduct()`）
- 已激活 / 已取消的订单禁止重提

### completed_at 字段语义（v38 修正）
`orders.completed_at` **不是「完结时间」，是「发货时间」**——记录订单**第一次**变为已发货的时刻，只写一次不覆盖。

**写入时机（三处，均带 `empty($order['completed_at'])` 判断）：**
1. 上游回调/手动查单更新：`ship_status >= 2` 或 `status >= 3` 时
2. 后台人工填物流（`setExpress`）：同时置 `ship_status = 2`
3. 后台编辑订单把发货状态改为已发货时

**禁止**在「标记已激活」时写该字段（早期实现有此逻辑，已移除）。
**前端标签**：显示为「发货时间」，不是「完结时间」。

### 产品信息列（v44）
订单列表「产品信息」列 5 行：
| 行 | 内容 |
|---|---|
| 产品 | 产品名称（可点击弹窗）+ `＃产品ID`（灰色） |
| 佣金/结算 | `月返¥125.00` 连写（金额红色），不要「¥125.00 / 月返」的倒序格式 |
| 上游渠道 | 渠道名 `卡业联盟` + `（56644）`渠道产品编码；纯本地显示「本地」 |
| 运营商 | 标签 |
| 渠道备注 | `products.channel_note` 字段，产品编辑弹窗可填，hover 看全文 |

**新增字段**：`products.channel_note VARCHAR(255)`
**后端**：订单列表额外返回 `channelName` / `channelProductCode` / `channelNote`（JOIN products + channels）

### 表头对齐（v44 关键踩坑）
Arco 的 `.arco-table-cell` 默认带 `display: flex` + 自身对齐类，导致 `text-align: left` 无效、表头文字始终居中。

**正确做法（必须三件套）**：
```less
:deep(.arco-table-th) {
  padding: 0 !important;
  .arco-table-cell,
  .arco-table-cell-align-center,
  .arco-table-cell-align-left {
    display: block !important;      // 关键：干掉 flex
    padding: 12px 16px !important;  // 与 td 内边距一致
    text-align: left !important;
  }
  .arco-table-th-item-title {
    display: inline !important;     // 关键：不能是 block + width:100%
    width: auto !important;
  }
}
```
**表头与单元格内边距必须相同**（都是 `16px`），否则左边界对不齐。

### 订单号与订单 ID（v46 定稿）
**订单号格式：`YYMMDD` + 3 位当日序号**（超 999 自动扩为 4 位）
- 示例：`261121001`、`261121002`、`261121999` → `2611211000`
- 长度 9-10 位（原 16 位 `OK20261121040513` 已废弃）
- 生成逻辑：查当日最大序号 +1，冲突重试（`OrderService::genOrderNo()`）
- 优点：短、含日期、不暴露累计单量

**订单 ID：`BIGINT AUTO_INCREMENT` 从 10000 起**（`ALTER TABLE orders AUTO_INCREMENT = 10000`）

**列表显示**：订单号（等宽 13px 加粗）+ `＃10000`（灰色 ID）同一行，均可点击复制。


### 数据库变更规则（开发阶段）
**当前项目未上线**，数据库结构变更直接改 `install/HaoTeamOms.sql` 并在本机执行，**不产出增量迁移脚本**。

- 唯一建库脚本：`install/HaoTeamOms.sql`（含全部表 + 初始数据，可直接 DROP/CREATE 重建）
- 结构变更后必须验证：`mysql < install/HaoTeamOms.sql` 能无错重建（用临时库验证后删除）
- 已存在数据的表结构变更，用 `ALTER TABLE` + `UPDATE` 直接在本机执行，不写脚本文件
- 上线后才引入版本化迁移机制

## 十一又三分之一、权限体系与销售渠道（v60）

### 权限模型：无角色表，按用户绑定权限点

**不做角色表**。`admins.is_super` 只有「超管 / 普通用户」两态，普通用户的权限存在 `admin_permissions`（用户 ↔ 权限点多对多）。

| 表/字段 | 作用 |
|---|---|
| `admins.is_super` | 1 = 绕过所有权限校验，防把自己锁死 |
| `admins.token_version` | 改密/禁用/改权限时 +1，旧 Token 立即失效 |
| `admin_permissions` | `(admin_id, permission)` 唯一，权限点如 `order.refund` |

权限点字典唯一事实来源：**`app/service/Rbac.php::PERMISSIONS`**（39 项 / 9 个分组），前端勾选框由 `Rbac::groups()` 动态渲染，**加权限只改后端常量，前端零改动**。

### ⚠️ 权限点同步准则（新增功能模块必读）

新增任何带操作的模块时，**必须同步 4 处**，否则该模块对所有普通用户不可用或可被越权访问：

1. **`app/service/Rbac.php::PERMISSIONS`** 登记权限点
   - 命名 `模块.动作`，如 `sales.view` / `sales.write` / `sales.del`
   - 每个模块至少三件套：`view`（进页面）、`write`（增改/启停）、`del`（删除）
   - 高危动作（退款/删除/改支付密钥）标 `'high' => true`，前端显示红色「高危」标签
2. **`app/middleware/AdminRbac.php::MAP`** 登记写接口
   - 键为 pathinfo 末段（`order/refund`），值 `'order.refund'`
   - 未登记的接口默认「仅需登录」，**新增写接口必须登记**
   - 列表类 GET **不**放这里，改为控制器内 `Rbac::guard($request, 'xxx.view')`
3. **前端路由 `meta.permission`** 填对应 `view` 权限点（`src/router/routes/modules/*.ts`）
   - 拿到它，菜单自动按权限过滤、越权访问自动弹回有权限的首页
4. **控制器内 view 校验**：`if ($deny = Rbac::guard($request, 'sales.view')) return $deny;`

**验收自查**：用只有 `xxx.view` 的普通账号登录 → 菜单只显示该模块 → 手动改 URL 进别的模块被弹回 → 调用写接口返回 403。

### 菜单顺序（`meta.order`）

### 孤儿图片回收（`app/service/ImageGc.php`）

**核心难题：不能只看「这个字段换了」，还要确认没别的记录在用同一个文件。**

三个真实场景：

| 场景 | 错误做法 | 正确做法 |
|---|---|---|
| 两个产品共用一张封面图 | 删产品 A 时把图删了 → 产品 B 破图 | 删前查全库引用 |
| 产品换封面图 | 旧图永远留在磁盘 | 换图后清旧图（确认无引用） |
| 订单快照存了产品图 | 删产品时删了图 → 订单详情破图 | 查 `orders.photos` |

`ImageGc::referenced($url)` 覆盖以下引用：

```
products.cover_img / products.photo4_demo
products.detail_content / activation_desc / delivery_desc  （LIKE 匹配富文本 HTML）
orders.photos                                   （LIKE 匹配 JSON）
admins.shop_config                              （店铺装修 logo/二维码）
poster_templates.bg_image
settings{site_logo, site_service_qr, poster_config, photo_demo}
```

**用 LIKE 而不是等值**：同一 URL 可能藏在 JSON 数组里，等值查会漏。删前宁可慢一点。

**安全策略**：

1. 只删 `/storage/` 开头的**本地**文件，**云端对象绝不自动删**
   （云端对象可能被历史 URL 引用，删了无法恢复；交给存储生命周期规则）
2. 系统资源永不删：`brand/logo.png`、`poster/*-default.png`
3. 删除写 `audit_logs`（`system.image_gc`），可追溯

**接入点与顺序铁律**：

```php
// ✅ 必须先删/改数据库记录，再调 ImageGc
Db::name('products')->where('id',$id)->delete();
ImageGc::gcDeletedProduct($product);

// ❌ 顺序反了会永远删不掉 —— referenced() 会命中自己
```

已接入：产品保存/删除、设置保存（logo/二维码/海报底图）、店铺装修、海报模板增删改、订单照片重传。

**历史遗留兜底**：`风控管理 → 照片清理 → 孤儿文件清理`
扫描 `public/storage/{products,photos,photos_tmp,poster}`，逐个查引用后清理。
接口 `GET /admin/storage/orphans`（`execute=1` 才真删）。

**路径拼接的坑**：`str_replace(public_path(), '', $abs)` 结果已含 `storage/` 段，
不能再拼 `/storage/`，否则变成 `/storage/storage/...` 导致全部误判为孤儿。

### 数据清理中心（`系统设置 → 数据清理`，v71）

**所有保留天数都是后台可配项**，存 `settings.cleanup_config`，不硬编码。

| 类型 | 默认 | 特殊规则 |
|---|---|---|
| `channel_logs` 渠道日志 | 30 天 | — |
| `audit_logs` 操作审计 | 180 天 | **`level=3`（错误级）永不删** |
| `apizes_logs` ApiZes | 90 天 | — |
| `order_events` 订单事件 | 365 天 | — |
| `order_pushes` 推送记录 | 365 天 | **每单最新一次永不删**（排查/手动查单要取最新推送版本与快照） |
| `verify_records` 验证记录 | 7 天 | 按创建时间清理（过期未核销的也删；验证码有效期只有 5 分钟，不存在重放风险） |
| `cleanup_logs` 清理日志 | 180 天 | — |
| `photo` 材料照片 | 90 天 | 只清终态订单，可保护推送失败单 |
| `orphan` 孤儿文件 | 7 天保护期 | 只清本地无引用，系统资源永不删 |

`auto_enabled`：**默认关闭**。关闭时 `data:clean` 只做预览不会真删——防止误配后半夜把数据清了。

### 两处特殊清理规则（不能简单按时间删）

```php
// 审计：错误级是追责凭证，永不删
$q->where('level', '<>', 3);

// 推送：每单最新一次必须留（排查/手动查单要取最新推送版本与快照）
$q->whereRaw('id NOT IN (SELECT MAX(id) FROM (SELECT MAX(id) AS id FROM order_pushes GROUP BY order_id) t)');
```

### 入口

- **页面**：系统设置 → 数据清理（保留策略 / 图片清理 / 手动清理 / 宝塔定时 / 清理记录）
- **命令**：`php think data:clean [--dry-run] [--type=logs|photo|orphan|all] [--force]`
- **宝塔计划任务**：页面直接给出可复制命令，建议 `0 3 * * *`（每天凌晨 3 点）

`--force` 可绕过 `auto_enabled`（应急手动跑一次）。

### 批量删除要分批

单次上限 `batch_limit`（默认 500），且删除时按 ID 分批（每批 500）执行，
避免一个大 DELETE 长时间锁表。

### 单类型清理

接口 `POST /admin/cleanup/run {scope:'logs', type:'channel_logs'}`，
`type` 为空时按配置清全部。页面表格每行的「清理」按钮用这个。

### 已下线

`/risk/photo-clean` 页面、`PhotoClean` 控制器、`log:clean` / `photo:clean` 命令全部移除。
底层能力（`PhotoCleanup`、`ImageGc`）保留，由 `Cleanup` 统一调度。

数据概览 0 / 用户管理 1 / 产品管理 2 / 订单管理 3 / 销售渠道 4 / 渠道管理 5 / 系统日志 6 / 风控管理 7 / 系统设置 8

新增一级菜单时选一个未被占用的 order 值，并同步更新此表。

### JWT 与 Token 失效

签发 payload 增加 `tv`（= `admins.token_version`）。`AdminAuth` 每次请求**查库**校验：
- 账号不存在 → 401；`status != 1` → 401「账号已被禁用」
- `payload.tv !== token_version` → 401「登录状态已变更，请重新登录」

以下操作必须 `token_version + 1`：改密码、重置他人密码、启用/禁用、改权限点、改超管标记。
`Db::raw('token_version + 1')` 原子自增，不要先读后写。

### 前端权限判定

```ts
const perm = usePermission();
perm.has('order.refund')          // 按钮级 v-if
perm.accessRouter(to)             // 路由守卫（读 meta.permission）
```

**`isSuper` / `permissions` 必须在 Pinia `state()` 里初始化**（`false` / `[]`），否则 `$patch` 写入后不响应，会出现「有权限但被判定为无权限」的假象（踩过此坑，排查花很久）。

登录守卫判断「权限已加载」要用 `permissions.length > 0`，**不能用 `permissions` 的真值**（空数组是 truthy）。

### 推广归因：用户店铺标识 + 销售渠道（两个独立维度，v62）

**核心认知：这是两个完全独立的字段，不要互相模拟。**

| 维度 | 存储 | 链接参数 | 含义 |
|---|---|---|---|
| 推广用户 | `admins.shop_code`（`s1`/`s2`…，一人唯一） | `?u=s1` | **谁**推广的 |
| 销售渠道 | `sales_channels.code`（`xhs001`…） | `?c=xhs001` | 用**哪个渠道/平台**推广的 |

任意组合都合法：

```
?u=s1&c=xhs001   用户 A 通过小红书渠道推广
?u=s1            用户 A 分享默认店铺链接（无渠道）
?c=xhs001        公共投放链接（无归属人）
```

**⚠️ 禁止**为每个用户自动创建一条 `sales_channels` 记录来当「专属链接」——那会把两个维度硬塞进一张表，污染渠道列表、让删用户变复杂、也让渠道统计失真。（v61 曾这么做，v62 已废弃）

**用户店铺标识码**
- `ShopCode::ensure($adminId)` 幂等，`Admin::save` 新建用户时调用，规则 `s{adminId}`，永不复用
- 用户管理页「店铺链接」列显示 code + 复制按钮，链接形如 `{site_url}/site/?u=s1`
- 用户被停用后 `?u=` 不再归因（避免离职账号继续计业绩）

**销售渠道规则**

| 规则 | 说明 |
|---|---|
| 归因方式 | **实时归因**：不缓存、不设有效期 |
| code 格式 | `^[a-z0-9_-]{2,32}$`，创建后不可改（已印在链接里） |
| 未匹配处理 | code 存在但渠道停用/不存在 → `source` 保留原值，`promo_channel_*` 为空 |
| 删除限制 | 有订单引用 → 422，只能停用 |

**订单落库字段（全部快照）**

```
source              ?c= 原始值（未匹配也保留，便于排查）
promo_channel_id    销售渠道 id
promo_channel_name  渠道名快照
promo_user_id       ?u= 解析出的用户 id
promo_user_name     用户名快照
promo_user_code     店铺标识码快照
```

快照的意义：**渠道改名/换负责人/删除、用户改名，都不影响历史订单的归属与展示**。

**数据范围（行级权限）** —— `app/service/DataScope.php`

| 权限点 | 效果 |
|---|---|
| `order.view` | 订单列表**只看自己推广的**（`promo_user_id = 当前用户`） |
| `order.view.all` | 看全系统订单（**高危**） |
| `sales.view` | 销售渠道**只看自己的**（`owner_id = 当前用户`） |
| `sales.view.all` | 看所有人的渠道（**高危**） |

超管绕过。订单单条动作（详情/推送/编辑/备注/取消/物流/退款/标记激活/修改照片/客户上传链接）均经 `DataScope::canAccessOrder()` 校验，越权 403。
**无 `sales.view.all` 时新建渠道的 `owner_id` 强制为当前用户**。

**前端展示规范**
- 订单列表列名「**订单来源**」，格式 `推广用户 · 销售渠道`
- 用户蓝色（`--arcoblue-6`）、渠道橙色（`--orange-6`），**纯文字双色，不用标签**

**用户独立店铺装修（v63）**

每个推广员可拥有自己的 C 端店铺外观，未配置项**自动回落主系统**：

| 存储 | 可覆盖项 |
|---|---|
| `admins.shop_config` JSON | `site_name` / `site_logo` / `site_contact` / `site_service_qr` / `h5_notice` / `h5_footer` / `h5_slogan` |

- 取值逻辑在 `app/h5/controller/Config.php::index()`：先读主系统 `settings` 作基线，再用 `?u=` 用户的 `shop_config` 覆盖**非空项**
- 空值不写入 JSON（`normalizeShopConfig()` 过滤），因此「清空某项」= 回落主系统，不需要额外开关
- 用户停用后 `?u=` 不生效（与归因规则一致，避免离职账号继续展示）
- 后台入口：用户管理 → 编辑 → **店铺装修**区块，每个输入框的 placeholder 显示「主系统：xxx」提示不填会用什么
- 前端 `fetchSiteConfig(shopCode?)` 传 `u` 才拿到该用户配置；`main.ts` 启动、`ProductList`、`ProductDetail` 三处都要传
- 首页副标题在有店主时显示「{用户名} 的店铺 · {标语}」

**H5 参数透传**：`src/utils/promo.ts` 的 `withPromo(query, promo)` 必须在**每一次 router 跳转**时调用（首页 → 详情 → 下单），否则中途丢参数导致归因为空。

下单落库由 `OrderService::resolvePromo($rawUser, $rawChannel)` 统一处理，不要在各控制器里手写查询。

## 十一又三分之二、图片存储与 HTTP 层（v68）

### 图片存储：URL 自寻址，零表零探测

`settings.storage_config.driver`：`local`（默认）/ `aliyun` OSS / `tencent` COS / `qiniu` Kodo。

**核心原则：数据库里存的就是 URL，域名即驱动标识。** 不需要注册表、不需要探测文件在哪个驱动：

```php
// 唯一的统一入口，所有「把图片地址输出给前端或上游」的地方都必须过它
ImageStore::url($stored)      // = StorageManager::resolveUrl()
//   https://... → 原样返回（云端文件 / 上游原始图）
//   /storage/.. → 拼 settings.site_url（本地存量）
//   空值        → ''
```

**切换驱动兼容的保证：切换时绝不删除 `public/storage/`。** 本地老文件 URL（相对路径）永久有效，云端新文件是完整 URL，两者共存互不影响，**无需任何迁移**。

本地驱动 `put()` 返回 `/storage/{key}`，与改造前完全同构，所以存量数据一个字都不用改。

### 照片三形态（`app/service/storage/PhotoAsset.php`）

不同上游要的照片形式不同，由适配器 `photoMode()` 声明，框架统一提供：

| photoMode | 传什么 | 哪些上游 |
|---|---|---|
| `url` | 完整外链字符串 | kaye / gantanhao / haoyi |
| `base64` | `data:image/xxx;base64,...` | **haoka172 / tianhaocheng / haokeyun** |
| `multipart` | `PhotoAsset` 对象（适配器自取 `binary()`/`filename()`） | **jituan / guangmeng** |

> 广梦云虽然是 multipart，但不是随提单传文件：它要求先调 `/openapi/hk/uploadCert`
> 上传到自己的静态资源，拿到 `fileUrl` 再填 `frontImage/backImage/headImage`。适配器内部完成。

`PhotoAsset::binary()` 取二进制：**本地文件优先 → HTTP 下载兜底**。后者同时覆盖「云端文件」和「切换驱动前的老文件」，所以仍不需要探测驱动。

**日志版本必须只存 URL**（`preparePhotos($photos, $base, $masked=true)`）—— 否则 base64 或二进制会把 `order_pushes.payload` 撑到几 MB。

### 材料照片转正不能用 rename()

现在统一由 `app/service/OrderPhotoService.php` 处理（下单、管理端修改、客户链接共用）：

- 临时照片落在 `photos_tmp/`，**可能在本地也可能在云端**（取决于上传时的存储驱动）
- 读取顺序：本地 `glob` 优先 → 找不到再按当前驱动 `StorageManager::get("photos_tmp/{token}.{ext}")` 逐个扩展名尝试
- 正式照片落到当前配置的驱动（可能是云端）
- 跨介质 rename 不成立，且 rename 只在同分区有效，所以必须「读 → 写 → 删」

管理端旧实现只 `glob` 本地临时目录，切云端存储后补传 100% 报「照片已过期」；已统一到 `OrderPhotoService`，不要再写第二套。

### 订单照片修改与客户上传链接（v79）

#### 管理端：所有照片订单都能改

- 入口在订单详情 → **客户信息 Tab → 材料照片**，按钮「修改照片」「复制上传链接」；不再只藏在抽屉底部
- 显示条件：`photoRequirements` 非空（订单有照片，或产品/快照要求材料）；纯本地订单、敢探号/天号城等不支持补传的渠道**也能改**
- 保存语义：**本地保存优先成功**，返回 `{local_saved, upstream_synced, upstream_msg}`
  - `upstream_synced=true`：已同步上游
  - `false`：本地已保存，上游失败，可点「仅同步上游」重试
  - `null`：纯本地/渠道不支持补传/订单尚未推送，照片只落本系统
- 接口：`POST /admin/order/resendPhotos {id, photos, sync_only?}`；`sync_only=1` 不换图，只把当前照片重试同步上游
- 权限复用 `order.resend_photo`；`uploadPhoto` / `resendPhotos` / `photoLink` 都在 `AdminRbac::MAP` 登记

#### 客户专属上传链接

- 接口：`POST /admin/order/photoLink {id, regenerate?}` → `{url, expires_at, regenerated}`
- 地址：`{site_url}/site/photo/{32位token}`；token 为 `random_bytes(16)`，存在 `orders.photo_link_token`（唯一）
- 默认 7 天有效；`regenerate=1` 生成新 token，旧链接立即失效
- 字段：`photo_link_token` / `photo_link_expires_at` / `photo_link_last_at` / `photo_link_count`
- C 端接口（免登录）：
  - `GET /h5/photo/info?token=` 只返回脱敏姓名/手机号、产品、状态、材料清单、示例图；**不返回旧照片 URL、完整地址、身份证号**
  - `POST /h5/photo/upload` 带 token 校验的临时上传（30 次/小时/token、60 次/小时/IP）
  - `POST /h5/photo/submit` 提交后本地保存并尽力同步上游（10 次/小时/token、20 次/小时/IP）
- C 端页面：`web/h5/src/views/OrderPhoto.vue`，路由 `/photo/:token`；只允许上传/替换，已取消订单禁止提交
- 安全：H5 `index.html` 全站 `Referrer-Policy: no-referrer`（防止 token 通过 Referer 泄露给图片 CDN）；照片页动态加 `noindex,nofollow`
- **不要给客户展示旧身份证照片**：链接可能被转发，页面只显示「已上传，可替换」

#### 照片要求快照

`product_snapshot` 新增 `need_idcard_photos` / `need_photo4` / `photo4_title` / `photo4_prompt`，订单照片要求以快照为准；老订单没有这些键时回退查当前产品，产品已删则按已有照片键推导。

### 172 的 base64 技术债已清

原 `Haoka172Channel::resendPhotos()` 里有个闭包：
```php
// 旧代码：拿到 /storage/xxx 直接返回空 → 照片补传 100% 失败
if (str_starts_with($v, 'data:image')) return $v;
return '';
```
现在框架按 `photoMode()='base64'` 预先转换，适配器直接取值即可。**新增上游不要在适配器里自己转换照片格式。**

### 上游产品导入（v78）

后台「产品管理 → 从上游导入」支持：

- 列表展示主图、标题/资费摘要、运营商/月租/流量/通话/合约/归属地、佣金、结算、材料要求
- 全选（当前页）与逐行勾选，**已导入的行禁用勾选**
- 导入后状态可选：草稿 / 直接上架 / 直接下架
- 批量导入接口 `POST /admin/product/import {channel_id, product_codes:[], status}`（单条 `product_code` 兼容）
- 单次最多 100 个；已导入、上游不存在、拉取失败的会跳过并在返回 `skipped[]` 里给原因
- 导入时统一走 `normalizeDraft()` 补默认值 + 图片转存 + 富文本拼装

### 渠道能力声明（v77）

`ChannelInterface::capabilities()` 是渠道能力的**唯一事实来源**（不是猜「方法返回空就算不支持」）：

- 核心：`catalog` / `numbers` / `submit` / `callback_order` / `query` / `photos_resend`
- 子能力：`catalog_sku` / `numbers_meta` / `submit_sku` / `submit_number_meta` / `submit_callback_url` / `photos_upload` / `photos_inline_submit` / `product_sync`
- **多规格暂不接入**：`catalog_sku` / `submit_sku` 全部 false；导入遇到 `is_sku=true` 的产品直接跳过（上游有多规格也不接）
- 元信息：`callback_ack`（OK / HTTP200 / `success` 号易小写 / `SUCCESS` 敢探号大写 / JSON / `JSON_SUCCESS` 天号城）、`callback_ping_ack`（号易 success、号氪云 SUCCESS）、`photos_mode`、`query_batch`
- 商品回调：`callback_product` 决定是否生成 `/callback/channel/{token}/product` 地址（当前卡业、敢探号）

业务入口必须先用 `ChannelManager::capable($channelId, 能力常量)` 判断：
产品导入 → `catalog`；C 端选号 → `numbers`；推送 → `submit`；补照片 → `photos_resend`；手动查单 → `query`。
不支持的能力**直接拒绝/隐藏**，禁止再返回空数组或 false 假装成功。

`channels` 列表接口会把能力清单返回给前端（账户名称下显示「N 项能力」，hover 看明细）。

### 卡业联盟产品导入字段

卡业列表接口没有结构化月租/流量/通话，只有 `subName` 资费摘要：

- `subName` 正则解析 → `monthly_fee / data_general / data_directional / voice_minutes`
- `tags` → `selling_points`（**必须入库**）：兼容逗号分隔字符串、数组、JSON 数组；老产品若 `selling_points` 为空但 `upstream_raw.tags` 有值，按标签拆分回填
- `descImg` → 转存后写 `detail_content`；`activationImg` → 转存后追加到 `activation_desc`
- `openCardMethod / againType` → `activation_desc`；`firstChargeChannel` → `first_charge_desc`
- `fourthPhotoTitle/Prompt/Url` → 自定义照片标题/提示/示例图；`isPublicSecurityCode` → `need_photo4`
- `needUploadThreeCertificates` → `need_idcard_photos`；`needVerificationCode` → 导入时推导 `verify_mode=1`
- `takeDownTime` → `take_down_time`
- `forbiddenArea` → `forbidden_regions`（**纯文本快照**，可能写「北京,云南,…」或「仅发成都」；C 端「商品资料 → 禁发区域」展示，以「仅发」开头时补「（其余地区不发）」）

其他上游的 `normalizeProduct()` 也按这套键返回；`Product::normalizeDraft()` 会补默认值，缺键不会 500。

### 172 商品字段（真实接口）

- 商品列表是 lowerCamel：`productID / productName / taocan / price / backMoneyType / priceTime / age1 / age2 / rule / numberSel / mainPic / littlepicture / flag`
- `flag=1` 在售；`queryProducts()` 本地过滤 + 分页（上游一次返回全量）
- 名称/套餐含「宽带 / 单宽 / 光纤」→ `product_type=broadband`，`data_general` 取 `200M` 这类速率
- `price` = 佣金；`backMoneyType` 含「秒」→ 秒返，含「次月 / 月月」→ 月返
- `littlepicture` = 详情图（导入后转存写 `detail_content`）
- `disableArea`（禁发区域）→ 反向计算 `service_regions`：省名=整省禁发；省+市=该市禁发；区县无法精确识别时保守整省禁发

### 172 照片：下单后自动补传

172 的上游是「下单」「传照片」两个接口，但本系统视为一个动作：
`submitOrder()` 成功后立即用上游返回的订单号调 `UpPicFile` 上传照片（`photoMode()='base64'`）。

- 照片未传完/上传失败**不回滚订单、不置异常**（订单已在上游创建，置失败会导致重推出重复单）
- 失败写 `order_events(type=photo_resend)`「下单成功，但照片自动上传失败：…」，后台可手动重传
- 三照必须齐全（人像/国徽/手持）；只有自定义照不够

### 广梦云（`guangmeng`）适配器要点

真实账户：`#1000 轻仙`。凭证 `app_id + api_key + base_url + promo_code`（**promoCode 每账户不同，不能默认 1**）。

- 接口真实路径：
  - 商品列表 `POST /openapi/goods/list`（无分页，一次全量）
  - 商品详情 `POST /openapi/goods/details`（参数 **`id`**）
  - 选号 `POST /openapi/base/selectNumber`（`goodsId/promoCode/provinceCode/cityCode/countyCode`）
  - 提单 `POST /openapi/order/apply`
  - 查单 `POST /openapi/order/search`（`customNos`/`keyNos` JSON 数组，单次 ≤10）
  - 重传证件照 `POST /openapi/base/uploadCert`
  - 上传静态资源 `POST /openapi/hk/uploadCert`（multipart `file` → `data.fileUrl`）
- **商品 `code` 实际为空，唯一标识是 `id`** → 本地 `channel_product_code` 存 id；按编码导入时 id/code 都匹配
- 商品详情才有：佣金 `commission`（`settleMode=3` 用 `monthCommission`）、`limitRule`、`details`、`specMode`
  - `details` 是 JSON 图片数组 → 详情图文，导入时逐图转存
  - `limitRule.age` → 年龄；`onlyShippingRegion` 白名单；`noShippingRegion` 省/市/区（区县保守排除所属市）
  - `uploadPhoto=1` → 三照；`customUpload.title` 非空才启用第四照
  - `specMode != 1` 多规格 → 导入跳过
  - `selectNumber`：0 不支持 / 1 全国归属地 / 2 固定 / 3 收货归属地 / 4 省内随机 / 5 省内自选；当前账户实际返回 6 且选号接口提示未开启 → 按不选号
- 提单：
  - 省市区传国标码；优先用订单的 `receiver_*_code`
  - `customNo` = 系统订单号；`payNum=1`；选号传 `selectPhone` + `essProvinceCode/essCityCode`
  - **照片必须先上传到广梦云静态资源**，拿 `fileUrl` 再填 `frontImage/backImage/headImage/customImage1`
  - `callbackUrl` 用 OrderService 实时拼好的（不要自己从 settings.site_url 拼）
- 回调 Header 签名用实际 `apiVersion`；成功应答 **HTTP 200**
- 商品无下架回调 → `CAP_PRODUCT_SYNC`，`product:sync` 按 id 同步
- `matter/compliance/popup` 是上游内部合规提醒，只进 `upstream_raw`，不写渠道备注

### 天号城（`tianhaocheng`）适配器要点

凭证：`downstream_id`（skyDownstreamId）+ `downstream_key`（skyDownstreamKey），全部 POST JSON。

- **没有商品列表/订单查询**：产品后台手工建，`channel_product_code` 填 THC 开头 11 位产品编码；状态依赖回调
- 选号 `POST /api/order/downstream/pick_number`：签名 `md5(productPublicCode&key)` 小写
  - 返回 `dataList[]`，含 `phoneNumber` / `phoneNumberId`；号码 id 缓存 24h，提单自动带
- 提单 `POST /api/order/downstream/create`：签名 `md5(idCard&productPublicCode&key)` 小写
  - `downstreamOrderSn` = 系统订单号；省/市/区传名称；`productionPhone*` 选号参数
  - 照片放 `orderAffix`（base64）：`idCardPortrait/idCardSeal/bareheaded/other`
  - 成功返回 `orderSn`（天号城订单号）
- 回调：JSON POST，无签名，成功必须 **HTTP200 + `{"success":true}`**（`callback_ack=JSON_SUCCESS`）
  - orderStatus：0待开卡/1前置拦截/2开卡中/3开卡失败/4已发货/6终止/18证件不合格待重传/19待审核照片
- 重提证件文档不可用，暂不支持补传；照片只能在提单时随 `orderAffix` 上传

### 号氪云（`haokeyun`）适配器要点

凭证：`user_id` + `token`（secret），需先报备服务器 IP 白名单。签名：参数升序 → `k=v;` → 接 token → md5 **大写**（`upload_base` 不参与签名）。

- 商品列表 `POST /api/outside/goods/get_goods_lists`（参数 `p`；返回 `data`/`list` 两种都兼容）
  - 字段少：`goods_name/goods_code/goods_image/detail/rule_text/add_time`，月租/流量/佣金需人工补
- 选号 `POST /api/outside/order/get_card_list`：返回号码数组 + `ext`，ext 缓存 24h 供 `is_card_ext`
- 提单 `POST /api/outside/order/submit_order`
  - `orderSn` = 系统订单号；`address_code` = 区县国标码
  - 照片走 `upload_base`（JSON 字符串，不签名）：`face/id_back/zhenren/hand`
  - `code=200` 成功，`data` 是平台订单号；`201` 风控订单按失败处理
- 回调：GET `msg=check` 回**大写 SUCCESS**；正式回调回**小写 success**
  - status：10待开卡/20开卡中/21开卡失败/23待上传证件/26已发货/30订单取消
- 补传三证 `POST /api/outside/order/upload_imgs`（`order_sn` + `upload_base`）
- 无订单查询接口，回调丢失只能人工处理

### 云号卡（`yunhaoka`）适配器要点

凭证只有 `app_id`（个人中心授权应用获取，兼作身份凭证），JSON POST、无签名、成功码 **20000**（不是 0）。

- **没有商品列表/选号接口**：产品后台手工建，`channel_product_code` 填上游商品 ID（Long）
- 提单 `POST /api/v1/order/create`
  - `outOrderNo` = 系统订单号；省/市/区传**名称**（不是编码）
  - 照片 `frontImage/backImage/headImage/workImg` 接受 base64 或公网 URL，≤5M
  - `notifyUrl` 传本账户回调地址；`fromTerminal` 用站点名
- 查单 `POST /api/v1/orderQuery`：只能用平台 `oid` 查 → `queryKey()='channel_order_no'`，一次一单
- 补传三证 `POST /api/v1/order/uploadImg`：按 `oid`，三照必传，`workImg` 可选
- 回调：JSON POST，无签名，**body.appId 必须与本账户一致**；成功应答 HTTP 200
  - state：1 待上传照片 / 30 待人工审核 / 40 待开卡 / 60 待发货 / 65 已发货 / 70 已激活 / 99 开卡失败
  - 70 → `active_status=2`、`ship_status=2`；充值金额>0 → `number_status=3`、`charge_status=2`
  - `activeTime/rechargeTime` 是毫秒时间戳，适配器已 /1000
- 无商品上下架回调，也没有 product:sync 依据

### 号易（`haoyi`）适配器要点

凭证：`agent_id` + `secret`（MD5 签名，需先向上游报备服务器 IP）。接口全部 JSON POST，`code=1` 成功。

- 商品列表 `/api/distribution/goods/product_list`：每页固定 15 条，返回 `total/per_page/current_page/last_page/data`
  - **`good_id` 过滤实际无效**（传了仍返回整页）→ 适配器一次拉全量缓存 5 分钟，本地分页 + 按 id 精确过滤
  - 商品名是 `goods_name`（文档没写），`rule` = 佣金，`cost_rule` = 成本
  - `micro_store_configuration` 可能是 JSON 字符串或数组：`current/directional/telephone/current_monthly/original_monthly/goods_subtitle`
- 商品配置 `/api/distribution/goods/product_details_config`：导入时逐商品取（缓存 10 分钟）
  - `is_upload_file=1` → `need_idcard_photos=1`；`photo_num=4` → `need_photo4=1`（第四照=一证通查截图）
  - `select_type`：0 随机 / 1 可选号 / 2 不提供；只有 1 才置 `need_select_number=1`
  - `region=ShippingRegionOnly` 白名单 / `NonShippingRegion` 禁发名单；`region_zone_id` 用号易地址库 id
  - 地址库 `city.xlsx` 的 id↔国标映射已生成到 `app/service/channel/haoyi/region-map.php`
  - **可发地区只写 `service_regions`**；`location_desc` 取 `goods_document.top_level`（归属地说明），禁止写「禁发：…」
  - 上游 `point`（重要提醒/违规宣传警告）只保留在 `upstream_raw`，不写渠道备注、不写卖点
- 提单 `/api/distribution/order/submit_order`
  - `provinceid` 必须是**号易地址库 id**（如 `2,3,4`），不是国标码；适配器从订单的省市区国标码反查
  - 三照：`face` / `id_back` / `zhenren`；第四照 `hand`
  - 选号时传 `user_card`；`select_type=1` 且需要归属地时 `ownership` 传收货省
  - 返回字段可能是 `order_sn` 或 `oder_sn`（文档/示例不一致），两种都兼容
- 补传照片 `/api/distribution/order/re_upload`（`order_sn` = 上游单号；三照必传）→ `CAP_PHOTOS_RESEND`
- 回调：`form-urlencoded`，`up_status` 8=已激活 → `active_status=2`；首充>0 → `charge_status=2`、`number_status=3`，发货+激活后自动完成
  - 5/11=待证件上传：`upstream_status_text` 命中后台「待传照片」提示
  - 验签与请求一致（剔除空值 → ksort → `k=v` 拼接 + secret → md5 小写）；成功回小写 `success`
- 无查单接口，回调丢失需人工核对；无商品下架回调 → `CAP_PRODUCT_SYNC`，靠 `product:sync` 同步下架

### 商品状态同步（无下架回调的渠道）

商品上下架回调目前只有卡业联盟、敢探号提供。其余渠道（172 / 极团 / 号易 / 广梦云等）用定时任务主动查在售商品：

```bash
php think product:sync [--channel=1] [--dry-run] [--allow-empty] [--limit=500]
```

- 只处理「本地已上架 + 属于该渠道账户」的产品；本地有、上游在售列表没有 → 下架
- **上游返回空列表默认跳过**（防止接口异常把整店商品误下架），需显式 `--allow-empty`
- 只下架、不自动上架；下架时发 `product.offline` 通知并写审计 `product.sync`
- 适配器需实现 `productCodesOnSale()` 并声明 `CAP_PRODUCT_SYNC`

crontab 建议：`0 4 * * * cd /path && php think product:sync >> runtime/product_sync.log 2>&1`

### 敢探号（`gantanhao`）适配器现状

公开文档只有提单 `POST /api/plan-market/order/purchase/v2`：

- `sku` = 上游商品名称；`source_sku` = 商品编码（2026.1.12 新增）
- `source_id` = 我方唯一单号；`share_id` + `api_token` 签名
- 姓名/手机号/地址/身份证字段 AES-256-ECB 加密
  - **AES 密钥不需要单独配置**：文档规定 `aes_key = strtoupper(md5(api_token . share_id))`（32 位十六进制）
  - 加密字段固定 5 个：`name` / `mobile` / `address` / `id_name` / `id_num`，输出 base64；省市区、编码、照片 URL 按文档明文
- 照片传 URL（`face_url/back_url/hand_url/custom_photos_url`），也支持 `pic[face]` 文件
- 响应：`{"msg":{"code":0,"info":""},"data":{"status":120,"id":...}}`，`status=120` 才算受理
- **没有商品列表/选号/查单**；有**订单状态回调 + 商品上下架回调**
- 订单回调：`outer_id/plan_mobile_produced/status/iccid/tracking_number/tracking_company/reason/is_activated/activated_at/is_recharged/recharged_at/recharge_amount`
  - 验签：`md5('outer_id=..&plan_mobile_produced=..&status=..' + api_token)`（三字段升序，其它字段不参与）
  - 状态：待发货/已发货 → 本地 2（已发货另置 ship_status=2）；开卡失败/身份证审核失败/订单终止 → 本地 4
- 商品回调：`event_type=product_status`、`product_status=1/2`、`product_code`
- 成功应答：大写 `SUCCESS`；配置回调时的测试消息也回 `SUCCESS`
- 能力声明：`submit` + `callback_order` + `callback_product` + `photos_inline_submit`
- 使用方式：后台手工建产品，**产品标题必须与上游商品名称一致**，上游编码填 `source_sku`

### 回调地址（订单 + 产品）

- 每个渠道账户生成两个地址：
  - 订单回调：`/callback/channel/{callback_token}/order`
  - 商品上下架回调：`/callback/channel/{callback_token}/product`（仅 `callback_product=true` 的适配器，当前卡业、敢探号）
- 渠道管理列表与编辑弹窗都展示并可复制；产品回调地址由 `capabilities()['callback_product']` 决定

### 极团（`jituan`）适配器要点

文档：https://docs.apipost.net/docs/detail/4c98ce2ce09e000

| 项 | 说明 |
|---|---|
| 显示名 | **号卡极团**（`adapterName()`，不要写成「极团」） |
| 请求方式 | 普通接口 form-urlencoded；**提单/补照片 multipart** |
| 密钥 | `apipwd` 必须传 **md5(真实密钥)**，不是明文 |
| 提单 | `api_xid` = 我方订单号，**全局唯一**（重复只收一条） |
| 照片 | 随提单以文件字段上传 `face`/`back`/`hand`，≤2MB |
| 补传 | 独立接口 `POST /order/api/haoteam/getimg`，必须带 `order_id` |
| 回调 | JSON POST，`ApiKey` = **我方密钥 md5 后大写**，需 `hash_equals` 比对 |
| 状态 | 中文串：待处理/已提交/待发货/已发货/已激活/待传照片/审核失败/订单终止 |
| 商品字段 | `shop_name/shop_des/shop_tag/shop_yys/shop_img/shop_link/shop_rule/shop_provinces/shop_citys/shop_photos/monthly_rent/general_flow/directed_flow/call_minutes/shop_bkge/min_age/max_age` |
| 照片要求 | `shop_photos`：0 无需 / 1 三照 / 2 四照（`otherphoto` 是自定义照片标题） |
| 可发地区 | `shop_provinces` 允许省份 + `shop_citys` 允许城市 → `service_regions`；空=全国 |
| 商品状态 | 列表只返回在售商品，无上下架状态字段、无回调 → `product:sync` 用「本地有、上游列表没有」下架 |
| 查单键 | `queryKey()='channel_order_no'`（`api_sn` 用上游单号，不是 api_xid） |

`uploadPhoto()` 已实现（单张上传），`resendPhotos()` 走 getimg 一次传三张。

**只接我们作为「下游」需要的接口**（getlist / gethao / pushorder / haoteamquery / getimg）。
文档里的 `gthorder`（敢探号提单）是给**其他系统来调我方**用的，我们对接上游用不到，**不要实现**。

「待传照片」状态**只做映射，不自动补传**——需要用户重新上传，由后台手动触发。
选号接口已无 `checkCode`，`selectNumbers()` 统一返回号码字符串数组（不要再包 `{list,total}`）。

### HTTP 层已换 Guzzle

`composer require guzzlehttp/guzzle:^7.9`（七牛 SDK 也依赖它）。

`HttpClient` 底层从手写 cURL 换成 Guzzle，但 **`postJson()` 签名与返回结构不变**，5 个老适配器零改动。新增能力：

```php
HttpClient::postJson($url, $data, $timeout)      // 现有
HttpClient::postMultipart($url, $multipart, $timeout)  // 文件上传
HttpClient::postForm($url, $data, $timeout)      // 表单编码
HttpClient::get($url, $timeout)                  // 下载（返回含 content_type）
```

`HttpFactory::client()` 全局单例：连接复用 + 统一 CA（`.env http.cainfo`）+ `http_errors=false`。

**未改造**：`apizes/*`、`captcha/*`、`pay/*`（支付涉及资金，风险高，留待后续单独一轮）。

### 云存储一律用官方 SDK（v70）

**教训：手写签名不可靠。** 两次踩坑都在签名细节上：

| 踩坑 | 现象 | 根因 |
|---|---|---|
| COS 用 TC3 签名 | 403 AccessDenied | COS 对象操作是 **XML 签名**，TC3 是云 API 的 |
| 手写 XML 签名 | 403 SignatureDoesNotMatch | **漏签 `content-length`**（Guzzle 会自动发这个头） |

现在：

| 驱动 | 实现 |
|---|---|
| `local` | 本地磁盘 |
| `aliyun` OSS | **官方 SDK** `aliyuncs/oss-sdk-php`（直接可用，SSL 正常） |
| `tencent` COS | **混合方案**：官方 `Qcloud\Cos\Signature` 签名 + 项目 Guzzle 发请求 |
| `qiniu` Kodo | 官方 SDK `qiniu/php-sdk` |

**COS 为什么用混合方案**：官方 `Qcloud\Cos\Client` 内部固定 `new HttpClient([...])` 且不暴露 `verify`，
在系统 CA 不完整的环境（macOS 自带 PHP）报 `cURL error 60`；反射替换 `httpClient` 也无效（父类持旧引用）。

混合方案的关键：交给 SDK 签名的 **PSR-7 Request 必须与真实请求逐头一致**
（Host / Content-Type / Content-Length / Content-MD5），否则签的是 A、发的是 B → 签名不匹配。

```php
$psr = new PsrRequest($method, $uri, $headers, $body);
$signed = $signer->signRequest($psr);          // 官方 SDK 签名
$headers['Authorization'] = $signed->getHeaderLine('Authorization');

HttpFactory::client()->request($method, $uri, [    // 项目 Guzzle 发请求（带 CA）
    'headers' => $headers, 'body' => $body,
]);
```

**新增云存储驱动时**：优先用官方 SDK；如果 SDK 的 HTTP 层不可控（SSL/代理/超时），
就抽出它的签名器单独用，传输走 `HttpFactory`。


### 存储凭证安全

- 读取时 `/admin/setting/all` 对 `secret` 字段**脱敏**（前 4 + 掩码 + 后 4）并附 `{key}_set` 标记
- 保存时**传空或传掩码都视为「不修改」**，用库里旧值合并（`mergeStorageSecrets()`）
- 与渠道凭证（`channels.credentials`）同一套语义

### CDN 必须配 CORS

管理端海报合成用 Canvas 绘制产品图，跨域图片会污染画布导致 `toDataURL()` 抛错。

1. 云存储控制台配 `Access-Control-Allow-Origin` = 站点域名
2. `share-poster/index.vue` 的 `new Image()` 已设 `crossOrigin = 'anonymous'`

漏了这一步，切换 CDN 后海报功能会突然坏掉（属于上线才发现的问题）。

### 全站已统一 Guzzle（v69）

**`app/` 下已无任何 `curl_init`**，全部经 `HttpFactory::client()`：

| 模块 | 说明 |
|---|---|
| 6 个渠道适配器 | 各自 `apiPost` 换 Guzzle（JSON / form / 自定义头） |
| `apizes/ApiZesClient` | 签名逻辑不动，只换传输层 |
| `captcha/CaptchaHttp` + `Tencent` | 容灾语义保留（异常返回 `[0, '']`） |
| `pay/EpayClient` / `AlipayClient` / `WxpayClient` | 含微信 V2 双向证书（`cert` + `ssl_key`） |

改支付模块时注意：**返回结构与异常类型必须保持不变**（调用方靠 `{ok, msg, raw}` 判断）。

### 极团「待传照片」的前端提示

`orders.upstream_status_text` 存上游原始状态文字（本地主状态只有 1-5，表达不了「待传照片」）。

- 订单列表：产品信息列出现橙色 `待传照片 · 去补传` 标签，点击直接开「修改材料照片」弹窗（不打开详情抽屉）
- 订单详情：Tab 上方显示 `a-alert` 警告条
- **不自动补传**：需要用户重新上传照片，由运营在「客户信息 → 材料照片 → 修改照片」触发，或把客户上传链接发给用户自助补传

判定函数 `needPhoto(record)`：`upstream_status_text` 含「待传照片」且 `status ∉ [3,4,6]`。

### 材料照片清理（`app/service/PhotoCleanup.php`）

**两步式 + 默认关闭**，业务上必须保守：

| 规则 | 默认 | 说明 |
|---|---|---|
| `enabled` | **false** | 默认关闭，需人工开启才允许定时清理 |
| `retain_days` | 90 | 订单完结后保留天数 |
| `batch_limit` | 500 | 单次上限，防一次扫太久 |
| `keep_failed_push` | true | 推送失败订单的照片不删（可能还要重推） |

**只清理终态订单（status 3/4）的本地照片**，在途订单一律不动。云端文件暂不自动删（避免误删仍在引用的对象）。

删除后把订单 `photos` 里的 `file` 改成 `[cleaned]` 并记 `cleaned_at`，**保留 token/size 供审计**，前端不会出现破图。

每次执行写 `photo_cleanup_logs`（含规则快照、扫描数、删除数、释放字节、失败数、耗时、最多 200 条明细）。

- 后台页面：`风控管理 → 照片清理`（`/manage/risk/photo-clean`）
- 命令行：`php think photo:clean [--dry-run] [--days=30]`
- crontab 建议：`0 3 * * * cd /path && php think photo:clean >> runtime/photo_clean.log 2>&1`

**命令类名必须与文件名一致**（PSR-4）：`app/command/PhotoCleanCommand.php` ↔ `class PhotoCleanCommand`。
写成 `PhotoClean.php` 时 `class_exists` 返回 false，配置里注册了也报「no commands defined in namespace」。


## 十一又五分之一、登录防护与人机验证（v67）

### 三层防爆破（`app/service/LoginGuard.php`）

配置存 `settings.login_protect`，后台「系统设置 → 安全防护」可调，默认值：

| 键 | 默认 | 作用 |
|---|---|---|
| `max_fail` | 5 | 连续失败达此数 → 锁定 |
| `lock_minutes` | 15 | 锁定时长 |
| `captcha_after` | 3 | 第几次失败后要求人机验证 |
| `ip_max_fail` | 20 | 同 IP 15 分钟窗口失败上限（防换账号撞库） |

判定顺序（`Login::login()` 内、验密码之前）：账号锁定检查 → IP 熔断 → 需要人机验证时校验票据。
成功登录清零**账号**计数；IP 计数不清（避免被当成洗白通道）。计数用 file Cache，无 Redis 依赖。

**时序攻击防护**：账号不存在时也跑一次 `password_verify($pwd, DUMMY_HASH)`，让两种失败耗时一致，防止枚举用户名。

### 人机验证适配器（`app/service/captcha/`）

统一接口 `CaptchaInterface`，新增厂商只写适配器 + 在 `Manager::PROVIDERS` 登记，**前后端零改动**：

| code | 说明 |
|---|---|
| `pow` | **默认**。本地 PoW 无感验证，零依赖零成本，用户完全无感 |
| `geetest` | 极验行为验证 v4（HMAC-SHA256 签名，网络异常时容灾放行） |
| `aliyun` | 阿里云验证码 2.0（**手写 RPC 签名，不引官方 SDK**） |
| `tencent` | 腾讯云验证码（TC3-HMAC-SHA256 签名） |
| `gd` | 自建图形码（**仅应急**，可被 OCR/打码平台破解） |

**回退链**：配置的厂商密钥不全 → 自动退 `pow` → 再不行退 `gd`。`clientConfig()` 返回 `fell_back` 供前端提示。

**票据机制**（`Ticket`）：前端先调 `/admin/captcha/verify` 换一次性 token（5 分钟），业务接口只消费 token，避免用户在一次会话里被反复要求求解。

### 阿里云签名要点（易错）

RPC 风格签名，`percentEncode` = `rawurlencode` 后把 `+→%20`、`*→%2A`、`%7E→~`。
`CaptchaVerifyParam` 是含 `{ } "` 的 JSON 串，必须按上述规则编码，否则 `SignatureDoesNotMatch`。
`ResultObject.VerifyResult` 才是结论；`VerifyCode=T002`（QPS 限流）应放行。

### 短信防刷（`VerifyService::sendSms`）

四道闸，全部可配：

| 闸 | 默认 | 说明 |
|---|---|---|
| 同手机号/日 | 5 | `sms_config.daily_limit` |
| 同 IP/日 | 20 | `sms_config.ip_daily_limit`，防换号绕过 |
| 全局/日 | 500 | `sms_config.daily_total_limit`，超限停止发送并记 error 日志 |
| 发送冷却 | 60→120→300 秒 | `cooldownFor($sentCount)`，压慢慢速刷 |

**发送前必须过人机验证**：`/h5/verify/sendSms` 先 `Ticket::consume(captcha_token)`，无 token 返回 428。
配合 PoW 模式，用户感知只是「点获取 → 短信到」，无任何额外输入。

### 前端约定

- `web/admin/src/utils/captcha.ts`：统一 `solveCaptcha(cfg, gdCode?)` → token，内部按 provider 分派（PoW 用 `crypto.subtle`，无该 API 时退化到 `utils/sha256.ts` 纯 JS 实现）
- `web/h5/src/utils/captcha.ts`：C 端**只实现 PoW**，刻意不引三家 SDK（下单页首屏很敏感）；配了其它厂商时后端会回退 pow
- **axios 拦截器必须把 `code`/`data` 挂到 Error 上**（`withMeta`）：否则登录页拿不到「剩余次数」「需要验证」这类结构化信息
- 登录/验证码/发短信接口走**静默错误**（不弹全局 toast），由页面内联展示
- 登录页是单卡片居中（`views/login/index.vue`），`banner.vue` 已删除——不要重新加卖点文案


## 十一又四分之一、ApiZes 调用日志 & 数据概览（v55）

### ApiZes 调用日志（`apizes_logs`）
**每次 ApiZes 调用都写日志（成功/失败都记）**，由 `ApiZesClient::log()` 统一写入：
- 字段：`api`(real_online/real_three/send_sms/express/balance) / `scene`(verify/order_query/setting_test) / `request`(脱敏) / `response`(原文) / `ok` / `http_code` / `cost_ms` / `points` / `error_msg` / `order_id` / `operator`
- **请求参数必须脱敏**：手机号 `138****8888`、身份证 `1101**********0011`、姓名 `张*`、短信码 `***`
- `SettingService::apiZes($scene, $orderId, $operator)` 传场景，便于按来源统计
- 积分按接口定价估算：real_online=5 / real_three=14 / send_sms=4 / express=0.4；**唯一事实来源是 `ApiZesClient::POINTS` / `pointsOf()`**，业务层不要再写死数字
- 查询接口 `GET /admin/log/apizes`，前端在「系统日志 → ApiZes 日志」Tab

### 验证记录（`verify_records`）
- **业务表**：发码/核验事实。存 `code`（明文）、`expire_at`、`used_at`、`result`、`target`、`ip`，用于下单校验、限流、防重放
- 与 `apizes_logs` 分工：验证记录 = 业务结果；ApiZes 日志 = 接口调用审计（HTTP 状态/耗时/请求响应/积分）
- 后台「系统日志 → 验证记录」只展示业务字段；请求/响应/积分通过「查看调用日志」跳到 ApiZes（scene=verify + 当天时间）
- 查询接口 `GET /admin/log/verify`、`GET /admin/log/verifyDetail`
- 清理按 `created_at`（7 天），**过期未核销的也删**（验证码 TTL 仅 5 分钟，不存在重放风险）

### 数据概览（`GET /admin/stats/overview`，v57 重做）
**核心是「时间维度分层统计」**：`periods = { total, year, month, lastMonth }`，四个维度**各自独立统计**（不是累加），
每个维度都包含 `orders/paid/pushed/shipped/active/failed/critical/pay_amount/commission` + 4 个转化率 + 客单价。

- **`periodStats($start, $end)` 私有方法**统一算，传 null 表示不限（总数据），避免四份重复 SQL
- 顶部欢迎条内嵌今日速览（今日订单含昨日环比 / 待处理 / 本月收款）
- 「经营数据」卡片带维度切换（总数据/本年度/本月/上月），指标卡与转化链路**跟着维度变**
  - 本月显示「较上月」环比，本年度显示「较去年」同比，其他维度显示累计说明
- 趋势图支持「近 30 天」/「近 12 个月」切换（12 个月时叠加收款额柱状）
- 订单状态分布 + 上游推送情况
- 渠道表现（本月）/ 产品销量 TOP6（本月）/ 系统规模

**两个必须遵守的口径**
1. **漏斗必须逐级递进**：第 N 级包含前 N-1 级全部条件，否则出现「已激活 2 > 已发货 1」和 200% 转化率
2. **`active` 统计必须加 `ship_status >= 2`**：即「已发货且已激活」才有意义（存在未发货先激活的脏数据）

**不再展示**：支付方式分布、ApiZes 消耗（运营不关心，且与核心经营指标无关）。

### 网站访问统计（v81，2026-11-25）

**定位**：纯页面访问分析，不测流量字节、不依赖 Nginx / Redis、不记录访问明细、不改 `orders` 表。
入口在**数据概览 → 经营数据卡片右上角「访问统计」按钮**，打开 1200px 大抽屉；**不新增菜单、不新增页面路由**。

#### 唯一数据表：`visit_daily_stats`

一天 × 一个维度 = 一行，页面访问和页面跳转都在当天行上累加：

| 字段 | 说明 |
|---|---|
| `stat_date` | 统计日期（Asia/Shanghai） |
| `dimension_type` | `total` / `product` / `shop_user` / `channel` |
| `dimension_id` | total=0；product=产品 ID；shop_user=推广用户 admin_id；channel=销售渠道 ID |
| `home_pv` / `product_pv` / `order_pv` / `pay_pv` / `result_pv` | 5 类页面访问次数 |
| `home_to_product` / `product_to_order` / `order_to_pay` / `order_to_result` / `pay_to_result` | 页面跳转次数 |
| 唯一键 | `(stat_date, dimension_type, dimension_id)` |

- 全站、产品、店铺用户、销售渠道**各自一行**；一次页面访问会同时累加到有上下文的维度（最多 4 行）
- 数据量只和「当天被访问过的产品/店铺/渠道数」有关，不随 PV 线性增长
- 产品维度不含首页访问（`home_pv=0`），产品访问量就是 `product_pv`

#### 前端埋点（`web/h5/src/utils/visit.ts`）

- 只统计 5 类路由：`home` / `detail`(product) / `order` / `pay` / `result`
- 每次路由切换生成一个事件 `{p,f,pid,u,c,t}`；满 30 条或 5 秒批量上报
- `pagehide` / 切后台用 `sendBeacon` 补发，避免关页丢数据
- **方式 1 归因**：支付页/结果页 URL 没有 `?u=` / `?c=` / 产品 ID，前端把最近一次上下文存 `sessionStorage`：
  - `hz_visit_ctx` = `{pid,u,c}`
  - `hz_visit_last` = 上一个页面类型
- 上下文在每次路由变化时更新（包括不统计的 `/guide` `/query` `/photo`），所以支付/结果仍能归到正确产品/店铺/渠道
- 上报接口 `POST /h5/visit/report`（免登录）：单包 ≤30 事件 / 64KB，单 IP 10 分钟最多 1200 次，异常静默

#### 管理端接口

| 接口 | 说明 |
|---|---|
| `GET /admin/visit/overview?start=&end=` | 返回 `scope` + `summary` + 按日 `trend`（缺日补零） |
| `GET /admin/visit/dimensions?type=product\|shop_user\|channel&...` | 维度明细，支持 `keyword` / `page` / `pageSize` / `sort` / `order` |

- 日期范围最多 366 天，未来日期自动截到今天
- `visit.view`：只能看自己店铺（`scope=own`，维度固定 `shop_user` 且只返回自己）
- `visit.view.all`：看全站（高危）；只有它有权限切产品/店铺/渠道三个 Tab
- 没有 `visit.view` 且没有 `visit.view.all` 的用户，按钮不显示、接口 403
- 前端 `usePermission().hasAny(['visit.view','visit.view.all'])` 控制按钮

#### 率的口径（前端计算，后端只返回原始次数）

- 首页→产品率 = `home_to_product / home_pv`
- 产品→下单率 = `product_to_order / product_pv`
- 下单→支付率 = `order_to_pay / order_pv`
- 支付→结果率 = `pay_to_result / pay_pv`
- 下单→结果直达率 = `order_to_result / order_pv`
- 结果页总到达率 = `(order_to_result + pay_to_result) / order_pv`
- 分母为 0 显示 `—`；PV 口径下回退/刷新可能让分子略大于分母，**展示时封顶 100%**，原始次数照实显示
- 所有数字明确叫「访问次数」，**不叫「人数/IP」**

#### 关键文件

- 表：`install/HaoTeamOms.sql` 第 11 段
- 服务：`app/service/VisitStat.php`（校验、维度解析、原子 upsert、查询）
- C 端上报：`app/h5/controller/Visit.php`
- 管理端：`app/admin/controller/Visit.php`
- 前端：`web/h5/src/utils/visit.ts`、`web/admin/src/api/visit.ts`
- 抽屉：`web/admin/src/views/dashboard/workplace/components/visit-stats-drawer.vue`

## 十一半、系统日志体系（v51 落地）

### 两类日志，职责分离

| 表 | 记什么 | 用途 |
|---|---|---|
| `audit_logs` | **人做了什么**（谁/何时/改了哪条数据） | 审计追责、问题回溯 |
| `channel_logs` | **与上游的请求/响应原文** | 排查对接问题 |

前端统一入口：**系统日志**页（`/manage/logs/index`），Tab 分「操作日志」「上游日志」。

### audit_logs 字段
`category`(auth/admin/order/product/channel/pay/risk/setting/system) / `action`(如 order.push) /
`title`(中文标题) / `detail`(JSON，自动脱敏) / `admin_id`+`admin_name` / `target_type`+`target_id` /
`order_no`(便于按单追查) / `ip` / `ua` / `level`(1信息 2警告 3错误)

### 双层埋点
1. **中间件 `AdminAudit`**（挂在 admin 应用，AdminAuth 之后）：自动记录所有 POST/PUT/DELETE，
   跳过读操作（list/detail/export/me/check*/test）和登录（避免重复+避免记密码）
2. **控制器手动埋点**：关键业务动作写语义化标题（`推送订单到上游成功` / `订单退款失败`），
   由 `AuditLog::write($request, 'order.push', ...)` 写入

**新增业务操作时，必须补一条手动埋点**（中间件只记「调了哪个接口」，不知道业务含义）。

敏感字段（password/api_key/private_key/idcard 等）由 `AuditLog::mask()` 递归打码。

### 定时任务 / 无请求上下文
用 `AuditLog::system($action, $title, $detail, $ctx)`，`Write` 传 null 即可。

---

## 十二、验证 / 支付 / ApiZes（v47 落地）

### 下单前置验证（产品级可选）
`products.verify_mode`：`0` 无需 / `1` 短信验证码 / `2` 三要素核验 / `3` 两者都要。

- 发送短信：`POST /h5/verify/sendSms {product_id, mobile}` → 落 `verify_records(type=1)`；同号 60s 防重、每日上限取 `sms_config.daily_limit`
- 三要素：`POST /h5/verify/three {product_id, real_name, id_card, mobile}` → 调 ApiZes，通过返回 `verify_token`（HMAC 签发，30 分钟、绑定手机号 + 身份证前 6 后 4）
- 下单提交带 `sms_code` / `verify_token`，`OrderService::createFromH5` 统一校验，成功后消费验证码（`used_at`）
- **验证码明文只存 `verify_records.code`**，不写订单、不写日志

### 支付（订单表内 6 字段，不建支付表）
`pay_status`：**`0` 待支付 / `1` 已支付 / `2` 已退款 / `3` 支付失败**；免费单直接 `1` + `pay_amount=0` + `pay_method='free'`。

**支付字段只有 5 个（v53 精简）**：`pay_status` / `pay_amount` / `pay_method` / `pay_transaction_id` / `pay_time`
- **不存「商户单号」**：提交支付时 `out_trade_no` 就是我方 `order_no`（三通道一致），单独存一份纯冗余 → `pay_trade_no` 列已删除
- `pay_transaction_id` = **支付平台交易号**（支付宝 `trade_no` / 微信 `transaction_id` / 易支付 `trade_no`），用于对账与退款
- 订单列表/详情显示为「**支付单号**」，可复制；筛选参数 `payTxnId`（模糊）

**模型：支付方式 → 网关 + 通道凭证（v50 定稿）**，详见 `docs/pay/README.md`

只有两处配置，互不重复：
1. `pay_config.gateways = { alipay: ''|'alipay'|'epay', wxpay: ''|'wxpay'|'epay' }` —— 每个入口三选一（关闭/官方/易支付）
2. `pay_config.{alipay|wxpay}.methods` —— **仅官方通道**需要勾选可用能力；`epay` 无此字段
3. 通道 `enabled` 由 gateways **反推**，不再接受前端传值（避免两处开关打架）

运行时（`PayCapabilities::resolve`）：
- 官方通道：取「已勾选能力 ∩ 环境优先级」第一个
  `pc → page→native→wap` / `mobile → wap→h5→native` / `wechat → jsapi→h5→wap` / `app → app→wap`
  → **电脑下单优先电脑网站支付，手机优先手机网站，没勾选回退到剩下的**
- 易支付：固定 `method=web` + `device=pc|mobile|wechat`，**上游按设备返回 pay_type**（jump/qrcode/jsapi/html），前端按 pay_type 渲染，后台零配置

禁止：让运营配置易支付的 `jump/qrcode/jsapi` 能力（上游会自动判），或再引入 routes 之类的第二套绑定。
- 能力勾选存 `pay_config.{channel}.methods = {scene: bool}`，后台 checkbox；`PayCapabilities::CHANNEL_METHODS` 是唯一事实来源
- 支付宝能力：`wap`(手机网站) / `page`(电脑网站) / `native`(当面付扫码) / `jsapi`(当面付条码) / `app`
- 微信能力：`native` / `h5` / `jsapi` / `app`，**支持 V2(MD5+XML) 与 V3(SHA256-RSA2048+JSON)**
- 易支付能力：`jump` / `qrcode` / `jsapi`，**支持 V1(MD5) 与 V2(RSA)**（V2 走 `/api/pay/create`，返回 `pay_type`+`pay_info`）
- C 端按运行环境自动排序能力：`wechat`→jsapi,h5,wap / `mobile`→h5,wap / `pc`→native,page（`GET /h5/pay/methods?env=`）

**签名要点（易错）**
- 易支付 V1/V2、支付宝：待签串都要求 key **ASCII 升序**（`ksort(SORT_STRING|SORT_FLAG_CASE)`）
- 易支付 V2 = SHA256withRSA（商户私钥签、平台公钥验），带 `timestamp`
- 微信 V3 = `method\nurl\ntimestamp\nnonce\nbody\n` 的 SHA256-RSA2048；回调 `resource` 用 APIv3 密钥 **AES-256-GCM** 解密（密文尾部 16 字节是 tag）
- 支付宝验签要额外剔除 `sign_type`，值不做 URL 编码

**回调与流转**
- 端点：`/callback/pay/{epayNotify|alipayNotify|wxpayNotify}`，微信同一端点自动识别 V2 XML / V3 JSON
- 顺序：**验签 → 幂等标记 → 推上游**；金额必须与 `orders.pay_amount` 严格相等（±0.01）
- 应答按通道：易支付/支付宝 `success`；微信 V2 XML `SUCCESS`；微信 V3 `{"code":"SUCCESS"}`
- **支付成功后才推上游**：`PayService::markPaid()` → `OrderService::pushToChannel()`；失败置 `status=5` 交人工重推
- **免费单（`sale_price=0`）等价已支付**：`/h5/order/submit` 落库后立即 `OrderService::autoPushAfterPaid()`

**退款（v48 新增）**
- `POST /admin/order/refund {id, amount?, reason?}`，`amount` 留空 = 全额
- 订单列表「支付信息 → 支付金额」后出现「退款」按钮（仅 `pay_status=1` 且金额 > 0）
- 通道实现：易支付 V2 `/api/pay/refund`、V1 `api.php?act=refund`；支付宝 `alipay.trade.refund`；微信 V3 `/v3/refund/domestic/refunds`、V2 `/secapi/pay/refund`（**需双向证书**）
- 全额退款 → `pay_status=2`；部分退款保持 `1`，都记 `refund` 事件；失败记 `refund_fail`

**品牌配置生效（v48/v49）**
- `GET /admin/setting/brand`（免登录）返回 `site_name` / `site_logo` / `site_url` / `h5_footer`
- 管理端 `useBrandStore`（`store/modules/brand`）供 navbar / footer / **登录页** 使用，**代码里不硬编码品牌名**
- **brand store 必须用原生 `fetch`，不能用 axios**：品牌接口免登录，走 axios 会被响应拦截器当成 401 弹「登录失效」，登录页尤其明显
- 设置页保存「基础信息」后调 `brandStore.setBrand()` 即时同步

**页面骨架（v49）**
- 渠道管理 / 系统设置页的 `a-card` **不带 title**（已有面包屑，card header 纯多余）
- 系统设置用「区块式布局」：每个功能分组一个 `.setting-section`（白底 + 边框 + 圆角 8px），
  内部 `<header class="section-head">` 放标题与说明，**不再用 `a-divider` 分区**
- 设置页内容区 `.pane-wrap` 限宽 1240px，避免右侧大片留白

**产品列表批量操作（v88）**
- 每张产品卡**左上角**有勾选框：**只保留一个方形勾选框 + 白色光晕**（去掉外层白底方块；隐藏 Arco 圆形 hover 的 `::before`/背景即可，**不能 `display:none` 整个 `.arco-checkbox-icon-hover`——勾选图标就在它内部，会被一起隐藏成 0×0 不可见**）；选中卡片高亮描边
- 工具栏右侧（刷新左边）依次：`已选 N`、**全选当页**、**批量操作下拉**（批量上架 / 批量下架 / 批量删除）、刷新；全选 checkbox 支持半选，只作用于当前页
- `load()` 会清空选中，避免翻页/筛选后误操作到不可见产品
- 接口：`POST /admin/product/batchStatus {ids, status}`（`product.write`）、`POST /admin/product/batchDel {ids}`（`product.del`）；单次最多 200 条
- 批量删除逐个校验订单引用，有订单的跳过并在返回 `skipped[{id,title,reason}]`；删除成功的同步 `ImageGc::gcDeletedProduct`
- **分页默认 12 条，只提供 12 / 24 / 48**（对应 1/2/3/4/6 列）；网格列数固定为 **1→2→3→4→6**，断点 760/1100/1500/2100px，**不允许出现 5 列**
- **下单年龄上下限已从「套餐与价格」移到「办理要求」Tab**（顶部「办理年龄」分组，两列布局）
- **上游导入新增「转存图片」开关**：默认开启走 `ImageStore::saveFromUrl`；关闭时封面/详情图/激活图/示例图及富文本内联图全部保留上游 URL，接口参数 `transfer_images`

**产品表单（v53 修正）**
- **基础信息里新增「来源与上游」区块**：`上游渠道`（下拉已启用渠道，可清空表示纯本地）+ `上游产品编码`
  - 选了渠道必须填编码（后端 422 拦截），存 `source_type=2`
  - 清空渠道 → `channel_id=null` + `source_type=1`（纯本地，不推上游）
- **删除「短信验证码」重复开关**：`verify_mode=1/3` 已表达短信验证，产品表不再存 `need_sms_code`
  - 导入时按适配器返回的 `need_sms_code` **自动推导** `verify_mode=1`，原始标记不落库

**产品表单（v50）**
- **佣金（`upstream_commission`）可编辑**：导入时是上游快照，运营可按实际结算调整（后端 `fieldMap` 已加 `dec2`）
- **已移除「详情轮播图」（`detail_images`）**：详情图文（富文本）已包含所有详情图，避免语义重复
- **5 个独立 Tab**：基础信息 / 套餐与价格 / 办理要求 / 激活说明 / 详情图文
- 抽屉底部用 `<template #footer>`（**不要用 `position:absolute` 的 div**，会盖住编辑器）
- 富文本高度：激活/首充 260px、详情图文 420px；正文区内部滚动（`.w-e-text-container` 固定高度 `overflow-y:auto`）

**修改密码（v51）**
- `POST /admin/login/changePassword {old_password, new_password, confirm_password}`
- 校验：原密码正确、两次一致、≥8 位、含字母+数字、不等于原密码
- 入口：navbar 右上角用户菜单 → 修改密码；成功后强制重新登录
- **登录/改密走控制器手动埋点，必须从 `AdminAudit::SKIP_ACTIONS` 排除**，否则一条操作记两遍

**左侧菜单顺序（v51 定稿）**
数据概览 → 产品管理 → 订单管理 → 渠道管理 → 系统日志 → 风控管理 → 系统设置
（由各 `routes/modules/*.ts` 的 `meta.order` 控制：0/1/2/3/4/5/6）

**订单详情抽屉（v52 重构）**
- 宽度 860px，5 个 Tab 分模块：**客户信息 / 产品与上游 / 支付信息 / 履约与物流 / 备注与时间线**
- 抽屉标题栏内嵌订单号 + 状态标签；Tab 上方一条 4 宫格 KPI（推送状态/支付/佣金/推送次数）
- 每个 Tab 用 `a-descriptions bordered` 展示，不再把所有字段堆一页
- 操作按钮（推送/填物流/标记激活/重传照片/取消/拉黑）固定在 Tab 下方，不随内容滚动
- Tab 内容区 `max-height: calc(100vh - 320px)` + 内部滚动
- 详情接口需额外返回 `channelName` / `channelProductCode` / `channelNote` / `rebateText`

**手动查单（推送记录）**
- 订单详情「产品与推送 → 推送记录」操作列：`查单` + `详情`；`查单`仅在 `channelCapabilities.query=true` 时显示
- `POST /admin/order/queryUpstream {id,pushId?}`：按该推送记录查上游，返回本系统/上游字段对比 + 一次性 token（缓存 10 分钟），**不落库**
- `POST /admin/order/confirmUpstream {id,token}`：校验缓存后调用 `applyUpstreamState(..., 'manual')`，写审计 `order.query_update`
- 查单键由 `queryKey()` 决定：多数渠道用系统订单号，极团/云号卡用上游订单号
- **不再有定时对账任务**；`order:reconcile` 命令、crontab、CronHealth 任务均已移除
- `applyUpstreamState` 的幂等判断必须覆盖 `upstream_status_text` / `express_company` / `select_number` / `channel_order_no` / `reject_reason` / `completed_at`，否则只有这些字段变化时会被提前 return 吞掉

**列表状态开关（v54）**
- 渠道管理 / 风控管理：状态列直接用 `a-switch`，点击即启用/停用，无需进编辑弹窗
- 渠道用专用接口 `POST /admin/channel/status {id, status}`（不走 save，避免凭证校验）
- 黑名单复用 `POST /admin/blacklist/toggle {id, status}`
- 开关列标题统一为「启用」「生效」，旁边保留状态标签（拦截中/已解除等）便于快速识别
- 操作列按钮统一为**彩色胶囊**（`.op-btn` + `op-gray` / `op-danger-btn`），与订单/产品页一致

**渠道管理页（v52 重构）**
- 顶部 6 张统计卡：渠道账户 / 已启用 / 已停用 / **凭证待补全** / 关联产品 / 关联订单
- 工具栏：账户名搜索 + 适配器筛选 + 状态筛选（前端过滤，数据量小）
- 表格列：渠道/账户（适配器彩色标签）→ 对接凭证（**已配置/待补全** + 2/2 计数 + 前 2 项摘要 + 「查看全部」）→ 回调地址（可复制）→ 产品/订单数 → **最近调用**（时间 + 出站/回调 + 近 7 天次数）→ 状态 → 操作（彩色胶囊按钮）
- 后端 `list` 额外返回 `adapter_name` / `credentials_ready` / `order_count` / `last_call_at` / `last_call_direction` / `calls_7d` + `stats` 汇总
- 适配器标签颜色在 `ADAPTER_COLORS` 固定映射，**新增适配器必须登记唯一颜色**，否则会落到 gray 与已有渠道撞色（云号卡 gold / 天号城 pinkpurple / 号氪云 red）
- **Collection 没有 `sum()`**：统计要 `toArray()` 后 foreach 累加

**订单列表（v50）**
- 列顺序：订单信息 → 产品信息 → 客户信息 → 生产信息 → **履约状态 → 支付信息** → 备注信息 → 操作
- `.cell-row > :last-child` **禁止 `text-overflow: ellipsis`**（会把支付时间截成 `2026-11-21 22:2...`）；
  只有 `.cell-row.is-note`（内部备注/异常原因）才允许省略

**支付配置（v50 修正）**
- 通道凭证**永远可编辑**，不因「支付方式选关闭」而 disabled 或置灰 —— 运营可以先存凭证、后启用
- 必填校验只在通道被使用时触发（后端 `normalizePayConfig` 里 `if ($row['enabled'])`），未使用通道凭证留空可正常保存

**前端渲染的 `pay_type`**：`redirect` 跳转 / `qrcode` 画二维码 / `jsapi` 调起微信 / `app` 原生 SDK / `paid_sync` 条码已同步成功 / `html` 渲染 HTML
- H5 支付页用 `qrcode` 库自绘 canvas（Vant 4 核心不含 Qrcode 组件）

### ApiZes（后台可视化配置）
「系统设置 → 接口服务」：`apizes_config{enabled, base_url, uid, secret_key, sign_type, timeout}` + `sms_config`。

- 签名：`ksort(SORT_STRING|SORT_FLAG_CASE)` → `json_encode` → `hash_hmac('sha256', ..., secret_key)` → 头 `X-Signature`
- 后台「测试连接」调免费余额接口，不扣积分
- 订单页按钮：生产号码后「查询」→ `/admin/order/checkOnline`；物流单号后「查询」→ `/admin/order/checkExpress`
- 未启用/未配置时统一抛「ApiZes 接口未启用，请在「系统设置」中配置」

### AI 对话接口（OpenAI 兼容，v88）
「系统设置 → 接口服务 → AI 对话接口」：`ai_config{enabled, base_url, api_key, model, format, timeout}`。

- `api_key` 走 `SECRET_PATHS` 脱敏，保存时留空/掩码表示不修改
- `format`：`chat` → `{base_url}/chat/completions`；`responses` → `{base_url}/responses`（OpenAI Responses API，读 `output_text` 或 `output[].content[].text`）
- `base_url` 必须自带版本前缀（如 `https://api.openai.com/v1`），服务端只拼 endpoint
- 服务层 `app/service/AiClient.php`；未配置/上游报错统一 `RuntimeException`，控制器转 422 可读提示
- `POST /admin/ai/generate`：`context=product|shop`、`platform=wechat_chat|wechat_moments|douyin|xiaohongshu|universal`、`include_link`、`link`、`product_id|shop_name`
  - 链接由后端在生成结果末尾统一追加，提示词要求模型不要输出网址
  - 平台风格写死在控制器 `PLATFORMS`，新增平台只加一项
- `POST /admin/ai/test`：发送极短测试消息验证连通性（设置页「测试连接」先保存再测）
- 前端入口：产品管理「推广」/ 店铺推广海报右侧「AI 推广文案」
  - **「生成文案」按钮在 AI 标题行右侧**，不占一整行；平台（微信聊天/朋友圈/抖音/小红书）在下方一行
  - **不再提供「文案带下单链接」开关，默认所有文案都带链接**（后端统一在末尾追加）
  - **「海报操作」固定放在左侧海报预览下方**，右侧空间全部留给 AI 文案；生成结果显示在右侧大 textarea，空状态给虚线占位提示，底部可复制
- 未配置时提示去系统设置；产品推广需 `product.view`，店铺推广允许 `product.view` 或 `sales.view`；设置页「测试连接」需 `setting.view`

## 十一又六分之一、下单风控规则引擎（v72）

### 配置模型：不再硬编码

旧实现只有 4 条写死的规则（`phone_per_day` / `idcard_per_day` / `ip_per_hour` / `ip_per_day`）。
现改为**规则列表**，存在 `settings.order_limit_rules`：

```json
{
  "enabled": true,
  "match": "any",
  "rules": [{
    "id": "r_a1b2c3d4", "name": "同号半小时限购",
    "dimension": "phone", "dimension2": "",
    "window": {"value": 30, "unit": "minute"},
    "threshold": 3,
    "count_status": [1,2,3],
    "count_pay": "all",
    "action": "captcha",
    "enabled": true
  }]
}
```

**旧扁平格式自动迁移**（`RuleEngine::migrateLegacy()`），老数据不用手工改。

### 六个维度 + 组合

`phone` / `idcard` / `ip` / `name` / `address`（省|市|区）/ `product`，
`dimension2` 目前只允许 `product`（其它组合业务上说不通）。

### 时间窗

`value` + `unit`（minute/hour/day/week/month/year），**滑动窗口**不是自然日。
> 旧实现用 `whereTime('today')` 是自然日，存在「23:59 下 3 单、00:01 又能下 3 单」的翻倍漏洞，
> 滑动窗口没有这个缺口。代价是查询要 `created_at >= since` 走范围扫描，依赖维度列索引。

### 计数口径（本次重构的核心）

`count_status` 决定哪些订单算进去，**默认 `[1,2,3]` 只算有效单**。

> 旧实现是 `COUNT(*)` 全量：用户下单失败（产品下架、材料不全）重试 3 次就被锁死，
> 一单都没成功却触发限购。这是最需要修的问题。
> 要连失败/异常/取消都算，勾上即可（4/5/6）。

`count_pay`：`all` / `paid` / `unpaid`。

### 四种动作

| action | risk_hits.action | C 端状态码 | 行为 |
|---|---|---|---|
| `reject` | 1 | 422 | 直接拒绝 |
| `captcha` | 2 | 428 | 要求人机验证（消费 `captcha_token` 票据） |
| `sms` | 3 | 428 | 要求短信验证 |
| `log` | 4 | 200 | **只记录，放行下单** |

**多条命中时取最严格的动作**（reject > sms > captcha > log），不是「第一个命中」——
否则运营把宽松规则排在前面，严格规则就被绕过了（实现时踩过，测试 E 暴露）。

### 服务层结构

```
app/service/risk/
├── RuleEngine.php          加载（含旧格式迁移）/ 判定 / 命中记录
├── Rule.php                单条规则值对象 + 严格校验 + 展示行
├── Dimension.php           6 个维度取值 / Query 条件 / 脱敏
├── Window.php              时间窗换算
└── RiskBlockedException.php 携带 action，控制器据此决定状态码
```

`RiskService::checkOrder()` 返回 `{pass, action, reason, rule, hit_id}`，旧调用方只读 `pass`/`reason` 仍兼容。

### 命中记录表 `risk_hits`

每次命中都落一条（所有动作都记），含**规则名/阈值快照**、脱敏命中值、动作码。
`log` 动作放行后订单落库会回填 `order_id`/`order_no`（`RuleEngine::attachOrder`），
所以能算出「仅记录放行的单实际成了多少」——调阈值的关键依据。

- 页面：`/manage/risk/hits`（风控管理 → 命中记录按钮进入）
- 接口：`GET /admin/risk_hit/list`、`GET /admin/risk_hit/stats`
- 权限点：`risk.hits`
- 生命周期：纳入「系统设置 → 数据清理」（默认 180 天），不提供删除接口

### ⚠️ 三个必读的坑

**1. `catch (\Throwable)` 会吞掉方法名写错的 bug**

`recordHit` 里把 `Dimension::comboLabel()` 写成了 `Rule::comboLabel()`，
被 best-effort 的 `catch (\Throwable) {}` 完全吞掉，表现为「命中记录一条都没有」，
但下单拦截一切正常，极难发现。现在 catch 里都补了 `Log::error`。

**2. `catch` 的类没 `use` 会被父类静默接住**

`RiskBlockedException extends RuntimeException`。控制器忘了 `use` 时，
`catch (RiskBlockedException)` 匹配不上，异常落到下面的 `catch (RuntimeException)`，
表现为「返回 422 而不是 428、`action` 字段丢失」——功能看起来跑了，但动作丢失。

**3. 面包屑传 locale key 时原本点不动**

`<Breadcrumb :items="['menu.risk', 'menu.risk.hits']" />` 里第一个是字符串 locale key，
旧的 `go()` 只认 `{label, path}`，字符串分支返回 `path: undefined` → 渲染成蓝色链接但点击无效。

全项目只有「风控命中」是两级面包屑，其它页面都是单级（只剩一个 current），所以从没暴露。

修复：`fallbackPath()` 按 `meta.locale` 去路由表找一级路由，取其 `redirect` 作为落点
（`/risk` → `/risk/blacklist`）；无权限时回退到该 locale 下第一个有权限的叶子路由。
另外无 path 时改为渲染 `.crumb-plain` 纯文本，不再出现「蓝色但点不动」。

### 前端

「系统设置 → 风控规则」改为**规则列表 + 抽屉编辑**：

- 列表列：规则名 / 维度 / 时间窗 / 阈值 / 计数口径 / 动作 / 启用 / 操作
- 抽屉：9 个字段，计数口径用 6 个状态复选框（默认勾 1/2/3）
- **下拉选项全部来自 `GET /admin/setting/riskMeta`**，前端不硬编码 —— 加维度/动作只改后端常量

### 新增维度要改的四处

1. `Dimension::DIMENSIONS` 登记
2. `Dimension::valueOf()` 取值
3. `Dimension::apply()` 转 Query 条件
4. `Dimension::mask()` 脱敏

`Rule::assert()` 与前端下拉会自动跟随，无需改动。

## 十一又七分之零、关于系统（v74）

系统设置第 9 个 Tab，展示版本、服务器资源、环境版本、定时任务健康、数据表、渠道。

### 版本号维护

`config/app.php` 里手工维护：

```php
'app_version' => '1.0.0',
'app_release' => '2026-11-23',
```

**刻意不读 git**：宝塔部署多为上传压缩包、没有 `.git` 目录，届时会显示不出来。

### 页面形态：仪表盘（v75 重做）

早期版本是「六个 section 逐个罗列」，观感像后台配置页而非系统概览，已整体重做为仪表盘：

```
深蓝渐变版本横幅（产品名 + 版本 + 发布/安装时间 + 运行时/时区/存储驱动）
─────────
[内存仪表环] [磁盘仪表环] [负载与进程条]
─────────
[数据表占用环形图 + 图例]  [环境版本卡片 + 扩展标签]
─────────
[定时任务卡片（左色条标示健康）]
─────────
[服务器详情 2 列网格]
```

图表都基于 `echarts`（`<Chart>` 全局组件）：

| 图 | 类型 | 说明 |
|---|---|---|
| 内存 / 磁盘 | `gauge` 闭合圆环（`startAngle: 90, endAngle: -270`） | 用 gauge 而非 pie：使用率是「当前值/满量程」的单值语义 |
| 数据表占用 | `pie` 环形（`['52%','78%']`）+ 图例 | TOP 6 + 「其他表」聚合，避免长尾切碎 |

**⚠️ 用 gauge 必须在 `components/index.ts` 里注册 `GaugeChart`**，
否则 `use([...])` 里没有它，图表静默不渲染（canvas 数量对不上，无报错）。

颜色阈值：`<70%` 绿 / `70-89%` 橙 / `≥90%` 红。

### 敏感信息：不再打码

v74 初版对数据库名 / 路径 / 内核 / 主机名做 `••••••` 掩码 + 手动展开，
v75 去掉了：本页已由 `system.info`（高危权限，默认只给超管）把关，
再打码会让排查问题时反复点展开，得不偿失。`reveal` 参数与对应审计日志已一并移除。

### 渠道适配器区块已删除

原「渠道适配器」展示 code/账户数/启用数，属于渠道管理页已覆盖的信息，本页不再重复。

### ⚠️ macOS / Linux 双兼容

开发机是 macOS，没有 `/proc`：

| 项 | Linux | macOS |
|---|---|---|
| 内存 | `/proc/meminfo`（MemTotal - MemAvailable） | `vm_stat`（wired + active + compressed） |
| CPU 核数 | `/proc/cpuinfo` 数 processor 行 | `sysctl -n hw.ncpu` |
| 运行时长 | `/proc/uptime` | `sysctl -n kern.boottime` |

取不到一律返回 `null`，前端显示「不可用」——**不显示 0**，避免误导。

> 容器 / OpenVZ 老版本里 `/proc/meminfo` 可能是宿主机数据，数值偏大。这里不做纠正（无法可靠判断）。

### ⚠️ 定时任务健康检测（这个最实用）

部署时最容易漏配 crontab，导致清理、通知、商品同步不跑，**而且不会有任何报错**。

检测方式：有可靠数据库副作用的查表，没有的读 `runtime/cron/{task}.txt` 心跳（`CronHeartbeat`）：

| 命令 | 检测来源 |
|---|---|
| `product:offline` | `runtime/cron/product:offline.txt` 心跳 |
| `product:sync` | `runtime/cron/product:sync.txt` 心跳 |
| `data:clean` | `cleanup_logs` |
| `notify:dispatch` | `notification_deliveries`（status=1 的 sent_at） |
| `notify:report` | `notifications`（event=report.daily） |

- 「关于系统 → 定时任务」必须展示全部 **5 个**任务，与部署文档 crontab 一致；每张卡片显示命令、用途说明、cron 周期，并提供「复制命令」按钮，复制完整可粘贴脚本：`cd '<站点根目录>' && php think ... >> runtime/xxx.log 2>&1`
- 服务端 `CronHealth::check()` 返回 `copyCommand`（含真实 `root_path()`），前端只负责复制，避免用户手写路径
- 心跳路径用 `root_path().'runtime/cron/'`，**不能 `runtime_path()`**：多应用下 admin/h5 可能指向不同子目录，导致后台读不到 CLI 写的心跳
- `--dry-run` 不写心跳（避免手动预览被当成正式执行）

判定：超过 `建议间隔 × 容差倍数` 未执行 → `stale` 告警；无记录 → `unknown`（不误报为异常）。

> 订单状态同步已改为「订单详情 → 推送记录 → 查单」手动比对更新，不再有定时查单任务。

### ⚠️ TP8 的 max() / min() 对 datetime 返回年份

```php
Db::name('x')->max('created_at')   // 返回 "2026"，不是完整时间戳
Db::name('x')->min('created_at')   // 同上
```

这会让「距今多久」算错、健康判定全部失效（初版就踩了，`installedAt` 显示成 `2026`）。

**改用 `order('created_at','desc')->value('created_at')`**。

### 数据表清单要能自动兜底

`AppInfo::DISPLAY_TABLES` 是手工维护的表→中文名映射。漏一张就会出现
「数据表 17 张」与实际 19 张对不上（初版漏了 `settings` 和 `admin_permissions`）。

现在加了兜底：`information_schema` 查到但 `DISPLAY_TABLES` 没登记的表，
会自动以表名本身作为 label 列出来，保证数量永远对得上。

### 性能

`information_schema` 一次查出全部表行数与占用（`TABLE_ROWS` 是 InnoDB 估算值，±5% 误差）；
核心表（orders/products/admins/channels）额外跑 `count()` 拿精确值并标注。

页面**延迟加载**：切到该 Tab 才请求，不进首屏。

## 十一又七分之一、消息通知（v73）

### 事件目录只有 6 个（刻意从简）

| 分组 | 事件 | 默认 | 说明 |
|---|---|---|---|
| 订单 | `order.shipped` 已发货 | 开 | 首次发货（`completed_at` 为空时才算首次） |
| | `order.activated` 已激活 | 开 | 佣金可结算的关键节点 |
| | `order.problem` 订单异常 | 开 | 推送失败 / 订单失败 / 订单异常 |
| 产品 | `product.offline` 被上游下架 | 开 | 只在「在售 → 下架」时通知 |
| 渠道 | `system.channel_down` 渠道推送故障 | 开 | 连续 3 次基础设施失败 |
| 报表 | `report.daily` 经营日报 | 关 | `notify:report` 生成 |

**「新订单」不在通知中心**：走后台右下角独立卡片（见下节），不参与订阅配置、不进铃铛未读数。

**砍掉的事件与理由**（避免以后想加回来）：
- 新订单 → 改为右下角独立卡片，所有人可见（按数据范围隔离）
- 支付成功 → 与新订单重复
- 推送成功 → 流程中间步骤，成功是常态
- 已完成 → 恒等于「已发货且已激活」，由激活触发，再发一条是重复
- 退款 → 只能后台人工操作，操作人自己知道
- 风控拦截 → 已有独立命中记录页与统计
- 回调账户不匹配 → 归入渠道健康告警
- 产品上架 → 运营自己操作的结果，只有下架是意外信号
- 渠道恢复 → 恢复是预期结果，不用推

### 三层配置

```
全局通道（超管）         settings.notify_config.channels
   ↓                    Webhook 目标（shared 标记决定普通用户能否用）+ 邮件 SMTP
全局默认订阅（超管）     settings.notify_config.defaults
   ↓                    新用户继承这套
个人订阅（用户自助）     admins.notify_config + admins.notify_email
                        use_default=true 时完全继承全局；否则按事件覆盖
```

`Subscription::forUser()` 做合并，并**过滤掉该用户无权使用的通道**（`shared=false` 的只给超管）。

### 邮件收件人是「每个人自己的」

**SMTP 配置只定义「怎么发」，不定义「发给谁」**：

| 配置 | 存哪里 | 内容 |
|---|---|---|
| 发件服务器 | `settings.notify_config.channels.mail` | host / port / secure / username / password / from_name / timeout |
| 收件人 | `admins.notify_email`（每人一列） | 该用户自己的邮箱 |

为什么这么分：邮件通道如果配一个全局收件人，那「用户订阅邮件」就没有意义了——所有人都会收到同一封。
现在每个用户在「通知设置」里填自己的邮箱，`RecipientResolver::targetsOf()` 按人解析：

```php
$mail = trim((string) ($admin['notify_email'] ?? ''));
if ($mail === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
    continue;   // 没填邮箱就跳过邮件通道
}
$out[] = ['channel'=>'mail', 'target_id'=>'mail_'.$admin['id'], 'admin_id'=>$admin['id'], 'to'=>[$mail]];
```

**测试邮件发给当前登录人自己的邮箱**（`Notify::test`），不再用全局收件人。

### 新订单右下角卡片（不走通知中心）

`GET /admin/order/newAlerts?afterId=` 每 15 秒轮询一次：

- `afterId=0` 只返回当前可见的最大订单 ID 作为基线，**不补弹历史订单**
- 之后只返回该用户有权限看到的新订单（`DataScope` 与订单列表一致：超管/`order.view.all` 看全部，否则只看 `promo_user_id=自己`）
- 只提醒最近 10 分钟内的订单；最多同时展示 5 张卡片
- 前端组件 `components/new-order-alert/index.vue` 挂在 `default-layout`，只对有 `order.view` 权限的人加载
- 卡片刻意不读通知订阅：每个人都会收到自己范围内的新订单，不需要用户自己开启
- 标题直接显示「新订单提醒：订单号」；主体左侧 84px 主图 + 右侧三行**无字段标签**：产品标题（最多 2 行）/ `姓名 · 手机号` / 推送状态（彩字），卡片宽 340px，避免四行带标签把卡片撑宽；按钮「查看订单」「关闭全部」靠右
- 「查看订单」跳 `/orders/list?orderNo=xxx`；「关闭全部」清空所有卡片
- `newAlerts` 额外返回 `push_status` / `push_count` / `pushText`（已推送 ×N / 推送失败 / 未推送）
- **新订单提示音**：Web Audio 合成双音，不依赖音频文件；默认开启，卡片标题栏喇叭图标可开关（`localStorage.new-order-sound=1/0`）
- 浏览器自动播放限制：首次进入后台后需有一次点击/按键解锁 AudioContext；之后新订单到达即响，无需再操作
- 通知中心已移除 `order.created`，`Event::defaults()` 不再默认把任何事件投到站内信

### ⚠️ 空 channels 是有意义的状态

```json
"order.shipped": {"enabled": true, "channels": []}
```

意思是「事件启用，但没选任何通道 → 不发」。

**早期实现写成 `$channels !== [] ? $channels : ['site']`**，导致「取消勾选所有通道」
存不住，刷新又弹回站内信（实际踩到的 bug）。正确写法：只有配置里完全没有该事件时
才用 `Event::defaults()` 兜底。

修改订阅表这类「空值有意义」的配置时，务必区分：
- `array_key_exists` —— 配置存在（哪怕是空数组）
- `?? 默认值` —— 配置缺失才兜底

### ⚠️ 数据隔离（最关键的一段）

`RecipientResolver::resolve()` 是防越权的唯一关卡：

```php
// 订单类事件：没有 order.view.all 且不是自己推广的 → 跳过
if ($isOrderEvent && !$isSuper) {
    if (!Rbac::can($adminId, 'order.view.all') && (int) $ownerId !== $adminId) {
        continue;   // ← 漏了这行，推广员 A 就会收到 B 的订单通知
    }
}
// 系统类事件：只给有 notify.admin 的人
if ($isSystemEvent && !$isSuper && !Rbac::can($adminId, 'notify.admin')) {
    continue;
}
```

**验收方法**：用只有 `order.view` 的账号，让另一个推广员产生订单，确认收不到。
`Rbac` 有内存缓存，改权限后要在新进程里验证（同进程内改不生效，踩过）。

### 不阻塞主流程

回调接口对超时敏感，webhook 慢会拖垮上游回调 → 上游重试 → 状态混乱。

```php
// Dispatch::dispatchAsync()
register_shutdown_function(function () {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    self::runOne($notificationId);   // 响应已发出后才执行
});
```

`notify:dispatch` 每分钟兜底：补发 `dispatch=0` 且超 2 分钟未发的（异步没跑成功的情况）。

### 重试与限速

指数退避 `60 / 300 / 1800 / 7200` 秒，5 次后放弃（`Dispatch::BACKOFF`）。
同通道串行间隔 `3 秒`（企业微信/钉钉限流 20 条/分钟）。

**成功判定不能只看 HTTP 200**：
```php
wecom/dingtalk → {"errcode":0}
feishu         → {"code":0}
```
非 0 都算失败（常见是 key 失效、被限流、关键词不匹配）。

### 渠道健康：区分「业务失败」和「渠道故障」

`ChannelHealth::isInfraFailure()`：

| 判定为故障 | 判定为业务失败 |
|---|---|
| 无 HTTP 状态码（连不上） | `该地区暂不可办理` |
| HTTP 5xx | `身份证已办理过` |
| HTTP 401 / 403（凭证失效） | `未找到商品 xxx` |
| `cURL error` / `Could not resolve host` / `响应非 JSON` | 照片不合格 |

用**连续失败次数**（阈值 3）而不是「时间窗内失败数」——后者在上游变慢时会误报。

状态存 `settings.notify_channel_health`（当前状态，不是历史；历史在 `channel_logs`）。

### 两张表

| 表 | 说明 |
|---|---|
| `notifications` | 事件实例，一条事件一行（不分收件人）。`owner_id` 存订单归属人，用于隔离 |
| `notification_deliveries` | 投递明细，一行 = 一个目标。`admin_id` 站内信为收件人，共享通道为 NULL |

**去重**：同 `notification_id` + 同 `target_id` 只建一行，所以 3 个人都订阅「运营群」时只推一次。

### 页面落点

| 位置 | 内容 |
|---|---|
| 系统设置 → 消息通知（第 7 个 Tab） | Webhook 目标 / 邮件 SMTP / 全局默认订阅 |
| navbar 铃铛 | 未读数角标（30 秒轮询）+ 最近 10 条 + 「通知设置」抽屉 |
| 系统日志 → 通知日志（第 4 个 Tab） | 列表 / 详情 / 重发。**不新增一级菜单** |

站内信走 `notification_deliveries`（`channel='site'`，`admin_id` 为收件人），不需要单独表。

### 权限点

```
notify.view   查看通知日志
notify.admin  配置全局通道与默认订阅（高危）
```

个人配置（`/admin/notify/my`、`saveMy`）只需登录，无额外权限点——用户只能改自己的。

### 命令与 crontab

```bash
* * * * * cd /path && php think notify:dispatch >> runtime/notify.log 2>&1
0 9 * * * cd /path && php think notify:report --type=daily >> runtime/notify.log 2>&1
```

### 坑

**1. `catch (\Throwable)` 吞掉方法名写错**（同风控模块）：
`recordHit` 里 `Dimension::comboLabel()` 写成 `Rule::comboLabel()`，被 best-effort 捕获后
表现为「一条记录都没有但功能正常」。所有 best-effort catch 都补了 `Log::error`。

**2. 模板变量名大小写不一致**：
`ChannelHealth::statusOf()` 返回 `lastError`（驼峰），模板占位是 `{last_error}`（下划线），
初版直接传过去导致「最近错误」显示 `-`。`NotifyService::channelDown()` 里做了显式映射。

**3. Webhook URL 掩码里的 `*` 被 URL 编码**：
`http_build_query` 把 `*` 编成 `%2A`，掩码显示成乱码。改成手动拼接 + `str_replace('%2A','*')`。

**4. 控制器里有 private 方法叫 `stats()` 会与路由动作冲突**：
`Notify` 和 `RiskHit` 都踩过，私有方法改名 `buildStats()`。

### C 端页面（v82 重构：移动端优先，统一信息层级与视觉）
**路由（history，base `/site/`，直接访问 `/site/order/3` 而非 `/#/order/3`）**
`/` 店铺首页 → `/product/:id` 详情 → `/order/:id` 下单 → `/pay/:orderNo` 支付 → `/result/:orderNo` 结果；`/query` 订单查询、`/photo/:token` 客户补照片。**办理须知不再单独页面**，改为 `NoticePopup` 弹窗展示后台 `h5_notice`；旧 `/guide` 链接重定向首页。
**路由、业务流程、核心入口、提交结果保持不变**，重构只改页面结构、样式和交互呈现。

**全局设计令牌（`web/h5/src/style.css`，新页面必须先看这里）**
- 主色 `--brand:#e8542a`，正文 `--ink:#1b2436` / `--text:#3b4354`，品牌深蓝 `--navy:#1d2b4a`
- 页面底 `--bg:#f5f6f8`，卡片 `--surface:#fff`，圆角 `--radius:14px`，左右留白 `--gutter:14px`
- 统一类：`.h5-page` / `.h5-card` / `.h5-card-head` / `.h5-card-title` / `.h5-hero` / `.h5-bottom-bar` / `.h5-chip` / `.h5-note`
- 导航栏统一白底、深色标题；Vant 主题变量在 `:root` 覆盖，页面不再各自改 Vant 红
- **移动端输入框字号 16px**（避免 iOS 聚焦自动放大）；所有固定底栏必须带 `env(safe-area-inset-bottom)`
- **超宽屏限宽 `--app-max-width: 560px`**：`#app` 居中 + 两侧浅灰底；固定栏（`.van-nav-bar--fixed` / `.h5-bottom-bar` / `.pd-bottom` / `.bottom-bar` / `.bar`）与底部弹层 `.van-popup--bottom` 必须同宽居中，否则 PC 打开会把卡片拉成整屏
  - 底部弹层居中要**同时设 `left:0; right:0; width:560px; margin:auto`**：只加 `max-width` 时 Vant 的 `width:100%` 会把 `right` 撑成剩余空间，`margin:auto` 失效、弹层贴左边

**店铺首页 `ProductList.vue`**
- 品牌头用**企业蓝渐变**（`#2456c7 → #2f74f0 → #5b9bff`，白字），比深 navy 更亮、更专业；logo/店铺名/单行省略标语/在售数 + 4 项信任条 → 四宫格服务入口 → 公告
- **吸顶筛选区收敛为两行**：
  1. 搜索输入（可直接回车/点放大镜）+ 地区胶囊 + 筛选按钮（带激活数量）
  2. **左侧运营商胶囊**（全部 / 移动 / 联通 / 电信 / 广电），**右侧类型切换按钮**：默认「全部」，点一下按 `全部 → 号卡 → 宽带` 循环；不再使用整行三段式 Tabs
- 运营商与类型现在同一行显示，互不清空；运营商不再出现在激活筛选标签里（避免与行内胶囊重复）
- 运营商、**月租范围、流量范围、适用年龄、照片需求、是否选号、是否付费、排序**收进底部「筛选与排序」面板；应用后显示可单独移除的激活标签
  - 照片需求四组合：`single` 单照（三照关+自定义开）/ `three` 三照（三照开+自定义关）/ `four` 四照（都开）/ `none` 无需照片（都关），后端 `photoRequirement`
  - 是否选号：`1` 可选号 / `0` 随机分配（后端 `selectNumber`）
  - 是否付费：`free` 免费申领 / `paid` 需要付费（后端 `payType`，`sale_price=0` 为免费）
  - 月租范围 `monthlyMin/monthlyMax`（元，匹配 `monthly_fee`）；流量范围 `dataMin/dataMax`（GB，`1000M` 自动 /1024）；适用年龄 `age`（落在 `age_min~age_max` 内，空边界按不限）
  - **不再提供「免核验 / 免三照 / 可选号」这种混合 feature 选项**
  - 老的卡业产品若 `monthly_fee/data_general/data_directional/voice_minutes` 为空，已按 `subtitle` 正则回填，否则范围筛选会漏掉
- 商品卡固定结构：**`96×96` 1:1 媒体块**（有图用图，无图用流量数字块，**媒体块上不显示运营商、不显示免三照角标**，也不重复显示月租）→ 右侧标题/副标题/**卖点标签（全部展示，自动换行，位于描述下方）** → 全宽规格条（**空字段不渲染**）→ 底栏：`月租 + 限制年龄` + 分享 + 办理按钮
- 卡片标签**只放 `selling_points`**，不混入核验/选号/归属地等条件；标签必须是**紧凑的柔和底色 + 彩色文字**（蓝/绿/橙/红四色，`tagTone()` 按语义取色，无圆点、无边框、无阴影），字号 10px、高度约 18px，参考同业商品标签；不要做成大号橙色胶囊
- 年龄范围放在月租旁边（`¥99/月 | 18-70周岁`），不再单独占标题下的一行
- 规格条：通用流量/定向流量/通话、宽带速率/合约/安装，**值为空就不显示该列**，不再用 `—` / `无` 占位
- 办理按钮按资费切换：免费单 `免费办理`；付费单直接显示金额，如 `¥19.9办理`；不再显示「免费申领 / 售价」小标签
- 卡片顶部 96px 对齐；卖点多少会自然换行并让卡片增高，不截断卖点
- 每张产品卡都有分享按钮（`p-share`），点击打开该产品的分享海报；不再只是复制链接
- 筛选变化必须用请求令牌（`reqId`）丢弃过期响应；首屏加载显示加载态，空结果显示清空筛选

**分享海报（店铺 + 产品）**
- 店铺「分享店铺」不再只弹链接，改为打开 `SharePoster` Canvas 海报：店铺底图 + 二维码 + 保存/复制
- **C 端海报不提供销售渠道选择**：直接沿用当前页面链接的 `?u=` / `?c=`（`linkWithPromo`），C 端用户不需要理解渠道概念
- 产品卡分享打开产品海报：产品底图 + 封面图 + 二维码；产品无封面时自动回落店铺海报底图，避免出现大片空白
- 产品封面可能是上游外链且无 CORS，Canvas 会画不出来：
  - 产品海报的 `product-img` 统一走同源接口 `GET /h5/share/productImage?id=`
  - 后端只按产品 ID 读取已入库 `cover_img`（本地文件直读 / 外链服务端拉取），不接受任意 URL，避免 SSRF
- `SharePoster` 的「调整位置」按钮仅在 `allow-adjust=true`（后台）显示；C 端只保留保存/复制

**详情页 `ProductDetail.vue`（v86 定稿）**
- 顶部导航：返回 + 标题 + **右侧客服图标**（打开联系客服弹层，二维码/联系方式）；**分享入口移到概要卡内**
- **概要卡底部是「订单查询 + 分享好友」两个等宽按钮**（分享打开 `ProductShareSheet`，沿用当前链接 `?u=` / `?c=`），在线客服不再放在摘要卡里
- **主图不再全出血**：与卡片同宽（左右 `14px` 留白）+ 圆角 `14px`，有封面 `width:100%; height:auto`（不裁切），无封面用运营商色 + 大流量/速率占位；角标只保留宽带的「宽带」
- 主图下方是白色概要卡：**标题 / 描述 / 全部彩色卖点 → 四格规格条 → 订单查询 + 分享好友**
- **月租不再单独大字展示**，与流量合并为四格规格条：`月租 / 通用流量 / 定向流量 / 通话时长`；月租值用品牌红
- 规格条**固定四项，空值兜底为 0**（通用/定向 → `0G`，通话 → `0分钟`，月租 → `¥0`）；宽带为 `月租 / 宽带速率 / 安装方式`
- 主图角标只保留宽带产品的「宽带」，**不再显示归属地角标**（归属在「商品资料」）
- **不要放「官方授权」宽幅图片**：该图比例约 6.5:1、白底，放进 315px 的概要卡会缩成细条并与卡片留白打架（实测观感差，已移除）；信任感交给卖点标签，如确需展示建议放首页整宽区域
- **客服与查单拆开**：客服在导航右上角，查单在概要卡内与分享并排；底部固定栏只留办理按钮
- **办理条件整个模块删除**（年龄已在概要、材料/验证/选号在下单页），避免同一信息反复出现
- **重要说明模块已删除**：`settlement_note` 不在详情页展示（结算规则属运营信息），不要再加回浅橙提示条
- **商品详情 / 商品资料合并为一张卡**：
  - 有 `detail_content` → 顶部胶囊分段切换（`商品详情` / `商品资料`），默认商品详情
  - 无 `detail_content` → 不显示切换条，标题直接为「商品资料」
- **商品资料固定 8 行**（左标签 + 右内容，行间细分隔线）：
  | 行 | 字段 | 兜底 |
  |---|---|---|
  | 产品名称 | `title` | — |
  | 办理年龄 | `age_min/age_max` | 不限 |
  | 配送方式 | `delivery_method` | — |
  | 合约期限 | `contract_period` | — |
  | 号码归属 | `location_desc` | — |
  | 首充要求 | `first_charge_desc`（富文本） | — |
  | 开卡说明 | `activation_desc`（文本） | — |
  | 禁发区域 | `forbidden_regions` | 全国可发 |
- `forbidden_regions` 是上游文字快照（`forbiddenArea`）：省份黑名单原样展示；以「仅发」开头的白名单文案追加「（其余地区不发）」
- `detail_content` 富文本图片 `max-width:100%`；**分段状态用 `activeDetailTab`（`detail` / `info`），模板引用 `hasDetail / infoRows`，漏定义会整页白屏**
- **页脚免责声明已删除**（「下单即代表已阅读…」不再显示）；《办理须知》入口保留在首页快捷入口与下单页协议处
- 办理流程放最后且**一行四步**（只显示序号 + 标题，不展示说明段落）
- `ageText` 由 `age_min/age_max` 计算；**不要再引用未定义的模板变量**（历史版本条件值为空）
- 底部固定栏**只有一个全宽 CTA**：`sale_price=0` → `免费办理`；付费 → `¥19.9办理`（金额去尾零）

**下单页 `OrderCreate.vue`（一次滚动到底，不用分步 wizard）**
- 顶部产品回执卡：**只分左右两部分**——左侧 56×56 主图（≤340px 为 52px，点击 `showImagePreview` 放大，右下放大角标；无封面回落运营商色块），右侧标题 + **四枚小胶囊** `¥19/月（红底红字）/ 100G通用 / 0G定向 / 200分钟通话；卡片 padding 8px 12px、margin-top 10px，避免上下留白过多**
- 胶囊是品牌浅底 + 10px 文字，不再用「四列数值+标签」的表格样式；≤340px 自动变 **2×2 网格**，避免 3+1 落单
- 回执卡**不再显示副标题、合约、价格**；四枚胶囊任意为空显示 `¥0` / `0G` / `0分钟`，不显示 `—`
- **导航栏右上角有客服图标**（`service-o`，34px 触控区），点击打开「联系客服」弹层：客服二维码（`site_service_qr`）+ 联系方式（`site_contact`）；配置取 `fetchSiteConfig`，与详情页同一套字段
- 分区：实名信息（**短信/三要素验证合并进同卡片**）→ 收货信息 → 在线选号 → 办理材料 → 费用确认 + 授权勾选
- 费用区不再重复月租；只保留「本次支付/商品金额、首充要求、合约期」
- **底部只有一个全宽提交按钮**（`block`，高度 46px），不显示「免费办理 / 月租」左侧信息；页面底部也不再显示「提交后 1 个工作日内审核」提示
- 实名卡片的加密提示：`van-icon` 与首行文字垂直居中（icon 12px 对 16px 行高，补 `margin-top:2px` + `line-height:1`），否则图标会偏高
- **协议勾选框必须 `flex: 0 0 auto`**：`.agree` 是 flex 行，Vant `.van-checkbox` 默认可收缩且 `overflow:hidden`，实测被压到 9.75px（只剩半个圆），务必锁死宽度 15px
- **底部勾选是《个人信息使用授权书》**（不是办理须知）：短文案 + 点击链接打开底部授权书弹层
  - 弹层四段：个人信息收集范围 / 信息共享及使用目的 / 用户权益保护确认 / 授权撤回与权利保障
  - 末尾「我同意」固定在弹层底部（不随正文滚动消失），点击后自动勾选协议并关闭
- 可发地区提示只保留一次：卡片右上角 `全国可发` 或橙色限制提示，不再同时出现绿色“全国可发”备注
- 所有校验仍集中在 `validate()` 返回字符串，提交前统一提示（未勾选提示「请先阅读并同意《个人信息使用授权书》」）

**统一页面**
- 补照片使用深蓝头图 + 白卡片；订单查询为浅色头（页面底色 + 橙色标题条）；支付/结果用各自语义色
- **支付页金额区不再用深蓝通栏**：改为浅暖渐变白卡（`#fff8f2 → #fff`）+ 圆角边框，金额用品牌红、订单号浅灰胶囊，与下方支付方式卡一致
- **C 端公告不再做首页顶部 notice-bar**：`h5_notice` 只在「办理须知」`NoticePopup`（首页快捷入口）里展示，纯文本按换行渲染；下单页的授权弹层是独立的《个人信息使用授权书》，不复用 `h5_notice`
- 提交结果页：订单号、接下来的三步、订单信息，**新增「联系客服」卡片**（`site_service_qr` 二维码可点击放大 + `site_contact`；未配置二维码时显示客服图标占位）
- 订单号复制统一用**文字「复制」小按钮**（结果页胶囊内 / 订单卡片 / 进度弹层），不要再使用 `records` 这类容易被看成“页码”的图标
- 订单查询：手机号查询 → 订单卡片（主图 / 标题 / 月租·流量·通话摘要 / 状态标签 / 可复制订单号 / 下单时间 / 物流 / 查看进度）；右上角与底部都提供联系客服
- **待支付订单可继续支付**：`pay_status=0 && pay_amount>0` 时标签显示「待付款」，底部提示 `待支付 ¥xx · 剩余 mm:ss`（按下单时间 + 15 分钟倒计时，每秒刷新），并显示「立即支付」跳 `/pay/:orderNo`；超过 15 分钟显示「支付超时」并隐藏支付按钮
- 查询页头部**不再用深蓝渐变**：`q-head` 用页面底色 + 标题左侧橙色竖条 + 灰色副标题；搜索卡白底常规阴影（去掉负 margin 压头）
- 未查询状态不展示三步说明，改为「快捷服务」卡：**全国移动电话卡一证通查**（`https://getsimnum.caict.ac.cn/m/#/`）+ **四家运营商官方查单页**（电信 `pms.189.cn/cljy-ui/xshkzzfw/...`、联通 `m.10010.com/myorder/`、移动 `dev.coc.10086.cn/coc/web/coc2020/cardqueryorder/`、广电 `10099.com.cn/login.html`，均 `target=_blank`）
- **order_events 绝不能透给 C 端**：里面含「推送上游成功（第 N 次，上游单号 …）」、内部备注、后台编辑记录。`GET /h5/order/progress` 已不再返回 events，进度只能由订单字段推导四步：提交申请 → 运营商审核 → 发货配送 → 激活使用
- 进度弹层不显示「推送运营商 / 上游单号」，异常统一提示「订单未通过或处理异常，请联系店铺客服」；弹层底部提供联系客服
- 补照片页只有上传/替换了新照片才允许提交；已齐全时按钮显示「请先上传或替换照片」
- `MyUploader` 两种形态：上传前「示例图 + 标题/要求 + 上传按钮」的浅色描边卡片（按钮小号描边、右下对齐，不再用大号橙色实心胶囊）；上传后**整块替换为 190px 高预览卡**（`已上传` 标签 + 重新上传/删除）。示例图和已上传图都点击放大；按钮文案默认只写「上传」，材料名在标题里
- 材料布局响应式：<520px 单列行卡片；**≥520px 两列卡片**（示例图在上 150px、说明与上传在下），已上传卡片跨两列，避免宽屏行内大片空白

**v86 验收基线（改 H5 后至少重跑）**
1. 390 / 320 宽度下首页、详情、下单、支付、结果、查询、补照片**无横向滚动**；1280 桌面下 `#app` 固定 560px 居中，固定栏、底部弹层与内容同宽
2. 首页搜索、地区、类型、运营商/月租范围/流量范围/年龄/照片需求四组合/是否选号/是否付费/排序筛选均可用；运营商与类型在同一条筛选行（类型按钮循环 全部→号卡→宽带），筛选标签可单独移除或清空
3. 首页 → 详情 → 下单跳转正常，`?u=` / `?c=` 参数全程透传
4. 下单页回执卡只分左右两块：左 56×56 主图（≤340px 为 52px，点击可全屏预览），右侧标题 + 四枚胶囊标签（月租红 / 通用 / 定向 / 通话），空值为 `¥0` / `0G` / `0分钟`；≤340px 胶囊为 2×2；卡片 padding 8×12、上下留白紧凑；底部只有一个全宽「提交申请/支付并提交」按钮，页面无「1 个工作日审核」提示
5. 下单页右上角客服图标可打开「联系客服」弹层（二维码/联系方式）；空提交提示「请填写姓名」；未勾选授权提示对应文案；《个人信息使用授权书》四段可滚动，「我同意」固定底部，点击后自动勾选并关闭；勾选框完整显示（15px，不被 flex 压缩）
6. 办理材料：示例图 116×88 可点击放大；上传按钮为小号描边、右下对齐；上传后整块替换为 190px 预览卡（已上传标签 + 重新上传/删除），预览卡点击可放大；<520px 单列、≥520px 两列卡片，320px 下示例图降为 104×80 且不溢出
7. 支付页金额区为浅暖渐变白卡（红金额、灰订单号），不再出现深蓝通栏；无通道时显示重试/稍后支付，有通道时方法卡可选
8. 订单查询：页面头部为浅色（非深蓝渐变）；未查询时显示「快捷服务」（一证通查 + 4 家运营商官网），不显示三步说明；查询结果为卡片列表，进度弹层四步由订单字段推导，**页面与接口都不出现推送上游/上游单号/内部事件**；右上角与底部客服可用
9. 提交结果页显示「联系客服」卡（二维码可点击放大 + 联系方式）；订单号复制为文字「复制」按钮；后台新订单提醒不再显示「产品名称/客户姓名/联系电话/推送状态」标签，宽度 340px
10. 补照片页已有照片时提交按钮禁用，替换后才可提交
11. 「分享店铺」打开店铺海报；每张产品卡的分享按钮打开产品海报；详情页概要卡内「分享好友」也能打开同一产品海报，链接保留当前 `?u=` / `?c=`；无封面产品回落店铺底图，不出现空白海报
12. 海报弹窗高度随内容收缩（不再固定 90% 导致底部大片留空），内容超高时内部滚动
13. 首页「办理须知」打开 `NoticePopup`，内容来自后台 `h5_notice`；首页不再有顶部公告条，详情页不再有免责声明页脚
14. 详情页有 `detail_content` 时「商品详情 / 商品资料」分段可切换；无详情时标题直接为「商品资料」
15. 商品资料固定 8 行（产品名称/办理年龄/配送方式/合约期限/号码归属/首充要求/开卡说明/禁发区域），缺失值有兜底；主图与卡片同宽、圆角，左右各 14px 留白，主图不再带归属角标
16. 详情概要为四格规格（月租红 / 通用 / 定向 / 通话），空值统一 0，**不出现独立大字价格、合约、年龄与宽幅信任图**；导航右上角是客服、概要卡内是「订单查询 + 分享好友」；下单回执为四枚胶囊（≤340px 2×2）
17. 管理端产品列表：每卡左上角只有一个方形勾选框；工具栏「全选当页」半选、**批量操作下拉**（上架/下架/删除）可用；默认 12 条，分页仅 12/24/48；网格只出现 1/2/3/4/6 列；有订单的产品批量删除被跳过并提示；产品编辑「下单年龄上下限」只在「办理要求」Tab
18. 订单查询：待支付订单显示「待付款」+ 15 分钟倒计时 + 立即支付；超时显示「支付超时」且隐藏按钮；点击立即支付进入 `/pay/:orderNo`
19. 上游导入弹窗有「转存图片」开关；关闭时导入产品的封面/详情图/激活图/示例图保持上游 URL
20. 系统设置「接口服务」有 AI 对话接口配置（base_url/api_key/model/format/timeout/测试连接）；产品推广/店铺推广面板显示「AI 推广文案」，生成按钮在标题行右侧、海报操作在左侧海报下方、生成结果填满右侧并默认带下单链接，可一键复制；未配置时给出明确提示
21. 订单列表产品信息列结算规则显示为 `月返¥140`（标签在前、金额红色），不再显示 `¥140 / 月返`

**关键实现坑（踩过）**
1. `van-area` 三级联动靠 **code 前缀匹配**（省 2 位/市 4 位/区 6 位）。必须用 china-division 真实行政区划码；早期自造 `100000+idx*100` 会让所有省共用前缀 `10`，导致「四川省」下面出现「石家庄市」。
2. 直辖市 `cities` 里的名字是「市辖区 / 县」，对用户不友好：展示时映射为省名，**提交时回填原始名**（后端 `checkRegion` 按原始名精确匹配）。
3. van-area 选中值要按 `selectedOptions[].text` 取，字典 key 是 code。
4. `MyUploader` 用原生按钮触发隐藏的 `van-uploader`；上传前卡片为 `116px 示例图 + 说明`，`grid-template-columns: 116px 1fr`（≤340px 降为 104px），示例图与上传后预览图都可点击放大；按钮默认「上传」，不要再拼「上传 + 材料名」（320px 会溢出）
4.1 **`input[type=number]` 的 `v-model` 会给出 number，不是 string**：范围筛选不能直接 `.trim()`，统一用 `textOf(v)` 转字符串；否则筛选计算会抛异常，表现为列表清空、筛选标签不显示。
4.2 **flex 行里的固定尺寸组件会被压缩**：协议行的 `van-checkbox` 实测从 15px 被压成 9.75px，Vant 自带 `overflow:hidden` 直接裁成半个圆。凡是带图标的 flex 行，勾选框/图标要显式 `flex: 0 0 auto`（或 `flex-shrink:0`），文字容器用 `flex:1; min-width:0`。
5. **上游常不返回结构化流量/月租**（`data_general`/`monthly_fee` 为 NULL）：列表、详情、下单三处必须用**同一套正则兜底**从 `subtitle` 解析，否则同一产品在三个页面显示不一致（列表 `255G`、详情 `—`）。
6. 商品价格 > 0 → `OrderPay.vue` 轮询 `payStatus`；= 0 → 直接 `OrderResult`。
7. 售后/进度展示用 `orderProgress`：需返回 `receiver_phone` 与 `submitted_at`（v59 补齐）。

**后端配套**
- `GET /h5/product/list` 支持 `operator` / `sort`(default|new|price|data) / `feature`(free|no_photo|select_number|no_verify) / `keyword` / `province`+`city` / `page`+`pageSize`，卡片字段与详情同源（`CARD_FIELDS`）
- 可发地区用 `JSON_CONTAINS_PATH` + `JSON_LENGTH`/`JSON_CONTAINS` 参数化查询；`NULL` 或空对象 = 全国可发
- `GET /h5/config` 除品牌项外返回 `product_count`（真实在售数），并支持 `h5_slogan`（后台「系统设置 → 基础信息 → 店铺标语」）


### ⚠️ 办理材料：三照与自定义照片完全独立（v76）

**这是最容易误解的地方，务必理解正确。**

| 开关 | 字段 | 上传键 |
|---|---|---|
| 三照 | `need_idcard_photos=1` | `idcard_front` / `idcard_back` / `idcard_hand` |
| 自定义照片 | `need_photo4=1` | `photo4` |

**四种组合都合法，且语义独立**：

| 三照 | 自定义照片 | 用户下单要传 | 列表标签 |
|---|---|---|---|
| 关 | 开 | **只传自定义那一张**（不是「第四张」） | 自定义照 |
| 开 | 关 | 三照（人像/国徽/手持） | 三照 |
| 开 | 开 | 三照 + 自定义（业务上叫「四照」） | 四照 |
| 关 | 关 | 无需上传 | — |

**历史命名坑**：字段叫 `need_photo4` / `photo4_title` / `photo4_prompt`，
字面像「第四张照片」，实际语义是「自定义照片」。**表字段保持历史名不改**
（避免动 4 个适配器），但所有界面文案统一为「自定义照片」。

前端列表标签按组合动态显示：
```vue
{{ record.need_idcard_photos === 1 ? '四照' : '自定义照' }}
```

H5 下单页 `photo4_title` 为空时 fallback「证件照片」（不是「第四照」）。

### 定时下架（v76 完整实现）

`products.take_down_time`，由 `php think product:offline` 每分钟扫描。

| 环节 | 说明 |
|---|---|
| 录入 | 产品编辑 → 基础信息 → 定时下架（DateTimePicker，`value-format="YYYY-MM-DD HH:mm:ss"`） |
| 取消 | 清空即可（`fieldMap` 的 `nstr` 会转成 NULL） |
| 执行 | 命令扫 `status=1 AND take_down_time <= now`，改 `status=2` 并**清空 take_down_time** |
| 幂等 | 清空时间后不会重复命中；二次执行输出「无到期待下架产品」 |
| 前端校验 | 保存时校验时间必须晚于当前，否则会被立刻下架 |

**为什么执行后要清空 `take_down_time`**：下架只该发生一次。留着过去的时间会让
「定时下架=已设置」这个筛选产生误导（实际已经执行过了）。

**列表展示**只在 `p.take_down_time && p.status === 1` 时显示橙色标签——
草稿/已下架的产品即使残留时间也不会触发，不必提示。

crontab：
```bash
* * * * * cd /path && php think product:offline >> runtime/product_offline.log 2>&1
```

### 号卡 / 宽带双产品形态（v64）

`products.product_type`：`sim` 号卡 / `broadband` 宽带。**同一个产品表、同一套下单流程**，仅展示维度不同。

**后端**

| 位置 | 处理 |
|---|---|
| 订单快照 | `product_snapshot.product_type` 必存，历史订单缺失时回查产品表 |
| 订单列表 | 返回 `productType` / `typeText` / `operatorText` / `productTypeText`（如 `联通/宽带`） |
| 订单筛选 | 支持 `productType=sim|broadband` |
| H5 列表 | `productType` 传空=全部（**不再默认只出 sim**），返回 `typeCounts` 供 Tab 角标 |

**C 端展示差异**

| 维度 | 号卡 | 宽带 |
|---|---|---|
| 卡片图像块 | `150G` + 通用流量 | `1000M` + 宽带速率 |
| 卡片三栏 | 通用/定向/通话 | 速率/合约期/安装方式 |
| 详情四宫格 | 通用/定向/通话/已办理 | 速率/合约期/安装方式/已办理 |
| 办理条件 | 「选号」项 | 换成「安装方式」 |
| 办理流程 | 快递配送 → 激活使用 | 上门安装 → 开通使用 |
| 下单页 | 「收货信息」+ 在线选号 | 「**安装地址**」+ 无选号 |
| 首页 | — | 一级 Tab：全部 / 号卡 N / 宽带 N |

**管理端**

- 订单列表产品信息列：「运营商」行改为「**产品类型**」，显示 `移动/号卡`、`联通/宽带`（运营商用其品牌色，`宽带` 用紫色底）
- 产品表单：选宽带后「通用流量」→「宽带速率」、「配送方式」→「安装方式」、隐藏「需要选号」、「三照」→「身份证明照片」
- 宽带速率约定存在 `data_general` 字段（如 `1000M`），`data_directional` 存附加说明（如「送IPTV」）

**带宽解析**：前后端都用 `/(\d+)\s*M(?![a-zA-Z]*B)/i` 从标题/资费摘要提取（避免把 `300分钟` 误判为带宽）。

### 推广链接与分享海报（v65）

**入口位置：管理后台**（推广员自己的操作台）。C 端**不提供**这些入口——客户只负责浏览下单。

| 入口 | 位置 | 行为 |
|---|---|---|
| 打开店铺 | 数据概览欢迎条 | 新窗口直达 `{site}/site/?u=自己的标识码` |
| 推广店铺 | 数据概览欢迎条 | 弹出「链接 + 海报」同页面板 |
| 推广 | 产品列表卡片 | 弹出该产品的「链接 + 海报」同页面板 |
| 海报 | 用户管理「店铺链接」列 | 超管可为任意用户生成店铺海报 |

**核心设计：链接与海报同页，渠道选一次**

```
┌─────────────────────────────────────────┐
│ 销售渠道 [默认（不带渠道）▾] 切换后同步   │
├──────────────┬──────────────────────────┤
│              │ 推广链接 [……?u=s1&c=xx] 复制│
│  海报画布     │                          │
│ (底图+二维码) │ 海报 [下载] [调整位置]    │
└──────────────┴──────────────────────────┘
```

渠道 `?c=` 由 `SharePoster` 组件内部拼接，父组件只传**基础链接（带 `?u=`）**，所以切换渠道时链接与二维码自动同步，无需两处维护。

**底图与坐标**（存 `settings.poster_config`，全部 0-1 比例，换底图不用改代码）

| 键 | 说明 | 默认值 |
|---|---|---|
| `shop_bg` | 店铺海报底图 | `/storage/poster/shop-default.png`（800×1100） |
| `product_bg` | 产品海报底图 | `/storage/poster/product-default.png`（800×1100） |
| `shop_qr` | 店铺海报二维码区 | `{x:0.266, y:0.348, w:0.452, h:0.318}` |
| `product_qr` | 产品海报二维码区 | `{x:0.042, y:0.742, w:0.245, h:0.178}` |
| `product_img` | 产品主图区 | `{x:0.05, y:0.03, w:0.9, h:0.66}` |

**合成方式：前端 Canvas**（不是服务端 GD）
- 理由：不存海报文件、不占磁盘、能实时切渠道重绘
- 底图与产品图同源于我方 `/storage/`，**不存在 canvas 跨域污染**
- 二维码用 `qrcode` 输出 640-720px 再缩放，保证扫码清晰
- 产品主图 `contain` 居中绘制（不裁切、不变形）

**二维码位置可视化调整**
点「调整二维码位置」→ 画布上出现可拖拽虚线框（右下角小圆点等比缩放）→「保存位置」写入 `localStorage`（键 `poster-box-shop` / `poster-box-product`）。运营不用改代码就能对准任何新底图。

**接口**

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/admin/share/config` | 底图/坐标/该用户店铺链接/该用户渠道 |
| GET | `/admin/share/product?id=` | 产品主图 + 产品推广链接 |
| POST | `/admin/share/savePosterConfig` | 超管保存底图与坐标（`setting.write`） |

渠道列表**只返回该用户自己名下**的（海报的 `?c=` 应归到该用户，不能借别人渠道算业绩）。

**用户自定义海报模板（v66）**

每个用户可上传自己的底图，并框选二维码区（产品海报还能框选主图区）。

| 存储 | `poster_templates` 表 |
|---|---|
| 归属 | `owner_id` + `type`（1=店铺 2=产品） |
| 底图 | `bg_image` + `bg_width`/`bg_height`（上传时记录原始尺寸） |
| 区域 | `qr_box` / `img_box`，均为 `{x,y,w,h}` **0-1 比例** |
| 主图填充 | `fill_mode`：`contain` 完整显示 / `cover` 填满裁切 |
| 限制 | 每人每类型最多 **5 套**；第一套自动设为默认 |

**关键：坐标用比例而非像素** —— 用户上传的底图可能是 750×1000 或 1200×1600，比例存储让同一套坐标适配任意尺寸（画布尺寸 = 底图原始尺寸）。

**回落链**：用户无自定义模板 → 用 `settings.poster_config` 的系统默认（`storage/poster/*-default.png`）。系统默认在模板列表中作为 `is_system:true` 的虚拟项（`id=0`），不可编辑/删除。

**交互**
- 推广面板顶部：`销售渠道` + `模板下拉` + `新建/编辑模板`
- 模板编辑器左画布：底图上叠两个虚线框（蓝=二维码，绿=主图），可拖动移动、右下圆点等比缩放
- 右侧数字输入框与拖动**双向联动**（百分比）
- 新建时初始坐标**继承系统默认**（`SYS_QR`），不用从零调
- 切换模板 → `SharePoster` 重新取 `qr_box` 并重绘；产品主图按 `fill_mode` 分别走 `cover`（clip 裁切）或 `contain`（等比留白）

**接口**（控制器 `PosterTemplate`，路由 `poster_template`）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/admin/poster_template/list?type=` | 列表（首项是系统默认虚拟模板） |
| POST | `/admin/poster_template/save` | 新建/编辑（校验 box 边界与最小尺寸） |
| POST | `/admin/poster_template/del` | 删除（若删的是默认，自动把剩余第一套设默认） |
| POST | `/admin/poster_template/setDefault` | 设为默认 |

**踩坑记录**
1. 产品无 `cover_img` 时海报上方空白是**正常现象**，不是 bug（先用有封面的产品验证）
2. `canvas.toDataURL()` 在图片跨域时抛异常——同源场景不会遇到
3. 组件 `redraw()` 必须带**绘制令牌**（`drawToken`），异步加载多张图时防止旧请求覆盖新结果

### 系统设置页（9 Tab）
`基础信息` / `接口服务`（ApiZes + 短信） / `支付配置` / `风控规则` / `安全防护` / `存储配置` / `消息通知` / `数据清理` / `关于系统`。

- **敏感字段回显统一打码**：ApiZes `secret_key`、支付私钥/APIv3 密钥/易支付密钥、人机验证厂商密钥、存储 SecretKey 均返回 `********`；保存时传空或掩码表示不修改（`mergeSecrets()` 用旧值回填），不会把掩码写进库
- **配置保存先全量校验再统一落库**：避免多个键一起提交时，前面的键已保存、后面的键报 422 造成部分生效

- 「保存当前页」只提交当前 Tab，避免未填完的其他配置被覆盖
- 数组类配置 `all()` 时与默认值 `array_replace_recursive` 深度合并，新增子键自动有默认值
- Arco `a-upload` 自定义触发器必须放 `<template #upload-button>`，否则渲染成默认按钮

## 十三、管理后台自检基线（v80）

本节记录 2026-11-25 全后台走查发现的真实问题与回归口径，后续改动不得回退。

### 权限/数据范围修复

| 问题 | 修复 |
|---|---|
| `order/detail` 只做 DataScope、未校验 `order.view` | 增加 `Rbac::guard(order.view)` |
| `order/export` 未套数据范围，普通账号可导出全量 | `DataScope::applyOrder()` |
| `order/export` 忽略大部分列表筛选 | 补齐订单号/上游单号/手机号/姓名/选号/ICCID/物流单/来源/支付单号/备注/地址/各状态/渠道/推广人/异常/运营商/产品类型/产品编码/渠道备注等筛选 |
| 导出 CSV 公式注入 | 以 `= + - @` 开头的单元格前加 `'` |
| `checkOnline` / `checkExpress` 任意登录用户可查任意订单并消耗 ApiZes 积分 | 登记 `AdminRbac` 为 `order.view`，并加 DataScope |
| 销售渠道 `detail` 可越权读取他人渠道 | 增加 `DataScope::canAccessSales()` |
| 从订单拉黑可对任意订单操作（目标参数也未校验） | 增加 DataScope；`target` 只允许 phone/idcard |
| 产品/渠道/黑名单删除、产品改状态对不存在 ID 返回成功 | 统一 404 |
| 订单备注对不存在 ID 返回成功并写 order_id=0 事件 | 增加订单存在性校验 |
| 已取消订单仍可调用 push 并先修改资料 | push 入口先校验 status 4/6 |
| 退款记录只 select 部分字段，写审计时 `order_no` 未定义导致 500 | 补 `order_no`；免费订单直接 422 |
| 订单编辑允许写 NULL 到 NOT NULL 收件字段 | 非空字段改为 `''`，姓名/省/市/详址为空时 422 |
| 订单编辑省市区编码可伪造 | 后端按名称反查 `Region::codeByPath()`，不信任前端编码 |

### 安全/审计修复

- `Setting::all()` 对支付私钥、ApiZes 密钥、人机验证密钥统一脱敏；保存时掩码/空值不覆盖旧密钥
- `Setting::save()` 先校验全部键再写入，失败不会部分生效
- `AdminAudit` 请求体改为**递归打码**：渠道 `credentials`、`storage_config`、`login_protect` 的嵌套密钥不会进明文审计
- 新增敏感键：`token` / `secret_id`；`AuditLog::mask()` 改为 public 供中间件复用

### 前端自检口径

- 管理端 10 个页面在 1440 / 1024 / 768 / 390 宽度均无页面级横向溢出
- 系统设置 9 个 Tab、日志 5 个 Tab、订单详情 4 个 Tab 均能切换并渲染
- **加载态实测**（用 XHR 延迟 1.5s 放大观察窗口）：
  - 订单 / 产品 / 用户 / 对接渠道 / 系统日志 / 系统设置：进入页面时 `.arco-spin-loading` 出现，数据返回后消失
  - 订单详情抽屉：打开时 `detailLoading` 遮罩出现，详情返回后消失
  - 系统设置「关于系统」Tab：点击时 `sysLoading` 遮罩出现，`/admin/system/info` 返回后消失
  - 日志「ApiZes 日志」「验证记录」Tab：切换时表格 loading 出现后消失；「上游日志」已预加载，切换无重复 loading
  - 订单详情 4 个 Tab 为本地数据切换，无网络请求，不出现 loading 属正确行为
- 系统设置首屏 `onMounted` 已改为：先 `notifyMeta`，其余 6 个独立请求 `Promise.all` 并行，避免串行等待导致 loading 过长
- 无权限账号只显示有权限菜单；直接访问越权 URL 会弹回首个有权限页面
- 产品编辑抽屉、用户编辑、销售渠道编辑、对接渠道编辑、黑名单新增、上游导入弹窗均能正常打开
- 新订单卡片 + 提示音、订单照片修改/客户链接、重提修改资料/照片均已回归

### 回归命令

```bash
find app -name '*.php' -print0 | xargs -0 -n1 php -l
cd web/admin && npm run build
php think data:clean --dry-run
# install/HaoTeamOms.sql 用临时库重建：25 条语句 / 20 张表
```
