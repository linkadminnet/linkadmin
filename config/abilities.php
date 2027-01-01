<?php

/**
 * abilities.php —— 插件**能力目录**：能力标识 → 英文原文（标题 / 说明）；⚠️ 能力标识（`sms`）是**机器标识**，插件在 addon.json 的 `abilities` / `ability_requires` 段里用它，展示时取**当前语言**的译文（`lang/{locale}/abilities.php`，按能力 id 索引），没有译文就回落这里的英文原文。
 * ⚠️ 这里只管**称呼**，不管「能力在不在」（能力由插件声明 + 是否已启用决定）；⚠️ 没登记的能力**照样能用** —— 展示时回落到标识本身（不报错、不拦截）。
 */

return [
    'sms' => [
        'title' => 'SMS',
        'description' => 'SMS gateway — provided by one of sms-tencent / sms-aliyun / sms-bao',
    ],
];
