<?php

return [

    // View Storage Paths
    'paths' => [
        resource_path('views'),
    ],

    // Compiled View Path
    // ⚠️ 这里不要用 realpath()：目录不存在时它返回 false → Blade 编译器构造器抛异常。
    'compiled' => storage_path('framework/views'),

];
