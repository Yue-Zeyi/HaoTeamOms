<?php
// 全局中间件定义文件
return [
    // 跨域（前后端分离 + 上游回调必需）
    \app\middleware\Cors::class,
    // 在线更新维护锁（只拦 C 端业务接口）
    \app\middleware\UpdateGate::class,
    // C 端来源主机防护：上线后禁止用公网 IP 直接打开店铺
    \app\middleware\H5HostGuard::class,
    // C 端店铺入口门禁：商品/选号/下单/材料上传必须有店铺会话
    \app\middleware\H5ShopGate::class,
    // 管理端 SPA 托管（/manage/* history 路由 fallback）
    \app\middleware\AdminSpa::class,
];
