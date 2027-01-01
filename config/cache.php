<?php

/**
 * cache.php —— 只写项目自己管的项（default / prefix），stores 沿用 Laravel 基配置。⚠️ 别在这里局部声明 'stores' —— 配置合并是「顶层 array_merge」，会把基配置的其余 store 整个顶掉。
 */

return [

    // 默认缓存驱动 —— 本项目没有 cache 表 → 必须 file（基默认 'database' → .env 漏写 CACHE_STORE 时第一个要缓存的请求直接 500）
    'default' => env('CACHE_STORE', 'file'),

    // 键前缀 —— 基默认是 'laravel-cache-'；redis 下最终键 = 连接前缀 + 本前缀 + key
    'prefix' => env('CACHE_PREFIX', 'cache:'),

    // ⚠️ 切 redis 前：客户端要预装（predis / ext-redis）· database.php 的 redis 段要有 'cache' 连接 · 清缓存是 FLUSHDB（session 与 cache 同库时全站被登出）

];
