{{-- User 表单字段（新增 / 编辑共用）—— ⚠️ 用户挂的是用户组（一个用户一个组），后台角色是管理员的事；字段顺序：头像 → 账号 → 联系方式 → 资料 → 授权（用户组）→ 状态 → 登录统计。 --}}

@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 用户组候选项（UserController::buildGroupOptions()）
    $groupOptions = $groupOptions ?? [];
    $selectedGroupId = (int) ($groupIdValue ?? 0);

    // 头像当前值（给 [x-form.upload] 的 value-type=url）—— 文本框与预览 img src 必须同一个形态。
    // ⚠️ 本地盘统一用相对地址 —— 走 accessor 会返回绝对 URL → 换域名 / 走 IP 访问时图片直接 404（跨源）。
    $avatarValue = old('avatar');
    if ($avatarValue === null || $avatarValue === '') {
        // 编辑：取**原始值**（不走 accessor）—— 表单要填回「存进库的那个字符串」（裸 path）
        $avatarValue = (string) ($form->entity?->getRawOriginal('avatar_url') ?? '');
    }

    // 用户组候选项 → 下拉选项（id => 标题）
    $groupSelectOptions = [];
    foreach ($groupOptions as $g) {
        $label = (string) $g['name'];
        $desc = trim((string) ($g['note'] ?? ''));
        if ($desc !== '') {
            $label .= '（'.$desc.'）';
        }
        $groupSelectOptions[(int) $g['id']] = $label;
    }

    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag();
    $groupError = $errors->first('group_id');

    // 登录次数统计存在新表 sys_user_login_stat 里（不是 sys_user 的列）
    $loginStats = $loginStats ?? ['hourly' => 0, 'daily' => 0, 'total' => 0];
@endphp

{{-- 头像：走通用上传端点（POST /admin/upload，scope=avatar → 只收图片、≤2MB）。 --}}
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

<x-form.field name="username" :help="__('admin.administrator.letters_digits')" />

<x-form.field name="nickname" />

{{-- ⚠️ :value="old('password', '')" —— 密码框绝不能回填 entity 的 password；old() 保留「校验失败回填」但不会把 hash 送回浏览器；新建必填，编辑留空 = 不改。 --}}
<x-form.field
    type="password"
    name="password"
    :value="old('password', '')"
    :help="$isCreate ? __('admin.administrator.min_6_characters') : __('admin.administrator.empty_current_one')"
/>

{{-- 邮箱 / 手机号：同一行两个（每个字段内部仍是 vertical：label 在上、控件在下）—— 邮箱在左、手机号在右。 --}}
<div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-5">
    <x-form.field name="email" />
    <x-form.field name="mobile" />
</div>

{{-- 资料：性别（0 保密 / 1 男 / 2 女）+ 个人简介（落 sys_user_profile.bio） --}}
<x-form.field
    type="select"
    name="gender"
    :options="$genderOptions"
    :value="old('gender', $form->entity?->gender ?? 0)"
/>

<x-form.field
    type="textarea"
    name="bio"
    :value="old('bio', $bioValue ?? '')"
/>

{{-- ⚠️ 用户组（前台侧的授权单元）—— 一个用户只挂一个组；后台角色是管理员的事，前台用户不挂角色。 --}}
<div>
    <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-fg">
        {{ __('common.user.user_group') }}
        <x-form.tip
            :text="__('admin.user.member_belongs_exactly_one_group_managed')"
            :label="__('admin.user.about_user_groups')"
        />
    </label>

    @if (count($groupSelectOptions))
        {{-- 普通下拉（不开下拉内搜索）；第一项是「无」（空值 = 不挂组），新建时默认选中它。 --}}
        <x-form.select
            name="group_id"
            id="f-group"
            :options="$groupSelectOptions"
            :value="old('group_id', $selectedGroupId ?: '')"
            :extend="[
                'optionAllowEmptyOption' => true,
                'placeholder' => __('admin.rbac.none'),
            ]"
        />
    @else
        <p class="text-xs text-faint">{{ __('admin.user.no_user_groups_available_create_first') }}</p>
    @endif

    @if ($groupError)
        <p class="mt-1 text-xs text-rose-600">{{ $groupError }}</p>
    @endif
</div>

{{-- 状态：正常 / 屏蔽 —— 兜底开关，排在授权之后 --}}
<x-form.field
    type="select"
    name="status"
    :options="$statusOptions"
    :value="old('status', $form->entity?->status ?? 1)"
    :help="__('admin.administrator.blocked_account_sign_admin_panel')"
/>

{{-- 登录次数统计：⚠️ 每个输入框旁边带一个隐藏字段（原字段名 + _orig，页面加载时的原值）—— 没改就不写。 --}}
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
