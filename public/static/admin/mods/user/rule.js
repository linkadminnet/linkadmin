/*!
 * mods/user/rule.js — 前台端（web / api）权限规则的 admin 端 JS；与后台端「权限规则」是两个独立模块，端点前缀固定 `/admin/user_rule`。
 * ⚠️ 前台端没有「菜单」概念 → 表格里不出「是否菜单 / 图标 / 权重」三列；列定义与父节点树交互在 rule-lib.js。
 */

import { ruleColumns, ruleTable, setupRuleForm } from "../rbac/rule-lib.js";

/* 页面级配置（服务端注入 → window.__config）—— ⚠️ Guard 集合是后端的业务事实，由 UserRuleController::pageConfig() 给（前台域只有 web / api 两端）。 */
const PAGE_CFG = window.__config?.rbacUserRule ?? {};

/** 本模块的端点前缀 —— **写死**（前台端规则表；后台端在 rule.js）。 */
const BASE = "/admin/user_rule";

if (!PAGE_CFG.searchList) {
    console.warn(
        "[user/rule] 页面配置缺失：window.__config.rbacUserRule —— Guard 筛选下拉会没有选项" +
            "（服务端 UserRuleController::pageConfig() 没注入？）"
    );
}

export default {
    index() {
        window.Admin.crudTable.api.init(
            ruleTable({
                base: BASE,
                table: "#la-user-rule-table",
                // 树形缩进 24px —— ⚠️ 与 admin.css 里 #la-user-rule-table 的 --la-tree-indent 保持一致
                indent: 24,
                columns: ruleColumns({
                    // ⚠️ 前台端规则不是菜单节点 → 去掉菜单相关列
                    menus: false,
                }),
                // ★ Guard 筛选**不挂列**（列表里没有 guard 列）—— 独立的检索维度。
                guardSearchList: PAGE_CFG.searchList ?? {},
                // ★ 导出按钮：表配置驱动（视图里不再手写按钮）
                export: { filePrefix: "user-rules" },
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
