<?php

namespace App\Common\Support\Locale;

/**
 * locale 码归一 —— 把「各种写法」收敛成**与 lang/{locale}/ 目录同名**的码。
 * ⚠️ locale 码必须与语言包目录一一对应（`lang/zh_CN/` · `lang/en/`），否则语言包静默不生效。
 */
class LocaleCode
{
    /** 单个码归一（空串 / null → 空串）。 */
    public static function canonical(?string $code): string
    {
        $code = str_replace('-', '_', trim((string) $code));

        return match ($code) {
            'en_US' => 'en',
            default => $code,
        };
    }

    /**
     * 逗号分隔的语言列表归一（去空 + 去重 + 保持顺序）。
     *
     * @return array<int,string>
     */
    public static function canonicalList(?string $list): array
    {
        $out = [];

        foreach (explode(',', (string) $list) as $item) {
            $code = self::canonical($item);
            if ($code !== '' && ! in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }
}
