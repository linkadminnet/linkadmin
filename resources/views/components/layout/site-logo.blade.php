{{-- 站点 logo —— **admin / web 三处共用同一个组件**（web 顶栏 · 后台登录页 · 后台侧栏品牌区）；真源 = `sys_setting` · basic/site_icon（读法 `site_icon()`），没配时回落「应用名首字母方块」；⚠️ 两端都注册了主色 / 主色前景 token → 两端通用。 --}}
@props([
    'size'  => 'md',   {{-- sm=32 · md=36 · lg=56 · xl=64 --}}
    'class' => '',
])

@php
    $sizes = [
        'sm' => ['box' => 'h-8 w-8',   'text' => 'text-xs',   'radius' => 'rounded-lg'],
        'md' => ['box' => 'h-9 w-9',   'text' => 'text-sm',   'radius' => 'rounded-lg'],
        'lg' => ['box' => 'h-14 w-14', 'text' => 'text-xl',   'radius' => 'rounded-xl'],
        'xl' => ['box' => 'h-16 w-16', 'text' => 'text-3xl', 'radius' => 'rounded-2xl'],
    ];
    $s    = $sizes[$size] ?? $sizes['md'];
    $icon = site_icon();
    $name = (string) config('app.name');
@endphp

@if ($icon !== '')
    <img src="{{ $icon }}" alt="{{ $name }}"
         class="{{ $s['box'] }} {{ $s['radius'] }} shrink-0 object-cover {{ $class }}">
@else
    <span class="{{ $s['box'] }} {{ $s['radius'] }} {{ $s['text'] }} inline-flex shrink-0 items-center justify-center bg-primary font-bold text-primary-foreground {{ $class }}">{{ mb_substr($name, 0, 1) }}</span>
@endif
