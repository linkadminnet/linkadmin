<?php

namespace App\Web\Support\Attributes;

use Attribute;

/** 整页缓存声明 —— 框架契约（业务 addon 只依赖框架，不直接依赖 spatie 包）；用法：`#[CacheablePage(lifetime: 300)]` 标在 action 上，类级声明 = 全部 action 缓存，单方法用 `#[NoCacheablePage]` 排除。 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
class CacheablePage
{
    /**
     * @param  int  $lifetime  缓存有效期（秒）
     */
    public function __construct(
        public int $lifetime = 300,
    ) {}
}
