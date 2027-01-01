{{-- x-upload —— 文件上传控件（只读文本框 + 预览 + 单/多文件）；⚠️ 落盘位置 = local（强制本地）/ private（不可直取）/ internal（只有程序能读，优先于 private 且永不上云）三个布尔。 --}}

@props([
    'name'          => null,
    'value'         => null,
    'valueType'     => 'id',              // id | url | text
    'responseField' => 'display_path',    // 从响应 data 里取哪个字段（默认=展示用路径）
    'accept'        => '',
    'multiple'      => false,
    'maxFiles'      => 10,
    'maxSize'       => 10,                // ⚠️ 单位是 **MB**
    'scope'         => 'default',         // 服务端策略名（config('upload.scopes')）
    'readonly'      => false,             // 值输入框（url / text 语义）是否**只读**；默认可编辑
    'local'         => false,             // true = 一定落本地（不上云）
    'private'       => false,             // true = 不可直接访问（落私有目录 / 云端私有对象）
    'internal'      => false,             // true = 只有程序能读（落内部目录；**优先于 private**，永不上云）
    'endpoint'      => null,              // null = 自动探测 admin.upload → web.upload → '/upload'
    'picker'        => true,              // 是否显示「选择」（从附件管理选已有文件）；附件库只有公开文件 → 私有 / 内部档自动隐藏
    'compact'       => false,             // 紧凑版（工具栏内嵌用：不显示只读文本框）
    'preview'       => true,              // 是否显示**预览区**（附件管理列表里不要预览 → false）
    'params'        => [],                // 前端缩放 / 压缩参数（数组）→ 随文件一起发给服务端，落进 sys_attachment.params
    'pickLabel'     => null,              // 上传按钮文案（默认走 __()，见下方 php 块）
    'pickPrimary'   => false,             // 上传按钮用主色（蓝）—— 页面级主操作用
    'errorToast'    => false,             // true = 上传出错走**通用的右上角 toast**（不写在按钮底下）
    'placeholder'   => null,              // 值输入框占位文案（默认走 __()，见下方 php 块）
    'help'          => null,
    'extend'        => [],                // 透传给前端上传库的附加选项（array）
    'items'         => null,              // 可选：控制器已解析好的附件 DTO 列表（id 语义）→ 传了就不查库
])

