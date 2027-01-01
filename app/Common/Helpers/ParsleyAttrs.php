<?php

namespace App\Common\Helpers;

/**
 * ParsleyAttrs —— Laravel rules → Parsley 的 `data-parsley-*` 属性（全仓唯一的翻译点）；服务端永远是权威，这里只做「提前拦」（`unique`/`exists`/`confirmed`/`same`/`different`/`date`/`boolean`/`array`/`in` 一律不译）。
 * ⚠️ min/max 与 between 随字段类型变（数值型 → min/max，文本型 → minlength/maxlength，混用 → 合法值被前端误拒）；`integer` 不能译成 `digits`（后者不含负号）；正则是 PHP 正则须经 `RegexPattern::forJs()` 翻译。
 *
 * @see \App\Admin\Support\Crud\HasFieldConstraints  服务端侧的同源派生（rules → HTML5 约束）
 * @see \App\Common\Helpers\RegexPattern             正则口径转换
 */
final class ParsleyAttrs
{
    /**
     * rules → `data-parsley-*` 属性数组。
     *
     * @param  array<int, string>  $rules    Laravel 规则片（'required' / 'max:32' / 'regex:/…/' …）
     * @param  string  $htmlType              控件的 HTML type（'number' 等）—— 参与 min/max 的语义判定
     * @return array<string, string>
     */
    public static function fromRules(array $rules, string $htmlType = 'text'): array
    {
        $pieces = self::pieces($rules);
        $attrs = [];

        $has = static fn (string $name): bool => (bool) array_filter(
            $pieces,
            static fn (string $r): bool => $r === $name || str_starts_with($r, $name.':')
        );

        // ⚠️ `required` 与 `nullable` 同时出现 → 以 `nullable` 为准（Laravel 的口径：nullable 短路 required）
        if ($has('required') && ! $has('nullable')) {
            $attrs['data-parsley-required'] = 'true';
        }

        $type = self::typeOf($pieces);
        if ($type !== null) {
            $attrs['data-parsley-type'] = $type;
        }

        $numeric = self::isNumeric($pieces, $htmlType);
        $min = self::intOf($pieces, 'min');
        $max = self::intOf($pieces, 'max');

        if ($numeric) {
            if ($min !== null) {
                $attrs['data-parsley-min'] = (string) $min;
            }
            if ($max !== null) {
                $attrs['data-parsley-max'] = (string) $max;
            }
        } else {
            if ($min !== null) {
                $attrs['data-parsley-minlength'] = (string) $min;
            }
            if ($max !== null) {
                $attrs['data-parsley-maxlength'] = (string) $max;
            }
        }

        $between = self::betweenOf($pieces);
        if ($between !== null) {
            [$lo, $hi] = $between;
            if ($numeric) {
                $attrs['data-parsley-min'] = (string) $lo;
                $attrs['data-parsley-max'] = (string) $hi;
            } else {
                $attrs['data-parsley-minlength'] = (string) $lo;
                $attrs['data-parsley-maxlength'] = (string) $hi;
            }
        }

        foreach ($pieces as $rule) {
            $js = RegexPattern::forJs($rule);
            if ($js !== null) {
                $attrs['data-parsley-pattern'] = $js;

                break;
            }
        }

        return $attrs;
    }

    /**
     * 规则串数组 → 规则片数组。⚠️ 不能直接 `explode('|')` —— 正则参数里的 `|` 是「或」不是分隔符 → 拆坏后半截 → 前端拿到非法正则 → Parsley 初始化抛异常。
     */
    private static function pieces(array $rules): array
    {
        $pieces = [];

        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;   // Closure / Rule 对象没有 HTML5 等价物 → 跳过
            }
            foreach (RegexPattern::splitRules($rule) as $piece) {
                $pieces[] = $piece;
            }
        }

        return $pieces;
    }

    private static function typeOf(array $pieces): ?string
    {
        $has = static fn (string $name): bool => (bool) array_filter(
            $pieces,
            static fn (string $r): bool => $r === $name || str_starts_with($r, $name.':')
        );

        return match (true) {
            $has('email') => 'email',
            $has('url') => 'url',
            // ⚠️ integer → Parsley 的 integer（/^-?\d+$/，含负号）；不是 digits（/^\d+$/）
            $has('integer') => 'integer',
            $has('numeric') => 'number',
            default => null,
        };
    }

    private static function isNumeric(array $pieces, string $htmlType): bool
    {
        if ($htmlType === 'number') {
            return true;
        }

        $has = static fn (string $name): bool => (bool) array_filter(
            $pieces,
            static fn (string $r): bool => $r === $name || str_starts_with($r, $name.':')
        );

        return $has('integer') || $has('numeric');
    }

    private static function intOf(array $pieces, string $name): ?int
    {
        foreach ($pieces as $rule) {
            if (preg_match('/^'.preg_quote($name, '/').':([-\d]+)/', $rule, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    private static function betweenOf(array $pieces): ?array
    {
        foreach ($pieces as $rule) {
            if (preg_match('/^between:([-\d]+),([-\d]+)/', $rule, $m)) {
                return [(int) $m[1], (int) $m[2]];
            }
        }

        return null;
    }
}
