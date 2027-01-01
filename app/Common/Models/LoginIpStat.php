<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * 来源 IP 的登录尝试次数统计。类名对齐表名 `sys_login_ip_stat`。
 */
class LoginIpStat extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_login_ip_stat';

    // ⚠️ 框架表的 created_at / updated_at 是 datetime（插件表才是 int unix 秒）；两列由 service 手工写
    public $timestamps = false;

    protected $fillable = [
        'ip',
        'hourly_count',
        'hourly_bucket',
        // ⚠️ 必须进 $fillable —— `create()` 走 fill()，不在白名单的列会被静默丢掉 → 建出来的行 created_at / updated_at 全是 0。
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'hourly_count' => 'integer',
        'hourly_bucket' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 本小时计数桶（小时戳 / 3600）—— 口径见 {@see LoginBucket::hour()}。 */
    public static function hourBucket(?int $timestamp = null): int
    {
        return LoginBucket::hour($timestamp);
    }
}
