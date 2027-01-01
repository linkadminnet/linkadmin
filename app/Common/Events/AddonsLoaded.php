<?php

namespace App\Common\Events;

/**
 * 插件装载完成事件 —— 所有已启用插件装载完、能力裁决（引擎 `bindAll()`）也完成后派发一次。
 * ⚠️ 派发点在 `app->booted()` → 插件可安全解析能力（`AddonService::get()`）；价值是统一广播 + 装载清单，不是提供能力。
 */
class AddonsLoaded
{
    /** @var \Closure(): array<string,string> */
    protected \Closure $loader;

    /**
     * @param  callable  $loader  惰性求值的装载清单（插件名 => 版本）—— 没人监听时一次目录扫描都不做
     */
    public function __construct(callable $loader)
    {
        $this->loader = \Closure::fromCallable($loader);
    }

    /**
     * @return array<string,string>
     */
    public function addons(): array
    {
        return ($this->loader)();
    }
}
