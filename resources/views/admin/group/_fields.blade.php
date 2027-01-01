{{-- 分组权限表单字段（新增 / 编辑共用）—— ⚠️ 没有上级角色（分组是扁平的），权限树按端分块展示。 --}}
@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 权限区（GroupController::withGroupFormData() 拼好）
    $ruleTrees       = $ruleTrees ?? [];
    $guards          = $guards ?? [];
    $guardLabels     = $guardLabels ?? [];
    $selectedRuleIds = $selectedRuleIds ?? [];

    // 别名留空的提示：新增 = 按名称自动生成；编辑 = 保持原别名
    $aliasHelp = $isCreate ? __('admin.user.blank_generate_identifier_automatically') : __('admin.rbac.blank_current_identifier');
@endphp
        {{-- 名称在上、别名在下 —— 别名（业务标识）**可留空**。 --}}
        <x-form.field name="name" :label="__('common.user.name')" />

        <x-form.field
            name="alias"
            :label="__('common.user.alias')"
            :help="$aliasHelp"
        />

        @include('admin::_permissions', ['hint' => __('admin.user.permissions_grouped_area_web_api_tick')])

        {{-- 归属在权限之下：自定义 / 系统 / 已启用的本地插件（存标识、展示名称）。 --}}
        <x-form.field
            type="select"
            name="owner"
            :options="$ownerOptions"
            :value="old('owner', $ownerValue)"
        />

        {{-- 备注在**状态之上**（两个各占一行） --}}
        <x-form.field name="note" />

        <x-form.field
            type="select"
            name="status"
            :options="$statusOptions"
            :value="old('status', $isCreate ? 1 : $statusValue)"
            :help="__('admin.user.disabled_members_group_no_longer')"
        />
