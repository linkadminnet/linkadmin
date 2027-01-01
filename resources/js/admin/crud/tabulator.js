/*!
 * tabulator.js — linkadmin 统一表格库（Tabulator 6.5.3 懒加载）
 * → import 时自 scan → 懒加载 Tabulator → new Tabulator();业务 mod 继续接管交互逻辑。
 */

import { createVendorLoader } from "../../shared/core/vendor-loader.js";
import { __ } from "../../shared/core/i18n.js";

const DEFAULT_ASSETS = {
    js: "/static/ext/tabulator/tabulator-6.5.3.min.js",
    css: "/static/ext/tabulator/tabulator-6.5.3.min.css",
    tw: "/static/ext/tabulator/tabulator-tailwind.css",
};

const loader = createVendorLoader("tabulator.js", {});

/** 确保 Tabulator JS + 2 个 CSS 都加载完成。 */
function ensureDeps(assets) {
    // ⚠️ 原先这里还有个 window.__laTabulatorAssets 覆盖钩子 —— 全仓没有任何写入方（死钩子）→ 已删。
    const a = { ...DEFAULT_ASSETS, ...(assets || {}) };
    return Promise.all([
        loader.ensureScript("Tabulator", a.js),
        loader.ensureCss(a.css, "data-tabulator-css"),
        loader.ensureCss(a.tw, "data-tabulator-css"),
    ]).then(() => a);
}


/**
 * Tabulator 的 dataTree 模块在「movableRows + dataTree」同时开启时无条件 warn 一次。
 * ⚠️ 框架实测该组合可用，且不能改成「建表之后再开 movableRows」（moveRows 模块在 initialize() 里按该选项决定要不要订阅 cell-init / row-init → 建表后才开 = 拖动整个失效）→ 只压这一条，其余 warn 照常冒出来。
 */
const KNOWN_TABULATOR_WARNINGS = [/^The movableRows option is not available with dataTree enabled/];

/**
 * 临时压掉「已知的第三方 warn」—— 只在 Tabulator 构造窗口内生效，其余 warn 一律放行。
 * @returns {Function} 还原函数
 */
function suppressKnownWarnings() {
    const orig = console.warn;
    console.warn = (...args) => {
        const text = args.map((a) => (typeof a === "string" ? a : "")).join(" ");
        if (KNOWN_TABULATOR_WARNINGS.some((re) => re.test(text))) return;
        orig.apply(console, args);
    };
    return () => {
        console.warn = orig;
    };
}

function buildInstance(el, config = {}) {
    if (typeof Tabulator === "undefined") {
        throw new Error(
            __("admin.ui.tabulator_js_tabulator_loaded_ensuredeps")
        );
    }
    /*
     * ⚠️ Tabulator 的构造器把 _create() 丢进 setTimeout(0) → new Tabulator() 返回时表还没建好 → dataTree 模块的 warn 在下一个宏任务才打。
     * ⇒ 还原必须排到下一个宏任务（定时器 FIFO → 排在 _create() 之后），否则压不住。
     */
    const restore = suppressKnownWarnings();
    let tab;
    try {
        tab = new Tabulator(el, config);
    } finally {
        setTimeout(restore, 0);
    }

    // 暴露在元素上，方便 mod JS 访问
    el.__laTabulator = tab;
    el.dataset.laTabulatorBound = "1";
    el.dispatchEvent(new CustomEvent("lc:tabulator:init", { bubbles: true, detail: { tabulator: tab } }));

    return tab;
}


function autoScanDeclarative() {
    if (typeof document === "undefined") return;

    function scan(root, isDynamicInsert = false) {
        const nodes = (root || document).querySelectorAll("[data-tabulator]:not([data-tabulator-bound])");
        if (!nodes.length) return;

        nodes.forEach((el) => {
            el.dataset.laTabulatorBound = "1";
        });

        ensureDeps()
            .then(() => {
                nodes.forEach((el) => {
                    let config = {};
                    const configAttr = el.getAttribute("data-tabulator-config");
                    if (configAttr) {
                        try {
                            config = JSON.parse(configAttr);
                        } catch (_) {
                            /* 忽略解析失败 */
                        }
                    }
                    try {
                        buildInstance(el, config);
                    } catch (e) {
                        console.error("[tabulator.js] init failed:", e);
                    }
                });
            })
            .catch((err) => console.error("[tabulator.js]", err));
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => scan());
    } else {
        scan();
    }

    if (typeof MutationObserver !== "undefined") {
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches && n.matches("[data-tabulator]")) {
                        scan(n.parentNode || document, true);
                    }
                    if (n.querySelectorAll) {
                        const inner = n.querySelectorAll("[data-tabulator]:not([data-tabulator-bound])");
                        if (inner.length) scan(n, true);
                    }
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}


/** 工厂：返回一个 Tabulator 控制器（代理 Tabulator 原生实例）→ tab.replaceData([...]) / tab.destroy() */
export function createTabulator(container, config = {}) {
    if (typeof container === "string") {
        container = document.querySelector(container);
    }
    if (!container) throw new Error("tabulator.js: container not found");

    container.setAttribute("data-tabulator", "");
    container.dataset.laTabulatorBound = "1";

    let tab = null;
    /* 「表建好了」的 promise —— 挂在 Tabulator 的 **tableBuilt** 事件上 */
    let built = null;

    const ready = ensureDeps(config.assets).then(() => {
        tab = buildInstance(container, config);
        /*
         * ⚠️ Tabulator 的构造器把 _create() 丢进 setTimeout(0) → new Tabulator() 返回时表还没建好 → 此时调 setFilter / clearFilter 会被 Tabulator 拦下并 warn。
         * ⇒ ready() 必须等 tableBuilt 事件，别在构造器返回时就 resolve（订阅在构造器返回后同步完成，而 _create() 排在下一个宏任务 → 不会错过事件）。
         */
        built = new Promise((resolve) => {
            tab.on("tableBuilt", () => resolve(tab));
        });
        return tab;
    });

    return {
        /** 等 Tabulator 建好（**tableBuilt** 事件）后 resolve 真实实例 */
        ready: () => ready.then(() => built).then(() => tab),
        /** 直接拿 Tabulator 实例（还没初始化完成返回 null） */
        get instance() {
            return tab;
        },
        destroy: () => {
            if (tab && typeof tab.destroy === "function") {
                try {
                    tab.destroy();
                } catch (_) {
                    /* ignore */
                }
            }
            delete container.__laTabulator;
            delete container.dataset.laTabulatorBound;
            tab = null;
        },
    };
}


autoScanDeclarative();

/**
 * 组件 API（默认导出）—— 组件不挂 window：mod 由框架 import(绝对URL) 动态加载（另一套模块图，import 不到框架 lib）⇒ 统一由 Admin.libs.* / Web.libs.* 注入。
 */
export const tabulator = {
    createTabulator,
    ensureDeps: () => ensureDeps(),
};

export default tabulator;
