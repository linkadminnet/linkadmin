<?php

namespace App\Common\Services\Menu;

use App\Common\Models\Admin;
use App\Common\Models\AdminRuleMenu;
use App\Common\Support\Asset\TablerIcons;
use App\Common\Support\Rbac\FrameworkRuleTree;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RuleNaming;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Service\Mask;
use LinkAdmin\AddonEngine\Service\MaskTarget;

/**
 * 后台**菜单树**服务 —— 侧栏树构建 / 权限过滤 / 图标解析 / 标题国际化；菜单与权限同一张表 `sys_admin_rule`（`is_menu=1` 标记菜单节点），menu key = permission name，可见性 = 用户持有该 permission。⚠️ **必须是容器单例** —— 本类持有**请求级**的树 memo；不绑单例 → `app()` 每次 new → memo 每次都空。
 */
class AdminMenuTreeService
{
    /** 菜单图标越界时的**回落图标**（必须在框架固定图标集内 —— 见 TablerIcons::has()）。 */
    public const FALLBACK_ICON = 'ti ti-cube';

    // 缓存 key 每次**节点结构 / 树内容**变化都要升版（多语言标题 · 剔除不可用插件菜单 · 顶级菜单展开标记 · 排序权重键），否则升级后 60s 内会命中旧结构缓存。
    public const CACHE_KEY = 'admin_menu:tree:v5';

    public const CACHE_TTL = 60;

    /** 缓存**代次号**的 key —— `flushCache()` 换一代 → 所有旧树缓存立刻失效。 */
    protected const VERSION_KEY = 'admin_menu:tree:version';

    /**
     * 请求级 memo —— 缓存 key → 侧栏树。⚠️ **为什么加这层** —— 共享缓存那层是**跨进程**的，每次 `tree()` 都要读一次（实测 ~0.089ms/次）；后台**每个页面**都要用树 → 一个请求读好几次同一份。
     *
     * @var array<string, array>
     */
    protected array $treeMemo = [];

    /**
     * 请求级 memo —— 管理员 id → 权限过滤后的树。⚠️ `treeFor()` 内部还要跑一遍**权限过滤**（实测 ~0.148ms/次）→ 同一管理员在同一请求里算多次就是白算。
     *
     * @var array<int, array>
     */
    protected array $treeForMemo = [];

    /**
     * 请求级 memo —— 缓存代次号。⚠️ 代次号进**每一个**树缓存 key ⇒ 每次算 key 都要读一次共享缓存（实测 ~0.005ms/次）。
     */
    protected ?int $cacheVersionMemo = null;

    /**
     * 请求级 memo —— 遮罩集合指纹（进每一个树缓存 key）。
     *
     * @var string|null
     */
    protected ?string $maskFingerprintMemo = null;

    /** 侧栏用的嵌套树（不过滤当前用户）。 */
    public function tree(): array
    {
        // ⚠️ **请求级 memo** —— key 里含遮罩指纹 + 代次号 → 变了就换一批 key。
        $key = $this->cacheKey();

        if (isset($this->treeMemo[$key])) {
            return $this->treeMemo[$key];
        }

        // ⚠️ 遮罩集合进缓存 key —— 遮罩变了必须换一批 key（否则 60s 内还是旧树）；任何烘进渲染结果的可变项都要进 key；⚠️ **树是跨路由共享的** ⇒ 树里不许烘任何「当前路由相关」的东西（见 toNode()）。
        $tree = Cache::remember($key, self::CACHE_TTL, function () {
            // ⚠️ 整棵树 **1 次查询** 拿完，不要用 eager load 逐层展开 —— 只 eager load 一层 → 每个节点再 load() 一次 → **N+1**（实测缓存 miss 时 109 次查询）。
            $all = AdminRuleMenu::query()
                ->where('is_menu', 1)
                ->where('status', 1)
                ->orderBy('sort')
                ->orderBy('id')
                ->get();

            // ⚠️ 共享库场景：DB 里可能混着「本项目根本没装」的插件菜单 → 那些路由在本项目不存在 → 侧边栏渲染出点不动的死链。
            $all = $this->rejectUnavailableAddonMenus($all);

            // ⚠️ 被遮罩的菜单 → 从树上摘掉（父被摘 → 子级联消失，不留孤儿节点）。
            $all = $this->rejectMaskedMenus($all);

            // 按 parent_id 分组（约束同上面的查询：is_menu=1 + status=1）
            $byParentId = $all->groupBy('parent_id');

            // 手工把 children 关系塞进模型 → toNode() 的 relationLoaded('children') 为 true
            foreach ($all as $node) {
                $node->setRelation('children', $byParentId->get($node->getKey(), collect()));
            }

            $roots = $byParentId->get(0, collect())
                ->map(fn (AdminRuleMenu $m) => $this->toNode($m))
                ->all();

            return $roots;
        });

        // ⚠️ 多语言标题在**缓存之外**解析 —— 缓存 key 不区分 locale，把标题写死进缓存会让切语言后 60s 内仍是旧语言。
        $tree = $this->localizeTitles($tree);

        // ⚠️ **href 同样在缓存之外解析** —— `route()` 出来的是带 host 的绝对地址，而缓存 key 不含 host ⇒ 缓存里存绝对地址 = 把一个主机的域名发给另一个主机。
        $tree = $this->resolveHrefs($tree);

        $this->treeMemo[$key] = $tree;

        return $tree;
    }

