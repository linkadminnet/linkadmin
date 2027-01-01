<?php

namespace App\Common\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 调试白名单 —— **配了才校验，没配不校验**（`app.debug_ips` 非空时名单是唯一闸门：名单内 true、名单外一律 false）。
 * ⚠️ **名单外要主动置 false**（失败即关，否则错误页把 Authorization / Cookie 吐给全网）；⚠️ **IP 口径 = `$request->ip()`** —— 只有 nginx 前面还挂着一层代理（CDN / 云 SLB / WAF）时才配 `TRUSTED_PROXIES`，且反代要**覆盖**（不是追加）X-Forwarded-For。
 */
class DebugWhitelist
{
    public function handle(Request $request, Closure $next): mixed
    {
        $rules = $this->rules();

        if ($rules === []) {
            return $next($request);   // 没配 → 不校验，按 APP_DEBUG 原样走
        }

        config(['app.debug' => $this->matched($request->ip(), $rules)]);

        return $next($request);
    }

    /**
     * 白名单条目 —— 支持单个 IP 与 CIDR。
     *
     * @return array<int, string>
     */
    protected function rules(): array
    {
        return array_values(array_filter(array_map('trim', (array) config('app.debug_ips', []))));
    }

    /**
     * @param  array<int, string>  $rules
     */
    protected function matched(?string $ip, array $rules): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }

        foreach ($rules as $rule) {
            if (IpUtils::checkIp($ip, $rule)) {
                return true;
            }
        }

        return false;
    }
}
