<?php

namespace App\Common\Services\Addon;

/**
 * 插件「无图标时的替代头像」配色契约 —— **背景色 + 首文字**。
 * ⚠️ 市场服务端产出 6 种渐变，框架 safelist 漏登记的 class 不进 CSS 产物 → 白字白底隐形。
 */
class AddonIconPalette
{
    /** 兜底渐变 —— 服务端没给 / 给的是白名单外的值时用；⚠️ 它自己必须在 `resources/css/admin.css` 的 safelist 里（否则兜底也隐形）。 */
    public const DEFAULT_GRADIENT = 'bg-gradient-to-br from-blue-500 to-indigo-600';

    /** 协议约定的 6 种渐变（白名单）—— ⚠️ 每一条的 class 都必须登记进 `resources/css/admin.css` 的 safelist。 */
    public const GRADIENTS = [
        'bg-gradient-to-br from-blue-500 to-indigo-600',
        'bg-gradient-to-br from-emerald-500 to-teal-600',
        'bg-gradient-to-br from-violet-500 to-purple-600',
        'bg-gradient-to-br from-amber-500 to-orange-600',
        'bg-gradient-to-br from-rose-500 to-pink-600',
        'bg-gradient-to-br from-cyan-500 to-sky-600',
    ];

    /** 按插件名取一个**稳定**的渐变 —— 同一个插件永远是同一个颜色（重载 / 换机器都不变）；本地插件没有 id → 按名字的 crc32 选（市场服务端按 `id % 6`）。 */
    public static function gradientFor(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return self::DEFAULT_GRADIENT;
        }

        $index = abs(crc32($name)) % count(self::GRADIENTS);

        return self::GRADIENTS[$index];
    }

    /** 服务端返回的渐变是不是白名单里的；⚠️ 前端拿到 false 必须**回落默认渐变** —— 未知 class 不进 CSS 产物 → 白字白底隐形。 */
    public static function isKnown(?string $gradient): bool
    {
        return $gradient !== null && in_array($gradient, self::GRADIENTS, true);
    }

    /** 标题首文字 —— 方块里显示的那个字；空白 → '?'。 */
    public static function initial(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '?';
        }

        return mb_substr($text, 0, 1) ?: '?';
    }
}
