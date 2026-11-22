<?php
// admin 应用中间件定义（全部接口默认鉴权，AdminAuth 内置登录路径豁免）
return [
    \app\middleware\AdminAuth::class,
    // 权限校验（写操作/高危动作按权限点拦截；超管绕过）
    \app\middleware\AdminRbac::class,
    // 写操作自动审计（放在鉴权之后，能拿到 adminId/adminName）
    \app\middleware\AdminAudit::class,
];
