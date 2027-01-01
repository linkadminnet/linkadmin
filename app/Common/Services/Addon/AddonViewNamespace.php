<?php

namespace App\Common\Services\Addon;

use Illuminate\Support\Str;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/**
 * 插件视图命名空间推导器 —— 「不写 `addons-center::`，让系统自己推出来」。
 * ⚠️ **框架控制器不加前缀** —— 只有插件类（`Addons\…` 命名空间）才推导命名空间。
 */
class AddonViewNamespace
{
    /** 插件 PHP 命名空间的根段。 */
    public const ROOT_SEGMENT = 'Addons';

    /** 按类名推导插件视图命名空间（带尾部的 `::`）；不是插件类返回 null。 */
    public static function forClass(string $class): ?string
    {
        $addon = self::addonName($class);

        return $addon === null ? null : 'addons-'.$addon;
    }

    /** 按类名推导插件名（= addon.json 的 `name` = 插件目录名）；不是插件类返回 null。 */
    public static function addonName(string $class): ?string
    {
        $studly = self::addonStudlyName($class);

        if ($studly === null) {
            return null;
        }

        return self::knownAddonName($studly) ?? Str::kebab($studly);
    }

    /** 取类所属插件的命名空间段（`Addons\Center\…` → `Center`）；不是插件类返回 null。 */
    public static function addonStudlyName(string $class): ?string
    {
        $namespace = self::namespaceOf($class);

        if ($namespace === null) {
            return null;
        }

        $parts = explode('\\', $namespace);

        if (count($parts) < 2 || $parts[0] !== self::ROOT_SEGMENT || $parts[1] === '') {
            return null;
        }

        return $parts[1];
    }

    /**
     * 按 Studly 名反查引擎清单里的权威插件名（addon.json 的 `name`）。
     * 清单里没有（插件没装在本地 / 清单未生成）返回 null —— 由调用方回落 kebab 规则。
     */
    protected static function knownAddonName(string $studly): ?string
    {
        try {
            if (! app()->bound(AddonManager::class)) {
                return null;
            }

            foreach (app(AddonManager::class)->all() as $manifest) {
                if (strcasecmp($manifest->studlyName, $studly) === 0) {
                    return $manifest->name;
                }
            }
        } catch (\Throwable) {
            // 清单读不出来（磁盘 / 缓存异常）→ 回落 kebab 规则，不让视图解析整个挂掉
            return null;
        }

        return null;
    }

    /** 取类的命名空间 —— 用反射拿**真实**命名空间（调用方传的可能是相对名 / 别名）。 */
    protected static function namespaceOf(string $class): ?string
    {
        if ($class === '' || ! str_contains($class, '\\')) {
            return null;
        }

        if (! class_exists($class)) {
            // 类还没加载（拼错 / 尚未 autoload）→ 退化成字符串解析
            return Str::beforeLast($class, '\\');
        }

        return (new \ReflectionClass($class))->getNamespaceName();
    }
}
