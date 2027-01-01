{{-- select — 单选下拉（preline HSSelect 统一风格） --}}
@php
    // ★ **候选项三种来源**：
    //   static —— 就用字段自己的 `content`（默认，老写法不变）
    //   变量   —— `addon_config_var('x')` ⇒ 插件监听 AddonConfigVarsResolving 现算
    //              （框架在渲染配置页时解引用，见 AddonConfigPage::resolveVars）
    //   url    —— **走 select 组件自带的「远程搜索」**（preline HSSelect 的 apiUrl 一套）
    $source = (array) ($item['source'] ?? []);
    $isUrl  = ($source['type'] ?? 'static') === 'url';

    $content = $isUrl ? [] : (array) ($item['content'] ?? []);
    $current = is_array($value) ? ($value[0] ?? '') : (string) $value;

    // ⚠️ **远程来源：候选项是「搜出来的」** —— 首屏没有真 option。
    //    但**已保存的值必须留住**：渲染一条同名 option（label 先用值本身；
    //    搜到同一条远端数据时 preline 会把它升级成真 label）。
    //    少这一步 → 页面看不到当前值，且提交时该 select 只带空值
    //    → **保存一次就把已存的值抹成空**（零报错）。
    if ($isUrl && $current !== '') {
        $content = [$current => $current];
    }

    // 远程来源的选项 —— 直接映射到 select 组件的 extend（→ data-hs-select JSON）。
    // ⚠️ **不自己写 fetch** —— 下拉的「单选 / 多选 / 搜索 / 分页」都是 preline HSSelect 自己的，
    //    我们只把接口地址与字段名告诉它（apiUrl / apiDataPart / apiFieldsMap …）。
    $extend = empty($item['required']) ? ['placeholder' => __('admin.addon.select')] : [];

    if ($isUrl) {
        $extend += [
            'apiUrl' => (string) ($source['url'] ?? ''),
            'apiDataPart' => (string) ($source['dataPart'] ?? 'data'),
            'apiFieldsMap' => [
                'val' => (string) ($source['fields']['val'] ?? 'id'),
                'title' => (string) ($source['fields']['title'] ?? 'name'),
            ],
            'apiSearchQueryKey' => (string) ($source['searchParam'] ?? 'q'),
            'apiQuery' => (string) ($source['query'] ?? ''),
            'hasSearch' => (bool) ($source['hasSearch'] ?? true),
            'minSearchLength' => (int) ($source['minSearchLength'] ?? 0),
        ];
    }
@endphp
<x-form.select
    :name="$name"
    :value="$current"
    :options="$content"
    :required="! empty($item['required'])"
    :rules="$rulePieces ?? []"
    :extend="$extend"
    data-config-input="{{ $item['name'] ?? '' }}"
/>
