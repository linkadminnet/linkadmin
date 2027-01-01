<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * 账号登录次数统计。
 * 【桶（bucket）】`daily_bucket` / `hourly_bucket` 记计数所属的时间桶：桶对不上（跨天 / 跨小时）→ 该计数自动归零，不需要定时任务。
 */
class UserLoginStat extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_user_login_stat';

    // ⚠️ 框架表的 created_at / updated_at 是 datetime（插件表才是 int unix 秒）；两列由 service 手工写
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'total_count',
        'daily_count',
        'daily_bucket',
        'hourly_count',
        'hourly_bucket',
        // ⚠️ 必须进 $fillable —— `create()` 走 fill()，不在白名单的列会被静默丢掉 → 建出来的行 created_at / updated_at 全是 0。
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'total_count' => 'integer',
        'daily_count' => 'integer',
        'daily_bucket' => 'integer',
        'hourly_count' => 'integer',
        'hourly_bucket' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 表单字段名 → 计数列（后台「用户管理」里可改的那三个）。 */
    public const FIELD_MAP = [
        'login_count_total' => 'total_count',
        'login_count_daily' => 'daily_count',
        'login_count_hourly' => 'hourly_count',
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
