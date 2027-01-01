<?php

namespace App\Common\Support\Area;

use Illuminate\Support\Facades\Log;

/**
 * **端注册表** —— 「端（area）」的唯一真源；一条记录只存框架真要用的字段。
 * ⚠️ **端与域正交**（端 `teacher` 可复用 admin 域）；预置三端 `admin` / `web` / `api` 不许插件覆盖，插件端由引擎 boot 期写入。
 */
final class AreaRegistry
{
    /** 框架自带三端 —— **插件不允许覆盖**。 */
    public const FRAMEWORK_AREAS = ['admin', 'web', 'api'];

    /**
     * 后台端 URL 前缀 —— 全仓唯一真源。
     * ⚠️ 不用 `config('admin.route_prefix')`：路由组一直写死 `prefix('admin')`，改配置只会让判端漂移、路由不动。
     */
    public const PREFIX_ADMIN = 'admin';

    /**
     * api 端 URL 前缀 —— 全仓唯一真源。
     * ⚠️ 不用 `config('api.route_prefix')`：插件接口前缀由引擎写死（`api/addon/<插件名>`）、前端也写死 `/api/…` → 改配置只会让两边对不上。
     */
    public const PREFIX_API = 'api';

    /** 框架**只关心**的字段（引擎传进来的其余字段不存 —— 框架不替插件保管）。
     * @var array<int, string>
     */
    private const FIELDS = [
        'domain', 'guard', 'middleware', 'url_prefix', 'namespace_dir', 'enabled_env',
    ];

    /** @var array<string, array<string, mixed>> 端标识 → 属性 */
    private static array $areas = [];

    private static bool $booted = false;

    /**
     * 预置框架三端。
     * ⚠️ 幂等 —— 可重复调用（测试隔离用 `reset()` 后再 `boot()`）。
     */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        self::put('admin', [
            'domain' => 'admin',
            'guard' => 'admin',
            'middleware' => 'admin.auth',
            'url_prefix' => self::PREFIX_ADMIN,
            'namespace_dir' => 'Admin',
        ]);

        self::put('web', [
            'domain' => 'user',
            'guard' => 'web',
            'middleware' => 'web.auth',
            // web 在根路径 → 前缀为空（命中「兜底端」逻辑，不参与前缀匹配）
            'url_prefix' => '',
            'namespace_dir' => 'Web',
        ]);

