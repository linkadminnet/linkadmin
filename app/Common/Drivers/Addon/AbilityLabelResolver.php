<?php

namespace App\Common\Drivers\Addon;

use App\Common\Services\Addon\AddonAbilityCatalog;
use LinkAdmin\AddonEngine\Contracts\AddonAbilityLabelResolver;

/**
 * 能力标识 → 显示名 —— 委托给框架的能力目录（{@see AddonAbilityCatalog}）。
 * ⚠️ 称呼由宿主给、译文按当前语言取 → 引擎包保持零业务，英文站不会混进中文。
 */
class AbilityLabelResolver implements AddonAbilityLabelResolver
{
    public function labelOf(string $ability): string
    {
        return AddonAbilityCatalog::titleOf($ability);
    }
}
