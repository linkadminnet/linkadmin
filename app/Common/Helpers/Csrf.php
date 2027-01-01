<?php

namespace App\Common\Helpers;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * CSRF 豁免注册 —— 让插件自己声明「哪些端点不吃 CSRF 校验」。⚠️ Laravel 的豁免名单是静态属性（`PreventRequestForgery::except()` 直接往里加）→ 运行时追加有效。
 */
final class Csrf
{
    /**
     * 追加 CSRF 豁免路径（可重复调用，多次是叠加）。
     *
     * @param  array<int, string>  $patterns  路径模式（支持 `*` 通配）
     */
    public static function except(array $patterns): void
    {
        if ($patterns === []) {
            return;
        }

        PreventRequestForgery::except($patterns);
    }
}