    /** 剔掉被**遮罩**的菜单节点（父被摘 → 子级联消失）。⚠️ 必须级联 —— 否则侧栏会出现「父没了子还在」的孤儿节点。
     *
     * @param  Collection<int,AdminRuleMenu>  $menus
     * @return Collection<int,AdminRuleMenu>
     */
    protected function rejectMaskedMenus($menus)
    {
        try {
            $mask = app(Mask::class);
        } catch (\Throwable $e) {
            return $menus;   // 引擎包不可用 → 不遮罩（fail-open）
        }

        $removedIds = [];

        // 迭代到稳定：父被摘 → 子被摘 → 孙被摘（菜单层级不深，几轮就收敛）
        do {
            $changed = false;
            foreach ($menus as $m) {
                if (in_array((int) $m->getKey(), $removedIds, true)) {
                    continue;
                }
                if ($mask->isMasked(MaskTarget::Menu, (string) $m->name)
                    || in_array((int) $m->parent_id, $removedIds, true)) {
                    $removedIds[] = (int) $m->getKey();
                    $changed = true;
                }
            }
        } while ($changed);

        if ($removedIds === []) {
            return $menus;
        }

        return $menus->reject(fn ($m) => in_array((int) $m->getKey(), $removedIds, true));
    }

    /** 当前遮罩集合的指纹（进菜单缓存 key）。 */
    protected function maskFingerprint(): string
    {
        // ⚠️ **请求级 memo** —— 遮罩集合在 boot 期定好（插件登记）→ 请求内不变。而指纹要 sort + implode + md5（实测 ~0.004ms/次），每次算 key 都算一遍就是白算。
        return $this->maskFingerprintMemo ??= $this->computeMaskFingerprint();
    }

    /** 遮罩指纹的实际计算（见 {@see maskFingerprint()}）。 */
    protected function computeMaskFingerprint(): string
    {
        try {
            $mask = app(Mask::class);
            $all = $mask->all();
        } catch (\Throwable $e) {
            return 'none';
        }

        $parts = [];
        foreach ($all as $target => $list) {
            foreach (array_keys($list) as $id) {
                $parts[] = $target.':'.$id;
            }
        }
        sort($parts);

        return $parts === [] ? 'none' : substr(md5(implode('|', $parts)), 0, 8);
    }

    /**
     * 剔掉「本地没有该插件代码」的插件菜单节点 —— 否则侧栏渲染出点不动的死链；判据 = **磁盘上 `addons/<name>/` 存在**（不查 DB）。
     *
     * @param  Collection<int,AdminRuleMenu>  $menus
     * @return Collection<int,AdminRuleMenu>
     */
    protected function rejectUnavailableAddonMenus(Collection $menus): Collection
    {
        $local = $this->localAddonNames();

        // 取不到插件列表 → fail open（不过滤）。宁可多显示，不要整棵菜单消失。
        if ($local === null) {
            return $menus;
        }

        return $menus->reject(function (AdminRuleMenu $m) use ($local) {
            $addon = $m->addon_name;   // 由 name 前缀反推（`addon.<x>.…` → `x`）

            return $addon !== null && ! in_array($addon, $local, true);
        });
    }