        self::put('api', [
            'domain' => 'user',
            'guard' => 'api',
            'middleware' => 'api.auth',
            'url_prefix' => self::PREFIX_API,
            'namespace_dir' => 'Api',
        ]);
    }

    /** 内部写入（**绕过「不许覆盖框架三端」的守卫**）—— 框架预置三端走这条。
     * @param  array<string, mixed>  $attrs
     */
    private static function put(string $area, array $attrs): void
    {
        self::$areas[$area] = array_intersect_key($attrs + self::defaults($area), array_flip(self::FIELDS));
    }

    /** 注册一个端（已存在则**覆盖**）。
     * ⚠️ 插件不允许覆盖框架三端 —— 否则插件声明一个叫 `admin` 的端就能改掉后台的域 / URL 前缀 / 中间件组。
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function register(string $area, array $attrs): void
    {
        self::boot();

        $area = trim($area);
        if ($area === '') {
            return;
        }

        if (in_array($area, self::FRAMEWORK_AREAS, true)) {
            Log::warning("[area-registry] 端 '{$area}' 是框架自带端，插件的声明已忽略（不允许覆盖框架三端）");

            return;
        }

        // ⚠️ 同名端已被占用 → 记 warning（后注册者覆盖），但不阻断（配置冲突，不是安全边界）。
        if (isset(self::$areas[$area])) {
            Log::warning("[area-registry] 端 '{$area}' 已被占用，被新的声明覆盖", ['area' => $area]);
        }

        self::put($area, $attrs);
    }

    /** 端属性的缺省值。 */
    private static function defaults(string $area): array
    {
        return [
            'domain' => 'user',
            'guard' => $area,
            'middleware' => null,
            'url_prefix' => $area,
            'namespace_dir' => ucfirst($area),
            'enabled_env' => null,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        self::boot();

        return self::$areas;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $area): ?array
    {
        self::boot();

        return self::$areas[$area] ?? null;
    }

    public static function has(string $area): bool
    {
        self::boot();

        return isset(self::$areas[$area]);
    }

    /** 该端落在哪个域（`admin` / `user`）；认不出来 → null。 */
    public static function domainOf(string $area): ?string
    {
        $attrs = self::get($area);

        return $attrs === null ? null : (string) $attrs['domain'];
    }

    /**
     * 该端落在哪个域 —— 认不出来时回落旧口径（`web`/`api` → user，其余 → admin）。
     * ⚠️ 回落分支只为「没注册就先用」的边界情形兜底。
     */
    public static function domainOfOrDefault(string $area): string
    {
        $domain = self::domainOf($area);

        if ($domain !== null) {
            return $domain;
        }

        return in_array($area, ['web', 'api'], true) ? 'user' : 'admin';
    }

    /** 该端的 `guard`（规则名首段）；认不出来 → null。 */
    public static function guardOf(string $area): ?string
    {
        $attrs = self::get($area);

        return $attrs === null ? null : (string) $attrs['guard'];
    }

    /** 某域覆盖的所有端。
     * @return array<int, string>
     */
    public static function areasOfDomain(string $domain): array
    {
        $out = [];

        foreach (self::all() as $area => $attrs) {
            if ((string) $attrs['domain'] === $domain) {
                $out[] = $area;
            }
        }

        return $out;
    }

    /** 该端的 URL 前缀（框架三端是常量或为空，插件端用注册时的值）。 */
    private static function urlPrefixOf(string $area): string
    {
        $attrs = self::get($area);
        if ($attrs === null) {
            return '';
        }

        return (string) $attrs['url_prefix'];
    }

    /**
     * 路径 → 端（**最长前缀优先**）。
     * ⚠️ 空前缀的端（web）不参与匹配 —— 它是兜底端，由调用方决定何时回落。
     */
    public static function areaByPrefix(string $path): ?string
    {
        $path = trim($path, '/');
        $hit = null;
        $hitLen = 0;

        foreach (array_keys(self::all()) as $area) {
            $prefix = trim(self::urlPrefixOf($area), '/');
            if ($prefix === '') {
                continue;
            }

            if ($path !== $prefix && ! str_starts_with($path, $prefix.'/')) {
                continue;
            }

            if (strlen($prefix) > $hitLen) {
                $hit = $area;
                $hitLen = strlen($prefix);
            }
        }

        return $hit;
    }

    /**
     * 路由名 → 端（**首段即端名**）。
     * ⚠️ 框架路由 `admin.xxx` 与插件路由 `<端>.addon.<插件>.<路径>` 同构 → 首段就是端。
     */
    public static function areaByRouteName(?string $routeName): ?string
    {
        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        $first = explode('.', $routeName)[0] ?? '';

        return self::has($first) ? $first : null;
    }

    /** 控制器类名 → 端：框架 `App\Admin\…` / 插件 `Addons\<X>\<目录>\…` 取目录名转小写后查注册表；
     * 其余（`App\Common\…` / `Addons\<X>\Common\…`）→ null（归属不明确 → 放行）。
     */
    public static function areaByClass(?string $class): ?string
    {
        if (! is_string($class) || $class === '') {
            return null;
        }

        $class = ltrim($class, '\\');
        $segments = explode('\\', $class);

        if (($segments[0] ?? '') === 'App' && isset($segments[1])) {
            return self::areaByNamespaceDir($segments[1]);
        }

        if (($segments[0] ?? '') === 'Addons' && isset($segments[2])) {
            return self::areaByNamespaceDir($segments[2]);
        }

        return null;
    }

    /** 命名空间目录名 → 端（大小写不敏感；`Common` 这类公共目录 → null）。 */
    private static function areaByNamespaceDir(string $dir): ?string
    {
        foreach (self::all() as $area => $attrs) {
            if (strcasecmp((string) $attrs['namespace_dir'], $dir) === 0) {
                return $area;
            }
        }

        return null;
    }

    /** 测试隔离用。 */
    public static function reset(): void
    {
        self::$areas = [];
        self::$booted = false;
    }
}
