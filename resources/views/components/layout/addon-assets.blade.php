{{-- addon-assets —— 注入 addon.json 的 assets 段（css_files / js_libs / js_files）。
⚠️ 编辑器插件不走这里 —— 它们的资源由 resources/js/shared/widgets/editor.js 按需加载（页面出现 .editor 元素才拉）。 --}}
@php
    $addonAssetsHtml = \App\Common\Services\Addon\AddonAssets::renderAll();
    $addonAssetsKey = 'addon-assets-'.md5($addonAssetsHtml);
@endphp
@once($addonAssetsKey)
    {!! $addonAssetsHtml !!}
@endonce
