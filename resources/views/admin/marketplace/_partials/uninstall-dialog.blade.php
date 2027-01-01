{{-- 卸载确认弹窗 —— 「卸载插件」的危险操作确认；⚠️ 行为代码在独立文件里（static/admin/mods/marketplace/uninstall-dialog.js）。 --}}

@php

    // 页面文案（服务端翻译）→ 前端 JS 用。
    // 本 partial 在子视图里被 include（Laravel 先渲子视图）→ 这里填的值一定赶得上 layout head 里页面级配置组件的那一次输出。

    \App\Common\Support\PageConfig::instance()->setStrings('uninstall', [
        'clearConfig'       => __('admin.marketplace.also_clear_plugin_configuration_count'),
        'configDesc'        => __('admin.marketplace.configuration_stored_sys_addon_config'),
        'andMore'           => __('admin.marketplace.count_more'),
        'deleteTables'      => __('admin.marketplace.also_delete_database_tables_count_tables'),
        'tablesIrreversible' => __('admin.marketplace.data_recovered_check_sure'),
        'confirmUninstall'  => __('admin.marketplace.confirm_uninstall_name'),
        'defaultDesc'       => __('admin.marketplace.deleted_plugin_code_menu_items_addons'),
        'cancel'            => __('common.marketplace.cancel'),
        'confirm'           => __('admin.marketplace.addon_confirm_uninstall'),
        'deleting'          => __('admin.marketplace.deleting_plugin_code_menu_items_addons'),
        'uninstalling'      => __('admin.marketplace.uninstalling_name'),
        'retry'             => __('admin.marketplace.retry_uninstall'),
        'failed'            => __('admin.marketplace.uninstall_failed'),
        'confirmNative'     => __('admin.marketplace.confirm_uninstalling_plugin_name'),
        'title'             => __('admin.marketplace.uninstall_plugin'),
    ]);
@endphp

{{-- 行为代码在独立文件里（type=module → defer 到解析完再跑）；?v= 带资产版本号，改了文件版本号就变。 --}}
<script type="module" src="{{ asset('static/admin/mods/marketplace/uninstall-dialog.js') }}?v=@assetVersion"></script>
