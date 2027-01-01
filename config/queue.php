<?php

/**
 * queue.php —— 只写项目自己管的项（default），其余沿用 Laravel 基配置。⚠️ 别在这里局部声明 'connections' —— 配置合并是「顶层 array_merge」，会把基配置的其余连接整个顶掉。
 */

return [

    // ⚠️ 默认必须是 sync（本项目没有 jobs 表）—— 基默认是 'database'，.env 漏写 QUEUE_CONNECTION 时第一个要入队的请求直接 500；想真跑队列得换 redis 驱动。
    'default' => env('QUEUE_CONNECTION', 'sync'),

];
