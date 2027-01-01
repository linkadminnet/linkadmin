<?php

/**
 * captcha.php —— 框架内置「字符图形验证码」；本文件只管框架自己的开关 + 内置 provider 参数。
 * ⚠️ 插件 provider 抢占位在 DB（`sys_setting.captcha.active`）；优先级：插件 provider > 内置 image > 无验证码。
 */

return [
    // 总开关：false = 全站（后台 + 前台）登录/注册都不出现验证码（插件 provider 也一并停用）
    'enabled' => true,

    // 框架内置 provider 名（插件 provider 抢占后优先于它）
    'provider' => 'image',

    // 分场景开关 —— `areas.<端>.<场景>`；没有端级总开关：某一端的场景全关 = 该端没有验证码
    'areas' => [
        'admin' => [
            'login' => true,
        ],
        'web' => [
            'login' => true,
            'register' => true,
        ],
    ],

    // 挑战存放的缓存 store（null = 用默认 store；挑战 key 是随机串 → 不分端、不冲突）
    'store' => null,

    // 字符图形验证码参数（provider 名 = image 时生效）
    'image' => [
        'length' => 4,
        // 去掉易混字符 0/O/1/I
        'charset' => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ',
        'case_sensitive' => false,
        'width' => 130,
        'height' => 40,
        // imagettftext 字号（探测不到 TTF 字体时退回 GD 内置点阵字体，字号忽略）
        'font_size' => 23,
        // null = 自动探测系统字体（探测顺序见 CaptchaImage::resolveFont）
        'font_path' => null,
        'lines' => 5,      // 干扰线数量
        'noise' => 180,    // 噪点数量
        'expire' => 300,   // 挑战有效期（秒）
        'max_tries' => 3,  // 同一挑战最多试错次数（超过即作废 → 必须刷新）
    ],
];
