<?php
// 开放 API 路由（/openapi/v1/* 需要 HMAC 鉴权；/openapi/doc 为带密码的对接文档）
use think\facade\Route;

Route::post('v1/products', 'Api/products');
Route::post('v1/products/numbers', 'Api/numbers');
Route::post('v1/orders/create', 'Api/createOrder');
Route::post('v1/orders/query', 'Api/queryOrders');
Route::post('v1/orders/photos', 'Api/resendPhotos');
Route::post('v1/ping', 'Api/ping');

Route::get('doc/logout', 'Doc/logout');
Route::get('doc', 'Doc/index');
Route::post('doc', 'Doc/index');
