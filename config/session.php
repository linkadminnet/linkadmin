<?php

/**
 * session.php —— 只写项目自己管的项（driver / connection / store / prefix / table / cookie），其余走 Laravel 基配置。
 * ⚠️ 未安装态时 AppServiceProvider::register() 把 driver 降级成 file、table 清空（那时 sys_session 表还不存在）。
 */

return [

    // 会话驱动 —— 默认 database（落 sys_session 表）；可选 file / cookie / redis
    // ⚠️ 切 redis 缺一即 500：客户端不预装（无 predis / ext-redis）· redis 段要有 'default' 连接 · .env 配 REDIS_HOST / REDIS_PORT / REDIS_DB
    'driver' => env('SESSION_DRIVER', 'database'),

    // 连接名 —— 两个驱动语义不同，别混：database → MySQL 连接名（null = config('database.default')）；redis → redis 连接名（null = 'default'）
    'connection' => env('SESSION_CONNECTION'),

    // 会话存哪个 cache store —— 只对 redis / memcached / dynamodb 驱动生效（null = 与驱动同名，即 'redis'）
    'store' => env('SESSION_STORE'),

    // redis 驱动下的会话 key 前缀 —— 只 driver=redis 时生效（基配置里没有这一项）
    // 最终 redis 键 = 连接前缀(linkadmin_database_) + 本前缀 + 会话 id
    'prefix' => env('SESSION_PREFIX', 'session:'),

    // 会话表名 —— 本项目的会话表是 `sys_session`（框架表）
    // ⚠️ Laravel 基默认是 `sessions` —— 本项目没有这张表（写成 sessions → 装完第一个写 session 的请求直接 500，登录页看不出任何提示）
    'table' => env('SESSION_TABLE', 'sys_session'),

    // 会话 cookie 名 —— 本项目固定 `linkadmin_session`
    // ⚠️ 不要写成「SESSION_COOKIE=」（空值）：Laravel 的 env() 对「存在但为空」的键返回 ''（不退默认值）
    'cookie' => env('SESSION_COOKIE', 'linkadmin_session'),

    // 会话有效期（分钟）—— **默认 8 小时**。
    // ⚠️ 这不是 Laravel 基配置的 120 分钟默认值：后台这种低频操作页，2 小时掉一次线体验很差。
    //    ⚠️ **滑动**（每次请求刷新最后活动时间）—— 静置满 8 小时才过期。
    'lifetime' => (int) env('SESSION_LIFETIME', 480),

    // 「记住我」记忆 cookie 的有效期（分钟）—— **默认 30 天**。
    // ⚠️ 走 Laravel 原生 recaller：token 落 `remember_token` 列，cookie 内容 = id|token|密码哈希 HMAC。
    // ⚠️ 与上面的 lifetime 是两件事：lifetime 管会话 cookie / 会话行，remember_lifetime 管**记忆 cookie**。
    'remember_lifetime' => (int) env('SESSION_REMEMBER_LIFETIME', 43200),

];
