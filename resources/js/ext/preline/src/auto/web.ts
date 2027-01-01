import '../plugins/collapse/auto';
import '../plugins/dropdown/auto';
import '../plugins/overlay/auto';
import '../plugins/select/auto';

import HSStaticMethods, { COLLECTIONS } from './static-methods-web';

/**
 * web 端专用的 preline UMD 入口（`dist/web.js`）。
 *
 * 【为什么单独一个入口】
 * 全量 `dist/index.js` 打包了 preline 的 **28** 个组件（441 KB），
 * 其中绝大多数 web 端一行都不用 —— 后台的 carousel / tabs / tooltip / tree-view /
 * combobox / stepper / range-slider / layout-splitter / datatable / file-upload /
 * datepicker … 全是后台专用（web.css 的 `@source` 里扫不到它们的类名）。
 *
 * 这个入口只注册 web 真正用得到的 4 个组件，产物 441 KB → 139 KB（**−68%**）。
 * **admin 端继续用全量 `dist/index.js`**，两端互不影响。
 *
 * 【组件清单（实测 web 端用量）】
 * | 组件 | web 端用量 | 出处 |
 * |---|---|---|
 * | overlay | 21 个文件 | `hs-overlay` / `hs-modal` / `data-hs-overlay` |
 * | dropdown | 9 个文件 | `hs-dropdown` |
 * | collapse | 4 个文件 | `data-hs-collapse`（需求墙 / 下载页 / cms 归档页）|
 * | select | 共享组件 `<x-select>` | `resources/views/components/select.blade.php` |
 *
 * 【为什么保留 select】
 * `<x-select>` 是**框架与 web 端共享**的 blade 组件，今天 web 页没用到，
 * 但将来可能用 —— 砍掉等于给未来埋一个「组件在 web 端静默失效」的坑。
 * select 在 web 端**是能工作的**（floating-ui 由 `resources/js/lib/select.js` 按需懒加载）。
 *
 * 【为什么砍掉 datepicker】
 * 它在 web 端**本来就是死的**，所以砍掉是**零行为变化**：
 *   - 全量包里 `fn: isDatepickerAvailable() ? HSDatepicker : null`
 *     —— 这个判定在 **UMD 脚本加载那一刻**求值；
 *   - web 端不加载 vanilla-calendar-pro（`web/app.js` 刻意不 import vendor-globals），
 *     那一刻 `window.VanillaCalendarPro` 必然是 undefined → `fn: null`
 *     → `autoInit(['datepicker'])` 走空实现；
 *   - 砍掉后 `autoInit(['datepicker'])` 在 COLLECTIONS 里找不到该 key → 同样空转。
 *   ⇒ 两种情况下 web 的 datepicker **都不会初始化**，行为完全一致。
 *   而它的体积是 **109 KB**（占瘦包的 78%）。
 *   哪天要给 web 端补上 datepicker 支持（同时加载 vanilla-calendar-pro），
 *   把 `../plugins/datepicker/auto` 加回本入口即可。
 *
 * 【与全量入口的差异】
 * 只少了未使用组件的注册；`window.HSStaticMethods` 的 API 完全一致
 * （`autoInit` / `cleanCollection` / `getClassProperty` / `afterTransition`）。
 */

if (typeof window !== 'undefined') {
	(window as any).HSStaticMethods = HSStaticMethods;
}

export { COLLECTIONS, HSStaticMethods };
export default HSStaticMethods;
