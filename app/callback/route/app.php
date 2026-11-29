<?php
// callback 应用路由：上游回调统一入口
use think\facade\Route;

// 上游订单/商品回调
// :token 为渠道账户的 callback_token（每个账户唯一，不是适配器 code）
Route::post('channel/:token/order', 'Channel/order');
Route::post('channel/:token/product', 'Channel/product');
// 部分上游用 GET 推送
Route::get('channel/:token/order', 'Channel/order');
Route::get('channel/:token/product', 'Channel/product');

// 聚美智数物流轨迹订阅回调
Route::post('logistics/jumdata', 'Logistics/jumdata');

// 支付回调
Route::any('pay/epayNotify', 'Pay/epayNotify');
Route::post('pay/alipayNotify', 'Pay/alipayNotify');
Route::post('pay/wxpayNotify', 'Pay/wxpayNotify');
