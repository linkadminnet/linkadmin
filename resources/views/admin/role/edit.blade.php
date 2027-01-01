{{-- 角色编辑表单 —— 字段在 admin::role._fields 里（与新增共用）；内置角色（超级管理员 / 后台管理员 / 前台管理员）不可编辑（服务端会拦 403）；无 Guard 下拉（端信息在权限区里）；字段逐行排。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.rbac.edit_role_id', ['id' => (string) $form->id()]),
])

@section('content')
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::role._fields')
    </x-form>

    @adminModule('rbac/role', 'update')
@endsection
