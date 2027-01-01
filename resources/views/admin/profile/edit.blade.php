{{-- 头像：悬停显示「编辑」，点击即上传；居中；走通用上传端点（POST /admin/upload，scope=avatar）→ 路径暂存到隐藏字段。 --}}

@php
    // 头像展示地址：库里存的是裸 path 或完整 URL → 交给 Admin::avatarUrl() 按站点当前存储配置解析，与 [x-form.upload] 的 previews 同一口径。
    $avatarUrl = $user->avatarUrl();
    $hasAvatar = $avatarUrl !== null;

    // 上传参数与 [x-form.upload] 同构（同一个上传库 + 直传 / 分片端点）；落盘标志全 false → 不需要 policy 令牌。
    // ⚠️ 直传 / 分片两段配置由控制器给（$uploadExtra，视图不调 Service）。
    $uploadOpts = array_merge([
        'endpoint' => route('admin.upload'),
        'scope'    => 'avatar',
        'accept'   => 'image/jpeg,image/png,image/webp',
        'maxSize'  => 2 * 1024 * 1024,
    ], $uploadExtra ?? []);
    $initial   = mb_substr($user->nickname ?? $user->username ?? 'A', 0, 1);
    // ⚠️ `$isSuperAdmin`（用户名不可改）/ `$linkedUser` / `$canBindUser` 都由 ProfileController::edit() 传入。
@endphp

@extends('admin::layouts.embed', ['title' => $title, 'active' => $active])

@adminModule('auth/profile', 'index')

