<?php

namespace App\Common\Helpers;

/**
 * RegexPattern —— 正则规则的「口径转换」：Laravel `regex:` 规则 ↔ JS 正则（Parsley）↔ HTML5 `pattern`。
 * ⚠️ 三处各自会出事：① 分隔符不同（PHP 的 `#…#i` 原样塞给 Parsley 会被当字面量 → 合法值全被判「格式不对」）；② 规则串按 `|` 拆条而正则参数里的 `|` 是「或」→ 拆坏后半截 → Parsley 初始化抛异常；③ 修饰符 HTML5 `pattern` 不支持（隐式整串匹配），JS 只支持 `i`/`m`/`s` → PHP 独有修饰符丢弃（服务端校验才是权威）。
 */
final class RegexPattern
{
    /** 规则前缀 —— 只认 `regex:`：`not_regex:` 的语义是「不能匹配」，前端没有对应的约束 → 整体忽略。 */
    private const RULE_RE = '/^regex\s*:\s*(.*)$/is';

    /** 拆条时要保护的规则前缀 —— `regex:` 与 `not_regex:` 的参数都要整段保留（不能按 `|` 拆）。 */
    private const ANY_RULE_RE = '/^(?:not_)?regex\s*:\s*(.*)$/is';

    /**
     * 拆一条规则串 → 规则片段数组（例：`required|regex:#a|b#i` → `['required', 'regex:#a|b#i']`）。
     * ⚠️ 正则参数里的 `|` 不是分隔符 —— 拆坏就把正则截断成非法正则。
     *
     * @return array<int, string>
     */
    public static function splitRules(string $rule): array
    {
        $pieces = [];
        $buf = '';
        $len = strlen($rule);

        for ($i = 0; $i < $len; $i++) {
            $ch = $rule[$i];

            if ($ch === '|' && ! self::hasOpenRegexParam($buf)) {
                $pieces[] = trim($buf);
                $buf = '';

                continue;
            }

            $buf .= $ch;
        }

        $pieces[] = trim($buf);

        return array_values(array_filter($pieces, static fn (string $p): bool => $p !== ''));
    }

    /**
     * 规则串 → [模式, 修饰符]；不是正则规则 / 规则不合法 → null。
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $rule): ?array
    {
        if (! preg_match(self::RULE_RE, trim($rule), $m)) {
            return null;
        }

        [$source, $flags, $terminated] = self::parseBody($m[1]);

        if (! $terminated || $source === '') {
            return null;
        }

        return [$source, $flags];
    }

    /**
     * 规则串 → JS 正则串（给 Parsley 的 `data-parsley-pattern`）。
     * ⚠️ 用斜杠形式 `/模式/修饰符`（裸串会被 Parsley 加上 `^…$` 两端锚 → 「以 / 开头」的规则被误判）；修饰符只保留 JS 有的 `i` / `m` / `s`。
     */
    public static function forJs(?string $rule): ?string
    {
        $parsed = $rule === null ? null : self::parse($rule);

        if ($parsed === null) {
            return null;
        }

        [$source, $flags] = $parsed;

        $jsFlags = '';
        foreach (str_split($flags) as $flag) {
            if (in_array($flag, ['i', 'm', 's'], true)) {
                $jsFlags .= $flag;
            }
        }

        // ⚠️ 模式里带换行 → Parsley 认斜杠形式的那个正则跨不过换行 → 只能退回裸模式（修饰符随之丢失）
        if (str_contains($source, "\n")) {
            return $source;
        }

        return '/'.$source.'/'.$jsFlags;
    }

    /**
     * 规则串 → HTML5 `pattern` 属性值（裸模式：无分隔符、无修饰符）。
     * ⚠️ 只给「两端都锚定」的正则 —— HTML5 的 pattern 是隐式整串匹配，「以 / 开头」这种规则会变成「整串必须等于 /」→ 合法值全被拦掉；修饰符在 HTML5 里没有对应（`i` 会丢）→ 服务端校验才是权威。
     */
    public static function forHtml(?string $rule): ?string
    {
        $parsed = $rule === null ? null : self::parse($rule);

        if ($parsed === null) {
            return null;
        }

        $source = $parsed[0];

        if (! str_starts_with($source, '^') || ! str_ends_with($source, '$')) {
            return null;
        }

        return $source;
    }

    private static function hasOpenRegexParam(string $buf): bool
    {
        if (! preg_match(self::ANY_RULE_RE, $buf, $m)) {
            return false;
        }

        [, , $terminated] = self::parseBody($m[1]);

        return ! $terminated;
    }

    /**
     * 解析正则参数 → [模式, 修饰符, 是否闭合]。
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function parseBody(string $body): array
    {
        if ($body === '') {
            return ['', '', false];
        }

        $delim = $body[0];
        $pairs = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];

        if (isset($pairs[$delim])) {
            $end = self::findUnescaped($body, $pairs[$delim], 1);
        } elseif (ctype_alnum($delim) || $delim === '\\' || ctype_space($delim)) {
            // 没有分隔符 → 整段就是模式（PHP 不允许这么写，但规则串里常见）
            return [$body, '', true];
        } else {
            $end = self::findUnescaped($body, $delim, 1);
        }

        if ($end === null) {
            return [$body, '', false];
        }

        $source = substr($body, 1, $end - 1);
        $flags = substr($body, $end + 1);

        if (! preg_match('/^[a-zA-Z]*$/', $flags)) {
            return [$body, '', false];   // 修饰符非法 → 当没闭合（宁可不出规则，也不给错正则）
        }

        return [$source, $flags, true];
    }

    /**
     * 从 $from 起找第一个未被转义的 $char —— PHP 的分隔符规则就是这样：
     * 结束分隔符取第一个未转义的分隔符（后面必须全是合法修饰符，否则 PHP 自己就报「Unknown modifier」）。
     */
    private static function findUnescaped(string $s, string $char, int $from): ?int
    {
        $len = strlen($s);

        for ($i = $from; $i < $len; $i++) {
            if ($s[$i] === '\\') {
                $i++;   // 跳过被转义的字符（`\/` 之类）

                continue;
            }

            if ($s[$i] === $char) {
                return $i;
            }
        }

        return null;
    }
}
