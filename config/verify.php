<?php

/*
| 验证码发码限流 —— ① 接收方维度 ② IP 维度（跨渠道总闸）③ 路由层 throttle；⚠️ ③ 的 cache 计数丢了只会放宽一轮，不能替代 ①② 的 DB 真值档位（见 VerifyCodeService::checkRateLimit()）。
 */

return [
    // ① 接收方维度：同手机号 / 同邮箱 / 同语音接收方的发码档位
    'channels' => [
        'sms' => [
            'per_minute' => (int) env('VERIFY_SMS_PER_MINUTE', 1),
            'per_hour' => (int) env('VERIFY_SMS_PER_HOUR', 5),
            'per_day' => (int) env('VERIFY_SMS_PER_DAY', 10),
        ],
        'email' => [
            'per_minute' => (int) env('VERIFY_EMAIL_PER_MINUTE', 1),
            'per_hour' => (int) env('VERIFY_EMAIL_PER_HOUR', 5),
            'per_day' => (int) env('VERIFY_EMAIL_PER_DAY', 10),
        ],
        'voice' => [
            'per_minute' => (int) env('VERIFY_VOICE_PER_MINUTE', 1),
            'per_hour' => (int) env('VERIFY_VOICE_PER_HOUR', 5),
            'per_day' => (int) env('VERIFY_VOICE_PER_DAY', 10),
        ],
    ],

    // ② IP 维度（**跨渠道**总闸）—— 同一 IP 所有渠道的发码量一起算
    'ip' => [
        'per_minute' => (int) env('VERIFY_IP_PER_MINUTE', 10),
        'per_hour' => (int) env('VERIFY_IP_PER_HOUR', 10),
        'per_day' => (int) env('VERIFY_IP_PER_DAY', 50),
    ],

    // ③ 路由层 throttle（Laravel RateLimiter，按 IP；cache 计数）
    'throttle' => [
        'sms-send' => ['per_minute' => (int) env('VERIFY_THROTTLE_SMS_SEND', 10)],
        'sms-verify' => ['per_minute' => (int) env('VERIFY_THROTTLE_SMS_VERIFY', 20)],
        'email-send' => ['per_minute' => (int) env('VERIFY_THROTTLE_EMAIL_SEND', 10)],
        'email-verify' => ['per_minute' => (int) env('VERIFY_THROTTLE_EMAIL_VERIFY', 20)],
        // 找回密码（web 端 password.*）—— 未登录可调 + 每请求一次 email/mobile 查询 → 兜底限流
        'password-reset' => ['per_minute' => (int) env('VERIFY_THROTTLE_PASSWORD_RESET', 20)],
    ],
];
