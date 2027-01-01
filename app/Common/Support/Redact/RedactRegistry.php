<?php

namespace App\Common\Support\Redact;

use Illuminate\Support\Facades\Log;

/**
 * 脱敏规则注册表 —— 插件在这里登记「哪些字段 / 哪些值要脱敏、怎么脱」；框架不内置任何敏感字段知识（规则与脱敏回调全由插件给，框架只提供「匹配 + 调用回调」这套机制）。
 * ⚠️ 每条规则必须声明适用范围（`when`）—— 后台管理员通常需要看完整手机号，全局默认脱敏会让后台不可用；缺 `when` 的规则 → 注册时拒收 + 记一条日志。两种匹配器互补：`path`（精确可审计）· `value`（兜底但可能误伤）。
 */
final class RedactRegistry
{
    /**
     * @var array<int, array{path?:string, value?:string, mask:callable, when:array<string,array<int,string>>}>
     */
    protected array $rules = [];

    /** 总开关 —— 关掉后 `apply()` 原样返回（运维应急用）。 */
    protected bool $enabled = true;

    /**
     * 登记一条「按字段路径」的规则。
     *
     * @param  string  $path  点号路径，`*` 匹配一段（如 `items.*.phone`）
     * @param  callable(mixed,string):mixed  $mask  脱敏回调（值, 字段路径）→ 脱敏后的值；原样返回 = 不脱敏
     * @param  array{end?:array<int,string>, route?:array<int,string>, path?:array<int,string>}  $when  适用范围（**必填**）
     */
    public function path(string $path, callable $mask, array $when = []): static
    {
        return $this->push(['path' => $path, 'mask' => $mask], $when);
    }

    /**
     * 登记一条「按值特征」的规则。
     *
     * @param  string  $pattern  正则（匹配**字符串化后的值**）
     * @param  callable(mixed,string):mixed  $mask  脱敏回调（值, 字段路径）→ 脱敏后的值；原样返回 = 不脱敏
     * @param  array{end?:array<int,string>, route?:array<int,string>, path?:array<int,string>}  $when  适用范围（**必填**）
     */
    public function value(string $pattern, callable $mask, array $when = []): static
    {
        if (@preg_match($pattern, '') === false) {
            Log::warning('[redact] 规则的值正则不合法 → 已忽略：'.$pattern);

            return $this;
        }

        return $this->push(['value' => $pattern, 'mask' => $mask], $when);
    }

    /**
     * 登记一条规则（**适用范围缺一不可**）。
     *
     * @param  array{path?:string, value?:string, mask:callable}  $rule
     * @param  array<string,array<int,string>>  $when
     */
    protected function push(array $rule, array $when): static
    {
        $when = $this->normalizeWhen($when);

        if ($when === []) {
            Log::warning('[redact] 规则缺少适用范围（when: end / route / path）→ 已忽略 —— '
                .'全局默认脱敏会让后台看不到完整信息，规则必须自己声明适用范围');

            return $this;
        }

        $this->rules[] = $rule + ['when' => $when];

        return $this;
    }

    /**
     * 归一化适用范围：值统一成数组（字符串按单元素处理），维度只认 end / route / path。
     *
     * @param  array<string,mixed>  $when
     * @return array<string,array<int,string>>
     */
    protected function normalizeWhen(array $when): array
    {
        $out = [];

        foreach (['end', 'route', 'path'] as $dimension) {
            $value = $when[$dimension] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $items = is_array($value) ? $value : [$value];
            $items = array_values(array_filter(array_map(
                fn ($item) => is_scalar($item) ? (string) $item : '',
                $items
            ), fn (string $item) => $item !== ''));

            // ⚠️ URI 维度的口径：`Request::path()` 没有前导斜杠（`api/user/1`）—— 规则里按习惯写成 `/api/*` 也要能命中 → 两边都去掉前导斜杠再比。
            if ($dimension === 'path') {
                $items = array_map(fn (string $item) => ltrim($item, '/'), $items);
            }

            if ($items !== []) {
                $out[$dimension] = $items;
            }
        }

        return $out;
    }

