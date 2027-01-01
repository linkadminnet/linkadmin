@php
    // 从异常 / 状态码推断错误码与标题
    $code = isset($code) ? (int) $code : (isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500);
    $title = $title ?? match(true) {
        $code === 404 => __('web.common.page_not_found'),
        $code === 403 => __('web.common.access_denied'),
        $code === 500 => __('web.common.something_went_wrong'),
        $code === 503 => __('web.common.service_temporarily_unavailable'),
        default       => __('web.common.oops'),
    };
    $desc = $desc ?? match(true) {
        $code === 404 => __('web.common.page_visited_moved_removed_existed'),
        $code === 403 => __('web.common.sorry_permission_access_resource'),
        $code === 500 => __('web.common.engineers_notified_again'),
        $code === 503 => __('web.common.system_under_maintenance_check_back'),
        default       => __('web.common.something_unexpected_happened_again'),
    };
    // 框架/业务解耦：框架 web error 页只链框架自己的路由（web.home）。
    //   业务可在自己的 Handler::render() 里把异常 route 到业务增强版 error 页补全导航项。
@endphp

@extends('web::layouts.app', ['title' => $code . ' - ' . $title, 'pageTitle' => $title, 'site' => $site, 'active' => ''])

@section('content')
    <section class="min-h-[70vh] flex items-center justify-center px-4 sm:px-6 py-12 sm:py-16">
        <div class="max-w-2xl mx-auto text-center">
            {{-- 错误码 --}}
            <div class="mb-6">
                <div
                    class="text-7xl sm:text-8xl lg:text-9xl font-extrabold bg-gradient-to-br from-blue-600 to-violet-600 bg-clip-text text-transparent leading-none"
                >
                    {{ $code }}
                </div>
            </div>

            {{-- 图标 + 标题 --}}
            <div class="mb-4">
                <span class="mb-3 inline-block text-5xl text-brand-600"><i class="ti {{ match(true) { $code === 404 => 'ti-search', $code === 403 => 'ti-lock', $code === 500 => 'ti-alert-triangle', $code === 503 => 'ti-tools', default => 'ti-alert-triangle' } }}"></i></span>
                <h1 class="text-2xl sm:text-3xl font-bold mb-2">{{ $title }}</h1>
                <p class="text-slate-600 text-sm sm:text-base">{{ $desc }}</p>
                {{-- ⚠️ 自定义文案（4xx 的 abort 提示语，如「授权已被后台屏蔽…」）—— 5xx 不传 --}}
                @if (!empty($message))
                    <p class="mt-3 rounded-card border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-700">{{ $message }}</p>
                @endif
            </div>

            {{-- 操作按钮 --}}
            <div class="flex flex-wrap items-center justify-center gap-3 mt-8">
                <a
                    href="{{ route('web.home') }}"
                    class="inline-flex items-center px-6 py-3 rounded bg-blue-600 hover:bg-blue-700 text-white font-medium transition shadow-sm shadow-blue-600/30"
                >
                    ← {{ __('web.common.back_home') }}
                </a>
                <button
                    type="button"
                    onclick="history.length > 1 ? history.back() : (window.location.href = '{{ route('web.home') }}')"
                    class="inline-flex items-center px-6 py-3 rounded border border-slate-300 hover:border-slate-400 text-slate-700 font-medium transition"
                >
                    {{ __('web.common.go_back') }}
                </button>
            </div>

            {{-- 框架/业务解耦：404 页不放「推荐入口 / 搜索文档」—— 框架只有一个可去的入口（首页），与上面的主按钮重复；
                 业务可在自己的 Handler::render() 里把异常 route 到业务增强版 error 页补全导航项。 --}}
        </div>
    </section>
@endsection

{{-- 显式声明本页无模块 —— 否则 core.js 按 URL 推导，去 import /static/web/mods/<不存在的路径>.js（404 + console error）。 --}}
@webModule('')
