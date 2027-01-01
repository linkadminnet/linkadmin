{{-- 用户头像 —— **web 端唯一的头像渲染口**（顶栏右上角 · 用户中心侧栏 · 账户设置页）；样式统一走设计系统的 `.la-avatar`（渐变底 + 白色首字母），没头像时回落「昵称 / 用户名首字母」。
     ⚠️ 别再各处自己画 —— 曾有三套（顶栏蓝底 / 侧栏灰底 / 渐变）→ 同一账号在两处长得不一样。 --}}
@props([
    'user'  => null,   {{-- User 模型；null = 只出首字母（用于「首字母模板」） --}}
    'size'  => 'md',   {{-- sm=28 · md=40 · lg=56（对应 .la-avatar--*） --}}
    'name'  => null,   {{-- 显示名（默认取 nickname ?: username） --}}
    'class' => '',
])

@php
    $displayName = $name ?? ($user?->nickname ?: ($user?->username ?? ''));
    $initial     = $displayName !== '' ? mb_substr($displayName, 0, 1) : '?';
    // ⚠️ avatar_url 是 accessor：相对路径已解析成完整 URL —— 别再包 Storage::url()（会双前缀 → 403）
    $avatarUrl   = $user?->avatar_url;
@endphp

@if ($avatarUrl)
    <img src="{{ $avatarUrl }}" alt="{{ $displayName }}" class="la-avatar la-avatar--{{ $size }} object-cover {{ $class }}">
@else
    <span class="la-avatar la-avatar--{{ $size }} {{ $class }}">{{ $initial }}</span>
@endif
