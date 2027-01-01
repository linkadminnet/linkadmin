<?php

namespace App\Common\Support\Asset;

use Illuminate\Routing\UrlGenerator;

/**
 * CDN 感知的 URL 生成器 —— 在框架层拦一次 `asset()`：属于 CDN 目录的换域名，其余原样。
 * ⚠️ 注册时只替换 `url` 的工厂，别用 `extend('url', …)` —— 那会丢掉 Laravel 自己那条链（session / key resolver）→ 签名路由验签失效。
 */
class CdnUrlGenerator extends UrlGenerator
{
    /** {@inheritdoc} */
    public function asset($path, $secure = null)
    {
        $path = (string) $path;

        if (CdnUrl::matches($path)) {
            return CdnUrl::url($path);
        }

        return parent::asset($path, $secure);
    }
}
