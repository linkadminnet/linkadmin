{{-- addon-css —— 引某个插件自己编译的 Tailwind 产物（资源分层）；归属由 AddonContext 中间件标记（addon 可以覆盖路由名前缀 → 靠路由名反推不可靠）。 --}}
@props([
    'name' => null,
    'area' => null,
])

@php
    // 走 AddonStyles::renderFor —— 与「按视图命名空间注入」的路径**共用同一把去重锁** → 同一个插件的 CSS 只渲染一次。
    $addonName = $name ?: \App\Common\Services\Addon\AddonStyles::current();
    $addonArea = $area ?: \App\Common\Services\Addon\AddonStyles::currentArea();
    $html = ($addonName && $addonArea)
        ? \App\Common\Services\Addon\AddonStyles::renderFor($addonName, $addonArea)
        : '';
@endphp

{{-- ⚠️ **这里 `{!! !!}` 是安全的**（别改成转义输出）—— `AddonStyles::renderFor()` 返回的是**服务端拼的 link 标签**，href 走 `e()` 转义、URL 走 `asset()`（同源）；
     ⚠️ 插件的 CSS **从不被内联进 HTML**（框架视图里一个 style 标签都没有）⇒ 不存在「CSS 里塞 </style> 截断标签」那条注入路径。 --}}
{!! $html !!}
