<?php

namespace App\Common\Middleware;

use App\Common\Support\EntryGate;
use App\Common\Support\Redact\RedactRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 响应出口脱敏 —— 把 `RedactRegistry` 里登记的规则套到 **JSON 响应**上（admin 走 `ApiResponse`、插件自建 JSON 响应 → 只在某一个出口做，别的出口全漏）。
 * ⚠️ **只处理 `application/json`**（HTML 页面 / 文件下载 / 二进制流原样放行）；⚠️ **脱敏失败绝不 500**（解码失败 / 规则抛异常 → 原样放行）；⚠️ **在整页缓存写盘之前执行**（缓存里存的是脱敏后的内容）。
 */
class RedactResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $registry = app(RedactRegistry::class);

        if (! $registry->enabled() || ! $registry->hasRules()) {
            return $response;
        }

        if (! str_contains((string) $response->headers->get('Content-Type'), 'application/json')) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return $response;
        }

        $payload = json_decode($content, true);

        if (! is_array($payload)) {
            return $response;   // 不是 JSON 数组（标量 / 解码失败）→ 原样放行
        }

        try {
            $masked = $registry->apply($payload, $this->context($request));
        } catch (\Throwable $e) {
            return $response;   // 规则抛异常 → 原样放行，别把接口带崩
        }

        if ($masked === $payload) {
            return $response;   // 没命中任何规则 → 不动它（省一次编码）
        }

        $response->setContent((string) json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response->headers->remove('Content-Length');   // 长度变了 → 旧的头会让前端解析失败

        return $response;
    }

    /**
     * 规则的适用范围上下文 —— 端 / 路由名 / 路径。
     *
     * @return array{end?:string, route?:string, path?:string}
     */
    protected function context(Request $request): array
    {
        $context = [
            'end' => EntryGate::areaForPath($request->path()),
            'path' => $request->path(),
        ];

        $route = $request->route();

        if ($route !== null && is_object($route) && method_exists($route, 'getName')) {
            $name = $route->getName();

            if (is_string($name) && $name !== '') {
                $context['route'] = $name;
            }
        }

        return $context;
    }
}
