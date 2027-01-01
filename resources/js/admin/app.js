/*!
 * admin/app.js —— admin 端 @vite 入口（挂 vendor-globals + Admin + 注入 preline）
 * ⚠️ vendor-globals 必须第一个 import：preline 插件在模块顶层读 window._ / window.VanillaCalendarPro，缺失即永久禁用。
 */

import "./vendor-globals.js";
import { config } from "../shared/core/config.js";
import { MSG } from "../shared/core/protocol.js";
import { loadLang } from "../shared/core/i18n.js";
import { injectPreline } from "../shared/core/preline.js";
import Admin from "./core.js";
import prelineUrl from "../ext/preline/dist/index.js?url";
// 以下 lib 均「import 即自 scan DOM」并懒加载各自 vendor
import "../shared/widgets/upload.js";
import "../shared/widgets/icon-picker.js";
import "../shared/widgets/select.js";
import "../shared/overlay/tip.js";
import "../shared/widgets/datepicker.js";
import "./crud/tabulator.js";
import "../shared/widgets/fieldlist.js";
import "../shared/form/data-form.js";
import "../shared/form/visible.js";
// ⚠️ admin 端两种表单协议都有：① CRUD 表单（x-form）→ shared/form/form.js（由 admin/core.js 引入，模块底部自启 autoBind）；
//    ② 设置页 / 插件配置页（data-form）→ shared/form/data-form.js（上面已 import）。两边互斥：form.js 见到 data-form 会放行。
import "../shared/widgets/editor.js";

// ── preline UMD 动态注入：vendor-globals 已在 module 顶部 evaluate ──
// ⚠️ 立即启动（不等语言包）—— preline 与语言包并行加载。
injectPreline(prelineUrl, "[linkadmin]");

if (typeof window !== "undefined") {
    // ★ 语言包走 ajax，必须在 boot 之前拿到字典 —— 否则 mod 的首屏文案会是英文原文。
    //   ⚠️ 顶层 await 会顺延后续 module script → 时序安全；loadLang 内有 5s 超时 + 失败静默。
    await loadLang();

    // ⚠️ @adminModule 指令把配置写进 window.__config.adminModule；没有它的页面不会按 URL 自动推导 mod → 表格页必须显式写 @adminModule。
    if (config.adminModule && config.adminModule.name) {
        Admin.boot(config.adminModule);
    }
    window.__adminBootLoaded = true;
}
export default Admin;

// ⚠️ 壳换肤 → 子页只有一条通路：shell.js 的 themeApi onChange → Admin.tabs.broadcast(MSG.THEME)
//    → 每个存活 iframe 的 contentWindow.postMessage → 下面这个监听在子页里应用。
window.addEventListener("message", function (e) {
    if (!e.data || e.data.ns !== "pat" || e.data.type !== MSG.THEME) return;
    if (e.origin && e.origin !== window.location.origin && e.origin !== "null") return;
    var payload = e.data.payload || {};
    var dark = !!payload.dark;
    var color = payload.color || null;
    var root = document.documentElement;
    if (color) root.dataset.theme = color;
    root.classList.toggle("dark", dark);
});