@php
    $valueType = in_array($valueType, ['id', 'url', 'text'], true) ? $valueType : 'id';

    // ⚠️ 按钮 / 占位文案默认走 __()：@props 默认值是常量表达式位置（不许函数调用）→ 默认给 null 再在此解析
    $pickLabel   = $pickLabel   ?? __('common.ui.upload');
    $placeholder = $placeholder ?? __('common.addon.no_file_selected');

    // ===== 1. value → 列表（单值 / 数组 / "a,b" 三种形态） =====
    if (is_array($value)) {
        $values = array_values(array_filter(array_map('strval', $value), fn ($v) => $v !== ''));
    } elseif (is_string($value) && str_contains($value, ',')) {
        $values = array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
    } elseif ($value !== null && $value !== '') {
        $values = [(string) $value];
    } else {
        $values = [];
    }

    // id 模式：取已有附件元信息（服务端渲染首屏预览 + 路径）；url 模式值本身就是路径，不查表
    // ⚠️ 控制器传了 items 就不查库；没传走请求级 memo（同一批 id 一个请求只查一次，不产生 N+1）
    $passedItems = $items;
    $items = [];
    if ($valueType === 'id' && $values !== []) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $values))));
        if ($ids !== []) {
            if (is_array($passedItems)) {
                $items = $passedItems;
            } else {
                $memo = request()->attributes;
                $memoKey = 'form.upload.items:'.implode(',', $ids);
                $items = $memo->get($memoKey);
                if ($items === null) {
                    try {
                        $items = app(\App\Common\Services\Attachment\AttachmentService::class)->toDtoList($ids);
                    } catch (\Throwable $e) {
                        $items = [];   // 附件表不可用（刚装完 / 迁移未跑）→ 只显示 id，不报错
                    }
                    $memo->set($memoKey, $items);
                }
            }
        }
    }

    // url 语义：预解析「值 → 可显示的地址」—— 存的是裸 path，客户端不知道站点用云盘还是本地盘，由服务端解析
    $previews = [];
    if ($valueType === 'url') {
        foreach ($values as $__v) {
            $__v = (string) $__v;
            if ($__v === '') {
                continue;
            }
            try {
                $__u = app(\App\Common\Services\Attachment\StorageResourceService::class)->webUrl($__v);
                if ($__u !== null && $__u !== '') {
                    $previews[$__v] = $__u;
                }
            } catch (\Throwable $e) { /* 解析不了 → 客户端回落 webUrlFromPath */ }
        }
    }

    // ===== 3. endpoint 自动探测 =====
    if ($endpoint === null) {
        $endpoint = '/upload';
        foreach (['admin.upload', 'web.upload'] as $__routeName) {
            try {
                if (\Illuminate\Support\Facades\Route::has($__routeName)) {
                    $endpoint = route($__routeName);
                    break;
                }
            } catch (\Throwable $e) { /* 路由参数缺失 → 继续回退 */ }
        }
    }

    // 附件库列表地址（仅后台有）—— picker 浮层列表 + id 语义按路径反查附件都要用
    // ⚠️ 无论开不开 picker 都要算，否则 id 语义改不了路径
    $listUrl = '';
    try {
        if (\Illuminate\Support\Facades\Route::has('admin.upload.list')) {
            $listUrl = route('admin.upload.list');
        }
    } catch (\Throwable $e) { /* 无该路由 → 不可反查附件 */ }
    if ($picker && ($listUrl === '' || $valueType === 'text')) {
        $picker = false;
    }

    // 附件库只列公开文件 → 私有 / 内部档（含 scope 强制私有的 cert）没有可选的，不给「选择」
    $scopePolicy = \App\Common\Services\Attachment\UploadService::policy($scope) ?? [];
    if ($picker && ($private || $internal || ! empty($scopePolicy['force_private']))) {
        $picker = false;
    }

    // id 语义的路径框能不能改：改的是路径、提交的是附件 id → 必须能按路径反查附件（无附件库只能只读回显）
    $idPathEditable = ($valueType === 'id') && (! $readonly) && ($listUrl !== '');

    // 落盘标志令牌（local / private / internal）—— ⚠️ 必须加密：明文传 private=0 就能把证书传到公开目录
    // ⚠️ internal 优先于 private（服务端 resolvePolicy 再判一次），internal = 只有程序能读、永不上云
    $policyToken = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
        'local'    => (bool) $local,
        'private'  => (bool) $private,
        'internal' => (bool) $internal,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // 浏览器直传：云存储插件开了「客户端直传」且没强制本地 / 内部档 → 给出直传端点；null = 照常服务端中转
    // 服务端在 params 端点里还会再判一次，页面渲染后切了开关也安全
    $direct = null;
    if (! $local && ! $internal) {
        try {
            $direct = app(\App\Common\Services\Attachment\DirectUploadService::class)->clientConfig();
        } catch (\Throwable $e) {
            $direct = null;
        }
    }

    // 分片上传（服务端中转的大文件）：开关在 config/upload.php 的 chunk.enabled；开着时大文件走「一片一请求」，绕开单请求上传上限
    $chunk = null;
    try {
        $chunk = app(\App\Common\Services\Attachment\ChunkUploadService::class)->clientConfig();
    } catch (\Throwable $e) {
        $chunk = null;
    }

    // ===== 6. 传给前端库的选项 =====
    $extra = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $extra   = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $extra = $extend;
    }

    $opts = array_merge([
        'endpoint'      => $endpoint,
        'direct'        => $direct,
        'chunk'         => $chunk,
        'scope'         => $scope,
        'policy'        => $policyToken,
        'valueType'     => $valueType,
        'responseField' => $responseField,
        'multiple'      => (bool) $multiple,
        'maxFiles'      => $multiple ? (int) $maxFiles : 1,
        'maxSize'       => (int) round(((float) $maxSize) * 1024 * 1024),   // MB → 字节
        'accept'        => (string) $accept,
        'listUrl'       => $listUrl,
        'items'         => $items,
        'values'        => $values,
        'previews'      => $previews,   // 值 → 可显示的地址（url 语义；服务端已按存储配置解析好）
        'readonly'      => (bool) $readonly,
        'resolvable'    => ($listUrl !== ''),   // 能否按路径反查附件（id 语义改路径用）
        // ★ 出错走通用右上角 toast（而非按钮底下的行内红字）—— 表单里的上传仍走行内提示
        'errorToast'    => (bool) $errorToast,
        // ★ 前端缩放 / 压缩参数 → 随文件一起发给服务端 → 落进 sys_attachment.params
        'params'        => is_array($params) ? $params : [],
    ], $extra);

    // id 模式文本框显示**路径**（不是文件名）；url 模式文本框显示 URL（它本身就是字段）
    $displayValue = $valueType === 'id'
        ? implode(', ', array_map(fn ($i) => $i['display_path'] ?? ($i['name'] ?? ('#' . $i['id'])), $items))
        : implode(', ', $values);
