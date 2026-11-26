<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;

/**
 * 健康检查 / 控制台版本信息
 */
class Index extends BaseController
{
    public function index()
    {
        return json_ok([
            'app'    => 'haoteamoms-admin-api',
            'php'    => PHP_VERSION,
            'time'   => date('Y-m-d H:i:s'),
        ]);
    }
}
