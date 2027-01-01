<?php

namespace App\Common\Support\Rbac;

use App\Common\Support\Area\AreaRegistry;

/**
 * 权限规则命名规范 —— 插件规则的**唯一归属标识**：`<端>.addon.<插件名>.<路径>`（如 `admin.addon.center.forum.post.update`）。
 * ⚠️ 首段是端（合法取值 = 已注册的端，见 {@see AreaRegistry}），第 2 段才是归属标识 `addon.`；归属只靠这一段（无 `source` 列）→ 安装/卸载按前缀圈定范围。
 */
final class RuleNaming
{
    /** 插件规则名的**归属标识段**（第 2 段）。 */
    public const ADDON_ROOT = 'addon';

    /**
     * **全部已注册的端**（框架三端 + 插件声明的端）—— 规则名首段的合法取值。
     *
     * @return array<int, string>
     */
    public static function guards(): array
    {
        return array_keys(AreaRegistry::all());
    }

    /**
     * 框架菜单规则的**旧**前缀（`admin.menu.`）—— 之前的命名。
     * ⚠️ 只用于「存量旧名 → 新名」的迁移推理（`migrateLegacyName()`），运行期不再兼容旧名。
     */
    public const FRAMEWORK_MENU_PREFIX = 'admin.menu.';

    /** 框架菜单规则名的**后缀**（`<资源>.menu`）。 */
    public const FRAMEWORK_MENU_SUFFIX = '.menu';

    /**
     * 是不是**框架菜单**规则名（`admin.<单段>.menu`）—— 插件规则（`<端>.addon.<插件>.<路径>`）与框架动作权限（`admin.log.index`）都不匹配。
     * ⚠️ 负向断言 `addon.` —— `admin.addon.*` 是插件专属命名空间，框架的插件管理刻意用 `admin.marketplace.*` 让开。
     */
    public static function isFrameworkMenuName(?string $name): bool
    {
        if ($name === null || $name === '') {
            return false;
        }

        return (bool) preg_match('/^admin\.(?!addon\.)[a-z0-9_]+\.menu$/', $name);
    }

    public static function addonPrefix(string $addon, string $guard): string
    {
        return $guard.'.'.self::ADDON_ROOT.'.'.$addon.'.';
    }

    /**
     * 插件 X 名下的规则名 LIKE 前缀（**三端各一条**）。
     * ⚠️ 首段是端 → 一个前缀圈不住全部 guard → 三个前缀一起用。
     *
     * @return array<int,string>
     */
    public static function addonRulePrefixes(string $addon): array
    {
        return array_map(
            fn (string $guard): string => self::addonPrefix($addon, $guard),
            self::guards()
        );
    }

    /**
     * 插件规则名的 **LIKE 形态**（不含插件名）—— `<端>.addon.%`。
     * ⚠️ 判「这行是不是插件规则」必须用这个 —— `addon.%` 在段序改写后一条都匹配不到，拿它当「排除插件规则」的谓词 → 所有插件规则被当成框架规则（静默出错）。
     *
     * @return array<int,string>
     */
    public static function addonNamePatterns(): array
    {
        return array_map(
            fn (string $guard): string => $guard.'.'.self::ADDON_ROOT.'.%',
            self::guards()
        );
    }

    /**
     * 从规则名解析所属插件名；非插件规则返回 null。
     * ⚠️ 判据 = 第 2 段 == `addon.`（不是首段！）—— 形态 `<端>.addon.<插件>.<路径>` → 取第 3 段。
     */
    public static function addonOf(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $segments = explode('.', $name);

        // `<guard>.addon.<addon>` —— 至少 3 段
        if (count($segments) < 3) {
            return null;
        }

        // ⚠️ 不校验首段是不是「已注册的端」—— 规则归属只看段序（第 2 段 = addon，第 3 段 = 插件名）。
        //    端注册表是运行期状态（装/启/停会变），而规则归属是静态的：依赖注册表会让「插件尚未启用时执行 addon:enable」把它的规则判成「不属于本插件」而跳过。
        if ($segments[1] !== self::ADDON_ROOT || $segments[2] === '') {
            return null;
        }

        return $segments[2];
    }

    public static function isAddonRule(?string $name): bool
    {
        return self::addonOf($name) !== null;
    }

    /** 规则名里的「端」段 —— `<端>.addon.<插件>.<路径>` 的**首段**。 */
    public static function guardOf(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $segments = explode('.', $name);

        if (($segments[1] ?? '') !== self::ADDON_ROOT) {
            return null;
        }

        return $segments[0] ?? null;
    }

    public static function belongsTo(?string $name, string $addon): bool
    {
        return $name !== null && self::addonOf($name) === $addon;
    }

    /**
     * 拼插件规则名：`<guard>.addon.<addon>.<path>`。
     * path 为空时（如插件顶级菜单）退化成 `<guard>.addon.<addon>`。
     */
    public static function addonRuleName(string $addon, string $guard, string $path = ''): string
    {
        $path = trim($path, " \t\n\r\0\x0B./");

        return $guard.'.'.self::ADDON_ROOT.'.'.$addon.($path !== '' ? '.'.$path : '');
    }

