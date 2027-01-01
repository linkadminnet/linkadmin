<?php

namespace App\Common\Drivers\Addon;

use LinkAdmin\AddonEngine\Service\AddonService;

/** 从**插件引擎的 AddonService 注册表**里解析一个契约的实现 —— 框架侧的唯一入口。 */
class EngineContract
{
    /**
     * 解析某个契约的实现 —— 插件没 provide / 不是该契约的实例 / 引擎不可用 → **null**。
     *
     * @param  class-string  $contract  契约接口的 FQCN
     */
    public static function resolve(string $contract): ?object
    {
        try {
            $addonService = app(AddonService::class);

            if (! $addonService->has($contract)) {
                return null;
            }

            $impl = $addonService->get($contract);
        } catch (\Throwable $e) {
            // 引擎包不可用（安装期 / 插件未装）→ 当作「没有实现」
            return null;
        }

        return $impl instanceof $contract ? $impl : null;
    }

    /**
     * 解析**某个插件 provide 的**契约实现 —— 按来源插件名精确取。
     * ⚠️ 不能用 resolve() 的「胜出者」—— 生效的是 OSS、附件在 COS 上时会拿到 OSS 规则 → URL 指向错的域名。
     */
    public static function resolveFor(string $contract, string $source): ?object
    {
        if ($source === '') {
            return null;
        }

        try {
            $addonService = app(AddonService::class);

            foreach ($addonService->candidates($contract) as $candidate) {
                if (($candidate['source'] ?? null) !== $source) {
                    continue;
                }

                $impl = $candidate['impl'] ?? null;
                if (is_string($impl) && class_exists($impl)) {
                    $impl = app($impl);
                }

                return $impl instanceof $contract ? $impl : null;
            }
        } catch (\Throwable $e) {
            // 引擎包不可用 / 该契约没有这个来源 → 当作「没有实现」
        }

        return null;
    }

    /**
     * 某个契约当前**由谁 provide**（插件名）—— 引擎按「priority 大者胜、同则后注册者胜」裁决。
     * ⚠️ 胜出的是**注册顺序**最后一个，多插件 provide 同一契约时不一定当前生效的那个。
     */
    public static function winnerSource(string $contract): ?string
    {
        try {
            $addonService = app(AddonService::class);

            return $addonService->winnerSource($contract);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
