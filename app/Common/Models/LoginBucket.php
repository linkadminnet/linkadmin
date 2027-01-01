<?php

namespace App\Common\Models;

/**
 * 登录计数的时间桶口径 —— 三个统计模型（管理员 / 用户 / 来源 IP）共用这一份实现。
 * ⚠️ 桶对不上（跨天 / 跨小时）即归零 → 不需要定时任务；口径只在这里改一处。
 */
final class LoginBucket
{
    /** 今日计数桶（Ymd）。 */
    public static function day(?int $timestamp = null): int
    {
        return (int) date('Ymd', $timestamp ?? time());
    }

    /** 小时计数桶（小时戳 / 3600）。 */
    public static function hour(?int $timestamp = null): int
    {
        return intdiv($timestamp ?? time(), 3600);
    }
}
