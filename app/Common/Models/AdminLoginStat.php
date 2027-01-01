<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * 管理员登录次数统计。表 `sys_admin_login_stat`。
 * ⚠️ 与 `sys_user_login_stat` 分开一张表（两套体系 id 空间独立，共用会互相覆盖）；`daily_bucket` / `hourly_bucket` 记时间桶，桶对不上即归零。
 */
class AdminLoginStat extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_admin_login_stat';

    // ⚠️ 主键是自增 `id`（与 `sys_user_login_stat` 同口径）—— `admin_id` 上是唯一索引，不是主键。

    // ⚠️ 框架表的 created_at / updated_at 是 datetime（插件表才是 int unix 秒）；两列由 service 手工写
    public $timestamps = false;

    protected $fillable = [
        'admin_id',
        'total_count',
        'daily_count',
        'daily_bucket',
        'hourly_count',
        'hourly_bucket',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'admin_id' => 'integer',
        'total_count' => 'integer',
        'daily_count' => 'integer',
        'daily_bucket' => 'integer',
        'hourly_count' => 'integer',
        'hourly_bucket' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 今日计数桶（Ymd）—— 口径见 {@see LoginBucket::day()}。 */
    public static function dayBucket(?int $timestamp = null): int
    {
        return LoginBucket::day($timestamp);
    }

    /** 小时计数桶（小时戳 / 3600）—— 口径见 {@see LoginBucket::hour()}。 */
    public static function hourBucket(?int $timestamp = null): int
    {
        return LoginBucket::hour($timestamp);
    }
}
