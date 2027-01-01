<?php

namespace App\Admin\Controllers\Shell;

use App\Admin\Services\CacheManager;
use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use App\Common\Models\Admin;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\PageConfig;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 后台多 tab + iframe 控制台（渲染 admin::shell 视图）。
 * ⚠️ 顶级菜单的「展开」标记（`sys_admin_rule.is_expand`）→ 其二级菜单直接按一级平铺，全站最多一个。
 */
class ConsoleController extends AdminController
{
    public function index(Request $request): View
    {
        // ⚠️ 菜单一个都没有 → 壳页开出来是空壳（默认标签页无内容可开）→ 直接报错。
        $this->firstMenuOrFail($request->user('admin'));

        // ⚠️ 顶栏显示当前登录者本人的名字与角色 —— 写死「管理员」会让所有后台账号都显示成「管理员」。
        return $this->view->make('admin::shell', [
            'title' => __('admin.addon.admin_control_panel'),
            'pageTitle' => __('common.administrator.dashboard'),
            'active' => 'dashboard',
            'admin' => array_merge($this->adminPayload($request), [
                // ⚠️ `avatar_url` 存的是裸 path → 必须解析（云存储 → CDN；本地 → /storage/…）；`Admin` 没有 `avatar` 属性，别再写 `?->avatar`。
                'avatar_url' => $request->user('admin')?->avatarUrl(),
            ]),
            // 「清除缓存」下拉项（label / desc / commands 由 CacheManager 单点定义）—— 视图不调 Service。
            'cacheTypes' => app(CacheManager::class)->types(),
        ]);
    }

    /**
     * ⚠️ 判据 = 权限过滤后的菜单树（与侧栏一致）；壳页本身不挂 `admin.dashboard` 规则 —— 那条规则管仪表盘页面，挂上来会把「有菜单、但没仪表盘」的账号挡在门外。
     */
    private function firstMenuOrFail(?Admin $admin): array
    {
        $first = app(AdminMenuTreeService::class)->firstMenuFor($admin);

        if ($first === null) {
            abort(403, __('admin.addon.account_no_menu_permissions_admin_panel'));
        }

        return $first;
    }

    /**
     * ⚠️ 标签存在浏览器 sessionStorage 里，跨账号 / 跨权限变更都还在 —— 不按这份清单过滤，上一个账号留下的「控制台」标签会被原样恢复出来。
     *
     * @return array<int, string>
     */
    private function deniedMenuHrefs(Admin $admin): array
    {
        $service = app(AdminMenuTreeService::class);

        return array_values(array_diff(
            $this->linkableHrefs($service->tree()),
            $this->linkableHrefs($service->treeFor($admin)),
        ));
    }

