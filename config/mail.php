<?php

/**
 * 邮件配置 —— **只覆盖「发件人」那一段**；底座是 Laravel 自带的 `vendor/laravel/framework/config/mail.php`（`MAIL_*` 全部读 env），本仓**不重复定义 `mailers`**（自己写一整段会顶掉框架那份 —— 框架的 mergeableOptions 只对 `mail.mailers` 再合并，少一个键就是少一个能力且不报错）。
 * ⚠️ 唯一改动 = `from.name` 的默认值从框架的 `'Example'` 改成 **null** —— 「空 = 没配」才能被 `config/setting.php` 里 `mail_from_name` 的 `related.fallback`（站点名）接住；留着 `'Example'` 的话兜底永远不触发，收件人看到的发件人名会是 "Example"。
 */

return [

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        // ⚠️ 缺省 **null**（不是 'Example'）—— 空 = 没配 → 由站点名兜底
        'name' => env('MAIL_FROM_NAME'),
    ],

];
