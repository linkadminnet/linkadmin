{{-- 系统设置 —— 分组独立表单 + Preline 页签（参照 addons/yungift 的 config/index.blade.php）。 --}}
@extends('admin::layouts.embed', ['title' => $title, 'active' => $active])

@section('content')
    <div class="space-y-4">

        <x-settings.panel
            :groups="$groups"
            :title="$pageTitle ?? __('common.common.system_settings')"
        />
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
