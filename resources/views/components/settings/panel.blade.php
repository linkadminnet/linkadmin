{{-- settings-panel —— 系统设置页「整页」渲染件（标准件）；⚠️ 插件的设置页必须传自己的规则（如 addon.wechat.admin.config.save）—— 沿用框架规则的话，没有「系统设置」权限的管理员会看不到保存按钮。
⚠️ **字段类型词表 = 组件的类型名**（`text` / `textarea` / `number` / `switch` / `select` / `radio` / `checkbox` / `upload` / `date` …），其中 `text` = 单行输入框、`textarea` = 多行文本域。 --}}
@props([
    'groups'   => [],
    'title'    => null,
    'desc'     => null,
    'prefix'   => 'values',
    'idPrefix' => 'set',
    'perm'     => 'admin.setting.save',
])

@php
    // DOM id：页签按钮与面板共用一套，保证 data-hs-tab 的选择器能命中
    $domId = static fn (array $g): string => $idPrefix . '-' . preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) ($g['key'] ?? 'g'));
@endphp

<div class="la-panel">
    <div class="la-panel-heading">
        <div class="la-panel-lead">
            <p class="la-panel-title">{{ $title }}</p>
            @if ($desc)
                <p class="la-panel-desc">{{ $desc }}</p>
            @endif
        </div>

        {{-- 页签条 —— preline HSTabs 认 [role="tablist"] 容器 + [data-hs-tab] 按钮；激活态 class 是 .active（框架 admin.css 已认）。 --}}
        <nav
            class="la-nav"
            role="tablist"
            data-hs-tabs='{"eventType":"click"}'
            aria-label="{{ __('common.setting.settings_groups') }}"
        >
            @foreach ($groups as $i => $g)
                <button
                    type="button"
                    class="la-nav-item {{ $i === 0 ? 'active' : '' }}"
                    data-hs-tab="#{{ $domId($g) }}"
                    id="{{ $domId($g) }}-tab"
                    aria-controls="{{ $domId($g) }}"
                    aria-selected="{{ $i === 0 ? 'true' : 'false' }}"
                    role="tab"
                >
                    {{ $g['label'] ?? $g['key'] }}
                </button>
            @endforeach
        </nav>
    </div>

    <div class="la-panel-body">
        @foreach ($groups as $i => $g)
            {{-- ★ 一个分组 = 一个独立 form —— 提交只带本组字段，落库只写本组 --}}
            <form
                id="{{ $domId($g) }}"
                data-form
                {{-- ⚠️ **novalidate = 客户端不校验，以服务端为准** —— 不加的话，浏览器原生约束（type=email / required / max）会抢在请求之前拦下提交、
                     弹一个浏览器自己的气泡 → 服务端那条**中文的字段级红字**（[data-error-for] 槽位）永远走不到；本页的规范就是「422 → 中文红字回填」。 --}}
                novalidate
                data-form-url="{{ $g['url'] }}"
                data-form-method="{{ $g['method'] ?? 'POST' }}"
                data-success-notify="{{ $g['notify'] ?? __('common.setting.saved_successfully') }}"
                class="text-sm {{ $i === 0 ? '' : 'hidden' }}"
                role="tabpanel"
                aria-labelledby="{{ $domId($g) }}-tab"
            >
                <div class="space-y-4">
                    @if ($g['desc'] ?? null)
                        <p class="text-xs text-faint">{{ $g['desc'] }}</p>
                    @endif

                    @foreach ((array) ($g['fields'] ?? []) as $f)
                        @php
                            $fKey = (string) ($f['key'] ?? '');
                            $fType = (string) ($f['type'] ?? 'text');
                            $fPath = $prefix . '.' . $fKey;

                            // 透传给控件的 HTML5 属性 / 控件参数（空值不带过去）
                            $fExtend = array_filter([
                                'maxlength' => $f['maxlength'] ?? null,
                                'minlength' => $f['minlength'] ?? null,
                                'min'       => $f['min'] ?? null,
                                'max'       => $f['max'] ?? null,
                                'step'      => $f['step'] ?? null,
                                'rows'      => $f['rows'] ?? null,
                                'accept'    => $f['accept'] ?? null,
                            ], fn ($v) => $v !== null && $v !== '');
                        @endphp

                        @if ($fType === 'notice')
                            {{-- 纯提示块 —— 不是输入控件，只渲染说明文字 --}}
                            <div class="mb-4 rounded-md px-3 py-2 text-xs bg-surface-2 text-muted">
                                {!! $f['desc'] ?? '' !!}
                            </div>
                        @else
                            <x-form.field
                                :type="$fType"
                                :id="$domId($g) . '-' . preg_replace('/[^a-zA-Z0-9_-]+/', '-', $fKey)"
                                :label="$f['label'] ?? $fKey"
                                :name="$prefix . '[' . $fKey . ']'"
                                :value="old($fPath, $f['value'] ?? null)"
                                :options="$f['options'] ?? []"
                                :rules="$f['rules'] ?? []"
                                :required="(bool) ($f['required'] ?? false)"
                                :help="$f['desc'] ?? null"
                                :visible="$f['visible'] ?? null"
                                :extend="$fExtend"
                                :value-type="$f['value_type'] ?? null"
                                :scope="$f['scope'] ?? null"
                                :max-size="$f['max_size'] ?? null"
                                :rows="$f['rows'] ?? null"
                                :error-for="$fPath"
                                layout="horizontal"
                            />
                        @endif
                    @endforeach
                </div>

                <div class="la-form-actions mt-5 border-t border-line pt-4">
                    <span aria-hidden="true"></span>
                    <div class="flex flex-wrap items-center gap-2">
                        {{-- ★ 按钮级权限控制 —— 没有该规则的用户看不到保存按钮；⚠️ 规则不存在（还没 addon:rbac-sync）→ 照常显示（fail-open，与后端一致）。 --}}
                        <button type="submit" data-perm="{{ $perm }}" class="la-btn-primary px-5">
                            <span data-submit-label>{{ __('common.user.save') }}</span>
                        </button>
                        <button type="reset" class="la-btn-default px-5">{{ __('common.user.reset') }}</button>

                        {{-- ★ 分组级额外按钮（在本组「重置」**之后**）；modal=true → 走全局 [data-modal] 委托（iframe 弹窗），零 JS。 --}}
                        @foreach ((array) ($g['actions'] ?? []) as $act)
                            @if (!empty($act['modal']))
                                <a
                                    data-modal="true"
                                    href="{{ $act['url'] }}"
                                    data-title="{{ $act['title'] ?? $act['label'] }}"
                                    @if (!empty($act['size'])) data-modal-size="{{ $act['size'] }}" @endif
                                    @if (!empty($act['height'])) data-modal-height="{{ $act['height'] }}" @endif
                                    class="{{ $act['class'] ?? 'la-btn-default px-5' }}">{{ $act['label'] }}</a>
                            @else
                                <a
                                    href="{{ $act['url'] }}"
                                    class="{{ $act['class'] ?? 'la-btn-default px-5' }}">{{ $act['label'] }}</a>
                            @endif
                        @endforeach
                    </div>
                </div>
            </form>
        @endforeach
    </div>
</div>
