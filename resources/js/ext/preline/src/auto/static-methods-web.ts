import { afterTransition, getClassProperty } from '../utils';

import HSCollapse from '../plugins/collapse/core';
import HSDropdown from '../plugins/dropdown/core';
import HSOverlay from '../plugins/overlay/core';
import HSSelect from '../plugins/select/core';

import { TCollectionItem } from './types';

/**
 * web 端专用的 static-methods —— 只注册 web 真正用得到的 preline 组件。
 *
 * 【为什么单独一份】
 * 全量 `static-methods.ts` 注册了 **28** 个组件，产物 441 KB。
 * 但 web 端实际只用到其中几个：
 *
 * | 组件 | web 端用量 | 出处 |
 * |---|---|---|
 * | overlay | 21 个文件 | `hs-overlay` / `hs-modal` / `data-hs-overlay` |
 * | dropdown | 9 个文件 | `hs-dropdown` |
 * | collapse | 4 个文件 | `data-hs-collapse`（需求墙 / 下载页 / cms 归档页） |
 * | select | 共享组件 `<x-select>` | `resources/views/components/select.blade.php` |
 *
 * 剩下的 datepicker(173KB) / carousel / tabs / tooltip / tree-view / combobox /
 * stepper / range-slider / layout-splitter / datatable / file-upload … 全是后台专用，
 * web 端一行都没用 —— 实测 web.css 的 `@source` 里也扫不到它们的类名。
 *
 * 【为什么保留 select、砍掉 datepicker】
 * `<x-select>` 是**框架与 web 端共享**的 blade 组件（`resources/views/components/`），
 * 今天 web 页没用到，但将来可能用 —— 砍掉等于给未来埋一个「组件在 web 端静默失效」的坑。
 * 它在 web 端**能工作**（floating-ui 由 `resources/js/lib/select.js` 按需懒加载）。
 *
 * datepicker 相反：它在 web 端**本来就是死的**（web 不加载 vanilla-calendar-pro），
 * 砍掉是零行为变化，却省下 109 KB。详细论证见 `web.ts` 的注释。
 *
 * 【与全量包的行为一致性】
 * - `getClassProperty` / `afterTransition` 工具函数一样从 `../utils` 取。
 * - `autoInit()` / `cleanCollection()` 的语义完全一致（同样的遍历逻辑）。
 * - `window.HSStaticMethods` 由 `web.ts` 挂载，admin 端仍用全量包 —— 两端互不影响。
 */

export const COLLECTIONS: TCollectionItem[] = [
	{ key: 'collapse', fn: HSCollapse, collection: '$hsCollapseCollection' },
	{ key: 'dropdown', fn: HSDropdown, collection: '$hsDropdownCollection' },
	{ key: 'overlay', fn: HSOverlay, collection: '$hsOverlayCollection' },
	{ key: 'select', fn: HSSelect, collection: '$hsSelectCollection' },
];

export const HSStaticMethods = {
	getClassProperty,
	afterTransition,
	autoInit(collection: string | string[] = 'all') {
		if (collection === 'all') {
			COLLECTIONS.forEach(({ fn }) => {
				fn?.autoInit?.();
			});

			return;
		}

		const target = Array.isArray(collection) ? collection : [collection];

		COLLECTIONS.forEach(({ key, fn }) => {
			if (target.includes(key)) fn?.autoInit?.();
		});
	},
	cleanCollection(name: string | string[] = 'all') {
		if (typeof window === 'undefined') return;

		if (name === 'all') {
			COLLECTIONS.forEach(({ collection }) => {
				if ((window as any)[collection] instanceof Array) {
					(window as any)[collection] = [];
				}
			});

			return;
		}

		const target = Array.isArray(name) ? name : [name];

		COLLECTIONS.forEach(({ key, collection }) => {
			if (
				target.includes(key) &&
				(window as any)[collection] instanceof Array
			) {
				(window as any)[collection] = [];
			}
		});
	},
};

export default HSStaticMethods;
