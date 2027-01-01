<?php

namespace App\Common\Support;

use App\Common\Support\Area\AreaRegistry;
use Illuminate\Routing\Route;

/**
 * 三端入口开关（admin / api / web）的**统一读法 + 兜底执行**；只关入口（路由），不关能力。
 * ⚠️ 缺省必须为「开」（`config('entry.enabled.*')` 缺失时返 true）；插件在自己 SP 里直接 `Route::get(...)` 会绕开 area 机制 → 只关路由会漏。
 */
final class EntryGate
{
    /** 兜底端（路径认不出归属时归它）。 */
    public const DEFAULT_AREA = 'web';

    /** **全部已注册的端**（框架三端 + 插件声明的端）。
     * @return array<int, string>
     */
    public static function areas(): array
    {
        return array_keys(AreaRegistry::all());
    }

    /** 某一端是否开启。
     * @param  string  $area  admin|api|web
     */
    public static function enabled(string $area): bool
    {
        // ① 宿主统一开关优先（`config/entry.php` 的 `enabled.<端>`）—— 站点管理员可以一键关掉某个端（含插件声明的端），不必改插件。
        if (config()->has('entry.enabled.'.$area)) {
            return (bool) config('entry.enabled.'.$area);
        }

        // ② 插件自定义端的开关（`entry.areas.<端>`）—— 插件自己在 register() 里按 `enabled_env` 读 env 固化（框架不写死端名）。
        // ⚠️ 不入库（插件 `config.php` 会被播种进 DB）；必须在 `config:cache` 之前固化 —— 缓存时跳过 .env 加载，运行期 `env()` 返 null。
        if (config()->has('entry.areas.'.$area)) {
            return (bool) config('entry.areas.'.$area);
        }

        return true;
    }

    /**
     * 「跨端一键登录」能力是否开启（与三端开关是两个维度：三端管「这一端在不在」，本开关管「还允不允许跨端复用会话登录」）。
     * ⚠️ 关闭后四处一起失效：登录页横幅、两条 `switch-from-*` 路由、两条接口内再判（防路由缓存）、admin 绑定账号入口；不含 `/logout/confirm`。
     */
    public static function crossLoginEnabled(): bool
    {
        return (bool) config('entry.cross_login', true);
    }

    /** 「跨端一键登录」入口是否**可用**：能力开关开着 **且** 对端那一端也开着（缺一不可）。
     * @param  string  $otherArea  对端：admin|web
     */
    public static function crossLoginAvailable(string $otherArea): bool
    {
        return self::crossLoginEnabled() && self::enabled($otherArea);
    }

    /**
     * 「绑定前台用户」入口是否可用（`sys_admin.user_id` —— 「后台 ↔ 前台」一键登录的**前提**）。
     * ⚠️ 判「跨端开关开且 web 端开」：web 端整个关掉时绑定没有任何意义。
     */
    public static function crossLoginBindEnabled(): bool
    {
        return self::crossLoginAvailable('web');
    }

    /**
     * 兜底层：命中的路由属于被关掉的那一端 → 404。
     * ⚠️ `RouteMatched` 在 `Router::runRoute()` 里派发 —— 路由已匹配、中间件还没跑，所以这里 abort 能挡住 controller 与路由中间件。
     */
    public static function assertRouteAllowed(Route $route): void
    {
        $area = self::areaOfRoute($route);

        if ($area !== null && ! self::enabled($area)) {
            abort(404);
        }
    }

    /**
     * 路径 → 端（**不依赖路由**，请求还在路由匹配之前也能用）。
     * ⚠️ 使用方：全局的「未登录跳哪张登录页」回调（`bootstrap/app.php` 的 `redirectGuestsTo`）。
     */
    public static function areaForPath(string $path): string
    {
        // ⚠️ 最长前缀优先 —— 插件声明的端（如 `staff`）与框架三端同表匹配；认不出来 → 兜底端 `web`。
        return AreaRegistry::areaByPrefix($path) ?? self::DEFAULT_AREA;
    }

    /** 路由属于哪一端？认不出来返回 null（放行）。 */
    private static function areaOfRoute(Route $route): ?string
    {
        // ⚠️ 先按 controller 命名空间判端（本仓的 area 约定写在命名空间里）：`App\Api\Controllers\…` → api · `Addons\<X>\Api\Controllers\…` → api · `Addons\<X>\Web\Controllers\…` → web · `App\Admin\Controllers\…` → admin。
        //    这是唯一准确的判据（不是由 URL 前缀决定）；用 `getAction('uses')` 而不是 `getController()` —— 后者会实例化 controller（多一次容器解析）。
        $uses = $route->getAction('uses');

        if (is_array($uses)) {
            $class = isset($uses[0]) && is_string($uses[0]) ? $uses[0] : null;
        } elseif (is_string($uses)) {
            // 'App\Foo@method' → 'App\Foo'；'Closure' → 'Closure'（后面认不出来 → 走路径兜底）
            $class = str_contains($uses, '@') ? strstr($uses, '@', true) : $uses;
        } else {
            $class = null;   // Closure 对象 / 无 action
        }

        if ($class !== null && $class !== '') {
            $area = self::areaOfClass($class);

            if ($area !== null) {
                return $area;
            }
        }

        // ⚠️ 命名空间判不出端（闭包端点 / `App\Common\Controllers\*` / `Addons\<X>\Common\Controllers\*`）
        //    → 回落到路径判端：`/api/*` 一律算 api。这条兜底必须留着 —— 框架的 `/api/_ping` 就是闭包端点。
        $prefix = AreaRegistry::PREFIX_API;
        if ($prefix !== '') {
            $uri = $route->uri();
            if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                return 'api';
            }
        }

        return null;
    }

    /**
     * controller 类名 → area；本仓的 area 约定**写在命名空间里**：`App\Admin\Controllers\…` → admin。
     * ⚠️ `App\Common\Controllers\*` / `Addons\<Name>\Common\Controllers\*` → 归属不明确 → null（放行）。
     */
    private static function areaOfClass(string $class): ?string
    {
        // ⚠️ 端集合动态（框架三端 + 插件声明的端）—— 插件的控制器命名空间 `Addons\<X>\<端目录>\…` 也能判出端。
        return AreaRegistry::areaByClass($class);
    }
}
