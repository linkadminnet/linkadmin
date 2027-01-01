<?php

namespace App\Common\Traits;

use DateTimeInterface;

/**
 * SerializesDateTimes —— 让「datetime 列」在 JSON 序列化时输出 `Y-m-d H:i:s`。
 * ⚠️ Laravel 默认的 `serializeDate()` 输出 ISO-8601 带 Z → 本 trait 覆写成与库里字面值一致的 `Y-m-d H:i:s`。
 */
trait SerializesDateTimes
{
    /** 覆写 Laravel 的日期序列化 —— datetime 模型输出 `Y-m-d H:i:s`。 */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
