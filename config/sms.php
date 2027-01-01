<?php

/*
| SMS 全局配置 —— 只留「网关无关」的一项：ttl_seconds（验证码有效期）。
| ⚠️ 「当前用哪个短信网关」是运行时状态，真源是 `sys_setting.sms.active`（框架在启用/停用 sms-* 插件时自动维护）—— 不走配置 / env。
 */

return [
    'ttl_seconds' => (int) env('SMS_TTL_SECONDS', 300),
];
