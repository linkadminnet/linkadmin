<?php

namespace App\Common\Drivers\Addon;

use App\Common\Services\Menu\AdminMenuTreeService;
use LinkAdmin\AddonEngine\Contracts\AddonMenuCache;

/** 插件引擎契约 → 框架菜单缓存 的适配层：插件的菜单 / 权限变更后，框架侧「按用户展开的菜单树」缓存要作废。 */
class MenuCacheAdapter implements AddonMenuCache
{
    public function __construct(
        protected readonly AdminMenuTreeService $menus,
    ) {}

    public function flush(): void
    {
        $this->menus->flushCache();
    }
}
