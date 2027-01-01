{{-- 权限区（角色 / 用户组表单共用）—— 按端分组，每端一块规则树；$hint 是本区底部那行提示文案，由调用方传已译好的串。 --}}

<div class="border-t border-line pt-5 space-y-4" data-perm-tree-block>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-semibold text-fg">{{ __('admin.rbac.permissions') }}</h3>
        <div class="flex items-center gap-3">
            <span data-perm-tree-count class="text-xs text-faint"></span>
            <input
                type="search"
                data-perm-tree-filter
                placeholder="{{ __('admin.rbac.filter_rule_name_display_name') }}"
                class="la-input h-8 w-48 text-xs"
            >
        </div>
    </div>

    @foreach ($guards as $guard)
        @php
            $nodes = $ruleTrees[$guard] ?? [];
        @endphp

        <div class="rounded-card border border-line" data-perm-guard-block="{{ $guard }}">
            {{-- 分组标题（没有「该端全部」开关） --}}
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-3 py-2">
                <span class="text-sm font-medium text-fg">{{ $guardLabels[$guard] ?? $guard }}</span>
            </div>

            {{-- ⚠️ 规则树组件自带 data-form-keep-enabled → 折叠 / 筛选掉的分支里勾的项照样提交。 --}}
            <div class="p-2 max-h-[26rem] overflow-y-auto">
                @if (count($nodes))
                    <x-form.tree
                        name="rule_ids"
                        :nodes="$nodes"
                        :checked="$selectedRuleIds"
                        data-perm-tree="{{ $guard }}"
                    />
                @else
                    <p class="px-2 py-4 text-xs text-faint">{{ __('admin.rbac.no_permission_rules') }}</p>
                @endif
            </div>
        </div>
    @endforeach

    <p class="text-xs text-faint">
        {{ $hint }}
    </p>
</div>