@section('content')
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-6">
        {{-- 左侧：个人信息（头像 + 基本资料）· 底部同一行放「绑定账号」按钮；⚠️ 左栏占 2/6（≈1/3）—— 比整页五五分窄一截（右边的操作日志表更需要宽度），但也不能太窄。 --}}
        <div class="lg:col-span-2">
            <div class="la-panel">
                <div class="la-panel-heading">
                    <div class="la-panel-lead">
                        <p class="la-panel-title">{{ __('admin.user.personal_information') }}</p>
                    </div>
                </div>

                <div class="la-panel-body">
                    {{-- ⚠️ 资料表单用 contents（display:contents）—— 让「保存 / 重置」与行尾的「解绑」独立 form 排进同一行（form 不能嵌套）。 --}}
                    <div class="flex flex-wrap items-center gap-3">
                        <form
                            id="profile-info-form"
                            method="POST"
                            action="{{ route('admin.profile.update') }}"
                            class="contents"
                        >
                            @csrf

                            <div class="basis-full space-y-5 border-b border-line pb-5">
                                {{-- 头像：居中 + 悬停显示「编辑」+ 点击即上传；⚠️ 隐藏字段不能放进 hidden 容器 —— form.js 的 excludeHiddenInputs() 会把它 disabled 掉。 --}}
                                <div class="flex justify-center">
                                    {{-- ⚠️ **没有「修改个人资料」权限 → 头像只读**（不出上传入口） --}}
                                    <{{ $canUpdate ? 'button' : 'div' }}
                                        @if ($canUpdate)
                                            type="button"
                                            id="f-avatar-trigger"
                                            title="{{ __('common.user.click_change_avatar') }}"
                                            data-avatar-upload-opts='@json($uploadOpts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)'
                                        @endif
                                        class="group relative inline-flex size-24 items-center justify-center overflow-hidden rounded-full border border-line bg-surface-2"
                                    >
                                        @if ($hasAvatar)
                                            <img
                                                src="{{ $avatarUrl }}"
                                                alt=""
                                                id="f-avatar-preview"
                                                class="size-24 object-cover"
                                            >
                                        @else
                                            <span
                                                id="f-avatar-preview"
                                                class="flex size-24 items-center justify-center rounded-full bg-primary text-3xl font-semibold text-white"
                                            >
                                                {{ $initial }}
                                            </span>
                                        @endif
                                        @if ($canUpdate)
                                            <span
                                                class="absolute inset-0 flex items-center justify-center bg-black/60 text-sm font-medium text-white opacity-0 transition group-hover:opacity-100"
                                            >
                                                {{ __('common.user.edit') }}
                                            </span>
                                        @endif
                                    </{{ $canUpdate ? 'button' : 'div' }}>
                                </div>

                                @if ($canUpdate)
                                    {{-- 暂存上传结果的路径（空 = 本次没换头像 → 服务端不动 avatar_url） --}}
                                    <input type="hidden" name="avatar" id="f-avatar-value" value="">
                                    <p id="f-avatar-msg" class="hidden text-center text-xs"></p>
                                @endif

                                {{-- 用户名 —— ⚠️ 超级管理员账号不可改（readonly，仍提交原值）：用户名是「谁在用后台」的标识，改名等于把超管账号换掉了。 --}}
                                <div>
                                    <label class="block text-sm font-medium text-fg mb-1">
                                        {{ __('common.user.username') }} <span class="text-rose-500">*</span>
                                    </label>
                                    <input
                                        name="username"
                                        value="{{ old('username', $user->username) }}"
                                        required
                                        maxlength="64"
                                        autocomplete="username"
                                        placeholder="{{ __('admin.user.letters_digits_sign') }}"
                                        @readonly($isSuperAdmin || ! $canUpdate)
                                        class="w-full px-4 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm {{ ($isSuperAdmin || ! $canUpdate) ? 'bg-surface-2 text-muted cursor-not-allowed' : '' }}"
                                    >
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-fg mb-1">
                                        {{ __('common.user.nickname') }} <span class="text-rose-500">*</span>
                                    </label>
                                    <input
                                        name="nickname"
                                        value="{{ old('nickname', $user->nickname) }}"
                                        required
                                        @readonly(! $canUpdate)
                                        maxlength="64"
                                        placeholder="{{ __('admin.user.shown_admin_top_bar_user_list') }}"
                                        class="w-full px-4 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                                    >
                                </div>

                                {{-- 手机号放到邮箱下面 —— 邮箱在上、手机号在下。 --}}
                                <div>
                                    <div class="mb-1 flex items-center gap-2">
                                        <label class="text-sm font-medium text-fg">{{ __('common.ui.email') }}</label>
                                        <span class="text-xs text-faint">{{ __('admin.user.password_recovery_notifications') }}</span>
                                    </div>
                                    <input
                                        name="email"
                                        type="email"
                                        value="{{ old('email', $user->email) }}"
                                        @readonly(! $canUpdate)
                                        maxlength="32"
                                        autocomplete="email"
                                        placeholder="{{ __('admin.user.optional') }}"
                                        class="w-full px-4 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                                    >
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-fg mb-1">{{ __('common.user.phone_number') }}</label>
                                    <input
                                        name="mobile"
                                        value="{{ old('mobile', $user->mobile) }}"
                                        @readonly(! $canUpdate)
                                        maxlength="32"
                                        autocomplete="tel"
                                        placeholder="{{ __('admin.user.optional') }}"
                                        class="w-full px-4 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                                    >
                                </div>
                            </div>

                            {{-- 保存 / 重置 —— 与右侧的「绑定账号」按钮同一行；⚠️ 没有「修改个人资料」权限 → 不出保存按钮（页面只读） --}}
                            @if ($canUpdate)
                                <button
                                    type="submit"
                                    class="inline-flex justify-center items-center px-4 py-2 rounded bg-primary hover:bg-primary/90 text-white text-sm font-medium transition shadow-sm shadow-primary/20"
                                >
                                    {{ __('common.user.save') }}
                                </button>
                                <button
                                    type="reset"
                                    class="inline-flex justify-center items-center px-4 py-2 rounded border border-line bg-surface text-fg hover:bg-surface-2 text-sm font-medium transition"
                                >
                                    {{ __('common.user.reset') }}
                                </button>
                            @endif
                        </form>

                        {{-- 绑定用户账号 —— ⚠️ 不占页面宽度：只留「绑定账号」按钮（弹窗里填账号 / 密码），已绑定时显示账号 + 解绑（独立 form，不能嵌套）；绑的是当前登录的 admin（只认 sys_admin.user_id）。
                             ⚠️ 两道闸：权限规则 admin.profile.bind-user；跨端一键登录开关 $canBindUser（关掉不给绑定入口，解绑保留）。 --}}
                        @if ($canBind && $linkedUser)
                            <div class="ml-auto flex flex-wrap items-center gap-2">
                                <span class="text-xs text-faint">
                                    {{ __('common.auth.linked_account') }}: <b class="text-fg">{{ $linkedUser->username }}</b>
                                </span>
                                <form method="POST" action="{{ route('admin.profile.unbind-user') }}">
                                    @csrf
                                    <button type="submit" class="la-btn-default h-8 px-3 text-xs">
                                        {{ __('admin.user.unlink') }}
                                    </button>
                                </form>
                            </div>
                        @elseif ($canBind && $canBindUser)
                            <a
                                data-modal="true"
                                href="{{ route('admin.profile.bind-user.form') }}"
                                data-title="{{ __('admin.user.link_account') }}"
                                data-modal-size="sm"
                                data-modal-height="340px"
                                class="ml-auto inline-flex justify-center items-center px-4 py-2 rounded border border-line bg-surface text-fg hover:bg-surface-2 text-sm font-medium transition"
                            >
                                {{ __('admin.user.link_account') }}
                            </a>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- 右侧：操作日志（表格，AJAX 加载） --}}
        <div class="lg:col-span-4">
            <div class="la-panel">
                <div class="la-panel-heading">
                    <div class="la-panel-lead">
                        <p class="la-panel-title">{{ __('common.log.operation_logs') }}</p>
                    </div>
                </div>
                <div class="la-panel-body">
                    {{-- 工具栏：只有「刷新」—— 日志是只读的；⚠️ 刷新按钮必须带 id="la-table-refresh-icon" + data-crud-refresh-icon，点它时图标转一圈（crud-table 的统一约定）。 --}}
                    <div class="flex flex-wrap items-center gap-2 py-2 border-b border-line">
                        <button
                            type="button"
                            data-crud-action="refresh"
                            data-crud-refresh-icon="la-table-refresh-icon"
                            class="la-btn-default h-9 px-2 text-sm"
                        >
                            <svg id="la-table-refresh-icon" class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" /></svg>
                        </button>
                    </div>

                    {{-- 列与数据源在 mods/auth/profile.js（Tabulator + 远程分页） --}}
                    <div id="la-table"></div>
                </div>
            </div>
        </div>
    </div>
@endsection
