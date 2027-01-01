{{-- 角色新增表单 —— 字段在 admin::role._fields 里（与编辑共用）；无「超级管理员」勾选框（内置角色不可修改）、无 Guard 下拉（端信息在权限区里）；新建默认状态=启用、上级=超级管理员；字段逐行排。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.rbac.add_role'),
])

@section('content')
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::role._fields')
    </x-form>

    @adminModule('rbac/role', 'create')
@endsection
