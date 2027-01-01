<?php

namespace App\Common\Listeners;

use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use ReflectionMethod;
use ReflectionNamedType;

/** 把 query / body 里的业务参数还原成「路由参数」（约定：path 全字面量）；⚠️ `->where(...)` 的约束改由本监听器接手执行，PHP 方法签名一行不用改。 */
class BindQueryParameters
{
    /**
     * 控制器方法签名里「可由 query 注入」的参数规格缓存（key = `Class@method`）。
     *
     * @var array<string, array<string, array{type: ?string, required: bool}>>
     */
    protected static array $specs = [];

    /** 事件监听入口 —— 由 `CommonServiceProvider::boot()` 挂到 `RouteMatched`。 */
    public function handle(RouteMatched $event): void
    {
        $this->bind($event->request, $event->route);
    }

    protected function bind(Request $request, Route $route): void
    {
        $spec = $this->spec($route);
        $wheres = $route->wheres ?? [];

        // ① 签名声明过的参数：按类型转换 + 执行 where 约束
        foreach ($spec as $name => $meta) {
            if ($route->parameter($name) !== null) {
                continue;   // path 已绑定 → query 不得覆盖
            }

            $raw = $request->input($name);

            if ($raw === null) {
                if ($meta['required']) {
                    abort(404, __('common.common.missing_parameter_name', ['name' => $name]));
                }

                continue;
            }

            $value = $this->cast($raw, $meta['type']);

            if ($value === null) {
                abort(404, __('common.common.invalid_parameter_name', ['name' => $name]));
            }

            $this->assertMatches($name, $value, $wheres);

            $route->setParameter($name, $value);
        }

        // ② 其余 query 参数也放进 route parameters —— Form 类靠 `$this->route('id')` 取参（控制器签名里根本没有 $id 的那些）。
        foreach ($request->query() as $name => $value) {
            if ($route->parameter($name) === null) {
                $route->setParameter($name, $value);
            }
        }
    }

    /**
     * 执行路由上的 where 约束（URI 去掉 {param} 后由本监听器接手）。
     * ⚠️ Laravel 的 where 正则是无锚定的片段匹配 → 这里用 `preg_match('/^'.$pattern.'$/u', $value)` 判定整串。
     */
    protected function assertMatches(string $name, mixed $value, array $wheres): void
    {
        $pattern = $wheres[$name] ?? null;

        if (! is_string($pattern) || $pattern === '') {
            return;
        }

        if (is_array($value)) {
            foreach ($value as $one) {
                $this->assertMatches($name, $one, $wheres);
            }

            return;
        }

        if (! is_scalar($value)) {
            abort(404, __('common.common.invalid_parameter_name', ['name' => $name]));
        }

        $pattern = trim($pattern);

        // 已经是完整正则（含分隔符与修饰符）→ 直接用
        if (preg_match('/^([a-zA-Z]+\[.*\].*)$/', $pattern)) {
            $ok = @preg_match($pattern, (string) $value);
        } else {
            $ok = @preg_match('/^(?:'.$pattern.')$/u', (string) $value);
        }

        if ($ok !== 1) {
            abort(404, __('common.common.invalid_parameter_name', ['name' => $name]));
        }
    }

    /**
     * 解析控制器方法签名里「可由 query 注入」的参数。
     *
     * @return array<string, array{type: ?string, required: bool}>
     */
    protected function spec(Route $route): array
    {
        $uses = $route->getAction('uses');

        if (is_array($uses) && count($uses) === 2) {
            [$class, $method] = $uses;
        } elseif (is_string($uses) && str_contains($uses, '@')) {
            [$class, $method] = explode('@', $uses, 2);
        } else {
            return [];
        }

        if (! is_string($class) || ! is_string($method)) {
            return [];
        }

        $key = $class.'@'.$method;

        if (array_key_exists($key, self::$specs)) {
            return self::$specs[$key];
        }

        $spec = [];

        try {
            if (! class_exists($class)) {
                return self::$specs[$key] = [];
            }

            $reflection = new ReflectionMethod($class, $method);
        } catch (\Throwable $e) {
            return self::$specs[$key] = [];
        }

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();

            // 类类型（Request / 领域服务 / 模型）→ 由容器解析，不是 query 参数
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                continue;
            }

            $spec[$parameter->getName()] = [
                'type' => $type instanceof ReflectionNamedType ? $type->getName() : null,
                // ⚠️ 「没有默认值」= 必填（原本是 path 参数，缺失时路由匹配不上）；不能用 allowsNull() 判断 —— 无类型声明的参数 allowsNull() 恒为 true。
                'required' => ! $parameter->isOptional() && ! $parameter->isDefaultValueAvailable(),
            ];
        }

        return self::$specs[$key] = $spec;
    }

    /** 按声明类型转换；转换不合法返回 null（调用方据此 404）。 */
    protected function cast(mixed $raw, ?string $type): mixed
    {
        if ($type === null) {
            // ⚠️ 无类型声明的参数也只接受标量（安全审计 P1-5b）—— query 参数可以是数组（`?id[]=1`），灌进标量参数后 `(string) $id` 抛「Array to string conversion」⇒ 整页 500；数组 → 返 null → 上游 `abort(404)`。
            return is_array($raw) ? null : $raw;
        }

        return match ($type) {
            'int' => filter_var($raw, FILTER_VALIDATE_INT) === false ? null : (int) $raw,
            'float' => is_numeric($raw) ? (float) $raw : null,
            'bool' => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'string' => is_scalar($raw) ? (string) $raw : null,
            'array' => is_array($raw) ? $raw : null,
            default => $raw,
        };
    }
}
