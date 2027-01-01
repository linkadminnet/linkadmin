<?php

namespace App\Common\Helpers;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Timestamp —— 时间值 → Carbon 的统一入口；⚠️ 直接 `(int)` 转换会静默出错：`(int) '2026-11-23 10:00:00'` = 2026（年份）→ `date('Y-m-d', 2026)` = `1970-01-01`。
 */
final class Timestamp
{
    /**
     * 任意时间值 → Carbon（拿不准就按 unix 秒解）。
     *
     * @param  mixed  $value  int unix 秒 / Carbon / DateTimeInterface / 'Y-m-d H:i:s' 字符串 / null
     */
    public static function carbon(mixed $value, ?string $timezone = null): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $timezone ? $value->copy()->setTimezone($timezone) : $value;
        }

        if ($value instanceof DateTimeInterface) {
            $c = Carbon::instance($value);

            return $timezone ? $c->setTimezone($timezone) : $c;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            // ⚠️ createFromTimestamp($ts) 不带时区参数时返回 UTC —— 显式给应用时区
            $tz = $timezone ?? config('app.timezone', 'UTC');
            $c = Carbon::createFromTimestamp((int) $value, $tz);

            return $c;
        }

        if (is_string($value)) {
            try {
                $c = Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }

            return $timezone ? $c->setTimezone($timezone) : $c;
        }

        return null;
    }

    /**
     * 任意时间值 → 格式化字符串。
     *
     * @param  string  $format  见 Carbon::format()
     */
    public static function format(mixed $value, string $format = 'Y-m-d H:i:s', ?string $timezone = null): string
    {
        return self::carbon($value, $timezone)?->format($format) ?? '';
    }

    /** 任意时间值 → 「3 小时前」这类相对表述。 */
    public static function human(mixed $value, ?string $timezone = null): string
    {
        return self::carbon($value, $timezone)?->diffForHumans() ?? '';
    }
}
