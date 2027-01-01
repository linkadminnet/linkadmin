/*!
 * admin/shell-entry.js —— 后台壳页（admin::shell）专用 Vite 入口
 * ⚠️ app.js ↔ shell.js 互相 import → 同模块双实例 → 监听器双绑（框架须单向依赖）
 */

import "./app.js";
import { bootShell } from "./shell/shell.js";
import { __ } from "../shared/core/i18n.js";

bootShell().catch((e) => {
    console.error("[Admin.shell] bootShell failed", e);
    const loading = document.getElementById("la-loading");
    if (loading) {
        loading.innerHTML =
            '<p class="text-xs text-rose-600">' +
            window.Admin.util.escapeHtml(__("admin.ui.admin_workspace_failed_text", e && e.message ? e.message : e)) +
            "</p>";
    }
});