    /**
     * @return array<int, string>
     */
    private function linkableHrefs(array $nodes): array
    {
        $out = [];

        foreach ($nodes as $node) {
            $href = trim((string) ($node['href'] ?? ''));
            if ($href !== '' && $href !== '#') {
                $out[] = $href;
            }

            foreach ($this->linkableHrefs($node['children'] ?? []) as $child) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /** iframe 内 admin.js fetch `/admin/menu` → linkadmin schema 数组。未登录返 401 JSON。 */
    public function menu(Request $request): JsonResponse
    {
        $u = $request->user('admin');
        if (! $u) {
            return ApiResponse::error('unauthenticated', 401, ['items' => []])->header(
                'Cache-Control',
                'no-store, must-revalidate',
            );
        }
        $tree = app(AdminMenuTreeService::class)->treeFor($u);

        $items = [];
        $convertChild = static function (array $child) use (&$convertChild) {
            $childTitle = (string) ($child['title'] ?? '');
            $childId = isset($child['id']) ? (string) $child['id'] : $childTitle;
            $href = (string) ($child['href'] ?? '');
            $subKids = [];
            foreach (($child['children'] ?? []) as $gc) {
                $gcOut = $convertChild($gc);
                if ($gcOut !== null) {
                    $subKids[] = $gcOut;
                }
            }
            if (! empty($subKids)) {
                return [
                    'id' => 'group-'.$childId,
                    'title' => $childTitle,
                    'type' => 0,
                    'menu_icon' => $child['menu_icon'] ?? null,
                    'children' => $subKids,
                ];
            }
            if ($href !== '' && $href !== '#') {
                return [
                    'id' => 'item-'.$childId,
                    'title' => $childTitle,
                    'type' => 1,
                    'menu_icon' => $child['menu_icon'] ?? null,
                    'href' => $href,
                    'openType' => '_component',
                ];
            }

            return null;
        };

        // ⚠️ 标记了「展开」的顶级菜单 → 其二级菜单直接按一级平铺；全站最多一个 —— 多个都被标记时只认第一个（按侧栏顺序），其余照常渲染成折叠组（不静默吞菜单）。
        $expandApplied = false;

        foreach ($tree as $group) {
            $groupTitle = (string) ($group['title'] ?? '');
            if ($groupTitle === '') {
                continue;
            }

            $groupId = isset($group['id']) ? (string) $group['id'] : $groupTitle;
            $groupHref = (string) ($group['href'] ?? '');
            $groupIcon = $group['menu_icon'] ?? null;
            $children = [];
            foreach (($group['children'] ?? []) as $child) {
                $out = $convertChild($child);
                if ($out !== null) {
                    $children[] = $out;
                }
            }

            if (! empty($children)) {
                if (! empty($group['is_expand']) && ! $expandApplied) {
                    $expandApplied = true;

                    // 分组自己若有链接 → 保留成一个普通顶级项（折叠组会把自己的 href 丢掉）
                    if ($groupHref !== '' && $groupHref !== '#') {
                        $items[] = [
                            'id' => 'item-'.$groupId,
                            'title' => $groupTitle,
                            'type' => 1,
                            'menu_icon' => $groupIcon,
                            'href' => $groupHref,
                            'openType' => '_component',
                        ];
                    }

                    // 二级菜单直接顶上来（各自仍可能是带自己子项的组）
                    foreach ($children as $child) {
                        $items[] = $child;
                    }

                    continue;
                }

                $items[] = [
                    'id' => 'group-'.$groupId,
                    'title' => $groupTitle,
                    'type' => 0,
                    'menu_icon' => $groupIcon,
                    'children' => $children,
                ];
            } elseif ($groupHref !== '' && $groupHref !== '#') {
                $items[] = [
                    'id' => 'item-'.$groupId,
                    'title' => $groupTitle,
                    'type' => 1,
                    'menu_icon' => $groupIcon,
                    'href' => $groupHref,
                    'openType' => '_component',
                ];
            }
        }

        return ApiResponse::success($items)->header('Cache-Control', 'no-store, must-revalidate')
            ->header('X-Admin-Menu-Count', (string) count($items));
    }

    /** iframe 内 admin.js fetch `/admin/config` → 完整 `link.config.json`；关键：`menu.data = '/admin/menu'` → 自动 fetch menu()。 */
    public function config(Request $request): JsonResponse
    {
        // ⚠️ 端点**挂了 `admin.auth`**（路由层）—— 未登录由中间件返 401 JSON 信封；这里只处理「已登录但**菜单一个都没有**」→ 与壳页同一把闸：403（别给一个开不出内容的壳）。
        $admin = $request->user('admin');
        $first = $this->firstMenuOrFail($admin);
        $denied = $this->deniedMenuHrefs($admin);

        $site = [
            'home' => url('/'),
            'name' => config('app.name'),
        ];
        // ⚠️ 色板真源 = PageConfig::theme()（内容页的 window.__config.theme 也取它）—— 别在这里再抄一份。
        $theme = PageConfig::theme();

        return ApiResponse::success([
            'logo' => [
                'title' => $site['name'],
                'sub' => 'v2.x',
                'image' => '',
                'href' => url('/'),
            ],
            'site' => $site,
            'theme' => $theme,
            'menu' => ['data' => '/'.AreaRegistry::PREFIX_ADMIN.'/menu'],
            // ⚠️ tab 配置 —— 缺 index 段 → 登录后一个标签都不开；默认页 = 当前管理员的第一个菜单（写死仪表盘会开出一个 403 的空标签）。
            'tab' => [
                'session' => true,
                'max' => 30,
                'frameMax' => 12,
                'denied' => $denied,
                'index' => $first ? [
                    'id' => 'menu-'.($first['id'] ?? 'first'),
                    'href' => (string) $first['href'],
                    'title' => (string) $first['title'],
                ] : [
                    'id' => 'dashboard',
                    'href' => route('admin.dashboard'),
                    'title' => 'Dashboard',
                ],
            ],
            'request' => ['baseURL' => '', 'mock' => false],
        ])->header('Cache-Control', 'no-store, must-revalidate');
    }
}
