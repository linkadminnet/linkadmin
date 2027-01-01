/*!
 * admin/vendor-globals.js —— preline 5 必需全局变量（仅 admin 端）
 * ⚠️ 必须在 admin/app.js 里第一个 import：preline 插件在模块顶层就检查 window 全局
 */

import _ from "lodash";
import * as VanillaCalendarPro from "vanilla-calendar-pro";

window._ = _;
window.VanillaCalendarPro = VanillaCalendarPro;
