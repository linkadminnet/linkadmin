{{-- 权限规则编辑表单 —— 字段在 admin::rule._fields 里（与新增共用）；type(menu|file) 是 view-only 字段，RuleForm::normalizeInput() 落库前翻成 is_menu 0/1；表单只暴露「人能维护」的字段。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.rbac.edit_permission_rule_id', ['id' => $form->id()]),
])

@section('content')
<x-form :form="$form" :action="$formAction" class="space-y-5">
@include('admin::rule._fields')
</x-form>

@adminModule('rbac/rule', 'update')
@endsection