    /** 有没有登记规则 —— 中间件据此跳过解码 / 编码。 */
    public function hasRules(): bool
    {
        return $this->rules !== [];
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function disable(): static
    {
        $this->enabled = false;

        return $this;
    }

    public function enable(): static
    {
        $this->enabled = true;

        return $this;
    }

    /**
     * 对一份载荷套用全部规则。
     *
     * @param  mixed  $payload  待脱敏的数据（通常是解码后的 JSON）
     * @param  array{end?:string, route?:?string, path?:?string}  $context  当前请求的上下文
     * @return mixed 原样返回 = 没命中任何规则（调用方可据此跳过重新编码）
     */
    public function apply(mixed $payload, array $context = []): mixed
    {
        if (! $this->enabled || $this->rules === [] || ! is_array($payload)) {
            return $payload;
        }

        $applicable = array_values(array_filter(
            $this->rules,
            fn (array $rule) => $this->matchesContext($rule['when'], $context)
        ));

        if ($applicable === []) {
            return $payload;
        }

        /** @var array<string,mixed> $flat 字段路径 => 标量值 */
        $flat = [];
        $this->flatten($payload, '', $flat);

        foreach ($applicable as $rule) {
            foreach ($flat as $path => $value) {
                $hit = isset($rule['path'])
                    ? $this->matchPath((string) $rule['path'], $path)
                    : $this->matchValue((string) $rule['value'], $value);

                if (! $hit) {
                    continue;
                }

                $masked = ($rule['mask'])($value, $path);

                if ($masked === $value) {
                    continue;
                }

                $payload = $this->set($payload, $path, $masked);
                $flat[$path] = $masked;
            }
        }

        return $payload;
    }

    /**
     * 规则是否适用于当前上下文 —— **声明了的维度必须全部命中**（AND）。
     *
     * @param  array<string,array<int,string>>  $when
     * @param  array<string,mixed>  $context
     */
    protected function matchesContext(array $when, array $context): bool
    {
        foreach ($when as $dimension => $patterns) {
            $actual = $context[$dimension] ?? null;

            if ($actual === null || $actual === '') {
                return false;   // 声明了维度但上下文里没有 → 不适用（宁可不脱敏，也不误脱）
            }

            $actual = (string) $actual;

            // ⚠️ URI 维度：请求路径没有前导斜杠 → 去掉再比（规则侧已在 normalizeWhen 里去过）。
            if ($dimension === 'path') {
                $actual = ltrim($actual, '/');
            }

            $hit = false;

            foreach ($patterns as $pattern) {
                if ($pattern === '*' || $this->matchScope($pattern, $actual)) {
                    $hit = true;
                    break;
                }
            }

            if (! $hit) {
                return false;
            }
        }

        return true;
    }

    /** 字段路径匹配 —— `*` 匹配**一段**（不跨 `.`）。 */
    protected function matchPath(string $pattern, string $path): bool
    {
        return (bool) preg_match($this->globToRegex($pattern), $path);
    }

    /**
     * 适用范围维度的通配匹配（路由名 / URI）—— `*` 匹配**任意字符**（可跨 `.` 与 `/`）。
     * ⚠️ 与字段路径的 `*` 语义故意不同：字段路径的 `*` 只匹配一段，而 URI 的 `/api/*` 本来就该覆盖 `/api/user/1`。
     */
    protected function matchScope(string $pattern, string $value): bool
    {
        $quoted = preg_quote($pattern, '#');
        $quoted = str_replace(['\*', '\?'], ['.*', '.'], $quoted);

        return (bool) preg_match('#^'.$quoted.'$#u', $value);
    }

    /** 值匹配 —— 正则作用在**字符串化后的值**上。 */
    protected function matchValue(string $pattern, mixed $value): bool
    {
        if (is_array($value) || is_object($value) || is_bool($value) || $value === null) {
            return false;
        }

        return (bool) preg_match($pattern, (string) $value);
    }

    /** 通配转正则 —— `*` → `[^.]+`、`?` → `[^.]`。 */
    protected function globToRegex(string $pattern): string
    {
        $quoted = preg_quote($pattern, '#');
        $quoted = str_replace(['\*', '\?'], ['[^.]+', '[^.]'], $quoted);

        return '#^'.$quoted.'$#u';
    }

    /**
     * 摊平载荷 —— 收集「字段路径 => 标量值」。
     *
     * @param  array<string,mixed>  $flat
     */
    protected function flatten(mixed $node, string $prefix, array &$flat): void
    {
        if (! is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $this->flatten($value, $path, $flat);

                continue;
            }

            $flat[$path] = $value;
        }
    }

    /**
     * 按**具体路径**写回（路径里已经没有 `*` 了）。
     *
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    protected function set(array $payload, string $path, mixed $value): array
    {
        $segments = explode('.', $path);
        $cursor = &$payload;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $cursor[$segment] = $value;

                break;
            }

            if (! isset($cursor[$segment]) || ! is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }

            $cursor = &$cursor[$segment];
        }

        unset($cursor);

        return $payload;
    }
}
