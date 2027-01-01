<?php

/**
 * filesystems.php —— 两个盘：public（公开）+ local（私有 / 内部）。
 * path 恒等于盘内相对路径，公开 / 私有 / 内部靠 path 第一段区分（见 StorageResourceService）。
 */

return [

    'disks' => [

        // 公开盘：附件的公开落盘（uploads/ 子目录由 config/upload.php 的 public_dir 给）
        // ⚠️ url = 附件的永久静态地址（与 serve 无关，不会变成签名 URL）；serve 必须 false —— 否则与 Laravel 原生 local 盘的 serve 抢同一个 /storage URI → 启动即抛冲突
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL'), '/').'/storage',
            'visibility' => 'public',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // local 盘：私有 + 内部两类文件都落这里；目录名写在附件 path 的第一段里而不是盘根 → 改配置后老文件仍按旧目录名解析
        // ⚠️ root 罩着整棵树 → serve 必须 false：serve=true 会注册 `GET /storage/{path}` 把整个 storage/app 直出到公网（private/ 与 internal/ 都在里面）
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

    ],

];