@endphp

<div
    data-upload
    data-upload-opts='@json($opts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)'
    {{ $attributes->merge(['class' => 'la-upload']) }}
>
    {{-- 工具条：文本框 / 文本域 + 按钮 --}}
    <div class="flex flex-wrap items-start gap-2">
        @if ($valueType === 'text')
            {{-- text 模式：可编辑文本域（值 = 内容 / 路径）；★ data-upload-input = 「这是值载体，可改」标记：shared/widgets/upload.js 监听它的 change → 按新内容重建预览。 --}}
            <textarea
                name="{{ $name }}"
                rows="6"
                placeholder="{{ $placeholder }}"
                @readonly($readonly)
                class="w-full flex-1 rounded border border-line bg-surface px-3 py-2 font-mono text-xs text-fg placeholder:text-faint focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 read-only:bg-surface-2"
                data-upload-input
                data-upload-text>{{ implode("\n", $values) }}</textarea>
        @else
            @unless ($compact)
                @if ($valueType === 'url')
                    {{-- url 模式：文本框本身就是字段（name = 字段名）→ 可编辑；改完（change / 失焦）→ 预览按新路径重绘（shared/widgets/upload.js applyValueInput）。 --}}
                    <input
                        type="text"
                        value="{{ $displayValue }}"
                        name="{{ $name }}"
                        placeholder="{{ $placeholder }}"
                        @readonly($readonly)
                        title="{{ $readonly ? __('common.ui.selected_file_read_only') : __('common.ui.upload_selected_file_preview_hint') }}"
                        class="min-w-0 flex-1 rounded border border-line bg-surface px-3 py-2 text-sm text-fg placeholder:text-faint focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 read-only:bg-surface-2"
                        data-upload-input
                        data-upload-display
                    >
                @else
                    {{-- id 模式：文本框显示路径（真正提交的是下方附件 id 隐藏字段）；⚠️ 查不到附件库（web 端）→ 只能只读回显。 --}}
                    <input
                        type="text"
                        value="{{ $displayValue }}"
                        placeholder="{{ $placeholder }}"
                        @readonly(! $idPathEditable)
                        title="{{
