<?php
declare(strict_types=1);

namespace app\service;

use app\service\storage\Manager as StorageManager;
use think\facade\Db;

/**
 * 办理材料示例图（系统级统一配置）
 *
 * 三照（人像面 / 国徽面 / 手持半身照）是**全站统一**的拍摄规范，
 * 与具体产品无关，因此不做产品级配置 —— 产品表里只有「自定义照片」的示例图
 * （不同上游要的补充材料不一样，如公安码截图、一证通查短信截图）。
 *
 * 存 settings.photo_demo：
 *   {
 *     "front": "/storage/brand/demo/idcard-front.jpg",
 *     "back":  "/storage/brand/demo/idcard-back.jpg",
 *     "hand":  "/storage/brand/demo/idcard-hand.jpg",
 *     "custom": ""      // 自定义照片的系统默认示例图，产品未配时用它兜底
 *   }
 *
 * 后台「系统设置 → 基础信息 → 材料示例图」可替换；C 端下单页据此展示。
 */
class PhotoDemo
{
    public const KEY = 'photo_demo';

    /** 系统内置默认（随仓库提供的三张示例图，不依赖数据库） */
    public static function defaults(): array
    {
        return [
            'front'  => '/storage/brand/demo/idcard-front.jpg',
            'back'   => '/storage/brand/demo/idcard-back.jpg',
            'hand'   => '/storage/brand/demo/idcard-hand.jpg',
            'custom' => '',
        ];
    }

    /** 字段中文名（后台表单与校验共用） */
    public const LABELS = [
        'front'  => '身份证人像面',
        'back'   => '身份证国徽面',
        'hand'   => '手持身份证照',
        'custom' => '自定义照片（系统默认）',
    ];

    /**
     * 读取配置（与默认值合并，保证新增键有值）
     * @return array{front:string,back:string,hand:string,custom:string}
     */
    /** 进程内缓存：同一请求里多个控制器都会读，避免重复查库 */
    private static ?array $cached = null;

    public static function config(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }
        $raw = Db::name('settings')->where('s_key', self::KEY)->value('s_value');
        $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        return self::$cached = self::normalize($stored);
    }

    /** 保存设置后调用，清掉进程内缓存 */
    public static function flush(): void
    {
        self::$cached = null;
    }

    /**
     * 规整为完整结构；空值回落默认（三照永不返回空，避免 C 端出现无示例图）
     * 注意 custom 允许为空 —— 表示「没有系统默认，产品也没配就不显示」
     */
    public static function normalize(array $stored): array
    {
        $defaults = self::defaults();
        $out = [];
        foreach (['front', 'back', 'hand', 'custom'] as $k) {
            $v = trim((string) ($stored[$k] ?? ''));
            $out[$k] = $v !== '' ? $v : (string) $defaults[$k];
        }
        return $out;
    }

    /**
     * 输出给前端的形态：URL 已解析（本地相对路径补 site_url）
     */
    public static function forClient(): array
    {
        $cfg = self::config();
        foreach ($cfg as $k => $v) {
            $cfg[$k] = StorageManager::resolveUrl($v);
        }
        return $cfg;
    }
}
