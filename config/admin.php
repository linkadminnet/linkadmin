<?php

return [
    // 后台登录页 / 登录 controller 接管 hook（插件可整页替换登录页）
    'login' => [
        'view_path' => 'admin::login',
        'controller_class' => null,
    ],

    // 后台默认主题色 → `<html data-theme>`（用户在后台外观面板自选的颜色存 localStorage，会覆盖它）
    'default_theme' => env('ADMIN_THEME', 'blue'),
];
