<?php

namespace App\Web\Support\PageCache;

use Spatie\ResponseCache\Serializers\JsonSerializer;
use Symfony\Component\HttpFoundation\Response;

/** 整页缓存序列化器 —— 剥掉 `Set-Cookie`；⚠️ Laravel 每个响应都挂 session cookie，而 spatie 的 JsonSerializer 默认全量存 headers → 命中时把渲染者的 session id 发给所有访客。 */
class PageCacheSerializer extends JsonSerializer
{
    public function serialize(Response $response): string
    {
        $clone = clone $response;
        $clone->headers->remove('Set-Cookie');

        return parent::serialize($clone);
    }

    public function unserialize(string $serializedResponse): Response
    {
        $response = parent::unserialize($serializedResponse);
        $response->headers->remove('Set-Cookie');

        return $response;
    }
}
