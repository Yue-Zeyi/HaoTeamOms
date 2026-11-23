<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'order:reconcile' => \app\command\OrderReconcile::class,
        'data:clean' => \app\command\DataClean::class,
        'notify:dispatch' => \app\command\NotifyDispatch::class,
        'notify:report' => \app\command\NotifyReport::class,
        'product:offline' => \app\command\ProductOffline::class,
    ],
];
