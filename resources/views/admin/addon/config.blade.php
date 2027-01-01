{{-- 插件配置页 —— 共享外壳：框架「插件管理 → 配置」（弹窗模式 ?modal=1）与插件自带 standalone 配置页两处复用；变量契约见 App\Admin\Support\AddonConfigPage。 --}}
@extends('admin::layouts.embed', ['title' => $title ?? 'Configuration'])

@php
    $inModal    = (bool) ($inModal ?? false);
    $backUrl    = $backUrl ?? null;
    $formAction = $formAction ?? url()->current();
    $groupKeys  = array_keys($grouped ?? []);
    $activeGroup = old('_group', $groupKeys[0] ?? null);
    if (! in_array($activeGroup, $groupKeys, true)) {
        $activeGroup = $groupKeys[0] ?? null;
    }
@endphp

@section('content')
<div class="space-y-4" id="addon-config-page" data-name="{{ $name }}" data-mode="{{ $mode ?? 'grouped' }}">

    <div class="la-panel">
        {{-- 标题条：独立页显示「返回 + 插件名」；弹窗里标题由顶栏承担，不重复插件名） --}}
        @if (! $inModal || count($groupKeys) > 1)
            <div class="la-panel-heading">
                @unless ($inModal)
                    @if ($backUrl)
                        <a href="{{ $backUrl }}" class="text-sm text-primary hover:underline">{{ __('admin.marketplace.back_plugin_management_2') }}</a>
                    @endif

                    {{-- ⚠️ 标题块只在传了 title 时才渲染（pageTitle 为空 = 只有页签条）；description 选填；弹窗里不渲染（标题由顶栏承担）。 --}}
                    @if (! empty($pageTitle))
                        <div class="la-panel-lead">
                            <p class="la-panel-title">{{ $pageTitle }}</p>
                            @if (! empty($pageDesc))
                                <p class="la-panel-desc">{{ $pageDesc }}</p>
                            @endif
                        </div>
                    @endif
                @endunless

                {{-- ⚠️ 关联配置按钮（config.php 顶层 related）必须排在页签条之前 —— .la-panel-heading > .la-nav 是 flex-basis:100%（页签条自己换行到第二行通栏），排在它后面会被挤到第三行；
                     且必须全屏弹窗打开（data-modal-fullscreen）—— 目标页在弹窗里开，不把当前 iframe 的内容整个换掉。 --}}
                @if (! empty($relatedLinks ?? []))
                    <div class="la-panel-tools">
                        @foreach ($relatedLinks as $relatedLink)
                            <a href="{{ $relatedLink['url'] }}"
                               class="la-btn-default"
                               data-modal="true"
                               data-title="{{ $relatedLink['label'] }}"
                               data-modal-fullscreen="true">
                                @if (($relatedLink['icon'] ?? '') !== '')<i class="{{ $relatedLink['icon'] }} mr-1"></i>@endif{{ $relatedLink['label'] }}
                            </a>
                        @endforeach
                    </div>
                @endif

                @include('admin::addon._partials.config-tabs', [
                    'groupKeys'   => $groupKeys,
                    'groupLabels' => $groupLabels ?? [],
                    'activeGroup' => $activeGroup,
                ])
            </div>
        @endif

        <div class="la-panel-body">
            @include('admin::addon._partials.config-form-body', [
                'formAction'   => $formAction,
                'successClose' => (bool) ($successClose ?? false),
            ])
        </div>
    </div>
</div>
@endsection

{{-- 显式指定 mod 名，避免 core.js URL detection 把本页误识别成别的模块（字段按钮 / 二次确认都在这个 mod 里）。 --}}
@adminModule('addon/config', 'config')
