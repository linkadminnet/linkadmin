<?php

/**
 * 插件**能力**的显示名 —— 按能力 id 索引（`abilities.sms`）。⚠️ 与 `config/abilities.php` 的关系：config 是英文原文 + 目录，本文件是**当前语言的译文**；没有译文时回落 config 的英文原文，再回落能力 id 本身。
 */
return [
    'sms' => [
        'title' => '短信服务',
        'description' => '短信发送通道 —— 由 sms-tencent / sms-aliyun / sms-bao 三选一提供',
    ],
];
