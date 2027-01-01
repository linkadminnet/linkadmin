<?php

namespace App\Web\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** web 端整页缓存命中事件 —— 命中缓存时下游中间件链被短路 → 有副作用的中间件（如 center 的 CaptureInviteRef）不会执行。 */
class PageCacheHit
{
    use Dispatchable;

    public function __construct(
        public readonly Request $request,
        public readonly Response $response,
    ) {}
}
