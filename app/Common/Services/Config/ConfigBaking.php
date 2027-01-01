<?php

namespace App\Common\Services\Config;

/**
 * 「正在烘焙 config 缓存」的**进程级**标志。
 * ⚠️ **为什么需要**：`php artisan config:cache` 会 boot 一个**全新应用实例**再把 `config()->all()` 写进缓存文件 —— 那次 boot 里 DB 投影已经跑过，于是 **DB 的值被冻进「文件默认值」**（运行期 DB 值被清空时旧值原地留存 = 静默失效）；**必须用 static 而不是容器绑定** —— 烘焙用的是**另一个应用实例**，容器不共享。
 */
final class ConfigBaking
{
    private static bool $baking = false;

    /** 烘焙中？（DB 投影与引擎 overlay 都该跳过） */
    public static function isBaking(): bool
    {
        return self::$baking;
    }

    public static function begin(): void
    {
        self::$baking = true;
    }

    public static function end(): void
    {
        self::$baking = false;
    }
}
