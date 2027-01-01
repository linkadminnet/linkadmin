<?php

return [

    // 默认连接 —— **只支持 MySQL**（sqlite / pgsql 的迁移链跑不起来，勿加回来）。
    'default' => env('DB_CONNECTION', 'mysql'),

    'connections' => [

        'mysql' => [
            'driver' => 'mysql',
            // ⚠️ **DB_URL 只认 mysql** —— Laravel 用 URL 的 scheme 覆盖 driver（`pgsql://` → pgsql），会绕过下面置 null 的连接。
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'linkadmin'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            // 全站统一 utf8mb4_unicode_ci；迁移基线里每张表也显式写了 collation —— 两处保持一致
            'collation' => 'utf8mb4_unicode_ci',
            // 表前缀 —— 默认空（本项目表名自带归属前缀 sys_ / center_ …）
            // ⚠️ 非空时必须落进 .env —— 安装向导的 `--prefix` 只在安装期以运行期 config 覆盖生效，装完前缀就没了 → 表「全部找不到」（零报错）
            'prefix' => env('DB_PREFIX', ''),
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // ⚠️ **这四个必须显式置 null** —— Laravel 13 会把框架自带的 config/database.php 合并进来，
        //    光删掉本文件的块 ≠ 删掉连接（DB_CONNECTION=sqlite 照样连得上，然后迁移第一条就 fatal）。
        'sqlite' => null,
        'mariadb' => null,
        'pgsql' => null,
        'sqlsrv' => null,

    ],

    'migrations' => [
        // 迁移追踪表统一为 sys_migration（上游遗留的 `migration` 表已 DROP）
        'table' => 'sys_migration',
        'update_date_on_publish' => true,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            // ⚠️ 前缀**不跟着 APP_NAME 走** —— 站点名一改 → redis key 前缀变 → 缓存/会话失联
            'prefix' => env('REDIS_PREFIX', 'linkadmin:'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        // ⚠️ 这个连接必须有 —— 基配置 cache.stores.redis 默认 `connection => env('REDIS_CACHE_CONNECTION', 'cache')`
        //    只配 'default' 时 CACHE_STORE=redis / RESPONSE_CACHE_DRIVER=redis 直接 500：「Redis connection [cache] not configured」
        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
