{{-- page-config —— 页面级配置的唯一输出点。
⚠️ 必须排在 @vite 之前 —— vite 注入的是 type="module"（defer），晚于 head 里的普通 inline script；放后面 → shared/core/config.js 读到的值是空的。 --}}
@props([
    'area' => null,      // 'admin' | 'web' | null（按当前路由自动判定）
    'editors' => true,   // 是否装配编辑器清单（false = 跳过读 DB，装期用）
])

@php
    $pc = \App\Common\Support\PageConfig::instance()->boot($area, (bool) $editors);

    // ★ 权限上下文（按钮级权限控制）—— **只算一次**。
    //   · 只在 admin 域算（web 端没有按钮级权限这回事）
    //   · 只在已登录时算（登录页不该去查规则表）
    //   · 权限载荷只在本组件装配（旧的 `<x-layout.admin-perms />` 已删）→ 用 setDefault（「先写的赢」）。
    if (! $pc->has('perms')
        && app(\App\Common\Services\Locale\LocaleService::class)->areaFor(request()) === \App\Common\Services\Locale\LocaleService::AREA_ADMIN
        && \Illuminate\Support\Facades\Auth::guard('admin')->check()) {
        $pc->setDefault('perms', app(\App\Admin\Services\AdminPermissionService::class)->pagePayload());
    }

    $payload = $pc->toArray();
@endphp

@once('page-config')
    {{-- ★ 页面级配置的唯一一段输出；⚠️ JSON_HEX_TAG|AMP|APOS|QUOT —— 防「字符串里带 </script>」把标签提前闭合（XSS）。 --}}
    <script>window.__config = Object.assign(window.__config || {}, @json($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));</script>
@endonce
