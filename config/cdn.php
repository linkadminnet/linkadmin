<?php

return [

    // CDN 静态资源域名 —— 空（默认）→ 仍走当前站点域名；配了 → paths 里的目录换 CDN 域名。
    // ⚠️ 与 Laravel 自带的 ASSET_URL（config('app.asset_url')）不是一回事：那个是全局替换所有资源 URL。
    'url' => env('CDN_URL', ''),

    // 走 CDN 的 public 子目录（与 CDN 同步脚本实际推送的目录保持一致）
    // ⚠️ `storage` = public/storage（**本地公开附件**）—— 只有「文件此刻物理上在本地公开盘上」才走 CDN：
    //    云端对象走云域名；私有 / 内部档落 storage/app/{private,internal} → 不在这个目录下 → 永远不给 CDN 地址。
    //    不想让附件走 CDN → 把 'storage' 从这行拿掉（唯一的开关，不另设 env）。
    'paths' => ['static', 'addons', 'storage'],

];
