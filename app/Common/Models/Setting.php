<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * 系统设置 KV 模型（`sys_setting` = `key` + `value`）。
 * ⚠️ 表里只存值 —— 字段定义（分组 / 类型 / 候选项 / 规则）在 `config/setting.php`，读写由 `SettingsService` 封装（带缓存）。
 */
class Setting extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_setting';

    protected $fillable = [
        'key',
        'value',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
