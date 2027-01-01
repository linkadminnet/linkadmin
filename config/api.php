<?php

return [
    // API token 有效期（秒）—— `UserTokenService` 读它。
    'token_ttl' => (int) env('API_TOKEN_TTL', 60 * 60 * 24 * 30), // 30 天

    // api 组的**请求级**限流（每分钟每主体）—— ⚠️ 部署级参数，不进后台设置。
    // ⚠️ api 组原先零请求级限流 ⇒ `/api/me`、`/api/user/*` 可被匿名无限敲打。
    'throttle_per_minute' => (int) env('API_THROTTLE_PER_MINUTE', 120),
];
