<?php

namespace App\Web\Registries;

use App\Common\Services\Sms\SmsManager;
use App\Web\Contracts\AuthMethod;

/** 认证方式注册表 —— 收集插件注册的认证方式，按场景分组输出（与 {@see SmsManager} 同构：插件在自己的 ServiceProvider::boot() 里注册）。 */
final class AuthMethodRegistry
{
    /** @var array<string, array<string, AuthMethod>> scene => key => method */
    private array $methods = [];

    /** 注册一个认证方式。同 scene 同 key 二次注册 = 覆盖（upgrade-friendly）。 */
    public function register(AuthMethod $method): void
    {
        $this->methods[$method->scene()][$method->key()] = $method;
    }

    /** 取某场景下当前可用的认证方式（按 order 升序）；⚠️ available() 在这里（渲染期）求值 —— boot 期求值会踩插件加载顺序坑。 */
    public function for(string $scene): array
    {
        $list = array_filter(
            $this->methods[$scene] ?? [],
            static fn (AuthMethod $method): bool => $method->available(),
        );

        uasort($list, static fn (AuthMethod $a, AuthMethod $b): int => $a->order() <=> $b->order());

        return $list;
    }
}
