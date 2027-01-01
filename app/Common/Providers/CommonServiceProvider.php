<?php

namespace App\Common\Providers;

use App\Common\Drivers\Addon\AbilityLabelResolver;
use App\Common\Drivers\Addon\AddonManifestResolver;
use App\Common\Drivers\Addon\AreaRegistrarAdapter;
use App\Common\Drivers\Addon\ConfigStoreAdapter;
use App\Common\Drivers\Addon\EditorRegistrarAdapter;
use App\Common\Drivers\Addon\MenuCacheAdapter;
use App\Common\Drivers\Addon\OperationLoggerAdapter;
use App\Common\Drivers\GuardUserProvider;
use App\Common\Events\AddonsLoaded;
use App\Common\Listeners\BindQueryParameters;
use App\Common\Models\Admin;
use App\Common\Services\Addon\AddonConfigReader;
use App\Common\Services\Addon\AddonIcons;
use App\Common\Services\Addon\AddonStyles;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\AttachmentUrlService;
use App\Common\Services\Attachment\UploadService;
use App\Common\Services\Auth\AccountCache;
use App\Common\Services\Auth\AuthLinkService;
use App\Common\Services\Config\SettingsProjector;
use App\Common\Services\Config\SettingsReader;
use App\Common\Services\Config\SettingsService;
use App\Common\Services\Editor\EditorRegistry;
use App\Common\Services\Editor\EditorShapeRegistry;
use App\Common\Services\Locale\LocaleService;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Services\Sms\SmsManager;
use App\Common\Services\Storage\StorageDiskRegistry;
use App\Common\Services\Verify\SmsCodeService;
use App\Common\Services\Verify\VerifyCodeService;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Captcha\CaptchaManager;
use App\Common\Support\Captcha\ImageCaptchaProvider;
use App\Common\Support\EntryGate;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RuleInspector;
use App\Common\Support\Rbac\RuleRegistrar;
use App\Common\Support\Redact\RedactRegistry;
use App\Common\Support\Schema\MigrationLedger;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
// ⚠️ 取别名：Facades\View 已占用短名 View
use Illuminate\View\View as ViewInstance;
use LinkAdmin\AddonEngine\AddonEngineServiceProvider;
use LinkAdmin\AddonEngine\Contracts\AddonAbilityLabelResolver;
use LinkAdmin\AddonEngine\Contracts\AddonConfigStore;
use LinkAdmin\AddonEngine\Contracts\AddonEditorRegistrar;
use LinkAdmin\AddonEngine\Contracts\AddonMenuCache;
use LinkAdmin\AddonEngine\Contracts\AddonOperationLogger;
use LinkAdmin\AddonEngine\Contracts\AddonRuleInspector;
use LinkAdmin\AddonEngine\Contracts\AddonRuleRegistrar;
use LinkAdmin\AddonEngine\Contracts\AreaRegistrar;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Events\AddonDisabled;
use LinkAdmin\AddonEngine\Events\AddonEnabled;
use LinkAdmin\AddonEngine\Events\AddonUninstalled;
use LinkAdmin\AddonEngine\Service\Mask;
use LinkAdmin\AddonEngine\Service\MaskTarget;

class CommonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ⚠️ 支付 SDK（yansongda/laravel-pay）的 HTTP 客户端修复**已迁到 pay 插件**（addons/pay/Providers/PayServiceProvider）—— 框架不再持有任何支付细节。

        // ⚠️ **停用即登出**的用户 provider（driver 名 `guard`，admin / web 两端共用）：停用账号在 provider 层就「取不到人」→ session 与「记住我」的 recaller cookie 一起失效；⚠️ 必须在 provider 第一次被解析前注册。
        $this->app['auth']->provider('guard', function ($app, array $config) {
            return new GuardUserProvider($app['hash'], $config['model']);
        });

        // 插件引擎（4 件套）+ 共享 service 单例。
        $this->app->singleton(AddonManager::class);
        $this->app->register(AddonEngineServiceProvider::class);

        // 插件引擎 → 宿主能力的契约绑定（5 个 Contracts 接口 = 框架交给引擎的唯一接缝）；引擎对未绑定的契约**优雅降级**（跳过该步，不报错）→ 绑定顺序不影响启动，但全部绑上才是完整行为。
        $this->app->singleton(AddonRuleRegistrar::class, RuleRegistrar::class);
        // ⚠️ **规则只读查询**（引擎体检用）—— 引擎不认 `App\` → 查表 / 判命名规范由宿主回答。
        $this->app->singleton(AddonRuleInspector::class, RuleInspector::class);

        // ⚠️ **端注册器** —— 插件声明的自定义端（`addon.json` 的 `areas` 段）写进框架的端注册表；绑定在**这里**（而不是引擎里）→ 引擎包保持零 `App\` 引用。
        $this->app->singleton(AreaRegistrar::class, AreaRegistrarAdapter::class);
        $this->app->singleton(AddonMenuCache::class, MenuCacheAdapter::class);
        $this->app->singleton(AddonConfigStore::class, ConfigStoreAdapter::class);
        $this->app->singleton(AddonEditorRegistrar::class, EditorRegistrarAdapter::class);
        $this->app->singleton(AddonOperationLogger::class, OperationLoggerAdapter::class);
        // 能力标识 → 中文名（引擎零业务，称呼由宿主给）—— 真源 = `config/abilities.php`。
        $this->app->singleton(AddonAbilityLabelResolver::class, AbilityLabelResolver::class);

        $this->app->singleton(AuthLinkService::class);
        $this->app->singleton(CaptchaManager::class);
        $this->app->singleton(SmsManager::class);
        $this->app->singleton(SmsCodeService::class);
        // 验证码统一引擎（短信 / 邮件 / 语音共用一张表）
        $this->app->singleton(VerifyCodeService::class);
        $this->app->singleton(UploadService::class);
        $this->app->singleton(AttachmentService::class);
        $this->app->singleton(AttachmentUrlService::class);
        $this->app->singleton(RuleRegistrar::class);
        $this->app->singleton(EditorRegistry::class);
        // 存储磁盘注册表 —— 磁盘标识 = 存储插件名（插件自己声明 exclusive_groups 含 storage）
        $this->app->singleton(StorageDiskRegistry::class);
        // 脱敏规则注册表 —— 插件登记「哪些字段 / 哪些值要脱敏」；⚠️ **必须单例**：插件注册规则与中间件读取规则要落在**同一个实例**上，否则规则全丢（且零报错）。
        $this->app->singleton(RedactRegistry::class);
        // 上传响应形状注册表 —— 各 editor addon 在自己的 plugin.php 里注册自己的形状
        $this->app->singleton(EditorShapeRegistry::class, function () {
            $r = new EditorShapeRegistry;
            $r->registerGeneric();

            return $r;
        });

        // RBAC 引擎 —— 必须单例：内部有请求级 memo 缓存，不是单例则每次重建 → 缓存失效 + 重复查库。
        $this->app->singleton(RbacEngine::class, fn () => new RbacEngine);

        // ⚠️ **插件配置读取器必须单例** —— 它持有**请求级**的整表快照 memo：不绑单例则每次 new 一个（memo 恒空 + 反射开销 × 全仓 789 个 `addon_config()` 调用点）。
        //    ⚠️ **单例 ≠ 进程级** —— 容器在 php-fpm 下**每请求重建** → 实例属性天然是**请求级**的，别的进程改了配置，本请求下一次读照样见新值（跨进程失效不受影响）。
        $this->app->singleton(AddonConfigReader::class);

        // ⚠️ **系统设置读取器必须单例** —— 同上：持有**请求级**的整表快照 memo。
        $this->app->singleton(SettingsReader::class);
        // ⚠️ **设置 schema 必须单例** —— `setting()` 每次取值都要解析它。
        $this->app->singleton(\App\Common\Services\Config\SettingSchemaService::class);

        // ⚠️ **菜单树服务必须单例** —— 持有**请求级**的树 / 权限过滤结果 memo（`app()` 每次 new 的话 memo 永远为空）。
        $this->app->singleton(AdminMenuTreeService::class);

        // ⚠️ **账号行缓存必须单例** —— 持有**请求级**的账号行 memo（三端取身份都走它）。
        $this->app->singleton(AccountCache::class);

        // ⚠️ **迁移台账表** —— config 的 `database.migrations.table` 改名后，存量库的旧台账表要物理改名。
        //    挂在 `resolving` 上（不是覆写绑定）—— 框架的 `MigrationServiceProvider` 是**延迟 provider**（首次解析 `migration.repository` 时才 register → 会把我们的绑定覆盖掉）；`resolving` 回调在对象**构造完之后、任何人读它之前**触发 → 改名赶在 `getRan()` 之前。
        $this->app->resolving('migration.repository', function ($repository, $app) {
            MigrationLedger::renameLegacyTable(
                $app['db'],
                $app['config']['database.migrations']['table'] ?? null
            );
        });
    }

    public function boot(): void
    {
        // ★ 框架内置字符图形验证码 provider（注册名 'image'）—— 插件 captcha 会抢占并让它自动让位（见 CaptchaManager::provider）；总开关 / 分端开关 = config('captcha.*')。
        $this->app->make(CaptchaManager::class)->register(new ImageCaptchaProvider);

        // Gate 超管直通 —— 只兜「插件自己 Gate::define + @can」的场景（框架自身判定不过 Gate）。
        // ⚠️ **判据 = 角色**：有效授权含 `*` → 直通；不再有 uid 直通（管理员身份只有一个真相源 = RBAC）。
        Gate::before(function ($user, $ability) {
            if (! $user) {
                return null;
            }
            try {
                // ⚠️ admin guard 上登录的是**管理员**（`sys_admin`）—— 判定按其有效授权算（`*`）。
                if ($user instanceof Admin
                    && $user->isSuperAdmin()
                    && Auth::guard('admin')->check()
                ) {
                    return true;
                }
            } catch (\Throwable $e) {
                // 引擎 / guard 未就绪 — 忽略
            }

            return null;
        });

        // ⚠️ **框架不提供「不属于任何一端」的公共路由**：私有文件直链端点已删 —— 它在 `api` 组（无 auth）下**签名即凭证**，匿名就能拿到付费包的直链 ⇒ 各端路由全部由各自端负责，Common 层**零路由**。

        // 设置投影：后台「系统设置」的值（sys_setting）→ config() 的**声明路径**（路径由字段自己在 `config/setting.php` 的 `related` 键声明；邮件 mail.* 与站点名 app.name 都走这一条）。
        // ⚠️ 放 booted()：DB 连接与插件引擎的 config overlay 都已就绪；⚠️ try/catch：安装向导阶段 sys_setting 表还不存在，不能让每个 artisan 命令都挂。
        $this->app->booted(function (): void {
            try {
                app(SettingsProjector::class)->apply();
            } catch (\Throwable $err) {
                Log::debug('[settings-project] 跳过设置投影: '.$err->getMessage());
            }
        });

        // 插件装载完成事件 —— 所有 provider 的 boot() 跑完（引擎已把插件装好、能力裁决 `bindAll()` 也做完）之后派发一次。
        // ⚠️ 派发点在 `booted` 回调里 → 时机最晚但最全，插件在这里可安全解析能力；⚠️ 载荷**惰性**（没人监听时一次目录扫描都不做）；⚠️ 监听器抛异常不该带崩请求 → 整段 try/catch。
        $this->app->booted(function (): void {
            try {
                event(new AddonsLoaded(function (): array {
                    $out = [];
                    $manager = app(AddonManager::class);

                    foreach ($manager->systemAddons()->concat($manager->enabled()) as $manifest) {
                        $out[$manifest->name] = $manifest->version;
                    }

                    return $out;
                }));
            } catch (\Throwable $err) {
                Log::debug('[addons-loaded] 跳过插件装载完成事件: '.$err->getMessage());
            }
        });

        // 三端入口开关的**兜底层**：按命中路由的 controller 命名空间判端，属于被关掉那端 → 404；认不出来的（闭包路由 /
        // Common 命名空间）→ 放行：宁可漏拦，不误拦。⚠️ 必须挂 RouteMatched 事件而非全局中间件（路由匹配**之前**跑 → 静默空转）。
        Event::listen(
            RouteMatched::class,
            function (RouteMatched $event): void {
                EntryGate::assertRouteAllowed($event->route);

                // ⚠️ **路由遮罩** —— 插件 / 站点可「关掉某条路由」（`Mask::add(Route, $routeName)`，标识用**路由名**）；路由文件级注册 → 只能在匹配期拦（404）。
                // ⚠️ `abort(404)` 抛的是 HttpException —— **绝不能**包在 catch(\Throwable) 里，否则异常被吞 → 遮罩静默失效（零报错）。
                $routeName = $event->route->getName();
                if (is_string($routeName) && $routeName !== '') {
                    $masked = false;
                    try {
                        $masked = app(Mask::class)->isMasked(
                            MaskTarget::Route,
                            $routeName,
                        );
                    } catch (\Throwable $e) {
                        $masked = false;   // 引擎包不可用 → 不遮罩（fail-open）
                    }

                    if ($masked) {
                        abort(404);
                    }
                }
            }
        );

        if ($this->app->runningInConsole()) {
            // ⚠️ 框架自己的命令**不在这里注册** —— 在 `app/Console/Commands/`，由 `bootstrap/app.php` 的 `->withCommands()` 发现；引擎命令由引擎 SP 注册。

            // `php artisan about` —— 三端入口开关状态（部署期开关，排查时第一眼看这个）。
            AboutCommand::add('三端入口', function (): array {
                $out = [];

                // ⚠️ **端清单动态**（框架三端 + 插件声明的端）
                foreach (EntryGate::areas() as $area) {
                    $attrs = AreaRegistry::get($area);
                    $label = (is_array($attrs) && ! empty($attrs['title'])) ? (string) $attrs['title'] : $area;
                    $out[$label.' ('.$area.')'] = EntryGate::enabled($area)
                        ? '开启'
                        : '关闭';
                }

                $out['跨端一键登录'] = EntryGate::crossLoginEnabled()
                    ? '开启'
                    : '关闭';

                return $out;
            });
        }

        // 路由契约：**path 全字面量，业务参数一律走 query / body**（POST /admin/xxx/update?id=12）—— 把 query / body 里的业务参数还原成「路由参数」→ 控制器签名与 Form 的 `$this->route('id')` 一行不用改。⚠️ 必须挂 RouteMatched 事件，不能挂全局中间件。
        $this->app['router']->matched(function (RouteMatched $event) {
            $this->app->make(BindQueryParameters::class)->handle($event);
        });

        // 资源分层：**按视图命名空间**给插件注入它自己的 tailwind 产物。不能只看路由归属 —— 框架路由可转发到插件 controller（首页 `/` → center 的 HomeController）→ 路由归属是框架 → 插件 CSS 丢失。
        View::composer('*', function (ViewInstance $view) {
            try {
                $name = $view->name();
                // 归属判定与 `@adminModule` / `@webModule` 的插件名解析共用一条口径（AddonManifestResolver）。
                $addon = AddonManifestResolver::fromViewName(
                    is_string($name) ? $name : null
                );

                // 「本视图属于哪个插件」注入**视图作用域** —— `@adminModule` / `@webModule` 的**相对**模块名靠它拼出 `/addons/<插件>/<area>/<相对名>`。
                // ⚠️ 放在这里而不是各自的 SP 里 —— 两个指令共用同一条归属口径，免得维护两份「视图名 → 插件名」的解析。
                $view->with('__addonName', $addon);

                if ($addon === null) {
                    return;
                }

                // area 从视图路径推断：`addons-center::web.home` → `web`
                $path = strstr($name, '::');
                $area = strtolower(explode('.', ltrim((string) $path, ':'))[0] ?? '');
                if (! in_array($area, ['admin', 'web'], true)) {
                    return;
                }

                $factory = $view->getFactory();
                $link = AddonStyles::renderFor($addon, $area);

                // ⚠️ 空串必须跳过 —— `Factory::startPush($section, '')` 会 ob_start() 且没有配对的 stopPush() → 每渲染一个视图泄漏一级输出缓冲 → 整页 HTML 结构错乱（零报错）。
                if ($link !== '') {
                    $factory->startPush('addon_styles', $link);
                }

                // 插件**自有图标集**（addon.json 的 `icons` 段）——与 area 无关，admin / web 共用同一份。
                $iconLink = AddonIcons::renderFor($addon);

                // ⚠️ 同样必须判空跳过（见上）。
                if ($iconLink !== '') {
                    $factory->startPush('addon_icons', $iconLink);
                }
            } catch (\Throwable $err) {
                // 静默：插件 CSS 注入失败不该把页面带崩
            }
        });

        // i18n：登录时把**用户显式选过的**语言偏好带进 session（SetLocale 中间件只读 session，不查库）；⚠️ 只在用户显式选过时才覆盖 —— `sys_user.locale` 可空（NULL = 跟随站点设置），无脑灌进去会静默盖掉 `.env` 的站点默认语言。
        $this->app->events->listen(Login::class, function ($event) {
            try {
                $user = $event->user ?? null;
                if (! $user) {
                    return;
                }

                $locale = method_exists($user, 'preferredLocale') ? $user->preferredLocale() : null;
                if (! $locale) {
                    return;
                }

                $service = app(LocaleService::class);
                if (! $service->isSupported($locale)) {
                    return;
                }

                if (request()->hasSession()) {
                    // ⚠️ 按登录的 guard 落到**该端**的 session key —— 前台登录不该改后台的语言状态。
                    $guard = (string) ($event->guard ?? 'web');
                    $area = $guard === 'admin' ? LocaleService::AREA_ADMIN : LocaleService::AREA_WEB;

                    request()->session()->put($service->sessionKey($area), $locale);
                }
            } catch (\Throwable $err) {
                // 静默：语言偏好同步失败不该把登录流程带崩
            }
        });

        // editor / storage / sms / captcha 的 active 自动同步到 sys_setting.<x>.active（已设过的不覆盖）；判据走 addon.json 的 `exclusive_groups`。
        // ⚠️ 这四组是**唯一**的 active 真源（读方只读 sys_setting）；它们声明在 `config/setting.php` 的**隐藏组** `system` 里 → 不出现在设置页，但 `setting('editor.active')` 照常读得到。
        $activeSettings = [
            'editor' => 'editor.active',
            'storage' => 'storage.active',
            'sms' => 'sms.active',
            'captcha' => 'captcha.active',
        ];

        // active 指向的插件**确实还开着**才算数 —— 悬空值（指向未安装 / 已停用的插件）必须让位，否则启用新插件后 active 还指着旧的 → 读侧按旧插件解析地址（图片全打不开）。
        $addonEnabled = static function (string $name): bool {
            try {
                return DB::table('sys_addon')->where('name', $name)->where('status', 1)->exists();
            } catch (\Throwable $e) {
                return true;    // 查不到（表没迁移等）→ 保守：不当成悬空
            }
        };

        // 三个生命周期事件共用同一套循环体 —— 只有「不覆盖（enable）/ 命中才清（clear）」这一处分叉。
        $syncActiveSetting = function (string $addon, string $mode) use ($activeSettings, $addonEnabled): void {
            $groups = AddonManifestResolver::exclusiveGroups($addon);

            foreach ($activeSettings as $group => $settingKey) {
                if (! in_array($group, $groups, true)) {
                    continue;
                }

                $current = setting($settingKey, '');

                if ($mode === 'enable') {
                    if ($current !== '' && $current !== $addon && $addonEnabled($current)) {
                        continue;   // 同组另一个插件正开着 → 不覆盖（互斥锁本该拦在前面）
                    }
                    SettingsService::set($settingKey, $addon);
                } elseif ($current === $addon) {
                    SettingsService::forget($settingKey);
                }
            }
        };

        $this->app->events->listen(AddonEnabled::class, function (AddonEnabled $e) use ($syncActiveSetting) {
            try {
                $syncActiveSetting($e->name, 'enable');
            } catch (\Throwable $err) {
                // 静默：不阻塞 addon:enable 主流程
            }
        });

        $this->app->events->listen(AddonDisabled::class, function (AddonDisabled $e) use ($syncActiveSetting) {
            try {
                $syncActiveSetting($e->name, 'clear');
            } catch (\Throwable $err) {
            }
        });

        // 卸载兜底：disable 会清 active，但卸载可能没走 disable（市场装卸等）→ 这里再清一次
        $this->app->events->listen(AddonUninstalled::class, function (AddonUninstalled $e) use ($syncActiveSetting) {
            try {
                $syncActiveSetting($e->name, 'clear');
            } catch (\Throwable $err) {
            }
        });
    }
}
