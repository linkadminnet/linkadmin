<?php

namespace App\Common\Traits;

use LinkAdmin\AddonEngine\Service\AddonService;

/**
 * 「插件接管 controller」转发 —— 框架 controller 与插件 controller 的唯一交接口。
 * ⚠️ 方法名必须与插件那边一致（如 `index` / `settings` / `updateProfile`）—— 改名 = 插件的接管静默失效（框架自己跑，用户看不出哪里错了）。
 */
trait ForwardsToAddonController
{
    /**
     * 配了就转发到插件的同名方法，没配返回 null（调用方走框架自己的实现）。
     * ⚠️ 「接管方自己返回 null」与「没接管」在这里无法区分 —— 调用方一律用 `if ($forwarded = ...)` 判断 → 接管方返回 null 时会落回框架实现。
     */
    protected function forwardIfAddonController(string $hookKey, string $method, array $params = []): mixed
    {
        $impl = app(AddonService::class)->get($hookKey);

        if (! is_string($impl) || $impl === '' || ! class_exists($impl)) {
            return null;
        }

        // 配回框架自己 → 不转发（否则无限递归）
        if ($impl === static::class) {
            return null;
        }

        return app()->call([app($impl), $method], $params);
    }
}
