<?php

/**
 * setting.php —— 框架「系统设置」页的**字段定义**（唯一 schema 真源；值落 `sys_setting` 纯 KV，改字段 = 改本文件 + `optimize:clear`）；字段键 name(全局唯一)/title(显示名·英文原文=i18n key)/type(控件类型)/group(归属分组)/value(出厂默认)/rules(校验规则串)/desc(字段说明)/content(候选项)/cast(取值类型)/related(写进 config 的路径) + maxlength,min,max,step,rows,placeholder；分组键 label(页签名)/desc(页签说明)/hidden(不在设置页出现)。
 * ⚠️ 取值 = 表里有用表里的、否则用本文件的 `value`（`value` 不参与「空则兜底」）；**boot 期只读字符串型设置**（数值 / 布尔型留到请求期再读，脏值会让 cast 抛异常）；`related` 优先级 = DB > `.env` > 文件默认（出厂值不参与投影，否则盖掉 `.env`）；`system` 组是隐藏的（插件启停自动写的 active 抢占位）。
 */

return [

    // ── 分组 ────────────────────────────────────────────────
    'groups' => [
        'basic' => [
            'label' => 'common.setting.basic_information',
            'desc' => null,
        ],
        'mail' => [
            'label' => 'common.setting.email_settings',
            'desc' => null,
        ],
        'security' => [
            'label' => 'common.setting.security_settings',
            // ⚠️ 这一组共有的、非从标题能推断出来的语义 —— 提到分组级说一次，字段上不重复写。
            'desc' => 'common.setting.rate_limit_shared_counter_hint',
        ],
        // ⚠️ 隐藏组 —— 内部真源（插件启停自动维护），不在设置页出现
        'system' => [
            'label' => 'common.rbac.system',
            'desc' => null,
            'hidden' => true,
        ],
    ],

    // ── 字段 ────────────────────────────────────────────────
    'fields' => [

        // —— 基础信息 ——
        [
            'name' => 'app_name',
            'title' => 'common.setting.app_name',
            'type' => 'text',
            'group' => 'basic',
            // ⚠️ 出厂值 = `.env` 的 APP_NAME —— 与 `config('app.name')` 同源，两边永远一致。
            'value' => env('APP_NAME') ?: 'LinkAdmin',
            'rules' => 'required|string|max:191',
            'desc' => 'common.setting.app_name_desc',
            // ⚠️ 应用名 → `config('app.name')` —— **它就是唯一出口**（异常页 / artisan about / 框架代码都读它）。
            'related' => 'app.name',
        ],
        [
            'name' => 'site_icon',
            'title' => 'common.setting.site_icon',
            'type' => 'upload',
            'group' => 'basic',
            'value' => '',
            'rules' => 'nullable|string|max:512',
            // ⚠️ 值存**裸 path**（`uploads/…`）—— 不是附件 id → value-type=url
            'value_type' => 'url',
            'scope' => 'image',
            'accept' => 'image/*',
            'max_size' => 2,
        ],
        [
            'name' => 'site_title',
            'title' => 'common.setting.site_title',
            'type' => 'text',
            'group' => 'basic',
            'value' => 'LinkAdmin 官网',
            'rules' => 'nullable|string|max:191',
            'desc' => 'common.setting.shown_browser_title_bar',
        ],
        [
            'name' => 'site_description',
            'title' => 'common.setting.site_description',
            'type' => 'textarea',
            'group' => 'basic',
            'value' => 'LinkAdmin 官网 — 基于 Laravel 13 的模块化后台 + 用户端',
            'rules' => 'nullable|string|max:512',
            'desc' => 'common.setting.used_as_site_meta_description',
        ],
        [
            'name' => 'icp_number',
            'title' => 'common.setting.icp_registration_number',
            'type' => 'text',
            'group' => 'basic',
            'value' => '',
            'rules' => 'nullable|string|max:128',
            'desc' => 'common.setting.shown_footer',
        ],
        [
            'name' => 'public_security_number',
            'title' => 'common.setting.public_security_registration_number',
            'type' => 'text',
            'group' => 'basic',
            'value' => '',
            'rules' => 'nullable|string|max:128',
            'desc' => 'common.setting.shown_footer',
        ],

        // —— 邮件 ——
        // ⚠️ 权威源 = 后台「系统设置 → 邮件设置」；运行时由 `SettingsProjector` 投影进 `config('mail')`。
        // ⚠️ 出厂值一律**留空** = 沿用 `.env` 的 `MAIL_*` —— 填了默认值会**盖掉 .env**（DB 优先）。
        [
            'name' => 'mail_mailer',
            'title' => 'common.setting.mail_sending_method',
            'type' => 'select',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|in:smtp',
            'content' => ['smtp' => 'SMTP'],
            'related' => 'mail.default',
        ],
        [
            'name' => 'mail_host',
            'title' => 'common.common.smtp_host',
            'type' => 'text',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|string|max:255',
            'desc' => 'common.setting.smtp_host_env_hint',
            'related' => 'mail.mailers.smtp.host',
        ],
        [
            'name' => 'mail_port',
            'title' => 'common.common.smtp_port',
            'type' => 'number',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|integer|min:1|max:65535',
            'desc' => 'common.setting.465_ssl_587_tls_empty_env_value',
            'related' => 'mail.mailers.smtp.port',
            // ⚠️ 端口必须是 **int** —— 控件类型是 number（会出小数），但端口是整数 → 显式声明 cast
            'cast' => 'integer',
        ],
        [
            'name' => 'mail_username',
            'title' => 'common.setting.smtp_account',
            'type' => 'text',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|string|max:255',
            'desc' => 'common.setting.full_email_address',
            'related' => 'mail.mailers.smtp.username',
        ],
        [
            'name' => 'mail_password',
            'title' => 'common.setting.smtp_password',
            'type' => 'password',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|string|max:255',
            'desc' => 'common.setting.mail_auth_code_not_password',
            'related' => 'mail.mailers.smtp.password',
        ],
        // ⚠️ **候选项的 value 直接用 Laravel 的 scheme 名**（`smtps` / `smtp`）—— 存进库里的值就是 `config('mail.mailers.smtp.scheme')` 要的值，投影时不用再翻译；旧词汇（`ssl` / `tls`）已废弃。
        [
            'name' => 'mail_scheme',
            'title' => 'common.setting.smtp_encryption',
            'type' => 'select',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|in:,smtps,smtp',
            'desc' => 'common.setting.empty_determined_automatically_port',
            'content' => ['' => 'Automatic', 'smtps' => 'SSL', 'smtp' => 'TLS'],
            'related' => 'mail.mailers.smtp.scheme',
        ],
        [
            'name' => 'mail_from_address',
            'title' => 'common.setting.sender_email_address',
            'type' => 'email',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|email|max:255',
            'desc' => 'common.setting.smtp_account_match_hint',
            'related' => 'mail.from.address',
        ],
        [
            'name' => 'mail_from_name',
            'title' => 'common.setting.sender_name',
            'type' => 'text',
            'group' => 'mail',
            'value' => '',
            'rules' => 'nullable|string|max:255',
            'desc' => 'common.setting.empty_app_name',
            'related' => [
                'path' => 'mail.from.name',
                // ⚠️ 目标为空（`.env` 也没给 MAIL_FROM_NAME）→ 用**应用名**兜底
                'fallback' => 'app_name',
            ],
        ],

        // —— 安全 ——
        // ⚠️ **这四个的出厂值不能是 0** —— `LoginLimitService` 的判据是 `if ($limit > 0)` ⇒ **0 = 只计数、不拦截** ⇒ 出厂就是「不限流」。
        [
            'name' => 'login_limit_hourly',
            'title' => 'common.setting.hourly_failed_sign_limit',
            'type' => 'number',
            'group' => 'security',
            'value' => '10',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.resets_successful_sign_0_unlimited',
        ],
        [
            'name' => 'login_limit_daily',
            'title' => 'common.setting.daily_failed_sign_limit',
            'type' => 'number',
            'group' => 'security',
            'value' => '30',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.resets_successful_sign_0_unlimited',
        ],
        [
            'name' => 'login_limit_total',
            'title' => 'common.setting.total_failed_sign_limit',
            'type' => 'number',
            'group' => 'security',
            'value' => '20',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.counts_consecutive_failures_0_unlimited',
        ],
        [
            'name' => 'login_limit_ip_hourly',
            'title' => 'common.setting.hourly_sign_attempt_limit_per_ip',
            'type' => 'number',
            'group' => 'security',
            'value' => '120',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.rate_limit_success_counted',
        ],
        [
            'name' => 'login_daily_alert_at',
            'title' => 'common.setting.daily_alert_threshold',
            'type' => 'number',
            'group' => 'security',
            'value' => '0',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.alert_daily_failure_threshold',
        ],
        [
            'name' => 'login_daily_alert_max',
            'title' => 'common.setting.daily_alert_count',
            'type' => 'number',
            'group' => 'security',
            'value' => '1',
            'rules' => 'nullable|integer|min:0',
            'desc' => 'common.setting.recipient_set_site_wide_daily_cap_one_per',
        ],
        [
            'name' => 'login_alert_email',
            'title' => 'common.setting.alert_recipient_email',
            'type' => 'email',
            'group' => 'security',
            'value' => '',
            'rules' => 'nullable|email|max:255',
            'desc' => 'Empty = send to the account\'s own email',
        ],

        // —— 隐藏组：插件启停时框架自动维护的 active 抢占位 ——
        // ⚠️ 这些值是**程序写的**（`CommonServiceProvider` 监听插件启停事件）→ 不上设置页。
        [
            'name' => 'editor.active',
            'title' => 'common.setting.active_editor',
            'type' => 'text',
            'group' => 'system',
            'value' => '',
            'rules' => 'nullable|string|max:64',
        ],
        [
            'name' => 'storage.active',
            'title' => 'common.setting.active_storage',
            'type' => 'text',
            'group' => 'system',
            'value' => '',
            'rules' => 'nullable|string|max:64',
        ],
        [
            'name' => 'sms.active',
            'title' => 'common.setting.active_sms_provider',
            'type' => 'text',
            'group' => 'system',
            'value' => '',
            'rules' => 'nullable|string|max:64',
        ],
        [
            'name' => 'captcha.active',
            'title' => 'common.setting.active_captcha_provider',
            'type' => 'text',
            'group' => 'system',
            'value' => '',
            'rules' => 'nullable|string|max:64',
        ],
    ],
];
