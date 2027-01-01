<?php

namespace App\Common\Middleware;

use App\Common\Services\Locale\LocaleService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * 请求级 locale 解析中间件（i18n 机制层）—— 由 web / api 两个 ServiceProvider 用 `pushMiddlewareToGroup()` 追加进 `web` / `api` 组。
 *
 * @see LocaleService
 */
class SetLocale
{
    public function __construct(protected LocaleService $locales) {}

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->locales->resolve($request);

        // app()->setLocale() 同时更新 config('app.locale') 与 translator 的当前语言
        app()->setLocale($locale);

        // Carbon 的日期文案（如「3 天前」）跟随 locale
        Carbon::setLocale($locale);

        return $next($request);
    }
}
