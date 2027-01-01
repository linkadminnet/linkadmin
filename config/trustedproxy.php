<?php

/*
| 受信任的反向代理 —— env: TRUSTED_PROXIES（逗号分隔的 IP / CIDR）；⚠️ **默认为空 = 不信任任何代理** → 不读任何 X-Forwarded-* 头（Host 注入 / IP 伪造都断在这）；键名 `trustedproxy.proxies` 不能改 —— Laravel 的 TrustProxies 中间件写死读它。
| ⚠️ 只有「反代与应用同机、且 TLS 在反代终止」时才设（如 127.0.0.1），且反代必须**覆盖**这两个头；.env 里多个值中间别留空格（phpdotenv 会拒绝未加引号的值里带空格 → 站点起不来）。
 */
return [
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', ''))
    ))),
];
