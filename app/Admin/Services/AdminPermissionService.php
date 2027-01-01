<?php

namespace App\Admin\Services;

use App\Common\Models\Admin;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** 后台权限上下文：算出当前登录人持有哪些规则交给前端，前端据此把没权限的按钮藏起来（而不是点了才报错）。 */
class AdminPermissionService
{
    /**
     * **规则缺失即拒绝**的高危模块前缀 —— 这些模块决定「谁能进后台 / 谁能改权限 / 谁能改账号」；⚠️ 规则缺失时 fail-open = 任何登录管理员都能改权限（提权）→ 必须 fail-closed；⚠️ **「规则缺失」= 表里没有这一行**（`RbacEngine::existingRules()` 不看 `status`）→ 停用规则**不会**触发 fail-closed；存量站没跑 `php artisan system:rbac-sync` 时这些页面 403（明确报错，不静默放行）。
     *
     * @var array<int, string>
     */
    public const STRICT_RULE_PREFIXES = [
        'admin.admin.',           // 管理员（能建超管账号）
        'admin.role.',            // 角色（授权单元）
        'admin.rule.',            // 权限规则（后台端）
        // —— 「权限 / 账号」这一类的其余三块（2026-12-19 补）——
        'admin.user.',            // 用户管理（会员）—— 能改密码 / 改状态 = 能顶替别人的身份
        'admin.user_rule.',       // 用户规则（前台端 web / api 的权限规则）
        'admin.user_group.',      // 用户组（前台侧授权单元）
        // —— 2026-12-26 补：同样致命的四块（**规则缺失 = fail-closed**）——
        'admin.marketplace.',     // 插件装 / 卸 / 升 / 启停 = **任意 PHP 执行**；配置页能改市场凭据
        'admin.setting.',         // 系统设置（邮件凭据 / 验证码开关 / 三端入口开关 / 附件策略）
        'admin.addon.',           // **全部插件后台路由**（插件自带的后台动作一律按规则走）
        'admin.media.',           // 附件下载 / 删除（私有文件、证书）
        'admin.log.',             // 操作日志（审计证据：能删 = 能抹痕迹）
    ];

    public function __construct(
        private RbacEngine $engine,
    ) {}

    /** 规则是否属于「**缺失即拒绝**」的高危模块。 */
    public static function isStrictRule(string $rule): bool
    {
        foreach (self::STRICT_RULE_PREFIXES as $prefix) {
            if (str_starts_with($rule, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 规则**缺失**（表里没有这一行）时是否 **fail-closed**（拒绝）—— 「规则缺失 → 高危 fail-closed」的唯一判定口。⚠️ `.addon.` 豁免**只在这里声明一次**（插件的规则由插件自己声明，框架不替它兜底）；三个调用方（`AdminAuth` 中间件 / `RouteAccess::ruleToCheck()` / {@see self::can()}）必须都走这里，否则口径会漂。
     */
    public static function missingRuleDenied(string $rule): bool
    {
        return ! str_contains($rule, '.addon.') && self::isStrictRule($rule);
    }

    /** 当前登录的 admin 用户（未登录 / 非管理员 → `null`）。 */
    public function user(): ?Admin
    {
        $user = Auth::guard('admin')->user();

        return $user instanceof Admin ? $user : null;
    }

    /** 是否**后台全权** —— 有效授权含 `*`；⚠️ **没有 uid 直通** —— 全权只来自角色。 */
    public function isSuper(Admin|int|null $user): bool
    {
        $uid = $user instanceof Admin ? (int) $user->getKey() : (is_int($user) ? $user : 0);
        if ($uid <= 0) {
            return false;
        }

        return app(RbacEngine::class)->hasAdminScope($uid);
    }

    /**
     * 用户持有的规则名（admin guard）；⚠️ 超管返回 `['*']`（RbacEngine 的口径）—— 页面载荷里会转成 `super = true`。
     *
     * @return array<int, string>
     */
    public function grantedNames(?Admin $user): array
    {
        if (! $user) {
            return [];
        }

        return $this->engine->getRuleNames((int) $user->getKey(), 'admin');
    }

    /**
     * 用户是否持有某条规则。⚠️ **规则不存在 → 放行**（与 `AdminAuth` 中间件的 fail-open 同口径）；⚠️ **高危模块例外**：fail-closed（见 {@see self::missingRuleDenied()}）→ 前端也得跟着藏，否则「按钮能点、点完 403」。
     */
    public function can(?Admin $user, string $rule): bool
    {
        if (! $user || $rule === '') {
            return false;
        }

        if ($this->isSuper($user)) {
            return true;
        }

        if (! $this->engine->ruleExists($rule)) {
            return ! self::missingRuleDenied($rule);
        }

        return $this->engine->check($rule, (int) $user->getKey(), 'admin');
    }

    /**
     * 我能不能访问这个端点（**路由级**）—— 与 `admin.auth` 中间件同口径；⚠️ 与规则级的 {@see self::can()} 区分：那个问「有没有某条规则」，这个问「能不能访问这个路由」；⚠️ 路由不存在 → false（fail-closed）：后端会 404。
     */
    public function canAccessRoute(string $routeName, ?Admin $user = null): bool
    {
        $user ??= $this->user();

        return app(RouteAccess::class)->canAccessRoute($routeName, $user);
    }

    /**
     * 页面权限载荷 —— 注入 `window.__config.perms` 给前端用。
     *
     * @return array<string, mixed>
     */
    public function pagePayload(?string $routeName = null): array
    {
        $user = $this->user();
        $super = $this->isSuper($user);
        $granted = $this->grantedNames($user);

        if ($super) {
            $granted = [];   // 超管不用带规则清单（省体积）
        }

        if ($routeName === null) {
            $route = request()->route();
            $routeName = is_object($route) && method_exists($route, 'getName')
                ? (string) $route->getName()
                : '';
        }

        return [
            'super' => $super,
            'granted' => array_values(array_filter($granted, fn ($n) => $n !== '*')),
            // ⚠️ **只发本端已存在的规则名** —— 前端用它判「这条规则在库里存不存在」（不存在 → 放行，与后端 fail-open 同口径）；规则名首段就是端 → 按端分桶，别的端的规则名既用不上、又白占每个后台页面的 HTML 体积。
            'enabled' => $this->engine->existingRuleNames(null, AreaRegistry::areaByRouteName($routeName)),
            'actions' => $routeName !== '' ? $this->actionRules($routeName) : [],
        ];
    }

    /**
     * 本页的**动作规则表**（新增 / 编辑 / 删除 / 批量 / 查看）→ 给前端按钮显隐用。⚠️ **规则名 = 路由名** → 本页的动作规则 = 路由名去掉末段 + 动作后缀。
     */
    public function actionRules(string $routeName): array
    {
        $prefix = Str::beforeLast($routeName, '.');
        if ($prefix === '' || $prefix === $routeName) {
            return [];
        }

        return [
            'view' => $prefix.'.index',
            'create' => $prefix.'.create',
            'update' => $prefix.'.update',
            'delete' => $prefix.'.delete',
            // 批量改状态（批量删除不单开规则 —— 走 delete）
            'bulk' => $prefix.'.bulk-update',
            // ⚠️ **拖动排序是独立的一条规则**（`<模块>.sort`）—— 服务端 sort 端点按**路由名**推导规则（`admin.user_rule.sort` / `admin.rule.sort`）→ 前端也得按同一条判，否则「有 update 没 sort」的角色看得见拖动手柄、拖下去吃 403。
            'sort' => $prefix.'.sort',
        ];
    }
}
