<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'data:clean' => \app\command\DataClean::class,
        'export:run' => \app\command\ExportRun::class,
        'openapi:push' => \app\command\OpenApiPush::class,
        'openapi:dispatch' => \app\command\OpenApiDispatch::class,
        'notify:dispatch' => \app\command\NotifyDispatch::class,
        'order:close' => \app\command\OrderClose::class,
        'schedule:run' => \app\command\ScheduleRun::class,
        'notify:report' => \app\command\NotifyReport::class,
        'product:offline' => \app\command\ProductOffline::class,
        'product:sync' => \app\command\ProductSync::class,
        'product:sync-run' => \app\command\ProductSyncRun::class,
        'product:import-run' => \app\command\ProductImportRun::class,
        'haomazhijia:clean-detail' => \app\command\HaomazhijiaCleanDetail::class,
        'logistics:subscribe' => \app\command\LogisticsSubscribe::class,
        'follow:tick' => \app\command\FollowTick::class,
        'follow:backfill' => \app\command\FollowBackfill::class,
        'license:activate' => \app\command\LicenseActivate::class,
        'license:heartbeat' => \app\command\LicenseHeartbeat::class,
        'wecom:sync-contacts' => \app\command\WecomSyncContacts::class,
        'wecom:retry-events' => \app\command\WecomRetryEvents::class,
    ],
];
