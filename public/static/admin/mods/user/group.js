/*!
 * mods/user/group.js — 分组权限模块的 admin 端 JS。
 * ⚠️ 分组权限是**前台侧**的授权单元（`sys_user_group`），规则来自 `sys_user_rule`（web / api 端）；**没有上级角色**（不像后台角色有 parent_id 树）→ 权限树不受「上级上限」约束；一个用户只挂**一个**组（`sys_user.group_id`）。权限勾选树复用角色那套（`setupPermTree`）—— 上级相关的部分会自动空转（页面上没有 parent_id 下拉 → permittedRules 恒为 null = 不限制）。
 */

import { setupPermTree } from "../rbac/role.js";

/* HTML 转义：与 crud-table.js 同款（formatter 内的数据需防 XSS 注入） */
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

/* 页面级配置（服务端 GroupController::pageConfig() 注入）—— 「归属」筛选下拉的选项（存标识、显示插件名） */
const PAGE_CFG = window.__config?.userGroup ?? {};
const OWNERS = PAGE_CFG.owners ?? { custom: "自定义", framework: "系统" };

export default {
    index() {
        const ctl = window.Admin.crudTable.api.init({
            table: "#la-table",

            index_url: "/admin/user_group?format=json",
            add_url: "/admin/user_group/create",
            edit_url: "/admin/user_group/update?id={id}",
            del_url: "/admin/user_group/delete",
            pageSize: 100,

            columns: [
                {
                    title: "ID",
                    field: "id",
                    width: 60,
                    minWidth: 60,
                    hozAlign: "right",
                    cssClass: "text-faint",
                    operate: false,
                },

                {
                    title: "名称",
                    field: "name",
                    minWidth: 160,
                    widthGrow: 1,
                    search: "like",
                    cssClass: "la-col-left",
                    formatter: (cell) => {
                        const raw = cell.getValue();
                        if (!raw) {
                            return '<span class="text-xs text-faint">未命名</span>';
                        }
                        return `<span class="inline-flex items-center gap-2"><span class="text-sm font-medium text-fg">${esc(raw)}</span></span>`;
                    },
                },

                {
                    title: "别名",
                    field: "alias",
                    width: 150,
                    minWidth: 120,
                    search: "like",
                    formatter: (cell) =>
                        `<span class="font-mono text-xs text-fg">${esc(cell.getValue())}</span>`,
                },

                // 备注：**只读**（改备注走编辑表单）
                // ⚠️ 不参与关键词搜索（关键词只搜名称 / 别名）
                {
                    title: "备注",
                    field: "note",
                    minWidth: 200,
                    widthGrow: 1,
                    operate: false,
                    search: false,
                    cssClass: "la-col-left",
                    formatter: (cell) => {
                        const raw = cell.getValue();
                        return raw
                            ? `<span class="text-sm text-fg">${esc(raw)}</span>`
                            : '';
                    },
                },

                // 状态：可筛选（searchList → ?status=1|0）
                {
                    title: "状态",
                    field: "status",
                    width: 90,
                    minWidth: 80,
                    hozAlign: "center",
                    operate: false,
                    search: false,
                    allLabel: "全部",
                    // ⚠️ 用数组写法 —— 对象字面量的整数键会被 JS 按数值升序排（「已禁用」跑到「启用」前面）
                    searchList: [["1", "启用"], ["0", "已禁用"]],
                    formatter: (cell) => {
                        const on = !!cell.getValue();
                        return on
                            ? '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">启用</span>'
                            : '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">已禁用</span>';
                    },
                },

                // 归属（在状态列之后）：framework = 框架内置；custom = 后台自建；其余是插件名
                // ⚠️ **存标识、展示名称**（与「角色」列表同一口径）+ **可筛选**
                {
                    title: "归属",
                    field: "owner",
                    width: 130,
                    minWidth: 100,
                    hozAlign: "center",
                    operate: false,
                    search: false,
                    allLabel: "全部",
                    searchList: OWNERS,
                    formatter: (cell) => {
                        const owner = cell.getValue() || "custom";
                        const label = OWNERS[owner] || owner;
                        const isPlugin = owner !== "framework" && owner !== "custom";
                        return isPlugin
                            ? `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30">${esc(label)}</span>`
                            : `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-surface-2 text-muted border border-line">${esc(label)}</span>`;
                    },
                },

                {
                    title: "操作",
                    // 2 个 24px 图标按钮（24×2 + 4×1 间距）+ 单元格内边距 28 + 余量 → 86px
                    width: 86,
                    minWidth: 86,
                    headerSort: false,
                    hozAlign: "right",
                    frozen: true,
                    buttons: [
                        {
                            name: "edit",
                            title: "编辑",
                            icon: "ti ti-pencil",
                            variant: "primary",
                            // ⚠️ **全权用户组不可编辑 / 不可删除**（服务端也拦得住）
                            visible: (row) => !row.is_locked,
                        },
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除该分组权限？",
                            visible: (row) => !row.is_locked,
                        },
                    ],
                },
            ],
        });

        return Promise.resolve(ctl).then((c) => c?.ready?.()).catch(() => null);
    },

    create() {
        setupPermTree();
    },
    update() {
        setupPermTree();
    },
    destroy() {
        /* noop */
    },
};