$idPathEditable
                               ? __('common.ui.upload_selected_file_editable_path')
                               : __('common.ui.upload_selected_file_value_hint')
}}"
                        class="min-w-0 flex-1 rounded border border-line bg-surface px-3 py-2 text-sm text-fg placeholder:text-faint focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 read-only:bg-surface-2"
                        @if ($idPathEditable) data-upload-input @endif
                        data-upload-display
                    >
                @endif
            @endunless
        @endif

        <button
            type="button"
            data-upload-pick
            class="inline-flex items-center gap-1.5 rounded border px-3 text-sm font-medium focus:outline-none focus:ring-2 focus:ring-primary/20 {{ $compact ? 'h-9' : 'py-2' }} {{ $pickPrimary ? 'border-primary bg-primary text-white hover:bg-primary/90' : 'border-line bg-surface text-fg hover:bg-surface-2' }}"
        >
            <svg class="size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v12" />
            </svg>
            {{ $pickLabel }}
        </button>

        @if ($picker)
            <button
                type="button"
                data-upload-picker
                class="inline-flex items-center gap-1.5 rounded border border-line bg-surface px-3 py-2 text-sm font-medium text-fg hover:bg-surface-2 focus:outline-none focus:ring-2 focus:ring-primary/20"
            >
                <svg class="size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12.75V12A2.25 2.25 0 0 1 4.5 9.75h15A2.25 2.25 0 0 1 21.75 12v.75m-8.69-6.44-2.12-2.12a1.5 1.5 0 0 0-1.061-.44H4.5A2.25 2.25 0 0 0 2.25 6v12a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9a2.25 2.25 0 0 0-2.25-2.25h-5.379a1.5 1.5 0 0 1-1.06-.44Z" />
                </svg>
                {{ __('common.administrator.select') }}
            </button>
        @endif

        {{-- 真正的 file input（隐藏；按钮 / 拖拽 / 粘贴都走它） --}}
        <input
            type="file"
            class="hidden"
            data-upload-file
            @if ($multiple) multiple @endif
            @if ($accept) accept="{{ $accept }}" @endif
        >
    </div>

    {{-- id 模式：真正提交的字段 = 附件 id 列表 --}}
    @if ($valueType === 'id')
        <input type="hidden" name="{{ $name }}" value="{{ implode(',', $values) }}" data-upload-value>
    @endif

    {{-- 预览区（JS 渲染；服务端已把首屏数据塞进 opts.items / opts.values）；⚠️ preview=false → 整块不渲染（JS 侧 listEl 为 null → render() 直接跳过） --}}
    @if ($preview)
        <div data-upload-list class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4"></div>
    @endif

    {{-- 错误提示 --}}
    <p data-upload-error class="mt-2 hidden text-sm text-rose-600"></p>

    @if ($local || $private || $internal)
        {{-- 落盘位置提示 —— 让开发者一眼看到「传到哪、能不能公网直取」 --}}
        <p class="mt-2 text-xs text-muted">
            @if ($internal)
                {{ __('common.ui.storage_location') }}
                <strong>{{ __('common.ui.internal_directory') }}</strong>
                {{ __('common.ui.only_program_read_neither_public_network') }}
            @elseif ($private)
                {{ __('common.ui.storage_location') }}
                <strong>{{ __('common.ui.private_directory') }}</strong>
                {{ __('common.ui.accessible_directly_over_public_network') }}
            @else
                {{ __('common.ui.storage_location') }}
                <strong>{{ __('common.ui.public_directory') }}</strong>
                {{ __('common.ui.directly_accessible_over_public_network') }}
            @endif
            @if ($local)
                <span>{{ __('common.ui.storage_force_local_note') }}</span>
            @endif
        </p>
    @endif

    @if ($help)
        <p class="mt-2 text-xs text-muted">{{ $help }}</p>
    @endif

    @if ($picker)
        {{-- 附件管理选择器（浮层）—— ⚠️ 整页只输出一份（@pushOnce 到 body_end 栈，布局要有 @stack('body_end')）；浮层初始 hidden → 必须挂 data-form-keep-enabled，否则 form.js 的 excludeHiddenInputs() 会把里面的搜索框 disabled（点不进去、搜不了） --}}
        @pushOnce('body_end', 'la-upload-picker-modal')
        <div data-upload-picker-modal data-form-keep-enabled class="fixed inset-0 z-[80] hidden items-center justify-center p-4">
            <div data-picker-cancel class="fixed inset-0 bg-slate-900/50"></div>

            <div class="relative z-10 flex max-h-[90vh] w-full max-w-5xl flex-col rounded-md bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line px-5 py-3">
                    <h3 class="text-base font-semibold text-fg">{{ __('common.common.media_library') }}</h3>
                    <button
                        type="button"
                        data-picker-cancel
                        class="rounded p-1 text-faint hover:bg-surface-2 hover:text-fg"
                    >
                        <svg class="size-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div class="flex flex-col gap-2 border-b border-line px-5 py-3 sm:flex-row sm:items-center">
                    <input
                        type="text"
                        placeholder="{{ __('common.ui.search_file_name') }}"
                        class="w-full rounded border border-line bg-surface text-fg placeholder:text-faint px-3 py-1.5 text-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                        data-picker-q
                    >
                </div>

                <div class="flex-1 overflow-y-auto px-5 py-4">
                    <p data-picker-loading class="hidden py-12 text-center text-sm text-muted">{{ __('common.ui.loading') }}</p>
                    <p data-picker-empty class="hidden py-12 text-center text-sm text-muted">{{ __('common.ui.no_matching_files') }}</p>
                    <div
                        data-picker-grid
                        class="grid grid-cols-3 gap-2 sm:grid-cols-5 md:grid-cols-6 lg:grid-cols-8"
                    ></div>
                </div>

                <div
                    class="flex flex-col gap-2 border-t border-line px-5 py-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="flex items-center gap-2 text-xs text-muted">
                        <span data-picker-total>{{ __('common.ui.0_files_total') }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            data-picker-prev
                            class="rounded border border-line bg-surface px-2 py-1 text-xs text-fg disabled:opacity-40"
                        >
                            {{ __('common.ui.previous_page') }}
                        </button>
                        <span class="text-xs text-muted"><span data-picker-page>1 / 1</span></span>
                        <button
                            type="button"
                            data-picker-next
                            class="rounded border border-line bg-surface px-2 py-1 text-xs text-fg disabled:opacity-40"
                        >
                            {{ __('common.ui.next_page') }}
                        </button>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            data-picker-cancel
                            class="rounded border border-line bg-surface px-3 py-1.5 text-sm text-fg hover:bg-surface-2"
                        >
                            {{ __('common.marketplace.cancel') }}
                        </button>
                        <button
                            type="button"
                            data-picker-ok
                            class="rounded bg-primary px-3 py-1.5 text-sm font-medium text-white hover:bg-primary/90 disabled:opacity-50"
                        >
                            {{ __('common.ui.confirm') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
        @endpushOnce
    @endif
</div>
