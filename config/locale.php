<?php

return [
    // 多语言开关（后台 / 前台分开控制）—— 关闭某一端后该端不渲染语言切换器
    // ⚠️ 不入库（放 DB 会与 config('app.locale') 打架）；API 归 web（/api/* 跟随 web 开关）
    'enabled' => [
        'admin' => (bool) env('LOCALE_ADMIN_ENABLED', true),
        'web' => (bool) env('LOCALE_WEB_ENABLED', true),
    ],
];
