{{-- addon-icons —— 引某个插件自有图标集；★ 框架子集不再由扫描决定，插件的菜单图标必须在固定清单内。 --}}
@props([
    'name' => null,
])

@php
    // 与 tailwind 产物共用「按视图命名空间注入」那条路径的去重锁
    // → 同一个插件的图标集无论被几条路径命中，都只渲染一次。
    $addonName = $name ?: \App\Common\Services\Addon\AddonIcons::current();
    $html = ($addonName)
        ? \App\Common\Services\Addon\AddonIcons::renderFor($addonName)
        : '';
@endphp

{{-- ⚠️ **这里 `{!! !!}` 是安全的**（别改成 `{{ }}`）—— 同 addon-css：
     `AddonIcons::renderFor()` 返回服务端拼的 `<link rel="stylesheet" href="…">`，href 已 `e()` 转义。 --}}
{!! $html !!}
