<?php

namespace App\Providers;

use App\Common\Exceptions\EmailRateLimitException;
use App\Common\Exceptions\SmsRateLimitException;
use App\Common\Services\Locale\LocaleService;
use App\Common\Support\Asset\AssetVersion;
use App\Common\Support\Asset\CdnUrlGenerator;
use App\Common\Support\Env\AppKeyFallback;
use App\Common\Support\Env\InstallState;
use App\Common\Support\Locale\AppFileLoader;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ⚠️ build_crud_route() 正常由 composer `autoload.files` 注册成全局函数；这里 require 一次兜底 —— 客户站 vendor 是旧的 → 插件路由调用直接 fatal → 后台区 500
        if (! function_exists('build_crud_route')) {
            require_once base_path('app/helpers.php');
        }

        // ⚠️ 必须在任何 Encrypter 被解析之前跑（register 期）→ 否则 web 组 EncryptCookies 抛 MissingAppKeyException → 整页 500。
        AppKeyFallback::apply();

        // ⚠️ 必须在 register 期降级 session 驱动：改晚了 SessionManager 里并存两份 Store，csrf_token() 拿到没 start() 的那份 → 表单全 419。判据 = 文件系统（storage/install.lock + .env 的 INSTALL_COMPLETED）。
        if (! InstallState::installed()) {
            config([
                'session.driver' => 'file',
                'session.connection' => null,
                'session.table' => '',
            ]);
        }

        // ⚠️ 只替换 `url` 的工厂，不动 Laravel 的 `extend('url')` 链 —— 改成 extend 会丢掉链里设的 session / key resolver → 签名路由验签失效。
        $this->app->singleton('url', function ($app) {
            $routes = $app['router']->getRoutes();

            // URL generator 需要 router 上那份路由集合（同一个对象引用）。
            $app->instance('routes', $routes);

            return new CdnUrlGenerator(
                $routes,
                $app->rebinding(
                    'request',
                    function ($app, $request) {
                        $app['url']->setRequest($request);
                    }
                ),
                $app['config']['app.asset_url']
            );
        });

        // ⚠️ 必须在任何翻译解析之前替换 loader —— 框架文案包按端分区 + `lang/en/` 英文恒等包，由 AppFileLoader 并进 JSON 命名空间 → `<端>.<模块>.<叶子>` 语义 key 能取到，缺翻译回退英文原文。
        $this->app->extend('translation.loader', function ($loader, $app) {
            return new AppFileLoader(
                $app['files'],
                $loader->paths(),
                $app['path.lang'],
                // ⚠️ 端标识在**调用时**才求值（构造期还没有请求上下文）—— 命令行等无端上下文的场景返回 null → 全端都加载。
                fn (): ?string => $app->runningInConsole()
                    ? null
                    : $app->make(LocaleService::class)->areaFor($app['request']),
                // 框架的端根 = `<应用根>/app/{Admin,Web,Api}/lang`（lang/ 根目录只留公共）
                $app->basePath(),
            );
        });
    }

    public function boot(): void
    {
        // throttle limiter（路由 throttle:* 中间件依赖）
        RateLimiter::for('web', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // 登录端点的**请求级**刹车：⚠️ `LoginLimitService` 的账号 / IP 维度是**小时级**计数 ⇒ 高频喷洒在第一小时内照样打得动 ⇒ 这里再压一道**每分钟**的请求上限。
        // ⚠️ **api 端没有验证码** ⇒ 它只能靠这一道 + 计数。
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));

        // **开放 API 端的请求级刹车** —— api 组原先零请求级限流 ⇒ 按 token 主体分桶（已登录）+ IP 兜底（匿名）。
        RateLimiter::for('api', function (Request $r) {
            return Limit::perMinute((int) config('api.throttle_per_minute', 120))
                ->by($r->user()?->getAuthIdentifier() ?: $r->ip());
        });

        // 找回密码（web 端 password.* 路由）—— ⚠️ **未登录可调**，且每个请求都按 email / mobile 查一次用户 → 没索引时是全表扫描（这里是兜底）。
        RateLimiter::for(
            'password-reset',
            fn (Request $r) => Limit::perMinute((int) config('verify.throttle.password-reset.per_minute', 20))->by($r->ip())
        );

        // 订单支付 / 提现状态 2s 轮询专用 limiter（2 路 × 2s/次 × 60s ≈ 60/min，2x buffer）
        RateLimiter::for(
            'order-status',
            fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip())
        );
        RateLimiter::for(
            'withdraw-status',
            fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip())
        );

        // SMS / Email limiter（/api/sms/* + /api/email/*）—— ⚠️ 命中时抛业务异常，码由异常自带（短信 6001 / 邮件 6101），渲染器直接取 toApiCode()
        RateLimiter::for(
            'sms-send',
            fn (Request $r) => Limit::perMinute((int) config('verify.throttle.sms-send.per_minute', 10))
                ->by($r->ip())
                ->response(fn () => throw new SmsRateLimitException(__('common.common.many_requests_again')))
        );
        RateLimiter::for(
            'sms-verify',
            fn (Request $r) => Limit::perMinute((int) config('verify.throttle.sms-verify.per_minute', 20))
                ->by($r->ip())
                ->response(fn () => throw new SmsRateLimitException(__('common.common.many_requests_again')))
        );
        RateLimiter::for(
            'email-send',
            fn (Request $r) => Limit::perMinute((int) config('verify.throttle.email-send.per_minute', 10))
                ->by($r->ip())
                ->response(fn () => throw new EmailRateLimitException(__('common.common.many_requests_again')))
        );
        RateLimiter::for(
            'email-verify',
            fn (Request $r) => Limit::perMinute((int) config('verify.throttle.email-verify.per_minute', 20))
                ->by($r->ip())
                ->response(fn () => throw new EmailRateLimitException(__('common.common.many_requests_again')))
        );

        Blade::directive('assetVersion', fn () => '<?php echo \\App\\Common\\Support\\Asset\\AssetVersion::get(); ?>');

        // Vite 产物目录；必须与 vite.config.js 里 laravel() 的 buildDirectory 一致，否则 @vite 抛 ViteManifestNotFoundException。
        Vite::useBuildDirectory('static/build');

        // ⚠️ ?v= 只给「固定名」的入口产物加；⚠️ 取值必须是 manifest 的 __buildHash（产物内容哈希），不能用 Vite::manifestHash()（manifest 字节哈希 → 破缓存静默失效）。
        Vite::createAssetPathsUsing(function (string $path, $secure) {
            $url = asset($path, $secure);

            if (! $this->isViteEntryAsset($path) || $this->hasContentHash($path)) {
                return $url;
            }

            $hash = $this->viteBuildHash();

            return $hash === '' ? $url : $url.'?v='.$hash;
        });

        date_default_timezone_set(config('app.timezone', 'Asia/Shanghai'));

    }

    /** 读 Vite manifest（进程内缓存）；⚠️ 刻意不用 Cache::remember —— cache store 可能是 database 而 cache 表不一定存在 → 读一次直接抛异常。 */
    protected function viteManifest(): array
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $path = public_path('static/build/manifest.json');

        if (! is_file($path)) {
            return $cached = [];
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        return $cached = is_array($manifest) ? $manifest : [];
    }

    /** Vite 产物的内容哈希（用于 ?v= 破缓存）：取 manifest.json 的 __buildHash；manifest 未构建 / 字段缺失时返 '' → 调用方不加 ?v=。 */
    protected function viteBuildHash(): string
    {
        return AssetVersion::viteBuildHash();
    }

    /** 判断某个 Vite 产物的文件名里是否自带内容 hash（形如 `admin-app-DA8f3m_k.js`）；⚠️ 判据必须与 JS 侧同一套：hash 恒为 8 位。 */
    protected function hasContentHash(string $path): bool
    {
        return (bool) preg_match('/-[A-Za-z0-9_-]{8}\.[A-Za-z0-9]+$/', basename($path));
    }

    /** 判断某个 Vite 产物路径是否属于入口产物（manifest 里 isEntry === true）；⚠️ 判据用 isEntry 而不是 src 前缀：preline UMD 的 src 同样以 resources/ 开头 → 用 src 前缀会误判。 */
    protected function isViteEntryAsset(string $path): bool
    {
        // $path 形如 'static/build/entry/admin-app-DA8f3m_k.js'
        $needle = '/'.ltrim($path, '/');

        foreach ($this->viteManifest() as $chunk) {
            if (! is_array($chunk) || empty($chunk['file'])) {
                continue;
            }

            if (($chunk['isEntry'] ?? false) !== true) {
                continue;
            }

            if (str_ends_with($needle, '/'.ltrim((string) $chunk['file'], '/'))) {
                return true;
            }
        }

        return false;
    }
}
