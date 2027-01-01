<?php

/*
| 三端入口开关（admin / api / web）—— ADMIN_ENABLED / API_ENABLED / WEB_ENABLED
| ⚠️ 只关入口，不关能力：三端 ServiceProvider 仍然注册（配置合并 / 中间件别名等照常），只是不暴露路由与页面。
 */
return [
    'enabled' => [
        'admin' => (bool) env('ADMIN_ENABLED', true),
        'api' => (bool) env('API_ENABLED', true),
        'web' => (bool) env('WEB_ENABLED', true),
    ],

    /*
    | 跨端一键登录开关 —— CROSS_LOGIN_ENABLED=false → 关掉「一键登录其它端」。
    | ⚠️ 与三端开关是两个维度（管「允不允许跨端复用会话」）；关掉后一起失效：两端登录页横幅 · 两个 switch-from-* 路由 · admin 的「绑定账号」入口。
     */
    'cross_login' => (bool) env('CROSS_LOGIN_ENABLED', true),
];
