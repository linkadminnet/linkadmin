{{-- 一个分组的字段（面板 = 那个分组的 form，由 config-form-body 渲染）；入参：$groupKey / $groupItems / $groupTip / $values / $errors。 --}}

@php
    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag;
@endphp

{{-- ⚠️ 单分组不露分组标题 —— 只有一个分组时页签条不渲染，再补标题就成了孤零零一行。 --}}
@if (! empty($groupTip))
    <p class="text-xs text-faint">{{ $groupTip }}</p>
@endif

@foreach ($groupItems as $item)
    @php
        $name  = (string) $item['name'];
        $type  = (string) ($item['type'] ?? 'string');
        $label = (string) ($item['label'] ?? $name);
        $value = $values[$name] ?? '';
        $hint  = (string) ($item['hint'] ?? '');
        $fieldName = "values[{$name}]";

        // 字段一律**左右结构**（label 在左、控件在右）—— 用系统设置页同一套 la-form-item 行栅格（110px label | 1fr 控件）。
        // ⚠️ 开关（switch / bool / boolean）也走同一套栅格；'boolean' 也要认 —— 不认则掉进字符串分支渲染成 input。
        $inputId  = 'cfg-' . preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $isSwitch = in_array($type, ['switch', 'bool', 'boolean'], true);

        // 规则 → 前端约束（翻译点与其它表单同一个：App\Common\Helpers\ParsleyAttrs，min/max 的语义随类型变，别自己抄一份）。
        $ruleStr    = trim((string) ($item['rule'] ?? ''));
        $rulePieces = $ruleStr !== '' ? \App\Common\Helpers\RegexPattern::splitRules($ruleStr) : [];
        $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules($rulePieces);

        // 数组字段（多选 / json）→ textarea 里编辑 JSON 文本
        $isArray = is_array($value) || is_object($value);
        $strValue = $isArray
            ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            : (string) $value;

        // 条件显示：初始状态按当前值服务端算好（避免首屏闪烁），之后的切换由 shared/form/visible.js 接管（隐藏 → 控件 disabled → 不校验、不提交）。
        $visibleExpr = (string) ($item['visible'] ?? '');
        $isVisible   = $visibleExpr === ''
            || \App\Admin\Support\VisibleExpression::evaluate($visibleExpr, $values);
    @endphp

    <div class="la-config-field{{ $isVisible ? '' : ' hidden' }}"
        @if ($visibleExpr !== '') data-visible="{{ $visibleExpr }}" @endif>
    @if ($isSwitch)
        {{-- 开关：只渲染控件本体，标题 / 说明由下面的行栅格给（与其它字段完全一致）。 --}}
        <div class="la-form-item">
            <label class="la-form-label" for="{{ $inputId }}">
                {{-- 红星在 label 文字前（与横排表单同一口径）--}}
                @if (! empty($item['required']))
                    <span class="la-req">*</span>
                @endif
                {{ $label }}
            </label>

            <div>
                <div class="flex items-center gap-2">
                    <div>
                        @includeFirst([
                            'admin::addon._partials.inputs.' . $type,
                            // ⚠️ 没有同名 partial 的开关类型（如 'boolean'）→ 统一按开关渲染
                            //    （别回落到 string → 开关会变成 input）
                            'admin::addon._partials.inputs.switch',
                        ], [
                            'item'         => $item,
                            'name'         => $fieldName,
                            'value'        => $value,
                            'inputId'      => $inputId,
                            'parsleyAttrs' => $parsleyAttrs,
                            'rulePieces'   => $rulePieces,
                        ])
                    </div>

                    {{-- 字段级按钮（config.php 的字段声明 `'buttons' => [...]`）—— 控件右侧，可多个。 --}}
                    @if (! empty($item['buttons']))
                        @include('admin::addon._partials.config-field-buttons', [
                            'item'      => $item,
                            'fieldName' => $fieldName,
                        ])
                    @endif
                </div>

                @if ($hint)
                    <p class="mt-1 text-[11px] text-faint">{{ $hint }}</p>
                @endif
            </div>
        </div>
    @else
        <div class="la-form-item">
            <label class="la-form-label" for="{{ $inputId }}">
                @if (! empty($item['required']))
                    <span class="la-req">*</span>
                @endif
                {{ $label }}
            </label>

            <div>
                <div class="flex items-start gap-2">
                    <div class="min-w-0 flex-1">
                        @if ($isArray && ! in_array($type, ['selects', 'checkbox'], true))
                            <textarea
                                name="{{ $fieldName }}"
                                rows="3"
                                class="la-input font-mono"
                                @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
                                data-config-input="{{ $name }}">{{ old('values.'.$name, $strValue) }}</textarea>
                        @else
                            @includeFirst([
                                'admin::addon._partials.inputs.' . $type,
                                'admin::addon._partials.inputs.string',
                            ], [
                                'item'         => $item,
                                'name'         => $fieldName,
                                'value'        => $value,
                                'inputId'      => $inputId,
                                'parsleyAttrs' => $parsleyAttrs,
                                'rulePieces'   => $rulePieces,
                            ])
                        @endif

                        @if ($hint)
                            <p class="mt-1 text-[11px] text-faint">{{ $hint }}</p>
                        @endif
                    </div>

                    @if (! empty($item['buttons']))
                        @include('admin::addon._partials.config-field-buttons', [
                            'item'      => $item,
                            'fieldName' => $fieldName,
                        ])
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- 字段级错误槽位：data-form 协议下由 shared/form/data-form.js 回填 --}}
    <p
        class="la-error"
        data-error-for="values.{{ $name }}"
        @if ($errors->has('values.' . $name)) data-show @endif
    >
        @error('values.' . $name) {{ $message }}@enderror
    </p>
    </div>
@endforeach

{{-- ⚠️ 条件显示的切换逻辑由 shared/form/visible.js 接管（data-visible）—— 隐藏 → 控件 disabled → 不校验、不提交（服务端保留现值）；本页只负责首屏状态。 --}}
