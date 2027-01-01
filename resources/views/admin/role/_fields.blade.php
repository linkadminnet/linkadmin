{{-- 角色表单字段（新增 / 编辑共用）—— 无 Guard 下拉（端信息在权限区里）；字段逐行排。 --}}
@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 权限区（RoleController::withRoleFormData() 拼好）
    $ruleTrees       = $ruleTrees ?? [];
    $guards          = $guards ?? [];
    $guardLabels     = $guardLabels ?? [];
    $selectedRuleIds = $selectedRuleIds ?? [];

    // 上级角色候选项（**一棵树**，跨端）
    $parentOptionsAll = $parentRoleOptions ?? [];
    $parentOptionsMap = [];
    foreach ($parentOptionsAll as $opt) {
        $parentOptionsMap[(int) $opt['id']] = $opt['title'];
    }

    // 上级角色：**没有「无」这个选项** —— 每个角色都要挂一个上级。
    // 选中的优先顺序：本角色当前的上级（编辑才有）→ 列表第一项（通常是超级管理员）。
    $parentIds       = array_map('intval', array_keys($parentOptionsMap));
    $currentParentId = $isCreate ? 0 : (int) ($form->value('parent_id') ?: 0);
    $selectedParent  = in_array($currentParentId, $parentIds, true) ? $currentParentId : ($parentIds[0] ?? 0);

    // 别名留空的提示：新增 = 随机生成 6 位小写字母；编辑 = 保持原名
    $aliasHelp = $isCreate ? __('admin.rbac.blank_generate_random_6_letter_identifier') : __('admin.rbac.blank_current_identifier');
@endphp
        {{-- 角色名（业务标识）：**可留空**。 --}}
        <x-form.field name="name" />

        <x-form.field
            name="alias"
            :help="$aliasHelp"
        />

        {{-- 上级角色：框架下拉单选（可跨端 —— 角色没有 guard 列）。⚠️ 没有「无」选项：角色必须挂一个上级。 --}}
        <x-form.item
            :label="__('common.rbac.parent_role')"
            :help="__('admin.rbac.only_permissions_parent_role_owns_remain')"
        >
            <x-form.select
                name="parent_id"
                :options="$parentOptionsMap"
                :value="old('parent_id', $selectedParent)"
                :data-parent-options="json_encode($parentOptionsAll, JSON_UNESCAPED_UNICODE)"
            />
        </x-form.item>

        @include('admin::_permissions', ['hint' => __('admin.rbac.permissions_grouped_area_admin_web_api')])

        {{-- 归属：自定义 / 系统 / 已启用的本地插件（存标识、展示名称）。 --}}
        <x-form.field
            type="select"
            name="owner"
            :options="$ownerOptions"
            :value="old('owner', $ownerValue)"
        />

        {{-- 备注在**状态之上**（两个各占一行）—— 备注是单行 input（列是 varchar(255)） --}}
        <x-form.field name="note" />

        <x-form.field
            type="select"
            name="status"
            :options="$statusOptions"
            :value="old('status', $isCreate ? 1 : $statusValue)"
            :help="__('admin.rbac.disabled_users_holding_role_no_longer')"
        />
