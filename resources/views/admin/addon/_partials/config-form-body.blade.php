{{-- 配置表单 body —— 一个分组一个 form：提交只带本组字段、服务端也只校验本组 → 未激活分组的必填项不会把提交挡死。
     按钮行挂 data-form-actions，通用弹窗（shared/overlay/modal.js mountFormFooter）会把它搬到弹窗 footer。 --}}

@php
    // ⚠️ `$errors` 由中间件 share 进来 —— 不走中间件直接渲染视图时它不存在 → `$errors->has()` 炸。
    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $groupKeys = array_keys($grouped);
    // 激活分组由上游算好后传进来 —— 页签条与面板必须同一个口径
    $activeGroup = isset($activeGroup) ? $activeGroup : old('_group', $groupKeys[0] ?? null);
    if (! in_array($activeGroup, $groupKeys, true)) {
        $activeGroup = $groupKeys[0] ?? null;   
    }
@endphp

@foreach ($groupKeys as $gKey)
    @php
        // 面板 DOM id 由分组 key 派生 —— 与 config-tabs 的 data-hs-tab 必须一致
        $tabId = 'cfg-tab-' . substr(md5((string) $gKey), 0, 12);
        // 提交地址带 ?groups=<组> → 服务端只管这一组
        // ⚠️ 必须用 fullUrlWithQuery：路由上固定了 groups 时要替换掉，否则一个 form 的提交会去校验路由上所有的组（未激活的组照样 422）。
        $groupAction = request()->fullUrlWithQuery(['groups' => (string) $gKey]);
    @endphp

    <form
        id="{{ $tabId }}"
        data-form
        {{-- ⚠️ novalidate = 关掉浏览器原生约束（否则原生气泡抢在请求之前拦下提交，服务端的中文字段级红字永远走不到）—— 客户端校验改由 Parsley 承担。 --}}
        novalidate
        data-validate="parsley"
        data-form-url="{{ $groupAction }}"
        data-form-method="POST"
        data-success-close="{{ ($successClose ?? false) ? 'true' : 'false' }}"
        data-success-refresh="true"
        data-success-notify="{{ __('admin.addon.configuration_saved') }}"
        data-addon-config-form
        data-addon-name="{{ $name }}"
        class="space-y-4 {{ $activeGroup === $gKey ? '' : 'hidden' }}"
        role="tabpanel"
        aria-labelledby="{{ $tabId }}-tab"
    >
        @csrf
        {{-- 记住是哪个分组（原生 POST 失败回跳时靠 old('_group') 还原激活页签） --}}
        <input type="hidden" name="_group" value="{{ $gKey }}">

        @include('admin::addon._partials.config-schema-form', [
            'groupKey'   => $gKey,
            'groupItems' => $grouped[$gKey] ?? [],
            'groupTip'   => '',
            'values'     => $values,
            'errors'     => $errors,
        ])

        {{-- ⚠️ 按钮行用 .la-form-actions —— 按钮组落在控件列，与输入框左边缘对齐；别改回 flex+justify-start（会让按钮顶到最左，错开一整个 label 列）。 --}}
        <div data-form-actions class="la-form-actions border-t border-line pt-4">
            <span aria-hidden="true"></span>
            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="la-btn-primary px-4">
                    <span data-submit-label>{{ __('common.user.save') }}</span>
                </button>
                <button type="reset" class="la-btn-default px-4">{{ __('common.user.reset') }}</button>
            </div>
        </div>
    </form>
@endforeach
