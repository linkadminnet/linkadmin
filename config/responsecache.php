<?php

use App\Web\Support\PageCache\PageCacheSerializer;
use App\Web\Support\PageCache\WebPageCacheHasher;
use App\Web\Support\PageCache\WebPageCacheProfile;
use Spatie\ResponseCache\Replacers\CsrfTokenReplacer;

/* web 端整页缓存（spatie/laravel-responsecache 8.6.0） */

return [
    'enabled' => env('RESPONSE_CACHE_ENABLED', true),

    'cache' => [
        // ⚠️ 必须用 `?: 'file'` 而不是 `env('...', 'file')` —— env() 对「键存在但值为空串」返回 ''（不退回默认值），空串透传给 spatie → "Cache store [] is not defined" → 整站 500
        // ⚠️ 回落跟 CACHE_STORE 走（与 config/cache.php 同一口径）—— 写死 'file' 会让整页缓存与应用缓存分家 → 「清理全部缓存」（只清默认 store）漏掉整页缓存。
        'store' => env('RESPONSE_CACHE_DRIVER') ?: env('CACHE_STORE') ?: 'file',

        'lifetime_in_seconds' => (int) env('RESPONSE_CACHE_LIFETIME', 300),

        // ⚠️ 必须留空：file 驱动不支持 tag（Cache::tags() 抛 BadMethodCallException）。要 tag 粒度失效就切 redis
        'tag' => env('RESPONSE_CACHE_TAG', ''),
    ],

    'minimum_requests' => [
        // ⚠️ 默认 1 —— spatie 的门槛是「同一请求先发生 N 次才写缓存」，原默认 2 → 连续访问实测 MISS / MISS / HIT（第 3 次才命中）→ 冷启动期等于永不命中。
        'count' => (int) env('RESPONSE_CACHE_MINIMUM_REQUESTS', 1),
        'lifetime_in_seconds' => (int) env('RESPONSE_CACHE_MINIMUM_REQUESTS_LIFETIME', 60 * 60 * 24),
        'store' => env('RESPONSE_CACHE_MINIMUM_REQUESTS_STORE'),
    ],

    'bypass' => [
        'header_name' => env('CACHE_BYPASS_HEADER_NAME'),
        'header_value' => env('CACHE_BYPASS_HEADER_VALUE'),
    ],

    'debug' => [
        'enabled' => env('RESPONSE_CACHE_DEBUG', env('APP_DEBUG', false)),
        'cache_time_header_name' => 'X-Cache-Time',
        'cache_status_header_name' => 'X-Cache-Status',
        'cache_age_header_name' => 'X-Cache-Age',
        'cache_key_header_name' => 'X-Cache-Key',
    ],

    // 追踪类 query 参数不参与 cache key
    'ignored_query_parameters' => [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'gclid',
        'fbclid',
    ],

    // Livewire / Inertia 请求不读不写缓存
    'excluded_request_headers' => [
        'X-Livewire',
        'X-Livewire-Navigate',
        'X-Inertia',
    ],

    // 只缓存 200 + text/html（默认的 CacheAllSuccessfulGetRequests 会把 302 和 JSON 也缓存掉）
    'cache_profile' => WebPageCacheProfile::class,

    // 在父类 hash 上追加 locale（默认 hash 不含 locale → 中英文串页）
    'hasher' => WebPageCacheHasher::class,

    // 继承 JsonSerializer，但剥掉 Set-Cookie（全量存会把渲染者的 session id 发给所有访客 → session 串号）
    'serializer' => PageCacheSerializer::class,

    // CSRF token 置换（缓存前换占位符，命中时换回当前 session 的）
    'replacers' => [
        CsrfTokenReplacer::class,
    ],
];
