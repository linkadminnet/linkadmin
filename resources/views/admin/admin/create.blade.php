{{-- Administrator 新增表单 —— 字段在 admin::admin._fields 里（与编辑共用）。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.administrator.add_administrator'),
])

@section('content')
    {{-- 表单布局：默认 vertical（label 在控件上方）—— 全站统一口径；需要同行时在 [x-form] 上写 layout="horizontal"。 --}}
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::admin._fields')
    </x-form>

    {{-- 显式声明 mod,避免 Admin.boot 推断路由 404 --}}
    @adminModule('admin/admin', 'create')
@endsection
