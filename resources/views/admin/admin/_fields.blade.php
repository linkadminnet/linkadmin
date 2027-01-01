{{-- Administrator 表单字段（新增 / 编辑共用）—— ⚠️ 用户挂的是用户组（一个用户一个组），后台角色是管理员的事。 --}}
@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 角色候选项（AdminController::buildRoleOptions()）
    $roleOptions = $roleOptions ?? [];
    // 已选角色 id（controller 注入）
    $selectedRoles = array_map('intval', (array) ($rolesValue));

    // 头像当前值（给 [x-form.upload] 的 value-type=url）—— 文本框与预览 img src 必须同一个形态。
    // ⚠️ 编辑取**原始值**（不走 accessor）：表单要填回的是「存进库的那个字符串」（裸 path），不是解析后的地址；
    //    本地盘统一用相对地址 —— 绝对 URL 换域名 / 走 IP 访问时图片直接 404（跨源）。
    $avatarValue = old('avatar');
    if ($isCreate) {
        $avatarValue = $avatarValue ?: '';
    } elseif ($avatarValue === null || $avatarValue === '') {
        $avatarValue = (string) ($form->entity?->getRawOriginal('avatar_url') ?? '');
    }

    // 角色候选项 → 下拉选项（id => 标题；只显示角色名，不拼备注）
    $roleSelectOptions = [];
    foreach ($roleOptions as $r) {
        $roleSelectOptions[(int) $r['id']] = (string) $r['name'];
    }

    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag();
    $rolesError = $errors->first('roles');

    $passwordHelp = $isCreate ? __('admin.administrator.min_6_characters') : __('admin.administrator.empty_current_one');
@endphp
        {{-- ⚠️ 头像走通用上传端点（POST /admin/upload，scope=avatar → 只收图片、≤2MB）。 --}}
        <div>
            <label class="mb-1 block text-sm font-medium text-fg">{{ __('common.user.avatar') }}</label>
            <div class="la-upload-avatar">
                <x-form.upload
                    name="avatar"
                    value-type="url"
                    scope="avatar"
                    :value="$avatarValue"
                    accept="image/jpeg,image/png,image/webp"
                    :placeholder="__('admin.administrator.no_avatar_selected')"
                    :help="__('admin.administrator.jpg_png_webp_up_2mb')"
                />
            </div>
        </div>

        <x-form.field name="nickname" />

        <x-form.field name="username" :help="__('admin.administrator.letters_digits')" />

        {{-- ⚠️ :value="old('password', '')" —— 密码框绝不能回填 entity 的 password；old() 保留「校验失败回填」但不会把 hash 送回浏览器。 --}}
        <x-form.field
            type="password"
            name="password"
            :value="old('password', '')"
            :help="$passwordHelp"
        />

        {{-- 邮箱 / 手机号：同一行两个（字段内部仍是竖排）—— 手机号在邮箱之后（邮箱在左、手机号在右）。 --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-5">
            <x-form.field name="email" />
            <x-form.field name="mobile" />
        </div>

        {{-- ⚠️ 角色可挂多个（sys_admin_role_assign）；tags 模式下 preline 不生成 toggle —— wrapper 自己就是那个输入框。 --}}
        <div>
            <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-fg">
                {{ __('common.administrator.roles') }}
                <span class="text-red-500" title="{{ __('common.administrator.required') }}">*</span>

                {{-- 说明收进「问号」里 —— 浮层由 shared/overlay/tip.js 挂到 body，弹窗 iframe 里不会被裁掉 --}}
                <x-form.tip
                    :text="__('admin.administrator.least_one_role_required_revoke_own_admin')"
                    :label="__('admin.administrator.about_roles')"
                />
            </label>

            @if (count($roleSelectOptions))
                <x-form.select
                    name="roles[]"
                    id="f-roles"
                    :options="$roleSelectOptions"
                    :value="old('roles', $selectedRoles)"
                    :required="true"
                    :extend="[
                        'isMultiple' => true,
                        'mode' => 'tags',
                        'optionAllowEmptyOption' => false,
                        'placeholder' => __('admin.administrator.select_roles'),
                    ]"
                />
            @else
                <p class="text-xs text-faint">{{ __('admin.administrator.no_roles_available_create_first_under') }}</p>
            @endif

            @if ($rolesError)
                <p class="mt-1 text-xs text-rose-600">{{ $rolesError }}</p>
            @endif
        </div>

        {{-- 状态：正常 / 屏蔽 —— **放最后**（状态是兜底开关，排在角色之后） --}}
        <x-form.field
            type="select"
            name="status"
            :options="$statusOptions"
            :value="$isCreate ? old('status', 1) : $form->value('status')"
            :help="__('admin.administrator.blocked_account_sign_admin_panel')"
        />

        {{-- 登录次数统计存在新表 sys_user_login_stat 里；⚠️ 每个输入框旁边带一个隐藏字段（原字段名 + _orig，页面加载时的原值）。 --}}
        @php
        $loginStats = $loginStats ?? ['hourly' => 0, 'daily' => 0, 'total' => 0];
    @endphp
        <div class="rounded-card border border-line bg-surface-2 p-4">
            <p class="text-sm font-medium text-fg">{{ __('admin.administrator.failed_sign_statistics') }}</p>
            <p class="mt-1 text-xs text-muted">
                {!! __('admin.administrator.successful_failed_attempts_both_increment') !!}
            </p>

            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-5">
                <div>
                    <input type="hidden" name="login_count_hourly_orig" value="{{ $loginStats['hourly'] }}">
                    <x-form.field
                        name="login_count_hourly"
                        type="number"
                        :label="__('admin.administrator.failed_sign_ins_last_hour')"
                        :value="old('login_count_hourly', $loginStats['hourly'])"
                        :extend="['min' => 0, 'step' => 1]"
                        :help="__('admin.administrator.expires_1_hour')"
                    />
                </div>

                <div>
                    <input type="hidden" name="login_count_daily_orig" value="{{ $loginStats['daily'] }}">
                    <x-form.field
                        name="login_count_daily"
                        type="number"
                        :label="__('common.administrator.failed_sign_ins_today')"
                        :value="old('login_count_daily', $loginStats['daily'])"
                        :extend="['min' => 0, 'step' => 1]"
                        :help="__('admin.administrator.resets_end_day')"
                    />
                </div>

                <div>
                    <input type="hidden" name="login_count_total_orig" value="{{ $loginStats['total'] }}">
                    <x-form.field
                        name="login_count_total"
                        type="number"
                        :label="__('common.administrator.total_failed_sign_ins')"
                        :value="old('login_count_total', $loginStats['total'])"
                        :extend="['min' => 0, 'step' => 1]"
                        :help="__('admin.administrator.counts_consecutive_failures')"
                    />
                </div>
            </div>
        </div>
