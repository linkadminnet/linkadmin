{{-- 角色列表 — view 只负责结构,列/路由/行为在 mods/rbac/role.js init({...}) --}}

@extends('admin::layouts.embed', ['title' => __('common.administrator.roles')])

@section('content')
    <x-admin.list-shell :title="__('common.administrator.roles')" :desc="__('admin.rbac.built_roles_read_only')">
        <button
            type="button"
            data-crud-action="add"
            data-crud-url="{{ route('admin.role.create') }}"
            data-crud-title="{{ __('admin.rbac.add_role') }}"
            class="la-btn-primary h-9 px-2 text-sm"
        >
            <i class="ti ti-plus"></i>
            {{ __('admin.administrator.add') }}
        </button>

    </x-admin.list-shell>

    @adminModule('rbac/role', 'index')
@endsection
