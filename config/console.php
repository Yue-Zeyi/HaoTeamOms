<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'order:reconcile' => \app\command\OrderReconcile::class,
        'log:clean' => \app\command\ChannelLogClean::class,
        'photo:clean' => \app\command\PhotoCleanCommand::class,
    ],
];