    /**
     * 本地磁盘上存在的插件名列表；取不到返回 null（= 无法判定，调用方 fail open）。
     *
     * @return list<string>|null
     */
    protected function localAddonNames(): ?array
    {
        try {
            $all = app(AddonManager::class)->all();

            return array_values($all->map(fn ($m) => (string) $m->name)->all());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 按当前 locale 解析菜单标题（递归）；⚠️ 多语言**以「定义文件」为准** —— 核心菜单的英文原文在 `config/rbac.php` 的规则树里（`admin` / `web` / `api` 三个分区）。
     */
    protected function localizeTitles(array $nodes): array
    {
        $locale = app()->getLocale();
        $core = $this->coreMenuTitles();

        foreach ($nodes as &$node) {
            $i18n = is_array($node['title_i18n'] ?? null) ? $node['title_i18n'] : [];
            $localized = $i18n[$locale] ?? null;

            if (is_string($localized) && $localized !== '') {
                $node['title'] = $localized;
            } else {
                $source = $core[$node['key'] ?? ''] ?? (string) ($node['title'] ?? '');
                $node['title'] = $source !== '' ? __($source) : $source;
            }

            if (! empty($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->localizeTitles($node['children']);
            }
        }
        unset($node);

        return $nodes;
    }

    /**
     * 解析菜单 href（递归）—— **在缓存之外**做。⚠️ **为什么必须在缓存外**：`route()` 生成的是**带 host 的绝对地址**，而菜单树的缓存 key **不含 host** ⇒ 缓存里只留 `menu_url` / `menu_route` 两个**原始值**，href 每次按**本次请求的 host** 解析。
     */
    protected function resolveHrefs(array $nodes): array
    {
        foreach ($nodes as &$node) {
            $node['href'] = AdminRuleMenu::resolveHrefOf(
                $node['menu_url'] ?? null,
                $node['menu_route'] ?? null,
            );

            if (! empty($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->resolveHrefs($node['children']);
            }
        }
        unset($node);

        return $nodes;
    }

    /**
     * 菜单标题解析（对外）—— 与侧栏渲染**同一套口径**：核心菜单取定义文件英文原文 → `__()`，其余取 DB 标题 → `__()`。⚠️ 管理页（权限规则列表 / 角色权限树）显示的也是菜单名，必须和侧栏同语言（否则中文站看到英文）。
     */
    public function titleFor(?string $key, ?string $dbTitle): string
    {
        $core = $this->coreMenuTitles();
        $source = $core[(string) $key] ?? (string) $dbTitle;

        return $source !== '' ? __($source) : $source;
    }

    /** 核心规则的标题映射（**定义文件为准**）：rule name → 英文原文（多语言 key）。⚠️ 不用 DB 的 title：那是 `system:rbac-sync` 的快照 —— 没跑同步的存量库还是旧中文，跑过的也可能被后台改过。
     *
     * @return array<string,string>
     */
    protected function coreMenuTitles(): array
    {
        static $map = null;

        if ($map !== null) {
            return $map;
        }

        return $map = app(FrameworkRuleTree::class)->titles();
    }

    /** 当前用户权限过滤后的侧栏树。过滤在 cache 外执行（避免跨用户串数据）。 */
    public function treeFor(?Admin $admin): array
    {
        if (! $admin) {
            return [];
        }

        // ⚠️ **请求级 memo** —— 权限过滤不便宜（实测 ~0.06ms/次），同一管理员算多次就是白算。
        $id = (int) $admin->getKey();

        return $this->treeForMemo[$id] ??= $this->filterTreeByPermissions($this->tree(), $admin);
    }

    /**
     * 当前用户能打开的**第一个菜单**（深度优先）—— 一个都没有时返回 `null`。⚠️ 判据 = **权限过滤后的树**（`treeFor`）→ 与侧栏看到的完全一致；容器节点（只有子菜单、自己没链接）不算 → 继续往子级找。
     */
    public function firstMenuFor(?Admin $admin): ?array
    {
        return $this->firstLinkableNode($this->treeFor($admin));
    }

    /** 深度优先找第一个「有链接」的菜单节点。 */
    protected function firstLinkableNode(array $nodes): ?array
    {
        foreach ($nodes as $node) {
            $href = trim((string) ($node['href'] ?? ''));
            if ($href !== '' && $href !== '#') {
                return $node;
            }

            $child = $this->firstLinkableNode($node['children'] ?? []);
            if ($child !== null) {
                return $child;
            }
        }

        return null;
    }

    /** 递归按 permission 过滤。父菜单被过滤 → 子菜单即使有权也不显示。 */
    protected function filterTreeByPermissions(array $nodes, Admin $admin): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $children = $this->filterTreeByPermissions($node['children'] ?? [], $admin);
            if ($this->nodeVisible($node, $admin)) {
                // ⚠️ **必须用 `array_merge`（不是 `+`）** —— `+` 遇到同名字键**左边优先**，`children` 会保留**过滤前**的原始子节点 → 父菜单可见时子菜单**全都不按权限过滤**。
                $result[] = array_merge($node, ['children' => $children]);
            }
        }

        return $result;
    }

    protected function nodeVisible(array $node, Admin $admin): bool
    {
        $permName = $node['key'] ?? $node['name'] ?? null;
        if (! $permName) {
            return true;
        }

        // 非菜单节点（动作 permission）：直接 can 检查
        if (! ($node['is_menu'] ?? false)) {
            try {
                return (bool) $admin->hasPermissionTo($permName, 'admin');
            } catch (\Throwable $e) {
                return true;
            }
        }

        // 菜单节点：派生式 — 检查 user 是否持有 menu 资源前缀下的任一 action
        $resource = $this->menuResourceMap()[$permName]
            ?? $this->deriveAddonResource($permName);

        if ($resource === null) {
            // 未注册 mapping 的自定义菜单，菜单名本身就是 permission（兼容 老数据）
            try {
                return (bool) $admin->hasPermissionTo($permName, 'admin');
            } catch (\Throwable $e) {
                return true;
            }
        }

        try {
            $engine = app(RbacEngine::class);
            foreach ($engine->getUserPermissions((int) $admin->getKey(), 'admin') as $p) {
                if ($p === '*') {
                    return true;
                }
                if ($p === $resource || str_starts_with($p, $resource.'.')) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return true;
        }

        return false;
    }

    /**
     * 核心菜单 → 资源前缀映射；新增 builtin 菜单若挂动作节点需在此注册（键 = 菜单规则名 `admin.<资源>.menu`）。
     *
     * @return array<string, string> menu name → resource prefix
     */
    protected function menuResourceMap(): array
    {
        return [
            'admin.user.menu' => 'admin.user',
            // ⚠️「用户管理」独立成一级菜单后的**容器** —— 容器与二级菜单映射到**同一个资源前缀**，两者可见性永远一致；不注册的话存量角色会整组看不到「用户管理」。
            'admin.user_management.menu' => 'admin.user',
            // ⚠️「用户管理」下的另外两个入口（前台侧）—— 与「权限管理」下的后台侧分开放。
            'admin.user_group.menu' => 'admin.user_group',
            'admin.user_rule.menu' => 'admin.user_rule',
            // ⚠️「权限管理」下的**后台侧**入口。
            'admin.admin.menu' => 'admin.admin',
            'admin.region.menu' => 'admin.region',
            'admin.media.menu' => 'admin.media',
            'admin.rule.menu' => 'admin.rule',
            'admin.log.menu' => 'admin.log',
            // v3.x 解耦迁移：顶级菜单名 `admin.marketplace.menu`
            'admin.marketplace.menu' => 'admin.marketplace',
            'admin.setting.menu' => 'admin.setting',
            'admin.role.menu' => 'admin.role',
        ];
    }

    /**
     * 插件菜单的资源前缀 = **端 + 插件名**：`admin.addon.<addon>.<path>` → `admin.addon.<addon>`；持有该插件下任一权限即可见其菜单。⚠️ 端取自菜单规则名自身（后台 → `admin.addon.<addon>`；前台 → `web.addon.<addon>`）。
     */
    protected function deriveAddonResource(?string $menuName): ?string
    {
        if (! $menuName) {
            return null;
        }

        $addon = RuleNaming::addonOf($menuName);
        if ($addon === null) {
            return null;
        }

        $guard = RuleNaming::guardOf($menuName) ?: 'admin';

        return $guard.'.addon.'.$addon;
    }

    /**
     * 单条记录 → 侧栏节点数组。⚠️ **节点里不含任何「跟当前路由有关」的标记** —— 树是**跨路由共享**的缓存产物 ⇒ 节点里一旦烘进路由相关的东西，就必然出现陈旧数据；「当前项高亮 / 展开祖先链」由**前端自己算**。
     */
    protected function toNode(AdminRuleMenu $m): array
    {
        // ⚠️ `children` 关系只有 `tree()` 手工塞的那一份（`setRelation`）—— 模型上已没有 `children()` 关系可 lazy load。
        $children = $m->children
            ->map(fn (AdminRuleMenu $c) => $this->toNode($c))
            ->all();

        return [
            'id' => $m->id,
            'parent_id' => $m->parent_id,
            'title' => $m->title,
            // i18n：多语言标题原值（当前语言在缓存外由 localizeTitles() 解析）
            'title_i18n' => $m->title_i18n,
            'key' => $m->name,
            'is_menu' => (bool) $m->is_menu,
            'menu_route' => $m->menu_route,
            'menu_url' => $m->menu_url,
            'target_type' => $m->target_type,
            'target_url' => $m->menu_url,
            'menu_icon' => $this->resolveIcon($m),
            'sort' => $m->sort,
            'is_active' => (bool) $m->status,
            // 顶级菜单「展开」标记 —— 侧栏据此把它的二级菜单按一级平铺（见 ConsoleController::menu）
            'is_expand' => (bool) $m->is_expand,
            'addon_name' => $m->addon_name,
            'permissions' => [],
            'has_children' => count($children) > 0,
            // ⚠️ **href 不在缓存里算** —— `route()` 生成的是**带 host 的绝对地址** ⇒ 缓存 key 不含 host 时会把 A 主机的地址发给 B 主机。
            'href' => null,
            'children' => $children,
        ];
    }

    /**
     * 菜单图标 —— **只有 Tabler 一套**（图标字体）。⚠️ **空值不再瞎猜** —— 原先拿规则名末段拼 heroicons 风格的名字（`forum_post` → `forum-post`）→ 渲染空白。
     */
    protected function resolveIcon(AdminRuleMenu $m): string
    {
        $raw = trim((string) $m->menu_icon);

        if ($raw === '') {
            return '';
        }

        // 图片 URL —— 不是字体图标，原样返回
        if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:image/')) {
            return $raw;
        }
        // 取 `ti ti-xxx` 里的 xxx

        // ⚠️ **形态不合法 → 返回空串**（不渲染图标），不要原样透传 —— 图标名会流进前端 innerHTML → 注入面。
        if (! preg_match('/\bti-([a-z0-9]+(?:-[a-z0-9]+)*)\b/i', $raw, $mm)) {
            return '';
        }

        if (TablerIcons::has($mm[1])) {
            return $raw;
        }

        // 越界 → 回落 + 记日志（**不抛异常** —— 一个图标不该让整个后台菜单 500）
        try {
            Log::warning('菜单图标超出框架固定图标集，已回落为默认图标', [
                'rule' => (string) $m->name,
                'menu_icon' => $raw,
                'missed' => 'ti-'.$mm[1],
            ]);
        } catch (\Throwable $e) {
            // 日志失败不该影响渲染
        }

        return self::FALLBACK_ICON;
    }

    /** 树缓存的 key —— **带缓存代次号**；菜单变更（插件装卸 / 角色调整 / 菜单 CRUD）后侧栏最多陈旧 60s。 */
    protected function cacheKey(): string
    {
        return self::CACHE_KEY.':v'.$this->cacheVersion().':'.$this->maskFingerprint();
    }

    /**
     * 缓存代次（跨进程共享 → 写在 cache store 里，不在进程内 static）。⚠️ **请求级 memo** —— 代次号进每一个树缓存 key ⇒ 每次算 key 都要读一次共享缓存；**跨进程换代** → 本请求仍用旧代次号，最多延迟一个请求；**同进程**换代（{@see flushCache()}）会清掉本 memo → 写侧立即生效。
     */
    protected function cacheVersion(): int
    {
        if ($this->cacheVersionMemo !== null) {
            return $this->cacheVersionMemo;
        }

        try {
            return $this->cacheVersionMemo = (int) (Cache::get(self::VERSION_KEY) ?? 1);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** 作废全部树缓存（换一代次号）。 */
    public function flushCache(): void
    {
        try {
            Cache::forever(self::VERSION_KEY, $this->cacheVersion() + 1);
        } catch (\Throwable $e) {
            // 缓存不可用 — 下次请求自愈
        }

        // ⚠️ **本进程的两层 memo 都要清** —— 否则换代后本请求仍读到旧树（静默失效）。
        $this->cacheVersionMemo = null;
        $this->treeMemo = [];
        $this->treeForMemo = [];
        $this->maskFingerprintMemo = null;
    }
}
