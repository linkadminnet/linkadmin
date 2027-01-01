/*!
 * admin/shell/toolbar.js —— 后台列表页工具栏按钮规范化（admin 端专属）
 * ⚠️ 放 admin/ 而不是 lib/ —— 文案走 admin 端字典，放 lib/ 会报 i18n 分区错位
 */

import { __ } from "../../shared/core/i18n.js";
import { iconOnlyButton } from "../../shared/core/util.js";

/**
 * 「刷新」按钮统一成「只留图标」—— 运行时统一一次，全站（含插件页）都拿到。
 * ⚠️ 判据用 data-crud-refresh-icon（带刷新图标的按钮），不用 data-crud-action="refresh"
 */
export function normalizeRefreshButtons(root = document) {
    if (!root || typeof root.querySelectorAll !== "function") return;
    root.querySelectorAll("button[data-crud-refresh-icon]").forEach((btn) => {
        iconOnlyButton(btn, __("admin.addon.refresh"));
    });
}
