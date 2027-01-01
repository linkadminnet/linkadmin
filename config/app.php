<?php

use App\Common\Support\Locale\LocaleCode;

return [

    // 应用名 —— **真源 = 后台「系统设置 → 基础信息 → 应用名称」**（sys_setting.app_name 投影而来）。
    // ⚠️ 出厂值取 `.env` 的 APP_NAME，且**永不为空**（`?:` 兜住「APP_NAME=」空串）。
    'name' => env('APP_NAME') ?: 'LinkAdmin',

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    // 调试白名单（env APP_DEBUG_IPS，逗号分隔，支持 IP / CIDR）
    // ⚠️ 空 = 不校验（app.debug 跟 APP_DEBUG 走）；非空 = 名单是唯一闸门（名单外一律关 debug）
    'debug_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_DEBUG_IPS', ''))))),

    // ⚠️ **验证码明文回显**（env APP_DEBUG_CODE_EXPOSE，默认关 = 永不回显）；生产必须留空。
    'debug_code_expose' => (bool) env('APP_DEBUG_CODE_EXPOSE', false),

    // ⚠️ **密码重置 token 是否落明文日志**（env APP_LOG_RESET_TOKEN，默认关）；生产必须留空。
    'log_reset_token' => (bool) env('APP_LOG_RESET_TOKEN', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    // 站点语言唯一设置点（勿引入第二处，如 sys_setting.site.locale —— 两处必然打架）
    'locale' => LocaleCode::canonical(env('APP_LOCALE', 'zh_CN')),

    'fallback_locale' => LocaleCode::canonical(env('APP_FALLBACK_LOCALE', 'en')),

    'available_locales' => LocaleCode::canonicalList(env('APP_AVAILABLE_LOCALES', 'zh_CN,en')),

    'faker_locale' => env('APP_FAKER_LOCALE', 'zh_CN'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    // 认证 / 授权链上的**缓存兜底 TTL**（秒）。
    // ⚠️ 这三个 TTL **只是兜底** —— 真正的时效由**写时失效**决定
    //    （模型 `saved` / `deleted` → 清缓存）⇒ 停用账号 / 改权限 / 吊销 token 都是**下一个请求就生效**；
    //    TTL 兜的是**绕过模型的裸 SQL 写入**（`DB::table(...)->update([...])`）。
    // ⚠️ **不进后台设置**（`sys_setting` / `setting()`）—— 这是**部署级参数**，不是运营可调项；
    //    放后台设置会多出一条「改了不生效」的取值链（`config()` 走的是 boot 期快照）。
    // ⚠️ 改这里要 `php artisan optimize:clear`。
    'cache_ttl' => [
        // 账号行（`sys_admin` / `sys_user`）—— `App\Common\Services\Auth\AccountCache`
        'account' => (int) env('AUTH_CACHE_ACCOUNT_TTL', 60),
        // token 行（`sys_user_token`）—— `App\Common\Services\Auth\TokenCache`
        'token' => (int) env('AUTH_CACHE_TOKEN_TTL', 60),
        // 授权判定（规则名集合 / 授权集 / 管理员身份）—— `App\Common\Support\Rbac\RbacEngine`
        'rbac' => (int) env('AUTH_CACHE_RBAC_TTL', 300),
        // 行政区划子级树（`App\Common\Models\Region`）—— 公共参考数据，改动极少 → 缓存久一点
        'region' => (int) env('REGION_CACHE_TTL', 3600),
    ],

];
