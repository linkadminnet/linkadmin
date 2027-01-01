/*!
 * web/app.js —— web 端 @vite 入口（挂 Web + 注入 preline）
 * 与 admin/app.js 的差异：不 import vendor-globals（省 lodash + vanilla-calendar-pro）；preline 用瘦包 dist/web.js（139KB，admin 端用全量包）
 */

import Web from "./core.js";
import { config } from "../shared/core/config.js";
import { loadLang } from "../shared/core/i18n.js";
import { injectPreline } from "../shared/core/preline.js";
import { bindMobileMenu, bindUserMenu } from "./nav.js";
import prelineUrl from "../ext/preline/dist/web.js?url";
// 以下 lib 均「import 即自 scan DOM」（vendor 按需懒加载：select→floating-ui · datepicker→lodash+vanilla-calendar-pro）
import "../shared/widgets/upload.js";
import "../shared/widgets/select.js";
import "../shared/overlay/tip.js";
import "../shared/widgets/datepicker.js";
import "../shared/form/form.js";
import "../shared/form/visible.js";

// 富文本编辑器插件加载器（与 admin 端共用同一份；未装 editor addon 时全程 no-op）
import "../shared/widgets/editor.js";

// ── preline UMD 动态注入（与 admin/app.js 共用 shared/core/preline.js）──
// ⚠️ **立即启动**（不等语言包）—— 两者并行加载。
injectPreline(prelineUrl, "[linkweb]");

if (typeof window !== "undefined") {
    window.Web = Web;

    // 顶栏用户菜单（hover 展开 / Esc 关闭）+ 手机汉堡菜单 —— 不依赖语言包 → 先绑，别等字典回来。
    bindUserMenu();
    bindMobileMenu();

    // ★ 语言包走 ajax（原先是服务端内联注入 window.__i18n）—— 必须在 boot 之前拿到；失败/超时静默回落成 key 本身。
    await loadLang();

    // ★ web 模块启动 —— 从 web/layouts/app.blade.php 的内联脚本搬到这里：layout 不再承载启动决策，插件自有 layout 也不必再抄一份。
    //   ⚠️ 必须在 loadLang() 之后 —— mod 的首屏文案要用字典。
    Web.boot(config.webModule);
}
export default Web;
