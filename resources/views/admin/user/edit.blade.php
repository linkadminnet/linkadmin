{{-- User 编辑表单 —— 字段在 admin::user._fields 里（与新增共用）。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.user.edit_user_id', ['id' => (string) $form->id()]),
])

@section('content')
    {{-- 表单布局：默认 **vertical**（label 在控件上方）—— 全站 60+ 表单的统一口径。 --}}
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::user._fields')
    </x-form>

    {{-- 显式声明 mod,避免 Admin.boot 推断路由 404 --}}
    @adminModule('user/user', 'update')
@endsection
