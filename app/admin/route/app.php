<?php
// 管理端显式路由：OpenApi 控制器文件名含大写字母，Linux 大小写敏感下
// 自动路由会把 URL 段 openapi 解析为 Openapi.php 导致 404，这里显式指定控制器名。
use think\facade\Route;

Route::get('openapi/clients', 'OpenApi/clients');
Route::get('openapi/balanceLogs', 'OpenApi/balanceLogs');
Route::get('openapi/clientProducts', 'OpenApi/clientProducts');
Route::get('openapi/logs', 'OpenApi/logs');
Route::get('openapi/callbacks', 'OpenApi/callbacks');
Route::get('openapi/analytics', 'OpenApi/analytics');
Route::get('openapi/docConfig', 'OpenApi/docConfig');

Route::post('openapi/clientSave', 'OpenApi/clientSave');
Route::post('openapi/rotateKey', 'OpenApi/rotateKey');
Route::post('openapi/deleteClient', 'OpenApi/deleteClient');
Route::post('openapi/balanceAdjust', 'OpenApi/balanceAdjust');
Route::post('openapi/clientPricing', 'OpenApi/clientPricing');
Route::post('openapi/callbackResend', 'OpenApi/callbackResend');
Route::post('openapi/saveDocPassword', 'OpenApi/saveDocPassword');
