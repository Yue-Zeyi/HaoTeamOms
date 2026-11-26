<?php
// 全局中间件定义文件
return [
    // 跨域（前后端分离 + 上游回调必需）
    \app\middleware\Cors::class,
    // 在线更新维护锁（只拦 C 端业务接口）
    \app\middleware\UpdateGate::class,
    // 管理端 SPA 托管（/manage/* history 路由 fallback）
    \app\middleware\AdminSpa::class,
];
