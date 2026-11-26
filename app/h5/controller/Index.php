<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;

/**
 * C 端健康检查
 */
class Index extends BaseController
{
    public function index()
    {
        return json_ok([
            'app'  => 'haoteamoms-h5-api',
            'time' => date('Y-m-d H:i:s'),
        ]);
    }
}
