<?php

/**
 * region.php —— 行政区划配置。
 */

return [

    /**
     * 地区种子文件路径 —— `RegionSeeder` 读它（`db:seed --class=RegionSeeder`）。
     */
    'seed_file' => env('REGION_SEED_FILE', base_path('database/seeders/data/regions.csv')),

];
