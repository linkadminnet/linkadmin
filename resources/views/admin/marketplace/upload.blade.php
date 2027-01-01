@extends('admin::layouts.embed', ['title' => $title])

@php

    // 页面级配置的服务端装配（单点）：改造前这一整段是内联 script，现在由页面级配置组件在 head 里输出一段 window.__config。
    // ⚠️ 本页没有市场页那张表，但「依赖弹窗」要读这里的 urls，「从市场装依赖」也要读市场账号（uid/token）→ 两份全局配置都补上。

    \App\Common\Support\PageConfig::instance()->merge('market', [
        'urls' => [
            'install'      => route('admin.marketplace.install'),
            'dependencies' => route('admin.marketplace.plugins.dependencies'),
            'enable'       => route('admin.marketplace.plugins.enable'),

            // 本地安装（ZIP 收包 + 本体安装）

            'uploadStore'   => route('admin.marketplace.upload.store'),
            'uploadInstall' => route('admin.marketplace.upload.install'),
        ],
    ]);
@endphp

@section('content')
{{-- ⚠️ 不要加页面级 max-width 宽度壳 —— iframe 里的 main 已经给了内边距，视图再套一层 = 二次收窄。 --}}
<div>

    <div class="la-panel">
        <div class="la-panel-heading">
            <div class="la-panel-lead">
                <a href="{{ route('admin.marketplace.market.public') }}" class="text-sm text-primary hover:underline">{{ __('admin.marketplace.back_plugin_management_2') }}</a>
                <p class="la-panel-title mt-2">{{ __('common.marketplace.local_install') }}</p>
            </div>
        </div>

        <div class="la-panel-body">
            {{-- 骨架与市场页弹窗共用一份（variant=page → root #addons-upload-page） --}}
            @include('admin::marketplace._partials.upload-ui', ['variant' => 'page', 'maxMb' => $maxMb])
        </div>
    </div>
</div>

{{-- 通用动态弹窗 —— 账号 / 配置等弹窗用；安装流程走 Admin.installDialog（自带独立 DOM） --}}
@include('admin::marketplace._partials.dynamic-modal')
@endsection