    /**
     * 旧形态 `addon.<插件>.<guard>.<路径>` → 新形态 `<guard>.addon.<插件>.<路径>`（已是新形态 / 非插件规则 → null）。
     * ⚠️ 只用于一次性迁移（原地改名，保留 id）—— 授权单元存的是规则 id，改名不保留 id 会让授权静默失效。
     */
    public static function toGuardFirstName(string $name): ?string
    {
        $segments = explode('.', $name);

        // 旧形态至少 3 段：`addon.<插件>.<guard>[.<路径>]`
        if (count($segments) < 3) {
            return null;
        }

        if ($segments[0] !== self::ADDON_ROOT || $segments[1] === '') {
            return null;
        }

        $addon = $segments[1];
        $guard = $segments[2];

        if (! AreaRegistry::has($guard)) {
            return null;
        }

        $rest = array_slice($segments, 3);

        return $guard.'.'.self::ADDON_ROOT.'.'.$addon.($rest === [] ? '' : '.'.implode('.', $rest));
    }

    /**
     * 新形态 `<guard>.addon.<插件>.<路径>` → 旧形态 `addon.<插件>.<guard>.<路径>`。
     * ⚠️ `toGuardFirstName()` 的逆运算（迁移的 `down()` 用）。
     */
    public static function toAddonFirstName(string $name): ?string
    {
        $segments = explode('.', $name);

        if (count($segments) < 3) {
            return null;
        }

        $guard = $segments[0];
        if (! AreaRegistry::has($guard)) {
            return null;
        }

        if ($segments[1] !== self::ADDON_ROOT || $segments[2] === '') {
            return null;
        }

        $addon = $segments[2];
        $rest = array_slice($segments, 3);

        return self::ADDON_ROOT.'.'.$addon.'.'.$guard.($rest === [] ? '' : '.'.implode('.', $rest));
    }

    /**
     * 插件菜单 key → 规则 path。
     * 剥掉 key 里属于插件自身的段（`center.admin_console` → `admin_console`）；找不到插件段则整段 key 当 path；结果里的 `.` 统一换成 `_`。
     */
    public static function menuPath(string $addon, string $key): string
    {
        $segments = explode('.', $key);
        $idx = null;

        foreach ($segments as $i => $seg) {
            if ($seg === $addon) {
                $idx = $i;
                break;
            }
        }

        $path = $idx === null ? $key : implode('.', array_slice($segments, $idx + 1));

        return str_replace('.', '_', $path);
    }

    /**
     * 存量插件规则名 → 新规则名（仅供迁移使用）。
     *
     * @param  string  $legacyName  存量 name
     * @param  string  $addon  插件名（来自存量 source 列）
     * @param  string  $guard  guard
     * @param  bool  $isMenu  是否菜单节点（is_menu=1）
     * @return string|null 新 name；null 表示「无法归位」（调用方应删除该行）
     */
    public static function migrateLegacyName(string $legacyName, string $addon, string $guard, bool $isMenu): ?string
    {
        if ($isMenu) {
            if (! str_starts_with($legacyName, self::FRAMEWORK_MENU_PREFIX)) {
                return null;
            }

            $rest = substr($legacyName, strlen(self::FRAMEWORK_MENU_PREFIX));

            // 剥插件 key 前缀：`addons_<X>` / `<X>`（可能没有尾部下划线 = 插件顶级菜单）。
            // 剥不动就整段当 path —— 与 menuPath() 的「找不到插件段 → 原样」分支对齐。
            $path = $rest;
            foreach (['addons_'.$addon, $addon] as $prefix) {
                if ($rest === $prefix) {
                    $path = '';
                    break;
                }
                if (str_starts_with($rest, $prefix.'_')) {
                    $path = substr($rest, strlen($prefix) + 1);
                    break;
                }
            }

            return self::addonRuleName($addon, $guard, $path);
        }

        // 权限：剥掉「插件名段」及其之前的所有段。插件名可能独占一段
        // （`admin.center.forum.view`），也可能只是某段的一部分（存量历史权限名）。
        $segments = array_values(array_filter(
            preg_split('/[.\/]+/', $legacyName) ?: [],
            fn ($s) => $s !== ''
        ));

        $idx = null;
        $remain = '';
        foreach ($segments as $i => $seg) {
            $pos = strpos($seg, $addon);
            if ($pos === false) {
                continue;
            }

            $idx = $i;
            $remain = ltrim(substr($seg, $pos + strlen($addon)), '_.-');
            break;
        }

        if ($idx === null) {
            // 名字里没有插件名 —— 无法归位到本插件的命名空间，交由调用方删除。
            return null;
        }

        $path = implode('.', array_filter(
            array_merge([$remain], array_slice($segments, $idx + 1)),
            fn ($s) => $s !== ''
        ));

        return self::addonRuleName($addon, $guard, $path);
    }
}
