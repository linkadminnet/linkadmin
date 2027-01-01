<?php

namespace App\Admin\Support;

/**
 * 条件显隐表达式求值（`data-visible` 的服务端版）；⚠️ 语法与 `resources/js/shared/form/visible.js` **必须同源** —— 两边任一处改语法，另一边要跟着改。
 * ⚠️ 解析不了的条件**放行（可见）** —— 宁可多显示，别静默藏内容。
 */
final class VisibleExpression
{
    /** 单个条件：`字段 操作符 值`。 */
    private const CONDITION = '/^([A-Za-z0-9_]+)\s*(==|!=|>=|<=|>|<|=)\s*(.+)$/';

    /**
     * 表达式求值 —— `$values` 是「字段名 => 值（标量或数组）」。
     *
     * @param  array<string, mixed>  $values
     */
    public static function evaluate(string $expr, array $values): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return true;
        }

        foreach (self::splitTop($expr, '||') as $segment) {
            $segment = self::stripOuterParens(trim($segment));
            if ($segment === '') {
                continue;
            }
            if (self::segmentMatches($segment, $values)) {
                return true;
            }
        }

        return false;
    }

    /** 段内按 `&&` 拆条件，全部满足才算这段成立。 */
    private static function segmentMatches(string $segment, array $values): bool
    {
        foreach (self::splitTop($segment, '&&') as $cond) {
            $cond = self::stripOuterParens(trim($cond));
            if ($cond === '') {
                continue;
            }
            if (! self::conditionMatches($cond, $values)) {
                return false;
            }
        }

        return true;
    }

    private static function conditionMatches(string $cond, array $values): bool
    {
        $cond = trim($cond);

        // 条件里还带顶层 `||` / `&&`（括号分组）→ 当子表达式再求一次
        if (count(self::splitTop($cond, '||')) > 1 || count(self::splitTop($cond, '&&')) > 1) {
            return self::evaluate($cond, $values);
        }

        if (! preg_match(self::CONDITION, $cond, $m)) {
            return true;   // 解析不了 → 放行
        }

        $field = $m[1];
        $op = $m[2];
        $raw = trim($m[3]);

        if (! array_key_exists($field, $values)) {
            return false;   // 字段不存在 → 不显示
        }

        $actual = array_map('strval', is_array($values[$field]) ? $values[$field] : [$values[$field]]);

        // 列表只对 = / != 有意义
        $parsed = in_array($op, ['=', '==', '!='], true) ? self::parseValue($raw) : ['kind' => 'scalar', 'value' => $raw];

        if ($parsed['kind'] === 'regex') {
            $regex = self::compileRegex($parsed['pattern'], $parsed['flags']);
            if ($regex === null) {
                return true;   // 正则编不过 → 放行
            }
            foreach ($actual as $a) {
                if (@preg_match($regex, $a) === 1) {
                    return true;
                }
            }

            return false;
        }

        if ($parsed['kind'] === 'list') {
            $hit = false;
            foreach ($parsed['list'] as $item) {
                foreach ($actual as $a) {
                    if (self::eq($a, $item)) {
                        $hit = true;
                        break 2;
                    }
                }
            }

            return $op === '!=' ? ! $hit : $hit;
        }

        $value = $parsed['value'];

        return match ($op) {
            '=', '==' => self::anyEq($actual, $value),
            '!=' => ! self::anyEq($actual, $value),
            '>' => self::anyNumeric($actual, $value, static fn ($x, $y) => $x > $y),
            '>=' => self::anyNumeric($actual, $value, static fn ($x, $y) => $x >= $y),
            '<' => self::anyNumeric($actual, $value, static fn ($x, $y) => $x < $y),
            '<=' => self::anyNumeric($actual, $value, static fn ($x, $y) => $x <= $y),
            default => true,
        };
    }

    private static function anyEq(array $actual, string $value): bool
    {
        foreach ($actual as $a) {
            if (self::eq($a, $value)) {
                return true;
            }
        }

        return false;
    }

    /** 任一实际值满足数值比较（`> >= < <=` 时双方按 float 比）。 */
    private static function anyNumeric(array $actual, string $value, callable $cmp): bool
    {
        $y = self::parseFloat($value);
        if ($y === null) {
            return false;
        }
        foreach ($actual as $a) {
            $x = self::parseFloat($a);
            if ($x === null) {
                continue;
            }
            if ($cmp($x, $y)) {
                return true;
            }
        }

        return false;
    }

    /** parseFloat 语义 —— 取开头的数字（`'23abc'` → 23.0），取不到返回 null。 */
    private static function parseFloat(string $s): ?float
    {
        if (! preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?/', trim($s), $m)) {
            return null;
        }

        return (float) $m[0];
    }

    /** 字符串相等 —— 两边都像数字时按数值比（`'1'` 与 `1` 视为相等）。 */
    private static function eq(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a === '' || $b === '') {
            return false;
        }
        if (! is_numeric($a) || ! is_numeric($b)) {
            return false;
        }

        return (float) $a === (float) $b;
    }

    /** 值解析：`regex:/…/flags` / 逗号列表 / 标量。 */
    private static function parseValue(string $raw): array
    {
        if (str_starts_with($raw, 'regex:')) {
            $body = trim(substr($raw, 6));
            if (preg_match('#^/([\s\S]*)/([gimsuy]*)$#', $body, $m)) {
                return ['kind' => 'regex', 'pattern' => $m[1], 'flags' => $m[2]];
            }

            return ['kind' => 'regex', 'pattern' => $body, 'flags' => ''];
        }

        if (str_contains($raw, ',')) {
            return ['kind' => 'list', 'list' => array_map('trim', explode(',', $raw))];
        }

        return ['kind' => 'scalar', 'value' => $raw];
    }

    /** 正则编译 —— 分隔符用 `#` 并转义；flags 只保留 PCRE 支持的那几个。 */
    private static function compileRegex(string $pattern, string $flags): ?string
    {
        $delim = '#';
        // ⚠️ 用回调返回替换串 —— preg_replace 的替换串里 `\` 会被当转义序列处理。
        $escaped = preg_replace_callback(
            '/(?<!\\\\)'.preg_quote($delim, '/').'/',
            static fn (): string => '\\'.$delim,
            $pattern
        );
        if ($escaped === null) {
            return null;
        }
        $safe = preg_replace('/[^imsxu]/', '', $flags) ?? '';

        return $delim.$escaped.$delim.$safe;
    }

    /** 顶层分割（尊重括号）。 */
    private static function splitTop(string $str, string $sep): array
    {
        $parts = [];
        $depth = 0;
        $cur = '';
        $len = strlen($str);
        $sepLen = strlen($sep);

        for ($i = 0; $i < $len; $i++) {
            $ch = $str[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
            if ($depth === 0 && substr($str, $i, $sepLen) === $sep) {
                $parts[] = $cur;
                $cur = '';
                $i += $sepLen - 1;
                continue;
            }
            $cur .= $ch;
        }
        $parts[] = $cur;

        return $parts;
    }

    /** 剥掉整体外层括号。 */
    private static function stripOuterParens(string $str): string
    {
        $s = trim($str);
        if (! str_starts_with($s, '(') || ! str_ends_with($s, ')')) {
            return $s;
        }
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            if ($s[$i] === '(') {
                $depth++;
            } elseif ($s[$i] === ')') {
                $depth--;
                if ($depth === 0 && $i < $len - 1) {
                    return $s;
                }
            }
        }

        return $depth === 0 ? trim(substr($s, 1, -1)) : $s;
    }
}
