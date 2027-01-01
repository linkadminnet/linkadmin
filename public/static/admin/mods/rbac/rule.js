/*!
 * mods/rbac/rule.js — 权限规则（后台端 · sys_admin_rule）的 admin 端 JS。⚠️ 与「用户规则」（mods/user/rule.js）是两个独立模块：本页只管后台端规则，端点前缀固定 /admin/rule。
 * ⚠️ 树形列表（Tabulator dataTree，数据源 /admin/rule/tree 一次性拉全量）：旧的扁平远程分页写法已不适用 —— 分页切碎子树、逐行 filter 会让整枝消失；列定义与父节点树交互在 rule-lib.js。
 */

import { ruleColumns, ruleTable, setupRuleForm } from "./rule-lib.js";

/* 页面级配置（服务端注入 → window.__config）。⚠️ Guard 筛选下拉的选项不写死在这里 —— Guard 集合是后端的业务事实，写死一份 → 后端加一个 guard，前端下拉不会有 → 用户根本筛不到。⚠️ 静态 mod 读不到 ESM 的 config 模块 → 直接读 window.__config。 */
const PAGE_CFG = window.__config?.rbacRule ?? {};

/** 本模块的端点前缀 —— 写死（后台端规则表；前台端在 user/rule.js）。 */
const BASE = "/admin/rule";

if (!PAGE_CFG.searchList) {
    console.warn(
        "[rbac/rule] 页面配置缺失：window.__config.rbacRule —— Guard 筛选下拉会没有选项" +
            "（服务端 RuleController::pageConfig() 没注入？）"
    );
}

export default {
    index() {
        window.Admin.crudTable.api.init(
            ruleTable({
                base: BASE,
                table: "#la-rule-table",
                // 树形缩进 24px —— ⚠️ 与 admin.css 里 #la-rule-table 的 --la-tree-indent 保持一致
                indent: 24,
                columns: ruleColumns({
                    menus: true,
                }),
                // ★ Guard 筛选**不挂列**（列表里没有 guard 列）—— 独立的检索维度。
                guardSearchList: PAGE_CFG.searchList ?? {},
                // ★ 导出按钮：表配置驱动（视图里不再手写按钮）
                export: { filePrefix: "rules" },
            })
        );
    },

    create() {
        setupRuleForm();
    },
    update() {
        setupRuleForm();
    },
    destroy() {
        /* 列表的删除走 crud-table 自带流程 */
    },
};
