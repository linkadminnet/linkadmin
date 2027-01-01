<?php

namespace App\Web\Support\Attributes;

use Attribute;

/** 显式排除整页缓存（方法级优先于类级 `#[CacheablePage]`）—— action 有写副作用、含表单（@csrf 需 419 提示）或含一次性 flash 时用。 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
class NoCacheablePage {}
