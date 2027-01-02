-- =====================================================================
-- HaoTeam OMS——号卡极团订单管理系统 建表脚本
-- 环境：MySQL 8.0 / InnoDB / utf8mb4_unicode_ci
-- 依据：docs/design/数据表设计.md（定稿）
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------------
-- 1. admins 管理员
-- ------------------------------------------------------------------
CREATE TABLE `admins` (
  `id`            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `username`      VARCHAR(50)      NOT NULL                COMMENT '登录名',
  `password_hash` VARCHAR(255)     NOT NULL                COMMENT 'password_hash() 产物',
  `name`          VARCHAR(50)      NOT NULL DEFAULT ''     COMMENT '显示名',
  `is_super`      TINYINT          NOT NULL DEFAULT 0      COMMENT '1=超级管理员，绕过权限校验',
  `status`        TINYINT          NOT NULL DEFAULT 1      COMMENT '1启用 0禁用',
  `shop_code`     VARCHAR(16)      NULL                    COMMENT '店铺标识码（C 端路径 /site/s/{shop}，一人一个，未配置自动随机生成）',
  `shop_config`   JSON             NULL                    COMMENT 'C 端展示覆盖（site_name/site_logo/site_contact/site_service_qr/h5_notice/h5_footer/h5_slogan），空项回落主系统',
  `notify_config` JSON             NULL                    COMMENT '个人通知订阅覆盖 {use_default, personal_webhooks, subscriptions}，空则继承全局默认',
  `notify_email`  VARCHAR(100)     NULL                    COMMENT '接收通知的邮箱（邮件通道的收件人，每人自己的）',
  `wecom_userid`  VARCHAR(64)      NULL                    COMMENT '企业微信成员 UserID（绑定后可收应用消息/扫码登录）',
  `wecom_name`    VARCHAR(50)      NULL                    COMMENT '企业微信成员姓名（同步时写入）',
  `wecom_status`  TINYINT          NOT NULL DEFAULT 0      COMMENT '0未绑定 1已绑定 2已失效',
  `wecom_bound_at` DATETIME        NULL,
  `wecom_synced_at` DATETIME       NULL,
  `token_version` INT UNSIGNED     NOT NULL DEFAULT 0      COMMENT '改密/禁用/改权限时+1，旧 Token 立即失效',
  `last_login_at` DATETIME         NULL,
  `last_login_ip` VARCHAR(45)      NULL,
  `created_at`    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  UNIQUE KEY `uk_shop_code` (`shop_code`),
  UNIQUE KEY `uk_wecom_userid` (`wecom_userid`),
  KEY `idx_status` (`status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '管理员';

-- ------------------------------------------------------------------
-- 1.5 admin_permissions 管理员权限绑定（按用户直接授权，无角色表）
-- ------------------------------------------------------------------
CREATE TABLE `admin_permissions` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`   INT UNSIGNED NOT NULL,
  `permission` VARCHAR(50)  NOT NULL                COMMENT '权限点，如 order.refund',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_perm` (`admin_id`, `permission`),
  KEY `idx_permission` (`permission`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '管理员权限绑定';

-- ------------------------------------------------------------------
-- 1.55 admin_saved_views 用户保存的列表筛选视图
-- ------------------------------------------------------------------
CREATE TABLE `admin_saved_views` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`   INT UNSIGNED    NOT NULL                COMMENT '所属管理员',
  `module`     VARCHAR(20)     NOT NULL                COMMENT 'order/product/customer/log/risk',
  `name`       VARCHAR(30)     NOT NULL                COMMENT '视图名称',
  `query_json` TEXT            NOT NULL                COMMENT '筛选条件 JSON',
  `is_default` TINYINT         NOT NULL DEFAULT 0      COMMENT '是否该模块默认视图',
  `sort`       INT             NOT NULL DEFAULT 0,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_module_name` (`admin_id`, `module`, `name`),
  KEY `idx_admin_module_default` (`admin_id`, `module`, `is_default`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '管理员保存的列表筛选视图';

-- ------------------------------------------------------------------
-- 1.56 export_tasks 数据导出任务（历史永久保留）
-- ------------------------------------------------------------------
CREATE TABLE `export_tasks` (
  `id`                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`                INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '创建人 admin_id',
  `object`                  VARCHAR(20)     NOT NULL DEFAULT 'order' COMMENT '导出对象（当前仅 order）',
  `format`                  VARCHAR(10)     NOT NULL DEFAULT 'csv' COMMENT '导出格式 csv/xlsx',
  `time_field`              VARCHAR(20)     NOT NULL DEFAULT 'created_at' COMMENT 'created_at/pay_time/completed_at/updated_at',
  `preset`                  VARCHAR(20)     NOT NULL DEFAULT 'custom' COMMENT 'week/month/last_month/prev_last_month/last30/custom',
  `range_start`             DATETIME        NULL,
  `range_end`               DATETIME        NULL,
  `filters_json`            TEXT            NULL                    COMMENT '筛选条件 JSON',
  `columns_json`            TEXT            NULL                    COMMENT '导出列 key 数组 JSON',
  `summary_dim`             VARCHAR(20)     NOT NULL DEFAULT 'none' COMMENT '汇总维度',
  `masked`                  TINYINT         NOT NULL DEFAULT 1      COMMENT '1脱敏 0明文（需 export.pii_full）',
  `scope_all`               TINYINT         NOT NULL DEFAULT 0      COMMENT '创建时数据范围快照（预留；执行时按创建时权限重新校验）',
  `status`                  TINYINT         NOT NULL DEFAULT 0      COMMENT '0排队 1处理中 2已完成 3失败',
  `total_rows`              INT UNSIGNED    NOT NULL DEFAULT 0,
  `file_name`               VARCHAR(255)    NULL,
  `file_path`               VARCHAR(255)    NULL,
  `file_size`               BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `summary_file_name`       VARCHAR(255)    NULL,
  `summary_file_path`       VARCHAR(255)    NULL,
  `summary_file_size`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `error_msg`               VARCHAR(500)    NULL,
  `started_at`              DATETIME        NULL,
  `finished_at`             DATETIME        NULL,
  `created_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`, `id`),
  KEY `idx_status_id` (`status`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '数据导出任务与历史';

-- ------------------------------------------------------------------
-- 1.6 sales_channels 销售渠道（推广来源）
-- ------------------------------------------------------------------
CREATE TABLE `sales_channels` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`       VARCHAR(32)  NOT NULL                COMMENT '链接标识，唯一 [a-z0-9_-]，创建后不可改',
  `name`       VARCHAR(50)  NOT NULL                COMMENT '渠道名称，如 小红书-官方号',
  `platform`   VARCHAR(20)  NULL                    COMMENT '平台名称（自由文本，如 小红书/抖音/微信，可空）',
  `owner_id`   INT UNSIGNED NULL                    COMMENT '负责人 admin_id（业绩归属，可空）',
  `remark`     VARCHAR(255) NULL,
  `sort`       INT          NOT NULL DEFAULT 0,
  `status`     TINYINT      NOT NULL DEFAULT 1      COMMENT '1启用 0停用',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status_sort` (`status`, `sort`),
  KEY `idx_owner` (`owner_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '销售渠道（推广来源，与用户店铺标识是两个独立维度）';

-- ------------------------------------------------------------------
-- 1.7 poster_templates 海报模板（每个用户可上传自己的底图并框选区域）
-- ------------------------------------------------------------------
CREATE TABLE `poster_templates` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `owner_id`   INT UNSIGNED NOT NULL                COMMENT '归属用户 admin_id',
  `type`       TINYINT      NOT NULL                COMMENT '1=店铺海报 2=产品海报',
  `name`       VARCHAR(50)  NOT NULL                COMMENT '模板名称',
  `bg_image`   VARCHAR(255) NOT NULL                COMMENT '底图 URL',
  `qr_box`     JSON         NOT NULL                COMMENT '二维码区域 {x,y,w,h} 均为 0-1 比例',
  `img_box`    JSON         NULL                    COMMENT '产品主图区域（仅产品海报）',
  `fill_mode`  VARCHAR(10)  NOT NULL DEFAULT 'contain' COMMENT '主图填充方式 contain=完整显示 cover=填满裁切',
  `is_default` TINYINT      NOT NULL DEFAULT 0      COMMENT '该用户该类型的默认模板',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_owner_type` (`owner_id`, `type`),
  KEY `idx_owner_default` (`owner_id`, `type`, `is_default`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '海报模板（用户自定义底图与区域）';

-- ------------------------------------------------------------------
-- 2. products 产品
-- ------------------------------------------------------------------
CREATE TABLE `products` (
  `id`                   INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `product_type`         VARCHAR(20)     NOT NULL DEFAULT 'sim' COMMENT 'sim号卡 broadband宽带 device设备 可扩展',
  `is_converged`         TINYINT         NOT NULL DEFAULT 0     COMMENT '宽带类型：0单宽 1融合宽带',
  `title`                VARCHAR(100)    NOT NULL               COMMENT '展示标题',
  `subtitle`             VARCHAR(200)    NOT NULL DEFAULT ''    COMMENT '资费摘要',
  `selling_points`       JSON            NULL                   COMMENT '卖点数组',
  `operator`             VARCHAR(10)     NULL                   COMMENT 'mobile/unicom/telecom/broadcast',
  `supported_operators`  JSON            NULL                   COMMENT '设备支持运营商数组；号卡/宽带仍用 operator',
  `cover_img`            VARCHAR(1000)   NULL                   COMMENT '封面图（兼容较长的上游图片 URL）',
  `sort`                 INT             NOT NULL DEFAULT 0     COMMENT '排序权重',
  `is_top`               TINYINT         NOT NULL DEFAULT 0     COMMENT 'C端置顶：1是 0否',
  `hide_in_shop`         TINYINT         NOT NULL DEFAULT 0     COMMENT '店铺隐藏：1仅通过链接访问 0正常展示',
  `sold_count`           INT             NOT NULL DEFAULT 0     COMMENT '销量冗余（下单即累加，含后续失败/退款单，仅作展示排序参考）',
  `monthly_fee`          DECIMAL(6,2)    NULL                   COMMENT '每月月租',
  `data_general`         VARCHAR(50)     NULL                   COMMENT '通用流量展示串',
  `data_directional`     VARCHAR(50)     NULL                   COMMENT '定向流量展示串',
  `broadband_rate`       VARCHAR(50)     NULL                   COMMENT '宽带速率（宽带专用）',
  `broadband_up_rate`    VARCHAR(50)     NULL                   COMMENT '宽带上行速率（如 20M）',
  `broadband_extra`      VARCHAR(100)    NULL                   COMMENT '宽带附加说明（如送IPTV、含光猫）',
  `broadband_install_cost` DECIMAL(10,2)  NULL                   COMMENT '宽带安装/调测费（元）',
  `broadband_payment_model` TINYINT      NOT NULL DEFAULT 0     COMMENT '宽带付费方式：0包月 1包年',
  `voice_minutes`        VARCHAR(50)     NULL                   COMMENT '通话分钟展示串',
  `contract_period`      VARCHAR(50)     NULL                   COMMENT '合约期',
  `age_min`              SMALLINT        NULL                   COMMENT '下单年龄下限',
  `age_max`              SMALLINT        NULL                   COMMENT '下单年龄上限',
  `rebate_type`          TINYINT         NULL                   COMMENT '结算模式 1月返 2秒返',
  `settlement_note`      VARCHAR(255)    NULL                   COMMENT '结算规则说明',
  `channel_note`         VARCHAR(255)    NULL                   COMMENT '渠道备注（内部使用）',
  `follow_flow_id`       BIGINT UNSIGNED NULL                   COMMENT '绑定的客服跟进流程',
  `sale_price`           DECIMAL(10,2)   NOT NULL DEFAULT 0     COMMENT '销售价格（0=免费申领）',
  `verify_mode`          TINYINT         NOT NULL DEFAULT 0     COMMENT '下单验证方式 0无 1短信验证码 2三要素核验 3两者都要',
  `upstream_commission`  DECIMAL(10,2)   NULL                   COMMENT '佣金快照',
  `source_type`          TINYINT         NOT NULL DEFAULT 1     COMMENT '1纯本地 2上游导入',
  `channel_id`           INT UNSIGNED    NULL                   COMMENT '来源渠道',
  `channel_product_code` VARCHAR(50)     NULL                   COMMENT '上游产品编码',
  `upstream_contract_id` VARCHAR(64)     NULL                   COMMENT '上游附加/合同ID（号码之家 contractId）',
  `service_mode`         TINYINT         NOT NULL DEFAULT 0     COMMENT '办理方式：0系统内下单 1直接跳转外链 2下单后跳转外链',
  `redirect_url`         VARCHAR(1000)   NULL                   COMMENT '跳转链接（service_mode=1/2 使用）',
  `upstream_raw`         JSON            NULL                   COMMENT '上游原始返回快照',
  `location_desc`        VARCHAR(100)    NULL                   COMMENT '归属地说明快照',
  `forbidden_regions`    VARCHAR(255)    NULL                   COMMENT '禁发区域原始文本（仅后台内部参考；C 端展示与下单校验一律使用 service_regions）',
  `need_select_number`   TINYINT         NOT NULL DEFAULT 0     COMMENT '是否选号',
  `select_number_code`   VARCHAR(50)     NULL                   COMMENT '选号接口专用编码（留空则用 channel_product_code，部分上游两者不同）',
  `need_idcard_photos`   TINYINT         NOT NULL DEFAULT 0     COMMENT '是否三照（身份证人像面/国徽面/手持身份证照）',
  `need_photo4`          TINYINT         NOT NULL DEFAULT 0     COMMENT '是否第四照',
  `photo4_title`         VARCHAR(100)    NULL                   COMMENT '自定义照片标题',
  `photo4_prompt`        VARCHAR(255)    NULL                   COMMENT '自定义照片提示',
  `photo4_demo`          VARCHAR(1000)   NULL                   COMMENT '自定义照片示例图 URL（留空用系统默认）',
  `service_regions`      JSON            NULL                   COMMENT '可发地区 {省6位码:[市6位码...]}，空数组=全省，NULL=全国',
  `region_mode`          TINYINT         NOT NULL DEFAULT 2     COMMENT '配送范围配置方式：1按可发地区 2按禁发地区（底层仍存 service_regions）',
  `activation_desc`      TEXT            NULL                   COMMENT '激活说明',
  `first_charge_desc`    TEXT            NULL                   COMMENT '首充说明',
  `delivery_desc`        TEXT            NULL                   COMMENT '发货/安装说明',
  `detail_content`       MEDIUMTEXT      NULL                   COMMENT '详情图文（富文本 HTML）',
  `tariff_desc`          TEXT            NULL                   COMMENT '资费说明 JSON（original_plan/lines/summary/extra_tips），兼容纯文本',
  `popup_content`        MEDIUMTEXT      NULL                   COMMENT '进入详情页弹窗提示（富文本 HTML）',
  `delivery_method`      VARCHAR(50)     NULL                   COMMENT '配送方式',
  `status`               TINYINT         NOT NULL DEFAULT 0     COMMENT '0草稿 1上架 2下架',
  `auto_down`            TINYINT         NOT NULL DEFAULT 0     COMMENT '上游自动下架标记：1是 0否/人工',
  `openapi_enabled`      TINYINT         NOT NULL DEFAULT 0     COMMENT '是否对开放 API 暴露',
  `openapi_price`        DECIMAL(10,2)   NULL                   COMMENT '产品级 API 价格',
  `openapi_commission`   DECIMAL(10,2)   NULL                   COMMENT '产品级 API 佣金',
  `take_down_time`       DATETIME        NULL                   COMMENT '定时下架',
  `created_at`           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_sort` (`status`, `sort`),
  KEY `idx_status_top_sort` (`status`, `is_top`, `sort`),
  KEY `idx_type_status` (`product_type`, `status`),
  KEY `idx_channel_status` (`channel_id`, `status`),
  KEY `idx_channel_product_code` (`channel_product_code`),
  KEY `idx_channel_contract` (`channel_id`, `upstream_contract_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '产品';

-- ------------------------------------------------------------------
-- 2.4 product_specs 产品套餐规格
-- ------------------------------------------------------------------
CREATE TABLE `product_specs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id`    INT UNSIGNED    NOT NULL               COMMENT '所属产品',
  `spec_name`     VARCHAR(100)    NOT NULL               COMMENT '规格名称（如 300M/500M/1000M）',
  `spec_desc`     VARCHAR(255)    NULL                   COMMENT '规格描述（展示说明）',
  `upstream_code` VARCHAR(100)    NULL                   COMMENT '规格对应的上游编码（留空沿用商品上游编码）',
  `redirect_url`  VARCHAR(1000)   NULL                   COMMENT '规格跳转链接（留空沿用商品跳转链接）',
  `commission`    DECIMAL(10,2)   NULL                   COMMENT '规格佣金（留空沿用商品佣金）',
  `status`        TINYINT         NOT NULL DEFAULT 1     COMMENT '1启用 0停用',
  `sort`          INT             NOT NULL DEFAULT 0     COMMENT '排序（越小越靠前）',
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_spec_name` (`product_id`, `spec_name`),
  KEY `idx_product_sort` (`product_id`, `status`, `sort`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '产品套餐规格';

-- ------------------------------------------------------------------
-- 2.5 product_import_tasks 上游产品全量导入任务
-- ------------------------------------------------------------------
CREATE TABLE `product_import_tasks` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id`      INT UNSIGNED    NOT NULL                COMMENT '渠道账户 ID',
  `admin_id`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '创建人 admin_id',
  `status`          TINYINT         NOT NULL DEFAULT 0      COMMENT '0排队 1处理中 2已完成 3失败 4已取消',
  `import_status`   TINYINT         NOT NULL DEFAULT 0      COMMENT '导入后本地状态：0草稿 1上架 2下架',
  `transfer_images` TINYINT         NOT NULL DEFAULT 1      COMMENT '是否转存图片：1是 0否',
  `page_cursor`     INT UNSIGNED    NOT NULL DEFAULT 1      COMMENT '下一页待拉取页码',
  `total_pages`     INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游总页数',
  `total_upstream`  INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游在售产品总数',
  `scanned`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '已扫描产品数',
  `imported`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '成功导入数',
  `skipped`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '跳过数（已导入/多规格等）',
  `failed`          INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '失败数',
  `last_error`      VARCHAR(500)    NULL                    COMMENT '最近一次错误或跳过原因',
  `message`         VARCHAR(500)    NULL                    COMMENT '当前状态说明',
  `started_at`      DATETIME        NULL,
  `finished_at`     DATETIME        NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_channel_status` (`channel_id`, `status`),
  KEY `idx_status_id` (`status`, `id`),
  KEY `idx_admin_id` (`admin_id`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '上游产品全量导入任务';

-- ------------------------------------------------------------------
-- 2.6 product_sync_tasks 上游商品同步任务（自动上架 / 手动同步下架）
-- ------------------------------------------------------------------
CREATE TABLE `product_sync_tasks` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id`      INT UNSIGNED    NOT NULL                COMMENT '渠道账户 ID',
  `admin_id`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '触发人 admin_id（定时任务为 0）',
  `trigger_type`    VARCHAR(20)     NOT NULL DEFAULT 'auto' COMMENT 'auto定时 manual_offline手动同步下架 manual_full手动完整同步 callback回调触发',
  `mode`            VARCHAR(20)     NOT NULL DEFAULT 'full' COMMENT 'full按渠道开关完整同步 offline仅比对下架',
  `status`          TINYINT         NOT NULL DEFAULT 0      COMMENT '0排队 1处理中 2已完成 3失败 4已取消',
  `auto_publish`    TINYINT         NOT NULL DEFAULT 0      COMMENT '任务创建时自动上架开关快照',
  `auto_restore`    TINYINT         NOT NULL DEFAULT 0      COMMENT '任务创建时恢复上架开关快照',
  `page_cursor`     INT UNSIGNED    NOT NULL DEFAULT 1      COMMENT '下一页待拉取页码',
  `total_pages`     INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游总页数',
  `total_upstream`  INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游在售产品总数',
  `scanned`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '已扫描产品数',
  `imported`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '自动导入并上架数',
  `restored`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '自动恢复上架数',
  `offlined`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '同步下架数',
  `skipped`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '跳过数',
  `failed`          INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '失败数',
  `result`          MEDIUMTEXT      NULL                    COMMENT '结果明细 JSON（导入/恢复/下架列表，最多保留部分）',
  `last_error`      VARCHAR(500)    NULL                    COMMENT '最近一次错误说明',
  `message`         VARCHAR(500)    NULL                    COMMENT '当前状态说明',
  `started_at`      DATETIME        NULL,
  `finished_at`     DATETIME        NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_channel_status` (`channel_id`, `status`),
  KEY `idx_status_id` (`status`, `id`),
  KEY `idx_channel_created` (`channel_id`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '上游商品自动同步任务';

-- ------------------------------------------------------------------
-- 3. orders 订单
-- ------------------------------------------------------------------
CREATE TABLE `orders` (
  `id`                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no`               VARCHAR(32)     NOT NULL               COMMENT '订单号 YYMMDD+当日序号',
  `product_id`             INT UNSIGNED    NOT NULL,
  `spec_id`                BIGINT UNSIGNED NULL                   COMMENT '所选规格 ID',
  `spec_name`              VARCHAR(100)    NULL                   COMMENT '所选规格名称快照',
  `spec_desc`              VARCHAR(255)    NULL                   COMMENT '所选规格描述快照',
  `channel_id`             INT UNSIGNED    NULL                   COMMENT '纯本地单 NULL',
  `channel_order_no`       VARCHAR(50)     NULL                   COMMENT '上游单号',
  `product_snapshot`       JSON            NULL                   COMMENT '下单时产品快照',
  `commission`             DECIMAL(10,2)   NULL                   COMMENT '下单时佣金快照',
  `rebate_type`            TINYINT         NULL                   COMMENT '下单时结算模式快照',
  `receiver_name`          VARCHAR(50)     NOT NULL               COMMENT '申请人=收件人',
  `receiver_phone`         VARCHAR(20)     NOT NULL               COMMENT '明文，查单用',
  `receiver_idcard_cipher` VARBINARY(512)  NULL                   COMMENT '身份证 AES-256-GCM 密文',
  `receiver_idcard_hash`   CHAR(64)        NULL                   COMMENT '身份证 HMAC-SHA256',
  `receiver_province`      VARCHAR(20)     NOT NULL DEFAULT ''    COMMENT '收货省',
  `receiver_city`          VARCHAR(50)     NOT NULL DEFAULT ''    COMMENT '收货市',
  `receiver_district`      VARCHAR(50)     NOT NULL DEFAULT ''    COMMENT '收货区县',
  `receiver_province_code` CHAR(6)         NOT NULL DEFAULT ''    COMMENT '省行政区划编码 GB/T 2260（6 位，名称会变、编码不变）',
  `receiver_city_code`     CHAR(6)         NOT NULL DEFAULT ''    COMMENT '市行政区划编码（6 位）',
  `receiver_district_code` CHAR(6)         NOT NULL DEFAULT ''    COMMENT '区县行政区划编码（6 位）',
  `receiver_address`       VARCHAR(255)    NOT NULL DEFAULT ''    COMMENT '详细地址',
  `select_number`          VARCHAR(20)     NULL                   COMMENT '所选号码',
  `photos`                 JSON            NULL                   COMMENT '材料照片 {type:{file,token,size}}',
  `photo_link_token`       CHAR(32)        NULL                   COMMENT '客户照片上传链接 token（32 位十六进制）',
  `photo_link_expires_at`  DATETIME        NULL                   COMMENT '客户照片上传链接过期时间',
  `photo_link_last_at`     DATETIME        NULL                   COMMENT '客户最近一次提交照片时间',
  `photo_link_count`       INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '客户通过链接提交照片次数',
  `push_status`            TINYINT         NOT NULL DEFAULT 0     COMMENT '0未推 1已推 2推送失败',
  `push_count`             TINYINT         NOT NULL DEFAULT 0     COMMENT '已推送次数（与 order_pushes 最大 push_no 一致）',
  `status`                 TINYINT         NOT NULL DEFAULT 1     COMMENT '1待处理 2已提交 3已完成 4订单失败 5异常',
  `reject_reason`          VARCHAR(255)    NULL                   COMMENT '驳回/失败原因',
  `upstream_status_text` VARCHAR(32)    NULL                   COMMENT '上游原始状态文字（如极团的待传照片/待发货）',
  `ship_status`            TINYINT         NOT NULL DEFAULT 1     COMMENT '发货状态 1未发货 2已发货 3已签收',
  `active_status`          TINYINT         NOT NULL DEFAULT 1     COMMENT '激活状态 1未激活 2已激活',
  `charge_status`          TINYINT         NOT NULL DEFAULT 1     COMMENT '充值状态 1未充值 2已充值',
  `number_status`          TINYINT         NOT NULL DEFAULT 1     COMMENT '历史合并字段（由 active_status/charge_status 派生：1未激活 2已激活 3激活且充值；新代码不再直接写入）',
  `financial_status`       TINYINT         NOT NULL DEFAULT 1     COMMENT '财务状态 1待结算 2已结算 3数据修正 4拒绝结算',
  `financial_reason`       VARCHAR(255)    NULL,
  `express_company`        VARCHAR(50)     NULL,
  `express_no`             VARCHAR(50)     NULL,
  `iccid`                  VARCHAR(30)     NULL,
  `device_no`              VARCHAR(64)     NULL                   COMMENT '设备号（设备订单发货备注）',
  `activation_time`        DATETIME        NULL                   COMMENT '号码激活时间',
  `recharge_amount`        DECIMAL(10,2)   NULL                   COMMENT '首充金额',
  `pay_status`             TINYINT         NOT NULL DEFAULT 0     COMMENT '支付状态 0待支付 1已支付 2已退款 3支付失败（免费单创建时显式写1）',
  `refund_state`           TINYINT         NOT NULL DEFAULT 0     COMMENT '退款状态 0未退 1退款处理中 2已退款（并发抢占用）',
  `pay_amount`             DECIMAL(10,2)   NOT NULL DEFAULT 0     COMMENT '应付金额（0=免费单）',
  `pay_method`             VARCHAR(20)     NULL                   COMMENT 'alipay/wxpay/epay/balance/free',
  `pay_transaction_id`     VARCHAR(64)     NULL                   COMMENT '支付平台交易号（支付宝trade_no/微信transaction_id/易支付trade_no）',
  `pay_time`               DATETIME        NULL                   COMMENT '支付时间',
  `source`                 VARCHAR(50)     NULL                   COMMENT '推广来源标识（销售渠道 code，未匹配时保留原值）',
  `promo_channel_id`       INT UNSIGNED    NULL                   COMMENT '销售渠道ID',
  `promo_channel_name`     VARCHAR(50)     NULL                   COMMENT '下单时渠道名称快照',
  `promo_user_id`          INT UNSIGNED    NULL                   COMMENT '推广用户ID（?u= 店铺标识码解析）',
  `promo_user_name`        VARCHAR(50)     NULL                   COMMENT '推广用户名快照',
  `promo_user_code`        VARCHAR(16)     NULL                   COMMENT '推广用户店铺标识码快照',
  `customer_id`            BIGINT UNSIGNED NULL                   COMMENT '关联客户档案 ID（企微客户/手机号匹配）',
  `service_admin_id`       INT UNSIGNED    NULL                   COMMENT '服务人 admin_id（客户归属员工）',
  `service_admin_name`     VARCHAR(50)     NULL                   COMMENT '服务人姓名快照',
  `customer_match_status`  VARCHAR(20)     NULL                   COMMENT 'unmatched/pending/auto/manual/link',
  `customer_link_source`   VARCHAR(20)     NULL                   COMMENT 'link/phone/manual',
  `customer_phone_mismatch` TINYINT        NOT NULL DEFAULT 0     COMMENT '1=专属链接客户与下单手机号不一致',
  `attribution_conflict`   TINYINT         NOT NULL DEFAULT 0     COMMENT '1=推广人与服务人不一致',
  `customer_linked_at`     DATETIME        NULL                   COMMENT '客户关联时间',
  `admin_note`             TEXT            NULL                   COMMENT '内部备注',
  `create_ip`              VARCHAR(45)     NULL                   COMMENT '下单IP',
  `create_ua`              VARCHAR(255)    NULL                   COMMENT '下单UA',
  `submitted_at`           DATETIME        NULL,
  `completed_at`           DATETIME        NULL                   COMMENT '发货时间（首次变为已发货）',
  `order_source`           VARCHAR(20)     NOT NULL DEFAULT 'h5'  COMMENT '订单来源 h5/api',
  `open_api_client_id`     BIGINT UNSIGNED NULL                   COMMENT '开放 API 应用 ID',
  `api_order_id`           VARCHAR(64)     NULL                   COMMENT '下游 API 订单号',
  `balance_refunded`       TINYINT         NOT NULL DEFAULT 0     COMMENT 'API 余额是否已退回',
  `archived_at`            DATETIME        NULL                   COMMENT '归档时间（NULL=未归档）',
  `archived_by`            INT UNSIGNED    NULL                   COMMENT '归档操作人ID',
  `archive_reason`         VARCHAR(255)    NULL                   COMMENT '归档原因',
  `created_at`             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_spec_id` (`spec_id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  UNIQUE KEY `uk_photo_link_token` (`photo_link_token`),
  KEY `idx_status_created` (`status`, `created_at`),
  KEY `idx_status_id` (`status`, `id`),
  KEY `idx_pay_status_id` (`pay_status`, `id`),
  KEY `idx_number_status_id` (`number_status`, `id`),
  KEY `idx_financial_status_id` (`financial_status`, `id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_pay_time` (`pay_status`, `pay_time`),
  KEY `idx_push_created` (`push_status`, `created_at`),
  KEY `idx_channel_created` (`channel_id`, `created_at`),
  KEY `idx_submitted` (`submitted_at`),
  KEY `idx_completed` (`completed_at`),
  KEY `idx_express_no` (`express_no`),
  KEY `idx_iccid` (`iccid`),
  KEY `idx_archived_created` (`archived_at`, `created_at`),
  KEY `idx_receiver_phone` (`receiver_phone`),
  KEY `idx_idcard_hash` (`receiver_idcard_hash`),
  KEY `idx_create_ip` (`create_ip`),
  KEY `idx_channel_order_no` (`channel_order_no`),
  KEY `idx_product` (`product_id`),
  KEY `idx_promo_channel` (`promo_channel_id`, `created_at`),
  KEY `idx_promo_user` (`promo_user_id`, `created_at`),
  KEY `idx_ship_status` (`ship_status`),
  KEY `idx_active_status` (`active_status`),
  KEY `idx_charge_status` (`charge_status`),
  KEY `idx_receiver_name` (`receiver_name`),
  KEY `idx_region` (`receiver_province`, `receiver_city`, `receiver_district`),
  KEY `idx_region_code` (`receiver_province_code`, `receiver_city_code`),
  KEY `idx_customer` (`customer_id`, `created_at`),
  KEY `idx_service` (`service_admin_id`, `created_at`),
  KEY `idx_customer_match` (`customer_match_status`, `created_at`),
  KEY `idx_order_source` (`order_source`),
  UNIQUE KEY `uk_openapi_order` (`open_api_client_id`, `api_order_id`),
  UNIQUE KEY `uk_orders_device_no` (`device_no`)
) ENGINE = InnoDB AUTO_INCREMENT = 10000 DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单';

-- ------------------------------------------------------------------
-- 3.1 order_purge_logs 订单物理删除墓碑
--   用途：保留已删除订单号，防止 genOrderNo() 重新生成同一个号。
--   只存最小审计信息，不存姓名/手机号/身份证/地址。
-- ------------------------------------------------------------------
CREATE TABLE `order_purge_logs` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL               COMMENT '被删除的订单 ID',
  `order_no`         VARCHAR(32)     NOT NULL               COMMENT '被删除的订单号（唯一，永不复用）',
  `status`           TINYINT         NOT NULL DEFAULT 0     COMMENT '删除时的主状态快照',
  `product_id`       INT UNSIGNED    NULL                   COMMENT '产品 ID 快照',
  `order_created_at` DATETIME        NULL                   COMMENT '订单创建时间快照',
  `purged_by`        INT UNSIGNED    NULL                   COMMENT '操作人 ID',
  `purged_by_name`   VARCHAR(50)     NULL                   COMMENT '操作人名称快照',
  `reason`           VARCHAR(255)    NULL                   COMMENT '删除原因（可选）',
  `purged_at`        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_purged_at` (`purged_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单物理删除墓碑';

-- ------------------------------------------------------------------
-- 4. order_pushes 推送记录
-- ------------------------------------------------------------------
CREATE TABLE `order_pushes` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`     BIGINT UNSIGNED NOT NULL,
  `push_no`      TINYINT         NOT NULL DEFAULT 1     COMMENT '第几次推送（本地版本号，非上游单号）',
  `api_order_id` VARCHAR(64)     NOT NULL               COMMENT '提交给上游的我方系统订单号（固定 orders.order_no，重推不变；版本号见 push_no）',
  `payload`      JSON            NULL                   COMMENT '请求快照（身份证打码）',
  `response`     JSON            NULL,
  `status`       TINYINT         NOT NULL DEFAULT 0     COMMENT '0待推 1已提交 2提交失败',
  `error_msg`    VARCHAR(255)    NULL,
  `pushed_at`    DATETIME        NULL,
  `created_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_push` (`order_id`, `push_no`),
  KEY `idx_api_order_id` (`api_order_id`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单推送记录';

-- ------------------------------------------------------------------
-- 5. order_events 订单事件（只增不改）
-- ------------------------------------------------------------------
CREATE TABLE `order_events` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`   BIGINT UNSIGNED NOT NULL,
  `type`       VARCHAR(30)     NOT NULL               COMMENT '事件类型：h5_create/push/push_fail/photo_resend/callback/callback_reject/reconcile/refund_request/refund_review/manual 等',
  `title`      VARCHAR(100)    NOT NULL               COMMENT '人话标题',
  `content`    JSON            NULL                   COMMENT '明细',
  `operator`   VARCHAR(50)     NOT NULL DEFAULT 'system' COMMENT '用户名/system/h5',
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`, `created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单事件时间线';

-- ------------------------------------------------------------------
-- 5.1 refund_requests 退款申请（C 端申请，后台审核；一单一申请）
-- ------------------------------------------------------------------
CREATE TABLE `refund_requests` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`              BIGINT UNSIGNED NOT NULL,
  `order_no`              VARCHAR(32)     NOT NULL               COMMENT '订单号快照',
  `amount`                DECIMAL(10,2)   NOT NULL DEFAULT 0     COMMENT '申请退款金额（全额）',
  `reason_code`           VARCHAR(32)     NOT NULL DEFAULT ''    COMMENT '原因分类',
  `reason_text`           VARCHAR(500)    NOT NULL DEFAULT ''    COMMENT '客户补充说明',
  `status`                TINYINT         NOT NULL DEFAULT 1     COMMENT '1待审核 2退款中 3已退款 4已拒绝 5退款失败',
  `reject_reason`         VARCHAR(255)    NULL                   COMMENT '客户可见拒绝原因',
  `admin_note`            VARCHAR(500)    NULL                   COMMENT '内部备注',
  `review_admin_id`       BIGINT UNSIGNED NULL,
  `review_admin_name`     VARCHAR(50)     NULL,
  `reviewed_at`           DATETIME        NULL,
  `refunded_at`           DATETIME        NULL,
  `refund_no`             VARCHAR(64)     NULL                   COMMENT '退款单号，重试复用',
  `gateway`               VARCHAR(20)     NULL                   COMMENT 'alipay/wxpay/epay/balance',
  `gateway_msg`           VARCHAR(500)    NULL                   COMMENT '网关返回信息',
  `refund_transaction_id` VARCHAR(64)     NULL                   COMMENT '网关退款流水号',
  `apply_ip`              VARCHAR(45)     NULL,
  `created_at`            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order` (`order_id`),
  UNIQUE KEY `uk_refund_no` (`refund_no`),
  KEY `idx_status_created` (`status`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '退款申请';

-- ------------------------------------------------------------------
-- 5.2 follow_flows 客服跟进流程
-- ------------------------------------------------------------------
CREATE TABLE `follow_flows` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`             VARCHAR(50)     NULL                   COMMENT '稳定标识',
  `name`             VARCHAR(100)    NOT NULL               COMMENT '流程名称',
  `flow_type`        VARCHAR(20)     NOT NULL DEFAULT 'main' COMMENT 'main主办理 after_sale售后 custom自定义',
  `description`      VARCHAR(500)    NULL,
  `status`           TINYINT         NOT NULL DEFAULT 0     COMMENT '0草稿 1已发布 2已归档',
  `draft_definition` JSON            NULL                   COMMENT '草稿定义',
  `current_version`  INT             NOT NULL DEFAULT 0     COMMENT '当前发布版本',
  `created_by`       BIGINT UNSIGNED NULL,
  `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status_type` (`status`, `flow_type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客服跟进流程';

-- ------------------------------------------------------------------
-- 5.2.1 follow_nodes 跟进节点库
-- ------------------------------------------------------------------
CREATE TABLE `follow_nodes` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`         VARCHAR(100)    NOT NULL,
  `node_type`     VARCHAR(20)     NOT NULL DEFAULT 'manual' COMMENT 'manual/wait/auto/condition',
  `description`   VARCHAR(500)    NULL,
  `assignee_type` VARCHAR(20)     NOT NULL DEFAULT 'order_owner',
  `assignee_id`   BIGINT UNSIGNED NULL,
  `sla_minutes`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `allow_skip`    TINYINT         NOT NULL DEFAULT 0,
  `actions`       JSON            NULL COMMENT '动作列表',
  `fields`        JSON            NULL COMMENT '表单字段',
  `wait`          JSON            NULL COMMENT '等待条件',
  `auto`          JSON            NULL COMMENT '自动节点配置',
  `status`        TINYINT         NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `created_by`    BIGINT UNSIGNED NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_type` (`status`, `node_type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '跟进节点库';

-- ------------------------------------------------------------------
-- 5.3 follow_flow_versions 跟进流程发布版本
-- ------------------------------------------------------------------
CREATE TABLE `follow_flow_versions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `flow_id`      BIGINT UNSIGNED NOT NULL,
  `version`      INT             NOT NULL,
  `definition`   JSON            NOT NULL,
  `note`         VARCHAR(255)    NULL,
  `published_by` BIGINT UNSIGNED NULL,
  `published_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_flow_version` (`flow_id`, `version`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '跟进流程发布版本';

-- ------------------------------------------------------------------
-- 5.4 order_follow_instances 订单跟进实例
-- ------------------------------------------------------------------
CREATE TABLE `order_follow_instances` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL,
  `flow_id`          BIGINT UNSIGNED NOT NULL,
  `flow_type`        VARCHAR(20)     NOT NULL DEFAULT 'main',
  `flow_version`     INT             NOT NULL,
  `current_node_key` VARCHAR(64)     NULL,
  `current_run_id`   BIGINT UNSIGNED NULL,
  `status`           TINYINT         NOT NULL DEFAULT 1     COMMENT '1运行中 2已完成 3已取消',
  `assignee_id`      BIGINT UNSIGNED NULL,
  `next_due_at`      DATETIME        NULL,
  `started_at`       DATETIME        NULL,
  `ended_at`         DATETIME        NULL,
  `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_flow` (`order_id`, `flow_id`),
  KEY `idx_status_due` (`status`, `next_due_at`),
  KEY `idx_flow_version` (`flow_id`, `flow_version`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进实例';

-- ------------------------------------------------------------------
-- 5.5 order_follow_runs 跟进节点执行/待办
-- ------------------------------------------------------------------
CREATE TABLE `order_follow_runs` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `instance_id`     BIGINT UNSIGNED NOT NULL,
  `order_id`        BIGINT UNSIGNED NOT NULL,
  `node_key`        VARCHAR(64)     NOT NULL,
  `node_title`      VARCHAR(100)    NOT NULL DEFAULT '',
  `node_type`       VARCHAR(20)     NOT NULL DEFAULT 'manual',
  `visit_no`        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `status`          TINYINT         NOT NULL DEFAULT 0     COMMENT '0待处理 1处理中 2延后处理 3已完成 4已跳过 5已取消 6执行失败',
  `assignee_id`     BIGINT UNSIGNED NULL,
  `due_at`          DATETIME        NULL,
  `next_at`         DATETIME        NULL,
  `acknowledged_at` DATETIME        NULL,
  `acknowledged_by` BIGINT UNSIGNED NULL,
  `started_at`      DATETIME        NULL,
  `completed_at`    DATETIME        NULL,
  `completed_by`    BIGINT UNSIGNED NULL,
  `skip_reason`     VARCHAR(255)    NULL,
  `force_reason`    VARCHAR(255)    NULL,
  `result`          JSON            NULL,
  `error_msg`       VARCHAR(500)    NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_instance_node_visit` (`instance_id`, `node_key`, `visit_no`),
  KEY `idx_queue` (`status`, `assignee_id`, `next_at`),
  KEY `idx_due` (`status`, `due_at`),
  KEY `idx_order` (`order_id`),
  KEY `idx_assignee` (`assignee_id`, `node_type`, `status`),
  KEY `idx_instance` (`instance_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进节点执行/待办';

-- ------------------------------------------------------------------
-- 5.6 order_follow_logs 跟进操作日志
-- ------------------------------------------------------------------
CREATE TABLE `order_follow_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `instance_id`   BIGINT UNSIGNED NOT NULL,
  `run_id`        BIGINT UNSIGNED NULL,
  `order_id`      BIGINT UNSIGNED NOT NULL,
  `node_key`      VARCHAR(64)     NOT NULL DEFAULT '',
  `action_type`   VARCHAR(30)     NOT NULL,
  `operator_id`   BIGINT UNSIGNED NULL,
  `operator_name` VARCHAR(50)     NOT NULL DEFAULT '',
  `content`       JSON            NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_run` (`run_id`, `created_at`),
  KEY `idx_order` (`order_id`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进操作日志';

-- ------------------------------------------------------------------
-- 6. blacklists 黑名单
-- ------------------------------------------------------------------
CREATE TABLE `blacklists` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`         TINYINT      NOT NULL                COMMENT '1手机号(明文) 2身份证(哈希) 3IP',
  `value`        VARCHAR(64)  NOT NULL                COMMENT '手机号/IP明文或身份证HMAC',
  `value_masked` VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '打码展示',
  `reason`       VARCHAR(255) NULL,
  `operator`     VARCHAR(50)  NOT NULL DEFAULT ''     COMMENT '操作管理员',
  `status`       TINYINT      NOT NULL DEFAULT 1      COMMENT '1生效 0已解除',
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_type_value` (`type`, `value`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '黑名单';

-- ------------------------------------------------------------------
-- 7. channels 渠道
-- ------------------------------------------------------------------
CREATE TABLE `channels` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`           VARCHAR(30)  NOT NULL                COMMENT '适配器代码（同适配器可多账户）',
  `callback_token` VARCHAR(64)  NULL                    COMMENT '回调路径标识，每账户唯一',
  `name`           VARCHAR(50)  NOT NULL                COMMENT '账户名称，如「卡业联盟-主账户」',
  `credentials`    JSON         NULL                    COMMENT '对接凭证（按适配器 schema 存，如 app_id/api_key/base_url）',
  `status`         TINYINT      NOT NULL DEFAULT 1,
  `auto_publish`   TINYINT      NOT NULL DEFAULT 0     COMMENT '自动上架：1开启 0关闭',
  `auto_restore`   TINYINT      NOT NULL DEFAULT 0     COMMENT '自动恢复上架：1开启 0关闭（需 auto_publish=1）',
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_callback_token` (`callback_token`),
  KEY `idx_code` (`code`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '上游渠道账户（一个适配器可配多个账户）';

-- ------------------------------------------------------------------
-- 8. channel_logs 渠道日志（30天清理）
-- ------------------------------------------------------------------
CREATE TABLE `channel_logs` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id` INT UNSIGNED    NULL,
  `direction`  TINYINT         NOT NULL               COMMENT '1出站 2入站回调',
  `api_path`   VARCHAR(100)    NOT NULL DEFAULT '',
  `request`    JSON            NULL,
  `response`   JSON            NULL,
  `cost_ms`    INT             NULL,
  `source_ip`  VARCHAR(45)     NULL,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_channel_created` (`channel_id`, `created_at`),
  KEY `idx_created` (`created_at`),
  KEY `idx_direction_created` (`direction`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '渠道日志';

-- ------------------------------------------------------------------
-- 8.4.1 channel_log_debug 渠道日志调试原文（加密、24 小时自动过期）
-- ------------------------------------------------------------------
CREATE TABLE `channel_log_debug` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `log_id`       BIGINT UNSIGNED NOT NULL               COMMENT '对应 channel_logs.id',
  `channel_id`   INT UNSIGNED    NULL                   COMMENT '渠道账户 ID（空=支付/物流等公共回调）',
  `api_path`     VARCHAR(100)    NOT NULL DEFAULT '',
  `request_enc`  MEDIUMTEXT      NULL                   COMMENT 'AES-256-GCM 加密的原始请求',
  `response_enc` MEDIUMTEXT      NULL                   COMMENT 'AES-256-GCM 加密的原始响应',
  `expires_at`   DATETIME        NOT NULL               COMMENT '过期时间（24小时）',
  `created_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_log_id` (`log_id`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '渠道日志受控调试原文';

-- ------------------------------------------------------------------
-- 8.5 audit_logs 系统操作日志（后台操作 / 登录 / 支付 / 风控）
-- ------------------------------------------------------------------
CREATE TABLE `audit_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category`    VARCHAR(20)     NOT NULL DEFAULT 'system'  COMMENT '分类：auth/admin/order/product/customer/follow/channel/pay/risk/setting/openapi/system 等',
  `action`      VARCHAR(50)     NOT NULL DEFAULT ''        COMMENT '动作标识，如 order.push',
  `title`       VARCHAR(100)    NOT NULL DEFAULT ''        COMMENT '人类可读标题，如「推送订单到上游」',
  `detail`      JSON            NULL                       COMMENT '明细（变更前后值等）',
  `admin_id`    INT UNSIGNED    NULL                       COMMENT '操作管理员 ID（0/空=系统）',
  `admin_name`  VARCHAR(50)     NULL                       COMMENT '操作人名字快照',
  `target_type` VARCHAR(20)     NULL                       COMMENT '对象类型：order/product/channel/...',
  `target_id`   BIGINT          NULL                       COMMENT '对象 ID',
  `order_no`    VARCHAR(32)     NULL                       COMMENT '关联订单号（便于按单追查）',
  `ip`          VARCHAR(45)     NULL,
  `ua`          VARCHAR(255)    NULL,
  `level`       TINYINT         NOT NULL DEFAULT 1         COMMENT '1信息 2警告 3错误',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cat_created` (`category`, `created_at`),
  KEY `idx_admin` (`admin_id`, `created_at`),
  KEY `idx_target` (`target_type`, `target_id`),
  KEY `idx_order_no` (`order_no`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '系统操作日志';

-- ------------------------------------------------------------------
-- 8.6 apizes_logs ApiZes 第三方接口调用日志（在网/三要素/短信/物流）
-- ------------------------------------------------------------------
CREATE TABLE `apizes_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `api`         VARCHAR(40)     NOT NULL DEFAULT ''    COMMENT '接口标识：real_online/real_three/send_sms/express/balance',
  `api_path`    VARCHAR(100)    NOT NULL DEFAULT ''    COMMENT '实际请求路径',
  `scene`       VARCHAR(40)     NOT NULL DEFAULT ''    COMMENT '调用场景：verify/order_query/setting_test',
  `request`     JSON            NULL                   COMMENT '请求参数（手机号/身份证已打码）',
  `response`    JSON            NULL                   COMMENT '响应原文',
  `ok`          TINYINT         NOT NULL DEFAULT 0     COMMENT '1成功 0失败',
  `http_code`   INT             NULL,
  `cost_ms`     INT             NULL,
  `points`      DECIMAL(10,2)   NOT NULL DEFAULT 0     COMMENT '消耗积分（按接口定价估算）',
  `error_msg`   VARCHAR(255)    NULL,
  `order_id`    BIGINT UNSIGNED NULL                   COMMENT '关联 orders.id（订单页查询时）',
  `operator`    VARCHAR(50)     NULL                   COMMENT '操作人（后台查询）/system/h5',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_api_created` (`api`, `created_at`),
  KEY `idx_scene_created` (`scene`, `created_at`),
  KEY `idx_ok` (`ok`, `created_at`),
  KEY `idx_order` (`order_id`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = 'ApiZes 接口调用日志';

-- ------------------------------------------------------------------
-- ------------------------------------------------------------------
-- 8.7 cleanup_logs 数据清理日志（日志/图片/孤儿文件，通用）
-- ------------------------------------------------------------------
CREATE TABLE `cleanup_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mode`        TINYINT         NOT NULL DEFAULT 1     COMMENT '1手动 2定时',
  `scope`       VARCHAR(30)     NOT NULL DEFAULT ''    COMMENT 'logs/photo/orphan/all',
  `operator`    VARCHAR(50)     NOT NULL DEFAULT ''    COMMENT '操作人（定时为 system）',
  `policy`      JSON            NULL                   COMMENT '本次策略快照',
  `details`     JSON            NULL                   COMMENT '各类型明细 {channel_logs:125,...}',
  `deleted`     INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '总删除数',
  `freed_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0     COMMENT '释放字节（图片用）',
  `failed`      INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '失败数',
  `status`      TINYINT         NOT NULL DEFAULT 1     COMMENT '1成功 2部分失败 3失败',
  `error_msg`   VARCHAR(500)    NULL                   COMMENT '失败原因（status=3 或 2 时有值）',
  `cost_ms`     INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '耗时毫秒',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '执行时间',
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_scope_created` (`scope`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '数据清理日志';

-- ------------------------------------------------------------------
-- 8.8 risk_hits 风控命中记录
-- ------------------------------------------------------------------
CREATE TABLE `risk_hits` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rule_id`         VARCHAR(32)     NOT NULL DEFAULT ''  COMMENT '规则 id（order_limit_rules.rules[].id）',
  `rule_name`       VARCHAR(50)     NOT NULL DEFAULT ''  COMMENT '规则名快照（规则改名不影响历史）',
  `dimension`       VARCHAR(20)     NOT NULL DEFAULT ''  COMMENT 'phone/idcard/ip/name/address/product',
  `dimension_value` VARCHAR(100)    NOT NULL DEFAULT ''  COMMENT '命中值（已脱敏）',
  `hit_count`       INT UNSIGNED    NOT NULL DEFAULT 0   COMMENT '命中时的实际计数',
  `threshold`       INT UNSIGNED    NOT NULL DEFAULT 0   COMMENT '规则阈值快照',
  `action`          TINYINT         NOT NULL DEFAULT 1   COMMENT '1拒绝 2人机验证 3短信 4仅记录',
  `order_id`        BIGINT UNSIGNED NULL                 COMMENT '最终下单成功时回填',
  `order_no`        VARCHAR(32)     NULL                 COMMENT '订单号快照',
  `ip`              VARCHAR(45)     NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rule_created` (`rule_id`, `created_at`),
  KEY `idx_dim_created` (`dimension`, `dimension_value`, `created_at`),
  KEY `idx_created` (`created_at`),
  KEY `idx_action_created` (`action`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '风控命中记录';

-- ------------------------------------------------------------------
-- 8.9 notifications 通知事件实例（一条事件一行，不分收件人）
-- ------------------------------------------------------------------
CREATE TABLE `notifications` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event`      VARCHAR(40)  NOT NULL DEFAULT ''  COMMENT '事件类型 order.created 等',
  `title`      VARCHAR(200) NOT NULL DEFAULT '',
  `content`    TEXT         NULL     COMMENT '正文（纯文本/markdown）',
  `payload`    JSON         NULL     COMMENT '原始事件数据（供排查/重发）',
  `ref_type`   VARCHAR(20)  NULL     COMMENT '关联对象 order/product/channel',
  `ref_id`     BIGINT UNSIGNED NULL,
  `order_no`   VARCHAR(32)  NULL     COMMENT '冗余，便于按单追查',
  `owner_id`   INT UNSIGNED NULL     COMMENT '归属用户（订单为 promo_user_id），用于数据隔离',
  `level`      TINYINT      NOT NULL DEFAULT 1   COMMENT '1普通 2重要 3紧急',
  `dispatch`   TINYINT      NOT NULL DEFAULT 0   COMMENT '0待发 1发送中 2全成功 3部分失败 4全失败 5已忽略',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_event_created` (`event`, `created_at`),
  KEY `idx_owner_created` (`owner_id`, `created_at`),
  KEY `idx_dispatch_created` (`dispatch`, `created_at`),
  KEY `idx_ref` (`ref_type`, `ref_id`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '通知事件实例';

-- ------------------------------------------------------------------
-- 8.10 notification_deliveries 通知投递明细（一行 = 一个投递目标）
-- ------------------------------------------------------------------
CREATE TABLE `notification_deliveries` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `notification_id` BIGINT UNSIGNED NOT NULL,
  `admin_id`        INT UNSIGNED NULL            COMMENT '站内信收件人；共享通道为 NULL',
  `channel`         VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'site站内信/webhook/mail邮件/wecom_app企业微信应用',
  `target_id`       VARCHAR(48)  NULL            COMMENT '通道目标 id；site 为收件人 admin_id',
  `target`          VARCHAR(500) NOT NULL DEFAULT '' COMMENT '实际地址（webhook url / 邮箱），已脱敏',
  `status`          TINYINT      NOT NULL DEFAULT 0 COMMENT '0待发 1成功 2失败',
  `attempts`        TINYINT      NOT NULL DEFAULT 0 COMMENT '已尝试次数',
  `http_code`       SMALLINT     NULL,
  `response`        VARCHAR(500) NULL            COMMENT '响应片段',
  `error_msg`       VARCHAR(255) NULL,
  `next_retry_at`   DATETIME     NULL            COMMENT '下次重试时间（指数退避）',
  `sent_at`         DATETIME     NULL,
  `is_read`         TINYINT      NOT NULL DEFAULT 0 COMMENT '站内信已读',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notification` (`notification_id`),
  KEY `idx_retry` (`status`, `next_retry_at`),
  KEY `idx_admin_read` (`admin_id`, `is_read`, `created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '通知投递明细';

-- ------------------------------------------------------------------
-- 8.11 wecom_events 企业微信回调事件（幂等落库）
-- ------------------------------------------------------------------
CREATE TABLE `wecom_events` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_key`       VARCHAR(64)     NOT NULL                COMMENT '幂等键（MsgId/事件唯一标识）',
  `event_type`      VARCHAR(50)     NOT NULL                COMMENT 'change_external_contact 等',
  `change_type`     VARCHAR(50)     NULL                    COMMENT 'add_external_contact/del_external_contact 等',
  `external_userid` VARCHAR(64)     NULL,
  `userid`          VARCHAR(64)     NULL,
  `state`           VARCHAR(64)     NULL,
  `raw`             JSON            NULL                    COMMENT '解密后的明文事件',
  `processed`       TINYINT         NOT NULL DEFAULT 0      COMMENT '0待处理 1成功 2失败',
  `error`           VARCHAR(500)    NULL,
  `created_at`      DATETIME        NOT NULL,
  `processed_at`    DATETIME        NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_event_key` (`event_key`),
  KEY `idx_external` (`external_userid`),
  KEY `idx_processed` (`processed`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信回调事件';

-- ------------------------------------------------------------------
-- 8.12 wecom_messages 企业微信应用消息发送记录
-- ------------------------------------------------------------------
CREATE TABLE `wecom_messages` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `msgid`      VARCHAR(100)    NULL,
  `admin_id`   INT UNSIGNED    NOT NULL,
  `event`      VARCHAR(50)     NOT NULL,
  `title`      VARCHAR(200)    NOT NULL,
  `content`    TEXT            NULL,
  `link`       VARCHAR(500)    NULL,
  `status`     TINYINT         NOT NULL DEFAULT 0      COMMENT '0待发 1成功 2失败',
  `attempts`   TINYINT         NOT NULL DEFAULT 0,
  `error`      VARCHAR(500)    NULL,
  `created_at` DATETIME        NOT NULL,
  `sent_at`    DATETIME        NULL,
  PRIMARY KEY (`id`),
  KEY `idx_admin` (`admin_id`, `created_at`),
  KEY `idx_status` (`status`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信应用消息记录';

-- ------------------------------------------------------------------
-- 8.13 customers 客户档案（企业微信外部联系人）
-- ------------------------------------------------------------------
CREATE TABLE `customers` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `corp_id`          VARCHAR(64)     NOT NULL DEFAULT '',
  `external_userid`  VARCHAR(64)     NULL,
  `unionid`          VARCHAR(64)     NULL,
  `name`             VARCHAR(100)    NOT NULL DEFAULT '',
  `avatar`           VARCHAR(500)    NULL,
  `gender`           TINYINT         NOT NULL DEFAULT 0      COMMENT '0未知 1男 2女',
  `staff_remark`     VARCHAR(100)    NULL                    COMMENT '员工在企微的备注名',
  `primary_phone`    VARCHAR(20)     NULL,
  `age`              TINYINT         NULL,
  `service_admin_id` INT UNSIGNED    NULL                    COMMENT '服务人 admin_id',
  `promo_admin_id`   INT UNSIGNED    NULL                    COMMENT '推广人 admin_id',
  `source_channel_id` INT UNSIGNED   NULL,
  `source_state`     VARCHAR(64)     NULL,
  `source_type`      VARCHAR(20)     NULL                    COMMENT '客户来源 contact_way/manual/import（历史 order 保留兼容）',
  `status`           TINYINT         NOT NULL DEFAULT 1      COMMENT '1正常 2已删除 3已合并 4已停用',
  `remark`           VARCHAR(500)    NULL,
  `wecom_added_at`   DATETIME        NULL,
  `last_active_at`   DATETIME        NULL,
  `order_count`      INT UNSIGNED    NOT NULL DEFAULT 0,
  `order_amount`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `order_commission` DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `last_order_at`    DATETIME        NULL,
  `created_at`       DATETIME        NOT NULL,
  `updated_at`       DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_corp_external` (`corp_id`, `external_userid`),
  KEY `idx_phone` (`primary_phone`),
  KEY `idx_service` (`service_admin_id`, `last_order_at`),
  KEY `idx_promo` (`promo_admin_id`, `last_order_at`),
  KEY `idx_channel` (`source_channel_id`),
  KEY `idx_status_added` (`status`, `wecom_added_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户档案（企业微信外部联系人）';

-- ------------------------------------------------------------------
-- 8.14 customer_staff 客户-员工关系
-- ------------------------------------------------------------------
CREATE TABLE `customer_staff` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id`   BIGINT UNSIGNED NOT NULL,
  `admin_id`      INT UNSIGNED    NOT NULL,
  `relation_type` VARCHAR(20)     NOT NULL                COMMENT 'adder/service/collaborator',
  `is_primary`    TINYINT         NOT NULL DEFAULT 0,
  `added_at`      DATETIME        NOT NULL,
  `deleted_at`    DATETIME        NULL,
  `status`        TINYINT         NOT NULL DEFAULT 1      COMMENT '1正常 0已删除',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_admin` (`customer_id`, `admin_id`),
  KEY `idx_admin_status` (`admin_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户-员工关系';

-- ------------------------------------------------------------------
-- 8.15 customer_phones 客户手机号
-- ------------------------------------------------------------------
CREATE TABLE `customer_phones` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id`      BIGINT UNSIGNED NOT NULL,
  `phone`            VARCHAR(20)     NOT NULL,
  `phone_normalized` VARCHAR(20)     NOT NULL,
  `source`           VARCHAR(20)     NOT NULL                COMMENT 'manual/order/remark/link',
  `is_primary`       TINYINT         NOT NULL DEFAULT 0,
  `verified_at`      DATETIME        NULL                    COMMENT '预留字段（当前未使用）',
  `created_at`       DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_phone` (`customer_id`, `phone_normalized`),
  KEY `idx_phone_norm` (`phone_normalized`),
  KEY `idx_customer` (`customer_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户手机号';

-- ------------------------------------------------------------------
-- 8.16 customer_notes 客户跟进备注
-- ------------------------------------------------------------------
CREATE TABLE `customer_notes` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `admin_id`    INT UNSIGNED    NULL,
  `content`     TEXT            NOT NULL,
  `source`      VARCHAR(20)     NOT NULL DEFAULT 'admin'  COMMENT 'admin/sidebar',
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_customer` (`customer_id`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户备注';

-- ------------------------------------------------------------------
-- 8.17 customer_tags 客户标签（本地标签）
-- ------------------------------------------------------------------
CREATE TABLE `customer_tags` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `tag`         VARCHAR(50)     NOT NULL,
  `tag_type`    VARCHAR(20)     NOT NULL DEFAULT 'manual'  COMMENT 'manual/auto/wecom',
  `color`       VARCHAR(20)     NULL                    COMMENT '预留字段（当前未使用）',
  `created_by`  INT UNSIGNED    NULL,
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_tag` (`customer_id`, `tag`),
  KEY `idx_tag` (`tag`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户标签';

-- ------------------------------------------------------------------
-- 8.18 wecom_tag_map 企微标签映射（标签定义同步与本地标签映射）
-- ------------------------------------------------------------------
CREATE TABLE `wecom_tag_map` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wecom_tag_id` VARCHAR(64)    NOT NULL,
  `local_tag`    VARCHAR(50)    NOT NULL,
  `status`       TINYINT        NOT NULL DEFAULT 1,
  `synced_at`    DATETIME       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wecom_tag` (`wecom_tag_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信标签映射';

-- ------------------------------------------------------------------
-- 8.19 wecom_contact_ways 客户联系活码
-- ------------------------------------------------------------------
CREATE TABLE `wecom_contact_ways` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`    INT UNSIGNED    NOT NULL,
  `shop_code`   VARCHAR(16)     NOT NULL,
  `channel_id`  INT UNSIGNED    NULL,
  `state_short` VARCHAR(32)     NOT NULL,
  `config_id`   VARCHAR(100)    NULL,
  `qr_code`     VARCHAR(500)    NULL,
  `name`        VARCHAR(100)    NULL,
  `type`        TINYINT         NOT NULL DEFAULT 1,
  `status`      TINYINT         NOT NULL DEFAULT 1,
  `add_count`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL,
  `updated_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_state` (`state_short`),
  KEY `idx_admin` (`admin_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信联系我活码';

-- ------------------------------------------------------------------
-- 8.19 wecom_link_tokens 客户专属下单链接
-- ------------------------------------------------------------------
CREATE TABLE `wecom_link_tokens` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token_hash`  CHAR(64)        NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `admin_id`    INT UNSIGNED    NOT NULL,
  `shop_code`   VARCHAR(16)     NOT NULL,
  `product_id`  INT UNSIGNED    NULL                    COMMENT '生成链接时指定的产品 ID（用于链接路径）',
  `expires_at`  DATETIME        NOT NULL,
  `used_count`  INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '链接打开次数（打开即累加）',
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_token_hash` (`token_hash`),
  KEY `idx_customer` (`customer_id`, `expires_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户专属下单链接 token';

-- ------------------------------------------------------------------
-- 8.20 logistics_subscriptions 物流轨迹订阅（聚美智数）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `logistics_subscriptions` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `express_no`            VARCHAR(50)     NOT NULL               COMMENT '运单号',
  `express_code`          VARCHAR(20)     NULL                   COMMENT '快递公司编码，如 JD/YTO',
  `express_company`       VARCHAR(50)     NULL                   COMMENT '快递公司名称',
  `logo`                  VARCHAR(255)    NULL                   COMMENT '快递公司 logo（手动查询缓存）',
  `task_no`               VARCHAR(64)     NULL                   COMMENT '聚美订阅任务号',
  `status`                TINYINT         NOT NULL DEFAULT 0     COMMENT '0待订阅 1已订阅 2订阅失败 3已签收/终态 4仅收到回调',
  `mobile_masked`         VARCHAR(20)     NULL                   COMMENT '订阅手机号（打码）',
  `logistics_status`      VARCHAR(30)     NULL                   COMMENT '物流主状态',
  `logistics_status_desc` VARCHAR(100)    NULL                   COMMENT '物流状态描述',
  `sub_status`            VARCHAR(30)     NULL                   COMMENT '物流子状态',
  `details`               JSON            NULL                   COMMENT '完整物流轨迹（时间/描述/状态）',
  `callback_count`        INT UNSIGNED    NOT NULL DEFAULT 0     COMMENT '回调次数',
  `subscribed_at`         DATETIME        NULL,
  `last_callback_at`      DATETIME        NULL,
  `last_event_at`         DATETIME        NULL,
  `error_msg`             VARCHAR(255)    NULL,
  `first_order_id`        BIGINT UNSIGNED NULL                   COMMENT '首次触发的订单 ID',
  `created_at`            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_express_no` (`express_no`),
  KEY `idx_status` (`status`),
  KEY `idx_last_callback` (`last_callback_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '物流轨迹订阅';

-- ------------------------------------------------------------------
-- 8.21 open_api_clients 开放 API 应用（下游同行接入）
--    独立于销售渠道管理；创建时自动生成一条关联销售渠道用于订单归因/统计
-- ------------------------------------------------------------------
CREATE TABLE `open_api_clients` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`               VARCHAR(50)     NOT NULL               COMMENT '开放 API 应用名称（下游同行名称）',
  `sales_channel_id`   INT UNSIGNED    NULL                   COMMENT '关联销售渠道 ID（自动创建，用于订单归因统计）',
  `api_key`            VARCHAR(32)     NOT NULL               COMMENT 'AppKey',
  `api_secret_cipher`  VARCHAR(512)    NOT NULL               COMMENT 'AppSecret 密文',
  `api_enabled`        TINYINT         NOT NULL DEFAULT 1     COMMENT '是否启用 API',
  `api_scopes`         VARCHAR(500)    NULL                   COMMENT '接口权限范围 JSON',
  `api_allowed_ips`    VARCHAR(500)    NULL                   COMMENT 'IP 白名单',
  `api_order_callback_url`   VARCHAR(255) NULL                COMMENT '订单回调地址',
  `api_product_callback_url` VARCHAR(255) NULL                COMMENT '商品上下架回调地址',
  `api_rate_limit`     INT UNSIGNED    NOT NULL DEFAULT 120   COMMENT '每分钟请求上限',
  `api_photo_mode`     VARCHAR(10)     NOT NULL DEFAULT 'transfer' COMMENT '照片处理 transfer转存/direct直接存URL',
  `api_balance`        DECIMAL(12,2)   NOT NULL DEFAULT 0     COMMENT '预充值余额',
  `api_last_used_at`   DATETIME        NULL                   COMMENT '最近调用时间',
  `remark`             VARCHAR(255)    NULL,
  `created_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_api_key` (`api_key`),
  UNIQUE KEY `uk_sales_channel` (`sales_channel_id`),
  KEY `idx_enabled` (`api_enabled`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用（下游同行接入）';

-- ------------------------------------------------------------------
-- 8.22 open_api_logs 开放 API 入站请求 / 出站回调日志
-- ------------------------------------------------------------------
CREATE TABLE `open_api_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`     BIGINT UNSIGNED NULL,
  `direction`     TINYINT         NOT NULL DEFAULT 1      COMMENT '1入站请求 2出站回调',
  `endpoint`      VARCHAR(120)    NOT NULL DEFAULT '',
  `method`        VARCHAR(10)     NOT NULL DEFAULT 'POST',
  `request_id`    VARCHAR(64)     NULL,
  `request_body`  MEDIUMTEXT      NULL,
  `response_body` TEXT            NULL,
  `http_code`     INT             NULL,
  `cost_ms`       INT             NULL,
  `ip`            VARCHAR(45)     NULL,
  `status`        TINYINT         NOT NULL DEFAULT 1      COMMENT '1成功 0失败',
  `error_msg`     VARCHAR(255)    NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_direction_created` (`direction`, `created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 调用日志';

-- ------------------------------------------------------------------
-- 8.23 open_api_callbacks 开放 API 回调队列（订单 / 商品）
-- ------------------------------------------------------------------
CREATE TABLE `open_api_callbacks` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `event_type`     VARCHAR(20)     NOT NULL               COMMENT 'order/product',
  `event_code`     VARCHAR(40)     NOT NULL               COMMENT 'order.updated/product.status_changed',
  `biz_id`         BIGINT UNSIGNED NULL                   COMMENT '订单ID/产品ID',
  `api_order_id`   VARCHAR(64)     NULL                   COMMENT '下游订单号',
  `url`            VARCHAR(255)    NULL,
  `payload`        MEDIUMTEXT      NOT NULL,
  `status`         TINYINT         NOT NULL DEFAULT 0     COMMENT '0待发送 1成功 2失败',
  `attempts`       INT UNSIGNED    NOT NULL DEFAULT 0,
  `next_retry_at`  DATETIME        NULL,
  `last_http_code` INT             NULL,
  `last_error`     VARCHAR(255)    NULL,
  `response_body`  TEXT            NULL,
  `delivered_at`   DATETIME        NULL                   COMMENT '首次送达时间（保留字段；当前以 status=1 + updated_at 表示）',
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_next` (`status`, `next_retry_at`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_biz` (`event_type`, `biz_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 回调队列';

-- ------------------------------------------------------------------
-- 8.24 open_api_product_prices 开放 API 应用专属价格/佣金
-- ------------------------------------------------------------------
CREATE TABLE `open_api_product_prices` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `product_id`     INT UNSIGNED    NOT NULL,
  `api_price`      DECIMAL(10,2)   NULL                   COMMENT '应用专属API价格，NULL回退产品级',
  `api_commission` DECIMAL(10,2)   NULL                   COMMENT '应用专属API佣金，NULL回退产品级',
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_client_product` (`client_id`, `product_id`),
  KEY `idx_product` (`product_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用专属产品价格/佣金';

-- ------------------------------------------------------------------
-- 8.25 open_api_balance_logs 开放 API 应用余额流水
-- ------------------------------------------------------------------
CREATE TABLE `open_api_balance_logs` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `type`           VARCHAR(20)     NOT NULL               COMMENT 'recharge/order_deduct/order_refund/manual_adjust',
  `order_id`       BIGINT UNSIGNED NULL,
  `order_no`       VARCHAR(32)     NULL,
  `amount`         DECIMAL(12,2)   NOT NULL,
  `balance_before` DECIMAL(12,2)   NOT NULL,
  `balance_after`  DECIMAL(12,2)   NOT NULL,
  `operator_id`    INT UNSIGNED    NULL,
  `operator_name`  VARCHAR(50)     NULL,
  `remark`         VARCHAR(255)    NULL,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_order_type` (`order_id`, `type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用余额流水';

-- ------------------------------------------------------------------
-- 9. verify_records 验证记录（短信验证码 / 三要素核验）
-- ------------------------------------------------------------------
CREATE TABLE `verify_records` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`       TINYINT         NOT NULL               COMMENT '1短信验证码 2三要素核验',
  `mobile`     VARCHAR(20)     NOT NULL DEFAULT ''    COMMENT '手机号（明文）',
  `target`     VARCHAR(200)    NOT NULL DEFAULT ''    COMMENT '被验证对象（三要素=姓名+证件哈希）',
  `code`       VARCHAR(10)     NULL                   COMMENT '验证码（仅短信类型）',
  `result`     TINYINT         NULL                   COMMENT '短信：NULL待验证 1通过 0失败/过期；三要素：1通过 0未通过',
  `cost`       DECIMAL(10,4)   NOT NULL DEFAULT 0     COMMENT '接口消耗积分',
  `biz_id`     VARCHAR(64)     NULL                   COMMENT '上游 bizId',
  `raw`        JSON            NULL                   COMMENT '上游原始响应',
  `ip`         VARCHAR(45)     NULL,
  `expire_at`  DATETIME        NULL                   COMMENT '验证码过期时间',
  `used_at`    DATETIME        NULL                   COMMENT '核销时间（一次性）',
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mobile_type` (`mobile`, `type`, `created_at`),
  KEY `idx_type_ip_created` (`type`, `ip`, `created_at`),
  KEY `idx_created` (`created_at`),
  KEY `idx_expire` (`expire_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '验证记录';

-- ------------------------------------------------------------------
-- 10. settings 系统设置 KV
-- ------------------------------------------------------------------
CREATE TABLE `settings` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `s_key`      VARCHAR(50)  NOT NULL,
  `s_value`    TEXT         NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_key` (`s_key`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '系统设置';

-- ------------------------------------------------------------------
-- 11. visit_daily_stats C 端页面访问日聚合
-- ------------------------------------------------------------------
CREATE TABLE `visit_daily_stats` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date`        DATE            NOT NULL                COMMENT '统计日期（Asia/Shanghai）',
  `dimension_type`   VARCHAR(16)     NOT NULL                COMMENT 'total/product/shop_user/channel',
  `dimension_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0      COMMENT 'total=0；其余为产品/推广用户/销售渠道 ID',
  `home_pv`          INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '首页访问次数',
  `product_pv`       INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '产品详情页访问次数',
  `order_pv`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '下单页访问次数',
  `pay_pv`           INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '支付页访问次数',
  `result_pv`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '结果页访问次数',
  `home_to_product`  INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '首页→产品详情',
  `product_to_order` INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '产品详情→下单页',
  `order_to_pay`     INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '下单页→支付页',
  `order_to_result`  INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '下单页→结果页（免费单直达）',
  `pay_to_result`    INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '支付页→结果页',
  `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_date_dim` (`stat_date`, `dimension_type`, `dimension_id`),
  KEY `idx_type_date` (`dimension_type`, `stat_date`),
  KEY `idx_type_dim_date` (`dimension_type`, `dimension_id`, `stat_date`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = 'C 端页面访问日聚合统计';

-- ------------------------------------------------------------------
-- 初始数据
-- ------------------------------------------------------------------
-- 默认管理员 admin：此处为不可登录的随机占位密码，安装向导会覆盖为实际密码
-- （手工导入 SQL 时请用安装向导或自行 UPDATE password_hash，不要保留默认口令）
INSERT INTO `admins` (`username`, `password_hash`, `name`, `is_super`) VALUES
('admin', '$2y$10$j.k1EFR0oygTOXZCLZ8n6..TTRZ6rB8J6288LMjyiR5ogd7l7gS5K', '超级管理员', 1);

-- 默认配置
INSERT INTO `settings` (`s_key`, `s_value`) VALUES
('order_limit_rules', '{"enabled":true,"phone_per_day":3,"idcard_per_day":2,"ip_per_hour":5,"ip_per_day":10}'),
('site_name', '"HaoTeam OMS"'),
('openapi_doc_password', '"HaoTeam2026"'),
-- 系统默认 logo（可后台替换；文件在 public/storage/brand/logo.png）
('site_logo', '"\/storage\/brand\/logo.png"'),
-- 办理材料示例图（三照全站统一；custom 是自定义照片的系统默认）
-- 文件在 public/storage/brand/demo/，后台「系统设置 → 基础信息」可替换
('photo_demo', '{"front":"\/storage\/brand\/demo\/idcard-front.jpg","back":"\/storage\/brand\/demo\/idcard-back.jpg","hand":"\/storage\/brand\/demo\/idcard-hand.jpg","custom":""}'),
-- 海报底图与二维码位置（坐标用 0-1 比例，换底图不用改代码）
('poster_config', '{"shop_bg":"\/storage\/poster\/shop-default.png","product_bg":"\/storage\/poster\/product-default.png","shop_qr":{"x":0.262,"y":0.146,"w":0.480,"h":0.350},"product_qr":{"x":0.011,"y":0.742,"w":0.354,"h":0.250},"product_img":{"x":0,"y":0,"w":1,"h":0.7273}}'),
('site_contact', '""'),
-- ICP 备案号（登录页与后台页脚展示，点击跳工信部备案系统；留空不显示）
('site_icp', '""'),
-- 登录防护 + 人机验证（默认 PoW 无感：零配置、零成本）
('login_protect', '{"enabled":true,"captcha_provider":"pow","max_fail":5,"lock_minutes":15,"captcha_after":3,"ip_max_fail":20,"providers":{"geetest":{"captcha_id":"","captcha_key":""},"aliyun":{"access_key_id":"","access_key_secret":"","scene_id":"","prefix":"","endpoint":"captcha.cn-shanghai.aliyuncs.com"},"tencent":{"captcha_app_id":"","app_secret_key":"","secret_id":"","secret_key":""},"pow":{"difficulty":4},"gd":{"length":4,"ttl":60}}}'),
-- 图片存储（默认本地磁盘；可切阿里云 OSS / 腾讯云 COS / 七牛 Kodo）
('storage_config', '{"driver":"local","providers":{"aliyun":{"access_key_id":"","access_key_secret":"","bucket":"","region":"cn-hangzhou","endpoint":"oss-cn-hangzhou.aliyuncs.com","cdn_domain":"","prefix":"haoteamoms/"},"tencent":{"secret_id":"","secret_key":"","bucket":"","region":"ap-guangzhou","cdn_domain":"","prefix":"haoteamoms/"},"qiniu":{"access_key":"","secret_key":"","bucket":"","domain":"","prefix":"haoteamoms/"}}}'),
-- 数据清理策略（全部时间可配；默认值均为保守值）
('cleanup_config', '{"auto_enabled":false,"batch_limit":500,"policies":{"channel_logs":{"days":30,"enabled":true},"audit_logs":{"days":180,"enabled":true},"apizes_logs":{"days":90,"enabled":true},"order_events":{"days":365,"enabled":true},"order_pushes":{"days":365,"enabled":true},"verify_records":{"days":7,"enabled":true},"cleanup_logs":{"days":180,"enabled":true}},"photo":{"enabled":false,"retain_days":90,"keep_failed_push":true},"orphan":{"enabled":false,"retain_days":7}}'),
('apizes_config', '{"enabled":false,"base_url":"","uid":"","secret_key":""}'),
('pay_config', '{"alipay":{"enabled":false},"wxpay":{"enabled":false},"epay":{"enabled":false}}');

SET FOREIGN_KEY_CHECKS = 1;
