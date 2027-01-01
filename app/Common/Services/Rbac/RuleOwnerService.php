<?php

namespace App\Common\Services\Rbac;

use App\Common\Support\Rbac\RuleNaming;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/** 权限规则的**归属** —— 存储 = 规则名里的插件标识前缀（`addon.<标识>.…`），**不另开列**。 */
class RuleOwnerService
{
    /** 系统归属的标识。 */
    public const SYSTEM = 'system';

    /** 归属选项：标识 → 展示名；「系统」永远第一项，后面是本地插件（磁盘上存在的）；⚠️ 下拉里**只显示插件名**（存标识、展示名称）—— 别名（标识）用户看不懂。
     * @param  bool  $enabledOnly  只给**已启用**的插件（表单用；筛选用全量）。
     * @return array<string,string>
     */
    public function options(bool $enabledOnly = false): array
    {
        $out = [self::SYSTEM => __('common.rbac.system')];

        foreach ($this->localAddons($enabledOnly) as $identifier => $title) {
            $out[$identifier] = $title !== '' ? $title : $identifier;
        }

        return $out;
    }

    /**
     * 归属选项的**展示名**（与 options() / roleOptions() 同一口径：只显示插件名）；⚠️ 存的是标识、展示以名称为主 —— 取不到插件名（插件已不在磁盘上）才回落成标识。
     *
     * @param  string  $identifier  插件标识
     */
    public function optionLabel(string $identifier): string
    {
        $identifier = trim($identifier);

        if ($identifier === '' || $identifier === self::SYSTEM) {
            return __('common.rbac.system');
        }

        $title = $this->localAddons()[$identifier] ?? '';

        return $title !== '' ? $title : $identifier;
    }

    /** 本地插件：标识 → 标题；⚠️ 取不到（引擎未装载 / 目录不存在）→ 空数组 → 调用方回落成「只显示标识」。
     *
     * @param  bool  $enabledOnly  只给**已启用**的插件（`sys_addon.status = 1`）。
     * @return array<string,string>
     */
    public function localAddons(bool $enabledOnly = false): array
    {
        try {
            $all = $enabledOnly
                ? app(AddonManager::class)->enabled()
                : app(AddonManager::class)->all();
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($all as $manifest) {
            $name = (string) ($manifest->name ?? '');
            if ($name === '') {
                continue;
            }
            $out[$name] = (string) ($manifest->title ?? '');
        }

        ksort($out);

        return $out;
    }

    /** 规则名 → 归属标识（`addon.<x>.…` → `<x>`；其余 → `system`）。 */
    public function identifierOf(?string $name): string
    {
        return RuleNaming::addonOf($name) ?: self::SYSTEM;
    }

    // **角色**的归属：`owner` 列取值 `framework`（框架内置）/ `custom`（后台自建）/ 插件标识 —— 与规则的归属同源但取值口径不同

    /** 角色归属 = 框架内置。 */
    public const ROLE_OWNER_FRAMEWORK = 'framework';

    /** 角色归属 = 后台自建（迁移里的列默认值）。 */
    public const ROLE_OWNER_CUSTOM = 'custom';

    /** 角色归属标识 → 展示名（列表 / 表单回填用）；⚠️ 与规则的归属**取值不同**（角色没有 `system`，是 `framework` / `custom`）→ 前两个分支自己判，插件标识才走 `optionLabel()`。
     *
     * @param  string|null  $owner  归属标识；空 = 自建
     */
    public function roleLabel(?string $owner): string
    {
        $owner = trim((string) $owner);

        if ($owner === '' || $owner === self::ROLE_OWNER_CUSTOM) {
            return __('common.rbac.custom');
        }

        if ($owner === self::ROLE_OWNER_FRAMEWORK) {
            return __('common.rbac.system');
        }

        return $this->optionLabel($owner);
    }

    /** 角色归属的**选项**（标识 → 展示名）；插件项**只显示插件名**（存标识、展示名称）；⚠️ 「自定义」排第一 —— 它是角色归属的**默认值**。
     *
     * @param  bool  $enabledOnly  只给**已启用**的插件（表单用；筛选用全量）。
     * @return array<string,string>
     */
    public function roleOptions(bool $enabledOnly = false): array
    {
        $out = [
            self::ROLE_OWNER_CUSTOM => __('common.rbac.custom'),
            self::ROLE_OWNER_FRAMEWORK => __('common.rbac.system'),
        ];

        foreach ($this->localAddons($enabledOnly) as $identifier => $title) {
            $out[$identifier] = $title !== '' ? $title : $identifier;
        }

        return $out;
    }

    /**
     * 按归属改写规则名；⚠️ **path 的取法**：插件规则名 `<端>.addon.<插件>.<路径>` → 路径从**第 4 段起**；非插件规则名 `<端>.<路径>` → 剥掉与 guard 同名的首段。
     */
    public function rewriteName(string $name, string $guard, string $owner): string
    {
        $owner = trim($owner);
        $guard = trim($guard) ?: 'admin';

        // 剥掉既有的 addon 命名空间 → 得到「裸 path」
        $bare = $name;
        if (RuleNaming::isAddonRule($bare)) {
            // ⚠️ 新形态 `<端>.addon.<插件>.<路径>` 与旧形态 `addon.<插件>.<端>.<路径>`
            //    的 path **都从第 4 段起** → 一次 slice 覆盖两种。
            $bare = implode('.', array_slice(explode('.', $bare), 3));
        } elseif ($bare !== '' && str_starts_with($bare, $guard.'.')) {
            // 非插件规则：剥掉与 guard 同名的首段 → 得到 path
            $bare = substr($bare, strlen($guard) + 1);
        }

        if ($owner === '' || $owner === self::SYSTEM) {
            return $bare === '' ? $guard : $guard.'.'.$bare;
        }

        return RuleNaming::addonRuleName($owner, $guard, $bare);
    }
}
