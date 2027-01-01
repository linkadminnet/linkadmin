<?php

namespace App\Common\Services\Addon;

use Illuminate\Support\Facades\Lang;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;

/**
 * 插件**能力目录** —— 能力标识 → 显示名 + 当前由谁提供。
 * ⚠️ 目录里没登记的能力**照样展示** —— 回落成标识本身，不报错、不拦截。
 */
final class AddonAbilityCatalog
{
    /**
     * 完整目录 —— 能力标识 => ['title' => 显示名, 'description' => 说明, 'version' => 当前版本, 'providers' => 提供方插件名]。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $provided = self::providedAll();

        $out = [];

        foreach (self::declared() as $ability => $meta) {
            $info = $provided[$ability] ?? null;

            $out[$ability] = [
                'title' => self::titleOf($ability),
                'description' => self::descriptionOf($ability),
                'version' => (string) ($info['version'] ?? ''),
                'providers' => array_values((array) ($info['providers'] ?? [])),
            ];
        }

        foreach ($provided as $ability => $info) {
            if (isset($out[$ability])) {
                continue;
            }

            $out[$ability] = [
                'title' => (string) $ability,
                'description' => '',
                'version' => (string) ($info['version'] ?? ''),
                'providers' => array_values((array) ($info['providers'] ?? [])),
            ];
        }

        return $out;
    }

    /** 某个能力的显示名 —— 译文 → 英文原文 → 标识本身。 */
    public static function titleOf(string $ability): string
    {
        if ($ability === '') {
            return '';
        }

        $translated = (string) (Lang::get('abilities.'.$ability.'.title') ?? '');

        if ($translated !== '' && Lang::has('abilities.'.$ability.'.title')) {
            return $translated;
        }

        $fallback = (string) (config('abilities.'.$ability.'.title') ?? '');

        return $fallback !== '' ? $fallback : $ability;
    }

    /** 某个能力的说明 —— 译文 → 英文原文 → 空串。 */
    public static function descriptionOf(string $ability): string
    {
        if ($ability === '') {
            return '';
        }

        if (Lang::has('abilities.'.$ability.'.description')) {
            return (string) Lang::get('abilities.'.$ability.'.description');
        }

        return (string) (config('abilities.'.$ability.'.description') ?? '');
    }

    /**
     * 框架登记的能力目录（`config/abilities.php`）。
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function declared(): array
    {
        $declared = (array) config('abilities', []);

        $out = [];

        foreach ($declared as $ability => $meta) {
            $ability = (string) $ability;

            if ($ability === '') {
                continue;
            }

            $out[$ability] = is_array($meta) ? $meta : ['title' => (string) $meta];
        }

        return $out;
    }

    /** 全部能力的提供情况 —— 「能力标识 => ['version' => 版本, 'providers' => 提供方]」。 */
    protected static function providedAll(): array
    {
        try {
            return app(AddonAbilityChecker::class)->provided();
        } catch (\Throwable $e) {
            // 引擎不可用（安装期 / DB 断）→ 当作「没人提供」
            return [];
        }
    }
}
