<?php

namespace App\Common\Support\Locale;

/**
 * BCP-47 语言标签 —— 站点 locale 用下划线（`zh_CN`，与 `lang/{locale}/` 同名），HTML `lang` 属性与 `dateLocale` 要连字符（`zh-CN`）。
 * ⚠️ 不转换的后果：`lang="zh_CN"` 不是合法语言标签（校验器报错）。
 */
final class LocaleTag
{
    /** 当前（或指定）locale 的 BCP-47 形式。 */
    public static function of(?string $locale = null): string
    {
        return str_replace('_', '-', (string) ($locale ?? app()->getLocale()));
    }
}
