<?php

/**
 * rbac.php —— 框架自研风格的规则树 + 内置角色 / 用户组。
 */
return [

    /*
    | —— Admin 规则树（后台）——
    | ⚠️ 规则名逐字照抄 —— 存量库的 `sys_admin_rule.name` 与角色引用（存 id）都靠它对上。
     */
    'admin' => [
        [
            'name' => 'admin.dashboard.menu',
            'title' => 'common.administrator.dashboard',
            'is_menu' => true,
            'menu_icon' => 'ti ti-home',
            'menu_route' => 'admin.dashboard',
            'children' => [
                ['name' => 'admin.dashboard', 'title' => 'common.setting.view', 'note' => 'common.setting.view_dashboard_multi_tab_console'],
            ],
        ],
        [
            // 「用户管理」= 前台侧一套（sys_user / sys_user_group / sys_user_rule）；后台侧那套在「权限管理」下 —— 前后台分开放，一级「用户管理」是容器，二级才是各功能入口（以后加功能往 children 里加）
            'name' => 'admin.user_management.menu',
            'title' => 'common.dashboard.user_management',
            'is_menu' => true,
            'menu_icon' => 'ti ti-users',
            'children' => [
                [
                    'name' => 'admin.user.menu',
                    'title' => 'common.dashboard.user_management',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-users',
                    'menu_route' => 'admin.user.index',
                    'children' => [
                        ['name' => 'admin.user.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_user_list_details'],
                        ['name' => 'admin.user.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_users'],
                        ['name' => 'admin.user.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_users_including_avatar'],
                        ['name' => 'admin.user.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_users'],
                        ['name' => 'admin.user.bulk-update', 'title' => 'common.setting.bulk_update', 'note' => 'common.setting.change_status_users_bulk'],
                    ],
                ],
                [
                    // 用户分组（sys_user_group）= 前台侧的授权单元：用户挂一个组，组的规则来自 sys_user_rule（web / api 端）；⚠️ 图标必须在框架固定图标集内（`ti-users-group` 不在 → 静默回落成方块）
                    'name' => 'admin.user_group.menu',
                    'title' => 'common.user.user_groups',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-hierarchy',
                    'menu_route' => 'admin.user_group.index',
                    'children' => [
                        ['name' => 'admin.user_group.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_user_group_list_permission_set_group'],
                        ['name' => 'admin.user_group.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_user_groups'],
                        ['name' => 'admin.user_group.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_user_groups_including_permissions'],
                        ['name' => 'admin.user_group.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_user_groups'],
                    ],
                ],
                [
                    // **用户规则**（`sys_user_rule`）—— 前台端（web / api）的规则，与「权限管理 → 权限规则」（`sys_admin_rule`，后台端）**分表分页**
                    'name' => 'admin.user_rule.menu',
                    'title' => 'common.rbac.user_rules',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-shield-lock',
                    'menu_route' => 'admin.user_rule.index',
                    'children' => [
                        ['name' => 'admin.user_rule.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_front_end_rules_web_api'],
                        ['name' => 'admin.user_rule.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_front_end_rules'],
                        ['name' => 'admin.user_rule.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_front_end_rules'],
                        ['name' => 'admin.user_rule.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_front_end_rules'],
                        // ⚠️ **前台规则列表也有拖动排序**（与「权限规则」同一套 `rule-lib.js` → 同一张树上换位）
                        ['name' => 'admin.user_rule.sort',   'title' => 'common.log.sort',   'note' => 'common.setting.reorder_front_end_rule_list_dragging'],
                        ['name' => 'admin.user_rule.bulk-update', 'title' => 'common.setting.bulk_update', 'note' => 'common.setting.rule_batch_status'],
                    ],
                ],
            ],
        ],
        [
            // 「权限管理」= 后台侧一套：管理员（sys_admin）/ 操作日志（sys_audit_log）/ 角色权限（sys_admin_role）/ 权限规则（sys_admin_rule）—— 与前台侧分开放；子菜单顺序：管理员 → 操作日志 → 角色权限 → 权限规则
            'name' => 'admin.management.menu',
            'title' => 'common.setting.permission_management',
            'is_menu' => true,
            'menu_icon' => 'ti ti-shield-check',
            'children' => [
                [
                    // **管理员**（`sys_admin`）—— 后台是独立的管理员体系，归到「权限管理」下（与「用户管理」里的前台用户分开放）
                    'name' => 'admin.admin.menu',
                    'title' => 'common.administrator.administrator',
                    'is_menu' => true,
                    // ⚠️ 图标必须在**框架固定图标集**内（`ti-shield-user` 不在 → 静默回落成方块）。
                    'menu_icon' => 'ti ti-user-shield',
                    'menu_route' => 'admin.admin.index',
                    'children' => [
                        ['name' => 'admin.admin.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_administrator_list_details'],
                        ['name' => 'admin.admin.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_administrators'],
                        ['name' => 'admin.admin.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_administrators_including_avatar'],
                        ['name' => 'admin.admin.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_administrators'],
                        ['name' => 'admin.admin.bulk-update', 'title' => 'common.setting.bulk_update', 'note' => 'common.setting.admin_batch_status'],
                    ],
                ],
                [
                    // **操作日志**（`sys_audit_log`）—— 从「系统管理」挪到「权限管理」下：日志是**权限与操作**的审计
                    'name' => 'admin.log.menu',
                    'title' => 'common.log.operation_logs',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-clipboard-list',
                    'menu_route' => 'admin.log.index',
                    'children' => [
                        ['name' => 'admin.log.index', 'title' => 'common.setting.view', 'note' => 'common.setting.view_operation_logs'],
                        // ⚠️ **单条删除与批量删除共用这一条** —— 同一个端点（`POST /admin/log/delete`），载荷换成 `{ids:[...]}` 即批量（框架 CrudController 的既有口径）。
                        ['name' => 'admin.log.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_operation_logs_single_bulk'],
                    ],
                ],
                [
                    'name' => 'admin.role.menu',
                    'title' => 'common.setting.role_permissions',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-puzzle',
                    'menu_route' => 'admin.role.index',
                    'children' => [
                        ['name' => 'admin.role.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_role_list_permission_set_role'],
                        ['name' => 'admin.role.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_roles'],
                        ['name' => 'admin.role.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_roles_including_permissions'],
                        ['name' => 'admin.role.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_roles'],
                    ],
                ],
                [
                    // **权限规则**（`sys_admin_rule`）—— **后台端**的规则；前台端（web / api）的规则在「用户管理 → 用户规则」下（另一张表）
                    'name' => 'admin.rule.menu',
                    'title' => 'common.administrator.permission_rules',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-key',
                    'menu_route' => 'admin.rule.index',
                    'children' => [
                        ['name' => 'admin.rule.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_all_rules_menus_permissions'],
                        ['name' => 'admin.rule.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_rules'],
                        ['name' => 'admin.rule.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_rules_including_menus_permissions'],
                        ['name' => 'admin.rule.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_rules'],
                        ['name' => 'admin.rule.sort',   'title' => 'common.log.sort',   'note' => 'common.setting.reorder_rule_list_dragging'],
                        ['name' => 'admin.rule.bulk-update', 'title' => 'common.setting.bulk_update', 'note' => 'common.setting.change_status_rules_bulk'],
                    ],
                ],
            ],
        ],
        [
            'name' => 'admin.system.menu',
            'title' => 'common.setting.system_management',
            'is_menu' => true,
            'menu_icon' => 'ti ti-layout-dashboard',
            // 子菜单顺序：系统设置 → 附件管理 → 地区管理（**操作日志已挪到「权限管理」下**）
            'children' => [
                [
                    'name' => 'admin.setting.menu',
                    'title' => 'common.common.system_settings',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-settings',
                    'menu_route' => 'admin.setting.index',
                    'children' => [
                        // `index` = 看设置页；`save` = 保存（**含发测试邮件** —— 能改配置的人自然也能发测试邮件）
                        ['name' => 'admin.setting.index', 'title' => 'common.setting.view', 'note' => 'common.setting.view_system_settings'],
                        ['name' => 'admin.setting.save',  'title' => 'common.user.save', 'note' => 'common.setting.setting_update_scope_hint'],
                    ],
                ],
                [
                    'name' => 'admin.media.menu',
                    'title' => 'common.common.media_library',
                    'is_menu' => true,
                    // ⚠️ 图标取自**框架固定图标集**（resources/css/framework-icons.json）—— 清单外的图标渲染成空白；「附件」是各种文件（不止图片）→ 用 file，不用 photo。
                    'menu_icon' => 'ti ti-file',
                    'menu_route' => 'admin.media.index',
                    'children' => [
                        // `index` = 列表 + 详情 + 缩略图（后两者附属 → 复用 index）；`download` 独立 → 角色可以「能看列表但不能下载原文件」；`destroy` 独立 → 删除是写操作
                        ['name' => 'admin.media.index',    'title' => 'common.setting.view',     'note' => 'common.setting.view_media_library_list_detail_thumbnail'],
                        ['name' => 'admin.media.download', 'title' => 'common.setting.download', 'note' => 'common.setting.download_original_attachment_file'],
                        ['name' => 'admin.media.destroy',  'title' => 'common.log.delete',   'note' => 'common.setting.delete_media'],
                    ],
                ],
                [
                    'name' => 'admin.region.menu',
                    'title' => 'common.region.region_management',
                    'is_menu' => true,
                    'menu_icon' => 'ti ti-map-pin',
                    'menu_route' => 'admin.region.index',
                    'children' => [
                        ['name' => 'admin.region.index',  'title' => 'common.setting.view',   'note' => 'common.setting.view_regions'],
                        ['name' => 'admin.region.create', 'title' => 'common.log.create', 'note' => 'common.setting.create_regions'],
                        ['name' => 'admin.region.update', 'title' => 'common.user.edit',   'note' => 'common.setting.edit_regions'],
                        ['name' => 'admin.region.delete', 'title' => 'common.log.delete', 'note' => 'common.setting.delete_regions'],
                        ['name' => 'admin.region.bulk-update', 'title' => 'common.setting.bulk_update', 'note' => 'common.setting.change_status_regions_bulk'],
                    ],
                ],
            ],
        ],
        [
            // 前缀是 `admin.marketplace.*` 而不是 `admin.addon.*` —— 插件后台的 URL 命名空间是 `/admin/addon/<插件名>/`（引擎写死），框架的插件管理若也用 addon → 与 install 插件的 `POST /admin/addon/install` 撞 URI + method + 路由名 → 静默串路由
            'name' => 'admin.marketplace.menu',
            'title' => 'common.marketplace.plugin_management',
            'is_menu' => true,
            'menu_icon' => 'ti ti-cube',
            'menu_route' => 'admin.marketplace.market.public',
            'children' => [
                ['name' => 'admin.marketplace.market.public',     'title' => 'common.setting.view',                'note' => 'common.setting.addon_browse_scope_hint'],
                ['name' => 'admin.marketplace.plugins.config',    'title' => 'common.setting.configure',           'note' => 'common.setting.change_plugin_configuration'],
                ['name' => 'admin.marketplace.plugins.enable',    'title' => 'common.setting.enable_disable',    'note' => 'common.setting.enable_disable_plugin'],
                ['name' => 'admin.marketplace.plugins.uninstall', 'title' => 'common.log.uninstall',           'note' => 'common.setting.uninstall_plugin'],
                ['name' => 'admin.marketplace.plugins.upgrade',   'title' => 'common.log.upgrade',             'note' => 'common.setting.upgrade_plugin_version'],
                ['name' => 'admin.marketplace.install',           'title' => 'common.log.install',             'note' => 'common.setting.addon_install_scope_hint'],
                // 本地安装（离线 ZIP）**一条规则管到底** —— 收包 / 查依赖 / 真装三步同属「本地安装」这一个能力
                ['name' => 'admin.marketplace.upload',           'title' => 'common.marketplace.local_install',       'note' => 'common.setting.addon_local_package_install'],
            ],
        ],
        [
            // —— 通用能力（非菜单分组容器，is_menu=0）—— 这些能力没有对应的侧栏菜单（顶栏 / 个人资料 / 组件）→ 挂到非菜单分组下，权限树里看得出归属但不出现在侧栏
            'name' => 'admin.general',
            'title' => 'common.setting.general_operations',
            'note' => 'common.setting.framework_op_no_menu_hint',
            'is_menu' => false,
            'children' => [
                // —— 个人资料 / 改密码 / 绑定账号（右上角操作按这几条显隐）—— ⚠️「自己」= 当前登录的 admin 账号（`$request->user('admin')`），不是「用户名相同就算同一个人」—— 后台 ↔ 前台只认 `sys_admin.user_id` 绑定关系
                ['name' => 'admin.profile.view',      'title' => 'common.setting.view_own_profile',      'note' => 'common.setting.view_own_profile_page_own_operation_logs'],
                ['name' => 'admin.profile.update',    'title' => 'common.setting.edit_own_profile',      'note' => 'common.setting.profile_edit_scope_hint'],
                ['name' => 'admin.password.update',   'title' => 'common.setting.update_own_password',   'note' => 'common.setting.update_own_login_password'],
                ['name' => 'admin.profile.bind-user', 'title' => 'common.setting.link_own_user_account', 'note' => 'common.setting.admin_user_bind_scope_hint'],
                // ⚠️ **没有「上传」这条规则** —— 通用上传端点**登录即用**（见 `AdminAuth::FREE_ACCESS_ROUTES`）。
                ['name' => 'admin.cache.clear', 'title' => 'common.administrator.clear_cache', 'note' => 'common.setting.clear_application_cache'],
            ],
        ],
    ],

    /*
    | —— Web 规则树（前台）—— ⚠️ web 端按插件维度命名 —— center 的 web 权限在 `web.addon.center.*`。
    | ⚠️ **框架在 web 端没有规则**（v3.66 起 `web.upload` 与 `web.rules` 容器都已删）—— 前台规则**全部由插件声明**（`web.addon.*`）→ 本分区恒为空。
     */
    'web' => [],

    /*
    | —— Api 规则树（机器客户端）—— ⚠️ api guard 与 admin / web 共用同一套规则鉴权代码（`RbacEngine::check($rule, $uid, 'api')`）。
    | ⚠️ **框架在 api 端没有规则**（v3.66 起 `api.rules` 容器已删）—— 规则全部由插件声明（`api.addon.*`）。
     */
    'api' => [],

    /*
    | 框架内置角色（后台侧）；只管后台侧（sys_admin_role），前台侧的用户组见 builtin_groups；⚠️ rules 是授权串（'*' = 本域全量 / 其余规则 ID），端信息编码在 rules 里（见 GrantSet）；内置角色不可改名 / 删 / 编辑。
    | ⚠️ 端级通配（`admin:*`）已废除 —— **只有一条内置角色**：管理员 = `*`（后台端全量）；⚠️ **不声明 `note`（备注）** —— 授权范围已由 `rules` 说清（'*' = 本域全量），备注只是换个说法再复述一遍；少一个字段就少一处可能与实际授权漂移的地方。
     */
    'builtin_roles' => [
        [
            'alias' => 'admin',
            'name' => '管理员',
            'rules' => '*',
            'parent_id' => 0,
        ],
    ],

    /*
    | 框架内置用户组（前台侧）；⚠️ 用户组没有上级（不像后台角色有 parent_id 树）—— 用户挂一个组；rules 里的规则 ID 指向 sys_user_rule（web / api 端）。
    | ⚠️ 端级通配（`web:*` / `api:*`）已废除 —— **只有一条内置用户组**：管理员 = `*`（前台与接口端全量）；⚠️ **不声明 `note`（备注）** —— 同 builtin_roles：授权范围由 `rules` 说清，备注不复述。
     */
    'builtin_groups' => [
        [
            'alias' => 'admin',
            'name' => '管理员',
            'rules' => '*',
        ],
    ],

];
